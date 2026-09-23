<?php
/** Exact MySQL migration, scoped operations and recovery, using only a disposable scratch DB. */
declare(strict_types=1);
require_once __DIR__.'/../../tools/deploy/alert_ignores_migration_contract.php';
require_once __DIR__.'/../lib/alert_ignore.php';
$host=getenv('MILEPOST_TEST_DB_HOST')?:'127.0.0.1'; $port=getenv('MILEPOST_TEST_DB_PORT')?:'3306';
$user=getenv('MILEPOST_TEST_DB_USER')?:'root'; $pass=getenv('MILEPOST_TEST_DB_PASS')?:null;
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$options);
$schema='mp_ignore_test_'.bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_0900_ai_ci");
$checks=0;
function check(bool $ok,string $name):void {global $checks; if(!$ok)throw new RuntimeException($name);$checks++;}
function tenant_prepare(PDO $pdo,string $sql,?int $tenantId=null):PDOStatement {return $pdo->prepare($sql);}
function db():PDO {global $pdo;return $pdo;}
function tenant_require():int {return 1;}
function mp_active_tenant_write(PDO $pdo,int $tenantId,callable $fn):mixed {
    $pdo->beginTransaction();try {$st=$pdo->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE');$st->execute([$tenantId]);
        if(!$st->fetchColumn())throw new RuntimeException('tenant unavailable');$value=$fn($pdo);$pdo->commit();return $value;
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
}
try {
    $pdo=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
    $pdo->exec('CREATE TABLE tenants(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,role VARCHAR(20),is_active INT) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE agents(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED,is_archived INT) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE alerts(id INT UNSIGNED PRIMARY KEY,agent_id INT UNSIGNED,rule_key VARCHAR(190),status VARCHAR(20)) ENGINE=InnoDB');
    check(ai_migration_snapshot($pdo,$schema)['recovery_state']==='S0','pristine schema');
    $sql=ai_normalize_sql((string)file_get_contents(dirname(__DIR__,2).'/'.MP_AI_MIGRATION_REPO_PATH));
    check(ai_payload_errors($sql,true)===[],'exact SQL pins');
    check(ai_migration_lock($pdo),'migration lock');
    $other=new PDO("mysql:host=$host;port=$port;dbname=$schema",$user,$pass,$options);
    check(!ai_migration_lock($other),'concurrent migration refused');
    try {$result=ai_apply_statements($pdo,$schema,ai_split_statements(ai_exec_section($sql)));}
    catch(Throwable $e){$cl=$pdo->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()")->fetchAll();throw new RuntimeException(json_encode([ai_migration_snapshot($pdo,$schema),$cl]),0,$e);}
    check($result['post']['schema_ok'],'exact final schema');
    ai_migration_unlock($pdo);
    $pdo->exec("INSERT INTO tenants VALUES(1),(2);INSERT INTO users VALUES(1,1,'admin',1),(2,2,'admin',1);INSERT INTO clients VALUES(1,1),(2,2);INSERT INTO agents VALUES(10,1,1,0),(20,2,2,0);INSERT INTO alerts VALUES(100,10,'offline','open'),(200,20,'offline','open')");
    check(alert_ignore_save($pdo,1,100,'once',1),'real once write');
    check(alert_ignore_save($pdo,1,100,'once',1),'duplicate is idempotent');
    check((int)$pdo->query('SELECT COUNT(*) FROM alert_ignores')->fetchColumn()===1,'single decision');
    check(!alert_ignore_save($pdo,1,200,'once',1),'foreign alert refused');
    check(alert_ignore_reason($pdo,2,200)===null,'no cross-tenant suppression');
    $agents=alert_ignore_queue_agents($pdo,1,[['id'=>10,'client_id'=>1]],[]);
    check($agents[0]['_ignore_offline'],'once also suppresses synthetic offline row after reader filtering');
    check(alert_ignore_restore($pdo,1,1,1),'real restore');
    check(alert_ignore_reason($pdo,1,100)===null,'restored alert visible');
    try {$pdo->exec("INSERT INTO alert_ignores(tenant_id,scope,rule_key,created_by) VALUES(1,'client','offline',1)");throw new RuntimeException('invalid target accepted');}
    catch(PDOException $e){check((int)$e->errorInfo[1]===3819,'scope shape enforced');}
    try {ai_apply_statements($pdo,$schema,ai_split_statements(ai_exec_section($sql)));throw new RuntimeException('blind reapply accepted');}
    catch(UnexpectedValueException $e){check($e->getMessage()==='existing final schema','reapply preserves ledger');}
    // Exercise the actual alerts_list reader against more ignored records than its UI limit.
    $pdo->exec("ALTER TABLE agents ADD hostname VARCHAR(40) DEFAULT 'PC',ADD display_name VARCHAR(40) DEFAULT '';ALTER TABLE users ADD username VARCHAR(40) DEFAULT 'operator'");
    $pdo->exec("ALTER TABLE alerts ADD metric_key VARCHAR(80) DEFAULT '',ADD instance VARCHAR(80) DEFAULT '',ADD severity VARCHAR(20) DEFAULT 'warning',ADD threshold FLOAT,ADD trigger_value FLOAT,ADD last_val FLOAT,ADD message VARCHAR(100) DEFAULT 'Synthetic',ADD opened_at DATETIME DEFAULT CURRENT_TIMESTAMP,ADD acked_at DATETIME,ADD resolved_at DATETIME,ADD acked_by INT");
    check(alert_ignore_save($pdo,1,100,'device',1),'device ignore before cap');
    for($i=300;$i<520;$i++)$pdo->exec("INSERT INTO alerts(id,agent_id,rule_key,status) VALUES($i,10,'offline','open')");
    $pdo->exec("INSERT INTO alerts(id,agent_id,rule_key,status,opened_at) VALUES(1000,10,'disk_pct:C:','open','2020-01-01 00:00:00')");
    $fixture=sys_get_temp_dir().'/mp-ignore-reader-'.bin2hex(random_bytes(5));mkdir($fixture);
    try {
        copy(__DIR__.'/../lib/alerts.php',$fixture.'/alerts.php');
        foreach(['bootstrap','policy','svc_notify','tenancy'] as $name)file_put_contents($fixture.'/'.$name.'.php','<?php');
        require $fixture.'/alerts.php';
        $visible=alerts_list('active',5,true);
        check(count($visible)===1&&(int)$visible[0]['id']===1000,'ignored alerts cannot starve actionable rows before LIMIT');
        $all=alerts_list('all',5);
        check(count($all)===5&&!empty($all[0]['is_ignored']),'All alerts retains marked ignored history');
    } finally {foreach(glob($fixture.'/*') as $file)unlink($file);rmdir($fixture);}
    $pdo->exec('ALTER TABLE alert_ignores DROP CHECK ck_alert_ignore_scope');
    check(ai_migration_snapshot($pdo,$schema)['recovery_state']==='DRIFT','missing scope constraint fails closed');
} finally {$admin->exec("DROP DATABASE `$schema`");}
echo "ALERT IGNORE MYSQL TESTS PASSED: $checks checks\n";
