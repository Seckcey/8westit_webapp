<?php
/**
 * Milepost — Phase 3: fleet software inventory + license tracking.
 *
 * The agent already collects installed software (inventory.data_json['software'] = [{name,version,
 * publisher}]). This lib aggregates it across the fleet and auto-counts license "seats used" by
 * matching each tracked license's match_name against that inventory. Portal-only; no agent change.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';   // Phase 7 / T-1: the scoping seam

/** Every non-archived agent's decoded software list, read once: [agent_id => [names…]]. */
function software_device_lists(): array
{
    $out = [];
    try {
        // T-SR: software inventory is part of a tenant's fleet view; scope through agents.tenant_id.
        $tid = tenant_require();
        $st = db()->prepare(
            'SELECT i.agent_id, i.data_json FROM inventory i
             JOIN agents a ON a.id = i.agent_id AND a.tenant_id = ? AND a.is_archived = 0'
        );
        $st->execute([$tid]);
        foreach ($st as $row) {
            $data = json_decode((string)$row['data_json'], true);
            $names = [];
            if (is_array($data) && !empty($data['software']) && is_array($data['software'])) {
                foreach ($data['software'] as $s) {
                    if (is_array($s)) $names[] = $s;   // keep {name,version,publisher}
                }
            }
            $out[(int)$row['agent_id']] = $names;
        }
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no software"
    catch (Throwable $e) { return []; }
    return $out;
}

/**
 * Aggregate installed software across the fleet → [{name, publisher, devices, versions[]}], most-
 * installed first. Optional case-insensitive substring $search. Each app counts once per device.
 */
function software_fleet_inventory(?string $search = null, int $limit = 1000): array
{
    $search = ($search !== null) ? trim($search) : '';
    $agg = [];
    foreach (software_device_lists() as $names) {
        $seen = [];
        foreach ($names as $s) {
            $name = trim((string)($s['name'] ?? ''));
            if ($name === '') continue;
            $key = mb_strtolower($name);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            if ($search !== '' && stripos($name, $search) === false) continue;
            if (!isset($agg[$key])) $agg[$key] = ['name' => $name, 'publisher' => (string)($s['publisher'] ?? ''), 'devices' => 0, 'versions' => []];
            $agg[$key]['devices']++;
            $v = trim((string)($s['version'] ?? ''));
            if ($v !== '' && count($agg[$key]['versions']) < 12 && !in_array($v, $agg[$key]['versions'], true)) $agg[$key]['versions'][] = $v;
        }
    }
    uasort($agg, static fn($a, $b) => ($b['devices'] <=> $a['devices']) ?: strcasecmp($a['name'], $b['name']));
    return array_slice(array_values($agg), 0, $limit);
}

/** Tracked licenses with computed seats_used (devices whose software matches match_name). */
function licenses_list(): array
{
    try { $rows = tenant_query(db(), 'SELECT * FROM software_licenses WHERE tenant_id = ? ORDER BY product', [tenant_require()])->fetchAll(); }
    catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no licenses"
    catch (Throwable $e) { return []; }
    if (!$rows) return [];
    // Build one lowercased name-blob per device, then substring-match each license (inventory read once).
    $blobs = [];
    foreach (software_device_lists() as $names) {
        $parts = [];
        foreach ($names as $s) $parts[] = mb_strtolower((string)($s['name'] ?? ''));
        $blobs[] = implode("\n", $parts);
    }
    foreach ($rows as &$r) {
        $needle = mb_strtolower(trim((string)$r['match_name']));
        $used = 0;
        if ($needle !== '') foreach ($blobs as $b) { if ($b !== '' && strpos($b, $needle) !== false) $used++; }
        $r['seats_used'] = $used;
    }
    return $rows;
}

/** Inventory with display metadata, under the same active-fleet boundary as software_device_lists(). */
function software_inventory_computers(): array
{
    try {
        return tenant_query(db(), 'SELECT i.agent_id, i.data_json, a.hostname, a.display_name,
                a.client_id, a.last_seen_at, c.name AS client_name
            FROM inventory i
            JOIN agents a ON a.id = i.agent_id AND a.tenant_id = ? AND a.is_archived = 0
            LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = a.tenant_id
            ORDER BY a.hostname, a.id', [tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
    catch (Throwable $e) { return []; }
}
