<?php
/**
 * Managed-customer identity/outbox contract. Hermetic: private fixture, SQLite, no network/config.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function throws(callable $callback, string $class): bool
{
    try { $callback(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function (string $root) use ($tempParent, $prefix): void {
    $real = realpath($root);
    if ($real === false || is_link($root) || !str_starts_with(basename($real), $prefix)) return;
    $normalized = str_replace('\\', '/', $real);
    $parent = str_replace('\\', '/', $tempParent);
    if (!str_starts_with($normalized, $parent . '/')) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if (is_link($path) || $entry->isFile()) @unlink($path);
        elseif ($entry->isDir()) @rmdir($path);
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($removeFixture, $fixture): void { $removeFixture($fixture); });

$libDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib';
$configDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create fixture.\n"); exit(2);
}
foreach (['bootstrap.php', 'tenancy.php', 'managed_customer.php', 'suite_managed_provider.php',
    'managed_customer_identity_v2.php', 'managed_customer_identity.php', 'customer_signup.php'] as $file) {
    if (!copy($repoRoot . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib'
        . DIRECTORY_SEPARATOR . $file, $libDir . DIRECTORY_SEPARATOR . $file)) {
        fwrite(STDERR, "Could not copy fixture library.\n"); exit(2);
    }
}
$fixtureConfig = <<<'PHP'
<?php
return [
    'db' => ['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'unused','charset'=>'utf8mb4'],
    'managed_customer_dispatch' => [
        'enabled' => false,
        'tenant_slugs' => [],
        'customer_ids' => [],
        'tenant_wide_slugs' => [],
        'endpoint' => 'https://safeharbor.example.invalid/api/svc/customers.php',
        'hmac_secret' => str_repeat('a', 64),
        'timeout_seconds' => 1,
    ],
];
PHP;
if (file_put_contents($configDir . DIRECTORY_SEPARATOR . 'config.php', $fixtureConfig) !== strlen($fixtureConfig)) {
    fwrite(STDERR, "Could not write fixture config.\n"); exit(2);
}

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($value, $encoding = null) { return strlen((string)$value); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($value, $encoding = null) { return strtolower((string)$value); } }
if (!function_exists('mb_substr')) {
    function mb_substr($value, $start, $length = null, $encoding = null) {
        return substr((string)$value, (int)$start, $length === null ? null : (int)$length);
    }
}

require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer.php';
require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer_identity_v2.php';

$uuids = [];
for ($i = 0; $i < 40; $i++) $uuids[] = mp_managed_customer_uuidv4();
check(count(array_unique($uuids)) === 40, 'UUID generator does not repeat its fixture sample');
check(count(array_filter($uuids, 'mp_managed_customer_uuidv4_valid')) === 40,
    'suite customer ids are lower-case RFC4122 UUIDv4 values');
check(!mp_managed_customer_uuidv4_valid(strtoupper($uuids[0])), 'upper-case UUID is outside the frozen contract');

$customerId = $uuids[0];
$eventId = $uuids[1];
$payload = mp_managed_customer_payload('8west', $customerId, 1, '8 West IT', 'active', $eventId, 1787702400);
check(array_keys($payload) === [
    'schema_version', 'tenant_slug', 'customer_id', 'source_version',
    'display_name', 'status', 'event_id', 'occurred_at',
], 'v1 event has exactly the frozen eight fields in canonical order');
check($payload['schema_version'] === 1 && $payload['tenant_slug'] === '8west'
    && $payload['customer_id'] === $customerId && $payload['source_version'] === 1
    && $payload['display_name'] === '8 West IT' && $payload['status'] === 'active'
    && $payload['event_id'] === $eventId && $payload['occurred_at'] === '2026-08-26T00:00:00Z',
    'v1 event retains strict field types and UTC second precision');
check(mp_managed_customer_event_valid($payload)
    && !mp_managed_customer_event_valid(array_merge($payload, ['extra' => true]))
    && !mp_managed_customer_event_valid(array_merge($payload, ['schema_version' => '1']))
    && !mp_managed_customer_event_valid(array_merge($payload, ['occurred_at' => '2026-02-31T00:00:00Z'])),
    'pre-send validator accepts only exact fields, strict types, and a real UTC timestamp');
check(throws(fn() => mp_managed_customer_payload('8west', $customerId, 0, 'Bad', 'active', $eventId), InvalidArgumentException::class)
    && throws(fn() => mp_managed_customer_payload('8west', $customerId, 1, ' Bad ', 'active', $eventId), InvalidArgumentException::class)
    && throws(fn() => mp_managed_customer_payload('8west', $customerId, 1, "Bad\u{0085}Name", 'active', $eventId), InvalidArgumentException::class)
    && throws(fn() => mp_managed_customer_payload('8west', $customerId, 1, 'Bad', 'deleted', $eventId), InvalidArgumentException::class),
    'payload builder rejects nonpositive version, noncanonical/control name, and unknown status');

$identityPayload = mp_managed_customer_identity_v2_payload(
    $customerId,
    1,
    'Example Customer',
    'active',
    'approved-customer-slug',
    ' Reports@Example.com ',
    null,
    $eventId,
    1609459200
);
check(array_keys($identityPayload) === [
    'schema_version', 'provider_tenant_slug', 'customer_id', 'source_version',
    'display_name', 'status', 'identity_tenant_slug', 'weekly_report_email',
    'owner_invite_email', 'owner_role', 'event_id', 'occurred_at',
], 'dark ID v2 projection has exactly twelve fields in canonical producer order');
check($identityPayload['schema_version'] === 2
    && $identityPayload['provider_tenant_slug'] === '8west'
    && $identityPayload['weekly_report_email'] === 'reports@example.com'
    && $identityPayload['owner_invite_email'] === null
    && $identityPayload['owner_role'] === 'client_owner'
    && $identityPayload['occurred_at'] === '2021-01-01T00:00:00Z',
    'builder normalizes the report address while keeping the optional owner invite absent');
check($identityPayload['owner_invite_email'] !== $identityPayload['weekly_report_email'],
    'builder never infers an owner invite from the weekly report address');
check(mp_managed_customer_identity_v2_payload_valid($identityPayload)
    && mp_managed_customer_identity_v2_payload_valid(array_reverse($identityPayload, true)),
    'validator accepts the exact strict field set independent of input key order');

$identityWithOwner = mp_managed_customer_identity_v2_payload(
    $customerId, 1, 'Example Customer', 'active', 'approved-customer-slug',
    'reports@example.com', ' OWNER@EXAMPLE.COM ', $eventId, 1609459200
);
check($identityWithOwner['owner_invite_email'] === 'owner@example.com'
    && mp_managed_customer_identity_v2_payload_valid($identityWithOwner),
    'an explicitly supplied owner invite is normalized and remains a client_owner request');

$masterPayload = array_replace($identityPayload, [
    'customer_id' => MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID,
]);
$extraIdentityPayload = $identityPayload + ['unexpected' => true];
$missingIdentityPayload = $identityPayload;
unset($missingIdentityPayload['owner_invite_email']);
check(!mp_managed_customer_identity_v2_payload_valid($masterPayload)
    && !mp_managed_customer_identity_v2_payload_valid($extraIdentityPayload)
    && !mp_managed_customer_identity_v2_payload_valid($missingIdentityPayload),
    'validator blocks the master customer and refuses added or missing fields');
check(!mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['schema_version' => '2']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['provider_tenant_slug' => 'Other!']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['identity_tenant_slug' => '8west']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['owner_role' => 'msp_owner']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['weekly_report_email' => 'Reports@example.com']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityWithOwner, ['owner_invite_email' => ' Owner@example.com ']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['display_name' => "Bad\xC3\x28"]))
    && !mp_managed_customer_identity_v2_payload_valid(
        array_replace($identityPayload, ['occurred_at' => '2026-02-31T00:00:00Z'])
    )
    && !mp_managed_customer_identity_v2_payload_valid(
        array_replace($identityPayload, ['occurred_at' => '2021-01-01T00:05:01Z']),
        1609459200
    ),
    'validator refuses coerced/provider fields, provider/customer slug collisions, elevated roles, bad text/email, and unsafe timestamps');
check(mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['provider_tenant_slug' => 'other']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($identityPayload, ['provider_tenant_slug' => 'other', 'identity_tenant_slug' => 'other'])),
    'strict external provider payloads remain valid while equal provider/client slugs refuse');
$allReservedIdentitySlugsBlocked = true;
foreach (MP_MANAGED_CUSTOMER_IDENTITY_V2_RESERVED_SLUGS as $reservedIdentitySlug) {
    if (!throws(fn() => mp_managed_customer_identity_v2_payload(
        $customerId, 1, 'Reserved', 'active', $reservedIdentitySlug,
        'reports@example.com', null, $eventId
    ), InvalidArgumentException::class)) {
        $allReservedIdentitySlugsBlocked = false;
        break;
    }
}
check(throws(fn() => mp_managed_customer_identity_v2_payload(
        MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID, 1, 'Master', 'active',
        'master-customer', 'reports@example.com', null, $eventId
    ), InvalidArgumentException::class)
    && $allReservedIdentitySlugsBlocked
    && throws(fn() => mp_managed_customer_identity_v2_payload(
        $customerId, 1, 'Bad Shape', 'active', 'a',
        'reports@example.com', null, $eventId
    ), InvalidArgumentException::class),
    'builder hard-blocks the master UUID and every ID-reserved or malformed identity slug');
check(throws(fn() => mp_managed_customer_identity_v2_payload(
        $customerId, 1, 'Bad Email', 'active', 'approved-customer-slug',
        'not-an-email', null, $eventId
    ), InvalidArgumentException::class)
    && throws(fn() => mp_managed_customer_identity_v2_payload(
        $customerId, 1, 'Bad Invite', 'active', 'approved-customer-slug',
        'reports@example.com', 'not-an-email', $eventId
    ), InvalidArgumentException::class)
    && throws(fn() => mp_managed_customer_identity_v2_payload(
        $customerId, 0, 'Bad Version', 'active', 'approved-customer-slug',
        'reports@example.com', null, $eventId
    ), InvalidArgumentException::class),
    'builder refuses invalid report/invite addresses and nonpositive source versions');
check(MP_MANAGED_CUSTOMER_SCHEMA_VERSION === 1
    && array_keys($payload) === [
        'schema_version', 'tenant_slug', 'customer_id', 'source_version',
        'display_name', 'status', 'event_id', 'occurred_at',
    ] && mp_managed_customer_event_valid($payload),
    'the established Safeharbor v1 schema and validator remain unchanged');

$identityContractV2 = (string)file_get_contents(
    $repoRoot . '/docs/MANAGED_CUSTOMER_IDENTITY_CONTRACT_V2.md'
);
$frozenOnboardingStart = strpos($identityContractV2, '## Frozen onboarding facts after version 1');
$failureBehaviorStart = strpos($identityContractV2, '## Failure behavior');
$frozenOnboardingSection = is_int($frozenOnboardingStart) && is_int($failureBehaviorStart)
    && $failureBehaviorStart > $frozenOnboardingStart
    ? substr($identityContractV2, $frozenOnboardingStart, $failureBehaviorStart - $frozenOnboardingStart)
    : '';
$identityContractV2Text = preg_replace('/\s+/', ' ', $identityContractV2) ?? '';
$frozenOnboardingText = preg_replace('/\s+/', ' ', $frozenOnboardingSection) ?? '';
check(str_contains(
        $identityContractV2Text,
        '**State (2026-08-29): source-only dark transactional producer and delivery worker; not merged, migrated, deployed, scheduled, configured, or active.**'
    )
    && str_contains($identityContractV2Text, 'parked with the switch off')
    && str_contains($identityContractV2Text, 'no customer on its list')
    && str_contains($identityContractV2Text, 'no key installed')
    && str_contains($identityContractV2Text, 'no schedule')
    && str_contains($frozenOnboardingText, 'Every event with `source_version` greater than `1`')
    && str_contains($frozenOnboardingText, '`identity_tenant_slug`')
    && str_contains($frozenOnboardingText, '`weekly_report_email`')
    && str_contains($frozenOnboardingText, '`owner_invite_email`')
    && str_contains($frozenOnboardingText, '`owner_role`')
    && str_contains($frozenOnboardingText, 'must fail closed')
    && str_contains($frozenOnboardingText, 'does not automatically disable a Safeharbor-owned report schedule'),
    'dark v2 docs freeze the four onboarding facts after v1 without activating delivery');

$body = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
$signature = mp_managed_customer_sign_request($body, 'fixture-secret', 1787702400);
$expectedSignature = hash_hmac(
    'sha256',
    "safeharbor-suite-customer-sync-v1\n1787702400\n" . $body,
    'fixture-secret'
);
check($signature === ['timestamp' => '1787702400', 'signature' => $expectedSignature],
    'HMAC is domain-separated and covers timestamp plus exact raw bytes');
check(mp_managed_customer_backoff_seconds(1) === 60
    && mp_managed_customer_backoff_seconds(2) === 300
    && mp_managed_customer_backoff_seconds(3) === 900
    && mp_managed_customer_backoff_seconds(4) === 3600
    && mp_managed_customer_backoff_seconds(9) === 3600,
    'retry schedule is 1m, 5m, 15m, then 1h');

$receipt = json_encode([
    'ok' => true,
    'event_id' => $eventId,
    'customer_id' => $customerId,
    'source_version' => 1,
    'status' => 'active',
], JSON_UNESCAPED_SLASHES);
check(is_string($receipt) && mp_managed_customer_validate_response($receipt, 200, $payload) === null,
    'exact value-matching HTTP 200 receipt is terminal success');
$extraReceipt = json_encode(array_merge(json_decode((string)$receipt, true), ['extra' => true]));
$wrongReceipt = json_encode(array_merge(json_decode((string)$receipt, true), ['event_id' => $uuids[2]]));
$stringVersionReceipt = json_encode(array_merge(json_decode((string)$receipt, true), ['source_version' => '1']));
check(mp_managed_customer_validate_response((string)$extraReceipt, 200, $payload) === 'invalid_response'
    && mp_managed_customer_validate_response((string)$wrongReceipt, 200, $payload) === 'invalid_response'
    && mp_managed_customer_validate_response((string)$stringVersionReceipt, 200, $payload) === 'invalid_response'
    && mp_managed_customer_validate_response((string)$receipt, 201, $payload) === 'http_201',
    'extra, mismatched, coerced, and broad-2xx receipts are retryable failures');

check(mp_managed_customer_dispatch_enabled() === false, 'dispatcher is default-off in the fixture');
check(mp_managed_customer_dispatch_allowlists() === [
    'tenant_slugs'=>[], 'customer_ids'=>[], 'tenant_wide_slugs'=>[],
],
    'missing/empty sender allowlists are an exact valid send-nothing state');
$CONFIG['managed_customer_dispatch']['enabled'] = true;
check(mp_managed_customer_dispatch_enabled() === true, 'dispatcher requires literal true to enable');
$CONFIG['managed_customer_dispatch']['enabled'] = 'true';
check(mp_managed_customer_dispatch_enabled() === false, 'truthy strings cannot enable delivery');
$CONFIG['managed_customer_dispatch']['enabled'] = true;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$customerId];
check(mp_managed_customer_dispatch_allowlists() === [
    'tenant_slugs'=>['8west'], 'customer_ids'=>[$customerId], 'tenant_wide_slugs'=>[],
], 'canonical exact tenant and customer sender allowlists are accepted');
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = ['8west'];
$wideLists = mp_managed_customer_dispatch_allowlists_required();
check(mp_managed_customer_dispatch_route($wideLists, '8west', $customerId) === 'customer'
    && mp_managed_customer_dispatch_route($wideLists, '8west', $uuids[2]) === 'tenant_wide'
    && mp_managed_customer_dispatch_route($wideLists, 'other', $uuids[2]) === null,
    'exact UUID takes precedence while tenant-wide scope cannot escape its exact tenant');
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
check(mp_managed_customer_dispatch_transport() === [
    'endpoint'=>'https://safeharbor.example.invalid/api/svc/customers.php',
    'hmac_secret'=>str_repeat('a', 64),
    'timeout_seconds'=>1,
], 'transport config requires the dedicated exact HTTPS receiver shape');
$CONFIG['managed_customer_dispatch']['timeout_seconds'] = '1';
check(mp_managed_customer_dispatch_transport() === null,
    'transport timeout type is strict rather than truthy/coerced');
$CONFIG['managed_customer_dispatch']['timeout_seconds'] = 1;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west', '8west'];
check(mp_managed_customer_dispatch_allowlists() === null,
    'duplicate sender tenants invalidate the entire configuration');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [strtoupper($customerId)];
check(mp_managed_customer_dispatch_allowlists() === null,
    'noncanonical customer ids invalidate rather than normalize the allowlist');
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = ['other'];
check(mp_managed_customer_dispatch_allowlists() === null,
    'tenant-wide routes must be an exact subset of the primary tenant allowlist');
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = ['8west', '8west'];
check(mp_managed_customer_dispatch_allowlists() === null,
    'duplicate tenant-wide routes invalidate the whole configuration');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = [];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, status TEXT NOT NULL)");
$pdo->exec("CREATE TABLE clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, name TEXT NOT NULL, notes TEXT,
    suite_customer_id TEXT NULL UNIQUE, suite_customer_version INTEGER NOT NULL DEFAULT 0)");
$pdo->exec("CREATE TABLE agents (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER)");
$pdo->exec("CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, is_active INTEGER NOT NULL DEFAULT 1, expires_at TEXT)");
$pdo->exec("CREATE TABLE managed_customer_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE, source_version INTEGER NOT NULL, status TEXT NOT NULL,
    payload_json TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 10,
    last_error TEXT NOT NULL DEFAULT '', last_http_status INTEGER NULL, next_attempt_at TEXT NOT NULL,
    delivered_at TEXT NULL, dead_lettered_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(suite_customer_id, source_version))");
$pdo->exec("INSERT INTO tenants (id,slug,status) VALUES (1,'8west','active'),(2,'other','active')");
tenant_bind(1);

$clientId = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, '8 West IT', 'test company'));
$client = $pdo->query("SELECT * FROM clients WHERE id = $clientId")->fetch();
$active = $pdo->query("SELECT * FROM managed_customer_outbox WHERE tenant_id=1 ORDER BY id")->fetch();
$activePayload = json_decode((string)$active['payload_json'], true);
check(is_array($client) && mp_managed_customer_uuidv4_valid((string)$client['suite_customer_id'])
    && (int)$client['suite_customer_version'] === 1, 'ordinary creation stores one stable suite customer id at version 1');
check(is_array($activePayload) && $activePayload['customer_id'] === $client['suite_customer_id']
    && $activePayload['display_name'] === '8 West IT' && $activePayload['status'] === 'active'
    && $activePayload['source_version'] === 1, 'ordinary creation freezes its matching active v1 event atomically');

$beforeReserved = (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn();
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo, 1, MP_HOUSE_RECLAIM_CLIENT_NAME, MP_HOUSE_RECLAIM_CLIENT_NOTE
        )),
    TenantLifecycleInvalid::class
) && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === $beforeReserved,
    'ordinary helper refuses the reserved reclaim name without an event');

$reservedInsert = $pdo->prepare('INSERT INTO clients (tenant_id,name,notes) VALUES (?,?,?)');
$reservedInsert->execute([1, MP_HOUSE_RECLAIM_CLIENT_NAME, MP_HOUSE_RECLAIM_CLIENT_NOTE]);
$reservedId = (int)$pdo->lastInsertId();
$reservedResult = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $reservedId));
check($reservedResult['ok'] === false
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$reservedId")->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === $beforeReserved,
    'reserved reclaim client remains byte-for-byte outside managed-customer lifecycle');

$blockedId = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, 'Blocked Client'));
$pdo->exec("INSERT INTO agents (client_id) VALUES ($blockedId)");
$pdo->exec("INSERT INTO enrollment_keys (client_id) VALUES ($blockedId)");
$beforeBlockedDelete = (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn();
$blockedResult = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $blockedId));
check($blockedResult['ok'] === false
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$blockedId")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$blockedId")->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === $beforeBlockedDelete,
    'assigned-computer guard leaves client and keys unchanged and emits no inactive event');

// Additive Android ownership must block deletion before any key or lifecycle mutation.
foreach (['android_enterprise_mappings', 'android_devices'] as $androidTable) {
    $pdo->exec("CREATE TABLE $androidTable (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, client_id INTEGER NOT NULL)");
    $androidClientId = mp_active_tenant_write($pdo, 1,
        fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Android owner'));
    $pdo->exec("INSERT INTO $androidTable (id,tenant_id,client_id) VALUES (1,1,$androidClientId)");
    $pdo->exec("INSERT INTO enrollment_keys (client_id) VALUES ($androidClientId)");
    $androidBefore = $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll();
    $androidResult = mp_active_tenant_write($pdo, 1,
        fn(PDO $tx): array => mp_managed_customer_delete_client($tx, 1, $androidClientId));
    check(!$androidResult['ok'] && str_contains($androidResult['error'], 'Android')
        && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$androidClientId")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$androidClientId")->fetchColumn() === 1
        && $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll() === $androidBefore,
        "$androidTable ownership refuses deletion with a readable explanation and no mutations");
}

$pdo->exec("INSERT INTO enrollment_keys(client_id,is_active,expires_at) VALUES
    ($clientId,1,NULL),($clientId,0,NULL),($clientId,1,'2020-01-01 00:00:00')");
$pdo->exec("INSERT INTO clients(tenant_id,name) VALUES(2,'Foreign key owner')");
$foreignClientId=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO enrollment_keys(client_id) VALUES($foreignClientId)");
$untouchedKeys=$pdo->query("SELECT * FROM enrollment_keys WHERE client_id!=$clientId ORDER BY id")->fetchAll();
$foreignDelete=mp_active_tenant_write($pdo,1,
    fn(PDO $tx):array=>mp_managed_customer_delete_client($tx,1,$foreignClientId));
check(!$foreignDelete['ok'],'foreign client cannot be deleted through key cleanup');

$deleteResult = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $clientId));
$history = $pdo->query("SELECT suite_customer_id,source_version,status,payload_json
    FROM managed_customer_outbox WHERE suite_customer_id=" . $pdo->quote((string)$client['suite_customer_id'])
    . ' ORDER BY source_version')->fetchAll();
check($deleteResult['ok'] === true && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$clientId")->fetchColumn() === 0,
    'ordinary deletion removes the local client only after its event is frozen');
check((int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$clientId")->fetchColumn()===0
    && $pdo->query('SELECT * FROM enrollment_keys ORDER BY id')->fetchAll()===$untouchedKeys,
    'active, disabled and expired setup keys are removed; other client and tenant keys are unchanged');
check(count($history) === 2 && (int)$history[0]['source_version'] === 1 && $history[0]['status'] === 'active'
    && (int)$history[1]['source_version'] === 2 && $history[1]['status'] === 'inactive'
    && $history[0]['suite_customer_id'] === $history[1]['suite_customer_id'],
    'deleted customer keeps active/inactive version history under one stable id');

$pdo->exec("INSERT INTO clients (tenant_id,name,notes) VALUES (1,'Legacy Client','before migration')");
$legacyId = (int)$pdo->lastInsertId();
$legacyResult = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $legacyId));
$legacyEvents = $pdo->query("SELECT suite_customer_id,source_version,status FROM managed_customer_outbox
    WHERE payload_json LIKE '%Legacy Client%' ORDER BY id")->fetchAll();
check($legacyResult['ok'] === true && count($legacyEvents) === 2
    && mp_managed_customer_uuidv4_valid((string)$legacyEvents[0]['suite_customer_id'])
    && $legacyEvents[0]['suite_customer_id'] === $legacyEvents[1]['suite_customer_id']
    && (int)$legacyEvents[0]['source_version'] === 1 && $legacyEvents[0]['status'] === 'active'
    && (int)$legacyEvents[1]['source_version'] === 2 && $legacyEvents[1]['status'] === 'inactive',
    'pre-migration client deletion adopts active v1 before emitting inactive v2');

$pdo->exec("INSERT INTO clients (tenant_id,name,notes) VALUES (1,'Legacy Active','preserve me')");
$legacyActiveId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO agents (client_id) VALUES ($legacyActiveId)");
$pdo->exec("INSERT INTO enrollment_keys (client_id) VALUES ($legacyActiveId)");
$activeAdoption = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
        $transactionPdo, 1, $legacyActiveId, 'Legacy Active'
    ));
$legacyActive = $pdo->query("SELECT * FROM clients WHERE id=$legacyActiveId")->fetch();
$legacyActiveEvents = $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote((string)$activeAdoption['customer_id']) . ' ORDER BY source_version')->fetchAll();
check($activeAdoption['adopted'] === true && is_array($legacyActive)
    && $legacyActive['name'] === 'Legacy Active' && $legacyActive['notes'] === 'preserve me'
    && (int)$pdo->query("SELECT COUNT(*) FROM agents WHERE client_id=$legacyActiveId")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$legacyActiveId")->fetchColumn() === 1
    && count($legacyActiveEvents) === 1 && $legacyActiveEvents[0]['status'] === 'active',
    'active-only adoption preserves the client, notes, devices, and keys while freezing active v1');
$beforeAdoptRetry = (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn();
$adoptRetry = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
        $transactionPdo, 1, $legacyActiveId, 'Legacy Active'
    ));
check($adoptRetry['adopted'] === false && $adoptRetry['event_id'] === null
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === $beforeAdoptRetry,
    'exact active-adoption retry is idempotent and emits no duplicate event');
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
            $transactionPdo, 1, $reservedId, MP_HOUSE_RECLAIM_CLIENT_NAME
        )),
    TenantLifecycleInvalid::class
), 'active-only adoption refuses the reserved reclaim row');
$pdo->exec("INSERT INTO clients (tenant_id,name,notes) VALUES (2,'Other Tenant Legacy','outside scope')");
$otherTenantClientId = (int)$pdo->lastInsertId();
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
            $transactionPdo, 1, $otherTenantClientId, 'Other Tenant Legacy'
        )),
    TenantLifecycleInvalid::class
) && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$otherTenantClientId AND suite_customer_id IS NULL")
        ->fetchColumn() === 1,
    'active-only adoption cannot resolve a client through another tenant scope');

$renamed = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
        $transactionPdo, 1, $legacyActiveId, 'Legacy Active', 1, 'Legacy Renamed'
    ));
$renameHistory = $pdo->query('SELECT source_version,status,payload_json FROM managed_customer_outbox
    WHERE suite_customer_id=' . $pdo->quote((string)$activeAdoption['customer_id'])
    . ' ORDER BY source_version')->fetchAll();
$renamePayload = json_decode((string)$renameHistory[1]['payload_json'], true);
check($renamed['renamed'] === true && $renamed['source_version'] === 2
    && $renamed['customer_id'] === $activeAdoption['customer_id']
    && count($renameHistory) === 2 && $renameHistory[1]['status'] === 'active'
    && ($renamePayload['display_name'] ?? null) === 'Legacy Renamed'
    && (int)$pdo->query("SELECT suite_customer_version FROM clients WHERE id=$legacyActiveId")->fetchColumn() === 2,
    'rename preserves the stable UUID and atomically emits the next active version');
$beforeRenameNoop = (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn();
$renameNoop = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
        $transactionPdo, 1, $legacyActiveId, 'Legacy Renamed', 2, 'Legacy Renamed'
    ));
check($renameNoop['renamed'] === false && $renameNoop['event_id'] === null
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === $beforeRenameNoop,
    'exact rename no-op does not advance version or emit an event');
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
            $transactionPdo, 1, $legacyActiveId, 'Legacy Active', 1, 'Wrong Precondition'
        )),
    TenantLifecycleInvalid::class
) && throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
            $transactionPdo, 1, $legacyActiveId, 'Legacy Renamed', 2, MP_HOUSE_RECLAIM_CLIENT_NAME
        )),
    TenantLifecycleInvalid::class
) && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === $beforeRenameNoop,
    'rename refuses stale expectations and the reserved name without an event');
$inconsistentInsert = $pdo->prepare('INSERT INTO clients
    (tenant_id,name,notes,suite_customer_id,suite_customer_version) VALUES (?,?,?,?,?)');
$inconsistentInsert->execute([1, 'Missing History', '', $uuids[5], 1]);
$missingHistoryId = (int)$pdo->lastInsertId();
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
            $transactionPdo, 1, $missingHistoryId, 'Missing History'
        )),
    TenantLifecycleInvalid::class
), 'stable-row retry refuses a missing or noncontiguous frozen-event sequence');
$pdo->exec("DELETE FROM agents WHERE client_id=$legacyActiveId");
$pdo->exec("DELETE FROM enrollment_keys WHERE client_id=$legacyActiveId");

// Isolate delivery ordering: tenant-wide delivery must prove active v1 before rename/inactive.
$pdo->exec('DELETE FROM agents');
$pdo->exec('DELETE FROM clients WHERE name <> ' . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NAME));
$pdo->exec('DELETE FROM managed_customer_outbox');
$orderedId = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, 'Ordered Customer'));
mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
        $transactionPdo, 1, $orderedId, 'Ordered Customer', 1, 'Ordered Customer Renamed'
    ));
mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $orderedId));
$orderedCustomerId = (string)$pdo->query(
    'SELECT suite_customer_id FROM managed_customer_outbox ORDER BY id ASC LIMIT 1'
)->fetchColumn();
$senderCalls = 0;
$mustNotSend = static function (string $rawBody, ?string &$error, ?int &$status) use (&$senderCalls): bool {
    $senderCalls++;
    return true;
};
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = [];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$orderedCustomerId];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$tenantDark = mp_managed_customer_dispatch_due($pdo, 10, $mustNotSend);
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$uuids[3]];
$customerDark = mp_managed_customer_dispatch_due($pdo, 10, $mustNotSend);
$attemptsBeforeMalformed = (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn();
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$orderedCustomerId, $orderedCustomerId];
$malformedRefused = throws(
    fn() => mp_managed_customer_dispatch_due($pdo, 10, $mustNotSend),
    TenantLifecycleInvalid::class
);
check($tenantDark === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $customerDark === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $malformedRefused && $senderCalls === 0
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === $attemptsBeforeMalformed,
    'default-empty, unapproved, and malformed sender routes leave outbox attempts untouched');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = ['8west'];
$sentPayloads = [];
$success = static function (string $rawBody, ?string &$error, ?int &$status) use (&$sentPayloads): bool {
    $sentPayloads[] = json_decode($rawBody, true);
    $status = 200;
    return true;
};
$firstDrain = mp_managed_customer_dispatch_due($pdo, 10, $success);
$secondDrain = mp_managed_customer_dispatch_due($pdo, 10, $success);
$thirdDrain = mp_managed_customer_dispatch_due($pdo, 10, $success);
$fourthDrain = mp_managed_customer_dispatch_due($pdo, 10, $success);
check($firstDrain === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && $secondDrain === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && $thirdDrain === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && $fourthDrain === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && array_column($sentPayloads, 'source_version') === [1, 2, 3]
    && array_column($sentPayloads, 'status') === ['active', 'active', 'inactive']
    && ($sentPayloads[1]['display_name'] ?? null) === 'Ordered Customer Renamed',
    'tenant-wide route proves and delivers active v1, rename v2, then inactive v3 in order');
$deliveredActive = $pdo->query("SELECT * FROM managed_customer_outbox WHERE status='active' LIMIT 1")->fetch();
$replayedPayloads = [];
$replayHeldTenantTransaction = false;
$replaySender = static function (string $rawBody, ?string &$error, ?int &$status) use (
    &$replayedPayloads,
    &$replayHeldTenantTransaction,
    $pdo
): bool {
    $replayedPayloads[] = $rawBody;
    $replayHeldTenantTransaction = $pdo->inTransaction();
    $status = 200;
    return true;
};
$replaySnapshot = serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll());
$tenantWideReplayRefused = throws(
    fn() => mp_managed_customer_replay_delivered(
        $pdo,
        1,
        (string)$deliveredActive['event_id'],
        $orderedCustomerId,
        1,
        'Ordered Customer',
        'active',
        $replaySender
    ),
    TenantLifecycleInvalid::class
);
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$orderedCustomerId];
$replay = mp_managed_customer_replay_delivered(
    $pdo,
    1,
    (string)$deliveredActive['event_id'],
    $orderedCustomerId,
    1,
    'Ordered Customer',
    'active',
    $replaySender
);
check($tenantWideReplayRefused && $replay['sent'] === true && $replayHeldTenantTransaction
    && count($replayedPayloads) === 1
    && $replayedPayloads[0] === $deliveredActive['payload_json']
    && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $replaySnapshot,
    'tenant-wide mode cannot broaden replay; exact UUID replay holds the lock and changes no outbox column');
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$uuids[4]];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
check(throws(
    fn() => mp_managed_customer_replay_delivered(
        $pdo,
        1,
        (string)$deliveredActive['event_id'],
        $orderedCustomerId,
        1,
        'Ordered Customer',
        'active',
        $replaySender
    ),
    TenantLifecycleInvalid::class
) && count($replayedPayloads) === 1
    && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $replaySnapshot,
    'replay refuses a route removed from either allowlist without sending or mutating state');

$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = ['8west'];
$insertFrozen = $pdo->prepare('INSERT INTO managed_customer_outbox
    (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,delivered_at)
    VALUES (?,?,?,?,?,?,?,?)');
$lineageSenderCalls = 0;
$lineageSentPayloads = [];
$lineageSender = static function (string $rawBody, ?string &$error, ?int &$status) use (
    &$lineageSenderCalls,
    &$lineageSentPayloads
): bool {
    $lineageSenderCalls++;
    $lineageSentPayloads[] = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    $status = 200;
    return true;
};

$pdo->exec('DELETE FROM managed_customer_outbox');
$skippedCustomerId = mp_managed_customer_uuidv4();
$skippedEventId = mp_managed_customer_uuidv4();
$insertFrozen->execute([
    1, $skippedCustomerId, $skippedEventId, 2, 'active',
    json_encode(mp_managed_customer_payload(
        '8west', $skippedCustomerId, 2, 'Skipped Version', 'active', $skippedEventId, 1787875200
    ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    '2000-01-01 00:00:00', null,
]);
$skippedRefused = throws(
    fn() => mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
    TenantLifecycleInvalid::class
);

$pdo->exec('DELETE FROM managed_customer_outbox');
$malformedCustomerId = mp_managed_customer_uuidv4();
$malformedEventId = mp_managed_customer_uuidv4();
$malformedPayload = mp_managed_customer_payload(
    '8west', $malformedCustomerId, 1, 'Malformed Lineage', 'active', $malformedEventId, 1787875200
);
$malformedPayload['tenant_slug'] = 'other';
$insertFrozen->execute([
    1, $malformedCustomerId, $malformedEventId, 1, 'active',
    json_encode($malformedPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    '2000-01-01 00:00:00', null,
]);
$malformedLineageRefused = throws(
    fn() => mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
    TenantLifecycleInvalid::class
);

$pdo->exec('DELETE FROM managed_customer_outbox');
$inactiveFirstCustomerId = mp_managed_customer_uuidv4();
$inactiveFirstEventId = mp_managed_customer_uuidv4();
$insertFrozen->execute([
    1, $inactiveFirstCustomerId, $inactiveFirstEventId, 1, 'inactive',
    json_encode(mp_managed_customer_payload(
        '8west', $inactiveFirstCustomerId, 1, 'Inactive First', 'inactive', $inactiveFirstEventId, 1787875200
    ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    '2000-01-01 00:00:00', null,
]);
$inactiveFirstRefused = throws(
    fn() => mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
    TenantLifecycleInvalid::class
);

$pdo->exec('DELETE FROM managed_customer_outbox');
$blockedCustomerId = mp_managed_customer_uuidv4();
$blockedFirstEventId = mp_managed_customer_uuidv4();
$insertFrozen->execute([
    1, $blockedCustomerId, $blockedFirstEventId, 1, 'active',
    json_encode(mp_managed_customer_payload(
        '8west', $blockedCustomerId, 1, 'Blocked Lineage', 'active', $blockedFirstEventId, 1787875200
    ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    '2000-01-01 00:00:00', null,
]);
$pdo->exec("UPDATE managed_customer_outbox SET dead_lettered_at='2026-08-27 00:00:01'
    WHERE suite_customer_id=" . $pdo->quote($blockedCustomerId));
$blockedSecondEventId = mp_managed_customer_uuidv4();
$insertFrozen->execute([
    1, $blockedCustomerId, $blockedSecondEventId, 2, 'active',
    json_encode(mp_managed_customer_payload(
        '8west', $blockedCustomerId, 2, 'Blocked Lineage', 'active', $blockedSecondEventId, 1787875201
    ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    '2000-01-01 00:00:00', null,
]);
$undeliveredPredecessorBlocked = mp_managed_customer_dispatch_due($pdo, 10, $lineageSender);

$pdo->exec('DELETE FROM managed_customer_outbox');
$reactivatedCustomerId = mp_managed_customer_uuidv4();
$reactivatedRows = [
    [1, 'active', 'Before Inactive', '2026-08-27 00:00:01'],
    [2, 'inactive', 'Before Inactive', '2026-08-27 00:00:02'],
    [3, 'active', 'Reactivated Customer', null],
    [4, 'active', 'Reactivated Customer Renamed', null],
    [5, 'inactive', 'Reactivated Customer Renamed', null],
];
foreach ($reactivatedRows as [$version, $status, $name, $deliveredAt]) {
    $reactivatedEventId = mp_managed_customer_uuidv4();
    $insertFrozen->execute([
        1, $reactivatedCustomerId, $reactivatedEventId, $version, $status,
        json_encode(mp_managed_customer_payload(
            '8west', $reactivatedCustomerId, $version, $name, $status, $reactivatedEventId,
            1787875200 + $version
        ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        '2000-01-01 00:00:00', $deliveredAt,
    ]);
}
$reactivationResults = [
    mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
    mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
    mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
    mp_managed_customer_dispatch_due($pdo, 10, $lineageSender),
];
check($skippedRefused && $malformedLineageRefused && $inactiveFirstRefused
    && $undeliveredPredecessorBlocked === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && array_slice($reactivationResults, 0, 3) === array_fill(
        0, 3, ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    )
    && $reactivationResults[3] === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $lineageSenderCalls === 3
    && array_column($lineageSentPayloads, 'source_version') === [3, 4, 5]
    && array_column($lineageSentPayloads, 'status') === ['active', 'active', 'inactive']
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === 0,
    'tenant-wide dispatch rejects unproven history but permits ordered reactivation and later lifecycle rows');

// A former UUID canary can finish an actual deletion using its own delivered history.
$pdo->exec('DELETE FROM managed_customer_outbox');
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$canaryId = mp_active_tenant_write($pdo, 1, fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Former Canary'));
$canaryCustomer = $pdo->query("SELECT suite_customer_id FROM clients WHERE id=$canaryId")->fetchColumn();
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$canaryCustomer];
$sentPayloads = [];
$oneSent = ['due'=>1, 'sent'=>1, 'failed'=>0, 'dead'=>0];
$noneSent = ['due'=>0, 'sent'=>0, 'failed'=>0, 'dead'=>0];
$canaryBirth = mp_managed_customer_dispatch_due($pdo, 10, $success);
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_delete_client($tx, 1, $canaryId));
check($canaryBirth === $oneSent && mp_managed_customer_dispatch_due($pdo, 10, $success) === $oneSent
    && array_column($sentPayloads, 'source_version') === [1, 2]
    && array_column($sentPayloads, 'status') === ['active', 'inactive']
    && array_column($sentPayloads, 'customer_id') === [$canaryCustomer, $canaryCustomer]
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE delivered_at IS NOT NULL')->fetchColumn() === 2,
    'a delivered UUID canary routes its later deletion after the customer allowlist is emptied');

$frozenRow = static function (string $customer, int $version, string $status, bool $delivered = false, int $tenant = 1)
    use ($insertFrozen, $pdo): int {
    $event = mp_managed_customer_payload($tenant === 1 ? '8west' : 'other', $customer, $version,
        'Prior Delivery', $status, mp_managed_customer_uuidv4());
    $insertFrozen->execute([$tenant, $customer, $event['event_id'], $version, $status,
        json_encode($event, JSON_THROW_ON_ERROR), '2000-01-01 00:00:00', $delivered ? '2000-01-01 00:00:00' : null]);
    return (int)$pdo->lastInsertId();
};
$pdo->exec('DELETE FROM managed_customer_outbox');
$never = mp_managed_customer_uuidv4();
$neverV1 = $frozenRow($never, 1, 'active');
$neverV2 = $frozenRow($never, 2, 'inactive');
$rename = mp_managed_customer_uuidv4();
$frozenRow($rename, 1, 'active', true);
$frozenRow($rename, 2, 'active');
$frozenRow($rename, 3, 'inactive');
$foreign = mp_managed_customer_uuidv4();
$frozenRow($foreign, 1, 'active', true, 2);
$foreignInactive = $frozenRow($foreign, 2, 'inactive');
$sentPayloads = [];
check(mp_managed_customer_dispatch_due($pdo, 10, $success) === $noneSent && $sentPayloads === []
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === 0,
    'pending birth, pending rename and a receipt from a different tenant cannot route an inactive successor');

$badHistory = mp_managed_customer_uuidv4();
$both = $frozenRow($badHistory, 1, 'active', true);
$pdo->exec("UPDATE managed_customer_outbox SET dead_lettered_at=CURRENT_TIMESTAMP WHERE id=$both");
$badInactive = $frozenRow($badHistory, 2, 'inactive');
$gap = mp_managed_customer_uuidv4();
$frozenRow($gap, 2, 'active', true);
$gapInactive = $frozenRow($gap, 3, 'inactive');
$priorProof = static fn(int $id): bool => mp_active_tenant_write($pdo, 1, static fn(PDO $tx): bool =>
    mp_managed_customer_prior_delivery_locked($tx, 1,
        $tx->query("SELECT * FROM managed_customer_outbox WHERE id=$id")->fetch()));
check(!$priorProof($badInactive) && !$priorProof($gapInactive)
    && mp_managed_customer_dispatch_due($pdo, 10, $success) === $noneSent && $sentPayloads === [],
    'a delivered and dead-lettered predecessor or a version gap stays unrouted without aborting the drain');

$valid = mp_managed_customer_uuidv4();
$frozenRow($valid, 1, 'active', true);
$validInactive = $frozenRow($valid, 2, 'inactive');
$CONFIG['managed_customer_dispatch']['enabled'] = false;
check(mp_managed_customer_dispatch_due($pdo, 10, $success) === $noneSent && $sentPayloads === [],
    'prior delivery honors the disabled master');
$CONFIG['managed_customer_dispatch']['enabled'] = true;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west', '8west'];
check(throws(fn() => mp_managed_customer_dispatch_due($pdo, 10, $success), TenantLifecycleInvalid::class),
    'prior delivery still refuses malformed allowlists');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = [];
$pdo->exec('CREATE TABLE business_customer_signups (tenant_id INTEGER, suite_customer_id TEXT)');
$withoutTenant = mp_managed_customer_dispatch_due($pdo, 10, $success);
$CONFIG['customer_signup']['enabled'] = true;
check($withoutTenant === $noneSent && mp_managed_customer_dispatch_due($pdo, 10, $success) === $noneSent
    && $sentPayloads === [] && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === 0,
    'even with house signup enabled a prior receipt cannot admit a provider outside the primary allowlist');
$CONFIG['customer_signup']['enabled'] = false;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];

$noHolds = ['stranded'=>0, 'never_delivered'=>0, 'dead'=>0];
check(MP_MANAGED_CUSTOMER_HELD_GRACE_SECONDS === 900 && mp_managed_customer_held_summary($pdo) === $noHolds,
    'fresh inactive events stay inside the fifteen-minute held-report grace period');
$pdo->exec("UPDATE managed_customer_outbox SET created_at='2000-01-01 00:00:00' WHERE id=$neverV2");
check(mp_managed_customer_held_summary($pdo) === ['stranded'=>0, 'never_delivered'=>1, 'dead'=>0],
    'a past-grace deletion behind a never-delivered birth is informational');
$pdo->exec("UPDATE managed_customer_outbox SET dead_lettered_at=CURRENT_TIMESTAMP WHERE id=$neverV1");
check(mp_managed_customer_held_summary($pdo) === ['stranded'=>0, 'never_delivered'=>1, 'dead'=>1],
    'an undelivered dead-lettered birth is counted once and still blocks its deletion');
$pdo->exec("UPDATE managed_customer_outbox SET created_at='2000-01-01 00:00:00', dead_lettered_at=CURRENT_TIMESTAMP
    WHERE id=$validInactive");
$otherHeld = $frozenRow(mp_managed_customer_uuidv4(), 1, 'inactive', false, 2);
$pdo->exec("UPDATE managed_customer_outbox SET created_at='2000-01-01 00:00:00', dead_lettered_at=CURRENT_TIMESTAMP
    WHERE id=$otherHeld");
$heldSnapshot = $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll();
check(mp_managed_customer_held_summary($pdo) === ['stranded'=>1, 'never_delivered'=>1, 'dead'=>2]
    && $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll() === $heldSnapshot,
    'held counts include dead births and delivered histories with dead deletions, exclude other tenants and write nothing');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = [];
check(mp_managed_customer_held_summary($pdo) === $noHolds, 'held reporting respects the dispatch tenant gate');
$CONFIG['customer_signup']['enabled'] = true;
check(mp_managed_customer_held_summary($pdo) === ['stranded'=>1, 'never_delivered'=>1, 'dead'=>2],
    'the house signup gate also enables tenant-scoped held counts');
$CONFIG['customer_signup']['enabled'] = false;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['enabled'] = false;
check(mp_managed_customer_held_summary($pdo) === $noHolds, 'disabled dispatch reports zero held rows');
$CONFIG['managed_customer_dispatch']['enabled'] = true;

$pdo->exec("UPDATE managed_customer_outbox SET created_at='2000-01-01 00:00:00' WHERE id=$foreignInactive");
check(mp_managed_customer_held_summary($pdo) === ['stranded'=>1, 'never_delivered'=>2, 'dead'=>2],
    'a receipt for the same UUID in a different tenant cannot turn a never-delivered deletion into a stranded one');

// Frozen-field corruption on one fallback route must not interrupt another customer's deletion.
$pdo->exec('DELETE FROM managed_customer_outbox');
$corruptCustomer = mp_managed_customer_uuidv4();
$corruptBirth = $frozenRow($corruptCustomer, 1, 'active', true);
$frozenRow($corruptCustomer, 2, 'inactive');
$pdo->exec("UPDATE managed_customer_outbox SET payload_json='{}' WHERE id=$corruptBirth");
$healthyCustomer = mp_managed_customer_uuidv4();
$frozenRow($healthyCustomer, 1, 'active', true);
$healthyInactive = $frozenRow($healthyCustomer, 2, 'inactive');
$sentPayloads = [];
check($priorProof($healthyInactive) && mp_managed_customer_dispatch_due($pdo, 10, $success) === $oneSent
    && array_column($sentPayloads, 'customer_id') === [$healthyCustomer]
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === 0,
    'a malformed frozen predecessor holds its own customer while another proven deletion drains');

// Same-UUID restore: a removed customer's retained history gains exactly one ACTIVE version.
$pdo->exec('DELETE FROM managed_customer_outbox');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$restoreId = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, 'Restored Customer', 'original notes'));
$restoreCustomerId = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$restoreId")->fetchColumn();
$pdo->exec("INSERT INTO enrollment_keys (client_id) VALUES ($restoreId)");
mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $restoreId));
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-10-09 00:00:00' WHERE source_version=1 AND suite_customer_id="
    . $pdo->quote($restoreCustomerId));
$restoreRows = static fn(): array => $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($restoreCustomerId) . ' ORDER BY source_version')->fetchAll();
$retainedRows = $restoreRows();
$restoreCall = fn(string $name, int $version, bool $apply, ?int $occurredAt = null): array => mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): array => mp_managed_customer_restore_locked(
        $transactionPdo, 1, '8west', $restoreCustomerId, $name, $version, $apply, $occurredAt
    ));
$restorePlan = $restoreCall('Restored Customer', 2, false);
check($restorePlan['outcome'] === 'eligible' && $restorePlan['source_version'] === 3
    && $restorePlan['event_id'] === null && $restorePlan['client_id'] === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id=' . $pdo->quote($restoreCustomerId))
        ->fetchColumn() === 0
    && $restoreRows() === $retainedRows,
    'restore plan proves the exact retained history and absent client without writing');
check(throws(fn() => $restoreCall('Restored Customer', 1, true), TenantLifecycleInvalid::class)
    && throws(fn() => $restoreCall('Restored Customer', 3, true), TenantLifecycleInvalid::class)
    && throws(fn() => $restoreCall('Changed Name', 2, true), TenantLifecycleInvalid::class)
    && throws(fn() => $restoreCall(MP_HOUSE_RECLAIM_CLIENT_NAME, 2, true), TenantLifecycleInvalid::class)
    && $restoreRows() === $retainedRows,
    'restore refuses a stale version, changed name, or the reserved name without writing');
$neighborId = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, 'Restored Customer'));
check(throws(fn() => $restoreCall('Restored Customer', 2, true), TenantLifecycleInvalid::class)
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id=' . $pdo->quote($restoreCustomerId))
        ->fetchColumn() === 0
    && $restoreRows() === $retainedRows,
    'restore never claims a business name another current client holds');
mp_active_tenant_write($pdo, 1, fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
    $transactionPdo, 1, $neighborId, 'Restored Customer', 1, 'Restored Customer Neighbor'
));
// Occurrence order: the retained chain never regresses and v3 never precedes the retained v2.
$retainedTimes = array_map(static fn(array $row): string => json_decode((string)$row['payload_json'], true)['occurred_at'], $retainedRows);
$v2At = strtotime($retainedTimes[1]);
$v2Id = (int)$retainedRows[1]['id'];
$v2Payload = (string)$retainedRows[1]['payload_json'];
$setV2At = static function (int $at) use ($pdo, $v2Id, $v2Payload, $retainedTimes): void {
    $pdo->prepare('UPDATE managed_customer_outbox SET payload_json = ? WHERE id = ?')
        ->execute([str_replace('"occurred_at":"' . $retainedTimes[1] . '"', '"occurred_at":"' . gmdate('Y-m-d\TH:i:s\Z', $at) . '"', $v2Payload), $v2Id]);
};
$noRestoreWrite = static fn(): bool => (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id='
    . $pdo->quote($restoreCustomerId))->fetchColumn() === 0
    && count($restoreRows()) === 2;
check(strcmp($retainedTimes[0], $retainedTimes[1]) <= 0
    && throws(fn() => $restoreCall('Restored Customer', 2, true, $v2At - 3600), TenantLifecycleInvalid::class)
    && throws(fn() => $restoreCall('Restored Customer', 2, false, $v2At - 1), TenantLifecycleInvalid::class)
    && $noRestoreWrite() && $restoreRows() === $retainedRows,
    'a rolled-back clock refuses before any restore write, in plan and apply');
$setV2At(time() + 240);
check(throws(fn() => $restoreCall('Restored Customer', 2, true), TenantLifecycleInvalid::class)
    && $noRestoreWrite(),
    'a future-skewed retained inactive event refuses a restore now, writing nothing');
$setV2At(strtotime($retainedTimes[0]) - 60);
check(throws(fn() => $restoreCall('Restored Customer', 2, false), TenantLifecycleInvalid::class)
    && throws(fn() => $restoreCall('Restored Customer', 2, true), TenantLifecycleInvalid::class)
    && $noRestoreWrite(),
    'a retained chain whose inactive v2 precedes v1 is refused as invalid, never hidden');
$pdo->prepare('UPDATE managed_customer_outbox SET payload_json = ? WHERE id = ?')->execute([$v2Payload, $v2Id]);
check($restoreRows() === $retainedRows
    && $restoreCall('Restored Customer', 2, false, $v2At)['outcome'] === 'eligible',
    'an occurrence equal to the retained v2 second is ordered and eligible');
$restored = $restoreCall('Restored Customer', 2, true);
$restoredClient = $pdo->query('SELECT * FROM clients WHERE suite_customer_id=' . $pdo->quote($restoreCustomerId))->fetch();
$restoredRows = $restoreRows();
$restoredPayload = json_decode((string)($restoredRows[2]['payload_json'] ?? ''), true);
check($restored['outcome'] === 'created' && is_array($restoredClient)
    && (int)$restoredClient['id'] === $restored['client_id'] && (int)$restoredClient['id'] !== $restoreId
    && $restoredClient['name'] === 'Restored Customer' && (string)$restoredClient['notes'] === ''
    && (int)$restoredClient['suite_customer_version'] === 3
    && count($restoredRows) === 3 && array_slice($restoredRows, 0, 2) === $retainedRows
    && $restoredRows[2]['status'] === 'active' && is_array($restoredPayload)
    && $restoredPayload['event_id'] === $restored['event_id'] && $restoredPayload['source_version'] === 3
    && $restoredPayload['display_name'] === 'Restored Customer' && $restoredPayload['status'] === 'active'
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id IN ($restoreId,"
        . (int)$restoredClient['id'] . ')')->fetchColumn() === 0,
    'restore appends one active v3 under the same UUID with a fresh local row and no revived notes or keys');
$beforeRestoreReplay = serialize([
    $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
]);
$restoreReplay = $restoreCall('Restored Customer', 2, true);
check($restoreReplay['outcome'] === 'existing' && $restoreReplay['event_id'] === $restored['event_id']
    && $restoreReplay['client_id'] === $restored['client_id'] && $restoreReplay['source_version'] === 3
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeRestoreReplay,
    'an exact restore retry returns the same v3, event, and client without writing');

// Source-only deployment: the restore admits no delivery route; the existing exact route stays ordered.
$restoreSent = [];
$restoreSender = static function (string $rawBody, ?string &$error, ?int &$status) use (&$restoreSent): bool {
    $restoreSent[] = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    $status = 200;
    return true;
};
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$uuids[6]];
$unroutedRestore = mp_managed_customer_dispatch_due($pdo, 10, $restoreSender);
check($unroutedRestore === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $restoreSent === []
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === 0,
    'source-only restore leaves the old pending inactive event and the new active event unrouted');
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$restoreCustomerId];
$routedRestore = [
    mp_managed_customer_dispatch_due($pdo, 10, $restoreSender),
    mp_managed_customer_dispatch_due($pdo, 10, $restoreSender),
    mp_managed_customer_dispatch_due($pdo, 10, $restoreSender),
];
check(array_slice($routedRestore, 0, 2) === array_fill(0, 2, ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0])
    && $routedRestore[2] === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && array_column($restoreSent, 'source_version') === [2, 3]
    && array_column($restoreSent, 'status') === ['inactive', 'active'],
    'an explicitly routed restored customer delivers its original inactive v2 before active v3, never skipping it');
$pdo->exec('DELETE FROM clients WHERE id=' . (int)$restored['client_id']);
check(throws(fn() => $restoreCall('Restored Customer', 3, true), TenantLifecycleInvalid::class)
    && throws(fn() => $restoreCall('Restored Customer', 2, true), TenantLifecycleInvalid::class)
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id=' . $pdo->quote($restoreCustomerId))
        ->fetchColumn() === 0,
    'an absent client whose latest receipt is active is never recreated by restore');

// Durable admission on the Safeharbor v1 channel. Before the artifact the column is absent.
$pdo->exec('DELETE FROM managed_customer_outbox');
$pdo->exec('DELETE FROM clients');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$admissionSent = [];
$admissionSender = static function (string $rawBody, ?string &$error, ?int &$status) use (&$admissionSent): bool {
    $admissionSent[] = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    $status = 200;
    return true;
};
$preArtifactId = mp_active_tenant_write($pdo, 1,
    fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Pre Artifact Customer'));
check(mp_managed_customer_admission_available($pdo) === false
    && throws(fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Needs Artifact', '', true)), TenantLifecycleInvalid::class)
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE name='Needs Artifact'")->fetchColumn() === 0
    && mp_managed_customer_dispatch_due($pdo, 10, $admissionSender) === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $admissionSent === [],
    'without the artifact no marker can be written and the allowlisted provider routes nothing new');
$pdo->exec('ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT NULL');
check(mp_managed_customer_admission_available($pdo) === true
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE admission IS NOT NULL')->fetchColumn() === 0
    && mp_managed_customer_dispatch_due($pdo, 10, $admissionSender) === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $admissionSent === []
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox')->fetchColumn() === 0,
    'with the column installed, all-NULL history admits zero old rows');
$bareId = mp_active_tenant_write($pdo, 1, fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Bare Create'));
$bareCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$bareId")->fetchColumn();
$admittedId = mp_active_tenant_write($pdo, 1,
    fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Admitted Customer', '', true));
$admittedCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$admittedId")->fetchColumn();
mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_rename_client(
    $tx, 1, $admittedId, 'Admitted Customer', 1, 'Admitted Customer Renamed'));
mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_delete_client($tx, 1, $admittedId));
$markers = static fn(string $customer): array => $pdo->query('SELECT admission FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($customer) . ' ORDER BY source_version')->fetchAll(PDO::FETCH_COLUMN);
check($markers($bareCustomer) === [null] && $markers($admittedCustomer) === ['created', null, null],
    'only an admitted create marks v1; a bare create, a rename and a delete carry no marker');
$admittedDrain = [];
for ($tick = 0; $tick < 4; $tick++) $admittedDrain[] = mp_managed_customer_dispatch_due($pdo, 10, $admissionSender);
$preArtifactCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$preArtifactId")->fetchColumn();
check(array_column($admittedDrain, 'sent') === [1, 1, 1, 0]
    && array_column($admissionSent, 'customer_id') === array_fill(0, 3, $admittedCustomer)
    && array_column($admissionSent, 'source_version') === [1, 2, 3]
    && array_column($admissionSent, 'status') === ['active', 'active', 'inactive']
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$admittedId")->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE delivered_at IS NULL AND attempts = 0
        AND suite_customer_id IN (' . $pdo->quote($bareCustomer) . ',' . $pdo->quote($preArtifactCustomer) . ')')
        ->fetchColumn() === 2,
    'a created marker routes v1, the rename and the later inactive event in order after the client is gone; unadmitted rows stay pending');
// Restored marker: admits v3 forward only and waits behind the original undelivered v2.
$admissionSent = [];
$legacyId = mp_active_tenant_write($pdo, 1, fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Legacy Restore'));
$legacyCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$legacyId")->fetchColumn();
mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_delete_client($tx, 1, $legacyId));
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-10-09 00:00:00' WHERE source_version=1 AND suite_customer_id="
    . $pdo->quote($legacyCustomer));
$restoredAdmitted = mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_restore_locked(
    $tx, 1, '8west', $legacyCustomer, 'Legacy Restore', 2, true, null, true));
$heldBehind = mp_managed_customer_dispatch_due($pdo, 10, $admissionSender);
$restoreReplayAdmitted = mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_restore_locked(
    $tx, 1, '8west', $legacyCustomer, 'Legacy Restore', 2, true, null, true));
check($restoredAdmitted['outcome'] === 'created' && $restoredAdmitted['admission'] === 'restored'
    && $markers($legacyCustomer) === [null, null, 'restored']
    && $heldBehind === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $admissionSent === []
    && $restoreReplayAdmitted['outcome'] === 'existing' && $restoreReplayAdmitted['admission'] === 'restored'
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($legacyCustomer))->fetchColumn() === 0,
    'a restored v3 never admits the old v2 and stays behind it; replay reports the stored marker');
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-10-23 00:00:00' WHERE source_version=2 AND suite_customer_id="
    . $pdo->quote($legacyCustomer));
$afterV2 = mp_managed_customer_dispatch_due($pdo, 10, $admissionSender);
check($afterV2 === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && array_column($admissionSent, 'source_version') === [3] && $admissionSent[0]['customer_id'] === $legacyCustomer,
    'once the original v2 is delivered by its own exact route, the restored v3 follows');
// A60: only the admitted birth and the admitted restore freeze the SH2 wire (`admission` appended
// ninth, equal to the marker); renames, deletes, bare creates and the restored chain's earlier
// events keep their SH1 bytes, and the sent body is the stored body.
$rawOf = static fn(string $customer): array => $pdo->query('SELECT payload_json FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($customer) . ' ORDER BY source_version')->fetchAll(PDO::FETCH_COLUMN);
$schemaOf = static fn(string $raw): int => (int)json_decode($raw, true, 8, JSON_THROW_ON_ERROR)['schema_version'];
$admittedRaw = $rawOf($admittedCustomer);
$admittedV1 = json_decode($admittedRaw[0], true, 8, JSON_THROW_ON_ERROR);
$restoredRaw = $rawOf($legacyCustomer);
$restoredV3 = json_decode($restoredRaw[2], true, 8, JSON_THROW_ON_ERROR);
check(array_keys($admittedV1) === ['schema_version', 'tenant_slug', 'customer_id', 'source_version', 'display_name',
        'status', 'event_id', 'occurred_at', 'admission']
    && $admittedV1['schema_version'] === 2 && $admittedV1['admission'] === 'created'
    && array_map($schemaOf, array_slice($admittedRaw, 1)) === [1, 1]
    && array_map($schemaOf, $rawOf($bareCustomer)) === [1]
    && array_map($schemaOf, array_slice($restoredRaw, 0, 2)) === [1, 1]
    && $restoredV3['schema_version'] === 2 && $restoredV3['admission'] === 'restored'
    && json_encode($admissionSent[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) === $restoredRaw[2],
    'only the admitted birth and restore freeze SH2 with their marker; every other event keeps SH1 and the stored body is sent');
$sh2Customer = mp_managed_customer_uuidv4();
$sh2Event = mp_managed_customer_uuidv4();
$sh2 = mp_managed_customer_payload('8west', $sh2Customer, 1, 'Wire Customer', 'active', $sh2Event, 1_700_000_000, 'created');
check(mp_managed_customer_event_valid($sh2) && array_key_last($sh2) === 'admission'
    && mp_managed_customer_payload('8west', $sh2Customer, 1, 'Wire Customer', 'active', $sh2Event, 1_700_000_000)
        === array_replace(array_diff_key($sh2, ['admission' => true]), ['schema_version' => 1])
    && !mp_managed_customer_event_valid(['schema_version' => 1] + $sh2)
    && !mp_managed_customer_event_valid(array_diff_key($sh2, ['admission' => true]))
    && !mp_managed_customer_event_valid(array_replace($sh2, ['admission' => 'restored']))
    && !mp_managed_customer_event_valid(array_replace($sh2, ['admission' => 'bogus']))
    && !mp_managed_customer_event_valid(array_replace($sh2, ['admission' => null]))
    && throws(fn() => mp_managed_customer_payload('8west', $sh2Customer, 2, 'Wire Customer', 'active', $sh2Event, null, 'created'),
        InvalidArgumentException::class),
    'the SH2 validator and builder accept only the exact nine-key wire with a marker valid where it stands; SH1 bytes are unchanged');
$sh2Row = ['tenant_id' => 1, 'suite_customer_id' => $sh2Customer, 'event_id' => $sh2Event, 'status' => 'active',
    'source_version' => 1, 'payload_json' => json_encode($sh2, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
check(mp_managed_customer_event_from_outbox_row($sh2Row + ['admission' => 'created'], 1, '8west') === $sh2
    && throws(fn() => mp_managed_customer_event_from_outbox_row($sh2Row + ['admission' => null], 1, '8west'), TenantLifecycleInvalid::class)
    && throws(fn() => mp_managed_customer_event_from_outbox_row($sh2Row, 1, '8west'), TenantLifecycleInvalid::class)
    && throws(fn() => mp_managed_customer_event_from_outbox_row($sh2Row + ['admission' => 'restored'], 1, '8west'), TenantLifecycleInvalid::class),
    'an SH2 body read back must equal its row marker');
// Invalid markers: rejected before any write, and a forged one consumes no attempt.
$admissionSent = [];
$invalidMarkerRefused = true;
foreach ([['created', 2, 'active'], ['restored', 2, 'active'], ['restored', 3, 'inactive'], ['bogus', 1, 'active'], ['', 1, 'active']] as [$marker, $version, $status]) {
    $invalidMarkerRefused = $invalidMarkerRefused && throws(fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $tx): string => mp_managed_customer_enqueue($tx, 1, '8west', mp_managed_customer_uuidv4(), $version,
            'Invalid Marker', $status, null, null, $marker)), TenantLifecycleInvalid::class);
}
$forgedId = mp_active_tenant_write($pdo, 1, fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Forged Marker'));
$forgedCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$forgedId")->fetchColumn();
mp_active_tenant_write($pdo, 1, fn(PDO $tx): array => mp_managed_customer_rename_client(
    $tx, 1, $forgedId, 'Forged Marker', 1, 'Forged Marker Renamed'));
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-10-09 00:00:00' WHERE source_version=1 AND suite_customer_id="
    . $pdo->quote($forgedCustomer));
$pdo->exec("UPDATE managed_customer_outbox SET admission='created' WHERE source_version=2 AND suite_customer_id="
    . $pdo->quote($forgedCustomer));
$forgedResult = mp_managed_customer_dispatch_due($pdo, 10, $admissionSender);
check($invalidMarkerRefused
    && (int)$pdo->query("SELECT COUNT(*) FROM managed_customer_outbox WHERE payload_json LIKE '%Invalid Marker%'")->fetchColumn() === 0
    && $forgedResult === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $admissionSent === []
    && (int)$pdo->query('SELECT attempts FROM managed_customer_outbox WHERE source_version=2 AND suite_customer_id='
        . $pdo->quote($forgedCustomer))->fetchColumn() === 0,
    'invalid or empty markers refuse before writing, and a forged marker is re-proved under the lock and consumes no attempt');
check(mp_managed_customer_admission_lineage([]) === false
    && mp_managed_customer_admission_lineage([['source_version'=>1,'status'=>'active','admission'=>null]]) === false
    && mp_managed_customer_admission_lineage([['source_version'=>1,'status'=>'active','admission'=>'created']]) === true
    && mp_managed_customer_admission_lineage([['source_version'=>1,'status'=>'active','admission'=>null],
        ['source_version'=>2,'status'=>'inactive','admission'=>null],
        ['source_version'=>3,'status'=>'active','admission'=>'restored']]) === true
    && mp_managed_customer_admission_lineage([['source_version'=>1,'status'=>'active','admission'=>null],
        ['source_version'=>2,'status'=>'active','admission'=>null],
        ['source_version'=>3,'status'=>'active','admission'=>'restored']]) === null
    && mp_managed_customer_admission_lineage([['source_version'=>1,'status'=>'active','admission'=>'created'],
        ['source_version'=>3,'status'=>'active','admission'=>null]]) === null
    && mp_managed_customer_admission_lineage([['source_version'=>1,'status'=>'active','admission'=>'']]) === null,
    'admission lineage: no marker is unadmitted, a valid marker admits, and a misplaced, empty or gapped one is invalid');

$pdo->exec('DELETE FROM managed_customer_outbox');
$retryId = mp_active_tenant_write($pdo, 1,
    fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, 'Retry Customer'));
$retryCustomerId = (string)$pdo->query(
    "SELECT suite_customer_id FROM clients WHERE id=$retryId"
)->fetchColumn();
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$retryCustomerId];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$pdo->exec('UPDATE managed_customer_outbox SET max_attempts=2');
$failure = static function (string $rawBody, ?string &$error, ?int &$status): bool {
    $error = 'http_503';
    $status = 503;
    return false;
};
$retryOne = mp_managed_customer_dispatch_due($pdo, 10, $failure);
$pdo->exec("UPDATE managed_customer_outbox SET next_attempt_at='2000-01-01 00:00:00'");
$retryTwo = mp_managed_customer_dispatch_due($pdo, 10, $failure);
$deadRow = $pdo->query('SELECT attempts,last_error,last_http_status,dead_lettered_at FROM managed_customer_outbox')->fetch();
check($retryOne['failed'] === 1 && $retryOne['dead'] === 0
    && $retryTwo['failed'] === 1 && $retryTwo['dead'] === 1
    && (int)$deadRow['attempts'] === 2 && $deadRow['last_error'] === 'http_503'
    && (int)$deadRow['last_http_status'] === 503 && $deadRow['dead_lettered_at'] !== null
    && mp_managed_customer_dispatch_due($pdo, 10, $failure)['due'] === 0,
    'failed exact receipt backs off, dead-letters at the cap, and is not retried forever');

// Drop the outbox last: failure must roll the client insert back with no local-only customer.
$beforeAtomic = (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
$retryClientBefore = $pdo->query("SELECT name,suite_customer_version FROM clients WHERE id=$retryId")->fetch();
$pdo->exec("CREATE TRIGGER managed_customer_outbox_fixture_fail
    BEFORE INSERT ON managed_customer_outbox BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
            $transactionPdo, 1, $retryId, 'Retry Customer', 1, 'Must Roll Back Rename'
        )),
    PDOException::class
) && $pdo->query("SELECT name,suite_customer_version FROM clients WHERE id=$retryId")->fetch() === $retryClientBefore,
    'outbox failure rolls an atomic rename and version advance back');
$pdo->exec('DROP TRIGGER managed_customer_outbox_fixture_fail');
$pdo->exec('DROP TABLE managed_customer_outbox');
check(throws(
    fn() => mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client($transactionPdo, 1, 'Must Roll Back')),
    PDOException::class
) && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === $beforeAtomic,
    'outbox failure rolls back client creation instead of creating a local-only customer');

$clientsSource = (string)file_get_contents($repoRoot . '/portal/public/clients.php');
$deploySource = (string)file_get_contents($repoRoot . '/portal/public/deploy.php');
check(substr_count($clientsSource, 'mp_managed_customer_create_client(') === 0
    && substr_count($deploySource, 'mp_managed_customer_create_client(') === 0
    && substr_count($clientsSource, 'mp_managed_customer_web_onboarding_plan(') === 1
    && substr_count($clientsSource, 'mp_managed_customer_web_onboarding_apply(') === 1
    && substr_count($clientsSource, 'mp_managed_customer_web_onboarding_plan_current(') === 1
    && !str_contains($clientsSource, 'INSERT INTO clients')
    && !str_contains($deploySource, 'INSERT INTO clients')
    && !str_contains($deploySource, 'name="new_client"')
    && str_contains($deploySource, 'Choose a client first. Use Add client if the business is not listed.'),
    'all browser customer creation uses reviewed identity onboarding and deployment accepts existing customers only');
check(str_contains($clientsSource, "['plan_identity', 'apply_identity', 'cancel_identity', 'add']")
    && str_contains($clientsSource, 'Only an admin can add a customer.')
    && str_contains($clientsSource, 'The old name-only customer path is closed.')
    && !str_contains($clientsSource, 'name="identity_tenant_slug"')
    && str_contains($clientsSource, 'name="weekly_report_email"')
    && str_contains($clientsSource, 'name="invite_owner"')
    && !str_contains($clientsSource, 'name="notes"'),
    'browser customer onboarding is admin-only, identity-bound, and cannot fall back to name-only creation');
check(substr_count($clientsSource, 'mp_managed_customer_identity_delete_client(') === 1,
    'ordinary UI deletion mirrors bound identity history while preserving unbound behavior');
$deleteRoleGate = strpos($clientsSource, "\$action === 'delete' && !\$isAdmin");
$deleteMutation = strpos($clientsSource, 'mp_managed_customer_identity_delete_client(');
check($deleteRoleGate !== false
    && $deleteMutation !== false
    && $deleteRoleGate < $deleteMutation
    && str_contains($clientsSource, 'Only an admin can remove a customer.')
    && preg_match('/if \(\$isAdmin && !mp_house_reclaim_client_row_reserved\(\$c\)\):.*?name="action" value="delete"/s', $clientsSource) === 1,
    'customer removal is refused server-side and hidden from technicians');
$managedSource = (string)file_get_contents($repoRoot . '/portal/lib/managed_customer.php');
$operatorSource = (string)file_get_contents($repoRoot . '/portal/lib/managed_customer_operator.php');
$operatorDriverSource = (string)file_get_contents($repoRoot . '/portal/cron/managed_customer_operator.php');
$sampleConfig = (string)file_get_contents($repoRoot . '/portal/config/config.sample.php');
$dispatchOffset = strpos($managedSource, 'function mp_managed_customer_dispatch_due');
$dispatchSource = is_int($dispatchOffset) ? substr($managedSource, $dispatchOffset) : '';
check($dispatchSource !== ''
    && preg_match('/\b(?:tickets?|time_entries|jobs|tool_actions|agents|enrollment_keys|users|oidc|'
        . 'agreements?|invoices?|billing|endpoint_action|remote_control|svc_outbox)\b/i', $dispatchSource) !== 1,
    'customer dispatcher has no ticket, endpoint, identity, or financial data surface');
check(substr_count($managedSource, 'mp_managed_customer_dispatch_route(') >= 3
    && str_contains($managedSource, 'o.suite_customer_id IN (')
    && str_contains($managedSource, '$lockedAllowlists = mp_managed_customer_dispatch_allowlists_required();')
    && str_contains($managedSource, 'mp_managed_customer_prove_tenant_wide_lineage('),
    'sender routes are pinned after the row lock and tenant-wide delivery proves ordered lineage');
check(str_contains($sampleConfig, "'tenant_slugs'    => []")
    && str_contains($sampleConfig, "'customer_ids'    => []")
    && str_contains($sampleConfig, "'tenant_wide_slugs' => []"),
    'sample sender allowlists remain explicit and default empty');
check(substr_count($operatorSource, 'mp_managed_customer_adopt_client(') === 1
    && substr_count($operatorSource, 'mp_managed_customer_identity_rename_client(') === 1
    && substr_count($operatorSource, 'mp_managed_customer_identity_create_client(') === 1
    && substr_count($operatorSource, 'mp_managed_customer_replay_delivered(') === 1
    && str_contains($operatorDriverSource, "PHP_SAPI !== 'cli'"),
    'supported operator routes call only the lifecycle helpers behind a CLI-only entrypoint');

$migration = (string)file_get_contents($repoRoot . '/portal/db/migrations/2026-08-26_managed_customer_outbox.sql');
check(str_contains($migration, 'ADD COLUMN suite_customer_id')
    && str_contains($migration, 'ADD COLUMN suite_customer_version')
    && str_contains($migration, 'CREATE TABLE IF NOT EXISTS managed_customer_outbox')
    && !preg_match('/FOREIGN KEY\s*\([^)]*client/iu', $migration),
    'migration is additive and outbox history has no client-delete foreign key');
check(str_contains($migration, 'dead_lettered_at') && str_contains($migration, 'next_attempt_at')
    && str_contains($migration, 'UNIQUE KEY uq_managed_customer_event')
    && str_contains($migration, 'UNIQUE KEY uq_managed_customer_version'),
    'migration pins retry, dead-letter, event idempotency, and version idempotency columns');

tenant_unbind();
echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
