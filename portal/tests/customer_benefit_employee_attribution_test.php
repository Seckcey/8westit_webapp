<?php
declare(strict_types=1);
/* Joint v2 SBE employee attribution (MP component 2/3), DB-free: the exact ID b8f54869 wire (12-key
   requests, 9/8-line preimages, response MAC, closed list/resolve/error DTOs), the default-off reader
   config, the three closed portal actions' decoder, the employee request-key namespace and the
   envelope bounds. The locked flows run on real MySQL in customer_benefit_employee_attribution_mysql_test.php. */
define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
try { require_once __DIR__ . '/../lib/tenancy.php'; } catch (RuntimeException $e) {
    if ($e->getMessage() !== 'configuration unavailable') throw $e;
}
$CONFIG = ['tenancy' => ['mode' => 'pool'], 'customer_portal' => ['secret' => str_repeat('e', 64)],
    'customer_protection' => ['bridge_key' => str_repeat('ab', 32), 'gateway' => ['secret' => str_repeat('g', 40)]],
    'customer_member_selection' => ['enabled' => true, 'origin' => 'https://id.example.invalid', 'hmac_secret' => str_repeat('1c', 32)]];
if (!defined('MP_SQL_NOT_AN_ALIAS')) {
    preg_match('/^const MP_SQL_NOT_AN_ALIAS = \[(.*?)\];/ms', (string)file_get_contents(__DIR__ . '/../lib/tenancy.php'), $match);
    preg_match_all("/'([A-Z_]+)'/", $match[1], $words); define('MP_SQL_NOT_AN_ALIAS', $words[1]);
}
require_once __DIR__ . '/../lib/customer_portal.php';
require_once __DIR__ . '/../lib/customer_benefit_employee_attribution.php';
function attribution_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
function attribution_refused(callable $run, string $reason, int $status, string $name): void
{
    try { $run(); } catch (CustomerPortalRefused $e) {
        attribution_check($e->reason === $reason && $e->status === $status, $name . ': ' . $e->reason . '/' . $e->status);
        return;
    }
    throw new RuntimeException($name . ': accepted');
}
$checks = 0;
$uuid = '01234567-89ab-4def-8123-456789abcdef';
$key = (string)hex2bin(str_repeat('1c', 32));
$scope = ['provider_slug' => '8west', 'customer_id' => $uuid, 'identity_tenant_slug' => 'client-example', 'subject' => 't5u1',
    'session_version' => '7.3', 'role' => 'client_owner'];
$token = static fn(string $seed, int $length = 600): string => substr('eyJ' . str_repeat(hash('sha256', $seed), 100), 0, $length - 90)
    . '.' . substr(str_repeat(hash('sha256', $seed . 'p'), 4), 0, 40) . '.' . substr(str_repeat(hash('sha256', $seed . 's'), 4), 0, 48);
$device = '11:' . hash('sha256', 'device-11');
$reference = $token('employee-23');

// 1. The exact ID b8f54869 wire constants and preimages (customer_member_selection_v1.php:15-29, :87-100).
attribution_check([MP_CBEA_ID_PATH, MP_CBEA_ID_SERVICE, MP_CBEA_ID_AUD, MP_CBEA_ID_PURPOSE, MP_CBEA_ID_REQUEST_CONTEXT, MP_CBEA_ID_RESPONSE_CONTEXT]
    === ['/api/svc/customer-member-selection-v1.php', 'milepost-customer-member-selection-v1', 'milepost-employee-selection',
        'customer-employee-selection', '8west-id-customer-member-selection-v1', '8west-id-customer-member-selection-v1-response'],
    'the ID path, service, aud, purpose and both contexts');
attribution_check([MP_CBEA_ID_MAX_REQUEST, MP_CBEA_ID_MAX_RESPONSE, MP_CBEA_TOKEN_MAX, MP_CBEA_PAGE, MP_CBEA_DISPLAY_MAX, MP_CBEA_LIST_TTL,
    MP_CBEA_RESOLVE_TTL, MP_CBEA_SKEW, MP_CBEA_IAT_TOLERANCE] === [8192, 131072, 3072, 20, 190, 300, 30, 30, 5], 'the ID bounds and the unchanged response limit');
$pre = mp_cbea_preimage('{}', '1700000000', str_repeat('a', 32));
attribution_check($pre === "8west-id-customer-member-selection-v1\nPOST\n/api/svc/customer-member-selection-v1.php\nmilepost-customer-member-selection-v1\n"
    . "milepost-employee-selection\ncustomer-employee-selection\n1700000000\n" . str_repeat('a', 32) . "\n" . hash('sha256', '{}')
    && count(explode("\n", $pre)) === 9 && !str_ends_with($pre, "\n"), 'the request preimage is exactly nine LF-joined lines, no final LF');
