<?php
declare(strict_types=1);
/**
 * Milepost — SBE employee attribution (joint v2 SBE contract, component 2/3). Default off.
 *
 * Three closed Safeharbor customer-channel actions, dispatched by public/api/svc/customer_portal.php
 * after its signed envelope, current identity and binding checks:
 *  - employee_protection_choices: one page of the customer's current members from ID's private
 *    member-selection service, relayed as exactly employees/next_cursor/issued_at/expires_at;
 *  - employee_protection_request: the Family protection_request's four facts plus one opaque ID
 *    employee reference. A fresh authenticated ID resolve, then, under the existing tenant/computer/
 *    request locks and a fresh clock, ONE owner request and ONE immutable attribution that keeps the
 *    requesting owner or administrator (actor) and the selected employee (beneficiary) apart;
 *  - employee_protection_status: the same five facts read back under the same lock order.
 *
 * ID's references and cursors are signed, not encrypted. Milepost relays and hashes them and never
 * decodes one. Network-capable ID calls happen before any lock. A selection grants no role, login,
 * device, install or Milepost access: the staff INSTALL seam stays the only way to an intent, and it
 * rechecks the beneficiary there (mp_cbp_context). The Family protection_request keeps its wire, hash and
 * replay; its only addition is that a same-computer statement cannot move an attributed employee's unit to
 * another person (mp_cbp_record_owner_request, beneficiary_changed).
 */
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/customer_benefit_protection.php';

// ID b8f54869 app/lib/customer_member_selection_v1.php:15-29.
const MP_CBEA_ID_PATH = '/api/svc/customer-member-selection-v1.php';
const MP_CBEA_ID_SERVICE = 'milepost-customer-member-selection-v1';
const MP_CBEA_ID_AUD = 'milepost-employee-selection';
const MP_CBEA_ID_PURPOSE = 'customer-employee-selection';
const MP_CBEA_ID_REQUEST_CONTEXT = '8west-id-customer-member-selection-v1';
const MP_CBEA_ID_RESPONSE_CONTEXT = '8west-id-customer-member-selection-v1-response';
const MP_CBEA_ID_MAX_REQUEST = 8192;      // ID's dedicated request bound
const MP_CBEA_ID_MAX_RESPONSE = 131072;   // the existing SH/MP response limit; never widened
const MP_CBEA_TOKEN_MAX = 3072;
const MP_CBEA_PAGE = 20;
const MP_CBEA_DISPLAY_MAX = 190;
const MP_CBEA_LIST_TTL = 300;
const MP_CBEA_RESOLVE_TTL = 30;
const MP_CBEA_SKEW = 30;
const MP_CBEA_IAT_TOLERANCE = 5;
// The employee request-key namespace: a Family protection_request key never replays an employee request, or back.
const MP_CBEA_REQUEST_NAMESPACE = 'milepost-employee-protection-request-v1';
const MP_CBEA_LIST_KEYS = ['schema_version', 'aud', 'purpose', 'operation', 'request_nonce', 'issued_at', 'expires_at',
    'employees', 'next_cursor'];
const MP_CBEA_RESOLVE_KEYS = ['schema_version', 'aud', 'purpose', 'operation', 'request_nonce', 'provider', 'customer_id',
    'identity_tenant', 'actor_subject', 'actor_member_version', 'member_subject', 'member_version', 'tenant_version', 'device_digest',
    'employee_reference_sha256', 'reference_expires_at', 'issued_at', 'expires_at'];

/** Absence keeps every existing path unchanged: no employee request can exist without the table. */
function mp_cbea_storage_ready(PDO $pdo): bool
{
    // Static metadata reads, inline so the tenancy guards can see them; no tenant data is touched.
    $found = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='customer_benefit_employee_attributions'")
        : $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='customer_benefit_employee_attributions'");
    return (bool)$found->fetchColumn();
}

