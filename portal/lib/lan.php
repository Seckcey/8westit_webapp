<?php
/**
 * Milepost — LAN discovery (PR 1): config gate, report sanitization, and the lan_nodes upsert.
 *
 * The feature is OFF BY DEFAULT (config `lan_discovery.enabled`): while off, agents receive no
 * lan_scan heartbeat directive (so they never scan) and api/lan_report.php accepts-but-ignores
 * reports (so a stale agent never error-loops). "Malformed or missing config = off", same
 * fail-closed idiom as patch/winget.
 *
 * Data flow: an agent scans its own /24(s) and POSTs a report to api/lan_report.php →
 * lan_sanitize_report() (PURE: validates and normalizes every field; the agent payload is
 * untrusted) → lan_upsert_report() (PDO-INJECTED plumbing, like mp_job_insert: no db(), no cfg()
 * — the caller owns auth and the agent context).
 *
 * Upsert identity: (client_id, mac) when the MAC is known, else (client_id, ip). agent_id is
 * always the LAST reporting scanner — a network can have several Milepost agents over time, and
 * each scanner only ever marks ITS OWN previously-reported nodes offline, so two scanners on one
 * network can never flap each other's nodes.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** Master kill-switch (config lan_discovery.enabled). */
function lan_enabled(): bool
{
    $l = cfg('lan_discovery', []);
    return is_array($l) && !empty($l['enabled']);
}

/** Hours between periodic agent scans. Clamped 1..72; default 6. */
function lan_scan_interval_hours(): int
{
    $l = cfg('lan_discovery', []);
    $h = is_array($l) ? (int)($l['scan_interval_hours'] ?? 6) : 6;
    return max(1, min(72, $h));
}

/** The only OS classifications a report may carry ('' = unknown). */
function lan_os_guesses(): array
{
    return ['windows', 'windows?', 'linux/ssh', 'other'];
}

/** The only ports the agent probes / a report may list. */
function lan_probe_ports(): array
{
    return [22, 445, 3389, 5900];
}

/** Normalize a MAC to AA:BB:CC:DD:EE:FF, or '' when it is not a parseable MAC. */
function lan_normalize_mac(string $mac): string
{
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac) ?? '');
    if (strlen($hex) !== 12) return '';
    return implode(':', str_split($hex, 2));
}

/**
 * The /24 anchor of an IPv4 address ("10.0.0.7" → "10.0.0"), '' for anything else. Used to
 * group nodes into networks and to find a Wake/Scan sender: an online agent whose local_ip
 * shares the target's /24. Discovery never scans wider than a /24, so this grouping cannot
 * merge nodes the feature would treat as separate networks.
 */
function lan_subnet24(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return '';
    $p = explode('.', $ip);
    return $p[0] . '.' . $p[1] . '.' . $p[2];
}

/**
 * Validate + normalize an agent scan report (PURE — no DB, no config).
 * Returns ['nodes' => [cleanNode, ...], 'truncated' => bool] or null when the payload is
 * structurally unusable. Unknown keys are ignored; oversized reports are capped at 512 nodes
 * (with truncated=true) rather than rejected — a partial picture is still useful and the agent
 * already bounded itself.
 */
