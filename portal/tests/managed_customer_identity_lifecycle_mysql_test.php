<?php
/** Disposable MySQL 8 proof for transactional identity create/rename/delete behavior. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/sql_file.php';
// The identity outbox migration keeps its own applier: its trigger bodies need that applier's statement split.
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
    id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL, is_active TINYINT NOT NULL DEFAULT 1, expires_at DATETIME NULL, PRIMARY KEY(id),
    CONSTRAINT fk_keys_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
    (1,'8west','8 West IT','active'),(2,'other-provider','Other Provider','active')");

$repoRoot = dirname(__DIR__, 2);
mp_test_execute_sql_file($pdo, mp_test_migration('2026-08-26_managed_customer_outbox.sql'));
$v2Sql = (string)file_get_contents($repoRoot . '/' . MP_MCIO_MIGRATION_REPO_PATH);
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
    'suite_managed_provider.php', 'managed_customer_identity_v2.php','managed_customer_identity.php',
    'managed_customer_identity_delivery.php', 'suite_customer_metadata.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy identity lifecycle fixture library.\n"); exit(2);
    }
}
$config = "<?php\nreturn ['db'=>['host'=>" . var_export($host, true)
    . ",'port'=>" . var_export($port, true) . ",'name'=>" . var_export($schema, true)
    . ",'user'=>" . var_export($user, true) . ",'pass'=>" . var_export($password, true)
    . ",'charset'=>'utf8mb4'],'tenancy'=>['mode'=>'pool'],"
    . "'managed_customer_identity_dispatch'=>['enabled'=>true,'tenant_slugs'=>['8west'],"
    . "'customer_ids'=>[],'tenant_wide_slugs'=>['8west'],"
    . "'endpoint'=>'https://id.8westit.com/api/svc/milepost-customer-provision-v2.php',"
    . "'hmac_secret'=>str_repeat('a',64),'timeout_seconds'=>12]];\n";
if (file_put_contents($configDir . '/config.php', $config) !== strlen($config)) {
    fwrite(STDERR, "Could not write identity lifecycle fixture config.\n"); exit(2);
}
require_once $libDir . '/managed_customer_identity_delivery.php';
require_once $libDir . '/suite_customer_metadata.php';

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
$pdo->exec("INSERT INTO enrollment_keys(client_id,is_active,expires_at) VALUES
    ($clientId,1,NULL),($clientId,0,NULL),($clientId,1,'2020-01-01 00:00:00')");
$deleteKeysBefore=$pdo->query("SELECT * FROM enrollment_keys WHERE client_id=$clientId ORDER BY id")->fetchAll();
$pdo->exec("INSERT INTO agents(client_id) VALUES($clientId)");
$blockedDelete=$write(1,static fn(PDO $tx):array=>mp_managed_customer_identity_delete_client($tx,1,$clientId));
mcil_mysql_check(!$blockedDelete['ok']
    && $pdo->query("SELECT * FROM enrollment_keys WHERE client_id=$clientId ORDER BY id")->fetchAll()===$deleteKeysBefore,
    'MySQL refuses assigned-computer deletion without removing any setup key');
$pdo->exec("DELETE FROM agents WHERE client_id=$clientId");
$pdo->exec("INSERT INTO clients(tenant_id,name) VALUES(1,'Other client'),(2,'Other tenant')");
$pdo->exec("INSERT INTO enrollment_keys(client_id) SELECT id FROM clients WHERE id<>$clientId");
$otherKeys=$pdo->query("SELECT * FROM enrollment_keys WHERE client_id<>$clientId ORDER BY id")->fetchAll();
$pdo->exec("CREATE TRIGGER trg_test_refuse_identity_delete
    BEFORE INSERT ON managed_customer_identity_outbox FOR EACH ROW
    FOLLOWS trg_mci_outbox_insert_guard
    BEGIN IF NEW.source_version=3 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test delete refusal';
    END IF; END");
$deleteRolledBack=false;
try {$write(1,static fn(PDO $tx):array=>mp_managed_customer_identity_delete_client($tx,1,$clientId));}
catch(PDOException $e){$deleteRolledBack=true;}
mcil_mysql_check($deleteRolledBack
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$clientId")->fetchColumn()===1
    && $pdo->query("SELECT * FROM enrollment_keys WHERE client_id=$clientId ORDER BY id")->fetchAll()===$deleteKeysBefore
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn()===2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn()===2,
    'MySQL downstream refusal restores client, all key states and both lifecycle histories');
$pdo->exec('DROP TRIGGER trg_test_refuse_identity_delete');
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
mcil_mysql_check((int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$clientId")->fetchColumn()===0
    && $pdo->query('SELECT * FROM enrollment_keys ORDER BY id')->fetchAll()===$otherKeys,
    'MySQL deletes active, disabled and expired setup keys without affecting other clients or tenants');

$dispatch = static function (PDO $connection, callable $sender): array {
    return tenant_scope(
        1,
        static fn(): array => mp_managed_customer_identity_dispatch_due($connection, 10, $sender)
    );
};
$successSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
    $event = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    $receipt = [
        'ok'=>true,
        'schema_version'=>2,
        'provider_tenant_slug'=>$event['provider_tenant_slug'],
        'customer_id'=>$event['customer_id'],
        'source_version'=>$event['source_version'],
        'event_id'=>$event['event_id'],
        'status'=>$event['status'],
        'identity_tenant_slug'=>$event['identity_tenant_slug'],
        'receipt_id'=>mp_managed_customer_identity_expected_receipt_id($rawBody, $event),
    ];
    $httpStatus = 200;
    $error = mp_managed_customer_identity_validate_response(
        json_encode($receipt, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        200,
        $rawBody,
        $event
    );
    return $error === null;
};
$attemptBodies = [];
$ambiguousSender = static function (
    string $rawBody,
    ?string &$error,
    ?int &$httpStatus
) use (&$attemptBodies): bool {
    $attemptBodies[] = $rawBody;
    $error = 'transport_error';
    $httpStatus = null;
    return false;
};
$ambiguousResult = $dispatch($pdo, $ambiguousSender);
$afterAmbiguous = $pdo->query(
    'SELECT source_version,attempts,delivered_at FROM managed_customer_identity_outbox
      WHERE suite_customer_id=' . $pdo->quote($customerId) . ' ORDER BY source_version'
)->fetchAll();
mcil_mysql_check($ambiguousResult === ['due'=>1,'sent'=>0,'failed'=>1,'dead'=>0]
    && (int)$afterAmbiguous[0]['attempts'] === 1
    && $afterAmbiguous[0]['delivered_at'] === null
    && (int)$afterAmbiguous[1]['attempts'] === 0
    && (int)$afterAmbiguous[2]['attempts'] === 0,
    'MySQL leaves an ambiguous first event pending and blocks later versions');

$pdo->exec("UPDATE managed_customer_identity_outbox SET next_attempt_at='2000-01-01 00:00:00'
    WHERE suite_customer_id=" . $pdo->quote($customerId) . ' AND source_version=1');
$retrySender = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
    &$attemptBodies,
    $successSender
): bool {
    $attemptBodies[] = $rawBody;
    return $successSender($rawBody, $error, $httpStatus);
};
$retryResult = $dispatch($pdo, $retrySender);
$orderedVersions = [];
$orderedSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
    &$orderedVersions,
    $successSender
): bool {
    $event = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    $orderedVersions[] = (int)$event['source_version'];
    return $successSender($rawBody, $error, $httpStatus);
};
$secondResult = $dispatch($pdo, $orderedSender);
$thirdResult = $dispatch($pdo, $orderedSender);
$idleResult = $dispatch($pdo, $orderedSender);
mcil_mysql_check($retryResult === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && count($attemptBodies) === 2 && hash_equals($attemptBodies[0], $attemptBodies[1])
    && $secondResult['sent'] === 1 && $thirdResult['sent'] === 1
    && $idleResult === ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $orderedVersions === [2,3],
    'MySQL retries identical bytes and drains contiguous versions in order exactly once');

$leastPrivilegeCustomer = $write(1, static fn(PDO $transactionPdo): array =>
    mp_managed_customer_identity_create_client(
        $transactionPdo, 1, 'Least Privilege Customer', 'least-privilege-customer',
        'least-privilege@example.com', null
    )
);
$workerUser = 'mcid_worker_' . bin2hex(random_bytes(4));
$workerPassword = bin2hex(random_bytes(24));
if (preg_match('/^mcid_worker_[0-9a-f]{8}$/D', $workerUser) !== 1) {
    throw new RuntimeException('unsafe worker fixture account');
}
$account = $admin->quote($workerUser) . "@'%'";
$admin->exec('CREATE USER ' . $account . ' IDENTIFIED BY ' . $admin->quote($workerPassword));
register_shutdown_function(static function () use (&$admin, $account): void {
    if ($admin instanceof PDO) {
        try { $admin->exec('DROP USER IF EXISTS ' . $account); } catch (Throwable $e) { }
    }
});
$admin->exec("GRANT SELECT ON $quotedSchema.tenants TO $account");
$admin->exec("GRANT SELECT ON $quotedSchema.managed_customer_identity_bindings TO $account");
$admin->exec("GRANT SELECT, UPDATE (attempts,error_code,http_status,next_attempt_at,delivered_at,dead_lettered_at)
    ON $quotedSchema.managed_customer_identity_outbox TO $account");
$CONFIG['managed_customer_identity_dispatch']['db_user'] = $workerUser;
$CONFIG['managed_customer_identity_dispatch']['db_pass'] = $workerPassword;
$restricted = mp_managed_customer_identity_dispatch_database();
$restrictedResult = $dispatch($restricted, $successSender);
$clientReadDenied = false;
$tenantWriteDenied = false;
$bindingWriteDenied = false;
try { $restricted->query('SELECT id FROM clients LIMIT 1'); } catch (PDOException $e) { $clientReadDenied = true; }
try { $restricted->exec("UPDATE tenants SET name=name WHERE id=1"); } catch (PDOException $e) { $tenantWriteDenied = true; }
try {
    $restricted->exec("UPDATE managed_customer_identity_bindings SET owner_role=owner_role WHERE tenant_id=1");
} catch (PDOException $e) { $bindingWriteDenied = true; }
$restrictedDelivered = (int)$pdo->query(
    'SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote((string)$leastPrivilegeCustomer['customer_id']) . ' AND delivered_at IS NOT NULL'
)->fetchColumn();
mcil_mysql_check($restrictedResult === ['due'=>1,'sent'=>1,'failed'=>0,'dead'=>0]
    && $restrictedDelivered === 1
    && $clientReadDenied && $tenantWriteDenied && $bindingWriteDenied,
    'runtime MySQL worker connection succeeds only with tenant/binding reads and delivery-column updates');
// Capability before the admission artifact: absent for the worker, and a denied table is never "absent".
$workerCapability = tenant_scope(1, static fn(): bool => mp_managed_customer_identity_admission_available($restricted));
$probeUser = 'mcid_probe_' . bin2hex(random_bytes(4));
$probePassword = bin2hex(random_bytes(24));
if (preg_match('/^mcid_probe_[0-9a-f]{8}$/D', $probeUser) !== 1) throw new RuntimeException('unsafe probe fixture account');
$probeAccount = $admin->quote($probeUser) . "@'%'";
$admin->exec('CREATE USER ' . $probeAccount . ' IDENTIFIED BY ' . $admin->quote($probePassword));
register_shutdown_function(static function () use (&$admin, $probeAccount): void {
    if ($admin instanceof PDO) {
        try { $admin->exec('DROP USER IF EXISTS ' . $probeAccount); } catch (Throwable $e) { }
    }
});
$admin->exec("GRANT SELECT ON $quotedSchema.tenants TO $probeAccount");
$probe = new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4", $probeUser, $probePassword, [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false,
]);
$probeDenied = null;
try { tenant_scope(1, static fn(): bool => mp_managed_customer_identity_admission_available($probe)); }
catch (PDOException $e) { $probeDenied = $e->getCode(); }
$probe = null;
mcil_mysql_check($workerCapability === false && $probeDenied === '42000',
    'before the artifact the restricted worker reads the column as absent, while a denied outbox throws instead');
$restricted = null;

// Upgrade the exact legacy schema and prove explicit portal-only history on MySQL.
$legacyRows = $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll();
$applySql = static function (string $source) use ($pdo): void {
    $delimiter = ';'; $buffer = '';
    foreach (preg_split('/\R/', $source) ?: [] as $line) {
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $match)) {
            if (trim($buffer) !== '') throw new RuntimeException('SQL delimiter boundary');
            $delimiter = $match[1]; continue;
        }
        $buffer .= $line . "\n";
        if (str_ends_with(rtrim($buffer), $delimiter)) {
            $pdo->exec(substr(rtrim($buffer), 0, -strlen($delimiter))); $buffer = '';
        }
    }
    if (trim($buffer) !== '') throw new RuntimeException('SQL unterminated');
};
$pdo->exec("CREATE TABLE users (id INT UNSIGNED NOT NULL PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,
    is_active TINYINT NOT NULL,role VARCHAR(32) NOT NULL,suite_subject VARCHAR(64) NULL) ENGINE=InnoDB");
$applySql((string)file_get_contents($repoRoot.'/portal/db/migrations/2026-09-23_managed_providers.sql'));
$portalSql = (string)file_get_contents($repoRoot.'/portal/db/migrations/2026-10-03_portal_only_customer_identity.sql');
// Production retains four guards from the original migration principal and a
// later provider guard owned by the privileged migration principal.
$legacyAccount="'qygiabte_8westit_admin'@'localhost'";
$admin->exec("CREATE USER $legacyAccount ACCOUNT LOCK");
$admin->exec("GRANT SELECT,TRIGGER ON $quotedSchema.* TO $legacyAccount");
register_shutdown_function(static function () use (&$admin,$legacyAccount): void {
    if($admin instanceof PDO) $admin->exec("DROP USER IF EXISTS $legacyAccount");
});
$legacyDefinitions=[];
foreach(['trg_mci_binding_no_delete','trg_mci_binding_no_update','trg_mci_outbox_business_immutable','trg_mci_outbox_no_delete'] as $legacyIndex=>$legacyGuard) {
    $definition=$pdo->query('SHOW CREATE TRIGGER '.$legacyGuard)->fetch()['SQL Original Statement'];
    $definition=preg_replace('/DEFINER=`[^`]+`@`[^`]+`/', 'DEFINER=`qygiabte_8westit_admin`@`localhost`', $definition, 1, $changed);
    if($changed!==1) throw new RuntimeException('Legacy definer fixture unavailable');
    $legacyDefinitions[$legacyGuard]=$definition;
    $pdo->exec('DROP TRIGGER '.$legacyGuard); $pdo->exec($definition);
    if($legacyIndex===0) {
        $partialRefused=false;
        try {$applySql($portalSql);} catch(PDOException $error) {
            $partialRefused=str_contains($error->getMessage(),'portal_identity_legacy_definer_drift');
        }
        mcil_mysql_check($partialRefused,'migration rejects a partially mixed immutable-guard ownership group');
    }
}
$changedGuard=str_replace('SIGNAL SQLSTATE','/* unexpected body */ SIGNAL SQLSTATE',$definition);
if($changedGuard===$definition) throw new RuntimeException('Guard drift fixture unavailable');
$pdo->exec('DROP TRIGGER '.$legacyGuard); $pdo->exec($changedGuard);
$bodyRefused=false;
try {$applySql($portalSql);} catch(PDOException $error) {
    $bodyRefused=str_contains($error->getMessage(),'portal_identity_guard_drift');
}
mcil_mysql_check($bodyRefused,'migration refuses a changed guard even with the verified legacy definer');
$pdo->exec('DROP TRIGGER '.$legacyGuard); $pdo->exec($definition);
$unexpectedAccount="'portal_unexpected_guard'@'localhost'";
$admin->exec("CREATE USER $unexpectedAccount ACCOUNT LOCK");
$admin->exec("GRANT SELECT,TRIGGER ON $quotedSchema.* TO $unexpectedAccount");
register_shutdown_function(static function () use (&$admin,$unexpectedAccount): void {
    if($admin instanceof PDO) $admin->exec("DROP USER IF EXISTS $unexpectedAccount");
});
foreach($legacyDefinitions as $guardName=>$guardDefinition) {
    $pdo->exec('DROP TRIGGER '.$guardName);
    $pdo->exec(str_replace('DEFINER=`qygiabte_8westit_admin`@`localhost`','DEFINER=`portal_unexpected_guard`@`localhost`',$guardDefinition));
}
$unexpectedRefused=false;
try {$applySql($portalSql);} catch(PDOException $error) {
    $unexpectedRefused=str_contains($error->getMessage(),'portal_identity_legacy_definer_drift');
}
mcil_mysql_check($unexpectedRefused,'migration rejects a uniform but unrecognized guard principal');
foreach($legacyDefinitions as $guardName=>$guardDefinition) {
    $pdo->exec('DROP TRIGGER '.$guardName); $pdo->exec($guardDefinition);
}
$ddlOffset=strpos($portalSql,"\nALTER TABLE ");
if($ddlOffset===false) throw new RuntimeException('Migration DDL boundary missing');
$applySql(substr($portalSql,0,$ddlOffset));
$pdo->exec('DROP TRIGGER trg_mci_outbox_insert_guard');
$applySql($portalSql); $applySql($portalSql);
mcil_mysql_check($legacyRows === $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    'portal-only migration replays without changing previous immutable events or delivery evidence');