/** The verified beneficiary of one owner request, or null for a Family/self request (and without the table). */
function mp_cbea_beneficiary(PDO $pdo, int $tenantId, int $ownerRequestId, bool $lock = false): ?array
{
    if (!mp_cbea_storage_ready($pdo)) return null;
    $row = tenant_query($pdo, 'SELECT a.attribution_id, a.beneficiary_subject, a.beneficiary_member_version, a.tenant_version
        FROM customer_benefit_employee_attributions a WHERE a.tenant_id = ? AND a.owner_request_id = ?' . ($lock ? ' FOR SHARE' : ''),
        [$tenantId, $ownerRequestId], $tenantId)->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * The dedicated private ID reader: default off, its own HTTPS origin and decoded 32-byte key, never a
 * reuse of another channel's material, compared as literals and as actual key bytes. Safeharbor never
 * holds this key.
 *
 * @return array{origin:string,key:string}
 */
function mp_cbea_config(?array $raw = null): array
{
    $raw ??= (array)cfg('customer_member_selection', []);
    $unavailable = static fn(): CustomerPortalRefused => new CustomerPortalRefused('employee_selection_unavailable', 503);
    if (($raw['enabled'] ?? false) !== true) throw $unavailable();
    $origin = $raw['origin'] ?? null;
    $secret = $raw['hmac_secret'] ?? null;
    $parts = is_string($origin) ? parse_url($origin) : false;
    if (!is_array($parts) || preg_match('/[\x00-\x20\x7f]/', (string)$origin) === 1 || ($parts['scheme'] ?? '') !== 'https'
        || empty($parts['host']) || !filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || array_diff(array_keys($parts), ['scheme', 'host']) !== []
        || !is_string($secret) || preg_match('/^[a-f0-9]{64}$/D', $secret) !== 1 || $secret === str_repeat('0', 64)) {
        throw $unavailable();
    }
    $protection = (array)cfg('customer_protection', []);
    $prior = [MP_CBP_FIXTURE_KEY, (string)(((array)cfg('customer_portal', []))['secret'] ?? ''), (string)($protection['bridge_key'] ?? ''),
        (string)(((array)($protection['gateway'] ?? []))['secret'] ?? '')];
    foreach ((array)cfg('security_gateway', []) as $name => $value) {
        if (str_contains((string)$name, 'secret') && is_string($value)) $prior[] = $value;
    }
    $orders = (array)cfg('customer_security_orders', []);
    // physical_binding is the order physical sidecar's existing raw HMAC key (mp_cso_physical_config).
    foreach (['gateway', 'coastmark', 'physical_binding'] as $service) $prior[] = (string)(((array)($orders[$service] ?? []))['secret'] ?? '');
    $key = (string)hex2bin($secret);
    foreach ($prior as $value) {
        if ($value === '') continue;
        if (hash_equals(strtolower($value), $secret)) throw $unavailable();
        // The actual HMAC key bytes, not only the literals: a channel keys with its raw literal or with
        // its hex decoding, so either form equal to this key's bytes (or its literal) is a reuse.
        $forms = [$value];
        if (preg_match('/^(?:[0-9a-fA-F]{2})+$/D', $value) === 1) $forms[] = (string)hex2bin($value);
        foreach ($forms as $form) {
            if (hash_equals($form, $key) || hash_equals($form, $secret)) throw $unavailable();
        }
    }
    return ['origin' => (string)$origin, 'key' => $key];
}

/** One opaque ID token: three base64url parts, at most 3072 ASCII bytes. Shape only, never decoded. */
function mp_cbea_token(mixed $value): bool
{
    return is_string($value) && strlen($value) <= MP_CBEA_TOKEN_MAX
        && preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $value) === 1;
}

/** ID's bounded label, checked and relayed unchanged: never altered, decoded or used as an identifier. */
function mp_cbea_display_name(mixed $value): bool
{
    return is_string($value) && $value !== '' && strlen($value) <= MP_CBEA_DISPLAY_MAX && mb_check_encoding($value, 'UTF-8')
        && preg_match('/[\p{Cc}\p{Cf}\p{Co}\p{Zl}\p{Zp}]/u', $value) === 0 && trim($value) === $value;
}

/** Exactly nine LF-joined lines, no trailing LF (ID customer_member_selection_v1_preimage). */
function mp_cbea_preimage(string $body, string $timestamp, string $nonce): string
{
    return implode("\n", [MP_CBEA_ID_REQUEST_CONTEXT, 'POST', MP_CBEA_ID_PATH, MP_CBEA_ID_SERVICE, MP_CBEA_ID_AUD,
        MP_CBEA_ID_PURPOSE, $timestamp, $nonce, hash('sha256', $body)]);
}