$post = mp_cbea_response_preimage(409, '1700000001', str_repeat('b', 32), '{"x":1}');
attribution_check($post === "8west-id-customer-member-selection-v1-response\nmilepost-customer-member-selection-v1\nmilepost-employee-selection\n"
    . "customer-employee-selection\n409\n1700000001\n" . str_repeat('b', 32) . "\n" . hash('sha256', '{"x":1}')
    && count(explode("\n", $post)) === 8 && !str_ends_with($post, "\n"), 'the response preimage is exactly eight LF-joined lines, no final LF');
$list = json_decode(mp_cbea_id_body($scope, 'list', ['device_reference' => $device, 'cursor' => null], str_repeat('c', 32)), true);
$resolve = json_decode(mp_cbea_id_body($scope, 'resolve', ['device_reference' => $device, 'employee_reference' => $reference], str_repeat('d', 32)), true);
$common = ['schema_version', 'aud', 'purpose', 'operation', 'provider', 'customer_id', 'identity_tenant', 'actor_subject', 'actor_session_version',
    'request_nonce', 'device_reference'];
attribution_check(array_keys($list) === [...$common, 'cursor'] && $list['cursor'] === null && $list['actor_subject'] === 't5u1'
    && $list['actor_session_version'] === '7.3' && $list['request_nonce'] === str_repeat('c', 32) && $list['schema_version'] === 1,
    'list: the closed 12 keys, the verified actor scope and a null first cursor');
attribution_check(array_keys($resolve) === [...$common, 'employee_reference'] && $resolve['employee_reference'] === $reference,
    'resolve: the closed 12 keys with the opaque reference, never a subject, email or role');

// 2. The reader config: default off, dedicated, never another channel's material.
$base = $CONFIG['customer_member_selection'];
attribution_check(mp_cbea_config() === ['origin' => 'https://id.example.invalid', 'key' => $key], 'the enabled reader decodes its own 32-byte key');
foreach (['absent' => [], 'off' => ['enabled' => false] + $base, 'string true' => ['enabled' => 'true'] + $base, 'one' => ['enabled' => 1] + $base,
    'http' => ['origin' => 'http://id.example.invalid'] + $base, 'a path' => ['origin' => 'https://id.example.invalid/api'] + $base,
    'a port' => ['origin' => 'https://id.example.invalid:8443'] + $base, 'userinfo' => ['origin' => 'https://u@id.example.invalid'] + $base,
    'an empty key' => ['hmac_secret' => ''] + $base, 'an uppercase key' => ['hmac_secret' => str_repeat('1C', 32)] + $base,
    'a short key' => ['hmac_secret' => str_repeat('1c', 31)] + $base, 'a zero key' => ['hmac_secret' => str_repeat('0', 64)] + $base,
    'the public P3 vector key' => ['hmac_secret' => MP_CBP_FIXTURE_KEY] + $base,
    'the customer portal secret' => ['hmac_secret' => str_repeat('e', 64)] + $base,
    'the protection bridge key' => ['hmac_secret' => str_repeat('ab', 32)] + $base] as $name => $raw) {
    attribution_refused(fn() => mp_cbea_config($raw), 'employee_selection_unavailable', 503, 'the reader refuses ' . $name);
}
$CONFIG['security_gateway'] = ['deploy_hmac_secret' => str_repeat('1C', 32)];
attribution_refused(fn() => mp_cbea_config(), 'employee_selection_unavailable', 503, 'a reused Security Gateway secret (any case) is refused');
$CONFIG['security_gateway'] = [];
$CONFIG['customer_security_orders'] = ['coastmark' => ['secret' => str_repeat('1c', 32)]];
attribution_refused(fn() => mp_cbea_config(), 'employee_selection_unavailable', 503, 'a reused order secret is refused');
$CONFIG['customer_security_orders'] = [];
// The actual HMAC key bytes, not only the literals (A149). PUBLIC derived fixture: 32 ASCII 'g' bytes used
// raw by a prior channel, and a new hex key that decodes to those same bytes under a different literal.
$g = str_repeat('g', 32);
attribution_check(bin2hex($g) === str_repeat('67', 32) && hex2bin(str_repeat('67', 32)) === $g && strlen($g) === 32
    && !hash_equals(strtolower($g), bin2hex($g)) && !hash_equals(strtolower(bin2hex(bin2hex($g))), bin2hex($g)),
    'the public fixture: the hex of 32 g bytes is 67 x 32 and decodes back to them, while the literals differ');
