<?php
/** The CI-only MySQL policy store, immutable history and current locking read. */
declare(strict_types=1);
require_once __DIR__ . '/automation_standing_fixture.php';
require_once __DIR__ . '/sql_file.php';
require_once __DIR__ . '/automation_standing_race_cases.php';

$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (getenv('CI') !== 'true' || !in_array($host, ['localhost', '127.0.0.1'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', $base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$dsn = 'mysql:host=' . $host . ';port=' . (getenv('MILEPOST_TEST_DB_PORT') ?: 3306) . ';charset=utf8mb4';
$connect = static fn(string $database = ''): PDO => new PDO($dsn . ($database === '' ? '' : ';dbname=' . $database),
    getenv('MILEPOST_TEST_DB_USER'), getenv('MILEPOST_TEST_DB_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
if (($argv[1] ?? '') === 'request') {
    $schema = $argv[2] ?? '';
    if (!preg_match('/\A'.preg_quote($base, '/').'_standing_[a-f0-9]{8}\z/D', $schema)) exit(2);
    standing_race_request($connect($schema), $argv[3], (int)$argv[4], $argv[5] === 'first');
    exit;
}
$schema = $base . '_standing_' . bin2hex(random_bytes(4));
$server = $connect();
$server->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
try {
    $writer = $connect($schema);
    $reader = $connect($schema);
    standing_test_application($writer);
    mp_test_execute_sql($writer, "CREATE TABLE tenants (id INT UNSIGNED PRIMARY KEY, status VARCHAR(16)) ENGINE=InnoDB;
        CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, tenant_id INT, role VARCHAR(16), is_active TINYINT) ENGINE=InnoDB;
        CREATE TABLE ai_staff_members (id INT PRIMARY KEY, tenant_id INT) ENGINE=InnoDB;
        CREATE TABLE automation_approval_decisions (id INT PRIMARY KEY, tenant_id INT, decision VARCHAR(16)) ENGINE=InnoDB;
        CREATE TABLE audit_log (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT, user_id INT, agent_id INT, action VARCHAR(64),
            detail VARCHAR(512), ip VARCHAR(45), actor_type VARCHAR(20), ai_staff_id INT, on_behalf_of_user_id INT, case_owner_user_id INT) ENGINE=InnoDB;
        INSERT INTO tenants VALUES (1,'active'),(2,'active');
        INSERT INTO users VALUES (1,1,'admin',1),(2,1,'tech',1);
        INSERT INTO automation_approval_decisions VALUES (1,1,'rejected'),(2,2,'approved');");
    standing_test_automation_schema($writer);
    $history = static fn() => $writer->query('SELECT * FROM automation_standing_policy_history ORDER BY tenant_id,revision')->fetchAll();
    $set = static fn(string $choice, int $revision) => wa_checked($writer, static fn() => automation_standing_set_by_admin($writer, $choice, $revision));
    $migration = mp_test_migration('2026-11-20_standing_script_approval.sql');
    $before = wa_approvals($writer);
    wa_check(automation_standing_read($writer) === null, 'old schema supplies no policy');
    mp_test_execute_sql_file($writer, $migration);
    wa_check(automation_standing_read($reader) === null, 'migration begins Off for every tenant');
    wa_check($set('medium', 0) === ['ok' => true, 'revision' => 1], 'first admin save');
    $current = automation_standing_read($writer);
    $rows = $history();
    mp_test_execute_sql_file($writer, $migration);
    wa_check($history() === $rows && automation_standing_read($writer) === $current, 'repeated migration preserves current policy and history');
    foreach (['UPDATE automation_standing_policy_history SET enabled=enabled WHERE tenant_id=1',
        'DELETE FROM automation_standing_policy_history WHERE tenant_id=1'] as $change) {
        $blocked = false;
        try { $writer->exec($change); } catch (PDOException $error) { $blocked = $error->getCode() === '45000'; }
        wa_check($blocked && $history() === $rows, 'history trigger refuses mutation');
    }
    $catalog = array_column(mp_builtin_script_catalog(), null, 'key');
    $script = standing_test_script($catalog['fix_restart_spooler']);
    $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $writer->exec('SET SESSION innodb_lock_wait_timeout=1');
    $reader->beginTransaction();
    $snapshot = automation_standing_read($reader);
    wa_check(automation_approval_script_state($script, [], $snapshot) === MP_APPROVAL_APPROVED, 'reader opened a medium snapshot');
    wa_check($set('low', 1) === ['ok' => true, 'revision' => 2], 'other connection committed the lower ceiling');
    wa_check((int)automation_standing_read($reader)['revision'] === 1, 'the ordinary repeatable read still sees the earlier snapshot');
    $locked = automation_standing_read($reader, true);
    wa_check((int)$locked['revision'] === 2 && automation_approval_script_state($script, [], $locked) === MP_APPROVAL_UNREVIEWED,
        'shared locking read sees the committed low ceiling inside the older snapshot');
    wa_check($set('off', 2)['reason'] === 'storage_unavailable' && !$writer->inTransaction(), 'reader holds policy through the end of its transaction');
    $reader->commit();
    wa_check($set('off', 2) === ['ok' => true, 'revision' => 3], 'writer can save after the reader releases');
    wa_check($set('medium', 2)['reason'] === 'stale_revision' && count($history()) === 3, 'stale form refused without history');
    wa_check((int)$writer->query("SELECT COUNT(*) FROM audit_log WHERE action='standing_approval_set' AND actor_type='user' AND user_id=1")->fetchColumn() === 3,
        'one human policy audit per committed save');
    wa_check(wa_approvals($writer) === $before, 'personal decision history is identical');
    $writer->beginTransaction();
    $writer->query('SELECT tenant_id FROM automation_standing_policy WHERE tenant_id=1 FOR UPDATE')->fetchColumn();
    $reader->exec('SET SESSION innodb_lock_wait_timeout=1');
    $reader->beginTransaction();
    $timedOut = false;
    try { automation_standing_read($reader, true); }
    catch (PDOException $error) { $timedOut = (int)$error->errorInfo[1] === 1205; }
    wa_check($timedOut && $reader->inTransaction(), 'a policy lock timeout propagates while the transaction remains open');
    $reader->rollBack(); $writer->rollBack();
    standing_race_cases($writer, $reader, $schema);
    echo 'PASS ', $GLOBALS['wa_checks'], " MySQL standing policy checks\n";
} finally {
    if (isset($reader) && $reader->inTransaction()) $reader->rollBack();
    if (isset($writer) && $writer->inTransaction()) $writer->rollBack();
    $server->exec("DROP DATABASE `$schema`");
}
