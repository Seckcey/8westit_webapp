<?php
/** Disposable MySQL 8 migration proof; no application or production configuration is loaded. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../../tools/deploy/westy_alert_workflows_migration_contract.php';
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
$root=dirname(__DIR__,2);
$sql=(string)file_get_contents($root.'/'.MP_WAW_MIGRATION_REPO_PATH);
$statements=waw_split_statements(waw_exec_section($sql));
waw_db_check(waw_payload_errors($sql,true)===[], 'exact frozen payload');
$diagnostics=wd_split_statements(wd_exec_section((string)file_get_contents($root.'/'.MP_WD_MIGRATION_REPO_PATH)));
$reset=static function() use($admin,$schema,$dsn,$user,$password,$options,$diagnostics): PDO {
    $admin->exec('DROP DATABASE IF EXISTS `'.$schema.'`');
    $admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$password,$options);
    foreach (['tenants','users','agents','jobs'] as $table) {
        $pdo->exec("CREATE TABLE $table (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("INSERT INTO $table(id) VALUES(1)");
    }
    $pdo->exec('ALTER TABLE users ADD COLUMN suite_subject VARCHAR(255) NULL');
    foreach ($diagnostics as $statement) $pdo->exec($statement);
    $pdo->exec("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,problem) VALUES(1,1,1,1,'Existing synthetic session')");
    return $pdo;
};
try {
    $pdo=$reset();
    $s0=waw_migration_snapshot($pdo,$schema);
    waw_db_check($s0['recovery_state']==='S0' && $s0['sessions_row_count']===1 && $s0['row_count']===0, 'populated old diagnostics is pristine S0');
    if ($s0['recovery_state']!=='S0') echo json_encode($s0),"\n";
    $before=$pdo->query('SELECT * FROM westy_diag_sessions')->fetch();
    $result=waw_apply_statements($pdo,$schema,$statements);
    $after=$pdo->query('SELECT * FROM westy_diag_sessions')->fetch();
    $marker=$after['workflow_key']; unset($after['workflow_key']);
    waw_db_check($result['resumed_from']==='S0' && $result['post']['recovery_state']==='S2' && $result['post']['row_count']===0, 'full protected apply closes exact empty S2');
    waw_db_check($before===$after && $marker===null, 'every old session value is preserved and marker remains null');
    $refused=false;
    try { waw_apply_statements($pdo,$schema,$statements); } catch (UnexpectedValueException $e) { $refused=$e->getMessage()==='existing final schema'; }
    waw_db_check($refused, 'final schema cannot be replayed without protected receipt');
    $other=new PDO($dsn.';dbname='.$schema,$user,$password,$options);
    waw_db_check(waw_migration_lock($pdo) && !waw_migration_lock($other), 'dedicated advisory lock refuses simultaneous applier');
    waw_migration_unlock($pdo); waw_db_check(waw_migration_lock($other), 'released migration lock is available'); waw_migration_unlock($other);
    $pdo->exec("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id) VALUES('11111111-1111-4111-8111-111111111111',1,1,1,1,'synthetic','22222222-2222-4222-8222-222222222222')");
    $pdo->exec("UPDATE westy_diag_sessions SET workflow_key='11111111-1111-4111-8111-111111111111' WHERE id=1");
    $populated=waw_migration_snapshot($pdo,$schema);
    waw_db_check($populated['recovery_state']==='S2' && $populated['row_count']===2, 'legitimate receipted final state can preserve later workflow records');
    $pdo=$reset(); $pdo->exec($statements[2]);
    waw_db_check(waw_migration_snapshot($pdo,$schema)['recovery_state']==='S1', 'interrupted marker ALTER is exact empty S1');
    $result=waw_apply_statements($pdo,$schema,$statements);
    waw_db_check($result['resumed_from']==='S1' && $result['post']['recovery_state']==='S2', 'protected S1 resumption creates only remaining table');
    $pdo=$reset(); $pdo->exec($statements[2]); $pdo->exec("UPDATE westy_diag_sessions SET workflow_key='unexpected' WHERE id=1");
    waw_db_check(waw_migration_snapshot($pdo,$schema)['recovery_state']==='DRIFT', 'populated partial marker is refused');
    $pdo=$reset(); $pdo->exec($statements[3]);
    waw_db_check(waw_migration_snapshot($pdo,$schema)['recovery_state']==='DRIFT', 'CREATE before marker ALTER is non-resumable drift');
    $pdo=$reset(); $pdo->exec('ALTER TABLE westy_diag_sessions ADD COLUMN workflow_key VARCHAR(36) NULL');
    waw_db_check(waw_migration_snapshot($pdo,$schema)['recovery_state']==='DRIFT', 'wrong marker type is drift');
    $pdo=$reset(); waw_apply_statements($pdo,$schema,$statements); $pdo->exec('ALTER TABLE westy_alert_workflows ADD KEY unexpected(attempts)');
    waw_db_check(waw_migration_snapshot($pdo,$schema)['recovery_state']==='DRIFT', 'unexpected workflow index is drift');
    $pdo=$reset(); $pdo->exec('ALTER TABLE westy_diag_sessions ADD COLUMN unrelated INT NULL');
    waw_db_check(waw_migration_snapshot($pdo,$schema)['recovery_state']==='DRIFT', 'changed predecessor schema is refused');
    $pdo=$reset(); $pdo->beginTransaction(); $refused=false;
    try { waw_apply_statements($pdo,$schema,$statements); } catch (RuntimeException $e) { $refused=$e->getMessage()==='ambient transaction is not allowed'; }
    $pdo->rollBack();
    waw_db_check($refused && waw_migration_snapshot($pdo,$schema)['recovery_state']==='S0', 'ambient transaction is refused before any DDL');
} finally { $admin->exec('DROP DATABASE IF EXISTS `'.$schema.'`'); }
echo "\n$passes passed, $failures failed\n";
exit($failures===0?0:1);
