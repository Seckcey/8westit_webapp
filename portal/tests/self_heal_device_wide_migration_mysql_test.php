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
function accepted_insert(PDO $pdo,string $sql,array $params,int $expectedError=3819):bool {
    try {
        $pdo->prepare($sql)->execute($params);
        return true;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1]??0)!==$expectedError) throw $e;
        return false;
    }
}
function insert_ok(PDO $pdo,int $id,string $rule,string $metric,string $instance,int $expectedError=3819):bool {
    return accepted_insert($pdo,'INSERT INTO automation_v2_policies(automation_id,match_rule_key,match_metric_key,match_instance)
        VALUES(?,?,?,?)',[$id,$rule,$metric,$instance],$expectedError);
}
function outcome_ok(PDO $pdo,int $id,string $rule,string $metric,string $instance):bool {
    return accepted_insert($pdo,'INSERT INTO automation_run_outcomes(automation_run_id,approval_fingerprint,trigger_rule_key,
        trigger_metric_key,trigger_instance,verification_timeout_min) VALUES(?,?,?,?,?,?)',[$id,str_repeat('a',64),$rule,$metric,$instance,15]);
}
function constraint_names(PDO $pdo,string $table):array {
    $q=$pdo->prepare("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
        AND TABLE_NAME=? AND CONSTRAINT_TYPE='CHECK' ORDER BY CONSTRAINT_NAME");
    $q->execute([$table]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
}
function original_clause(PDO $pdo,string $name):string {
    $q=$pdo->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
    $q->execute([$name]);
    $clause=$q->fetchColumn();
    if (!is_string($clause) || $clause==='') throw new RuntimeException('Missing original CHECK '.$name);
    return $clause;
}
function migration_must_stop(PDO $pdo,string $file,string $message):void {
    try { mp_test_execute_sql_file($pdo,$file); }
    catch (PDOException $e) {
        check(($e->errorInfo[0]??'')==='45000' && (int)($e->errorInfo[1]??0)===1644
            && str_contains($e->getMessage(),$message),'expected migration refusal: '.$message);
        return;
    }
    throw new RuntimeException('Migration should have stopped: '.$message);
}
try {
    $connect=static fn()=>new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
    $pdo=$connect();
    $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec('CREATE TABLE automations(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE automation_runs(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO automations(id) VALUES (1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $pdo->exec('INSERT INTO automation_runs(id) VALUES (1),(2),(3),(4),(5)');
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-21_self_healing_v2.sql'));
    $migration=mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql');
    $oldPolicy=original_clause($pdo,'ck_autov2policy_trigger');
    $oldSnapshot=original_clause($pdo,'ck_autorunoutcome_snapshot');

    // Before: the old rule refuses an empty instance, and the code reports not ready.
    check(!insert_ok($pdo,1,'mem','mem',''),'old constraint refuses empty instance');
    check(insert_ok($pdo,2,'disk_pct:C:','disk_pct','C:'),'existing style row before migration');
    check(!outcome_ok($pdo,1,'mem','mem','') && outcome_ok($pdo,2,'disk_pct:C:','disk_pct','C:'),'old outcome check requires an instance');
    check(self_healing_v2_device_wide_ready($pdo)===false,'not ready before the migration');

    mp_test_execute_sql_file($pdo,$migration);
    mp_test_execute_sql_file($pdo,$migration);
    $names=constraint_names($pdo,'automation_v2_policies');
    check($names===['ck_autov2policy_bounds','ck_autov2policy_times','ck_autov2policy_trigger_v2'],'old trigger check replaced, others kept: '.implode(',',$names));
    check((int)$pdo->query("SELECT COUNT(*) FROM automation_v2_policies WHERE automation_id=2 AND match_instance='C:'")->fetchColumn()===1,'existing row untouched');
    check(self_healing_v2_device_wide_ready($pdo)===true,'ready after the migration (a false answer is never cached)');
    $outcomeChecks=['ck_autorunoutcome_fingerprint','ck_autorunoutcome_lifecycle','ck_autorunoutcome_snapshot_v2','ck_autorunoutcome_times'];
    check(constraint_names($pdo,'automation_run_outcomes')===$outcomeChecks,'only the outcome snapshot check was replaced');

    // Restore the actual old policy CHECK to recreate an interruption after the outcome ALTER committed.
    $pdo->exec("ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_trigger_v2,
        ADD CONSTRAINT ck_autov2policy_trigger CHECK ($oldPolicy), ALGORITHM=COPY");
    $partial=$connect();
    check(!self_healing_v2_device_wide_ready($partial),'upgraded outcomes alone do not grant readiness');
    check(!insert_ok($partial,1,'mem','mem','') && outcome_ok($partial,3,'mem','mem',''),'only the upgraded outcome accepts mem');
    mp_test_execute_sql_file($partial,$migration);
    check(self_healing_v2_device_wide_ready($partial) && constraint_names($partial,'automation_v2_policies')===$names
        && constraint_names($partial,'automation_run_outcomes')===$outcomeChecks,'resume installs both checks on the previously refused connection');
    check((int)$partial->query("SELECT COUNT(*) FROM automation_run_outcomes
        WHERE (automation_run_id=2 AND trigger_instance='C:') OR (automation_run_id=3 AND CHAR_LENGTH(trigger_instance)=0)")->fetchColumn()===2,
        'resume preserves the original outcome and the outcome written between ALTERs');

    // After: exactly one exception.
    check(insert_ok($pdo,3,'mem','mem',''),'mem with empty instance accepted');
    check(insert_ok($pdo,4,'cpu','cpu',''),'cpu with empty instance accepted');
    check(!insert_ok($pdo,5,'disk_pct','disk_pct',''),'other metric with empty instance refused');
    check(!insert_ok($pdo,6,'cpu','mem',''),'rule must equal metric');
    check(!insert_ok($pdo,7,'MEM','MEM',''),'exact case only');
    check(insert_ok($pdo,8,'svc_running:Spooler','svc_running','Spooler'),'instanced rows still accepted');
    check(!insert_ok($pdo,9,'','mem','x'),'CHECK rejects a zero-length rule that fits the column');
    check(!insert_ok($pdo,9,str_repeat('m',81),'mem','x',1406),'strict VARCHAR refuses an 81-character rule');
    check(!outcome_ok($pdo,4,'disk_pct','disk_pct',''),'outcome refuses empty disk instance');
    foreach ([['MEM','MEM'],['mem ','mem'],['mem','mem '],['mem ','mem ']] as [$rule,$metric]) {
        check(!insert_ok($pdo,5,$rule,$metric,'') && !outcome_ok($pdo,5,$rule,$metric,''),
            'both tables refuse noncanonical device keys '.json_encode([$rule,$metric]));
    }

    // Keep the policy CHECK installed throughout both broken outcome states.
    $pdo->exec("DELETE FROM automation_run_outcomes WHERE CHAR_LENGTH(trigger_instance)=0");
    $pdo->exec("ALTER TABLE automation_run_outcomes ADD CONSTRAINT ck_autorunoutcome_snapshot CHECK ($oldSnapshot), ALGORITHM=COPY");
    check(!self_healing_v2_device_wide_ready($connect()),'a fresh connection refuses both snapshot checks together');
    migration_must_stop($pdo,$migration,'Unexpected automation_run_outcomes snapshot constraints');
    $pdo->exec('ALTER TABLE automation_run_outcomes DROP CHECK ck_autorunoutcome_snapshot, DROP CHECK ck_autorunoutcome_snapshot_v2, ALGORITHM=COPY');
    check(!self_healing_v2_device_wide_ready($connect()),'a fresh connection refuses missing snapshot checks');
    migration_must_stop($pdo,$migration,'Unexpected automation_run_outcomes snapshot constraints');
    $pdo->exec("ALTER TABLE automation_run_outcomes ADD CONSTRAINT ck_autorunoutcome_snapshot CHECK ($oldSnapshot), ALGORITHM=COPY");
    check(!self_healing_v2_device_wide_ready($connect()),'upgraded policies alone do not grant readiness');
    mp_test_execute_sql_file($pdo,$migration);

    // A broken state stops the run instead of guessing.
    $pdo->exec("DELETE FROM automation_v2_policies WHERE match_instance=''");
    $pdo->exec('ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_trigger_v2, ALGORITHM=COPY');
    migration_must_stop($pdo,$migration,'Unexpected automation_v2_policies trigger constraints');

    // Ready is per connection: a new PDO on a schema without v2 reports false.
    $fresh=$connect();
    check(self_healing_v2_device_wide_ready($fresh)===false,'a new connection sees the constraint is gone');
    echo "self_heal_device_wide_migration_mysql_test: $checks checks passed\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
