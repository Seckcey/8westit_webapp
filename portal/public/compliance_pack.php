<?php
/**
 * Milepost — Phase 6.3 slice 2 (6.3b): per-client compliance evidence pack (READ-ONLY, ADMIN).
 *
 * Maps existing Milepost telemetry and audit records to a fixed catalog of control areas, filtered
 * and labelled by one of four frameworks (HIPAA / SOC 2 / PCI DSS / CMMC). This is evidence FOR A
 * HUMAN REVIEWER — never a pass/fail verdict, never a compliance claim, never a certification. Every
 * control area in the catalog renders, always, whether or not Milepost has anything to show for it;
 * see lib/compliance.php's compliance_control_areas() for the no-silent-drop invariant this page
 * must preserve.
 *
 * Kill switch: 'compliance' => ['enabled' => false] in config.php — DEFAULT OFF. The switch is
 * checked FIRST, before any database access, and off renders the same neutral 404 as an unknown or
 * archived client. PCI and CMMC are fail-closed unsourced frameworks (compliance_frameworks()):
 * selecting either renders no control mapping at all, only the framework's source_note.
 *
 * Admin-only (session-page-admin): this page embeds audit-derived evidence and produces a
 * framework-labelled document, both of which carry consequences beyond a technician's normal view.
 * Techs keep client_report.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/capabilities.php';
require_once __DIR__ . '/../lib/vuln.php';
require_once __DIR__ . '/../lib/compliance.php';

enforce_https();
$user = require_admin();

/** Neutral 404 — identical output for an invalid id, an unknown/archived client, and the switch off. */
function pack_unavailable(array $user): void
{
    http_response_code(404);
    layout_header('Compliance pack unavailable', $user, false);
    echo '<div class="mp-panel is-info"><div class="mp-panel-title">This compliance pack is unavailable.</div>'
       . '<div class="mp-panel-sub muted">Check the link or return to the full Milepost dashboard.</div></div>';
    layout_footer();
    exit;
}

// Kill switch — checked BEFORE any DB access. cfg() REQUIRES a key: never call cfg() with zero args.
if (!(cfg('compliance', [])['enabled'] ?? false)) {
    pack_unavailable($user);
}

$clientId = client_dashboard_positive_id($_GET['id'] ?? null);
if ($clientId === null) pack_unavailable($user);

$client = client_dashboard_find_client(db(), $clientId);
if ($client === null) pack_unavailable($user);

$frameworks = compliance_frameworks();
$framework = null;
if (isset($_GET['framework'])) {
    $fwq = (string)$_GET['framework'];
    if (array_key_exists($fwq, $frameworks)) $framework = $fwq;
}

$days = 30;
if (isset($_GET['range'])) {
    $rq = (string)$_GET['range'];
    if ($rq === '30' || $rq === '90') $days = (int)$rq;
}

$now = time();
$fromUtc = gmdate('Y-m-d H:i:s', $now - $days * 86400);

