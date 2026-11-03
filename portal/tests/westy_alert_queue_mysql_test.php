<?php
/** Real queue/driver/dispatcher/lease transactions. Only presence, AI and Safeharbor are synthetic. */
declare(strict_types=1);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
$p->exec('ALTER TABLE automation_approval_decisions ADD note TEXT NULL,ADD decided_by INT NULL,ADD decided_at DATETIME NULL');
$p->exec("ALTER TABLE agents ADD hostname VARCHAR(255) DEFAULT 'Fixture computer',ADD display_name VARCHAR(255) DEFAULT '',ADD heartbeat_secs INT DEFAULT 60,ADD os_version VARCHAR(80) DEFAULT '',ADD last_user VARCHAR(80) DEFAULT ''");
$p->exec('DROP TABLE westy_diag_probes');
$sql=file_get_contents(__DIR__.'/../db/migrations/2026-09-02_westy_diagnostics.sql');
preg_match('/CREATE TABLE IF NOT EXISTS westy_diag_probes \([\s\S]*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',$sql,$definition);
$p->exec($definition[0]);
require_once __DIR__.'/sql_file.php';
check(!westy_queue_installed($p),'all three absent tables preserve legacy behavior with queue off');
mp_test_execute_sql_file($p,mp_test_migration('2026-10-02_westy_alert_queue.sql'));
check((int)$p->query('SELECT (SELECT COUNT(*) FROM westy_alert_queues)+(SELECT COUNT(*) FROM westy_alert_queue_items)+(SELECT COUNT(*) FROM westy_queue_approvals)')->fetchColumn()===0,'queue migration creates empty tables without application rows');
check(westy_queue_installed($p),'actual additive queue schema is detected');
$p->exec('RENAME TABLE westy_alert_queues TO hidden_queue');
check(denied(static fn()=>westy_queue_installed(db())),'missing first table with feature off cannot downgrade remaining queue fences');
$p->exec('RENAME TABLE hidden_queue TO westy_alert_queues');
$p->exec("INSERT INTO users VALUES (2,1,1,'admin','auto'),(3,2,1,'admin','auto')");
$p->prepare('INSERT INTO clients VALUES (2,1,?)')->execute(['33333333-3333-4333-8333-333333333333']);
$p->exec("INSERT INTO agents (id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence) VALUES
 (3,1,1,'Windows 11','[\"powershell_jobs\"]','1.24.0',UTC_TIMESTAMP(),'online'),
 (4,1,1,'Windows 11','[\"powershell_jobs\"]','1.24.0','2026-01-01 00:00:00','offline'),
 (5,1,2,'Windows 11','[\"powershell_jobs\"]','1.24.0',UTC_TIMESTAMP(),'online')");
$p->exec("ALTER TABLE clients ADD name VARCHAR(255) NOT NULL DEFAULT 'Synthetic client'");
if(!is_dir($root.'/resources'))mkdir($root.'/resources',0700,true);
copy(__DIR__.'/../resources/repair_reconciliation_20260917.json',$root.'/resources/repair_reconciliation_20260917.json');

function queue_reset(): void {
    global $p,$remote;
    foreach(['westy_queue_approvals','westy_alert_queue_items','westy_alert_queues','repair_observations','westy_repair_attempts','repair_executions','westy_diag_probes','westy_alert_workflows','westy_diag_sessions','automation_run_outcomes','automation_runs','jobs','alert_state'] as $table) $p->exec('DELETE FROM '.$table);
    $p->exec('DELETE FROM alerts WHERE id>1');
    $p->exec("UPDATE alerts SET status='open',resolved_at=NULL WHERE id=1");
    $p->exec("UPDATE users SET is_active=1,westy_permission='auto' WHERE tenant_id=1");
    $p->exec('UPDATE agents SET client_id=1,tenant_id=1,is_archived=0 WHERE id=3');
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id IN (1,3,5)');
    $GLOBALS['CONFIG']['westy_queue']=['enabled'=>true];
    $GLOBALS['CONFIG']['repair_execution']=['enabled'=>true,'scope'=>'internal_pilot'];
    $GLOBALS['CONFIG']['westy_repairs']=['enabled'=>false];
    $GLOBALS['CONFIG']['westy_workflow']['agent_ids']=[1,3,4];
    $GLOBALS['queue_online']=true; $remote='working';
    unset($GLOBALS['queue_presence_hook'],$GLOBALS['queue_provider_hook']);
    $p->exec("INSERT INTO alerts (id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES
      (100,3,'disk_free_gb:E:','disk_free_gb','E:','critical','open',UTC_TIMESTAMP(),'E: needs review'),
      (101,4,'disk_free_gb:E:','disk_free_gb','E:','critical','open',UTC_TIMESTAMP(),'Offline example'),
      (102,5,'disk_free_gb:E:','disk_free_gb','E:','critical','open',UTC_TIMESTAMP(),'Setup example'),
      (103,3,'cpu','cpu','','warning','open',UTC_TIMESTAMP(),'Second eligible alert')");
}
function queue_item(array $q): array { return tenant_query(db(),'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? ORDER BY position LIMIT 1',[1,$q['id']])->fetch(); }
function queue_probe(array $q,string $script): array {
    $i=queue_item($q); $sid=(int)$i['session_id'];
    $probe=westy_diag_probe_add(db(),$sid,westy_diag_probe_count(db(),$sid)+1,'Synthetic hypothesis','Synthetic rationale',$script,'unknown','pending');
    westy_diag_session_set_open(db(),1,$sid,'awaiting_approval');
    return westy_queue_propose(db(),$i,'probe',(int)$probe['id'],$script,'Synthetic rationale');
}
function queue_start_one(): array {
    $q=westy_queue_start(db(),1,[100],westy_workflow_uuid()); westy_queue_tick(db()); return $q;
}
function queue_finish_job(int $job): void { db()->prepare("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP(),output='Synthetic successful result' WHERE id=?")->execute([$job]); }
if(defined('WESTY_POLICY_TEST_BOOTSTRAP'))return;

queue_reset();
$retireSid=westy_diag_session_create($p,1,1,3,'Synthetic exhausted claim','auto');
westy_workflow_attach($p,$retireSid,westy_workflow_alert($p,100));
$p->prepare("UPDATE westy_alert_workflows SET attempts=10,last_error='handoff_needs_operator' WHERE session_id=?")->execute([$retireSid]);
$retireW=westy_workflow_for_session($p,$retireSid);$retireHash=hash('sha256',$retireW['pending_payload']);$absenceCalls=0;
$absent=static function(string $raw) use(&$absenceCalls,$retireW):array {
    $absenceCalls++;$request=json_decode($raw,true);
    check($request['action']==='status' && $request['workflow_key']===$retireW['id'] && $request['expected_version']===0,'retirement queries the exact workflow without sending its old claim');
    return ['ok'=>false,'error'=>'workflow_not_found'];
};
check(denied(static fn()=>westy_workflow_retire_unclaimed(db(),$retireSid,3,$retireW['id'],$retireHash,'fixture',$absent)),'another tenant administrator cannot retire the session');
check(denied(static fn()=>westy_workflow_retire_unclaimed(db(),$retireSid,1,$retireW['id'],str_repeat('0',64),'fixture',$absent)),'changed original request refuses retirement');
check(denied(static fn()=>westy_workflow_retire_unclaimed(db(),$retireSid,1,$retireW['id'],$retireHash,'fixture',static fn()=>['ok'=>false,'error'=>'handoff_http_503'])),'transport failure is not evidence of remote absence');
check(westy_diag_session_get($p,1,$retireSid)['status']==='active','failed absence check changes no session state');
$probe=westy_diag_probe_add($p,$retireSid,1,'Synthetic','Synthetic','Get-Process','read_only','pending');
check(denied(static fn()=>westy_workflow_retire_unclaimed(db(),$retireSid,1,$retireW['id'],$retireHash,'fixture',$absent)),'even an unexecuted proposed command requires separate reconciliation');
$p->prepare('DELETE FROM westy_diag_probes WHERE id=?')->execute([$probe['id']]);
$retired=westy_workflow_retire_unclaimed($p,$retireSid,1,$retireW['id'],$retireHash,'fixture',$absent);
check(westy_workflow_operator_retired($retired) && $retired['pending_payload']===$retireW['pending_payload']
    && $retired['remote_state']==='unclaimed' && (int)$retired['remote_version']===0 && (int)$retired['attempts']===10,'retirement preserves original payload attempts and remote facts');
check(westy_diag_session_get($p,1,$retireSid)['status']==='aborted' && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'retirement closes only the local session and creates no job');
check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE action='westy_workflow_retire'")->fetchColumn()===1,'retirement records one attributable operator audit');
westy_queue_assert_no_sessions($p);
check(true,'verified retired handoff no longer blocks a new queue');
westy_workflow_retire_unclaimed($p,$retireSid,1,$retireW['id'],$retireHash,'fixture',$absent);
check($absenceCalls===1,'retirement retry does not contact Safeharbor or rewrite evidence');
westy_workflow_hold($p,$retireSid);
check(westy_workflow_operator_retired(westy_workflow_for_session($p,$retireSid)),'routine hold cannot erase operator retirement');
$replayed=false;westy_workflow_deliver($p,$retireSid,static function()use(&$replayed):array{$replayed=true;return [];});
check(!$replayed && !westy_workflow_can_work($p,$retireSid),'retired original claim cannot replay or authorize a command');
$p->prepare('UPDATE westy_alert_workflows SET pending_payload=CONCAT(pending_payload,?) WHERE session_id=?')->execute([' ',$retireSid]);
check(denied(static fn()=>westy_queue_assert_no_sessions(db())),'modified retired evidence restores the queue fence');


/* Exact historical reset: existing queue history stays evidence, same alert may start anew. */
queue_reset();
mp_test_execute_sql_file($p,mp_test_migration('2026-08-27_westy_failure_outbox.sql'));
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$GLOBALS['CONFIG']['westy_workflow']['tenant_slugs']=['8west'];
$oldQueue=queue_start_one();$oldItem=queue_item($oldQueue);$oldSid=(int)$oldItem['session_id'];
$p->prepare('UPDATE westy_alert_workflows SET attempts=10 WHERE session_id=?')->execute([$oldSid]);
westy_diag_session_close($p,1,$oldSid,'error',null);
westy_queue_finish_item($p,$oldItem,'needs_human','needs_human');westy_queue_tick($p);
$original=westy_workflow_for_session($p,$oldSid);
$originalSession=westy_diag_session_get($p,1,$oldSid);
$originalItem=queue_item($oldQueue);
$body='{"fixture":"old provider failure"}';$event=westy_workflow_uuid();
$p->prepare('INSERT INTO westy_failure_outbox (tenant_id,event_id,payload_json,payload_sha256,next_attempt_at) VALUES (1,?,?,?,UTC_TIMESTAMP())')->execute([$event,$body,hash('sha256',$body)]);
$failureId=(int)$p->lastInsertId();
mp_test_execute_sql_file($p,mp_test_migration('2026-07-28_svc_outbox.sql'));
$p->exec('ALTER TABLE svc_outbox ADD tenant_id INT UNSIGNED NOT NULL, MODIFY last_error VARCHAR(255) NULL DEFAULT NULL');
$p->exec("INSERT INTO svc_outbox (tenant_id,alert_id,event,payload_json,next_attempt_at) VALUES (1,100,'opened','{}',UTC_TIMESTAMP())");
$svcId=(int)$p->lastInsertId();
$plan=westy_reset_plan($p,1,[$oldSid],[$failureId],'01a1488a-276e-7842-82d8-82fd83d4264e:01a19ef9-e444-7bc3-ac62-9e5576506b9e',false,[$svcId],$svcId);$planHash=westy_reset_hash($plan);
$receipt=['schema'=>'westy-ticket-reset-safeharbor-v1','event'=>'WESTY-TICKET-RESET-20261102','tenant_id'=>1,'tenant_slug'=>'8west','actor_user_id'=>1,'actor_role'=>'owner',
    'authorization_ref'=>'01a1488a-276e-7842-82d8-82fd83d4264e:01a19ef9-e444-7bc3-ac62-9e5576506b9e','run_key'=>str_repeat('a',32),'captured_at_utc'=>gmdate('c'),'completed'=>true,'protected_invariants_match'=>true,
    'deleted_ticket_ids'=>array_values(array_diff(range(142,3095),[146, 205, 206, 208, 209, 392, 423, 424, 433, 434, 614, 618, 768, 769, 781, 787, 788, 796, 800, 802, 811, 812, 814, 819, 821])),'deleted_count'=>2929,'retained_ticket_ids'=>[141,433,434,614,618,768,769,781,787,788,796,800,802,811,812,814,819,821],
    'scope'=>'safeharbor_ticket_delete','stage'=>'ticket_delete_verified_intake_held','stock_delete_done'=>true,
    'scope_choice_ref'=>'01a19f05-27b8-74a0-8990-0049455c3545',
    'deleted_ids_sha256'=>'ff47076a38d14d92dc0e209a82f91079c4aec420d128a2b2126c80b4cc04b492',
    'retained_ids_sha256'=>'ababa2791bf29aeb0c2bfb9c79030dadde95df4748da0807827b7e6a6e90b09e','retained_count'=>18,
    'db_audit'=>['tenant_id'=>1,'run_key'=>str_repeat('a',32),'actor_matches'=>true,'approved_ids_equal_audit_ids'=>true,'approved_ids_remaining'=>0,'protected_ids_in_audit'=>0],
    'execution'=>['unresolved_unknown_outcomes'=>0],'window'=>['SH_intake_state'=>'held_for_MP_reset'],
    'old_six'=>[['workflow_key'=>$original['id'],'session_id'=>$oldSid,'pending_sha256_mp_attested'=>hash('sha256',$original['pending_payload']),
        'original_event_key'=>json_decode($original['pending_payload'],true)['event_key'],'old_ticket_id'=>268,
        'workflow_rows_after'=>0,'original_receipt_rows_after'=>0,'old_ticket_rows_after'=>0,'evidence_kind'=>'synthetic_post_deletion_db_snapshot','captured_at_utc'=>gmdate('c')]]];
$receiptRaw=json_encode($receipt,JSON_THROW_ON_ERROR);$receiptHash=hash('sha256',$receiptRaw);
$apply=static fn()=>westy_reset_apply($p,$plan,$planHash,$receiptRaw,$receiptHash);
check(westy_workflow_for_session($p,$oldSid)===$original && queue_item($oldQueue)===$originalItem,'preview changes no workflow or queue history');
check(denied(static fn()=>westy_reset_plan($p,3,[$oldSid],[],'01a1488a-276e-7842-82d8-82fd83d4264e:01a19ef9-e444-7bc3-ac62-9e5576506b9e')),'other tenant admin cannot preview reset');
check(denied(static fn()=>westy_reset_apply($p,$plan,str_repeat('0',64),$receiptRaw,$receiptHash)),'wrong manifest hash refuses reset');
check(denied(static fn()=>westy_reset_apply($p,$plan,$planHash,$receiptRaw,str_repeat('0',64))),'wrong receipt hash refuses reset');
$badReceipt=json_encode(array_replace($receipt,['completed'=>false]));
check(denied(static fn()=>westy_reset_apply($p,$plan,$planHash,$badReceipt,hash('sha256',$badReceipt))),'preflight receipt cannot authorize completed reset');
$bad=$plan;$bad['tenant_id']=2;
check(denied(static fn()=>westy_reset_apply($p,$bad,westy_reset_hash($bad),$receiptRaw,$receiptHash)),'wrong manifest tenant refuses reset');
$p->prepare("UPDATE westy_diag_sessions SET status='active' WHERE id=?")->execute([$oldSid]);
check(denied($apply),'in-flight selected session refuses reset');
$p->prepare("UPDATE westy_diag_sessions SET status='error' WHERE id=?")->execute([$oldSid]);
$p->prepare("UPDATE westy_alert_queue_items SET status='active' WHERE id=?")->execute([$oldItem['id']]);
check(denied($apply),'in-flight selected queue item refuses reset');
$p->prepare("UPDATE westy_alert_queue_items SET status='needs_human' WHERE id=?")->execute([$oldItem['id']]);
$probe=westy_diag_probe_add($p,$oldSid,1,'Synthetic','Synthetic','Get-Process','read_only','pending');
check(denied($apply),'command evidence is retained rather than deleted to make reset eligible');
$p->prepare('DELETE FROM westy_diag_probes WHERE id=?')->execute([$probe['id']]);
$p->prepare('UPDATE westy_alert_workflows SET pending_payload=CONCAT(pending_payload,?) WHERE id=?')->execute([' ',$original['id']]);
check(denied($apply),'changed pending bytes refuse reviewed reset');
$p->prepare('UPDATE westy_alert_workflows SET pending_payload=? WHERE id=?')->execute([$original['pending_payload'],$original['id']]);
$other->query("SELECT GET_LOCK('westy:1:queue',0)");
check(denied($apply),'another queue owner excludes operator apply');
$other->query("SELECT RELEASE_LOCK('westy:1:queue')");
$badReceipt=json_encode(array_replace($receipt,['deleted_ticket_ids'=>[],'deleted_count'=>0]));
check(denied(static fn()=>westy_reset_apply($p,$plan,$planHash,$badReceipt,hash('sha256',$badReceipt))),'self-consistent empty receipt cannot authorize approved ticket reset');
$beforeAudit=(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$p->exec("CREATE TRIGGER reset_audit_failure BEFORE INSERT ON audit_log FOR EACH ROW BEGIN IF NEW.action='westy_ticket_reset' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END");
$auditFailure=false;try{$apply();}catch(PDOException $e){$auditFailure=$e->getCode()==='45000';}
check($auditFailure,'failed header rolls archive chunks and mutation back together');
$p->exec('DROP TRIGGER reset_audit_failure');
check((int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===$beforeAudit && westy_workflow_for_session($p,$oldSid)===$original,'failed reset preserves workflow and audit history exactly');
$p->exec("INSERT INTO jobs (id,agent_id,status,picked_at) VALUES (4446,5,'running',UTC_TIMESTAMP())");
$unknown=$p->query('SELECT * FROM jobs WHERE id=4446')->fetch();
foreach(['workflow_rows_after'=>1,'pending_sha256_mp_attested'=>str_repeat('0',64),'old_ticket_id'=>141,'original_event_key'=>westy_workflow_uuid()] as $field=>$value){
    $badReceipt=$receipt;$badReceipt['old_six'][0][$field]=$value;$badRaw=json_encode($badReceipt);
    check(denied(static fn()=>westy_reset_apply($p,$plan,$planHash,$badRaw,hash('sha256',$badRaw))),'changed exact receipt target refuses reset: '.$field);
}
$p->exec("CREATE TRIGGER reset_late_failure BEFORE UPDATE ON svc_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic late failure'");
$lateFailure=false;try{$apply();}catch(PDOException $e){$lateFailure=$e->getCode()==='45000';}
$p->exec('DROP TRIGGER reset_late_failure');
check($lateFailure && westy_workflow_for_session($p,$oldSid)===$original && (int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===$beforeAudit,'late failure rolls ledger deletion outbox retirement and entire archive back');
$p->exec("CREATE TRIGGER reset_corrupt_chunk BEFORE INSERT ON audit_log FOR EACH ROW BEGIN IF NEW.action='westy_ticket_reset_data' THEN SET NEW.detail=LEFT(NEW.detail,100); END IF; END");
check(denied($apply),'archive readback refuses truncated durable chunk before deletion');
$p->exec('DROP TRIGGER reset_corrupt_chunk');
check(westy_workflow_for_session($p,$oldSid)===$original && (int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===$beforeAudit,'corrupt archive rollback retains original workflow and prior audit');
$result=$apply();check($result['applied']===true,'exact completed receipt resets terminal queued claim');
$archive=westy_reset_archive_read($p,$planHash);
check(westy_reset_json($archive['data']['workflows'][0])===westy_reset_json($original),'archive round trip preserves every original workflow field and exact pending bytes');
check(westy_diag_session_get($p,1,$oldSid)===$originalSession && queue_item($oldQueue)===$originalItem,'session status times report key and queue evidence remain unchanged');
check($p->query('SELECT * FROM jobs WHERE id=4446')->fetch()===$unknown,'unrelated UNKNOWN job remains byte-identical and does not deny reset');
$failure=$p->query('SELECT * FROM westy_failure_outbox WHERE id='.$failureId)->fetch();
check($failure['payload_json']===$body && $failure['event_id']===$event && (int)$failure['attempts']===0 && $failure['dead_lettered_at']!==null && $failure['last_error']==='operator_ticket_reset','old failure retirement preserves bytes identity attempts and marks truthful no-replay disposition');
check((int)$p->query("SELECT MAX(CHAR_LENGTH(detail)) FROM audit_log WHERE action IN ('westy_ticket_reset','westy_ticket_reset_data')")->fetchColumn()<=512,'all archived audit fragments fit real512 storage');
$count=(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
check($apply()['already_applied']===true && (int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===$count,'exact repeated reset is zero-write and never duplicates evidence');
check(denied(static fn()=>westy_workflow_for_session($p,$oldSid)),'old session retains missing-workflow guard instead of legacy fallback');
$sent=false;westy_workflow_deliver($p,$oldSid,static function()use(&$sent){$sent=true;return [];});
check(!$sent,'old pending claim cannot be resent after ledger reset');
require_once $root.'/lib/svc_notify.php';
$service=$p->query('SELECT * FROM svc_outbox WHERE id='.$svcId)->fetch();
check($service['last_error']==='operator_ticket_reset' && (int)$service['attempts']===0 && $service['delivered_at']===null,'svc retirement preserves actual attempts and delivery facts');
$sentSvc=0;svc_dispatch_due($p,10,static function()use(&$sentSvc){$sentSvc++;return true;});
check($sentSvc===0,'marked old service event never enters due dispatch');
$p->exec("INSERT INTO svc_outbox (tenant_id,alert_id,event,payload_json,next_attempt_at) VALUES (1,100,'resolved','{}',UTC_TIMESTAMP()),(1,100,'resolved','{}',UTC_TIMESTAMP())");
$newSvc=(int)$p->lastInsertId();
svc_dispatch_due($p,10,static function()use(&$sentSvc,$p,$newSvc){$sentSvc++;$p->exec("UPDATE svc_outbox SET last_error='operator_ticket_reset' WHERE id=".($newSvc+1));return true;});
check($sentSvc===1,'fresh same-alert event delivers while locked recheck excludes a newly retired already-selected event');
check($apply()['already_applied']===true && $p->query('SELECT delivered_at FROM svc_outbox WHERE id='.$newSvc)->fetchColumn()!==null,'reset replay preserves newer delivered event beyond exact cutoff');
$newQueue=queue_start_one();$newItem=queue_item($newQueue);
check((int)$newItem['session_id']!==$oldSid && westy_workflow_for_session($p,(int)$newItem['session_id'])['id']!==$original['id'],'same old active alert starts a new session and workflow with new identities');
check($apply()['already_applied']===true && westy_workflow_for_session($p,(int)$newItem['session_id'])!==null,'retry cannot delete successor workflow for same alert');
$p->exec("UPDATE tenants SET slug='test' WHERE id=1");$GLOBALS['CONFIG']['westy_workflow']['tenant_slugs']=['test'];

queue_reset();
$key=westy_workflow_uuid(); $q=westy_queue_start($p,1,[101,102,100,103],$key);
check(westy_queue_start($p,1,[101,102,100,103],$key)['id']===$q['id'],'duplicate Start reconciles the same durable queue');
check(denied(static fn()=>westy_queue_start(db(),1,[100],$key)),'same idempotency key cannot change its selection');
check(denied(static fn()=>westy_queue_start(db(),1,[100],westy_workflow_uuid())),'another Start cannot overlap active batch');
westy_queue_tick($p); westy_queue_tick($p); westy_queue_tick($p);
$items=westy_queue_snapshot($p,westy_queue_get($p,$q['id']))['items'];
check(array_column($items,'status')===['deferred','deferred','active','pending'],'mixed offline/setup/E: selection advances in exact selected order');
check($items[0]['reason']==='device_offline' && $items[1]['reason']==='client_not_enabled','honest per-item reasons survive browser departure');
check(westy_repair_recipe('disk_free_gb:E:')===null,'E: never selects C: cleanup or a different symptom repair');
check(repair_execution_required($p,3),'queue claim fences a non-pilot device without widening global scope');
check(denied(static fn()=>westy_queue_assert_start_free(db())),'active batch blocks single-alert/policy admission');

foreach (['pause','stop','skip','rebind','archive','move','sponsor'] as $race) {
    queue_reset(); $q=westy_queue_start($p,1,[100],westy_workflow_uuid()); $i=queue_item($q);
    $GLOBALS['queue_presence_hook']=static function () use($other,$q,$i,$race): void {
        if (in_array($race,['pause','stop','skip'],true)) westy_queue_control($other,$q['id'],2,'admin',$race,(int)$i['id']);
        if ($race==='rebind') $other->exec('UPDATE agents SET client_id=2 WHERE id=3');
        if ($race==='archive') $other->exec('UPDATE agents SET is_archived=1 WHERE id=3');
        if ($race==='move') $other->exec('UPDATE agents SET tenant_id=2 WHERE id=3');
        if ($race==='sponsor') $other->exec('UPDATE users SET is_active=0 WHERE id=1');
    };
    westy_queue_tick($p);
    check((int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn()===0,"$race during readiness prevents stale session and Safeharbor claim");
    if ($race==='skip') check(queue_item($q)['status']==='skipped','a stale readiness result preserves the newer Skip decision');
}

queue_reset();
$p->exec("INSERT INTO westy_diag_sessions (tenant_id,user_id,agent_id,status) VALUES (1,1,3,'active')");
check(denied(static fn()=>westy_queue_start(db(),1,[100],westy_workflow_uuid())),'existing active session refuses batch admission');
$p->exec("UPDATE westy_diag_sessions SET status='done'");
$old=mp_job_insert($p,3,1,'powershell','synthetic pre-pilot command');
$p->exec("UPDATE jobs SET status='expired',picked_at=UTC_TIMESTAMP() WHERE id=$old");
$q=westy_queue_start($p,1,[100],westy_workflow_uuid()); westy_queue_tick($p);
check(queue_item($q)['reason']==='device_busy','unknown delivered legacy command defers non-pilot queue item');

queue_reset(); $q=queue_start_one();
$script='Write-Output "synthetic outside reviewed catalog"';
$a=queue_probe($q,$script); $i=queue_item($q);
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'unknown script only creates an exact approval card');
check(denied(static fn()=>westy_queue_decide(db(),$q['id'],1,'admin',(int)$a['id'],str_repeat('0',64),true)),'changed approval hash refuses');
$GLOBALS['queue_online']=false;
check(denied(static fn()=>westy_queue_decide(db(),$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true)),'offline approval refuses');
$p->exec("UPDATE westy_queue_approvals SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND");
westy_queue_decide($p,$q['id'],2,'admin',(int)$a['id'],$a['script_sha256'],false);
check($p->query('SELECT status FROM westy_queue_approvals')->fetchColumn()==='denied','admin may safely decline an expired offline action');
check((int)$p->query("SELECT user_id FROM audit_log WHERE action='westy_queue' ORDER BY id DESC LIMIT 1")->fetchColumn()===2,'audit names the acting administrator, not the sponsor');

queue_reset(); $q=queue_start_one(); $a=queue_probe($q,$script); $i=queue_item($q);
westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true);
check(denied(static fn()=>westy_queue_decide(db(),$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true)),'approval cannot be replayed');
westy_queue_approval_step($p,$i);
$job=(int)$p->query('SELECT job_id FROM westy_queue_approvals')->fetchColumn();
check($job>0 && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'approval consumption and durable original job commit together');
check($p->query('SELECT status FROM westy_queue_approvals')->fetchColumn()==='consumed','single-use approval is tied to one canonical job');
westy_queue_approval_step($p,$i);
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'uncertain retry does not mint a duplicate job');
$other->beginTransaction(); $other->query('SELECT COUNT(*) FROM westy_alert_queues')->fetchColumn();
westy_queue_control($p,$q['id'],1,'admin','pause');
check(!westy_queue_session_can_dispatch($other,(int)$i['session_id']),'old repeatable-read snapshot cannot hide Pause at delivery'); $other->rollBack();
$p->beginTransaction(); check(!repair_execution_claim($p,$job,3),'paused queue refuses delivery of previously reserved command'); $p->commit();

queue_reset(); $q=queue_start_one(); $a=queue_probe($q,$script); $i=queue_item($q);
westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true); westy_queue_approval_step($p,$i);
$job=(int)$p->query('SELECT job_id FROM westy_queue_approvals')->fetchColumn();
$p->beginTransaction(); check(repair_execution_claim($p,$job,3),'fresh exact approval reaches existing delivery fence once'); $p->commit();
westy_queue_control($p,$q['id'],1,'admin','stop');
$p->exec("UPDATE jobs SET status='expired',picked_at=UTC_TIMESTAMP() WHERE id=$job");
$p->exec("UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 DAY");
westy_queue_tick($p);
check(westy_queue_get($p,$q['id'])['status']==='stopping' && westy_queue_active($p)!==null,'Stop retains delivered unknown ownership despite elapsed lease');
check(denied(static fn()=>mp_job_insert(db(),3,1,'cmd','takeover')),'delivered uncertainty still blocks manual successor');
queue_finish_job($job); westy_queue_tick($p); westy_queue_tick($p);
check(westy_queue_get($p,$q['id'])['status']==='stopped','confirmed delivered result allows honest stop and releases only batch reservation');

foreach (['permission','identity','policy','ticket','expiry'] as $change) {
    queue_reset(); $q=queue_start_one(); $a=queue_probe($q,$script); $i=queue_item($q);
    westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true); westy_queue_approval_step($p,$i);
    $job=(int)$p->query('SELECT job_id FROM westy_queue_approvals')->fetchColumn();
    if ($change==='permission') $p->exec('UPDATE users SET is_active=0 WHERE id=1');
    if ($change==='identity') $p->exec('UPDATE agents SET client_id=2 WHERE id=3');
    if ($change==='policy') $GLOBALS['CONFIG']['westy_workflow']['agent_ids']=[1,4];
    if ($change==='ticket') $remote='human_owned';
    if ($change==='expiry') $p->exec('UPDATE westy_queue_approvals SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND');
    $p->beginTransaction(); check(!repair_execution_claim($p,$job,3),"$change change after approval refuses delivery"); $p->commit();
}

queue_reset(); $GLOBALS['CONFIG']['repair_execution']['scope']='all'; $GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
$q=westy_queue_start($p,1,[1],westy_workflow_uuid()); westy_queue_tick($p); $i=queue_item($q);
$s=westy_diag_session_get($p,1,(int)$i['session_id']);
check(westy_repair_step($p,$s),'existing automatic recipe controller yields to queue review');
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0 && $p->query('SELECT kind FROM westy_queue_approvals')->fetchColumn()==='recipe','preapproved Spooler recipe still needs this queue action approval');
$a=$p->query('SELECT * FROM westy_queue_approvals')->fetch();
westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true);
westy_queue_approval_step($p,$i);
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1 && (int)$p->query('SELECT COUNT(*) FROM westy_repair_attempts')->fetchColumn()===1,'approved recipe uses the original guarded dispatcher and repair observation ledger');

foreach (['pause','stop'] as $control) {
    queue_reset(); $q=queue_start_one(); $i=queue_item($q);
    $GLOBALS['queue_provider_hook']=static function()use($other,$q,$control):void {westy_queue_control($other,$q['id'],2,'admin',$control);};
    $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Synthetic','explanation'=>'Synthetic','probe_script'=>westy_workflow_checks()['storage'],'done'=>false,'report'=>null]];
    diag_advance($p,1,1,westy_diag_session_get($p,1,(int)$i['session_id']),diag_load_agent($p,1,3),null);
    check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0 && (int)$p->query('SELECT COUNT(*) FROM westy_diag_probes')->fetchColumn()===0,"$control preempts delayed provider result without commands or stale proposals");
}

