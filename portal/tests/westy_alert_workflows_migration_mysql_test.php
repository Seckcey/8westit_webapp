<?php
/** Disposable MySQL 8 migration proof; no application or production configuration is loaded. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/sql_file.php';
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');
$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');
$password=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');
if ($host==='' || $user==='' || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/i',$base)!==1) {
    fwrite(STDERR,"Requires explicit disposable test database environment\n"); exit(2);
}
$schema=$base.'_westy_workflow_migration';
if (strlen($schema)>64 || preg_match('/^[A-Za-z0-9_]+$/D',$schema)!==1) exit(2);
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$admin=new PDO($dsn,$user,$password,$options);
$passes=0; $failures=0;
function waw_db_check(bool $ok,string $name): void {
    global $passes,$failures;
    if ($ok) { $passes++; echo "PASS $name\n"; } else { $failures++; echo "FAIL $name\n"; }
}
try {
    $admin->exec('DROP DATABASE IF EXISTS `'.$schema.'`');
    $admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$password,$options);
    foreach (['tenants','users','agents','jobs'] as $table) {
        $pdo->exec("CREATE TABLE $table (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("INSERT INTO $table(id) VALUES(1)");
    }
    $pdo->exec('ALTER TABLE users ADD COLUMN suite_subject VARCHAR(255) NULL');
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-09-02_westy_diagnostics.sql'));
    $pdo->exec("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,problem) VALUES(1,1,1,1,'Existing synthetic session')");
    $before=$pdo->query('SELECT * FROM westy_diag_sessions')->fetch();
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-09-07_westy_alert_workflows.sql'));
    $after=$pdo->query('SELECT * FROM westy_diag_sessions')->fetch();
    $marker=$after['workflow_key']; unset($after['workflow_key']);
    waw_db_check($before===$after && $marker===null, 'every old session value is preserved and marker remains null');
    waw_db_check((int)$pdo->query('SELECT COUNT(*) FROM westy_alert_workflows')->fetchColumn()===0, 'workflow table starts empty');
    $pdo->exec("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id) VALUES('11111111-1111-4111-8111-111111111111',1,1,1,1,'synthetic','22222222-2222-4222-8222-222222222222')");
    $pdo->exec("UPDATE westy_diag_sessions SET workflow_key='11111111-1111-4111-8111-111111111111' WHERE id=1");
    $linked=$pdo->query('SELECT w.remote_state,w.attempts FROM westy_diag_sessions s JOIN westy_alert_workflows w ON w.id=s.workflow_key WHERE s.id=1')->fetch();
    waw_db_check($linked===['remote_state'=>'unclaimed','attempts'=>0], 'a workflow record links to its diagnostic session with default state');
    $refused=false;
    try { $pdo->exec("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id) VALUES('33333333-3333-4333-8333-333333333333',1,1,1,1,'synthetic','22222222-2222-4222-8222-222222222222')"); }
    catch (PDOException $e) { $refused=true; }
    waw_db_check($refused, 'one alert cannot open a second workflow');
} finally { $admin->exec('DROP DATABASE IF EXISTS `'.$schema.'`'); }
echo "\n$passes passed, $failures failed\n";
exit($failures===0?0:1);
