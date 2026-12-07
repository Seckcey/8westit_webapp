<?php
/** Exercise the server predicate with two tenants and persisted receipts, without an application config. */
declare(strict_types=1);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/script_catalog_pins.php';
function tenant_require():int { return 1; }
function tenant_query(PDO $p,string $sql,array $args):PDOStatement { $q=$p->prepare($sql); $q->execute($args); return $q; }
function westy_repair_current_attempt(PDO $p,array $w):?array {
    return tenant_query($p,'SELECT * FROM westy_repair_attempts WHERE tenant_id=? AND workflow_id=?',[tenant_require(),$w['id']])->fetch(PDO::FETCH_ASSOC)?:null;
}
// Runtime discovery and signed adaptive history are exercised by the native MySQL fixture.
function endpoint_terminal_alert_target(PDO $p,array $agent):bool { return $GLOBALS['systemTarget']; }
function westy_adaptive_history(PDO $p,array $session):array { return $GLOBALS['adaptiveHistory']; }
function westy_adaptive_eligible(array $agent,array $history):bool {
    return $agent['os_name']==='Windows 11' && version_compare($agent['agent_version'],'1.26.9','>=') && $history===['assess'];
}
function noop_expect(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
$p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->sqliteCreateFunction('SHA2',static fn($text,$bits)=>hash('sha256',$text),2);
$p->exec("CREATE TABLE agents(id,tenant_id,client_id,agent_version,os_name,is_archived);
    CREATE TABLE clients(id,tenant_id,suite_customer_id);
    CREATE TABLE westy_alert_workflows(id,tenant_id,session_id,agent_id,alert_id,customer_id,remote_state);
    CREATE TABLE westy_diag_sessions(id,tenant_id,workflow_key,agent_id,status);
    CREATE TABLE westy_repair_attempts(workflow_id,tenant_id,automation_run_id,state,prestate_state,prestate_json,prestate_sha256,
        rollback_state,rollback_job_id,script_sha256,verified_at,reason);
    CREATE TABLE automation_runs(id,automation_id,agent_id,alert_id,job_id);
    CREATE TABLE automation_run_outcomes(automation_run_id,trigger_rule_key,trigger_metric_key,trigger_instance);
    CREATE TABLE alerts(id,agent_id,rule_key,metric_key,instance);
    CREATE TABLE repair_executions(job_id,session_id,agent_id,tenant_id,client_id,customer_id,subject_id,owner_kind,script_sha256,delivered_at,refused_at);
    INSERT INTO agents VALUES('8','1','6','1.26.9','Windows 11',0);
    INSERT INTO clients VALUES('6','1','client');
    INSERT INTO westy_diag_sessions VALUES('11','1','case','8','active');
    INSERT INTO westy_alert_workflows VALUES('case','1','11','8','3','client','working');
    INSERT INTO automation_runs VALUES('2','7','8','3','4');
    INSERT INTO automation_run_outcomes VALUES('2','cpu','cpu','');
    INSERT INTO alerts VALUES('3','8','cpu','cpu','');");
$entry=array_column(mp_builtin_script_catalog(),null,'key')['maint_cpu_helper_restart'];
$digest=hash('sha256',$entry['body']);
$v=['logical_processors'=>4,'total_cpu_pct'=>74,'top_category'=>'listed_helper','helper'=>'WmiPrvSE','helper_cpu_pct'=>30,'action'=>'none','reason'=>'not_main_cause'];
$json=json_encode($v,JSON_THROW_ON_ERROR);
$p->prepare("CREATE TABLE jobs AS SELECT '4' AS id,'8' AS agent_id,'powershell' AS job_type,? AS payload,
    ? AS output,'error' AS status,1 AS exit_code,'2026-11-30 11:01:00' AS finished_at")->execute([$entry['body'],'MP-PRESTATE-V1 '.$json]);
$p->prepare("INSERT INTO repair_executions VALUES('4','11','8','1','6','client','7','automation',?,'2026-11-30 11:00:00',NULL)")->execute([$digest]);
$p->prepare("INSERT INTO westy_repair_attempts VALUES('case','1','2','failed','captured',?,?,'none_declared',NULL,?,NULL,'execution_not_successful')")
    ->execute([$json,hash('sha256',$json),$digest]);
$w=['id'=>'case','tenant_id'=>1,'session_id'=>11,'agent_id'=>8,'alert_id'=>3,'customer_id'=>'client'];
$systemTarget=true; $adaptiveHistory=['assess'];
noop_expect(westy_repair_no_action($p,$w)==='not_main_cause','real agent error/1 refusal');
$p->beginTransaction(); $p->exec("UPDATE jobs SET status='done'");
noop_expect(westy_repair_no_action($p,$w)==='not_main_cause','done/1 also records the refusal');
$p->rollBack();
foreach (["UPDATE westy_repair_attempts SET reason='authority_or_ownership_changed'","UPDATE jobs SET status='expired'","UPDATE jobs SET exit_code=-2","UPDATE jobs SET exit_code=-3","UPDATE jobs SET exit_code=2","UPDATE jobs SET status='done',exit_code=2","UPDATE jobs SET exit_code=NULL","UPDATE jobs SET exit_code=0","UPDATE jobs SET finished_at=NULL","UPDATE jobs SET payload='changed'",
    "UPDATE westy_repair_attempts SET prestate_state='missing'","UPDATE westy_repair_attempts SET prestate_sha256='wrong'",
    "UPDATE westy_repair_attempts SET state='observing'","UPDATE westy_repair_attempts SET rollback_state='pending'",
    "UPDATE westy_repair_attempts SET rollback_job_id=9","UPDATE repair_executions SET session_id='99'",
    "UPDATE agents SET tenant_id='2'","UPDATE agents SET agent_version='1.26.8'"] as $change) {
    $p->beginTransaction(); $p->exec($change);
    noop_expect(westy_repair_no_action($p,$w)===null,$change);
    $p->rollBack();
}
$p->beginTransaction();
$p->exec("UPDATE westy_repair_attempts SET state='dispatched',reason=NULL,prestate_state=NULL,prestate_json=NULL,prestate_sha256=NULL,rollback_state=NULL");
$pending=static fn()=>westy_repair_no_action_pending($p,$w,westy_repair_current_attempt($p,$w));
noop_expect($pending() && westy_repair_no_action($p,$w)===null,'only the outcome entry may wait for this receipt to be reconciled');
foreach (["UPDATE jobs SET status='expired'","UPDATE jobs SET exit_code=-2","UPDATE jobs SET output='unreadable'",
    "UPDATE repair_executions SET delivered_at=NULL","UPDATE westy_diag_sessions SET status='aborted'",
    "UPDATE westy_repair_attempts SET prestate_state='captured',prestate_json='{}',prestate_sha256='wrong'"] as $change) {
    $p->exec('SAVEPOINT before_change'); $p->exec($change);
    noop_expect(!$pending(),'ordinary terminal outcome must be logged immediately: '.$change); $p->exec('ROLLBACK TO before_change');
}
$p->rollBack();
foreach (['below_threshold','not_workstation','service_unavailable','acted'] as $reason) {
    $bytes=json_encode(array_replace($v,['reason'=>$reason]),JSON_THROW_ON_ERROR);
    $p->prepare('UPDATE westy_repair_attempts SET prestate_json=?,prestate_sha256=?')->execute([$bytes,hash('sha256',$bytes)]);
    noop_expect(westy_repair_no_action($p,$w)===($reason==='below_threshold'?$reason:null),$reason);
}
$p->prepare('UPDATE westy_repair_attempts SET prestate_json=?,prestate_sha256=?')->execute([$json,hash('sha256',$json)]);
$systemTarget=false; noop_expect(westy_repair_no_action($p,$w)===null,'no SYSTEM target');
$systemTarget=true; $adaptiveHistory=['legacy']; noop_expect(westy_repair_no_action($p,$w)===null,'legacy history');
$adaptiveHistory=['assess'];
$memory=array_column(mp_builtin_script_catalog(),null,'key')['maint_memory_helper_restart'];
$memoryHash=hash('sha256',$memory['body']);
$memoryJson='{"total_bytes":4294967296,"top_category":"listed_helper","helper":"WmiPrvSE","helper_bytes":1000,"action":"none","reason":"below_threshold"}';
tenant_query($p,"UPDATE alerts SET rule_key='mem',metric_key='mem' WHERE id=?",['3']);
tenant_query($p,"UPDATE automation_run_outcomes SET trigger_rule_key='mem',trigger_metric_key='mem' WHERE automation_run_id=?",['2']);
tenant_query($p,'UPDATE jobs SET payload=? WHERE id=?',[$memory['body'],'4']);
tenant_query($p,'UPDATE repair_executions SET script_sha256=? WHERE tenant_id=? AND job_id=?',[$memoryHash,1,4]);
tenant_query($p,'UPDATE westy_repair_attempts SET script_sha256=?,prestate_json=?,prestate_sha256=? WHERE tenant_id=? AND workflow_id=?',
    [$memoryHash,$memoryJson,hash('sha256',$memoryJson),1,'case']);
noop_expect(westy_repair_no_action($p,$w)==='below_threshold','delivered memory helper is checked against its own fields and bytes');
noop_expect(westy_repair_no_action($p,array_replace($w,['tenant_id'=>2]))===null,'other tenant cannot use the saved receipt');
tenant_query($p,"UPDATE alerts SET rule_key='baseline:mem' WHERE id=?",['3']);
tenant_query($p,"UPDATE automation_run_outcomes SET trigger_rule_key='baseline:mem' WHERE automation_run_id=?",['2']);
noop_expect(westy_repair_no_action($p,$w)==='below_threshold' && westy_repair_helper_failure_sentence('baseline:mem',
    westy_repair_current_attempt($p,$w))==='No memory helper was changed.','baseline refusal retains its diagnosis evidence and sentence');
echo "Verified helper no-action predicate passed.\n";
