<?php
/**
 * Milepost — Phase 2.4 slice: NOC dashboard (READ-ONLY).
 *
 * The fleet health board: KPI strip, fleet performance graph (the first fleet-level consumer of
 * the telemetry rollups), the worst-first actionable alert list (Phase 2.4 slice 3), per-client
 * health rollup, and the busiest devices right now. Everything links back to the existing pages
 * (Alerts, Updates, device, client).
 *
 * It GATHERS via the same readers the Work Queue / Dashboard use (fleet agents query + presence,
 * alerts_list, patch_fleet) and folds them through the PURE noc_snapshot()/noc_top_alerts()
 * (lib/noc.php). This page itself has NO POST handler, no form, and no mutation/execution/
 * activation control — its ONE action, acknowledging an alert, is a browser fetch to the
 * EXISTING, already-reviewed alerts_action.php endpoint (session + CSRF + audit live there).
 * The graph is drawn by the shared app.js chart (data-metric-history-src → noc_data.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/noc.php';
require_once __DIR__ . '/../lib/freshness.php';
require_once __DIR__ . '/../lib/noc_presentation.php';
require_once __DIR__ . '/../lib/capabilities.php';   // R3: capability coverage fold
require_once __DIR__ . '/../lib/snmp_network_alerts.php';
require_once __DIR__ . '/../lib/snmp_network_rules.php';
require_once __DIR__ . '/../lib/alert_workflow.php';
require_once __DIR__ . '/../lib/snmp_monitoring_gate_notice.php';

enforce_https();
$user = require_login();

// --- Gather (single-tenant fleet, same reads as the Dashboard / Work Queue). ---
$agents = [];
$agentsFailed = false;   // the read of this tenant's computers failed: say so, never "none added yet"
try {
    $agents = tenant_query(db(),
        'SELECT a.id, a.hostname, a.display_name, a.client_id, a.site, a.last_seen_at, a.heartbeat_secs, a.agent_version, c.name AS client_name
           FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE a.is_archived = 0 AND a.tenant_id = ?
          ORDER BY c.name IS NULL, c.name, a.hostname',
        [tenant_require(), tenant_require()]
    )->fetchAll();
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no devices"
catch (Throwable $e) { $agents = []; $agentsFailed = true; }

$ids  = array_map(static fn ($r) => (int)$r['id'], $agents);
$live = rt_enabled() ? rt_presence($ids, tenant_effective()) : [];
foreach ($agents as $i => $r) {
    $agents[$i]['_online'] = agent_is_online_with_presence($r, $live);
}

$patchOn    = patch_enabled();
$patchFleet = $patchOn ? patch_fleet() : [];
$alerts     = alerts_list('active', 500);
$networkAlertsReady = snmp_network_alerts_schema_available(db());
if ($networkAlertsReady) {
    foreach (snmp_network_alerts_list('active', 500) as $networkAlert) {
        $device = trim((string)($networkAlert['sys_name'] ?? ''));
        if ($device === '') $device = trim((string)($networkAlert['vendor'] ?? '') . ' ' . (string)($networkAlert['model'] ?? ''));
        if ($device === '') $device = 'network-device#' . (int)$networkAlert['device_id'];
        $alerts[] = [
            'id'=>(int)$networkAlert['id'],'agent_id'=>0,'resource_kind'=>'network_device',
            'resource_url'=>'network_integrations.php?id=' . (int)$networkAlert['client_id']
                . '#network-device-' . (int)$networkAlert['device_id'],
            'ack_action'=>'network_ack','device'=>$device,
            'severity'=>(string)$networkAlert['severity'],'status'=>(string)$networkAlert['status'],
            'message'=>(string)$networkAlert['message'],'opened_at'=>(string)$networkAlert['opened_at'],
            'client_id'=>(int)$networkAlert['client_id'],'client_name'=>(string)$networkAlert['client_name'],
            'site_name'=>(string)($networkAlert['site_name'] ?? ''),
        ];
    }
}
$networkRulesReady=snmp_network_rules_schema_available(db());
if($networkRulesReady){
    foreach(snmp_network_rule_alerts_list('active',500)as$ruleAlert){
        $device=trim((string)($ruleAlert['sys_name']??''));
        if($device==='')$device=trim((string)($ruleAlert['vendor']??'').' '.(string)($ruleAlert['model']??''));
        if($device==='')$device='network-device#'.(int)$ruleAlert['device_id'];
        $interface=trim((string)($ruleAlert['if_name']??''));if($interface==='')$interface=trim((string)($ruleAlert['if_alias']??''));
        if($interface==='')$interface='ifIndex '.(int)$ruleAlert['if_index'];
        $alerts[]=['id'=>(int)$ruleAlert['id'],'agent_id'=>0,'resource_kind'=>'network_interface',
            'resource_url'=>'network_integrations.php?id='.(int)$ruleAlert['client_id'].'#network-device-'.(int)$ruleAlert['device_id'],
            'ack_action'=>'network_rule_ack','device'=>$device.' / '.$interface,
            'severity'=>(string)$ruleAlert['severity'],'status'=>(string)$ruleAlert['status'],
            'message'=>(string)$ruleAlert['message'],'opened_at'=>(string)$ruleAlert['opened_at'],
            'client_id'=>(int)$ruleAlert['client_id'],'client_name'=>(string)$ruleAlert['client_name'],
            'site_name'=>(string)($ruleAlert['site_name']??'')];
    }
}
$workflowReady = alert_workflow_schema_available(db());
$alerts = alert_workflow_attach($alerts, db(), time());
$workflowUsers = $workflowReady ? alert_workflow_users(db()) : [];

$snap = noc_snapshot($agents, $alerts, $patchFleet, $patchOn);
$k = $snap['kpis'];

// Phase 2.4 slice 3: the actionable alert list (pure fold; Acknowledge delegates to the existing
// reviewed alerts_action.php endpoint — this page still has no POST handler of its own).
$topAlerts = noc_top_alerts($alerts, time(), 10);

// Fleet agent-version picture (Phase 1.3 visibility; read-only — supports the future gated rollout).
$au   = cfg('agent_update', []);
$vers = noc_version_snapshot($agents, (string)($au['target_version'] ?? ''));

// Agent capability coverage (Phase 6 readiness R3; read-only). Tolerant gather: pre-migration the
// capabilities_json column is absent — the card then says "not ready" instead of guessing, and the
// page never 500s over a deploy-order slip.
$caps = null;
try {
    // T-SR: capability coverage must read only this tenant's agents.
    // agents is an inheriting table (R3), not in the closed world, so the predicate is explicit.
    $capStmt = db()->prepare(
        'SELECT id, os_name, agent_version, capabilities_json FROM agents WHERE is_archived = 0 AND tenant_id = ?'
    );
    $capStmt->execute([tenant_require()]);
    $capRows = $capStmt->fetchAll();
    $caps = noc_capability_snapshot($capRows);
} catch (Throwable $e) { $caps = null; }

// Busiest devices right now: newest CPU/Memory sample per device in the last 15 minutes.
$busiest = [];
try {
    $bs = db()->prepare(
        'SELECT s.agent_id, s.metric_key, s.value
           FROM agent_metric_samples s
           JOIN (SELECT agent_id, metric_key, MAX(sampled_at) AS ms
                   FROM agent_metric_samples
                  WHERE sampled_at >= ? AND metric_key IN (?,?)
               GROUP BY agent_id, metric_key) m
             ON m.agent_id = s.agent_id AND m.metric_key = s.metric_key AND m.ms = s.sampled_at'
    );
    $bs->execute([gmdate('Y-m-d H:i:s', time() - 900), 'cpu', 'mem']);
    $byAgent = [];
    foreach ($bs->fetchAll() as $r) {
        $byAgent[(int)$r['agent_id']][(string)$r['metric_key']] = (float)$r['value'];
    }
    $agentsById = [];
    foreach ($agents as $a) $agentsById[(int)$a['id']] = $a;
    foreach ($byAgent as $aid => $vals) {
        if (!isset($agentsById[$aid])) continue;   // archived or unknown — not on the board
        $busiest[] = [
            'id'     => $aid,
            'device' => (string)($agentsById[$aid]['display_name'] ?: $agentsById[$aid]['hostname']),
            'client' => (string)($agentsById[$aid]['client_name'] ?? ''),
            'cpu'    => $vals['cpu'] ?? null,
            'mem'    => $vals['mem'] ?? null,
        ];
    }
    usort($busiest, static fn ($a, $b) => ($b['cpu'] ?? -1) <=> ($a['cpu'] ?? -1));
    $busiest = array_slice($busiest, 0, 8);
} catch (Throwable $e) { $busiest = []; }

$healthTag = ['critical' => 'tag-sev-critical', 'warning' => 'tag-sev-warning', 'ok' => 'tag-done'];

/** A capability's name without the build-phase tag it carries in the catalogue ("(6.1a)", "(7.3)", "(2D)"). */
$capabilityLabel = static function (string $label): string {
    $planned = preg_match('/\((?:\d+\.[\dx]+[a-z]?|\d[A-Z]), planned\)\s*$/', $label) === 1;
    $plain = rtrim((string)preg_replace('/\s*\((?:\d+\.[\dx]+[a-z]?|\d[A-Z])(?:, planned)?\)\s*$/', '', $label));
    return $planned ? $plain . ' (planned)' : $plain;
};

