<?php
/** MySQL 8 execution proof for the managed-customer additive migration. Throwaway DB only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../managed_customer_outbox_migration_contract.php';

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
function migration_snapshot_diagnostic(string $label, array $snapshot, bool $condition): void
{
    if ($condition) return;
    $mismatches = array_values(array_filter(
        $snapshot['mismatches'] ?? [],
        static fn(mixed $value): bool => is_string($value) && $value !== ''
    ));
    echo 'INFO ' . $label . ' state=' . (string)($snapshot['recovery_state'] ?? 'missing')
        . ' prerequisites=' . (($snapshot['prerequisites_ok'] ?? false) === true ? 'ok' : 'not-ok')
        . ' clients=' . (string)($snapshot['clients_row_count'] ?? 'missing')
        . ' managed_objects=' . (string)($snapshot['row_count'] ?? 'missing')
        . ' mismatches=' . ($mismatches === [] ? 'none' : implode('|', $mismatches)) . "\n";
}
function migration_rejects(callable $operation): bool
{
    try { $operation(); return false; } catch (PDOException $e) { return true; }
}
function migration_reset_to_s0(PDO $pdo): void
{
    $pdo->exec('DROP TABLE managed_customer_outbox');
    $pdo->exec('ALTER TABLE clients
        DROP CHECK chk_clients_suite_customer_pair,
        DROP INDEX uq_clients_suite_customer_id,
        DROP COLUMN suite_customer_version,
        DROP COLUMN suite_customer_id');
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

    $s0 = mco_migration_snapshot($pdo, $schema);
    $s0Exact = $s0['recovery_state'] === 'S0' && $s0['prerequisites_ok'] === true
        && $s0['clients_row_count'] === 1 && $s0['row_count'] === 0;
    migration_snapshot_diagnostic('S0', $s0, $s0Exact);
    migration_check($s0Exact, 'protected verifier recognizes exact pristine S0');

    $migration = file_get_contents(
        __DIR__ . '/../../../portal/db/migrations/2026-08-26_managed_customer_outbox.sql'
    );
    if (!is_string($migration)) throw new RuntimeException('migration unavailable');
    migration_check(mco_payload_errors($migration, true) === [],
        'database proof executes the exact byte-pinned migration payload');
    $statements = mco_split_statements(mco_exec_section($migration));
    migration_check(count($statements) === 4 && mco_payload_shape_ok($statements),
        'migration is two session pins, one ALTER, and one CREATE');
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pdo->exec($statements[2]);
    $s1 = mco_migration_snapshot($pdo, $schema);
    $s1Exact = $s1['recovery_state'] === 'S1' && $s1['partial_create_ok'] === true
        && $s1['schema_ok'] === false && $s1['clients_row_count'] === 1 && $s1['row_count'] === 0;
    migration_snapshot_diagnostic('S1', $s1, $s1Exact);
    migration_check($s1Exact, 'protected verifier recognizes the exact empty resumable S1 prefix');
    $pdo->exec($statements[3]);
    $s2 = mco_migration_snapshot($pdo, $schema);
    $s2Exact = $s2['recovery_state'] === 'S2' && $s2['schema_ok'] === true
        && $s2['drift'] === false && $s2['clients_row_count'] === 1 && $s2['row_count'] === 0;
    migration_snapshot_diagnostic('S2', $s2, $s2Exact);
    migration_check($s2Exact, 'protected verifier recognizes the exact empty S2 post-state');

    migration_reset_to_s0($pdo);
    $lockPeer = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $firstLock = mco_migration_lock($pdo);
    $contendedLock = mco_migration_lock($lockPeer);
    migration_check($firstLock && !$contendedLock,
        'dedicated advisory lock refuses a concurrent migration session');
    if ($firstLock) mco_migration_unlock($pdo);
    $peerAfterRelease = mco_migration_lock($lockPeer);
    migration_check($peerAfterRelease, 'dedicated advisory lock is reusable after explicit release');
    if ($peerAfterRelease) mco_migration_unlock($lockPeer);

    $locked = mco_migration_lock($pdo);
    if (!$locked) throw new RuntimeException('could not lock S0 helper proof');
    try { $helperS0 = mco_apply_statements($pdo, $schema, $statements); }
    finally { mco_migration_unlock($pdo); }
    migration_check($helperS0['pre']['recovery_state'] === 'S0'
        && $helperS0['post']['recovery_state'] === 'S2'
        && $helperS0['post']['clients_row_count'] === 1 && $helperS0['post']['row_count'] === 0,
        'actual protected apply helper checkpoints S1 and reaches empty S2 from S0');

    migration_reset_to_s0($pdo);
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pdo->exec($statements[2]);
    $locked = mco_migration_lock($pdo);
    if (!$locked) throw new RuntimeException('could not lock S1 helper proof');
    try { $helperS1 = mco_apply_statements($pdo, $schema, $statements); }
    finally { mco_migration_unlock($pdo); }
    migration_check($helperS1['pre']['recovery_state'] === 'S1'
        && $helperS1['post']['recovery_state'] === 'S2'
        && $helperS1['post']['clients_row_count'] === 1 && $helperS1['post']['row_count'] === 0,
        'actual protected apply helper resumes only the outbox CREATE from exact empty S1');

    $pdo->exec("CREATE TRIGGER managed_customer_clients_drift BEFORE UPDATE ON clients
        FOR EACH ROW SET NEW.notes=NEW.notes");
    $clientTriggerDrift = mco_migration_snapshot($pdo, $schema);
    migration_check($clientTriggerDrift['recovery_state'] === 'DRIFT'
        && $clientTriggerDrift['prerequisites_ok'] === false
        && in_array('clients triggers must be absent', $clientTriggerDrift['mismatches'], true),
        'unexpected clients trigger is fail-closed drift');
    $pdo->exec('DROP TRIGGER managed_customer_clients_drift');

    $pdo->exec("CREATE TRIGGER managed_customer_outbox_drift BEFORE INSERT ON managed_customer_outbox
        FOR EACH ROW SET NEW.attempts=NEW.attempts");
    $outboxTriggerDrift = mco_migration_snapshot($pdo, $schema);
    migration_check($outboxTriggerDrift['recovery_state'] === 'DRIFT'
        && in_array('outbox triggers mismatch', $outboxTriggerDrift['mismatches'], true),
        'unexpected outbox trigger is fail-closed drift');
    $pdo->exec('DROP TRIGGER managed_customer_outbox_drift');

    $pdo->exec('ALTER TABLE managed_customer_outbox ALTER INDEX uq_managed_customer_event INVISIBLE');
    $invisibleIndexDrift = mco_migration_snapshot($pdo, $schema);
    migration_check($invisibleIndexDrift['recovery_state'] === 'DRIFT'
        && in_array('outbox indexes mismatch', $invisibleIndexDrift['mismatches'], true),
        'invisible outbox index is fail-closed drift');
    $pdo->exec('ALTER TABLE managed_customer_outbox ALTER INDEX uq_managed_customer_event VISIBLE');

    $pdo->exec('CREATE INDEX ix_clients_suite_lower ON clients ((lower(`suite_customer_id`)))');
    $functionalIndexDrift = mco_migration_snapshot($pdo, $schema);
    migration_check($functionalIndexDrift['recovery_state'] === 'DRIFT'
        && in_array('clients managed-customer index set mismatch', $functionalIndexDrift['mismatches'], true),
        'functional index over client suite identity is fail-closed drift');
    $pdo->exec('DROP INDEX ix_clients_suite_lower ON clients');

    $pdo->exec("CREATE TABLE managed_customer_identity_refs (
        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("ALTER TABLE clients ADD CONSTRAINT fk_clients_suite_customer_extra
        FOREIGN KEY(suite_customer_id) REFERENCES managed_customer_identity_refs(id) ON DELETE RESTRICT");
    $clientForeignKeyDrift = mco_migration_snapshot($pdo, $schema);
    migration_check($clientForeignKeyDrift['recovery_state'] === 'DRIFT'
        && in_array('clients foreign key set mismatch', $clientForeignKeyDrift['mismatches'], true),
        'unexpected client suite-identity foreign key is fail-closed drift');
    $pdo->exec('ALTER TABLE clients DROP FOREIGN KEY fk_clients_suite_customer_extra');
    $pdo->exec('DROP TABLE managed_customer_identity_refs');

    $restoredS2 = mco_migration_snapshot($pdo, $schema);
    migration_check($restoredS2['recovery_state'] === 'S2' && $restoredS2['schema_ok'] === true,
        'removing each injected drift restores the exact S2 signature');

    $clientColumns = $pdo->query("SELECT column_name,column_type,is_nullable,column_default,collation_name
        FROM information_schema.columns WHERE table_schema=" . $pdo->quote($schema)
        . " AND table_name='clients' AND column_name IN('suite_customer_id','suite_customer_version')
        ORDER BY ordinal_position")->fetchAll();
    migration_check(count($clientColumns) === 2
        && $clientColumns[0]['column_name'] === 'suite_customer_id'
        && strtolower((string)$clientColumns[0]['column_type']) === 'char(36)'
        && $clientColumns[0]['is_nullable'] === 'YES'
        && $clientColumns[0]['collation_name'] === 'ascii_bin'
        && $clientColumns[1]['column_name'] === 'suite_customer_version'
        && strtolower((string)$clientColumns[1]['column_type']) === 'int unsigned'
        && $clientColumns[1]['is_nullable'] === 'NO'
        && (string)$clientColumns[1]['column_default'] === '0',
        'client identity columns have exact nullable-legacy and binary UUID shape');

    $legacy = $pdo->query('SELECT suite_customer_id,suite_customer_version FROM clients WHERE id=7')->fetch();
    migration_check(is_array($legacy) && $legacy['suite_customer_id'] === null
        && (int)$legacy['suite_customer_version'] === 0,
        'existing client remains valid as unadopted NULL/version 0');

    $table = $pdo->query("SELECT engine,table_collation FROM information_schema.tables WHERE table_schema="
        . $pdo->quote($schema) . " AND table_name='managed_customer_outbox'")->fetch();
    migration_check(is_array($table) && $table['engine'] === 'InnoDB'
        && $table['table_collation'] === 'utf8mb4_bin', 'outbox uses exact transactional binary table shape');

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
    $populated = mco_migration_snapshot($pdo, $schema);
    migration_check($populated['recovery_state'] === 'S2' && $populated['schema_ok'] === true
        && $populated['adopted_client_count'] === 1 && $populated['outbox_row_count'] === 1
        && $populated['row_count'] === 2,
        'receipted S2 verifier preserves bounded live customer and outbox counts');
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
