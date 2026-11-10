<?php
/**
 * All computers (public/computers.php): the read-only view model for one searchable list.
 *
 * Two parts. mp_computer_list_alert_counts() is the one reader: open alerts per computer for the
 * current workspace. Everything else is PURE and reshapes rows the page already loaded, so the page
 * and its test share one code path. Nothing here writes, queues, or decides who may do what.
 */
declare(strict_types=1);

/**
 * Open alerts per computer for ONE workspace: agent id => ['open' => n, 'critical' => n].
 *
 * "Open" means open or being reviewed, on a computer that is still managed, and not covered by an
 * ignore decision the team made on Needs attention, so the list and that page agree.
 *
 * Tenant boundary: `alerts` and `agents` inherit their tenant and sit outside the seam's closed
 * world, so the predicate on agents is explicit, exactly as the page's own fleet query writes it.
 * The clients join carries the same boundary for the client an ignore decision can name, and is
 * what lets the statement pass through the seam at all (the seam refuses SQL that names no scoped
 * table). SQL is inline in the seam call so the static tenancy guard can read it.
 *
 * Bounded: the newest 5,000 active alerts. A fleet past that is undercounted here, never overcounted.
 */
function mp_computer_list_alert_counts(PDO $pdo, int $tenantId): array
{
    if ($tenantId <= 0) throw new InvalidArgumentException('Alert counts require a workspace.');
    $rows = tenant_query($pdo,
        "SELECT al.id, al.agent_id, al.rule_key, al.severity, ag.tenant_id, c.id AS client_id
           FROM alerts al
           JOIN agents ag ON ag.id = al.agent_id AND ag.tenant_id = ? AND ag.is_archived = 0
           LEFT JOIN clients c ON c.id = ag.client_id AND c.tenant_id = ?
          WHERE al.status IN ('open','acked')
          ORDER BY al.id DESC
          LIMIT 5000",
        [$tenantId, $tenantId], $tenantId
    )->fetchAll(PDO::FETCH_ASSOC);
    if (function_exists('alert_ignore_attach')) $rows = alert_ignore_attach($pdo, $tenantId, $rows);

    $counts = [];
    foreach ($rows as $row) {
        // Defensive, not a substitute for the SQL predicate: a row from another workspace is dropped.
        if ((int)($row['tenant_id'] ?? 0) !== $tenantId || !empty($row['is_ignored'])) continue;
        $agentId = (int)$row['agent_id'];
        $counts[$agentId] ??= ['open' => 0, 'critical' => 0];
        $counts[$agentId]['open']++;
        if (($row['severity'] ?? '') === 'critical') $counts[$agentId]['critical']++;
    }
    return $counts;
}

/** "Microsoft Windows 11 Pro" reads as "Windows 11 Pro". Empty stays empty; nothing is invented. */
function mp_computer_list_system(?string $osName): string
{
    $name = trim((string)$osName);
    return trim((string)preg_replace('/^Microsoft\s+/i', '', $name));
}

/**
 * The person part of a Windows sign-in name: "HARBOR\dana.w" reads as "dana.w". The domain or computer
 * prefix is what makes the column too long to read; the full name stays in `user` for the filter and
 * the tooltip. A name without a prefix is returned as it is.
 */
function mp_computer_list_person(string $user): string
{
    $user = trim($user);
    $at = strrpos($user, '\\');
    if ($at === false) return $user;
    $person = substr($user, $at + 1);
    return $person !== '' ? $person : $user;
}

/**
 * PURE: a sign-in name as HTML that may wrap after a dot, underscore, hyphen, backslash or @, and
 * nowhere else inside a word ("dana.whitfield" wraps as "dana." / "whitfield", never "dana.whitfiel" / "d").
 * The text is escaped first; the only markup added is <wbr>. computers.js mirrors it for live updates.
 */
