<?php
/**
 * Milepost — Phase 2.4 slice: NOC fleet-health snapshot (READ-ONLY, PURE).
 *
 * One pure function that folds the fleet the caller already read (agents with presence, active
 * alerts, the patch-status map) into the NOC dashboard's numbers: fleet KPIs and a per-client
 * health rollup. PURE on purpose — no db(), no cfg(), no bootstrap — so the hermetic suite can
 * prove every count and the health classification without a database.
 *
 * Health classification per client (worst wins):
 *   critical — any critical alert, or any device with critical updates pending
 *   warning  — any device offline, any warning alert, pending updates, or a pending reboot
 *   ok       — none of the above
 *
 * HONESTY: every reader this consumes returns [] both for "nothing" and for "unavailable", so an
 * empty fleet/zero counts are AMBIGUOUS — the page must present "no data" as "nothing reported OR
 * source unavailable", never as proof of health. `empty` flags the no-agents case for that banner.
 */
declare(strict_types=1);

/**
 * @param array $agents     non-archived fleet rows; each carries client_id, client_name and the
 *                          page-computed `_online` (bool)
 * @param array $alerts     alerts_list('active', …) rows (severity, status, agent_id)
 * @param array $patchFleet patch_fleet() map: agent_id => {pending_count, critical_count, reboot_pending}
 * @param bool  $patchOn    patch_enabled() — when false, patch columns are reported as unavailable
 */
function noc_snapshot(array $agents, array $alerts, array $patchFleet, bool $patchOn): array
{
    $kpis = [
        'devices' => 0, 'online' => 0, 'offline' => 0,
        'alerts_critical' => 0, 'alerts_warning' => 0, 'alerts_info' => 0,
        'patch_devices_pending' => 0, 'patch_devices_critical' => 0, 'reboot_pending' => 0,
        'patch_enabled' => $patchOn,
    ];

    $clients = [];       // key => aggregate row
    $agentClient = [];   // agent_id => client key
    $ckey = static fn ($cid) => $cid === null ? 'u' : 'c' . (int)$cid;

    foreach ($agents as $a) {
        $cid  = isset($a['client_id']) && $a['client_id'] !== null ? (int)$a['client_id'] : null;
        $k    = $ckey($cid);
        if (!isset($clients[$k])) {
            $clients[$k] = [
                'client_id' => $cid,
                'name'      => $cid === null ? '(unassigned)' : (string)($a['client_name'] ?? ('Client #' . $cid)),
                'devices' => 0, 'online' => 0, 'offline' => 0,
                'alerts_critical' => 0, 'alerts_warning' => 0,
                'patch_pending' => 0, 'patch_critical' => 0, 'reboot_pending' => 0,
                'health' => 'ok',
            ];
        }
        $aid = (int)($a['id'] ?? 0);
        $agentClient[$aid] = $k;
        $clients[$k]['devices']++;
        $kpis['devices']++;
        if (!empty($a['_online'])) { $clients[$k]['online']++; $kpis['online']++; }
        else                       { $clients[$k]['offline']++; $kpis['offline']++; }

        if ($patchOn && isset($patchFleet[$aid])) {
            $p = $patchFleet[$aid];
            if ((int)($p['pending_count'] ?? 0) > 0)  { $clients[$k]['patch_pending']++;  $kpis['patch_devices_pending']++; }
            if ((int)($p['critical_count'] ?? 0) > 0) { $clients[$k]['patch_critical']++; $kpis['patch_devices_critical']++; }
            if ((int)($p['reboot_pending'] ?? 0) === 1) { $clients[$k]['reboot_pending']++; $kpis['reboot_pending']++; }
        }
    }

    foreach ($alerts as $al) {
        $sev = in_array($al['severity'] ?? '', ['critical', 'warning', 'info'], true) ? $al['severity'] : 'warning';
        $kpis['alerts_' . $sev]++;
        // Per-client attribution only for agents in the (non-archived) fleet we were handed.
        $k = $agentClient[(int)($al['agent_id'] ?? 0)] ?? null;
        if ($k !== null && $sev !== 'info') $clients[$k]['alerts_' . $sev]++;
    }

    foreach ($clients as &$c) {
        if ($c['alerts_critical'] > 0 || $c['patch_critical'] > 0) {
            $c['health'] = 'critical';
        } elseif ($c['offline'] > 0 || $c['alerts_warning'] > 0 || $c['patch_pending'] > 0 || $c['reboot_pending'] > 0) {
            $c['health'] = 'warning';
        }
    }
    unset($c);

    // Worst first, then by name for a stable, scannable board.
    $rank = ['critical' => 0, 'warning' => 1, 'ok' => 2];
    $rows = array_values($clients);
    usort($rows, static function ($a, $b) use ($rank) {
        $r = $rank[$a['health']] <=> $rank[$b['health']];
        return $r !== 0 ? $r : strcasecmp($a['name'], $b['name']);
    });

    return ['kpis' => $kpis, 'clients' => $rows, 'empty' => $agents === []];
}

/**
 * Phase 1.3 visibility slice — fleet agent-version snapshot (READ-ONLY, PURE).
 *
 * Folds the fleet rows into the version picture the (future, gated) agent rollout needs: how many
 * devices run each agent version, how many report no version at all, and — when an auto-update
 * target is configured — how many sit below it. PURE: version comparison is PHP's version_compare
 * over the reported strings; devices with an empty/unknown version are counted separately and are
 * NEVER counted "below target" (an unknown version is unknown, not old).
 *
 * @param array  $agents        fleet rows carrying `agent_version` (and page-computed `_online`)
 * @param string $targetVersion cfg agent_update.target_version ('' = no target configured)
 * @return array ['versions' => [version => count, desc by count], 'unknown' => int,
 *                'below_target' => int|null (null when no target), 'target' => string]
 */
function noc_version_snapshot(array $agents, string $targetVersion): array
{
    $versions = [];
    $unknown = 0;
    $below = 0;
    $target = trim($targetVersion);
    foreach ($agents as $a) {
        $v = trim((string)($a['agent_version'] ?? ''));
        if ($v === '') { $unknown++; continue; }
        $versions[$v] = ($versions[$v] ?? 0) + 1;
        if ($target !== '' && version_compare($v, $target, '<')) $below++;
    }
    arsort($versions);
    return [
        'versions'     => $versions,
        'unknown'      => $unknown,
        'below_target' => $target !== '' ? $below : null,
        'target'       => $target,
    ];
}