// Admission artifact: guarded install on a fresh exact 2026-10-03 schema, interrupted after each
// changed table or trigger, then completed and replayed. The fixture appends it to the fresh setup.
$admissionSql = (string)file_get_contents($repoRoot . '/portal/db/migrations/2026-10-24_managed_customer_admission.sql');
$admissionStatements = mp_test_sql_statements($admissionSql);
$admissionSchema = $schema . '_admission';
if (preg_match('/^[A-Za-z0-9_]+$/D', $admissionSchema) !== 1 || strlen($admissionSchema) > 64) {
    fwrite(STDERR, "derived admission schema is unsafe\n"); exit(2);
}
$quotedAdmissionSchema = '`' . $admissionSchema . '`';
register_shutdown_function(static function () use (&$admin, $quotedAdmissionSchema): void {
    if ($admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedAdmissionSchema"); } catch (Throwable $e) { }
    }
});
$runAdmission = static function (PDO $db, array $statements): void {
    foreach ($statements as $statement) mp_test_execute_sql($db, "DELIMITER \$\$\n" . $statement . "\$\$\n");
};
$freshAdmission = static function () use (
    $admin, $host, $port, $user, $password, $admissionSchema, $quotedAdmissionSchema, $v2Sql
): PDO {
    $admin->exec("DROP DATABASE IF EXISTS $quotedAdmissionSchema");
    $admin->exec("CREATE DATABASE $quotedAdmissionSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $db = new PDO("mysql:host=$host;port=$port;dbname=$admissionSchema;charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $db->exec("SET time_zone = '+00:00'");
    $db->exec("CREATE TABLE tenants (id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, name VARCHAR(128) NOT NULL,
        status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
        PRIMARY KEY(id), UNIQUE KEY uq_tenants_slug(slug)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $db->exec("CREATE TABLE clients (id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL,
        name VARCHAR(128) NOT NULL, notes TEXT NULL, PRIMARY KEY(id), UNIQUE KEY uq_clients_tenant_name(tenant_id,name),
        CONSTRAINT fk_clients_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $db->exec("CREATE TABLE agents (id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL, PRIMARY KEY(id),
        CONSTRAINT fk_agents_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $db->exec("CREATE TABLE enrollment_keys (id INT UNSIGNED NOT NULL AUTO_INCREMENT, client_id INT UNSIGNED NULL,
        is_active TINYINT NOT NULL DEFAULT 1, expires_at DATETIME NULL, PRIMARY KEY(id),
        CONSTRAINT fk_keys_client FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $db->exec("CREATE TABLE users (id INT UNSIGNED NOT NULL PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,
        is_active TINYINT NOT NULL,role VARCHAR(32) NOT NULL,suite_subject VARCHAR(64) NULL) ENGINE=InnoDB");
    $db->exec("INSERT INTO tenants(id,slug,name,status) VALUES (1,'8west','8 West IT','active'),(2,'other-provider','Other Provider','active')");
    mp_test_execute_sql_file($db, mp_test_migration('2026-08-26_managed_customer_outbox.sql'));
    mcio_apply_statements($db, $admissionSchema, mcio_split_statements(mcio_exec_section($v2Sql)));
    mp_test_execute_sql_file($db, mp_test_migration('2026-09-23_managed_providers.sql'));
    mp_test_execute_sql_file($db, mp_test_migration('2026-10-03_portal_only_customer_identity.sql'));
    tenant_scope(1, static fn(): array => mp_active_tenant_write($db, 1, static fn(PDO $tx): array =>
        mp_managed_customer_identity_create_client($tx, 1, 'Interrupted Fixture', 'interrupted-fixture',
            'interrupted@example.invalid', null)));
    return $db;
};
$admissionRows = static function (PDO $db): array {
    $rows = [];
    foreach (['managed_customer_outbox', 'managed_customer_identity_outbox', 'managed_customer_identity_bindings'] as $table) {
        $rows[$table] = array_map(static function (array $row): array { unset($row['admission']); return $row; },
            $db->query("SELECT * FROM $table ORDER BY 1, 2")->fetchAll());
    }
    return $rows;
};
$admissionObjects = static fn(PDO $db): array => [
    $db->query("SELECT TABLE_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='admission' ORDER BY TABLE_NAME")->fetchAll(),
    $db->query("SELECT EVENT_OBJECT_TABLE, TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, DEFINER,
        SHA2(ACTION_STATEMENT,256) AS body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
        ORDER BY TRIGGER_NAME")->fetchAll(),
    (int)$db->query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
        AND ROUTINE_NAME LIKE 'mp\\_admission\\_%'")->fetchColumn(),
];
$blockedDml = static function (PDO $db): int {
    $refused = 0;
    foreach ([
        "INSERT INTO managed_customer_outbox (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
            VALUES (1,'" . mp_managed_customer_uuidv4() . "','" . mp_managed_customer_uuidv4() . "',1,'active','{}',UTC_TIMESTAMP())",
        'UPDATE managed_customer_outbox SET attempts=attempts',
        'UPDATE managed_customer_identity_outbox SET attempts=attempts',
        "INSERT INTO managed_customer_identity_bindings (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email)
            VALUES (1,'" . mp_managed_customer_uuidv4() . "','blocked-binding','blocked@example.invalid')",
    ] as $dml) {
        try { $db->exec($dml); }
        catch (PDOException $e) { if (str_contains($e->getMessage(), 'managed customer admission migration incomplete')) $refused++; }
    }
    return $refused;
};
$changePoints = array_keys(array_filter($admissionStatements, static fn(string $statement): bool => preg_match(
    '/\A(?:CREATE TRIGGER|DROP TRIGGER|CALL mp_admission_(?:v1_column|identity_column|postflight)\b)/', $statement) === 1));
array_pop($changePoints); // The final block drop completes the artifact.
// The 2026-09-23 provider guards live on suite_managed_providers; the artifact must leave them untouched.
$providerGuards = static fn(PDO $db): array => $db->query("SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, DEFINER,
    SHA2(ACTION_STATEMENT,256) AS body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
    AND EVENT_OBJECT_TABLE='suite_managed_providers' ORDER BY TRIGGER_NAME")->fetchAll();
$completedObjects = null;
// Every component is recorded per interruption point, so a failure names its exact point and part.
$convergenceFailures = [];
$fullyBlockedPoints = 0;
foreach ($changePoints as $point) {
    $db = $freshAdmission();
    $rowsBefore = $admissionRows($db);
    $providerBefore = $providerGuards($db);
    $runAdmission($db, array_slice($admissionStatements, 0, $point + 1));
    $blocks = (int)$db->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
        AND TRIGGER_NAME LIKE 'trg\\_mc%\\_admission\\_install\\_block\\_%'")->fetchColumn();
    if ($blocks === 5) {
        $fullyBlockedPoints++;
        $refusedDml = $blockedDml($db);
        if ($refusedDml !== 4) $convergenceFailures[] = "point $point: blockedStatesRefuse $refusedDml/4";
    }
    $rowsInterrupted = $admissionRows($db);
    $runAdmission($db, $admissionStatements);
    $objects = $admissionObjects($db);
    $rowsCompleted = $admissionRows($db);
    $runAdmission($db, $admissionStatements);
    $completedObjects ??= $objects;
    foreach ([
        'rows changed by the interrupted run' => $rowsBefore !== $rowsInterrupted,
        'rows changed by the completing run' => $rowsInterrupted !== $rowsCompleted,
        'rows changed by the replay' => $rowsCompleted !== $admissionRows($db),
        'completed objects differ from the first point' => $objects !== $completedObjects,
        'replayed objects differ' => $admissionObjects($db) !== $completedObjects,
        'provider guards changed' => $providerGuards($db) !== $providerBefore || count($providerBefore) !== 4,
    ] as $component => $failed) {
        if ($failed) $convergenceFailures[] = "point $point: $component";
    }
    $db = null;
}
mcil_mysql_check($changePoints !== [] && $fullyBlockedPoints > 0 && $convergenceFailures === [],
    'an interruption after every changed table or trigger keeps rows, refuses DML while fully blocked, and converges to one exact state'
    . ($convergenceFailures === [] ? '' : ' [' . implode('; ', $convergenceFailures) . ']'));
// The completed inventory is the WHOLE schema: the eight managed-customer guards plus the four untouched
// suite_managed_providers guards from 2026-09-23 (the earlier eight-name expectation omitted those four).
$completedTriggers = array_column($completedObjects[1] ?? [], 'TRIGGER_NAME');
sort($completedTriggers, SORT_STRING);
mcil_mysql_check(count($completedObjects[0] ?? []) === 2
    && array_column($completedObjects[0], 'TABLE_NAME') === ['managed_customer_identity_outbox', 'managed_customer_outbox']
    && array_column($completedObjects[0], 'COLUMN_TYPE') === ["enum('created','restored')", "enum('created','restored')"]
    && array_column($completedObjects[0], 'IS_NULLABLE') === ['YES', 'YES']
    && array_column($completedObjects[0], 'COLUMN_DEFAULT') === [null, null]
    && $completedTriggers === ['suite_managed_provider_immutable', 'suite_managed_provider_insert_guard',
        'suite_managed_provider_lease_guard', 'suite_managed_provider_no_delete',
        'trg_mc_outbox_admission_immutable', 'trg_mc_outbox_admission_insert_guard',
        'trg_mci_binding_no_delete', 'trg_mci_binding_no_update', 'trg_mci_outbox_business_immutable',
        'trg_mci_outbox_insert_guard', 'trg_mci_outbox_no_delete', 'trg_mci_portal_binding_guard']
    && $completedObjects[2] === 0,
    'the completed state has exactly the two NULL-default marker columns, the full trigger inventory and no helper routine');
$tamperedRefusals = [];
foreach ([
    'managed_customer_admission_block_drift' => static fn(PDO $db): int|false => $db->exec(
        'CREATE TRIGGER trg_mci_admission_install_block_insert BEFORE INSERT ON managed_customer_identity_outbox
         FOR EACH ROW SET NEW.attempts = NEW.attempts'),
    'managed_customer_admission_guard_drift' => static function (PDO $db): void {
        $original = (string)$db->query('SHOW CREATE TRIGGER trg_mci_outbox_insert_guard')->fetch()['SQL Original Statement'];
        $changed = str_replace("AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'\$.owner_invite_email'))='NULL'\n        AND JSON_UNQUOTE",
            "AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'\$.owner_invite_email'))='NULL'\n        AND 1=1 AND JSON_UNQUOTE", $original);
        if ($changed === $original) throw new RuntimeException('guard drift fixture unavailable');
        $db->exec('DROP TRIGGER trg_mci_outbox_insert_guard');
        $db->exec($changed);
    },
    'managed_customer_admission_unguarded_state' => static fn(PDO $db): int|false => $db->exec(
        "ALTER TABLE managed_customer_outbox ADD COLUMN admission ENUM('created','restored') NULL DEFAULT NULL"),
    'managed_customer_admission_columns_drift' => static fn(PDO $db): int|false => $db->exec(
        'ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission VARCHAR(16) NULL'),
    'managed_customer_admission_unexpected_guard' => static fn(PDO $db): int|false => $db->exec(
        'CREATE TRIGGER trg_unexpected_admission BEFORE UPDATE ON managed_customer_outbox FOR EACH ROW SET NEW.attempts = NEW.attempts'),
] as $reason => $tamper) {
    $db = $freshAdmission();
    $tamper($db);
    $before = [$admissionObjects($db)[0], $admissionObjects($db)[1], $admissionRows($db)];
    $refusedWith = '';
    try { $runAdmission($db, $admissionStatements); } catch (PDOException $e) { $refusedWith = $e->getMessage(); }
    $tamperedRefusals[$reason] = str_contains($refusedWith, $reason)
        && $before === [$admissionObjects($db)[0], $admissionObjects($db)[1], $admissionRows($db)];
    $db = null;
}
$admin->exec("DROP DATABASE IF EXISTS $quotedAdmissionSchema");
mcil_mysql_check($tamperedRefusals === array_fill_keys(array_keys($tamperedRefusals), true) && count($tamperedRefusals) === 5,
    'a squatted block, a drifted guard, an unguarded or wrong column and an unexpected trigger each refuse before any change');

// The same artifact on the upgraded fixture whose immutable guards keep the legacy definer.
$legacyGuards = static fn(): array => array_column($pdo->query("SELECT TRIGGER_NAME, DEFINER, SHA2(ACTION_STATEMENT,256) AS body
    FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_mci_binding_no_delete',
    'trg_mci_binding_no_update','trg_mci_outbox_no_delete','trg_mci_outbox_business_immutable') ORDER BY TRIGGER_NAME")->fetchAll(),
    null, 'TRIGGER_NAME');
$legacyBefore = $legacyGuards();
$migrationPrincipal = (string)$pdo->query('SELECT CURRENT_USER()')->fetchColumn();
$beforeAdmissionRows = $admissionRows($pdo);
mp_test_execute_sql($pdo, $admissionSql);
mp_test_execute_sql($pdo, $admissionSql);
$mainObjects = $admissionObjects($pdo);
$legacyAfter = $legacyGuards();
mcil_mysql_check($beforeAdmissionRows === $admissionRows($pdo)
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE admission IS NOT NULL')->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE admission IS NOT NULL')->fetchColumn() === 0
    && $mainObjects[0] === $completedObjects[0]
    && array_column($mainObjects[1], 'body', 'TRIGGER_NAME') === array_column($completedObjects[1], 'body', 'TRIGGER_NAME'),
    'the artifact applies and replays over legacy-definer guards, keeps every row and leaves all history NULL');
// A68: the replaced business guard (a pure NEW/OLD comparison) is recreated under the migration
// principal by explicit owner review; the three untouched guards keep their exact legacy context.
$untouched = ['trg_mci_binding_no_delete', 'trg_mci_binding_no_update', 'trg_mci_outbox_no_delete'];
mcil_mysql_check(count($legacyBefore) === 4 && $migrationPrincipal !== 'qygiabte_8westit_admin@localhost'
    && array_column($legacyBefore, 'DEFINER') === array_fill(0, 4, 'qygiabte_8westit_admin@localhost')
    && $legacyBefore['trg_mci_outbox_business_immutable']['body'] === 'fc2078c323abd784eddf9e33d2435111f3ad916091dfd8d04e7f532a4581375d'
    && array_intersect_key($legacyAfter, array_flip($untouched)) === array_intersect_key($legacyBefore, array_flip($untouched))
    && $legacyAfter['trg_mci_outbox_business_immutable']['DEFINER'] === $migrationPrincipal
    && $legacyAfter['trg_mci_outbox_business_immutable']['body'] === '9d581cc95a8a1d2e49acd6c7c2f72ee19a0bea144dcfcd6b29608e3fd23d56a7',
    'only the replaced business guard moves from the legacy definer to the migration principal; the untouched three keep definer and body');
$restricted = mp_managed_customer_identity_dispatch_database();
mcil_mysql_check(tenant_scope(1, static fn(): bool => mp_managed_customer_identity_admission_available($restricted)) === true,
    'after the artifact the restricted worker sees its own outbox column with its unchanged grants');
// The database itself enforces marker semantics, the paired mirror and immutability.
$guardRefuses = static function (callable $call, string $message): bool {
    try { $call(); } catch (PDOException $e) { return str_contains($e->getMessage(), $message); }
    return false;
};
$v1Insert = static fn(string $customer, int $version, string $status, ?string $marker, ?string $event = null): int|false => $pdo->exec(
    'INSERT INTO managed_customer_outbox (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,admission)
     VALUES (1,' . $pdo->quote($customer) . ',' . $pdo->quote($event ?? mp_managed_customer_uuidv4()) . ",$version,'$status','{}',UTC_TIMESTAMP(),"
     . ($marker === null ? 'NULL' : $pdo->quote($marker)) . ')');
$savedSqlMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode=''");
$looseRefusals = [
    $guardRefuses(fn() => $v1Insert(mp_managed_customer_uuidv4(), 1, 'active', ''), 'managed customer admission is invalid'),
    $guardRefuses(fn() => $v1Insert(mp_managed_customer_uuidv4(), 1, 'active', 'bogus'), 'managed customer admission is invalid'),
];
$pdo->exec('SET SESSION sql_mode=' . $pdo->quote($savedSqlMode));
$orphanCustomer = mp_managed_customer_uuidv4();
mcil_mysql_check($looseRefusals === [true, true]
    && $guardRefuses(fn() => $v1Insert(mp_managed_customer_uuidv4(), 2, 'active', 'created'), 'managed customer admission is invalid')
    && $guardRefuses(fn() => $v1Insert(mp_managed_customer_uuidv4(), 1, 'inactive', 'created'), 'managed customer admission is invalid')
    && $guardRefuses(fn() => $v1Insert($orphanCustomer, 3, 'active', 'restored'), 'managed customer admission is invalid')
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE admission IS NOT NULL')->fetchColumn() === 0,
    'the v1 guard refuses misplaced, empty and invalid markers even when a lax SQL mode would coerce them');
$mirrorCustomer = mp_managed_customer_uuidv4();
$mirrorEvent = mp_managed_customer_uuidv4();
$mirrorV1 = mp_managed_customer_payload('8west', $mirrorCustomer, 1, 'Mirror Fixture', 'active', $mirrorEvent);
$mirrorJson = mp_managed_customer_identity_payload_json(mp_managed_customer_identity_v2_payload(
    $mirrorCustomer, 1, 'Mirror Fixture', 'active', 'mirror-fixture', 'mirror@example.invalid', null, $mirrorEvent,
    strtotime($mirrorV1['occurred_at'])));
$mirrorAttempt = static function (?string $v1Marker, ?string $identityMarker) use ($pdo, $mirrorCustomer, $mirrorEvent, $mirrorV1, $mirrorJson): ?string {
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO managed_customer_outbox (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,admission)
            VALUES (1,?,?,1,?,?,UTC_TIMESTAMP(),?)')->execute([$mirrorCustomer, $mirrorEvent, 'active',
            json_encode($mirrorV1, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $v1Marker]);
        $pdo->prepare('INSERT INTO managed_customer_identity_bindings (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email)
            VALUES (1,?,?,?)')->execute([$mirrorCustomer, 'mirror-fixture', 'mirror@example.invalid']);
        $pdo->prepare('INSERT INTO managed_customer_identity_outbox (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,admission)
            VALUES (1,?,?,1,?,?,UTC_TIMESTAMP(),?)')->execute([$mirrorCustomer, $mirrorEvent, 'active', $mirrorJson, $identityMarker]);
        return 'accepted';
    } catch (PDOException $e) {
        return $e->getMessage();
    } finally {
        $pdo->rollBack();
    }
};
$mirrorOutcomes = [$mirrorAttempt('created', null), $mirrorAttempt(null, 'created'), $mirrorAttempt('created', 'created'), $mirrorAttempt(null, null)];
mcil_mysql_check(str_contains((string)$mirrorOutcomes[0], 'managed customer identity admission is invalid')
    && str_contains((string)$mirrorOutcomes[1], 'managed customer identity admission is invalid')
    && $mirrorOutcomes[2] === 'accepted' && $mirrorOutcomes[3] === 'accepted'
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($mirrorCustomer))->fetchColumn() === 0,
    'the identity guard requires its marker to equal the same-version v1 marker null-safely, in both directions');
// A60: each insert guard binds the frozen wire to its own marker. SH2 and ID4 carry `admission` equal to it;
// SH1 and ID2 never carry one. Bodies are rolled back like the mirror cases above.
$wireFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
$mirrorAt = strtotime($mirrorV1['occurred_at']);
$sh2Wire = mp_managed_customer_payload('8west', $mirrorCustomer, 1, 'Mirror Fixture', 'active', $mirrorEvent, $mirrorAt, 'created');
$id4Wire = mp_managed_customer_identity_payload_json(mp_managed_customer_identity_v2_payload(
    $mirrorCustomer, 1, 'Mirror Fixture', 'active', 'mirror-fixture', 'mirror@example.invalid', null, $mirrorEvent,
    $mirrorAt, '8west', 'created'));
$wireAttempt = static function (string $v1Json, ?string $v1Marker, ?string $identityJson, ?string $identityMarker)
    use ($pdo, $mirrorCustomer, $mirrorEvent): string {
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO managed_customer_outbox (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,admission)
            VALUES (1,?,?,1,?,?,UTC_TIMESTAMP(),?)')->execute([$mirrorCustomer, $mirrorEvent, 'active', $v1Json, $v1Marker]);
        if ($identityJson !== null) {
            $pdo->prepare('INSERT INTO managed_customer_identity_bindings (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email)
                VALUES (1,?,?,?)')->execute([$mirrorCustomer, 'mirror-fixture', 'mirror@example.invalid']);
            $pdo->prepare('INSERT INTO managed_customer_identity_outbox (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,admission)
                VALUES (1,?,?,1,?,?,UTC_TIMESTAMP(),?)')->execute([$mirrorCustomer, $mirrorEvent, 'active', $identityJson, $identityMarker]);
        }
        return 'accepted';
    } catch (PDOException $e) {
        return $e->getMessage();
    } finally {
        $pdo->rollBack();
    }
};
$sh1Json = json_encode($mirrorV1, $wireFlags);
$sh2Json = json_encode($sh2Wire, $wireFlags);
$wireOutcomes = [
    'sh2 and id4 with equal markers' => $wireAttempt($sh2Json, 'created', $id4Wire, 'created'),
    'sh2 with a null marker' => $wireAttempt($sh2Json, null, null, null),
    'sh2 with a different marker body' => $wireAttempt(json_encode(array_replace($sh2Wire, ['admission' => 'restored']), $wireFlags),
        'created', null, null),
    'sh2 with a non-string admission' => $wireAttempt(json_encode(array_replace($sh2Wire, ['admission' => 1]), $wireFlags),
        'created', null, null),
    'sh1 carrying admission' => $wireAttempt(json_encode($mirrorV1 + ['admission' => 'created'], $wireFlags), 'created', null, null),
    'invalid v1 json' => $wireAttempt('{}', null, null, null),
    'id4 with a null marker' => $wireAttempt($sh1Json, null, $id4Wire, null),
    'id4 with a different marker body' => $wireAttempt($sh2Json, 'created', json_encode(array_replace(
        json_decode($id4Wire, true, 16, JSON_THROW_ON_ERROR), ['admission' => 'restored']), $wireFlags), 'created'),
    'id2 carrying admission' => $wireAttempt($sh2Json, 'created', json_encode(json_decode($mirrorJson, true, 16, JSON_THROW_ON_ERROR)
        + ['admission' => 'created'], $wireFlags), 'created'),
];
$wireExpected = [
    'sh2 and id4 with equal markers' => 'accepted',
    'sh2 with a null marker' => 'managed customer admission does not match its frozen body',
    'sh2 with a different marker body' => 'managed customer admission does not match its frozen body',
    'sh2 with a non-string admission' => 'managed customer admission does not match its frozen body',
    'sh1 carrying admission' => 'managed customer admission does not match its frozen body',
    'invalid v1 json' => 'managed customer admission does not match its frozen body',
    'id4 with a null marker' => 'managed customer identity admission does not match its frozen body',
    'id4 with a different marker body' => 'managed customer identity admission does not match its frozen body',
    // Thirteen keys outside schema 4/5 fail the exact-shape check before the admission check.
    'id2 carrying admission' => 'managed customer identity payload conflicts with binding',
];
$wireMismatches = array_keys(array_filter($wireExpected, static fn(string $expected, string $case): bool =>
    $expected === 'accepted' ? $wireOutcomes[$case] !== 'accepted' : !str_contains($wireOutcomes[$case], $expected),
    ARRAY_FILTER_USE_BOTH));
mcil_mysql_check($wireMismatches === []
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($mirrorCustomer))->fetchColumn() === 0,
    'the insert guards freeze SH2/ID4 admission equal to the marker and refuse it on SH1/ID2 or with a NULL or different marker'
    . ($wireMismatches === [] ? '' : ' [' . implode('; ', $wireMismatches) . ']'));
$immutableFixture = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Immutable Marker Fixture', 'immutable-marker-fixture', 'immutable@example.invalid', null, '', true));
$immutableCustomer = $pdo->quote((string)$immutableFixture['customer_id']);
$legacyCustomerQuoted = $pdo->quote($customerId);
mcil_mysql_check($immutableFixture['admitted'] === true
    && $guardRefuses(fn() => $pdo->exec("UPDATE managed_customer_outbox SET admission=NULL WHERE suite_customer_id=$immutableCustomer"),
        'managed customer admission is immutable')
    && $guardRefuses(fn() => $pdo->exec("UPDATE managed_customer_identity_outbox SET admission=NULL WHERE suite_customer_id=$immutableCustomer"),
        'managed customer identity business event is immutable')
    && $guardRefuses(fn() => $pdo->exec("UPDATE managed_customer_outbox SET admission='created' WHERE source_version=1 AND suite_customer_id=$legacyCustomerQuoted"),
        'managed customer admission is immutable')
    && $guardRefuses(fn() => $pdo->exec("UPDATE managed_customer_identity_outbox SET admission='created' WHERE source_version=1 AND suite_customer_id=$legacyCustomerQuoted"),
        'managed customer identity business event is immutable')
    && $guardRefuses(fn() => $restricted->exec("UPDATE managed_customer_identity_outbox SET admission=NULL WHERE suite_customer_id=$immutableCustomer"),
        'denied')
    && $pdo->query("SELECT admission FROM managed_customer_identity_outbox WHERE suite_customer_id=$immutableCustomer")->fetchColumn() === 'created',
    'markers are immutable on both channels, a NULL is never upgraded, and the worker cannot write the column');
$immutableBodies = array_map(static fn(string $table): array => json_decode((string)$pdo->query('SELECT payload_json FROM ' . $table
    . " WHERE source_version=1 AND suite_customer_id=$immutableCustomer")->fetchColumn(), true, 16, JSON_THROW_ON_ERROR),
    ['managed_customer_outbox', 'managed_customer_identity_outbox']);
mcil_mysql_check($immutableBodies[0]['schema_version'] === 2 && array_key_last($immutableBodies[0]) === 'admission'
    && $immutableBodies[0]['admission'] === 'created'
    && $immutableBodies[1]['schema_version'] === 4 && array_key_last($immutableBodies[1]) === 'admission'
    && $immutableBodies[1]['admission'] === 'created',
    'the real admitted create freezes SH2 and ID4 wires whose admission equals both stored markers');
$restricted = null;
$portalClient = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client($tx,1,'Portal SQL Fixture'));
$portalCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$portalClient")->fetchColumn();
$upgradePortal = static fn(PDO $tx, bool $apply): array => mp_managed_customer_identity_upgrade_client(
    $tx,1,$portalClient,$portalCustomer,'Portal SQL Fixture',1,'portal-sql-fixture',null,null,$apply
);
$write(1, static fn(PDO $tx): array => $upgradePortal($tx,false));
$write(1, static fn(PDO $tx): array => $upgradePortal($tx,true));
$write(1, static fn(PDO $tx): array => $upgradePortal($tx,true));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_rename_client($tx,1,$portalClient,'Portal SQL Fixture',1,'Portal SQL Renamed'));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx,1,$portalClient));
$portalBodies = $pdo->query('SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='.$pdo->quote($portalCustomer).' ORDER BY source_version')->fetchAll(PDO::FETCH_COLUMN);
$portalEvents = array_map(static fn(string $raw): array => json_decode($raw,true,16,JSON_THROW_ON_ERROR),$portalBodies);
mcil_mysql_check(count($portalEvents)===3 && array_column($portalEvents,'schema_version')===[3,3,3]
    && array_column($portalEvents,'weekly_report_email')===[null,null,null]
    && array_column($portalEvents,'owner_invite_email')===[null,null,null]
    && array_column($portalEvents,'status')===['active','active','inactive'],
    'MySQL upgrade, exact replay, rename and delete retain null-contact history');
$portalEmitted = [];
$portalSender = static function (string $raw, ?string &$error, ?int &$status) use (&$portalEmitted): bool {
    $event=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    $portalEmitted[] = [$event['customer_id'], $event['source_version'], $event['schema_version']];
    $ack=['ok'=>true,'schema_version'=>$event['schema_version'],'provider_tenant_slug'=>$event['provider_tenant_slug'],
        'customer_id'=>$event['customer_id'],'source_version'=>$event['source_version'],'event_id'=>$event['event_id'],
        'status'=>$event['status'],'identity_tenant_slug'=>$event['identity_tenant_slug'],
        'receipt_id'=>mp_managed_customer_identity_expected_receipt_id($raw,$event)];
    $status=200; $error=mp_managed_customer_identity_validate_response(json_encode($ack,JSON_THROW_ON_ERROR),200,$raw,$event);
    return $error===null;
};
$restricted = mp_managed_customer_identity_dispatch_database();
// The house fixture routes tenant-wide, so the admitted Immutable Marker Fixture v1 above is also pending.
// It is older (lower id) and has no undelivered predecessor, so the first tick legitimately sends it
// before portal v1; later ticks wait on each portal predecessor in turn.
$pendingBefore = $pdo->query('SELECT suite_customer_id, source_version FROM managed_customer_identity_outbox
    WHERE delivered_at IS NULL AND dead_lettered_at IS NULL ORDER BY id')->fetchAll(PDO::FETCH_NUM);
$deliveries=[$dispatch($restricted,$portalSender),$dispatch($restricted,$portalSender),$dispatch($restricted,$portalSender),
    $dispatch($restricted,$portalSender)];
// A60: the admitted Immutable Marker Fixture birth is ID4; the unadmitted portal upgrade stays ID3.
$expectedEmitted = [[(string)$immutableFixture['customer_id'],1,4],[$portalCustomer,1,3],[$portalCustomer,2,3],[$portalCustomer,3,3]];
$deliveredAfter = $pdo->query('SELECT suite_customer_id, source_version FROM managed_customer_identity_outbox
    WHERE delivered_at IS NOT NULL AND (suite_customer_id=' . $immutableCustomer . ' OR suite_customer_id=' . $pdo->quote($portalCustomer)
    . ') ORDER BY id')->fetchAll(PDO::FETCH_NUM);
mcil_mysql_check(array_map(static fn(array $row): array => [(string)$row[0], (int)$row[1]], $pendingBefore)
        === array_map(static fn(array $sent): array => [$sent[0], $sent[1]], $expectedEmitted)
    && array_column($deliveries,'sent')===[2,1,1,0] && array_column($deliveries,'failed')===[0,0,0,0]
    && $deliveries[3]===['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0]
    && $portalEmitted === $expectedEmitted
    && array_map(static fn(array $row): array => [(string)$row[0], (int)$row[1]], $deliveredAfter)
        === array_map(static fn(array $sent): array => [$sent[0], $sent[1]], $expectedEmitted)
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE delivered_at IS NULL')->fetchColumn() === 0,
    'restricted sender delivers all three portal-only events in order, plus exactly the one pending admitted house event, and nothing else');
$restricted=null;
$wrongMode=$portalEvents[0]; $wrongMode['schema_version']=2;
mcil_mysql_check(!mp_managed_customer_identity_v2_payload_valid($wrongMode), 'null-contact event cannot downgrade to schema 2');
$export = getenv('MILEPOST_PORTAL_TEST_WIRE_EXPORT') ?: '';
if ($export !== '') {
    $packet=[];
    foreach($portalBodies as $raw) $packet[]=['body'=>$raw,'signature'=>mp_managed_customer_identity_sign_request($raw,str_repeat('a',64)),
        'expected_receipt_id'=>mp_managed_customer_identity_expected_receipt_id($raw,json_decode($raw,true,16,JSON_THROW_ON_ERROR))];
    if(file_put_contents($export,json_encode($packet,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n")===false) throw new RuntimeException('Could not export synthetic wire proof');
}

// Retained operational lifecycle: existing SQL guards accept it without new DDL.
$metadataCreated = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Metadata Native Fixture', 'metadata-native-fixture', 'reports@example.invalid', null));
$metadataClient = $metadataCreated['client_id'];
$metadataCustomer = $metadataCreated['customer_id'];
$metadataEvent = mp_managed_customer_uuidv4();
$inactiveMetadata = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_update_metadata(
    $tx, 1, $metadataClient, 1, 'Metadata Native Fixture', 'active', 'Metadata Inactive', 'inactive', $metadataEvent));
mcil_mysql_check($inactiveMetadata['source_version'] === 2 && $inactiveMetadata['status'] === 'inactive'
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$metadataClient")->fetchColumn() === 1
    && $pdo->query('SELECT status FROM managed_customer_identity_outbox WHERE event_id='.$pdo->quote($metadataEvent))->fetchColumn() === 'inactive',
    'native immutable guards accept retained inactive metadata with one paired event');
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_rename_client(
    $tx, 1, $metadataClient, 'Metadata Inactive', 2, 'Metadata Inactive Renamed'));
mcil_mysql_check($pdo->query('SELECT status FROM managed_customer_identity_outbox WHERE suite_customer_id='
    .$pdo->quote($metadataCustomer).' AND source_version=3')->fetchColumn() === 'inactive',
    'native rename preserves retained inactive identity state');
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_update_metadata(
    $tx, 1, $metadataClient, 3, 'Metadata Inactive Renamed', 'inactive', 'Metadata Explicit Active', 'active', mp_managed_customer_uuidv4()));
mcil_mysql_check((int)$pdo->query("SELECT suite_customer_version FROM clients WHERE id=$metadataClient")->fetchColumn() === 4
    && $pdo->query('SELECT status FROM managed_customer_identity_outbox WHERE suite_customer_id='
        .$pdo->quote($metadataCustomer).' AND source_version=4')->fetchColumn() === 'active',
    'native retained restoration requires explicit exact-current active input');
// Same-UUID restore and initial portal-only creation under the installed guards.
$restoreSource = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Restore Fixture', 'mysql-restore-fixture', 'restore@example.invalid', null));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$restoreSource['client_id']));
$restoreCustomer = (string)$restoreSource['customer_id'];
$restoreCall = static fn(): array => $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, $restoreCustomer, 'MySQL Restore Fixture', 2, 'mysql-restore-fixture', true));
$restoreCounts = static fn(): array => array_map(static fn(string $table): int => (int)$pdo->query(
    "SELECT COUNT(*) FROM $table WHERE suite_customer_id=" . $pdo->quote($restoreCustomer))->fetchColumn(),
    ['clients', 'managed_customer_outbox', 'managed_customer_identity_outbox']);
$holder = new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4", $user, $password, [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
$holder->beginTransaction();
$holder->query('SELECT status FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
$pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
$restoreWaited = false;
try { $restoreCall(); } catch (PDOException $e) { $restoreWaited = true; }
$holder->rollBack();
$holder = null;
$pdo->exec('SET SESSION innodb_lock_wait_timeout=DEFAULT');
mcil_mysql_check($restoreWaited && !$pdo->inTransaction() && $restoreCounts() === [0, 2, 2],
    'MySQL restore serializes behind the active tenant lock and a timed-out attempt writes nothing');
$restoredMySql = $restoreCall();
$restoreReplayMySql = $restoreCall();
$restoredIdentityMySql = $pdo->query('SELECT event_id,status FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($restoreCustomer) . ' AND source_version=3')->fetch();
mcil_mysql_check($restoredMySql['outcome'] === 'created' && $restoreReplayMySql['outcome'] === 'existing'
    && $restoreReplayMySql['event_id'] === $restoredMySql['event_id']
    && $restoreReplayMySql['client_id'] === $restoredMySql['client_id']
    && $restoreCounts() === [1, 3, 3] && is_array($restoredIdentityMySql)
    && $restoredIdentityMySql['event_id'] === $restoredMySql['event_id'] && $restoredIdentityMySql['status'] === 'active',
    'MySQL guards accept the same-event active v3 on both channels and an exact retry writes nothing');
$restoreDelivered = [];
$restoreOrderSender = static function (string $raw, ?string &$error, ?int &$status) use (
    &$restoreDelivered, $portalSender, $restoreCustomer
): bool {
    $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if ($event['customer_id'] === $restoreCustomer) $restoreDelivered[] = [$event['source_version'], $event['status']];
    return $portalSender($raw, $error, $status);
};
$restricted = mp_managed_customer_identity_dispatch_database();
for ($tick = 0; $tick < 6; $tick++) $dispatch($restricted, $restoreOrderSender);
$restricted = null;
mcil_mysql_check($restoreDelivered === [[1, 'active'], [2, 'inactive'], [3, 'active']],
    'restricted MySQL sender keeps the restored lineage ordered: original inactive v2 before active v3');

$valleyMySql = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Valley Fixture', 'mysql-valley-fixture', null, null));
$valleyRetryMySql = $write(1, static fn(PDO $tx): ?array => mp_managed_customer_identity_creation_replay(
    $tx, 1, 'MySQL Valley Fixture', 'mysql-valley-fixture', null, null));
$valleyBindingMySql = $pdo->query('SELECT weekly_report_email,owner_invite_email FROM managed_customer_identity_bindings
    WHERE suite_customer_id=' . $pdo->quote((string)$valleyMySql['customer_id']))->fetch();
$valleyEventMySql = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox
    WHERE suite_customer_id=' . $pdo->quote((string)$valleyMySql['customer_id']))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
mcil_mysql_check(is_array($valleyRetryMySql) && $valleyRetryMySql['customer_id'] === $valleyMySql['customer_id']
    && $valleyRetryMySql['client_id'] === $valleyMySql['client_id']
    && $valleyBindingMySql === ['weekly_report_email'=>null, 'owner_invite_email'=>null]
    && $valleyEventMySql['schema_version'] === 3 && $valleyEventMySql['weekly_report_email'] === null
    && $valleyEventMySql['owner_invite_email'] === null,
    'MySQL portal guards accept an initial null-contact house identity and its exact normalized retry');

$pdo->exec("INSERT INTO users (id,tenant_id,is_active,role,suite_subject) VALUES (72,2,1,'admin','t72u72')");
$pdo->exec("INSERT INTO suite_managed_providers
    (tenant_id,issuer_tenant_id,provider_slug,owner_user_id,owner_subject,lease_until)
    VALUES (2,72,'other-provider',72,'t72u72',UTC_TIMESTAMP() + INTERVAL 240 SECOND)");
$providerRows = static fn(): array => [
    (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE tenant_id=2')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE tenant_id=2')->fetchColumn(),
];
$providerBefore = $providerRows();
$providerPortalMySql = $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 2, 'Provider Portal MySQL', 'm72-provider-portal-mysql', null, null, '', true));
$providerPortalEventMySql = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox
    WHERE suite_customer_id=' . $pdo->quote((string)$providerPortalMySql['customer_id']))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$providerReportMySql = $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 2, 'Provider Report MySQL', 'm72-provider-report-mysql', 'provider-reports@example.invalid', null));
$providerEventMySql = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox
    WHERE suite_customer_id=' . $pdo->quote((string)$providerReportMySql['customer_id']))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
// A60: the admitted null-contact birth is the ID5 wire; the unadmitted report-contact birth stays ID2.
mcil_mysql_check($providerPortalMySql['admitted'] === true && $providerPortalEventMySql['schema_version'] === 5
    && array_key_last($providerPortalEventMySql) === 'admission' && $providerPortalEventMySql['admission'] === 'created'
    && $providerPortalEventMySql['provider_tenant_slug'] === 'other-provider'
    && $providerPortalEventMySql['weekly_report_email'] === null && $providerPortalEventMySql['owner_invite_email'] === null
    && $providerRows() === [$providerBefore[0] + 2, $providerBefore[1] + 2]
    && $providerEventMySql['provider_tenant_slug'] === 'other-provider' && $providerEventMySql['schema_version'] === 2,
    'MySQL guards admit a null-contact schema-5 identity for the admitted managed provider and keep report-contact onboarding');
// The database binding and insert guards themselves refuse a provider that is not currently admitted.
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES (3,'foreign-provider','Foreign Provider','active')");
$nullBinding = static fn(int $tenantId, string $slug): int|false => $pdo->exec(
    'INSERT INTO managed_customer_identity_bindings (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email)
     VALUES (' . $tenantId . ',' . $pdo->quote(mp_managed_customer_uuidv4()) . ',' . $pdo->quote($slug) . ',NULL)');
$providerGuardRefusals = [$guardRefuses(fn() => $nullBinding(3, 'm73-foreign-null'), 'portal identity provider is not admitted')];
$pdo->exec("UPDATE suite_managed_providers SET lease_until='2000-01-01 00:00:00' WHERE tenant_id=2");
$providerGuardRefusals[] = $guardRefuses(fn() => $nullBinding(2, 'm72-expired-null'), 'portal identity provider is not admitted');
$expiredPortalRefused = false;
try {
    $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
        $tx, 2, 'Expired Portal MySQL', 'm72-expired-portal-mysql', null, null));
} catch (TenantLifecycleInvalid $e) { $expiredPortalRefused = true; }
$pdo->exec('UPDATE suite_managed_providers SET lease_until=UTC_TIMESTAMP() + INTERVAL 240 SECOND WHERE tenant_id=2');
$pdo->exec('UPDATE users SET is_active=0 WHERE id=72');
$providerGuardRefusals[] = $guardRefuses(fn() => $nullBinding(2, 'm72-inactive-owner-null'), 'portal identity provider is not admitted');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=72');
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$providerGuardRefusals[] = $guardRefuses(fn() => $nullBinding(2, 'm72-suspended-null'), 'portal identity provider is not admitted');
$pdo->exec("UPDATE tenants SET status='active' WHERE id=2");
mcil_mysql_check($providerGuardRefusals === [true, true, true, true] && $expiredPortalRefused
    && $providerRows() === [$providerBefore[0] + 2, $providerBefore[1] + 2]
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE tenant_id=3')->fetchColumn() === 0,
    'MySQL guards refuse foreign, expired-lease, inactive-owner and suspended providers before any null-contact write');
// A110: the actual restricted sender for a non-house managed provider. The synthetic principal gains
// ONLY the provider-proof reads already proved on production: the registry, plus users id, tenant_id,
// role, is_active and suite_subject. It sends the admitted null-contact (ID5) birth only while the
// provider is current. Expired, foreign, inactive-owner and suspended states send nothing.
$admin->exec("GRANT SELECT ON $quotedSchema.suite_managed_providers TO $account");
$admin->exec("GRANT SELECT (id, tenant_id, role, is_active, suite_subject) ON $quotedSchema.users TO $account");
$restricted = mp_managed_customer_identity_dispatch_database();
$providerPortalCustomer = (string)$providerPortalMySql['customer_id'];
$providerPortalId = (int)$pdo->query('SELECT id FROM managed_customer_identity_outbox WHERE source_version=1 AND suite_customer_id='
    . $pdo->quote($providerPortalCustomer))->fetchColumn();
$providerSent = [];
$providerSender = static function (string $raw, ?string &$error, ?int &$status) use (&$providerSent, $portalSender): bool {
    $providerSent[] = (string)json_decode($raw, true)['customer_id'];
    return $portalSender($raw, $error, $status);
};
$providerTick = static function (int $tenantId) use (&$restricted, $providerSender): ?array {
    try {
        return tenant_scope($tenantId, static fn(): array =>
            mp_managed_customer_identity_dispatch_due($restricted, 10, $providerSender));
    } catch (TenantLifecycleInvalid $e) {
        return null;
    }
};
$idleTick = ['due' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0];
$pdo->exec("UPDATE suite_managed_providers SET lease_until='2000-01-01 00:00:00' WHERE tenant_id=2");
$expiredTick = $providerTick(2);
$pdo->exec('UPDATE suite_managed_providers SET lease_until=UTC_TIMESTAMP() + INTERVAL 240 SECOND WHERE tenant_id=2');
$foreignTick = $providerTick(3);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=72');
$ownerTick = $providerTick(2);
$pdo->exec('UPDATE users SET is_active=1 WHERE id=72');
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$suspendedTick = $providerTick(2);
$pdo->exec("UPDATE tenants SET status='active' WHERE id=2");
mcil_mysql_check($expiredTick === $idleTick && $foreignTick === $idleTick && $ownerTick === $idleTick
    && $suspendedTick === null && $providerSent === []
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE tenant_id=2 AND delivered_at IS NOT NULL')
        ->fetchColumn() === 0,
    'the restricted sender sends nothing for an expired, foreign, inactive-owner or suspended managed provider');
$providerSuccess = $providerTick(2);
$providerRow = $pdo->query("SELECT delivered_at, error_code, http_status FROM managed_customer_identity_outbox WHERE id=$providerPortalId")->fetch();
$deniedTo = static function (callable $call): bool {
    try { $call(); } catch (PDOException $e) { return $e->getCode() === '42000'; }
    return false;
};
mcil_mysql_check(is_array($providerSuccess) && $providerSuccess['failed'] === 0 && $providerSuccess['sent'] >= 1
    && in_array($providerPortalCustomer, $providerSent, true)
    && $providerRow['delivered_at'] !== null && $providerRow['error_code'] === '' && (int)$providerRow['http_status'] === 200
    && $deniedTo(static fn() => $restricted->query('SELECT id FROM clients LIMIT 0'))
    && $deniedTo(static fn() => $restricted->query('SELECT id FROM managed_customer_outbox LIMIT 0'))
    && $deniedTo(static fn() => $restricted->exec("UPDATE managed_customer_identity_outbox SET payload_json=payload_json WHERE id=$providerPortalId"))
    && $deniedTo(static fn() => $restricted->exec('UPDATE suite_managed_providers SET lease_until=lease_until WHERE tenant_id=2'))
    && $deniedTo(static fn() => $restricted->exec('UPDATE users SET is_active=is_active WHERE id=72')),
    'with only provider-proof reads the restricted sender delivers the current managed provider\'s admitted null-contact birth, '
    . 'and still cannot read clients or the other channel or write business state');
$restricted = null;

// The restricted worker routes admitted rows with unchanged grants; a legacy restore waits behind its v2.
$CONFIG['managed_customer_identity_dispatch']['tenant_wide_slugs'] = [];
$lifestyleId = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'MySQL Lifestyle Fixture'));
$lifestyleCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$lifestyleId")->fetchColumn();
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_upgrade_client(
    $tx, 1, $lifestyleId, $lifestyleCustomer, 'MySQL Lifestyle Fixture', 1, 'mysql-lifestyle-fixture',
    'lifestyle@example.invalid', null, true));
$pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at=UTC_TIMESTAMP(), http_status=200
    WHERE source_version=1 AND suite_customer_id=" . $pdo->quote($lifestyleCustomer));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, $lifestyleId));
$lifestyleRestored = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, $lifestyleCustomer, 'MySQL Lifestyle Fixture', 2, 'mysql-lifestyle-fixture', true));
$workerAdmitted = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Worker Admitted', 'mysql-worker-admitted', 'worker-admitted@example.invalid', null, '', true));
$workerSent = [];
$workerSender = static function (string $raw, ?string &$error, ?int &$status) use (&$workerSent, $portalSender): bool {
    $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $workerSent[] = [$event['customer_id'], $event['source_version']];
    return $portalSender($raw, $error, $status);
};
$restricted = mp_managed_customer_identity_dispatch_database();
$workerTicks = [$dispatch($restricted, $workerSender), $dispatch($restricted, $workerSender)];
$lifestyleIdentity = $pdo->query('SELECT source_version,admission,attempts,delivered_at FROM managed_customer_identity_outbox
    WHERE suite_customer_id=' . $pdo->quote($lifestyleCustomer) . ' ORDER BY source_version')->fetchAll();
mcil_mysql_check($lifestyleRestored['admitted'] === true && $workerAdmitted['admitted'] === true
    && array_column($lifestyleIdentity, 'admission') === [null, null, 'restored']
    && in_array([(string)$workerAdmitted['customer_id'], 1], $workerSent, true)
    && !in_array($lifestyleCustomer, array_column($workerSent, 0), true)
    && (int)$lifestyleIdentity[1]['attempts'] === 0 && $lifestyleIdentity[1]['delivered_at'] === null
    && (int)$lifestyleIdentity[2]['attempts'] === 0 && $lifestyleIdentity[2]['delivered_at'] === null,
    'the restricted worker sends an admitted create, never the unadmitted v2, and holds the restored v3 behind it');
$pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at=UTC_TIMESTAMP(), http_status=200
    WHERE source_version=2 AND suite_customer_id=" . $pdo->quote($lifestyleCustomer));
$workerSent = [];
$dispatch($restricted, $workerSender);
$restricted = null;
mcil_mysql_check($workerSent === [[$lifestyleCustomer, 3]],
    'once the original v2 has its own receipt, the restricted worker sends the restored v3');
// Paired rollback and retry under the real guards: a refused ID v3 also removes the v1 marker.
$pairedSource = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Paired Restore', 'mysql-paired-restore', 'paired@example.invalid', null, '', true));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$pairedSource['client_id']));
$pairedCounts = static fn(): array => array_map(static fn(string $table): int => (int)$pdo->query(
    "SELECT COUNT(*) FROM $table WHERE suite_customer_id=" . $pdo->quote((string)$pairedSource['customer_id']))->fetchColumn(),
    ['clients', 'managed_customer_outbox', 'managed_customer_identity_outbox']);
$pairedBefore = $pairedCounts();
$pdo->exec("CREATE TRIGGER trg_test_refuse_restored_identity
    BEFORE INSERT ON managed_customer_identity_outbox FOR EACH ROW
    FOLLOWS trg_mci_outbox_insert_guard
    BEGIN IF NEW.admission='restored' THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test restored refusal';
    END IF; END");
$pairedRefused = false;
try {
    $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
        $tx, 1, (string)$pairedSource['customer_id'], 'MySQL Paired Restore', 2, 'mysql-paired-restore', true));
} catch (PDOException $e) { $pairedRefused = str_contains($e->getMessage(), 'test restored refusal'); }
$pairedAfterRefusal = $pairedCounts();
$pdo->exec('DROP TRIGGER trg_test_refuse_restored_identity');
$pairedRetry = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, (string)$pairedSource['customer_id'], 'MySQL Paired Restore', 2, 'mysql-paired-restore', true));
$pairedMarkers = $pdo->query('SELECT v.admission AS v1, i.admission AS identity FROM managed_customer_outbox v
    JOIN managed_customer_identity_outbox i ON i.tenant_id=v.tenant_id AND i.suite_customer_id=v.suite_customer_id
     AND i.source_version=v.source_version WHERE v.suite_customer_id=' . $pdo->quote((string)$pairedSource['customer_id'])
    . ' ORDER BY v.source_version')->fetchAll();
