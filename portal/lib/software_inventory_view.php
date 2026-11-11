<?php
/** Pure projections of the already-scoped inventory. No database or access decisions. */
declare(strict_types=1);

function software_inventory_view(array $rows, ?int $clientId, string $app = ''): array
{
    $clients = []; $apps = []; $computers = [];
    foreach ($rows as $row) {
        $cid = (int)($row['client_id'] ?? 0);
        $clients[$cid] = $row['client_name'] ?: 'Unassigned';
        if ($clientId !== null && $cid !== $clientId) continue;
        $data = json_decode((string)$row['data_json'], true);
        $installed = is_array($data['software'] ?? null) ? $data['software'] : [];
        $seen = []; $matchingVersions = []; $matched = false;
        foreach ($installed as $entry) {
            if (!is_array($entry)) continue;
            $name = trim((string)($entry['name'] ?? ''));
            if ($name === '') continue;
            $key = mb_strtolower($name);
            $version = trim((string)($entry['version'] ?? ''));
            if (!isset($apps[$key])) $apps[$key] = ['name' => $name, 'publisher' => (string)($entry['publisher'] ?? ''), 'devices' => 0, 'versions' => []];
            if (!isset($seen[$key])) $apps[$key]['devices']++;
            $seen[$key] = true;
            if ($version !== '' && !in_array($version, $apps[$key]['versions'], true)) $apps[$key]['versions'][] = $version;
            if ($app !== '' && $key === mb_strtolower($app)) {
                $matched = true;
                if ($version !== '' && !in_array($version, $matchingVersions, true)) $matchingVersions[] = $version;
            }
        }
        if ($matched) $computers[] = ['id' => (int)$row['agent_id'], 'name' => $row['display_name'] ?: $row['hostname'],
            'client' => $clients[$cid], 'versions' => $matchingVersions, 'last_seen_at' => $row['last_seen_at']];
    }
    natcasesort($clients);
    uasort($apps, static fn($a, $b) => ($b['devices'] <=> $a['devices']) ?: strcasecmp($a['name'], $b['name']));
    return ['clients' => $clients, 'apps' => array_values($apps), 'computers' => $computers];
}
