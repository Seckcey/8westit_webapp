<?php
/** MySQL 8 execution proof for the managed-customer additive migration. Throwaway DB only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/sql_file.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "managed-customer migration test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_managed_customer';
if (preg_match('/^[A-Za-z0-9_]+$/', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n"); exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$failures = 0;
function migration_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function migration_rejects(callable $operation): bool
{
    try { $operation(); return false; } catch (PDOException $e) { return true; }
}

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
        id INT UNSIGNED NOT NULL, slug VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL,
        PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE clients (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL,
        name VARCHAR(128) NOT NULL, notes TEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(id), UNIQUE KEY uq_clients_tenant_name(tenant_id,name),
        CONSTRAINT fk_clients_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("INSERT INTO tenants(id,slug,status) VALUES(1,'8west','active')");
    $pdo->exec("INSERT INTO clients(id,tenant_id,name,notes) VALUES(7,1,'Legacy Customer','before migration')");

    mp_test_execute_sql_file($pdo, mp_test_migration('2026-08-26_managed_customer_outbox.sql'));
    migration_check((int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 1,
        'migration keeps the existing client and creates an empty outbox');

    $clientColumns = $pdo->query("SELECT column_name,column_type,is_nullable,column_default,collation_name
        FROM information_schema.columns WHERE table_schema=" . $pdo->quote($schema)
        . " AND table_name='clients' AND column_name IN('suite_customer_id','suite_customer_version')
        ORDER BY ordinal_position")->fetchAll(PDO::FETCH_NUM);
    migration_check(count($clientColumns) === 2
        && $clientColumns[0][0] === 'suite_customer_id'
        && strtolower((string)$clientColumns[0][1]) === 'char(36)'
        && $clientColumns[0][2] === 'YES'
        && $clientColumns[0][4] === 'ascii_bin'
        && $clientColumns[1][0] === 'suite_customer_version'
        && strtolower((string)$clientColumns[1][1]) === 'int unsigned'
        && $clientColumns[1][2] === 'NO'
        && (string)$clientColumns[1][3] === '0',
        'client identity columns have exact nullable-legacy and binary UUID shape');

    $legacy = $pdo->query('SELECT suite_customer_id,suite_customer_version FROM clients WHERE id=7')->fetch();
    migration_check(is_array($legacy) && $legacy['suite_customer_id'] === null
        && (int)$legacy['suite_customer_version'] === 0,
        'existing client remains valid as unadopted NULL/version 0');

    $table = $pdo->query("SELECT engine,table_collation FROM information_schema.tables WHERE table_schema="
        . $pdo->quote($schema) . " AND table_name='managed_customer_outbox'")->fetch(PDO::FETCH_NUM);
    migration_check(is_array($table) && $table[0] === 'InnoDB'
        && $table[1] === 'utf8mb4_bin', 'outbox uses exact transactional binary table shape');

    $foreignKeys = $pdo->query("SELECT referenced_table_name FROM information_schema.key_column_usage
        WHERE table_schema=" . $pdo->quote($schema)
        . " AND table_name='managed_customer_outbox' AND referenced_table_name IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    migration_check($foreignKeys === ['tenants'], 'outbox is tenant-owned and has no client foreign key');

    $customerId = '01234567-89ab-4def-8abc-0123456789ab';
    $eventId = '89abcdef-0123-4567-89ab-cdef01234567';
    $insert = $pdo->prepare("INSERT INTO managed_customer_outbox
        (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
        VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())");
    $insert->execute([1,$customerId,$eventId,1,'active','{}']);
    migration_check(migration_rejects(static function () use ($insert, $customerId): void {
        $insert->execute([1,$customerId,'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',1,'active','{}']);
    }), 'customer source version uniqueness rejects a competing event');
    migration_check(migration_rejects(static function () use ($pdo, $customerId): void {
        $pdo->exec("INSERT INTO clients(tenant_id,name,suite_customer_id,suite_customer_version)
            VALUES(1,'Bad Pair','$customerId',0)");
    }), 'client UUID/version check rejects an inconsistent pair');

    $pdo->exec("UPDATE clients SET suite_customer_id='$customerId',suite_customer_version=1 WHERE id=7");
    $pdo->exec('DELETE FROM clients WHERE id=7');
    migration_check((int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 1,
        'outbox lifecycle survives local client deletion');
} catch (Throwable $e) {
    fwrite(STDERR, "managed-customer migration DB test failed: " . $e->getMessage() . "\n");
    $failures++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); } catch (Throwable $e) { $failures++; }
    }
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
