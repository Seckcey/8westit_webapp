<?php
/** Executed adversarial proof for the default-off ID v2 delivery worker. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function mcid_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function mcid_throws(callable $callback, string $class): bool
{
    try { $callback(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-identity-delivery-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$cleanup = static function () use ($fixture, $tempParent, $prefix): void {
    $real = realpath($fixture);
    if ($real === false || is_link($fixture) || !str_starts_with(basename($real), $prefix)
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if (is_link($entry->getPathname()) || $entry->isFile()) @unlink($entry->getPathname());
        elseif ($entry->isDir()) @rmdir($entry->getPathname());
    }
    @rmdir($real);
};
register_shutdown_function($cleanup);

$libDir = $fixture . '/portal/lib';
$configDir = $fixture . '/portal/config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php', 'tenancy.php', 'managed_customer.php',
    'suite_managed_provider.php', 'managed_customer_identity_v2.php', 'managed_customer_identity.php',
    'managed_customer_identity_delivery.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy fixture library.\n"); exit(2);
    }
}
$config = <<<'PHP'
<?php
return [
    'db'=>['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'','charset'=>'utf8mb4'],
    'managed_customer_identity_dispatch'=>[
        'enabled'=>true,
        'tenant_slugs'=>['8west'],
        'customer_ids'=>[],
        'tenant_wide_slugs'=>['8west'],
        'endpoint'=>'https://id.8westit.com/api/svc/milepost-customer-provision-v2.php',
        'hmac_secret'=>str_repeat('a', 64),
        'db_user'=>'milepost_identity_dispatch',
        'db_pass'=>str_repeat('b', 64),
        'timeout_seconds'=>12,
    ],
];
PHP;
if (file_put_contents($configDir . '/config.php', $config) !== strlen($config)) {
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
require_once $libDir . '/managed_customer_identity_delivery.php';

$validCustomer = '11111111-1111-4111-8111-111111111111';
$validConfig = [
    'enabled'=>true,
    'tenant_slugs'=>['8west'],
    'customer_ids'=>[$validCustomer],
    'tenant_wide_slugs'=>[],
    'endpoint'=>'https://id.8westit.com/api/svc/milepost-customer-provision-v2.php',
    'hmac_secret'=>str_repeat('a', 64),
    'db_user'=>'milepost_identity_dispatch',
    'db_pass'=>str_repeat('b', 64),
    'timeout_seconds'=>12,
];
mcid_check(!mp_managed_customer_identity_dispatch_enabled_from([])
    && !mp_managed_customer_identity_dispatch_enabled_from(['enabled'=>1])
    && mp_managed_customer_identity_dispatch_enabled_from($validConfig),
    'release switch is literal true only and otherwise stays off');

$allowlists = mp_managed_customer_identity_dispatch_allowlists_from($validConfig);
mcid_check(is_array($allowlists)
    && mp_managed_customer_identity_dispatch_route($allowlists, '8west', $validCustomer) === 'customer'
    && mp_managed_customer_identity_dispatch_route($allowlists, '8west', mp_managed_customer_uuidv4()) === null,
    'exact customer UUID is the narrow first-canary route');
$tenantWide = $validConfig;
$tenantWide['tenant_wide_slugs'] = ['8west'];
$tenantWideAllowlists = mp_managed_customer_identity_dispatch_allowlists_from($tenantWide);
mcid_check(is_array($tenantWideAllowlists)
    && mp_managed_customer_identity_dispatch_route(
        $tenantWideAllowlists,
        '8west',
        mp_managed_customer_uuidv4()
    ) === 'tenant_wide',
    'tenant-wide routing is a second explicit opt-in');

$badDuplicate = $validConfig;
$badDuplicate['customer_ids'] = [$validCustomer, $validCustomer];
$badProvider = $validConfig;
$badProvider['tenant_slugs'] = ['other-msp'];
$badMaster = $validConfig;
$badMaster['customer_ids'] = [MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID];
$badWide = $validConfig;
$badWide['tenant_wide_slugs'] = ['8west'];
$badWide['tenant_slugs'] = [];
$badAssoc = $validConfig;
$badAssoc['customer_ids'] = ['canary'=>$validCustomer];
mcid_check(mp_managed_customer_identity_dispatch_allowlists_from($badDuplicate) === null
    && mp_managed_customer_identity_dispatch_allowlists_from($badProvider) === null
    && mp_managed_customer_identity_dispatch_allowlists_from($badMaster) === null
    && mp_managed_customer_identity_dispatch_allowlists_from($badWide) === null
    && mp_managed_customer_identity_dispatch_allowlists_from($badAssoc) === null,
    'duplicate, cross-provider, master, non-subset, and associative allowlists fail closed');

$transport = mp_managed_customer_identity_dispatch_transport_from($validConfig);
$badEndpoint = $validConfig;
$badEndpoint['endpoint'] = 'https://id.8westit.com/api/svc/other.php';
$badHost = $validConfig;
$badHost['endpoint'] = 'https://id.example.test/api/svc/milepost-customer-provision-v2.php';
$badQuery = $validConfig;
$badQuery['endpoint'] .= '?retry=1';
$badSecret = $validConfig;
$badSecret['hmac_secret'] = str_repeat('A', 64);
mcid_check(is_array($transport)
    && mp_managed_customer_identity_dispatch_transport_from($badEndpoint) === null
    && mp_managed_customer_identity_dispatch_transport_from($badHost) === null
    && mp_managed_customer_identity_dispatch_transport_from($badQuery) === null
    && mp_managed_customer_identity_dispatch_transport_from($badSecret) === null,
    'transport permits only the exact ID HTTPS route and a dedicated canonical secret');

$portalDatabase = [
    'host'=>'127.0.0.1',
    'port'=>'3306',
    'name'=>'milepost',
    'user'=>'broad_portal_user',
    'pass'=>str_repeat('c', 64),
    'charset'=>'utf8mb4',
];
$workerDatabase = mp_managed_customer_identity_dispatch_database_config_from(
    $validConfig,
    $portalDatabase
);
$missingWorkerUser = $validConfig;
unset($missingWorkerUser['db_user']);
$shortWorkerPassword = $validConfig;
$shortWorkerPassword['db_pass'] = 'too-short';
$reusedPortalPrincipal = $validConfig;
$reusedPortalPrincipal['db_user'] = 'broad_portal_user';
$reusedPortalCredential = $validConfig;
$reusedPortalCredential['db_pass'] = str_repeat('c', 64);
$injectedDatabase = $portalDatabase;
$injectedDatabase['host'] = '127.0.0.1;dbname=other';
mcid_check($workerDatabase === [
        'host'=>'127.0.0.1',
        'port'=>3306,
        'name'=>'milepost',
        'charset'=>'utf8mb4',
        'user'=>'milepost_identity_dispatch',
        'pass'=>str_repeat('b', 64),
    ]
    && mp_managed_customer_identity_dispatch_database_config_from(
        $missingWorkerUser,
        $portalDatabase
    ) === null
    && mp_managed_customer_identity_dispatch_database_config_from(
        $shortWorkerPassword,
        $portalDatabase
    ) === null
    && mp_managed_customer_identity_dispatch_database_config_from(
        $reusedPortalPrincipal,
        $portalDatabase
    ) === null
    && mp_managed_customer_identity_dispatch_database_config_from(
        $reusedPortalCredential,
        $portalDatabase
    ) === null
    && mp_managed_customer_identity_dispatch_database_config_from(
        $validConfig,
        $injectedDatabase
    ) === null,
    'worker database config requires separate credentials and reuses only safe portal location facts');

$signed = mp_managed_customer_identity_sign_request('{"test":true}', str_repeat('a', 64), 1788000000);
mcid_check($signed === [
    'timestamp'=>'1788000000',
    'signature'=>hash_hmac(
        'sha256',
        "8west-id-milepost-customer-provision-v2\n1788000000\n{\"test\":true}",
        str_repeat('a', 64)
    ),
], 'request signature exactly matches ID domain, timestamp, and raw bytes');

$event = mp_managed_customer_identity_v2_payload(
    $validCustomer,
    1,
    '8 West Lifestyle',
    'active',
    '8-west-lifestyle',
    'frank@go8west.com',
    null,
    'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
    1609459200
);
$rawEvent = mp_managed_customer_identity_payload_json($event);
$receipt = [
    'ok'=>true,
    'schema_version'=>2,
    'provider_tenant_slug'=>'8west',
    'customer_id'=>$event['customer_id'],
    'source_version'=>1,
    'event_id'=>$event['event_id'],
    'status'=>'active',
    'identity_tenant_slug'=>'8-west-lifestyle',
    'receipt_id'=>mp_managed_customer_identity_expected_receipt_id($rawEvent, $event),
];
$rawReceipt = json_encode($receipt, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$wrongReceipt = $receipt;
$wrongReceipt['receipt_id'] = str_repeat('0', 64);
$extraReceipt = $receipt + ['email'=>'forbidden@example.test'];
mcid_check(mp_managed_customer_identity_validate_response($rawReceipt, 200, $rawEvent, $event) === null
    && mp_managed_customer_identity_validate_response(
        json_encode($wrongReceipt, JSON_THROW_ON_ERROR), 200, $rawEvent, $event
    ) === 'invalid_response'
    && mp_managed_customer_identity_validate_response(
        json_encode($extraReceipt, JSON_THROW_ON_ERROR), 200, $rawEvent, $event
    ) === 'invalid_response'
    && mp_managed_customer_identity_validate_response($rawReceipt, 202, $rawEvent, $event) === 'http_202',
    'only HTTP 200 with the exact deterministic receipt acknowledges delivery');
// A60 compatibility: an admitted ID4 event's expected receipt is ID's receipt over the original raw
// bytes and its normalized object (twelve keys in order, then `admission`), and ID answers schema 4.
$admittedEvent = mp_managed_customer_identity_v2_payload($validCustomer, 1, '8 West Lifestyle', 'active',
    '8-west-lifestyle', 'frank@go8west.com', null, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 1609459200, '8west', 'created');
$rawAdmitted = mp_managed_customer_identity_payload_json($admittedEvent);
$idNormalized = [];
foreach (MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS as $key) $idNormalized[$key] = $admittedEvent[$key];
$idNormalized['admission'] = 'created';
$idReceiptId = hash('sha256', "8west-id-milepost-customer-receipt-v1\n" . hash('sha256', $rawAdmitted) . "\n"
    . json_encode($idNormalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
$admittedReceipt = array_replace($receipt, ['schema_version' => 4, 'receipt_id' => $idReceiptId]);
mcid_check(mp_managed_customer_identity_expected_receipt_id($rawAdmitted, $admittedEvent) === $idReceiptId
    && $idReceiptId !== $receipt['receipt_id']
    && mp_managed_customer_identity_validate_response(json_encode($admittedReceipt, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        200, $rawAdmitted, $admittedEvent) === null
    && mp_managed_customer_identity_validate_response(json_encode(array_replace($admittedReceipt, ['schema_version' => 2]),
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 200, $rawAdmitted, $admittedEvent) === 'invalid_response',
    'an admitted ID4 event expects ID\'s exact receipt over its original bytes with admission last');
mcid_check(mp_managed_customer_identity_failure_terminal('http_409')
    && mp_managed_customer_identity_failure_terminal('http_400')
    && !mp_managed_customer_identity_failure_terminal('http_401')
    && !mp_managed_customer_identity_failure_terminal('http_403')
    && !mp_managed_customer_identity_failure_terminal('http_404')
    && !mp_managed_customer_identity_failure_terminal('http_405')
    && !mp_managed_customer_identity_failure_terminal('http_503')
    && !mp_managed_customer_identity_failure_terminal('transport_error')
    && mp_managed_customer_identity_safe_error('secret customer detail') === 'delivery_failed',
    'semantic refusals dead-letter while repairable receiver and auth failures retry safely');
mcid_check([
    mp_managed_customer_identity_backoff_seconds(1),
    mp_managed_customer_identity_backoff_seconds(2),
    mp_managed_customer_identity_backoff_seconds(3),
    mp_managed_customer_identity_backoff_seconds(9),
] === [60, 300, 900, 3600], 'bounded retry delay grows from one minute to one hour');

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE tenants (
    id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, status TEXT NOT NULL)');
$pdo->exec('CREATE TABLE clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, name TEXT NOT NULL, notes TEXT,
    suite_customer_id TEXT NULL UNIQUE, suite_customer_version INTEGER NOT NULL DEFAULT 0,
    UNIQUE(tenant_id,name))');
$pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER)');
$pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER)');
$pdo->exec('CREATE TABLE managed_customer_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE, source_version INTEGER NOT NULL, status TEXT NOT NULL,
    payload_json TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 10,
    last_error TEXT NOT NULL DEFAULT \'\', last_http_status INTEGER NULL, next_attempt_at TEXT NOT NULL,
    delivered_at TEXT NULL, dead_lettered_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(suite_customer_id,source_version))');
$pdo->exec('CREATE TABLE managed_customer_identity_bindings (
    tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL, identity_tenant_slug TEXT NOT NULL UNIQUE,
    weekly_report_email TEXT NOT NULL, owner_invite_email TEXT NULL, owner_role TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,suite_customer_id))');
$pdo->exec('CREATE TABLE managed_customer_identity_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE, source_version INTEGER NOT NULL, status TEXT NOT NULL,
    payload_json TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 10,
    error_code TEXT NOT NULL DEFAULT \'\', http_status INTEGER NULL, next_attempt_at TEXT NOT NULL,
    delivered_at TEXT NULL, dead_lettered_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(tenant_id,suite_customer_id,source_version))');
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
    (1,'8west','8 West IT','active'),(2,'separate-msp','Separate MSP','active')");

$write = static function (int $tenantId, callable $callback) use ($pdo): mixed {
    return tenant_scope(
        $tenantId,
        static fn(): mixed => mp_active_tenant_write($pdo, $tenantId, $callback)
    );
};
$dispatch = static function (int $tenantId, callable $sender) use ($pdo): array {
    return tenant_scope(
        $tenantId,
        static fn(): array => mp_managed_customer_identity_dispatch_due($pdo, 10, $sender)
    );
};
$successSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
    $decoded = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    // A174: like ID, acknowledge the actual frozen wire schema (2, or 4 for an admitted event).
    $response = [
        'ok'=>true,
        'schema_version'=>$decoded['schema_version'],
        'provider_tenant_slug'=>$decoded['provider_tenant_slug'],
        'customer_id'=>$decoded['customer_id'],
        'source_version'=>$decoded['source_version'],
        'event_id'=>$decoded['event_id'],
        'status'=>$decoded['status'],
        'identity_tenant_slug'=>$decoded['identity_tenant_slug'],
        'receipt_id'=>mp_managed_customer_identity_expected_receipt_id($rawBody, $decoded),
    ];
    $httpStatus = 200;
    $error = mp_managed_customer_identity_validate_response(
        json_encode($response, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        200,
        $rawBody,
        $decoded
    );
    return $error === null;
};

$created = $write(1, static fn(PDO $transactionPdo): array =>
    mp_managed_customer_identity_create_client(
        $transactionPdo, 1, '8 West Lifestyle', '8-west-lifestyle',
        'frank@go8west.com', null
    )
);
$renamed = $write(1, static fn(PDO $transactionPdo): array =>
    mp_managed_customer_identity_rename_client(
        $transactionPdo,
        1,
        (int)$created['client_id'],
        '8 West Lifestyle',
        1,
        '8 West Lifestyle Holdings'
    )
);
mcid_check($renamed['renamed'] === true && $renamed['source_version'] === 2,
    'fixture has two contiguous immutable identity versions');

$attemptedBodies = [];
$ambiguous = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (&$attemptedBodies): bool {
    $attemptedBodies[] = $rawBody;
    $error = 'transport_error';
    $httpStatus = null;
    return false;
};
$firstAttempt = $dispatch(1, $ambiguous);
$rows = $pdo->query(
    'SELECT source_version,attempts,error_code,delivered_at,dead_lettered_at
       FROM managed_customer_identity_outbox ORDER BY source_version'
)->fetchAll();
mcid_check($firstAttempt === ['due'=>1,'sent'=>0,'failed'=>1,'dead'=>0]
    && (int)$rows[0]['attempts'] === 1 && $rows[0]['error_code'] === 'transport_error'
    && $rows[0]['delivered_at'] === null && $rows[0]['dead_lettered_at'] === null
    && (int)$rows[1]['attempts'] === 0 && $rows[1]['delivered_at'] === null,
    'ambiguous outcome stays retryable and later version cannot overtake it');

$pdo->exec("UPDATE managed_customer_identity_outbox
    SET next_attempt_at='2000-01-01 00:00:00' WHERE source_version=1");
$retrySender = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
    &$attemptedBodies,
    $successSender
): bool {
    $attemptedBodies[] = $rawBody;
    return $successSender($rawBody, $error, $httpStatus);
};
$retry = $dispatch(1, $retrySender);
$version1Delivered = (string)$pdo->query(
    'SELECT delivered_at FROM managed_customer_identity_outbox WHERE source_version=1'
)->fetchColumn();
mcid_check($retry === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && $version1Delivered !== ''
    && count($attemptedBodies) === 2
    && hash_equals($attemptedBodies[0], $attemptedBodies[1]),
    'retry sends byte-identical event and accepts the deterministic replay receipt');

$versionOrder = [];
$orderedSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
    &$versionOrder,
    $successSender
): bool {
    $decoded = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    $versionOrder[] = $decoded['source_version'];
    return $successSender($rawBody, $error, $httpStatus);
};
$secondVersion = $dispatch(1, $orderedSender);
$nothingLeft = $dispatch(1, $orderedSender);
mcid_check($secondVersion === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && $nothingLeft === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $versionOrder === [2],
    'confirmed version one unlocks version two exactly once');

$wrongTenantSends = 0;
$wrongTenantSender = static function (
    string $rawBody,
    ?string &$error,
    ?int &$httpStatus
) use (&$wrongTenantSends): bool {
    $wrongTenantSends++;
    return true;
};
$wrongTenant = $dispatch(2, $wrongTenantSender);
mcid_check($wrongTenant === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $wrongTenantSends === 0,
    'non-provider tenant cannot select or send an identity event');

$conflictCustomer = $write(1, static fn(PDO $transactionPdo): array =>
    mp_managed_customer_identity_create_client(
        $transactionPdo, 1, 'Conflict Customer', 'conflict-customer',
        'reports@example.test', null
    )
);
$conflictSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
    $error = 'http_409'; $httpStatus = 409; return false;
};
$conflictResult = $dispatch(1, $conflictSender);
$conflictRow = $pdo->query(
    'SELECT attempts,error_code,http_status,dead_lettered_at
       FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote((string)$conflictCustomer['customer_id'])
)->fetch();
mcid_check($conflictResult === ['due'=>1,'sent'=>0,'failed'=>1,'dead'=>1]
    && (int)$conflictRow['attempts'] === 1 && $conflictRow['error_code'] === 'http_409'
    && (int)$conflictRow['http_status'] === 409 && $conflictRow['dead_lettered_at'] !== null,
    'semantic conflict dead-letters immediately instead of hammering ID');

$retryCustomer = $write(1, static fn(PDO $transactionPdo): array =>
    mp_managed_customer_identity_create_client(
        $transactionPdo, 1, 'Retry Customer', 'retry-customer',
        'retry@example.test', null
    )
);
$pdo->exec('UPDATE managed_customer_identity_outbox SET max_attempts=2 WHERE suite_customer_id='
    . $pdo->quote((string)$retryCustomer['customer_id']));
$retryFailure = static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
    $error = 'http_503'; $httpStatus = 503; return false;
};
$retryOne = $dispatch(1, $retryFailure);
$pdo->exec("UPDATE managed_customer_identity_outbox SET next_attempt_at='2000-01-01 00:00:00'
    WHERE suite_customer_id=" . $pdo->quote((string)$retryCustomer['customer_id']));
$retryTwo = $dispatch(1, $retryFailure);
$retryRow = $pdo->query(
    'SELECT attempts,error_code,dead_lettered_at FROM managed_customer_identity_outbox
      WHERE suite_customer_id=' . $pdo->quote((string)$retryCustomer['customer_id'])
)->fetch();
mcid_check($retryOne['dead'] === 0 && $retryTwo['dead'] === 0
    && (int)$retryRow['attempts'] === 2 && $retryRow['error_code'] === 'http_503'
    && $retryRow['dead_lettered_at'] === null,
    'repairable failures remain pending when the immutable attempt counter reaches its ceiling');
$pdo->exec("UPDATE managed_customer_identity_outbox SET next_attempt_at='2000-01-01 00:00:00'
    WHERE suite_customer_id=" . $pdo->quote((string)$retryCustomer['customer_id']));
$retryRecovered = $dispatch(1, $successSender);
$retryRecoveredRow = $pdo->query(
    'SELECT attempts,delivered_at,dead_lettered_at FROM managed_customer_identity_outbox
      WHERE suite_customer_id=' . $pdo->quote((string)$retryCustomer['customer_id'])
)->fetch();
mcid_check($retryRecovered === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && (int)$retryRecoveredRow['attempts'] === 2
    && $retryRecoveredRow['delivered_at'] !== null
    && $retryRecoveredRow['dead_lettered_at'] === null,
    'a repaired receiver accepts the exact pending event even after the retry counter ceiling');

$driftCustomer = $write(1, static fn(PDO $transactionPdo): array =>
    mp_managed_customer_identity_create_client(
        $transactionPdo, 1, 'Drift Customer', 'drift-customer',
        'drift@example.test', null
    )
);
$pdo->exec("UPDATE managed_customer_identity_bindings SET weekly_report_email='changed@example.test'
    WHERE suite_customer_id=" . $pdo->quote((string)$driftCustomer['customer_id']));
$driftSends = 0;
$driftSender = static function (
    string $rawBody,
    ?string &$error,
    ?int &$httpStatus
) use (&$driftSends): bool {
    $driftSends++;
    return true;
};
$driftRefused = mcid_throws(
    static fn(): array => $dispatch(1, $driftSender),
    TenantLifecycleInvalid::class
);
$driftAttempts = (int)$pdo->query(
    'SELECT attempts FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote((string)$driftCustomer['customer_id'])
)->fetchColumn();
mcid_check($driftRefused && $driftSends === 0 && $driftAttempts === 0,
    'binding drift fails before network and consumes no retry attempt');

// Durable admission on the ID v2 channel. A legacy customer is removed before the artifact exists.
$legacyIdentity = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Legacy Identity Restore', 'legacy-identity-restore', 'legacy@example.test', null, '', true));
mcid_check(($legacyIdentity['admitted'] ?? null) === false
    && tenant_scope(1, static fn(): bool => mp_managed_customer_identity_admission_available($pdo)) === false,
    'before the artifact a canonical create reports itself unadmitted');
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$legacyIdentity['client_id']));
$pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at='2026-10-09 00:00:00', http_status=200
    WHERE source_version=1 AND suite_customer_id=" . $pdo->quote((string)$legacyIdentity['customer_id']));
$pdo->exec('ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT NULL');
$pdo->exec('ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission TEXT NULL');
$CONFIG['managed_customer_identity_dispatch']['tenant_wide_slugs'] = [];
$admittedSent = [];
$admittedSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
    &$admittedSent, $successSender
): bool {
    $admittedSent[] = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    return $successSender($rawBody, $error, $httpStatus);
};
$attemptsBefore = (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_identity_outbox')->fetchColumn();
mcid_check($dispatch(1, $admittedSender) === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $admittedSent === []
    && (int)$pdo->query('SELECT SUM(attempts) FROM managed_customer_identity_outbox')->fetchColumn() === $attemptsBefore,
    'all-NULL identity history admits zero old rows once tenant-wide delivery is off');
$admittedIdentity = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Admitted Identity', 'admitted-identity', 'admitted@example.test', null, '', true));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_rename_client(
    $tx, 1, (int)$admittedIdentity['client_id'], 'Admitted Identity', 1, 'Admitted Identity Renamed'));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$admittedIdentity['client_id']));
$identityMarkers = static fn(string $table, string $customer): array => $pdo->query('SELECT admission FROM ' . $table
    . ' WHERE suite_customer_id=' . $pdo->quote($customer) . ' ORDER BY source_version')->fetchAll(PDO::FETCH_COLUMN);
$admittedTicks = [];
for ($tick = 0; $tick < 4; $tick++) $admittedTicks[] = $dispatch(1, $admittedSender);
mcid_check(($admittedIdentity['admitted'] ?? null) === true
    && $identityMarkers('managed_customer_outbox', (string)$admittedIdentity['customer_id']) === ['created', null, null]
    && $identityMarkers('managed_customer_identity_outbox', (string)$admittedIdentity['customer_id']) === ['created', null, null]
    && array_column($admittedTicks, 'sent') === [1, 1, 1, 0]
    && array_column($admittedSent, 'source_version') === [1, 2, 3]
    && array_column($admittedSent, 'status') === ['active', 'active', 'inactive'],
    'a created pair routes the identity create, rename and later inactive event in order after deletion');
$admittedSent = [];
$restoredIdentity = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, (string)$legacyIdentity['customer_id'], 'Legacy Identity Restore', 2, 'legacy-identity-restore', true));
$identityHeld = $dispatch(1, $admittedSender);
mcid_check(($restoredIdentity['admitted'] ?? null) === true && $restoredIdentity['outcome'] === 'created'
    && $identityMarkers('managed_customer_identity_outbox', (string)$legacyIdentity['customer_id']) === [null, null, 'restored']
    && $identityMarkers('managed_customer_outbox', (string)$legacyIdentity['customer_id']) === [null, null, 'restored']
    && $identityHeld === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $admittedSent === [],
    'a paired restored v3 never admits the old identity v2 and waits behind it');
$restoreReplayIdentity = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, (string)$legacyIdentity['customer_id'], 'Legacy Identity Restore', 2, 'legacy-identity-restore', true));
$pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at='2026-10-23 00:00:00', http_status=200
    WHERE source_version=2 AND suite_customer_id=" . $pdo->quote((string)$legacyIdentity['customer_id']));
$identityFollows = $dispatch(1, $admittedSender);
mcid_check($restoreReplayIdentity['outcome'] === 'existing' && $restoreReplayIdentity['admitted'] === true
    && $identityFollows === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && array_column($admittedSent, 'source_version') === [3],
    'replay reports the stored pair, and the restored v3 follows its delivered original v2');
$forgedIdentity = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Forged Identity', 'forged-identity', 'forged@example.test', null));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_rename_client(
    $tx, 1, (int)$forgedIdentity['client_id'], 'Forged Identity', 1, 'Forged Identity Renamed'));
$pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at='2026-10-23 00:00:00', http_status=200
    WHERE source_version=1 AND suite_customer_id=" . $pdo->quote((string)$forgedIdentity['customer_id']));
$pdo->exec("UPDATE managed_customer_identity_outbox SET admission=NULL WHERE suite_customer_id="
    . $pdo->quote((string)$forgedIdentity['customer_id']));
$pdo->exec("UPDATE managed_customer_identity_outbox SET admission='restored' WHERE source_version=2 AND suite_customer_id="
    . $pdo->quote((string)$forgedIdentity['customer_id']));
$admittedSent = [];
$forgedIdentityResult = $dispatch(1, $admittedSender);
mcid_check($forgedIdentityResult === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $admittedSent === []
    && (int)$pdo->query('SELECT attempts FROM managed_customer_identity_outbox WHERE source_version=2 AND suite_customer_id='
        . $pdo->quote((string)$forgedIdentity['customer_id']))->fetchColumn() === 0,
    'a forged identity marker is re-proved under the lock and consumes no attempt');
$CONFIG['managed_customer_identity_dispatch']['tenant_wide_slugs'] = ['8west'];

$source = (string)file_get_contents($repoRoot . '/portal/lib/managed_customer_identity_delivery.php');
$sample = (string)file_get_contents($repoRoot . '/portal/config/config.sample.php');
$v1Source = (string)file_get_contents($repoRoot . '/portal/lib/managed_customer.php');
mcid_check(!preg_match('/\b(?:FROM|JOIN|UPDATE|INTO)\s+(?:clients|users|agents|jobs|tickets|svc_outbox|managed_customer_outbox)\b/i', $source)
    && str_contains($source, 'UPDATE managed_customer_identity_outbox')
    && str_contains($source, 'JOIN managed_customer_identity_bindings')
    && str_contains($source, 'SELECT slug,status FROM tenants WHERE id=? FOR SHARE')
    && !preg_match('/\bUPDATE\s+tenants\b/i', $source)
    && !str_contains($source, 'mp_active_tenant_write('),
    'delivery SQL has only tenant registry, identity binding, and identity outbox authority');
mcid_check(str_contains($sample, "'managed_customer_identity_dispatch' => [")
    && str_contains($sample, "'enabled'           => false")
    && str_contains($sample, "'hmac_secret'       => ''")
    && str_contains($v1Source, "const MP_MANAGED_CUSTOMER_RECEIVER_PATH = '/api/svc/customers.php';")
    && !str_contains($v1Source, 'milepost-customer-provision-v2.php'),
    'new route is dark with no secret while Safeharbor v1 remains separate and unchanged');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