/** Exactly eight LF-joined lines, no trailing LF, over the exact response bytes and the original request nonce. */
function mp_cbea_response_preimage(int $status, string $timestamp, string $nonce, string $body): string
{
    return implode("\n", [MP_CBEA_ID_RESPONSE_CONTEXT, MP_CBEA_ID_SERVICE, MP_CBEA_ID_AUD, MP_CBEA_ID_PURPOSE,
        (string)$status, $timestamp, $nonce, hash('sha256', $body)]);
}

/** The closed 12-key ID request in ID's canonical order. The actor is the verified scope, never a browser value. */
function mp_cbea_id_body(array $scope, string $operation, array $input, string $nonce): string
{
    $body = ['schema_version' => 1, 'aud' => MP_CBEA_ID_AUD, 'purpose' => MP_CBEA_ID_PURPOSE, 'operation' => $operation,
        'provider' => (string)$scope['provider_slug'], 'customer_id' => (string)$scope['customer_id'],
        'identity_tenant' => (string)$scope['identity_tenant_slug'], 'actor_subject' => (string)$scope['subject'],
        'actor_session_version' => (string)$scope['session_version'], 'request_nonce' => $nonce,
        'device_reference' => (string)$input['device_reference']]
        + ($operation === 'list' ? ['cursor' => $input['cursor']] : ['employee_reference' => (string)$input['employee_reference']]);
    return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * The private HTTPS POST to ID. It refuses redirects and non-HTTPS, verifies TLS and aborts past the
 * existing 131072-byte response limit. Unlike the shared Security Gateway transport it returns the two
 * response-MAC headers. Closed errors only; cURL and provider text is never exposed.
 *
 * @return array{status:int,body:string,headers:array<string,string>,error:string}
 */
function mp_cbea_transport(string $url, array $headers, string $body): array
{
    if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'transport_unavailable'];
    $responseBody = '';
    $tooLarge = false;
    $received = [];
    $ch = curl_init($url);
    if ($ch === false) return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'transport_unavailable'];
    $options = [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_USERAGENT => 'Milepost-Member-Selection/1.0',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
            $at = strpos($line, ':');
            $name = $at === false ? '' : strtolower(trim(substr($line, 0, $at)));
            if (in_array($name, ['x-8w-response-timestamp', 'x-8w-response-signature'], true)) {
                // A repeated MAC header is ambiguous: keep a value that can never verify.
                $received[$name] = isset($received[$name]) ? '' : trim(substr($line, $at + 1));
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$tooLarge): int {
            if (strlen($responseBody) + strlen($chunk) > MP_CBEA_ID_MAX_RESPONSE) {
                $tooLarge = true;
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ];
    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    curl_setopt_array($ch, $options);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($tooLarge) return ['status' => $status, 'body' => '', 'headers' => [], 'error' => 'response_too_large'];
    if ($ok === false) return ['status' => $status, 'body' => '', 'headers' => [], 'error' => 'transport_error'];
    return ['status' => $status, 'body' => $responseBody, 'headers' => $received, 'error' => ''];
}

/**
 * One authenticated ID call. The request is signed over its exact bytes. The response is trusted only
 * when its MAC over the status, a timestamp within 30 seconds, THIS nonce and the exact body verifies,
 * and the body is its own canonical encoding (no duplicate, escaped-alias, reordered or padded member).
 * ID's closed refusals map to closed portal refusals; nothing else of ID's answer is passed on.
 *
 * @param ?callable(string,array,string):array $transport test seam; defaults to mp_cbea_transport
 * @return array{0:string,1:array} [the request nonce, the authenticated 200 body]
 */
function mp_cbea_call(array $id, array $scope, string $operation, array $input, Closure $clock, ?callable $transport = null): array
{
    $unavailable = static fn(): CustomerPortalRefused => new CustomerPortalRefused('employee_selection_unavailable', 503);
    $nonce = bin2hex(random_bytes(16));
    $body = mp_cbea_id_body($scope, $operation, $input, $nonce);
    if (strlen($body) > MP_CBEA_ID_MAX_REQUEST) throw $unavailable();
    $timestamp = (string)$clock();
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'Expect:', 'X-8W-Service: ' . MP_CBEA_ID_SERVICE,
        'X-8W-Timestamp: ' . $timestamp, 'X-8W-Nonce: ' . $nonce,
        'X-8W-Signature: ' . hash_hmac('sha256', mp_cbea_preimage($body, $timestamp, $nonce), $id['key'])];
    try {
        $r = ($transport ?? 'mp_cbea_transport')($id['origin'] . MP_CBEA_ID_PATH, $headers, $body);
    } catch (Throwable) {
        throw $unavailable();
    }
    $status = is_array($r) && ($r['error'] ?? null) === '' && is_int($r['status'] ?? null) ? $r['status'] : 0;
    $raw = is_array($r) && is_string($r['body'] ?? null) ? $r['body'] : '';
    $received = is_array($r) && is_array($r['headers'] ?? null) ? $r['headers'] : [];
    $at = $received['x-8w-response-timestamp'] ?? null;
    $mac = $received['x-8w-response-signature'] ?? null;
    if ($status < 200 || $status > 599 || strlen($raw) > MP_CBEA_ID_MAX_RESPONSE
        || !is_string($at) || preg_match('/^[1-9][0-9]{0,11}$/D', $at) !== 1 || abs($clock() - (int)$at) > MP_CBEA_SKEW
        || !is_string($mac) || preg_match('/^[a-f0-9]{64}$/D', $mac) !== 1
        || !hash_equals(hash_hmac('sha256', mp_cbea_response_preimage($status, $at, $nonce, $raw), $id['key']), $mac)) {
        throw $unavailable();
    }
    try {
        $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw $unavailable();
    }
    if (!is_array($data) || json_encode($data, JSON_UNESCAPED_SLASHES) !== $raw) throw $unavailable();
    if ($status !== 200) {
        if (array_keys($data) !== ['schema_version', 'error', 'request_nonce'] || $data['schema_version'] !== 1
            || $data['request_nonce'] !== $nonce) {
            throw $unavailable();
        }
        if ($status === 409 && $data['error'] === 'selection_stale') throw new CustomerPortalRefused('employee_selection_stale', 409);
        if ($status === 404 && $data['error'] === 'binding_not_found') throw new CustomerPortalRefused('employee_selection_refused', 403);
        throw $unavailable();
    }
    return [$nonce, $data];
}