layout_header('Health board', $user);
?>
<link rel="stylesheet" href="assets/css/noc.css?v=<?= e(MP_ASSET_VER) ?>-noc3">
<div class="noc-page" data-csrf="<?= e(csrf_token()) ?>">
<?php mp_page_head('Health board', [
    'summary' => 'Client health and the computers that need attention. Refreshes every minute while the board is idle. Pauses while you use controls, read expanded details or change the chart view.',
    'actions' => function (): void { ?>
  <div class="noc-refresh-controls"><span id="noc-refresh-status" class="muted small" role="status" hidden>Auto-refresh paused.</span> <button type="button" class="btn-sm btn-ghost" id="noc-refresh">Refresh</button></div>
<?php }]); ?>
<?= mp_tabs('Health board', mp_tab_family('health', $user), 'noc.php') ?>
<?php render_noc_number_tiles($k); ?>
<p class="muted small">On this board a technician can say “I'm on it”, assign an alert, and pause its notifications for an hour. Pausing never hides or resolves the alert, and every action is audited.</p>
<?php // What the board is based on, and its one honest limit, said once here in place of a caveat on every
      // empty section: its readers return an empty list when a report does not load, so empty is not proof. ?>
<?php mp_fresh_line('', 'An empty section can also mean a report did not load: this board cannot tell the two apart.'); ?>
<?php if (!$workflowReady): ?><div class="alert">Alert assignment and muting are waiting for the Smarter Alerts database foundation; alert detection and “I'm on it” still work.</div><?php endif; ?>
<?php if (!$networkAlertsReady || !$networkRulesReady): ?><div class="alert">One or more network alert readers are not ready yet; computer health below is still current.</div><?php endif; ?>
<?php render_snmp_monitoring_gate_notice(snmp_monitoring_gate_notice($user, tenant_require())); ?>

