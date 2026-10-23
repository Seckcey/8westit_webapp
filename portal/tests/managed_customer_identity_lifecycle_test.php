<?php
/** Executed SQLite proof for the dark transactional identity lifecycle producer. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function mcil_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-identity-lifecycle-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function () use ($fixture, $tempParent, $prefix): void {
    $real = realpath($fixture);
    if ($real === false || is_link($fixture) || !str_starts_with(basename($real), $prefix)
        || !str_starts_with(
            str_replace('\\', '/', $real),
            str_replace('\\', '/', $tempParent) . '/'
        )) return;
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
register_shutdown_function($removeFixture);

$libDir = $fixture . '/portal/lib';
$configDir = $fixture . '/portal/config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php', 'tenancy.php', 'managed_customer.php',
    'suite_managed_provider.php', 'managed_customer_identity_v2.php', 'managed_customer_identity.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy fixture library.\n"); exit(2);
    }
}
$config = <<<'PHP'
<?php
return ['db'=>['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'','charset'=>'utf8mb4']];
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
require_once $libDir . '/managed_customer_identity.php';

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
$pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, is_active INTEGER NOT NULL DEFAULT 1, expires_at TEXT)');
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
$counts = static function () use ($pdo): array {
    return [
        (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn(),
        (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn(),
        (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings')->fetchColumn(),
        (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn(),
    ];
};

$beforeWrongProvider = $counts();
$wrongProviderRefused = false;
try {
    $write(2, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_create_client(
        $transactionPdo,
        2,
        'Wrong Provider Customer',
        'wrong-provider-customer',
        'reports@example.com',
        null
    ));
} catch (TenantLifecycleInvalid $e) { $wrongProviderRefused = true; }
mcil_check($wrongProviderRefused && $counts() === $beforeWrongProvider,
    'identity onboarding refuses every provider tenant except exact 8west before any write');

$created = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_create_client(
    $transactionPdo,
    1,
    '8 West Lifestyle',
    '8-west-lifestyle',
    ' Reports@Example.com ',
    null
));
$customerId = $created['customer_id'];
$clientId = $created['client_id'];
$v1 = json_decode((string)$pdo->query(
    'SELECT payload_json FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId) . ' AND source_version=1'
)->fetchColumn(), true);
$v2 = json_decode((string)$pdo->query(
    'SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId) . ' AND source_version=1'
)->fetchColumn(), true);
mcil_check($counts() === [1, 1, 1, 1]
    && is_array($v1) && is_array($v2)
    && $v1['customer_id'] === $v2['customer_id']
    && $v1['source_version'] === $v2['source_version']
    && $v1['display_name'] === $v2['display_name']
    && $v1['status'] === $v2['status']
    && $v1['event_id'] === $v2['event_id']
    && $v1['occurred_at'] === $v2['occurred_at']
    && $v2['provider_tenant_slug'] === '8west'
    && $v2['weekly_report_email'] === 'reports@example.com'
    && $v2['owner_invite_email'] === null,
    'one transaction freezes the client, v1 event, binding, and byte-linked v2 event');

$beforeDuplicateSlug = $counts();
$duplicateSlugRefused = false;
try {
    $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_create_client(
        $transactionPdo,
        1,
        'Duplicate Slug Customer',
        '8-west-lifestyle',
        'other-reports@example.com',
        null
    ));
} catch (Throwable $e) { $duplicateSlugRefused = true; }
mcil_check($duplicateSlugRefused && $counts() === $beforeDuplicateSlug
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE name='Duplicate Slug Customer'")->fetchColumn() === 0,
    'a binding collision rolls the new client and its Safeharbor event back together');

$pdo->exec("CREATE TRIGGER reject_identity_version_2 BEFORE INSERT ON managed_customer_identity_outbox
    WHEN NEW.source_version=2 BEGIN SELECT RAISE(ABORT,'test refusal'); END");
$renameRolledBack = false;
try {
    $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_rename_client(
        $transactionPdo,
        1,
        $clientId,
        '8 West Lifestyle',
        1,
        '8 West Lifestyle Test'
    ));
} catch (Throwable $e) { $renameRolledBack = true; }
mcil_check($renameRolledBack
    && $pdo->query("SELECT name FROM clients WHERE id=$clientId")->fetchColumn() === '8 West Lifestyle'
    && (int)$pdo->query("SELECT suite_customer_version FROM clients WHERE id=$clientId")->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId))->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId))->fetchColumn() === 1,
    'a refused identity rename insert rolls back the client and Safeharbor rename event');
$pdo->exec('DROP TRIGGER reject_identity_version_2');

$renamed = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_rename_client(
    $transactionPdo,
    1,
    $clientId,
    '8 West Lifestyle',
    1,
    '8 West Lifestyle Test'
));
$renameV1 = $pdo->query('SELECT event_id,payload_json FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($customerId) . ' AND source_version=2')->fetch();
$renameV2 = $pdo->query('SELECT event_id,payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($customerId) . ' AND source_version=2')->fetch();
mcil_check($renamed['renamed'] === true && $renamed['source_version'] === 2
    && is_array($renameV1) && is_array($renameV2)
    && $renameV1['event_id'] === $renameV2['event_id']
    && (json_decode((string)$renameV2['payload_json'], true)['display_name'] ?? null)
        === '8 West Lifestyle Test',
    'bound rename advances both destinations contiguously with one event identity');

$pdo->exec("INSERT INTO enrollment_keys(client_id,is_active,expires_at) VALUES
    ($clientId,1,NULL),($clientId,0,NULL),($clientId,1,'2020-01-01 00:00:00')");
$deleteKeysBefore=$pdo->query("SELECT * FROM enrollment_keys WHERE client_id=$clientId ORDER BY id")->fetchAll();
$pdo->exec("CREATE TRIGGER reject_identity_version_3 BEFORE INSERT ON managed_customer_identity_outbox
    WHEN NEW.source_version=3 BEGIN SELECT RAISE(ABORT,'test refusal'); END");
$deleteRolledBack = false;
try {
    $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_delete_client(
        $transactionPdo,
        1,
        $clientId
    ));
} catch (Throwable $e) { $deleteRolledBack = true; }
mcil_check($deleteRolledBack
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$clientId")->fetchColumn() === 1
    && $pdo->query("SELECT * FROM enrollment_keys WHERE client_id=$clientId ORDER BY id")->fetchAll()===$deleteKeysBefore
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId))->fetchColumn() === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId))->fetchColumn() === 2,
    'a refused identity delete insert restores the client, all setup keys and both event histories');
$pdo->exec('DROP TRIGGER reject_identity_version_3');

$deleted = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_delete_client(
    $transactionPdo,
    1,
    $clientId
));
$deleteV1 = $pdo->query('SELECT event_id,payload_json FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($customerId) . ' AND source_version=3')->fetch();
$deleteV2 = $pdo->query('SELECT event_id,payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($customerId) . ' AND source_version=3')->fetch();
mcil_check($deleted === ['ok'=>true, 'error'=>null]
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$clientId")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$clientId")->fetchColumn() === 0
    && is_array($deleteV1) && is_array($deleteV2)
    && $deleteV1['event_id'] === $deleteV2['event_id']
    && (json_decode((string)$deleteV2['payload_json'], true)['status'] ?? null) === 'inactive',
    'bound delete commits one matching inactive tombstone to each destination');

$unboundClientId = $write(2, static fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
    $transactionPdo,
    2,
    'Unbound Customer'
));
$unboundCustomerId = (string)$pdo->query(
    "SELECT suite_customer_id FROM clients WHERE id=$unboundClientId"
)->fetchColumn();
$unboundRename = $write(2, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_rename_client(
    $transactionPdo,
    2,
    $unboundClientId,
    'Unbound Customer',
    1,
    'Unbound Customer Renamed'
));
$unboundDelete = $write(2, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_delete_client(
    $transactionPdo,
    2,
    $unboundClientId
));
mcil_check($unboundRename['renamed'] === true && $unboundDelete['ok'] === true
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($unboundCustomerId))->fetchColumn() === 3
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($unboundCustomerId))->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($unboundCustomerId))->fetchColumn() === 0,
    'unbound customers keep their existing create, rename, and delete behavior in any tenant');

// Same-UUID restore of the removed bound customer above (v1 active, v2 rename, v3 inactive).
$historyRows = static fn(string $table): array => $pdo->query("SELECT * FROM $table WHERE suite_customer_id="
    . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll();
$retainedV1 = $historyRows('managed_customer_outbox');
$retainedV2 = $historyRows('managed_customer_identity_outbox');
$restore = static fn(string $name, int $version, string $slug, bool $apply): array => $write(1,
    static fn(PDO $transactionPdo): array => mp_managed_customer_identity_restore_client(
        $transactionPdo, 1, $customerId, $name, $version, $slug, $apply
    ));
$beforeRestorePlan = $counts();
$restorePlan = $restore('8 West Lifestyle Test', 3, '8-west-lifestyle', false);
mcil_check($restorePlan['outcome'] === 'eligible' && $restorePlan['source_version'] === 4
    && $restorePlan['identity_schema_version'] === 2 && $restorePlan['identity_outbox_id'] === 0
    && !array_key_exists('events', $restorePlan)
    && preg_match('/^[0-9a-f]{64}$/D', $restorePlan['history_sha256']) === 1
    && preg_match('/^[0-9a-f]{64}$/D', $restorePlan['identity_history_sha256']) === 1
    && $counts() === $beforeRestorePlan,
    'bound restore plan proves locked v1/v2 history and binding with no write');
$restoreRefusals = [
    ['8 West Lifestyle Test', 2, '8-west-lifestyle'],
    ['8 West Lifestyle', 3, '8-west-lifestyle'],
    ['8 West Lifestyle Test', 3, 'another-slug'],
];
$allRefused = true;
foreach ($restoreRefusals as [$refusedName, $refusedVersion, $refusedSlug]) {
    try {
        $restore($refusedName, $refusedVersion, $refusedSlug, true);
        $allRefused = false;
    } catch (TenantLifecycleInvalid $e) {}
}
mcil_check($allRefused && $counts() === $beforeRestorePlan,
    'bound restore refuses a stale version, changed name, or a different permanent slug');
$retainedInactiveAt = strtotime((string)json_decode((string)$retainedV1[2]['payload_json'], true)['occurred_at']);
$rolledBackRefused = 0;
foreach ([false, true] as $rolledBackApply) {
    try {
        $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_restore_client(
            $transactionPdo, 1, $customerId, '8 West Lifestyle Test', 3, '8-west-lifestyle', $rolledBackApply,
            $retainedInactiveAt - 3600
        ));
    } catch (TenantLifecycleInvalid $e) { $rolledBackRefused++; }
}
mcil_check($rolledBackRefused === 2 && $counts() === $beforeRestorePlan
    && $historyRows('managed_customer_outbox') === $retainedV1
    && $historyRows('managed_customer_identity_outbox') === $retainedV2,
    'a rolled-back clock refuses the bound restore on both channels before any write');

$pdo->exec("CREATE TRIGGER reject_restore_identity BEFORE INSERT ON managed_customer_identity_outbox
    WHEN NEW.source_version=4 BEGIN SELECT RAISE(ABORT,'test refusal'); END");
$restoreRolledBack = false;
try { $restore('8 West Lifestyle Test', 3, '8-west-lifestyle', true); } catch (Throwable $e) { $restoreRolledBack = true; }
mcil_check($restoreRolledBack && $counts() === $beforeRestorePlan
    && $historyRows('managed_customer_outbox') === $retainedV1
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id=' . $pdo->quote($customerId))->fetchColumn() === 0,
    'a refused ID mirror rolls back the restored client and its Safeharbor active event together');
$pdo->exec('DROP TRIGGER reject_restore_identity');

$restored = $restore('8 West Lifestyle Test', 3, '8-west-lifestyle', true);
$restoredV1 = $historyRows('managed_customer_outbox');
$restoredV2 = $historyRows('managed_customer_identity_outbox');
$restoredV1Event = json_decode((string)$restoredV1[3]['payload_json'], true);
$restoredV2Event = json_decode((string)$restoredV2[3]['payload_json'], true);
$restoredClient = $pdo->query('SELECT * FROM clients WHERE suite_customer_id=' . $pdo->quote($customerId))->fetch();
mcil_check($restored['outcome'] === 'created' && $restored['source_version'] === 4
    && is_array($restoredClient) && (int)$restoredClient['id'] === $restored['client_id']
    && (int)$restoredClient['id'] !== $clientId && $restoredClient['name'] === '8 West Lifestyle Test'
    && (int)$restoredClient['suite_customer_version'] === 4
    && array_slice($restoredV1, 0, 3) === $retainedV1 && array_slice($restoredV2, 0, 3) === $retainedV2
    && $restoredV1Event['event_id'] === $restored['event_id'] && $restoredV2Event['event_id'] === $restored['event_id']
    && $restoredV1Event['status'] === 'active' && $restoredV2Event['status'] === 'active'
    && $restoredV1Event['occurred_at'] === $restoredV2Event['occurred_at']
    && $restoredV2Event['schema_version'] === 2 && $restoredV2Event['identity_tenant_slug'] === '8-west-lifestyle'
    && $restoredV2Event['weekly_report_email'] === 'reports@example.com'
    && (int)$restored['identity_outbox_id'] === (int)$restoredV2[3]['id']
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($customerId))->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM enrollment_keys WHERE client_id=' . (int)$restoredClient['id'])->fetchColumn() === 0,
    'bound restore appends the same-event active v4 on both channels with frozen facts and no revived keys');
mcil_check(strcmp((string)$restoredV1Event['occurred_at'],
        (string)json_decode((string)$retainedV1[2]['payload_json'], true)['occurred_at']) >= 0,
    'the restored v4 occurrence does not precede the retained inactive v3');
$beforeRestoreReplay = serialize([$pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $historyRows('managed_customer_outbox'), $historyRows('managed_customer_identity_outbox')]);
$restoreReplay = $restore('8 West Lifestyle Test', 3, '8-west-lifestyle', true);
mcil_check($restoreReplay['outcome'] === 'existing' && $restoreReplay['event_id'] === $restored['event_id']
    && $restoreReplay['client_id'] === $restored['client_id']
    && $restoreReplay['identity_outbox_id'] === $restored['identity_outbox_id']
    && $restoreReplay['history_sha256'] === $restored['history_sha256']
    && $restoreReplay['identity_history_sha256'] === $restored['identity_history_sha256']
    && serialize([$pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $historyRows('managed_customer_outbox'), $historyRows('managed_customer_identity_outbox')]) === $beforeRestoreReplay,
    'an exact bound restore retry returns the same version, event and ID outbox row without writing');
$afterRestoreRename = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_rename_client(
    $transactionPdo, 1, (int)$restored['client_id'], '8 West Lifestyle Test', 4, '8 West Lifestyle'
));
mcil_check($afterRestoreRename['source_version'] === 5
    && count($historyRows('managed_customer_outbox')) === 5 && count($historyRows('managed_customer_identity_outbox')) === 5,
    'a restored customer continues with ordinary contiguous bound lifecycle events');

$unboundRemovedId = $write(1, static fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
    $transactionPdo, 1, 'Unbound Removed'
));
$unboundRemovedCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$unboundRemovedId")->fetchColumn();
$write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_delete_client($transactionPdo, 1, $unboundRemovedId));
$beforeUnboundRestore = $counts();
$unboundRefused = false;
try {
    $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_restore_client(
        $transactionPdo, 1, $unboundRemovedCustomer, 'Unbound Removed', 2, 'unbound-removed', true
    ));
} catch (TenantLifecycleInvalid $e) { $unboundRefused = true; }
mcil_check($unboundRefused && $counts() === $beforeUnboundRestore,
    'identity restore refuses a customer without its permanent binding instead of adopting one');

// Paired admission: one restore transaction writes both markers or neither, and a retry converges.
$pairedSource = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Paired Restore', 'paired-restore', 'paired@example.com', null));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$pairedSource['client_id']));
$pdo->exec('ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT NULL');
$partialSchemaRefused = false;
try {
    $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
        $tx, 1, (string)$pairedSource['customer_id'], 'Paired Restore', 2, 'paired-restore', false));
} catch (TenantLifecycleInvalid $e) { $partialSchemaRefused = str_contains($e->getMessage(), 'partial'); }
$pdo->exec('ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission TEXT NULL');
$pairedPlan = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, (string)$pairedSource['customer_id'], 'Paired Restore', 2, 'paired-restore', false));
$beforePaired = $counts();
$pdo->exec("CREATE TRIGGER reject_paired_identity BEFORE INSERT ON managed_customer_identity_outbox
    WHEN NEW.admission = 'restored' BEGIN SELECT RAISE(ABORT,'fixture refusal'); END");
$pairedRolledBack = false;
try {
    $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
        $tx, 1, (string)$pairedSource['customer_id'], 'Paired Restore', 2, 'paired-restore', true));
} catch (Throwable $e) { $pairedRolledBack = true; }
$afterRollback = $counts();
$pdo->exec('DROP TRIGGER reject_paired_identity');
$pairedRestored = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, (string)$pairedSource['customer_id'], 'Paired Restore', 2, 'paired-restore', true));
$pairedMarkers = static fn(string $table): array => $pdo->query('SELECT admission FROM ' . $table . ' WHERE suite_customer_id='
    . $pdo->quote((string)$pairedSource['customer_id']) . ' ORDER BY source_version')->fetchAll(PDO::FETCH_COLUMN);
mcil_check($partialSchemaRefused && $pairedPlan['outcome'] === 'eligible' && $pairedPlan['admits_on_apply'] === true
    && $pairedPlan['admitted'] === false && $pairedRolledBack && $afterRollback === $beforePaired
    && $pairedRestored['outcome'] === 'created' && $pairedRestored['admitted'] === true
    && $pairedMarkers('managed_customer_outbox') === [null, null, 'restored']
    && $pairedMarkers('managed_customer_identity_outbox') === [null, null, 'restored'],
    'a partial schema refuses; a refused ID mirror rolls the v1 marker back with it; the retry writes both markers');
// A60: the admitted restore freezes SH2 and ID4 bodies whose `admission` equals the stored marker.
$pairedBodies = array_map(static fn(string $table): array => json_decode((string)$pdo->query('SELECT payload_json FROM ' . $table
    . ' WHERE source_version=3 AND suite_customer_id=' . $pdo->quote((string)$pairedSource['customer_id']))->fetchColumn(),
    true, 16, JSON_THROW_ON_ERROR), ['managed_customer_outbox', 'managed_customer_identity_outbox']);
mcil_check($pairedPlan['identity_schema_version'] === 4 && $pairedRestored['identity_schema_version'] === 4
    && $pairedBodies[0]['schema_version'] === 2 && array_key_last($pairedBodies[0]) === 'admission'
    && $pairedBodies[0]['admission'] === 'restored'
    && $pairedBodies[1]['schema_version'] === 4 && array_key_last($pairedBodies[1]) === 'admission'
    && $pairedBodies[1]['admission'] === 'restored',
    'the admitted restore freezes SH2 and ID4 wires carrying the restored marker');

mcil_check(tenant_bound() === null, 'every lifecycle success and refusal clears the structural tenant scope');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
