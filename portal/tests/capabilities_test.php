<?php
declare(strict_types=1);
/**
 * PHASE 6 R3 CAPABILITY VISIBILITY — hermetic pure suite (DB-free).
 * Covers: the registry shape, the receipt sanitizer, the stored-cell decoder, the platform
 * classifier, and the NOC coverage fold — including the kickoff honesty acceptances (zero-support
 * row displayed, unknown versions never counted below, not-reported counted separately).
 */
require_once __DIR__ . '/../lib/capabilities.php';

$pass = 0; $fail = 0;
function check(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

/* ── A. registry shape ─────────────────────────────────────────────────────────────── */
$reg = mp_capabilities_registry();
check(is_array($reg) && count($reg) >= 10, 'A1 registry has the v1 capability set');
check(isset($reg['sensor_script_signals']), 'A2 the planned 6.1 sensor row exists (zero-support honesty)');
check(isset($reg['snmp_collector']) && $reg['snmp_collector']['min_version'] === '1.17.0'
      && $reg['snmp_collector']['platforms'] === ['windows'],
      'A2b the shipped SNMP collector row records its exact 1.17.0 Windows minimum');
check(isset($reg['snmp_interface_polling']) && $reg['snmp_interface_polling']['min_version'] === '1.19.0'
      && $reg['snmp_interface_polling']['platforms'] === ['windows'],
      'A2c the interface snapshot capability records its exact 1.19.0 Windows minimum');
check(isset($reg['snmp_lldp_topology']) && $reg['snmp_lldp_topology']['min_version'] === '1.20.0'
      && $reg['snmp_lldp_topology']['platforms'] === ['windows'],
      'A2d the LLDP topology capability records its exact 1.20.0 Windows minimum');
check($reg['rustdesk_remote_in']['min_version'] === '1.6.0', 'A3 rustdesk min matches rustdesk_agent_min_version()');
check($reg['lan_scan']['min_version'] === '1.7.0', 'A4 lan_scan min matches the heartbeat 1.7.0+ comment');
$mins = array_filter(array_column($reg, 'min_version'));
check(count($mins) === 12, 'A5 min_version is recorded only where code documents it (twelve, including SNMP 1.17.0, interfaces 1.19.0, and LLDP 1.20.0)');
check(($reg['action_patch_install']['min_version'] ?? null) === '1.16.0',
      'A5c truthful Windows patch installation requires agent 1.16.0');
check(($reg['action_winget_install']['min_version'] ?? null) === '1.16.0',
      'A5d truthful winget installation requires agent 1.16.0');
check(($reg['action_patch_reboot']['min_version'] ?? null) === '1.16.0',
      'A5e controlled post-patch restart requires agent 1.16.0');
check(isset($reg['sensor_rw_canary']) && $reg['sensor_rw_canary']['min_version'] === '1.12.0'
      && $reg['sensor_rw_canary']['platforms'] === ['windows'],
      'A5b the shipped 6.1b sensor row records its 1.12.0 minimum, Windows-only');
check(isset($reg['sensor_av_posture']) && $reg['sensor_av_posture']['min_version'] === '1.10.0'
      && $reg['sensor_av_posture']['platforms'] === ['windows'],
      'A8 the shipped 6.1a sensor row records its 1.10.0 minimum, Windows-only');
check(isset($reg['action_host_isolate']) && $reg['action_host_isolate']['min_version'] === '1.11.0'
      && $reg['action_host_isolate']['platforms'] === ['windows'],
      'A9 the shipped 6.1c i2 isolation row records its 1.11.0 minimum, Windows-only');
check(isset($reg['sensor_usb_storage']) && $reg['sensor_usb_storage']['min_version'] === '1.15.0'
      && $reg['sensor_usb_storage']['platforms'] === ['windows'],
      'A10 the shipped 6.2b usb-storage sensor row records its 1.15.0 minimum, Windows-only');
foreach ($reg as $k => $m) {
    $okp = $m['platforms'] !== [] && count(array_diff($m['platforms'], ['windows', 'mac'])) === 0;
    if (!$okp) { check(false, "A6 platforms valid for $k"); break; }
}
check(true, 'A6 every registry row scopes to known platforms');
check(in_array('mac', $reg['inventory']['platforms'], true) && !in_array('mac', $reg['powershell_jobs']['platforms'], true),
      'A7 Mac honestly scopes to presence/inventory (never execution)');

/* ── B. sanitizer ──────────────────────────────────────────────────────────────────── */
check(mp_capabilities_sanitize(null) === [], 'B1 non-array input sanitizes to empty');
check(mp_capabilities_sanitize('lan_scan') === [], 'B2 scalar input sanitizes to empty');
check(mp_capabilities_sanitize(['lan_scan', 'bogus_key', 'LAN_SCAN', 42, ['x'], 'lan_scan']) === ['lan_scan'],
      'B3 unknown keys, non-strings, and dupes dropped; case-insensitive canonical');
check(mp_capabilities_sanitize(['Inventory']) === ['inventory'], 'B4 casing canonicalizes to the registry key');
$big = array_fill(0, 40, 'lan_scan');
foreach (array_keys($reg) as $k) $big[] = $k;
check(count(mp_capabilities_sanitize($big)) <= 32, 'B5 the 32-entry cap holds');

/* ── C. stored-cell decoder ────────────────────────────────────────────────────────── */
check(mp_capabilities_from_stored(null) === [], 'C1 NULL cell decodes empty (never reported)');
check(mp_capabilities_from_stored('') === [], 'C2 empty cell decodes empty');
check(mp_capabilities_from_stored('not json') === [], 'C3 invalid JSON decodes empty, never throws');
check(mp_capabilities_from_stored('{"a":1}') === [], 'C4 object JSON (not a list) decodes empty');
check(mp_capabilities_from_stored('["lan_scan","bogus"]') === ['lan_scan'], 'C5 stored sets re-sanitize on read');
check(mp_agent_has_capability(['capabilities_json' => '["action_patch_install"]'], 'action_patch_install'),
      'C6 known advertised action capability is accepted');
check(!mp_agent_has_capability(['capabilities_json' => '["action_patch_install"]'], 'invented_action'),
      'C7 unknown action capability is always refused');

/* ── D. platform classifier ────────────────────────────────────────────────────────── */
check(mp_agent_platform(['os_name' => 'macOS']) === 'mac', 'D1 macOS classifies mac');
check(mp_agent_platform(['os_name' => 'Darwin Kernel Version 24']) === 'mac', 'D2 darwin classifies mac');
check(mp_agent_platform(['os_name' => 'Microsoft Windows 11 Pro']) === 'windows', 'D3 Windows classifies windows');
check(mp_agent_platform(['os_name' => '']) === 'windows', 'D4 unknown OS defaults windows (Linux is Phase 7)');

/* ── E. snapshot fold ──────────────────────────────────────────────────────────────── */
$fleet = [
    // windows 1.9.0 with the full advertised set
    ['capabilities_json' => '["heartbeat_presence","inventory","powershell_jobs","metrics_stream","rustdesk_remote_in","service_monitoring","patch_scan","winget_scan","lan_scan","self_update_signed","realtime_ws"]',
     'agent_version' => '1.9.0', 'os_name' => 'Microsoft Windows 11 Pro'],
    // windows 1.5.0 reporting a partial set (below rustdesk/lan minimums, which it lacks)
    ['capabilities_json' => '["heartbeat_presence","inventory","powershell_jobs"]',
     'agent_version' => '1.5.0', 'os_name' => 'Microsoft Windows 10 Pro'],
    // mac reporting presence+inventory
    ['capabilities_json' => '["heartbeat_presence","inventory"]',
     'agent_version' => '0.2.6', 'os_name' => 'macOS'],
    // old agent — never reported (NULL), unknown version
    ['capabilities_json' => null, 'agent_version' => '', 'os_name' => 'Microsoft Windows 11 Pro'],
];
$snap = noc_capability_snapshot($fleet);
$r = $snap['rows'];
check($snap['agents_total'] === 4 && $snap['agents_reporting'] === 3, 'E1 fleet totals: 4 devices, 3 reporting');
check($r['lan_scan']['advertised'] === 1, 'E2 lan_scan advertised by exactly the 1.9.0 device');
check($r['lan_scan']['not_reported'] === 1, 'E3 lan_scan not_reported counts the NULL-set windows device');
check($r['lan_scan']['below_min'] === 1, 'E4 the 1.5.0 device is below lan_scan\'s 1.7.0 minimum');
check($r['snmp_collector']['advertised'] === 0 && $r['snmp_collector']['below_min'] === 2,
      'E4b both reporting Windows fixtures are honestly below the SNMP 1.17.0 minimum');
check($r['snmp_interface_polling']['advertised'] === 0 && $r['snmp_interface_polling']['below_min'] === 2,
      'E4c both reporting Windows fixtures are honestly below the interface-polling 1.19.0 minimum');
check($r['rustdesk_remote_in']['below_min'] === 1, 'E5 the 1.5.0 device is below rustdesk\'s 1.6.0 minimum');
check($r['sensor_script_signals']['advertised'] === 0 && $r['sensor_script_signals']['not_reported'] === 1
      && $r['sensor_script_signals']['below_min'] === 0,
      'E6 zero-support capability displays honestly (0 advertised; only the never-reporting device counts as not-reported; row is never hidden)');
check($r['powershell_jobs']['not_reported'] === 1 && $r['powershell_jobs']['advertised'] === 2,
      'E7 windows-only capability scopes out the Mac entirely');
check($r['heartbeat_presence']['advertised'] === 3 && $r['heartbeat_presence']['below_min'] === 0,
      'E8 base capability on every reporting device, no minimum recorded');
// unknown-version device is never "below": give it a reporting set missing lan_scan and watch below_min stay put
$fleet2 = $fleet;
$fleet2[3]['capabilities_json'] = '["heartbeat_presence"]';
$snap2 = noc_capability_snapshot($fleet2);
check($snap2['rows']['lan_scan']['below_min'] === 1, 'E9 unknown version is never counted below a minimum');
check($snap2['rows']['lan_scan']['not_reported'] === 0, 'E10 the now-reporting device leaves not_reported');
check(noc_capability_snapshot([])['agents_total'] === 0, 'E11 empty fleet folds cleanly (cannot tell "healthy" from "none")');
check($r['sensor_av_posture']['advertised'] === 0 && $r['sensor_av_posture']['below_min'] === 2
      && $r['sensor_av_posture']['not_reported'] === 1,
      'E12 the 6.1a sensor row folds honestly (0 advertised; both reporting Windows devices sit below its 1.10.0 minimum; the NULL-set device counts not-reported)');

/* ── result ────────────────────────────────────────────────────────────────────────── */
echo "\n" . ($fail === 0 ? 'PHASE 6 R3 CAPABILITY TESTS PASSED' : 'PHASE 6 R3 CAPABILITY TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