$saved = $CONFIG;
$reader = ['hmac_secret' => bin2hex($g)] + $base;
foreach (['the customer portal secret' => ['customer_portal' => ['secret' => $g]],
    'the protection bridge key' => ['customer_protection' => ['bridge_key' => $g] + $saved['customer_protection']],
    'the protection Gateway secret' => ['customer_protection' => ['gateway' => ['secret' => $g]] + $saved['customer_protection']],
    'a Security Gateway secret' => ['security_gateway' => ['deploy_hmac_secret' => $g]],
    'the order Gateway secret' => ['customer_security_orders' => ['gateway' => ['secret' => $g]]],
    'the order Coastmark secret' => ['customer_security_orders' => ['coastmark' => ['secret' => $g]]],
    'the order physical sidecar secret' => ['customer_security_orders' => ['physical_binding' => ['secret' => $g]]],
    'a hex prior that decodes to the new literal' => ['customer_protection' => ['gateway' => ['secret' => bin2hex(bin2hex($g))]] + $saved['customer_protection']],
] as $name => $change) {
    $CONFIG = array_replace($saved, $change, ['customer_member_selection' => $reader]);
    attribution_refused(fn() => mp_cbea_config(), 'employee_selection_unavailable', 503, 'equal key bytes under another literal are refused: ' . $name);
}
foreach (['a distinct new key beside a raw g prior' => [['customer_protection' => ['gateway' => ['secret' => $g]] + $saved['customer_protection']],
        str_repeat('68', 32), str_repeat('h', 32)],
    'a distinct new key beside a raw g physical sidecar secret' => [['customer_security_orders' => ['physical_binding' => ['secret' => $g]]],
        str_repeat('68', 32), str_repeat('h', 32)],
    'a raw G prior (other bytes) beside the hex of g' => [['customer_protection' => ['gateway' => ['secret' => str_repeat('G', 32)]] + $saved['customer_protection']],
        bin2hex($g), $g]] as $name => [$change, $hex, $bytes]) {
    $CONFIG = array_replace($saved, $change, ['customer_member_selection' => ['hmac_secret' => $hex] + $base]);
    attribution_check(mp_cbea_config() === ['origin' => 'https://id.example.invalid', 'key' => $bytes], 'the valid DISTINCT positive: ' . $name);
}
$CONFIG = $saved;

// 3. The three closed portal actions. The Family protection_request keeps its exact four inputs.
$request = static fn(string $action, array $input, array $s = []): array => mp_cp_request(json_encode(['action' => $action,
    'scope' => array_replace($scope, $s), 'input' => $input], JSON_THROW_ON_ERROR));
$five = ['device_reference' => $device, 'request_key' => str_repeat('a', 32), 'computer' => 'new_computer', 'same_as_device_reference' => null,
    'employee_reference' => $reference];
$family = array_diff_key($five, ['employee_reference' => true]);
attribution_check($request('employee_protection_choices', ['device_reference' => $device, 'cursor' => null])['input']['cursor'] === null
    && $request('employee_protection_choices', ['device_reference' => $device, 'cursor' => $token('cursor')])['input']['cursor'] === $token('cursor'),
    'choices: exactly the device and a required cursor, null on the first page');
foreach (['employee_protection_request', 'employee_protection_status'] as $action) {
    attribution_check($request($action, $five)['input'] === $five, $action . ' validates exactly the five original facts');
    $same = ['computer' => 'same_computer', 'same_as_device_reference' => '12:' . hash('sha256', 'device-12')] + $five;
    attribution_check($request($action, $same)['input'] === $same, $action . ' accepts a same-computer statement');
    foreach (['a missing reference' => $family, 'a sixth fact' => $five + ['member_subject' => 't5u9'],
        'a missing same-as' => array_diff_key($five, ['same_as_device_reference' => true]), 'an unknown statement' => ['computer' => 'replacement'] + $five,
        'same computer without the earlier record' => ['computer' => 'same_computer'] + $five,
        'new computer naming an earlier record' => ['same_as_device_reference' => '12:' . hash('sha256', 'device-12')] + $five,
        'an uppercase key' => ['request_key' => str_repeat('A', 32)] + $five, 'a numeric reference' => ['employee_reference' => 7] + $five,
        'a null reference' => ['employee_reference' => null] + $five, 'a two-part reference' => ['employee_reference' => 'eyJa.b'] + $five,
        'a padded reference' => ['employee_reference' => $reference . '='] + $five,
        'an over-bound reference' => ['employee_reference' => $token('long', 3073)] + $five,
        'a bad device' => ['device_reference' => '0:' . hash('sha256', 'x')] + $five] as $name => $bad) {
        attribution_refused(fn() => $request($action, $bad), 'invalid_request', 400, $action . ' refuses ' . $name);
    }
}
attribution_check(strlen($token('cap', 3072)) === 3072 && $request('employee_protection_request', ['employee_reference' => $token('cap', 3072)] + $five)['input']['employee_reference'] === $token('cap', 3072),
    'a reference at exactly the 3072-byte bound is accepted');
