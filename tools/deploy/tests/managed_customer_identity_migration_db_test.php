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
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if (preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/', $base) !== 1
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "REFUSING: scratch DB name and MILEPOST_TEST_DB_ALLOW_DROP=YES are required.\n");
    exit(2);
}
$name = $base . '_managed_customer_identity';
if (strlen($name) > 64 || preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
    fwrite(STDERR, "REFUSING: derived identity scratch DB name is invalid.\n");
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
/** @param list<mixed> $values */
function mci_db_insert_blocked(PDO $pdo, PDOStatement $statement, array $values): bool
{
    $pdo->beginTransaction();
    try {
        $statement->execute($values);
        return false;
    } catch (PDOException $e) {
        return true;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
function mci_db_payload_json(array $payload, int $flags = 0): string
{
    return json_encode($payload, JSON_THROW_ON_ERROR | $flags);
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
$pdo->exec('CREATE TABLE mci_reserved_trigger_decoy (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
$pdo->exec("CREATE TRIGGER trg_mci_outbox_insert_guard
    BEFORE INSERT ON mci_reserved_trigger_decoy
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'decoy guard'");
$collision = mcio_migration_snapshot($pdo, $name);
mci_db_check($collision['recovery_state'] === 'DRIFT'
    && in_array(
        'reserved trigger trg_mci_outbox_insert_guard belongs to unexpected table',
        $collision['mismatches'],
        true
    ), 'a schema-wide reserved trigger name on a decoy table blocks S0 before DDL');
$pdo->exec('DROP TRIGGER trg_mci_outbox_insert_guard');
$pdo->exec('DROP TABLE mci_reserved_trigger_decoy');

$pdo->exec($statements[0]);
$pdo->exec($statements[1]);
foreach (array_slice($statements, 2, 3) as $statement) $pdo->exec($statement);
$s1 = mcio_migration_snapshot($pdo, $name);
if ($s1['recovery_state'] !== 'S1' || $s1['row_count'] !== 0) {
    $actualBinding = wfo_table_signature($pdo, $name, MP_MCIO_BINDING_TABLE);
    $rawCheckQuery = $pdo->prepare(
        'SELECT tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE
           FROM information_schema.TABLE_CONSTRAINTS tc
           JOIN information_schema.CHECK_CONSTRAINTS cc
             ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
            AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
          WHERE tc.TABLE_SCHEMA = ? AND tc.TABLE_NAME = ?
            AND tc.CONSTRAINT_TYPE = \'CHECK\'
          ORDER BY tc.CONSTRAINT_NAME'
    );
    $rawCheckQuery->execute([$name, MP_MCIO_BINDING_TABLE]);
    $rawCheckBase64 = [];
    foreach ($rawCheckQuery->fetchAll(PDO::FETCH_ASSOC) as $check) {
        $rawCheckBase64[(string)$check['CONSTRAINT_NAME']] = base64_encode(
            (string)$check['CHECK_CLAUSE'],
        );
    }
    $actualTriggers = mcio_trigger_signature($pdo, $name, MP_MCIO_BINDING_TABLE);
    foreach ($actualTriggers as &$trigger) {
        $trigger['action_sha256'] = hash('sha256', (string)$trigger['statement']);
    }
    unset($trigger);
    echo 'S1_DIAGNOSTIC ' . json_encode([
        'state'=>$s1['recovery_state'],
        'mismatches'=>$s1['mismatches'],
        'actual'=>[
            'meta'=>$actualBinding['meta'] ?? null,
            'columns'=>$actualBinding['columns'] ?? null,
            'indexes'=>$actualBinding['indexes'] ?? null,
            'foreign_keys'=>$actualBinding['foreign_keys'] ?? null,
            'checks'=>$actualBinding['checks'] ?? null,
            'checks_raw_base64'=>$rawCheckBase64,
            'triggers'=>$actualTriggers,
        ],
        'expected'=>[
            'meta'=>['engine'=>'innodb','collation'=>'utf8mb4_bin'],
            'columns'=>mcio_expected_binding_columns(),
            'indexes'=>mcio_expected_binding_indexes(),
            'foreign_keys'=>mcio_expected_binding_foreign_keys($name),
            'checks'=>mcio_expected_binding_checks(),
            'triggers'=>mcio_expected_trigger_signatures(MP_MCIO_BINDING_TABLE),
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}
mci_db_check($s1['recovery_state'] === 'S1' && $s1['row_count'] === 0,
    'the exact empty binding-first checkpoint is recognized as resumable S1');
$pdo->exec('DROP TRIGGER trg_mci_binding_no_update');
$pdo->exec("CREATE TRIGGER trg_mci_binding_no_update
    BEFORE UPDATE ON managed_customer_identity_bindings
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'wrong binding guard'");
$wrongBindingS1 = mcio_migration_snapshot($pdo, $name);
mci_db_check($wrongBindingS1['recovery_state'] === 'DRIFT'
    && in_array('binding trg_mci_binding_no_update body mismatch', $wrongBindingS1['mismatches'], true),
    'a wrong binding trigger body makes the partial S1 checkpoint drift');
$pdo->exec('DROP TRIGGER trg_mci_binding_no_update');
$pdo->exec($statements[3]);
$resumed = mcio_apply_statements($pdo, $name, $statements);
mci_db_check($resumed['resumed_from'] === 'S1'
    && $resumed['post']['recovery_state'] === 'S2'
    && $resumed['post']['row_count'] === 0,
    'an exact S1 checkpoint resumes by creating only the outbox half');
mci_db_check(mci_db_throws(
        fn() => mcio_apply_statements($pdo, $name, $statements),
        UnexpectedValueException::class
    ), 'a raw apply-twice attempt refuses exact S2 instead of replaying trigger DDL');

$pdo->exec('DROP TABLE managed_customer_identity_outbox');
$pdo->exec('DROP TABLE managed_customer_identity_bindings');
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
    'bootstrap.php','tenancy.php','managed_customer.php','suite_managed_provider.php',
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

/** Every raw-store check runs under the same explicit tenant binding required in pool mode. */
function mci_db_scoped_store(
    PDO $pdo,
    int $tenantId,
    array $payload,
    ?string $nextAttemptAt = null
): array {
    return tenant_scope(
        $tenantId,
        static fn(): array => mp_managed_customer_identity_store(
            $pdo,
            $tenantId,
            $payload,
            $nextAttemptAt
        )
    );
}

$customer = '01234567-89ab-4def-8abc-0123456789ab';
$event1 = '89abcdef-0123-4567-89ab-cdef01234567';
$event2 = '12345678-1234-4234-8234-123456789abc';
$payload1 = mp_managed_customer_identity_v2_payload(
    $customer, 1, '8 West Lifestyle', 'active', '8-west-lifestyle',
    'frank@go8west.com', null, $event1, 1609459200
);
// The successor admission registry is empty in this historical-foundation fixture.
// Its real DDL and guards are exercised separately by managed-client acceptance.
$pdo->exec('CREATE TABLE suite_managed_providers (tenant_id INT PRIMARY KEY, provider_slug VARCHAR(64) NOT NULL)');
$wrongProviderRefused = mci_db_throws(
    fn() => mci_db_scoped_store($pdo, 2, $payload1, '2026-08-29 00:00:00'),
    TenantLifecycleInvalid::class
);
$wrongProviderScopeCleared = tenant_current() === null;
$created = mci_db_scoped_store($pdo, 1, $payload1, '2026-08-29 00:00:00');
$replayed = mci_db_scoped_store($pdo, 1, array_reverse($payload1, true), '2030-01-01 00:00:00');
$payload2 = mp_managed_customer_identity_v2_payload(
    $customer, 2, '8 West Lifestyle Renamed', 'inactive', '8-west-lifestyle',
    'frank@go8west.com', null, $event2, 1609459201
);
$second = mci_db_scoped_store($pdo, 1, $payload2, '2026-08-29 00:00:01');
mci_db_check($wrongProviderRefused && $wrongProviderScopeCleared && tenant_current() === null
    && $created['outcome'] === 'created' && $replayed['outcome'] === 'existing'
    && $replayed['id'] === $created['id'] && $second['source_version'] === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2,
    'only exact 8west may store; active v1 freezes one binding; replay and inactive v2 stay ordered');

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
        fn() => mci_db_scoped_store($pdo, 1, $changed),
        TenantLifecycleInvalid::class
    ) && mci_db_throws(
        fn() => mci_db_scoped_store($pdo, 1, $gap),
        TenantLifecycleInvalid::class
    ) && tenant_current() === null
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2,
    'changed onboarding facts and skipped versions fail without adding history');

$directInsert = $pdo->prepare('INSERT INTO managed_customer_identity_outbox
    (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
    VALUES (?,?,?,?,?,?,?)');
$directChangedBlocked = mci_db_insert_blocked(
    $pdo,
    $directInsert,
    [
        1,$customer,'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',3,'active',
        mp_managed_customer_identity_payload_json($changed),'2026-08-29 00:00:02',
    ]
);
$directGapBlocked = mci_db_insert_blocked(
    $pdo,
    $directInsert,
    [
        1,$customer,'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',4,'active',
        mp_managed_customer_identity_payload_json($gap),'2026-08-29 00:00:03',
    ]
);
$invalidJsonBlocked = mci_db_insert_blocked(
    $pdo,
    $directInsert,
    [
        1,$customer,'cccccccc-cccc-4ccc-8ccc-cccccccccccc',3,'active',
        '{not-json','2026-08-29 00:00:04',
    ]
);
mci_db_check($directChangedBlocked && $directGapBlocked && $invalidJsonBlocked
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2,
    'database trigger independently refuses binding drift, version gaps, and malformed payload JSON');

$payload3 = mp_managed_customer_identity_v2_payload(
    $customer, 3, '8 West Lifestyle', 'active', '8-west-lifestyle',
    'frank@go8west.com', null, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 1609459202
);
$payloadBlocked = static function (array $payload, int $flags = 0) use (
    $pdo,
    $directInsert,
    $customer
): bool {
    return mci_db_insert_blocked($pdo, $directInsert, [
        1,
        $customer,
        (string)$payload['event_id'],
        3,
        'active',
        mci_db_payload_json($payload, $flags),
        '2026-08-29 00:00:04',
    ]);
};
$stringSchemaVersion = $payload3;
$stringSchemaVersion['schema_version'] = '2';
$floatVersion = $payload3;
$floatVersion['source_version'] = 3.0;
mci_db_check($payloadBlocked($stringSchemaVersion)
    && $payloadBlocked($floatVersion, JSON_PRESERVE_ZERO_FRACTION),
    'direct SQL rejects a string schema version and floating-point source version');

$missingKey = $payload3;
unset($missingKey['display_name']);
$extraKey = $payload3;
$extraKey['unexpected'] = true;
mci_db_check($payloadBlocked($missingKey) && $payloadBlocked($extraKey),
    'direct SQL rejects missing and extra v2 payload keys');

$paddedName = $payload3;
$paddedName['display_name'] = ' 8 West Lifestyle';
$nonStringName = $payload3;
$nonStringName['display_name'] = 8;
$blankName = $payload3;
$blankName['display_name'] = '';
$controlName = $payload3;
$controlName['display_name'] = "8 West\nLifestyle";
$oversizeName = $payload3;
$oversizeName['display_name'] = str_repeat('x', 129);
mci_db_check($payloadBlocked($nonStringName)
    && $payloadBlocked($paddedName)
    && $payloadBlocked($blankName)
    && $payloadBlocked($controlName)
    && $payloadBlocked($oversizeName),
    'direct SQL rejects non-string, padded, blank, control-character, and oversized display names');

$invalidCalendar = $payload3;
$invalidCalendar['occurred_at'] = '2021-02-29T00:00:00Z';
$nonStringOccurredAt = $payload3;
$nonStringOccurredAt['occurred_at'] = 1609459202;
$futureOccurredAt = $payload3;
$futureOccurredAt['occurred_at'] = '9999-12-31T23:59:59Z';
mci_db_check($payloadBlocked($nonStringOccurredAt)
    && $payloadBlocked($invalidCalendar)
    && $payloadBlocked($futureOccurredAt),
    'direct SQL rejects non-string, impossible-calendar, and too-far-future occurred-at values');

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
        SET weekly_report_email='changed@example.com' WHERE tenant_id=1"),
    PDOException::class
);
$bindingDeleteBlocked = mci_db_throws(
    fn() => $pdo->exec('DELETE FROM managed_customer_identity_bindings WHERE tenant_id=1'),
    PDOException::class
);
$eventUpdateBlocked = mci_db_throws(
    fn() => $pdo->exec("UPDATE managed_customer_identity_outbox SET status='active'
        WHERE tenant_id=1 AND source_version=2"),
    PDOException::class
);
$eventIdUpdateBlocked = mci_db_throws(
    fn() => $pdo->exec('UPDATE managed_customer_identity_outbox SET id=id+100
        WHERE tenant_id=1 AND source_version=1'),
    PDOException::class
);
$eventDeleteBlocked = mci_db_throws(
    fn() => $pdo->exec('DELETE FROM managed_customer_identity_outbox WHERE tenant_id=1'),
    PDOException::class
);
$deliveryUpdated = $pdo->exec("UPDATE managed_customer_identity_outbox
    SET attempts=1,error_code='http_503',http_status=503,next_attempt_at='2026-08-29 00:05:00'
    WHERE tenant_id=1 AND source_version=1");
mci_db_check($bindingUpdateBlocked && $bindingDeleteBlocked && $eventUpdateBlocked
    && $eventIdUpdateBlocked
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
$pdo->exec("CREATE TRIGGER trg_mci_outbox_insert_guard
    BEFORE INSERT ON managed_customer_identity_outbox
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'wrong outbox guard'");
$wrongOutboxS2 = mcio_migration_snapshot($pdo, $name);
mci_db_check($wrongOutboxS2['recovery_state'] === 'DRIFT'
    && in_array('outbox trg_mci_outbox_insert_guard body mismatch', $wrongOutboxS2['mismatches'], true),
    'a wrong outbox trigger body makes exact-looking S2 drift');
$pdo->exec('DROP TRIGGER trg_mci_outbox_insert_guard');
$missingGuard = mcio_migration_snapshot($pdo, $name);
mci_db_check($missingGuard['recovery_state'] === 'DRIFT'
    && in_array('outbox trigger names mismatch', $missingGuard['mismatches'], true),
    'missing database guard is explicit drift');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