function mp_computer_list_breakable(string $text): string
{
    return (string)preg_replace('/([._\-\\\\@])(?=\S)/', '$1<wbr>', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
}

/**
 * PURE: what on this computer needs a person, as at most a handful of plain tags.
 *
 * Each tag: ['kind' => isolated|alerts|updates, 'tone' => urgent|caution, 'label', 'title', 'tab'].
 * `tab` names the computer-page section that deals with it (null when there is none). Missing data
 * yields no tag; it never yields a "healthy" tag. $alerts === null means the counts could not load.
 */
function mp_computer_list_needs(bool $isolated, ?array $alerts, ?array $patch): array
{
    $tags = [];
    if ($isolated) {
        $tags[] = ['kind' => 'isolated', 'tone' => 'urgent', 'label' => 'Isolated', 'tab' => null,
            'title' => 'Network quarantined — everything except 8 West management access is blocked.'];
    }
    $open = (int)($alerts['open'] ?? 0);
    if ($open > 0) {
        $critical = (int)($alerts['critical'] ?? 0);
        $tags[] = ['kind' => 'alerts', 'tone' => $critical > 0 ? 'urgent' : 'caution', 'tab' => 'timeline',
            'label' => $open . ($open === 1 ? ' alert' : ' alerts'),
            'title' => $open . ($open === 1 ? ' open alert' : ' open alerts') . ($critical > 0 ? ', ' . $critical . ' urgent' : '')];
    }
    if ($patch !== null) {
        $pending = (int)($patch['pending_count'] ?? 0);
        $critical = (int)($patch['critical_count'] ?? 0);
        $restart = (int)($patch['reboot_pending'] ?? 0) === 1;
        $restartNote = $restart ? '. A restart is also waiting' : '';
        if ($critical > 0) {
            $tags[] = ['kind' => 'updates', 'tone' => 'urgent', 'tab' => 'software',
                'label' => $critical . ($critical === 1 ? ' critical update' : ' critical updates'),
                'title' => $critical . ' critical or security ' . ($critical === 1 ? 'update is' : 'updates are') . ' waiting' . $restartNote];
        } elseif ($pending > 0) {
            $tags[] = ['kind' => 'updates', 'tone' => 'caution', 'tab' => 'software',
                'label' => $pending . ($pending === 1 ? ' update' : ' updates'),
                'title' => $pending . ($pending === 1 ? ' update is' : ' updates are') . ' waiting' . $restartNote];
        } elseif ($restart) {
            $tags[] = ['kind' => 'updates', 'tone' => 'caution', 'tab' => 'software', 'label' => 'Restart needed',
                'title' => 'A restart is needed to finish updates. Check with the person using it first.'];
        }
    }
    return $tags;
}

/**
 * PURE: one list row from an agent row the page already loaded and decided about.
 *
 * Expects `_online` (bool) on the row. Returns display strings plus `search`, the lowercase text
 * the filter field looks in: name, host name, client, site and system. The signed-in person is
 * searched too, from `user`, kept apart because the live refresh can change it. No address, token,
 * credential or remote-access id is ever placed in either.
 */
function mp_computer_list_row(array $agent, bool $isolated, ?array $alerts, ?array $patch): array
{
    $host = trim((string)($agent['hostname'] ?? ''));
    $display = trim((string)($agent['display_name'] ?? ''));
    $name = $display !== '' ? $display : ($host !== '' ? $host : 'Computer ' . (int)($agent['id'] ?? 0));
    $client = trim((string)($agent['client_name'] ?? ''));
    $site = trim((string)($agent['site'] ?? ''));
    $user = trim((string)($agent['last_user'] ?? ''));
    $system = mp_computer_list_system($agent['os_name'] ?? '');
    $seen = !empty($agent['last_seen_at']) ? strtotime($agent['last_seen_at'] . ' UTC') : false;
    $needs = mp_computer_list_needs($isolated, $alerts, $patch);
    $weight = 0;
    foreach ($needs as $tag) $weight += $tag['tone'] === 'urgent' ? 10 : 1;
    return [
        'id' => (int)($agent['id'] ?? 0),
        'name' => $name,
        'host' => ($host !== '' && strcasecmp($host, $name) !== 0) ? $host : '',
        'client' => $client,
        'client_id' => $client !== '' ? (int)($agent['client_id'] ?? 0) : 0,
        'site' => $site,
        'user' => $user,
        'person' => mp_computer_list_person($user),
        'system' => $system,
        'system_title' => trim((string)($agent['os_name'] ?? '') . ' ' . (string)($agent['os_version'] ?? '')),
        'online' => !empty($agent['_online']),
        'seen_ts' => $seen === false ? 0 : (int)$seen,
        'needs' => $needs,
        'needs_weight' => $weight,
        'attention' => $needs !== [],
        'search' => mb_strtolower(trim(implode(' ', array_filter([$name, $host, $client, $site, $system], static fn(string $part): bool => $part !== '')))),
    ];
}
