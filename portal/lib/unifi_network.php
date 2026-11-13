<?php
/** Official UniFi Network reader. Deliberately has no mutation or arbitrary URL facility. */
declare(strict_types=1);

final class UnifiReadError extends RuntimeException
{
    public function __construct(public readonly string $reason) { parent::__construct($reason); }
}

function unifi_uuid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/Di', $value) === 1;
}

function unifi_console(mixed $value): string
{
    if (!is_string($value)) throw new DomainException('Enter a UniFi console link or console ID.');
    $value = trim($value);
    if (str_starts_with($value, 'https://')) {
        $url = parse_url($value);
        if (!is_array($url) || ($url['host'] ?? '') !== 'unifi.ui.com'
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])
            || preg_match('~^/consoles/([^/]+)(?:/|$)~D', $url['path'] ?? '', $match) !== 1) {
            throw new DomainException('Use the console link from unifi.ui.com.');
        }
        $value = $match[1];
    }
    if (strlen($value) > 80 || (!unifi_uuid($value) && preg_match('/^[0-9A-F]{12,64}:[0-9]{1,20}$/Di', $value) !== 1)) {
        throw new DomainException('Enter a valid UniFi console ID.');
    }
    return unifi_uuid($value) ? strtolower($value) : strtoupper($value);
}

function unifi_api_key(mixed $value): string
{
    if (!is_string($value) || strlen($value) < 16 || strlen($value) > 2048
        || preg_match('/^[\x21-\x7e]+$/D', $value) !== 1) {
        throw new DomainException('Enter a valid UniFi API key.');
    }
    return $value;
}

