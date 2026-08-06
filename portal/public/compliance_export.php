<?php
/**
 * Milepost — Phase 6.3 slice 2 (6.3b): compliance evidence pack CSV export (READ-ONLY, ADMIN).
 *
 * Same auth, same kill switch, same neutral-404 posture, and the same per-area, no-silent-drop
 * rendering rule as compliance_pack.php: one row per control area in the catalog, always, whether
 * or not Milepost has any evidence for it. fputcsv-only — no echo, no print, no implode(',').
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/capabilities.php';
require_once __DIR__ . '/../lib/compliance.php';

enforce_https();
$user = require_admin();

/** Neutral 404 — identical output for an invalid id, an unknown/archived client, and the switch off. */
function export_unavailable(): void
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This compliance pack is unavailable.\n";
    exit;
}

// Kill switch — checked BEFORE any DB access. cfg() REQUIRES a key: never call cfg() with zero args.
if (!(cfg('compliance', [])['enabled'] ?? false)) {
    export_unavailable();
}

$clientId = client_dashboard_positive_id($_GET['id'] ?? null);
if ($clientId === null) export_unavailable();

$client = client_dashboard_find_client(db(), $clientId);
if ($client === null) export_unavailable();

$frameworks = compliance_frameworks();
$framework = null;
if (isset($_GET['framework'])) {
    $fwq = (string)$_GET['framework'];
    if (array_key_exists($fwq, $frameworks)) $framework = $fwq;
}
if ($framework === null) export_unavailable();

$days = 30;
if (isset($_GET['range'])) {
    $rq = (string)$_GET['range'];
    if ($rq === '30' || $rq === '90') $days = (int)$rq;
}

$now = time();
$fromUtc = gmdate('Y-m-d H:i:s', $now - $days * 86400);
$fwMeta = $frameworks[$framework];
$sourced = ($fwMeta['sourced'] ?? false) === true;

// --- Gather (every read individually try/catch -> [] so one failure cannot blank the export). ---
$agents = [];
try {
    $st = db()->prepare(
        'SELECT id, agent_version, capabilities_json
           FROM agents WHERE client_id = ? AND is_archived = 0 ORDER BY hostname'
    );
    $st->execute([$clientId]);
    $agents = $st->fetchAll();
} catch (Throwable $e) { $agents = []; }
$ids = array_map(static fn ($r) => (int)$r['id'], $agents);

$alerts = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare("SELECT agent_id FROM alerts WHERE agent_id IN ($ph) AND opened_at >= ?");
        $st->execute([...$ids, $fromUtc]);
        $alerts = $st->fetchAll();
    } catch (Throwable $e) { $alerts = []; }
}

$patchFleet = patch_enabled() ? patch_fleet($clientId) : [];

$sensorMetricToSignal = [
    'av_rtp_enabled' => 'av_rtp', 'av_signature_age_days' => 'av_sig_age', 'av_tamper_protected' => 'av_tamper',
    'rw_canary_tripped' => 'rw_canary', 'rw_canary_count' => 'rw_canary', 'rw_write_velocity' => 'rw_velocity',
    'usb_storage_present' => 'usb_storage', 'agent_update_stalled' => 'update_stalled', 'svc_running' => 'svc_running',
];
$sensorRows = [];
if ($ids !== []) {
    $sensorKeys = array_keys($sensorMetricToSignal);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $phk = implode(',', array_fill(0, count($sensorKeys), '?'));
    try {
        $st = db()->prepare(
            "SELECT s.agent_id, s.metric_key FROM agent_metric_samples s
               JOIN (SELECT agent_id, metric_key, instance, MAX(sampled_at) m FROM agent_metric_samples
                      WHERE agent_id IN ($ph) AND metric_key IN ($phk)
                      GROUP BY agent_id, metric_key, instance) t
                 ON t.agent_id = s.agent_id AND t.metric_key = s.metric_key AND t.m = s.sampled_at"
        );
        $st->execute([...$ids, ...$sensorKeys]);
        $sensorRows = $st->fetchAll();
    } catch (Throwable $e) { $sensorRows = []; }
}

