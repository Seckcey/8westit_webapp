<?php
/** S3 real transactions, delivery fences, identity completeness and provider-spy accounting.
 * Runs only in the disposable, hosted no-swap tmpfs fixture used by the S0/S1 native suites.
 * External provider, endpoint output and Safeharbor are synthetic; authority is production code.
 */
declare(strict_types=1);
define('WESTY_S3_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';
require_once $root.'/lib/ai_staff.php';
require_once $root.'/lib/audit_trail.php';
$l1=(int)ai_staff_member($p,'l1_tech')['id'];$dispatcher=(int)ai_staff_member($p,'dispatcher')['id'];
$resetS3=static function()use($p,$resetS1):void{
    unset($GLOBALS['CONFIG']['ai_staff']);
    $p->exec("UPDATE ai_staff_members SET status='active',stopped_by=NULL,stopped_at=NULL,stop_reason=NULL");
    $resetS1();
    // Disposable history only. Production append-only helpers have no reset/delete surface.
    $p->exec('TRUNCATE TABLE ai_actions');$p->exec('DELETE FROM ai_spend_ledger');
    $p->exec('UPDATE ai_staff_caps SET case_micro_usd=1000000,client_month_micro_usd=20000000,tenant_day_micro_usd=10000000,device_day_actions=3,client_day_actions=10,tenant_day_actions=30');
};
$claimControl=static function(int $job,string $label)use($p):void{
    $p->beginTransaction();try{check(repair_execution_claim($p,$job,3),$label);}finally{$p->rollBack();}
};
$roleStop=static function()use($p,$l1):void{
    // Fail BEFORE the queue status changes. This leaves all earlier queue checks passing.
    $p->exec("CREATE TRIGGER s3_cancel_failure BEFORE UPDATE ON westy_alert_queues FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic post-commit queue failure'");
    try{s3_fixture_post($p,1,['action'=>'ai_staff_stop','ai_staff_id'=>$l1]);}
    finally{$p->exec('DROP TRIGGER s3_cancel_failure');}
};

// T2/T22/T23: own active signed-in POST, idempotence, CSRF and tenant scope.
$resetS3();$rosterBefore=$p->query('SELECT * FROM ai_staff_members ORDER BY id')->fetchAll();
s3_fixture_post($p,1,['action'=>'ai_staff_setup']);s3_fixture_post($p,1,['action'=>'ai_staff_setup']);
check($p->query('SELECT * FROM ai_staff_members ORDER BY id')->fetchAll()===$rosterBefore,'T2 idempotent roster preserves every existing member');
foreach(['tech','inactive','csrf','get'] as $fault){
    s3_fixture_post($p,1,['action'=>'ai_staff_setup']); // authenticated control immediately before fault
    if($fault==='tech')$p->exec("UPDATE users SET role='tech' WHERE id=1");
    if($fault==='inactive')$p->exec('UPDATE users SET is_active=0 WHERE id=1');
    if($fault==='get'){
        $GLOBALS['s1_fixture_user']=$p->query('SELECT * FROM users WHERE id=1')->fetch();$_SERVER['REQUEST_METHOD']='GET';$_POST=['action'=>'ai_staff_setup','csrf'=>'synthetic-s1-csrf'];
        check(denied(static fn()=>ai_staff_roster_ensure($p,1)),'T2 setup refuses GET');
        unset($GLOBALS['s1_fixture_user']);
    }else check(denied(static fn()=>s3_fixture_post($p,1,['action'=>'ai_staff_setup']+($fault==='csrf'?['csrf'=>'wrong']:[]))),'T2/T23 setup rejects '.$fault);
    $p->exec("UPDATE users SET role='admin',is_active=1 WHERE id=1");
}
tenant_unbind();tenant_bind(2);s3_fixture_post($p,3,['action'=>'ai_staff_setup']);$foreign=(int)ai_staff_member($p,'l1_tech')['id'];tenant_unbind();tenant_bind(1);
check((int)$p->query('SELECT COUNT(*) FROM ai_staff_members WHERE tenant_id=2')->fetchColumn()===6,'T2 other administrator gets only their own roster');
s3_fixture_post($p,1,['action'=>'ai_staff_stop','ai_staff_id'=>$dispatcher]);
check(denied(static fn()=>s3_fixture_post($p,1,['action'=>'ai_staff_stop','ai_staff_id'=>$foreign])),'T23 cross-tenant member id is refused');
check($p->query('SELECT status FROM ai_staff_members WHERE id='.$foreign)->fetchColumn()==='active','T23 foreign member unchanged');
s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$dispatcher]);
$p->exec("UPDATE users SET role='tech' WHERE id=2");
s3_fixture_post($p,2,['action'=>'ai_staff_stop','ai_staff_id'=>$dispatcher]);
check(ai_staff_member($p,'dispatcher')['status']==='stopped','T23 active technician can Stop');
s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$dispatcher]);
s3_fixture_post($p,2,['action'=>'ai_staff_stop','ai_staff_id'=>$dispatcher]);
check(denied(static fn()=>s3_fixture_post($p,2,['action'=>'ai_staff_resume','ai_staff_id'=>$dispatcher])),'T23 technician cannot Resume');
s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$dispatcher]);
foreach(['csrf','inactive'] as $fault){
    s3_fixture_post($p,2,['action'=>'ai_staff_stop','ai_staff_id'=>$dispatcher]);
    s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$dispatcher]);
    if($fault==='inactive')$p->exec('UPDATE users SET is_active=0 WHERE id=2');
    try{check(denied(static fn()=>s3_fixture_post($p,2,['action'=>'ai_staff_stop','ai_staff_id'=>$dispatcher]+($fault==='csrf'?['csrf'=>'wrong']:[]))),'T23 Stop rejects '.$fault);}
    finally{$p->exec('UPDATE users SET is_active=1 WHERE id=2');}
    check(ai_staff_member($p,'dispatcher')['status']==='active','T23 rejected Stop does not mutate role');
}
$capsPost=['action'=>'ai_staff_caps']+AI_STAFF_CAP_DEFAULTS;
foreach(['tech','csrf','negative','too_large'] as $fault){
    $eventBefore=(int)$p->query('SELECT MAX(id) FROM ai_staff_member_events')->fetchColumn();
    s3_fixture_post($p,1,$capsPost);
    check((int)$p->query("SELECT COUNT(*) FROM ai_staff_member_events WHERE id>$eventBefore AND event='caps_changed' AND actor_user_id=1")->fetchColumn()===1,'T22 caps control appends event');
    $lastAudit=$p->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 1')->fetch();
    check($lastAudit['action']==='ai_staff_caps'&&$lastAudit['actor_type']==='user'&&(int)$lastAudit['user_id']===1,'T22 caps control records the acting administrator');
    $bad=$capsPost;if($fault==='csrf')$bad['csrf']='wrong';if($fault==='negative')$bad['case_micro_usd']=-1;if($fault==='too_large')$bad['device_day_actions']=10001;
    check(denied(static fn()=>s3_fixture_post($p,$fault==='tech'?2:1,$bad)),'T22 rejects '.$fault);
}

