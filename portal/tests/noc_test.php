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

/* ── C. Patch master switch OFF: patch data must not leak into counts or health. ────────────── */
$s3 = noc_snapshot([ag(1, 10, 'Acme', true)], [], [1 => ['pending_count' => 9, 'critical_count' => 9, 'reboot_pending' => 1]], false);
t('C: patch off => zero patch KPIs even when a stale map is handed in', $s3['kpis']['patch_devices_pending'] === 0 && $s3['kpis']['patch_devices_critical'] === 0);
t('C: patch off => health not influenced by patch data', $s3['clients'][0]['health'] === 'ok');
t('C: patch off is reported', $s3['kpis']['patch_enabled'] === false);

/* ── D. Honest empty. ───────────────────────────────────────────────────────────────────────── */
$s4 = noc_snapshot([], [['agent_id' => 1, 'severity' => 'critical']], [], true);
t('D: empty fleet flagged (ambiguous: none enrolled OR reader unavailable)', $s4['empty'] === true && $s4['clients'] === []);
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

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.4 NOC TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.4 NOC TESTS PASSED: all $PASS checks passed.\n";
exit(0);