/** The exact four-key relay of one authenticated ID list page. No member is added, dropped or reordered. */
function mp_cbea_list_page(array $r, string $nonce, int $now): array
{
    $employees = $r['employees'] ?? null;
    $ok = array_keys($r) === MP_CBEA_LIST_KEYS && $r['schema_version'] === 1 && $r['aud'] === MP_CBEA_ID_AUD
        && $r['purpose'] === MP_CBEA_ID_PURPOSE && $r['operation'] === 'list' && $r['request_nonce'] === $nonce
        && is_int($r['issued_at']) && is_int($r['expires_at']) && $r['expires_at'] === $r['issued_at'] + MP_CBEA_LIST_TTL
        && $r['issued_at'] <= $now + MP_CBEA_IAT_TOLERANCE && $now - $r['issued_at'] <= MP_CBEA_SKEW
        && is_array($employees) && array_is_list($employees) && count($employees) <= MP_CBEA_PAGE
        // A next page exists only after a full page; null is the end of the roster.
        && ($r['next_cursor'] === null || (mp_cbea_token($r['next_cursor']) && count($employees) === MP_CBEA_PAGE));
    $seen = [];
    foreach ($ok ? $employees : [] as $entry) {
        if (!is_array($entry) || array_keys($entry) !== ['display_name', 'employee_reference'] || !mp_cbea_display_name($entry['display_name'])
            || !mp_cbea_token($entry['employee_reference']) || isset($seen[$entry['employee_reference']])) {
            $ok = false;
            break;
        }
        $seen[$entry['employee_reference']] = true;
    }
    if (!$ok) throw new CustomerPortalRefused('employee_selection_unavailable', 503);
    return ['employees' => $employees, 'next_cursor' => $r['next_cursor'], 'issued_at' => $r['issued_at'], 'expires_at' => $r['expires_at']];
}