<?php if ($agentsFailed): ?>
  <?php // This one the board does know: the list of computers did not load. An empty board is then not
        // "nothing added yet" and not "nothing wrong", and it says neither. ?>
  <?php mp_fresh_problem('noc.php', "Couldn't read computers", "The list of computers didn't load, so this board can't show them or count them."); ?>
<?php elseif ($snap['empty']): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No computers to show.</div>
    <div class="mp-panel-sub muted">Computers appear here once they are added and have reported. <a href="deploy.php">Add computers</a></div>
  </div>
<?php endif; ?>

<section class="card noc-clients">
  <h3>Clients</h3>
  <table class="grid mini">
    <thead><tr><th>Health</th><th>Client</th><th>Computers</th><th>Offline</th><th>Alerts</th><?php if ($k['patch_enabled']): ?><th>Updates</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($snap['clients'] as $c): ?>
      <tr>
        <td><span class="tag <?= e($healthTag[$c['health']] ?? 'tag') ?>"><?= e(ucfirst($c['health'])) ?></span></td>
        <td><?php if ($c['client_id'] !== null): ?><a href="client.php?id=<?= (int)$c['client_id'] ?>"><?= e($c['name']) ?></a> <a class="muted small" href="client_report.php?id=<?= (int)$c['client_id'] ?>" title="Executive report (read-only)">report</a><?php if (!empty(cfg('compliance', [])['enabled'])): ?> <a class="muted small" href="compliance_pack.php?id=<?= (int)$c['client_id'] ?>" title="Compliance evidence pack (read-only, internal)">compliance</a><?php endif; ?><?php else: ?><?= e($c['name']) ?><?php endif; ?></td>
        <td class="muted small"><?= (int)$c['online'] ?>/<?= (int)$c['devices'] ?> online</td>
        <td class="muted small"><?= $c['offline'] > 0 ? (int)$c['offline'] : '—' ?></td>
        <td class="muted small"><?php
            $bits = [];
            if ($c['alerts_critical'] > 0) $bits[] = (int)$c['alerts_critical'] . ' critical';
            if ($c['alerts_warning'] > 0)  $bits[] = (int)$c['alerts_warning'] . ' warning';
            echo $bits ? e(implode(', ', $bits)) : '—';
        ?></td>
        <?php if ($k['patch_enabled']): ?>
        <td class="muted small"><?php
            $bits = [];
            if ($c['patch_critical'] > 0)  $bits[] = (int)$c['patch_critical'] . ' critical';
            if ($c['patch_pending'] > 0)   $bits[] = (int)$c['patch_pending'] . ' pending';
            if ($c['reboot_pending'] > 0)  $bits[] = (int)$c['reboot_pending'] . ' reboot';
            echo $bits ? e(implode(', ', $bits)) : '—';
        ?></td>
        <?php endif; ?>
      </tr>
      <?php // Per-site drill-down: shown when the client spans more than one site (or a named one).
            $showSites = count($c['sites']) > 1 || ($c['sites'] !== [] && $c['sites'][0]['site'] !== '(no site)');
            if ($showSites): foreach ($c['sites'] as $s): ?>
      <tr class="muted">
        <td><span class="tag <?= e($healthTag[$s['health']] ?? 'tag') ?>"><?= e(ucfirst($s['health'])) ?></span></td>
        <td class="muted small" style="padding-left:26px">↳ <?= e($s['site']) ?></td>
        <td class="muted small"><?= (int)$s['online'] ?>/<?= (int)$s['devices'] ?> online</td>
        <td class="muted small"><?= $s['offline'] > 0 ? (int)$s['offline'] : '—' ?></td>
        <td class="muted small"><?php
            $bits = [];
            if ($s['alerts_critical'] > 0) $bits[] = (int)$s['alerts_critical'] . ' critical';
            if ($s['alerts_warning'] > 0)  $bits[] = (int)$s['alerts_warning'] . ' warning';
            echo $bits ? e(implode(', ', $bits)) : '—';
        ?></td>
        <?php if ($k['patch_enabled']): ?>
        <td class="muted small"><?php
            $bits = [];
            if ($s['patch_critical'] > 0)  $bits[] = (int)$s['patch_critical'] . ' critical';
            if ($s['patch_pending'] > 0)   $bits[] = (int)$s['patch_pending'] . ' pending';
            if ($s['reboot_pending'] > 0)  $bits[] = (int)$s['reboot_pending'] . ' reboot';
            echo $bits ? e(implode(', ', $bits)) : '—';
        ?></td>
        <?php endif; ?>
      </tr>
      <?php endforeach; endif; ?>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h3>Open alerts <span class="muted small">(worst first<?= $topAlerts['truncated'] ? ', showing ' . count($topAlerts['rows']) . ' of ' . (int)$topAlerts['total'] : '' ?>)</span></h3>
  <?php if ($topAlerts['rows'] === []): ?>
    <p class="muted small">No open alerts. Full history is on <a href="alerts.php">Alerts</a>.</p>
  <?php else: ?>
  <table class="grid mini noc-alerts">
    <thead><tr><th>Priority</th><th>Computer or network equipment</th><th>What needs a look</th><th>Opened</th><th>Assigned</th><th aria-label="Actions"></th></tr></thead>
    <tbody>
    <?php $sevTag = ['critical' => 'tag-sev-critical', 'warning' => 'tag-sev-warning', 'info' => 'tag'];
          $sevWords = ['critical' => 'Urgent', 'warning' => 'Can wait', 'info' => 'For information'];   // the Alerts page's words
          foreach ($topAlerts['rows'] as $al): ?>
      <tr>
        <td class="na-severity"><span class="tag <?= e($sevTag[$al['severity']] ?? 'tag') ?>"><?= e($sevWords[$al['severity']] ?? 'For information') ?></span></td>
        <td class="na-device"><a href="<?= e($al['resource_url']) ?>"><?= e($al['device']) ?></a></td>
        <td class="na-condition">
          <div class="noc-alert-title"><?= e($al['title']) ?></div>
          <div class="muted noc-alert-summary"><?= e($al['summary']) ?></div>
          <?php if ($al['message'] !== ''): ?><details class="noc-alert-evidence"><summary>Reported detail</summary><p class="muted small"><?= e($al['message']) ?></p></details><?php endif; ?>
        </td>
        <td class="muted small na-age" data-label="Opened"><?= e($al['age_label']) ?></td>
        <td class="muted small na-owner">
          <?php if ($workflowReady): ?><select data-owner data-source="<?= e($al['workflow_source']) ?>" data-id="<?= (int)$al['id'] ?>"><option value="0">Unassigned</option><?php foreach($workflowUsers as $wu): ?><option value="<?= (int)$wu['id'] ?>"<?= (int)($al['assigned_user_id']??0)===(int)$wu['id']?' selected':'' ?>><?= e($wu['name']) ?></option><?php endforeach; ?></select><?php else: ?>—<?php endif; ?>
        </td>
        <td class="muted small na-actions">
          <?php if ($al['status'] === 'open'): ?>
            <button type="button" class="btn-sm btn-ghost" data-ack="<?= (int)$al['id'] ?>" data-ack-action="<?= e($al['ack_action']) ?>">I'm on it</button>
          <?php else: ?>
            <span class="noc-reviewed">Being reviewed</span>
          <?php endif; ?>
          <?php if ($workflowReady): ?>
            <?php if (!empty($al['is_muted'])): ?><button type="button" class="btn-sm btn-ghost" data-mute="0" data-source="<?= e($al['workflow_source']) ?>" data-id="<?= (int)$al['id'] ?>">Resume notifications</button>
            <?php else: ?><button type="button" class="btn-sm btn-ghost" data-mute="60" data-source="<?= e($al['workflow_source']) ?>" data-id="<?= (int)$al['id'] ?>">Pause for 1 hour</button><?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small">“I'm on it” here uses the same reviewed action (and audit trail) as the <a href="alerts.php">Alerts</a> page; “Mark resolved” and rule changes stay there.</p>
  <?php endif; ?>