queue_reset();
$q=westy_queue_start($p,1,[100,103],westy_workflow_uuid()); westy_queue_tick($p);
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Read the disk measurements','explanation'=>'Read-only storage evidence','probe_script'=>westy_workflow_checks()['storage'],'done'=>false,'report'=>null]];
westy_queue_tick($p); $i=queue_item($q); $sid=(int)$i['session_id'];
$job=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
check($job>0 && (int)$p->query('SELECT COUNT(*) FROM westy_queue_approvals')->fetchColumn()===0,'normal queue tick runs an exact reviewed check without human approval');
$p->beginTransaction(); check(repair_execution_claim($p,$job,3),'automatic reviewed check uses the same durable delivery claim'); $p->commit();
queue_finish_job($job);
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'','explanation'=>'','probe_script'=>null,'done'=>true,'report'=>'Measurements collected; monitoring must confirm recovery.']];
westy_queue_tick($p);
check(queue_item($q)['status']==='active' && (int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn()===1,'a report and successful command cannot advance to the next alert');
$p->exec("INSERT INTO alert_state (agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES (3,'disk_free_gb:C:','none',100,UTC_TIMESTAMP())");
westy_queue_tick($p); check(queue_item($q)['status']==='active','C: monitoring cannot verify the E: incident');
// Place a strictly ordered synthetic job/monitoring timeline in the past; no wall-clock sleep.
$p->exec("UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE id=$sid");
$p->exec("UPDATE jobs SET finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=$job");
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND WHERE id=100");
$p->exec("INSERT INTO alert_state (agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES (3,'disk_free_gb:E:','none',10,UTC_TIMESTAMP()-INTERVAL 1 HOUR)");
westy_queue_tick($p); check(queue_item($q)['status']==='active','stale original-drive monitoring cannot advance the queue');
$p->exec("UPDATE alert_state SET last_eval_at=UTC_TIMESTAMP()-INTERVAL 10 SECOND WHERE rule_key='disk_free_gb:E:'");
westy_queue_tick($p); check(queue_item($q)['status']==='verified','fresh E: recovery plus successful original job verifies the first item');
$remote='working'; westy_queue_tick($p);
check((int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn()===2,'only after first-item verification does the second session start');
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Read CPU evidence','explanation'=>'Reviewed check','probe_script'=>westy_workflow_checks()['storage'],'done'=>false,'report'=>null]];
westy_queue_tick($p);
$second=tenant_query($p,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND position=2',[1,$q['id']])->fetch();
$secondJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
check($second['status']==='active' && $secondJob>$job,'second alert starts its own reviewed check');
$p->beginTransaction(); check(repair_execution_claim($p,$secondJob,3),'second command is delivered through its own durable fence'); $p->commit();
queue_finish_job($secondJob);
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'','explanation'=>'','probe_script'=>null,'done'=>true,'report'=>'Second report awaits fresh monitoring.']];
westy_queue_tick($p);
check(westy_queue_get($p,$q['id'])['status']==='running','second report alone does not complete the queue');
$p->exec("UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE id=".(int)$second['session_id']);
$p->exec("UPDATE jobs SET finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=$secondJob");
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND WHERE id=103");
$p->exec("INSERT INTO alert_state (agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES (3,'cpu','none',10,UTC_TIMESTAMP()-INTERVAL 10 SECOND)");
westy_queue_tick($p); westy_queue_tick($p);
check(westy_queue_get($p,$q['id'])['status']==='completed' && array_column(westy_queue_snapshot($p,westy_queue_get($p,$q['id']))['items'],'status')===['verified','verified'],'two actual alert workflows verify in order and complete the finite queue');
tenant_unbind(); tenant_bind(2);
check(westy_queue_get($p,$q['id'])===null,'another tenant cannot read the queue');
tenant_unbind(); tenant_bind(1);
$p->exec("INSERT INTO users VALUES (4,1,1,'tech','auto')");
check(denied(static fn()=>westy_queue_assert_owner(db(),westy_queue_get(db(),$q['id']),4,'tech')),'another non-admin technician cannot control the sponsor queue');

// Release rehearsal against an independently extracted, pinned previous runtime. Never a production path.
$oldSource=getenv('MP_QUEUE_ROLLBACK_SOURCE');
if ($oldSource) {
    $legacy=$root.'/rollback';mkdir($legacy.'/lib',0700,true);mkdir($legacy.'/config',0700,true);mkdir($legacy.'/resources',0700,true);
    foreach(glob($oldSource.'/lib/*.php') as $file) copy($file,$legacy.'/lib/'.basename($file));
    copy($oldSource.'/resources/repair_reconciliation_20260917.json',$legacy.'/resources/repair_reconciliation_20260917.json');
    $oldConfig=$GLOBALS['CONFIG'];
    foreach(['westy_queue','westy_workflow','westy_repairs','repair_execution','ai'] as $gate) $oldConfig[$gate]['enabled']=false;
    file_put_contents($legacy.'/config/config.php','<?php return '.var_export($oldConfig,true).';');
    file_put_contents($legacy.'/probe.php', <<<'PHP'
<?php
require __DIR__.'/lib/westy_diag_driver.php';tenant_bind(1);$pdo=db();$pdo->beginTransaction();
if(!repair_execution_required($pdo,3)) exit(11);
if(repair_execution_claim($pdo,(int)$argv[1],3)) exit(12);
try { repair_execution_assert_idle($pdo,3); $blocked=false; } catch (RuntimeException) { $blocked=true; }
$pdo->commit();
if($blocked!==($argv[2]==='delivered')) exit(13);
if(ai_enabled()||westy_workflow_enabled()||repair_execution_enabled()) exit(14);
echo 'older runtime gates and retained execution fence verified';
PHP);
    foreach(['reserved','delivered'] as $case) {
        queue_reset();$q=queue_start_one();$a=queue_probe($q,$script);$i=queue_item($q);
        westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true);westy_queue_approval_step($p,$i);
        $job=(int)$p->query('SELECT job_id FROM westy_queue_approvals')->fetchColumn();
        if($case==='delivered'){$p->beginTransaction();check(repair_execution_claim($p,$job,3),'rollback fixture delivers exactly once before shutdown');$p->commit();}
        $proc=proc_open([PHP_BINARY,$legacy.'/probe.php',(string)$job,$case],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($proc);
        check($rc===0 && $err==='',"pinned previous runtime refuses $case job and retains uncertainty: $rc $err");
        check((int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items')->fetchColumn()===1 && (int)$p->query('SELECT COUNT(*) FROM westy_queue_approvals')->fetchColumn()===1,'rollback retains queue/approval evidence');
    }
}

echo "$pass queue and migration checks passed\n";
