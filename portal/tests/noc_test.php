<?php
/**
 * Phase 2.4 — NOC fleet-health snapshot: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/noc_test.php
 *
 * lib/noc.php is pure, so this requires the REAL file and feeds fixture fleets through
 * noc_snapshot() — asserting every KPI count, the per-client aggregation and attribution, the
 * worst-wins health classification, worst-first ordering, patch-off behaviour, and the honest
 * empty/ambiguity posture.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/noc.php';
require_once dirname(__DIR__) . '/lib/noc_presentation.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

function ag(int $id, ?int $cid, ?string $cname, bool $online, string $site = ''): array
{
    return ['id' => $id, 'client_id' => $cid, 'client_name' => $cname, 'hostname' => "h$id",
            '_online' => $online, 'site' => $site];
}

/* ── A. Fixture fleet: two clients + one unassigned device. ─────────────────────────────────── */
$agents = [
    ag(1, 10, 'Acme', true),
    ag(2, 10, 'Acme', false),          // offline
    ag(3, 20, 'Bravo', true),
    ag(4, null, null, true),           // unassigned
];
$alerts = [
    ['agent_id' => 1, 'severity' => 'critical'],
    ['agent_id' => 3, 'severity' => 'warning'],
    ['agent_id' => 3, 'severity' => 'info'],       // info: KPI only, never client-attributed
    ['agent_id' => 999, 'severity' => 'critical'], // archived/unknown agent: KPI only
    ['agent_id' => 4, 'severity' => 'bogus'],      // clamps to warning
];
$patch = [
    1 => ['pending_count' => 5, 'critical_count' => 2, 'reboot_pending' => 0],
    3 => ['pending_count' => 1, 'critical_count' => 0, 'reboot_pending' => 1],
];

$s = noc_snapshot($agents, $alerts, $patch, true);
$k = $s['kpis'];

t('A: devices/online/offline', $k['devices'] === 4 && $k['online'] === 3 && $k['offline'] === 1);
t('A: alert KPIs count ALL active alerts (incl. unattributable)', $k['alerts_critical'] === 2 && $k['alerts_warning'] === 2 && $k['alerts_info'] === 1);
t('A: patch KPIs count devices, not updates', $k['patch_devices_pending'] === 2 && $k['patch_devices_critical'] === 1 && $k['reboot_pending'] === 1);
t('A: patch_enabled surfaces', $k['patch_enabled'] === true);
t('A: not empty', $s['empty'] === false);

$byName = [];
foreach ($s['clients'] as $c) $byName[$c['name']] = $c;

t('A: three client rows (Acme, Bravo, unassigned)', count($s['clients']) === 3 && isset($byName['Acme'], $byName['Bravo'], $byName['(unassigned)']));
t('A: Acme aggregates its two devices', $byName['Acme']['devices'] === 2 && $byName['Acme']['online'] === 1 && $byName['Acme']['offline'] === 1);
t('A: Acme health critical (critical alert + critical updates)', $byName['Acme']['health'] === 'critical' && $byName['Acme']['alerts_critical'] === 1 && $byName['Acme']['patch_critical'] === 1);
t('A: Bravo health warning (warning alert + pending + reboot)', $byName['Bravo']['health'] === 'warning' && $byName['Bravo']['patch_pending'] === 1 && $byName['Bravo']['reboot_pending'] === 1);
t('A: info alerts are never client-attributed', $byName['Bravo']['alerts_warning'] === 1 && !isset($byName['Bravo']['alerts_info']));
t('A: bogus severity clamps to warning and attributes', $byName['(unassigned)']['alerts_warning'] === 1);
t('A: unknown-agent alert hits no client row', $byName['Acme']['alerts_critical'] + $byName['Bravo']['alerts_critical'] + $byName['(unassigned)']['alerts_critical'] === 1);
t('A: worst-first ordering (critical, warning, warning)', $s['clients'][0]['name'] === 'Acme' && $s['clients'][0]['health'] === 'critical');

