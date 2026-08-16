<?php
/**
 * Milepost — Phase 5.1: Technician Work Queue (READ-ONLY).
 *
 * A cross-fleet "what needs attention now" page for daily MSP work: open alerts, offline devices,
 * pending/critical updates, and recently-failed jobs, in one prioritized, filterable list with fast
 * navigation to the existing device / alert / update / remote pages.
 *
 * It GATHERS via the existing read helpers (alerts_list, patch_fleet, the fleet agents query, and the
 * bounded failed-jobs reader) and hands the data to the PURE work_queue_snapshot(). It has no POST handler,
 * no form, no mutation/execution/activation control, and issues no JavaScript network request — the inline
 * script only filters already-rendered rows client-side. It changes nothing and runs nothing.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/work_queue.php';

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
$remoteReceipts = mp_remote_latest_receipts(db(), tenant_require(), $ids);
$agentsById = [];
foreach ($agents as $i => $r) {
    $agents[$i]['_online'] = agent_is_online_with_presence($r, $live);
    $agents[$i]['_remote_receipt'] = $remoteReceipts[(int)$r['id']] ?? null;
    $agentsById[(int)$r['id']] = $agents[$i];
}

$patchOn     = patch_enabled();
$patchFleet  = $patchOn ? patch_fleet() : [];
$alerts      = alerts_list('active', 200);
$failedJobs  = work_queue_recent_failed_jobs(40);

$snap = work_queue_snapshot($alerts, $patchFleet, $agents, $failedJobs, $patchOn);
$t = $snap['totals'];

// Presentation maps (reuse the shared severity/status pill classes).
$sevClass = ['critical' => 'tag-sev-critical', 'warning' => 'tag-sev-warning', 'info' => 'tag-sev-info'];
$kindLabel = ['alert' => 'Alert', 'offline' => 'Offline', 'patch' => 'Updates', 'job' => 'Failed job'];

layout_header('Work queue', $user);
?>
<div class="page-head">
  <h2>Work queue</h2>
  <div class="stat-pills">
    <span class="pill" title="Open work items across the fleet"><b><?= (int)$t['items'] ?></b> items</span>
    <span class="pill pill-off" title="Critical-severity items"><b><?= (int)$t['critical'] ?></b> critical</span>
    <span class="pill" title="Warning-severity items"><b><?= (int)$t['warning'] ?></b> warning</span>
  </div>
</div>
<p class="page-sub">One ranked list of everything that needs a human — most urgent first.</p>
<p class="muted small">Open alerts, offline computers, pending updates, and recently failed commands, each with a one-click jump to the right place. This page only reads and links; it changes nothing.
  <span class="muted small">Updated <?= e(gmdate('H:i')) ?> UTC · refreshes automatically.</span>
  <button type="button" id="wq-refresh" class="btn-sm btn-ghost">Refresh now</button></p>

<?php if ($snap['empty']): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No open work found — all monitored sources reported healthy.</div>
    <div class="mp-panel-sub muted"><?= e('An empty list can also mean a data source was temporarily unavailable — an empty result cannot tell the two apart. Confirm on the ') ?><a href="alerts.php">Alerts</a>, <a href="patches.php">Updates</a>, and <a href="index.php">Dashboard</a> pages.</div>
  </div>
<?php else: ?>
  <?php if ($snap['truncated']): ?>
    <div class="mp-panel is-warn">
      <div class="mp-panel-title">Showing the top <?= (int)$snap['cap'] ?> of <?= (int)$snap['total_before_cap'] ?> items</div>
      <div class="mp-panel-sub"><?= e('The most urgent items are shown first. Use the filters below to narrow the list.') ?></div>
    </div>
  <?php endif; ?>

  <?php $top = $snap['items'][0]; ?>
  <div class="mp-next">
    <div class="mp-next-body">
      <span class="mp-next-label">Most urgent</span>
      <span class="mp-next-text"><?= e(ucfirst($top['severity'])) ?>: <?= e($top['title']) ?><?php if ($top['device'] !== ''): ?> — <?= e($top['device']) ?><?php endif; ?><?php if ($top['client'] !== ''): ?> (<?= e($top['client']) ?>)<?php endif; ?></span>
    </div>
    <a class="btn-sm btn-primary" href="<?= e($top['href']) ?>">Open</a>
  </div>

  <div class="seg" role="group" aria-label="Filter work items by type">
    <button type="button" class="seg-btn is-on" data-filter="all">All <span class="muted small">(<?= (int)$t['items'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="alert">Alerts <span class="muted small">(<?= (int)$t['alerts'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="offline">Offline <span class="muted small">(<?= (int)$t['offline'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="patch">Updates <span class="muted small">(<?= (int)$t['patches'] ?>)</span></button>
    <button type="button" class="seg-btn" data-filter="job">Failed jobs <span class="muted small">(<?= (int)$t['jobs'] ?>)</span></button>
  </div>
  <p class="muted small">
    <input type="search" id="wq-search" placeholder="Filter by computer, client, or text…" aria-label="Filter work items by text"
           style="max-width:340px;width:100%">
    <span id="wq-count" class="muted small"></span>
    <?php if (!$patchOn): ?><span class="muted small"> · Update reporting is off (config <code>patch.enabled</code>), so no update items are shown.</span><?php endif; ?>
  </p>

  <section class="card">
    <table class="grid mini" id="wq-table">
      <thead><tr><th>Severity</th><th>Type</th><th>What</th><th>Computer</th><th>Client</th><th>When</th><th>Go to</th></tr></thead>
      <tbody>
      <?php foreach ($snap['items'] as $it):
        $sc = $sevClass[$it['severity']] ?? 'tag';
        $kl = $kindLabel[$it['kind']] ?? $it['kind'];
        $aid = (int)$it['agent_id'];
        $agent = $agentsById[$aid] ?? null; ?>
        <tr data-kind="<?= e($it['kind']) ?>" data-search="<?= e($it['search']) ?>">
          <td><span class="tag <?= e($sc) ?>"><?= e(ucfirst($it['severity'])) ?></span></td>
          <td class="muted small"><?= e($kl) ?></td>
          <td><a href="<?= e($it['href']) ?>"><?= e($it['title']) ?></a><?php if ($it['status_label'] !== '' && $it['kind'] === 'alert'): ?> <span class="tag tag-st-<?= e($it['status_label']) ?>"><?= e($it['status_label']) ?></span><?php endif; ?></td>
          <td class="muted small"><?php if ($aid > 0): ?><a href="agent.php?id=<?= $aid ?>"><?= e($it['device']) ?></a><?php else: ?><?= e($it['device']) ?><?php endif; ?></td>
          <td class="muted small"><?= e($it['client'] !== '' ? $it['client'] : '—') ?></td>
          <td class="muted small"><?= $it['at'] !== '' ? e(time_ago($it['at'])) : '—' ?></td>
          <td><?php if ($agent !== null) { render_agent_operator_action($agent, !empty($agent['_online'])); } else { ?><a class="btn-sm btn-ghost" href="<?= e($it['href']) ?>">Open</a><?php } ?></td>
        </tr>
      <?php endforeach; ?>
      <tr id="wq-nomatch" style="display:none"><td colspan="7" class="muted small"><?= e('No items match this filter.') ?></td></tr>
      </tbody>
    </table>
  </section>

<?php endif; ?>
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
      if (document.visibilityState === 'visible' && (search === null || document.activeElement !== search)) {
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
<?php layout_footer();
