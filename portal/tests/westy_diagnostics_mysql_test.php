<?php
/** Disposable MySQL 8 proof for the schema the Westy diagnostics migration leaves behind. */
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
    fwrite(STDERR, "Westy diagnostics migration test requires the explicit throwaway test DB environment\n");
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

$schema = $base . '_westy_diag_migration';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "Derived Westy diagnostics schema is unsafe\n"); exit(2);
}
$quoted = '`' . $schema . '`';
$admin->exec("DROP DATABASE IF EXISTS $quoted");
$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
try {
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

    mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-02_westy_diagnostics.sql'));

    $levels = $pdo->query("SELECT DISTINCT westy_permission FROM users ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    westy_diag_mysql_check($levels === ['ask'],
        "the additive ALTER leaves every pre-existing account at the fail-closed 'ask' level");
    $tableNames = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
        . " AND TABLE_NAME IN('westy_diag_sessions','westy_diag_probes') ORDER BY TABLE_NAME")
        ->fetchAll(PDO::FETCH_COLUMN);
    westy_diag_mysql_check($tableNames === ['westy_diag_probes','westy_diag_sessions'],
        'migration creates exactly the session and probe-ledger tables');
    $rows = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM westy_diag_sessions) + (SELECT COUNT(*) FROM westy_diag_probes)')->fetchColumn();
    westy_diag_mysql_check($rows === 0, 'the session and probe-ledger tables start empty');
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
} finally {
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