/* ── B. Healthy client and ordering stability. ──────────────────────────────────────────────── */
$s2 = noc_snapshot([ag(1, 10, 'Acme', true), ag(2, 20, 'Bravo', true)], [], [], true);
t('B: no findings => both ok', $s2['clients'][0]['health'] === 'ok' && $s2['clients'][1]['health'] === 'ok');
t('B: equal health sorts by name', $s2['clients'][0]['name'] === 'Acme' && $s2['clients'][1]['name'] === 'Bravo');
t('B: zero KPIs', $s2['kpis']['alerts_critical'] === 0 && $s2['kpis']['offline'] === 0);

// Deliberately alphabetically reversed severity: the page consumes this order unchanged.
$mixed = noc_snapshot([ag(31, 31, 'Alpha healthy', true), ag(32, 32, 'Beta warning', false), ag(33, 33, 'Zulu urgent', true)],
    [['agent_id' => 33, 'severity' => 'critical']], [], false);
t('B: mixed Clients always render critical, warning, ok rather than alphabetical',
    array_column($mixed['clients'], 'name') === ['Zulu urgent', 'Beta warning', 'Alpha healthy']);

/* ── C. Patch master switch OFF: patch data must not leak into counts or health. ────────────── */
$s3 = noc_snapshot([ag(1, 10, 'Acme', true)], [], [1 => ['pending_count' => 9, 'critical_count' => 9, 'reboot_pending' => 1]], false);
t('C: patch off => zero patch KPIs even when a stale map is handed in', $s3['kpis']['patch_devices_pending'] === 0 && $s3['kpis']['patch_devices_critical'] === 0);
t('C: patch off => health not influenced by patch data', $s3['clients'][0]['health'] === 'ok');
t('C: patch off is reported', $s3['kpis']['patch_enabled'] === false);

/* ── D. Honest empty. ───────────────────────────────────────────────────────────────────────── */
$s4 = noc_snapshot([], [['agent_id' => 1, 'severity' => 'critical']], [], true);
t('D: an alert keeps an otherwise empty board actionable', $s4['empty'] === false && $s4['clients'] === []);
t('D: alerts still counted in KPIs on an empty fleet', $s4['kpis']['alerts_critical'] === 1);

/* ── E. Offline-only client is warning, never critical. ─────────────────────────────────────── */
$s5 = noc_snapshot([ag(1, 10, 'Acme', false)], [], [], true);
t('E: offline-only => warning', $s5['clients'][0]['health'] === 'warning');

/* ── G. Per-site drill-down (Phase 2.4 slice 2). ────────────────────────────────────────────── */
$sg = noc_snapshot([
    ag(1, 10, 'Acme', true,  'HQ'),
    ag(2, 10, 'Acme', false, 'HQ'),        // offline at HQ
    ag(3, 10, 'Acme', true,  'Warehouse'),
    ag(4, 20, 'Bravo', true),              // no site label
], [
    ['agent_id' => 3, 'severity' => 'critical'],
], [], true);
$acme = null;
foreach ($sg['clients'] as $c) if ($c['name'] === 'Acme') $acme = $c;
t('G: client rolls up across its sites', $acme['devices'] === 3 && $acme['offline'] === 1 && $acme['alerts_critical'] === 1);
t('G: two site rows for Acme', count($acme['sites']) === 2);
t('G: sites sort worst-first (Warehouse critical before HQ warning)',
    $acme['sites'][0]['site'] === 'Warehouse' && $acme['sites'][0]['health'] === 'critical'
    && $acme['sites'][1]['site'] === 'HQ' && $acme['sites'][1]['health'] === 'warning');
