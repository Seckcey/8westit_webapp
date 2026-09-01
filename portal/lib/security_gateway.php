<?php
/**
 * Read-only Milepost client for the separate 8 West Security Gateway.
 *
 * This boundary can read normalized provider evidence only. It cannot provision a provider
 * account, validate or synchronize it, ingest events, install software, change policy, quarantine,
 * isolate, scan, license, or otherwise mutate Bitdefender or the gateway. Provider credentials and
 * raw GravityZone payloads never enter Milepost.
 */
declare(strict_types=1);

const MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES = 1048576;
const MP_SECURITY_GATEWAY_MAX_ENDPOINTS = 500;

/** Literal-true, default-off release gate. */
function mp_security_gateway_enabled(?array $raw = null): bool
{
    if ($raw === null) {
        $configured = cfg('security_gateway', []);
        $raw = is_array($configured) ? $configured : [];
    }
    return ($raw['enabled'] ?? null) === true;
}

/**
 * Validate the complete server-side reader configuration. Enabling the switch alone is inert:
 * HTTPS origin, dedicated identity, dedicated secret, and a non-empty tenant allowlist are all
 * required before a request can be made.
 *
 * @return array{base_url:string,key_id:string,hmac_secret:string,tenant_slugs:list<string>,timeout_seconds:int}|null
 */
function mp_security_gateway_config(?array $raw = null): ?array
{
    if ($raw === null) {
        $configured = cfg('security_gateway', []);
        $raw = is_array($configured) ? $configured : [];
    }
    if (!mp_security_gateway_enabled($raw)) return null;

    $baseUrl = rtrim((string)($raw['base_url'] ?? ''), '/');
    $parts = $baseUrl === '' ? false : parse_url($baseUrl);
    $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
    $hostForIP = trim($host, '[]');
    $hostValid = filter_var($hostForIP, FILTER_VALIDATE_IP) !== false
        || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    if (strlen($baseUrl) > 2048 || preg_match('/[\x00-\x20\x7F]/', $baseUrl) === 1
        || !is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || $host === '' || !$hostValid
        || array_key_exists('user', $parts)
        || array_key_exists('pass', $parts)
        || array_key_exists('query', $parts)
        || array_key_exists('fragment', $parts)
        || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
        return null;
    }
    if (isset($parts['port']) && ((int)$parts['port'] < 1 || (int)$parts['port'] > 65535)) return null;

    $keyId = (string)($raw['key_id'] ?? '');
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D', $keyId) !== 1) return null;

    $secret = (string)($raw['hmac_secret'] ?? '');
    if (strlen($secret) < 32 || strlen($secret) > 256 || preg_match('/[\x00-\x1F\x7F]/', $secret) === 1) {
        return null;
    }

    $tenantSlugs = $raw['tenant_slugs'] ?? null;
    if (!is_array($tenantSlugs) || !array_is_list($tenantSlugs)
        || $tenantSlugs === [] || count($tenantSlugs) > 100) {
        return null;
    }
    $seen = [];
    foreach ($tenantSlugs as $slug) {
        if (!is_string($slug) || !mp_security_gateway_tenant_valid($slug) || isset($seen[$slug])) return null;
        $seen[$slug] = true;
    }

    $timeout = $raw['timeout_seconds'] ?? 5;
    if (!is_int($timeout) || $timeout < 1 || $timeout > 15) return null;

    return [
        'base_url' => $baseUrl,
        'key_id' => $keyId,
        'hmac_secret' => $secret,
        'tenant_slugs' => array_values($tenantSlugs),
        'timeout_seconds' => $timeout,
    ];
}

function mp_security_gateway_tenant_valid(string $tenant): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $tenant) === 1;
}

function mp_security_gateway_tenant_allowed(string $tenant, array $config): bool
{
    return mp_security_gateway_tenant_valid($tenant)
        && in_array($tenant, $config['tenant_slugs'] ?? [], true);
}

/** Exact Security Gateway HMAC contract. */
function mp_security_gateway_sign(
    string $secret,
    string $method,
    string $escapedPath,
    string $timestamp,
    string $nonce,
    string $body = ''
): string {
    $canonical = strtoupper($method) . "\n" . $escapedPath . "\n" . $timestamp . "\n" . $nonce
        . "\n" . hash('sha256', $body);
    return hash_hmac('sha256', $canonical, $secret);
}

