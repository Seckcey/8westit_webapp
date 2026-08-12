<?php
/**
 * MySQL 8 integration proof for the onboarding tutorial migration verifier. Synthetic throwaway DB only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('MP_ONBOARDING_TUTORIAL_APPLIER_PURE_TESTS', true);
require __DIR__ . '/../apply_onboarding_tutorial_state_migration.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');

if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base)) {
    fwrite(STDERR, "onboarding migration DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_onboarding_migration';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $schema) || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n");
    exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";

$passCount = 0; $failCount = 0;
function db_check(string $name, bool $ok): void {
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "ok $name\n"; }
    else { $failCount++; echo "FAIL $name\n"; }
}

try {
    $admin = new PDO($serverDsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");

    $dsn = $serverDsn . ';dbname=' . $schema;
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $other = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    $other->exec("SET time_zone = '+00:00'");

    db_check('first DB advisory lock is acquired', mp_advisory_lock_acquire($pdo));
    db_check('second DB connection is excluded', !mp_advisory_lock_acquire($other));
    mp_advisory_lock_release($pdo);
    db_check('advisory lock becomes available after release', mp_advisory_lock_acquire($other));
    mp_advisory_lock_release($other);

    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $before = mp_snapshot($pdo, $schema);
    db_check('pre-state reports the tutorial table absent', !$before['table_exists'] && !$before['schema_ok']);

    $migration = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql');
    if (!is_string($migration) || mp_exec_section_sha($migration) !== MP_MIG_EXEC_SHA256) {
        throw new RuntimeException('real migration checksum mismatch');
    }
    foreach (mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $migration))) as $statement) {
        $pdo->exec($statement);
    }
    $final = mp_snapshot($pdo, $schema);
    db_check('real MySQL information_schema matches the exact final signature',
        $final['schema_ok'] && !$final['partial_create_ok'] && $final['row_count'] === 0
        && $final['mismatches'] === []);

    $pdo->exec('INSERT INTO tenants (id) VALUES (2)');
    $pdo->exec('INSERT INTO users (id) VALUES (9)');
    $pdo->exec("INSERT INTO onboarding_tutorial_state (tenant_id,user_id,tutorial_key,tutorial_version,status,last_scene)
                VALUES (2,9,'first_endpoint',1,'paused','create_deployment')");
    $withRow = mp_snapshot($pdo, $schema);
    db_check('valid tutorial rows do not change the schema verdict', $withRow['schema_ok'] && $withRow['row_count'] === 1);

    $pdo->exec('DELETE FROM onboarding_tutorial_state');
    $pdo->exec('ALTER TABLE onboarding_tutorial_state
                  DROP FOREIGN KEY fk_onboarding_tutorial_tenant,
                  DROP FOREIGN KEY fk_onboarding_tutorial_user');
    $partial = mp_snapshot($pdo, $schema);
    db_check('exact CREATE-before-FK state is recognized and remains empty',
        !$partial['schema_ok'] && $partial['partial_create_ok'] && $partial['row_count'] === 0);
    $pdo->exec(MP_MIG_RECOVERY_ALTER);
    $recovered = mp_snapshot($pdo, $schema);
    db_check('pinned FK-only resume restores the exact final signature', $recovered['schema_ok'] && $recovered['row_count'] === 0);

    $pdo->exec("ALTER TABLE onboarding_tutorial_state MODIFY status ENUM('active','paused','completed') NOT NULL DEFAULT 'active'");
    $drift = mp_snapshot($pdo, $schema);
    db_check('real ENUM drift is refused by the verifier',
        !$drift['schema_ok'] && in_array('column status type mismatch', $drift['mismatches'], true));
} catch (Throwable $e) {
    fwrite(STDERR, "onboarding migration DB test error: " . $e->getMessage() . "\n");
    $failCount++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); } catch (Throwable $e) { $failCount++; }
    }
}

echo "ALL $passCount CHECKS PASSED; FAIL=$failCount\n";
exit($failCount === 0 ? 0 : 1);