t('G: alert attributed to the right site only', $acme['sites'][0]['alerts_critical'] === 1 && $acme['sites'][1]['alerts_critical'] === 0);
t('G: offline counted at the right site', $acme['sites'][1]['offline'] === 1 && $acme['sites'][0]['offline'] === 0);
$bravo = null;
foreach ($sg['clients'] as $c) if ($c['name'] === 'Bravo') $bravo = $c;
t('G: an unlabelled site folds to (no site)', count($bravo['sites']) === 1 && $bravo['sites'][0]['site'] === '(no site)');

/* ── F. Fleet agent-version snapshot (Phase 1.3 visibility). ────────────────────────────────── */
$va = static fn (int $id, string $v) => ['id' => $id, 'agent_version' => $v];
$vs = noc_version_snapshot([$va(1, '1.6.0'), $va(2, '1.6.0'), $va(3, '1.5.2'), $va(4, ''), $va(5, '  ')], '1.6.0');
t('F: versions histogram sorts by count desc', array_keys($vs['versions']) === ['1.6.0', '1.5.2'] && $vs['versions']['1.6.0'] === 2);
t('F: empty/whitespace versions count as unknown', $vs['unknown'] === 2);
t('F: below-target counts semver-style compares', $vs['below_target'] === 1 && $vs['target'] === '1.6.0');
t('F: unknown versions are NEVER counted below target', $vs['below_target'] === 1);
$vs2 = noc_version_snapshot([$va(1, '1.6.0')], '');
t('F: no target => below_target null (not zero — honesty about the difference)', $vs2['below_target'] === null && $vs2['target'] === '');
$vs3 = noc_version_snapshot([$va(1, '1.10.0'), $va(2, '1.9.0')], '1.10.0');
t('F: version_compare semantics (1.10 > 1.9)', $vs3['below_target'] === 1);

/* ── H. Actionable alert list (Phase 2.4 slice 3): pure fold, worst-first, honest cap. ──────── */
$NOW = 1_800_000_000;
$mkAl = static fn (int $id, string $sev, string $st, int $ageMin, string $msg = 'CPU 99%', string $dn = 'PC') => [
    'id' => $id, 'agent_id' => $id + 100, 'severity' => $sev, 'status' => $st, 'message' => $msg,
    'opened_at' => gmdate('Y-m-d H:i:s', $NOW - $ageMin * 60), 'hostname' => 'host' . $id, 'display_name' => $dn . $id,
];

$ta = noc_top_alerts([
    $mkAl(1, 'warning', 'open', 30),
    $mkAl(2, 'critical', 'acked', 500),
    $mkAl(3, 'critical', 'open', 10),
    $mkAl(4, 'critical', 'open', 400),
    $mkAl(5, 'info', 'open', 900),
], $NOW, 10);
t('H: severity ranks first (critical → warning → info)',
    array_column($ta['rows'], 'severity') === ['critical', 'critical', 'critical', 'warning', 'info']);
t('H: within a severity, open outranks acked', $ta['rows'][0]['status'] === 'open' && $ta['rows'][2]['status'] === 'acked');
t('H: within open, the OLDEST (longest-neglected) tops the board', $ta['rows'][0]['id'] === 4 && $ta['rows'][1]['id'] === 3);
t('H: age math in whole minutes', $ta['rows'][0]['age_min'] === 400 && $ta['rows'][3]['age_min'] === 30);
t('H: device label prefers display_name', $ta['rows'][0]['device'] === 'PC4');
t('H: total + not truncated when under the cap', $ta['total'] === 5 && $ta['truncated'] === false);

$big = [];
for ($i = 1; $i <= 15; $i++) $big[] = $mkAl($i, 'warning', 'open', $i);
$tb = noc_top_alerts($big, $NOW, 10);
t('H: cap honesty — truncation is reported, never silent', count($tb['rows']) === 10 && $tb['total'] === 15 && $tb['truncated'] === true);

