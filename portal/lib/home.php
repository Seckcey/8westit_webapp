<?php
/** Read-only Home presentation. Client/setup facts remain tenant scoped; no progress is stored. */
declare(strict_types=1);

/** Last five distinct remote handoffs for this operator, never a claim of session success. */
function mp_home_recent_endpoints_read(PDO $pdo, int $tenantId, int $userId): array
{
    if ($userId <= 0) throw new InvalidArgumentException('Recent computers require an operator.');
    return tenant_query($pdo,
        "SELECT a.id, a.hostname, a.display_name, a.last_seen_at, a.heartbeat_secs,
                c.name AS client_name, MAX(l.created_at) AS last_opened_at
           FROM audit_log l
           JOIN agents a ON a.id = l.agent_id AND a.tenant_id = ?
           LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE l.tenant_id = ? AND l.user_id = ? AND l.action = 'remote_open'
            AND a.is_archived = 0
          GROUP BY a.id, a.hostname, a.display_name, a.last_seen_at, a.heartbeat_secs, c.name
          ORDER BY last_opened_at DESC, MAX(l.id) DESC
          LIMIT 5",
        [$tenantId, $tenantId, $tenantId, $userId], $tenantId
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** IDs and safe names only. An installer key/token is never selected for the Home screen. */
function mp_home_clients_read(PDO $pdo, int $tenantId): array
{
    return tenant_query($pdo,
        'SELECT c.id, c.tenant_id, c.name, c.created_at FROM clients c WHERE c.tenant_id = ? ORDER BY c.name, c.id',
        [$tenantId], $tenantId
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** An active, unexpired link is preparation, never evidence that a computer connected. */
function mp_home_setups_read(PDO $pdo, int $tenantId, string $nowUtc): array
{
    return tenant_query($pdo,
        'SELECT k.id, k.client_id, c.tenant_id
           FROM enrollment_keys k JOIN clients c ON c.id = k.client_id AND c.tenant_id = ?
          WHERE c.tenant_id = ? AND k.is_active = 1 AND (k.expires_at IS NULL OR k.expires_at > ?)
          ORDER BY k.id DESC',
        [$tenantId, $tenantId, $nowUtc], $tenantId
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Friendly greeting in the operator's preferred timezone; never derive a name from an email address. */
function mp_home_greeting(array $user, string $timezone, int $now): string
{
    try { $zone = new DateTimeZone($timezone); } catch (Throwable $e) { $zone = new DateTimeZone('UTC'); }
    $hour = (int)(new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $name = trim((string)($user['full_name'] ?? ''));
    $first = $name === '' ? '' : (string)(preg_split('/\s+/u', $name)[0] ?? '');
    return $greeting . ($first !== '' ? ', ' . $first : '') . '.';
}

function mp_home_initials(string $name): string
{
    $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $initials = '';
    foreach (array_slice($words, 0, 2) as $word) $initials .= mb_substr($word, 0, 1);
    return mb_strtoupper($initials !== '' ? $initials : '?');
}

/**
 * PURE view model from already-scoped readers. The tenant filter is defensive, not an SQL substitute.
 * A missing source stays unknown; zero work never means all systems are healthy.
 */
function mp_home_snapshot(
    int $tenantId,
    array $clients,
    array $agents,
    array $setups,
    array $queue,
    array $sources = [],
    int $networkAlerts = 0
): array {
    if ($tenantId <= 0) throw new InvalidArgumentException('Home requires a tenant.');
    $availability = array_merge(['clients' => true, 'agents' => true, 'setups' => true, 'alerts' => true], $sources);
    $clientMap = [];
    foreach ($clients as $client) {
        $id = (int)($client['id'] ?? 0);
        if ($id <= 0 || (int)($client['tenant_id'] ?? 0) !== $tenantId) continue;
        $name = trim((string)($client['name'] ?? '')) ?: 'Unnamed client';
        $clientMap[$id] = [
            'id' => $id, 'name' => $name, 'initials' => mp_home_initials($name),
            'created_at' => (string)($client['created_at'] ?? ''), 'computers' => 0, 'online' => 0,
            'checked_in' => 0, 'issues' => 0, 'restart_only' => true, 'enrollment_id' => null,
            'setup_allowed' => !mp_house_reclaim_client_row_reserved($client),
            'href' => 'client.php?id=' . $id,
        ];
    }
    $ownedAgents = [];
    foreach ($agents as $agent) {
        $id = (int)($agent['id'] ?? 0);
        if ($id <= 0 || (int)($agent['tenant_id'] ?? 0) !== $tenantId || !empty($agent['is_archived'])) continue;
        $ownedAgents[$id] = $agent;
        $clientId = (int)($agent['client_id'] ?? 0);
        if (!isset($clientMap[$clientId])) continue;
        $clientMap[$clientId]['computers']++;
        if (!empty($agent['_online'])) $clientMap[$clientId]['online']++;
        // A registered record without a check-in is not a completed connection.
        if (!empty($agent['last_seen_at'])) $clientMap[$clientId]['checked_in']++;
    }
    foreach ($setups as $setup) {
        $clientId = (int)($setup['client_id'] ?? 0);
        $keyId = (int)($setup['id'] ?? 0);
        if ($keyId <= 0 || (int)($setup['tenant_id'] ?? 0) !== $tenantId || !isset($clientMap[$clientId])) continue;
        $clientMap[$clientId]['enrollment_id'] = max((int)$clientMap[$clientId]['enrollment_id'], $keyId);
    }
    $items = [];
    foreach (($queue['items'] ?? []) as $item) {
        $agentId = (int)($item['agent_id'] ?? 0);
        if (!isset($ownedAgents[$agentId])) continue;
        $items[] = $item;
        $clientId = (int)($ownedAgents[$agentId]['client_id'] ?? 0);
        if (!isset($clientMap[$clientId])) continue;
        $clientMap[$clientId]['issues']++;
        if (($item['kind'] ?? '') !== 'patch' || stripos((string)($item['title'] ?? ''), 'restart') === false) {
            $clientMap[$clientId]['restart_only'] = false;
        }
    }
    $pending = [];
    foreach ($clientMap as &$client) {
        if (!$availability['agents']) {
            $client['status'] = 'Connection status unavailable'; $client['tone'] = 'neutral';
        } elseif ($client['checked_in'] === 0 && $client['setup_allowed']) {
            $client['status'] = 'Finish setup'; $client['tone'] = 'setup';
            if ($availability['setups']) $pending[] = $client;
        } elseif ($client['checked_in'] === 0) {
            $client['status'] = 'No computers assigned'; $client['tone'] = 'neutral';
        } elseif ($client['issues'] > 0) {
            $client['status'] = $client['restart_only'] ? 'Restart waiting' : 'Needs attention';
            $client['tone'] = $client['restart_only'] ? 'warning' : 'attention';
        } elseif ($client['online'] < $client['computers']) {
            $client['status'] = ($client['computers'] - $client['online']) . ' offline'; $client['tone'] = 'neutral';
        } else {
            // Deliberately a connection fact, not an inferred health score.
            $client['status'] = 'Computers online'; $client['tone'] = 'online';
        }
    }
    unset($client);
    usort($pending, static function (array $a, array $b): int {
        $keyOrder = (int)$b['enrollment_id'] <=> (int)$a['enrollment_id'];
        return $keyOrder !== 0 ? $keyOrder : ($b['id'] <=> $a['id']);
    });
    foreach ($pending as &$client) {
        $client['href'] = $client['enrollment_id'] !== null
            ? 'deploy.php?resume=' . $client['enrollment_id']
            : 'deploy.php?client_id=' . $client['id'];
        $client['description'] = $client['enrollment_id'] !== null ? 'Waiting for first connection' : 'Ready for its first computer';
    }
    unset($client);
    $setup = $pending[0] ?? null;
    $networkAlerts = max(0, $networkAlerts);
    // The same headline as Needs attention, even when its displayed list reaches the cap.
    // Reject the aggregate if a defensive ownership check discarded any supplied row.
    $attentionCount = count($items) === count($queue['items'] ?? [])
        ? max(count($items), (int)($queue['total_before_cap'] ?? count($items))) : count($items);
    return [
        'clients' => array_values($clientMap), 'items' => $items, 'top_items' => array_slice($items, 0, 3),
        'attention_count' => $attentionCount + $networkAlerts, 'network_alerts' => $networkAlerts,
        'updates_count' => count(array_filter($items, static fn(array $item): bool => ($item['kind'] ?? '') === 'patch')),
        'online_count' => count(array_filter($ownedAgents, static fn(array $agent): bool => !empty($agent['_online']))),
        'attention_limited' => !empty($queue['truncated']) || !empty($sources['alerts_limited']),
        'setup' => $setup, 'pending_clients' => $pending, 'setup_count' => count($pending), 'sources' => $availability,
        'can_show_empty' => $availability['clients'] && $availability['agents'] && $availability['alerts'],
        'computer_count' => count($ownedAgents),
    ];
}

/**
 * First-run step 1 ("Add a client") from mp_home_snapshot(): whether the client list loaded, and whether
 * at least one client can take a computer. The reserved house row cannot (setup_allowed is false), so a
 * workspace whose only client is that row has not done step 1. When the list did not load, nothing is claimed.
 *
 * @return array{known: bool, has_client: bool}
 */
function mp_home_first_step_clients(array $home): array
{
    $known = (bool)($home['sources']['clients'] ?? false);
    $ready = $known && array_filter(
        is_array($home['clients'] ?? null) ? $home['clients'] : [],
        static fn(array $client): bool => !empty($client['setup_allowed'])
    ) !== [];
    return ['known' => $known, 'has_client' => $ready];
}

/**
 * Names and addresses for the first-run route (resources/views/home_first_steps.php), from
 * mp_home_snapshot(). It decides nothing about what is done: it only saves the person a question.
 * One client that can take a computer: step 1 shows its name and step 2 opens Add a computer for it.
 * Several: step 1 says how many, and step 2 asks which one. A setup link that is still waiting: step 2
 * continues that link. Home and Get set up both take the route from here, so they cannot disagree. $guided is true for an administrator
 * of a new MSP that has not finished Get set up, so both buttons stay on that path.
 *
 * @return array{client_href: string, computer_href: string, client_name: string, link_ready: bool}
 */
function mp_home_first_steps_route(array $home, bool $guided = false, bool $canReopen = true): array
{
    // $canReopen is false for a technician: reopening a setup link is an administrator's (deploy.php
    // refuses resume= for anyone else), so their step 2 opens Add a computer for the client that is
    // waiting, where they make a link of their own, and nothing claims a link is ready for them.
    $usable = array_values(array_filter(
        is_array($home['clients'] ?? null) ? $home['clients'] : [],
        static fn(array $client): bool => !empty($client['setup_allowed'])
    ));
    $query = $guided ? ['onboarding' => '1'] : [];
    $link = 0;
    $linkClient = 0;
    foreach ($usable as $client) {
        if ((int)($client['enrollment_id'] ?? 0) > $link) {
            $link = (int)$client['enrollment_id'];
            $linkClient = (int)$client['id'];
        }
    }
    if ($link > 0 && $canReopen) $query['resume'] = $link;
    elseif ($link > 0) $query['client_id'] = $linkClient;
    elseif (count($usable) === 1) $query['client_id'] = (int)$usable[0]['id'];
    if (!$canReopen) $link = 0;
    return [
        'client_href' => $guided ? 'clients.php?onboarding=1' : 'clients.php?add=1',
        'computer_href' => 'deploy.php' . ($query ? '?' . http_build_query($query) : ''),
        'client_name' => count($usable) === 1 ? (string)$usable[0]['name'] : (count($usable) > 1 ? count($usable) . ' clients' : ''),
        'link_ready' => $link > 0,
    ];
}