foreach (['no cursor' => ['device_reference' => $device], 'an extra key' => ['device_reference' => $device, 'cursor' => null, 'page_size' => 50],
    'a numeric cursor' => ['device_reference' => $device, 'cursor' => 0], 'an empty cursor' => ['device_reference' => $device, 'cursor' => ''],
    'a reference as page cursor of another shape' => ['device_reference' => $device, 'cursor' => 'a.b.c.d']] as $name => $bad) {
    attribution_refused(fn() => $request('employee_protection_choices', $bad), 'invalid_request', 400, 'choices refuses ' . $name);
}
attribution_check($request('protection_request', $family)['input'] === $family, 'the Family protection_request still takes exactly its four inputs');
attribution_refused(fn() => $request('protection_request', $five), 'invalid_request', 400, 'the Family request never accepts an employee reference');
attribution_refused(fn() => $request('employee_protection_requests', $five), 'invalid_request', 400, 'the action list stays closed');
attribution_check(mp_cbea_request_hash($uuid, 't5u1', str_repeat('a', 32)) !== hash('sha256', json_encode([$uuid, 't5u1', str_repeat('a', 32)]))
    && mp_cbea_request_hash($uuid, 't5u1', str_repeat('a', 32))
        === hash('sha256', '["milepost-employee-protection-request-v1","' . $uuid . '","t5u1","' . str_repeat('a', 32) . '"]'),
    'the employee request-key namespace differs from the unchanged Family hash of [customer, subject, key]');
foreach (['client_staff' => ['role' => 'client_staff'], 'client_viewer' => ['role' => 'client_viewer'],
    'delegated access' => ['access' => ['reference' => str_repeat('f', 32)]], 'another provider' => ['provider_slug' => 'other-msp'],
    'a non-ID subject' => ['subject' => 't0u1'], 'a malformed session' => ['session_version' => '7']] as $name => $change) {
    attribution_refused(fn() => mp_cbea_actor(array_replace($scope, $change)), 'owner_request_refused', 403, 'the actor check refuses ' . $name);
}
mp_cbea_actor(['role' => 'client_admin'] + $scope);
attribution_check(true, 'a current administrator is an actor');
attribution_refused(fn() => mp_cbea_windows(['os_name' => 'macOS 14']), 'unsupported_platform', 422, 'included protection is for a Windows PC');

