<?php
/** Exercise the real v2/v3 CHECKs on a disposable local MySQL 8 schema. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'),['127.0.0.1','localhost'],true)) exit(2);
require_once __DIR__.'/sql_file.php';
require_once __DIR__.'/../lib/self_healing.php';
$host=getenv('MILEPOST_TEST_DB_HOST')?:'127.0.0.1'; $port=getenv('MILEPOST_TEST_DB_PORT')?:'3306';
$user=getenv('MILEPOST_TEST_DB_USER')?:'root'; $pass=getenv('MILEPOST_TEST_DB_PASS')?:null;
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$options);
$schema='mp_baseline_test_'.bin2hex(random_bytes(6));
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
    $pdo->exec('INSERT INTO automation_runs(id) VALUES (1),(2),(3),(4),(5),(6),(7),(8),(9)');
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-21_self_healing_v2.sql'));
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql'));
    $file=mp_test_migration('2026-12-07_self_heal_baseline_trigger.sql');
    $policy='automation_v2_policies'; $outcome='automation_run_outcomes';
    $pc='ck_autov2policy_trigger'; $oc='ck_autorunoutcome_snapshot';
    $old=original_clause($pdo,$pc.'_v2');
    $rows=static function()use($pdo):array{
        $result=[];
        foreach (['automation_v2_policies','automation_run_outcomes'] as $table) {
            $data=$pdo->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
            $result[$table]=[count($data),hash('sha256',json_encode($data,JSON_THROW_ON_ERROR))];
        }
        return $result;
    };
    $pair=static function(int $id,string $rule,string $metric,string $instance,bool $accepted)use($pdo):void{
        check(insert_ok($pdo,$id,$rule,$metric,$instance)===$accepted,"policy $id $rule/$metric");
        check(outcome_ok($pdo,$id,$rule,$metric,$instance)===$accepted,"outcome $id $rule/$metric");
    };
    check(self_healing_v2_device_wide_ready($pdo,2) && !self_healing_v2_device_wide_ready($pdo,3),'only mem/cpu ready on v2');
    $pair(1,'mem','mem','',true); $pair(2,'svc_running:Spooler','svc_running','Spooler',true);
    $pair(3,'baseline:mem','mem','',false);
    $before=$rows();
    mp_test_execute_sql_file($pdo,$file);
    check($rows()===$before,'both row counts and checksums preserved');
    check(self_healing_v2_device_wide_ready($pdo,2) && self_healing_v2_device_wide_ready($pdo,3),'same connection now binds both levels');
    $names=[constraint_names($pdo,$outcome),constraint_names($pdo,$policy)];
    mp_test_execute_sql_file($pdo,$file);
    check($rows()===$before && $names===[constraint_names($pdo,$outcome),constraint_names($pdo,$policy)],'second run changes neither data nor checks');

    // Reconstruct the persisted state after only the outcome ALTER committed.
    $pdo->exec("ALTER TABLE $policy DROP CHECK {$pc}_v3, ADD CONSTRAINT {$pc}_v2 CHECK ($old), ALGORITHM=COPY");
    $partial=$connect();
    check(!self_healing_v2_device_wide_ready($partial,2) && !self_healing_v2_device_wide_ready($partial,3),'mixed pair refuses both levels');
    check(!insert_ok($pdo,3,'baseline:mem','mem','') && outcome_ok($pdo,8,'baseline:mem','mem',''),'only outcomes widened');
    $partialRows=$rows();
    mp_test_execute_sql_file($partial,$file);
    check($rows()===$partialRows && self_healing_v2_device_wide_ready($partial,3),'interrupted upgrade resumes in place');
    foreach ([['baseline:mem','mem'],['baseline:cpu','cpu'],['win_patch_install_failed','win_patch_install_failed']] as $i=>[$rule,$metric])
        $pair(3+$i,$rule,$metric,'',true);
    foreach ([['baseline:disk','disk'],['mem','cpu'],['Baseline:mem','mem'],['baseline:cpu','cpu ']] as [$rule,$metric])
        $pair(6,$rule,$metric,'',false);
    check(!accepted_insert($pdo,'INSERT INTO automation_v2_policies(automation_id,match_rule_key,match_metric_key,match_instance) VALUES(6,?,?,?)',
        ['baseline:mem','mem',null],1048),'the policy requires the canonical stored empty string');
    check(!accepted_insert($pdo,'INSERT INTO automation_run_outcomes(automation_run_id,approval_fingerprint,trigger_rule_key,trigger_metric_key,trigger_instance,verification_timeout_min) VALUES(6,?,?,?,?,360)',
        [str_repeat('a',64),'baseline:mem','mem',null],1048),'the outcome requires the canonical stored empty string');
    foreach ([[$policy,$pc,'Unexpected automation_v2_policies trigger constraints',$outcome],
              [$outcome,$oc,'Unexpected automation_run_outcomes snapshot constraints',$policy]] as [$table,$base,$message,$other]) {
        $clause=original_clause($pdo,$base.'_v3');
        $otherChecks=constraint_names($pdo,$other);
        $pdo->exec("ALTER TABLE $table ADD CONSTRAINT {$base}_v2 CHECK ($clause), ALGORITHM=COPY");
        migration_must_stop($pdo,$file,$message);
        check(!self_healing_v2_device_wide_ready($connect(),3) && constraint_names($pdo,$other)===$otherChecks,'both names stop before modifying the other table');
        $pdo->exec("ALTER TABLE $table DROP CHECK {$base}_v2,DROP CHECK {$base}_v3, ALGORITHM=COPY");
        migration_must_stop($pdo,$file,$message);
        check(!self_healing_v2_device_wide_ready($connect(),2) && constraint_names($pdo,$other)===$otherChecks,'neither name stops before modifying the other table');
        $pdo->exec("ALTER TABLE $table ADD CONSTRAINT {$base}_v3 CHECK ($clause), ALGORITHM=COPY");
    }
    echo "self_heal_baseline_migration_mysql_test: $checks checks passed\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
