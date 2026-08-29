<?php
/** Executed MySQL 8 test for the empty identity binding/outbox migration and dormant store. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../managed_customer_identity_outbox_migration_contract.php';

$host = getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('MILEPOST_TEST_DB_PORT') ?: '3306';
$user = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$pass = getenv('MILEPOST_TEST_DB_PASS');
$pass = $pass === false ? '' : $pass;
$name = getenv('MILEPOST_TEST_DB_NAME') ?: 'milepost_managed_customer_identity_test';
if (preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/', $name) !== 1
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "REFUSING: scratch DB name and MILEPOST_TEST_DB_ALLOW_DROP=YES are required.\n");
    exit(2);
}

$passes = 0;
$failures = 0;
function mci_db_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function mci_db_throws(callable $callback, string $class): bool
{
    try { $callback(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
}

$admin = null;
$pdo = null;
try {
    $admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: throwaway MySQL is required ({$e->getMessage()}).\n");
    exit(2);
}
register_shutdown_function(static function () use (&$pdo, &$admin, $name): void {
    $pdo = null;
    if ($admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $e) { }
    }
});

$pdo->exec("CREATE TABLE tenants (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(128) NOT NULL,
    status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
    PRIMARY KEY(id), UNIQUE KEY uq_tenants_slug(slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
$pdo->exec("CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, marker VARCHAR(32) NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE tenant_products (
    tenant_id INT UNSIGNED NOT NULL, product VARCHAR(32) NOT NULL,
    PRIMARY KEY(tenant_id,product)
) ENGINE=InnoDB");
$pdo->exec("INSERT INTO tenants (id,slug,name,status) VALUES
    (1,'8west','8 West IT','active'),(2,'lifestyle','8 West Lifestyle','active')");
$pdo->exec("INSERT INTO users (id,marker) VALUES (1,'untouched')");
$pdo->exec("INSERT INTO tenant_products (tenant_id,product) VALUES (1,'milepost')");
$protectedBefore = json_encode([
    $pdo->query('SELECT * FROM tenants ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM tenant_products ORDER BY tenant_id,product')->fetchAll(),
], JSON_THROW_ON_ERROR);

$root = dirname(__DIR__, 3);
$sql = (string)file_get_contents($root . '/' . MP_MCIO_MIGRATION_REPO_PATH);
$statements = mcio_split_statements(mcio_exec_section($sql));
$result = mcio_apply_statements($pdo, $name, $statements);
mci_db_check($result['resumed_from'] === 'S0'
    && $result['post']['recovery_state'] === 'S2'
    && $result['post']['binding_row_count'] === 0
    && $result['post']['outbox_row_count'] === 0,
    'fresh apply advances pristine S0 through empty binding S1 to exact empty S2');
mci_db_check(mci_db_throws(
        fn() => mcio_apply_statements($pdo, $name, $statements),
        UnexpectedValueException::class
    ),
    'a second raw apply requires the protected receipt instead of replaying DDL');

$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-mci-db-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function (string $rootDir) use ($tempParent, $prefix): void {
    $real = realpath($rootDir);
    if ($real === false || is_link($rootDir) || !str_starts_with(basename($real), $prefix)) return;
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
register_shutdown_function(static function () use ($removeFixture, $fixture): void {
    $removeFixture($fixture);
});
$libDir = $fixture . '/portal/lib';
$configDir = $fixture . '/portal/config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php','tenancy.php','managed_customer.php',
    'managed_customer_identity_v2.php','managed_customer_identity.php',
] as $file) {
    if (!copy($root . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy fixture library.\n"); exit(2);
    }
}
$config = "<?php\nreturn ['db'=>['host'=>" . var_export($host, true)
    . ",'port'=>" . var_export($port, true) . ",'name'=>" . var_export($name, true)
    . ",'user'=>" . var_export($user, true) . ",'pass'=>" . var_export($pass, true)
    . ",'charset'=>'utf8mb4'],'tenancy'=>['mode'=>'pool']];\n";
if (file_put_contents($configDir . '/config.php', $config) !== strlen($config)) {
    fwrite(STDERR, "Could not write fixture config.\n"); exit(2);
}
require_once $libDir . '/managed_customer_identity.php';

$customer = '01234567-89ab-4def-8abc-0123456789ab';
$event1 = '89abcdef-0123-4567-89ab-cdef01234567';
$event2 = '12345678-1234-4234-8234-123456789abc';
$payload1 = mp_managed_customer_identity_v2_payload(
    $customer, 1, '8 West Lifestyle', 'active', '8-west-lifestyle',
    'frank@go8west.com', null, $event1, 1609459200
);
$created = mp_managed_customer_identity_store($pdo, 2, $payload1, '2026-08-29 00:00:00');
$replayed = mp_managed_customer_identity_store($pdo, 2, array_reverse($payload1, true), '2030-01-01 00:00:00');
$payload2 = mp_managed_customer_identity_v2_payload(
    $customer, 2, '8 West Lifestyle Renamed', 'inactive', '8-west-lifestyle',
    'frank@go8west.com', null, $event2, 1609459201
);
$second = mp_managed_customer_identity_store($pdo, 2, $payload2, '2026-08-29 00:00:01');
mci_db_check($created['outcome'] === 'created' && $replayed['outcome'] === 'existing'
    && $replayed['id'] === $created['id'] && $second['source_version'] === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2,
    'active v1 atomically freezes one binding; exact replay is idempotent; inactive v2 appends history');

$binding = $pdo->query('SELECT * FROM managed_customer_identity_bindings')->fetch();
$rows = $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY source_version')->fetchAll();
mci_db_check(is_array($binding)
    && $binding['identity_tenant_slug'] === '8-west-lifestyle'
    && $binding['weekly_report_email'] === 'frank@go8west.com'
    && $binding['owner_invite_email'] === null
    && $binding['owner_role'] === 'client_owner'
    && array_column($rows, 'status') === ['active','inactive']
    && array_column($rows, 'payload_json') === [
        mp_managed_customer_identity_payload_json($payload1),
        mp_managed_customer_identity_payload_json($payload2),
    ], 'permanent slug, report-only contact, null invitation, role, and exact payload bytes are frozen');

$changed = mp_managed_customer_identity_v2_payload(
    $customer, 3, 'Changed Contact', 'active', '8-west-lifestyle',
    'different@example.com', null, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 1609459202
);
$gap = mp_managed_customer_identity_v2_payload(
    $customer, 4, 'Gap', 'active', '8-west-lifestyle',
    'frank@go8west.com', null, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 1609459203
);
mci_db_check(mci_db_throws(
        fn() => mp_managed_customer_identity_store($pdo, 2, $changed),
        TenantLifecycleInvalid::class
    ) && mci_db_throws(
        fn() => mp_managed_customer_identity_store($pdo, 2, $gap),
        TenantLifecycleInvalid::class
    ) && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2,
    'changed onboarding facts and skipped versions fail without adding history');

$directInsert = $pdo->prepare('INSERT INTO managed_customer_identity_outbox
    (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
    VALUES (?,?,?,?,?,?,?)');
$directChangedBlocked = mci_db_throws(
    fn() => $directInsert->execute([
        2,$customer,'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',3,'active',
        mp_managed_customer_identity_payload_json($changed),'2026-08-29 00:00:02',
    ]),
    PDOException::class
);
$directGapBlocked = mci_db_throws(
    fn() => $directInsert->execute([
        2,$customer,'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',4,'active',
        mp_managed_customer_identity_payload_json($gap),'2026-08-29 00:00:03',
    ]),
    PDOException::class
);
$invalidJsonBlocked = mci_db_throws(
    fn() => $directInsert->execute([
        2,$customer,'cccccccc-cccc-4ccc-8ccc-cccccccccccc',3,'active',
        '{not-json','2026-08-29 00:00:04',
    ]),
    PDOException::class
);
mci_db_check($directChangedBlocked && $directGapBlocked && $invalidJsonBlocked
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2,
    'database trigger independently refuses binding drift, version gaps, and malformed payload JSON');

$masterBlocked = mci_db_throws(fn() => $pdo->exec("INSERT INTO managed_customer_identity_bindings
    (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,owner_invite_email,owner_role)
    VALUES (1,'4ebaeefa-b101-47f8-ac76-e49ab309d272','master-customer','admin@8westit.com',NULL,'client_owner')"),
    PDOException::class);
$duplicateSlugBlocked = mci_db_throws(fn() => $pdo->exec("INSERT INTO managed_customer_identity_bindings
    (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,owner_invite_email,owner_role)
    VALUES (1,'dddddddd-dddd-4ddd-8ddd-dddddddddddd','8-west-lifestyle','admin@8westit.com',NULL,'client_owner')"),
    PDOException::class);
mci_db_check($masterBlocked && $duplicateSlugBlocked,
    'database independently blocks the master customer and reuse of a permanent identity slug');

$bindingUpdateBlocked = mci_db_throws(
    fn() => $pdo->exec("UPDATE managed_customer_identity_bindings
        SET weekly_report_email='changed@example.com' WHERE tenant_id=2"),
    PDOException::class
);
$bindingDeleteBlocked = mci_db_throws(
    fn() => $pdo->exec('DELETE FROM managed_customer_identity_bindings WHERE tenant_id=2'),
    PDOException::class
);
$eventUpdateBlocked = mci_db_throws(
    fn() => $pdo->exec("UPDATE managed_customer_identity_outbox SET status='active'
        WHERE tenant_id=2 AND source_version=2"),
    PDOException::class
);
$eventDeleteBlocked = mci_db_throws(
    fn() => $pdo->exec('DELETE FROM managed_customer_identity_outbox WHERE tenant_id=2'),
    PDOException::class
);
$deliveryUpdated = $pdo->exec("UPDATE managed_customer_identity_outbox
    SET attempts=1,error_code='http_503',http_status=503,next_attempt_at='2026-08-29 00:05:00'
    WHERE tenant_id=2 AND source_version=1");
mci_db_check($bindingUpdateBlocked && $bindingDeleteBlocked && $eventUpdateBlocked
    && $eventDeleteBlocked && $deliveryUpdated === 1
    && (int)$pdo->query('SELECT attempts FROM managed_customer_identity_outbox WHERE source_version=1')->fetchColumn() === 1,
    'binding and business history are immutable while bounded delivery bookkeeping remains mutable');

$protectedAfter = json_encode([
    $pdo->query('SELECT * FROM tenants ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM users ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM tenant_products ORDER BY tenant_id,product')->fetchAll(),
], JSON_THROW_ON_ERROR);
mci_db_check($protectedAfter === $protectedBefore,
    'migration and dormant store do not mutate tenants, users, or product grants');

$final = mcio_migration_snapshot($pdo, $name);
mci_db_check($final['recovery_state'] === 'S2'
    && $final['binding_row_count'] === 1 && $final['outbox_row_count'] === 2,
    'exact populated S2 remains recognizable without pretending it is an empty first apply');
$pdo->exec('DROP TRIGGER trg_mci_outbox_insert_guard');
$drift = mcio_migration_snapshot($pdo, $name);
mci_db_check($drift['recovery_state'] === 'DRIFT'
    && in_array('outbox trigger names mismatch', $drift['mismatches'], true),
    'missing database guard is explicit drift');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
