<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';   // csrf_token() for the selection handoff
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/help_page.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/onboarding.php';
require_once __DIR__ . '/../lib/computer_list.php';
enforce_https();
$user = require_login();

// Keep the fleet tools available even when an owner has an unfinished first-run checklist.
$onboarding = mp_onboarding_snapshot(db(), tenant_require());
$onboardingPresentation = mp_onboarding_tutorial_default_state();
if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']) {
    $onboardingPresentation = mp_onboarding_presentation(db(), tenant_require(), (int)($user['id'] ?? 0));
}

$rows = tenant_query(db(),
    'SELECT a.*, c.name AS client_name
       FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
      WHERE a.is_archived = 0 AND a.tenant_id = ?
      ORDER BY c.name IS NULL, c.name, a.site, a.hostname',
    [tenant_require(), tenant_require()]
)->fetchAll();

// One batched presence read so the initial paint reflects real-time online status
// (self-guards; [] when rt disabled / backend down — then we fall back to the heuristic).
$allIds = array_map(static fn($r) => (int)$r['id'], $rows);
$live = rt_enabled() ? rt_presence($allIds, tenant_effective()) : [];
$remoteReceipts = mp_remote_latest_receipts(db(), tenant_require(), $allIds);

/** Online if the agent holds a live real-time connection OR was seen recently (polling).
 *  Real-time presence only ADDS online-ness — it must never demote a polling-online agent:
 *  the backend returns {online:false} for every agent that isn't currently RT-connected, so a
 *  plain "prefer RT" would wrongly gray out healthy poll-only / older agents. */
function row_online(array $r, array $live): bool {
    return agent_is_online_with_presence($r, $live);
}

$patchFleet = patch_fleet();   // Phase 3: agent_id => latest patch status (empty if feature off / no scans)
$patchActive = !empty($patchFleet);   // some device reported patch data → the feature is on (blank ≠ "healthy")

// Open alerts per computer, for this workspace only. A failed read is said on the page; it never
// becomes "no alerts". A tenancy refusal is never swallowed.
$alertCounts = [];
$alertCountsReady = true;
try { $alertCounts = mp_computer_list_alert_counts(db(), tenant_require()); }
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $alertCountsReady = false; }

// Build the list. Precompute _online, _patch and _remote_receipt onto each row so the shared
// renderers read them without a query of their own.
$total = count($rows); $online = 0; $attention = 0; $withAlerts = 0;
$needCritical = 0;   // computers with critical updates waiting (from data already loaded)
$clientOptions = [];
$list = [];
foreach ($rows as $r) {
    $id = (int)$r['id'];
    $r['_online'] = row_online($r, $live);
    $r['_patch']  = $patchFleet[$id] ?? null;
    $r['_remote_receipt'] = $remoteReceipts[$id] ?? null;
    // Phase 6.1c: the Isolated tag reads only the measured agents.isolated flag (absent before its
    // migration means no tag); it is never derived from job history.
    $view = mp_computer_list_row($r, (int)($r['isolated'] ?? 0) === 1,
        $alertCountsReady ? ($alertCounts[$id] ?? null) : null, $r['_patch']);
    $view['can_remote'] = !empty(mp_remote_access_decision($r, $r['_remote_receipt'], $r['_online'])['launch_allowed']);
    // "No scan yet" is only meaningful where update scans exist: Windows computers.
    $view['platform'] = mp_agent_platform($r);
    $view['no_scan'] = $r['_patch'] === null && $patchActive && $view['platform'] === 'windows';
    if ($view['online']) $online++;
    if ($view['attention']) $attention++;
    if (!empty($alertCounts[$id]['open'])) $withAlerts++;
    if ($r['_patch'] && (int)$r['_patch']['critical_count'] > 0) $needCritical++;
    if ($view['client_id'] > 0) $clientOptions[$view['client_id']] = $view['client'];
    $list[] = ['agent' => $r, 'view' => $view];
}
$offline = $total - $online;
// The list opens sorted by computer name, the order people look a computer up in.
usort($list, static fn(array $a, array $b): int => strnatcasecmp($a['view']['name'], $b['view']['name']) ?: ($a['view']['id'] <=> $b['view']['id']));
natcasesort($clientOptions);
$hasUnlinked = false;
foreach ($list as $item) if ($item['view']['client_id'] === 0) $hasUnlinked = true;

