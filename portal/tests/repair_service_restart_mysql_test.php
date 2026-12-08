<?php
/** Real catalog import, approvals, selected queue, dispatch, delivery, monitoring and workflow handoff. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
$scenarios=['Spooler','Audiosrv','WSearch','disk','Defender','card'];
if ($argc===1) {
    // Each service gets the original undecided case and a fresh disposable database.
    foreach ($scenarios as $scenario) {
        $child=proc_open([PHP_BINARY,__FILE__,$scenario],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child)!==0) exit(1);
    }
    exit(0);
}
$scenario=$argv[1];
$queueRegression=$argc===3 && $argv[2]==='--queue-result';
if ((!$queueRegression && $argc!==2) || !in_array($scenario,$scenarios,true)) exit(2);
$cardCase=$scenario==='card';
if ($cardCase) $scenario='Audiosrv';
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';

repair_test_queue_policy($p,$customer);
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
$p->exec('ALTER TABLE scripts ADD created_by INT UNSIGNED NULL');
$catalog=mp_builtin_script_catalog();
$keys=array_merge(array_column(MP_RESTART_SERVICES,'catalog_key'),['maint_clear_temp','fix_ensure_bits_running']);
if ($scenario==='Defender') $keys[]='sec_defender_update_sigs';
$plan=mp_catalog_import_plan($catalog,$keys,mp_catalog_owned_rows_index($p->query('SELECT * FROM scripts')->fetchAll(),1));
$imported=mp_catalog_import($p,$plan,1,1);
check($imported['ok'] && $imported['created']===count($keys),'the real import creates each selected catalog script');
$catalog=array_column($catalog,null,'key');
$scripts=array_column($p->query('SELECT * FROM scripts')->fetchAll(),null,'catalog_key');
$newService=array_key_exists($scenario,MP_RESTART_SERVICES);
// Both disk rules dispatch maint_clear_temp. Its first catalog recipe is disk_pct:C:,
// so even the final strict recipe comparison in the historical proof can succeed for this control.
[$metric,$instance,$op,$threshold,$healthyValue]=match ($scenario) {
    'disk'=>['disk_pct','C:','gt',95,50.0],
    'Defender'=>['av_signature_age_days','Microsoft Defender Antivirus','gt',14,1.0],
    default=>['svc_running',$scenario,'lt',1,1.0],
};
$service=$metric==='svc_running';
$rule=$metric.':'.$instance;
$recipe=westy_repair_recipe($rule);
$key=$recipe['catalog_key'];
$script=$scripts[$key];
$aid=(int)$script['id'];
$body=$catalog[$key]['body'];
$alert=['id'=>1,'agent_id'=>1];
$setAlert=static function(string $metric,string $instance,float $threshold,string $op='lt') use ($p):void {
    $p->prepare("UPDATE alerts SET rule_key=?,metric_key=?,instance=?,compare_op=?,threshold=?,severity='critical',status='open',resolved_at=NULL WHERE id=1")
        ->execute([$metric.':'.$instance,$metric,$instance,$op,$threshold]);
};
$setAlert($metric,$instance,$threshold,$op);
if ($newService) $p->prepare("UPDATE policies SET doc_json=JSON_SET(doc_json,'$.monitor_services',JSON_ARRAY('Spooler',?)) WHERE id=1")->execute([$instance]);
$queue=repair_test_selected_queue($p,$customer,1,$rule,'Synthetic monitored condition');
$w=westy_workflow_for_session($p,1);
$session=static fn():array=>westy_diag_session_get($p,1,1);
$attempt=static fn()=>westy_repair_current_attempt($p,$w);
$jobs=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
$cards=static fn():array=>$p->query('SELECT * FROM westy_queue_approvals ORDER BY id')->fetchAll();
$event=static fn()=>json_decode((string)$p->query('SELECT pending_payload FROM westy_alert_workflows WHERE session_id=1')->fetchColumn(),true);
$setC1=static function(string $level) use ($p):void {
    $p->prepare("INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,reason,updated_at)
        VALUES(1,1,'auto',?,'propose','propose','propose','propose',1,'Synthetic C1 choice',UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE level_c1=VALUES(level_c1),revision=revision+1")->execute([$level]);
};
$setCap=static function(string $key,bool $value) use ($p):void {
    $policy=westy_policy_read($p);
    $caps=$policy['capabilities'];
    $caps[$key]=$value;
    westy_policy_save($p,1,$policy['revision'],$caps);
};
$setC1('auto');
if ($scenario!=='Spooler') {
    $profile=$catalog[$key]['self_heal'];
    $p->prepare("INSERT INTO automations VALUES(?,1,'Synthetic reviewed repair',?,1,'device',1,?,'critical',?,?)")
        ->execute([$aid,$aid,$rule,$profile['cooldown_min'],$profile['max_per_day']]);
    $bound=self_healing_v2_profile_bind($aid,$profile,$rule);
    check($bound['ok'],'selected profile binds '.$rule);
    $p->beginTransaction(); self_healing_v2_policy_save($p,$aid,$bound['policy']); $p->commit();
    approve('script',$aid); approve('automation',$aid);
}
$authority=static function() use ($p,$aid,$session):bool {
    return mp_active_tenant_write($p,1,static function() use ($p,$aid,$session):bool {
        $a=mp_lock_row($p,'automations',$aid);
        return westy_repair_authority($p,(int)$session()['id'],$a,mp_lock_row($p,'scripts',(int)$a['script_id']));
    });
};
if ($scenario==='disk') repair_fixture_allow_temp_dispatch($p,$aid,$alert,1);
check($jobs()===0 && !$cards() && $attempt()===null && $authority(),'open exact rule with approved material has authority '.$rule);
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE id=1");
$closed=automation_dispatch_candidate($aid,$alert,1);
check(empty($closed['ok']) && $closed['reason']==='skipped' && $jobs()===0 && $attempt()===null && !$cards(),
    'resolution refuses a fresh reservation before there is any run to deduplicate');
$setAlert($metric,$instance,$threshold,$op);
if ($newService) {
    $noSession=automation_dispatch_candidate($aid,$alert);
    check(empty($noSession['ok']) && $noSession['reason']==='westy_only' && $jobs()===0,'a background runner cannot skip the client decision');
    if ($scenario==='Audiosrv') {
        $presence=$p->prepare('UPDATE agents SET presence=?,last_seen_at=?,isolated=? WHERE id=1 AND tenant_id=1');
        $recent=gmdate('Y-m-d H:i:s');
        $stale=gmdate('Y-m-d H:i:s',time()-60*(1+$bound['policy']['eligible_seen_within_min']));
        foreach ([
            ['offline',$recent,0,'offline'],
            ['online',$stale,0,'offline'],
            ['online',$recent,1,'safety_blocked'],
        ] as [$status,$seen,$isolated,$cronReason]) {
            $presence->execute([$status,$seen,$isolated]);
            foreach ([false,true] as $preview) {
                foreach ([null,1] as $sid) {
                    $result=automation_dispatch_candidate($aid,$alert,$sid,$preview);
                    check($result===['ok'=>false,'reason'=>$sid===null?$cronReason:'safety_blocked']
                        && $jobs()===0 && (int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn()===0,
                        "presence=$status seen=$seen isolated=$isolated session=".($sid??'none').' preview='.(int)$preview.' refuses without reserving');
                }
            }
        }
        $presence->execute(['online',$recent,0]);
        // Same online device, selected queue, current approvals and open exact triggers for both previews.
        $p->exec("INSERT INTO alerts(agent_id,rule_key,metric_key,instance,severity,status,opened_at)
            VALUES(1,'svc_running:Spooler','svc_running','Spooler','critical','open',UTC_TIMESTAMP())");
        $spoolerAlert=['id'=>(int)$p->lastInsertId(),'agent_id'=>1];
        $spooler=automation_dispatch_candidate((int)$scripts['fix_restart_spooler']['id'],$spoolerAlert,null,true);
        $audio=automation_dispatch_candidate($aid,$alert,null,true);
        check($spooler===['ok'=>true,'reason'=>'eligible'],'sessionless Spooler reaches the eligible preview for its matching approved automation');
        check($audio===['ok'=>false,'reason'=>'westy_only'] && $jobs()===0,'the same sessionless preview requires a case for Windows Audio');
        $p->prepare('DELETE FROM alerts WHERE id=?')->execute([$spoolerAlert['id']]);
    }
    $setCap('low_risk_actions',false);
    check(!westy_repair_recipe_enabled($recipe,$p) && !$authority() && !westy_repair_step($p,$session()) && $jobs()===0 && !$cards(),
        'low-risk policy off blocks the selector, authority and actual dispatch '.$rule);
    $setCap('low_risk_actions',true); $setCap('print_repair',false);
    check(westy_repair_recipe_enabled($recipe,$p) && $authority(),'low-risk on and print off admit '.$rule);
    // A deliberately approved legacy automation for BITS is real, enabled, and matches the alert exactly.
    $bits=(int)$scripts['fix_ensure_bits_running']['id'];
    $p->prepare("INSERT INTO automations VALUES(?,1,'Synthetic manual BITS control',?,1,'device',1,'svc_running:BITS','critical',60,3)")->execute([$bits,$bits]);
    approve('script',$bits); approve('automation',$bits);
    $setAlert('svc_running','BITS',1);
    $p->exec("UPDATE westy_alert_queue_items SET rule_key='svc_running:BITS' WHERE id=1");
    check(westy_repair_recipe('svc_running:BITS')['catalog_key']==='fix_update_service_bits' && westy_repair_choices($p,$w)===[] && !westy_repair_step($p,$session()) && $jobs()===0 && !$cards(),
        'the old manual BITS automation cannot substitute for the reviewed repair and check');
    $setAlert($metric,$instance,1);
    $p->prepare('UPDATE westy_alert_queue_items SET rule_key=? WHERE id=1')->execute([$rule]);
    check($authority() && count(westy_repair_choices($p,$w))===1,'restored exact service has a real eligible choice');
    // Catalog revision comparison normalizes line endings. One additional CR must still bar the exact job.
    $crlf=preg_replace('/\n/',"\r\n",$body,1);
    $p->prepare('UPDATE scripts SET body=? WHERE id=?')->execute([$crlf,$aid]);
    approve('script',$aid); approve('automation',$aid);
    $current=mp_lock_row($p,'scripts',$aid);
    check(strlen($crlf)===strlen($body)+1 && mp_catalog_self_heal_profile_for_script($current)!==null
        && !$authority(),'one approved CR passes catalog provenance but loses exact service authority');
    $p->prepare('UPDATE scripts SET body=? WHERE id=?')->execute([$body,$aid]);
    approve('script',$aid); approve('automation',$aid);
    check($authority(),'restoring exact LF bytes restores service authority');
    mp_active_tenant_write($p,1,static function() use ($p,$aid):void {
        $automation=mp_lock_row($p,'automations',$aid);
        $script=mp_lock_row($p,'scripts',(int)$automation['script_id']);
        $automation['v2_policy']=null;
        check(!westy_repair_authority($p,1,$automation,$script),'approved current script without a bound v2 policy is ineligible');
    });
    if ($scenario==='WSearch') {
        $p->prepare('UPDATE scripts SET body=? WHERE id=?')->execute([$catalog['fix_restart_audiosrv']['body'],$aid]);
        approve('script',$aid); approve('automation',$aid);
        check(!$authority() && !westy_repair_step($p,$session()) && !$cards() && $jobs()===0,
            'approved WSearch row carrying Audiosrv bytes cannot propose or execute');
        $p->prepare('UPDATE scripts SET body=? WHERE id=?')->execute([$body,$aid]);
        approve('script',$aid); approve('automation',$aid);
        check($authority(),'the restored WSearch bytes recover authority');
    }
    $setC1('propose');
    check(westy_repair_step($p,$session()) && count($cards())===1 && $cards()[0]['status']==='pending'
        && $cards()[0]['script']===$body && $cards()[0]['job_id']===null && $jobs()===0,'C1 propose creates only the exact card');
    // Reset the synthetic proposal before testing the no-card path on this same alert.
    $p->exec('DELETE FROM westy_queue_approvals');
    $p->exec("UPDATE westy_diag_sessions SET status='active' WHERE id=1");
    $setC1('auto');
}
if ($cardCase) {
    $setC1('auto_notify');
    $GLOBALS['s4_restart_clock']=strtotime('2026-09-17 03:00:00 UTC');
    check(westy_repair_step($p,$session()) && count($cards())===1 && $jobs()===0,'auto_notify needs an action card in the restart window');
    $card=$cards()[0];
    westy_queue_decide($p,$queue,1,'admin',(int)$card['id'],$card['script_sha256'],true);
    westy_queue_approval_step($p,westy_queue_item_for_session($p,1));
    $job=(int)$cards()[0]['job_id']; $run=(int)$attempt()['automation_run_id'];
    check($jobs()===1 && $job>0 && $cards()[0]['status']==='consumed','human-approved card binds one actual job');
    $p->beginTransaction(); check(repair_execution_claim($p,$job,1),'auto_notify card permits delivery inside the window'); $p->commit();
    // The card is still live. Only 90 seconds of history have elapsed. This cannot be a sustained verification.
    $p->exec('UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 140 SECOND WHERE id=1');
    $p->exec('UPDATE westy_alert_queue_items SET started_at=UTC_TIMESTAMP()-INTERVAL 140 SECOND WHERE session_id=1');
    $p->prepare('UPDATE automation_runs SET created_at=UTC_TIMESTAMP()-INTERVAL 120 SECOND WHERE id=?')->execute([$run]);
    $p->prepare('UPDATE westy_repair_attempts SET created_at=UTC_TIMESTAMP()-INTERVAL 120 SECOND WHERE automation_run_id=?')->execute([$run]);
    $p->prepare('UPDATE automation_run_outcomes SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE automation_run_id=?')->execute([$run]);
    $p->prepare('UPDATE repair_executions SET created_at=UTC_TIMESTAMP()-INTERVAL 120 SECOND,delivered_at=UTC_TIMESTAMP()-INTERVAL 100 SECOND WHERE job_id=?')->execute([$job]);
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,created_at=UTC_TIMESTAMP()-INTERVAL 120 SECOND,
        queued_at=UTC_TIMESTAMP()-INTERVAL 120 SECOND,picked_at=UTC_TIMESTAMP()-INTERVAL 100 SECOND,finished_at=UTC_TIMESTAMP()-INTERVAL 90 SECOND WHERE id=?")->execute([$job]);
    $p->prepare('UPDATE westy_queue_approvals SET created_at=UTC_TIMESTAMP()-INTERVAL 130 SECOND,decided_at=UTC_TIMESTAMP()-INTERVAL 125 SECOND,
        expires_at=UTC_TIMESTAMP()+INTERVAL 770 SECOND WHERE job_id=?')->execute([$job]);
    $p->exec("UPDATE alerts SET opened_at=UTC_TIMESTAMP()-INTERVAL 5 MINUTE,status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 10 SECOND WHERE id=1");
    foreach (['current','policy hash','card expiry','restart window','current'] as $control) {
        $p->beginTransaction();
        try {
            if ($control==='policy hash') $p->exec("UPDATE westy_queue_approvals SET policy_sha256=REPEAT('0',64) WHERE job_id=$job");
            if ($control==='card expiry') $p->exec("UPDATE westy_queue_approvals SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE job_id=$job");
            if ($control==='restart window') $GLOBALS['s4_restart_clock']=strtotime('2026-09-17 18:00:00 UTC');
            $result=westy_repair_reconcile($p,$w);
            check($result['state']===($control==='current'?'observing':'failed') && $result['verified_at']===null && $jobs()===1,
                'resolved alert does not waive the current card or restart hours: '.$control);
        } finally {
            $p->rollBack();
            $GLOBALS['s4_restart_clock']=strtotime('2026-09-17 03:00:00 UTC');
        }
    }
    return;
}
if ($scenario==='disk') {
    check((automation_dispatch_candidate($aid,$alert,1)['reason']??null)==='recipe_not_allowed' && $jobs()===0,
        'the historical disk comparison needs a client allow before its real C1 repair');
    $p->prepare("INSERT INTO audit_log(tenant_id,user_id,actor_type,action,detail) VALUES(1,1,'user','client_recipe_allow',?)")
        ->execute([westy_recipe_allow_detail(1,$key,MP_SCRIPT_CATALOG_PINS[$key],'allowed')]);
}
check(westy_repair_step($p,$session()) && !$cards() && $jobs()===1 && $attempt()['state']==='dispatched',
    'C1 auto dispatches exactly one job with no card '.$rule);
$run=(int)$attempt()['automation_run_id'];
$q=$p->prepare('SELECT job_id FROM automation_runs WHERE id=?'); $q->execute([$run]); $job=(int)$q->fetchColumn();
$q=$p->prepare('SELECT * FROM repair_executions WHERE job_id=? AND tenant_id=1'); $q->execute([$job]); $receipt=$q->fetch();
check(ai_staff_execution_recipe($p,$receipt,$body)===$recipe && ai_staff_execution_class($p,$receipt)==='C1','exact job has the C1 identity for '.$rule);
$canonical=static fn(string $type):string=>'MP-PRESTATE-V1 '.json_encode(['name'=>$instance,'status'=>'Stopped','start_type'=>$type],JSON_THROW_ON_ERROR);
$rollbackCase=static function(callable $case) use ($p):void {
    global $remote;
    $remote='working';
    $p->beginTransaction();
    try { $case(); } finally { $p->rollBack(); $remote='working'; }
};
$serviceAdvice=[
    'Manual'=>"Nothing was changed: the service is not set to start automatically on this computer. Remove it from this computer's watched services, or set it to Automatic if it should always run.",
    'missing'=>"The fix stopped before it changed anything. If this service is not installed on this computer, remove it from this computer's watched services.",
];
$checkNoAdvice=static function(?array $note,string $label) use ($serviceAdvice):void {
    $summary=$note['summary']??'';
    check(($note['action']??null)==='escalate' && $summary!==''
        && !str_contains($summary,$serviceAdvice['Manual']) && !str_contains($summary,$serviceAdvice['missing']),
        'the escalation carries neither service diagnosis for '.$label);
};
if ($newService) {
    foreach (['Manual','missing','invalid','Automatic'] as $type) {
        $rollbackCase(static function() use ($type,$p,$job,$w,$attempt,$event,$canonical,$serviceAdvice):void {
            check(repair_execution_claim($p,$job,1),'real delivery for failed fix '.$type);
            $output=match($type){'missing'=>'Synthetic untrusted text','invalid'=>'MP-PRESTATE-V1 {}',default=>$canonical($type)};
            $p->prepare("UPDATE jobs SET status='error',picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=1,output=? WHERE id=?")->execute([$output,$job]);
            $result=westy_repair_reconcile($p,$w);
            $a=$attempt(); $note=$event();
            $pre=match($type){'missing'=>'missing','invalid'=>'invalid',default=>'captured'};
            $advice=isset($serviceAdvice[$type])?' '.$serviceAdvice[$type]:'';
            check($result['state']==='failed' && $a['prestate_state']===$pre && $a['rollback_state']==='none_declared'
                && $a['rollback_reason']==='restart_not_reversible' && $a['rollback_job_id']===null && $note['action']==='escalate'
                && $note['summary']==='The repair did not produce verified sustained recovery. Frankie must review the saved attempt.'
                    .westy_repair_failure_note($pre,'restart_not_reversible').$advice,'fixed escalation and no undo for '.$type);
        });
    }
    // Keep a previously captured Manual fact that would produce D8 on its own. This tests
    // delivery and lineage at escalation even when the pre-state parser cannot mask either guard.
    foreach (['changed lineage','lost delivery receipt'] as $fault) {
        $rollbackCase(static function() use ($fault,$p,$job,$rule,$w,$attempt,$event,$canonical,$serviceAdvice,$checkNoAdvice):void {
            check(repair_execution_claim($p,$job,1),'claim before recording the Manual pre-state for '.$fault);
            $p->prepare("UPDATE jobs SET status='error',picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=1,output=? WHERE id=?")
                ->execute([$canonical('Manual'),$job]);
            $r=$attempt();
            westy_repair_record_facts($p,$w,$r,westy_repair_evidence($p,$w,$r),$r['state']);
            $r=$attempt();
            check($r['state']==='dispatched' && $r['prestate_state']==='captured'
                && westy_repair_service_failure_note($rule,$r,'error',1)===' '.$serviceAdvice['Manual'],
                'the undecided attempt already has validated advice-eligible facts before '.$fault);
            if ($fault==='changed lineage') {
                $p->prepare("UPDATE repair_executions SET script_sha256=REPEAT('0',64) WHERE job_id=?")->execute([$job]);
            } else {
                $p->prepare('UPDATE repair_executions SET delivered_at=NULL WHERE job_id=?')->execute([$job]);
                $p->prepare("UPDATE jobs SET status='expired',picked_at=NULL,exit_code=NULL WHERE id=?")->execute([$job]);
            }
            $e=westy_repair_evidence($p,$w,$r);
            check($fault==='changed lineage'
                ? !$e['lineage_valid'] && $e['delivered_at']!==null && $e['job_status']==='error'
                : $e['lineage_valid'] && $e['delivered_at']===null && $e['job_status']==='expired',
                'the failed job isolates '.$fault);
            check(westy_repair_reconcile($p,$w)['state']==='failed','the damaged receipt cannot verify the fix for '.$fault);
            $checkNoAdvice($event(),$fault);
        });
    }
}
// Refuse delivery on a cleared alert even while its original, legitimately reserved job is still queued.
$rollbackCase(static function() use ($p,$job,$w,$attempt,$jobs,$newService,$event,$checkNoAdvice):void {
    $p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE id=1");
    check(!repair_execution_claim($p,$job,1),'closed alert refuses the undelivered reservation');
    check($p->query("SELECT status FROM jobs WHERE id=$job")->fetchColumn()==='expired'
        && $p->query("SELECT delivered_at FROM repair_executions WHERE job_id=$job")->fetchColumn()===null,'expired job has no delivery');
    check(westy_repair_reconcile($p,$w)['state']==='failed' && $attempt()['verified_at']===null && $jobs()===1,'expired unsent fix never verifies');
    if ($newService) $checkNoAdvice($event(),'an expired job that was never delivered');
});
$p->beginTransaction();
check(repair_execution_claim($p,$job,1),'open alert permits the same real endpoint claim');
$p->commit();
$ledger=tenant_query($p,"SELECT action_class FROM ai_actions WHERE tenant_id=? AND job_id=? AND phase='delivered'",[1,$job])->fetchColumn();
check($ledger==='C1','delivered action is recorded as C1');
$proofRows=static function() use ($p,$job,$receipt):array {
    // Fetch by the original generation even in the wrong-job control so the product predicate
    // must reject the foreign receipt; a missing fixture lookup must never decide the assertion.
    $q=$p->prepare('SELECT * FROM repair_executions WHERE generation=? AND tenant_id=1');
    $q->execute([$receipt['generation']]); $r=$q->fetch();
    $j=$p->query("SELECT * FROM jobs WHERE id=$job")->fetch();
    $agent=$p->query('SELECT * FROM agents WHERE id=1')->fetch();
    return [$r,$j,$agent];
};
$matches=static function(bool $checkAuthority=false) use ($p,$proofRows,$run):bool {
    [$r,$j,$agent]=$proofRows();
    if ($checkAuthority) return westy_queue_service_observation_approval($p,$r,$j,$agent,$run);
    return westy_queue_service_observation_matches($p,westy_queue_item_for_session($p,1),$r,$j,$agent,$run);
};
$executionAuthority=static function() use ($p,$proofRows,$run):bool {
    [$r,$j,$agent]=$proofRows();
    return repair_execution_check_authority($p,$r,$j,$agent,null,null,$run);
};
if ($service) {
    $rollbackCase(static function() use ($p,$job,$w,$attempt,$matches,$jobs):void {
        $p->prepare("UPDATE jobs j JOIN repair_executions ex ON ex.job_id=j.id
            SET j.status='done',j.exit_code=0,j.picked_at=ex.delivered_at,j.finished_at=UTC_TIMESTAMP() WHERE j.id=?")->execute([$job]);
        $e=westy_repair_evidence($p,$w,$attempt());
        check($e['lineage_valid'] && $e['delivered_at']!==null && $e['job_status']==='done' && $e['alert_status']==='open' && !$matches(),
            'the open alert alone keeps this completed service job outside the historical proof');
        $result=westy_repair_reconcile($p,$w);
        check(in_array($result['state'],['observing','dispatched'],true) && $attempt()['verified_at']===null && $jobs()===1,
            'ordinary authority continues observing the delivered job while its alert is still open');
    });
}
repair_test_recovered_job($p,$w,$job,$rule,$healthyValue,$service?$canonical('Automatic'):'Synthetic successful repair');
if (!$service) {
    $rollbackCase(static function() use ($p,$w,$attempt,$matches,$rule):void {
        $r=$attempt();
        $e=westy_repair_evidence($p,$w,$r);
        $q=$p->prepare('SELECT observed_at,healthy FROM repair_observations WHERE generation=? AND observed_at>? ORDER BY observed_at');
        $q->execute([$e['generation'],$e['finished_at']]); $e['samples']=$q->fetchAll(PDO::FETCH_ASSOC);
        check($e['lineage_valid'] && $e['delivered_at']!==null && $e['job_status']==='done' && (string)$e['exit_code']==='0'
            && $e['alert_status']==='resolved' && $e['outcome_state']==='healed' && westy_repair_recovery($r,$e,time())['state']==='verified',
            'ordinary recovery has a complete successful monitoring window for '.$rule);
        check(!$matches(),'a delivered successful non-service job cannot enter the historical service proof for '.$rule);
    });
}
if ($queueRegression || !$service) {
    $outcome=westy_repair_reconcile($p,$w);
    if (!$service) check($outcome['state']==='failed' && $outcome['reason']==='authority_or_ownership_changed'
        && $attempt()['verified_at']===null && $event()['action']==='escalate' && $jobs()===1,'non-service recovery keeps the resolved-alert refusal for '.$rule);
    if ($queueRegression) echo json_encode(['state'=>$outcome['state'],'reason'=>$outcome['reason'],'action'=>$event()['action'],
        'job_count'=>$jobs(),'history_verified'=>$attempt()['verified_at']!==null],JSON_THROW_ON_ERROR)."\n";
    return;
}
$redispatch=automation_dispatch_candidate($aid,$alert,1);
check(empty($redispatch['ok']) && $redispatch['reason']==='skipped' && $jobs()===1 && $attempt()['state']==='dispatched',
    'fresh dispatch attempt on the resolved alert is refused before reconciling the existing job');
// Give the selection control a real sibling. Both twins see it; only the queue's selection moves.
$p->exec("INSERT INTO alerts(agent_id,rule_key,metric_key,instance,severity,status,opened_at)
    VALUES(1,'mem_pct','mem_pct','','critical','open',UTC_TIMESTAMP())");
$otherAlert=(int)$p->lastInsertId();
$p->prepare("INSERT INTO westy_alert_queue_items(tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,device_name,alert_message)
    SELECT tenant_id,queue_id,2,?,agent_id,client_id,customer_id,'mem_pct',device_name,'Synthetic second item'
    FROM westy_alert_queue_items WHERE id=1")->execute([$otherAlert]);
$otherItem=(int)$p->lastInsertId();

// Observe what the reconciler actually fetched. Its evidence join and the queue's later device
// checks also reject archives, so the final state alone cannot prove this locking read.
final class ServiceRestartAgentRead extends PDOStatement
{
    protected function __construct(private ArrayObject $agentIds) {}

    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed
    {
        $row=parent::fetch($mode,$cursorOrientation,$cursorOffset);
        if (str_starts_with($this->queryString,'SELECT * FROM agents WHERE id=? AND tenant_id=?')
            && basename(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['file']??'')==='westy_repair.php') {
            $this->agentIds[]=$row===false?null:(int)$row['id'];
        }
        return $row;
    }
}
$reconcileAgentRead=static function(?int $expectedId) use ($p,$w):array {
    $agentIds=new ArrayObject();
    $original=$p->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ServiceRestartAgentRead::class,[$agentIds]]);
    try {
        $result=westy_repair_reconcile($p,$w);
    } finally {
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,$original);
    }
    check($agentIds->getArrayCopy()===[$expectedId],$expectedId===null
        ? 'the reconciler device lookup itself excludes the archived agent'
        : 'the reconciler device lookup returns the active case agent');
    return $result;
};
$verified=static function() use ($job,$jobs,$attempt,$event,$matches,$executionAuthority,$reconcileAgentRead):void {
    check($matches() && $matches(true),'delivered service matches the active case with current queue approval');
    check($executionAuthority(),'the original receipt passes the locked execution authority check');
    $result=$reconcileAgentRead(1);
    $note=$event();
    check($result['state']==='verified' && $attempt()['verified_at']!==null && $note['action']==='resolve' && $note['job_id']===$job
        && !empty($note['job_completed_at']) && !empty($note['alert_resolved_at'])
        && $note['verification_method']==='agent_job_and_alert_recovery' && preg_match('/\A[a-f0-9]{64}\z/',$note['evidence_sha256'])===1
        && $jobs()===1,'full monitoring window resolves the workflow with evidence for exactly one job');
};
$rollbackCase($verified);
// Each mutation is made before Westy decides; the complete healthy window and successful twin
// come from the very same committed run. Some conditions also have an independent evidence check.
$controls=[
    'job error'=>[true,static fn()=>$p->exec("UPDATE jobs SET status='error',exit_code=1 WHERE id=$job")],
    'job error with zero exit'=>[true,static fn()=>$p->exec("UPDATE jobs SET status='error' WHERE id=$job")],
    'nonzero completed job'=>[true,static fn()=>$p->exec("UPDATE jobs SET exit_code=1 WHERE id=$job")],
    'no delivery'=>[true,static fn()=>$p->exec("UPDATE repair_executions SET delivered_at=NULL WHERE job_id=$job")],
    'refused receipt'=>[true,static fn()=>$p->exec("UPDATE repair_executions SET refused_at=UTC_TIMESTAMP() WHERE job_id=$job")],
    'trigger instance alone'=>[true,static fn()=>$p->exec("UPDATE automation_run_outcomes SET trigger_instance='Other' WHERE automation_run_id=$run")],
    'trigger metric alone'=>[true,static fn()=>$p->exec("UPDATE automation_run_outcomes SET trigger_metric_key=UPPER(trigger_metric_key) WHERE automation_run_id=$run")],
    'trigger rule alone'=>[true,static fn()=>$p->exec("UPDATE automation_run_outcomes SET trigger_rule_key=UPPER(trigger_rule_key) WHERE automation_run_id=$run")],
    'wrong receipt device'=>[true,static fn()=>$p->exec("UPDATE repair_executions SET agent_id=2 WHERE job_id=$job")],
    'receipt after finish'=>[true,static fn()=>$p->exec("UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP() WHERE job_id=$job")],
    'different selected item'=>[false,static fn()=>$p->prepare('UPDATE westy_alert_queues SET active_item_id=? WHERE id=?')->execute([$otherItem,$queue])],
    'archived device'=>[false,static fn()=>$p->exec('UPDATE agents SET is_archived=1 WHERE id=1')],
    'Stop after delivery'=>[false,static fn()=>westy_queue_control($p,$queue,1,'admin','stop')],
    'human takeover'=>[false,static function():void { $GLOBALS['remote']='human_owned'; }],
    'capability revoked'=>[false,static fn()=>$setCap($newService?'low_risk_actions':'print_repair',false)],
    'sponsor revoked'=>[false,static fn()=>$p->exec('UPDATE westy_tenant_sponsors SET revoked_at=UTC_TIMESTAMP(),revoked_by=1 WHERE tenant_id=1')],
    'C1 lowered'=>[false,static fn()=>$setC1('propose')],
    'approval fingerprint changed'=>[false,static fn()=>$p->exec("UPDATE repair_executions SET approval_fingerprint=REPEAT('0',64) WHERE job_id=$job")],
    'wrong receipt job'=>[true,static function() use ($p,$job):void {
        repair_test_seed_unknown_job($p,91001,1,'Synthetic separate job');
        $p->prepare('UPDATE repair_executions SET job_id=91001 WHERE job_id=?')->execute([$job]);
    }],
    'one changed payload byte'=>[true,static function() use ($p,$job,$run,$body):void {
        // Preserve both recorded hashes. The current canonical catalog must independently veto these bytes.
        $altered=$body.' '; $sha=hash('sha256',$altered);
        $p->prepare('UPDATE jobs SET payload=? WHERE id=?')->execute([$altered,$job]);
        $p->prepare('UPDATE repair_executions SET script_sha256=? WHERE job_id=?')->execute([$sha,$job]);
        $p->prepare('UPDATE westy_repair_attempts SET script_sha256=? WHERE automation_run_id=?')->execute([$sha,$run]);
    }],
];
foreach ($controls as $label=>[$breaksEvidence,$change]) {
    $rollbackCase(static function() use ($p,$w,$attempt,$event,$matches,$executionAuthority,$reconcileAgentRead,$label,$breaksEvidence,$change):void {
        check($attempt()['state']==='dispatched' && $matches() && $matches(true),'positive history and approval immediately before '.$label);
        if ($label==='human takeover') check(westy_workflow_can_work($p,(int)$w['session_id']),'a working receiver grants current workflow ownership');
        $change();
        if ($breaksEvidence) check(!$matches(),'observation proof refuses '.$label);
        if (in_array($label,['different selected item','Stop after delivery','capability revoked','sponsor revoked','C1 lowered'],true)) {
            check($matches(),'historical job proof survives '.$label);
            check(!$matches(true),'current queue approval refuses '.$label);
        }
        if ($label==='approval fingerprint changed') {
            check($matches(true) && !$executionAuthority(),'current queue approval still passes but locked execution authority refuses the changed fingerprint');
        }
        if ($label==='human takeover') {
            // The ownership probe stores the receiver's answer. Undo that read's writes so
            // reconcile must independently discover the takeover from the same working local case.
            $p->exec('SAVEPOINT before_ownership_probe');
            check(!westy_workflow_can_work($p,(int)$w['session_id'])
                && westy_workflow_for_session($p,(int)$w['session_id'])['remote_state']==='human_owned','the workflow ownership check refuses the human-owned receiver reply');
            $p->exec('ROLLBACK TO SAVEPOINT before_ownership_probe');
            $p->exec('RELEASE SAVEPOINT before_ownership_probe');
        }
        if ($label==='archived device') check(!westy_repair_evidence($p,$w,$attempt())['lineage_valid'],'archived device supplies no run lineage');
        $result=$label==='archived device'?$reconcileAgentRead(null):westy_repair_reconcile($p,$w);
        if ($label==='human takeover') check($result['reason']==='authority_or_ownership_changed'
            && westy_workflow_for_session($p,(int)$w['session_id'])['remote_state']==='human_owned','reconciliation independently rechecks the receiver and fails execution authority');
        check($result['state']==='failed' && $attempt()['verified_at']===null && ($event()['action']??null)!=='resolve',
            'no verified attempt or workflow resolution after '.$label);
    });
}
$rollbackCase($verified);
echo "PASS service recovery and independent authority controls for $rule\n";
