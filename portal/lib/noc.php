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
require_once __DIR__ . '/operator_language.php';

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
    $agentSite = [];     // agent_id => [client key, site label]
    $ckey = static fn ($cid) => $cid === null ? 'u' : 'c' . (int)$cid;

    foreach ($agents as $a) {
        $cid  = isset($a['client_id']) && $a['client_id'] !== null ? (int)$a['client_id'] : null;
        $k    = $ckey($cid);
        $site = trim((string)($a['site'] ?? ''));
        if ($site === '') $site = '(no site)';
        if (!isset($clients[$k])) {
            $clients[$k] = [
                'client_id' => $cid,
                'name'      => $cid === null ? '(unassigned)' : (string)($a['client_name'] ?? ('Client #' . $cid)),
                'devices' => 0, 'online' => 0, 'offline' => 0,
                'alerts_critical' => 0, 'alerts_warning' => 0,
                'patch_pending' => 0, 'patch_critical' => 0, 'reboot_pending' => 0,
                'health' => 'ok', 'sites' => [],
            ];
        }
        if (!isset($clients[$k]['sites'][$site])) {
            $clients[$k]['sites'][$site] = [
                'site' => $site, 'devices' => 0, 'online' => 0, 'offline' => 0,
                'alerts_critical' => 0, 'alerts_warning' => 0,
                'patch_pending' => 0, 'patch_critical' => 0, 'reboot_pending' => 0,
                'health' => 'ok',
            ];
        }
        $s =& $clients[$k]['sites'][$site];
        $aid = (int)($a['id'] ?? 0);
        $agentClient[$aid] = $k;
        $agentSite[$aid] = [$k, $site];
        $clients[$k]['devices']++;
        $s['devices']++;
        $kpis['devices']++;
        if (!empty($a['_online'])) { $clients[$k]['online']++; $s['online']++; $kpis['online']++; }
        else                       { $clients[$k]['offline']++; $s['offline']++; $kpis['offline']++; }

        if ($patchOn && isset($patchFleet[$aid])) {
            $p = $patchFleet[$aid];
            if ((int)($p['pending_count'] ?? 0) > 0)  { $clients[$k]['patch_pending']++;  $s['patch_pending']++;  $kpis['patch_devices_pending']++; }
            if ((int)($p['critical_count'] ?? 0) > 0) { $clients[$k]['patch_critical']++; $s['patch_critical']++; $kpis['patch_devices_critical']++; }
            if ((int)($p['reboot_pending'] ?? 0) === 1) { $clients[$k]['reboot_pending']++; $s['reboot_pending']++; $kpis['reboot_pending']++; }
        }
        unset($s);
    }

    foreach ($alerts as $al) {
        $sev = in_array($al['severity'] ?? '', ['critical', 'warning', 'info'], true) ? $al['severity'] : 'warning';
        $kpis['alerts_' . $sev]++;
        // Endpoint alerts attribute through the handed-in fleet. Network-device alerts carry their
        // own tenant-safe client/site labels and never inflate enrolled-computer device counts.
        $loc = null;
        if (in_array(($al['resource_kind'] ?? 'agent'), ['network_device','network_interface'], true)) {
            $cid = isset($al['client_id']) ? (int)$al['client_id'] : null;
            $k = $ckey($cid);
            $site = trim((string)($al['site_name'] ?? ''));
            if ($site === '') $site = '(no site)';
            if (!isset($clients[$k])) {
                $clients[$k] = [
                    'client_id'=>$cid,
                    'name'=>$cid === null ? '(unassigned)' : (string)($al['client_name'] ?? ('Client #' . $cid)),
                    'devices'=>0,'online'=>0,'offline'=>0,
                    'alerts_critical'=>0,'alerts_warning'=>0,
                    'patch_pending'=>0,'patch_critical'=>0,'reboot_pending'=>0,
                    'health'=>'ok','sites'=>[],
                ];
            }
            if (!isset($clients[$k]['sites'][$site])) {
                $clients[$k]['sites'][$site] = [
                    'site'=>$site,'devices'=>0,'online'=>0,'offline'=>0,
                    'alerts_critical'=>0,'alerts_warning'=>0,
                    'patch_pending'=>0,'patch_critical'=>0,'reboot_pending'=>0,'health'=>'ok',
                ];
            }
            $loc = [$k, $site];
        } else {
            $loc = $agentSite[(int)($al['agent_id'] ?? 0)] ?? null;
        }
        if ($loc !== null && $sev !== 'info') {
            $clients[$loc[0]]['alerts_' . $sev]++;
            $clients[$loc[0]]['sites'][$loc[1]]['alerts_' . $sev]++;
        }
    }

    $classify = static function (array $row): string {
        if ($row['alerts_critical'] > 0 || $row['patch_critical'] > 0) return 'critical';
        if ($row['offline'] > 0 || $row['alerts_warning'] > 0 || $row['patch_pending'] > 0 || $row['reboot_pending'] > 0) return 'warning';
        return 'ok';
    };
    $rank = ['critical' => 0, 'warning' => 1, 'ok' => 2];
    foreach ($clients as &$c) {
        $c['health'] = $classify($c);
        foreach ($c['sites'] as &$s2) $s2['health'] = $classify($s2);
        unset($s2);
        // Sites worst-first, then by name; flatten to a list for stable rendering.
        $siteRows = array_values($c['sites']);
        usort($siteRows, static function ($a, $b) use ($rank) {
            $r = $rank[$a['health']] <=> $rank[$b['health']];
            return $r !== 0 ? $r : strcasecmp($a['site'], $b['site']);
        });
        $c['sites'] = $siteRows;
    }
    unset($c);

    // Worst first, then by name for a stable, scannable board.
    $rank = ['critical' => 0, 'warning' => 1, 'ok' => 2];
    $rows = array_values($clients);
    usort($rows, static function ($a, $b) use ($rank) {
        $r = $rank[$a['health']] <=> $rank[$b['health']];
        return $r !== 0 ? $r : strcasecmp($a['name'], $b['name']);
    });

    return ['kpis' => $kpis, 'clients' => $rows, 'empty' => $agents === [] && $alerts === []];
}

