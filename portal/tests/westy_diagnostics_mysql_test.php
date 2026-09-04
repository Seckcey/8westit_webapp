<?php
/** Disposable MySQL 8 proof for the Westy diagnostics protected schema contract and recovery states. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../tools/deploy/westy_diagnostics_migration_contract.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "Westy diagnostics contract test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$passes = 0;
$failures = 0;
function westy_diag_mysql_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$options = [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
];
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$admin = new PDO($serverDsn, $user, $password, $options);

$repoRoot = dirname(__DIR__, 2);
$migration = file_get_contents($repoRoot . '/portal/db/migrations/2026-09-02_westy_diagnostics.sql');
if (!is_string($migration)) throw new RuntimeException('migration unavailable');
westy_diag_mysql_check(wd_payload_errors($migration, true) === [], 'migration payload pins are unchanged');
$statements = wd_split_statements(wd_exec_section($migration));

$openSchema = static function (string $suffix) use ($admin, $serverDsn, $user, $password, $options, $base): array {
    $schema = $base . $suffix;
    if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
        fwrite(STDERR, "Derived Westy diagnostics schema is unsafe\n"); exit(2);
    }
    $quoted = '`' . $schema . '`';
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $pdo->exec("SET time_zone = '+00:00'");
    // Prerequisite tables mirror production's schema.sql shape: CHARSET without COLLATE, so MySQL 8
    // assigns the charset default utf8mb4_0900_ai_ci — the same rendering the migrate run will see.
    $pdo->exec("CREATE TABLE tenants (
        id INT UNSIGNED NOT NULL,slug VARCHAR(64) NOT NULL,name VARCHAR(128) NOT NULL,
        status ENUM('active','suspended','closed') NOT NULL,PRIMARY KEY(id),UNIQUE KEY uq_tenants_slug(slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES (1,'8west','8 West IT','active')");
    $pdo->exec("CREATE TABLE users (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,username VARCHAR(64) NOT NULL,
        suite_subject VARCHAR(64) NULL,PRIMARY KEY(id),UNIQUE KEY uq_users_username(username)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO users(username,suite_subject) VALUES ('frankie','sub-1'),('tech','sub-2')");
    $pdo->exec("CREATE TABLE agents (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,agent_uid CHAR(36) NOT NULL,
        PRIMARY KEY(id),UNIQUE KEY uq_agents_uid(agent_uid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE jobs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,agent_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return [$pdo, $schema];
};

$dumpState = static function (string $label, array $snap): void {
    echo "  [diag] $label recovery_state=" . (string)($snap['recovery_state'] ?? '?')
        . " mismatches=" . json_encode($snap['mismatches'] ?? []) . "\n";
};

// Ordered statement replay: every bounded recovery state is recognized exactly.
[$pdo, $schema] = $openSchema('_westy_diag_contract');
$s0 = wd_migration_snapshot($pdo, $schema);
$ok0 = $s0['recovery_state'] === 'S0' && $s0['prerequisites_ok'] === true && $s0['row_count'] === 0;
if (!$ok0) $dumpState('S0', $s0);
westy_diag_mysql_check($ok0, 'protected verifier recognizes pristine S0');
$pdo->exec($statements[0]);
$pdo->exec($statements[1]);
$pdo->exec($statements[2]);
$s1 = wd_migration_snapshot($pdo, $schema);
$ok1 = $s1['recovery_state'] === 'S1' && $s1['partial_create_ok'] === true
    && $s1['column_ok'] === true && $s1['row_count'] === 0;
if (!$ok1) $dumpState('S1', $s1);
westy_diag_mysql_check($ok1, 'protected verifier recognizes the exact permission-column S1 checkpoint');
$levels = $pdo->query("SELECT DISTINCT westy_permission FROM users ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
westy_diag_mysql_check($levels === ['ask'],
    "the additive ALTER leaves every pre-existing account at the fail-closed 'ask' level");
$pdo->exec($statements[3]);
$s2 = wd_migration_snapshot($pdo, $schema);
$ok2 = $s2['recovery_state'] === 'S2' && $s2['partial_create_ok'] === true
    && $s2['table_exists'] === false && $s2['row_count'] === 0;
if (!$ok2) $dumpState('S2', $s2);
westy_diag_mysql_check($ok2, 'protected verifier recognizes the exact empty sessions S2 checkpoint');
$pdo->exec($statements[4]);
$s3 = wd_migration_snapshot($pdo, $schema);
$ok3 = $s3['recovery_state'] === 'S3' && $s3['schema_ok'] === true
    && $s3['table_exists'] === true && $s3['row_count'] === 0;
if (!$ok3) $dumpState('S3', $s3);
westy_diag_mysql_check($ok3, 'protected verifier recognizes the exact empty S3 final state');
$tableNames = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
    . " AND TABLE_NAME IN('westy_diag_sessions','westy_diag_probes') ORDER BY TABLE_NAME")
    ->fetchAll(PDO::FETCH_COLUMN);
westy_diag_mysql_check($tableNames === ['westy_diag_probes','westy_diag_sessions'],
    'migration creates exactly the session and probe-ledger tables');
$foreignKeys = $pdo->query("SELECT k.TABLE_NAME,k.CONSTRAINT_NAME,k.REFERENCED_TABLE_NAME,r.DELETE_RULE
    FROM information_schema.KEY_COLUMN_USAGE k
    JOIN information_schema.REFERENTIAL_CONSTRAINTS r
      ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
    WHERE k.TABLE_SCHEMA=" . $pdo->quote($schema)
    . " AND k.TABLE_NAME IN('westy_diag_sessions','westy_diag_probes')
      AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME")
    ->fetchAll(PDO::FETCH_NUM);
westy_diag_mysql_check($foreignKeys === [
    ['westy_diag_probes','fk_westy_probes_job','jobs','SET NULL'],
    ['westy_diag_probes','fk_westy_probes_session','westy_diag_sessions','CASCADE'],
    ['westy_diag_sessions','fk_westy_sessions_agent','agents','CASCADE'],
    ['westy_diag_sessions','fk_westy_sessions_tenant','tenants','RESTRICT'],
    ['westy_diag_sessions','fk_westy_sessions_user','users','SET NULL'],
], 'every foreign key lands with its deliberate ownership and ON DELETE rule');

// Full protected apply from pristine S0 closes exact empty S3, and an exact final schema refuses a replay.
[$applyPdo, $applySchema] = $openSchema('_westy_diag_apply');
$result = wd_apply_statements($applyPdo, $applySchema, $statements);
$okApply = $result['resumed_from'] === 'S0'
    && ($result['post']['recovery_state'] ?? null) === 'S3'
    && ($result['post']['schema_ok'] ?? false) === true
    && ($result['post']['row_count'] ?? -1) === 0;
if (!$okApply) $dumpState('apply-post', (array)$result['post']);
westy_diag_mysql_check($okApply, 'protected apply checkpoints S1 and S2 before closing exact empty S3');
$replayRefused = false;
try { wd_apply_statements($applyPdo, $applySchema, $statements); }
catch (UnexpectedValueException $e) { $replayRefused = $e->getMessage() === 'existing final schema'; }
westy_diag_mysql_check($replayRefused, 'an exact final schema refuses replay without a protected receipt');

// Resume from the exact permission-column S1 runs only the two remaining CREATEs.
[$resumePdo, $resumeSchema] = $openSchema('_westy_diag_resume');
$resumePdo->exec($statements[0]);
$resumePdo->exec($statements[1]);
$resumePdo->exec($statements[2]);
$resumed = wd_apply_statements($resumePdo, $resumeSchema, $statements);
$okResume = $resumed['resumed_from'] === 'S1'
    && ($resumed['post']['recovery_state'] ?? null) === 'S3'
    && ($resumed['post']['schema_ok'] ?? false) === true;
if (!$okResume) $dumpState('resume-post', (array)$resumed['post']);
westy_diag_mysql_check($okResume, 'exact S1 resume runs only the pinned session and probe-ledger CREATEs');

foreach ([$schema, $applySchema, $resumeSchema] as $done) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $done . '`');
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
