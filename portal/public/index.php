<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();
$user = require_login();

// Automatically provisioned MSP owners resume the fact-based setup checklist until one computer
// has checked in. House/manual tenants are untouched, and technicians are never trapped here.
$onboarding = mp_onboarding_snapshot(db(), tenant_require());
$onboardingPresentation = mp_onboarding_tutorial_default_state();
if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']) {
    $onboardingPresentation = mp_onboarding_presentation(db(), tenant_require(), (int)($user['id'] ?? 0));
}
if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']
    && $onboardingPresentation['status'] === 'active') {
    header('Location: onboarding.php');
    exit;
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

$total = count($rows); $online = 0;
foreach ($rows as $r) if (row_online($r, $live)) $online++;

// Group: client -> site -> [agents]. Precompute _online onto each row so agent_row()
// can read it without changing its signature.
$patchFleet = patch_fleet();   // Phase 3: agent_id => latest patch status (empty if feature off / no scans)
$patchActive = !empty($patchFleet);   // some device reported patch data → the feature is on (blank ≠ "healthy")
$needAttn = 0;                 // non-archived devices with critical updates pending (counted from data already loaded)
$groups = [];
foreach ($rows as $r) {
    $r['_online'] = row_online($r, $live);
    $r['_patch']  = $patchFleet[(int)$r['id']] ?? null;
    $r['_patchActive'] = $patchActive;
    $r['_remote_receipt'] = $remoteReceipts[(int)$r['id']] ?? null;
    if ($r['_patch'] && (int)$r['_patch']['critical_count'] > 0) $needAttn++;
    $cn = $r['client_name'] ?? 'Not linked to a client yet';
    $site = (string)($r['site'] ?? '');
    if (!isset($groups[$cn])) $groups[$cn] = ['online' => 0, 'total' => 0, 'sites' => []];
    $groups[$cn]['sites'][$site][] = $r;
    $groups[$cn]['total']++;
    if ($r['_online']) $groups[$cn]['online']++;
}
$offline = $total - $online;

/** Render one agent row (shared markup so live-refresh JS can target it). */
function agent_row(array $r): void {
    $on = $r['_online'] ?? agent_is_online($r); ?>
    <tr>
      <td><span class="dot <?= $on ? 'dot-on' : 'dot-off' ?>"></span></td>
      <td><a href="agent.php?id=<?= (int)$r['id'] ?>"><?= e($r['display_name'] ?: $r['hostname']) ?></a><?php
        // Phase 6.1c: measured ISOLATED tag (agents.isolated via SELECT a.*; absent pre-migration
        // => no tag — never derived from job history). Tooltip detail lives on the device page.
        if ((int)($r['isolated'] ?? 0) === 1) {
            echo ' <span class="tag tag-sev-critical" title="Network quarantined — everything except 8 West management access is blocked.">ISOLATED</span>';
        }
        $p = $r['_patch'] ?? null;
        if ($p !== null || !empty($r['_patchActive'])) {
            echo ' ';
            render_agent_patch_state($p, !empty($r['_patchActive']), true, false);
        }
      ?></td>
      <td><?= e($r['last_user'] ?: '—') ?></td>
      <td class="muted cell-lastseen"><?= e(time_ago($r['last_seen_at'])) ?></td>
      <td><?php render_agent_operator_action($r, $on); ?></td>
    </tr>
<?php }

layout_header('Dashboard', $user);
?>
<div class="page-head">
  <h2>Dashboard</h2>
</div>
<p class="page-sub">Every computer you manage, and whether it needs attention.</p>
<?php if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']
    && in_array($onboardingPresentation['status'], ['paused', 'skipped'], true)): ?>
<div class="mp-next" data-mp-onboarding-reminder>
  <div class="mp-next-body">
    <span class="mp-next-label">Finish setting up Milepost</span>
    <span class="mp-next-text">Westy can walk you through adding your first computer whenever you are ready.</span>
  </div>
  <a class="btn-sm btn-primary" href="onboarding.php?tour=1">Continue setup</a>
