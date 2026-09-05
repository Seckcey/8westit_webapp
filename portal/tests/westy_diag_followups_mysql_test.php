<?php
/** Disposable MySQL 8 proof for the Westy diagnostics FOLLOW-UPS protected schema contract and recovery states. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../tools/deploy/westy_diag_followups_migration_contract.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "Westy diag followups contract test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$passes = 0;
$failures = 0;
function westy_diag_followups_mysql_check(bool $condition, string $name): void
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
$migration = file_get_contents($repoRoot . '/portal/db/migrations/2026-09-04_westy_diag_followups.sql');
if (!is_string($migration)) throw new RuntimeException('migration unavailable');
westy_diag_followups_mysql_check(wdf_payload_errors($migration, true) === [], 'migration payload pins are unchanged');
$statements = wdf_split_statements(wdf_exec_section($migration));

$openSchema = static function (string $suffix) use ($admin, $serverDsn, $user, $password, $options, $base): array {
    $schema = $base . $suffix;
    if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
        fwrite(STDERR, "Derived Westy followups schema is unsafe\n"); exit(2);
    }
    $quoted = '`' . $schema . '`';
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $pdo->exec("SET time_zone = '+00:00'");
    // The prerequisite is the sessions table's id shape (the followups FK references it). CHARSET
    // without COLLATE, so MySQL 8 assigns the charset default utf8mb4_0900_ai_ci — the same
    // rendering the migrate run will see.
    $pdo->exec("CREATE TABLE westy_diag_sessions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return [$pdo, $schema];
};

$dumpState = static function (string $label, array $snap): void {
    echo "  [followups] $label recovery_state=" . (string)($snap['recovery_state'] ?? '?')
        . " mismatches=" . json_encode($snap['mismatches'] ?? []) . "\n";
};

// Ordered statement replay: pristine S0 and the exact empty S1 final state are recognized exactly.
[$pdo, $schema] = $openSchema('_westy_followups_contract');
$s0 = wdf_migration_snapshot($pdo, $schema);
$ok0 = $s0['recovery_state'] === 'S0' && $s0['prerequisites_ok'] === true && $s0['row_count'] === 0;
if (!$ok0) $dumpState('S0', $s0);
westy_diag_followups_mysql_check($ok0, 'protected verifier recognizes pristine S0');
$pdo->exec($statements[2]);
$s1 = wdf_migration_snapshot($pdo, $schema);
$ok1 = $s1['recovery_state'] === 'S1' && $s1['schema_ok'] === true
    && $s1['table_exists'] === true && $s1['row_count'] === 0;
if (!$ok1) $dumpState('S1', $s1);
westy_diag_followups_mysql_check($ok1, 'protected verifier recognizes the exact empty S1 final state');
$tableNames = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
    . " AND TABLE_NAME IN('westy_diag_sessions','westy_diag_followups') ORDER BY TABLE_NAME")
    ->fetchAll(PDO::FETCH_COLUMN);
westy_diag_followups_mysql_check($tableNames === ['westy_diag_followups','westy_diag_sessions'],
    'the migration adds exactly the follow-up ledger table');
$foreignKeys = $pdo->query("SELECT k.TABLE_NAME,k.CONSTRAINT_NAME,k.REFERENCED_TABLE_NAME,r.DELETE_RULE
    FROM information_schema.KEY_COLUMN_USAGE k
    JOIN information_schema.REFERENTIAL_CONSTRAINTS r
      ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
    WHERE k.TABLE_SCHEMA=" . $pdo->quote($schema)
    . " AND k.TABLE_NAME='westy_diag_followups' AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME")
    ->fetchAll(PDO::FETCH_NUM);
westy_diag_followups_mysql_check($foreignKeys === [
    ['westy_diag_followups','fk_westy_followups_session','westy_diag_sessions','CASCADE'],
], 'the follow-ups foreign key lands with its deliberate ownership and ON DELETE rule');

// Full protected apply from pristine S0 closes exact empty S1, and an exact final schema refuses a replay.
[$applyPdo, $applySchema] = $openSchema('_westy_followups_apply');
$result = wdf_apply_statements($applyPdo, $applySchema, $statements);
$okApply = $result['resumed_from'] === 'S0'
    && ($result['post']['recovery_state'] ?? null) === 'S1'
    && ($result['post']['schema_ok'] ?? false) === true
    && ($result['post']['row_count'] ?? -1) === 0;
if (!$okApply) $dumpState('apply-post', (array)$result['post']);
westy_diag_followups_mysql_check($okApply, 'protected apply from pristine S0 closes the exact empty S1');
$replayRefused = false;
try { wdf_apply_statements($applyPdo, $applySchema, $statements); }
catch (UnexpectedValueException $e) { $replayRefused = $e->getMessage() === 'existing final schema'; }
westy_diag_followups_mysql_check($replayRefused, 'an exact final schema refuses replay without a protected receipt');

foreach ([$schema, $applySchema] as $done) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $done . '`');
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
