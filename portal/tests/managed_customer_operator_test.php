<?php
/** Hermetic operator-controller proof: private SQLite/config fixture, no network or server state. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function operator_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-operator-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function (string $root) use ($tempParent, $prefix): void {
    $real = realpath($root);
    if ($real === false || is_link($root) || !str_starts_with(basename($real), $prefix)) return;
    if (!str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) return;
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
register_shutdown_function(static function () use ($removeFixture, $fixture): void { $removeFixture($fixture); });

$libDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib';
$configDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create operator fixture.\n"); exit(2);
}
foreach (['bootstrap.php', 'tenancy.php', 'managed_customer.php', 'managed_customer_operator.php'] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . DIRECTORY_SEPARATOR . $file)) {
        fwrite(STDERR, "Could not copy operator fixture library.\n"); exit(2);
    }
}
$fixtureConfig = <<<'PHP'
<?php
return [
    'db' => ['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'unused','charset'=>'utf8mb4'],
    'managed_customer_dispatch' => [
        'enabled' => true,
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
    fwrite(STDERR, "Could not write operator fixture config.\n"); exit(2);
}
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($value, $encoding = null) { return strlen((string)$value); } }
if (!function_exists('mb_substr')) {
    function mb_substr($value, $start, $length = null, $encoding = null) {
        return substr((string)$value, (int)$start, $length === null ? null : (int)$length);
    }
}
require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer_operator.php';

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, status TEXT NOT NULL)');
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
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
    (1,'8west','8 West','active'),(2,'other','Other','active')");
$pdo->exec("INSERT INTO clients(tenant_id,name,notes) VALUES
    (1,'Unrelated Customer','do not output'),(1,'Legacy Active','preserve me'),
    (1," . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NAME) . "," . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NOTE) . "),
    (2,'Other Tenant Legacy','outside scope')");
$legacyId = (int)$pdo->query("SELECT id FROM clients WHERE tenant_id=1 AND name='Legacy Active'")->fetchColumn();
$reservedId = (int)$pdo->query('SELECT id FROM clients WHERE tenant_id=1 AND name=' . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NAME))->fetchColumn();
$otherId = (int)$pdo->query("SELECT id FROM clients WHERE tenant_id=2 AND name='Other Tenant Legacy'")->fetchColumn();
$pdo->exec("INSERT INTO agents(client_id) VALUES($legacyId)");
$pdo->exec("INSERT INTO enrollment_keys(client_id) VALUES($legacyId)");

$inspect = mp_managed_customer_operator_run(
    ['operator.php', 'inspect', '--tenant=8west', '--name=8 West IT'],
    $pdo
);
$inspectOutput = mp_managed_customer_operator_output($inspect['payload']);
operator_check($inspect['exit_code'] === 0 && $inspect['payload']['found'] === false
    && !str_contains($inspectOutput, 'Unrelated Customer') && !str_contains($inspectOutput, 'do not output'),
    'exact-name inspect returns only the targeted absence and no unrelated customer data');

$beforePlan = serialize([
    $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
]);
$createPlan = mp_managed_customer_operator_run(
    ['operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=plan'],
    $pdo
);
operator_check($createPlan['exit_code'] === 0 && $createPlan['payload']['eligible'] === true
    && $createPlan['payload']['confirmation_required'] === 'APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    ]) === $beforePlan,
    'create plan is an exact zero-write preflight with a target-bound confirmation');

$wrongConfirm = mp_managed_customer_operator_run(
    [
        'operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=apply',
        '--confirm=almost',
    ],
    $pdo
);
operator_check($wrongConfirm['exit_code'] === 2 && $wrongConfirm['payload']['error'] === 'invalid_arguments'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    ]) === $beforePlan,
    'apply refuses a non-exact confirmation before any write');

$created = mp_managed_customer_operator_run(
    [
        'operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT',
    ],
    $pdo
);
$createdCustomerId = (string)($created['payload']['customer_id'] ?? '');
$createdEventId = (string)($created['payload']['event_id'] ?? '');
operator_check($created['exit_code'] === 0 && $created['payload']['created'] === true
    && mp_managed_customer_uuidv4_valid($createdCustomerId)
    && mp_managed_customer_uuidv4_valid($createdEventId)
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE tenant_id=1 AND name='8 West IT'")->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE event_id='
        . $pdo->quote($createdEventId))->fetchColumn() === 1,
    'confirmed create atomically returns the new stable customer and frozen event ids');
$duplicateCreate = mp_managed_customer_operator_run(
    [
        'operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT',
    ],
    $pdo
);
operator_check($duplicateCreate['exit_code'] === 1 && $duplicateCreate['payload']['error'] === 'operation_refused'
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE tenant_id=1 AND name='8 West IT'")->fetchColumn() === 1,
    'one-shot create refuses an exact duplicate instead of choosing or duplicating it');

$adoptPlan = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=0', '--mode=plan',
    ],
    $pdo
);
operator_check($adoptPlan['exit_code'] === 0 && $adoptPlan['payload']['state'] === 'legacy_active'
    && (int)$pdo->query("SELECT suite_customer_version FROM clients WHERE id=$legacyId")->fetchColumn() === 0,
    'active-only adoption plan recognizes the exact legacy row without changing it');
$adopted = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $legacyId . ' :: 0 :: Legacy Active',
    ],
    $pdo
);
$adoptedCustomerId = (string)($adopted['payload']['customer_id'] ?? '');
$adoptionCount = (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($adoptedCustomerId))->fetchColumn();
operator_check($adopted['exit_code'] === 0 && $adopted['payload']['adopted'] === true
    && $adoptionCount === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM agents WHERE client_id=$legacyId")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$legacyId")->fetchColumn() === 1
    && $pdo->query("SELECT notes FROM clients WHERE id=$legacyId")->fetchColumn() === 'preserve me',
    'confirmed adoption preserves the active client and all local ownership rows');
$adoptRetry = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $legacyId . ' :: 0 :: Legacy Active',
    ],
    $pdo
);
operator_check($adoptRetry['exit_code'] === 0 && $adoptRetry['payload']['adopted'] === false
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($adoptedCustomerId))->fetchColumn() === $adoptionCount,
    'operator adoption retry is idempotent even though the original expectation was version zero');

$reservedAdopt = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$reservedId",
        '--expected-name=' . MP_HOUSE_RECLAIM_CLIENT_NAME, '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $reservedId . ' :: 0 :: ' . MP_HOUSE_RECLAIM_CLIENT_NAME,
    ],
    $pdo
);
$crossTenantAdopt = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$otherId",
        '--expected-name=Other Tenant Legacy', '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $otherId . ' :: 0 :: Other Tenant Legacy',
    ],
    $pdo
);
operator_check($reservedAdopt['exit_code'] === 1 && $crossTenantAdopt['exit_code'] === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$reservedId AND suite_customer_id IS NULL")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$otherId AND suite_customer_id IS NULL")->fetchColumn() === 1,
    'operator adoption preserves reserved-row and cross-tenant refusal gates');

$renamePlan = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=1', '--new-name=Legacy Renamed', '--mode=plan',
    ],
    $pdo
);
$renamed = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=1', '--new-name=Legacy Renamed', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: ' . $legacyId
            . ' :: 1 :: Legacy Active :: Legacy Renamed',
    ],
    $pdo
);
operator_check($renamePlan['exit_code'] === 0 && $renamePlan['payload']['state'] === 'rename'
    && $renamed['exit_code'] === 0 && $renamed['payload']['renamed'] === true
    && $renamed['payload']['customer_id'] === $adoptedCustomerId
    && $renamed['payload']['source_version'] === 2
    && $pdo->query("SELECT name FROM clients WHERE id=$legacyId")->fetchColumn() === 'Legacy Renamed',
    'plan/apply rename keeps the stable UUID and advances to active v2');
$renameNoop = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Renamed', '--expected-version=2', '--new-name=Legacy Renamed', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: ' . $legacyId
            . ' :: 2 :: Legacy Renamed :: Legacy Renamed',
    ],
    $pdo
);
operator_check($renameNoop['exit_code'] === 0 && $renameNoop['payload']['renamed'] === false
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($adoptedCustomerId))->fetchColumn() === 2,
    'operator exact rename no-op emits no third event');

$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-27 00:00:00'
    WHERE event_id=" . $pdo->quote($createdEventId));
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$createdCustomerId];
$replayArgs = [
    'operator.php', 'replay', '--tenant=8west', "--event-id=$createdEventId",
    "--customer-id=$createdCustomerId", '--expected-name=8 West IT', '--expected-version=1',
    '--expected-status=active',
];
$replaySenderCalls = 0;
$replaySender = static function (string $rawBody, ?string &$error, ?int &$status) use (&$replaySenderCalls): bool {
    $replaySenderCalls++;
    $status = 200;
    return true;
};
$beforeReplay = serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll());
$replayPlan = mp_managed_customer_operator_run(array_merge($replayArgs, ['--mode=plan']), $pdo, $replaySender);
$replayApply = mp_managed_customer_operator_run(array_merge(
    $replayArgs,
    [
        '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER REPLAY :: 8west :: ' . $createdEventId
            . ' :: ' . $createdCustomerId . ' :: 1 :: active :: 8 West IT',
    ]
), $pdo, $replaySender);
operator_check($replayPlan['exit_code'] === 0 && $replaySenderCalls === 1
    && $replayApply['exit_code'] === 0 && $replayApply['payload']['replayed'] === true
    && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $beforeReplay,
    'replay plan performs no external send and apply sends once without altering outbox state');

$secretFailureSender = static function (string $rawBody, ?string &$error, ?int &$status): bool {
    $error = 'customer-secret-token';
    $status = 503;
    return false;
};
$failedReplay = mp_managed_customer_operator_run(array_merge(
    $replayArgs,
    [
        '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER REPLAY :: 8west :: ' . $createdEventId
            . ' :: ' . $createdCustomerId . ' :: 1 :: active :: 8 West IT',
    ]
), $pdo, $secretFailureSender);
$failedOutput = mp_managed_customer_operator_output($failedReplay['payload']);
operator_check($failedReplay['exit_code'] === 1
    && $failedReplay['payload']['delivery_error'] === 'delivery_failed'
    && !str_contains($failedOutput, 'customer-secret-token')
    && strlen($failedOutput) <= MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES
    && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $beforeReplay,
    'failed replay output is bounded and sanitizes sender detail while keeping outbox byte-for-byte unchanged');

$invalidShape = mp_managed_customer_operator_run(
    ['operator.php', 'inspect', '--tenant=8west', '--tenant=other', '--name=8 West IT'],
    $pdo
);
operator_check($invalidShape['exit_code'] === 2 && $invalidShape['payload'] === [
    'ok'=>false, 'error'=>'invalid_arguments',
], 'duplicate or ambiguous operator options fail closed with one fixed error code');

operator_check(tenant_bound() === null, 'every operator success and refusal structurally clears tenant scope');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
