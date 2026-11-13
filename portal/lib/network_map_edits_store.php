<?php
/**
 * Storage for administrators' network map edits (rules in network_map_edits.php). Every statement
 * goes through the tenancy seam with an explicit tenant predicate. The map builder never calls this.
 */
declare(strict_types=1);
require_once __DIR__ . '/network_map_edits.php';
require_once __DIR__ . '/network_map_store.php';

/** The page's edits: none until the migration is applied, and never an error that breaks the page. */
function network_map_edits_for_page(PDO $pdo, int $tenantId, int $clientId): array
{
    try {
        return network_map_edits_load($pdo, $tenantId, $clientId);
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        if (!($e instanceof PDOException && network_map_schema_missing($e))) error_log('[milepost] network map edits unavailable for the page: ' . get_class($e));
        return [];
    }
}

/** Decoded edits for one client. A value that is not a JSON object is ignored, never trusted. */
function network_map_edits_load(PDO $pdo, int $tenantId, int $clientId): array
{
    $out = [];
    foreach (tenant_query($pdo, 'SELECT e.edit_kind, e.subject_key, e.value_json, e.revision, e.updated_by, e.updated_at
            FROM network_map_edits e WHERE e.tenant_id = ? AND e.client_id = ? ORDER BY e.id LIMIT 1000', [$tenantId, $clientId], $tenantId)->fetchAll() as $row) {
        try { $value = json_decode((string)$row['value_json'], true, 4, JSON_THROW_ON_ERROR); }
        catch (Throwable $e) { continue; }
        if (!is_array($value)) continue;
        $out[] = ['kind' => (string)$row['edit_kind'], 'subject' => (string)$row['subject_key'], 'value' => $value,
            'revision' => (int)$row['revision'], 'updated_by' => $row['updated_by'] === null ? null : (int)$row['updated_by'], 'updated_at' => (string)$row['updated_at']];
    }
    return $out;
}

/**
 * Validate and store one change in one transaction, fenced on the map version the person saw: if the map
 * changed since, nothing is written. Returns the number of edits written.
 */
function network_map_edits_store(PDO $pdo, int $tenantId, int $clientId, int $userId, callable $plan, int $mapVersion, int $now): int
{
    if ($pdo->inTransaction()) throw new LogicException('network map edits need their own transaction');
    $pdo->beginTransaction();
    try {
        $current = tenant_query($pdo, 'SELECT m.map_version FROM network_maps m WHERE m.tenant_id = ? AND m.client_id = ? FOR UPDATE',
            [$tenantId, $clientId], $tenantId)->fetchColumn();
        if ($current === false) throw new NetworkMapEditRefused('This map is not available.', 404);
        if ((int)$current !== $mapVersion) throw new NetworkMapEditRefused('The map changed while you were looking at it. Reload and try again.', 409);
        // The current edits are read only now, under the map row's lock, so two people changing the
        // same map at once are checked one after the other (the manual-link cap, duplicate pairs).
        $ops = $plan(network_map_edits_load($pdo, $tenantId, $clientId));
        $at = network_map_db_time($now);
        $upsert = tenant_prepare($pdo, 'INSERT INTO network_map_edits
            (tenant_id, client_id, edit_kind, subject_key, value_json, revision, created_by, updated_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), revision = revision + 1,
                updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)', $tenantId);
        $remove = tenant_prepare($pdo, 'DELETE FROM network_map_edits WHERE tenant_id = ? AND client_id = ? AND edit_kind = ? AND subject_key = ?', $tenantId);
        $written = 0;
        foreach ($ops as $op) {
            if ($op['op'] === 'set') {
                $upsert->execute([$tenantId, $clientId, $op['kind'], $op['subject'], json_encode($op['value'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    $userId, $userId, $at, $at]);
            } else {
                $remove->execute([$tenantId, $clientId, $op['kind'], $op['subject']]);
            }
            $written++;
        }
        $pdo->commit();
        return $written;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * The whole edit path for one request: load, validate, store. The caller has already checked the
 * session, the administrator role, the CSRF token and the tenant-scoped client, and audits after.
 * Returns ['action' => …, 'written' => int].
 */
function network_map_edit_handle(PDO $pdo, int $tenantId, int $clientId, int $userId, string $action, array $input, ?int $now = null, ?callable $layoutPositions = null): array
{
    $now ??= time();
    if (!network_map_client_exists($pdo, $tenantId, $clientId)) throw new NetworkMapEditRefused('This client is unavailable.', 404);
    $saved = network_map_load($pdo, $tenantId, $clientId);
    if ($saved === null) throw new NetworkMapEditRefused('This map is not available yet. Reload and try again.', 404);
    $version = $input['map_version'] ?? null;
    if ((!is_string($version) && !is_int($version)) || preg_match('/^[1-9][0-9]{0,9}$/D', (string)$version) !== 1) {
        throw new NetworkMapEditRefused('The map changed while you were looking at it. Reload and try again.', 409);
    }
    $plan = static function (array $edits) use ($saved, $action, $input, $now, $layoutPositions): array {
        $positions = $action === 'lock' && $layoutPositions !== null ? $layoutPositions(network_map_apply_edits($saved['map'], $edits)) : [];
        return network_map_edit_plan($saved['map'], $edits, $action, $input, $now, $positions);
    };
    return ['action' => $action, 'written' => network_map_edits_store($pdo, $tenantId, $clientId, $userId, $plan, (int)$version, $now)];
}