// T3 REQUIRED: twin job demonstrates delivery, then only L1 status changes on a fresh case.
$resetS3();$q=$startS1();[$twin]=$issueS1($q,false);check($claimClassic($twin),'T3 distinct twin delivers');
$resetS3();$q=$startS1();[$job,$s]=$issueS1($q,false);$claimControl($job,'T3 same-state final positive control');
$roleStop();
check(ai_staff_member($p,'l1_tech')['status']==='stopped'&&westy_queue_get($p,$q['id'])['status']==='running','T3/T7 role Stop committed while queue remains running');
$unrefused($job,'T3 no earlier cancellation pre-refused this receipt');
$p->beginTransaction();check(westy_stop_fence($p,$s)==='role_stopped','T3 exact role fence reason');$p->rollBack();
check(!$claimClassic($job),'T3 actual claim refuses after role Stop');
$r=$p->query('SELECT * FROM repair_executions WHERE job_id='.$job)->fetch();
check($r['refused_at']!==null&&$r['delivered_at']===null&&$p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='expired','T3 refused with no delivery');
check(westy_queue_get($p,$q['id'])['status']==='running','T3 assertion is isolated from the queue Stop fence');
westy_queue_tick($p);check(in_array(westy_queue_get($p,$q['id'])['status'],['stopping','stopped'],true),'T7 next tick retries durable Stop');
s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$l1]);
check(westy_intake_state($p)['stopped']&&westy_automatic_queue_start($p)===null,'T7 role Resume does not restart intake');

// T4 unrelated role Stops cannot retroactively deny L1's in-flight delivery.
$resetS3();$q=$startS1();[$job]=$issueS1($q,false);$claimControl($job,'T4 before unrelated stops');
$p->exec("UPDATE ai_staff_members SET status='stopped' WHERE tenant_id=1 AND role_key<>'l1_tech'");
check($claimClassic($job),'T4 five other stopped roles leave in-flight L1 delivery active');
foreach(['dispatcher','l1_tech'] as $role){
    $resetS3();check(westy_automatic_queue_start($p)!==null,'T5 '.$role.' active intake control');
    $resetS3();$p->prepare("UPDATE ai_staff_members SET status='stopped' WHERE tenant_id=1 AND role_key=?")->execute([$role]);
    check(westy_automatic_queue_start($p)===null&&(int)$p->query('SELECT COUNT(*) FROM westy_alert_queues')->fetchColumn()===0,'T5 '.$role.' stops intake before any queue');
}

foreach([null,$foreign] as $stamp){
    $resetS3();$q=$startS1();[$job]=$issueS1($q,false);$claimControl($job,'T8 valid stamp control');
    $p->prepare('UPDATE repair_executions SET ai_staff_id=? WHERE job_id=?')->execute([$stamp,$job]);
    check(!$claimClassic($job),'T8 missing or foreign receipt stamp refuses actual claim');
    check($p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.$job)->fetchColumn()===null,'T8 no bytes delivered');
}

// T8b native reserve and start. Queue state, review fingerprint and receipt are otherwise valid.
$resetS3();$q=$startS1();[$job,$s,$probe]=$issueS1($q);
$native=endpoint_shell_alert_for_job($p,3,$job);
$p->beginTransaction();
try{
    $p->prepare('DELETE FROM endpoint_shell_actions WHERE action_id=?')->execute([$native['action_id']]);
    check(endpoint_terminal_alert_reserve($p,3,$job,westy_workflow_checks()['storage'],['probe_id'=>$probe['id'],'session_id'=>$s['id']]),'T8b native reserve positive control');
}finally{$p->rollBack();}
$claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
$p->beginTransaction();try{endpoint_shell_alert_start($p,endpoint_shell_alert_for_job($p,3,$job,true));check(true,'T8b native start positive control');}finally{$p->rollBack();}
$roleStop();$p->beginTransaction();$reason=null;
try{endpoint_terminal_alert_reserve($p,3,$job,westy_workflow_checks()['storage'],['probe_id'=>$probe['id'],'session_id'=>$s['id']]);}catch(DesktopRefused $e){$reason=$e->reason;}finally{$p->rollBack();}
check($reason==='westy_stopped','T8b direct native reserve sees L1 Stop');
check(denied(static fn()=>$system(3,'terminal_start',$identity($claim)+['approved'=>false])),'T8b actual native start refuses L1 Stop');
check($p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.$job)->fetchColumn()===null,'T8b no native delivery');