$auditCounts = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare("SELECT action, COUNT(*) c FROM audit_log WHERE agent_id IN ($ph) AND created_at >= ? GROUP BY action");
        $st->execute([...$ids, $fromUtc]);
        $auditCounts = $st->fetchAll();
    } catch (Throwable $e) { $auditCounts = []; }
}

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

$signals = [];
if ($agents !== []) { $signals['agents_enrolled'] = true; $signals['presence'] = true; }
foreach ($agents as $a) {
    if (trim((string)($a['agent_version'] ?? '')) !== '') { $signals['agent_version_currency'] = true; }
    $caps = mp_capabilities_from_stored($a['capabilities_json'] ?? '');
    if ($caps !== []) { $signals['capability_reported'] = true; }
    if (in_array('action_host_isolate', $caps, true)) { $signals['isolation_state'] = true; }
}
if ($patchFleet !== []) $signals['patch_status'] = true;
foreach ($sensorRows as $r) {
    $mk = (string)($r['metric_key'] ?? '');
    if (isset($sensorMetricToSignal[$mk])) $signals[$sensorMetricToSignal[$mk]] = true;
}
if ($alerts !== []) $signals['alert_lifecycle'] = true;
if ($auditCounts !== []) $signals['audit_actions'] = true;
foreach ($auditCounts as $r) {
    if ((string)($r['action'] ?? '') === 'remote_open') $signals['remote_access'] = true;
}
if ($jobCount > 0) $signals['job_history'] = true;
if ($inventoryAgentIds !== []) $signals['inventory_software'] = true;
$availableSignalKeys = array_keys($signals);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="milepost-compliance-evidence-' . gmdate('Ymd-His') . '.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fputcsv($out, ['generated_utc', gmdate('Y-m-d H:i:s'), 'client', (string)$client['name'], 'framework',
    (string)$fwMeta['name'], 'window_days', (string)$days, 'evidence_label', compliance_evidence_label()]);
fputcsv($out, ['framework', 'control_ref', 'control_source', 'area_key', 'area_title', 'evidence_state',
    'signals_present', 'signals_absent', 'what_milepost_saw', 'limits']);

if (!$sourced) {
    fputcsv($out, ['# the control mapping for this framework has not been sourced — Milepost shows no mapping rather than an unverified one']);
} elseif ($agents === []) {
    fputcsv($out, ['# this client has no active devices, or the device reader was unavailable — an empty export cannot tell those apart and proves nothing']);
} else {
    // No row cap constant is needed here — the catalog bounds the row count.
    $registry = compliance_signal_registry();
    foreach (compliance_control_areas() as $area) {
        $state = compliance_area_state($area, $availableSignalKeys);
        $refs = compliance_framework_refs($area, $framework, $frameworks);
        $refIds = []; $refSources = [];
        foreach ($refs as $ref) { $refIds[] = (string)($ref['id'] ?? ''); $refSources[] = (string)($ref['source'] ?? ''); }

        $sigList = is_array($area['signals'] ?? null) ? $area['signals'] : [];
        $present = []; $absent = []; $saw = [];
        foreach ($sigList as $sk) {
            $meta = $registry[$sk] ?? null;
            if ($meta === null) continue;
            if (in_array($sk, $availableSignalKeys, true)) {
                $present[] = $sk;
                $saw[] = (string)$meta['label'] . ' (' . (string)$meta['caveat'] . ')';
            } else {
                $absent[] = $sk;
            }
        }

        fputcsv($out, [
            (string)$fwMeta['name'],
            implode('; ', $refIds),
            implode('; ', $refSources),
            (string)$area['key'],
            (string)$area['title'],
            compliance_state_label($state),
            implode('; ', $present),
            implode('; ', $absent),
            $state === 'not_evidenced' ? '' : implode(' | ', $saw),
            $state === 'not_evidenced' ? (string)$area['not_evidenced_reason'] : (string)($area['note'] ?? ''),
        ]);
    }
}
fclose($out);