</div>
<?php endif; ?>
<div class="mp-cards">
  <div class="mp-stat" title="Online — checked in within the last few minutes">
    <span class="mp-stat-label">Online</span>
    <span class="mp-stat-val"><?= (int)$online ?></span>
  </div>
  <div class="mp-stat" title="Offline — hasn't checked in recently (may be powered off)">
    <span class="mp-stat-label">Offline</span>
    <span class="mp-stat-val"><?= (int)$offline ?></span>
  </div>
  <div class="mp-stat" title="Total computers you manage">
    <span class="mp-stat-label">Total computers</span>
    <span class="mp-stat-val"><?= (int)$total ?></span>
  </div>
  <div class="mp-stat" title="Open alerts — issues that haven't been acknowledged or resolved yet">
    <span class="mp-stat-label">Open alerts</span>
    <span class="mp-stat-val"><a href="alerts.php"><?= alerts_open_count() ?></a></span>
  </div>
</div>

<?php if ($total === 0): ?>
  <div class="empty">
    <p>No computers enrolled yet.</p>
    <p>Go to <a href="deploy.php">Deploy Agent</a>, create a deployment for a client, and send or scan
       the download link on the computer you're setting up.</p>
  </div>
<?php else: ?>
  <?php if ($offline === 0 && $needAttn === 0): ?>
    <div class="mp-panel is-ok">
      <div class="mp-panel-title">Everything looks good</div>
      <div class="mp-panel-sub">All <?= (int)$total ?> computers are online.</div>
    </div>
  <?php else: ?>
    <div class="mp-panel <?= $needAttn > 0 ? 'is-bad' : 'is-warn' ?>">
      <div class="mp-panel-title"><?= (int)$online ?> of <?= (int)$total ?> computers online</div>
      <div class="mp-panel-sub"><?php
        $bits = [];
        if ($offline > 0)  $bits[] = (int)$offline . ' offline';
        if ($needAttn > 0) $bits[] = (int)$needAttn . ' with critical updates pending';
        echo e(implode(' · ', $bits)) . '.';
      ?></div>
    </div>
    <?php if ($needAttn > 0): ?>
    <div class="mp-next">
      <div class="mp-next-body">
        <span class="mp-next-label">Recommended next step</span>
        <span class="mp-next-text"><?= (int)$needAttn ?> computer<?= $needAttn === 1 ? '' : 's' ?> need critical updates — review and install them.</span>
      </div>
      <a class="btn-sm btn-primary" href="patches.php">Go to Updates</a>
    </div>
    <?php endif; ?>
  <?php endif; ?>
<?php
  $colspan = 5;
  foreach ($groups as $clientName => $g):
    $pct = $g['total'] > 0 ? (int)round($g['online'] * 100 / $g['total']) : 0; ?>
  <section class="card folder" data-poll="1">
    <details open>
      <summary>
        <span class="folder-ico"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13c0 1.1.9 2 2 2Z"/></svg></span>
        <span class="folder-name"><?= e($clientName) ?></span>
        <span class="folder-stats">
          <span class="pill pill-on"><b><?= $g['online'] ?></b> online</span>
          <span class="pill"><b><?= $g['total'] ?></b> total</span>
        </span>
        <div class="folder-bar" aria-hidden="true"><div class="folder-bar-fill" style="width:<?= $pct ?>%"></div></div>
      </summary>
      <?php foreach ($g['sites'] as $site => $agents): ?>
        <?php if ($site !== ''): ?><h4 class="site-head"><?= e($site) ?></h4><?php endif; ?>
        <table class="grid agents-grid">
          <thead><tr><th></th><th>Computer</th><th>User</th><th>Last seen</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($agents as $r) agent_row($r); ?>
          </tbody>
        </table>
      <?php endforeach; ?>
    </details>
  </section>
<?php endforeach; ?>
<p class="muted small">Status refreshes automatically every 20 seconds.</p>
<?php endif; ?>
<?php layout_footer();
