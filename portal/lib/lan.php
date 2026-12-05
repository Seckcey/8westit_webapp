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
require_once __DIR__ . '/capabilities.php';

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
 * MAC → agent id, built from the agents' own reported NIC inventory (PURE).
 *
 * The second key for linking a discovered node to a managed agent. The first key, the agent's
 * `local_ip`, is not dependable: measured 2026-08-08, RALLS-HOME was discovered and online at
 * 192.168.0.56 with MAC 50:EB:F6:CE:A9:3A, its own inventory recorded exactly that IP and MAC, and
 * `matched_agent_id` was still NULL — so its device page could not offer a wake.
 *
 * A MAC claimed by MORE THAN ONE agent is dropped entirely. Guessing between them would badge the
 * wrong machine as managed and could aim a wake packet at another machine's NIC, so an ambiguous
 * MAC matches nothing at all.
 *
 * @param array $agentRows rows of ['id' => int, 'inventory' => decoded inventory array|null]
 */
function lan_agent_mac_map(array $agentRows): array
{
    $map = [];
    $ambiguous = [];
    foreach ($agentRows as $row) {
        $id = (int)($row['id'] ?? 0);
        if ($id <= 0) continue;
        $inv = $row['inventory'] ?? null;
        $nets = (is_array($inv) && isset($inv['network']) && is_array($inv['network'])) ? $inv['network'] : [];
        foreach ($nets as $n) {
            if (!is_array($n)) continue;
            $mac = lan_normalize_mac((string)($n['mac'] ?? ''));
            if ($mac === '') continue;
            if (isset($map[$mac]) && $map[$mac] !== $id) { $ambiguous[$mac] = true; continue; }
            $map[$mac] = $id;
        }
    }
    foreach (array_keys($ambiguous) as $mac) unset($map[$mac]);
    return $map;
}

/**
 * Which managed agent a discovered node IS, or null (PURE).
 *
 * Precedence: the scanner's own node → an address match → the inventory MAC map. Address before MAC
 * because an address match is a live fact about this scan, while the MAC map is a record of what an
 * agent once reported.
 */
function lan_node_match_id(array $node, int $reportingAgentId, ?int $ipMatchedId, array $macMap): ?int
{
    if (!empty($node['is_self'])) return $reportingAgentId;
    if ($ipMatchedId !== null) return $ipMatchedId;
    $mac = lan_normalize_mac((string)($node['mac'] ?? ''));
    if ($mac === '' || !isset($macMap[$mac])) return null;
    return (int)$macMap[$mac];
}

/**
 * Apply a sanitized report to lan_nodes (PDO-injected; the caller passes the reporting agent's
 * id + client). Reported nodes are upserted online; nodes previously reported BY THIS SCANNER
 * and absent from this report go offline. matched_agent_id is set when a node's IP belongs to an
 * enrolled, non-archived agent of the same client, else when its MAC matches one the agents have
 * reported in their inventory (the scanner's own is_self node matches itself).
 *
 * TENANT BOUNDARY (agents.tenant_id, the reporting agent's tenant): every read below is bounded by
 * it, so with a NULL client id a scanner can neither find nor rewrite another MSP's client-less
 * node, and matched_agent_id can only ever name an agent of the same tenant. The tenant is the one
 * lan_report.php bound for the reporting agent unless a caller passes it.
 */