function lan_sanitize_report($data): ?array
{
    if (!is_array($data) || !isset($data['nodes']) || !is_array($data['nodes'])) return null;
    $out = [];
    $truncated = !empty($data['truncated']);
    foreach ($data['nodes'] as $n) {
        if (count($out) >= 512) { $truncated = true; break; }
        if (!is_array($n)) continue;
        $ip = trim((string)($n['ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) continue;
        $host = mb_substr(trim((string)($n['hostname'] ?? '')), 0, 128);
        $host = preg_replace('/[\x00-\x1F\x7F]/', '', $host) ?? '';
        $os = (string)($n['os_guess'] ?? '');
        if (!in_array($os, lan_os_guesses(), true)) $os = '';
        $ports = [];
        foreach ((array)($n['open_ports'] ?? []) as $p) {
            $p = (int)$p;
            if (in_array($p, lan_probe_ports(), true) && !in_array($p, $ports, true)) $ports[] = $p;
        }
        sort($ports);
        $out[] = [
            'ip'         => $ip,
            'mac'        => lan_normalize_mac((string)($n['mac'] ?? '')),
            'hostname'   => $host,
            'os_guess'   => $os,
            'open_ports' => implode(',', $ports),
            'is_gateway' => !empty($n['is_gateway']) ? 1 : 0,
            'is_self'    => !empty($n['is_self']),
        ];
    }
    return ['nodes' => $out, 'truncated' => $truncated];
}

/**
 * Apply a sanitized report to lan_nodes (PDO-injected; the caller passes the reporting agent's
 * id + client). Reported nodes are upserted online; nodes previously reported BY THIS SCANNER
 * and absent from this report go offline. matched_agent_id is set when a node's IP belongs to an
 * enrolled, non-archived agent of the same client (the scanner's own is_self node matches itself).
 */
function lan_upsert_report(PDO $pdo, int $agentId, ?int $clientId, array $clean): void
{
    $seenIds = [];
    $matchStmt = $pdo->prepare(
        'SELECT id FROM agents WHERE client_id <=> ? AND local_ip = ? AND is_archived = 0 LIMIT 1'
    );
    $findByMac = $pdo->prepare('SELECT id, mac FROM lan_nodes WHERE client_id <=> ? AND mac = ? AND mac <> \'\' LIMIT 1');
    $findByIp  = $pdo->prepare('SELECT id, mac FROM lan_nodes WHERE client_id <=> ? AND ip = ? LIMIT 1');

    foreach ($clean['nodes'] as $n) {
        // A discovered node that is actually one of ours gets linked, so the UI badges it
        // "managed" instead of offering discovery actions for it.
        $matched = null;
        if (!empty($n['is_self'])) {
            $matched = $agentId;
        } else {
            $matchStmt->execute([$clientId, $n['ip']]);
            $m = $matchStmt->fetchColumn();
            if ($m !== false) $matched = (int)$m;
        }

        if ($n['mac'] !== '') { $findByMac->execute([$clientId, $n['mac']]); }
        $found = $n['mac'] !== '' ? $findByMac->fetch() : false;
        if (!$found) { $findByIp->execute([$clientId, $n['ip']]); $found = $findByIp->fetch() ?: null; }

        if ($found) {
            // Keep a previously-learned MAC when this report doesn't have one.
            $mac = $n['mac'] !== '' ? $n['mac'] : (string)$found['mac'];
            $pdo->prepare(
                'UPDATE lan_nodes SET agent_id=?, ip=?, mac=?, hostname=?, os_guess=?, open_ports=?,
                    is_online=1, is_gateway=?, matched_agent_id=?, last_seen_at=NOW()
                 WHERE id=?'
            )->execute([$agentId, $n['ip'], $mac, $n['hostname'], $n['os_guess'], $n['open_ports'],
                        $n['is_gateway'], $matched, (int)$found['id']]);
            $seenIds[] = (int)$found['id'];
        } else {
            $pdo->prepare(
                'INSERT INTO lan_nodes (client_id, agent_id, ip, mac, hostname, os_guess, open_ports,
                    is_online, is_gateway, matched_agent_id, last_seen_at)
                 VALUES (?,?,?,?,?,?,?,1,?,?,NOW())'
            )->execute([$clientId, $agentId, $n['ip'], $n['mac'], $n['hostname'], $n['os_guess'],
                        $n['open_ports'], $n['is_gateway'], $matched]);
            $seenIds[] = (int)$pdo->lastInsertId();
        }
    }

    // Only THIS scanner's view goes stale — never another scanner's nodes.
    $off = 'UPDATE lan_nodes SET is_online=0 WHERE agent_id = ? AND is_online = 1';
    $params = [$agentId];
    if ($seenIds) {
        $off .= ' AND id NOT IN (' . implode(',', array_map('intval', $seenIds)) . ')';
    }
    $pdo->prepare($off)->execute($params);
}

/** All nodes for one client, newest-seen first (network.php). */
function lan_nodes_for_client(PDO $pdo, ?int $clientId): array
{
    $s = $pdo->prepare('SELECT * FROM lan_nodes WHERE client_id <=> ? ORDER BY is_online DESC, ip ASC');
    $s->execute([$clientId]);
    return $s->fetchAll();
}

/**
 * Find a live Wake/Scan sender for a /24: an ONLINE, non-archived agent of the same client
 * whose local_ip sits in the target's /24. Returns the agent row or null. The packet has to be
 * broadcast by someone awake on the segment — when this returns null there is legitimately no
 * one to send it (the "more than one node" rule).
 * NOTE: uses agent_is_online() from lib/render.php — every current caller is a render-loaded
 * page (network.php, agent.php), which is also why this is not a web API helper.
 */
function lan_wol_sender_for(PDO $pdo, ?int $clientId, string $ip): ?array
{
    $s24 = lan_subnet24($ip);
    if ($s24 === '') return null;
    $cand = $pdo->prepare(
        'SELECT id, hostname, os_name, last_seen_at, heartbeat_secs FROM agents
         WHERE client_id <=> ? AND is_archived = 0 AND local_ip LIKE ?'
    );
    $cand->execute([$clientId, $s24 . '.%']);
    foreach ($cand->fetchAll() as $c) {
        // Mac agents heartbeats but never run jobs (no execution surface) — a wake queued to
        // one would sit unclaimed forever, so only Windows (job-capable) agents can send.
        if (stripos((string)($c['os_name'] ?? ''), 'mac') !== false) continue;
        if (agent_is_online($c)) return $c;
    }
    return null;
}

/**
 * Best MAC address for a managed agent: the NIC whose IP is the agent's local_ip, else the
 * first NIC with a MAC, from the agent's decoded inventory JSON ('network' entries carry
 * {ipv4, mac}). '' when unknown — a WoL button must never be offered without one.
 */
function lan_agent_mac(array $agentRow, $inventory): string
{
    $nets = (is_array($inventory) && isset($inventory['network']) && is_array($inventory['network']))
        ? $inventory['network'] : [];
    $localIp = (string)($agentRow['local_ip'] ?? '');
    $fallback = '';
    foreach ($nets as $n) {
        if (!is_array($n)) continue;
        $mac = lan_normalize_mac((string)($n['mac'] ?? ''));
        if ($mac === '') continue;
        if ($localIp !== '' && (string)($n['ipv4'] ?? '') === $localIp) return $mac;
        if ($fallback === '') $fallback = $mac;
    }
    return $fallback;
}

/**
 * Is a discovered node a push-deploy target? Online, looks like Windows (SMB/RDP), and NOT
 * already Milepost-managed. PURE (used by network.php render + deploy queue).
 */
function lan_node_deployable(array $node): bool
{
    return !empty($node['is_online'])
        && empty($node['matched_agent_id'])
        && in_array((string)($node['os_guess'] ?? ''), ['windows', 'windows?'], true);
}