mcil_mysql_check($pairedRefused && $pairedAfterRefusal === $pairedBefore && $pairedBefore === [0, 2, 2]
    && $pairedRetry['admitted'] === true && $pairedCounts() === [1, 3, 3]
    && $pairedMarkers === [['v1'=>'created','identity'=>'created'], ['v1'=>null,'identity'=>null],
        ['v1'=>'restored','identity'=>'restored']],
    'a refused ID v3 rolls back the client and v1 marker together, and the retry stores the matching pair');
$pairedV3Bodies = array_map(static fn(string $table): array => json_decode((string)$pdo->query('SELECT payload_json FROM ' . $table
    . ' WHERE source_version=3 AND suite_customer_id=' . $pdo->quote((string)$pairedSource['customer_id']))->fetchColumn(),
    true, 16, JSON_THROW_ON_ERROR), ['managed_customer_outbox', 'managed_customer_identity_outbox']);
mcil_mysql_check($pairedV3Bodies[0]['schema_version'] === 2 && $pairedV3Bodies[0]['admission'] === 'restored'
    && $pairedV3Bodies[1]['schema_version'] === 4 && $pairedV3Bodies[1]['admission'] === 'restored'
    && $pairedRetry['identity_schema_version'] === 4,
    'the real admitted restore freezes SH2 and ID4 wires carrying the restored marker');

