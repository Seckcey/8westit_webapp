<?php
/** MySQL 8 integration proof for the recurring-patching migration verifier. Throwaway DB only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('MP_PHASE3_PATCHING_APPLIER_PURE_TESTS', true);
require __DIR__ . '/../apply_phase3_recurring_patching_migration.php';

$host=(string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port=(int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass=(string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)) {
    fwrite(STDERR,"recurring patching migration DB test requires the explicit throwaway test DB environment\n"); exit(2);
}
$schema=$base.'_patching_migration';
if (!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64) { fwrite(STDERR,"derived test schema is unsafe\n"); exit(2); }
$quoted='`'.$schema.'`'; $serverDsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0; $fails=0;
function patch_db_check(string $name,bool $ok): void { global $passes,$fails; if ($ok) { $passes++; echo "ok $name\n"; } else { $fails++; echo "FAIL $name\n"; } }

try {
    $admin=new PDO($serverDsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($serverDsn.';dbname='.$schema,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $other=new PDO($serverDsn.';dbname='.$schema,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec("SET time_zone = '+00:00'"); $other->exec("SET time_zone = '+00:00'");
    patch_db_check('first advisory lock is acquired',mp_advisory_lock_acquire($pdo));
    patch_db_check('second connection is excluded',!mp_advisory_lock_acquire($other));
    mp_advisory_lock_release($pdo);

    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE maintenance_windows (id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE patch_rollouts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        tenant_id INT UNSIGNED NOT NULL,
        name VARCHAR(128) NOT NULL DEFAULT '',
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE patch_rollout_targets (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        reboot_job_id INT UNSIGNED NULL,
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $before=mp_snapshot($pdo,$schema);
    patch_db_check('clean pre-state is absent and resumable',!$before['table_exists']&&!$before['schema_ok']&&!$before['drift']);

    $migration=file_get_contents(__DIR__.'/../../../portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql');
    if (!is_string($migration)||mp_exec_section_sha($migration)!==MP_MIG_EXEC_SHA256) throw new RuntimeException('real migration checksum mismatch');
    $statements=mp_split_statements(mp_exec_section(str_replace(["\r\n","\r"],"\n",$migration)));
    patch_db_check('payload shape is the exact five-statement program',mp_payload_shape_valid($statements));
    foreach ($statements as $statement) $pdo->exec($statement);
    $final=mp_snapshot($pdo,$schema);
    if (!$final['schema_ok']) fwrite(STDERR,'recurring patching final schema mismatch: '.json_encode($final['mismatches'],JSON_UNESCAPED_SLASHES)."\n");
    patch_db_check('real information_schema matches every pinned object',$final['schema_ok']&&!$final['drift']&&$final['row_count']===0&&$final['mismatches']===[]);

    $pdo->exec('INSERT INTO tenants(id) VALUES(1)');
    $pdo->exec('INSERT INTO users(id) VALUES(1)');
    $pdo->exec('INSERT INTO maintenance_windows(id) VALUES(1)');
    $pdo->exec("INSERT INTO patch_rollout_schedules (tenant_id,name,window_id,ring_order,created_by) VALUES (1,'Monthly',1,JSON_ARRAY('canary','broad'),1)");
    $withRow=mp_snapshot($pdo,$schema);
    patch_db_check('valid schedules do not change the schema verdict',$withRow['schema_ok']&&$withRow['row_count']===1);

    $pdo->exec('ALTER TABLE patch_rollout_targets MODIFY reboot_scan_job_id BIGINT UNSIGNED NULL');
    $drift=mp_snapshot($pdo,$schema);
    patch_db_check('present-but-wrong restart linkage is drift',!$drift['schema_ok']&&$drift['drift']);
} catch (Throwable $e) {
    fwrite(STDERR,'recurring patching migration DB test error: '.$e->getMessage()."\n"); $fails++;
} finally {
    if (isset($admin)&&$admin instanceof PDO) { try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); } catch (Throwable $e) { $fails++; } }
}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails===0?0:1);