foreach(['queued','claimed','lease','legacy_stop','frame'] as $phase){
    $resetS3();$q=$startS1();[$job,$session]=$issueS1($q);$native=endpoint_shell_alert_for_job($p,3,$job);
    if($phase!=='queued')$owner=$identity($system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']);
    if(in_array($phase,['lease','legacy_stop','frame'],true))$system(3,'terminal_start',$owner+['approved'=>false]);
    if($phase==='frame')$system(3,'terminal_progress',$owner+['progress'=>$owner+['state'=>'running','sequence'=>0,'input_sequence'=>0,
        'exit_code'=>null,'stdout'=>'','stderr'=>'','duration_ms'=>0,'truncated'=>false]]);
    if($phase==='legacy_stop')$system(3,'terminal_stop',$owner);
    else{
        $deadline=$phase==='claimed'?'claimed_at':'expires_at';
        tenant_query($p,"UPDATE endpoint_shell_actions SET $deadline=UTC_TIMESTAMP()-INTERVAL 21 SECOND WHERE tenant_id=? AND action_id=?",[1,$native['action_id']]);
        endpoint_shell_prune($p,1,20);
    }
    $history=tenant_query($p,"SELECT phase,outcome FROM ai_actions WHERE tenant_id=? AND job_id=? AND action='execution' ORDER BY id",[1,$job])->fetchAll(PDO::FETCH_KEY_PAIR);
    check(($history['settled']??null)===($phase==='frame'?'unknown':'not_started')&&!array_key_exists('refused',$history)
        &&array_key_exists('delivered',$history)===in_array($phase,['lease','legacy_stop','frame'],true),'immutable delivery and truthful settlement for '.$phase);
    check(endpoint_shell_alert_for_job($p,3,$job)['state']===($phase==='frame'?'unknown':'cancelled'),'native disposition for '.$phase);
    check(repair_execution_not_started($p,3,$job)===($phase!=='frame'),'a bound settlement releases only actual no-start work for '.$phase);
    if($phase==='frame'){
        $sid=(int)$session['id'];$w=westy_workflow_for_session($p,$sid);
        tenant_query($p,'UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE tenant_id=? AND agent_id=? AND id=?',[1,3,$sid]);
        tenant_query($p,'UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE tenant_id=? AND agent_id=? AND job_id=?',[1,3,$job]);
        tenant_query($p,"UPDATE alerts a JOIN westy_alert_workflows w ON w.alert_id=a.id AND w.agent_id=a.agent_id
            SET a.opened_at=UTC_TIMESTAMP()-INTERVAL 3 MINUTE,a.status='resolved',a.resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND
            WHERE w.tenant_id=? AND w.session_id=? AND w.agent_id=?",[1,$sid,3]);
        tenant_query($p,"INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at)
            SELECT w.agent_id,a.rule_key,'none',10,UTC_TIMESTAMP()-INTERVAL 10 SECOND FROM westy_alert_workflows w
            JOIN alerts a ON a.id=w.alert_id AND a.agent_id=w.agent_id WHERE w.tenant_id=? AND w.session_id=? AND w.agent_id=?",[1,$sid,3]);
        $sent=[];
        $GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$sent):?array{
            $q=json_decode($body,true,32,JSON_THROW_ON_ERROR);if($q['action']==='escalate')$sent[]=$q;return null;
        };
        $queueLock=diag_lock($p,'queue');check($queueLock!==null,'the UNKNOWN handoff obtains the ordinary queue mutex');
        try{westy_queue_tick($p);}
        finally{diag_unlock($p,$queueLock);unset($GLOBALS['queue_handoff_receiver']);}
        $native=endpoint_shell_alert_for_job($p,3,$job);
        $class=tenant_query($p,"SELECT action_class FROM ai_actions WHERE tenant_id=? AND agent_id=? AND job_id=? AND phase='delivered' AND action='execution'",[1,3,$job])->fetchColumn();
        $closed=tenant_query($p,"SELECT COUNT(*) FROM westy_diag_sessions s JOIN audit_log l ON l.tenant_id=s.tenant_id AND l.agent_id=s.agent_id
            WHERE s.tenant_id=? AND s.agent_id=? AND s.id=? AND l.action='westy_session_closed' AND l.detail=?",
            [1,3,$sid,'session='.$sid.' cause=escalation:execution_unknown'])->fetchColumn();
        check($class==='C0'&&$native['state']==='unknown'&&$native['terminal_progress_json']!==null&&westy_diag_session_get($p,1,$sid)['status']==='error'
            &&(int)$closed===1&&queue_item($q)['reason']==='execution_unknown'&&count($sent)===1&&$sent[0]['workflow_key']===$w['id']
            &&str_contains($sent[0]['summary'],'UNKNOWN')&&str_contains($sent[0]['summary'],(string)$job)
            &&!str_contains($sent[0]['summary'],'Close the ticket')&&$sent[0]['job_id']===null,
            'fresh monitoring after a framed C0 UNKNOWN keeps the detailed uncertain handoff and the original device evidence');
    }
    if(!in_array($phase,['claimed','lease','legacy_stop'],true))continue;
    $sid=(int)$session['id'];$uid=(int)$session['user_id'];
    if($phase==='lease'){
        $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['decision'=>'refuse','reason'=>'Synthetic review refusal.']];
        $GLOBALS['queue_provider_hook']=static function():void{
            $GLOBALS['queue_handoff_receiver']=static fn()=>['ok'=>false,'error'=>'handoff_http_503'];
        };
        try{$message=diag_poll_step($p,1,$uid,$session,true);}
        finally{unset($GLOBALS['queue_handoff_receiver'],$GLOBALS['queue_provider_hook']);}
        check($message==='Task authority changed during review. No command was sent.'&&westy_diag_session_get($p,1,$sid)['status']==='active',
            'loss of ownership confirmation during retry review leaves the original case open');
    }
    $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['decision'=>'ordinary','reason'=>'Fresh review of the exact synthetic check.']];
    if($phase==='legacy_stop')$roleStop();
    $retryChecks=[];
    if($phase==='lease')$GLOBALS['queue_provider_hook']=static function()use($p,&$retryChecks):void{
        // From the independent review through reservation, every ownership send sees this connection.
        $GLOBALS['queue_handoff_receiver']=static function(string $body)use($p,&$retryChecks):?array{
            $retryChecks[]=json_decode($body,true,32,JSON_THROW_ON_ERROR)['action'];
            if($p->inTransaction())throw new LogicException('Retry made a Safeharbor send under the tenant lock');
            return null;
        };
    };
    try{if($phase==='claimed')westy_queue_tick($p);else diag_poll_step($p,1,$uid,$session,true);}
    finally{unset($GLOBALS['queue_handoff_receiver'],$GLOBALS['queue_provider_hook']);}
    if($phase==='lease')check($retryChecks===['status'],'retry freshly verifies ownership once after review and reuses it through the locked reservation');
    $jobs=tenant_query($p,'SELECT r.job_id,j.payload FROM repair_executions r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
        WHERE r.tenant_id=? AND r.session_id=? ORDER BY r.generation',[1,$sid])->fetchAll(PDO::FETCH_KEY_PAIR);
    if($phase==='legacy_stop'){check(count($jobs)===1,'a role Stop following no-start prevents the retry');continue;}
    check(count($jobs)===2&&count(array_unique($jobs))===1,'one new reservation uses exactly the reviewed command after '.$phase);
    $retryJob=(int)array_key_last($jobs);$retryNative=endpoint_shell_alert_for_job($p,3,$retryJob);
    tenant_query($p,'UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE tenant_id=? AND action_id=?',[1,$retryNative['action_id']]);
    endpoint_shell_prune($p,1,20);diag_poll_step($p,1,$uid,$session,true);
    check(westy_diag_probe_count($p,$sid,true)===0,'two never-started deliveries consume zero probe attempts');
    check(tenant_query($p,"SELECT COUNT(*) FROM westy_diag_sessions s JOIN audit_log l ON l.agent_id=s.agent_id AND l.tenant_id=s.tenant_id
        WHERE s.tenant_id=? AND s.agent_id=? AND s.id=? AND l.action='westy_session_closed' AND l.detail=?",
        [1,3,$sid,'session='.$sid.' cause=escalation:start_failed'])->fetchColumn()==1
        &&westy_diag_session_get($p,1,$sid)['status']==='error','second silence closes the case once with start_failed');
    $closed=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid));
    check($closed['remote_state']==='needs_human'&&$closed['pending_payload']===null,'second silence completes an escalation on the same ticket');
}
// T9 REQUIRED. All setup/approvals happen BEFORE the captured range. One automatic case creates
// every stamped table: native read-only check, then the existing reviewed signatures recipe.
$resetS3();
foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='sec_defender_update_sigs')$defender=$entry;
$p->prepare('INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level,review_required,catalog_key,catalog_revision,catalog_imported_at) VALUES(2,1,?,?,?,?,?,?,0,?,?,UTC_TIMESTAMP())')
    ->execute([$defender['name'],$defender['description'],$defender['language'],$defender['language'],$defender['body'],$defender['risk_level'],$defender['key'],mp_catalog_revision($defender)]);