</section>

<section class="card mp-chart-card" data-metric-history="0" data-metric-history-src="noc_data.php">
  <h3>Fleet performance
    <span class="mp-range" role="group" aria-label="Time range">
      <button type="button" data-range="6h" aria-pressed="false">6h</button>
      <button type="button" data-range="24h" class="active" aria-pressed="true">24h</button>
      <button type="button" data-range="7d" aria-pressed="false">7d</button>
      <button type="button" data-range="30d" aria-pressed="false">30d</button>
      <button type="button" data-range="90d" aria-pressed="false">90d</button>
    </span>
  </h3>
  <div class="mp-legend" data-chart-legend></div>
  <div class="mp-chart" data-chart-canvas></div>
  <div class="mp-extras" data-chart-extras hidden></div>
  <p class="muted small mp-chart-empty" data-chart-empty hidden>No performance history yet. Readings arrive about once a minute while computers are online.</p>
</section>

<section class="card noc-busiest">
  <h3>Busiest right now <span class="muted small">(last 15 min)</span></h3>
  <?php if ($busiest === []): ?>
    <p class="muted small">No recent samples. Computers may be offline, or performance readings may be turned off.</p>
  <?php else: ?>
  <table class="grid mini">
    <thead><tr><th>Computer</th><th>Client</th><th>CPU</th><th>Memory</th></tr></thead>
    <tbody>
    <?php foreach ($busiest as $b): ?>
      <tr>
        <td><a href="agent.php?id=<?= (int)$b['id'] ?>"><?= e($b['device']) ?></a></td>
        <td class="muted small"><?= e($b['client'] !== '' ? $b['client'] : '—') ?></td>
        <td class="muted small"><?= $b['cpu'] !== null ? e(number_format($b['cpu'], 0) . '%') : '—' ?></td>
        <td class="muted small"><?= $b['mem'] !== null ? e(number_format($b['mem'], 0) . '%') : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<details class="card noc-agent-details">
  <summary>Agent details</summary>
