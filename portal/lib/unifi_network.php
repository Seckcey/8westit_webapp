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
 * Most allowed reads are paged lists. The two exceptions are single objects, so they take no paging
 * query and only offset 0: one adopted device's details (getAdoptedDeviceDetails, GET
 * /v1/sites/{siteId}/devices/{deviceId}), the only read endpoint in the official Network API that
 * reports a device's uplink parent, and one network's details (getNetworkDetails, GET
 * /v1/sites/{siteId}/networks/{networkId}), the only one that reports a network's IPv4 range.
 */
function unifi_read_url(string $console, string $path, int $offset = 0): string
{
    unifi_console($console);
    $uuid = '[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}';
    $base = 'https://api.ui.com/v1/connector/consoles/' . rawurlencode($console) . '/proxy/network/integration';
    if (preg_match('~^/v1/sites/' . $uuid . '/(?:devices|networks)/' . $uuid . '$~D', $path) === 1) {
        if ($offset !== 0) throw new UnifiReadError('invalid_request');
        return $base . $path;
    }
    if ($offset < 0 || $offset > 10000
        || preg_match('~^/v1/(?:sites|sites/' . $uuid . '/(?:devices|clients|wans|networks))$~D', $path) !== 1) {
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

/** A site's networks are read at most once an hour, and only while it has at most this many. */
const MP_UNIFI_NETWORK_REFRESH_SEC = 3600;
const MP_UNIFI_NETWORK_MAX = 32;

/** True only when the whole inclusive range is RFC 1918 private IPv4. */
function unifi_private_range(int $start, int $end): bool
{
    foreach ([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16]] as [$net, $bits]) {
        $low = (int)ip2long($net); $high = $low + (1 << (32 - $bits)) - 1;
        if ($start >= $low && $end <= $high) return true;
    }
    return false;
}

/**
 * The canonical private IPv4 network for one address and prefix (8..30), for example 192.168.3.0/24
 * for 192.168.3.1 and 24, or null. A range that is not wholly private (public, loopback, link-local,
 * multicast or shared address space) is refused.
 */
function unifi_private_cidr(mixed $address, mixed $prefix): ?string
{
    if (!is_string($address) || !is_int($prefix) || $prefix < 8 || $prefix > 30
        || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return null;
    $value = ip2long($address);
    if ($value === false || long2ip($value) !== $address) return null;
    $size = 1 << (32 - $prefix); $start = $value - ($value % $size);
    return unifi_private_range($start, $start + $size - 1) ? long2ip($start) . '/' . $prefix : null;
}

/**
 * One network from getNetworkDetails (or, for an UNMANAGED network, its list row), or null when it
 * cannot be used. Only display-safe fields are kept: id, name, VLAN, how UniFi manages it, whether it
 * is on, and its private IPv4 range. DHCP, NAT, WAN and every other provider field are dropped.
 * GATEWAY and SWITCH networks need ipv4Configuration.hostIpAddress and prefixLength (8..30) whose
 * whole range is private. An UNMANAGED network is VLAN-only and has no range ('' here). A body for a
 * different network is refused outright, so a confused reply never lands under the wrong id.
 * @return array{id:string,name:string,vlan_id:?int,management:string,enabled:bool,cidr:string}|null
 */
function unifi_network_detail(mixed $detail, string $networkId): ?array
{
    if (!is_array($detail) || !unifi_uuid($detail['id'] ?? null) || strtolower($detail['id']) !== $networkId) {
        throw new UnifiReadError('invalid_response');
    }
    $management = $detail['management'] ?? null;
    if (!in_array($management, ['GATEWAY', 'SWITCH', 'UNMANAGED'], true) || !is_bool($detail['enabled'] ?? null)) return null;
    $cidr = '';
    if ($management !== 'UNMANAGED') {
        $ipv4 = $detail['ipv4Configuration'] ?? null;
        $cidr = is_array($ipv4) ? unifi_private_cidr($ipv4['hostIpAddress'] ?? null, $ipv4['prefixLength'] ?? null) : null;
        if ($cidr === null) return null;
    }
    $vlan = $detail['vlanId'] ?? null;
    return ['id' => $networkId, 'name' => trim(unifi_text($detail['name'] ?? '', 120)),
        'vlan_id' => is_int($vlan) && $vlan >= 1 && $vlan <= 4094 ? $vlan : null,
        'management' => $management, 'enabled' => $detail['enabled'], 'cidr' => $cidr];
}

/**
 * Every usable network of one site, or none: a failed read never returns part of the list. The list
 * (getNetworksOverviewPage) gives the ids; each GATEWAY or SWITCH network's range comes from its own
 * details read. A site with more than MP_UNIFI_NETWORK_MAX networks is not read at all.
 * @return array{status:string,list:list<array{id:string,name:string,vlan_id:?int,management:string,enabled:bool,cidr:string}>}
 */
function unifi_networks(callable $read, string $site): array
{
    if (!unifi_uuid($site)) return ['status' => 'invalid_request', 'list' => []];
    $base = '/v1/sites/' . strtolower($site); $list = [];
    try {
        foreach (unifi_pages($read, $base . '/networks', MP_UNIFI_NETWORK_MAX) as $row) {
            $id = strtolower($row['id']);
            $network = ($row['management'] ?? null) === 'UNMANAGED'
                ? unifi_network_detail($row, $id)
                : unifi_network_detail($read($base . '/networks/' . $id, 0), $id);
            if ($network !== null) $list[] = $network;
        }
    } catch (UnifiReadError $e) {
        return ['status' => $e->reason === 'capacity_exceeded' ? 'too_many_networks' : $e->reason, 'list' => []];
    }
    usort($list, static fn(array $a, array $b): int
        => [$a['vlan_id'] ?? 4095, $a['name'], $a['id']] <=> [$b['vlan_id'] ?? 4095, $b['name'], $b['id']]);
    return ['status' => 'ok', 'list' => $list];
}

/** One saved network entry, checked strictly, or null. */
function unifi_network_stored(mixed $network): ?array
{
    if (!is_array($network) || !unifi_uuid($network['id'] ?? null) || strtolower($network['id']) !== $network['id']
        || !is_string($network['name'] ?? null) || trim(unifi_text($network['name'], 120)) !== $network['name']
        || !in_array($network['management'] ?? null, ['GATEWAY', 'SWITCH', 'UNMANAGED'], true)
        || !is_bool($network['enabled'] ?? null) || !array_key_exists('vlan_id', $network)
        || !($network['vlan_id'] === null || (is_int($network['vlan_id']) && $network['vlan_id'] >= 1 && $network['vlan_id'] <= 4094))
        || !is_string($network['cidr'] ?? null)) return null;
    if ($network['management'] === 'UNMANAGED') {
        if ($network['cidr'] !== '') return null;
    } elseif (preg_match('~^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$~D', $network['cidr'], $m) !== 1
        || unifi_private_cidr($m[1], (int)$m[2]) !== $network['cidr']) {
        return null;
    }
    return ['id' => $network['id'], 'name' => $network['name'], 'vlan_id' => $network['vlan_id'],
        'management' => $network['management'], 'enabled' => $network['enabled'], 'cidr' => $network['cidr']];
}

/** After a failed networks read, the next try waits this long (a read cut short by the worker's own budget does not). */
const MP_UNIFI_NETWORK_RETRY_SEC = 1800;

/** True for a saved 'Y-m-d H:i:s' UTC time, exactly as written. */
function unifi_networks_time(mixed $value): bool
{
    $at = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC')) : false;
    return $at !== false && $at->format('Y-m-d H:i:s') === $value;
}

/** Seconds since a saved time, or null when there is none or it lies in the future (never trusted). */
function unifi_networks_age(?string $at, int $now): ?int
{
    if ($at === null || !unifi_networks_time($at)) return null;
    $age = $now - (new DateTimeImmutable($at, new DateTimeZone('UTC')))->getTimestamp();
    return $age >= 0 ? $age : null;
}

/**
 * A saved networks block (an array or its JSON), checked strictly, or null. Only a block read from
 * this exact site counts. attempted_at is the time of the last read, complete or not (null on blocks
 * saved before it existed). It has one of three shapes:
 * - a complete read: status ok, observed_at set, refresh_failure '';
 * - a failed refresh after a complete one: status ok, the last complete list and its older
 *   observed_at, and refresh_failure saying why;
 * - no complete read yet: status is the failure, observed_at null, refresh_failure '', no networks.
 * @return array{status:string,observed_at:?string,attempted_at:?string,refresh_failure:string,site_id:string,list:list<array{id:string,name:string,vlan_id:?int,management:string,enabled:bool,cidr:string}>}|null
 */
function unifi_networks_block(mixed $block, string $site): ?array
{
    if (is_string($block)) {
        try { $block = json_decode($block, true, 8, JSON_THROW_ON_ERROR); } catch (Throwable $e) { return null; }
    }
    if (!is_array($block) || !unifi_uuid($site) || ($block['site_id'] ?? null) !== strtolower($site)) return null;
    $status = $block['status'] ?? null; $failure = $block['refresh_failure'] ?? null;
    $observed = $block['observed_at'] ?? null; $attempted = $block['attempted_at'] ?? null;
    if (!is_string($status) || preg_match('/^[a-z_]{1,40}$/D', $status) !== 1
        || !is_string($failure) || preg_match('/^[a-z_]{0,40}$/D', $failure) !== 1) return null;
    if (($observed !== null && !unifi_networks_time($observed)) || ($attempted !== null && !unifi_networks_time($attempted))) return null;
    $list = $block['list'] ?? null;
    if (!is_array($list) || !array_is_list($list) || count($list) > MP_UNIFI_NETWORK_MAX) return null;
    if ($status === 'ok' ? $observed === null : ($observed !== null || $failure !== '' || $list !== [])) return null;
    $clean = []; $ids = [];
    foreach ($list as $entry) {
        $network = unifi_network_stored($entry);
        if ($network === null || isset($ids[$network['id']])) return null;
        $ids[$network['id']] = true; $clean[] = $network;
    }
    return ['status' => $status, 'observed_at' => $observed, 'attempted_at' => $attempted, 'refresh_failure' => $failure,
        'site_id' => strtolower($site), 'list' => $clean];
}

/**
 * Add the site's networks to a fresh snapshot. The saved block is carried forward without reading
 * while its complete read is under MP_UNIFI_NETWORK_REFRESH_SEC old, or for MP_UNIFI_NETWORK_RETRY_SEC
 * after a failed read, so a console that refuses, limits or times out is not asked up to 33 times
 * every 5 minutes. A read cut short by the worker's own budget (reader_budget) tries again at the next
 * refresh. Otherwise the networks are read again; if that fails, the last complete list is kept with
 * its older time and the failure is recorded. This step never fails the inventory refresh.
 */
function unifi_snapshot_networks(array $snapshot, callable $read, string $site, mixed $previousJson, ?int $now = null): array
{
    $now ??= time(); $previous = null;
    if (is_string($previousJson) && $previousJson !== '') {
        try { $decoded = json_decode($previousJson, true, 16, JSON_THROW_ON_ERROR); } catch (Throwable $e) { $decoded = null; }
        $previous = is_array($decoded) ? unifi_networks_block($decoded['networks'] ?? null, $site) : null;
    }
    if ($previous !== null) {
        $failure = $previous['status'] !== 'ok' ? $previous['status'] : $previous['refresh_failure'];
        $sinceRead = unifi_networks_age($previous['observed_at'], $now);
        $sinceTry = unifi_networks_age($previous['attempted_at'], $now);
        if (($failure === '' && $sinceRead !== null && $sinceRead < MP_UNIFI_NETWORK_REFRESH_SEC)
            || ($failure !== '' && $failure !== 'reader_budget' && $sinceTry !== null && $sinceTry < MP_UNIFI_NETWORK_RETRY_SEC)) {
            $snapshot['networks'] = $previous;
            return $snapshot;
        }
    }
    try { $result = unifi_uuid($site) ? unifi_networks($read, $site) : ['status' => 'invalid_request', 'list' => []]; }
    catch (Throwable $e) { $result = ['status' => 'invalid_response', 'list' => []]; }
    $siteId = strtolower($site); $stamp = gmdate('Y-m-d H:i:s', $now);
    if ($result['status'] === 'ok') {
        $snapshot['networks'] = ['status' => 'ok', 'observed_at' => $stamp, 'attempted_at' => $stamp, 'refresh_failure' => '',
            'site_id' => $siteId, 'list' => $result['list']];
    } elseif ($previous !== null && $previous['status'] === 'ok') {
        $snapshot['networks'] = array_replace($previous, ['attempted_at' => $stamp, 'refresh_failure' => $result['status']]);
    } else {
        $snapshot['networks'] = ['status' => $result['status'], 'observed_at' => null, 'attempted_at' => $stamp, 'refresh_failure' => '',
            'site_id' => $siteId, 'list' => []];
    }
    return $snapshot;
}

/** Plain words for why a site's networks could not be read. */
function unifi_networks_message(string $code): string
{
    return match ($code) {
        'not_supported' => 'UniFi did not share this site\'s networks. Its UniFi Network version may be too old for this.',
        'access_denied' => 'The UniFi key cannot read this site\'s networks. Check its Network permissions.',
        'too_many_networks' => 'This site has more than ' . MP_UNIFI_NETWORK_MAX . ' networks, so its networks are not read.',
        'rate_limited', 'reader_budget' => 'UniFi was busy. The networks will be read again shortly.',
        default => 'The networks could not be read this time. A later refresh will try again.',
    };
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
