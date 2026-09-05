<?php
/**
 * Narrow Milepost client for the separate 8 West Security Gateway.
 *
 * The default surface reads normalized provider evidence. Its only mutation is the independently
 * gated quick_scan request: the gateway remains the task owner and provider boundary. This client
 * cannot provision accounts, synchronize them, ingest events, install software, change policy,
 * quarantine, isolate, license, or submit an arbitrary provider action. Provider credentials,
 * provider identifiers, provider task IDs, and raw GravityZone payloads never enter Milepost.
 */
declare(strict_types=1);

const MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES = 1048576;
const MP_SECURITY_GATEWAY_MAX_ENDPOINTS = 500;
const MP_SECURITY_GATEWAY_MAX_SYNC_RUNS = 100;
const MP_SECURITY_GATEWAY_MAX_ACTIONS = 100;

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
 * @return array{base_url:string,key_id:string,hmac_secret:string,tenant_slugs:list<string>,timeout_seconds:int,actions_enabled:bool,can_mutate:bool}|null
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
        // A portal deploy cannot expose a provider mutation. Runtime activation is a separate release.
        'actions_enabled' => ($raw['actions_enabled'] ?? null) === true,
        'can_mutate' => false,
    ];
}

/**
 * Validate the separately keyed action-history channel without enabling mutations. Keeping this
 * reader usable while the action kill switch is off lets operators reconcile an already accepted
 * request without reopening provider dispatch.
 *
 * @return array{base_url:string,key_id:string,hmac_secret:string,tenant_slugs:list<string>,timeout_seconds:int,actions_enabled:bool,can_mutate:bool}|null
 */
function mp_security_gateway_action_reader_config(?array $raw = null): ?array
{
    if ($raw === null) {
        $configured = cfg('security_gateway', []);
        $raw = is_array($configured) ? $configured : [];
    }
    $read = mp_security_gateway_config($raw);
    if ($read === null) return null;

    $keyId = (string)($raw['action_key_id'] ?? '');
    $secret = (string)($raw['action_hmac_secret'] ?? '');
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D', $keyId) !== 1
        || $keyId === $read['key_id']
        || strlen($secret) < 32 || strlen($secret) > 256
        || preg_match('/[\x00-\x1F\x7F]/', $secret) === 1
        || hash_equals($read['hmac_secret'], $secret)) {
        return null;
    }
    $read['key_id'] = $keyId;
    $read['hmac_secret'] = $secret;
    $read['can_mutate'] = false;
    return $read;
}

/**
 * Validate the separately keyed mutation channel. A read credential can never become an action
 * credential merely because a browser or deploy turns on a boolean.
 *
 * @return array{base_url:string,key_id:string,hmac_secret:string,tenant_slugs:list<string>,timeout_seconds:int,actions_enabled:bool,can_mutate:bool}|null
 */
function mp_security_gateway_action_config(?array $raw = null): ?array
{
    $config = mp_security_gateway_action_reader_config($raw);
    if ($config === null || $config['actions_enabled'] !== true) return null;
    $config['can_mutate'] = true;
    return $config;
}

/** Literal-true, separately keyed, independently default-off action gate. */
function mp_security_gateway_actions_enabled(?array $raw = null): bool
{
    return mp_security_gateway_action_config($raw) !== null;
}

/** The action-to-role map is deliberately closed. */
function mp_security_gateway_action_allowed(array $user, string $action, ?array $raw = null): bool
{
    if (!mp_security_gateway_actions_enabled($raw)) return false;
    $roles = ['quick_scan' => ['admin', 'tech']];
    return isset($roles[$action])
        && in_array((string)($user['role'] ?? ''), $roles[$action], true);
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
function mp_security_gateway_transport(
    string $url,
    array $headers,
    int $timeout,
    int $maxBytes,
    string $method = 'GET',
    string $requestBody = ''
): array
{
    if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'error' => 'transport_unavailable'];

    $responseBody = '';
    $tooLarge = false;
    $ch = curl_init($url);
    if ($ch === false) return ['status' => 0, 'body' => '', 'error' => 'transport_unavailable'];

    $options = [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_USERAGENT => 'Milepost-Security-Gateway/2.0',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$tooLarge, $maxBytes): int {
            if (strlen($responseBody) + strlen($chunk) > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ];
    if ($method === 'GET') {
        $options[CURLOPT_HTTPGET] = true;
    } else {
        $options[CURLOPT_CUSTOMREQUEST] = $method;
        $options[CURLOPT_POSTFIELDS] = $requestBody;
    }
    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $options);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($tooLarge) return ['status' => $status, 'body' => '', 'error' => 'response_too_large'];
    if ($ok === false) return ['status' => $status, 'body' => '', 'error' => 'transport_error'];
    return ['status' => $status, 'body' => $responseBody, 'error' => ''];
}

/**
 * Build one route from a closed operation name. Neither path segments nor methods are accepted
 * directly from a browser request.
 *
 * @return array{method:string,path:string,success_statuses:list<int>}|null
 */
function mp_security_gateway_route(string $tenant, string $operation, ?string $reference = null): ?array
{
    $root = '/v1/tenants/' . rawurlencode($tenant);
    $simple = [
        'summary' => 'summary',
        'endpoints' => 'endpoints',
        'incidents' => 'incidents',
        'sync_runs' => 'sync-runs',
        'actions' => 'actions',
    ];
    if (isset($simple[$operation]) && $reference === null) {
        return ['method' => 'GET', 'path' => $root . '/' . $simple[$operation], 'success_statuses' => [200]];
    }
    $referenceKind = $operation === 'action_detail' ? 'action' : 'endpoint';
    if ($reference === null || !mp_security_gateway_reference_valid($reference, $referenceKind)) return null;
    $escaped = rawurlencode($reference);
    return match ($operation) {
        'endpoint_detail' => ['method' => 'GET', 'path' => $root . '/endpoints/' . $escaped, 'success_statuses' => [200]],
        'endpoint_action' => ['method' => 'POST', 'path' => $root . '/endpoints/' . $escaped . '/actions', 'success_statuses' => [200, 202]],
        'action_detail' => ['method' => 'GET', 'path' => $root . '/actions/' . $escaped, 'success_statuses' => [200]],
        default => null,
    };
}

