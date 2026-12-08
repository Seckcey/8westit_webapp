<?php
/** Tenant-owned Site Manager connection and explicit site-to-client assignments. */
declare(strict_types=1);
require_once __DIR__ . '/unifi_store.php';

function unifi_account_aad(array $row): string
{
    return json_encode(['unifi-site-manager-v1', (int)$row['tenant_id'], (string)$row['public_ref']], JSON_THROW_ON_ERROR);
}

function unifi_account_seal(#[\SensitiveParameter] string $key, array $row, #[\SensitiveParameter] array $config): string
{
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt(unifi_api_key($key), 'aes-256-gcm', unifi_master($config),
        OPENSSL_RAW_DATA, $iv, $tag, unifi_account_aad($row), 16);
    if (!is_string($cipher)) throw new UnifiReadError('storage_not_ready');
    return $iv . $tag . $cipher;
}

function unifi_account_open(array $row, #[\SensitiveParameter] array $config): string
{
    $data = (string)($row['key_enc'] ?? '');
    if (strlen($data) < 44) throw new UnifiReadError('credential_unavailable');
    $key = openssl_decrypt(substr($data, 28), 'aes-256-gcm', unifi_master($config),
        OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16), unifi_account_aad($row));
    if (!is_string($key)) throw new UnifiReadError('credential_unavailable');
    return unifi_api_key($key);
}

function unifi_account_record(PDO $pdo, bool $credential = false): ?array
{
    $columns = $credential ? '*' : 'tenant_id,public_ref,sites_json,revision,last_attempt_at,last_success_at,failure_code';
    $row = tenant_query($pdo, 'SELECT ' . $columns . ' FROM unifi_accounts WHERE tenant_id=?', [tenant_require()])->fetch();
    return is_array($row) ? $row : null;
}

function unifi_account_mappings(PDO $pdo): array
{
    return tenant_query($pdo, 'SELECT site_id,client_id FROM unifi_account_site_maps WHERE tenant_id=? ORDER BY site_id',
        [tenant_require()])->fetchAll();
}

function unifi_account_clients(PDO $pdo): array
{
    return tenant_query($pdo, 'SELECT id,name FROM clients WHERE tenant_id=? ORDER BY name,id LIMIT 1001',
        [tenant_require()])->fetchAll();
}

/** Provider call precedes DB mutation. Replacing a key cannot silently orphan an existing map. */
function unifi_account_save(PDO $pdo, int $userId, #[\SensitiveParameter] string $key,
    #[\SensitiveParameter] array $config, ?callable $read = null): void
{
    if (!unifi_ready($config)) throw new UnifiReadError('storage_not_ready');
    $key = unifi_api_key($key);
    $sites = unifi_account_discovery($read ?? static fn(string $cursor, string $resource): array => unifi_account_http_get($key, $cursor, $resource));
    if ($sites === []) throw new DomainException('This key returned no Site Manager sites. Check account permissions.');
    $old = unifi_account_record($pdo, true);
    $row = ['tenant_id' => tenant_require(), 'public_ref' => $old['public_ref'] ?? bin2hex(random_bytes(16))];
    $cipher = unifi_account_seal($key, $row, $config);
    $known = array_fill_keys(array_column($sites, 'id'), true);
    $pdo->beginTransaction();
    try {
        $current = tenant_query($pdo, 'SELECT revision,public_ref FROM unifi_accounts WHERE tenant_id=? FOR UPDATE', [tenant_require()])->fetch();
        if (($current['revision'] ?? null) !== ($old['revision'] ?? null)) throw new DomainException('The account changed. Reload and try again.');
        foreach (unifi_account_mappings($pdo) as $map) {
            if (!isset($known[$map['site_id']])) throw new DomainException('The replacement key cannot see every mapped site. Keep the current key or remove those mappings first.');
        }
        if ($current) {
            tenant_query($pdo, 'UPDATE unifi_accounts SET key_enc=?,sites_json=?,revision=revision+1,
                last_attempt_at=UTC_TIMESTAMP(),last_success_at=UTC_TIMESTAMP(),failure_code=? WHERE tenant_id=?',
                [$cipher, json_encode($sites, JSON_THROW_ON_ERROR), '', tenant_require()]);
        } else {
            tenant_query($pdo, 'INSERT INTO unifi_accounts (tenant_id,public_ref,key_enc,sites_json,last_attempt_at,last_success_at,created_by)
                VALUES (?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)',
                [tenant_require(), $row['public_ref'], $cipher, json_encode($sites, JSON_THROW_ON_ERROR), $userId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Build the Site Manager reader that shares the cron run's request count and deadline. */
function unifi_cron_account_reader(int &$requests, float $deadline, ?callable $get = null): callable
{
    $get ??= 'unifi_account_http_get';
    return static function (string $cursor, #[\SensitiveParameter] string $key, string $resource) use (&$requests, $deadline, $get): array {
        if (++$requests > 80 || microtime(true) >= $deadline) throw new UnifiReadError('reader_budget');
        return $get($key, $cursor, $resource);
    };
}

/** Failed refresh keeps the previous complete snapshot and its timestamp. */
function unifi_account_refresh(PDO $pdo, #[\SensitiveParameter] array $config, ?callable $read = null): void
{
    $row = unifi_account_record($pdo, true);
    if ($row === null) throw new DomainException('Connect a UniFi account first.');
    $key = unifi_account_open($row, $config);
    try {
        $sites = unifi_account_discovery($read === null
            ? static fn(string $cursor, string $resource): array => unifi_account_http_get($key, $cursor, $resource)
            : static fn(string $cursor, string $resource): array => $read($cursor, $key, $resource));
        if ($sites === []) throw new UnifiReadError('access_denied');
        tenant_query($pdo, 'UPDATE unifi_accounts SET sites_json=?,last_attempt_at=UTC_TIMESTAMP(),
            last_success_at=UTC_TIMESTAMP(),failure_code=? WHERE tenant_id=? AND revision=?',
            [json_encode($sites, JSON_THROW_ON_ERROR), '', tenant_require(), $row['revision']]);
    } catch (UnifiReadError $e) {
        tenant_query($pdo, 'UPDATE unifi_accounts SET last_attempt_at=UTC_TIMESTAMP(),failure_code=?
            WHERE tenant_id=? AND revision=?', [$e->reason, tenant_require(), $row['revision']]);
        throw $e;
    } finally {
        if (function_exists('sodium_memzero')) sodium_memzero($key);
    }
}

function unifi_account_map(PDO $pdo, string $siteId, int $clientId, int $userId): void
{
    if (!unifi_account_site_id($siteId)) throw new DomainException('Choose a discovered site.');
    $pdo->beginTransaction();
    try {
        $account = tenant_query($pdo, 'SELECT sites_json FROM unifi_accounts WHERE tenant_id=? FOR UPDATE', [tenant_require()])->fetch();
        if (!is_array($account)) throw new DomainException('Connect a UniFi account first.');
        $sites = json_decode($account['sites_json'], true, 12, JSON_THROW_ON_ERROR);
        if (!in_array($siteId, array_column($sites, 'id'), true)) throw new DomainException('Refresh discovery before mapping this site.');
        unifi_owner($pdo, $clientId, true);
        $mapped = tenant_query($pdo, 'SELECT client_id FROM unifi_account_site_maps WHERE tenant_id=? AND site_id=? FOR UPDATE',
            [tenant_require(), $siteId])->fetch();
        if ($mapped) throw new DomainException('This site is already mapped. Remove its current mapping before assigning it again.');
        tenant_query($pdo, 'INSERT INTO unifi_account_site_maps (tenant_id,site_id,client_id,created_by) VALUES (?,?,?,?)',
            [tenant_require(), $siteId, $clientId, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function unifi_account_unmap(PDO $pdo, string $siteId): void
{
    if (!unifi_account_site_id($siteId)) throw new DomainException('Choose a mapped site.');
    tenant_query($pdo, 'DELETE FROM unifi_account_site_maps WHERE tenant_id=? AND site_id=?', [tenant_require(), $siteId]);
}

function unifi_account_client_sites(PDO $pdo, int $clientId): array
{
    unifi_owner($pdo, $clientId);
    $account = unifi_account_record($pdo);
    if ($account === null) return [];
    $indexed = [];
    foreach (json_decode($account['sites_json'], true, 12, JSON_THROW_ON_ERROR) as $site) $indexed[$site['id']] = $site;
    $mapped = tenant_query($pdo, 'SELECT site_id FROM unifi_account_site_maps WHERE tenant_id=? AND client_id=? ORDER BY site_id',
        [tenant_require(), $clientId])->fetchAll();
    $out = [];
    foreach ($mapped as $item) $out[] = ['site' => $indexed[$item['site_id']] ?? null,
        'last_success_at' => $account['last_success_at'], 'failure_code' => $account['failure_code']];
    return $out;
}
