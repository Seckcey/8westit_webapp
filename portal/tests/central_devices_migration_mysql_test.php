<?php
/** Real MySQL check of the Central account-table migration, loaded as plain SQL. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
function cdv_check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$host = getenv('MILEPOST_TEST_DB_HOST');
if (!$host) { echo "SKIP MySQL: MILEPOST_TEST_DB_HOST absent\n"; exit; }
// This dedicated fixture has a fixed test-only database name, independent of portal config.
$schema = 'central_migration_test';
$dsn = 'mysql:host=' . $host . ';port=' . (getenv('MILEPOST_TEST_DB_PORT') ?: '3306') . ';charset=utf8mb4';
$pdo = new PDO($dsn, getenv('MILEPOST_TEST_DB_USER') ?: 'root', getenv('MILEPOST_TEST_DB_PASS') ?: '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo->exec('CREATE DATABASE IF NOT EXISTS central_migration_test');
$pdo->exec('USE central_migration_test');
foreach (['central_device_accounts','clients','tenants'] as $table) $pdo->exec('DROP TABLE IF EXISTS ' . $table);
$pdo->exec('CREATE TABLE tenants (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE clients (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('INSERT INTO tenants VALUES (1)');
$pdo->exec('INSERT INTO clients VALUES (17)');
mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-22_central_device_accounts.sql'));
$enabledDefault = $pdo->query("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$schema'
    AND TABLE_NAME='central_device_accounts' AND COLUMN_NAME='enabled'")->fetchColumn();
cdv_check((int)$pdo->query('SELECT COUNT(*) FROM central_device_accounts')->fetchColumn() === 0
    && (string)$enabledDefault === '0', 'empty disabled-by-default table created');
cdv_check((int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 1, 'existing domain rows preserved');
$pdo->exec('DROP DATABASE central_migration_test');
echo "Central account migration verification passed\n";