/**
 * The exact 18-key ID resolution of THIS request: no role field, the verified scope's own actor and
 * composite session version, a beneficiary of the same ID tenant, this computer's and this
 * reference's digests, and a window of min(issued_at + 30, reference expiry) that is still open.
 */
function mp_cbea_resolution(array $r, array $scope, array $input, string $nonce, int $now): array
{
    $a = [];
    $m = [];
    $ok = array_keys($r) === MP_CBEA_RESOLVE_KEYS && $r['schema_version'] === 1 && $r['aud'] === MP_CBEA_ID_AUD
        && $r['purpose'] === MP_CBEA_ID_PURPOSE && $r['operation'] === 'resolve' && $r['request_nonce'] === $nonce
        && $r['provider'] === '8west' && $r['customer_id'] === $scope['customer_id'] && $r['identity_tenant'] === $scope['identity_tenant_slug']
        && $r['actor_subject'] === $scope['subject'] && preg_match('/^(t[1-9][0-9]{0,9})u[1-9][0-9]{0,9}$/D', (string)$scope['subject'], $a) === 1
        && mp_cbp_uint64($r['actor_member_version']) && mp_cbp_uint64($r['member_version']) && mp_cbp_uint64($r['tenant_version'])
        // ID matched the actor's exact USER.TENANT composite with its row matcher: it must be this scope's own.
        && $scope['session_version'] === $r['actor_member_version'] . '.' . $r['tenant_version']
        && is_string($r['member_subject']) && preg_match('/^(t[1-9][0-9]{0,9})u[1-9][0-9]{0,9}$/D', $r['member_subject'], $m) === 1
        && $m[1] === $a[1]
        && is_string($r['device_digest']) && hash_equals(hash('sha256', (string)$input['device_reference']), $r['device_digest'])
        && is_string($r['employee_reference_sha256'])
        && hash_equals(hash('sha256', (string)$input['employee_reference']), $r['employee_reference_sha256'])
        && is_int($r['reference_expires_at']) && is_int($r['issued_at']) && is_int($r['expires_at'])
        && $r['expires_at'] === min($r['issued_at'] + MP_CBEA_RESOLVE_TTL, $r['reference_expires_at']) && $r['issued_at'] < $r['expires_at']
        && $r['issued_at'] <= $now + MP_CBEA_IAT_TOLERANCE && $now - $r['issued_at'] <= MP_CBEA_SKEW;
    if (!$ok) throw new CustomerPortalRefused('employee_selection_unavailable', 503);
    if ($now >= $r['expires_at']) throw new CustomerPortalRefused('employee_selection_stale', 409);
    return $r;
}

