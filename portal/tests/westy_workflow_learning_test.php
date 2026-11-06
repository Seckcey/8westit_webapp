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
CREATE TABLE westy_diag_sessions(id INTEGER,tenant_id INTEGER,agent_id INTEGER,workflow_key TEXT,status TEXT,problem TEXT,report TEXT,created_at TEXT,closed_at TEXT);
CREATE TABLE westy_diag_probes(id INTEGER,session_id INTEGER,seq INTEGER,hypothesis TEXT,explanation TEXT,script_sha256 TEXT,decision TEXT,class TEXT,job_id INTEGER,result_excerpt TEXT,script TEXT);
CREATE TABLE jobs(id INTEGER,agent_id INTEGER,status TEXT,exit_code INTEGER,finished_at TEXT,output TEXT);
CREATE TABLE repair_executions(tenant_id INTEGER,agent_id INTEGER,client_id INTEGER,customer_id TEXT,session_id INTEGER,job_id INTEGER);
CREATE TABLE westy_repair_attempts(workflow_id TEXT,tenant_id INTEGER,automation_run_id INTEGER,script_sha256 TEXT,state TEXT,reason TEXT,verified_at TEXT,created_at TEXT);
CREATE TABLE automation_runs(id INTEGER,agent_id INTEGER,job_id INTEGER);
CREATE TABLE westy_hardware_issues(tenant_id INTEGER,workflow_id TEXT,constraint_code TEXT,decision_code TEXT,decision_basis TEXT,decision_reason TEXT,updated_at TEXT);
INSERT INTO clients VALUES(1,1,'customer-a'),(2,1,'customer-b'),(3,2,'customer-a');
INSERT INTO agents VALUES(1,1,1,0),(2,1,2,0),(3,2,3,0),(4,1,1,1);
INSERT INTO alerts VALUES(1,1,'svc_running:Spooler'),(2,2,'svc_running:Spooler'),(3,3,'svc_running:Spooler'),(4,1,'svc_running:Other'),(5,4,'svc_running:Spooler');
INSERT INTO westy_diag_sessions VALUES(1,1,1,'current','active','Spooler service stopped and print queue stuck',NULL,CURRENT_TIMESTAMP,NULL);
INSERT INTO westy_alert_workflows VALUES('current',1,'customer-a',1,1,1,'working',NULL,CURRENT_TIMESTAMP);");
$current=['id'=>'current','tenant_id'=>1];
$add=static function(string $id,array $changes=[],array $execution=[]) use($pdo):int {
    static $session=10;$session++;
    $r=array_replace(['id'=>$id,'tenant_id'=>1,'customer_id'=>'customer-a','agent_id'=>1,'alert_id'=>1,
        'session_id'=>$session,'remote_state'=>'resolved','pending_payload'=>null,'updated_at'=>gmdate('Y-m-d H:i:s')],$changes);
    $pdo->prepare('INSERT INTO westy_alert_workflows VALUES(?,?,?,?,?,?,?,?,?)')->execute(array_values($r));
    $pdo->prepare('INSERT INTO westy_diag_sessions VALUES(?,?,?,?,?,?,?,?,?)')->execute([$session,$r['tenant_id'],$r['agent_id'],$id,'done',
        'Spooler service stopped and print queue stuck','Spooler was stopped; restart and a fresh service query showed Running. Recovery still depends on monitoring.',
        $r['updated_at'],$r['updated_at']]);
    $e=array_replace(['status'=>'done','exit'=>0,'decision'=>'auto','output'=>'OS: Windows 11; memory: 16 GB; Spooler state: Running.'],$execution);
    $pdo->prepare('INSERT INTO westy_diag_probes VALUES(?,?,1,?,?,?,?,?,?,?,?)')->execute([$session,$session,'Spooler may be stopped',
        'Restart only the Spooler service, then observe whether printing recovers',str_repeat('a',64),$e['decision'],'mutating',$session,$e['output'],'RAW SCRIPT MUST NOT ENTER CASE KNOWLEDGE']);
    $pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?)')->execute([$session,$r['agent_id'],$e['status'],$e['exit'],$r['updated_at'],$e['output']]);
    return $session;
};
$good=$add('good');
$failed=$add('failed',['remote_state'=>'needs_human'],['status'=>'error','exit'=>5,'output'=>'Service could not start: dependency unavailable.']);
$pending=$add('unacknowledged',['pending_payload'=>'pending']);
$add('foreign-tenant',['tenant_id'=>2,'agent_id'=>3,'alert_id'=>3]);
$add('foreign-customer',['customer_id'=>'customer-b','agent_id'=>2,'alert_id'=>2]);
$add('wrong-rule',['alert_id'=>4]);
$add('old',['updated_at'=>gmdate('Y-m-d H:i:s',time()-31*86400)]);
$add('archived',['agent_id'=>4,'alert_id'=>5]);
$checks=0;
function learn_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$history=static fn():string=>json_encode([$pdo->query('SELECT * FROM westy_diag_sessions')->fetchAll(),$pdo->query('SELECT * FROM westy_diag_probes')->fetchAll(),$pdo->query('SELECT * FROM jobs')->fetchAll()]);
$before=$history();
$cases=westy_workflow_lessons($pdo,$current);$byId=array_column($cases,null,'workflow_key');
learn_check(count($cases)===3,'only current-customer same-rule recent cases are retrieved');
learn_check($byId['good']['outcome']==='recovery_verified','accepted monitoring recovery is distinguished from report prose');
learn_check($byId['failed']['outcome']==='execution_failed'&&$byId['failed']['steps'][0]['exit_code']===5,'failed commands retain their actual negative outcome');
learn_check($byId['unacknowledged']['outcome']==='recovery_unverified','unacknowledged closure cannot become learned success');
learn_check(str_contains($byId['good']['steps'][0]['observed_result'],'Windows 11')&&str_contains($byId['good']['steps'][0]['attempted_action_intent'],'Spooler'),
    'durable technical environment findings and attempted action intent reach later reasoning');
