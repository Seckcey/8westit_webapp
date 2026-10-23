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
    'managed_customer_identity_delivery.php',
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
$portalSender = static function (string $raw, ?string &$error, ?int &$status): bool {
    $event=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    $ack=['ok'=>true,'schema_version'=>$event['schema_version'],'provider_tenant_slug'=>$event['provider_tenant_slug'],
        'customer_id'=>$event['customer_id'],'source_version'=>$event['source_version'],'event_id'=>$event['event_id'],
        'status'=>$event['status'],'identity_tenant_slug'=>$event['identity_tenant_slug'],
        'receipt_id'=>mp_managed_customer_identity_expected_receipt_id($raw,$event)];
    $status=200; $error=mp_managed_customer_identity_validate_response(json_encode($ack,JSON_THROW_ON_ERROR),200,$raw,$event);
    return $error===null;
};
$restricted = mp_managed_customer_identity_dispatch_database();
$deliveries=[$dispatch($restricted,$portalSender),$dispatch($restricted,$portalSender),$dispatch($restricted,$portalSender)];
mcil_mysql_check(array_column($deliveries,'sent')===[1,1,1], 'restricted sender delivers all three portal-only events in order');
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
$providerPortalRefusedMySql = false;
try {
    $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
        $tx, 2, 'Provider Portal MySQL', 'm72-provider-portal-mysql', null, null));
} catch (TenantLifecycleInvalid $e) { $providerPortalRefusedMySql = true; }
$providerAfterRefusal = $providerRows();
$providerReportMySql = $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 2, 'Provider Report MySQL', 'm72-provider-report-mysql', 'provider-reports@example.invalid', null));
$providerEventMySql = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox
    WHERE suite_customer_id=' . $pdo->quote((string)$providerReportMySql['customer_id']))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
mcil_mysql_check($providerPortalRefusedMySql && $providerAfterRefusal === $providerBefore
    && $providerRows() === [$providerBefore[0] + 1, $providerBefore[1] + 1]
    && $providerEventMySql['provider_tenant_slug'] === 'other-provider' && $providerEventMySql['schema_version'] === 2,
    'MySQL managed provider keeps report-contact onboarding while null-contact stays refused before any write');

mcil_mysql_check(tenant_bound() === null, 'MySQL lifecycle test clears tenant scope');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