$p->exec("INSERT INTO automations VALUES(2,1,'Synthetic signatures',2,1,'device',3,'av_signature_age_days:Microsoft Defender Antivirus','critical',720,1)");
$profile=self_healing_v2_profile_bind(2,mp_catalog_self_heal_profile('sec_defender_update_sigs'),'av_signature_age_days:Microsoft Defender Antivirus');
$p->beginTransaction();self_healing_v2_policy_save($p,2,$profile['policy']);$p->commit();approve('script',2);approve('automation',2);
$p->exec("UPDATE alerts SET status='resolved';INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES(2000,3,'av_signature_age_days:Microsoft Defender Antivirus','av_signature_age_days','Microsoft Defender Antivirus','critical','open',UTC_TIMESTAMP(),'Synthetic stale signatures')");
$p->exec("INSERT INTO policies VALUES(2,1,'{\"thresholds\":{\"av_signature_age_days:Microsoft Defender Antivirus\":{\"critical\":7,\"op\":\"gt\",\"clear_min\":3}}}')");
$p->exec("INSERT INTO policy_assignments VALUES(2,1,2,'device',3,100,1)");
$identityTables=['westy_alert_workflows'=>'id','westy_diag_sessions'=>'id','repair_executions'=>'generation','westy_repair_attempts'=>'workflow_id','automation_runs'=>'id','jobs'=>'id','endpoint_shell_actions'=>'action_id'];
$beforeIds=[];foreach($identityTables as $table=>$key)$beforeIds[$table]=$p->query('SELECT '.$key.' FROM '.$table)->fetchAll(PDO::FETCH_COLUMN);
$auditStart=(int)$p->query('SELECT COALESCE(MAX(id),0) FROM audit_log')->fetchColumn();
$q=$startS1();[$checkJob,$session]=$issueS1($q);$sid=(int)$session['id'];
$nativeClaim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];$finish(3,$nativeClaim);
$p->exec("UPDATE agents SET agent_version='1.24.0' WHERE id=3");$GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
westy_queue_tick($p);
$fix=(int)$p->query('SELECT job_id FROM automation_runs WHERE automation_id=2 ORDER BY id DESC LIMIT 1')->fetchColumn();
check($fix>0&&$fix!==$checkJob,'T9 real driver dispatches the existing exact reviewed fix');
$fixActor=ai_staff_actor_for_session($p,westy_diag_session_get($p,1,$sid));
for($n=0;$n<2;$n++){
    $p->beginTransaction();ai_staff_action($p,$fixActor,'delivered','synthetic_prior_fix',['client_id'=>1,'agent_id'=>3,'action_class'=>'C1']);$p->commit();
}
$claimControl($fix,'T18 third fix delivers; earlier C0 did not consume a fix');
// Populate more foreign delivered fixes than this tenant's daily maximum. The actual C1 claim
// must still deliver: these rows deliberately use matching device/client values as hostile data.
tenant_unbind();tenant_bind(2);$foreignActor=ai_staff_member($p,'l1_tech');
$p->beginTransaction();for($n=0;$n<31;$n++)ai_staff_action($p,$foreignActor,'delivered','synthetic_foreign_fix',['client_id'=>1,'agent_id'=>3,'action_class'=>'C1']);$p->commit();
tenant_unbind();tenant_bind(1);$claimControl($fix,'T21 foreign action history cannot consume tenant, client or device caps');
$p->beginTransaction();ai_staff_action($p,$fixActor,'delivered','synthetic_prior_fix',['client_id'=>1,'agent_id'=>3,'action_class'=>'C1']);$p->commit();
$p->beginTransaction();try{check(!repair_execution_claim($p,$fix,3),'T18 fourth fix is refused by device action cap');}finally{$p->rollBack();}
$p->exec('UPDATE ai_staff_caps SET device_day_actions=4 WHERE tenant_id=1');
$claimControl($fix,'T18 increased action cap allows delivery');check($claimClassic($fix),'T9 fix delivered');
endpoint_shell_background_result($p,3,$fix,static function()use($p,$fix):void{
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP(),output='Synthetic endpoint completion' WHERE id=?")->execute([$fix]);
    mp_audit_write($p,1,null,3,'job_result','job='.$fix,'',true);
});
foreach($identityTables as $table=>$key){
    $new=array_filter($p->query('SELECT * FROM '.$table)->fetchAll(),static fn(array $r):bool=>!in_array((string)$r[$key],array_map('strval',$beforeIds[$table]),true));
    check(count($new)>0,'T9 non-vacuous new rows in '.$table);
    foreach($new as $row)check((int)$row[$table==='jobs'?'created_by_ai_staff_id':'ai_staff_id']===$l1,'T9 every new '.$table.' row is L1');
}
$auditEnd=(int)$p->query('SELECT MAX(id) FROM audit_log')->fetchColumn();
$auditRows=$p->query('SELECT * FROM audit_log WHERE id>'.$auditStart.' AND id<='.$auditEnd.' ORDER BY id')->fetchAll();
check(count($auditRows)>3,'T9 full unfiltered audit ID range is populated');$sawDispatcher=false;$sawL1=false;
foreach($auditRows as $row){
    check($row['actor_type']==='ai_staff'&&in_array((int)$row['ai_staff_id'],[$l1,$dispatcher],true)&&(int)$row['on_behalf_of_user_id']===1,'T9 every audit row identifies actor and responsible human');
    $sawDispatcher=$sawDispatcher||(int)$row['ai_staff_id']===$dispatcher;$sawL1=$sawL1||(int)$row['ai_staff_id']===$l1;
}
check($sawDispatcher&&$sawL1,'T9 covers intake dispatcher and executing L1');
foreach([$checkJob,$fix] as $job){
    $hash=$p->query('SELECT script_sha256 FROM repair_executions WHERE job_id='.$job)->fetchColumn();
    $phases=$p->query('SELECT phase,script_sha256 FROM ai_actions WHERE job_id='.$job)->fetchAll();
    foreach(['reserved','delivered','settled'] as $phase)check(count(array_filter($phases,static fn(array $r):bool=>$r['phase']===$phase&&$r['script_sha256']===$hash))===1,'T13 '.$phase.' matches exact job/hash '.$job);
}
check(ai_staff_current()===null,'T10 tick and endpoint callbacks pop their scopes');
s3_fixture_post($p,1,$capsPost);$last=$p->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 1')->fetch();
check($last['actor_type']==='user'&&$last['ai_staff_id']===null,'T10 human settings immediately after case stays human');

// T12 genuine INSERT controls followed by prohibited mutations, in both append-only tables.
foreach(['ai_actions','ai_staff_member_events'] as $table){
    $p->beginTransaction();$actor=ai_staff_member($p,'l1_tech');
    if($table==='ai_actions')ai_staff_action($p,$actor,'recorded','synthetic_control');else ai_staff_event($p,$l1,'synthetic_control',1,'test only');
    $id=(int)$p->lastInsertId();$p->commit();check($id>0,'T12 '.$table.' INSERT control');
    check(denied(static fn()=>$p->exec('UPDATE '.$table.' SET id=id WHERE id='.$id)),'T12 '.$table.' UPDATE blocked');
    check(denied(static fn()=>$p->exec('DELETE FROM '.$table.' WHERE id='.$id)),'T12 '.$table.' DELETE blocked');
}

// T13 ledger failure rolls back actual claim; restoring the writer delivers that same receipt.
$resetS3();$q=$startS1();[$job]=$issueS1($q,false);$claimControl($job,'T13 ledger control');
$p->exec("CREATE TRIGGER s3_ledger_failure BEFORE INSERT ON ai_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic ledger failure'");
check(denied(static fn()=>$claimClassic($job)),'T13 ledger INSERT failure escapes claim transaction');$p->exec('DROP TRIGGER s3_ledger_failure');
$unrefused($job,'T13 rollback preserves queued and undelivered receipt');$claimControl($job,'T13 restored ledger delivers');