layout_header('Compliance pack · ' . (string)$client['name'], $user, false);
?>
<style media="print">
  .topbar, .foot, .no-print { display: none !important; }
  body { background: #fff; }
  .card { break-inside: avoid; }
</style>
<div class="page-head">
  <h2><?= e((string)$client['name']) ?> — Compliance evidence pack</h2>
  <div class="stat-pills no-print">
    <?php foreach ($frameworks as $fwKey => $fwMeta): ?>
      <?php if ($fwKey === $framework): ?>
        <span class="pill"><b><?= e((string)$fwMeta['name']) ?></b></span>
      <?php else: ?>
        <a class="pill" href="compliance_pack.php?id=<?= (int)$clientId ?>&amp;framework=<?= e($fwKey) ?>&amp;range=<?= (int)$days ?>"><?= e((string)$fwMeta['name']) ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($framework !== null): ?>
      <?php foreach ([30 => '30 days', 90 => '90 days'] as $d => $label): ?>
        <?php if ($d === $days): ?>
          <span class="pill"><b><?= e($label) ?></b></span>
        <?php else: ?>
          <a class="pill" href="compliance_pack.php?id=<?= (int)$clientId ?>&amp;framework=<?= e((string)$framework) ?>&amp;range=<?= (int)$d ?>"><?= e($label) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
      <a class="pill" href="compliance_export.php?id=<?= (int)$clientId ?>&amp;framework=<?= e((string)$framework) ?>&amp;range=<?= (int)$days ?>">Export CSV</a>
      <button type="button" class="pill" id="mp-print-btn">Print / PDF</button>
    <?php endif; ?>
    <a class="pill" href="client_report.php?id=<?= (int)$clientId ?>">Client report</a>
    <a class="pill" href="client.php?id=<?= (int)$clientId ?>">Live board</a>
  </div>
</div>

<?php if ($framework === null): ?>
  <p class="page-sub">Pick a framework to generate an evidence pack.</p>
  <div class="mp-panel is-info">
    <div class="mp-panel-title"><?= e(compliance_evidence_label()) ?></div>
    <div class="mp-panel-sub">This pack is evidence for a human reviewer. It is not a compliance assessment, not an
      audit, and never a certification.</div>
  </div>
<?php else:
  $fwMeta = $frameworks[$framework];
  $sourced = ($fwMeta['sourced'] ?? false) === true;
?>
<p class="page-sub"><?= e((string)$fwMeta['name']) ?> · last <?= (int)$days ?> days · generated
  <?= e(gmdate('Y-m-d H:i', $now)) ?> UTC · Milepost by 8 West IT</p>

<div class="mp-panel is-info">
  <div class="mp-panel-title"><?= e(compliance_evidence_label()) ?></div>
  <div class="mp-panel-sub">
    This pack is evidence for a human reviewer. It is not a compliance assessment, not an audit, and never a
    certification. An empty pack cannot tell those apart, and is never proof of compliance. Unavailable is
    not the same as compliant. Not evidenced by Milepost means this system collects no signal for it. It does
    not mean the control is absent, and it does not mean the control is in place. Telemetry coverage is
    rollup presence, not uptime.
  </div>
</div>

<?php if (!$sourced): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No control mapping for <?= e((string)$fwMeta['name']) ?>.</div>
    <div class="mp-panel-sub"><?= e((string)$fwMeta['source_note']) ?> The control mapping for this framework has
      not been sourced. Milepost shows no mapping rather than an unverified one.</div>
  </div>
<?php else:

// --- Gather (every read individually try/catch -> [] so one failure cannot blank the page). ---
$agents = [];
try {
    $st = db()->prepare(
        'SELECT id, hostname, display_name, site, os_name, agent_version, last_seen_at,
                heartbeat_secs, capabilities_json, isolated
           FROM agents WHERE client_id = ? AND is_archived = 0 ORDER BY hostname'
    );
    $st->execute([$clientId]);
    $agents = $st->fetchAll();
} catch (Throwable $e) { $agents = []; }

$ids = array_map(static fn ($r) => (int)$r['id'], $agents);
$live = rt_enabled() ? rt_presence($ids) : [];
foreach ($agents as $i => $r) $agents[$i]['_online'] = agent_is_online_with_presence($r, $live);

$alerts = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare(
            "SELECT agent_id, severity, status, rule_key, opened_at, resolved_at
               FROM alerts WHERE agent_id IN ($ph) AND opened_at >= ?"
        );
        $st->execute([...$ids, $fromUtc]);
        $alerts = $st->fetchAll();
    } catch (Throwable $e) { $alerts = []; }
}

$alertDeliveries = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare(
            "SELECT ad.status FROM alert_deliveries ad JOIN alerts a ON a.id = ad.alert_id
              WHERE a.agent_id IN ($ph) AND ad.created_at >= ?"
        );
        $st->execute([...$ids, $fromUtc]);
        $alertDeliveries = $st->fetchAll();
    } catch (Throwable $e) { $alertDeliveries = []; }
}

