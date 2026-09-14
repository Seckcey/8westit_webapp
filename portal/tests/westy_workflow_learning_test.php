<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/westy_workflow_learning.php';
$tenant=1;
function tenant_require(): int { global $tenant; return $tenant; }
function tenant_prepare(PDO $pdo,string $sql,?int $tid=null): PDOStatement { return $pdo->prepare($sql); }
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE westy_alert_workflows(id TEXT,tenant_id INTEGER,customer_id TEXT,agent_id INTEGER,alert_id INTEGER,session_id INTEGER,remote_state TEXT,pending_payload TEXT,updated_at TEXT);
CREATE TABLE alerts(id INTEGER,agent_id INTEGER,rule_key TEXT);
CREATE TABLE agents(id INTEGER,tenant_id INTEGER,client_id INTEGER,is_archived INTEGER);
CREATE TABLE clients(id INTEGER,tenant_id INTEGER,suite_customer_id TEXT);
CREATE TABLE westy_diag_sessions(id INTEGER,tenant_id INTEGER,agent_id INTEGER,workflow_key TEXT);
CREATE TABLE westy_diag_probes(session_id INTEGER,seq INTEGER,script_sha256 TEXT,decision TEXT,class TEXT,job_id INTEGER);
CREATE TABLE jobs(id INTEGER,agent_id INTEGER,status TEXT,exit_code INTEGER);
INSERT INTO clients VALUES(1,1,'customer-a'),(2,1,'customer-b'),(3,2,'customer-a');
INSERT INTO agents VALUES(1,1,1,0),(2,1,2,0),(3,2,3,0),(4,1,1,1);
INSERT INTO alerts VALUES(1,1,'cpu'),(2,2,'cpu'),(3,3,'cpu'),(4,1,'disk'),(5,4,'cpu');");
$current=['id'=>'current','tenant_id'=>1];
$pdo->exec("INSERT INTO westy_alert_workflows VALUES('current',1,'customer-a',1,1,1,'working',NULL,CURRENT_TIMESTAMP)");
$add=static function(string $id,array $changes=[]) use($pdo):void {
    static $session=10;
    $session++;
    $r=array_replace(['id'=>$id,'tenant_id'=>1,'customer_id'=>'customer-a','agent_id'=>1,'alert_id'=>1,
        'session_id'=>$session,'remote_state'=>'resolved','pending_payload'=>null,'updated_at'=>gmdate('Y-m-d H:i:s')],$changes);
    $pdo->prepare('INSERT INTO westy_alert_workflows VALUES(?,?,?,?,?,?,?,?,?)')->execute(array_values($r));
    $pdo->prepare('INSERT INTO westy_diag_sessions VALUES(?,?,?,?)')->execute([$session,$r['tenant_id'],$r['agent_id'],$id]);
    $pdo->prepare('INSERT INTO westy_diag_probes VALUES(?,1,?,?,?,?)')->execute([$session,str_repeat('a',64),'run','read_only',$session]);
    $pdo->prepare('INSERT INTO jobs VALUES(?,?,?,0)')->execute([$session,$r['agent_id'],'done']);
};
$add('good');
$add('failed',['remote_state'=>'needs_human']);
$add('unacknowledged',['pending_payload'=>'pending']);
$add('foreign-tenant',['tenant_id'=>2,'agent_id'=>3,'alert_id'=>3]);
$add('foreign-customer',['customer_id'=>'customer-b','agent_id'=>2,'alert_id'=>2]);
$add('wrong-rule',['alert_id'=>4]);
$add('old',['updated_at'=>gmdate('Y-m-d H:i:s',time()-31*86400)]);
$add('archived',['agent_id'=>4,'alert_id'=>5]);
$checks=0;
function learn_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$cases=westy_workflow_lessons($pdo,$current);
learn_check(count($cases)===3,'only current-customer same-rule recent cases are retrieved');
$byId=array_column($cases,null,'workflow_key');
learn_check($byId['good']['case_result']==='recovery_verified','accepted recovery is distinguished from escalation');
learn_check($byId['failed']['case_result']==='human_review_required','failed case is retained without declaring success');
learn_check($byId['unacknowledged']['case_result']==='human_review_required','unacknowledged closure cannot become learned success');
learn_check(!isset($cases[0]['script']) && !isset($cases[0]['output']) && !isset($cases[0]['report']),'no command output or ticket text crosses into lessons');
$pdo->exec("DELETE FROM westy_diag_probes WHERE session_id=(SELECT session_id FROM westy_alert_workflows WHERE id='failed')");
$byId=array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key');
learn_check($byId['failed']['decision']==='no_probe_recorded','no-action handoffs are retained as lessons');
$tenant=2;
learn_check(westy_workflow_lessons($pdo,$current)===[],'caller tenant cannot retrieve another tenant workflow');
$tenant=1;
$pdo->exec('UPDATE agents SET client_id=2 WHERE id=1');
learn_check(westy_workflow_lessons($pdo,$current)===[],'moved computers cannot carry a former customer history');
$pdo->exec('DROP TABLE jobs');
learn_check(str_contains(westy_workflow_learning_context($pdo,$current),'unavailable'),'missing history is explicit and does not fabricate results');
echo "PASS $checks workflow learning checks.\n";
