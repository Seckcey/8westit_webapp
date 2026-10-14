<?php
/** Disposable MySQL 8 runtime proof for managed-customer lifecycle and sender boundaries. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Re-enter this existing fixture as a barriered recovery/ordinary-dispatch child (synthetic DB only).
if (in_array($argv[3] ?? '', ['inactive-recovery', 'inactive-dispatch'], true)) {
    $fixtureRoot = realpath((string)getenv('MILEPOST_MANAGED_CUSTOMER_TEST_FIXTURE'));
    $tempRoot = realpath(sys_get_temp_dir());
    if ($fixtureRoot === false || $tempRoot === false
        || !str_starts_with($fixtureRoot, $tempRoot . DIRECTORY_SEPARATOR)
        || !str_starts_with(basename($fixtureRoot), 'milepost-managed-customer-mysql-test-')) exit(2);
    require_once $fixtureRoot . '/portal/lib/managed_customer_operator.php';
    try {
        $database = db();
        $database->exec('SET SESSION innodb_lock_wait_timeout=5');
        $scenario = (string)$argv[1]; $workerId = (int)$argv[2];
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $scenario) !== 1 || !in_array($workerId,[1,2],true)) exit(2);
        $expected = json_decode($argv[4], true, 8, JSON_THROW_ON_ERROR);
        $log = (string)$argv[5];
        if (realpath(dirname($log)) !== $fixtureRoot . '/runtime' || !str_starts_with(basename($log),'delivery-')) exit(2);
        $database->prepare('INSERT INTO managed_customer_test_barrier_ready(scenario,worker_id) VALUES(?,?)')
            ->execute([$scenario,$workerId]);
        $barrier=$database->prepare('SELECT released FROM managed_customer_test_barriers WHERE scenario=?');
        $deadline=microtime(true)+15;
        do {
            $barrier->execute([$scenario]); if((int)$barrier->fetchColumn()===1) break;
            if(microtime(true)>$deadline) throw new RuntimeException('barrier timeout');
            usleep(20000);
        } while(true);
        $CONFIG['managed_customer_dispatch']['tenant_slugs']=['8west'];
        $CONFIG['managed_customer_dispatch']['customer_ids']=$argv[3]==='inactive-dispatch' ? [$expected['customer_id']] : [];
        $sender=static function (string $raw, ?string &$error, ?int &$status) use($log,$expected): bool {
            if(hash('sha256',$raw)!==$expected['payload_sha256']) throw new RuntimeException('changed body');
            if(file_put_contents($log, $expected['event_id']."\n", FILE_APPEND|LOCK_EX)===false) throw new RuntimeException('log failed');
            $status=200; return true;
        };
        try {
            if ($argv[3] === 'inactive-dispatch') {
                $result=tenant_scope(1, static fn(): array => mp_managed_customer_dispatch_due($database,10,$sender));
            } else {
                $confirmation=mp_managed_customer_operator_confirmation('deliver-inactive-event','8west',
                    (string)$expected['outbox_id'],$expected['event_id'],$expected['customer_id'],
                    (string)$expected['source_version'],'inactive',$expected['display_name'],$expected['payload_sha256']);
                $result=mp_managed_customer_operator_run([
                    'operator.php','deliver-inactive-event','--tenant=8west',
                    '--outbox-id='.$expected['outbox_id'],'--event-id='.$expected['event_id'],
                    '--customer-id='.$expected['customer_id'],'--expected-version='.$expected['source_version'],
                    '--expected-status=inactive','--expected-name='.$expected['display_name'],
                    '--expected-payload-sha256='.$expected['payload_sha256'],'--mode=apply','--confirm='.$confirmation,
                ],$database,$sender);
            }
        } catch(TenantLifecycleInvalid $error) { $result=['refused'=>true]; }
        echo json_encode(['ok'=>true,'result'=>$result]), "\n"; exit(0);
    } catch(Throwable $error) { fwrite(STDERR,"inactive worker failed\n"); exit(1); }
}

require_once __DIR__ . '/../../tools/deploy/managed_customer_outbox_migration_contract.php';
require_once __DIR__ . '/../../tools/deploy/managed_customer_identity_outbox_migration_contract.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "managed-customer runtime test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_managed_customer_runtime';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived managed-customer runtime schema is unsafe\n"); exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$failures = 0;
function managed_mysql_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function managed_mysql_throws(callable $operation, string $class): bool
{
    try { $operation(); } catch (Throwable $e) {
        if ($e instanceof $class) return true;
        fwrite(STDERR, 'unexpected managed-customer exception class: ' . get_class($e) . "\n");
        return false;
    }
    fwrite(STDERR, "expected managed-customer exception was not raised\n");
    return false;
}

/** @return array{process:resource,pipes:array<int,resource>} */
function managed_mysql_start_worker(string $workerPath, array $arguments, array $environment): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open(
        array_merge([PHP_BINARY, $workerPath], $arguments),
        $descriptors,
        $pipes,
        null,
        $environment
    );
    if (!is_resource($process)) throw new RuntimeException('managed-customer worker did not start');
    fclose($pipes[0]);
    return ['process'=>$process, 'pipes'=>$pipes];
}

