<?php
/** One disposable database per case. Never starts an endpoint process or contacts a customer. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$modes = ['auto','card','refused'];
if ($argc === 1) {
    foreach ($modes as $mode) {
        $child = proc_open([PHP_BINARY,__FILE__,$mode],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child)!==0) exit(1);
    }
    exit(0);
}
if ($argc!==2 || !in_array($argv[1],$modes,true)) exit(2);
$mode=$argv[1];
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once __DIR__.'/repair_standing_fixture.php';
require_once $root.'/lib/script_metric.php';
require_once $root.'/lib/westy_cleanup_stop.php';

$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
repair_test_queue_policy($p,$customer);
foreach (['2026-11-21_recipe_prestate.sql','2026-11-20_standing_script_approval.sql','2026-07-29_phase6a_script_signal.sql',
          '2026-07-01_phase2_telemetry.sql','2026-07-01_phase2_alerting.sql'] as $file) mp_test_execute_sql_file($p,mp_test_migration($file));
$p->exec('ALTER TABLE alert_deliveries ADD tenant_id INT UNSIGNED NOT NULL');
$p->exec('ALTER TABLE scripts ADD created_by INT UNSIGNED NULL');
$p->exec("ALTER TABLE agents ADD agent_uid VARCHAR(64) NOT NULL DEFAULT 'fixture-device', ADD target_version VARCHAR(20), ADD update_held INT DEFAULT 0");
// Install the actual cleanup Stop table without enabling unrelated hardware fixtures.
$hardware=file_get_contents(mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
check(preg_match('/^CREATE TABLE westy_device_cleanup_stops \([\s\S]*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/m',$hardware,$definition)===1,'real device Stop schema');
$p->exec($definition[0]);
$GLOBALS['CONFIG']['alerts']=['enabled'=>true];

$metric='custom_component_cleanup_due';
$rule=$metric.':C:';
$keys=['diag_system_drive_cleanup_due','fix_component_cleanup_low_disk'];
$catalog=mp_builtin_script_catalog();
$plan=mp_catalog_import_plan($catalog,$keys,mp_catalog_owned_rows_index($p->query('SELECT * FROM scripts')->fetchAll(),1));
$import=mp_catalog_import($p,$plan,1,1);
check($import['ok'] && $import['created']===2,'both reviewed scripts imported through the ordinary library');
$scripts=array_column($p->query('SELECT * FROM scripts')->fetchAll(),null,'catalog_key');
[$diag,$fix]=[$scripts[$keys[0]],$scripts[$keys[1]]];
$starting=array_keys(automation_standing_starting_items($p,null,['medium'])['medium']);
repair_test_set_standing($p,'medium',0,implode(',',$starting));
$p->prepare('UPDATE script_schedules SET script_id=? WHERE id=1')->execute([$diag['id']]);
approve('schedule',1);
$add=$p->prepare("INSERT INTO automations VALUES(?,1,'Synthetic repair',?,1,'device',1,?,'critical',?,1)");
foreach ([2,3] as $id) {
    $profile=mp_catalog_self_heal_profile($fix['catalog_key']);
    $add->execute([$id,$fix['id'],$rule,$profile['cooldown_min']]);
    $bound=self_healing_v2_profile_bind($id,$profile,$rule);
    check($bound['ok'],'v2 accepts every requested limit');
    $p->beginTransaction(); self_healing_v2_policy_save($p,$id,$bound['policy']); $p->commit();
    approve('automation',$id);
}
// Two approved legacy substring rules: one carries the fix and one carries an unrelated script.
foreach ([4=>$fix['id'],5=>1] as $id=>$scriptId) { $add->execute([$id,$scriptId,'custom_',60]); approve('automation',$id); }
$p->prepare("UPDATE alerts SET metric_key=?,instance='C:',rule_key=?,compare_op='gte',threshold=1 WHERE id=1")->execute([$metric,$rule]);
$queue=repair_test_selected_queue($p,$customer,1,$rule,'Synthetic drive check');
$w=westy_workflow_for_session($p,1);
$jobs=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
$attempt=static fn()=>westy_repair_current_attempt($p,$w);
$item=static fn():array=>westy_queue_item_for_session($p,1);
$event=static fn()=>json_decode((string)westy_workflow_for_session($p,1)['pending_payload'],true);
$cards=static fn():array=>$p->query('SELECT * FROM westy_queue_approvals ORDER BY id')->fetchAll();
$dispatch=static fn(int $id=2,?int $sid=1,bool $preview=false,int $alert=1):array=>
    automation_dispatch_candidate($id,['id'=>$alert,'agent_id'=>1],$sid,$preview);
$level=static function(string $c2) use ($p):void {
    $p->prepare("INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,reason,updated_at)
        VALUES(1,1,'auto','auto','propose',?,'propose','propose',1,'Synthetic client decision',UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE level_c2=VALUES(level_c2),revision=revision+1")->execute([$c2]);
};
$cap=static function(bool $enabled) use ($p):void {
    $policy=westy_policy_read($p); $caps=$policy['capabilities']; $caps['component_cleanup']=$enabled;
    westy_policy_save($p,1,$policy['revision'],$caps);
};
$trial=static function(callable $test) use ($p):void {
    $p->beginTransaction();
    try { $test(); } finally { $p->rollBack(); $GLOBALS['remote']='working'; }
};
$p->exec("INSERT INTO maintenance_windows(id,tenant_id,scope_type,scope_id,starts_at,ends_at,recurrence,is_enabled)
    VALUES(1,1,'device',1,UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()+INTERVAL 2 HOUR,'none',0)");
$window=static fn(bool $on)=>$p->prepare('UPDATE maintenance_windows SET is_enabled=? WHERE id=1')->execute([(int)$on]);
$stop=static fn(bool $on,int $revision)=>mp_cleanup_save_stop($p,1,1,$on,$revision,'Synthetic cleanup instruction','Disposable test');
if ($mode==='auto') {
    $trial(static function() use ($p,$diag,$metric,$rule):void {
        $p->exec("INSERT INTO agents(id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence)
            SELECT 3,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence FROM agents WHERE id=1");
        $p->exec("INSERT INTO alerts(agent_id,rule_key,metric_key,instance,severity,status,opened_at)
            VALUES(3,'disk_pct:C:','disk_pct','C:','critical','open',UTC_TIMESTAMP())");
        $wire="MP-METRIC: $metric=1";
        repair_test_seed_unknown_job($p,73,3,$diag['body']);
        $p->prepare("UPDATE jobs SET status='done',exit_code=0,output=? WHERE id=73")->execute([$wire]);
        $sample=$p->prepare('SELECT instance,value FROM agent_metric_samples WHERE agent_id=3 AND metric_key=?');
        $values=static function() use ($sample,$metric):array { $sample->execute([$metric]); return $sample->fetchAll(); };
        script_metric_handle_completion($p,73,3,'done',$wire);
        check(!$values(),'an ad-hoc job with the exact check cannot inject the series');
        $p->prepare('INSERT INTO script_dispatch_links(job_id,schedule_id,script_id,agent_id) VALUES(73,1,?,3)')->execute([$diag['id']]);
        foreach ([[$diag['body'].' ',0],[$diag['body'],1],[$diag['body'],null]] as [$payload,$exit]) {
            $p->prepare('UPDATE jobs SET payload=?,exit_code=? WHERE id=73')->execute([$payload,$exit]);
            script_metric_handle_completion($p,73,3,'done',$wire);
            check(!$values(),'a different saved body or missing/failed exit cannot write scheduled evidence');
        }
        $p->exec('UPDATE jobs SET exit_code=0 WHERE id=73');
        script_metric_handle_completion($p,73,3,'done',$wire);
        $rows=$values();
        check(count($rows)===1 && $rows[0]['instance']==='C:' && (float)$rows[0]['value']===1.0,'the scheduled completion records the server-owned drive instance');
        $open=$p->prepare("SELECT rule_key FROM alerts WHERE agent_id=3 AND status='open' AND severity='critical' ORDER BY rule_key");
        $open->execute();
        check($open->fetchAll(PDO::FETCH_COLUMN)===[$rule,'disk_pct:C:'],'both the new alert and the original disk alert remain open');
    });
}
$level('auto');
check(westy_policy_read($p)['revision']===0 && !$dispatch()['ok'] && $jobs()===0,'no stored workspace policy cannot mint');
$cap(false);
check(!$dispatch()['ok'] && $jobs()===0,'explicit capability off cannot mint');
check($dispatch(2,null)['reason']==='safety_blocked','a disabled cleanup capability also blocks the exact recipe without a session');
$cap(true);
$level('off');
check($dispatch(2,null)['reason']==='safety_blocked','a client with C2 off cannot use the recipe even in a case');
$level('auto');
check($dispatch(2,1,true)['ok'] && $dispatch(3,1,true)['ok'],'both approved exact automations eligible with the medium standing script policy');
$setCap=$p->prepare('UPDATE automations SET max_per_day=? WHERE tenant_id=? AND id=?');
$setCap->execute([$profile['max_per_day']+1,1,2]);
try {
    foreach ([null,1] as $sid) {
        $denial=$dispatch(2,$sid);
        check(!$denial['ok'] && $denial['reason']==='malformed' && $jobs()===0,'profile drift is reported with or without a case');
    }
} finally { $setCap->execute([$profile['max_per_day'],1,2]); }
foreach ([2,4,5] as $id) {
    $denial=$dispatch($id,null);
    check(!$denial['ok'] && $denial['reason']===($id===2?'westy_only':'safety_blocked') && $jobs()===0,'cron distinguishes the exact recipe from a substring automation '.$id);
}
check(!$dispatch(4)['ok'] && !$dispatch(5)['ok'] && $jobs()===0,'a case cannot dispatch an approved substring automation');
$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,severity,status,opened_at)
    VALUES(9,1,'custom_fixture_issue','custom_fixture_issue','critical','open',UTC_TIMESTAMP())");
check($dispatch(4,null,false,9)['reason']==='safety_blocked' && $jobs()===0,'the cleanup catalog key cannot run for another matching alert');
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE id=9");
$stop(true,0);
check(mp_cleanup_payload_stopped($p,1,$fix['body']) && !mp_cleanup_payload_stopped($p,1,$diag['body']) && !$dispatch()['ok'] && $jobs()===0,
    'device Stop blocks the fix by payload and at dispatch while its diagnostic remains available');
$stop(false,1);
$window(true);
check(!$dispatch()['ok'] && !$dispatch(2,1,true)['ok'] && $jobs()===0,'active maintenance blocks both reservation and preview');
$window(false);
$level($mode==='card'?'propose':'auto');
$session=westy_diag_session_get($p,1,1);
if ($mode==='card') {
    check(!$dispatch()['ok'] && $jobs()===0,'propose requires an exact human decision');
    check(westy_repair_step($p,$session) && $jobs()===0 && count($cards())===1 && $cards()[0]['status']==='pending','one proposal and no job');
    $card=$cards()[0];
    check($card['impact']==='Runs Windows component store cleanup (DISM) on this computer. It can take 30 minutes or more and slow the computer while it runs. Older versions of updated Windows components are removed, so some installed updates can no longer be uninstalled. This cannot be undone.',
        'the proposal discloses duration, impact and irreversibility');
    westy_queue_decide($p,$queue,1,'admin',(int)$card['id'],$card['script_sha256'],true);
    check(westy_queue_approval_step($p,$item()),'the exact approved proposal dispatches');
} else {
    check(westy_repair_step($p,$session) && !$cards(),'automatic cleanup uses C2 without a card');
}
$run=(int)$attempt()['automation_run_id'];
$q=$p->prepare('SELECT job_id FROM automation_runs WHERE id=?'); $q->execute([$run]); $job=(int)$q->fetchColumn();
check($jobs()===1 && $job>0 && ($mode!=='card' || ($cards()[0]['status']==='consumed' && (int)$cards()[0]['job_id']===$job)),
    'one durable reservation and job with exact card lineage');
if ($mode==='auto') {
    $retry=$dispatch(2,1,true);
    check($retry['reason']==='reconciled' && (int)$retry['job_id']===$job && $jobs()===1,'same reservation is idempotent');
}
$trial(static function() use ($p,$job,$fix,$window):void {
    $window(true);
    $ctx=self_healing_v2_claim_context_lock($p,$job,1);
    $g=automation_approval_claim_gates_locked($p,2,$ctx['approval_fingerprint']); $now=time();
    $g['master_enabled']=automation_enabled(); $g['maintenance_active']=self_healing_v2_maintenance_active($p,2,1,$now);
    $d=self_healing_v2_claim_decision($ctx,$g,$now,$fix['body']);
    check(!$d['allow'] && $d['reason_code']==='claim_maintenance','v2 claim refuses the exact cleanup in maintenance');
    check(!repair_execution_claim($p,$job,1),'the separate execution receipt also refuses in maintenance');
});
$trial(static function() use ($p,$job,$stop,$fix):void {
    $stop(true,2);
    check(mp_cleanup_payload_stopped($p,1,$fix['body']) && !repair_execution_claim($p,$job,1),'Stop after mint prevents delivery');
});
$window($mode==='refused');
$p->beginTransaction();
$delivered=repair_execution_claim($p,$job,1);
check($delivered===($mode!=='refused'),'claim matches the current maintenance state');
if ($delivered) {
    $q=tenant_query($p,"SELECT action_class FROM ai_actions WHERE tenant_id=? AND job_id=? AND phase='delivered'",[1,$job]);
    check($q->fetchColumn()==='C2','the actual delivered job is recorded as C2');
}
$p->commit();
$window(false);
$prestate='MP-PRESTATE-V1 {"kind":"component_cleanup","free_bytes":4294967296,"size_bytes":107374182400,"candidate_bytes":0,"restart_pending":false,"servicing_busy":false}';
$at=static fn(int $t):string=>gmdate('Y-m-d H:i:s',$t);
if ($delivered) {
    $trial(static function() use ($p,$w,$job,$window):void {
        $p->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$job]);
        $window(true);
        $next=westy_repair_reconcile($p,$w);
        check($next['state']==='failed' && $next['reason']==='authority_or_ownership_changed','current maintenance also blocks reconciliation');
    });
    $trial(static function() use ($p,$w,$run,$job,$event,$jobs):void {
        $p->prepare('UPDATE automation_run_outcomes SET created_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE automation_run_id=?')->execute([$run]);
        $p->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE id=?")->execute([$job]);
        $next=westy_repair_reconcile($p,$w);
        check($next['state']==='failed' && $event()['action']==='escalate' && $jobs()===1,'lost result escalates without replay');
    });
    foreach (['done','error'] as $jobStatus) {
        $trial(static function() use ($p,$w,$run,$job,$jobStatus,$prestate,$event,$attempt):void {
            $p->prepare('UPDATE automation_run_outcomes SET created_at=UTC_TIMESTAMP()-INTERVAL 3 MINUTE WHERE automation_run_id=?')->execute([$run]);
            $p->prepare('UPDATE jobs SET status=?,picked_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE,finished_at=UTC_TIMESTAMP(),exit_code=1,output=? WHERE id=?')
                ->execute([$jobStatus,$prestate."\nUntrusted device explanation",$job]);
            $next=westy_repair_reconcile($p,$w); $note=$event();
            check($next['state']==='failed' && $note['action']==='escalate' && $attempt()['rollback_job_id']===null && $attempt()['prestate_state']==='captured'
                && str_ends_with($note['summary'],' The cleanup did not run or did not complete. Check whether Windows has a restart pending or is installing software.')
                && !str_contains($note['summary'],'Untrusted device explanation'),'fixed server explanation for exit 1 with '.$jobStatus);
        });
    }

    // Move only this claimed job's timeline. Replay real alert evaluation at the scheduled hours.
    foreach (['healthy'=>5,'short'=>4,'still low'=>5,'gap'=>10] as $scenario=>$hours) {
        $trial(static function() use ($p,$w,$queue,$at,$rule,$metric,$fix,$diag,$run,$job,$prestate,$mode,$hours,$scenario,$attempt,$item,$event,$jobs):void {
            $finish=time()-$hours*3600;
            $p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE id=1')->execute([$at($finish-180)]);
            $p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE id=1')->execute([$at($finish-180)]);
            $p->prepare('UPDATE alerts SET opened_at=? WHERE id=1')->execute([$at($finish-7200)]);
            foreach (['automation_runs'=>'id','automation_run_outcomes'=>'automation_run_id','westy_repair_attempts'=>'automation_run_id'] as $table=>$id) {
                $p->prepare("UPDATE $table SET created_at=? WHERE $id=?")->execute([$at($finish-60),$run]);
            }
            $p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE job_id=?')
                ->execute([$at($finish-60),$at($finish-30),$at($finish+240),$job]);
            $p->prepare("UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=?,status='done',exit_code=0,output=? WHERE id=?")
                ->execute([$at($finish-60),$at($finish-60),$at($finish-30),$at($finish),$prestate."\nComponent store cleanup finished.",$job]);
            if ($mode==='card') {
                $p->prepare("UPDATE westy_queue_approvals SET created_at=?,decided_at=?,expires_at=? WHERE job_id=? AND status='consumed'")
                    ->execute([$at($finish-120),$at($finish-65),$at($finish+600),$job]);
            }
            foreach (['job_done','verification_pending'] as $expected)
                check(self_healing_v2_outcome_reconcile_one($p,$run,$finish)['state']===$expected,'clean exit only reaches '.$expected);
            $flag=(int)($scenario==='still low');
            for ($hour=1;$hour<=min($hours,9);$hour++) {
                if ($scenario==='gap' && $hour===6) continue;
                $when=$finish+$hour*3600;
                alerts_evaluate($p,1,script_metric_eval("MP-METRIC: $metric=$flag"),$at($when));
                $outcome=self_healing_v2_outcome_reconcile_one($p,$run,$when);
            }
            if ($scenario==='healthy' || $scenario==='short') {
                check($outcome['state']==='healed' && $p->query('SELECT status FROM alerts WHERE id=1')->fetchColumn()==='resolved','the original alert really resolved');
                $q=westy_queue_active($p);
                check(westy_queue_print_verify_agent($p,$q,$diag['body'])===1 && westy_queue_print_verify_agent($p,$q,$diag['body'].' ')===null
                    && westy_queue_print_verify_agent($p,$q,$fix['body'])===null,'only the reviewed diagnostic can supply a waiting case');
                check(westy_queue_print_verify_agent($p,$q,null,$job)===1 && westy_queue_print_verify_agent($p,$q,null,$job+1)===null,
                    'only this completed delivery can lend its historical time');
                if ($scenario==='healthy') {
                    $p->prepare("UPDATE jobs SET payload=CONCAT(payload,' ') WHERE id=?")->execute([$job]);
                    check(westy_queue_print_verify_agent($p,$q,null,$job)===null,'a changed delivered fix cannot borrow completion');
                    $p->prepare('UPDATE jobs SET payload=? WHERE id=?')->execute([$fix['body'],$job]);
                    $p->prepare('UPDATE repair_executions SET refused_at=delivered_at WHERE job_id=?')->execute([$job]);
                    check(westy_queue_print_verify_agent($p,$q,null,$job)===null,'a refused receipt cannot borrow completion');
                    $p->prepare('UPDATE repair_executions SET refused_at=NULL WHERE job_id=?')->execute([$job]);
                    $p->exec("UPDATE westy_alert_queue_items SET rule_key='custom_component_cleanup_due:D:' WHERE id=1");
                    check(westy_queue_print_verify_agent($p,$q,null,$job)===null,'a different case rule cannot borrow completion');
                    $p->prepare('UPDATE westy_alert_queue_items SET rule_key=? WHERE id=1')->execute([$rule]);
                    $current=$attempt(); $e=westy_repair_evidence($p,$w,$current);
                    $observations=$p->prepare('SELECT observed_at,healthy FROM repair_observations WHERE generation=? AND observed_at>? ORDER BY observed_at');
                    $observations->execute([$e['generation'],$e['finished_at']]); $e['samples']=$observations->fetchAll();
                    foreach (['alert_status'=>'open','outcome_state'=>'verification_pending'] as $field=>$value)
                        check(westy_repair_recovery($current,array_replace($e,[$field=>$value]),time())['state']==='observing',
                            'even a complete zero span must wait for '.$field);
                }
                $receipt=$p->query('SELECT * FROM repair_executions WHERE job_id='.$job)->fetch();
                $j=['id'=>$job,'payload'=>$fix['body']];
                $agent=$p->query('SELECT * FROM agents WHERE id=1')->fetch();
                check(!westy_queue_service_observation_matches($p,$item(),$receipt,$j,$agent,$run),'D13 does not admit this rule');
                if ($mode==='card') {
                    check(!westy_queue_item_execution_approval($p,$item(),$receipt,$j,null)
                        && westy_queue_item_execution_approval($p,$item(),$receipt,$j,$finish-30)
                        && !westy_queue_item_execution_approval($p,$item(),$receipt,$j,$finish+600)
                        && !westy_queue_item_execution_approval($p,$item(),$receipt,array_replace($j,['id'=>$job+1]),$finish-30),
                        'the consumed card recognizes only its own job delivered before expiry');
                }
                check(!westy_queue_execution_approval($p,$receipt,$j,null) && westy_queue_execution_approval($p,$receipt,$j,$finish-30),
                    'completed delivery supplies the only resolved-alert readiness exception');
            }
            $decision=westy_repair_reconcile($p,$w);
            if ($scenario==='healthy') {
                check($decision['state']==='verified' && $event()['action']==='resolve' && $jobs()===1,'hourly zeros from hour one through five verify the original job');
            } elseif ($scenario==='short') {
                check($decision['state']==='observing' && $event()===null,'three elapsed healthy hours and a resolved alert still wait');
                westy_queue_tick($p);
                check($item()['status']==='active' && $jobs()===1,'selected case keeps its evidence slot past the two-hour item limit');
            } else {
                $note=$event();
                check($decision['state']==='failed' && $note['action']==='escalate' && $attempt()['rollback_reason']==='removed_components_not_restorable'
                    && $attempt()['rollback_job_id']===null && str_contains($note['summary'],'The repair did not produce verified sustained recovery.')
                    && str_ends_with($note['summary'],'Removed Windows component versions cannot be restored.'),'fixed escalation for '.$scenario);
                if ($scenario==='still low') check($outcome['state']==='not_healed','a persistently low drive never heals');
                if ($scenario==='gap') check($decision['reason']==='recovery_window_incomplete','a missed hour breaks the continuous span');
            }
        });
    }
}

// A different case and independently approved automation on the same device exercise a real second mint.
// Keep the failed/refused reservation, its original job, and the exact trigger. Only its age changes.
if ($mode!=='card') {
    $level('auto');
    $old=time()-30*86400+300;
    if ($delivered) {
        $p->prepare("UPDATE jobs SET status='error',exit_code=1,output=?,picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP() WHERE id=?")->execute([$prestate,$job]);
    }
    $next=westy_repair_reconcile($p,$w);
    check($next['state']==='failed','prior refused or failed case closed before opening a new one');
    check(westy_workflow_deliver($p,1)['remote_state']==='needs_human','the first ticket was handed to a person');
    $GLOBALS['remote']='working';
    $p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE id=1");
    $p->exec("UPDATE westy_alert_queue_items SET status='needs_human',finished_at=UTC_TIMESTAMP() WHERE id=1");
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,compare_op,threshold,opened_at)
        VALUES(2,1,?,?,'C:','critical','open','gte',1,UTC_TIMESTAMP())")->execute([$rule,$metric]);
    $newWorkflow=westy_workflow_uuid();
    // The base transport serves ticket 10 for the first workflow; this new case has its own ticket.
    $GLOBALS['queue_handoff_receiver']=static function(string $body) use ($newWorkflow):?array {
        $q=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        if ($q['workflow_key']!==$newWorkflow) return null;
        check($q['action']==='status','the second dispatch checks ownership of the new ticket');
        return ['ok'=>true]+array_intersect_key($q,array_flip(['event_key','tenant_slug','customer_id','alert_key','workflow_key','action']))+
            ['receipt_id'=>null,'version'=>$q['expected_version'],'state'=>'working','ticket_id'=>11,
             'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=11'];
    };
    $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,status,workflow_key) VALUES(2,1,1,1,'active',?)")->execute([$newWorkflow]);
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,ticket_id)
        VALUES(?,1,2,1,2,'8west',?,'working',11)")->execute([$newWorkflow,$customer]);
    $p->prepare("INSERT INTO westy_alert_queue_items(id,tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,device_name,alert_message,status,session_id,started_at)
        VALUES(2,1,?,2,2,1,1,?,?,'Test computer','Synthetic new episode','active',2,UTC_TIMESTAMP())")->execute([$queue,$customer,$rule]);
    $p->prepare('UPDATE westy_alert_queues SET active_item_id=2 WHERE id=?')->execute([$queue]);
    foreach ([$old=>'skipped',$old-600=>'fired'] as $reserved=>$reason) {
        $p->prepare('UPDATE automation_runs SET created_at=? WHERE id=?')->execute([$at($reserved),$run]);
        $p->prepare('UPDATE westy_repair_attempts SET created_at=? WHERE automation_run_id=?')->execute([$at($reserved),$run]);
        $p->prepare('UPDATE automation_run_outcomes SET created_at=?,job_terminal_at=?,terminal_at=?,updated_at=? WHERE automation_run_id=?')
            ->execute([$at($reserved),$at($reserved+30),$at($reserved+30),$at($reserved+30),$run]);
        $p->prepare('UPDATE repair_executions SET created_at=?,expires_at=?,delivered_at=?,refused_at=? WHERE job_id=?')
            ->execute([$at($reserved),$at($reserved+300),$delivered?$at($reserved+20):null,$delivered?null:$at($reserved+20),$job]);
        $p->prepare('UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=? WHERE id=?')
            ->execute([$at($reserved),$at($reserved),$delivered?$at($reserved+20):null,$at($reserved+30),$job]);
        $d=$dispatch(3,2,false,2);
        check($d['reason']===$reason && $d['ok']===($reason==='fired') && $jobs()===($reason==='fired'?2:1),
            "rolling 30-day limit for the $mode history, second approved automation: $reason");
    }
}
echo "PASS component cleanup $mode ($pass checks)\n";