function mp_security_gateway_reference_valid(mixed $value, string $kind): bool
{
    if (!is_string($value)) return false;
    $pattern = match ($kind) {
        'endpoint' => '/^ep_[a-f0-9]{32}$/D',
        'action' => '/^act_[a-f0-9]{32}$/D',
        'sync_run' => '/^sync_[a-f0-9]{32}$/D',
        default => null,
    };
    return $pattern !== null && preg_match($pattern, $value) === 1;
}

/**
 * Perform one signed request against the closed normalized gateway route set.
 *
 * @param callable|null $transport fn(string,array,int,int,string,string):array{status:int,body:string,error:string}
 * @param array<string,mixed>|null $payload
 * @return array{ok:bool,data?:array<string,mixed>,error?:string}
 */
function mp_security_gateway_request(
    string $tenant,
    string $resource,
    array $config,
    ?callable $transport = null,
    ?int $now = null,
    ?string $nonce = null,
    ?string $reference = null,
    ?array $payload = null
): array {
    if (!mp_security_gateway_tenant_allowed($tenant, $config)) {
        return ['ok' => false, 'error' => 'tenant_not_allowed'];
    }
    $route = mp_security_gateway_route($tenant, $resource, $reference);
    if ($route === null) return ['ok' => false, 'error' => 'route_not_allowed'];
    if ($route['method'] === 'POST' && ($config['can_mutate'] ?? false) !== true) {
        return ['ok' => false, 'error' => 'route_not_allowed'];
    }
    if (($route['method'] === 'GET' && $payload !== null)
        || ($route['method'] === 'POST' && $payload === null)) {
        return ['ok' => false, 'error' => 'invalid_request'];
    }

    $timestamp = (string)($now ?? time());
    $nonce = $nonce ?? mp_security_gateway_nonce();
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{15,127}$/D', $nonce) !== 1) {
        return ['ok' => false, 'error' => 'request_identity_invalid'];
    }
    $path = $route['path'];
    try {
        $requestBody = $payload === null
            ? ''
            : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'error' => 'invalid_request'];
    }
    $signature = mp_security_gateway_sign(
        (string)$config['hmac_secret'],
        $route['method'],
        $path,
        $timestamp,
        $nonce,
        $requestBody
    );
    $headers = [
        'Accept: application/json',
        'X-8West-Key-Id: ' . (string)$config['key_id'],
        'X-8West-Timestamp: ' . $timestamp,
        'X-8West-Nonce: ' . $nonce,
        'X-8West-Signature: ' . $signature,
    ];
    if ($route['method'] === 'POST') $headers[] = 'Content-Type: application/json';

    $sender = $transport ?? 'mp_security_gateway_transport';
    try {
        $response = $sender(
            (string)$config['base_url'] . $path,
            $headers,
            (int)$config['timeout_seconds'],
            MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES,
            $route['method'],
            $requestBody
        );
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'transport_error'];
    }
    if (!is_array($response) || !is_int($response['status'] ?? null)
        || !is_string($response['body'] ?? null) || !is_string($response['error'] ?? null)) {
        return ['ok' => false, 'error' => 'transport_error'];
    }
    if ($response['error'] !== '') return ['ok' => false, 'error' => $response['error']];
    if (!in_array($response['status'], $route['success_statuses'], true)) {
        $error = match ($response['status']) {
            400 => 'invalid_request',
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            422 => 'rejected',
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
    return ['ok' => true, 'data' => $decoded, 'status' => $response['status']];
}

/** @return array{state:string,reason:string}|null */
function mp_security_gateway_component(mixed $raw): ?array
{
    if (!is_array($raw) || !mp_security_gateway_keys_exact($raw, ['state'], ['reason'])) return null;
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

function mp_security_gateway_safe_text(mixed $value, int $max, bool $allowEmpty = true): ?string
{
    if (!is_string($value) || strlen($value) > $max
        || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
        || (!$allowEmpty && trim($value) === '')) return null;
    return $value;
}

function mp_security_gateway_safe_code(mixed $value, bool $nullable = false): ?string
{
    if ($nullable && $value === null) return null;
    return is_string($value) && preg_match('/^[a-z0-9][a-z0-9_.-]{0,79}$/D', $value) === 1
        ? $value : null;
}

/** Closed-world object key validation; optional fields may be omitted but no extra field is ignored. */
function mp_security_gateway_keys_exact(array $value, array $required, array $optional = []): bool
{
    if (array_is_list($value)) return false;
    $keys = array_keys($value);
    foreach ($keys as $key) {
        if (!is_string($key)) return false;
    }
    $allowed = array_merge($required, $optional);
    return array_diff($required, $keys) === [] && array_diff($keys, $allowed) === [];
}

/** Refuse raw provider identifiers/payloads recursively before any normalized response is exposed. */
function mp_security_gateway_contains_forbidden_data(mixed $value): bool
{
    if (!is_array($value)) return false;
    foreach ($value as $key => $child) {
        $canonical = is_string($key)
            ? strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', str_replace('-', '_', $key)))
            : '';
        $compact = is_string($key) ? strtolower((string)preg_replace('/[^A-Za-z0-9]/', '', $key)) : '';
        if (is_string($key) && (preg_match('/^(?:external|raw)(?:_|$)/', $canonical) === 1
            || preg_match('/^provider_.*(?:_id|_key|_token|_payload|_response)$/', $canonical) === 1
            || preg_match('/(?:^|_)(?:credential|secret|token|api_key|license_key|password|authorization|cookie|private_key|access_key)(?:_|$)/', $canonical) === 1
            || preg_match('/(?:credential|secret|token|apikey|licensekey|password|authorization|cookie|privatekey|accesskey)/', $compact) === 1
            || in_array($canonical, [
                'task_id', 'sync_run_id', 'idempotency_key', 'mac', 'macs', 'mac_address',
                'mac_addresses', 'payload', 'response', 'headers', 'set_cookie',
            ], true))) {
            return true;
        }
        if (mp_security_gateway_contains_forbidden_data($child)) return true;
    }
    return false;
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_sync_health(mixed $raw): ?array
{
    if (!is_array($raw) || !mp_security_gateway_keys_exact($raw, [
            'scheduler_enabled', 'in_progress', 'consecutive_failures', 'stale_after_seconds',
        ], ['last_attempt_at', 'last_success_at', 'last_error_code', 'next_attempt_at'])
        || !is_bool($raw['scheduler_enabled'] ?? null)
        || !is_bool($raw['in_progress'] ?? null)) return null;

    $failures = mp_security_gateway_nonnegative_int($raw['consecutive_failures'] ?? null);
    $staleAfter = mp_security_gateway_nonnegative_int($raw['stale_after_seconds'] ?? null);
    if ($failures === null || $failures > 1000000 || $staleAfter === null
        || $staleAfter < 60 || $staleAfter > 31536000) return null;

    $timestamps = [];
    foreach (['last_attempt_at', 'last_success_at', 'next_attempt_at'] as $field) {
        $value = $raw[$field] ?? null;
        if ($value !== null && mp_security_gateway_timestamp($value, true) === null) return null;
        $timestamps[$field] = $value;
    }
    $lastError = $raw['last_error_code'] ?? null;
    if ($lastError !== null && mp_security_gateway_safe_code($lastError, true) === null) return null;

    return array_merge([
        'scheduler_enabled' => $raw['scheduler_enabled'],
        'in_progress' => $raw['in_progress'],
        'last_error_code' => $lastError,
        'consecutive_failures' => $failures,
        'stale_after_seconds' => $staleAfter,
    ], $timestamps);
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_license_evidence(mixed $raw): ?array
{
    if (!is_array($raw) || !mp_security_gateway_keys_exact($raw, [
            'state', 'edr_available', 'mdr_service_state', 'mdr_company_enrollment_state',
        ], ['used_slots', 'total_slots', 'observed_at'])
        || !in_array($raw['state'] ?? null, ['current', 'stale', 'unavailable', 'unknown'], true)
        || !in_array($raw['edr_available'] ?? null, ['yes', 'no', 'unknown'], true)
        || !in_array($raw['mdr_service_state'] ?? null, ['active', 'inactive', 'onboarding', 'switching', 'disabling', 'unknown'], true)
        || !in_array($raw['mdr_company_enrollment_state'] ?? null, ['active', 'inactive', 'enrolling', 'disabling', 'unknown'], true)) {
        return null;
    }
    $slots = [];
    foreach (['used_slots', 'total_slots'] as $field) {
        $value = array_key_exists($field, $raw) ? $raw[$field] : null;
        if ($value !== null && mp_security_gateway_nonnegative_int($value) === null) return null;
        $slots[$field] = $value;
    }
    if ($slots['used_slots'] !== null && $slots['total_slots'] !== null
        && $slots['used_slots'] > $slots['total_slots']) return null;
    $observedAt = $raw['observed_at'] ?? null;
    if ($observedAt !== null && mp_security_gateway_timestamp($observedAt, true) === null) return null;
    // Current or stale evidence is an observation, not a default. Without its observation time the
    // portal cannot judge freshness and must not present it as provider evidence.
    if (in_array($raw['state'], ['current', 'stale'], true) && $observedAt === null) return null;
    return [
        'state' => $raw['state'],
        'edr_available' => $raw['edr_available'],
        'mdr_service_state' => $raw['mdr_service_state'],
        'mdr_company_enrollment_state' => $raw['mdr_company_enrollment_state'],
        'used_slots' => $slots['used_slots'],
        'total_slots' => $slots['total_slots'],
        'observed_at' => $observedAt,
    ];
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_summary(array $raw, string $tenant): ?array
{
    if (!mp_security_gateway_keys_exact($raw, [
            'tenant_id', 'provider', 'configured', 'enabled', 'endpoint_status', 'incident_status',
            'usage_status', 'endpoint_count', 'agent_current_count', 'attention_count', 'stale_count',
            'active_incident_count', 'secure_plan_usage', 'usage_by_product',
            'minimum_endpoint_commitment', 'usage_month', 'sync_health', 'license_evidence',
        ], ['last_sync_at', 'last_source_mode'])
        || mp_security_gateway_contains_forbidden_data($raw)
        || ($raw['tenant_id'] ?? null) !== $tenant || ($raw['provider'] ?? null) !== 'bitdefender'
        || !is_bool($raw['configured'] ?? null) || !is_bool($raw['enabled'] ?? null)) {
        return null;
    }
    $endpointStatus = mp_security_gateway_component($raw['endpoint_status'] ?? null);
    $incidentStatus = mp_security_gateway_component($raw['incident_status'] ?? null);
    $usageStatus = mp_security_gateway_component($raw['usage_status'] ?? null);
    $syncHealth = mp_security_gateway_normalize_sync_health($raw['sync_health'] ?? null);
    $licenseEvidence = mp_security_gateway_normalize_license_evidence($raw['license_evidence'] ?? null);
    if ($endpointStatus === null || $incidentStatus === null || $usageStatus === null
        || $syncHealth === null || $licenseEvidence === null) return null;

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
        'sync_health' => $syncHealth,
        'license_evidence' => $licenseEvidence,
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
function mp_security_gateway_normalize_endpoint(array $raw, string $tenant, bool $detail = false): ?array
{
    $required = [
        'tenant_id', 'provider', 'endpoint_ref', 'milepost_linked', 'name', 'machine_type',
        'protection_state', 'product_outdated', 'observed_at',
    ];
    $optional = ['milepost_agent_id', 'fqdn', 'operating_system', 'last_seen_at'];
    if ($detail) {
        $required = array_merge($required, [
            'detail_state', 'online_state', 'policy', 'security_agent', 'modules', 'license_state', 'malware',
        ]);
        $optional[] = 'detail_reason';
    }
    if (!mp_security_gateway_keys_exact($raw, $required, $optional)
        || mp_security_gateway_contains_forbidden_data($raw)
        || ($raw['tenant_id'] ?? null) !== $tenant || ($raw['provider'] ?? null) !== 'bitdefender') return null;
    $endpointRef = $raw['endpoint_ref'] ?? null;
    $name = mp_security_gateway_safe_text($raw['name'] ?? null, 255, false);
    if (!mp_security_gateway_reference_valid($endpointRef, 'endpoint') || $name === null) return null;

    $fqdnRaw = $raw['fqdn'] ?? null;
    $osRaw = $raw['operating_system'] ?? null;
    $fqdn = $fqdnRaw === null ? '' : mp_security_gateway_safe_text($fqdnRaw, 255);
    $os = $osRaw === null ? '' : mp_security_gateway_safe_text($osRaw, 255);
    if ($fqdn === null || $os === null) return null;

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
    $linked = $raw['milepost_linked'] ?? null;
    if (!is_bool($linked) || ($agentId !== null && (!is_int($agentId) || $agentId <= 0))
        || ($linked && $agentId === null) || (!$linked && $agentId !== null)) return null;

    // Only gateway-minted opaque references cross the presentation boundary. Raw provider IDs are rejected.
    return [
        'endpoint_ref' => $endpointRef,
        'milepost_agent_id' => $agentId,
        'milepost_linked' => $linked,
        'name' => $name,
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
    if (!mp_security_gateway_keys_exact($raw, ['items', 'count', 'limit'])
        || mp_security_gateway_contains_forbidden_data($raw)) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $items = $raw['items'] ?? null;
    $count = $raw['count'] ?? null;
    $limit = $raw['limit'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) > MP_SECURITY_GATEWAY_MAX_ENDPOINTS
        || !is_int($count) || $count !== count($items)
        || !is_int($limit) || $limit !== MP_SECURITY_GATEWAY_MAX_ENDPOINTS) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $normalized = [];
    $endpointRefs = [];
    foreach ($items as $item) {
        if (!is_array($item) || array_is_list($item)) return ['ok' => false, 'error' => 'invalid_response'];
        $endpointRef = $item['endpoint_ref'] ?? null;
        if (!is_string($endpointRef) || isset($endpointRefs[$endpointRef])) {
            return ['ok' => false, 'error' => 'invalid_response'];
        }
        $endpointRefs[$endpointRef] = true;
        $endpoint = mp_security_gateway_normalize_endpoint($item, $tenant);
        if ($endpoint === null) return ['ok' => false, 'error' => 'invalid_response'];
        $normalized[] = $endpoint;
    }
    return ['ok' => true, 'data' => $normalized];
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_action(array $raw, string $tenant, ?string $endpointRef = null): ?array
{
    if (!mp_security_gateway_keys_exact($raw, [
            'tenant_id', 'provider', 'action_ref', 'endpoint_ref', 'action', 'state', 'actor',
            'correlation_id', 'requested_at', 'updated_at', 'provider_receipt',
        ], ['completed_at', 'error_code'])
        || mp_security_gateway_contains_forbidden_data($raw)) return null;
    $actionRef = $raw['action_ref'] ?? null;
    $actualEndpoint = $raw['endpoint_ref'] ?? null;
    $actor = $raw['actor'] ?? null;
    $receipt = $raw['provider_receipt'] ?? null;
    if (($raw['tenant_id'] ?? null) !== $tenant || ($raw['provider'] ?? null) !== 'bitdefender'
        || !mp_security_gateway_reference_valid($actionRef, 'action')
        || !mp_security_gateway_reference_valid($actualEndpoint, 'endpoint')
        || ($endpointRef !== null && !hash_equals($endpointRef, $actualEndpoint))
        || ($raw['action'] ?? null) !== 'quick_scan'
        || !in_array($raw['state'] ?? null, ['requested', 'running', 'succeeded', 'failed', 'unknown'], true)
        || !is_array($actor) || !mp_security_gateway_keys_exact($actor, ['type', 'id', 'role'])
        || ($actor['type'] ?? null) !== 'milepost_user'
        || !is_string($actor['id'] ?? null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,79}$/D', $actor['id']) !== 1
        || !in_array($actor['role'] ?? null, ['admin', 'tech'], true)
        || !is_array($receipt) || !mp_security_gateway_keys_exact($receipt, ['accepted'])
        || !is_bool($receipt['accepted'] ?? null)) {
        return null;
    }
    $correlation = $raw['correlation_id'] ?? null;
    if (!is_string($correlation) || strlen($correlation) < 8 || strlen($correlation) > 80
        || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $correlation) !== 1) return null;
    $requestedAt = mp_security_gateway_timestamp($raw['requested_at'] ?? null);
    $updatedAt = mp_security_gateway_timestamp($raw['updated_at'] ?? null);
    if ($requestedAt === null || $updatedAt === null) return null;
    $completedAt = $raw['completed_at'] ?? null;
    if ($completedAt !== null && mp_security_gateway_timestamp($completedAt, true) === null) return null;
    $errorCode = $raw['error_code'] ?? null;
    if ($errorCode !== null && mp_security_gateway_safe_code($errorCode, true) === null) return null;

    $requestedEpoch = strtotime($requestedAt);
    $updatedEpoch = strtotime($updatedAt);
    $completedEpoch = $completedAt === null ? null : strtotime($completedAt);
    $state = $raw['state'];
    $accepted = $receipt['accepted'];
    if ($requestedEpoch === false || $updatedEpoch === false || $updatedEpoch < $requestedEpoch
        || ($completedEpoch !== null && ($completedEpoch === false || $completedEpoch < $requestedEpoch || $completedEpoch < $updatedEpoch))
        || (in_array($state, ['succeeded', 'failed', 'unknown'], true) && $completedAt === null)
        || (in_array($state, ['requested', 'running'], true) && $completedAt !== null)
        || ($state === 'requested' && ($accepted || $errorCode !== null))
        || ($state === 'running' && (!$accepted || $errorCode !== null))
        || ($state === 'succeeded' && (!$accepted || $errorCode !== null))
        || (in_array($state, ['failed', 'unknown'], true) && $errorCode === null)) return null;

    return [
        'action_ref' => $actionRef,
        'endpoint_ref' => $actualEndpoint,
        'action' => 'quick_scan',
        'state' => $state,
        'actor' => ['type' => 'milepost_user', 'id' => $actor['id'], 'role' => $actor['role']],
        'correlation_id' => $correlation,
        'requested_at' => $requestedAt,
        'updated_at' => $updatedAt,
        'completed_at' => $completedAt,
        'error_code' => $errorCode,
        'provider_receipt' => ['accepted' => $accepted],
    ];
}

/** @return list<array<string,mixed>>|null */
function mp_security_gateway_normalize_actions(mixed $items, string $tenant, ?string $endpointRef = null): ?array
{
    if (!is_array($items) || !array_is_list($items) || count($items) > MP_SECURITY_GATEWAY_MAX_ACTIONS) return null;
    $normalized = [];
    $seen = [];
    foreach ($items as $item) {
        if (!is_array($item) || array_is_list($item)) return null;
        $action = mp_security_gateway_normalize_action($item, $tenant, $endpointRef);
        if ($action === null || isset($seen[$action['action_ref']])) return null;
        $seen[$action['action_ref']] = true;
        $normalized[] = $action;
    }
    return $normalized;
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_endpoint_detail(array $raw, string $tenant, string $expectedRef): ?array
{
    // The reader-scoped envelope is exact; action history cannot hitchhike on endpoint detail.
    if (array_is_list($raw) || array_diff(array_keys($raw), ['endpoint']) !== []
        || array_diff(['endpoint'], array_keys($raw)) !== []) return null;
    $item = $raw['endpoint'] ?? null;
    if (!is_array($item) || array_is_list($item)) return null;
    $endpoint = mp_security_gateway_normalize_endpoint($item, $tenant, true);
    if ($endpoint === null || !hash_equals($expectedRef, $endpoint['endpoint_ref'])) return null;

    $detailState = $item['detail_state'] ?? null;
    $detailReason = $item['detail_reason'] ?? null;
    $online = $item['online_state'] ?? null;
    $policy = $item['policy'] ?? null;
    $agent = $item['security_agent'] ?? null;
    $modules = $item['modules'] ?? null;
    $license = $item['license_state'] ?? null;
    $malware = $item['malware'] ?? null;
    if (!in_array($detailState, ['complete', 'unavailable', 'stale'], true)
        || !in_array($online, ['online', 'offline', 'unknown'], true)
        || ($detailReason !== null && mp_security_gateway_safe_code($detailReason, true) === null)
        || !is_array($policy) || !mp_security_gateway_keys_exact($policy, ['state'], ['name'])
        || !in_array($policy['state'] ?? null, ['applied', 'not_applied', 'unknown'], true)
        || !is_array($agent) || !mp_security_gateway_keys_exact(
            $agent, ['signatures_outdated'], ['product_version', 'engine_version', 'last_update_at']
        )
        || !in_array($agent['signatures_outdated'] ?? null, ['yes', 'no', 'unknown'], true)
        || !is_array($modules) || array_is_list($modules)
        || !in_array($license, ['pending_authentication', 'active', 'expired', 'none_or_not_applicable', 'unknown'], true)
        || !is_array($malware) || !mp_security_gateway_keys_exact($malware, ['detected_last_24h', 'infected'])
        || !in_array($malware['detected_last_24h'] ?? null, ['yes', 'no', 'unknown'], true)
        || !in_array($malware['infected'] ?? null, ['yes', 'no', 'unknown'], true)) return null;

    $policyName = $policy['name'] ?? null;
    if ($policyName !== null && mp_security_gateway_safe_text($policyName, 255, false) === null) return null;
    $agentValues = [];
    foreach (['product_version', 'engine_version'] as $field) {
        $value = $agent[$field] ?? null;
        if ($value !== null && mp_security_gateway_safe_text($value, 96, false) === null) return null;
        $agentValues[$field] = $value;
    }
    $lastUpdate = $agent['last_update_at'] ?? null;
    if ($lastUpdate !== null && mp_security_gateway_timestamp($lastUpdate, true) === null) return null;

    $moduleNames = [
        'antimalware', 'advanced_threat_control', 'advanced_anti_exploit', 'network_attack_defense',
        'firewall', 'content_control', 'device_control', 'edr_sensor',
    ];
    if (array_diff(array_keys($modules), $moduleNames) !== [] || array_diff($moduleNames, array_keys($modules)) !== []) return null;
    $normalizedModules = [];
    foreach ($moduleNames as $name) {
        if (!in_array($modules[$name], ['enabled', 'disabled', 'unknown'], true)) return null;
        $normalizedModules[$name] = $modules[$name];
    }
    return array_merge($endpoint, [
        'detail_state' => $detailState,
        'detail_reason' => $detailReason,
        'online_state' => $online,
        'policy' => ['name' => $policyName, 'state' => $policy['state']],
        'security_agent' => [
            'product_version' => $agentValues['product_version'],
            'engine_version' => $agentValues['engine_version'],
            'last_update_at' => $lastUpdate,
            'signatures_outdated' => $agent['signatures_outdated'],
        ],
        'modules' => $normalizedModules,
        'license_state' => $license,
        'malware' => [
            'detected_last_24h' => $malware['detected_last_24h'],
            'infected' => $malware['infected'],
        ],
    ]);
}

/** @return array<string,mixed>|null */
function mp_security_gateway_normalize_sync_run(array $raw): ?array
{
    if (!mp_security_gateway_keys_exact($raw, [
            'sync_run_ref', 'kind', 'status', 'source_mode', 'started_at',
        ], ['completed_at', 'error_code'])
        || mp_security_gateway_contains_forbidden_data($raw)) return null;
    $ref = $raw['sync_run_ref'] ?? null;
    $kind = $raw['kind'] ?? null;
    $status = $raw['status'] ?? null;
    $source = $raw['source_mode'] ?? null;
    if (!mp_security_gateway_reference_valid($ref, 'sync_run')
        || !in_array($kind, ['full', 'scheduled'], true)
        || !in_array($status, ['running', 'succeeded', 'failed', 'discarded'], true)
        || !in_array($source, ['mock', 'live', 'unknown'], true)) return null;
    $startedAt = mp_security_gateway_timestamp($raw['started_at'] ?? null);
    if ($startedAt === null) return null;
    $completedAt = $raw['completed_at'] ?? null;
    if ($completedAt !== null && mp_security_gateway_timestamp($completedAt, true) === null) return null;
    $errorCode = $raw['error_code'] ?? null;
    if ($errorCode !== null && mp_security_gateway_safe_code($errorCode, true) === null) return null;
    return [
        'sync_run_ref' => $ref, 'kind' => $kind, 'status' => $status, 'source_mode' => $source,
        'started_at' => $startedAt, 'completed_at' => $completedAt, 'error_code' => $errorCode,
    ];
}

/** @return array{ok:bool,data?:list<array<string,mixed>>,error?:string} */
function mp_security_gateway_read_sync_runs(
    string $tenant, ?array $rawConfig = null, ?callable $transport = null,
    ?int $now = null, ?string $nonce = null
): array {
    $config = mp_security_gateway_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'integration_unavailable'];
    $response = mp_security_gateway_request($tenant, 'sync_runs', $config, $transport, $now, $nonce);
    if (!$response['ok']) return $response;
    $raw = $response['data'];
    if (!mp_security_gateway_keys_exact($raw, ['items', 'count', 'limit'])
        || mp_security_gateway_contains_forbidden_data($raw)) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $items = $raw['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) > MP_SECURITY_GATEWAY_MAX_SYNC_RUNS
        || ($raw['count'] ?? null) !== count($items) || ($raw['limit'] ?? null) !== MP_SECURITY_GATEWAY_MAX_SYNC_RUNS) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $normalized = [];
    $seen = [];
    foreach ($items as $item) {
        if (!is_array($item) || array_is_list($item)) return ['ok' => false, 'error' => 'invalid_response'];
        $run = mp_security_gateway_normalize_sync_run($item);
        if ($run === null || isset($seen[$run['sync_run_ref']])) return ['ok' => false, 'error' => 'invalid_response'];
        $seen[$run['sync_run_ref']] = true;
        $normalized[] = $run;
    }
    return ['ok' => true, 'data' => $normalized];
}

/** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
function mp_security_gateway_read_endpoint(
    string $tenant, string $endpointRef, ?array $rawConfig = null, ?callable $transport = null,
    ?int $now = null, ?string $nonce = null
): array {
    if (!mp_security_gateway_reference_valid($endpointRef, 'endpoint')) return ['ok' => false, 'error' => 'invalid_reference'];
    $config = mp_security_gateway_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'integration_unavailable'];
    $response = mp_security_gateway_request($tenant, 'endpoint_detail', $config, $transport, $now, $nonce, $endpointRef);
    if (!$response['ok']) return $response;
    if (mp_security_gateway_contains_forbidden_data($response['data'])) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $endpoint = mp_security_gateway_normalize_endpoint_detail($response['data'], $tenant, $endpointRef);
    return $endpoint === null ? ['ok' => false, 'error' => 'invalid_response'] : ['ok' => true, 'data' => $endpoint];
}

/** @return array{ok:bool,data?:list<array<string,mixed>>,error?:string} */
function mp_security_gateway_read_actions(
    string $tenant, ?array $rawConfig = null, ?callable $transport = null,
    ?int $now = null, ?string $nonce = null
): array {
    $config = mp_security_gateway_action_reader_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'action_unavailable'];
    $response = mp_security_gateway_request($tenant, 'actions', $config, $transport, $now, $nonce);
    if (!$response['ok']) return $response;
    $raw = $response['data'];
    if (!mp_security_gateway_keys_exact($raw, ['items', 'count', 'limit'])
        || mp_security_gateway_contains_forbidden_data($raw)) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $items = $raw['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) > MP_SECURITY_GATEWAY_MAX_ACTIONS
        || ($raw['count'] ?? null) !== count($items) || ($raw['limit'] ?? null) !== MP_SECURITY_GATEWAY_MAX_ACTIONS) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $actions = mp_security_gateway_normalize_actions($items, $tenant);
    return $actions === null ? ['ok' => false, 'error' => 'invalid_response'] : ['ok' => true, 'data' => $actions];
}

/** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
function mp_security_gateway_read_action(
    string $tenant, string $actionRef, ?array $rawConfig = null, ?callable $transport = null,
    ?int $now = null, ?string $nonce = null
): array {
    if (!mp_security_gateway_reference_valid($actionRef, 'action')) return ['ok' => false, 'error' => 'invalid_reference'];
    $config = mp_security_gateway_action_reader_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'action_unavailable'];
    $response = mp_security_gateway_request($tenant, 'action_detail', $config, $transport, $now, $nonce, $actionRef);
    if (!$response['ok']) return $response;
    if (!mp_security_gateway_keys_exact($response['data'], ['action'])
        || mp_security_gateway_contains_forbidden_data($response['data'])) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $rawAction = $response['data']['action'] ?? null;
    if (!is_array($rawAction) || array_is_list($rawAction)) return ['ok' => false, 'error' => 'invalid_response'];
    $action = mp_security_gateway_normalize_action($rawAction, $tenant);
    return $action === null || !hash_equals($actionRef, (string)$action['action_ref'])
        ? ['ok' => false, 'error' => 'invalid_response']
        : ['ok' => true, 'data' => $action];
}

function mp_security_gateway_intent_id(string $prefix): string
{
    if (!in_array($prefix, ['idem', 'corr'], true)) throw new InvalidArgumentException('invalid intent prefix');
    return $prefix . '-' . bin2hex(random_bytes(16));
}

function mp_security_gateway_intent_id_valid(mixed $value, int $minimum): bool
{
    return is_string($value) && strlen($value) >= $minimum && strlen($value) <= 80
        && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $value) === 1;
}

/**
 * Return the one stable browser intent for tenant + endpoint + quick_scan. Ambiguous transport
 * results keep this identity, so a retry cannot silently create a second provider scan.
 *
 * @return array{idempotency_key:string,correlation_id:string,created_at:int,expires_at:int,submitted_at:?int,action_ref:?string}
 */
function mp_security_gateway_pending_intent(array &$session, string $tenant, string $endpointRef, int $now): array
{
    if ($now <= 0 || !mp_security_gateway_tenant_valid($tenant)
        || !mp_security_gateway_reference_valid($endpointRef, 'endpoint')) {
        throw new InvalidArgumentException('invalid action intent scope');
    }
    $bucket = $session['mp_security_gateway_intents'] ?? [];
    if (!is_array($bucket)) $bucket = [];
    foreach ($bucket as $key => $item) {
        $submitted = is_array($item) ? ($item['submitted_at'] ?? null) : null;
        $attached = is_array($item) ? ($item['action_ref'] ?? null) : null;
        if (!is_string($key) || !is_array($item) || !is_int($item['expires_at'] ?? null)
            || ($item['expires_at'] < $now && $submitted === null && $attached === null)) unset($bucket[$key]);
    }
    if (count($bucket) > 8) {
        uasort($bucket, static fn (mixed $a, mixed $b): int => (int)($a['created_at'] ?? 0) <=> (int)($b['created_at'] ?? 0));
        foreach (array_keys($bucket) as $key) {
            if (count($bucket) <= 8) break;
            $item = $bucket[$key];
            if (($item['submitted_at'] ?? null) === null && ($item['action_ref'] ?? null) === null) unset($bucket[$key]);
        }
    }
    $scope = hash('sha256', $tenant . "\0" . $endpointRef . "\0quick_scan");
    $intent = $bucket[$scope] ?? null;
    $valid = is_array($intent)
        && mp_security_gateway_intent_id_valid($intent['idempotency_key'] ?? null, 16)
        && mp_security_gateway_intent_id_valid($intent['correlation_id'] ?? null, 8)
        && is_int($intent['created_at'] ?? null) && $intent['created_at'] > 0 && $intent['created_at'] <= $now
        && is_int($intent['expires_at'] ?? null) && $intent['expires_at'] >= $intent['created_at']
        && (($intent['expires_at'] >= $now) || ($intent['submitted_at'] ?? null) !== null
            || ($intent['action_ref'] ?? null) !== null)
        && (($intent['submitted_at'] ?? null) === null
            || (is_int($intent['submitted_at']) && $intent['submitted_at'] >= $intent['created_at']))
        && (($intent['action_ref'] ?? null) === null
            || mp_security_gateway_reference_valid($intent['action_ref'], 'action'));
    if (!$valid) {
        $intent = [
            'idempotency_key' => mp_security_gateway_intent_id('idem'),
            'correlation_id' => mp_security_gateway_intent_id('corr'),
            'created_at' => $now,
            'expires_at' => $now + 86400,
            'submitted_at' => null,
            'action_ref' => null,
        ];
        $bucket[$scope] = $intent;
    }
    $session['mp_security_gateway_intents'] = $bucket;
    return $intent;
}

function mp_security_gateway_pending_intent_mark_submitted(
    array &$session, string $tenant, string $endpointRef, int $now
): void {
    $intent = mp_security_gateway_pending_intent($session, $tenant, $endpointRef, $now);
    $scope = hash('sha256', $tenant . "\0" . $endpointRef . "\0quick_scan");
    $intent['submitted_at'] = $intent['submitted_at'] ?? $now;
    $session['mp_security_gateway_intents'][$scope] = $intent;
}

function mp_security_gateway_pending_intent_matches(
    array $intent, string $idempotencyKey, string $correlationId
): bool {
    return is_string($intent['idempotency_key'] ?? null)
        && is_string($intent['correlation_id'] ?? null)
        && hash_equals($intent['idempotency_key'], $idempotencyKey)
        && hash_equals($intent['correlation_id'], $correlationId);
}

function mp_security_gateway_pending_intent_attach(
    array &$session, string $tenant, string $endpointRef, string $actionRef, int $now
): void {
    $intent = mp_security_gateway_pending_intent($session, $tenant, $endpointRef, $now);
    if (!mp_security_gateway_reference_valid($actionRef, 'action')) {
        throw new InvalidArgumentException('invalid action reference');
    }
    $scope = hash('sha256', $tenant . "\0" . $endpointRef . "\0quick_scan");
    $intent['submitted_at'] = $intent['submitted_at'] ?? $now;
    $intent['action_ref'] = $actionRef;
    $session['mp_security_gateway_intents'][$scope] = $intent;
}

/** Return the newest unresolved action for an endpoint, independent of browser session state. */
function mp_security_gateway_unresolved_action(array $actions, string $endpointRef): ?array
{
    if (!mp_security_gateway_reference_valid($endpointRef, 'endpoint')) return null;
    $found = null;
    foreach ($actions as $action) {
        if (!is_array($action) || ($action['endpoint_ref'] ?? null) !== $endpointRef
            || !in_array($action['state'] ?? null, ['requested', 'running', 'unknown'], true)) continue;
        if ($found === null || strcmp((string)$action['requested_at'], (string)$found['requested_at']) > 0) {
            $found = $action;
        }
    }
    return $found;
}

function mp_security_gateway_pending_intent_clear(array &$session, string $tenant, string $endpointRef): void
{
    if (!mp_security_gateway_tenant_valid($tenant)
        || !mp_security_gateway_reference_valid($endpointRef, 'endpoint')) return;
    $scope = hash('sha256', $tenant . "\0" . $endpointRef . "\0quick_scan");
    if (isset($session['mp_security_gateway_intents']) && is_array($session['mp_security_gateway_intents'])) {
        unset($session['mp_security_gateway_intents'][$scope]);
    }
}

/** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
function mp_security_gateway_quick_scan(
    string $tenant,
    string $endpointRef,
    array $user,
    string $idempotencyKey,
    string $correlationId,
    string $confirmation,
    ?array $rawConfig = null,
    ?callable $transport = null,
    ?int $now = null,
    ?string $nonce = null
): array {
    if (!mp_security_gateway_reference_valid($endpointRef, 'endpoint')
        || !mp_security_gateway_intent_id_valid($idempotencyKey, 16)
        || !mp_security_gateway_intent_id_valid($correlationId, 8)
        || !hash_equals('QUICK SCAN', $confirmation)) {
        return ['ok' => false, 'error' => 'invalid_request'];
    }
    $uid = (int)($user['id'] ?? 0);
    $role = (string)($user['role'] ?? '');
    if ($uid <= 0 || !mp_security_gateway_action_allowed($user, 'quick_scan', $rawConfig)) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    $config = mp_security_gateway_action_config($rawConfig);
    if ($config === null) return ['ok' => false, 'error' => 'action_unavailable'];
    $payload = [
        'action' => 'quick_scan',
        'idempotency_key' => $idempotencyKey,
        'correlation_id' => $correlationId,
        'actor' => ['type' => 'milepost_user', 'id' => (string)$uid, 'role' => $role],
        'confirmation' => 'QUICK SCAN',
    ];
    $response = mp_security_gateway_request(
        $tenant, 'endpoint_action', $config, $transport, $now, $nonce, $endpointRef, $payload
    );
    if (!$response['ok']) return $response;
    if (!mp_security_gateway_keys_exact($response['data'], ['action', 'duplicate'])
        || mp_security_gateway_contains_forbidden_data($response['data'])) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $rawAction = $response['data']['action'] ?? null;
    $duplicate = $response['data']['duplicate'] ?? null;
    $status = $response['status'] ?? null;
    $statusMatchesReceipt = ($status === 202 && $duplicate === false)
        || ($status === 200 && $duplicate === true);
    if (!is_array($rawAction) || array_is_list($rawAction) || !is_bool($duplicate)
        || !$statusMatchesReceipt) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $action = mp_security_gateway_normalize_action($rawAction, $tenant, $endpointRef);
    if ($action === null || !hash_equals($correlationId, $action['correlation_id'])
        || $action['actor']['id'] !== (string)$uid || $action['actor']['role'] !== $role) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    return ['ok' => true, 'data' => ['action' => $action, 'duplicate' => $duplicate]];
}

/** @return list<array<string,mixed>> */
function mp_security_gateway_filter_endpoints(array $endpoints, string $query, string $filter): array
{
    $query = mb_strtolower(mb_substr(trim($query), 0, 100));
    $filters = ['all', 'current', 'attention', 'not_enrolled', 'stale', 'unknown', 'linked', 'unlinked', 'outdated'];
    if (!in_array($filter, $filters, true)) $filter = 'all';
    $result = array_values(array_filter($endpoints, static function (array $endpoint) use ($query, $filter): bool {
        if ($query !== '') {
            $haystack = mb_strtolower(implode(' ', [
                (string)($endpoint['name'] ?? ''), (string)($endpoint['fqdn'] ?? ''),
                (string)($endpoint['operating_system'] ?? ''),
            ]));
            if (!str_contains($haystack, $query)) return false;
        }
        return match ($filter) {
            'current' => ($endpoint['protection_state'] ?? '') === 'agent_current',
            'attention' => ($endpoint['protection_state'] ?? '') === 'attention_required',
            'not_enrolled' => ($endpoint['protection_state'] ?? '') === 'not_enrolled',
            'stale' => ($endpoint['protection_state'] ?? '') === 'stale',
            'unknown' => ($endpoint['protection_state'] ?? '') === 'unknown',
            'linked' => ($endpoint['milepost_linked'] ?? false) === true,
            'unlinked' => ($endpoint['milepost_linked'] ?? true) === false,
            'outdated' => ($endpoint['product_outdated'] ?? false) === true,
            default => true,
        };
    }));
    usort($result, static fn (array $a, array $b): int => strnatcasecmp((string)$a['name'], (string)$b['name']));
    return $result;
}

/** Provider actions require fresh complete evidence; missing or future-skewed timestamps fail closed. */
function mp_security_gateway_endpoint_actionable(array $summary, array $endpoint, int $now): bool
{
    if ($now <= 0 || ($summary['configured'] ?? null) !== true || ($summary['enabled'] ?? null) !== true
        || ($summary['endpoint_status']['state'] ?? null) !== 'complete'
        || ($endpoint['detail_state'] ?? null) !== 'complete'
        || ($endpoint['online_state'] ?? null) !== 'online'
        || !in_array($endpoint['license_state'] ?? null, ['active', 'pending_authentication'], true)) return false;
    $staleAfter = $summary['sync_health']['stale_after_seconds'] ?? null;
    $lastSuccess = $summary['sync_health']['last_success_at'] ?? null;
    $observedAt = $endpoint['observed_at'] ?? null;
    if (!is_int($staleAfter) || $staleAfter < 60 || !is_string($lastSuccess) || !is_string($observedAt)) return false;
    $successEpoch = strtotime($lastSuccess);
    $observedEpoch = strtotime($observedAt);
    if ($successEpoch === false || $observedEpoch === false
        || $successEpoch > $now + 300 || $observedEpoch > $now + 300) return false;
    return $now - $successEpoch <= $staleAfter && $now - $observedEpoch <= $staleAfter;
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
        'agent_current' => 'Security software current',
        'attention_required' => 'Needs review',
        'not_enrolled' => 'Not enrolled',
        'stale' => 'Report is out of date',
        default => 'Status unknown',
    };
}

function mp_security_gateway_fact_label(string $state): string
{
    return match ($state) {
        'yes' => 'Yes', 'no' => 'No',
        'enabled' => 'Enabled', 'disabled' => 'Disabled',
        'online' => 'Online', 'offline' => 'Offline',
        'active' => 'Active', 'inactive' => 'Inactive',
        'pending_authentication' => 'Pending authentication', 'expired' => 'Expired — needs review',
        'none_or_not_applicable' => 'None or not applicable',
        'onboarding' => 'Onboarding', 'switching' => 'Switching',
        'enrolling' => 'Enrolling', 'disabling' => 'Disabling',
        'applied' => 'Applied', 'not_applied' => 'Not applied',
        'unavailable' => 'Unavailable',
        default => 'Not reported',
    };
}

function mp_security_gateway_action_label(string $state): string
{
    return match ($state) {
        'requested' => 'Requested', 'running' => 'Running', 'succeeded' => 'Succeeded',
        'failed' => 'Failed', default => 'Outcome unknown',
    };
}