/** Render one computer row (the live refresh finds it by its agent.php link, .dot and .cell-lastseen). */
function agent_row(array $r, array $v): void {
    global $user;
    $on = $r['_online'] ?? agent_is_online($r);
    $shown = array_slice($v['needs'], 0, 2);
    $more = array_slice($v['needs'], 2); ?>
    <tr class="cl-row<?= $on ? ' is-online' : '' ?>" data-cl-row data-id="<?= $v['id'] ?>" data-online="<?= $on ? '1' : '0' ?>"
        data-attn="<?= $v['attention'] ? '1' : '0' ?>" data-remote="<?= $v['can_remote'] ? '1' : '0' ?>" data-platform="<?= e($v['platform']) ?>"
        data-client="<?= $v['client_id'] ?>" data-client-name="<?= e($v['client'] !== '' ? $v['client'] : 'Not linked to a client yet') ?>"
        data-name="<?= e($v['name']) ?>" data-user="<?= e($v['user']) ?>" data-system="<?= e($v['system']) ?>"
        data-needs="<?= $v['needs_weight'] ?>" data-seen="<?= $v['seen_ts'] ?>" data-search="<?= e($v['search']) ?>">
      <td class="cl-c-status"><?php if (($user['role'] ?? '') === 'admin'): ?><label class="sr-computers-select"><input type="checkbox" form="sr-computers-form" name="computers[]" value="<?= $v['id'] ?>" data-sr-computers-choice data-client="<?= $v['client_id'] ?>" aria-label="Select <?= e($v['name']) ?>"></label><?php endif; ?><span class="cl-status"><span class="dot <?= $on ? 'dot-on' : 'dot-off' ?>" aria-hidden="true"></span><span data-cl-status-text><?= $on ? 'Online' : 'Offline' ?></span></span></td>
      <td class="cl-c-name"><a class="cl-name" href="agent.php?id=<?= $v['id'] ?>"><?= e($v['name']) ?></a><?php if ($v['host'] !== ''): ?><span class="cl-sub"><?= e($v['host']) ?></span><?php endif; ?><?php if ($v['client'] !== ''): ?><span class="cl-sub cl-narrow"><?= e($v['client']) ?></span><?php endif; ?><span class="cl-sub cl-narrow" data-cl-user<?= $v['user'] === '' ? ' hidden' : '' ?>><?= e($v['person']) ?></span></td>
      <td class="cl-c-client" data-label="Client"><?php if ($v['client_id'] > 0): ?><a href="client.php?id=<?= $v['client_id'] ?>"><?= e($v['client']) ?></a><?php else: ?><span class="cl-quiet">Not linked to a client yet</span><?php endif; ?><?php if ($v['site'] !== ''): ?><span class="cl-sub"><?= e($v['site']) ?></span><?php endif; ?></td>
      <td class="cl-c-user" data-label="Signed in" data-cl-user<?= $v['person'] !== $v['user'] ? ' title="' . e($v['user']) . '"' : '' ?>><?= $v['person'] !== '' ? mp_computer_list_breakable($v['person']) : '—' ?></td>
      <td class="cl-c-system" data-label="System"<?= $v['system_title'] !== '' ? ' title="' . e($v['system_title']) . '"' : '' ?>><?= e($v['system'] !== '' ? $v['system'] : '—') ?></td>
      <td class="cl-c-needs" data-label="Needs you"><?php
        foreach ($shown as $tag) {
            $cls = 'cl-tag is-' . $tag['tone'];
            if ($tag['tab'] !== null) {
                echo '<a class="' . $cls . '" href="agent.php?id=' . $v['id'] . '&amp;tab=' . e($tag['tab']) . '" title="' . e($tag['title']) . '">' . e($tag['label']) . '</a>';
            } else {
                echo '<span class="' . $cls . '" title="' . e($tag['title']) . '">' . e($tag['label']) . '</span>';
            }
        }
        if ($more !== []) {
            echo '<span class="cl-more" title="' . e(implode(', ', array_column($more, 'label'))) . '">+' . count($more) . ' more</span>';
        }
        // The shared update-state language covers the one state this column cannot name itself:
        // update reporting is on but this computer has not reported a scan (unknown is not healthy).
        if ($v['no_scan'] && count($shown) < 2) render_agent_patch_state($r['_patch'], true, false, false);
      ?></td>
      <td class="muted cell-lastseen cl-c-seen" data-label="Last seen"><?= e(time_ago($r['last_seen_at'])) ?></td>
      <td class="cl-c-action"><?php render_agent_operator_action($r, $on); ?></td>
    </tr>
<?php }