$tc = noc_top_alerts([
    ['id' => 0, 'severity' => 'critical', 'status' => 'open'],                       // invalid id
    $mkAl(7, 'bogus', 'open', 5),                                                    // unknown severity → warning
    $mkAl(8, 'warning', 'resolved', 5),                                              // resolved never listed
    ['id' => 9, 'agent_id' => 0, 'severity' => 'warning', 'status' => 'open',
     'message' => 'x', 'opened_at' => 'not-a-date', 'hostname' => '', 'display_name' => ''],
], $NOW, 10);
t('H: invalid ids and resolved rows are dropped', array_column($tc['rows'], 'id') === [7, 9]);
t('H: unknown severity folds to warning (never invents a tier)', $tc['rows'][0]['severity'] === 'warning');
t('H: unparseable opened_at yields null age (unknown, never fabricated)', $tc['rows'][1]['age_min'] === null);
t('H: a nameless device falls back to agent#id, never blank', $tc['rows'][1]['device'] === 'agent#0');
t('H: empty input => honest empty', noc_top_alerts([], $NOW, 10) === ['rows' => [], 'total' => 0, 'truncated' => false]);

/* ── I. Network-device incidents carry direct client/site attribution without device inflation. ── */
$networkAlert = [
    'id'=>77,'agent_id'=>0,'resource_kind'=>'network_device','resource_url'=>'network_integrations.php?id=30#network-device-700',
    'ack_action'=>'network_ack','device'=>'Core Switch','client_id'=>30,'client_name'=>'Charlie','site_name'=>'Datacenter',
    'severity'=>'critical','status'=>'open','message'=>'SNMP device unreachable',
    'opened_at'=>gmdate('Y-m-d H:i:s',$NOW-600),
];
$sn = noc_snapshot([], [$networkAlert], [], false);
t('I: network-only client remains visible and critical',
    !$sn['empty'] && count($sn['clients'])===1 && $sn['clients'][0]['name']==='Charlie'
    &&$sn['clients'][0]['health']==='critical'&&$sn['clients'][0]['alerts_critical']===1);
t('I: network incidents do not inflate enrolled-computer totals',
    $sn['kpis']['devices']===0&&$sn['clients'][0]['devices']===0&&$sn['clients'][0]['sites'][0]['devices']===0);
$tn=noc_top_alerts([$networkAlert],$NOW,10)['rows'][0]??[];
t('I: top-alert row preserves network link and distinct acknowledge action',
    ($tn['device']??'')==='Core Switch'&&($tn['resource_kind']??'')==='network_device'
    &&($tn['ack_action']??'')==='network_ack'
    &&($tn['resource_url']??'')==='network_integrations.php?id=30#network-device-700');

ob_start(); render_noc_number_tiles(noc_snapshot([], [], [], false)['kpis']); $emptyTiles = ob_get_clean();
t('J: empty tiles do not create a zero-range meter or claim update coverage', !str_contains($emptyTiles, '<meter') && str_contains($emptyTiles, 'Update checks are off'));
ob_start(); render_noc_number_tiles(noc_snapshot($agents, [], [], true)['kpis']); $populatedTiles = ob_get_clean();
t('J: number tiles retain the real fleet counts', str_contains($populatedTiles, 'max="4" value="3"') && str_contains($populatedTiles, 'Urgent alerts'));

$plain = noc_top_alerts([[
    'id'=>91, 'agent_id'=>12, 'status'=>'open', 'severity'=>'critical',
    'rule_key'=>'svc_running:Spooler', 'message'=>'svc_running:Spooler = 0',
    'opened_at'=>gmdate('Y-m-d H:i:s', $NOW-7200),
]], $NOW, 10)['rows'][0];
t('J: plain title explains the observation without replacing evidence',
    $plain['title'] === 'Printing needs a check' && $plain['message'] === 'svc_running:Spooler = 0');
t('J: relative age names the elapsed unit', $plain['age_label'] === '2 hours ago');
t('J: an invalid time never claims a recent observation', $tc['rows'][1]['age_label'] === 'Time needs checking');

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.4 NOC TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.4 NOC TESTS PASSED: all $PASS checks passed.\n";
exit(0);