learn_check(str_contains($byId['good']['reported_cause_and_findings'],'Spooler was stopped')&&str_contains($byId['good']['cause_evidence_limit'],'not independently verified'),
    'prior causal reasoning is useful but explicitly not promoted to proof');
learn_check($history()===$before&&!str_contains(json_encode($cases),'RAW SCRIPT'),'case extraction preserves durable history and never includes raw scripts');
learn_check($cases===westy_workflow_lessons($pdo,$current),'case knowledge and digests are reproducible from persisted evidence');
$pdo->exec("INSERT INTO jobs VALUES(200,1,'done',0,CURRENT_TIMESTAMP,'Approved automation completed, but service is still stopped.');
    INSERT INTO automation_runs VALUES(200,1,200);
    INSERT INTO westy_repair_attempts VALUES('good',1,200,'historical-script-hash','failed','alert_still_open',NULL,CURRENT_TIMESTAMP)");
$legacyRepair=array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['good'];
learn_check($legacyRepair['outcome']==='repair_not_verified'&&str_contains($legacyRepair['automation_repairs'][0]['observed_result'],'still stopped'),
    'earlier automation repair failures remain useful negative knowledge and cannot hide behind a resolved label');
$pdo->exec("UPDATE jobs SET status='expired',exit_code=NULL WHERE id=200");
learn_check(array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['good']['outcome']==='execution_inconclusive',
    'legacy repair uncertainty is retained separately from failed or successful execution');
$pdo->exec("DELETE FROM westy_repair_attempts;DELETE FROM automation_runs;DELETE FROM jobs WHERE id=200");
$pdo->exec("UPDATE westy_diag_sessions SET closed_at='2999-01-01 00:00:00' WHERE id=$good");
learn_check(!isset(array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['good']),'future-dated history is not offered as observed knowledge');
$pdo->prepare('UPDATE westy_diag_sessions SET closed_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s'),$good]);
$pdo->exec("UPDATE jobs SET status='expired',exit_code=NULL WHERE id=$good");
$unknown=array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['good'];
learn_check($unknown['outcome']==='execution_inconclusive'&&!$unknown['verification']['accepted_monitoring_recovery'],'unknown execution cannot inherit success from a report or resolved label');
$pdo->exec("UPDATE jobs SET status='done',exit_code=0 WHERE id=$good");
$pdo->exec("UPDATE jobs SET finished_at=NULL WHERE id=$good");
learn_check(array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['good']['outcome']==='execution_inconclusive',
    'a completion label without its recorded finish cannot become verified recovery');
$pdo->prepare('UPDATE jobs SET finished_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s'),$good]);
$pdo->exec("UPDATE westy_diag_probes SET decision='denied' WHERE session_id=$good");
$denied=array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['good'];
learn_check($denied['steps'][0]['execution']==='not_executed'&&$denied['steps'][0]['observed_result']===''&&$denied['outcome']!=='recovery_verified','denial is never rewritten into an action or a successful lesson');
$pdo->exec("UPDATE westy_diag_probes SET decision='auto' WHERE session_id=$good");
$pdo->exec("INSERT INTO westy_hardware_issues VALUES(1,'failed','memory_capacity','component_upgrade','technician_assessment','Measured sustained memory pressure; upgrade RAM, no software workaround.',CURRENT_TIMESTAMP)");
$hardware=array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['failed'];
learn_check($hardware['outcome']==='hardware_upgrade_required'&&$hardware['hardware_findings'][0]['required_fix']==='component_upgrade'
    &&!$hardware['verification']['accepted_monitoring_recovery'],'hardware knowledge preserves the upgrade fix without pretending it has occurred');
$redactionFixture="password=example-password\n{\"api_key\":\"example-api-key\"}\nBearer fictional-bearer\nhttps://example.test/private?token=fictional-query\nalice@example.test 10.20.30.40\nC:\\Users\\Alice\\Private\\file.txt\nSpooler state: Running";
$pdo->prepare('UPDATE westy_diag_probes SET result_excerpt=? WHERE session_id=?')->execute([$redactionFixture,$good]);
$redacted=json_encode(westy_workflow_lessons($pdo,$current));
foreach(['example-password','example-api-key','fictional-bearer','fictional-query','alice@example.test','10.20.30.40','Alice','file.txt'] as $value)
    learn_check(!str_contains($redacted,$value),'redaction excludes '.$value);