layout_header('All computers', $user);
?>
<link rel="stylesheet" href="assets/css/computers.css?v=<?= e(MP_ASSET_VER) ?>-cl4">
<?php if (($user['role'] ?? '') === 'admin'): ?><link rel="stylesheet" href="assets/css/script-runs.css?v=<?= e(MP_ASSET_VER) ?>-sr1"><?php endif; ?>
<div class="cl-page" data-computer-list>
<?php /* The shared page head; its line counts the list (with live numbers and links), so it is a note. */
      mp_page_head('All computers', [
    'actions' => static function () use ($user): void { echo mp_help_link($user, 'mp-find-computer'); },
    'note' => static function () use ($total, $online, $offline, $alertCountsReady, $withAlerts): void { ?>
    <?php if ($total > 0): ?>
    <p class="cl-summary"><?= (int)$total ?> <?= $total === 1 ? 'computer' : 'computers' ?>.
      <span data-cl-total="online"><?= (int)$online ?></span> online,
      <span data-cl-total="offline"><?= (int)$offline ?></span> offline<?php if (!$alertCountsReady): ?>.
      Alert counts could not load. <a href="alerts.php">View alerts</a>.<?php elseif ($withAlerts > 0): ?>,
      <a href="alerts.php"><?= (int)$withAlerts ?> with open alerts</a>.<?php else: ?>,
      none with <a href="alerts.php">open alerts</a>.<?php endif; ?></p>
    <?php else: ?>
    <p class="cl-summary">Every computer you manage, in one list. <a href="alerts.php">View alerts</a>.</p>
    <?php endif; ?>
<?php },
]); ?>
<?php if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']
    && in_array($onboardingPresentation['status'], ['paused', 'skipped'], true)): ?>
<div class="mp-next" data-mp-onboarding-reminder>
  <div class="mp-next-body">
    <span class="mp-next-label">Finish setting up Milepost</span>
    <span class="mp-next-text">Three steps to your first computer. Pick up where you left off.</span>
  </div>
  <a class="btn-sm btn-primary" href="onboarding.php">Continue setup</a>
</div>
<?php endif; ?>

<?php if ($total === 0): ?>
  <div class="cl-empty">
    <span class="cl-empty-icon" aria-hidden="true"><?= mp_nav_icon('deploy') ?></span>
    <h3>No computers yet</h3>
    <p>Add the first computer for a client and it appears here within a minute.</p>
    <a class="btn btn-primary" href="deploy.php">Add computer</a>
  </div>