// A80 on real MySQL. The REGEXP_LIKE twin agrees with the PHP predicate (NULL, case, length,
// malformed), even against a case-insensitive literal collation. Then one already-restored chain
// delivers v2 then v3 on BOTH channels, with the ID steps only on the dedicated restricted principal.
$armedProbe = $pdo->prepare('SELECT ' . mp_managed_customer_exact_armed_sql($pdo, 'o.error_code')
    . ' FROM (SELECT CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci AS error_code) o');
$armedParity = [];
foreach ([null, '', 'http_500', 'opexact_armed_' . str_repeat('a', 32), 'opexact_armed_' . str_repeat('A', 32),
    'OPEXACT_ARMED_' . str_repeat('a', 32), 'opexact_armed_' . str_repeat('a', 31), 'opexact_armed_' . str_repeat('a', 33),
    'opexact_armed_' . str_repeat('a', 32) . "\n", 'opexact_armed_' . str_repeat('g', 32),
    'xopexact_armed_' . str_repeat('a', 31), 'opexact_armed_'] as $case) {
    $armedProbe->execute([$case]);
    $armedParity[] = ((int)$armedProbe->fetchColumn() === 1) === mp_managed_customer_exact_armed($case);
}
mcil_mysql_check(count($armedParity) === 12 && !in_array(false, $armedParity, true),
    'the MySQL exact-sentinel twin matches the PHP predicate on NULL, case, length and malformed lookalikes');
