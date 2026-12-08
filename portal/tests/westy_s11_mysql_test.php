<?php
/** S11 admission, clock migration and offline notification on the existing disposable CI database. */
declare(strict_types=1);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
define('WESTY_LEGACY_INTAKE_FIXTURE',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
require_once $root.'/lib/westy_automatic_queue.php';
require_once $root.'/lib/westy_routes.php';
require_once $root.'/lib/ai_staff.php';
require_once $root.'/lib/alerts.php';
require_once $root.'/lib/patch.php';
require_once $root.'/lib/svc_triage.php';

mp_test_execute_sql_file($p,mp_test_migration('2026-10-04_westy_tenant_policies.sql'));
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
$p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
foreach(['managed_customer_outbox','managed_customer_identity_outbox'] as $table){
    $p->exec('CREATE TABLE '.$table.'(tenant_id INT,suite_customer_id CHAR(36),source_version INT,status VARCHAR(16),delivered_at DATETIME)');
    $p->exec('INSERT INTO '.$table." SELECT tenant_id,suite_customer_id,1,'active',UTC_TIMESTAMP() FROM clients");
}
$p->exec("INSERT INTO managed_customer_identity_bindings SELECT tenant_id,suite_customer_id,'fixture' FROM clients");
$reset=static function()use($p):void{
    $p->exec('DELETE FROM westy_automatic_queue_origins');
    $p->exec('DELETE FROM westy_automatic_intake');
    queue_reset();
    $p->exec("UPDATE alerts SET status='resolved'");
    unset($GLOBALS['CONFIG']['ai_staff']);
};
$alert=static function(int $id,string $rule,int $agent=3,int $age=10)use($p):void{
    [$metric,$instance]=array_pad(explode(':',$rule,2),2,'');
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
        VALUES(?,?,?,?,?,'warning','open',?,'Synthetic incident')")
        ->execute([$id,$agent,$rule,$metric,$instance,gmdate('Y-m-d H:i:s',time()-$age)]);
};
$startQueue=static function()use($p):?array{
    $mutex=diag_lock($p,'queue');
    if($mutex===null)throw new RuntimeException('Synthetic queue mutex unavailable');
    try{return westy_automatic_queue_start($p);}finally{diag_unlock($p,$mutex);}
};
$tick=static function()use($p,$startQueue):array{
    $queue=$startQueue();
    if($queue===null)return [];
    $items=$p->prepare('SELECT alert_id FROM westy_alert_queue_items WHERE tenant_id=1 AND queue_id=? ORDER BY position');
    $items->execute([$queue['id']]);
    return array_map('intval',$items->fetchAll(PDO::FETCH_COLUMN));
};
// Mint historical, finished items only. The real intake makes all new decisions and queues.
$archive=static function(PDO $conn,int $id,string $rule,int $client=1,int $age=60,bool $automatic=true)use($customer):void{
    $uuid=westy_workflow_uuid();$stamp=gmdate('Y-m-d H:i:s',time()-$age);
    $conn->prepare("INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256,status,reason,created_at)
        VALUES(?,1,1,?,?,'completed','complete',?)")->execute([$uuid,$uuid,str_repeat('0',64),$stamp]);
    $conn->prepare("INSERT INTO westy_alert_queue_items(tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,
        rule_key,device_name,alert_message,status,reason,finished_at)
        VALUES(1,?,1,?,?,?,?,?,'Synthetic computer','Synthetic alert','deferred','device_offline',?)")
        ->execute([$uuid,$id,$client===1?3:5,$client,$client===1?$customer:'33333333-3333-4333-8333-333333333333',$rule,$stamp]);
    if($automatic)$conn->prepare('INSERT INTO westy_automatic_queue_origins VALUES(1,?,1,?)')->execute([$uuid,$stamp]);
};
$reset();
$alert(901,'baseline:mem');$alert(902,'script_signal');
$p->exec("UPDATE alerts SET metric_key='mem',instance='' WHERE id=901");
$p->exec("UPDATE alerts SET metric_key='script#12',instance='' WHERE id=902");
check($tick()===[901,902],'both the baseline alert and the script signal are admitted');
westy_queue_tick($p);
$baselineItem=queue_item(westy_queue_active($p));
$baselineSession=westy_diag_session_get($p,1,(int)$baselineItem['session_id']);
$p->exec("CREATE TEMPORARY TABLE client_autonomy_policies AS SELECT 1 AS tenant_id,1 AS client_id,
    'auto' AS level_c0,'auto' AS level_c1,'auto' AS level_c2_updates,'auto' AS level_c2,'auto' AS level_c3,'auto' AS level_c4,
    1 AS revision,NULL AS stopped_at,NULL AS stopped_by,NULL AS updates_paused_at,NULL AS updates_paused_until,NULL AS updates_paused_by,
    NULL AS updates_stopped_at,NULL AS updates_stopped_by,NULL AS updated_by,'Synthetic policy' AS reason,UTC_TIMESTAMP() AS updated_at");
$limits=westy_autonomy_effective($p,$baselineSession,'C4');
check($baselineItem['rule_key']==='baseline:mem' && $limits['limits']['client']==='auto' && !array_key_exists('route',$limits['limits']) && $limits['level']==='auto',
    'the admitted baseline case retains the client Auto level');
$reset();
$alert(902,'script_signal');
$p->exec("UPDATE alerts SET metric_key='script#12',instance='' WHERE id=902");
check($tick()===[902],'admit the diagnose-only signal on its own');
westy_queue_tick($p);
$item=queue_item(westy_queue_active($p));
$limits=westy_autonomy_effective($p,westy_diag_session_get($p,1,(int)$item['session_id']),'C4');
check($item['rule_key']==='script_signal' && $limits['limits']['client']==='auto' && $limits['limits']['route']==='propose' && $limits['level']==='propose',
    'the diagnose-only route still requires approval for a change at Auto');
$p->exec('DROP TEMPORARY TABLE client_autonomy_policies');
$reset();
foreach(['A','a','B','C','D','E','F'] as $i=>$instance)$alert(1000+$i,'eventlog_error_count:'.$instance);
check($tick()===[1000,1002,1003,1004,1005],'one per device/rule and five per client including this batch');
check(westy_intake_state($p)['after_alert_id']===1006,'skipped sixth case advances cursor');

$reset();
$GLOBALS['CONFIG']['ai_staff']=['caps'=>['diagnose_only_client_day'=>100]];
for($i=0;$i<14;$i++)$archive($p,2000+$i,'eventlog_error_count:History'.$i,1+$i%2);
$alert(3000,'eventlog_error_count:Last');$alert(3001,'agent_update_stalled',5);$alert(3002,'cpu');
check($tick()===[3000,3002] && westy_intake_state($p)['after_alert_id']===3002,'sixteenth tenant case skipped, standard case still admitted');

$reset();
$archive($p,4000,'agent_update_stalled',1,86500);
$archive($p,4000,'agent_update_stalled');  // Same alert continued inside the window.
$archive($p,4100,'eventlog_error_count:Staff',1,10,false);
check(westy_automatic_route_counts($p)['tenant']===0,'old first admission and staff-selected history are excluded');
$alert(4000,'agent_update_stalled');$alert(4001,'agent_update_stalled');
$alert(4002,'eventlog_error_count:Old',3,automation_max_alert_age_min()*60+120);
check($tick()===[4000,4001] && westy_automatic_route_counts($p)['tenant']===1,'continuation costs no case and old alert cannot enter');

$reset();
$GLOBALS['CONFIG']['ai_staff']=['caps'=>['diagnose_only_device_rule_day'=>0]];
$archive($p,4500,'agent_update_stalled');$alert(4500,'agent_update_stalled');
$alert(4501,'eventlog_error_count:New');$alert(4502,'cpu');
check($tick()===[4502],'zero disables both new and continued diagnosis cases');

// The first queue was created during the original six-hour window. Its deferred item
// and the old alert are behind the scan cursor when the device comes back.
$reset();
$agedRule='agent_update_stalled';
$archive($p,4600,$agedRule,1,7200);$alert(4600,$agedRule,3,25200);
$alert(4601,$agedRule,3,25200); // no history
foreach([4602,4603,4604,4605] as $id){$archive($p,$id,$agedRule,1,7200,$id!==4602);$alert($id,$agedRule,3,25200);}
$priorSid=westy_diag_session_create($p,1,1,3,'Prior attempted session','auto');
$p->prepare('UPDATE westy_alert_queue_items SET session_id=? WHERE alert_id=4603')->execute([$priorSid]);
westy_diag_session_close($p,1,$priorSid,'aborted',null);
$p->exec("UPDATE westy_alert_queue_items SET reason='policy_restricted' WHERE alert_id=4604");
$blockedSid=westy_diag_session_create($p,1,1,3,'Historical case','auto');
mp_active_tenant_write($p,1,static fn()=>westy_workflow_attach($p,$blockedSid,westy_workflow_alert($p,4605)));
westy_diag_session_close($p,1,$blockedSid,'aborted',null);
$state=westy_intake_state($p);
westy_intake_update($p,$state['revision'],4999,true);
check($tick()===[],'intake Stop excludes over-age continuations');
$state=westy_intake_state($p);
westy_intake_update($p,$state['revision'],4999,false);
$GLOBALS['CONFIG']['ai_staff']=['caps'=>['diagnose_only_device_rule_day'=>0]];
check($tick()===[],'a zero quota also excludes the over-age continuation');
unset($GLOBALS['CONFIG']['ai_staff']);
$state=westy_intake_state($p);
westy_intake_update($p,$state['revision'],4999,false);
// Closing a diagnostic does not deliver its pending ticket claim. The only eligible
// alert is overdue and must wait for that unrelated handoff before it can start a queue.
$intakeRows=static fn()=>[westy_intake_state($p),
    tenant_query($p,'SELECT * FROM westy_alert_queues WHERE tenant_id=? ORDER BY id',[1])->fetchAll(),
    tenant_query($p,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? ORDER BY id',[1])->fetchAll(),
    tenant_query($p,'SELECT * FROM westy_automatic_queue_origins WHERE tenant_id=? ORDER BY queue_id',[1])->fetchAll(),
    tenant_query($p,"SELECT id FROM ai_actions WHERE tenant_id=? AND action='automatic_queue_start' ORDER BY id",[1])->fetchAll(PDO::FETCH_COLUMN),
    $p->query("SELECT id FROM audit_log WHERE tenant_id=1 AND action IN ('westy_queue','westy_queue_continued') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)];
$claim=westy_workflow_for_session($p,$blockedSid);
check(json_decode($claim['pending_payload'],true,flags:JSON_THROW_ON_ERROR)['action']==='claim','the closed diagnostic still has its pending ticket claim');
$before=$intakeRows();
check($startQueue()===null && !$p->inTransaction() && westy_queue_active($p)===null && $intakeRows()===$before
    && westy_workflow_for_session($p,$blockedSid)===$claim,'the pending claim refuses intake without advancing the cursor, creating work or auditing a start');
$historical=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$blockedSid));
check($historical['remote_state']==='needs_human' && $historical['pending_payload']===null,'historical ticket handoff has finished before quota admission');
$archive($p,49999,$agedRule);$alert(49999,$agedRule);
check(westy_automatic_route_counts($p)['devices'][3][$agedRule]>=1 && $tick()===[49999,4600],
    'full positive quota allows both the fresh continuation and the sole eligible overdue continuation behind the cursor');
check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND action='westy_queue_continued' AND detail LIKE '% alert=4600 % aged=1'")->fetchColumn()===1,'late admission recorded once');
check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND action='westy_queue_continued' AND detail LIKE '% alert=49999 %' AND detail NOT LIKE '% aged=1'")->fetchColumn()===1,'fresh continuation keeps its original audit detail');
$p->exec("UPDATE westy_alert_queue_items SET status='deferred',reason='device_busy',finished_at=UTC_TIMESTAMP() WHERE alert_id=4600 AND status='pending'");
$p->exec("UPDATE westy_alert_queues SET status='completed',reason='complete',active_tenant=NULL WHERE active_tenant=1");
$p->exec("UPDATE alerts SET status='resolved' WHERE id=49999");
check($tick()===[] && (int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items WHERE alert_id=4600')->fetchColumn()===2,'repeated never-started defer cannot spend a second late admission');

$reset();
$archive($p,4700,'cpu',1,7200);$alert(4700,'cpu',3,25200);
for($id=4800;$id<4855;$id++)$alert($id,'cpu');
$state=westy_intake_state($p);westy_intake_update($p,$state['revision'],4750,false);
$page=$tick();
check(count($page)===20 && in_array(4700,$page,true) && in_array(4800,$page,true)
    && westy_intake_state($p)['after_alert_id']>4750,'even a full forward page admits an overdue predecessor behind the cursor and advances the fresh scan');

$reset();
for($i=0;$i<4;$i++)$archive($p,5000+$i,'eventlog_error_count:Prior'.$i);
$alert(5100,'agent_update_stalled');$alert(5101,'cpu');
// Presence is checked once per eligible candidate in the preview. After the first choice,
// the second connection commits the fifth case before the protected pass gets its lock.
$won=false;
$GLOBALS['queue_presence_hook']=static function()use($other,$archive,&$won):void{
    $GLOBALS['queue_presence_hook']=static function()use($other,$archive,&$won):void{
        mp_active_tenant_write($other,1,static function(PDO $conn)use($archive):void{$archive($conn,5004,'eventlog_error_count:Concurrent');});
        $won=true;
    };
};
check($tick()===[5101] && $won && westy_automatic_route_counts($p)['tenant']===5,'locked re-read observes the concurrent fifth admission');
$other->beginTransaction();
try{
    $other->query('SELECT COUNT(*) FROM westy_automatic_queue_origins')->fetchColumn();
    $archive($p,5200,'eventlog_error_count:Another',2);
    $latest=mp_active_tenant_write($other,1,static fn(PDO $conn)=>westy_automatic_route_counts($conn));
    check($latest['tenant']===6,'locking count reads current admissions through an older repeatable-read snapshot');
}finally{$other->rollBack();}

// A command transaction that started before an alert was attached must still see its rule.
$alert(5300,'agent_update_stalled');
$sid=westy_diag_session_create($p,1,1,3,'Synthetic linked case','auto');
$session=westy_diag_session_get($p,1,$sid);
$other->beginTransaction();
try{
    $other->query('SELECT COUNT(*) FROM westy_alert_workflows')->fetchColumn();
    mp_active_tenant_write($p,1,static function(PDO $conn)use($sid):void{
        westy_workflow_attach($conn,$sid,westy_workflow_alert($conn,5300));
    });
    // The direct call proves the workflow was read, not that an unreadable link fell back to the ceiling.
    $seen=westy_autonomy_session_diagnose_only($other,$session);
    $result=westy_autonomy_effective($other,$session,'C4');
    check($seen && ($result['limits']['route']??null)==='propose' && !isset($result['limits']['unavailable']),
        'a new server workflow is visible inside an older command transaction');
}finally{$other->rollBack();}
$fresh=westy_diag_session_get($p,1,$sid);
check(westy_autonomy_session_diagnose_only($p,$fresh),'standalone linked session resolves its rule');
$newSid=westy_diag_session_create($p,1,1,3,'Synthetic continuation','auto');
$p->prepare('UPDATE westy_diag_sessions SET workflow_key=? WHERE id=?')->execute([$fresh['workflow_key'],$newSid]);
$p->prepare('UPDATE westy_alert_workflows SET session_id=? WHERE id=?')->execute([$newSid,$fresh['workflow_key']]);
// The replaced session still names the workflow, which the workflow reader refuses. That is an
// unreadable link, so the ceiling holds there too.
$refused=false;
try{westy_autonomy_session_diagnose_only($p,$fresh);}catch(RuntimeException){$refused=true;}
check(westy_autonomy_session_diagnose_only($p,westy_diag_session_get($p,1,$newSid)) && $refused
    && (westy_autonomy_effective($p,$fresh,'C4')['limits']['route']??null)==='propose',
    'a continuation carries the ceiling to the new session and the replaced session stays under it');

// Actual old installation -> first migrated scan -> warning -> critical -> clear.
mp_test_execute_sql_file($p,mp_test_migration('2026-07-02_phase3_patch.sql'));
// The device may send anything. Its own "since" stamps are never stored or read.
$scan=['pending'=>[['kb'=>'KB123456','title'=>'Synthetic security update','severity'=>'Critical']],'reboot_pending'=>true,
    'critical_pending_since'=>'1990-01-01 00:00:00','reboot_pending_since'=>'1990-01-01 00:00:00'];
patch_upsert_status(3,$scan);
$before=patch_status(3);
check($before!==null && !array_key_exists('reboot_pending_since',$before) && !array_key_exists('critical_pending_since',$before)
    && (int)$before['critical_count']===1,'old schema remains writable and readable');
for($i=0;$i<2;$i++)mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_patch_pending_since.sql'));
$p->exec('CREATE TABLE alert_deliveries(id BIGINT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,alert_id BIGINT,event VARCHAR(20),
    channel VARCHAR(20),target VARCHAR(255),status VARCHAR(20),last_error VARCHAR(255),next_try_at DATETIME,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,sent_at DATETIME,attempts INT DEFAULT 0) ENGINE=InnoDB');
$GLOBALS['CONFIG']['alerts']=['enabled'=>true];
$evaluate=static function(int $now)use($p):array{
    $samples=[];
    foreach(patch_age_metrics(patch_status(3),$now) as $key=>$value)$samples[]=[$key,'',$value];
    alerts_evaluate($p,3,$samples,gmdate('Y-m-d H:i:s',$now));
    $rows=$p->query("SELECT metric_key,id,severity,status FROM alerts WHERE agent_id=3
        AND metric_key IN ('win_updates_critical_pending_days','win_reboot_pending_days') ORDER BY id")->fetchAll();
    return array_column($rows,null,'metric_key');
};
patch_upsert_status(3,$scan);
$first=patch_status(3);
$start=strtotime($first['last_scan_at'].' UTC');
// Both conditions already held before the migration. Their clocks still start at this scan.
check($first['critical_pending_since']===$first['last_scan_at'] && $first['reboot_pending_since']===$first['last_scan_at'],
    'first migrated scan starts both clocks now, from the server clock');
// Next month Windows offers a different KB. The condition never cleared, so the clock keeps running.
patch_upsert_status(3,['pending'=>[['kb'=>'KB654321','title'=>'Next cumulative update','classification'=>'Security Updates']],'reboot_pending'=>true]);
$second=patch_status(3);
check($second['critical_pending_since']===$first['critical_pending_since'] && $second['reboot_pending_since']===$first['reboot_pending_since'],
    'a superseding update does not restart the clock');
$updates='win_updates_critical_pending_days';$reboot='win_reboot_pending_days';
check($evaluate($start)===[],'first migrated scan emits zero with no historical aging');
$week=$evaluate($start+7*86400);check(count($week)===1 && $week[$reboot]['severity']==='warning','restart warning at seven days');
$two=$evaluate($start+14*86400);
check($two[$updates]['severity']==='warning' && $two[$reboot]['severity']==='critical' && $two[$reboot]['id']===$week[$reboot]['id'],'warning and in-place restart escalation');
$month=$evaluate($start+30*86400);
check($month[$updates]['severity']==='critical' && $month[$updates]['id']===$two[$updates]['id'],'security updates escalate in place');
patch_upsert_status(3,['pending'=>[],'reboot_pending'=>false]);
$clear=$evaluate($start+30*86400+60);
check(count($clear)===2 && array_unique(array_column($clear,'status'))===['resolved'],'clean scan resolves both incidents');
tenant_unbind();tenant_bind(2);
try{check(patch_status(3)===null && denied(static fn()=>patch_upsert_status(3,[])),'cross-tenant device cannot be read or written');}
finally{tenant_unbind();tenant_bind(1);}

// Same-client fleet, authenticated pickup, returned realtime receipt and patch scan.
$alert(9000,'offline',3,0);$row=svc_alert_join_row($p,9000);
$opened=strtotime($row['opened_at'].' UTC');$seen=$opened-7200;
$stamp=static fn(int $time):string=>gmdate('Y-m-d H:i:s',$time);
$p->prepare('UPDATE agents SET last_seen_at=? WHERE id IN (3,4,5,2)')->execute([$stamp($seen)]);
$p->prepare('UPDATE agents SET last_seen_at=? WHERE id=1')->execute([$stamp($opened)]);
$p->exec("INSERT INTO agents(id,tenant_id,client_id,last_seen_at,is_archived) SELECT 6,tenant_id,client_id,last_seen_at,1 FROM agents WHERE id=3");
$p->prepare('UPDATE agent_patch_status SET reboot_pending=1,last_scan_at=? WHERE agent_id=3')->execute([$stamp($seen)]);
$job=static function(string $kind,string $via,string $state,int $at,?int $finished=null)use($p,$stamp):void{
    static $next=9100;
    $id=$next++;
    repair_test_seed_unknown_job($p,$id,3,'Synthetic historical delivery');
    $p->prepare('UPDATE jobs SET job_type=?,delivered_via=?,status=?,picked_at=?,finished_at=?,exit_code=? WHERE agent_id=3 AND id=?')
        ->execute([$kind,$via,$state,$stamp($at),$finished===null?null:$stamp($finished),$finished===null?null:0,$id]);
};
$job('restart','poll','done',$seen-1800,$seen-1200);
$job('patch_install','poll','queued',$seen-1);$job('patch_install','realtime','running',$seen-2);
$job('patch_install','poll','done',$seen+1,$seen+2);
$expect=[['code'=>'client_devices_offline','offline'=>2,'total'=>3],['code'=>'after_job','kind'=>'reboot'],['code'=>'reboot_was_pending']];
check(svc_triage_read($p,$row)===$expect,'device, fleet, archive, time, poll delivery, unconfirmed realtime and patch evidence');
$job('patch_install','realtime','done',$seen-120,$seen-60);$expect[1]['kind']='patch_install';
check(svc_triage_read($p,$row)===$expect,'returned realtime job is delivery evidence');
$job('linux_operation','poll','running',$seen-20);
$p->exec("UPDATE jobs SET payload='invalid' WHERE job_type='linux_operation'");
check(svc_triage_read($p,$row)===$expect,'invalid native payload cannot shadow the previous delivery');
foreach(['agent_update'=>'agent_update','reboot'=>'reboot','package_install'=>'patch_install'] as $operation=>$kind){
    $p->prepare("UPDATE jobs SET payload=? WHERE job_type='linux_operation'")->execute([
        json_encode(['schema'=>'milepost.native_job.v1','operation'=>$operation,'args'=>(object)[]])]);
    $expect[1]['kind']=$kind;
    check(svc_triage_read($p,$row)===$expect,'typed native operation '.$operation);
}
$p->exec("DELETE FROM jobs WHERE agent_id=3");$job('restart','poll','done',$seen-3601,$seen-3500);
check(array_column(svc_triage_read($p,$row),'code')===['client_devices_offline','reboot_was_pending'],'job older than sixty minutes omitted');
$p->exec('UPDATE agents SET last_seen_at=NULL WHERE id=3');
check(array_column(svc_triage_read($p,$row),'code')===['reboot_was_pending','never_checked_in'],'never seen device cannot yield a time-correlated job or fleet');
$p->prepare('UPDATE agents SET last_seen_at=? WHERE id=3')->execute([$stamp($seen)]);
// Minimal existing outbox shape in this disposable fixture. The application migration is unchanged.
$p->exec('CREATE TABLE svc_outbox(id BIGINT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,alert_id BIGINT,event VARCHAR(20),
    payload_json MEDIUMTEXT,max_attempts INT,next_attempt_at DATETIME) ENGINE=InnoDB');
$GLOBALS['CONFIG']['svc']=['enabled'=>true];
$payload=static function()use($p):array{
    $q=$p->query('SELECT payload_json FROM svc_outbox WHERE tenant_id=1 AND alert_id=9000 ORDER BY id DESC LIMIT 1');
    return json_decode((string)$q->fetchColumn(),true,flags:JSON_THROW_ON_ERROR);
};
svc_notify_alert_event($p,9000,'opened');
check($payload()['client']['customer_id']===$customer && isset($payload()['alert']['triage']),'opened payload frozen with binding and triage');
$p->exec('RENAME TABLE jobs TO fixture_hidden_jobs');
try{
    svc_notify_alert_event($p,9000,'opened');
    check((int)$p->query('SELECT COUNT(*) FROM svc_outbox')->fetchColumn()===2 && !isset($payload()['alert']['triage']),'ordinary triage failure still queues an opened event');
}finally{$p->exec('RENAME TABLE fixture_hidden_jobs TO jobs');}
svc_notify_alert_event($p,9000,'resolved');
check($payload()['event']==='resolved' && $payload()['client']['customer_id']===$customer && !isset($payload()['alert']['triage']),'resolved payload retains binding and omits triage');
echo "S11 MySQL cases passed.\n";
