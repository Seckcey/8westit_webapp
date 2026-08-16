<?php
declare(strict_types=1);
/**
 * Phase 6 readiness R3 — agent capability fleet-visibility (READ-ONLY, PURE).
 *
 * The known-capability registry, the receipt-time sanitizer, and the NOC coverage fold.
 * Design doc: docs/PHASE_6_R3_CAPABILITY_VISIBILITY.md.
 *
 * Doctrine (all copied from already-reviewed seams):
 *  - Agents ADVERTISE their set on the existing heartbeat as a compile-time constant (version-pinned
 *    by construction). Old portals ignore the unknown key; old agents don't send it.
 *  - The sanitizer whitelists against THIS registry (never just character classes), caps count,
 *    dedupes — the Phase 2.1 mp_monitor_services_sanitize() discipline over a closed set.
 *  - The snapshot is a PURE fold (the noc_version_snapshot() pattern): unknown versions are never
 *    counted "below" a minimum; capabilities with no recorded minimum show no number; a capability
 *    zero agents advertise is displayed as 0, never hidden.
 *  - Visibility only: nothing here can enable, roll out, or enforce anything.
 */

/**
 * The known-capability universe. Keyed by capability key; each row:
 *   label       human-facing name for the NOC card
 *   platforms   fleet platforms the capability can exist on ('windows' | 'mac')
 *   min_version the version_compare minimum WHERE THE CODEBASE ALREADY DOCUMENTS ONE, else null
 *               (null renders "no minimum recorded" — never an invented number)
 *
 * @return array<string, array{label: string, platforms: array<int, string>, min_version: ?string}>
 */
function mp_capabilities_registry(): array
{
    return [
        'heartbeat_presence' => ['label' => 'Heartbeat + presence',          'platforms' => ['windows', 'mac'], 'min_version' => null],
        'inventory'          => ['label' => 'Hardware/software inventory',   'platforms' => ['windows', 'mac'], 'min_version' => null],
        'powershell_jobs'    => ['label' => 'Job polling + PowerShell',      'platforms' => ['windows'],        'min_version' => null],
        'metrics_stream'     => ['label' => 'Metric series streaming',       'platforms' => ['windows'],        'min_version' => null],
        // 1.6.0 = rustdesk_agent_min_version() (portal/lib/rustdesk.php) — documented in code.
        'rustdesk_remote_in' => ['label' => 'Remote-in (RustDesk)',          'platforms' => ['windows'],        'min_version' => '1.6.0'],
        'service_monitoring' => ['label' => 'Windows service watch (2.1)',   'platforms' => ['windows'],        'min_version' => null],
        'patch_scan'         => ['label' => 'Windows Update scanning (3.x)', 'platforms' => ['windows'],        'min_version' => null],
        'action_patch_install' => ['label' => 'Windows Update install/rollback', 'platforms' => ['windows'],     'min_version' => '1.16.0'],
        'action_patch_reboot' => ['label' => 'Controlled post-patch restart', 'platforms' => ['windows'],        'min_version' => '1.16.0'],
        'winget_scan'        => ['label' => 'App patching scan (winget)',    'platforms' => ['windows'],        'min_version' => null],
        'action_winget_install' => ['label' => 'App patching install (winget)', 'platforms' => ['windows'],     'min_version' => '1.16.0'],
        // 1.7.0 = api/heartbeat.php documents "1.7.0+ agents" for the lan_scan directive.
        'lan_scan'           => ['label' => 'LAN discovery (5.x)',           'platforms' => ['windows'],        'min_version' => '1.7.0'],
        // 1.17.0 = the first build containing the fenced, read-only Phase 7.3 SNMP collector.
        'snmp_collector'     => ['label' => 'SNMP network collector (7.3)', 'platforms' => ['windows'], 'min_version' => '1.17.0'],
        // 1.19.0 = the first build containing the bounded IF-MIB/IF-X-MIB snapshot operation.
        'snmp_interface_polling' => ['label' => 'SNMP interface polling (7.3)', 'platforms' => ['windows'], 'min_version' => '1.19.0'],
        'snmp_lldp_topology' => ['label' => 'SNMP LLDP topology (7.3)', 'platforms' => ['windows'], 'min_version' => '1.20.0'],
        'self_update_signed' => ['label' => 'Signed self-update (1.3)',      'platforms' => ['windows'],        'min_version' => null],
        'realtime_ws'        => ['label' => 'Real-time channel',             'platforms' => ['windows'],        'min_version' => null],
        // 1.10.0 = the first agent build shipping the 6.1a sampler (Worker.AdvertisedCapabilities
        // + AvPosture.cs) — the minimum is recorded where the codebase documents it, per doctrine.
        'sensor_av_posture' => ['label' => 'AV/EDR posture sensor (6.1a)', 'platforms' => ['windows'], 'min_version' => '1.10.0'],
        // The planned Phase 6.1 sensor. Nothing advertises it yet: the zero-support honesty path is
        // exercised from day one (the kickoff acceptance: a capability zero agents support displays
        // honestly rather than being hidden).
        'sensor_script_signals' => ['label' => 'Script-signal sensor (6.1, planned)', 'platforms' => ['windows', 'mac'], 'min_version' => null],
        // Phase 6.1b ransomware canary + write-velocity sensing. 1.12.0 = the first agent build
        // shipping the sampler (Worker.AdvertisedCapabilities + RwCanary.cs) — the minimum is
        // recorded where the codebase documents it, per the R3 doctrine (min moved null -> 1.12.0
        // DELIBERATELY in the b2 PR, the exact 6.1c i2 shape).
        'sensor_rw_canary' => ['label' => 'Ransomware canary sensor (6.1b)', 'platforms' => ['windows'], 'min_version' => '1.12.0'],
        // Phase 6.1c governed host isolation (i2 agent ships it in 1.11.0 — Worker.AdvertisedCapabilities
        // + IsolationManager.cs; the minimum is recorded where the codebase documents it, per doctrine).
        // Zero-support displays honestly pre-rollout, and tool_invoke refuses dispatch to agents that
        // don't advertise it (mp_isolation_required_capability).
        'action_host_isolate' => ['label' => 'Governed host isolation (6.1c)', 'platforms' => ['windows'], 'min_version' => '1.11.0'],
        // Phase 6.2b USB-storage presence sensor. 1.15.0 = the first agent build shipping the
        // sampler (Worker.AdvertisedCapabilities + UsbStorage.cs) — the minimum is recorded where
        // the codebase documents it, per the R3 doctrine.
        'sensor_usb_storage' => ['label' => 'USB storage presence sensor (6.2b)', 'platforms' => ['windows'], 'min_version' => '1.15.0'],
    ];
}