/**
 * Phase 2.4 slice 3 — the board's actionable alert list (PURE fold; the ACTION itself is not here).
 *
 * Folds alerts_list('active', …) rows into the worst-first list the NOC renders with Acknowledge
 * buttons. This lib stays pure and decision-free: the acknowledge action is performed by the
 * browser against the EXISTING, already-reviewed alerts_action.php endpoint (session + CSRF +
 * audit live there) — no NOC file gains a write path.
 *
 * Ordering: severity (critical → warning → info), then unacknowledged before acked, then the
 * OLDEST open first — the longest-neglected problem tops the board. Capped at $limit with the
 * truncation reported honestly (`total` vs the returned rows), never silently.
 *
 * @param array $alerts alerts_list('active', …) rows (id, agent_id, severity, status, message,
 *                      opened_at, hostname, display_name)
 * @param int   $nowTs  current UTC unix time (injected — keeps the fold deterministic for tests)
 * @param int   $limit  max rows returned (>=1)
 * @return array ['rows' => list of ['id','agent_id','device','severity','status','message',
 *                                   'opened_at','age_min'|null],
 *                'total' => int, 'truncated' => bool]
 */
function noc_top_alerts(array $alerts, int $nowTs, int $limit = 10): array
{
    $sevRank = ['critical' => 0, 'warning' => 1, 'info' => 2];
    $rows = [];
    foreach ($alerts as $al) {
        if (!is_array($al)) continue;
        $id = (int)($al['id'] ?? 0);
        $status = (string)($al['status'] ?? '');
        if ($id <= 0 || !in_array($status, ['open', 'acked'], true)) continue;
        $sev = in_array($al['severity'] ?? '', ['critical', 'warning', 'info'], true) ? (string)$al['severity'] : 'warning';
        $opened = (string)($al['opened_at'] ?? '');
        $openedTs = $opened !== '' ? strtotime($opened . ' UTC') : false;
        $device = trim((string)($al['device'] ?? ''));
        if ($device === '') $device = trim((string)($al['display_name'] ?? ''));
        if ($device === '') $device = trim((string)($al['hostname'] ?? ''));
        if ($device === '') $device = 'agent#' . (int)($al['agent_id'] ?? 0);
        $language = mp_operator_alert_language($al);
        $age = mp_operator_age($opened, $nowTs);
        $rows[] = [
            'id'        => $id,
            'agent_id'  => (int)($al['agent_id'] ?? 0),
            'resource_kind' => (string)($al['resource_kind'] ?? 'agent'),
            'resource_url' => (string)($al['resource_url'] ?? ('agent.php?id=' . (int)($al['agent_id'] ?? 0))),
            'ack_action' => (string)($al['ack_action'] ?? 'ack'),
            'workflow_source' => (string)($al['workflow_source'] ?? (($al['resource_kind'] ?? 'agent') === 'network_device' ? 'network' : (($al['resource_kind'] ?? 'agent') === 'network_interface' ? 'network_rule' : 'endpoint'))),
            'assigned_user_id' => $al['assigned_user_id'] ?? null,
            'assigned_user_name' => $al['assigned_user_name'] ?? null,
            'muted_until' => $al['muted_until'] ?? null,
            'is_muted' => !empty($al['is_muted']),
            'device'    => $device,
            'severity'  => $sev,
            'status'    => $status,
            'message'   => (string)($al['message'] ?? ''),
            'title'     => $language['title'],
            'summary'   => $language['summary'],
            'age_label' => $age['label'],
            'opened_at' => $opened,
            // An unparseable timestamp yields null, shown as unknown — never a fabricated age.
            'age_min'   => ($openedTs !== false && $nowTs >= $openedTs) ? (int)floor(($nowTs - $openedTs) / 60) : null,
        ];
    }
    usort($rows, static function ($a, $b) use ($sevRank) {
        $r = $sevRank[$a['severity']] <=> $sevRank[$b['severity']];
        if ($r !== 0) return $r;
        $r = ($a['status'] === 'acked' ? 1 : 0) <=> ($b['status'] === 'acked' ? 1 : 0);
        if ($r !== 0) return $r;
        return strcmp($a['opened_at'], $b['opened_at']);   // oldest (longest-neglected) first
    });
    $total = count($rows);
    $limit = max(1, $limit);
    return ['rows' => array_slice($rows, 0, $limit), 'total' => $total, 'truncated' => $total > $limit];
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
