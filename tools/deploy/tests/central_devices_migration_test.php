<?php
/** Real MySQL verification of the exact protected Central account-table migration. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/central_devices_migration_contract.php';
function cdv_check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$sql = file_get_contents(dirname(__DIR__, 3) . '/' . MP_CDV_MIGRATION_REPO_PATH);
cdv_check(is_string($sql) && cdv_payload_errors($sql) === [], 'canonical migration pins and additive shape');
cdv_check(cdv_payload_errors($sql . "\nDROP TABLE clients;\n") !== [], 'appended mutation refused');
cdv_check(cdv_payload_errors(str_replace('DEFAULT 0', 'DEFAULT 1', $sql)) !== [], 'enabled-default tampering refused');
cdv_check(cdv_manifest_errors([]) !== [], 'missing manifest refused');
$manifest = ['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CDV_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_CDV_MIGRATION_REPO_PATH,
    'fileName'=>basename(MP_CDV_MIGRATION_REPO_PATH),'fullSha256'=>MP_CDV_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CDV_MIGRATION_EXEC_SHA256,'mode'=>MP_CDV_MIGRATION_MODE,'sizeBytes'=>MP_CDV_MIGRATION_SIZE_BYTES];
cdv_check(cdv_manifest_errors($manifest) === [], 'exact manifest accepted');
$manifest['extra'] = true;
cdv_check(cdv_manifest_errors($manifest) !== [], 'extra manifest authority refused');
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
cdv_check(cdv_migration_snapshot($pdo, $schema)['recovery_state'] === 'S0', 'pristine state detected');
cdv_check(cdv_migration_lock($pdo), 'migration advisory lock acquired');
$other = new PDO($dsn, getenv('MILEPOST_TEST_DB_USER') ?: 'root', getenv('MILEPOST_TEST_DB_PASS') ?: '');
cdv_check(!cdv_migration_lock($other), 'parallel migration refused');
$result = cdv_apply_statements($pdo, $schema, cdv_split_statements(cdv_exec_section($sql)));
cdv_check($result['post']['schema_ok'] && $result['post']['row_count'] === 0, 'exact empty disabled-by-default table created');
cdv_check((int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 1, 'existing domain rows preserved');
try { cdv_apply_statements($pdo, $schema, cdv_split_statements(cdv_exec_section($sql))); throw new RuntimeException('retry bypassed receipt'); }
catch (UnexpectedValueException $e) { cdv_check($e->getMessage() === 'existing final schema', 'existing schema requires verified protected receipt'); }
$pdo->exec('ALTER TABLE central_device_accounts ALTER COLUMN enabled SET DEFAULT 1');
cdv_check(cdv_migration_snapshot($pdo, $schema)['recovery_state'] === 'DRIFT', 'changed default detected');
try { cdv_apply_statements($pdo, $schema, cdv_split_statements(cdv_exec_section($sql))); throw new RuntimeException('drift accepted'); }
catch (UnexpectedValueException $e) { cdv_check($e->getMessage() === 'existing object drift', 'drift refuses apply'); }
cdv_migration_unlock($pdo);
cdv_check(cdv_migration_lock($other), 'migration lock released');
cdv_migration_unlock($other);
$pdo->exec('DROP TABLE central_device_accounts');
$pdo->exec('DROP TABLE clients');
cdv_check(cdv_migration_snapshot($pdo, $schema)['recovery_state'] === 'DRIFT', 'missing customer prerequisite refused');
$pdo->exec('DROP TABLE tenants');
echo "Central protected migration verification passed\n";