learn_check(str_contains($redacted,'Spooler state: Running'),'redaction retains useful technical observations');
learn_check(!str_contains(westy_case_text('{"access_token":"example-access"}'),'example-access')
    &&!str_contains(westy_case_text("```powershell\nRAW SCRIPT\n```"),'RAW SCRIPT'),'JSON credentials and fenced scripts stay out of recall');
learn_check(mb_check_encoding(westy_case_text(str_repeat('é',1000),301),'UTF-8')&&strlen(westy_case_text(str_repeat('é',1000),301))<=301,'bounded Unicode projection is valid UTF-8');
$tenant=2;learn_check(westy_workflow_lessons($pdo,$current)===[],'caller tenant cannot retrieve another tenant workflow');$tenant=1;
$pdo->exec('UPDATE agents SET client_id=2 WHERE id=1');
learn_check(westy_workflow_lessons($pdo,$current)===[],'a moved computer cannot carry former customer history');
$pdo->exec('UPDATE agents SET client_id=1 WHERE id=1');
$pdo->exec("UPDATE westy_diag_sessions SET problem='Unrelated display resolution colors' WHERE id<>1");
$pdo->exec("INSERT INTO westy_diag_sessions VALUES(900,1,1,NULL,'active','Spooler service stopped and print queue stuck',NULL,CURRENT_TIMESTAMP,NULL)");
$standalone=['id'=>900,'tenant_id'=>1,'agent_id'=>1];
$prior=$add('standalone');
$pdo->exec("DELETE FROM westy_alert_workflows WHERE id='standalone';UPDATE westy_diag_sessions SET workflow_key=NULL WHERE id=$prior");
learn_check(westy_case_lessons($pdo,$standalone)===[],'a standalone case without immutable customer provenance is not borrowed from current ownership');
$pdo->prepare('INSERT INTO repair_executions VALUES(1,1,1,?,?,?)')->execute(['customer-a',$prior,$prior]);
$recall=westy_case_recall($pdo,$standalone);
learn_check(count($recall['cases'])===1&&$recall['cases'][0]['case_id']==='diagnostic:'.$prior,'a second similar standalone problem retrieves the durable previous case');
learn_check($recall['cases'][0]['outcome']==='recovery_unverified','successful standalone command/report alone does not claim symptom recovery');
learn_check(str_contains($recall['context'],'Spooler')&&str_contains($recall['context'],'fresh diagnosis')&&str_contains($recall['context'],'never replay'),
    'later reasoning receives semantic knowledge plus applicability and no-blind-replay instructions');
$pdo->exec("UPDATE repair_executions SET job_id=999999 WHERE session_id=$prior");
learn_check(westy_case_lessons($pdo,$standalone)===[],'an unrelated receipt cannot provide customer provenance for a case');
$pdo->exec("UPDATE repair_executions SET job_id=$prior WHERE session_id=$prior");
$pdo->exec("UPDATE repair_executions SET customer_id='former-customer' WHERE session_id=$prior");
learn_check(westy_case_lessons($pdo,$standalone)===[],'a reparented customer cannot inherit old standalone memory from the same client id');
$pdo->exec("UPDATE repair_executions SET customer_id='customer-a',client_id=2 WHERE session_id=$prior");
learn_check(westy_case_lessons($pdo,$standalone)===[],'same-customer historical receipt under another client is excluded');
learn_check(westy_case_similarity('Spooler print queue stopped','Print queue stopped Spooler')===1.0
    &&westy_case_similarity('Spooler print queue stopped','Disk capacity below threshold')===0.0,'similarity uses useful overlap instead of a generic troubleshooting word');
$long=$add('long');
$pdo->exec("UPDATE jobs SET status='error',exit_code=5 WHERE id=$long");
for($seq=2;$seq<=18;$seq++){
    $job=10000+$seq;
    $pdo->prepare('INSERT INTO jobs VALUES(?,1,\'done\',0,CURRENT_TIMESTAMP,?)')->execute([$job,'Fresh verification step '.$seq]);
    $pdo->prepare('INSERT INTO westy_diag_probes VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$job,$long,$seq,'Observe current state','Verify the current symptom',str_repeat('b',64),'auto','read_only',$job,'Fresh verification step '.$seq,'synthetic check']);
}
$tail=array_column(westy_workflow_lessons($pdo,$current),null,'workflow_key')['long'];
learn_check(count($tail['steps'])===16&&$tail['steps'][15]['sequence']===18&&$tail['omitted_earlier_steps']===2,
    'bounded recall retains the latest repair and verification after update prerequisites');
learn_check($tail['outcome']==='execution_failed'&&!$tail['verification']['accepted_monitoring_recovery'],
    'a failed early prerequisite outside the displayed tail cannot become a verified lesson');
$pdo->exec('DROP TABLE jobs');
learn_check(str_contains(westy_workflow_learning_context($pdo,$current),'unavailable'),'missing history is explicit and never fabricates results');
echo "PASS $checks workflow learning checks.\n";
