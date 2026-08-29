<?php
/** Disposable MySQL 8 proof for transactional identity create/rename/delete behavior. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../tools/deploy/managed_customer_outbox_migration_contract.php';
require_once __DIR__ . '/../../tools/deploy/managed_customer_identity_outbox_migration_contract.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "identity lifecycle MySQL test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_identity_lifecycle';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived identity lifecycle schema is unsafe\n"); exit(2);
}
$quotedSchema = '`' . $schema . '`';
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
$admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
$admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
$pdo = new PDO(
    "mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",
    $user,
    $password,
    [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]
);
$pdo->exec("SET time_zone = '+00:00'");
register_shutdown_function(static function () use (&$pdo, &$admin, $quotedSchema): void {
    $pdo = null;
    if ($admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); } catch (Throwable $e) { }
    }
});

$passes = 0;
$failures = 0;
function mcil_mysql_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$pdo->exec("CREATE TABLE tenants (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(128) NOT NULL,
    status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
    PRIMARY KEY(id), UNIQUE KEY uq_tenants_slug(slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
$pdo->exec("CREATE TABLE clients (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    name VARCHAR(128) NOT NULL,
    notes TEXT NULL,
    PRIMARY KEY(id), UNIQUE KEY uq_clients_tenant_name(tenant_id,name),
    CONSTRAINT fk_clients_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
$pdo->exec("CREATE TABLE agents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL, PRIMARY KEY(id),
    CONSTRAINT fk_agents_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
$pdo->exec("CREATE TABLE enrollment_keys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL, PRIMARY KEY(id),
    CONSTRAINT fk_keys_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
    (1,'8west','8 West IT','active'),(2,'other-provider','Other Provider','active')");

$repoRoot = dirname(__DIR__, 2);
$v1Sql = (string)file_get_contents($repoRoot . '/' . MP_MCO_MIGRATION_REPO_PATH);
$v2Sql = (string)file_get_contents($repoRoot . '/' . MP_MCIO_MIGRATION_REPO_PATH);
mco_apply_statements($pdo, $schema, mco_split_statements(mco_exec_section($v1Sql)));
mcio_apply_statements($pdo, $schema, mcio_split_statements(mcio_exec_section($v2Sql)));

$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-identity-lifecycle-mysql-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function () use ($fixture, $tempParent, $prefix): void {
    $real = realpath($fixture);
    if ($real === false || is_link($fixture) || !str_starts_with(basename($real), $prefix)
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) return;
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
    fwrite(STDERR, "Could not create identity lifecycle fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php','tenancy.php','managed_customer.php',
    'managed_customer_identity_v2.php','managed_customer_identity.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy identity lifecycle fixture library.\n"); exit(2);
    }
}
$config = "<?php\nreturn ['db'=>['host'=>" . var_export($host, true)
    . ",'port'=>" . var_export($port, true) . ",'name'=>" . var_export($schema, true)
    . ",'user'=>" . var_export($user, true) . ",'pass'=>" . var_export($password, true)
    . ",'charset'=>'utf8mb4'],'tenancy'=>['mode'=>'pool']];\n";
if (file_put_contents($configDir . '/config.php', $config) !== strlen($config)) {
    fwrite(STDERR, "Could not write identity lifecycle fixture config.\n"); exit(2);
}
require_once $libDir . '/managed_customer_identity.php';

$write = static function (int $tenantId, callable $callback) use ($pdo): mixed {
    return tenant_scope(
        $tenantId,
        static fn(): mixed => mp_active_tenant_write($pdo, $tenantId, $callback)
    );
};
$wrongProviderRefused = false;
try {
    $write(2, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_create_client(
        $transactionPdo, 2, 'Wrong Provider', 'wrong-provider', 'reports@example.com', null
    ));
} catch (TenantLifecycleInvalid $e) { $wrongProviderRefused = true; }
mcil_mysql_check($wrongProviderRefused
    && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 0,
    'MySQL refuses non-8west identity onboarding before local writes');

$created = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_create_client(
    $transactionPdo, 1, 'MySQL Test Customer', 'mysql-test-customer',
    'reports@example.com', 'owner@example.com'
));
$clientId = $created['client_id'];
$customerId = $created['customer_id'];
mcil_mysql_check((int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 1,
    'MySQL commits the four-record identity onboarding unit');

$pdo->exec("CREATE TRIGGER trg_test_refuse_identity_v2
    BEFORE INSERT ON managed_customer_identity_outbox FOR EACH ROW
    FOLLOWS trg_mci_outbox_insert_guard
    BEGIN IF NEW.source_version=2 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test identity refusal';
    END IF; END");
$rolledBack = false;
try {
    $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_rename_client(
        $transactionPdo, 1, $clientId, 'MySQL Test Customer', 1, 'MySQL Test Customer Renamed'
    ));
} catch (PDOException $e) { $rolledBack = true; }
mcil_mysql_check($rolledBack
    && $pdo->query("SELECT name FROM clients WHERE id=$clientId")->fetchColumn() === 'MySQL Test Customer'
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 1,
    'MySQL rolls the local rename and v1 event back when v2 insertion refuses');
$pdo->exec('DROP TRIGGER trg_test_refuse_identity_v2');

$renamed = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_rename_client(
    $transactionPdo, 1, $clientId, 'MySQL Test Customer', 1, 'MySQL Test Customer Renamed'
));
$deleted = $write(1, static fn(PDO $transactionPdo): array => mp_managed_customer_identity_delete_client(
    $transactionPdo, 1, $clientId
));
$v1Events = $pdo->query('SELECT event_id,source_version,status FROM managed_customer_outbox
    WHERE suite_customer_id=' . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll();
$v2Events = $pdo->query('SELECT event_id,source_version,status FROM managed_customer_identity_outbox
    WHERE suite_customer_id=' . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll();
mcil_mysql_check($renamed['source_version'] === 2 && $deleted === ['ok'=>true,'error'=>null]
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$clientId")->fetchColumn() === 0
    && array_column($v1Events, 'event_id') === array_column($v2Events, 'event_id')
    && array_map('intval', array_column($v1Events, 'source_version')) === [1,2,3]
    && array_column($v1Events, 'status') === ['active','active','inactive']
    && array_column($v2Events, 'status') === ['active','active','inactive'],
    'MySQL keeps bound create, rename, and delete histories contiguous and identical by event id');

mcil_mysql_check(tenant_bound() === null, 'MySQL lifecycle test clears tenant scope');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