/** @param array{process:resource,pipes:array<int,resource>} $worker */
function managed_mysql_finish_worker(array $worker): array
{
    $stdout = stream_get_contents($worker['pipes'][1]);
    $stderr = stream_get_contents($worker['pipes'][2]);
    fclose($worker['pipes'][1]);
    fclose($worker['pipes'][2]);
    $exitCode = proc_close($worker['process']);
    $payload = json_decode((string)$stdout, true);
    if ($exitCode !== 0 || !is_array($payload) || ($payload['ok'] ?? null) !== true) {
        throw new RuntimeException('managed-customer worker failed');
    }
    if ($stderr !== '') throw new RuntimeException('managed-customer worker emitted diagnostics');
    return $payload;
}

/**
 * Start two workers behind a database barrier while a third connection holds the tenant registry
 * row. Both workers must be observed waiting for that same row before it is released.
 *
 * @return array{0:array,1:array}
 */
function managed_mysql_run_locked_pair(
    PDO $coordinator,
    PDO $locker,
    string $schema,
    string $scenario,
    string $workerPath,
    array $workerOneArguments,
    array $workerTwoArguments,
    array $environment
): array {
    $coordinator->prepare('DELETE FROM managed_customer_test_barrier_ready WHERE scenario=?')
        ->execute([$scenario]);
    $coordinator->prepare('DELETE FROM managed_customer_test_barriers WHERE scenario=?')
        ->execute([$scenario]);
    $coordinator->prepare(
        'INSERT INTO managed_customer_test_barriers (scenario,released) VALUES (?,0)'
    )->execute([$scenario]);

    if (!$locker->beginTransaction()) throw new RuntimeException('managed-customer lock did not start');
    $tenantLock = $locker->query("SELECT status FROM tenants WHERE id=1 FOR UPDATE");
    if (!$tenantLock instanceof PDOStatement || $tenantLock->fetchColumn() !== 'active') {
        $locker->rollBack();
        throw new RuntimeException('managed-customer tenant lock failed');
    }

    $workers = [];
    try {
        $workers[] = managed_mysql_start_worker(
            $workerPath,
            array_merge([$scenario, '1'], $workerOneArguments),
            $environment
        );
        $workers[] = managed_mysql_start_worker(
            $workerPath,
            array_merge([$scenario, '2'], $workerTwoArguments),
            $environment
        );

        $ready = $coordinator->prepare(
            'SELECT COUNT(*) FROM managed_customer_test_barrier_ready WHERE scenario=?'
        );
        $deadline = microtime(true) + 15.0;
        do {
            $ready->execute([$scenario]);
            if ((int)$ready->fetchColumn() === 2) break;
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('managed-customer workers did not reach the barrier');
            }
            usleep(20000);
        } while (true);

        $coordinator->prepare('UPDATE managed_customer_test_barriers SET released=1 WHERE scenario=?')
            ->execute([$scenario]);
        $deadline = microtime(true) + 15.0;
        $waiters = $coordinator->prepare(
            'SELECT COUNT(*)
               FROM performance_schema.data_lock_waits waits
               JOIN performance_schema.data_locks requested
                 ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
              WHERE requested.OBJECT_SCHEMA = ? AND requested.OBJECT_NAME = ?'
        );
        do {
            $waiters->execute([$schema, 'tenants']);
            if ((int)$waiters->fetchColumn() >= 2) break;
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('managed-customer workers did not contend on the tenant lock');
            }
            usleep(20000);
        } while (true);

        if (!$locker->commit()) throw new RuntimeException('managed-customer tenant lock did not release');
        return [
            managed_mysql_finish_worker($workers[0]),
            managed_mysql_finish_worker($workers[1]),
        ];
    } finally {
        if ($locker->inTransaction()) $locker->rollBack();
        foreach ($workers as $worker) {
            if (is_resource($worker['process'])) @proc_terminate($worker['process']);
            foreach ($worker['pipes'] as $pipe) {
                if (is_resource($pipe)) @fclose($pipe);
            }
        }
    }
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-mysql-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function () use ($fixture, $tempParent, $prefix): void {
    $real = realpath($fixture);
    if ($real === false || is_link($fixture) || !str_starts_with(basename($real), $prefix)) return;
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
register_shutdown_function($removeFixture);
$managedMysqlStage = 'setup';

try {
    $options = [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ];
    $admin = new PDO($serverDsn, $user, $password, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants (
        id INT UNSIGNED NOT NULL, slug VARCHAR(64) NOT NULL, name VARCHAR(128) NOT NULL,
        status VARCHAR(16) NOT NULL, PRIMARY KEY(id), UNIQUE KEY uq_tenants_slug(slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE clients (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL,
        name VARCHAR(128) NOT NULL, notes TEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(id), UNIQUE KEY uq_clients_tenant_name(tenant_id,name),
        CONSTRAINT fk_clients_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE agents (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL, PRIMARY KEY(id),
        KEY ix_agents_client(client_id),
        CONSTRAINT fk_agents_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE enrollment_keys (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL, PRIMARY KEY(id),
        KEY ix_enrollment_keys_client(client_id),
        CONSTRAINT fk_enrollment_keys_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    $migration = file_get_contents($repoRoot . '/portal/db/migrations/2026-08-26_managed_customer_outbox.sql');
    if (!is_string($migration)) throw new RuntimeException('migration unavailable');
    $statements = mco_split_statements(mco_exec_section($migration));
    if (count($statements) !== 4 || !mco_payload_shape_ok($statements)) {
        throw new RuntimeException('migration payload shape changed');
    }
    foreach ($statements as $statement) $pdo->exec($statement);
    $identityMigration = file_get_contents(
        $repoRoot . '/portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql'
    );
    if (!is_string($identityMigration)) throw new RuntimeException('identity migration unavailable');
    mcio_apply_statements(
        $pdo,
        $schema,
        mcio_split_statements(mcio_exec_section($identityMigration))
    );
    $pdo->exec('CREATE TABLE managed_customer_test_barriers (
        scenario VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        released TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY(scenario)
    ) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE managed_customer_test_barrier_ready (
        scenario VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        worker_id TINYINT UNSIGNED NOT NULL,
        PRIMARY KEY(scenario,worker_id)
    ) ENGINE=InnoDB');

    $libDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib';
    $configDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'config';
    if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
        throw new RuntimeException('fixture directory unavailable');
    }
    foreach ([
        'bootstrap.php',
        'customer_signup.php',
        'tenancy.php',
        'managed_customer.php',
        'suite_managed_provider.php', 'managed_customer_identity_v2.php',
        'managed_customer_identity.php',
        'installer_delivery.php',
        'managed_customer_operator.php',
    ] as $file) {
        if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . DIRECTORY_SEPARATOR . $file)) {
            throw new RuntimeException('fixture library unavailable');
        }
    }
    $config = [
        'db' => [
            'host'=>$host, 'port'=>$port, 'name'=>$schema, 'user'=>$user,
            'pass'=>$password, 'charset'=>'utf8mb4',
        ],
        'managed_customer_dispatch' => [
            'enabled'=>true,
            'tenant_slugs'=>[],
            'customer_ids'=>[],
            'tenant_wide_slugs'=>[],
            'endpoint'=>'https://safeharbor.example.invalid/api/svc/customers.php',
            'hmac_secret'=>str_repeat('a', 64),
            'timeout_seconds'=>1,
        ],
    ];
    $configSource = "<?php\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($configDir . DIRECTORY_SEPARATOR . 'config.php', $configSource) !== strlen($configSource)) {
        throw new RuntimeException('fixture config unavailable');
    }
    require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer.php';
    require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer_identity.php';
    $locker = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $locker->exec("SET time_zone = '+00:00'");
    $workerPath = $repoRoot . '/portal/tests/managed_customer_mysql_worker.php';
    $workerEnvironment = array_merge(
        is_array(getenv()) ? getenv() : [],
        ['MILEPOST_MANAGED_CUSTOMER_TEST_FIXTURE'=>$fixture]
    );

    $pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
        (1,'8west','8 West','active'),(2,'other','Other','active')");
    $insertClient = $pdo->prepare('INSERT INTO clients(tenant_id,name,notes) VALUES(?,?,?)');
    $insertClient->execute([1, 'Legacy Active', 'preserve me']);
    $legacyId = (int)$pdo->lastInsertId();
    $insertClient->execute([1, MP_HOUSE_RECLAIM_CLIENT_NAME, MP_HOUSE_RECLAIM_CLIENT_NOTE]);
    $reservedId = (int)$pdo->lastInsertId();
    $insertClient->execute([2, 'Other Tenant Legacy', 'outside scope']);
    $otherTenantId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO agents(client_id) VALUES($legacyId)");
    $pdo->exec("INSERT INTO enrollment_keys(client_id) VALUES($legacyId)");

    tenant_bind(1);
    $adopted = mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
            $transactionPdo, 1, $legacyId, 'Legacy Active'
        ));
    $adoptRetry = mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
            $transactionPdo, 1, $legacyId, 'Legacy Active'
        ));
    managed_mysql_check($adopted['adopted'] === true && $adoptRetry['adopted'] === false
        && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$legacyId AND name='Legacy Active'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM agents WHERE client_id=$legacyId")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$legacyId")->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote((string)$adopted['customer_id']))->fetchColumn() === 1,
        'MySQL active-only adoption is atomic, preserving, and idempotent');

    managed_mysql_check(managed_mysql_throws(
        fn() => mp_active_tenant_write($pdo, 1,
            fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
                $transactionPdo, 1, $reservedId, MP_HOUSE_RECLAIM_CLIENT_NAME
            )),
        TenantLifecycleInvalid::class
    ) && managed_mysql_throws(
        fn() => mp_active_tenant_write($pdo, 1,
            fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
                $transactionPdo, 1, $otherTenantId, 'Other Tenant Legacy'
            )),
        TenantLifecycleInvalid::class
    ), 'MySQL row locks retain reserved-row and cross-tenant adoption refusals');

    $renamed = mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
            $transactionPdo, 1, $legacyId, 'Legacy Active', 1, 'Legacy Renamed'
        ));
    managed_mysql_check($renamed['renamed'] === true && $renamed['source_version'] === 2
        && $renamed['customer_id'] === $adopted['customer_id']
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote((string)$adopted['customer_id']))->fetchColumn() === 2,
        'MySQL rename preserves identity and freezes sequential active v2');

    $managedMysqlStage = 'create_race';
    $createPair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'create_race',
        $workerPath,
        ['create', 'Concurrent Create'],
        ['create', 'Concurrent Create'],
        $workerEnvironment
    );
    $createdWorkers = array_values(array_filter(
        $createPair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'created'
    ));
    $createRefusals = array_values(array_filter(
        $createPair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'refused'
    ));
    $concurrentCreated = $pdo->query(
        "SELECT id,suite_customer_id,suite_customer_version FROM clients
          WHERE tenant_id=1 AND name='Concurrent Create'"
    )->fetchAll();
    $concurrentCreatedCustomerId = (string)($concurrentCreated[0]['suite_customer_id'] ?? '');
    managed_mysql_check(count($createdWorkers) === 1 && count($createRefusals) === 1
        && count($concurrentCreated) === 1
        && mp_managed_customer_uuidv4_valid($concurrentCreatedCustomerId)
        && (int)$concurrentCreated[0]['suite_customer_version'] === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote($concurrentCreatedCustomerId))->fetchColumn() === 1,
        'two MySQL operator creates serialize into one v1 customer and one exact-name refusal');

    $insertClient->execute([1, 'Concurrent Adopt', 'concurrency fixture']);
    $concurrentClientId = (int)$pdo->lastInsertId();
    $managedMysqlStage = 'adopt_race';
    $adoptPair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'adopt_race',
        $workerPath,
        ['adopt', (string)$concurrentClientId, 'Concurrent Adopt'],
        ['adopt', (string)$concurrentClientId, 'Concurrent Adopt'],
        $workerEnvironment
    );
    $adoptedWorkers = array_values(array_filter(
        $adoptPair,
        static fn(array $result): bool => ($result['adopted'] ?? null) === true
    ));
    $retryWorkers = array_values(array_filter(
        $adoptPair,
        static fn(array $result): bool => ($result['adopted'] ?? null) === false
    ));
    $concurrentCustomerId = (string)($adoptPair[0]['customer_id'] ?? '');
    managed_mysql_check(count($adoptedWorkers) === 1 && count($retryWorkers) === 1
        && mp_managed_customer_uuidv4_valid($concurrentCustomerId)
        && ($adoptPair[1]['customer_id'] ?? null) === $concurrentCustomerId
        && (int)$pdo->query("SELECT suite_customer_version FROM clients WHERE id=$concurrentClientId")
            ->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote($concurrentCustomerId))->fetchColumn() === 1,
        'two MySQL connections serialize same-row adoption into one v1 and one idempotent retry');

    $managedMysqlStage = 'rename_race';
    $renamePair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'rename_race',
        $workerPath,
        ['rename', (string)$concurrentClientId, 'Concurrent Adopt', '1', 'Concurrent Renamed'],
        ['rename', (string)$concurrentClientId, 'Concurrent Adopt', '1', 'Concurrent Renamed'],
        $workerEnvironment
    );
    $renamedWorkers = array_values(array_filter(
        $renamePair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'renamed'
    ));
    $staleWorkers = array_values(array_filter(
        $renamePair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'stale_refused'
    ));
    $concurrentRow = $pdo->query(
        "SELECT name,suite_customer_version FROM clients WHERE id=$concurrentClientId"
    )->fetch();
    managed_mysql_check(count($renamedWorkers) === 1 && count($staleWorkers) === 1
        && is_array($concurrentRow) && $concurrentRow['name'] === 'Concurrent Renamed'
        && (int)$concurrentRow['suite_customer_version'] === 2
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote($concurrentCustomerId))->fetchColumn() === 2,
        'two MySQL connections serialize same-version rename into one v2 and one stale refusal');

    $identityUpgradeId = mp_active_tenant_write(
        $pdo,
        1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo,
            1,
            'Identity Upgrade Legacy',
            'preserve identity-upgrade notes'
        )
    );
    $identityUpgradeCustomer = (string)$pdo->query(
        "SELECT suite_customer_id FROM clients WHERE id=$identityUpgradeId"
    )->fetchColumn();
    mp_active_tenant_write(
        $pdo,
        1,
        fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
            $transactionPdo,
            1,
            $identityUpgradeId,
            'Identity Upgrade Legacy',
            1,
            'Identity Upgrade Current'
        )
    );
    $identityUpgradeV1Before = serialize($pdo->query(
        'SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($identityUpgradeCustomer) . ' ORDER BY source_version'
    )->fetchAll());
    $managedMysqlStage = 'identity_upgrade_race';
    $identityUpgradePair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'identity_upgrade_race',
        $workerPath,
        [
            'identity-upgrade',(string)$identityUpgradeId,$identityUpgradeCustomer,
            'Identity Upgrade Current','2','identity-upgrade-current',
            'reports@example.com','owner@example.com',
        ],
        [
            'identity-upgrade',(string)$identityUpgradeId,$identityUpgradeCustomer,
            'Identity Upgrade Current','2','identity-upgrade-current',
            'reports@example.com','owner@example.com',
        ],
        $workerEnvironment
    );
    $identityUpgradeCreated = array_values(array_filter(
        $identityUpgradePair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'created'
    ));
    $identityUpgradeExisting = array_values(array_filter(
        $identityUpgradePair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'existing'
    ));
    $identityUpgradeV2 = $pdo->query(
        'SELECT event_id,source_version,payload_json FROM managed_customer_identity_outbox
          WHERE suite_customer_id=' . $pdo->quote($identityUpgradeCustomer)
        . ' ORDER BY source_version'
    )->fetchAll();
    $identityUpgradeV1 = $pdo->query(
        'SELECT event_id,source_version FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($identityUpgradeCustomer) . ' ORDER BY source_version'
    )->fetchAll();
    $identityUpgradeClient = $pdo->query(
        "SELECT name,notes,suite_customer_id,suite_customer_version FROM clients WHERE id=$identityUpgradeId"
    )->fetch();
    managed_mysql_check(count($identityUpgradeCreated) === 1 && count($identityUpgradeExisting) === 1
        && is_array($identityUpgradeClient)
        && $identityUpgradeClient['name'] === 'Identity Upgrade Current'
        && $identityUpgradeClient['notes'] === 'preserve identity-upgrade notes'
        && $identityUpgradeClient['suite_customer_id'] === $identityUpgradeCustomer
        && (int)$identityUpgradeClient['suite_customer_version'] === 2
        && serialize($pdo->query(
            'SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote($identityUpgradeCustomer) . ' ORDER BY source_version'
        )->fetchAll()) === $identityUpgradeV1Before
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE suite_customer_id='
            . $pdo->quote($identityUpgradeCustomer))->fetchColumn() === 1
        && count($identityUpgradeV2) === 2
        && array_column($identityUpgradeV2, 'event_id') === array_column($identityUpgradeV1, 'event_id')
        && array_map('intval', array_column($identityUpgradeV2, 'source_version')) === [1,2],
        'two MySQL upgrades serialize into one atomic v2 backfill and one exact no-op replay');

    $slugRaceAlphaId = mp_active_tenant_write(
        $pdo, 1, fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo, 1, 'Identity Slug Alpha'
        )
    );
    $slugRaceBetaId = mp_active_tenant_write(
        $pdo, 1, fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo, 1, 'Identity Slug Beta'
        )
    );
    $slugRaceAlphaCustomer = (string)$pdo->query(
        "SELECT suite_customer_id FROM clients WHERE id=$slugRaceAlphaId"
    )->fetchColumn();
    $slugRaceBetaCustomer = (string)$pdo->query(
        "SELECT suite_customer_id FROM clients WHERE id=$slugRaceBetaId"
    )->fetchColumn();
    $managedMysqlStage = 'identity_slug_race';
    $identitySlugPair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'identity_slug_race',
        $workerPath,
        [
            'identity-upgrade',(string)$slugRaceAlphaId,$slugRaceAlphaCustomer,
            'Identity Slug Alpha','1','one-permanent-identity-slug','alpha@example.com','-',
        ],
        [
            'identity-upgrade',(string)$slugRaceBetaId,$slugRaceBetaCustomer,
            'Identity Slug Beta','1','one-permanent-identity-slug','beta@example.com','-',
        ],
        $workerEnvironment
    );
    $identitySlugWinners = array_values(array_filter(
        $identitySlugPair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'created'
    ));
    $identitySlugRefusals = array_values(array_filter(
        $identitySlugPair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'refused'
    ));
    managed_mysql_check(count($identitySlugWinners) === 1 && count($identitySlugRefusals) === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM managed_customer_identity_bindings
            WHERE identity_tenant_slug='one-permanent-identity-slug'")->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox
            WHERE suite_customer_id IN (' . $pdo->quote($slugRaceAlphaCustomer) . ','
            . $pdo->quote($slugRaceBetaCustomer) . ')')->fetchColumn() === 1,
        'two MySQL customers racing for one permanent slug produce one binding and one refusal');

    $pdo->exec("UPDATE managed_customer_identity_outbox
        SET delivered_at='2026-08-29 02:00:00',error_code='transport_error',http_status=500
        WHERE suite_customer_id=" . $pdo->quote($identityUpgradeCustomer) . ' AND source_version=1');
    $tamperedIdentityReplay = managed_mysql_throws(
        fn() => mp_active_tenant_write(
            $pdo,
            1,
            fn(PDO $transactionPdo): array => mp_managed_customer_identity_upgrade_client(
                $transactionPdo,1,$identityUpgradeId,$identityUpgradeCustomer,
                'Identity Upgrade Current',2,'identity-upgrade-current',
                'reports@example.com','owner@example.com',true
            )
        ),
        TenantLifecycleInvalid::class
    );
    managed_mysql_check($tamperedIdentityReplay,
        'MySQL replay refuses impossible identity delivery-state tampering');

    $renameAlphaId = mp_active_tenant_write(
        $pdo,
        1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo,
            1,
            'Rename Alpha'
        )
    );
    $renameBetaId = mp_active_tenant_write(
        $pdo,
        1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo,
            1,
            'Rename Beta'
        )
    );
    $managedMysqlStage = 'name_collision_race';
    $renameCollisionPair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'name_collision_race',
        $workerPath,
        ['rename', (string)$renameAlphaId, 'Rename Alpha', '1', 'Shared Rename'],
        ['rename', (string)$renameBetaId, 'Rename Beta', '1', 'Shared Rename'],
        $workerEnvironment
    );
    $collisionWinners = array_values(array_filter(
        $renameCollisionPair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'renamed'
    ));
    $collisionRefusals = array_values(array_filter(
        $renameCollisionPair,
        static fn(array $result): bool => ($result['outcome'] ?? null) === 'stale_refused'
    ));
    $collisionCustomerIds = $pdo->query(
        "SELECT suite_customer_id FROM clients WHERE id IN ($renameAlphaId,$renameBetaId) ORDER BY id"
    )->fetchAll(PDO::FETCH_COLUMN);
    $collisionEventCount = 0;
    foreach ($collisionCustomerIds as $collisionCustomerId) {
        $collisionEventCount += (int)$pdo->query(
            'SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote((string)$collisionCustomerId)
        )->fetchColumn();
    }
    managed_mysql_check(count($collisionWinners) === 1 && count($collisionRefusals) === 1
        && (int)$pdo->query(
            "SELECT COUNT(*) FROM clients WHERE tenant_id=1 AND name='Shared Rename'"
        )->fetchColumn() === 1
        && (int)$pdo->query(
            "SELECT COUNT(*) FROM clients WHERE id IN ($renameAlphaId,$renameBetaId)
              AND suite_customer_version=2"
        )->fetchColumn() === 1
        && $collisionEventCount === 3,
        'two MySQL operator renames to one name serialize into one v2 and no ambiguous duplicate');

    $concurrentDispatchId = mp_active_tenant_write(
        $pdo,
        1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo,
            1,
            'Concurrent Dispatch'
        )
    );
    $concurrentDispatchCustomerId = (string)$pdo->query(
        "SELECT suite_customer_id FROM clients WHERE id=$concurrentDispatchId"
    )->fetchColumn();
    $runtimeDir = $fixture . DIRECTORY_SEPARATOR . 'runtime';
    if (!mkdir($runtimeDir, 0700, true)) throw new RuntimeException('runtime fixture unavailable');
    $deliveryLog = $runtimeDir . DIRECTORY_SEPARATOR . 'delivery-' . bin2hex(random_bytes(8)) . '.log';
    if (file_put_contents($deliveryLog, '') !== 0) {
        throw new RuntimeException('delivery fixture unavailable');
    }
    $managedMysqlStage = 'dispatch_race';
    $dispatchPair = managed_mysql_run_locked_pair(
        $pdo,
        $locker,
        $schema,
        'dispatch_race',
        $workerPath,
        ['dispatch', $concurrentDispatchCustomerId, $deliveryLog],
        ['dispatch', $concurrentDispatchCustomerId, $deliveryLog],
        $workerEnvironment
    );
    $sentWorkers = array_values(array_filter(
        $dispatchPair,
        static fn(array $result): bool => ($result['result'] ?? null)
            === ['due'=>1, 'sent'=>1, 'failed'=>0, 'dead'=>0]
    ));
    $idleWorkers = array_values(array_filter(
        $dispatchPair,
        static fn(array $result): bool => ($result['result'] ?? null)
            === ['due'=>0, 'sent'=>0, 'failed'=>0, 'dead'=>0]
    ));
    $deliveryLines = file($deliveryLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    managed_mysql_check(count($sentWorkers) === 1 && count($idleWorkers) === 1
        && is_array($deliveryLines) && count($deliveryLines) === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote($concurrentDispatchCustomerId)
            . ' AND delivered_at IS NOT NULL AND attempts=0')->fetchColumn() === 1,
        'two MySQL dispatchers select one candidate concurrently but deliver it exactly once');

    $managedMysqlStage = 'allowlist_and_replay';
    $otherManagedId = mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo, 1, 'Unapproved Managed Customer'
        ));
    $otherCustomerId = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$otherManagedId")
        ->fetchColumn();
    $dispatchCalls = 0;
    $sender = static function (string $rawBody, ?string &$error, ?int &$status) use (&$dispatchCalls): bool {
        $dispatchCalls++;
        $status = 200;
        return true;
    };
    $CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
    $CONFIG['managed_customer_dispatch']['customer_ids'] = [$otherCustomerId];
    $unapprovedSnapshot = serialize($pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote((string)$adopted['customer_id']) . ' ORDER BY id')->fetchAll());
    $wrongRoute = mp_managed_customer_dispatch_due($pdo, 10, $sender);
    managed_mysql_check($wrongRoute === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
        && serialize($pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote((string)$adopted['customer_id']) . ' ORDER BY id')->fetchAll()) === $unapprovedSnapshot,
        'MySQL candidate selection leaves every non-allowlisted customer row untouched');

    $CONFIG['managed_customer_dispatch']['customer_ids'] = [(string)$adopted['customer_id']];
    $first = mp_managed_customer_dispatch_due($pdo, 10, $sender);
    $second = mp_managed_customer_dispatch_due($pdo, 10, $sender);
    managed_mysql_check($first === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
        && $second === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
        && $dispatchCalls === 3
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
            . $pdo->quote((string)$adopted['customer_id']) . ' AND delivered_at IS NOT NULL')->fetchColumn() === 2,
        'MySQL locked-row dispatch enforces active-before-rename ordering');

    $managedMysqlStage = 'tenant_wide_lineage';
    $pdo->exec("UPDATE managed_customer_outbox SET delivered_at=COALESCE(delivered_at,UTC_TIMESTAMP())
        WHERE tenant_id=1");
    $tenantWideClientId = mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): int => mp_managed_customer_create_client(
            $transactionPdo, 1, 'Tenant Wide Customer'
        ));
    $tenantWideCustomerId = (string)$pdo->query(
        "SELECT suite_customer_id FROM clients WHERE id=$tenantWideClientId"
    )->fetchColumn();
    mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
            $transactionPdo, 1, $tenantWideClientId, 'Tenant Wide Customer', 1, 'Tenant Wide Renamed'
        ));
    mp_active_tenant_write($pdo, 1,
        fn(PDO $transactionPdo): array => mp_managed_customer_delete_client(
            $transactionPdo, 1, $tenantWideClientId
        ));
    $tenantWideInsert = $pdo->prepare('INSERT INTO managed_customer_outbox
        (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
        VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())');
    foreach ([
        [4, 'active', 'Tenant Wide Reactivated'],
        [5, 'inactive', 'Tenant Wide Reactivated'],
    ] as [$version, $status, $displayName]) {
        $eventId = mp_managed_customer_uuidv4();
        $tenantWideInsert->execute([
            1,
            $tenantWideCustomerId,
            $eventId,
            $version,
            $status,
            json_encode(mp_managed_customer_payload(
                '8west', $tenantWideCustomerId, $version, $displayName, $status, $eventId,
                1787875200 + $version
            ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }
    $tenantWidePayloads = [];
    $tenantWideSender = static function (string $rawBody, ?string &$error, ?int &$status) use (
        &$tenantWidePayloads
    ): bool {
        $tenantWidePayloads[] = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
        $status = 200;
        return true;
    };
    $CONFIG['managed_customer_dispatch']['customer_ids'] = [];
    $CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = ['8west'];
    $tenantWideResults = [
        mp_managed_customer_dispatch_due($pdo, 10, $tenantWideSender),
        mp_managed_customer_dispatch_due($pdo, 10, $tenantWideSender),
        mp_managed_customer_dispatch_due($pdo, 10, $tenantWideSender),
        mp_managed_customer_dispatch_due($pdo, 10, $tenantWideSender),
        mp_managed_customer_dispatch_due($pdo, 10, $tenantWideSender),
        mp_managed_customer_dispatch_due($pdo, 10, $tenantWideSender),
    ];
    managed_mysql_check(
        array_slice($tenantWideResults, 0, 5) === array_fill(
            0, 5, ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
        )
        && $tenantWideResults[5] === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
        && array_column($tenantWidePayloads, 'source_version') === [1, 2, 3, 4, 5]
        && array_column($tenantWidePayloads, 'status')
            === ['active', 'active', 'inactive', 'active', 'inactive'],
        'MySQL tenant-wide route proves ordered rename, inactive, reactivation, and later inactive'
    );

    $activeV1 = $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote((string)$adopted['customer_id']) . ' AND source_version=1')->fetch();
    $replaySnapshot = serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll());
    $suspender = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $suspender->exec("SET SESSION innodb_lock_wait_timeout=1");
    $replayCalls = 0;
    $replayHeldTenantLock = false;
    $CONFIG['managed_customer_dispatch']['customer_ids'] = [(string)$adopted['customer_id']];
    $CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
    $replay = mp_managed_customer_replay_delivered(
        $pdo,
        1,
        (string)$activeV1['event_id'],
        (string)$adopted['customer_id'],
        1,
        'Legacy Active',
        'active',
        static function (string $rawBody, ?string &$error, ?int &$status) use (
            &$replayCalls,
            &$replayHeldTenantLock,
            $activeV1,
            $suspender
        ): bool {
            if ($rawBody === $activeV1['payload_json']) $replayCalls++;
            try {
                $suspender->exec("UPDATE tenants SET status='suspended' WHERE id=1");
            } catch (PDOException $e) {
                $replayHeldTenantLock = (int)($e->errorInfo[1] ?? 0) === 1205;
            }
            $status = 200;
            return true;
        }
    );
    $tenantStatusAfterReplay = (string)$pdo->query('SELECT status FROM tenants WHERE id=1')->fetchColumn();
    if ($tenantStatusAfterReplay !== 'active') {
        $pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
    }
    managed_mysql_check($replay['sent'] === true && $replayCalls === 1
        && $replayHeldTenantLock && $tenantStatusAfterReplay === 'active'
        && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $replaySnapshot,
        'MySQL exact replay holds the active tenant row through send with zero outbox writes');

    $managedMysqlStage = 'inactive_recovery';
    $newInactive = static function (string $name) use ($pdo): array {
        $id=mp_active_tenant_write($pdo,1,static fn(PDO $tx): int => mp_managed_customer_create_client($tx,1,$name));
        $customer=(string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$id")->fetchColumn();
        $deleted=mp_active_tenant_write($pdo,1,static fn(PDO $tx): array => mp_managed_customer_delete_client($tx,1,$id));
        if(($deleted['ok']??false)!==true) throw new RuntimeException('fixture deletion failed');
        $pdo->exec("UPDATE managed_customer_outbox SET delivered_at=UTC_TIMESTAMP() WHERE source_version=1 AND suite_customer_id=".$pdo->quote($customer));
        $row=$pdo->query('SELECT * FROM managed_customer_outbox WHERE source_version=2 AND suite_customer_id='.$pdo->quote($customer))->fetch();
        return ['outbox_id'=>(int)$row['id'],'event_id'=>$row['event_id'],'customer_id'=>$customer,
            'source_version'=>2,'status'=>'inactive','display_name'=>$name,'payload_sha256'=>hash('sha256',$row['payload_json'])];
    };
    $CONFIG['managed_customer_dispatch']['tenant_slugs']=['8west'];
    $CONFIG['managed_customer_dispatch']['customer_ids']=[];
    $CONFIG['managed_customer_dispatch']['tenant_wide_slugs']=[];
    foreach (['inactive-recovery','inactive-dispatch'] as $competitor) {
        $target=$newInactive('Synthetic Inactive Race '.$competitor);
        mp_active_tenant_write($pdo,1,static fn(PDO $tx) => mp_managed_customer_enqueue(
            $tx,1,'8west',$target['customer_id'],3,$target['display_name'],'active'));
        $outboxId=$target['outbox_id'];
        $others=serialize($pdo->query("SELECT * FROM managed_customer_outbox WHERE id<>$outboxId ORDER BY id")->fetchAll());
        $log=$runtimeDir.'/delivery-inactive-'.bin2hex(random_bytes(8)).'.log';file_put_contents($log,'');
        $scenario=$competitor==='inactive-recovery'?'inactive_pair':'inactive_cron_pair';
        $pair=managed_mysql_run_locked_pair($pdo,$locker,$schema,$scenario,__FILE__,
            ['inactive-recovery',json_encode($target),$log],[$competitor,json_encode($target),$log],$workerEnvironment);
        $lines=file($log,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
        $delivered=$pdo->query("SELECT delivered_at FROM managed_customer_outbox WHERE id=$outboxId")->fetchColumn();
        managed_mysql_check(count($pair)===2 && count($lines)===1 && $delivered!==null
            && serialize($pdo->query("SELECT * FROM managed_customer_outbox WHERE id<>$outboxId ORDER BY id")->fetchAll())===$others,
            'MySQL inactive recovery races '.$competitor.' under actual locks: one committed send, future active/unrelated rows untouched');
    }
    $target=$newInactive('Synthetic Inactive Failure'); $outboxId=$target['outbox_id'];
    $calls=0;
    $failedSender=static function(string $raw,?string &$error,?int &$status) use(&$calls):bool {
        $calls++;$error='transport_error';$status=0;return false;
    };
    $failed=mp_managed_customer_deliver_inactive_event($pdo,1,'8west',$target,false,$failedSender);
    $failedRow=$pdo->query("SELECT * FROM managed_customer_outbox WHERE id=$outboxId")->fetch();
    managed_mysql_check($calls===1 && $failed['outcome_recorded']===true && $failed['delivered']===false
        && (int)$failedRow['attempts']===1 && $failedRow['delivered_at']===null && $failedRow['dead_lettered_at']===null
        && $failedRow['last_error']==='transport_error' && strtotime($failedRow['next_attempt_at'])>time(),
        'MySQL inactive transport failure records existing backoff without resetting history or retrying');
    $refused=managed_mysql_throws(static fn()=>mp_managed_customer_deliver_inactive_event($pdo,1,'8west',$target,false,$failedSender),TenantLifecycleInvalid::class);
    managed_mysql_check($refused && $calls===1,'MySQL inactive retry before due time does not enter sender');
    $pdo->exec("UPDATE managed_customer_outbox SET next_attempt_at='2000-01-01 00:00:00',attempts=max_attempts-1 WHERE id=$outboxId");
    mp_managed_customer_deliver_inactive_event($pdo,1,'8west',$target,false,$failedSender);
    $dead=$pdo->query("SELECT * FROM managed_customer_outbox WHERE id=$outboxId")->fetch();
    managed_mysql_check($calls===2 && (int)$dead['attempts']===(int)$dead['max_attempts'] && $dead['dead_lettered_at']!==null,
        'MySQL inactive final failed attempt uses existing dead-letter accounting');

    $target=$newInactive('Synthetic Post Send Rollback'); $outboxId=$target['outbox_id'];
    $snapshot=serialize($pdo->query("SELECT * FROM managed_customer_outbox WHERE id=$outboxId")->fetch());
    $pdo->exec("CREATE TRIGGER inactive_result_fail BEFORE UPDATE ON managed_customer_outbox
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic result write failure'");
    $calls=0;
    $unknown=mp_managed_customer_deliver_inactive_event($pdo,1,'8west',$target,false,
        static function(string $raw,?string &$error,?int &$status)use(&$calls):bool{$calls++;$status=200;return true;});
    $pdo->exec('DROP TRIGGER inactive_result_fail');
    managed_mysql_check($calls===1 && $unknown['delivered']===null && $unknown['outcome_recorded']===null
        && $unknown['delivery_error']==='delivery_outcome_unknown' && !$pdo->inTransaction()
        && serialize($pdo->query("SELECT * FROM managed_customer_outbox WHERE id=$outboxId")->fetch())===$snapshot,
        'MySQL failure after successful sender rolls back local writes but reports unknown, never rejection or automatic resend');

    // A real InnoDB lock timeout must occur before sender entry and leave the original pending row intact.
    $blocked=new PDO($serverDsn.';dbname='.$schema,$user,$password,$options);
    $blocked->exec('SET SESSION innodb_lock_wait_timeout=1');
    $locker->beginTransaction();$locker->query('SELECT status FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn();
    $calls=0;
    try {
        $timedOut=managed_mysql_throws(static fn()=>mp_managed_customer_deliver_inactive_event($blocked,1,'8west',$target,false,
            static function(string $raw,?string &$error,?int &$status)use(&$calls):bool{$calls++;return true;}),PDOException::class);
    } finally {if($locker->inTransaction())$locker->rollBack();}
    managed_mysql_check($timedOut && $calls===0 && !$blocked->inTransaction(),
        'MySQL tenant lock timeout before sending rolls back with zero sender entries and no automatic retry');

    $managedMysqlStage = 'rename_rollback';
    $pdo->exec("CREATE TRIGGER managed_customer_runtime_outbox_fail BEFORE INSERT ON managed_customer_outbox
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
    $beforeFailedRename = $pdo->query("SELECT name,suite_customer_version FROM clients WHERE id=$legacyId")->fetch();
    $renameRolledBack = managed_mysql_throws(
        fn() => mp_active_tenant_write($pdo, 1,
            fn(PDO $transactionPdo): array => mp_managed_customer_rename_client(
                $transactionPdo, 1, $legacyId, 'Legacy Renamed', 2, 'Rollback Rename'
            )),
        PDOException::class
    );
    $pdo->exec('DROP TRIGGER managed_customer_runtime_outbox_fail');
    managed_mysql_check($renameRolledBack
        && $pdo->query("SELECT name,suite_customer_version FROM clients WHERE id=$legacyId")->fetch() === $beforeFailedRename,
        'MySQL outbox failure rolls the preceding rename/version update back');
    tenant_unbind();
} catch (Throwable $e) {
    fwrite(STDERR, "managed-customer runtime DB test failed: internal_error stage=$managedMysqlStage\n");
    $failures++;
} finally {
    if (function_exists('tenant_unbind')) tenant_unbind();
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); } catch (Throwable $e) { $failures++; }
    }
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