<?php else: ?>
  <?php if ($needCritical > 0): ?>
  <div class="cl-callout" role="note">
    <div><b><?= (int)$needCritical ?> <?= $needCritical === 1 ? 'computer needs' : 'computers need' ?> critical updates.</b>
      Review the list and choose a time with the client before installing.</div>
    <a class="btn-sm btn-ghost" href="patches.php">Go to Updates</a>
  </div>
  <?php endif; ?>

  <div class="cl-toolbar" data-cl-toolbar hidden>
    <label class="cl-search">
      <span class="cl-sr">Filter computers</span>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
      <input type="search" id="cl-search" placeholder="Filter by name, person, client or system" autocomplete="off" spellcheck="false">
    </label>
    <div class="cl-toolbar-row">
      <div class="seg" role="group" aria-label="Show computers by status">
        <button type="button" class="seg-btn is-on" data-cl-filter="all" aria-pressed="true">All <small data-cl-count="all"><?= (int)$total ?></small></button>
        <button type="button" class="seg-btn" data-cl-filter="online" aria-pressed="false">Online <small data-cl-count="online"><?= (int)$online ?></small></button>
        <button type="button" class="seg-btn" data-cl-filter="offline" aria-pressed="false">Offline <small data-cl-count="offline"><?= (int)$offline ?></small></button>
        <button type="button" class="seg-btn" data-cl-filter="attention" aria-pressed="false">Needs attention <small data-cl-count="attention"><?= (int)$attention ?></small></button>
      </div>
      <label class="cl-client">
        <span class="cl-sr">Client</span>
        <select id="cl-client">
          <option value="">All clients</option>
          <?php foreach ($clientOptions as $clientId => $clientName): ?>
          <option value="<?= (int)$clientId ?>"><?= e($clientName) ?></option>
          <?php endforeach; ?>
          <?php if ($hasUnlinked): ?><option value="0">Not linked to a client yet</option><?php endif; ?>
        </select>
      </label>
      <button type="button" class="cl-toggle" id="cl-group" aria-pressed="false">Group by client</button>
      <label class="cl-sortby">
        <span>Sort by</span>
        <select id="cl-sort">
          <option value="name">Computer, A to Z</option>
          <option value="name.desc">Computer, Z to A</option>
          <option value="status">Online first</option>
          <option value="needs">Needs attention first</option>
          <option value="seen">Last seen, newest first</option>
          <option value="seen.desc">Last seen, oldest first</option>
          <option value="client">Client, A to Z</option>
          <option value="user">Signed in, A to Z</option>
          <option value="system">System, A to Z</option>
        </select>
      </label>
      <span class="cl-shown" id="cl-shown" role="status" aria-live="polite"></span>
    </div>
  </div>

  <?php if (($user['role'] ?? '') === 'admin'): ?>
  <form id="sr-computers-form" method="post" action="script_run_new.php" data-sr-computers class="sr-toolbar">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="choose">
    <span data-sr-computers-count role="status" aria-live="polite">Select computers belonging to one client.</span>
    <button class="btn btn-ghost">Run a saved script</button><button type="button" class="btn btn-ghost" data-sr-computers-clear>Clear selection</button>
  </form>
  <?php endif; ?>
  <div class="cl-list">
    <table class="grid agents-grid" id="cl-table" data-status-poll="page">
      <thead><tr>
        <th scope="col" class="cl-c-status"><button type="button" class="cl-sort" data-cl-sort="status">Status</button></th>
        <th scope="col" class="cl-c-name" aria-sort="ascending"><button type="button" class="cl-sort" data-cl-sort="name">Computer</button></th>
        <th scope="col" class="cl-c-client"><button type="button" class="cl-sort" data-cl-sort="client">Client</button></th>
        <th scope="col" class="cl-c-user"><button type="button" class="cl-sort" data-cl-sort="user">Signed in</button></th>
        <th scope="col" class="cl-c-system"><button type="button" class="cl-sort" data-cl-sort="system">System</button></th>
        <th scope="col" class="cl-c-needs"><button type="button" class="cl-sort" data-cl-sort="needs">Needs you</button></th>
        <th scope="col" class="cl-c-seen"><button type="button" class="cl-sort" data-cl-sort="seen">Last seen</button></th>
        <th scope="col" class="cl-c-action"><span class="cl-sr">Action</span></th>
      </tr></thead>
      <tbody id="cl-body">
        <?php foreach ($list as $item) agent_row($item['agent'], $item['view']); ?>
      </tbody>
    </table>
    <div class="cl-nomatch" id="cl-nomatch" hidden>
      <h3>No computers match</h3>
      <p>Clear the filter or try a client name.</p>
      <button type="button" class="btn-sm btn-ghost" id="cl-clear">Clear filter</button>
    </div>
  </div>
  <p class="cl-foot"><span id="cl-fresh" hidden>Status updates every 20 seconds.</span><span id="cl-stale" class="cl-stale" role="status" hidden>Status may be out of date. Milepost keeps trying to reach the server.</span></p>
<?php endif; ?>
</div>
<script src="assets/js/computers.js?v=<?= e(MP_ASSET_VER) ?>-cl4" defer></script>
<?php if (($user['role'] ?? '') === 'admin'): ?><script src="assets/script-runs.js?v=<?= e(MP_ASSET_VER) ?>-sr1" defer></script><?php endif; ?>
<?php layout_footer();