$covRows = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        /* bucket MUST be the enum value 'hour' and the metric key 'cpu' — the canonical literals the
           telemetry resolver, noc_data.php and metrics_history.php use (guard-pinned). */
        $st = db()->prepare(
            "SELECT agent_id, COUNT(DISTINCT bucket_at) AS hours
               FROM agent_metric_rollup
              WHERE bucket = 'hour' AND metric_key = 'cpu' AND agent_id IN ($ph) AND bucket_at >= ?
           GROUP BY agent_id"
        );
        $st->execute([...$ids, $fromUtc]);
        $covRows = $st->fetchAll();
    } catch (Throwable $e) { $covRows = []; }
}
$telemetryCoverageSeen = $covRows !== [];

$patchFleet = patch_enabled() ? patch_fleet($clientId) : [];

$sensorMetricToSignal = [
    'av_rtp_enabled' => 'av_rtp',
    'av_signature_age_days' => 'av_sig_age',
    'av_tamper_protected' => 'av_tamper',
    'rw_canary_tripped' => 'rw_canary',
    'rw_canary_count' => 'rw_canary',
    'rw_write_velocity' => 'rw_velocity',
    'usb_storage_present' => 'usb_storage',
    'agent_update_stalled' => 'update_stalled',
    'svc_running' => 'svc_running',
];
$sensorRows = [];
if ($ids !== []) {
    $sensorKeys = array_keys($sensorMetricToSignal);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $phk = implode(',', array_fill(0, count($sensorKeys), '?'));
    try {
        $st = db()->prepare(
            "SELECT s.agent_id, s.metric_key, s.instance, s.value, s.sampled_at
               FROM agent_metric_samples s
               JOIN (SELECT agent_id, metric_key, instance, MAX(sampled_at) m FROM agent_metric_samples
                      WHERE agent_id IN ($ph) AND metric_key IN ($phk)
                      GROUP BY agent_id, metric_key, instance) t
                 ON t.agent_id = s.agent_id AND t.metric_key = s.metric_key
                AND t.instance = s.instance AND t.m = s.sampled_at"
        );
        $st->execute([...$ids, ...$sensorKeys]);
        $sensorRows = $st->fetchAll();
    } catch (Throwable $e) { $sensorRows = []; }
}

$auditCounts = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare(
            "SELECT action, COUNT(*) c FROM audit_log WHERE agent_id IN ($ph) AND created_at >= ? GROUP BY action"
        );
        $st->execute([...$ids, $fromUtc]);
        $auditCounts = $st->fetchAll();
    } catch (Throwable $e) { $auditCounts = []; }
}

// Portal-level auth/account counts — NOT client-scoped (audit_log has no client seam; these rows
// carry agent_id = NULL). Rendered in a visually separate section.
$authActions = ['login', 'password_change', 'password_reset', 'pw_reset_request', 'pw_reset_complete',
    'user_add', 'user_delete', 'user_set_email', 'sso_deny', 'sso_degraded', 'sso_claim_ambiguous'];
$authCounts = [];
try {
    $phk = implode(',', array_fill(0, count($authActions), '?'));
    $st = db()->prepare(
        "SELECT action, COUNT(*) c FROM audit_log WHERE agent_id IS NULL AND created_at >= ? AND action IN ($phk) GROUP BY action"
    );
    $st->execute([$fromUtc, ...$authActions]);
    $authCounts = $st->fetchAll();
} catch (Throwable $e) { $authCounts = []; }

$jobCount = 0;
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare("SELECT COUNT(*) c FROM jobs WHERE agent_id IN ($ph) AND created_at >= ?");
        $st->execute([...$ids, $fromUtc]);
        $row = $st->fetch();
        $jobCount = $row !== false ? (int)$row['c'] : 0;
    } catch (Throwable $e) { $jobCount = 0; }
}