<section class="card noc-versions">
  <h3>Agent versions</h3>
  <?php if ($vers['versions'] === [] && $vers['unknown'] === 0): ?>
    <p class="muted small">No computers to report.</p>
  <?php else: ?>
  <table class="grid mini">
    <thead><tr><th>Milepost agent</th><th>Computers</th></tr></thead>
    <tbody>
    <?php foreach ($vers['versions'] as $v => $n): ?>
      <tr><td><?= e((string)$v) ?></td><td class="muted small"><?= (int)$n ?></td></tr>
    <?php endforeach; ?>
    <?php if ($vers['unknown'] > 0): ?>
      <tr><td class="muted small">(not reported)</td><td class="muted small"><?= (int)$vers['unknown'] ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <?php if ($vers['target'] !== ''): ?>
    <p class="muted small">Auto-update target <b><?= e($vers['target']) ?></b>:
      <?= (int)$vers['below_target'] ?> <?= (int)$vers['below_target'] === 1 ? 'computer is' : 'computers are' ?> below it<?= $vers['unknown'] > 0 ? ' (computers with no reported version are not counted)' : '' ?>.
      Rollout remains gated — see the Authenticode wider-rollout gate.</p>
  <?php else: ?>
    <p class="muted small">No version is set for automatic agent updates, so this card only reports. Rollout stays gated.</p>
  <?php endif; ?>
  <?php endif; ?>