$CONFIG['managed_customer_dispatch'] = ['enabled' => true, 'tenant_slugs' => ['8west'], 'customer_ids' => [],
    'tenant_wide_slugs' => [], 'endpoint' => 'https://safeharbor.example.invalid/api/svc/customers.php',
    'hmac_secret' => str_repeat('c', 64), 'timeout_seconds' => 1];
$exactSource = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Exact Chain', 'mysql-exact-chain', 'exact@example.invalid', null));
$exactCustomer = (string)$exactSource['customer_id'];
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$exactSource['client_id']));
$exactRestore = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_restore_client(
    $tx, 1, $exactCustomer, 'MySQL Exact Chain', 2, 'mysql-exact-chain', true));
$pdo->exec('UPDATE managed_customer_outbox SET delivered_at=UTC_TIMESTAMP(), last_http_status=200
    WHERE source_version=1 AND suite_customer_id=' . $pdo->quote($exactCustomer));
$pdo->exec('UPDATE managed_customer_identity_outbox SET delivered_at=UTC_TIMESTAMP(), http_status=200
    WHERE source_version=1 AND suite_customer_id=' . $pdo->quote($exactCustomer));
$exactExpected = static function (string $table, int $version) use ($pdo, $exactCustomer): array {
    $rows = $pdo->query("SELECT * FROM $table WHERE suite_customer_id=" . $pdo->quote($exactCustomer)
        . ' ORDER BY source_version')->fetchAll();
    return ['tenant_slug' => '8west', 'outbox_id' => (int)$rows[$version - 1]['id'],
        'event_id' => (string)$rows[$version - 1]['event_id'], 'customer_id' => $exactCustomer,
        'source_version' => $version, 'status' => (string)$rows[$version - 1]['status'], 'display_name' => 'MySQL Exact Chain',
        'payload_sha256' => hash('sha256', (string)$rows[$version - 1]['payload_json']),
        'restored_source_version' => 3, 'restored_event_id' => (string)$rows[2]['event_id'],
        'restored_payload_sha256' => hash('sha256', (string)$rows[2]['payload_json'])];
};
$exactFrozen = static fn(): array => array_map(static fn(string $table): array => $pdo->query(
    "SELECT id, payload_json, admission FROM $table WHERE suite_customer_id=" . $pdo->quote($exactCustomer) . ' ORDER BY id')
    ->fetchAll(), ['managed_customer_outbox', 'managed_customer_identity_outbox']);
$exactFrozenBefore = $exactFrozen();
$shExactSent = [];
$shExactSender = static function (string $raw, ?string &$error, ?int &$status) use (&$shExactSent): bool {
    $shExactSent[] = (int)json_decode($raw, true)['source_version'];
    $status = 200;
    return true;
};
$shEarly = false;
try {
    tenant_scope(1, static fn(): array => mp_managed_customer_deliver_restored_event(
        $pdo, 1, '8west', $exactExpected('managed_customer_outbox', 3), false, $shExactSender));
} catch (TenantLifecycleInvalid $e) { $shEarly = true; }
$shStep2 = tenant_scope(1, static fn(): array => mp_managed_customer_deliver_restored_event(
    $pdo, 1, '8west', $exactExpected('managed_customer_outbox', 2), false, $shExactSender));
$shStep3 = tenant_scope(1, static fn(): array => mp_managed_customer_deliver_restored_event(
    $pdo, 1, '8west', $exactExpected('managed_customer_outbox', 3), false, $shExactSender));
$shExactRows = $pdo->query('SELECT last_error, last_http_status, delivered_at FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($exactCustomer) . ' ORDER BY source_version')->fetchAll();
mcil_mysql_check($exactRestore['admitted'] === true && $shEarly && $shStep2['state'] === 'delivered'
    && $shStep3['state'] === 'delivered' && $shExactSent === [2, 3]
    && array_column($shExactRows, 'last_error') === ['', '', '']
    && array_map('intval', array_column($shExactRows, 'last_http_status')) === [200, 200, 200]
    && !in_array(null, array_column($shExactRows, 'delivered_at'), true),
    'MySQL exact Safeharbor steps deliver the restored chain v2 then v3, never v3 first');
// The ID channel: an earlier invocation's committed sentinel holds the exact step and ordinary dispatch.
$restricted = mp_managed_customer_identity_dispatch_database();
$idExpected2 = $exactExpected('managed_customer_identity_outbox', 2);
$foreignNonce = 'opexact_armed_' . str_repeat('e', 32);
$pdo->exec("UPDATE managed_customer_identity_outbox SET error_code='$foreignNonce' WHERE id=" . $idExpected2['outbox_id']);
$identitySends = [];
// Only this customer's sends are recorded; earlier admitted fixtures may legitimately drain alongside.
$identityExactSender = static function (string $raw, ?string &$error, ?int &$status) use (
    &$identitySends, $portalSender, $exactCustomer
): bool {
    $event = json_decode($raw, true);
    if ($event['customer_id'] === $exactCustomer) $identitySends[] = [$exactCustomer, (int)$event['source_version']];
    return $portalSender($raw, $error, $status);
};
$idHeld = tenant_scope(1, static fn(): array => mp_managed_customer_identity_deliver_exact_event(
    $restricted, 1, '8west', $idExpected2, false, $identityExactSender));
$CONFIG['managed_customer_identity_dispatch']['customer_ids'] = [$exactCustomer];
$dispatch($restricted, $identityExactSender);
$CONFIG['managed_customer_identity_dispatch']['customer_ids'] = [];
mcil_mysql_check($idHeld['state'] === 'unresolved' && $idHeld['sender_entered'] === false && $identitySends === []
    && $pdo->query('SELECT error_code FROM managed_customer_identity_outbox WHERE id=' . $idExpected2['outbox_id'])->fetchColumn() === $foreignNonce,
    'on MySQL an armed ID target holds the exact step and the restricted ordinary sender, with no send');
$pdo->exec("UPDATE managed_customer_identity_outbox SET error_code='' WHERE id=" . $idExpected2['outbox_id']); // test-only recovery
$idStep2 = tenant_scope(1, static fn(): array => mp_managed_customer_identity_deliver_exact_event(
    $restricted, 1, '8west', $idExpected2, false, $identityExactSender));
$idStep3 = tenant_scope(1, static fn(): array => mp_managed_customer_identity_deliver_exact_event(
    $restricted, 1, '8west', $exactExpected('managed_customer_identity_outbox', 3), false, $identityExactSender));
$idReplay = tenant_scope(1, static fn(): array => mp_managed_customer_identity_deliver_exact_event(
    $restricted, 1, '8west', $exactExpected('managed_customer_identity_outbox', 3), false, $identityExactSender));
$restricted = null;
$idExactRows = $pdo->query('SELECT payload_json, error_code, http_status, delivered_at FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($exactCustomer) . ' ORDER BY source_version')->fetchAll();
mcil_mysql_check($idStep2['state'] === 'delivered' && $idStep3['state'] === 'delivered'
    && $idReplay['state'] === 'already_delivered' && $identitySends === [[$exactCustomer, 2], [$exactCustomer, 3]]
    && $idStep2['expected_receipt_id'] === mp_managed_customer_identity_expected_receipt_id(
        (string)$idExactRows[1]['payload_json'], json_decode((string)$idExactRows[1]['payload_json'], true))
    && array_column($idExactRows, 'error_code') === ['', '', '']
    && array_map('intval', array_column($idExactRows, 'http_status')) === [200, 200, 200]
    && $exactFrozen() === $exactFrozenBefore,
    'MySQL exact ID steps under the dedicated principal deliver v2 then v3 once, replay with no send and change no frozen row');

// A112: r3 roster provenance on real stored rows, through the existing tenant_scope and helper.
// - The approved snapshot proves a legacy business by its tenant, issuer, permanent binding and BOTH
//   raw v1 birth hashes.
// - A bound, dispatch-listed retired canary outside the snapshot stays out.
// - Every drifted tuple makes the directory unavailable.
// - Physical deletion keeps the retained birth proof.
// - Roster membership never routes delivery.
$legacyApproved = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Legacy Approved', 'mysql-legacy-approved', 'legacy-approved@example.invalid', null));
$legacyCanary = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'MySQL Retired Canary', 'mysql-retired-canary', 'retired-canary@example.invalid', null));
$unboundLegacyId = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'MySQL Unbound Legacy'));
$unboundLegacy = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$unboundLegacyId")->fetchColumn();
$approvedCustomer = (string)$legacyApproved['customer_id'];
$canaryCustomer = (string)$legacyCanary['customer_id'];
$birthOf = static function (string $table, string $customer) use ($pdo): ?array {
    $row = $pdo->query("SELECT event_id, payload_json FROM $table WHERE source_version=1 AND suite_customer_id="
        . $pdo->quote($customer))->fetch();
    return is_array($row) ? $row : null;
};
$legacyEntry = static function (string $customer, string $slug) use ($birthOf): array {
    $v1 = $birthOf('managed_customer_outbox', $customer);
    $identity = $birthOf('managed_customer_identity_outbox', $customer);
    return ['tenant_id' => 1, 'provider_tenant_slug' => '8west', 'issuer_suite_tenant_id' => 44, 'customer_id' => $customer,
        'identity_tenant_slug' => $slug, 'initial_event_id' => (string)($v1['event_id'] ?? mp_managed_customer_uuidv4()),
        'initial_payload_sha256' => hash('sha256', (string)($v1['payload_json'] ?? '')),
        'initial_identity_payload_sha256' => hash('sha256', (string)($identity['payload_json'] ?? ''))];
};
$rosterWith = static function (array $entries) use ($pdo): array|string {
    global $CONFIG;
    $CONFIG['managed_customer_directory'] = ['legacy_admissions' => ['contract' => MP_LEGACY_ADMISSIONS_CONTRACT, 'entries' => $entries]];
    try {
        return tenant_scope(1, static fn(): array =>
            mp_client_directory_members($pdo, ['tenant_id' => 1, 'tenant_slug' => '8west'], 44));
    } catch (MpCustomerMetadataException $e) {
        return $e->reason;
    } finally {
        unset($CONFIG['managed_customer_directory']);
    }
};
$CONFIG['managed_customer_identity_dispatch']['customer_ids'] = [$canaryCustomer];
$approvedEntry = $legacyEntry($approvedCustomer, 'mysql-legacy-approved');
$approvedRoster = $rosterWith([$approvedEntry]);
$withoutSnapshot = $rosterWith([]);
mcil_mysql_check(is_array($approvedRoster) && in_array($approvedCustomer, $approvedRoster, true)
    && !in_array($canaryCustomer, $approvedRoster, true)
    && is_array($withoutSnapshot) && !in_array($approvedCustomer, $withoutSnapshot, true)
    && $approvedEntry['initial_payload_sha256'] === hash('sha256', (string)$birthOf('managed_customer_outbox', $approvedCustomer)['payload_json'])
    && $approvedEntry['initial_identity_payload_sha256']
        === hash('sha256', (string)$birthOf('managed_customer_identity_outbox', $approvedCustomer)['payload_json'])
    && mp_managed_customer_identity_dispatch_route(mp_managed_customer_identity_dispatch_allowlists_required(), '8west',
        $approvedCustomer) === null,
    'real stored rows prove the approved legacy business by both raw birth hashes, keep the bound listed canary out, and route nothing');
