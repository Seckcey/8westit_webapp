<?php
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/unifi_network.php';

function unifi_config(): array
{
    $raw = cfg('unifi_network', []);
    return is_array($raw) ? $raw : [];
}

function unifi_ready(#[\SensitiveParameter] array $config): bool
{
    if (($config['enabled'] ?? false) !== true) return false;
    try { unifi_master($config); return function_exists('curl_init'); }
    catch (Throwable $e) { return false; }
}

function unifi_owner(PDO $pdo, int $clientId, bool $lock = false): void
{
    $s = tenant_query($pdo, 'SELECT c.id FROM clients c JOIN tenants t ON t.id=c.tenant_id
        WHERE c.tenant_id=? AND c.id=? AND t.status=?' . ($lock ? ' FOR UPDATE' : ''), [tenant_require(), $clientId, 'active']);
    if (!$s->fetch()) throw new DomainException('This customer is unavailable.');
}

/** Browser projection explicitly excludes the encrypted credential. */
function unifi_connections(PDO $pdo, int $clientId): array
{
    unifi_owner($pdo, $clientId);
    return tenant_query($pdo, 'SELECT id,label,console_id,unifi_site_id,local_site_id,available_sites_json,
        revision,is_enabled,last_attempt_at,last_success_at,next_sync_at,failure_code,snapshot_json
        FROM unifi_connections WHERE tenant_id=? AND client_id=? ORDER BY id',
        [tenant_require(), $clientId])->fetchAll();
}

function unifi_connection(PDO $pdo, int $clientId, int $id): array
{
    unifi_owner($pdo, $clientId);
    $row = tenant_query($pdo, 'SELECT * FROM unifi_connections WHERE tenant_id=? AND client_id=? AND id=?',
        [tenant_require(), $clientId, $id])->fetch();
    if (!is_array($row)) throw new DomainException('This connection is unavailable.');
    return $row;
}

function unifi_local_sites(PDO $pdo, int $clientId): array
{
    unifi_owner($pdo, $clientId);
    return tenant_query($pdo, 'SELECT s.id,s.name FROM sites s JOIN clients c ON c.id=s.client_id
        WHERE c.tenant_id=? AND c.id=? ORDER BY s.name,s.id', [tenant_require(), $clientId])->fetchAll();
}

function unifi_discover(string $console, #[\SensitiveParameter] string $key, ?callable $read = null): array
{
    $sites = unifi_sites($read ?? static fn(string $path, int $offset): array => unifi_http_get($console, $key, $path, $offset));
    if ($sites === []) throw new DomainException('This key returned no Network sites. Check its site permissions.');
    return $sites;
}

function unifi_create(PDO $pdo, int $clientId, int $userId, #[\SensitiveParameter] array $input, #[\SensitiveParameter] array $config, ?callable $read = null): int
{
    unifi_owner($pdo, $clientId);
    if (!unifi_ready($config)) throw new UnifiReadError('storage_not_ready');
    $label = trim(is_string($input['label'] ?? null) ? $input['label'] : '');
    if ($label === '' || mb_strlen($label) > 120 || unifi_text($label, 120) !== $label) throw new DomainException('Enter a connection name of up to 120 characters.');
    $console = unifi_console($input['console'] ?? null); $key = unifi_api_key($input['api_key'] ?? null);
    $sites = unifi_discover($console, $key, $read);
    $row = ['tenant_id' => tenant_require(), 'client_id' => $clientId, 'console_id' => $console, 'public_ref' => bin2hex(random_bytes(16))];
    $cipher = unifi_seal($key, $row, $config);
    // Recheck after the external read. No customer is implicitly enabled.
    unifi_owner($pdo, $clientId);
    tenant_query($pdo, 'INSERT INTO unifi_connections
        (tenant_id,client_id,public_ref,label,console_id,available_sites_json,key_enc,created_by)
        VALUES (?,?,?,?,?,?,?,?)',
        [$row['tenant_id'], $clientId, $row['public_ref'], $label, $console, json_encode($sites, JSON_THROW_ON_ERROR), $cipher, $userId]);
    return (int)$pdo->lastInsertId();
}

function unifi_rotate(PDO $pdo, int $clientId, int $id, #[\SensitiveParameter] string $key, #[\SensitiveParameter] array $config, ?callable $read = null): void
{
    $row = unifi_connection($pdo, $clientId, $id);
    if (!unifi_ready($config)) throw new UnifiReadError('storage_not_ready');
    $key = unifi_api_key($key); $sites = unifi_discover($row['console_id'], $key, $read);
    $cipher = unifi_seal($key, $row, $config);
    unifi_owner($pdo, $clientId);
    $s = tenant_query($pdo, 'UPDATE unifi_connections SET key_enc=?,available_sites_json=?,is_enabled=0,
        revision=revision+1,failure_code=?,next_sync_at=NULL
        WHERE tenant_id=? AND client_id=? AND id=? AND revision=?',
        [$cipher, json_encode($sites, JSON_THROW_ON_ERROR), '', tenant_require(), $clientId, $id, $row['revision']]);
    if ($s->rowCount() !== 1) throw new DomainException('The connection changed while checking the key. Reload and try again.');
}

function unifi_enable(PDO $pdo, int $clientId, int $id, string $site, ?int $localSite, int $revision): void
{
    if ($pdo->inTransaction()) throw new LogicException('UniFi activation requires its own transaction.');
    $pdo->beginTransaction();
    try {
        // Serialize activation with suspension/closure on the same tenant registry row.
        unifi_owner($pdo, $clientId, true);
        $row = unifi_connection($pdo, $clientId, $id);
        $sites = json_decode($row['available_sites_json'], true, 8, JSON_THROW_ON_ERROR);
        if (!unifi_uuid($site) || !in_array($site, array_column($sites, 'id'), true)) throw new DomainException('Choose one of the verified UniFi sites.');
        if ($localSite !== null && !in_array($localSite, array_map('intval', array_column(unifi_local_sites($pdo, $clientId), 'id')), true)) {
            throw new DomainException('Choose a location belonging to this customer.');
        }
        // A site reassignment discards the old snapshot. Revision fencing rejects a concurrent old read.
        $changed = $row['unifi_site_id'] !== $site;
        $s = tenant_query($pdo, 'UPDATE unifi_connections SET unifi_site_id=?,local_site_id=?,is_enabled=1,
            revision=revision+1,next_sync_at=UTC_TIMESTAMP(),failure_code=?,
            snapshot_json=CASE WHEN ?=1 THEN NULL ELSE snapshot_json END,
            last_success_at=CASE WHEN ?=1 THEN NULL ELSE last_success_at END
            WHERE tenant_id=? AND client_id=? AND id=? AND revision=?',
            [$site, $localSite, '', (int)$changed, (int)$changed, tenant_require(), $clientId, $id, $revision]);
        if ($s->rowCount() !== 1) throw new DomainException('The connection changed. Reload and try again.');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function unifi_disable(PDO $pdo, int $clientId, int $id): void
{
    unifi_connection($pdo, $clientId, $id);
    tenant_query($pdo, 'UPDATE unifi_connections SET is_enabled=0,revision=revision+1,next_sync_at=NULL
        WHERE tenant_id=? AND client_id=? AND id=?', [tenant_require(), $clientId, $id]);
}

function unifi_remove(PDO $pdo, int $clientId, int $id): void
{
    unifi_connection($pdo, $clientId, $id);
    tenant_query($pdo, 'DELETE FROM unifi_connections WHERE tenant_id=? AND client_id=? AND id=?',
        [tenant_require(), $clientId, $id]);
}

function unifi_queue(PDO $pdo, int $clientId, int $id): void
{
    unifi_connection($pdo, $clientId, $id);
    $s = tenant_query($pdo, 'UPDATE unifi_connections SET next_sync_at=UTC_TIMESTAMP()
        WHERE tenant_id=? AND client_id=? AND id=? AND is_enabled=1
        AND (last_attempt_at IS NULL OR last_attempt_at < UTC_TIMESTAMP()-INTERVAL 1 MINUTE)
        AND (next_sync_at IS NULL OR next_sync_at > UTC_TIMESTAMP())', [tenant_require(), $clientId, $id]);
    if ($s->rowCount() !== 1) throw new DomainException('A refresh is already due, the connection is paused, or it was checked less than a minute ago.');
}

/** Exact unique MAC reconciliation only; IP reuse never links unrelated device histories. */
function unifi_snmp_matches(PDO $pdo, int $clientId, ?int $localSite): array
{
    unifi_owner($pdo, $clientId);
    $rows = tenant_query($pdo, "SELECT id,base_mac FROM network_devices
        WHERE tenant_id=? AND client_id=? AND device_status<>'retired'
        AND (? IS NULL OR site_id=?)", [tenant_require(), $clientId, $localSite, $localSite])->fetchAll();
    $matches = [];
    foreach ($rows as $row) {
        $mac = unifi_mac($row['base_mac']);
        if ($mac !== '') $matches[$mac] = array_key_exists($mac, $matches) ? null : (int)$row['id'];
    }
    return $matches;
}

/** Called only while the global worker lock is held. Read failures retain the last complete snapshot. */
function unifi_sync_one(PDO $pdo, array $row, #[\SensitiveParameter] array $config, ?callable $read = null): bool
{
    $tenant = tenant_require(); $client = (int)$row['client_id']; $id = (int)$row['id'];
    if ((int)$row['tenant_id'] !== $tenant || (int)$row['is_enabled'] !== 1) throw new DomainException('Connection scope mismatch.');
    unifi_owner($pdo, $client);
    $claim = tenant_query($pdo, 'UPDATE unifi_connections SET last_attempt_at=UTC_TIMESTAMP(),
        next_sync_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE tenant_id=? AND client_id=? AND id=?
        AND revision=? AND is_enabled=1 AND (next_sync_at IS NULL OR next_sync_at<=UTC_TIMESTAMP())',
        [$tenant, $client, $id, $row['revision']]);
    if ($claim->rowCount() !== 1) return false;
    $failure = ''; $snapshot = null; $key = null;
    try {
        if (!unifi_ready($config)) throw new UnifiReadError('storage_not_ready');
        $key = unifi_open($row, $config);
        $reader = $read ?? static fn(string $path, int $offset): array => unifi_http_get($row['console_id'], $key, $path, $offset);
        // Networks are read last, at most hourly, and their failure never fails the inventory.
        $snapshot = json_encode(unifi_snapshot_networks(unifi_snapshot_keep_uplinks(unifi_snapshot($reader, $row['unifi_site_id']),
            $row['snapshot_json'] ?? null), $reader, (string)$row['unifi_site_id'], $row['snapshot_json'] ?? null), JSON_THROW_ON_ERROR);
    } catch (UnifiReadError $e) { $failure = $e->reason; }
    catch (Throwable $e) { $failure = 'invalid_response'; }
    finally { if (is_string($key) && function_exists('sodium_memzero')) sodium_memzero($key); }
    unifi_owner($pdo, $client);
    // UPDATE fences disable, key rotation and reassignment, including errors returned by an old call.
    $saved = tenant_query($pdo, 'UPDATE unifi_connections SET failure_code=?,
        snapshot_json=CASE WHEN ? IS NULL THEN snapshot_json ELSE ? END,
        last_success_at=CASE WHEN ? IS NULL THEN last_success_at ELSE UTC_TIMESTAMP() END,
        next_sync_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE
        WHERE tenant_id=? AND client_id=? AND id=? AND revision=? AND is_enabled=1',
        [$failure, $snapshot, $snapshot, $snapshot, $tenant, $client, $id, $row['revision']]);
    // rowCount() counts CHANGED rows. A successful refresh always changes last_success_at: a
    // connection is due again only after the claim's 5 minutes, or a manual refresh, which needs the
    // last attempt to be over a minute old, and the worker runs at most once a minute under its lock.
    // So 0 here means the row was paused, rotated or reassigned meanwhile. A failed refresh returns
    // false whatever the count. (Only a test that refreshes twice within one second sees 0 otherwise.)
    return $saved->rowCount() === 1 && $failure === '';
}