$inventoryAgentIds = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare("SELECT agent_id FROM inventory WHERE agent_id IN ($ph)");
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) $inventoryAgentIds[] = (int)$r['agent_id'];
    } catch (Throwable $e) { $inventoryAgentIds = []; }
}

// --- Build the signal bag: entries are only added when real data exists. -----------------------
$signals = [];
if ($agents !== []) { $signals['agents_enrolled'] = true; $signals['presence'] = true; }
foreach ($agents as $a) {
    if (trim((string)($a['agent_version'] ?? '')) !== '') { $signals['agent_version_currency'] = true; }
    if (mp_capabilities_from_stored($a['capabilities_json'] ?? '') !== []) { $signals['capability_reported'] = true; }
    $caps = mp_capabilities_from_stored($a['capabilities_json'] ?? '');
    if (in_array('action_host_isolate', $caps, true)) { $signals['isolation_state'] = true; }
}
if ($patchFleet !== []) {
    $signals['patch_status'] = true;
    try {
        $findings = vuln_security_update_findings($patchFleet !== [] ? reset($patchFleet) : null, new DateTimeImmutable('@' . $now));
        if ($findings !== []) $signals['os_security_updates'] = true;
    } catch (Throwable $e) { /* honest blank */ }
}
foreach ($sensorRows as $r) {
    $mk = (string)($r['metric_key'] ?? '');
    if (isset($sensorMetricToSignal[$mk])) $signals[$sensorMetricToSignal[$mk]] = true;
}
if ($alerts !== []) $signals['alert_lifecycle'] = true;
if ($alertDeliveries !== []) $signals['alert_delivery'] = true;
if ($auditCounts !== []) $signals['audit_actions'] = true;
foreach ($auditCounts as $r) {
    if ((string)($r['action'] ?? '') === 'remote_open') $signals['remote_access'] = true;
}
if ($authCounts !== []) $signals['auth_events'] = true;
if ($jobCount > 0) $signals['job_history'] = true;
if ($inventoryAgentIds !== []) $signals['inventory_software'] = true;
$availableSignalKeys = array_keys($signals);

$registry = compliance_signal_registry();
$areas = compliance_control_areas();
$counts = ['evidenced' => 0, 'not_evidenced' => 0, 'unavailable' => 0];
$capSnapshot = noc_capability_snapshot($agents);
?>

