<?php
/** Real repair dispatch, polling claim, outcome ledger and outbox in the disposable MySQL fixture. */
declare(strict_types=1);
$policyQueue=in_array('--policy-queue',$argv,true);
// With --policy-queue: the fix was approved by a person on a card, and the run ends when the undo is refused.
$cardApproved=$policyQueue && in_array('--card-approved',$argv,true);
if ($policyQueue) define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_PRESTATE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';

if ($policyQueue) {
    mp_test_execute_sql_file($p,mp_test_migration('2026-10-02_westy_alert_queue.sql'));
    mp_test_execute_sql_file($p,mp_test_migration('2026-10-04_westy_tenant_policies.sql'));
    mp_test_execute_sql_file($p,mp_test_migration('2026-11-17_westy_tenant_sponsors.sql'));
    s1_fixture_sponsor($p);
    $p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
    $p->exec("UPDATE westy_alert_workflows SET tenant_slug='8west' WHERE tenant_id=1");
    $p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
    $p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
    $p->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,'alpha')")->execute([$customer]);
    foreach (['managed_customer_outbox','managed_customer_identity_outbox'] as $table) {
        $p->exec('CREATE TABLE '.$table.'(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),source_version INT UNSIGNED,status VARCHAR(16),delivered_at DATETIME)');
        $p->prepare('INSERT INTO '.$table." VALUES(1,?,1,'active',UTC_TIMESTAMP())")->execute([$customer]);
    }
    $GLOBALS['CONFIG']['westy_queue']['enabled']=true;
    $GLOBALS['CONFIG']['westy_workflow']['escalation_assignees']['8west']=1;
    $queue=westy_workflow_uuid();
    $p->prepare("INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256,active_tenant,active_item_id)
        VALUES(?,1,1,?,?,1,1)")->execute([$queue,westy_workflow_uuid(),hash('sha256','selected synthetic alert')]);
    $p->prepare("INSERT INTO westy_alert_queue_items(id,tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,
        rule_key,device_name,alert_message,status,session_id,started_at)
        VALUES(1,1,?,1,1,1,1,?,'svc_running:Spooler','Test computer','Spooler','active',1,UTC_TIMESTAMP())")->execute([$queue,$customer]);
    $p->prepare('INSERT INTO westy_automatic_queue_origins VALUES(1,?,0,UTC_TIMESTAMP())')->execute([$queue]);
}
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
$p->exec("INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,reason,updated_at)
    VALUES(1,1,'auto','auto','auto','auto','auto','auto',1,'Synthetic client choice',UTC_TIMESTAMP())
    -- With a tenant policy installed, the client autonomy migration has already seeded this client.
    ON DUPLICATE KEY UPDATE level_c0='auto',level_c1='auto',level_c2_updates='auto',level_c2='auto',level_c3='auto',level_c4='auto',
        stopped_at=NULL,stopped_by=NULL,reason='Synthetic client choice',updated_at=UTC_TIMESTAMP()");
$entry=westy_repair_rollback_catalog(westy_repair_recipe('svc_running:Spooler'));
$p->prepare("INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level,review_required,catalog_key,catalog_revision,catalog_imported_at)
    VALUES(2,1,?,?,'powershell','powershell',?,'low',0,?,?,UTC_TIMESTAMP())")
    ->execute([$entry['name'],$entry['description'],$entry['body'],$entry['key'],mp_catalog_revision($entry)]);
approve('script',2);
$ordinary='The repair did not produce verified sustained recovery. Frankie must review the saved attempt.';
$reasons=westy_repair_rollback_reasons();
$jobs=static fn()=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
$attempt=static fn(array $w)=>westy_repair_current_attempt($p,$w);
$session=static fn(array $w)=>westy_diag_session_get($p,1,(int)$w['session_id']);
$step=static fn(array $w)=>westy_repair_step($p,$session($w));
$note=static function(array $w) use ($p): ?array {
    $value=westy_workflow_for_session($p,(int)$w['session_id'])['pending_payload'];
    return $value===null?null:json_decode($value,true,16,JSON_THROW_ON_ERROR);
};
// The state event an attempt gets when it becomes failed. An attempt that is still undoing has none.
$failedEvents=static function(array $w) use ($p): array {
    $q=$p->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_repair'
        AND detail LIKE ? AND detail LIKE '% event=failed %' ORDER BY id");
    $q->execute([1,1,'workflow='.$w['id'].' %']);
    return $q->fetchAll(PDO::FETCH_COLUMN);
};
$isolated=static function(callable $test) use ($p): void {
    $p->beginTransaction();
    try { $test(); } finally { $p->rollBack(); }
};
// Give each reservation-refusal test its own session, alert, approved automation, run and attempt.
// Age previously finished synthetic runs out of the tenant hourly window, keeping the real cap intact.
$newCase=static function() use ($p,$customer): array {
    static $id=0; ++$id;
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=1');
    if ($id>1) {
        $p->exec("UPDATE automation_run_outcomes SET created_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE created_at>=UTC_TIMESTAMP()-INTERVAL 1 HOUR");
        $p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE status='open'");
        $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at)
            VALUES(?,1,'svc_running:Spooler','svc_running','Spooler','critical','open',UTC_TIMESTAMP())")->execute([$id]);
        $workflow=westy_workflow_uuid();
        $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,agent_id,user_id,status,workflow_key) VALUES(?,1,1,1,'active',?)")->execute([$id,$workflow]);
        $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,ticket_id)
            VALUES(?,1,?,1,?,'test',?,'working',10)")->execute([$workflow,$id,$id,$customer]);
        $p->prepare("INSERT INTO automations(id,tenant_id,name,script_id,is_enabled,scope_type,scope_id,match_rule,match_severity,cooldown_min,max_per_day)
            SELECT ?,tenant_id,name,script_id,is_enabled,scope_type,scope_id,match_rule,match_severity,cooldown_min,max_per_day FROM automations WHERE id=1")->execute([$id]);
        $profile=self_healing_v2_profile_bind($id,mp_catalog_self_heal_profile('fix_restart_spooler'),'svc_running:Spooler');
        $p->beginTransaction(); self_healing_v2_policy_save($p,$id,$profile['policy']); $p->commit();
        approve('automation',$id);
    }
    $dispatch=automation_dispatch_candidate($id,['id'=>$id,'agent_id'=>1],$id);
    check(!empty($dispatch['ok']),'approved original fix '.$id.' dispatched');
    return [westy_workflow_for_session($p,$id),(int)$dispatch['job_id']];
};
$finishFix=static function(int $job,string $before='Running') use ($p): void {
    check(repair_execution_claim($p,$job,1),'original fix delivered');
    $json=json_encode(['name'=>'Spooler','status'=>$before,'start_type'=>'Manual'],JSON_THROW_ON_ERROR);
    // The fix ends a minute ago so a sample taken now is later. Its outcome row must be older still:
    // ck_autorunoutcome_times refuses a job that ended before its outcome row was created.
    $p->prepare("UPDATE automation_run_outcomes o JOIN automation_runs ar ON ar.id=o.automation_run_id
        SET o.created_at=UTC_TIMESTAMP()-INTERVAL 5 MINUTE WHERE ar.job_id=?")->execute([$job]);
    $p->prepare("UPDATE jobs SET status='error',exit_code=1,picked_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE,
        finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE,output=? WHERE id=?")->execute(['MP-PRESTATE-V1 '.$json,$job]);
};
$pending=static function(array $w,int $job) use ($p,$finishFix,$attempt,$session,$note): void {
    $p->beginTransaction();
    try {
        $finishFix($job);
        check(westy_repair_reconcile($p,$w)['state']==='undoing' && $attempt($w)['rollback_state']==='pending'
            && $attempt($w)['rollback_job_id']===null && $session($w)['status']==='active' && $note($w)===null,'pending keeps the case open');
        $p->commit();
    } catch (Throwable $e) { $p->rollBack(); throw $e; }
};
[$w,$job]=$newCase();
if ($policyQueue) {
    $pending($w,$job);
    $run=(int)$attempt($w)['automation_run_id'];
    $checkGate=static function() use ($p,$run): array {
        return ai_staff_defer_role_lock($p,static fn()=>ai_staff_job_scope($p,1,
            static fn()=>repair_execution_rollback_material($p,1,1,$run)));
    };
    // What approving the fix on a card leaves behind: one consumed recipe approval bound to the fix's job.
    $card=static function() use ($p,$run): void {
        $q=$p->prepare("INSERT INTO westy_queue_approvals(tenant_id,item_id,session_id,kind,subject_id,script,script_sha256,policy_sha256,
            approval_fingerprint,reason,impact,status,expires_at,decided_by,decided_at,job_id)
            SELECT 1,1,1,'recipe',ar.automation_id,j.payload,SHA2(j.payload,256),REPEAT('0',64),REPEAT('0',64),'Synthetic card',
                'Synthetic impact','consumed',UTC_TIMESTAMP()+INTERVAL 1 HOUR,1,UTC_TIMESTAMP(),j.id
            FROM automation_runs ar JOIN jobs j ON j.id=ar.job_id AND j.agent_id=ar.agent_id WHERE ar.id=?");
        $q->execute([$run]);
        check($q->rowCount()===1,'synthetic card is bound to the original fix');
    };
    if ($cardApproved) {
        $card(); $before=$jobs(); $step($w);
        $r=$attempt($w);
        check($r['state']==='failed' && $r['rollback_state']==='unavailable' && $r['rollback_reason']==='not_allowed_now'
            && $r['rollback_job_id']===null && $jobs()===$before && $session($w)['status']==='error'
            && $note($w)['summary']===$ordinary.' '.$reasons['not_allowed_now'],
            'a fix approved on a card ends unavailable, with no undo job');
        echo "PASS repair rollback after a card-approved fix ($pass checks)\n";
        return;
    }
    $isolated(static function() use ($checkGate): void {
        check(isset($checkGate()['body']),'the unchanged case is eligible for its undo');
    });
    $isolated(static function() use ($card,$checkGate): void {
        $card();
        check(($checkGate()['reason']??null)==='not_allowed_now','a fix approved on a card gets no undo at reservation');
    });
    $isolated(static function() use ($p,$checkGate): void {
        $p->exec("UPDATE client_autonomy_policies SET level_c1='auto_notify' WHERE tenant_id=1 AND client_id=1");
        check(($checkGate()['reason']??null)==='not_allowed_now','auto_notify cannot run this fix with no card, so it permits no undo');
    });
    foreach (["UPDATE westy_alert_queue_items SET session_id=NULL WHERE id=1",
        "UPDATE westy_alert_queues SET active_item_id=NULL WHERE active_tenant=1",
        "UPDATE westy_alert_queues SET status='paused' WHERE active_tenant=1"] as $mutation) {
        $isolated(static function() use ($p,$mutation,$checkGate): void {
            $p->exec($mutation);
            check(($checkGate()['reason']??null)==='not_allowed_now','installed policy requires a current selected queue item');
        });
    }
    $p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE id=1");
    $step($w); $step($w);
    $undo=(int)$attempt($w)['rollback_job_id'];
    check($undo>0 && $jobs()===2 && (int)$p->query('SELECT COUNT(*) FROM westy_queue_approvals')->fetchColumn()===0,
        'installed policy queues one exact undo after alert resolution without borrowing a human action card');
    $isolated(static function() use ($p,$undo): void {
        $p->exec("UPDATE westy_alert_queue_items SET session_id=NULL WHERE id=1");
        check(!repair_execution_claim($p,$undo,1),'installed policy requires the queue item again at delivery');
    });
    $isolated(static function() use ($p,$undo,$card): void {
        $card();
        check(!repair_execution_claim($p,$undo,1),'a fix approved on a card gets no undo at delivery');
    });
    $p->beginTransaction(); check(repair_execution_claim($p,$undo,1),'installed policy permits delivery in the selected queue'); $p->commit();
    echo "PASS repair rollback on an installed policy queue ($pass checks)\n";
    return;
}
$isolated(static function() use ($p,$w,$job,$attempt,$note,$jobs,$ordinary): void {
    $p->prepare("UPDATE jobs SET payload='changed synthetic payload' WHERE id=?")->execute([$job]);
    check(westy_repair_reconcile($p,$w)['state']==='failed' && $attempt($w)['prestate_state']===null
        && $attempt($w)['rollback_state']===null && $note($w)['summary']===$ordinary,'queued lineage failure leaves both facts NULL');
    $count=$jobs();
    $p->prepare("UPDATE jobs SET status='expired',finished_at=UTC_TIMESTAMP() WHERE id=?")->execute([$job]);
    westy_repair_fact_sweep($p); westy_repair_fact_sweep($p);
    check($attempt($w)['prestate_state']==='not_run' && $attempt($w)['rollback_state']==='not_needed'
        && $jobs()===$count && $note($w)['summary']===$ordinary,'late expiry records facts once without a job or revised escalation');
});
$isolated(static function() use ($p,$w,$job,$jobs,$finishFix,$attempt,$note,$ordinary,$reasons): void {
    $count=$jobs(); $finishFix($job,'Stopped'); westy_repair_reconcile($p,$w);
    check($attempt($w)['rollback_state']==='not_applicable' && $note($w)['summary']===$ordinary.' '.$reasons['service_not_running_before']
        && $jobs()===$count,'stopped beforehand, no undo');
});
$isolated(static function() use ($p,$w,$job,$jobs,$finishFix,$attempt): void {
    $count=$jobs(); $finishFix($job);
    $p->exec("INSERT INTO alert_state(agent_id,rule_key,last_eval_at,last_val) VALUES(1,'svc_running:Spooler',UTC_TIMESTAMP(),1)");
    westy_repair_reconcile($p,$w);
    check($attempt($w)['rollback_state']==='not_needed' && $attempt($w)['rollback_reason']==='service_running_after'
        && $jobs()===$count,'fresh running sample avoids the undo');
});
$isolated(static function() use ($p,$w,$job,$jobs,$finishFix,$attempt,$session,$note,$reasons): void {
    $count=$jobs(); $finishFix($job);
    $p->exec('UPDATE agents SET isolated=1 WHERE id=1');
    westy_repair_reconcile($p,$w);
    $r=$attempt($w);
    check($r['state']==='failed' && $r['reason']==='authority_or_ownership_changed' && $r['rollback_state']==='unavailable'
        && $r['rollback_reason']==='not_allowed_now' && $jobs()===$count && $session($w)['status']==='error'
        && str_ends_with($note($w)['summary'],$reasons['not_allowed_now']),'a fix that lost its authority is closed, never held open for an undo');
});
$p->exec("CREATE TRIGGER rollback_test_reject_fact BEFORE INSERT ON ai_actions FOR EACH ROW
    BEGIN IF NEW.action='recipe_rollback' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic recording failure'; END IF; END");
try {
    $isolated(static function() use ($p,$w,$job,$jobs,$finishFix,$attempt,$note,$reasons): void {
        $count=$jobs(); $finishFix($job); westy_repair_reconcile($p,$w);
        $current=$attempt($w);
        check($current['state']==='failed' && $current['prestate_state']===null && $current['rollback_state']===null
            && $jobs()===$count && str_ends_with($note($w)['summary'],$reasons['not_allowed_now']),
            'unrecordable pending decision rolls back its facts and preserves ordinary handoff');
    });
} finally { $p->exec('DROP TRIGGER rollback_test_reject_fact'); }
$pending($w,$job);
$isolated(static function() use ($p,$w,$jobs,$attempt,$note,$reasons): void {
    $count=$jobs(); $p->exec("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 16 MINUTE WHERE detail LIKE '% event=rollback_pending %'");
    westy_repair_rollback_outcomes($p);
    check($attempt($w)['rollback_reason']==='not_started_in_time' && $jobs()===$count
        && str_ends_with($note($w)['summary'],$reasons['not_started_in_time']),'pending timeout without a job');
});
$run=(int)$attempt($w)['automation_run_id'];
$fixReason=$attempt($w)['reason'];
$count=$jobs();
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE id=1");
$step($w); $step($w); westy_repair_reconcile($p,$w);
$undo=(int)$attempt($w)['rollback_job_id'];
$receipt=tenant_query($p,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=?',[1,$undo])->fetch();
$body=$p->prepare('SELECT payload FROM jobs WHERE id=?'); $body->execute([$undo]);
check($jobs()===$count+1 && $undo>0 && $undo!==$job && $receipt['owner_kind']==='rollback' && (int)$receipt['subject_id']===$run
    && (int)$receipt['session_id']===1 && $body->fetchColumn()===$entry['body'] && $attempt($w)['rollback_state']==='dispatched'
    && $note($w)===null && $failedEvents($w)===[],'only one exact undo even after alert resolution and repeated drivers');
$p->beginTransaction();
check($receipt['approval_fingerprint']===automation_approval_script_fingerprint(mp_lock_row($p,'scripts',2)),'receipt binds tenant undo approval');
$p->commit();

// Apply the same independent mutations immediately before both real fences.
$sql=static fn(string $query)=>static fn(array $w)=>$p->exec($query);
$onAttempt=static fn(string $field,mixed $value)=>static function(array $case) use ($p,$field,$value): void {
    $p->prepare('UPDATE westy_repair_attempts SET '.$field.'=? WHERE tenant_id=1 AND workflow_id=?')->execute([$value,$case['id']]);
};
$gates=[
    'not imported'=>['undo_not_approved',$sql("UPDATE scripts SET catalog_key=NULL WHERE id=2"),$sql("UPDATE scripts SET catalog_key='undo_start_spooler' WHERE id=2")],
    'no script approval'=>['undo_not_approved',$sql("DELETE FROM automation_approval_decisions WHERE subject_type='script' AND subject_id=2"),static fn()=>approve('script',2)],
    'import body changed'=>['undo_not_approved',$sql("UPDATE scripts SET body=CONCAT(body,' ') WHERE id=2"),
        static fn()=>$p->prepare('UPDATE scripts SET body=? WHERE id=2')->execute([$entry['body']])],
    'stored JSON changed'=>['prestate_not_recorded',$onAttempt('prestate_json','{"name":"Spooler","status":"Running","start_type":"Automatic"}'),null],
    'stored hash changed'=>['prestate_not_recorded',$onAttempt('prestate_sha256',str_repeat('0',64)),null],
    'client asks first'=>['not_allowed_now',$sql("UPDATE client_autonomy_policies SET level_c1='propose' WHERE client_id=1"),$sql("UPDATE client_autonomy_policies SET level_c1='auto' WHERE client_id=1")],
    'client Stop'=>['not_allowed_now',$sql('UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE client_id=1'),$sql('UPDATE client_autonomy_policies SET stopped_at=NULL WHERE client_id=1')],
    'role Stop'=>['not_allowed_now',$sql("UPDATE ai_staff_members SET status='stopped' WHERE role_key='l1_tech'"),$sql("UPDATE ai_staff_members SET status='active' WHERE role_key='l1_tech'")],
    'new running sample'=>['service_running_after',$sql("INSERT INTO alert_state(agent_id,rule_key,last_eval_at,last_val) VALUES(1,'svc_running:Spooler',UTC_TIMESTAMP(),1)
        ON DUPLICATE KEY UPDATE last_eval_at=UTC_TIMESTAMP(),last_val=1"),$sql("DELETE FROM alert_state WHERE agent_id=1 AND rule_key='svc_running:Spooler'")],
    'case closed'=>['not_allowed_now',static fn(array $case)=>westy_diag_session_close($p,1,(int)$case['session_id'],'error',null),null],
    'device isolated'=>['not_allowed_now',$sql('UPDATE agents SET isolated=1 WHERE id=1'),$sql('UPDATE agents SET isolated=0 WHERE id=1')],
    'device offline'=>['not_allowed_now',$sql("UPDATE agents SET presence='offline' WHERE id=1"),$sql("UPDATE agents SET presence='online' WHERE id=1")],
    'maintenance'=>['not_allowed_now',$sql("INSERT INTO maintenance_windows VALUES(1,1,'device',1,UTC_TIMESTAMP()-INTERVAL 5 MINUTE,UTC_TIMESTAMP()+INTERVAL 5 MINUTE,'none',1)"),
        $sql('DELETE FROM maintenance_windows WHERE id=1')],
    'second execution'=>['lineage_changed',static function(array $case) use ($p,$attempt): void {
        $next=(int)$p->query('SELECT MAX(id)+1 FROM jobs')->fetchColumn();
        repair_test_seed_unknown_job($p,$next,1,'synthetic historical refusal');
        $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,session_id,
            script_sha256,expires_at,refused_at) VALUES(1,1,1,?,?,?,'rollback',?,?,?,UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()-INTERVAL 1 HOUR)")
            ->execute([$case['customer_id'],$next,hash('sha256','duplicate:'.$next),$attempt($case)['automation_run_id'],$case['session_id'],str_repeat('0',64)]);
    },null],
];
$refused=static function(array $w,int $undo,string $label) use ($p,$attempt,$note,$reasons): void {
    check(!repair_execution_claim($p,$undo,1),$label.' refused at delivery');
    $q=$p->prepare('SELECT status FROM jobs WHERE id=?'); $q->execute([$undo]);
    westy_repair_reconcile($p,$w);
    check($q->fetchColumn()==='expired' && $attempt($w)['state']==='failed' && $attempt($w)['rollback_state']==='expired'
        && str_ends_with($note($w)['summary'],$reasons['undo_expired']),$label.' refusal expires the job and escalates');
};
foreach ($gates as $label=>[$why,$change]) $isolated(static function() use ($w,$undo,$label,$change,$refused): void {
    $change($w); $refused($w,$undo,$label);
});
foreach (["UPDATE jobs SET payload=CONCAT(payload,' ') WHERE id=?",
    "UPDATE repair_executions SET approval_fingerprint=REPEAT('0',64) WHERE job_id=?"] as $mutation)
    $isolated(static function() use ($p,$w,$undo,$refused,$mutation): void {
        $p->prepare($mutation)->execute([$undo]); $refused($w,$undo,'undo receipt or payload changed');
    });
$isolated(static function() use ($p,$w,$undo,$refused): void {
    $p->exec('UPDATE ai_staff_caps SET device_day_actions=1 WHERE tenant_id=1');
    $refused($w,$undo,'original delivery exhausts the device cap');
    check(tenant_query($p,"SELECT outcome FROM ai_actions WHERE tenant_id=? AND job_id=? AND phase='refused'",[1,$undo])->fetchColumn()==='ai_cap_device_day_actions',
        'the cap itself refused the undo');
});
$isolated(static function() use ($p,$w,$undo,$attempt,$note,$reasons,$failedEvents,$fixReason): void {
    $p->prepare('UPDATE repair_executions SET created_at=UTC_TIMESTAMP()-INTERVAL 16 MINUTE WHERE job_id=?')->execute([$undo]);
    westy_repair_rollback_outcomes($p);
    check($attempt($w)['rollback_state']==='unavailable' && $attempt($w)['rollback_reason']==='not_started_in_time'
        && str_ends_with($note($w)['summary'],$reasons['not_started_in_time'])
        && $failedEvents($w)===[westy_repair_event_detail($w,'failed',$fixReason)]
        && !repair_execution_claim($p,$undo,1),'a timed-out dispatched undo can never deliver later');
});
// Once the computer has the undo, silence is "no result". It is never reported as not delivered or not started.
foreach (['expired'=>"UPDATE jobs SET status='expired',finished_at=UTC_TIMESTAMP() WHERE id=?",
    'unavailable'=>'UPDATE repair_executions SET created_at=UTC_TIMESTAMP()-INTERVAL 16 MINUTE WHERE job_id=?'] as $state=>$silence)
    $isolated(static function() use ($p,$w,$undo,$attempt,$note,$reasons,$state,$silence): void {
        check(repair_execution_claim($p,$undo,1),'undo handed to the computer');
        $p->prepare($silence)->execute([$undo]);
        westy_repair_rollback_outcomes($p);
        check($attempt($w)['state']==='failed' && $attempt($w)['rollback_state']===$state && $attempt($w)['rollback_reason']==='undo_no_result'
            && str_ends_with($note($w)['summary'],$reasons['undo_no_result']),'a delivered undo that stays silent records no result ('.$state.')');
    });
$settle=static function(string $status,int $exit) use ($p,$undo): void {
    check(repair_execution_claim($p,$undo,1),'real undo delivery');
    $p->prepare('UPDATE jobs SET status=?,picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=? WHERE id=?')->execute([$status,$exit,$undo]);
    ai_staff_settle_job($p,$undo,1,$status);
};
foreach (['done','error'] as $status) $isolated(static function() use ($p,$w,$settle,$attempt,$note,$reasons,$status): void {
    $settle($status,1); westy_repair_reconcile($p,$w);
    check($attempt($w)['rollback_state']==='failed' && str_ends_with($note($w)['summary'],$reasons['undo_failed']),$status.' with exit 1');
});
$p->beginTransaction(); $settle('done',0); $p->commit();
westy_repair_reconcile($p,$w); westy_repair_reconcile($p,$w); $step($w);
check($attempt($w)['state']==='failed' && $attempt($w)['reason']===$fixReason && $attempt($w)['rollback_state']==='done'
    && $session($w)['status']==='error' && $note($w)['action']==='escalate' && $note($w)['summary']===$ordinary.' '.$reasons['undo_done']
    && $jobs()===$count+1,'successful undo closes and escalates the failed fix exactly once');
$events=tenant_query($p,"SELECT phase,action_class FROM ai_actions WHERE tenant_id=? AND job_id=? AND action='execution' ORDER BY id",[1,$undo])->fetchAll();
check(array_column($events,'phase')===['reserved','delivered','settled'] && array_unique(array_column($events,'action_class'))===['C1'],
    'one charged C1 delivery and ordinary execution history');
$facts=tenant_query($p,"SELECT action,detail FROM ai_actions WHERE tenant_id=? AND job_id=? AND phase='recorded'
    AND action IN ('recipe_rollback','recipe_rollback_outcome') ORDER BY id",[1,$job])->fetchAll(PDO::FETCH_ASSOC);
$details=array_map(static fn($row)=>json_decode($row['detail'],true,16,JSON_THROW_ON_ERROR),$facts);
check(array_column($facts,'action')===['recipe_rollback','recipe_rollback_outcome'] && array_column($details,'decision')===['pending','done']
    && $details[1]['rollback_job_id']===$undo,'one decision row and one outcome row in the ledger');
$audit=$p->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_repair'
    AND detail LIKE ? AND detail LIKE '% event=rollback!_%' ESCAPE '!' ORDER BY id");
$audit->execute([1,1,'workflow='.$w['id'].' %']);
check($audit->fetchAll(PDO::FETCH_COLUMN)===[
    westy_repair_event_detail($w,'rollback_pending','pending',$run),
    westy_repair_event_detail($w,'rollback_dispatched','pending',$run,$undo),
    westy_repair_event_detail($w,'rollback_done','undo_done',$run,$undo),
],'exact decision, dispatch and outcome audit history');
check($failedEvents($w)===[westy_repair_event_detail($w,'failed',$fixReason)],
    'the failed fix is audited once, with its own reason, when its undo ends');

foreach ($gates as $label=>[$why,$change,$restore]) {
    [$case,$original]=$newCase(); $pending($case,$original);
    $change($case);
    try {
        $before=$jobs(); $step($case);
        $r=$attempt($case);
        // A service that is running again is an outcome, not a refusal, and adds no sentence to the handoff.
        $state=$why==='service_running_after'?'not_needed':'unavailable';
        $outcome=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_repair' AND detail=?");
        $outcome->execute([1,1,westy_repair_event_detail($case,'rollback_'.$state,$why,(int)$r['automation_run_id'])]);
        check($r['state']==='failed' && $r['rollback_state']===$state && $r['rollback_reason']===$why && $r['rollback_job_id']===null
            && $jobs()===$before && $session($case)['status']==='error'
            && $note($case)['summary']===$ordinary.($reasons[$why]===''?'':' '.$reasons[$why])
            && (int)$outcome->fetchColumn()===1 && $failedEvents($case)===[westy_repair_event_detail($case,'failed',$r['reason'])],
            $label.' closed at reservation without minting');
    } finally { if ($restore) $restore($case); }
}

// One attempt that cannot be closed must not hold up the attempts behind it.
[$stuck,$stuckJob]=$newCase(); $pending($stuck,$stuckJob);
[$next,$nextJob]=$newCase(); $pending($next,$nextJob);
$p->exec("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 16 MINUTE WHERE detail LIKE '% event=rollback_pending %'");
$p->exec("CREATE TRIGGER rollback_test_stuck_attempt BEFORE UPDATE ON westy_repair_attempts FOR EACH ROW
    BEGIN IF NEW.workflow_id=".$p->quote($stuck['id'])." AND NEW.state='failed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic stuck attempt'; END IF; END");
try { westy_repair_rollback_outcomes($p); } finally { $p->exec('DROP TRIGGER rollback_test_stuck_attempt'); }
check($attempt($stuck)['state']==='undoing' && $attempt($next)['state']==='failed' && $attempt($next)['rollback_reason']==='not_started_in_time'
    && $session($next)['status']==='error','an attempt that cannot be closed does not hold up the one behind it');
westy_repair_rollback_outcomes($p);
check($attempt($stuck)['state']==='failed' && $attempt($stuck)['rollback_reason']==='not_started_in_time','the stuck attempt closes on a later pass');
echo "PASS repair rollback gates, lifecycle and receipts ($pass checks)\n";
