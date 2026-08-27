<?php
/** Disposable MySQL 8 proof for Westy failure schema, monotonicity, isolation, and delivery. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../tools/deploy/westy_failure_outbox_migration_contract.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "Westy failure runtime test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_westy_failure_runtime';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "Derived Westy failure runtime schema is unsafe\n"); exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$failures = 0;
function westy_mysql_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function westy_mysql_rejects(callable $operation): bool
{
    try { $operation(); } catch (Throwable $e) { return true; }
    return false;
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-westy-failure-mysql-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$cleanup = static function () use ($fixture, $tempParent, $prefix): void {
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
register_shutdown_function($cleanup);

$admin = null;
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
        id INT UNSIGNED NOT NULL,slug VARCHAR(64) NOT NULL,name VARCHAR(128) NOT NULL,
        status ENUM('active','suspended','closed') NOT NULL,PRIMARY KEY(id),UNIQUE KEY uq_tenants_slug(slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
        (1,'8west','8 West IT','active'),(2,'other','Other MSP','active')");

    $migration = file_get_contents($repoRoot . '/portal/db/migrations/2026-08-27_westy_failure_outbox.sql');
    if (!is_string($migration)) throw new RuntimeException('migration unavailable');
    if (wfo_payload_errors($migration, true) !== []) throw new RuntimeException('migration pins changed');
    $statements = wfo_split_statements(wfo_exec_section($migration));
    $s0 = wfo_migration_snapshot($pdo, $schema);
    westy_mysql_check($s0['recovery_state'] === 'S0' && $s0['row_count'] === 0,
        'protected verifier recognizes pristine S0');
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pdo->exec($statements[2]);
    $s1 = wfo_migration_snapshot($pdo, $schema);
    westy_mysql_check($s1['recovery_state'] === 'S1' && $s1['partial_create_ok'] === true
        && $s1['row_count'] === 0, 'protected verifier recognizes only exact empty health-first S1');
    $pdo->exec($statements[3]);
    $s2 = wfo_migration_snapshot($pdo, $schema);
    westy_mysql_check($s2['recovery_state'] === 'S2' && $s2['schema_ok'] === true
        && $s2['row_count'] === 0, 'protected verifier recognizes exact empty S2');

    $tableNames = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
        . " AND TABLE_NAME IN('westy_provider_health','westy_failure_outbox') ORDER BY TABLE_NAME")
        ->fetchAll(PDO::FETCH_COLUMN);
    westy_mysql_check($tableNames === ['westy_failure_outbox','westy_provider_health'],
        'migration creates exactly the dedicated health and failure-outbox tables');
    $foreignKeys = $pdo->query("SELECT TABLE_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
        . " AND TABLE_NAME IN('westy_provider_health','westy_failure_outbox')
          AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME")
        ->fetchAll(PDO::FETCH_NUM);
    westy_mysql_check($foreignKeys === [
        ['westy_failure_outbox','tenants'],['westy_provider_health','tenants'],
    ], 'both tables are tenant-owned and delete-restricted');

    $libDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib';
    $configDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'config';
    if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
        throw new RuntimeException('fixture directory unavailable');
    }
    foreach (['bootstrap.php','tenancy.php','westy_failure.php'] as $file) {
        if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . DIRECTORY_SEPARATOR . $file)) {
            throw new RuntimeException('fixture library unavailable');
        }
    }
    $config = [
        'db'=>[
            'host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$password,'charset'=>'utf8mb4',
        ],
        'tenancy'=>['mode'=>'pool'],
        'westy_failure_reporting'=>[
            'enabled'=>true,'tenant_slugs'=>['8west'],'services'=>['milepost-westy'],
            'endpoint'=>'https://safeharbor.8westit.com/api/svc/westy.php',
            'hmac_secret'=>str_repeat('a',64),'timeout_seconds'=>1,
        ],
    ];
    $configPhp = "<?php\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($configDir . DIRECTORY_SEPARATOR . 'config.php', $configPhp) !== strlen($configPhp)) {
        throw new RuntimeException('fixture config unavailable');
    }
    require_once $libDir . DIRECTORY_SEPARATOR . 'westy_failure.php';

    $eventOne = '01234567-89ab-4def-8abc-0123456789ab';
    $eventTwo = '89abcdef-0123-4567-89ab-cdef01234567';
    $result = tenant_scope(1, static function () use ($pdo, $eventOne, $eventTwo): array {
        $first = mp_westy_failure_record(
            $pdo, 1, $eventOne, 'openai', 'gpt-5.2', 'provider_call_failed', 1787832000
        );
        $second = mp_westy_failure_record(
            $pdo, 1, $eventTwo, 'openai', 'gpt-5.2', 'empty_response', 1787832000
        );
        $replay = mp_westy_failure_record(
            $pdo, 1, $eventOne, 'openai', 'gpt-5.2', 'provider_call_failed', 1787833000
        );
        return compact('first','second','replay');
    });
    $health = $pdo->query("SELECT * FROM westy_provider_health WHERE tenant_id=1")->fetch();
    $rows = $pdo->query("SELECT * FROM westy_failure_outbox WHERE tenant_id=1 ORDER BY id")->fetchAll();
    westy_mysql_check($result['first']['occurred_at'] === '2026-08-27T12:00:00Z'
        && $result['second']['occurred_at'] === '2026-08-27T12:00:01Z'
        && !$result['replay']['enqueued'] && count($rows) === 2
        && (int)$health['consecutive_failures'] === 2,
        'real MySQL transaction preserves same-second monotonicity and zero-write replay');
    westy_mysql_check(!str_contains((string)$rows[0]['payload_json'], 'Customer Echo Incorporated')
        && str_contains((string)$rows[0]['payload_json'], 'AI provider request failed.')
        && hash_equals((string)$rows[0]['payload_sha256'], hash('sha256', (string)$rows[0]['payload_json'])),
        'persisted MySQL event is scrubbed and bound to its exact hash');

    tenant_scope(1, static fn() => mp_westy_failure_record_success($pdo, 1, 'openai', 'gpt-5.2', 1787832002));
    $healthy = $pdo->query("SELECT * FROM westy_provider_health WHERE tenant_id=1")->fetch();
    westy_mysql_check($healthy['health_state'] === 'healthy'
        && (int)$healthy['consecutive_failures'] === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM westy_failure_outbox WHERE tenant_id=1")->fetchColumn() === 2,
        'provider recovery stays local and creates no third outbox row');

    $deliveryBodies = [];
    $sender = static function (
        string $body, ?string &$error, ?int &$status, ?bool &$terminal
    ) use (&$deliveryBodies): bool {
        $deliveryBodies[] = $body;
        $status=200; $terminal=false; return true;
    };
    $delivered = tenant_scope(1, static fn(): array => mp_westy_failure_dispatch_due($pdo, 10, $sender));
    westy_mysql_check($delivered === ['due'=>2,'sent'=>2,'failed'=>0,'dead'=>0]
        && count($deliveryBodies) === 2
        && (int)$pdo->query("SELECT COUNT(*) FROM westy_failure_outbox WHERE delivered_at IS NOT NULL")->fetchColumn() === 2,
        'real MySQL dispatcher sends only the two frozen failures and marks both delivered');

    tenant_scope(2, static fn(): array => mp_westy_failure_record(
        $pdo, 2, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'openai', 'gpt-5.2',
        'provider_call_failed', 1787832000
    ));
    $blockedCalls = 0;
    $blockedSender = static function (
        string $body, ?string &$error, ?int &$status, ?bool &$terminal
    ) use (&$blockedCalls): bool { $blockedCalls++; return true; };
    $blocked = tenant_scope(2, static fn(): array => mp_westy_failure_dispatch_due($pdo, 10, $blockedSender));
    westy_mysql_check($blocked === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0] && $blockedCalls === 0,
        'non-allowlisted tenant cannot send or consume its queued failure');

    westy_mysql_check(westy_mysql_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO westy_failure_outbox
            (tenant_id,event_id,payload_json,payload_sha256,next_attempt_at)
            VALUES(1,'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff','{}','bad',UTC_TIMESTAMP())");
    }), 'database rejects a malformed frozen-payload hash');
    westy_mysql_check(westy_mysql_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO westy_provider_health
            (tenant_id,provider,model,surface,health_state,consecutive_failures)
            VALUES(1,'xai','grok-4','westy_chat','failing',0)");
    }), 'database rejects an impossible failing health state');

    $populated = wfo_migration_snapshot($pdo, $schema);
    westy_mysql_check($populated['recovery_state'] === 'S2' && $populated['schema_ok'] === true
        && $populated['health_row_count'] === 2 && $populated['outbox_row_count'] === 3,
        'receipted S2 verifier preserves bounded live health and failure row counts');
} catch (Throwable $e) {
    fwrite(STDERR, "Westy failure runtime DB test failed\n");
    $failures++;
} finally {
    if ($admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); } catch (Throwable $e) { $failures++; }
    }
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
