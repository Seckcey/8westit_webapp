<?php
/**
 * Milepost — Technician Work Queue with durable operator ignore decisions.
 *
 * A cross-fleet "what needs attention now" page for daily MSP work: open alerts, offline devices,
 * pending/critical updates, and recently-failed jobs, in one prioritized, filterable list with fast
 * navigation to the existing device / alert / update / remote pages.
 *
 * It GATHERS via the existing read helpers (alerts_list, patch_fleet, the fleet agents query, and the
 * bounded failed-jobs reader) and hands the data to the PURE work_queue_snapshot().
 * CSRF-protected ignore forms post to attention_action.php; the inline script only filters rows.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/work_queue.php';
require_once __DIR__ . '/../lib/alert_ignore.php';
require_once __DIR__ . '/../lib/westy_workflow.php';
require_once __DIR__ . '/../lib/westy_alert_queue.php';
require_once __DIR__ . '/../lib/ai.php';

enforce_https();
$user = require_login();

// --- Gather (same single-tenant, non-archived fleet the Dashboard reads; no per-client scoping added). ---
$agents = [];
try {
    $agents = tenant_query(db(),
        'SELECT a.*, c.name AS client_name
           FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE a.is_archived = 0 AND a.tenant_id = ?
          ORDER BY c.name IS NULL, c.name, a.hostname',
        [tenant_require(), tenant_require()]
    )->fetchAll();
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no devices"
catch (Throwable $e) { $agents = []; }

$ids  = array_map(static fn ($r) => (int)$r['id'], $agents);
$live = rt_enabled() ? rt_presence($ids, tenant_effective()) : [];
foreach ($agents as $i => $r) {
    $agents[$i]['_online'] = agent_is_online_with_presence($r, $live);
}

$patchOn     = patch_enabled();
$patchFleet  = $patchOn ? patch_fleet() : [];
$alerts      = alerts_list('active', 200, true);
$failedJobs  = work_queue_recent_failed_jobs(40);
$agents = alert_ignore_queue_agents(db(),tenant_require(),$agents,$alerts);
$canIgnore = in_array($user['role'] ?? '', ['admin','tech'],true) && alert_ignore_available(db());
$ignoredRules = alert_ignore_rules(db(),tenant_require());
$ignoredView = (string)($_GET['view'] ?? '') === 'ignored';
$notice = $_SESSION['attention_notice'] ?? null;
unset($_SESSION['attention_notice']);

$snap = work_queue_snapshot($alerts, $patchFleet, $agents, $failedJobs, $patchOn);
$historyView = (string)($_GET['view'] ?? '') === 'history';
$items = $historyView ? $snap['history_items'] : $snap['items'];
$queueReady = false; $queueNotice = ''; $activeQueue = null; $queueReadiness = []; $automaticStatus=null;
if (in_array($user['role'] ?? '', ['admin','tech'],true)) {
    try {
        $policy=westy_policy_read(db());
        if($policy!==null)$automaticStatus=westy_intake_state(db())['stopped']?'stopped':
            ($policy['capabilities']['diagnostics']&&$policy['capabilities']['automatic_diagnostics']&&$policy['capabilities']['alert_automation']?'enabled':'restricted');
        if($automaticStatus==='enabled'&&(!function_exists('ai_tenant_readiness')||(ai_tenant_readiness(tenant_require())['ready']??false)!==true))$automaticStatus='waiting for AI setup';
        $queueReady = westy_queue_enabled() && westy_queue_installed(db());
        $activeQueue = westy_queue_installed(db()) ? westy_queue_active(db()) : null;
        if ($queueReady) foreach ($items as $item) {
            if ($item['kind'] !== 'alert') continue;
            $context = westy_workflow_alert(db(), (int)$item['alert_id']);
            $queueReadiness[(int)$item['alert_id']] = $context
                ? westy_workflow_current_readiness(db(),$context) : ['device_unavailable'];
        }
    } catch (WestyQueueRefused $e) { $queueNotice = $e->getMessage(); }
}
$t = $historyView ? array_merge($snap['totals'], ['items' => count($items), 'alerts' => 0, 'offline' => 0, 'patches' => 0, 'jobs' => count($items), 'critical' => 0, 'warning' => count($items)]) : $snap['totals'];

// Presentation maps (reuse the shared severity/status pill classes).
$sevClass = ['critical' => 'tag-sev-critical', 'warning' => 'tag-sev-warning', 'info' => 'tag-sev-info'];
$kindLabel = ['alert' => 'Alert', 'offline' => 'Computer check-in', 'patch' => 'Updates', 'job' => 'Command'];

layout_header('Technician Workspace · Needs attention', $user);
?>
<link rel="stylesheet" href="assets/css/attention.css?v=<?= e(MP_ASSET_VER) ?>-ignore1">
<link rel="stylesheet" href="assets/css/westy_queue.css?v=20261002">
<div class="attention-page">
<div class="page-head attention-head">
  <div><p class="attention-eyebrow">Technician Workspace</p><h2>Needs attention</h2></div>
  <a class="btn-sm btn-ghost" href="alerts.php">View all alerts</a>
</div>
<p class="page-sub">A clear place to start. Review an item to see what happened and decide what comes next.</p>
<?php if ($queueNotice !== ''): ?><p class="alert" role="status"><?= e($queueNotice) ?></p><?php endif; ?>
<?php if($automaticStatus!==null):?><p class="alert alert-info" role="status">Automatic alert investigation is <?= e($automaticStatus) ?>. Supported Windows alerts enter a bounded queue when access, connectivity and service setup are ready. Updated computers can run ordinary maintenance after an independent review; dangerous or disruptive actions wait for exact approval. Older computers retain their reviewed-check restrictions. <?php if($automaticStatus==='waiting for AI setup'):?><a href="https://id.8westit.com/ai-settings.php">Set up your workspace AI connection</a>.<?php endif;?> <?php if(($user['role']??'')==='admin'):?><a href="westy_settings.php">Manage Westy settings</a>.<?php endif;?></p><?php endif;?>
<?php if ($activeQueue): ?><p class="alert" role="status">A Westy queue is <?= e($activeQueue['status']) ?> and reserves this team. <a href="westy_queue.php?id=<?= e($activeQueue['id']) ?>">Open queue to review, resume, or stop it</a>.</p><?php endif; ?>
<?php if ($queueReady && !$historyView && !$ignoredView && !$activeQueue): ?>
<section class="card westy-selection" id="westy-selection" data-csrf="<?= e(csrf_token()) ?>" data-scope="<?= tenant_require() ?>:<?= (int)$user['id'] ?>" aria-labelledby="westy-selection-title">
  <h3 id="westy-selection-title">Let Westy work through your alerts</h3>
  <p>Choose one or more alerts below to start a manual queue, up to 50. The Start button becomes available after you select an alert. Westy follows the order shown here. When one computer waits for approval or its runtime, work on other available computers can continue. Review each exact action before approving it.</p>
  <div class="westy-selection-controls"><button class="btn-sm btn-ghost" type="button" id="westy-select-visible">Select visible alerts</button><button class="btn-sm btn-ghost" type="button" id="westy-clear-selection">Clear selection</button><span id="westy-selected-count" role="status" aria-live="polite">0 selected</span></div>
  <ol id="westy-selection-list" class="westy-selection-list" aria-label="Selected alerts in execution order"></ol>
  <button class="btn-sm btn-primary" type="button" id="westy-start-queue" disabled>Start Westy</button>
  <p class="muted small">Offline or unconfigured items will be deferred with a reason. Existing sessions must finish first. Automatic refresh pauses while you have alerts selected.</p>
  <p id="westy-selection-error" class="alert" role="alert" hidden></p>
</section>
<?php endif; ?>
<?php if (is_array($notice) && ($notice['tenant_id'] ?? null) === tenant_require()): ?><p role="status"><?= e($notice['message']) ?></p><?php endif; ?>
<div class="attention-summary">
  <div class="stat-pills">
    <span class="pill"><b><?= (int)$snap['totals']['items'] ?></b> current items</span>
    <?php if ($snap['totals']['critical'] > 0): ?><span class="pill pill-off"><b><?= (int)$snap['totals']['critical'] ?></b> critical</span><?php endif; ?>
  </div>
  <p class="muted small attention-updated">Updated <?= e(gmdate('H:i')) ?> UTC <button type="button" id="wq-refresh" class="btn-sm btn-ghost">Refresh</button></p>
</div>
<nav class="attention-view-tabs" aria-label="Work queue view">
  <a href="work_queue.php"<?= !$historyView && !$ignoredView ? ' aria-current="page"' : '' ?>>Current work <span><?= (int)$snap['totals']['items'] ?></span></a>
  <a href="work_queue.php?view=history"<?= $historyView ? ' aria-current="page"' : '' ?>>Older command history <span><?= (int)$snap['history_totals']['items'] ?></span></a>
  <a href="work_queue.php?view=ignored"<?= $ignoredView ? ' aria-current="page"' : '' ?>>Manage ignored alerts <span><?= count($ignoredRules) ?></span></a>
</nav>
<p class="muted small attention-scope"><?php if ($historyView): ?>Command failures more than <?= (int)$snap['recent_failure_days'] ?> days old from the latest 40 recorded failures. This is history, not a claim that a computer still has a problem. Each computer’s Timeline keeps its earlier activity.<?php else: ?>Open computer alerts, missing check-ins, outstanding updates, and commands that failed in the last <?= (int)$snap['recent_failure_days'] ?> days. Unresolved alerts stay here regardless of age. <a href="alerts.php">Network incidents are in All alerts.</a><?php endif; ?></p>

<?php if ($ignoredView): ?>
  <section class="card attention-list" aria-label="Ignored alerts">
  <h3>Ignored alerts</h3><p>Decisions apply to everyone working in this tenant. Monitoring and alert history continue. Restore a decision to show matching active alerts again.</p>
  <?php if (!$ignoredRules): ?><p>No ignored alerts.</p><?php endif; ?>
  <?php foreach ($ignoredRules as $rule):
      $target = $rule['scope'] === 'client' ? 'Client #' . (int)$rule['client_id'] : 'Device #' . (int)$rule['agent_id'];
      foreach ($agents as $agent) {
          if ($rule['scope'] === 'client' && (int)($agent['client_id'] ?? 0) === (int)$rule['client_id']) $target = (string)$agent['client_name'];
          elseif ($rule['scope'] !== 'client' && (int)$agent['id'] === (int)$rule['agent_id']) $target = (string)(($agent['display_name'] ?? '') ?: $agent['hostname']);
      }
  ?>
    <div class="attention-ignored-rule"><strong><?= e($rule['rule_key']) ?></strong> · <?= e($target) ?> · <?= e(['once'=>'This occurrence','device'=>'This device','client'=>'This client'][$rule['scope']] ?? '') ?>
      <span class="muted small">Ignored <?= e($rule['created_at']) ?> UTC</span>
      <?php if ($canIgnore): ?><form method="post" action="attention_action.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$rule['id'] ?>"><button class="btn-sm btn-ghost" type="submit">Restore</button></form><?php endif; ?>
    </div>
  <?php endforeach; ?>
  </section>
<?php elseif ($items === []): ?>
  <div class="mp-panel is-info attention-empty">
    <div class="mp-panel-title"><?= $historyView ? 'No older command failures in this view' : 'No current items in the available reports' ?></div>
    <div class="mp-panel-sub muted"><?= $historyView ? 'Open a computer’s Timeline to review its earlier activity.' : 'A source can be temporarily unavailable. Check the computer and alert pages if you are expecting an issue.' ?></div>
    <a class="btn-sm btn-primary" href="<?= $historyView ? 'work_queue.php' : 'clients.php' ?>"><?= $historyView ? 'Back to current work' : 'View clients & computers' ?></a>
  </div>
<?php else: ?>
  <?php if ($historyView ? $snap['history_truncated'] : $snap['truncated']): ?>
    <div class="mp-panel is-warn">
      <div class="mp-panel-title">Showing the top <?= (int)$snap['cap'] ?> of <?= (int)($historyView ? $snap['history_total_before_cap'] : $snap['total_before_cap']) ?> items</div>
      <div class="mp-panel-sub"><?= e('The most urgent items are shown first. Use the filters below to narrow the list.') ?></div>
    </div>
  <?php endif; ?>

  <?php if (!$historyView): $top = $items[0]; ?>
  <div class="mp-next attention-next">
    <div class="mp-next-body">
      <span class="mp-next-label">Start here</span>
      <span class="mp-next-text"><?= e(ucfirst($top['severity'])) ?>: <?= e($top['title']) ?><?php if ($top['device'] !== ''): ?> — <?= e($top['device']) ?><?php endif; ?><?php if ($top['client'] !== ''): ?> (<?= e($top['client']) ?>)<?php endif; ?></span>
    </div>
    <a class="btn-sm btn-primary" href="<?= e($top['href']) ?>"><?= e($top['review_label']) ?></a>
  </div>
  <?php endif; ?>

  <div class="attention-filter-row">
  <div class="seg" role="group" aria-label="Filter work items by type">
    <button type="button" class="seg-btn is-on" data-filter="all" aria-pressed="true">All <span class="muted small">(<?= (int)$t['items'] ?>)</span></button>
    <?php if (!$historyView): ?>
    <button type="button" class="seg-btn" data-filter="alert">Alerts <span class="muted small">(<?= (int)$t['alerts'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="offline">Offline <span class="muted small">(<?= (int)$t['offline'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="patch">Updates <span class="muted small">(<?= (int)$t['patches'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="job">Commands <span class="muted small">(<?= (int)$t['jobs'] ?>)</span></button>
    <?php endif; ?>
  </div>
  <div class="attention-search">
    <input type="search" id="wq-search" placeholder="Filter by computer, client, or text…" aria-label="Filter work items by text"
           class="attention-search-input">
    <span id="wq-count" class="muted small" role="status" aria-live="polite"></span>
  </div>
  </div>

  <section class="card attention-list" aria-label="<?= $historyView ? 'Older command history' : 'Current work items' ?>">
    <table class="grid" id="wq-table">
      <thead><tr><th scope="col">Priority</th><th scope="col">What needs a look</th><th scope="col">Computer &amp; client</th><th scope="col">When</th><th scope="col">Next step</th></tr></thead>
      <tbody>
      <?php foreach ($items as $it):
        $sc = $sevClass[$it['severity']] ?? 'tag';
        $kl = $kindLabel[$it['kind']] ?? $it['kind'];
        $aid = (int)$it['agent_id']; ?>
        <tr data-kind="<?= e($it['kind']) ?>" data-search="<?= e($it['search']) ?>">
          <td data-label="Priority"><span class="tag <?= e($historyView ? 'tag-sev-info' : $sc) ?>"><?= $historyView ? 'History' : e(ucfirst($it['severity'])) ?></span></td>
          <td class="attention-item-copy" data-label="Issue"><span class="attention-kind muted small"><?= e($kl) ?></span><a class="attention-item-title" href="<?= e($it['href']) ?>"><?= e($it['title']) ?></a><p class="muted small"><?= e($it['detail']) ?></p><?php if ($it['kind'] === 'alert'): ?><span class="tag tag-st-<?= e($it['status_label']) ?>"><?= $it['status_label'] === 'acked' ? 'Being reviewed' : 'Open' ?></span><?php endif; ?><?php if ($it['technical_detail'] !== ''): ?><details class="attention-technical"><summary>Technical details</summary><p><?= nl2br(e($it['technical_detail'])) ?></p></details><?php endif; ?></td>
          <td data-label="Computer &amp; client"><?php if ($aid > 0): ?><a href="agent.php?id=<?= $aid ?>"><?= e($it['device']) ?></a><?php else: ?><?= e($it['device']) ?><?php endif; ?><span class="attention-client muted small"><?= e($it['client'] !== '' ? $it['client'] : 'No client assigned') ?></span></td>
          <td class="muted small attention-age" data-label="When"><span><?= e($it['age_context']) ?></span><time title="<?= e($it['at'] !== '' ? $it['at'] . ' UTC' : 'Time unavailable') ?>"><?= e($it['age_label']) ?></time></td>
          <td class="attention-action"><a class="btn-sm btn-primary" href="<?= e($it['href']) ?>"><?= e($it['review_label']) ?></a><?php if ($it['kind'] === 'alert' && (int)($it['alert_id'] ?? 0) > 0): ?> <a class="btn-sm btn-ghost" href="westy_diag.php?alert_id=<?= (int)$it['alert_id'] ?>">Troubleshoot with Westy</a>
          <?php if ($queueReady && !$activeQueue): ?><label class="westy-select-label"><input type="checkbox" class="westy-alert-select" value="<?= (int)$it['alert_id'] ?>" data-summary="<?= e(($it['client'] ?: 'No client assigned').' · '.$it['device'].' (device #'.$aid.') · '.$it['title']) ?>">Select alert <?= (int)$it['alert_id'] ?></label><?php foreach ($queueReadiness[(int)$it['alert_id']] ?? [] as $queueReason): ?><p class="muted small"><?= e(westy_queue_reason($queueReason)) ?></p><?php endforeach; ?><?php endif; ?>
          <?php if ($canIgnore): ?><details class="attention-ignore"><summary class="btn-sm btn-ghost">Ignore</summary><form method="post" action="attention_action.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="ignore"><input type="hidden" name="id" value="<?= (int)$it['alert_id'] ?>">
            <p class="muted small">Applies only to this alert type.</p>
            <button type="submit" name="scope" value="once">Ignore Once</button><button type="submit" name="scope" value="device">Ignore for this Device</button><button type="submit" name="scope" value="client"<?= $it['client'] === '' ? ' disabled title="Assign this device to a client first"' : '' ?>>Ignore for this Client</button>
          </form></details><?php endif; ?>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <tr id="wq-nomatch" style="display:none"><td colspan="5" class="muted small"><?= e('No items match. Try another computer, client, or issue.') ?></td></tr>
      </tbody>
    </table>
  </section>

<?php endif; ?>
<?php if (!$patchOn): ?><p class="muted small attention-scope">Update reporting is off, so this page cannot show outstanding updates.</p><?php endif; ?>
<p class="muted small attention-scope">This view refreshes every minute while you are not reading details or using a control. Opening an item only shows its details.</p>
</div>
<script>
  (function () {
    var search = document.getElementById('wq-search');   // absent when the queue is empty

    /* Restore (then clear) the scroll position saved just before the last timed reload, so the
       automatic refresh does not jump the technician back to the top of the list. */
    try {
      var savedScroll = sessionStorage.getItem('wq-scroll');
      if (savedScroll !== null) {
        sessionStorage.removeItem('wq-scroll');
        window.scrollTo(0, parseInt(savedScroll, 10) || 0);
      }
    } catch (e) {}

    /* Lightweight refresh (mirrors the dashboard's periodic-refresh habit without a new endpoint):
       full server re-render every 60 s, only while this tab is visible and the technician is not
       mid-typing in the filter box. Runs on the empty state too — new work appears on its own. */
    var refreshBtn = document.getElementById('wq-refresh');
    if (refreshBtn) refreshBtn.addEventListener('click', function () { window.location.reload(); });
    setInterval(function () {
      if (document.visibilityState === 'visible' && (search === null || document.activeElement !== search)
          && !document.querySelector('.westy-alert-select:checked')
          && !document.querySelector('.attention-page details[open]')
          && !(document.activeElement && document.activeElement.closest('.attention-page a, .attention-page button, .attention-page input'))) {
        try { sessionStorage.setItem('wq-scroll', String(window.scrollY)); } catch (e) {}
        window.location.reload();
      }
    }, 60000);

    var table = document.getElementById('wq-table');
    if (!table) return;
    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr')).filter(function (r) { return r.id !== 'wq-nomatch'; });
    var nomatch = document.getElementById('wq-nomatch');
    var count = document.getElementById('wq-count');
    var buttons = Array.prototype.slice.call(document.querySelectorAll('.seg-btn[data-filter]'));
    var kind = 'all';

    /* Filter state persists in the URL hash (#k=<type>&q=<text>) so the timed reload below — and a
       bookmarked/shared link — restores it. Values only ever land in input.value / comparisons. */
    function setHash() {
      var q = (search && search.value ? search.value : '').trim();
      var h = '';
      if (kind !== 'all') h += 'k=' + encodeURIComponent(kind);
      if (q !== '') h += (h ? '&' : '') + 'q=' + encodeURIComponent(q);
      try {
        history.replaceState(null, '', h ? ('#' + h) : window.location.pathname + window.location.search);
      } catch (e) {}
    }

    function apply() {
      var q = (search && search.value ? search.value : '').toLowerCase().trim();
      var shown = 0;
      rows.forEach(function (r) {
        var okKind = (kind === 'all') || (r.getAttribute('data-kind') === kind);
        var okText = (q === '') || ((r.getAttribute('data-search') || '').indexOf(q) !== -1);
        var show = okKind && okText;
        r.style.display = show ? '' : 'none';
        if (show) shown++;
      });
      if (nomatch) nomatch.style.display = shown === 0 ? '' : 'none';
      if (count) count.textContent = shown + ' shown';
      setHash();
    }

    function selectKind(k) {
      kind = k || 'all';
      buttons.forEach(function (x) {
        x.classList.toggle('is-on', (x.getAttribute('data-filter') || 'all') === kind);
        x.setAttribute('aria-pressed', (x.getAttribute('data-filter') || 'all') === kind ? 'true' : 'false');
      });
    }

    buttons.forEach(function (b) {
      b.addEventListener('click', function () { selectKind(b.getAttribute('data-filter')); apply(); });
    });
    if (search) search.addEventListener('input', apply);

    /* Restore any saved filter state from the hash before the first apply(). */
    (function restore() {
      var h = window.location.hash.replace(/^#/, '');
      if (!h) return;
      var k = null, q = null;
      h.split('&').forEach(function (pair) {
        var kv = pair.split('=');
        try {
          if (kv[0] === 'k') k = decodeURIComponent(kv[1] || '');
          if (kv[0] === 'q') q = decodeURIComponent(kv[1] || '');
        } catch (e) {}
      });
      if (k) selectKind(k);
      if (q !== null && search) search.value = q;
    })();
    apply();
  })();
</script>
<script src="assets/js/westy_queue_selection.js?v=20261002" defer></script>
<?php layout_footer();