function mp_security_gateway_nonce(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Default HTTPS transport. It refuses redirects, verifies TLS, and aborts once the bounded response
 * ceiling is crossed. Returned errors are closed vocabulary; cURL/provider text is never exposed.
 *
 * @return array{status:int,body:string,error:string}
 */
function mp_security_gateway_transport(string $url, array $headers, int $timeout, int $maxBytes): array
{
    if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'error' => 'transport_unavailable'];

    $body = '';
    $tooLarge = false;
    $ch = curl_init($url);
    if ($ch === false) return ['status' => 0, 'body' => '', 'error' => 'transport_unavailable'];

    $options = [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_USERAGENT => 'Milepost-Security-Gateway-Reader/1.0',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
            if (strlen($body) + strlen($chunk) > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ];
    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $options);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($tooLarge) return ['status' => $status, 'body' => '', 'error' => 'response_too_large'];
    if ($ok === false) return ['status' => $status, 'body' => '', 'error' => 'transport_error'];
    return ['status' => $status, 'body' => $body, 'error' => ''];
}

/**
 * Perform one signed GET against the closed read-only route set.
 *
 * @param callable|null $transport fn(string,array,int,int):array{status:int,body:string,error:string}
 * @return array{ok:bool,data?:array<string,mixed>,error?:string}
 */
