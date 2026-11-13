<?php
/**
 * Saved automatic network maps: build, save and load, one tenant and one client at a time.
 *
 * Only the builder writes network_maps and network_map_nodes. Nothing here reads or writes
 * network_map_edits: administrators' edits live there and are applied when a map is shown, so no
 * rebuild can wipe one. map_version goes up only when the map's content changes.
 */
declare(strict_types=1);
require_once __DIR__ . '/network_map_sources.php';

/** A saved map older than this is rebuilt when someone opens it (the cron job runs every 10 minutes). */
const MP_NETWORK_MAP_REBUILD_AFTER_SEC = 1800;
const MP_NETWORK_MAP_MAX_JSON_BYTES = 524288;
/** Presence rows not seen for this long are removed, so the table cannot grow without bound. */
const MP_NETWORK_MAP_PRESENCE_KEEP_DAYS = 365;

function network_map_tables_present(PDO $pdo): bool
{
    $count = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('network_maps', 'network_map_nodes', 'network_map_edits')")->fetchColumn();
    return (int)$count === 3;
}

function network_map_db_time(int $ts): string
{
    return gmdate('Y-m-d H:i:s', $ts);
}

/** The saved map row for one client, or null when there is none yet. */
function network_map_load(PDO $pdo, int $tenantId, int $clientId): ?array
{
    $row = tenant_query($pdo, 'SELECT m.map_version, m.model_version, m.content_sha256, m.map_json, m.created_at, m.built_at, m.changed_at
          FROM network_maps m WHERE m.tenant_id = ? AND m.client_id = ?', [$tenantId, $clientId], $tenantId)->fetch();
    if (!is_array($row) || (int)$row['model_version'] !== MP_NETWORK_MAP_MODEL_VERSION) return null;
    try { $map = json_decode((string)$row['map_json'], true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return null; }
    if (!is_array($map) || ($map['version'] ?? null) !== MP_NETWORK_MAP_MODEL_VERSION) return null;
    return ['map' => $map, 'map_version' => (int)$row['map_version'], 'content_sha256' => (string)$row['content_sha256'],
        'created_at' => (string)$row['created_at'], 'built_at' => (string)$row['built_at'], 'changed_at' => (string)$row['changed_at']];
}

/**
 * The saved row's version and start time without decoding it, or null when the client has no row.
 * A row network_map_load() cannot use (another model version, JSON that will not decode) still
 * exists under the unique key, so the rebuild must overwrite it rather than insert a second one.
 */
function network_map_row_header(PDO $pdo, int $tenantId, int $clientId): ?array
{
    $row = tenant_query($pdo, 'SELECT m.map_version, m.created_at FROM network_maps m WHERE m.tenant_id = ? AND m.client_id = ?',
        [$tenantId, $clientId], $tenantId)->fetch();
    return is_array($row) ? ['map_version' => (int)$row['map_version'], 'created_at' => (string)$row['created_at']] : null;
}

/** How long a page view waits before trying a failing client again: 5, 10, 20, then 40 minutes, at most an hour. */
function network_map_backoff_sec(int $failures): int
{
    return $failures <= 0 ? 0 : min(3600, 300 * (2 ** (min($failures, 5) - 1)));
}

/**
 * True when this client's last rebuild failed recently enough that a page view should not try again.
 * Before the backoff columns are installed there is no backoff (and nothing breaks).
 */
function network_map_in_backoff(PDO $pdo, int $tenantId, int $clientId, int $now): bool
{
    try {
        $row = tenant_query($pdo, 'SELECT m.rebuild_failures, m.rebuild_failed_at FROM network_maps m WHERE m.tenant_id = ? AND m.client_id = ?',
            [$tenantId, $clientId], $tenantId)->fetch();
    } catch (PDOException $e) {
        if (network_map_schema_missing($e)) return false;
        throw $e;
    }
    $failedTs = is_array($row) ? network_map_ts($row['rebuild_failed_at'] ?? null) : null;
    return $failedTs !== null && $now - $failedTs < network_map_backoff_sec((int)$row['rebuild_failures']);
}

/**
 * Count a failed rebuild on the client's row. A client with no map yet gets a placeholder row that
 * network_map_load() never uses (model version 0), so its backoff can be recorded too; the next good
 * rebuild overwrites it in place. Never throws: recording a failure must not hide the failure.
 */
function network_map_record_failure(PDO $pdo, int $tenantId, int $clientId, int $now): void
{
    try {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $at = network_map_db_time($now);
        $update = tenant_query($pdo, 'UPDATE network_maps SET rebuild_failures = LEAST(rebuild_failures + 1, 1000), rebuild_failed_at = ?
            WHERE tenant_id = ? AND client_id = ?', [$at, $tenantId, $clientId], $tenantId);
        if ($update->rowCount() === 0) {
            tenant_query($pdo, 'INSERT INTO network_maps
                (tenant_id, client_id, map_version, model_version, content_sha256, map_json, node_count, link_count, created_at, built_at, changed_at, rebuild_failures, rebuild_failed_at)
                VALUES (?, ?, 1, 0, ?, ?, 0, 0, ?, ?, ?, 1, ?)',
                [$tenantId, $clientId, str_repeat('0', 64), '{}', $at, $at, $at, $at], $tenantId);
        }
    } catch (Throwable $e) {
        error_log('[milepost] network map failure could not be recorded: ' . get_class($e));
    }
}

function network_map_clear_failures(PDO $pdo, int $tenantId, int $clientId): void
{
    try {
        tenant_query($pdo, 'UPDATE network_maps SET rebuild_failures = 0, rebuild_failed_at = NULL
            WHERE tenant_id = ? AND client_id = ? AND rebuild_failures <> 0', [$tenantId, $clientId], $tenantId);
    } catch (PDOException $e) {
        if (!network_map_schema_missing($e)) throw $e;
    }
}

/**
 * Rebuild and save one client's map. Returns the saved record, or null when another builder holds
 * this client's lock. The caller must have resolved the client in this tenant; this checks again.
 */
function network_map_rebuild(PDO $pdo, int $tenantId, int $clientId, ?int $now = null, ?callable $snmpModel = null): ?array
{
    $now ??= time();
    if (!network_map_client_exists($pdo, $tenantId, $clientId)) throw new DomainException('This client is unavailable.');
    $lockName = 'milepost:network-map:' . $tenantId . ':' . $clientId;
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) return null;
    try {
        $saved = network_map_load($pdo, $tenantId, $clientId);
        // An unusable saved row is replaced: its version moves on, and it is never read as the previous map.
        $unusable = $saved === null ? network_map_row_header($pdo, $tenantId, $clientId) : null;
        $map = network_map_build(network_map_inputs($pdo, $tenantId, $clientId, $now, $saved['map'] ?? null, $snmpModel));
        $json = json_encode($map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > MP_NETWORK_MAP_MAX_JSON_BYTES) throw new RuntimeException('network map exceeds its size limit');
        $sha = network_map_content_sha256($map);
        $present = array_values(array_filter($map['nodes'], static fn(array $n): bool => $n['state'] !== 'not_seen'));
        // A client with nothing to draw and no saved map gets no row at all.
        if ($present === [] && $saved === null && $unusable === null) return ['map' => $map, 'map_version' => 0, 'built_at' => network_map_db_time($now), 'saved' => false];
        $at = network_map_db_time($now);
        $pdo->beginTransaction();
        try {
            $upsert = tenant_prepare($pdo, 'INSERT INTO network_map_nodes
                (tenant_id, client_id, node_key, alias_of, first_seen_at, last_seen_at, last_name, last_type)
                VALUES (?, ?, ?, NULL, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE alias_of = NULL, last_seen_at = VALUES(last_seen_at),
                    last_name = VALUES(last_name), last_type = VALUES(last_type)', $tenantId);
            $alias = tenant_prepare($pdo, 'UPDATE network_map_nodes SET alias_of = ?, last_seen_at = ?
                WHERE tenant_id = ? AND client_id = ? AND node_key = ?', $tenantId);
            foreach ($present as $node) {
                $first = network_map_ts($node['first_seen_at']) ?? $now;
                $upsert->execute([$tenantId, $clientId, $node['key'], network_map_db_time($first), $at,
                    mb_substr($node['name'], 0, 96), $node['type']]);
                foreach ($node['aliases'] as $other) {
                    if ($other !== $node['key']) $alias->execute([$node['key'], $at, $tenantId, $clientId, $other]);
                }
            }
            tenant_query($pdo, 'DELETE FROM network_map_nodes WHERE tenant_id = ? AND client_id = ? AND last_seen_at < ?',
                [$tenantId, $clientId, network_map_db_time($now - MP_NETWORK_MAP_PRESENCE_KEEP_DAYS * 86400)], $tenantId);
            $counts = [min(65535, count($map['nodes'])), min(65535, count($map['links']))];
            if ($saved === null && $unusable !== null) {
                $version = $unusable['map_version'] + 1; $created = $unusable['created_at']; $changedAt = $at;
                $update = tenant_query($pdo, 'UPDATE network_maps SET map_version = ?, model_version = ?, content_sha256 = ?, map_json = ?,
                        node_count = ?, link_count = ?, built_at = ?, changed_at = ?
                    WHERE tenant_id = ? AND client_id = ? AND map_version = ?',
                    [$version, MP_NETWORK_MAP_MODEL_VERSION, $sha, $json, $counts[0], $counts[1], $at, $at, $tenantId, $clientId, $unusable['map_version']], $tenantId);
                if ($update->rowCount() !== 1) throw new RuntimeException('network map changed during the rebuild');
            } elseif ($saved === null) {
                tenant_query($pdo, 'INSERT INTO network_maps
                    (tenant_id, client_id, map_version, model_version, content_sha256, map_json, node_count, link_count, created_at, built_at, changed_at)
                    VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$tenantId, $clientId, MP_NETWORK_MAP_MODEL_VERSION, $sha, $json, $counts[0], $counts[1], $at, $at, $at], $tenantId);
                $version = 1; $created = $at; $changedAt = $at;
            } else {
                $changed = !hash_equals($saved['content_sha256'], $sha);
                $version = $saved['map_version'] + ($changed ? 1 : 0);
                $changedAt = $changed ? $at : $saved['changed_at'];
                $created = $saved['created_at'];
                // Fenced on the version this build read, so two builders can never both bump it.
                $update = tenant_query($pdo, 'UPDATE network_maps SET map_version = ?, content_sha256 = ?, map_json = ?,
                        node_count = ?, link_count = ?, built_at = ?, changed_at = ?
                    WHERE tenant_id = ? AND client_id = ? AND map_version = ?',
                    [$version, $sha, $json, $counts[0], $counts[1], $at, $changedAt, $tenantId, $clientId, $saved['map_version']], $tenantId);
                if ($update->rowCount() !== 1) throw new RuntimeException('network map changed during the rebuild');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        network_map_clear_failures($pdo, $tenantId, $clientId);
        return ['map' => $map, 'map_version' => $version, 'content_sha256' => $sha, 'created_at' => $created,
            'built_at' => $at, 'changed_at' => $changedAt, 'saved' => true];
    } catch (Throwable $e) {
        network_map_record_failure($pdo, $tenantId, $clientId, $now);
        throw $e;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}

/**
 * The map to show. A missing map is built now, so a map exists even before the cron line is
 * installed. A saved map older than 30 minutes is rebuilt first, unless $deferStale: then the saved
 * map is shown at once (the page says when it was updated) and the rebuild runs after the response
 * has been sent, under PHP-FPM; elsewhere the cron job refreshes it. Returns
 * ['state' => 'unavailable'] until the migration is applied, and the saved map unchanged if another
 * builder is busy.
 */
function network_map_current(PDO $pdo, int $tenantId, int $clientId, ?int $now = null, bool $deferStale = false, ?callable $snmpModel = null): array
{
    $now ??= time();
    try {
        $saved = network_map_load($pdo, $tenantId, $clientId);
        $builtTs = $saved !== null ? network_map_ts($saved['built_at']) : null;
        $stale = $saved !== null && ($builtTs === null || $now - $builtTs > MP_NETWORK_MAP_REBUILD_AFTER_SEC);
        // A map whose rebuilds keep failing is not rebuilt on every view; the cron job keeps trying.
        $backingOff = ($saved === null || $stale) && network_map_in_backoff($pdo, $tenantId, $clientId, $now);
        if ($backingOff) {
            if ($saved === null) return ['state' => 'unavailable'];
        } elseif ($stale && $deferStale) {
            network_map_rebuild_after_response($pdo, $tenantId, $clientId);
        } elseif ($saved === null || $stale) {
            $saved = network_map_rebuild($pdo, $tenantId, $clientId, $now, $snmpModel) ?? $saved;
        }
    } catch (PDOException $e) {
        if (network_map_schema_missing($e)) return ['state' => 'unavailable'];
        throw $e;
    }
    if ($saved === null) return ['state' => 'building'];
    return ['state' => 'ready', 'map' => $saved['map'], 'map_version' => $saved['map_version'], 'built_at' => $saved['built_at'],
        'created_at' => $saved['created_at'] ?? null];
}

/**
 * Rebuild one client's map once the response is on its way: the person never waits for it. Only
 * under PHP-FPM (fastcgi_finish_request); without it nothing runs here and the cron job refreshes
 * the map. The session is released first so other tabs are not held, the tenant is bound
 * explicitly, and a failure is logged by class only.
 */
function network_map_rebuild_after_response(PDO $pdo, int $tenantId, int $clientId): bool
{
    static $queued = [];
    if (!function_exists('fastcgi_finish_request') || isset($queued[$tenantId . ':' . $clientId])) return false;
    $queued[$tenantId . ':' . $clientId] = true;
    register_shutdown_function('network_map_background_rebuild', $pdo, $tenantId, $clientId, 'fastcgi_finish_request');
    return true;
}

/**
 * The background rebuild: release the session so other tabs are not held, send the response
 * ($finish), then rebuild with the tenant bound explicitly. A failure is logged by class only and
 * never escapes. $rebuild replaces network_map_rebuild() only in tests.
 */
function network_map_background_rebuild(PDO $pdo, int $tenantId, int $clientId, callable $finish, ?callable $rebuild = null): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $finish();
    try {
        tenant_scope($tenantId, static fn() => ($rebuild ?? 'network_map_rebuild')($pdo, $tenantId, $clientId));
    } catch (Throwable $e) {
        error_log('[milepost] network map background rebuild failed: ' . get_class($e));
    }
}

/**
 * The page's map: network_map_current(), except that a map that cannot be built never breaks the
 * network page. The failure is logged by class only and the page keeps the SNMP diagram. Tenancy
 * refusals are never swallowed.
 */
function network_map_for_page(PDO $pdo, int $tenantId, int $clientId): array
{
    try {
        return network_map_current($pdo, $tenantId, $clientId, null, true);
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('[milepost] network map unavailable for the page: ' . get_class($e));
        return ['state' => 'unavailable'];
    }
}