</section>

<section class="card noc-caps">
  <h3>Agent capabilities</h3>
  <p class="muted small">What each computer reports it can do, carried on its own heartbeat. Read-only — visibility is not authorization.</p>
  <?php if ($caps === null): ?>
    <p class="muted small">Capability storage is not ready yet — this card cannot tell "not ready" from "nothing reported", so it says so instead of guessing.</p>
  <?php elseif ($caps['agents_total'] === 0): ?>
    <p class="muted small">No computers to report.</p>
  <?php else: ?>
  <table class="grid mini">
    <thead><tr><th>Capability</th><th>Platforms</th><th>Advertised</th><th>Not reported</th><th>Below min version</th></tr></thead>
    <tbody>
    <?php foreach ($caps['rows'] as $row): ?>
      <tr>
        <td><?= e($capabilityLabel((string)$row['label'])) ?></td>
        <td class="muted small"><?= e(implode('/', $row['platforms'])) ?></td>
        <td class="muted small"><?= (int)$row['advertised'] ?></td>
        <td class="muted small"><?= (int)$row['not_reported'] ?></td>
        <td class="muted small"><?= $row['min_version'] === null ? '—' : (int)$row['below_min'] . ' below ' . e($row['min_version']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small">
    <?= (int)$caps['agents_reporting'] ?> of <?= (int)$caps['agents_total'] ?> computers report a capability set — the rest run an agent that predates reporting (an empty set cannot tell "too old" from "not yet upgraded").
    "Below min version" counts only capabilities with a recorded minimum (a — means none is recorded); computers with no reported version are never counted as below.
    A capability with 0 advertised is shown, not hidden: a planned sensor that no computer reports yet still has its row.
  </p>
  <?php endif; ?>
</section>
</details>

</div>
<script>
window.mpNocBindActions = function (root, token) {
  // Phase 2.4 slice 3 — acknowledge from the board. The mutation happens in the EXISTING,
  // already-reviewed alerts_action.php (session + CSRF + audit there). This page only sends the
  // same request the Alerts page sends; on success the row flips to "acked" via textContent.
  const CSRF = token;
  const actionStarted = () => { root.dataset.actionGeneration = String(Number(root.dataset.actionGeneration || 0) + 1); };
  async function workflowPost(params) {
    params.csrf = CSRF;
    try {
      const r = await fetch('alerts_action.php', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:new URLSearchParams(params) });
      return await r.json().catch(() => ({ok:false}));
    } catch (e) { return {ok:false}; }
  }
  root.querySelectorAll('[data-owner]').forEach((select) => {
    let savedOwner = select.value;
    select.addEventListener('change', async () => {
      actionStarted();
      select.disabled = true;
      const result = await workflowPost({action:'workflow_assign', source:select.dataset.source, id:select.dataset.id, assignee_id:select.value});
      if (!result.ok) { select.value = savedOwner; select.dataset.failed = 'true'; select.disabled = false; window.mpToast('Assignment failed. Try again'); return; }
      savedOwner = select.value; delete select.dataset.failed;
      window.mpToast('Assignment saved'); select.disabled = false;
    });
  });
  root.querySelectorAll('[data-mute]').forEach((button) => {
    button.addEventListener('click', async () => {
      actionStarted();
      button.disabled = true;
      const result = await workflowPost({action:'workflow_mute', source:button.dataset.source, id:button.dataset.id, minutes:button.dataset.mute});
      if (!result.ok) { button.dataset.failed = 'true'; button.textContent = 'Try again'; window.mpToast('Mute change failed'); button.disabled = false; return; }
      delete button.dataset.failed;
      window.mpToast(button.dataset.mute === '0' ? 'Notifications resumed' : 'Notifications paused for 1 hour'); location.reload();
    });
  });
  root.querySelectorAll('[data-ack]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      actionStarted();
      btn.disabled = true;
      let ok = false;
      try {
        const r = await fetch('alerts_action.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: new URLSearchParams({ action: btn.dataset.ackAction || 'ack', id: btn.dataset.ack, csrf: CSRF })
        });
        ok = (await r.json().catch(() => ({ ok: false }))).ok === true;
      } catch (e) { ok = false; }
      if (ok) {
        const cell = btn.parentElement;
        btn.remove();
        const s = document.createElement('span');
        s.className = 'noc-reviewed';
        s.textContent = 'Being reviewed';
        cell.appendChild(s);
      } else {
        btn.disabled = false;
        btn.dataset.failed = 'true';
        btn.textContent = 'Try again';
      }
    });
  });
};
window.mpNocBindActions(document.querySelector('.noc-page'), document.querySelector('.noc-page').dataset.csrf);
</script>
<script src="assets/js/noc_refresh.js?v=<?= e(MP_ASSET_VER) ?>-noc3" defer></script>
<?php layout_footer();