function mp_security_gateway_request(
    string $tenant,
    string $resource,
    array $config,
    ?callable $transport = null,
    ?int $now = null,
    ?string $nonce = null
): array {
    if (!mp_security_gateway_tenant_allowed($tenant, $config)) {
        return ['ok' => false, 'error' => 'tenant_not_allowed'];
    }
    if (!in_array($resource, ['summary', 'endpoints', 'incidents'], true)) {
        return ['ok' => false, 'error' => 'route_not_allowed'];
    }

    $timestamp = (string)($now ?? time());
    $nonce = $nonce ?? mp_security_gateway_nonce();
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{15,127}$/D', $nonce) !== 1) {
        return ['ok' => false, 'error' => 'request_identity_invalid'];
    }
    $path = '/v1/tenants/' . rawurlencode($tenant) . '/' . $resource;
    $signature = mp_security_gateway_sign(
        (string)$config['hmac_secret'],
        'GET',
        $path,
        $timestamp,
        $nonce,
        ''
    );
    $headers = [
        'Accept: application/json',
        'X-8West-Key-Id: ' . (string)$config['key_id'],
        'X-8West-Timestamp: ' . $timestamp,
        'X-8West-Nonce: ' . $nonce,
        'X-8West-Signature: ' . $signature,
    ];

    $sender = $transport ?? 'mp_security_gateway_transport';
    try {
        $response = $sender(
            (string)$config['base_url'] . $path,
            $headers,
            (int)$config['timeout_seconds'],
            MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES
        );
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'transport_error'];
    }
    if (!is_array($response) || !is_int($response['status'] ?? null)
        || !is_string($response['body'] ?? null) || !is_string($response['error'] ?? null)) {
        return ['ok' => false, 'error' => 'transport_error'];
    }
    if ($response['error'] !== '') return ['ok' => false, 'error' => $response['error']];
    if ($response['status'] !== 200) {
        $error = match ($response['status']) {
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            429 => 'rate_limited',
            default => 'gateway_unavailable',
        };
        return ['ok' => false, 'error' => $error];
    }
    if ($response['body'] === '' || strlen($response['body']) > MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    try {
        $decoded = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    if (!is_array($decoded) || array_is_list($decoded)) return ['ok' => false, 'error' => 'invalid_response'];
    return ['ok' => true, 'data' => $decoded];
}

/** @return array{state:string,reason:string}|null */
function mp_security_gateway_component(mixed $raw): ?array
{
    if (!is_array($raw) || array_is_list($raw)) return null;
    $state = $raw['state'] ?? null;
    $reason = $raw['reason'] ?? '';
    if (!is_string($state) || !in_array($state, ['complete', 'unavailable', 'stale', 'never_synced'], true)
        || !is_string($reason) || strlen($reason) > 255
        || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
        return null;
    }
    return ['state' => $state, 'reason' => $reason];
}

function mp_security_gateway_timestamp(mixed $value, bool $nullable = false): ?string
{
    if ($nullable && $value === null) return null;
    if (!is_string($value) || $value === '' || strlen($value) > 64
        || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
        || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1
        || strtotime($value) === false) {
        return null;
    }
    return $value;
}

function mp_security_gateway_nonnegative_int(mixed $value): ?int
{
    return is_int($value) && $value >= 0 ? $value : null;
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_summary(array $raw, string $tenant): ?array
{
    if (($raw['tenant_id'] ?? null) !== $tenant || ($raw['provider'] ?? null) !== 'bitdefender'
        || !is_bool($raw['configured'] ?? null) || !is_bool($raw['enabled'] ?? null)) {
        return null;
    }
    $endpointStatus = mp_security_gateway_component($raw['endpoint_status'] ?? null);
    $incidentStatus = mp_security_gateway_component($raw['incident_status'] ?? null);
    $usageStatus = mp_security_gateway_component($raw['usage_status'] ?? null);
    if ($endpointStatus === null || $incidentStatus === null || $usageStatus === null) return null;

    $counts = [];
    foreach ([
        'endpoint_count', 'agent_current_count', 'attention_count', 'stale_count',
        'active_incident_count', 'secure_plan_usage', 'minimum_endpoint_commitment',
    ] as $field) {
        $value = mp_security_gateway_nonnegative_int($raw[$field] ?? null);
        if ($value === null) return null;
        $counts[$field] = $value;
    }
    if ($counts['agent_current_count'] + $counts['attention_count'] + $counts['stale_count']
        > $counts['endpoint_count']) return null;

    $sourceMode = $raw['last_source_mode'] ?? '';
    if (!is_string($sourceMode) || !in_array($sourceMode, ['', 'mock', 'live'], true)) return null;
    $lastSync = $raw['last_sync_at'] ?? null;
    if ($lastSync !== null && mp_security_gateway_timestamp($lastSync, true) === null) return null;
    $usageMonth = $raw['usage_month'] ?? '';
    if (!is_string($usageMonth)
        || ($usageMonth !== '' && preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $usageMonth) !== 1)) {
        return null;
    }

    $usage = $raw['usage_by_product'] ?? [];
    // json_decode() represents both an empty JSON object and an empty JSON array as []; accept that
    // one empty value, but require every non-empty usage map to remain an object/associative array.
    if (!is_array($usage) || ($usage !== [] && array_is_list($usage)) || count($usage) > 32) return null;
    $normalizedUsage = [];
    foreach ($usage as $code => $quantity) {
        if (!is_string($code) || preg_match('/^[a-z0-9][a-z0-9_]{0,95}$/D', $code) !== 1
            || mp_security_gateway_nonnegative_int($quantity) === null) return null;
        $normalizedUsage[$code] = $quantity;
    }

    return array_merge([
        'tenant_id' => $tenant,
        'provider' => 'bitdefender',
        'configured' => $raw['configured'],
        'enabled' => $raw['enabled'],
        'last_sync_at' => $lastSync,
        'last_source_mode' => $sourceMode,
        'endpoint_status' => $endpointStatus,
        'incident_status' => $incidentStatus,
        'usage_status' => $usageStatus,
        'usage_by_product' => $normalizedUsage,
        'usage_month' => $usageMonth,
    ], $counts);
}

/** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
function mp_security_gateway_read_summary(
    string $tenant,
    ?array $rawConfig = null,
    ?callable $transport = null,
    ?int $now = null,
    ?string $nonce = null
): array {
    $config = mp_security_gateway_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'integration_unavailable'];
    $response = mp_security_gateway_request($tenant, 'summary', $config, $transport, $now, $nonce);
    if (!$response['ok']) return $response;
    $summary = mp_security_gateway_normalize_summary($response['data'], $tenant);
    return $summary === null
        ? ['ok' => false, 'error' => 'invalid_response']
        : ['ok' => true, 'data' => $summary];
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_endpoint(array $raw, string $tenant): ?array
{
    if (($raw['tenant_id'] ?? null) !== $tenant || ($raw['provider'] ?? null) !== 'bitdefender') return null;
    foreach (['external_id' => 160, 'external_company_id' => 128, 'name' => 255] as $field => $max) {
        $value = $raw[$field] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) return null;
    }
    $fqdn = $raw['fqdn'] ?? '';
    $os = $raw['operating_system'] ?? '';
    if (!is_string($fqdn) || strlen($fqdn) > 255 || !is_string($os) || strlen($os) > 255
        || preg_match('/[\x00-\x1F\x7F]/', $fqdn . $os) === 1) return null;

    $machineType = $raw['machine_type'] ?? null;
    $protection = $raw['protection_state'] ?? null;
    if (!is_string($machineType)
        || !in_array($machineType, ['computer', 'server', 'virtual_machine', 'cloud_instance', 'other'], true)
        || !is_string($protection)
        || !in_array($protection, ['unknown', 'agent_current', 'attention_required', 'not_enrolled', 'stale'], true)
        || !is_bool($raw['product_outdated'] ?? null)) return null;

    $observedAt = mp_security_gateway_timestamp($raw['observed_at'] ?? null);
    if ($observedAt === null) return null;
    $lastSeenAt = $raw['last_seen_at'] ?? null;
    if ($lastSeenAt !== null && mp_security_gateway_timestamp($lastSeenAt, true) === null) return null;
    $agentId = $raw['milepost_agent_id'] ?? null;
    if ($agentId !== null && (!is_int($agentId) || $agentId <= 0)) return null;

    // Deliberately omit provider external IDs and company IDs from the Milepost presentation model.
    return [
        'milepost_agent_id' => $agentId,
        'name' => $raw['name'],
        'fqdn' => $fqdn,
        'operating_system' => $os,
        'machine_type' => $machineType,
        'protection_state' => $protection,
        'product_outdated' => $raw['product_outdated'],
        'last_seen_at' => $lastSeenAt,
        'observed_at' => $observedAt,
    ];
}

/** @return array{ok:bool,data?:list<array<string,mixed>>,error?:string} */
function mp_security_gateway_read_endpoints(
    string $tenant,
    ?array $rawConfig = null,
    ?callable $transport = null,
    ?int $now = null,
    ?string $nonce = null
): array {
    $config = mp_security_gateway_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'integration_unavailable'];
    $response = mp_security_gateway_request($tenant, 'endpoints', $config, $transport, $now, $nonce);
    if (!$response['ok']) return $response;
    $raw = $response['data'];
    $items = $raw['items'] ?? null;
    $count = $raw['count'] ?? null;
    $limit = $raw['limit'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) > MP_SECURITY_GATEWAY_MAX_ENDPOINTS
        || !is_int($count) || $count !== count($items)
        || !is_int($limit) || $limit !== MP_SECURITY_GATEWAY_MAX_ENDPOINTS) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $normalized = [];
    $externalIDs = [];
    foreach ($items as $item) {
        if (!is_array($item) || array_is_list($item)) return ['ok' => false, 'error' => 'invalid_response'];
        $externalID = $item['external_id'] ?? null;
        if (!is_string($externalID) || isset($externalIDs[$externalID])) {
            return ['ok' => false, 'error' => 'invalid_response'];
        }
        $externalIDs[$externalID] = true;
        $endpoint = mp_security_gateway_normalize_endpoint($item, $tenant);
        if ($endpoint === null) return ['ok' => false, 'error' => 'invalid_response'];
        $normalized[] = $endpoint;
    }
    return ['ok' => true, 'data' => $normalized];
}

function mp_security_gateway_component_label(string $state): string
{
    return match ($state) {
        'complete' => 'Current',
        'stale' => 'Stale',
        'unavailable' => 'Unavailable',
        default => 'Never synchronized',
    };
}

function mp_security_gateway_protection_label(string $state): string
{
    return match ($state) {
        'agent_current' => 'BEST current',
        'attention_required' => 'Attention required',
        'not_enrolled' => 'Not enrolled',
        'stale' => 'Stale',
        default => 'Unknown',
    };
}