function lan_upsert_report(PDO $pdo, int $agentId, ?int $clientId, array $clean, ?int $tenantId = null): void
{
    $tenantId = $tenantId ?? tenant_require();
    $seenIds = [];
    $matchStmt = $pdo->prepare(
        'SELECT id FROM agents WHERE tenant_id = ? AND client_id <=> ? AND local_ip = ? AND is_archived = 0
          ORDER BY id LIMIT 1'
    );

    // One read for the whole report: the client's agents and their reported NICs. Built once rather
    // than per node — a report carries up to 512 nodes.
    $macRows = $pdo->prepare(
        'SELECT a.id, i.data_json
           FROM agents a LEFT JOIN inventory i ON i.agent_id = a.id
          WHERE a.tenant_id = ? AND a.client_id <=> ? AND a.is_archived = 0
          ORDER BY a.id'
    );
    $macRows->execute([$tenantId, $clientId]);
    $agentRows = [];
    foreach ($macRows->fetchAll() as $r) {
        $agentRows[] = ['id' => (int)$r['id'], 'inventory' => json_decode((string)($r['data_json'] ?? ''), true)];
    }
    $macMap = lan_agent_mac_map($agentRows);
    // A node belongs to the tenant of the agent that reported it (lan_nodes.agent_id).
    $findByMac = $pdo->prepare(
        'SELECT n.id, n.mac FROM lan_nodes n JOIN agents a ON a.id = n.agent_id AND a.tenant_id = ?
          WHERE n.client_id <=> ? AND n.mac = ? AND n.mac <> \'\' ORDER BY n.id LIMIT 1');
    $findByIp = $pdo->prepare(
        'SELECT n.id, n.mac FROM lan_nodes n JOIN agents a ON a.id = n.agent_id AND a.tenant_id = ?
          WHERE n.client_id <=> ? AND n.ip = ? ORDER BY n.id LIMIT 1');

    foreach ($clean['nodes'] as $n) {
        // A discovered node that is actually one of ours gets linked, so the UI badges it
        // "managed" instead of offering discovery actions for it — and so a wake can find it.
        $ipMatched = null;
        if (empty($n['is_self'])) {
            $matchStmt->execute([$tenantId, $clientId, $n['ip']]);
            $m = $matchStmt->fetchColumn();
            if ($m !== false) $ipMatched = (int)$m;
        }
        $matched = lan_node_match_id($n, $agentId, $ipMatched, $macMap);

        if ($n['mac'] !== '') { $findByMac->execute([$tenantId, $clientId, $n['mac']]); }
        $found = $n['mac'] !== '' ? $findByMac->fetch() : false;
        if (!$found) { $findByIp->execute([$tenantId, $clientId, $n['ip']]); $found = $findByIp->fetch() ?: null; }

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
function lan_nodes_for_client(PDO $pdo, ?int $clientId, ?int $tenantId = null): array
{
    // Tenant boundary through the REPORTING agent (agents.tenant_id): a NULL client id must never
    // mean "every client-less node in every tenant".
    $s = $pdo->prepare(
        'SELECT n.* FROM lan_nodes n
           JOIN agents a ON a.id = n.agent_id AND a.tenant_id = ?
          WHERE n.client_id <=> ? ORDER BY n.is_online DESC, n.ip ASC'
    );
    $s->execute([$tenantId ?? tenant_require(), $clientId]);
    return $s->fetchAll();
}

/**
 * The address an agent can actually be reached at on its segment: its OWN reported local_ip when
 * it has one, else the IP a neighbouring agent DISCOVERED for it. PURE.
 *
 * agents.local_ip is not dependable — measured 2026-08-08, four of seven production agents carried
 * an empty local_ip while lan_nodes held a fresh, correct address for the same machines. Treating
 * "no local_ip" as "no address" made Wake-on-LAN unusable for exactly those machines. Discovery is
 * the second source, and it is measured on the wire rather than self-reported.
 */
function lan_effective_ip(array $row): string
{
    $local = (string)($row['local_ip'] ?? '');
    if (filter_var($local, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) return $local;
    $discovered = (string)($row['discovered_ip'] ?? '');
    if (filter_var($discovered, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) return $discovered;
    return '';
}

/**
 * The discovered node that IS this managed agent (newest wins), or null. PURE.
 * Only nodes explicitly linked by matched_agent_id count — an unlinked node is someone else's
 * machine, and guessing would aim a wake packet at the wrong MAC.
 */
function lan_agent_node(array $agentRow, array $nodes): ?array
{
    $id = (int)($agentRow['id'] ?? 0);
    if ($id <= 0) return null;
    $best = null;
    foreach ($nodes as $n) {
        if (!is_array($n)) continue;
        if (!isset($n['matched_agent_id']) || $n['matched_agent_id'] === null) continue;
        if ((int)$n['matched_agent_id'] !== $id) continue;
        if ($best === null
            || strcmp((string)($n['last_seen_at'] ?? ''), (string)($best['last_seen_at'] ?? '')) > 0) {
            $best = $n;
        }
    }
    return $best;
}

/**
 * The address + MAC a wake needs for a managed agent: ['ip' => string, 'mac' => string], either
 * possibly ''. PURE.
 *
 * MAC precedence is deliberate. When the agent reported which address it uses, lan_agent_mac()
 * resolved the matching NIC and that is the precise answer. When it did NOT, lan_agent_mac() falls
 * back to "first NIC carrying a MAC" — a guess that can land on a virtual or disconnected adapter,
 * and a wake packet sent to the wrong NIC is silently useless. The discovered MAC was observed on
 * the very segment the packet will be broadcast to, so it wins in that case.
 */
function lan_wake_target(array $agentRow, ?array $node, string $inventoryMac): array
{
    $local     = (string)($agentRow['local_ip'] ?? '');
    $reported  = filter_var($local, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    $nodeIp    = $node !== null ? (string)($node['ip'] ?? '') : '';
    if (filter_var($nodeIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) $nodeIp = '';
    $nodeMac   = $node !== null ? lan_normalize_mac((string)($node['mac'] ?? '')) : '';
    $inventory = lan_normalize_mac($inventoryMac);

    $mac = ($reported && $inventory !== '') ? $inventory : ($nodeMac !== '' ? $nodeMac : $inventory);
    return ['ip' => $reported ? $local : $nodeIp, 'mac' => $mac];
}

/**
 * Choose a Wake/Scan sender from candidate agent rows: the first ONLINE, job-capable agent whose
 * effective address sits in the target's /24. PURE apart from the injected online test.
 *
 * $isOnline is injected rather than called directly so this stays hermetically testable —
 * agent_is_online() lives in lib/render.php, which the page (not this lib) loads.
 */
function lan_pick_wol_sender(array $candidates, string $s24, callable $isOnline, string $jobType = 'wol_send'): ?array
{
    if ($s24 === '') return null;
    foreach ($candidates as $c) {
        if (!is_array($c)) continue;
        // Use the same closed contract as mint/claim. Platform labels, including a future Linux
        // agent or an ambiguous/unknown row, can never make a candidate job-capable by omission.
        // $jobType is the job the sender is being picked FOR: a computer that can send a wake
        // packet is not thereby able to run an install (lan_deploy needs its own capability).
        if (!mp_agent_job_decision($c, $jobType)['ok']) continue;
        $ip = lan_effective_ip($c);
        if ($ip === '' || lan_subnet24($ip) !== $s24) continue;
        if ($isOnline($c)) return $c;
    }
    return null;
}

/**
 * Find a live Wake/Scan sender for a /24: an ONLINE, non-archived agent of the same client whose
 * effective address (reported OR discovered — see lan_effective_ip) sits in the target's /24.
 * Returns the agent row or null. The packet has to be broadcast by someone awake on the segment —
 * when this returns null there is legitimately no one to send it (the "more than one node" rule).
 * NOTE: uses agent_is_online() from lib/render.php — every current caller is a render-loaded
 * page (network.php, agent.php), which is also why this is not a web API helper.
 */
function lan_wol_sender_for(PDO $pdo, ?int $clientId, string $ip, ?int $tenantId = null, string $jobType = 'wol_send'): ?array
{
    $s24 = lan_subnet24($ip);
    if ($s24 === '') return null;
    // The /24 filter is applied by lan_pick_wol_sender over the EFFECTIVE address, so it cannot be
    // pushed into SQL against local_ip alone — that is the filter that hid every blank-local_ip
    // agent from this lookup. One client's non-archived fleet is a small set.
    $cand = $pdo->prepare(
        'SELECT a.id, a.hostname, a.os_name, a.capabilities_json,
                a.last_seen_at, a.heartbeat_secs, a.local_ip,
                (SELECT n.ip FROM lan_nodes n
                  WHERE n.matched_agent_id = a.id AND n.client_id <=> a.client_id
                  ORDER BY n.last_seen_at DESC LIMIT 1) AS discovered_ip
           FROM agents a
          WHERE a.tenant_id = ? AND a.client_id <=> ? AND a.is_archived = 0
          ORDER BY a.id'
    );
    // Tenant boundary on agents.tenant_id: with a NULL client id, `client_id <=> NULL` alone matched
    // every client-less agent in EVERY tenant, so another MSP's computer could be picked to send.
    $cand->execute([$tenantId ?? tenant_require(), $clientId]);
    return lan_pick_wol_sender($cand->fetchAll(), $s24, 'agent_is_online', $jobType);
}

/**
 * The enrollment key (deployment) a network install may use: it must belong to $clientId, and that
 * client to $tenantId. A client-less key has no tenant and is never usable here. Null when not found.
 */
function lan_deploy_deployment_row(PDO $pdo, int $deploymentId, int $clientId, int $tenantId): ?array
{
    if ($deploymentId <= 0 || $clientId <= 0) return null;
    $s = tenant_prepare($pdo,
        'SELECT k.* FROM enrollment_keys k
           JOIN clients c ON c.id = k.client_id AND c.tenant_id = ?
          WHERE k.id = ? AND k.client_id = ?', $tenantId);
    $s->execute([$tenantId, $deploymentId, $clientId]);
    $row = $s->fetch();
    return $row ?: null;
}

/**
 * One discovered node a network install may target: it must belong to $clientId, and that client to
 * $tenantId. Null when not found, so a node of another client or another MSP is never a target.
 */
function lan_deploy_target_node(PDO $pdo, int $nodeId, int $clientId, int $tenantId): ?array
{
    if ($nodeId <= 0 || $clientId <= 0) return null;
    $s = tenant_prepare($pdo,
        'SELECT n.id, n.client_id, n.ip, n.os_guess, n.is_online, n.matched_agent_id FROM lan_nodes n
           JOIN clients c ON c.id = n.client_id AND c.tenant_id = ?
          WHERE n.id = ? AND n.client_id = ?', $tenantId);
    $s->execute([$tenantId, $nodeId, $clientId]);
    $row = $s->fetch();
    return $row ?: null;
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
 * Did a wake actually work? PURE. Returns ['state' => …, 'seconds' => int|null] where state is
 * 'none' (nothing sent), 'woke', 'waiting' (sent recently, nothing yet) or 'no_response'.
 *
 * WHY THIS EXISTS. The portal said "Wake packet queued" and then never mentioned it again, so a
 * machine that CANNOT wake looked exactly like one that did. Wake-on-LAN needs firmware wake
 * enabled, the NIC's magic-packet setting, and Windows Fast Startup off — none of which Milepost can
 * see, and all of which are commonly unset (they were unset on every RPM machine). What Milepost CAN
 * see is whether the machine came back, and saying that plainly is the difference between a
 * diagnosis and a shrug.
 *
 * A check-in from BEFORE the packet proves nothing — it is the stale timestamp that was already
 * there — so only a check-in at or after the send counts.
 *
 * @param ?int $sentTs     unix ts from the job's successful finished_at, or null if unconfirmed
 * @param ?int $lastSeenTs unix ts of the target's last check-in, or null if it has never checked in
 */
function lan_wake_verdict(?int $sentTs, ?int $lastSeenTs, int $nowTs, int $graceSec,
                          ?string $jobStatus = null, ?int $jobExitCode = null): array
{
    // No audit/job evidence at all means no wake to assess. Once a job is known, however, only a
    // successful terminal result with exit code zero AND a valid finish time proves a packet was sent.
    if ($sentTs === null && $jobStatus === null && $jobExitCode === null) {
        return ['state' => 'none', 'seconds' => null];
    }

    if ($jobStatus !== 'done' || $jobExitCode !== 0 || $sentTs === null) {
        return [
            'state' => 'not_sent',
            'seconds' => null,
            'job_status' => $jobStatus ?? 'unknown',
            'exit_code' => $jobExitCode,
        ];
    }
    if ($lastSeenTs !== null && $lastSeenTs >= $sentTs) {
        return ['state' => 'woke', 'seconds' => $lastSeenTs - $sentTs];
    }
    if (($nowTs - $sentTs) <= $graceSec) return ['state' => 'waiting', 'seconds' => $nowTs - $sentTs];
    return ['state' => 'no_response', 'seconds' => $nowTs - $sentTs];
}

/** Operator-facing sentence for a wake verdict — names the real suspects instead of shrugging. */
function lan_wake_verdict_text(array $verdict): string
{
    switch ($verdict['state']) {
        case 'not_sent':
            $st = (string)($verdict['job_status'] ?? '');
            $exit = $verdict['exit_code'] ?? null;
            return 'Milepost cannot confirm that the wake was sent — the sending job did not finish '
                 . 'successfully with a recorded finish time'
                 . ($st !== '' ? ' (status ' . $st : '')
                 . ($exit !== null ? ', exit ' . (int)$exit : '')
                 . ($st !== '' ? ')' : '')
                 . '. Do not troubleshoot this computer\'s wake settings until a successful send is recorded.';
        case 'woke':
            return 'Woke — this computer checked in ' . (int)$verdict['seconds'] . 's after the wake packet.';
        case 'waiting':
            return 'Wake packet sent ' . (int)$verdict['seconds'] . 's ago — waiting for it to check in.';
        case 'no_response':
            return 'No response ' . (int)round($verdict['seconds'] / 60) . ' minutes after the wake packet. '
                 . 'Wake-on-LAN has to be enabled on the computer itself: BIOS/UEFI wake-on-LAN, the network '
                 . 'adapter\'s "allow this device to wake the computer" and magic-packet settings, and Windows '
                 . 'Fast Startup turned OFF. Milepost cannot see or change any of those.';
    }
    return '';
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

/** Use the job writer's UTC clock, including the fraction needed when a review crosses a second. */
function lan_install_db_time(PDO $pdo): float
{
    return (float)$pdo->query('SELECT UNIX_TIMESTAMP(CURRENT_TIMESTAMP(6))')->fetchColumn();
}

/** Check a client choice against the tenant before looking up any of its records. */
function lan_install_client_exists(PDO $pdo, int $tenantId, int $clientId): bool
{
    return tenant_query($pdo, 'SELECT id FROM clients WHERE tenant_id=? AND id=?',
        [$tenantId, $clientId], $tenantId)->fetchColumn() !== false;
}

/** Read last-seen identities by node ID, including name, IP and MAC, for this client and tenant. */
function lan_install_node_details(PDO $pdo, int $tenantId, int $clientId, array $nodeIds): array
{
    if (!$nodeIds) return [];
    $marks = implode(',', array_fill(0, count($nodeIds), '?'));
    $rows = tenant_query($pdo, "SELECT n.id, n.ip, n.mac, n.hostname, n.is_online, n.os_guess, n.matched_agent_id
        FROM lan_nodes n JOIN clients c ON c.id=n.client_id AND c.tenant_id=?
        WHERE n.client_id=? AND n.id IN ($marks) ORDER BY n.id",
        [$tenantId, $clientId, ...$nodeIds], $tenantId);
    return array_column($rows->fetchAll(), null, 'id');
}

/** Read this tenant's deploy account metadata and last use, grouped by client. */
function lan_install_accounts(PDO $pdo, int $tenantId): array
{
    $rows = tenant_query($pdo, 'SELECT cr.id, cr.client_id, cr.label, cr.username, cr.last_used_at
        FROM lan_deploy_creds cr JOIN clients c ON c.id=cr.client_id AND c.tenant_id=?
        ORDER BY cr.label, cr.id', [$tenantId], $tenantId);
    $accounts = [];
    foreach ($rows as $row) $accounts[(int)$row['client_id']][] = $row;
    return $accounts;
}

/** Resolve only the label of one saved account owned by the selected client and tenant. */
function lan_install_account_label(PDO $pdo, int $tenantId, int $clientId, int $id): ?string
{
    $label = tenant_query($pdo, 'SELECT cr.label FROM lan_deploy_creds cr
        JOIN clients c ON c.id=cr.client_id AND c.tenant_id=? WHERE cr.client_id=? AND cr.id=?',
        [$tenantId, $clientId, $id], $tenantId)->fetchColumn();
    return $label === false ? null : (string)$label;
}

/** Within the caller's transaction lock the sender and check the selected IPs for active targets with a current read. */
function lan_install_targets_busy(PDO $pdo, int $tenantId, int $clientId, int $senderId, array $ips): bool
{
    $sender = tenant_query($pdo, 'SELECT a.id FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.id=? AND a.tenant_id=? AND a.client_id=? AND a.is_archived=0 FOR UPDATE',
        [$tenantId, $senderId, $tenantId, $clientId], $tenantId);
    if ($sender->fetchColumn() === false) throw new RuntimeException('Sending computer unavailable.');
    $marks = implode(',', array_fill(0, count($ips), '?'));
    return tenant_query($pdo, "SELECT t.id FROM lan_install_targets t
        JOIN clients c ON c.id=t.client_id AND c.tenant_id=?
        JOIN jobs j ON j.id=t.job_id AND j.job_type='lan_install'
        WHERE t.client_id=? AND t.ip IN ($marks) AND t.state NOT IN ('installed','failed','skipped')
          AND j.status IN ('queued','running') LIMIT 1 FOR UPDATE",
        [$tenantId, $clientId, ...$ips], $tenantId)->fetchColumn() !== false;
}

/** Find the UTC creation second of the newest install covering any selected address for this client. */
function lan_install_last_created(PDO $pdo, int $tenantId, int $clientId, array $ips, bool $lock): ?int
{
    $marks = implode(',', array_fill(0, count($ips), '?'));
    $lockingRead = $lock ? ' FOR UPDATE' : '';
    $stamp = tenant_query($pdo, "SELECT TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',j.created_at) FROM lan_install_targets t
        JOIN clients c ON c.id=t.client_id AND c.tenant_id=?
        JOIN jobs j ON j.id=t.job_id AND j.job_type='lan_install'
        WHERE t.client_id=? AND t.ip IN ($marks) ORDER BY j.created_at DESC LIMIT 1" . $lockingRead,
        [$tenantId, $clientId, ...$ips], $tenantId)->fetchColumn();
    return $stamp === false ? null : (int)$stamp;
}

/** Read the selected client's newest target and job status at each IP, keyed by client and IP. */
function lan_install_latest_targets(PDO $pdo, int $tenantId, int $clientId): array
{
    $rows = tenant_query($pdo, "SELECT ranked.* FROM (
        SELECT t.*, j.status AS job_status,
               ROW_NUMBER() OVER (PARTITION BY t.ip ORDER BY t.id DESC) AS position_in_history
        FROM lan_install_targets t JOIN clients c ON c.id=t.client_id AND c.tenant_id=?
        JOIN jobs j ON j.id=t.job_id AND j.job_type='lan_install'
        JOIN agents a ON a.id=j.agent_id AND a.client_id=c.id AND a.tenant_id=c.tenant_id
        WHERE t.client_id=?
    ) AS ranked WHERE ranked.position_in_history=1", [$tenantId, $clientId], $tenantId);
    $latest = [];
    foreach ($rows as $row) {
        unset($row['position_in_history']);
        $latest[(int)$row['client_id']][$row['ip']] = $row;
    }
    return $latest;
}

/** Read first check-in times for the current client's matched computers in one query. */
function lan_install_enrollment_times(PDO $pdo, int $tenantId, int $clientId): array
{
    $rows = tenant_query($pdo, 'SELECT DISTINCT a.id, UNIX_TIMESTAMP(a.enrolled_at) AS enrolled_ts
        FROM lan_nodes n JOIN clients c ON c.id=n.client_id AND c.tenant_id=?
        JOIN agents a ON a.id=n.matched_agent_id AND a.client_id=c.id AND a.tenant_id=c.tenant_id
        WHERE n.client_id=? AND a.enrolled_at IS NOT NULL', [$tenantId, $clientId], $tenantId);
    $times = [];
    foreach ($rows as $row) $times[(int)$row['id']] = (int)$row['enrolled_ts'];
    return $times;
}

/** Read one tenant-owned network install job and its target rows with current matched-agent enrollment times. */
function lan_install_job_targets(PDO $pdo, int $tenantId, int $jobId): ?array
{
    $rows = tenant_query($pdo, "SELECT t.*, j.status AS job_status, m.enrolled_at
        FROM jobs j JOIN agents a ON a.id=j.agent_id AND a.tenant_id=?
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        LEFT JOIN lan_install_targets t ON t.job_id=j.id AND t.client_id=c.id
        LEFT JOIN lan_nodes n ON n.client_id=c.id AND n.ip=t.ip AND n.id=COALESCE(t.node_id,
            (SELECT seen.id FROM lan_nodes seen WHERE seen.client_id=c.id AND seen.ip=t.ip
               AND (t.mac IS NULL OR seen.mac=t.mac) ORDER BY seen.last_seen_at DESC, seen.id DESC LIMIT 1))
        LEFT JOIN agents m ON m.id=n.matched_agent_id AND m.client_id=c.id AND m.tenant_id=c.tenant_id
        WHERE j.id=? AND j.job_type='lan_install' ORDER BY t.id", [$tenantId, $jobId], $tenantId);
    $job = null;
    foreach ($rows as $row) {
        $job ??= ['id' => $jobId, 'status' => $row['job_status'], 'targets' => []];
        if ($row['id'] !== null) $job['targets'][] = $row;
    }
    return $job;
}

/** Read the highest job ID touching this client's /24 and its targets, independently of target insertion order. */
function lan_install_network_job(PDO $pdo, int $tenantId, int $clientId, string $s24): ?array
{
    if (lan_subnet24($s24 . '.0') === '') return null;
    $id = tenant_query($pdo, "SELECT j.id FROM lan_install_targets t
        JOIN clients c ON c.id=t.client_id AND c.tenant_id=?
        JOIN jobs j ON j.id=t.job_id AND j.job_type='lan_install'
        JOIN agents a ON a.id=j.agent_id AND a.client_id=c.id AND a.tenant_id=c.tenant_id
        WHERE t.client_id=? AND t.ip LIKE ? ORDER BY j.id DESC LIMIT 1",
        [$tenantId, $clientId, $s24 . '.%'], $tenantId)->fetchColumn();
    return $id === false ? null : lan_install_job_targets($pdo, $tenantId, (int)$id);
}