$driftedRosters = [];
foreach ([
    'v1 birth hash' => array_replace($approvedEntry, ['initial_payload_sha256' => hash('sha256', 'drift')]),
    'ID birth hash' => array_replace($approvedEntry, ['initial_identity_payload_sha256' => hash('sha256', 'drift')]),
    'missing binding' => $legacyEntry($unboundLegacy, 'mysql-unbound-legacy'),
    'missing v1' => $legacyEntry(mp_managed_customer_uuidv4(), 'mysql-missing-v1'),
    'birth event' => array_replace($approvedEntry, ['initial_event_id' => mp_managed_customer_uuidv4()]),
    'issuer' => array_replace($approvedEntry, ['issuer_suite_tenant_id' => 45]),
    'provider' => array_replace($approvedEntry, ['provider_tenant_slug' => 'other-provider']),
    'identity slug' => array_replace($approvedEntry, ['identity_tenant_slug' => 'mysql-legacy-other']),
] as $drift => $entry) {
    $driftedRosters[$drift] = $rosterWith([$entry]);
}
$driftMisses = array_keys(array_filter($driftedRosters, static fn(mixed $roster): bool => $roster !== 'directory_unavailable'));
mcil_mysql_check(count($driftedRosters) === 8 && $driftMisses === [],
    'a wrong birth hash on either channel, a missing binding or v1, a wrong birth event, issuer, provider or slug makes the directory unavailable'
    . ($driftMisses === [] ? '' : ' [' . implode('; ', $driftMisses) . ']'));
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$legacyApproved['client_id']));
$deletedRoster = $rosterWith([$approvedEntry]);
mcil_mysql_check((int)$pdo->query('SELECT COUNT(*) FROM clients WHERE id=' . (int)$legacyApproved['client_id'])->fetchColumn() === 0
    && is_array($deletedRoster) && in_array($approvedCustomer, $deletedRoster, true)
    && $legacyEntry($approvedCustomer, 'mysql-legacy-approved') === $approvedEntry,
    'after physical deletion the retained immutable birth rows still prove the approved legacy business');
$CONFIG['managed_customer_identity_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_identity_dispatch']['tenant_wide_slugs'] = ['8west'];

mcil_mysql_check(tenant_bound() === null, 'MySQL lifecycle test clears tenant scope');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