<section class="card">
  <h3>Scope of this pack</h3>
  <div class="stat-pills">
    <span class="pill"><b><?= (int)count($agents) ?></b> devices</span>
    <span class="pill"><b><?= (int)count(array_filter($agents, static fn ($a) => !empty($a['_online']))) ?></b> online now</span>
    <span class="pill"><b><?= (int)$capSnapshot['agents_reporting'] ?></b> of <?= (int)$capSnapshot['agents_total'] ?> report a capability set</span>
  </div>
  <?php if ($agents === []): ?>
    <p class="muted small">This client has no active devices, or the device reader was unavailable — an empty
      pack cannot tell those apart, and is never proof of compliance.</p>
  <?php else: ?>
    <p class="muted small">Telemetry coverage in this period is <?= $telemetryCoverageSeen ? 'present for at least one device' : 'not present for any device' ?>
      (hourly rollup presence, not uptime). Devices whose capability set has never been reported are counted
      separately from the rest, never as lacking a capability.</p>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Control areas</h3>
  <table class="grid mini">
    <thead><tr><th>Control ref(s)</th><th>Area</th><th>Evidence state</th><th>What Milepost saw</th></tr></thead>
    <tbody>
    <?php foreach ($areas as $area):
        $state = compliance_area_state($area, $availableSignalKeys);
        $counts[$state] = ($counts[$state] ?? 0) + 1;
        $refs = compliance_framework_refs($area, $framework, $frameworks);
    ?>
      <tr>
        <td class="muted small">
          <?php if ($refs !== []): ?>
            <?php foreach ($refs as $ref): ?>
              <div title="<?= e((string)($ref['source'] ?? '')) ?>"><?= e((string)($ref['id'] ?? '')) ?></div>
            <?php endforeach; ?>
          <?php else: ?>
            —
          <?php endif; ?>
        </td>
        <td><?= e((string)$area['title']) ?><?php if (!empty($area['note'])): ?><div class="muted small"><?= e((string)$area['note']) ?></div><?php endif; ?></td>
        <td><span class="tag<?= $state === 'evidenced' ? ' tag-done' : '' ?>"><?= e(compliance_state_label($state)) ?></span></td>
        <td class="muted small">
          <?php if ($state === 'not_evidenced'): ?>
            <?= e((string)$area['not_evidenced_reason']) ?>
          <?php else: ?>
            <?php $sigList = is_array($area['signals'] ?? null) ? $area['signals'] : []; ?>
            <?php foreach ($sigList as $sk):
                $present = in_array($sk, $availableSignalKeys, true);
                $meta = $registry[$sk] ?? null;
                if ($meta === null) continue;
            ?>
              <div><?= $present ? '✓' : '·' ?> <?= e((string)$meta['label']) ?><?= $present ? '' : ' (no data)' ?> —
                <span class="muted"><?= e((string)$meta['caveat']) ?></span></div>
            <?php endforeach; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h3>Evidence summary</h3>
  <div class="stat-pills">
    <span class="pill"><b><?= (int)$counts['evidenced'] ?></b> evidenced</span>
    <span class="pill"><b><?= (int)$counts['unavailable'] ?></b> no data in this period</span>
    <span class="pill"><b><?= (int)$counts['not_evidenced'] ?></b> not evidenced by Milepost</span>
  </div>
</section>

<section class="card">
  <h3>Not evidenced by Milepost</h3>
  <table class="grid mini">
    <thead><tr><th>Area</th><th>Why</th></tr></thead>
    <tbody>
    <?php foreach ($areas as $area): if (($area['signals'] ?? []) !== []) continue; ?>
      <tr>
        <td><?= e((string)$area['title']) ?></td>
        <td class="muted small"><?= e((string)$area['not_evidenced_reason']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h3>Portal-level evidence — covers the whole Milepost portal, not this client</h3>
  <?php if ($authCounts === []): ?>
    <p class="muted small">No portal-level authentication or account events matched this window, or the reader
      was unavailable — this cannot tell those apart.</p>
  <?php else: ?>
    <table class="grid mini">
      <thead><tr><th>Action</th><th>Count</th></tr></thead>
      <tbody>
      <?php foreach ($authCounts as $r): ?>
        <tr><td><?= e((string)$r['action']) ?></td><td class="muted small"><?= (int)$r['c'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Limits of this evidence</h3>
  <ul class="muted small">
    <li>Telemetry coverage is hourly-rollup presence, not uptime; a device enrolled mid-period shows low
      coverage without being down.</li>
    <li>Posture sensors report only over a live realtime connection; a polling-only device produces no
      posture evidence at all.</li>
    <li>Detailed samples are retained 14 days; beyond that only hourly/daily minimum, average and maximum
      survive.</li>
    <li>Mac endpoints contribute only heartbeat presence and inventory — no posture evidence of any kind.</li>
    <li>Maintenance windows suppress alert evaluation; a quiet period may be a suppressed one.</li>
    <li>Operator audit records actions, not views: there is no logout event and no read/view record.</li>
    <li>Recorded source IP is the immediate connecting address; behind a proxy it is the proxy's.</li>
    <li>Devices whose capability set has never been reported are counted separately and are never counted as
      lacking a capability.</li>
  </ul>
</section>

<?php endif; ?>
<?php endif; ?>
<script>
  (function () {
    var b = document.getElementById('mp-print-btn');
    if (b) b.addEventListener('click', function () { window.print(); });
  })();
</script>
<?php layout_footer();