// 4. One authenticated ID call through a fake ID that verifies the request exactly as ID does.
$sent = [];
$fakeId = static function (callable $answer, ?callable $mutate = null) use ($key, &$sent): Closure {
    return static function (string $url, array $headers, string $body) use ($key, $answer, $mutate, &$sent): array {
        $h = [];
        foreach ($headers as $line) { [$name, $value] = explode(':', $line, 2); $h[strtolower($name)] = trim($value); }
        $expected = hash_hmac('sha256', implode("\n", ['8west-id-customer-member-selection-v1', 'POST', '/api/svc/customer-member-selection-v1.php',
            'milepost-customer-member-selection-v1', 'milepost-employee-selection', 'customer-employee-selection', $h['x-8w-timestamp'],
            $h['x-8w-nonce'], hash('sha256', $body)]), $key);
        $request = json_decode($body, true);
        attribution_check($url === 'https://id.example.invalid/api/svc/customer-member-selection-v1.php' && strlen($body) <= 8192
            && $h['x-8w-service'] === 'milepost-customer-member-selection-v1' && hash_equals($expected, $h['x-8w-signature'])
            && $request['request_nonce'] === $h['x-8w-nonce'] && preg_match('/^[a-f0-9]{32}$/D', $h['x-8w-nonce']) === 1
            && $h['content-type'] === 'application/json' && count($request) === 12, 'the ID request is the signed closed 12-key body');
        $sent[] = $request;
        [$status, $payload] = $answer($request);
        $raw = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $ts = (string)time();
        $mac = hash_hmac('sha256', implode("\n", ['8west-id-customer-member-selection-v1-response', 'milepost-customer-member-selection-v1',
            'milepost-employee-selection', 'customer-employee-selection', (string)$status, $ts, $request['request_nonce'], hash('sha256', $raw)]), $key);
        $reply = ['status' => $status, 'body' => $raw, 'headers' => ['x-8w-response-timestamp' => $ts, 'x-8w-response-signature' => $mac], 'error' => ''];
        return $mutate === null ? $reply : $mutate($reply, $request);
    };
};
$entry = static fn(int $n, string $name = 'Member'): array => ['display_name' => $name . ' ' . $n, 'employee_reference' => $token('employee-' . $n)];
$page = static function (array $req, array $employees, ?string $cursor, ?int $issued = null): array {
    $issued ??= time();
    return ['schema_version' => 1, 'aud' => 'milepost-employee-selection', 'purpose' => 'customer-employee-selection', 'operation' => 'list',
        'request_nonce' => $req['request_nonce'], 'issued_at' => $issued, 'expires_at' => $issued + 300, 'employees' => $employees, 'next_cursor' => $cursor];
};
$resolution = static function (array $req, array $change = []): array {
    $issued = time();
    return array_replace(['schema_version' => 1, 'aud' => 'milepost-employee-selection', 'purpose' => 'customer-employee-selection',
        'operation' => 'resolve', 'request_nonce' => $req['request_nonce'], 'provider' => '8west', 'customer_id' => $req['customer_id'],
        'identity_tenant' => $req['identity_tenant'], 'actor_subject' => $req['actor_subject'], 'actor_member_version' => '7',
        'member_subject' => 't5u9', 'member_version' => '23', 'tenant_version' => '3', 'device_digest' => hash('sha256', $req['device_reference']),
        'employee_reference_sha256' => hash('sha256', $req['employee_reference']), 'reference_expires_at' => $issued + 250,
        'issued_at' => $issued, 'expires_at' => $issued + 30], $change);
};
$clock = static fn(): int => time();
$id = mp_cbea_config();
$call = static fn(string $operation, array $input, Closure $transport): array => mp_cbea_call($id, $scope, $operation, $input, $clock, $transport);
$listInput = ['device_reference' => $device, 'cursor' => null];
$twenty = array_map($entry, range(1, 20));
[$nonce, $body] = $call('list', $listInput, $fakeId(static fn(array $r): array => [200, $page($r, $twenty, $token('cursor-1'))]));
$relay = mp_cbea_list_page($body, $nonce, time());
attribution_check(array_keys($relay) === ['employees', 'next_cursor', 'issued_at', 'expires_at'] && $relay['employees'] === $twenty
    && $relay['next_cursor'] === $token('cursor-1') && $relay['expires_at'] === $relay['issued_at'] + 300,
    'a full page relays exactly employees/next_cursor/issued_at/expires_at, unchanged and in ID order');
[$nonce, $body] = $call('list', ['cursor' => $token('cursor-1')] + $listInput, $fakeId(static fn(array $r): array => [200, $page($r, [$entry(21), $entry(22)], null)]));
attribution_check(end($sent)['cursor'] === $token('cursor-1') && mp_cbea_list_page($body, $nonce, time())['next_cursor'] === null,
    'the opaque cursor travels back unchanged and a null cursor ends the roster');
$resolveInput = ['device_reference' => $device, 'employee_reference' => $reference];
[$nonce, $body] = $call('resolve', $resolveInput, $fakeId(static fn(array $r): array => [200, $resolution($r)]));
$resolved = mp_cbea_resolution($body, $scope, $resolveInput, $nonce, time());
attribution_check($resolved['member_subject'] === 't5u9' && $resolved['actor_member_version'] === '7' && $resolved['member_version'] === '23'
    && $resolved['tenant_version'] === '3' && !isset($resolved['role']), 'resolve: separate unequal actor/member/tenant versions and no role');