/** The customer's own owner or administrator, never delegated access, in the 8west provider tenant. Before any lock. */
function mp_cbea_actor(array $scope): void
{
    if (array_key_exists('access', $scope) || !in_array($scope['role'] ?? null, MP_CP_WRITE_ROLES, true)
        || ($scope['provider_slug'] ?? null) !== '8west'
        || !is_string($scope['subject'] ?? null) || preg_match('/^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$/D', $scope['subject']) !== 1
        || !is_string($scope['session_version'] ?? null) || preg_match('/^[1-9][0-9]{0,19}\.[1-9][0-9]{0,19}$/D', $scope['session_version']) !== 1
        || !is_string($scope['identity_tenant_slug'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/D', $scope['identity_tenant_slug']) !== 1) {
        throw new CustomerPortalRefused('owner_request_refused', 403);
    }
}

/** Included protection is for one Windows PC. */
function mp_cbea_windows(array $agent): void
{
    if (stripos((string)($agent['os_name'] ?? ''), 'windows') === false) throw new CustomerPortalRefused('unsupported_platform', 422);
}

/** The employee request-key namespace; the Family hash is sha256 of [customer, subject, key] and stays unchanged. */
function mp_cbea_request_hash(string $customerId, string $subject, string $requestKey): string
{
    return hash('sha256', json_encode([MP_CBEA_REQUEST_NAMESPACE, $customerId, $subject, $requestKey], JSON_THROW_ON_ERROR));
}

/**
 * The verified earlier record's CURRENT binding of this tenant and this verified customer, exactly as
 * the Family request resolves it; null for a new computer. Anything else is 404 with nothing written.
 */
function mp_cbea_same_as(PDO $pdo, array $s, array $agent, ?string $reference, string $secret): ?string
{
    if ($reference === null) return null;
    $m = [];
    if (preg_match('/^([1-9][0-9]{0,9}):[a-f0-9]{64}$/D', $reference, $m) !== 1
        || !hash_equals(mp_cp_device_reference((int)$m[1], $s, $secret), $reference) || (int)$m[1] === (int)$agent['id']) {
        throw new CustomerPortalRefused('device_unavailable', 404);
    }
    $binding = tenant_query($pdo, 'SELECT a.binding_id FROM customer_physical_binding_aliases a
        JOIN agents g ON g.id = a.agent_id AND g.tenant_id = a.tenant_id
        JOIN customer_physical_bindings b ON b.binding_id = a.binding_id AND b.tenant_id = a.tenant_id
        WHERE a.tenant_id = ? AND a.agent_id = ? AND g.client_id = ? AND b.customer_id = ? AND a.superseded_at IS NULL FOR UPDATE',
        [(int)$s['tenant_id'], (int)$m[1], (int)$s['client_id'], (string)$s['customer_id']], (int)$s['tenant_id'])->fetchColumn();
    if (!is_string($binding)) throw new CustomerPortalRefused('device_unavailable', 404);
    return $binding;
}

/** Same-computer recovery keeps the binding's earlier beneficiary: another member's unit is never relabelled. */
function mp_cbea_same_beneficiary(PDO $pdo, array $s, string $bindingId, string $beneficiary): void
{
    $other = tenant_query($pdo, 'SELECT i.intent_id FROM customer_benefit_protection_intents i
        WHERE i.tenant_id = ? AND i.physical_binding_id = ? AND i.member_subject <> ? LIMIT 1 FOR SHARE',
        [(int)$s['tenant_id'], $bindingId, $beneficiary], (int)$s['tenant_id'])->fetchColumn();
    if ($other !== false) throw new CustomerPortalRefused('beneficiary_changed', 409);
}

/** The employee request under this key with its owner request, locked last in the shared lock order. */
function mp_cbea_locked(PDO $pdo, array $s, string $hash): ?array
{
    $row = tenant_query($pdo, 'SELECT a.agent_id, a.computer, a.device_reference_sha256, a.same_as_device_reference_sha256,
        a.employee_reference_sha256, r.reference, r.superseded_at
        FROM customer_benefit_employee_attributions a
        JOIN customer_benefit_owner_requests r ON r.id = a.owner_request_id AND r.tenant_id = a.tenant_id
        WHERE a.tenant_id = ? AND a.client_id = ? AND a.request_hash = ? FOR UPDATE',
        [(int)$s['tenant_id'], (int)$s['client_id'], $hash], (int)$s['tenant_id'])->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** The original three-key receipt when ALL five facts match. Any change under the key is a conflict, never absence. */
function mp_cbea_receipt(array $row, array $agent, array $input): array
{
    $sameAs = $input['same_as_device_reference'] === null ? null : hash('sha256', (string)$input['same_as_device_reference']);
    if ((int)$row['agent_id'] !== (int)$agent['id'] || $row['computer'] !== $input['computer']
        || !hash_equals((string)$row['device_reference_sha256'], hash('sha256', (string)$input['device_reference']))
        || $row['same_as_device_reference_sha256'] !== $sameAs
        || !hash_equals((string)$row['employee_reference_sha256'], hash('sha256', (string)$input['employee_reference']))) {
        throw new CustomerPortalRefused('owner_request_changed', 409);
    }
    return ['reference' => (string)$row['reference'], 'computer' => (string)$row['computer'],
        'state' => $row['superseded_at'] === null ? 'recorded' : 'superseded'];
}

/**
 * Customer channel action 'employee_protection_choices': one page of the customer's current members.
 * The actual owner/admin and its current, owned Windows computer are checked before ID is asked.
 *
 * @param ?Closure():int $clock test seam; defaults to time()
 */
function mp_cbea_choices(PDO $pdo, array $config, array $scope, array $input, int $now, ?callable $transport = null, ?Closure $clock = null): array
{
    mp_cbea_actor($scope);
    if (!mp_cbp_storage_ready($pdo) || !mp_cbea_storage_ready($pdo)) throw new CustomerPortalRefused('protection_unavailable', 503);
    $id = mp_cbea_config();
    $clock ??= static fn(): int => time();
    $s = mp_cp_binding($pdo, $config, $scope);
    mp_cbea_windows(mp_co_agent($pdo, $s, $input['device_reference'], $config['secret'], false));
    [$nonce, $page] = mp_cbea_call($id, $scope, 'list', $input, $clock, $transport);
    return mp_cbea_list_page($page, $nonce, max($now, $clock()));
}

/**
 * Customer channel action 'employee_protection_request'. Records attribution, never an install, job,
 * Gateway call or account grant. A NEW attribution needs a fresh authenticated ID resolve (before any
 * lock) that is still open on the clock read after the initial locks AND on a final clock read after
 * every write, immediately before the commit. A matching original under the same key returns its
 * receipt with no ID call, even after the reference expired; a changed fact is 409.
 *
 * @param ?Closure():int $clock test seam; defaults to time()
 * @param ?callable():void $beforeCommit test seam: runs inside the transaction, after every write and
 *                 before the final clock read
 * @param ?callable(PDO,int,string,string):void $notify test seam; defaults to mp_cbrn_notify. A NEW
 *                 attribution emails staff once after its commit; a replay does not, and a failed
 *                 email never fails the request.
 */
function mp_cbea_request(PDO $pdo, array $config, array $scope, array $input, int $now, ?callable $transport = null,
    ?Closure $clock = null, ?callable $beforeCommit = null, ?callable $notify = null): array
{
    mp_cbea_actor($scope);
    if (!mp_cbp_storage_ready($pdo) || !mp_cbea_storage_ready($pdo)) throw new CustomerPortalRefused('protection_unavailable', 503);
    if ($pdo->inTransaction()) throw new CustomerPortalRefused('transaction_unavailable', 503);
    $clock ??= static fn(): int => time();
    // Before any lock: the current customer and computer, then the network-capable ID resolve.
    $s0 = mp_cp_binding($pdo, $config, $scope);
    mp_cbea_windows(mp_co_agent($pdo, $s0, $input['device_reference'], $config['secret'], false));
    $hash = mp_cbea_request_hash((string)$s0['customer_id'], (string)$scope['subject'], (string)$input['request_key']);
    $known = tenant_query($pdo, 'SELECT a.id FROM customer_benefit_employee_attributions a WHERE a.tenant_id = ? AND a.client_id = ? AND a.request_hash = ?',
        [(int)$s0['tenant_id'], (int)$s0['client_id'], $hash], (int)$s0['tenant_id'])->fetchColumn();
    $resolved = null;
    if ($known === false) {
        [$nonce, $data] = mp_cbea_call(mp_cbea_config(), $scope, 'resolve', $input, $clock, $transport);
        $resolved = mp_cbea_resolution($data, $scope, $input, $nonce, max($now, $clock()));
    }
    $pdo->beginTransaction();
    try {
        // The tenant -> customer -> computer -> request lock order the status readback shares.
        $s = mp_cp_binding($pdo, $config, $scope, true);
        $agent = mp_co_agent($pdo, $s, $input['device_reference'], $config['secret']);
        mp_cbea_windows($agent);
        $sameAs = mp_cbea_same_as($pdo, $s, $agent, $input['same_as_device_reference'], $config['secret']);
        $existing = mp_cbea_locked($pdo, $s, $hash);
        if ($existing !== null) {
            $result = mp_cbea_receipt($existing, $agent, $input);
            $pdo->commit();
            return $result;
        }
        if ($resolved === null) throw new CustomerPortalRefused('employee_selection_unavailable', 503);
        // A fresh clock after the initial lock waits: a resolution that ended while waiting attributes nothing.
        $at = max($now, $clock());
        if ($at >= $resolved['expires_at']) throw new CustomerPortalRefused('employee_selection_stale', 409);
        if ($sameAs !== null) mp_cbea_same_beneficiary($pdo, $s, $sameAs, $resolved['member_subject']);
        $result = mp_cbp_record_owner_request($pdo, $s, $agent, (string)$input['computer'], $sameAs, (string)$input['request_key'], $at, $hash, $created);
        $owner = tenant_query($pdo, 'SELECT r.id, r.reference FROM customer_benefit_owner_requests r WHERE r.tenant_id = ? AND r.client_id = ? AND r.request_hash = ?',
            [(int)$s['tenant_id'], (int)$s['client_id'], $hash], (int)$s['tenant_id'])->fetch(PDO::FETCH_ASSOC);
        if (!is_array($owner) || $owner['reference'] !== $result['reference']) throw new RuntimeException('owner request changed during attribution');
        tenant_query($pdo, 'INSERT INTO customer_benefit_employee_attributions (attribution_id, tenant_id, client_id, customer_id, agent_id,
            owner_request_id, owner_request_reference, request_hash, identity_tenant, actor_subject, actor_session_version, actor_role,
            actor_member_version, beneficiary_subject, beneficiary_member_version, tenant_version, computer, device_reference_sha256,
            same_as_device_reference_sha256, employee_reference_sha256, reference_expires_at, selection_issued_at, selection_expires_at,
            attribution_revision, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)', [
            bin2hex(random_bytes(16)), (int)$s['tenant_id'], (int)$s['client_id'], (string)$s['customer_id'], (int)$agent['id'],
            (int)$owner['id'], (string)$owner['reference'], $hash, (string)$s['identity_tenant_slug'], (string)$s['subject'],
            (string)$s['session_version'], (string)$s['role'], $resolved['actor_member_version'], $resolved['member_subject'],
            $resolved['member_version'], $resolved['tenant_version'], (string)$input['computer'], hash('sha256', (string)$input['device_reference']),
            $input['same_as_device_reference'] === null ? null : hash('sha256', (string)$input['same_as_device_reference']),
            hash('sha256', (string)$input['employee_reference']), gmdate('Y-m-d H:i:s', $resolved['reference_expires_at']),
            gmdate('Y-m-d H:i:s', $resolved['issued_at']), gmdate('Y-m-d H:i:s', $resolved['expires_at']), gmdate('Y-m-d H:i:s', $at)],
            (int)$s['tenant_id']);
        mp_cp_audit($pdo, $s, 'employee_protection_requested', $result['reference']);
        if ($beforeCommit !== null) $beforeCommit();
        // A final fresh clock after every possibly blocking read and write (the beneficiary FOR SHARE, the
        // owner request FOR UPDATE and supersession, the inserts, their FKs and guards, the audit row),
        // immediately before the commit: a resolution that ended meanwhile rolls ALL of them back.
        if (max($at, $clock()) >= $resolved['expires_at']) throw new CustomerPortalRefused('employee_selection_stale', 409);
        $pdo->commit();
    } catch (MpCbpRefused $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw new CustomerPortalRefused($e->reason, $e->status);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($created) mp_cbrn_after_commit($notify, $pdo, (int)$s['tenant_id'], $result['reference'], 'employee');
    return $result;
}

/**
 * Customer channel action 'employee_protection_status': the explicit readback of the five original
 * facts after an unknown first reply. It takes the first write's tenant -> customer -> computer ->
 * request locks, so an in-flight original commit or rollback is waited for, never read from a stale
 * snapshot. No ID call, token redemption, attribution, intent, job or provider effect; it works while
 * the ID reader is off. Absence is {reference: null, computer, state: absent}; a changed fact is 409.
 */
function mp_cbea_status(PDO $pdo, array $config, array $scope, array $input): array
{
    mp_cbea_actor($scope);
    if (!mp_cbp_storage_ready($pdo) || !mp_cbea_storage_ready($pdo)) throw new CustomerPortalRefused('protection_unavailable', 503);
    if ($pdo->inTransaction()) throw new CustomerPortalRefused('transaction_unavailable', 503);
    $pdo->beginTransaction();
    try {
        $s = mp_cp_binding($pdo, $config, $scope, true);
        $agent = mp_co_agent($pdo, $s, $input['device_reference'], $config['secret']);
        $row = mp_cbea_locked($pdo, $s, mp_cbea_request_hash((string)$s['customer_id'], (string)$scope['subject'], (string)$input['request_key']));
        $result = $row === null ? ['reference' => null, 'computer' => (string)$input['computer'], 'state' => 'absent']
            : mp_cbea_receipt($row, $agent, $input);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
