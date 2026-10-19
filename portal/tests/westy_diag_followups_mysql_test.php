<?php
/** Disposable MySQL 8 proof for the schema the Westy diagnostics FOLLOW-UPS migration leaves behind. */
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
    fwrite(STDERR, "Westy diag followups migration test requires the explicit throwaway test DB environment\n");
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

$schema = $base . '_westy_followups_migration';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "Derived Westy followups schema is unsafe\n"); exit(2);
}
$quoted = '`' . $schema . '`';
$admin->exec("DROP DATABASE IF EXISTS $quoted");
$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
try {
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $pdo->exec("SET time_zone = '+00:00'");
    // The prerequisite is the sessions table's id shape (the followups FK references it). CHARSET
    // without COLLATE, so MySQL 8 assigns the charset default utf8mb4_0900_ai_ci — the same
    // rendering the migrate run will see.
    $pdo->exec("CREATE TABLE westy_diag_sessions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-04_westy_diag_followups.sql'));

    $tableNames = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
        . " AND TABLE_NAME IN('westy_diag_sessions','westy_diag_followups') ORDER BY TABLE_NAME")
        ->fetchAll(PDO::FETCH_COLUMN);
    westy_diag_followups_mysql_check($tableNames === ['westy_diag_followups','westy_diag_sessions'],
        'the migration adds exactly the follow-up ledger table');
    westy_diag_followups_mysql_check((int)$pdo->query('SELECT COUNT(*) FROM westy_diag_followups')->fetchColumn() === 0,
        'the follow-up ledger starts empty');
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
} finally {
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
