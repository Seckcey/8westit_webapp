<?php
/** Exercise the shipped migration against a disposable MySQL database with the real client CHECK. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/sql_file.php';

function zone_migration_check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$host = getenv('MILEPOST_TEST_DB_HOST');
if (!$host || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "Set the disposable MySQL test environment first.\n");
    exit(2);
}
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", getenv('MILEPOST_TEST_DB_USER'), getenv('MILEPOST_TEST_DB_PASS'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
$schema = 'mp_client_zone_test_'.bin2hex(random_bytes(6));
$pdo->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
try {
    $pdo->exec("USE $schema");
    $pdo->exec('CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY, tenant_id INT UNSIGNED NOT NULL, notes TEXT) ENGINE=InnoDB');
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-08-26_managed_customer_outbox.sql'));
    $pdo->exec('INSERT INTO clients(id,tenant_id) VALUES(11,1),(21,2)');
    $apply = static fn() => mp_test_execute_sql_file($pdo, mp_test_migration('2026-12-08_client_update_time_zone.sql'));
    $apply();
    zone_migration_check($pdo->query('SELECT update_time_zone FROM clients ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [null,null],
        'Both existing clients keep UTC by default');
    $pdo->exec("UPDATE clients SET update_time_zone='Australia/Sydney' WHERE tenant_id=2 AND id=21");
    $apply();
    zone_migration_check($pdo->query('SELECT update_time_zone FROM clients ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [null,'Australia/Sydney'],
        'Reapplying preserves existing choices');
    $definition = $pdo->query("SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='clients' AND COLUMN_NAME='update_time_zone'")->fetch(PDO::FETCH_NUM);
    zone_migration_check($definition === ['varchar(64)','ascii','ascii_bin','YES',null,''], 'Exact nullable binary ASCII column definition');
    $pdo->exec("ALTER TABLE clients MODIFY update_time_zone VARCHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NULL");
    try {
        $apply();
        throw new RuntimeException('Migration accepted a different collation');
    } catch (PDOException $e) {
        zone_migration_check($e->getCode() === '45000', 'A mismatched column must signal 45000');
    }
} finally {
    $pdo->exec("DROP DATABASE $schema");
}
echo "Client update time zone migration MySQL checks passed\n";
