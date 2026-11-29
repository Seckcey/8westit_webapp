<?php
/** 2026-11-29_self_heal_device_wide_trigger.sql on a disposable scratch DB: rerunnable, one narrow exception, fail closed before. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/sql_file.php';
require_once __DIR__.'/../lib/self_healing.php';
$host=getenv('MILEPOST_TEST_DB_HOST')?:'127.0.0.1'; $port=getenv('MILEPOST_TEST_DB_PORT')?:'3306';
$user=getenv('MILEPOST_TEST_DB_USER')?:'root'; $pass=getenv('MILEPOST_TEST_DB_PASS')?:null;
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$options);
$schema='mp_devwide_test_'.bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_0900_ai_ci");
$checks=0;
function check(bool $ok,string $name):void {global $checks; if(!$ok)throw new RuntimeException($name);$checks++;}
function insert_ok(PDO $pdo,int $id,string $rule,string $metric,string $instance):bool {
    try {
        $pdo->prepare('INSERT INTO automation_v2_policies(automation_id,match_rule_key,match_metric_key,match_instance) VALUES(?,?,?,?)')
            ->execute([$id,$rule,$metric,$instance]);
        return true;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1]??0)!==3819) throw $e; // 3819 = check constraint violated
        return false;
    }
}
try {
    $pdo=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
    $pdo->exec('CREATE TABLE automations(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE automation_runs(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO automations(id) VALUES (1),(2),(3),(4),(5),(6),(7),(8),(9)');
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-21_self_healing_v2.sql'));

    // Before: the old rule refuses an empty instance, and the code reports not ready.
    check(!insert_ok($pdo,1,'mem','mem',''),'old constraint refuses empty instance');
    check(insert_ok($pdo,2,'disk_pct:C:','disk_pct','C:'),'existing style row before migration');
    check(self_healing_v2_device_wide_ready($pdo)===false,'not ready before the migration');

    mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql'));
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql'));
    $names=$pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
        AND TABLE_NAME='automation_v2_policies' AND CONSTRAINT_TYPE='CHECK' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_COLUMN);
    check($names===['ck_autov2policy_bounds','ck_autov2policy_times','ck_autov2policy_trigger_v2'],'old trigger check replaced, others kept: '.implode(',',$names));
    check((int)$pdo->query("SELECT COUNT(*) FROM automation_v2_policies WHERE automation_id=2 AND match_instance='C:'")->fetchColumn()===1,'existing row untouched');
    check(self_healing_v2_device_wide_ready($pdo)===true,'ready after the migration (a false answer is never cached)');

    // After: exactly one exception.
    check(insert_ok($pdo,3,'mem','mem',''),'mem with empty instance accepted');
    check(insert_ok($pdo,4,'cpu','cpu',''),'cpu with empty instance accepted');
    check(!insert_ok($pdo,5,'disk_pct','disk_pct',''),'other metric with empty instance refused');
    check(!insert_ok($pdo,6,'cpu','mem',''),'rule must equal metric');
    check(!insert_ok($pdo,7,'MEM','MEM',''),'exact case only');
    check(insert_ok($pdo,8,'svc_running:Spooler','svc_running','Spooler'),'instanced rows still accepted');
    check(!insert_ok($pdo,9,str_repeat('m',81),'mem','x'),'length bounds kept');

    // A broken state stops the run instead of guessing.
    $pdo->exec("DELETE FROM automation_v2_policies WHERE match_instance=''");
    $pdo->exec('ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_trigger_v2, ALGORITHM=COPY');
    try { mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql')); check(false,'neither constraint present must stop'); }
    catch (PDOException $e) { check(str_contains($e->getMessage(),'Unexpected automation_v2_policies trigger constraints'),'clear stop message'); }

    // Ready is per connection: a new PDO on a schema without v2 reports false.
    $fresh=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
    check(self_healing_v2_device_wide_ready($fresh)===false,'a new connection sees the constraint is gone');
    echo "self_heal_device_wide_migration_mysql_test: $checks checks passed\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