/**
 * Receipt-time sanitizer: whitelist an untrusted agent-supplied list against the registry.
 * Non-array → []. Cap 32 entries; string keys only; unknown keys dropped silently (the stored set
 * can never carry an invented capability); case-insensitive dedupe keeps the registry's casing.
 *
 * @param mixed $value raw $in['capabilities']
 * @return array<int, string> registry keys, registry order preserved by insertion
 */
function mp_capabilities_sanitize($value): array
{
    if (!is_array($value)) return [];
    $known = mp_capabilities_registry();
    $canon = [];
    foreach (array_keys($known) as $k) $canon[strtolower($k)] = $k;
    $out = [];
    foreach ($value as $item) {
        if (count($out) >= 32) break;
        if (!is_string($item)) continue;
        $lk = strtolower(trim(mb_substr($item, 0, 64)));
        if ($lk === '' || !isset($canon[$lk])) continue;
        $key = $canon[$lk];
        if (in_array($key, $out, true)) continue;
        $out[] = $key;
    }
    return $out;
}

/**
 * Decode a stored agents.capabilities_json cell into a sanitized set. '' / NULL / invalid JSON → []
 * (the honest "never reported" state).
 *
 * @param mixed $json stored cell
 * @return array<int, string>
 */
function mp_capabilities_from_stored($json): array
{
    $j = trim((string)$json);
    if ($j === '') return [];
    $d = json_decode($j, true);
    return is_array($d) ? mp_capabilities_sanitize($d) : [];
}

/** True only when the agent advertised a known capability in its stored, sanitized set. */
function mp_agent_has_capability(array $agentRow, string $capability): bool
{
    if (!array_key_exists($capability, mp_capabilities_registry())) return false;
    return in_array($capability, mp_capabilities_from_stored($agentRow['capabilities_json'] ?? ''), true);
}

/**
 * Fleet platform classifier — mirrors agent.php's $isMac detection (the Mac agent reports os_name
 * from `sw_vers -productName`; Windows agents report "Microsoft Windows …"). Windows is the default:
 * Linux agents are Phase 7 greenfield and would classify 'windows' here until they exist.
 */
function mp_agent_platform(array $agentRow): string
{
    $os = strtolower((string)($agentRow['os_name'] ?? ''));
    if (strpos($os, 'mac') !== false || strpos($os, 'darwin') !== false) return 'mac';
    return 'windows';
}

/**
 * NOC capability coverage snapshot (READ-ONLY, PURE).
 *
 * Folds fleet rows (capabilities_json + agent_version + os_name) into a capability × fleet matrix.
 * Per registry capability, scoped to the platforms it can exist on:
 *   advertised    devices whose stored set includes it
 *   not_reported  devices with NO stored set at all (old agent / pre-rollout — never interpreted)
 *   below_min     devices that reported a set, lack this capability, and whose known agent_version
 *                 sits below the registry's recorded minimum (version_compare). Unknown versions are
 *                 NEVER counted below; capabilities with min_version=null skip the metric entirely.
 *
 * @param array<int, array<string, mixed>> $agents fleet rows
 * @return array{rows: array<string, array{label: string, platforms: array<int, string>,
 *               min_version: ?string, advertised: int, not_reported: int, below_min: int}>,
 *               agents_total: int, agents_reporting: int}
 */
function noc_capability_snapshot(array $agents): array
{
    $registry = mp_capabilities_registry();
    $rows = [];
    foreach ($registry as $key => $meta) {
        $rows[$key] = [
            'label'        => $meta['label'],
            'platforms'    => $meta['platforms'],
            'min_version'  => $meta['min_version'],
            'advertised'   => 0,
            'not_reported' => 0,
            'below_min'    => 0,
        ];
    }
    $total = 0;
    $reporting = 0;
    foreach ($agents as $a) {
        $total++;
        $set = mp_capabilities_from_stored($a['capabilities_json'] ?? '');
        $reported = $set !== [];
        if ($reported) $reporting++;
        $platform = mp_agent_platform($a);
        $ver = trim((string)($a['agent_version'] ?? ''));
        $verKnown = $ver !== '' && preg_match('/^\d+(\.\d+){1,3}$/', $ver) === 1;
        foreach ($registry as $key => $meta) {
            if (!in_array($platform, $meta['platforms'], true)) continue;  // not offered on this platform
            if (!$reported) { $rows[$key]['not_reported']++; continue; }
            if (in_array($key, $set, true)) { $rows[$key]['advertised']++; continue; }
            $min = $meta['min_version'];
            if ($min !== null && $verKnown && version_compare($ver, $min, '<')) $rows[$key]['below_min']++;
        }
    }
    return ['rows' => $rows, 'agents_total' => $total, 'agents_reporting' => $reporting];
}