function unifi_master(#[\SensitiveParameter] array $config): string
{
    $key = base64_decode((string)($config['credential_master_key_b64'] ?? ''), true);
    if (!is_string($key) || strlen($key) !== 32) throw new UnifiReadError('storage_not_ready');
    return hash_hkdf('sha256', $key, 32, 'milepost:unifi-network:v1');
}

function unifi_aad(array $row): string
{
    return json_encode(['unifi-network-v1', (int)$row['tenant_id'], (int)$row['client_id'],
        (string)$row['console_id'], (string)$row['public_ref']], JSON_THROW_ON_ERROR);
}

function unifi_seal(#[\SensitiveParameter] string $key, array $row, #[\SensitiveParameter] array $config): string
{
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt(unifi_api_key($key), 'aes-256-gcm', unifi_master($config),
        OPENSSL_RAW_DATA, $iv, $tag, unifi_aad($row), 16);
    if (!is_string($cipher)) throw new UnifiReadError('storage_not_ready');
    return $iv . $tag . $cipher;
}

function unifi_open(array $row, #[\SensitiveParameter] array $config): string
{
    $data = (string)($row['key_enc'] ?? '');
    if (strlen($data) < 44) throw new UnifiReadError('credential_unavailable');
    $key = openssl_decrypt(substr($data, 28), 'aes-256-gcm', unifi_master($config),
        OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16), unifi_aad($row));
    if (!is_string($key)) throw new UnifiReadError('credential_unavailable');
    return unifi_api_key($key);
}

/**
 * Most allowed reads are paged lists. The one exception is one adopted device's details
 * (getAdoptedDeviceDetails, GET /v1/sites/{siteId}/devices/{deviceId}), the only read endpoint in the
 * official Network API that reports a device's uplink parent. It is a single object, so it takes no
 * paging query and only offset 0.
 */
function unifi_read_url(string $console, string $path, int $offset = 0): string
{
    unifi_console($console);
    $uuid = '[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}';
    $base = 'https://api.ui.com/v1/connector/consoles/' . rawurlencode($console) . '/proxy/network/integration';
    if (preg_match('~^/v1/sites/' . $uuid . '/devices/' . $uuid . '$~D', $path) === 1) {
        if ($offset !== 0) throw new UnifiReadError('invalid_request');
        return $base . $path;
    }
    if ($offset < 0 || $offset > 10000
        || preg_match('~^/v1/(?:sites|sites/' . $uuid . '/(?:devices|clients|wans))$~D', $path) !== 1) {
        throw new UnifiReadError('invalid_request');
    }
    return $base . $path . '?offset=' . $offset . '&limit=200';
}

/** TLS verification, no redirects, bounded body; errors never contain a key or provider response. */
function unifi_http_get(string $console, #[\SensitiveParameter] string $key, string $path, int $offset = 0): array
{
    $url = unifi_read_url($console, $path, $offset);
    unifi_api_key($key);
    if (!function_exists('curl_init')) throw new UnifiReadError('reader_unavailable');
    $ch = curl_init($url); $body = ''; $tooLarge = false;
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-API-Key: ' . $key],
        CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooLarge): int {
            if (strlen($body) + strlen($chunk) > 2097152) { $tooLarge = true; return 0; }
            $body .= $chunk; return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($tooLarge) throw new UnifiReadError('capacity_exceeded');
    if ($ok === false) throw new UnifiReadError('unreachable');
    if ($status === 401 || $status === 403) throw new UnifiReadError('access_denied');
    if ($status === 429) throw new UnifiReadError('rate_limited');
    if ($status === 404) throw new UnifiReadError('not_supported');
    if ($status !== 200) throw new UnifiReadError('provider_unavailable');
    try { $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { throw new UnifiReadError('invalid_response'); }
    if (!is_array($json)) throw new UnifiReadError('invalid_response');
    return $json;
}

/** Site Manager has a separate account-wide API and cursor pagination. */
function unifi_account_read_url(string $resource, string $nextToken = ''): string
{
    if (!in_array($resource, ['sites', 'hosts'], true)) throw new UnifiReadError('invalid_response');
    if ($nextToken !== '' && (strlen($nextToken) > 512 || preg_match('/^[\x21-\x7e]+$/D', $nextToken) !== 1)) {
        throw new UnifiReadError('invalid_response');
    }
    return 'https://api.ui.com/v1/' . $resource . '?pageSize=100' . ($nextToken === '' ? '' : '&nextToken=' . rawurlencode($nextToken));
}

function unifi_account_http_get(#[\SensitiveParameter] string $key, string $nextToken = '', string $resource = 'sites'): array
{
    unifi_api_key($key);
    $url = unifi_account_read_url($resource, $nextToken);
    if (!function_exists('curl_init')) throw new UnifiReadError('reader_unavailable');
    $ch = curl_init($url); $body = ''; $tooLarge = false;
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-API-Key: ' . $key],
        CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooLarge): int {
            if (strlen($body) + strlen($chunk) > 2097152) { $tooLarge = true; return 0; }
            $body .= $chunk; return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($tooLarge) throw new UnifiReadError('capacity_exceeded');
    if ($ok === false) throw new UnifiReadError('unreachable');
    if ($status === 401 || $status === 403) throw new UnifiReadError('access_denied');
    if ($status === 429) throw new UnifiReadError('rate_limited');
    if ($status !== 200) throw new UnifiReadError('provider_unavailable');
    try { $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { throw new UnifiReadError('invalid_response'); }
    if (!is_array($json)) throw new UnifiReadError('invalid_response');
    return $json;
}

function unifi_account_site_id(mixed $value): bool
{
    return is_string($value) && preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $value) === 1;
}

/** Drop all host fields except the canonical identity and friendly console name. */
function unifi_account_host_names(callable $read): array
{
    $names = []; $cursors = []; $cursor = '';
    for ($pageNumber = 0; $pageNumber < 10; $pageNumber++) {
        $page = $read($cursor);
        if (!is_array($page) || !is_array($page['data'] ?? null) || !array_is_list($page['data'])) throw new UnifiReadError('invalid_response');
        foreach ($page['data'] as $host) {
            if (!is_array($host) || !is_string($host['id'] ?? null)) throw new UnifiReadError('invalid_response');
            try { $id = unifi_console($host['id']); }
            catch (DomainException $e) { throw new UnifiReadError('invalid_response'); }
            if (array_key_exists($id, $names) || count($names) >= 1000) throw new UnifiReadError('capacity_exceeded');
            $state = is_array($host['reportedState'] ?? null) ? $host['reportedState'] : [];
            $names[$id] = trim(unifi_text($state['name'] ?? '', 120));
        }
        $next = $page['nextToken'] ?? '';
        if ($next === null || $next === '') return $names;
        if (!is_string($next) || strlen($next) > 512 || preg_match('/^[\x21-\x7e]+$/D', $next) !== 1 || isset($cursors[$next])) throw new UnifiReadError('invalid_response');
        $cursors[$next] = true; $cursor = $next;
    }
    throw new UnifiReadError('capacity_exceeded');
}

/** Read both complete lists before saving; names never participate in site ownership. */
function unifi_account_discovery(callable $read): array
{
    $sites = unifi_account_sites(static fn(string $cursor): array => $read($cursor, 'sites'));
    if ($sites === []) return [];
    $names = unifi_account_host_names(static fn(string $cursor): array => $read($cursor, 'hosts'));
    foreach ($sites as &$site) $site['host_name'] = $names[$site['host_id']] ?? '';
    unset($site);
    return $sites;
}

/** Retain only display-safe site fields; no raw provider payload or private addresses. */
function unifi_account_sites(callable $read): array
{
    $sites = []; $ids = []; $cursors = []; $cursor = '';
    for ($pageNumber = 0; $pageNumber < 10; $pageNumber++) {
        $page = $read($cursor);
        if (!is_array($page) || !is_array($page['data'] ?? null) || !array_is_list($page['data'])) throw new UnifiReadError('invalid_response');
        foreach ($page['data'] as $item) {
            if (!is_array($item) || !unifi_account_site_id($item['siteId'] ?? null) || !is_string($item['hostId'] ?? null)) throw new UnifiReadError('invalid_response');
            try { $host = unifi_console($item['hostId']); }
            catch (DomainException $e) { throw new UnifiReadError('invalid_response'); }
            $id = (string)$item['siteId'];
            if (isset($ids[$id]) || count($sites) >= 1000) throw new UnifiReadError('capacity_exceeded');
            $ids[$id] = true;
            $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
            $stats = is_array($item['statistics']['counts'] ?? null) ? $item['statistics']['counts'] : [];
            $counts = [];
            foreach (['totalDevice', 'offlineDevice', 'pendingUpdateDevice', 'wifiClient', 'wiredClient', 'guestClient'] as $field) {
                $value = $stats[$field] ?? null;
                $counts[$field] = is_int($value) && $value >= 0 ? $value : null;
            }
            $description = trim(unifi_text($meta['desc'] ?? '', 120));
            $name = $description !== '' ? $description : trim(unifi_text($meta['name'] ?? '', 120));
            $sites[] = ['id' => $id, 'host_id' => $host, 'name' => $name !== '' ? $name : 'Unnamed site',
                'permission' => unifi_text($item['permission'] ?? '', 32), 'counts' => $counts];
        }
        $next = $page['nextToken'] ?? '';
        if ($next === null || $next === '') return $sites;
        if (!is_string($next) || strlen($next) > 512 || preg_match('/^[\x21-\x7e]+$/D', $next) !== 1 || isset($cursors[$next])) throw new UnifiReadError('invalid_response');
        $cursors[$next] = true; $cursor = $next;
    }
    throw new UnifiReadError('capacity_exceeded');
}

/** Complete pagination or failure. A partial/duplicate page must never erase the last inventory. */
function unifi_pages(callable $read, string $path, int $cap): array
{
    $out = []; $seen = []; $total = null; $offset = 0;
    do {
        $page = $read($path, $offset);
        if (!is_array($page) || !is_int($page['totalCount'] ?? null)
            || !is_int($page['count'] ?? null) || ($page['offset'] ?? null) !== $offset
            || !is_array($page['data'] ?? null) || !array_is_list($page['data'])
            || $page['count'] !== count($page['data']) || $page['count'] > 200
            || $page['totalCount'] < 0 || $page['totalCount'] > $cap) {
            throw new UnifiReadError(is_array($page) && ($page['totalCount'] ?? 0) > $cap
                ? 'capacity_exceeded' : 'invalid_response');
        }
        if ($total !== null && $total !== $page['totalCount']) throw new UnifiReadError('inventory_changed');
        $total = $page['totalCount'];
        foreach ($page['data'] as $row) {
            if (!is_array($row) || !unifi_uuid($row['id'] ?? null) || isset($seen[strtolower($row['id'])])) {
                throw new UnifiReadError('invalid_response');
            }
            $seen[strtolower($row['id'])] = true; $out[] = $row;
        }
        $offset += $page['count'];
        if ($offset > $total || ($page['count'] === 0 && $offset < $total)) throw new UnifiReadError('invalid_response');
    } while ($offset < $total);
    return $out;
}

function unifi_text(mixed $value, int $limit = 160): string
{
    if (!is_string($value) || preg_match('//u', $value) !== 1) return '';
    return mb_substr((string)preg_replace('/[\x00-\x1f\x7f]/u', '', $value), 0, $limit);
}

function unifi_mac(mixed $value): string
{
    return is_string($value) && preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/Di', $value) === 1 ? strtolower($value) : '';
}

function unifi_sites(callable $read): array
{
    return array_map(static fn(array $r): array => ['id' => strtolower($r['id']),
        'name' => unifi_text($r['name'] ?? ''), 'reference' => unifi_text($r['internalReference'] ?? '', 64)],
        unifi_pages($read, '/v1/sites', 200));
}

/** Uplinks are read one device at a time, so only sites up to this size get them on each refresh. */
const MP_UNIFI_UPLINK_MAX_DEVICES = 32;
const MP_UNIFI_SNAPSHOT_VERSION = 2;

/**
 * The parent device from one getAdoptedDeviceDetails body. The official schema
 * ("Device uplink interface overview") has exactly one field, uplink.deviceId (a UUID). It has no
 * uplink or downlink port, so none is stored. A missing or null uplink means UniFi reports no parent
 * (normally the gateway). Anything else malformed, or a body for a different device, is refused.
 */
function unifi_device_uplink(mixed $detail, string $deviceId): string
{
    if (!is_array($detail) || !unifi_uuid($detail['id'] ?? null) || strtolower($detail['id']) !== $deviceId) {
        throw new UnifiReadError('invalid_response');
    }
    if (!array_key_exists('uplink', $detail) || $detail['uplink'] === null) return '';
    $uplink = $detail['uplink'];
    if (!is_array($uplink) || !unifi_uuid($uplink['deviceId'] ?? null)) throw new UnifiReadError('invalid_response');
    $parent = strtolower($uplink['deviceId']);
    return $parent === $deviceId ? '' : $parent;
}

/**
 * Every device's uplink parent, or none. A partial set is never returned, so a failed read can never
 * look like a complete map. Failures here do not fail the inventory refresh.
 *
 * @param list<array{id:string}> $devices
 * @return array{status:string,by_device:array<string,string>}
 */
function unifi_uplinks(callable $read, string $base, array $devices): array
{
    if (count($devices) > MP_UNIFI_UPLINK_MAX_DEVICES) return ['status' => 'too_many_devices', 'by_device' => []];
    $byDevice = [];
    try {
        foreach ($devices as $device) {
            $byDevice[$device['id']] = unifi_device_uplink($read($base . '/devices/' . $device['id'], 0), $device['id']);
        }
    } catch (UnifiReadError $e) {
        return ['status' => $e->reason, 'by_device' => []];
    }
    return ['status' => 'ok', 'by_device' => $byDevice];
}

/** Store only explicit inventory fields, never raw config, passwords, tokens or Wi-Fi PSKs. */
function unifi_snapshot(callable $read, string $site, ?int $now = null): array
{
    if (!unifi_uuid($site)) throw new UnifiReadError('invalid_request');
    $base = '/v1/sites/' . $site;
    $devices = array_map(static function (array $r): array {
        if (!is_string($r['state'] ?? null) || !is_bool($r['firmwareUpdatable'] ?? null)) throw new UnifiReadError('invalid_response');
        return ['id' => strtolower($r['id']), 'name' => unifi_text($r['name'] ?? ''),
            'model' => unifi_text($r['model'] ?? '', 80), 'state' => unifi_text($r['state'], 40),
            'ip' => filter_var($r['ipAddress'] ?? '', FILTER_VALIDATE_IP) ?: '',
            'mac' => unifi_mac($r['macAddress'] ?? ''), 'firmware' => unifi_text($r['firmwareVersion'] ?? '', 80),
            'update_available' => $r['firmwareUpdatable'],
            'features' => array_values(array_intersect(is_array($r['features'] ?? null) ? array_filter($r['features'], 'is_string') : [],
                ['gateway', 'switching', 'accessPoint']))];
    }, unifi_pages($read, $base . '/devices', 500));
    $clients = array_map(static fn(array $r): array => [
        'id' => strtolower($r['id']), 'name' => unifi_text($r['name'] ?? ''),
        'type' => unifi_text($r['type'] ?? '', 40),
        'ip' => filter_var($r['ipAddress'] ?? '', FILTER_VALIDATE_IP) ?: '',
        'mac' => unifi_mac($r['macAddress'] ?? ''),
        'uplink_id' => unifi_uuid($r['uplinkDeviceId'] ?? null) ? strtolower($r['uplinkDeviceId']) : '',
    ], unifi_pages($read, $base . '/clients', 2000));
    // Read last, so a request budget running out costs only the uplinks, never the inventory.
    $uplinks = unifi_uplinks($read, $base, $devices);
    foreach ($devices as &$device) $device['uplink_id'] = $uplinks['by_device'][$device['id']] ?? '';
    unset($device);
    return ['version' => MP_UNIFI_SNAPSHOT_VERSION, 'devices' => $devices, 'clients' => $clients,
        'uplinks' => ['status' => $uplinks['status'],
            'observed_at' => $uplinks['status'] === 'ok' ? gmdate('Y-m-d H:i:s', $now ?? time()) : null,
            'refresh_failure' => '']];
}

/**
 * When this refresh could not read uplinks, keep the last complete set from the previous snapshot of
 * the same connection, with its own older observed_at so readers can show it as out of date. Only
 * devices still in the new inventory keep a parent. Site reassignment already clears the snapshot.
 */
function unifi_snapshot_keep_uplinks(array $snapshot, mixed $previousJson): array
{
    if (($snapshot['uplinks']['status'] ?? '') === 'ok' || !is_string($previousJson) || $previousJson === '') return $snapshot;
    try { $previous = json_decode($previousJson, true, 16, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return $snapshot; }
    if (!is_array($previous) || ($previous['version'] ?? null) !== MP_UNIFI_SNAPSHOT_VERSION
        || !is_array($previous['uplinks'] ?? null) || ($previous['uplinks']['status'] ?? '') !== 'ok'
        || !is_array($previous['devices'] ?? null)) {
        return $snapshot;
    }
    $observed = $previous['uplinks']['observed_at'] ?? null;
    $at = is_string($observed) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $observed, new DateTimeZone('UTC')) : false;
    if ($at === false || $at->format('Y-m-d H:i:s') !== $observed) {
        return $snapshot;
    }
    $parents = [];
    foreach ($previous['devices'] as $old) {
        if (is_array($old) && unifi_uuid($old['id'] ?? null)) {
            $parents[strtolower($old['id'])] = unifi_uuid($old['uplink_id'] ?? null) ? strtolower($old['uplink_id']) : '';
        }
    }
    foreach ($snapshot['devices'] as &$device) $device['uplink_id'] = $parents[$device['id']] ?? '';
    unset($device);
    $snapshot['uplinks'] = ['status' => 'ok', 'observed_at' => $observed,
        'refresh_failure' => (string)$snapshot['uplinks']['status']];
    return $snapshot;
}

function unifi_error_message(string $code): string
{
    return match ($code) {
        'access_denied' => 'UniFi denied access. Check the key, its expiration, and its Network and site permissions.',
        'rate_limited' => 'UniFi asked us to slow down. A later refresh will retry.',
        'not_supported' => 'This console or Network API is unavailable. Check the console link, firmware, and API permissions.',
        'capacity_exceeded' => 'This site exceeds the current inventory limit (500 network devices or 2,000 connected clients).',
        'inventory_changed' => 'Inventory changed during the refresh. The next refresh will try again.',
        'storage_not_ready', 'credential_unavailable' => 'The encrypted credential store needs administrator attention.',
        'unreachable', 'provider_unavailable' => 'The UniFi service or console could not be reached.',
        default => 'The refresh could not be completed. The previous successful inventory has been retained.',
    };
}