// Every unauthenticated, unbound or non-canonical answer is unavailable; ID's closed refusals map closed.
$ok = static fn(array $r): array => [200, $page($r, [$entry(1)], null)];
$fetch = static function (Closure $transport) use ($call, $listInput): array {
    [$n, $b] = $call('list', $listInput, $transport);
    return mp_cbea_list_page($b, $n, time());
};
attribution_check(count($fetch($fakeId($ok))['employees']) === 1, 'the control: the same fake ID answer is accepted untampered');
attribution_check(chr(92) === '\\', 'the escaped-alias fixture is built with a real backslash');
foreach ([
    'a response MAC under another key' => $fakeId($ok, static fn(array $x): array => ['headers' => ['x-8w-response-signature' => hash_hmac('sha256', 'x', 'k')] + $x['headers']] + $x),
    'a MAC for another status' => $fakeId($ok, static fn(array $x): array => ['status' => 201] + $x),
    'a tampered body' => $fakeId($ok, static fn(array $x): array => ['body' => str_replace('Member 1', 'Member 2', $x['body'])] + $x),
    'a stale response timestamp' => $fakeId($ok, static function (array $x, array $r) use ($key): array {
        $ts = (string)(time() - 31);
        $mac = hash_hmac('sha256', implode("\n", ['8west-id-customer-member-selection-v1-response', 'milepost-customer-member-selection-v1',
            'milepost-employee-selection', 'customer-employee-selection', '200', $ts, $r['request_nonce'], hash('sha256', $x['body'])]), $key);
        return ['headers' => ['x-8w-response-timestamp' => $ts, 'x-8w-response-signature' => $mac]] + $x;
    }),
    'another request nonce' => $fakeId(static fn(array $r): array => [200, $page(['request_nonce' => str_repeat('9', 32)], [$entry(1)], null)]),
    'no MAC headers' => $fakeId($ok, static fn(array $x): array => ['headers' => []] + $x),
    'a repeated MAC header' => $fakeId($ok, static fn(array $x): array => ['headers' => ['x-8w-response-signature' => ''] + $x['headers']] + $x),
    'a transport error' => $fakeId($ok, static fn(array $x): array => ['error' => 'transport_error'] + $x),
    'a lost connection' => static function (): array { throw new RuntimeException('connection reset'); },
    'an over-limit body' => $fakeId(static fn(array $r): array => [200, $page($r, [$entry(1)], null) + ['padding' => str_repeat('x', 131072)]]),
    'whitespace' => $fakeId(static fn(array $r): array => [200, json_encode($page($r, [$entry(1)], null), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]),
    'a duplicate member' => $fakeId(static fn(array $r): array => [200, '{"schema_version":1,"schema_version":1,'
        . substr(json_encode(array_slice($page($r, [$entry(1)], null), 1, null, true), JSON_UNESCAPED_SLASHES), 1)]),
    'an escaped-alias duplicate' => $fakeId(static fn(array $r): array => [200, '{"schema_version":1,"' . chr(92) . 'u0061ud":"milepost-employee-selection",'
        . substr(json_encode(array_slice($page($r, [$entry(1)], null), 1, null, true), JSON_UNESCAPED_SLASHES), 1)]),
    'an unauthenticated 401' => $fakeId($ok, static fn(array $x): array => ['status' => 401, 'body' => '{"schema_version":1,"error":"unauthorized","request_nonce":null}', 'headers' => []] + $x),
    'a signed 503' => $fakeId(static fn(array $r): array => [503, ['schema_version' => 1, 'error' => 'service_unavailable', 'request_nonce' => $r['request_nonce']]]),
    'a signed 409 with another code' => $fakeId(static fn(array $r): array => [409, ['schema_version' => 1, 'error' => 'binding_not_found', 'request_nonce' => $r['request_nonce']]]),
    'an error with a detail field' => $fakeId(static fn(array $r): array => [409, ['schema_version' => 1, 'error' => 'selection_stale', 'request_nonce' => $r['request_nonce'], 'detail' => 'x']]),
] as $name => $transport) {
    attribution_refused(fn() => $fetch($transport), 'employee_selection_unavailable', 503, 'the reader refuses ' . $name);
}
attribution_refused(fn() => $call('resolve', $resolveInput, $fakeId(static fn(array $r): array => [409, ['schema_version' => 1, 'error' => 'selection_stale',
    'request_nonce' => $r['request_nonce']]])), 'employee_selection_stale', 409, 'an authenticated stale/revoked/foreign selection is a stale refusal');
attribution_refused(fn() => $call('list', $listInput, $fakeId(static fn(array $r): array => [404, ['schema_version' => 1, 'error' => 'binding_not_found',
    'request_nonce' => $r['request_nonce']]])), 'employee_selection_refused', 403, 'an ineligible requester or non-SBE customer is refused');

// 5. The closed list page: at most 20, a cursor only after a full page, unique opaque references, bounded labels.
$check = static fn(array $r, string $n): array => mp_cbea_list_page($r, $n, time());
$req = ['request_nonce' => str_repeat('e', 32)];
$worstNames = [str_repeat('"', 190), str_repeat(chr(240) . chr(159) . chr(152) . chr(128), 47) . chr(195) . chr(169), str_repeat(chr(195) . chr(169), 95)];
foreach ($worstNames as $name) attribution_check(mp_cbea_display_name($name) && strlen($name) === 190, 'a worst-case 190-byte label is valid: ' . bin2hex(substr($name, 0, 4)));
foreach (['21 entries' => $page($req, array_map($entry, range(1, 21)), null), 'a cursor after a partial page' => $page($req, [$entry(1)], $token('c')),
    'a duplicate reference' => $page($req, [$entry(1), $entry(1)], null), 'an extra entry key' => $page($req, [$entry(1) + ['member_subject' => 't5u9']], null),
    'a role field' => $page($req, [], null) + ['role' => 'client_admin'], 'a 191-byte label' => $page($req, [['display_name' => str_repeat('a', 191)] + $entry(1)], null),
    'a control character' => $page($req, [['display_name' => 'A' . chr(10) . 'B'] + $entry(1)], null),
    'a bidi override' => $page($req, [['display_name' => 'A' . chr(226) . chr(128) . chr(174) . 'B'] + $entry(1)], null),
    'invalid UTF-8' => $page($req, [['display_name' => 'A' . chr(255)] + $entry(1)], null), 'a padded label' => $page($req, [['display_name' => ' A'] + $entry(1)], null),
    'an empty label' => $page($req, [['display_name' => ''] + $entry(1)], null), 'a malformed reference' => $page($req, [['employee_reference' => 'x.y'] + $entry(1)], null),
    'an over-bound cursor' => $page($req, $twenty, $token('c', 3073)), 'a 301-second listing' => array_replace($page($req, [$entry(1)], null), ['expires_at' => time() + 301]),
    'a future listing' => $page($req, [$entry(1)], null, time() + 10), 'a listing older than 30 s' => $page($req, [$entry(1)], null, time() - 31),
    'the wrong operation' => array_replace($page($req, [$entry(1)], null), ['operation' => 'resolve']),
    'another nonce' => $page(['request_nonce' => str_repeat('f', 32)], [$entry(1)], null),
    'a string time' => array_replace($page($req, [$entry(1)], null), ['issued_at' => (string)time()])] as $name => $bad) {
    attribution_refused(fn() => $check($bad, str_repeat('e', 32)), 'employee_selection_unavailable', 503, 'the page refuses ' . $name);
}
attribution_check($check($page($req, [], null), str_repeat('e', 32))['employees'] === [], 'an empty later page is the end of the roster');

// 6. The closed resolution: this scope, this computer, this reference; no role; the window still open.
$resolveReq = ['request_nonce' => str_repeat('e', 32), 'customer_id' => $uuid, 'identity_tenant' => 'client-example', 'actor_subject' => 't5u1',
    'device_reference' => $device, 'employee_reference' => $reference];
$resolveCheck = static fn(array $r, ?int $now = null): array => mp_cbea_resolution($r, $scope, $resolveInput, str_repeat('e', 32), $now ?? time());
attribution_check($resolveCheck($resolution($resolveReq))['member_subject'] === 't5u9', 'the canonical resolution is accepted');
foreach (['a role field' => $resolution($resolveReq) + ['role' => 'client_staff'], 'another customer' => $resolution($resolveReq, ['customer_id' => '11111111-1111-4111-8111-111111111111']),
    'another identity tenant' => $resolution($resolveReq, ['identity_tenant' => 'client-other']), 'another actor' => $resolution($resolveReq, ['actor_subject' => 't5u2']),
    'another actor version' => $resolution($resolveReq, ['actor_member_version' => '8']), 'another tenant version' => $resolution($resolveReq, ['tenant_version' => '4']),
    'a member of another ID tenant' => $resolution($resolveReq, ['member_subject' => 't6u9']), 'a non-canonical version' => $resolution($resolveReq, ['member_version' => '023']),
    'a numeric version' => $resolution($resolveReq, ['member_version' => 23]), 'another computer' => $resolution($resolveReq, ['device_digest' => hash('sha256', '12:x')]),
    'another reference' => $resolution($resolveReq, ['employee_reference_sha256' => hash('sha256', 'other')]),
    'a window past 30 s' => $resolution($resolveReq, ['expires_at' => time() + 31]),
    'a window past the reference' => $resolution($resolveReq, ['reference_expires_at' => time() + 10, 'expires_at' => time() + 30]),
    'a future resolution' => $resolution($resolveReq, ['issued_at' => time() + 10, 'expires_at' => time() + 40]),
    'another provider' => $resolution($resolveReq, ['provider' => 'other-msp']), 'another nonce' => $resolution($resolveReq, ['request_nonce' => str_repeat('f', 32)]),
    'the list operation' => $resolution($resolveReq, ['operation' => 'list'])] as $name => $bad) {
    attribution_refused(fn() => $resolveCheck($bad), 'employee_selection_unavailable', 503, 'the resolution refuses ' . $name);
}
$at = time();
$late = $resolution($resolveReq, ['issued_at' => $at - 30, 'reference_expires_at' => $at + 100, 'expires_at' => $at]);
attribution_check($resolveCheck($late, $at - 1)['expires_at'] === $at, 'the control: one second earlier the same resolution is still open');
attribution_refused(fn() => $resolveCheck($late, $at), 'employee_selection_stale', 409, 'a resolution whose 30-second window has closed is stale');
$expired = $resolution($resolveReq, ['issued_at' => $at - 10, 'reference_expires_at' => $at, 'expires_at' => $at]);
attribution_refused(fn() => $resolveCheck($expired, $at), 'employee_selection_stale', 409, 'a reference that has expired is stale, never redeemed');

// 7. Envelope bounds with the maximal admissible values and cap-length tokens (no truncation, no widening).
$maxScope = ['provider_slug' => '8west', 'customer_id' => $uuid, 'identity_tenant_slug' => str_repeat('a', 63), 'subject' => 't4294967295u4294967295',
    'session_version' => '18446744073709551615.18446744073709551615', 'role' => 'client_owner'];
$maxDevice = '4294967295:' . str_repeat('f', 64);
$cap = $token('cap', 3072);
$maxFive = ['device_reference' => $maxDevice, 'request_key' => str_repeat('f', 32), 'computer' => 'same_computer',
    'same_as_device_reference' => '4294967294:' . str_repeat('e', 64), 'employee_reference' => $cap];
$envelopes = ['employee_protection_request' => $maxFive, 'employee_protection_status' => $maxFive,
    'employee_protection_choices' => ['device_reference' => $maxDevice, 'cursor' => $cap]];
$expectedSize = ['employee_protection_request' => 3719, 'employee_protection_status' => 3718, 'employee_protection_choices' => 3526];
foreach ($envelopes as $action => $input) {
    foreach ([0, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT] as $flags) {
        $envelope = json_encode(['action' => $action, 'scope' => $maxScope, 'input' => $input], $flags | JSON_THROW_ON_ERROR);
        attribution_check(strlen($envelope) === $expectedSize[$action] && strlen($envelope) <= 4096 && mp_cp_request($envelope)['input'] === $input,
            $action . ': the maximal signed SH/MP request is ' . strlen($envelope) . ' bytes, inside the unchanged 4096 limit');
    }
    $idBody = mp_cbea_id_body($maxScope, $action === 'employee_protection_choices' ? 'list' : 'resolve', $input, str_repeat('f', 32));
    attribution_check(strlen($idBody) <= 8192, $action . ': the MP to ID request is ' . strlen($idBody) . ' bytes, inside ID\'s dedicated 8192');
}
$maxEmployees = [];
for ($i = 0; $i < 20; $i++) $maxEmployees[] = ['display_name' => $worstNames[$i % 3], 'employee_reference' => $token('cap-' . $i, 3072)];
$maxPage = $page(['request_nonce' => str_repeat('f', 32)], $maxEmployees, $token('cursor-cap', 3072));
$idWire = json_encode($maxPage, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
attribution_check(strlen($idWire) <= MP_CBEA_ID_MAX_RESPONSE, 'the maximal ID list response is ' . strlen($idWire) . ' bytes, inside the 131072 transport cap');
$relayed = mp_cbea_list_page($maxPage, str_repeat('f', 32), time());
foreach ([0, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT] as $flags) {
    $portal = json_encode(['contract' => MP_CP_CONTEXT, 'ok' => true, 'result' => $relayed], $flags | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    attribution_check(strlen($portal) <= 131072 && json_decode($portal, true)['result'] === $relayed,
        'the maximal serialized choices response is ' . strlen($portal) . ' bytes, inside the unchanged 131072 limit, every member intact');
}
$receipt = json_encode(['contract' => MP_CP_CONTEXT, 'ok' => true, 'result' => ['reference' => null, 'computer' => 'same_computer', 'state' => 'absent']]);
attribution_check(strlen($receipt) < 200, 'the three-key receipt and absence answers are small and closed');

echo "CUSTOMER BENEFIT EMPLOYEE ATTRIBUTION TESTS PASSED ($checks checks)\n";