// T14-T17/T19/T20/T28: provider spy, real caps locks, settlement and current sums.
$actor=ai_staff_actor_for_session($p,westy_diag_session_get($p,1,(int)queue_item($q)['session_id']));
$selection=['provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low'];$bound=ai_staff_reserve_amount($selection,'system','user',[],8000);
$caseSession=$p->query('SELECT * FROM westy_diag_sessions WHERE id='.(int)$actor['session_id'])->fetch();$caseKey=ai_staff_case_key($caseSession);
$calls=0;$provider=static function()use(&$calls,$p):array{check(!$p->inTransaction(),'T16 no transaction spans provider');$calls++;return ['ok'=>true];};
$call=static fn()=>ai_staff_scope($p,$actor,static fn()=>ai_staff_complete($p,'planner','system','user',[],$selection,$provider));
$clearSpend=static function()use($p):void{$p->exec('DELETE FROM ai_spend_ledger');$p->exec('UPDATE ai_staff_caps SET case_micro_usd=1000000,client_month_micro_usd=20000000,tenant_day_micro_usd=10000000');};
foreach(['case_micro_usd'=>'ai_cap_case','client_month_micro_usd'=>'ai_cap_client','tenant_day_micro_usd'=>'ai_cap_tenant'] as $key=>$reason){
    $clearSpend();$p->exec('UPDATE ai_staff_caps SET '.$key.'='.$bound['amount'].' WHERE tenant_id=1');
    $calls=0;check($call()['ok']&&$calls===1,'T16 '.$key.' just inside cap control');
    $calls=0;$reply=$call();check(($reply['ai_staff_refusal']??null)===$reason&&$calls===0,'T16 '.$key.' crossing cap never calls provider');
}
$clearSpend();$id=ai_staff_spend_reserve($p,$actor,$selection,'reviewer',$bound);
check(ai_staff_spend_totals($p,$caseKey,1)['case_micro_usd']===$bound['amount'],'T15 unknown usage counts full reserve');
ai_staff_spend_settle($p,$id,['provider'=>'openai','model'=>'gpt-6-luna','usage'=>['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>100],'cost_micro_usd'=>60]);
check(ai_staff_spend_totals($p,$caseKey,1)['case_micro_usd']===60,'T14 real usage replaces reserve');
foreach(['transaction','caps','ledger','config','rate'] as $fault){
    $clearSpend();$calls=0;check($call()['ok']&&$calls===1,'T17/T19/T20 '.$fault.' positive control');
    if($fault==='transaction')$p->beginTransaction();if($fault==='caps')$p->exec('RENAME TABLE ai_staff_caps TO s3_hidden_caps');if($fault==='ledger')$p->exec('RENAME TABLE ai_spend_ledger TO s3_hidden_ledger');
    if($fault==='config')$GLOBALS['CONFIG']['ai_staff']=['caps'=>['case_micro_usd'=>'invalid']];if($fault==='rate')$GLOBALS['CONFIG']['ai']['rate_limit']=0;
    try{$calls=0;$reply=$call();check(isset($reply['ai_staff_refusal'])&&$calls===0,'T17/T19/T20 '.$fault.' refuses before provider');}
    finally{if($p->inTransaction())$p->rollBack();if($fault==='caps')$p->exec('RENAME TABLE s3_hidden_caps TO ai_staff_caps');if($fault==='ledger')$p->exec('RENAME TABLE s3_hidden_ledger TO ai_spend_ledger');unset($GLOBALS['CONFIG']['ai_staff']);$GLOBALS['CONFIG']['ai']['rate_limit']=1000000;}
}
$clearSpend();check($call()['ok'],'T28 real lock-timeout positive control');
$other->beginTransaction();$other->query('SELECT * FROM ai_staff_caps WHERE tenant_id=1 FOR UPDATE');$p->exec('SET innodb_lock_wait_timeout=1');$caught=null;$calls=0;
try{$call();}catch(Throwable $e){$caught=$e;}finally{$other->rollBack();}
check($caught instanceof PDOException&&westy_stop_retryable_database_error($caught)&&$calls===0,'T28 actual MySQL lock timeout is rethrown, never recorded as permanent refusal');
check($call()['ok'],'T28 released lock allows progress');

// T18 cap below spent refuses a valid C0 receipt; restore allows. C0 never consumes fix caps.
$clearSpend();ai_staff_spend_reserve($p,$actor,$selection,'planner',['amount'=>10]);
$claimControl($job,'T18 under spend cap delivers');$p->exec('UPDATE ai_staff_caps SET case_micro_usd=9 WHERE tenant_id=1');
$p->beginTransaction();try{check(!repair_execution_claim($p,$job,3),'T18 lowered spend cap refuses delivery');}finally{$p->rollBack();}
$p->exec('UPDATE ai_staff_caps SET case_micro_usd=10,device_day_actions=0,client_day_actions=0,tenant_day_actions=0 WHERE tenant_id=1');$claimControl($job,'T18 C0 delivers with zero fix caps');

// M3/M6/M7 on MySQL. The reservation names the sponsor at the time of writing, the case owner and the
// workflow; a continuation session of the same workflow shares the case cap; a refused call settles at zero.
$clearSpend();$m3Sponsor=ai_staff_sponsor_now($p);
$m3Id=ai_staff_spend_reserve($p,$actor,$selection,'planner',$bound);
$m3=$p->query('SELECT on_behalf_of_user_id,case_owner_user_id,case_key FROM ai_spend_ledger WHERE id='.$m3Id)->fetch();
check($m3Sponsor!==null&&(int)$m3['on_behalf_of_user_id']===$m3Sponsor&&(int)$m3['case_owner_user_id']===(int)$caseSession['user_id']&&$m3['case_key']===$caseKey,
    'M3 a reservation names the current sponsor and, separately, the case owner');
// Two sessions bound to one workflow id, as a continuation leaves them, and one session with none.
$m6Key='a6a6a6a6-0000-4000-8000-00000000a6a6';$m6Sessions=[];
foreach(['first session of the workflow','continuation of the same workflow','unrelated session'] as $m6Label)
    $m6Sessions[]=westy_diag_session_create($p,1,(int)$caseSession['user_id'],(int)$caseSession['agent_id'],'Synthetic '.$m6Label,'auto');
[$m6First,$m6Sid,$m6Other]=$m6Sessions;
$p->prepare('UPDATE westy_diag_sessions SET workflow_key=? WHERE id IN (?,?)')->execute([$m6Key,$m6First,$m6Sid]);
check(ai_staff_case_key($p->query('SELECT * FROM westy_diag_sessions WHERE id='.$m6Sid)->fetch())===$m6Key
    &&ai_staff_case_key($p->query('SELECT * FROM westy_diag_sessions WHERE id='.$m6Other)->fetch())==='session:'.$m6Other,'M6 the case key is the workflow id, or the session when there is no workflow');
$m6Actor=array_replace($actor,['session_id'=>$m6Sid]);
$p->exec('UPDATE ai_staff_caps SET case_micro_usd='.(2*$bound['amount']).' WHERE tenant_id=1');
ai_staff_spend_reserve($p,array_replace($actor,['session_id'=>$m6First]),$selection,'planner',$bound);
ai_staff_spend_reserve($p,$m6Actor,$selection,'planner',$bound);
check(ai_staff_spend_totals($p,$m6Key,1)['case_micro_usd']===2*$bound['amount'],'M6 two sessions of one workflow share one case total');
$m6Reason=null;try{ai_staff_spend_reserve($p,$m6Actor,$selection,'planner',$bound);}catch(AiStaffRefused $e){$m6Reason=$e->getMessage();}
check($m6Reason==='ai_cap_case','M6 a continuation session cannot spend a second case cap');
check(ai_staff_spend_reserve($p,array_replace($actor,['session_id'=>$m6Other]),$selection,'planner',$bound)>0
    &&ai_staff_spend_totals($p,'session:'.$m6Other,1)['case_micro_usd']===$bound['amount'],'M6 control: an unrelated session has its own case total');
$p->exec('UPDATE westy_tenant_sponsors SET revoked_at=UTC_TIMESTAMP() WHERE tenant_id=1');
try{
    $p->beginTransaction();ai_staff_action($p,$actor,'recorded','synthetic_no_sponsor');$m3Action=(int)$p->lastInsertId();$p->commit();
}finally{$p->exec('UPDATE westy_tenant_sponsors SET revoked_at=NULL WHERE tenant_id=1');}
$m3=$p->query('SELECT on_behalf_of_user_id,case_owner_user_id FROM ai_actions WHERE id='.$m3Action)->fetch();
check($m3['on_behalf_of_user_id']===null&&(int)$m3['case_owner_user_id']===(int)$caseSession['user_id'],'M3 with the sponsor withdrawn an action names nobody and still names the case owner');
$clearSpend();
$m7=static fn(array $reply):array=>ai_staff_scope($p,$actor,static fn()=>ai_staff_complete($p,'planner','system','user',[],$selection,static fn():array=>$reply));
$m7(['ok'=>false,'error'=>'Refused','rejected_before_inference'=>true,'usage'=>null]);
$m7Row=$p->query('SELECT cost_micro_usd,settled_at,usage_json FROM ai_spend_ledger ORDER BY id DESC LIMIT 1')->fetch();
check((string)$m7Row['cost_micro_usd']==='0'&&$m7Row['settled_at']!==null&&$m7Row['usage_json']===null&&ai_staff_spend_totals($p,$caseKey,1)['case_micro_usd']===0,'M7 a call refused before inference settles at zero');
$m7(['ok'=>false,'error'=>'Timed out']);
check(ai_staff_spend_totals($p,$caseKey,1)['case_micro_usd']===$bound['amount'],'M7 an uncertain failure keeps its full reserve');

// Lock order. A delivery locks the case owner's users row first and the sponsor row second. The
// sponsor read that names "on behalf of" must therefore lock the sponsor row only: if it also locked
// a users row, a reservation and a delivery could each hold the row the other is waiting for.
// A second connection holds the sponsor's users row for the whole case.
$clearSpend();$lockSponsor=ai_staff_sponsor_now($p);check($lockSponsor!==null,'lock order: the fixture has a sponsor');
if($other->inTransaction())$other->rollBack();
$other->beginTransaction();$p->exec('SET SESSION innodb_lock_wait_timeout=2');
try{
    $other->prepare('SELECT id FROM users WHERE tenant_id=1 AND id=? FOR UPDATE')->execute([$lockSponsor]);
    $lockHeld=null;
    try{$p->beginTransaction();$p->prepare('SELECT id FROM users WHERE tenant_id=1 AND id=? FOR UPDATE')->execute([$lockSponsor]);$lockHeld=false;}
    catch(PDOException $e){$lockHeld=(int)($e->errorInfo[1]??0)===1205;}
    finally{if($p->inTransaction())$p->rollBack();}
    check($lockHeld===true,'lock order control: the second connection really holds the sponsor\'s users row');
    $lockThrown=null;$lockId=0;
    try{$lockId=ai_staff_spend_reserve($p,$actor,$selection,'planner',$bound);}catch(Throwable $e){$lockThrown=$e;}
    check($lockThrown===null&&$lockId>0,'lock order: a reservation never waits for a users row'.($lockThrown?' ('.get_class($lockThrown).': '.$lockThrown->getMessage().')':''));
    check((int)$p->query('SELECT on_behalf_of_user_id FROM ai_spend_ledger WHERE id='.$lockId)->fetchColumn()===$lockSponsor,'lock order: the reservation still names the sponsor');
    $lockThrown=null;$lockAction=0;
    try{$p->beginTransaction();ai_staff_action($p,$actor,'recorded','synthetic_lock_order');$lockAction=(int)$p->lastInsertId();$p->commit();}
    catch(Throwable $e){$lockThrown=$e;if($p->inTransaction())$p->rollBack();}
    check($lockThrown===null&&(int)$p->query('SELECT on_behalf_of_user_id FROM ai_actions WHERE id='.$lockAction)->fetchColumn()===$lockSponsor,
        'lock order: an action recorded inside a transaction names the sponsor without waiting for a users row'.($lockThrown?' ('.get_class($lockThrown).': '.$lockThrown->getMessage().')':''));
}finally{
    if($other->inTransaction())$other->rollBack();
    $p->exec('SET SESSION innodb_lock_wait_timeout=50');
}
// And the sponsor row itself is locked by that read, so a withdrawal waits for the writer to finish.
$p->beginTransaction();
try{
    ai_staff_sponsor_now($p);$other->exec('SET SESSION innodb_lock_wait_timeout=2');$lockHeld=null;
    try{$other->exec('UPDATE westy_tenant_sponsors SET updated_at=updated_at WHERE tenant_id=1');$lockHeld=false;}
    catch(PDOException $e){$lockHeld=(int)($e->errorInfo[1]??0)===1205;}
    check($lockHeld===true,'lock order: the sponsor read holds the sponsor row until its transaction ends');
}finally{$p->rollBack();$other->exec('SET SESSION innodb_lock_wait_timeout=50');}

// M2 the device's result always commits. Control: the result is stored, stamped and settled.
$m2Write=static fn(int $job,int $exit):callable=>static function()use($p,$job,$exit):bool{
    $q=$p->prepare("UPDATE jobs SET status=?,exit_code=?,output='Synthetic M2 output',finished_at=UTC_TIMESTAMP() WHERE id=? AND agent_id=3 AND exit_code IS NULL");
    $q->execute([$exit===0?'done':'error',$exit,$job]);
    if($q->rowCount()>0)audit(null,3,'job_result',"job=$job exit=$exit");
    return true;
};
$m2Audits=static fn(int $after):array=>$p->query("SELECT actor_type,ai_staff_id FROM audit_log WHERE id>$after AND action='job_result'")->fetchAll();
$m2Settled=static fn(int $job):array=>$p->query("SELECT outcome FROM ai_actions WHERE job_id=$job AND phase='settled' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$resetS3();$q=$startS1();[$m2Job]=$issueS1($q,false);check($claimClassic($m2Job),'M2 control delivery');
$m2Start=(int)$p->query('SELECT COALESCE(MAX(id),0) FROM audit_log')->fetchColumn();
endpoint_shell_background_result($p,3,$m2Job,$m2Write($m2Job,0));
$m2Row=$p->query("SELECT status,exit_code FROM jobs WHERE id=$m2Job")->fetch();$m2Audit=$m2Audits($m2Start);
check($m2Row['status']==='done'&&(string)$m2Row['exit_code']==='0'&&$m2Settled($m2Job)===['done'],'M2 control: the result is stored and settled');
check(count($m2Audit)===1&&$m2Audit[0]['actor_type']==='ai_staff'&&(int)$m2Audit[0]['ai_staff_id']===$l1,'M2 control: the result audit row carries the AI staff stamp');
// Now the AI record cannot be written. The result must still be stored, with a plain audit row.
$resetS3();$q=$startS1();[$m2Job]=$issueS1($q,false);check($claimClassic($m2Job),'M2 delivery before the forced failure');
$m2Start=(int)$p->query('SELECT COALESCE(MAX(id),0) FROM audit_log')->fetchColumn();$m2Thrown=null;
$p->exec("CREATE TRIGGER s3_result_failure BEFORE INSERT ON ai_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic ledger failure'");
try{endpoint_shell_background_result($p,3,$m2Job,$m2Write($m2Job,7));}catch(Throwable $e){$m2Thrown=$e;}
finally{if($p->inTransaction())$p->rollBack();$p->exec('DROP TRIGGER s3_result_failure');}
$m2Row=$p->query("SELECT status,exit_code,output FROM jobs WHERE id=$m2Job")->fetch();$m2Audit=$m2Audits($m2Start);
check($m2Thrown===null,'M2 a failed AI record does not fail the device result'.($m2Thrown?': '.get_class($m2Thrown).' '.$m2Thrown->getMessage():''));
check($m2Row['status']==='error'&&(string)$m2Row['exit_code']==='7'&&$m2Row['output']==='Synthetic M2 output','M2 the result row is stored with its exit code and output');
check(count($m2Audit)===1&&$m2Audit[0]['actor_type']==='system'&&$m2Audit[0]['ai_staff_id']===null,'M2 the result is audited once, plainly and unstamped');
check($m2Settled($m2Job)===[],'M2 the failed AI record left no partial row');
endpoint_shell_background_result($p,3,$m2Job,static fn():bool=>true);
check($m2Settled($m2Job)===['error'],'M2 a later delivery of the same result completes the AI record');

// A later real result is appended after unknown, while duplicate delivery of the same result
// cannot create another settlement. The actual generic result transaction owns every state write.
$resetS3();$q=$startS1();[$lateJob]=$issueS1($q,false);check($claimClassic($lateJob),'T13 late-result delivery control');
endpoint_shell_background_result($p,3,$lateJob,static function()use($p,$lateJob):void{
    $p->prepare("UPDATE jobs SET status='expired',finished_at=UTC_TIMESTAMP() WHERE id=?")->execute([$lateJob]);
    ai_staff_settle_job($p,$lateJob,3,'unknown');
});
for($n=0;$n<2;$n++)endpoint_shell_background_result($p,3,$lateJob,static function()use($p,$lateJob):void{
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP() WHERE id=?")->execute([$lateJob]);
});
check($p->query("SELECT outcome FROM ai_actions WHERE job_id=$lateJob AND phase='settled' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)===['unknown','done'],'T13 late known outcome appends without rewriting or duplicating history');

// T6/T10/T19 attended native driver: no workflow/queue, no staff stamp, human audit.
$resetS3();$p->exec("UPDATE users SET westy_permission='auto' WHERE id=1;UPDATE agents SET agent_version='1.26.6' WHERE id=3");
$humanAuditStart=(int)$p->query('SELECT COALESCE(MAX(id),0) FROM audit_log')->fetchColumn();
$humanSid=westy_diag_session_create($p,1,1,3,'Synthetic attended diagnostic','auto');$humanSession=westy_diag_session_get($p,1,$humanSid);
$p->beginTransaction();check(westy_stop_fence($p,$humanSession)===null,'T6 attended positive control');$p->rollBack();
$p->exec("UPDATE ai_staff_members SET status='stopped' WHERE tenant_id=1 AND role_key='l1_tech'");
$GLOBALS['CONFIG']['ai_staff']=['caps'=>['case_micro_usd'=>'malformed']];
$propose(westy_workflow_checks()['storage']);diag_advance($p,1,1,$humanSession,diag_load_agent($p,1,3),null);
$humanJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();check($humanJob>0,'T6/T19 attended driver runs despite stopped role and malformed caps');
$humanClaim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];$finish(3,$humanClaim);
foreach(['westy_diag_sessions','repair_executions','jobs','endpoint_shell_actions'] as $table){
    $column=$table==='jobs'?'created_by_ai_staff_id':'ai_staff_id';check((int)$p->query('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.' IS NOT NULL')->fetchColumn()===0,'T10 attended '.$table.' has no AI stamp');
}
check((int)$p->query('SELECT COUNT(*) FROM ai_spend_ledger')->fetchColumn()===0,'T10 attended model calls are not staff spend');
$humanAudits=$p->query('SELECT * FROM audit_log WHERE id>'.$humanAuditStart.' ORDER BY id')->fetchAll();
check(count($humanAudits)>0,'T10 attended audit range is nonempty');
foreach($humanAudits as $audit)check($audit['actor_type']==='user'&&$audit['ai_staff_id']===null&&$audit['on_behalf_of_user_id']===null,'T10 every attended audit row stays human');
unset($GLOBALS['CONFIG']['ai_staff']);

// T20 actual automatic intake, both sides of the rate limit boundary.
$resetS3();$GLOBALS['CONFIG']['ai']['rate_limit']=20;check(westy_automatic_queue_start($p)!==null,'T20 positive rate starts intake');
$resetS3();$GLOBALS['CONFIG']['ai']['rate_limit']=0;check(westy_automatic_queue_start($p)===null,'T20 zero rate opens no automatic queue');

// T21/T25 bound tenant predicates isolate history, caps and roles, including adversarial filters.
$resetS3();$p->exec("UPDATE ai_staff_members SET status='stopped' WHERE tenant_id=2;UPDATE ai_staff_caps SET case_micro_usd=0,device_day_actions=0 WHERE tenant_id=2");
$q=$startS1();[$job]=$issueS1($q,false);$claimControl($job,'T21 foreign stopped roles and zero caps do not affect tenant A');
$auditBefore=(int)$p->query('SELECT MAX(id) FROM audit_log')->fetchColumn();
mp_audit_write($p,1,1,null,'synthetic_person','', '',true);
$a=ai_staff_member($p,'l1_tech');$a['case_owner_user_id']=2;ai_staff_scope($p,$a,static fn()=>mp_audit_write($p,1,1,null,'synthetic_staff','', '',true));
$m3Audit=$p->query("SELECT on_behalf_of_user_id,case_owner_user_id FROM audit_log WHERE id>$auditBefore AND action='synthetic_staff'")->fetch();
check((int)$m3Audit['on_behalf_of_user_id']===ai_staff_sponsor_now($p)&&(int)$m3Audit['case_owner_user_id']===2,'M3 an AI audit row names the current sponsor and, separately, the case owner');
tenant_unbind();tenant_bind(2);mp_audit_write($p,2,3,null,'synthetic_foreign','', '',true);tenant_unbind();tenant_bind(1);
foreach([['actor_type'=>'ai_staff'],['actor_type'=>'user'],['on_behalf_of_user_id'=>'1']] as $filter){
    [$where,$params]=mp_audit_actor_where(mp_audit_actor_filters($filter),true);
    // audit_log is outside the tenancy seam's table list, so this reads it directly, as the audit page does.
    $read=$p->prepare('SELECT * FROM audit_log WHERE tenant_id=? AND id>?'.$where);$read->execute([1,$auditBefore,...$params]);$rows=$read->fetchAll();
    check(count($rows)===1&&$rows[0]['action']===((($filter['actor_type']??null)==='user')?'synthetic_person':'synthetic_staff'),'T25 actor/sponsor filter includes only its tenant and actor');
}
check(denied(static fn()=>ai_staff_scope($p,['id'=>$foreign,'tenant_id'=>2,'role_key'=>'l1_tech'],static fn()=>mp_audit_write($p,1,1,null,'bad','', '',true))),'T11 foreign scope cannot stamp tenant A');

// T32 a workspace with no roster refuses cleanly. The receipt is valid and has just been shown to deliver;
// only the roster is missing. The claim must come back refused, never throw into the device's poll.
$resetS3();$q=$startS1();[$job,$s]=$issueS1($q,false);$claimControl($job,'T32 same receipt delivers while the roster exists');
$p->exec('CREATE TEMPORARY TABLE s3_roster_copy AS SELECT * FROM ai_staff_members WHERE tenant_id=1');
$p->exec('DELETE FROM ai_staff_members WHERE tenant_id=1');
try{
    $unrefused($job,'T32 nothing refused this receipt before the claim');
    $p->beginTransaction();check(westy_stop_fence($p,$s)==='role_stopped','T32 no roster: the fence names role_stopped');$p->rollBack();
    $thrown=null;$claimed=null;
    try{$claimed=$claimClassic($job);}catch(Throwable $e){$thrown=$e;}
    check($thrown===null&&$claimed===false,'T32 no roster: the claim is refused, not thrown'.($thrown?' ('.get_class($thrown).': '.$thrown->getMessage().')':''));
    $r=$p->query('SELECT * FROM repair_executions WHERE job_id='.$job)->fetch();
    check($r['refused_at']!==null&&$r['delivered_at']===null&&$p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='expired','T32 no roster: refused with no delivery');
}finally{
    if($p->inTransaction())$p->rollBack();
    $p->exec('INSERT INTO ai_staff_members SELECT * FROM s3_roster_copy');$p->exec('DROP TEMPORARY TABLE s3_roster_copy');
}
check((int)ai_staff_member($p,'l1_tech')['id']===$l1,'T32 roster restored for the remaining cases');

// T33 the queue Stop that follows an L1 Stop is recorded for the person who pressed it, never the queue's owner.
$resetS3();$q=$startS1();
check((int)westy_queue_get($p,$q['id'])['user_id']===1,'T33 the sponsor owns the queue');
$auditBefore=(int)$p->query('SELECT MAX(id) FROM audit_log')->fetchColumn();
s3_fixture_post($p,2,['action'=>'ai_staff_stop','ai_staff_id'=>$l1]);
check(in_array(westy_queue_get($p,$q['id'])['status'],['stopping','stopped'],true),'T33 another administrator\'s L1 Stop stops the queue');
check((int)$p->query('SELECT changed_by FROM westy_automatic_intake WHERE tenant_id=1')->fetchColumn()===2,'T33 the intake Stop names the administrator who pressed Stop');
check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE id>$auditBefore AND tenant_id=1 AND user_id=2 AND actor_type='user' AND ai_staff_id IS NULL AND action='westy_queue' AND detail LIKE '%event=stop%'")->fetchColumn()===1,'T33 the queue Stop is audited as that person');
check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE id>$auditBefore AND tenant_id=1 AND action IN ('westy_queue','westy_stop_cancelled') AND (NOT (user_id <=> 2) OR actor_type<>'user' OR ai_staff_id IS NOT NULL)")->fetchColumn()===0,'T33 no queue Stop row names the queue owner or an AI identity');

// T34 a technician who does not own the queue stops L1. Delivery is fenced and the queue is held as it is:
// nothing is planned or marked attempted. Once that person may stop the queue, the next tick stops it.
$itemsOf=static fn(array $queue):string=>(string)$p->query("SELECT GROUP_CONCAT(CONCAT(id,':',status,':',reason) ORDER BY id) FROM westy_alert_queue_items WHERE queue_id=".$p->quote($queue['id']))->fetchColumn();
$resetS3();$q=$startS1();$p->exec("UPDATE users SET role='tech' WHERE id=2");
s3_fixture_post($p,2,['action'=>'ai_staff_stop','ai_staff_id'=>$l1]);
check(ai_staff_member($p,'l1_tech')['status']==='stopped'&&westy_queue_get($p,$q['id'])['status']==='running','T34 a technician\'s Stop commits; they may not stop a queue they do not own');
$held=$itemsOf($q);check($held!=='','T34 the queue has items to hold');
westy_queue_tick($p);westy_queue_tick($p);
check($itemsOf($q)===$held&&westy_queue_get($p,$q['id'])['status']==='running','T34 a held queue marks nothing attempted');
$p->exec("UPDATE users SET role='admin' WHERE id=2");westy_queue_tick($p);
check(in_array(westy_queue_get($p,$q['id'])['status'],['stopping','stopped'],true)
    &&(int)$p->query('SELECT changed_by FROM westy_automatic_intake WHERE tenant_id=1')->fetchColumn()===2,'T34 control: the same tick stops the queue once that person may stop it');

// T30 exact same authorized job mint outside and inside a staff scope.
// No other type accepts arbitrary bytes, including macos_operation.
$resetS3();$otherTypes=array_values(array_diff(array_keys(mp_job_requirements()),['powershell','cmd']));
check(count($otherTypes)>=2,'T30 the product has job types beyond the two Windows diagnostic types');
$human=0;$controlType=null;
foreach($otherTypes as $type){try{$human=mp_job_insert($p,3,1,$type,'{}');$controlType=$type;break;}catch(Throwable){}}
check($human>0,'T30 authorized human job type positive control');
$jobsBefore=(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();$a=ai_staff_member($p,'l1_tech');
foreach($otherTypes as $type){
    $reason=null;
    try{ai_staff_scope($p,$a,static fn()=>mp_job_insert($p,3,1,$type,'{}'));}catch(AiStaffRefused $e){$reason=$e->getMessage();}
    check($reason==='ai_job_type','T30 staff allowlist refuses '.($type===$controlType?'the type a person just minted':'a non-diagnostic type').' at the canonical job writer');
}
foreach ([
    ['macos_operation','command',['script'=>'synthetic']],
    ['macos_operation','service_control',['name'=>'synthetic.service','action'=>'restart']],
    ['macos_operation','services',['names'=>['synthetic.service']]],
    ['macos_operation','services',['names'=>[]]],
    ['macos_operation','diagnostics',[]],
    ['linux_operation','services',[]],
] as [$type,$operation,$args]) {
    $payload=json_encode(['schema'=>'milepost.native_job.v1','operation'=>$operation,'args'=>(object)$args,'timeout_seconds'=>30],JSON_THROW_ON_ERROR);
    $reason=null;
    try{ai_staff_scope($p,$a,static fn()=>mp_job_insert($p,3,1,$type,$payload));}catch(AiStaffRefused $e){$reason=$e->getMessage();}
    check($reason==='ai_job_type','T30 staff refuses '.$type.' '.$operation.' outside the one native payload');
}
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$jobsBefore,'T30 no refused type minted a job');
// Exercise the positive writer control through a real native receipt and the same staff scope.
$resetS3();
require_once $root.'/lib/native_management.php';
$p->exec('ALTER TABLE clients ADD UNIQUE KEY mac_fixture_client (tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-09-24_native_agent_operations.sql'));
$p->exec("UPDATE agents SET os_name='macOS',agent_version='0.5.0',capabilities_json='[\"native_jobs_macos\"]' WHERE tenant_id=1 AND id=3");
$GLOBALS['CONFIG']['native_agent_management']=['pilot_customers'=>[['tenant_id'=>1,'client_id'=>1]]];
$serviceInput=['schema'=>'milepost.native_job.v1','operation'=>'services','args'=>[],'timeout_seconds'=>30];
$reason=null;
try {
    ai_staff_scope($p,$a,static fn()=>mp_native_request($p,3,1,bin2hex(random_bytes(16)),array_replace($serviceInput,['args'=>['names'=>null]]),''));
} catch (AiStaffRefused $e) { $reason=$e->getMessage(); }
check($reason==='ai_job_type','T30 normalization cannot discard supplied arguments in a staff request');
$unboundKey=bin2hex(random_bytes(16));
$reason=null;
try {ai_staff_scope($p,$a,static fn()=>mp_native_request($p,3,1,$unboundKey,$serviceInput,''));}
catch (AiStaffRefused $e) {$reason=$e->getMessage();}
check($reason==='ai_job_type' && !tenant_query($p,'SELECT id FROM native_job_requests WHERE tenant_id=? AND request_key=?',[1,$unboundKey])->fetchColumn()
    && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'T30 unbound AI request creates neither a receipt nor a job');
$p->exec("UPDATE alerts SET status='resolved' WHERE agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
$p->exec("UPDATE alerts SET rule_key='native_failed_services',metric_key='native_failed_services',instance='',status='open'
    WHERE id=100 AND agent_id IN (SELECT id FROM agents WHERE tenant_id=1)");
$macQueue=$startS1();
$macSession=westy_diag_session_get($p,1,(int)queue_item($macQueue)['session_id']);
$caseKey=str_replace('-','',$macSession['workflow_key']);
$reason=null;
try {
    mp_active_tenant_write($p,1,static fn()=>ai_staff_session_scope($p,$macSession,static fn()=>mp_native_request($p,3,1,$caseKey,
        array_replace($serviceInput,['args'=>['names'=>null]]),'',(int)$macSession['id'])));
} catch (AiStaffRefused $e) {$reason=$e->getMessage();}
check($reason==='ai_job_type' && !tenant_query($p,'SELECT id FROM native_job_requests WHERE tenant_id=? AND request_key=?',[1,$caseKey])->fetchColumn(),
    'T30 even a real case cannot normalize away a named services argument');
westy_queue_tick($p);
$serviceJob=(int)tenant_query($p,"SELECT r.job_id FROM native_job_requests r JOIN westy_alert_workflows w
    ON w.agent_id=r.agent_id AND w.tenant_id=r.tenant_id AND REPLACE(w.id,'-','')=r.request_key
    WHERE r.tenant_id=? AND w.session_id=?",[1,queue_item($macQueue)['session_id']])->fetchColumn();
$serviceRow=tenant_query($p,'SELECT j.payload,j.job_type,j.created_by_ai_staff_id,r.payload_sha256 FROM native_job_requests r
    JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.requested_by=? AND r.job_id=?',[1,1,$serviceJob])->fetch();
check($serviceRow && $serviceRow['job_type']==='macos_operation' && $serviceRow['payload']===MP_NATIVE_MAC_SERVICES_PAYLOAD
    && (int)$serviceRow['created_by_ai_staff_id']===$l1 && $serviceRow['payload_sha256']===hash('sha256',$serviceRow['payload']),
    'T30 staff can mint the one canonical Mac services payload with its native receipt');
echo "S3 MySQL checks complete: $pass total fixture and S3 assertions.\n";
