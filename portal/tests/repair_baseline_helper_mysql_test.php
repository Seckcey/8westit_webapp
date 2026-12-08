<?php
/** Baseline case setup, dispatch, sweep evidence and handoff in the disposable repair fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'), ['127.0.0.1','localhost'], true)) exit(2);
$scenarios = ['absent','gates','verified','broken','missing','manual','search_failure','queue_verified','queue_deadline','queue_stop','queue_client','queue_intake','queue_new','queue_automatic','queue_transient',
    'queue_persistent','queue_role_stop','queue_role_delivery','queue_role_released_resolve_unsent','queue_role_released_resolve_retry',
    'queue_role_deadline','queue_role_stopping','queue_skip','queue_skip_pending',
    'queue_verify_then_skip','queue_verify_then_error','queue_verify_then_stop'];
if ($argc === 1) {
    foreach ($scenarios as $scenario) {
        $child = proc_open([PHP_BINARY,__FILE__,$scenario],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child) !== 0) exit(1);
    }
    exit(0);
}
if ($argc !== 2 || !in_array($argv[1],$scenarios,true)) exit(2);
$scenario=$argv[1];
if ($scenario==='queue_automatic') {
    define('WESTY_POLICY_TEST_BOOTSTRAP',true);
    define('WESTY_LEGACY_INTAKE_FIXTURE',true);
}
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
$argv[]='--standing';
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once $root.'/lib/westy_case_setup.php';

repair_test_queue_policy($p,$customer);
mp_test_execute_sql($p,"ALTER TABLE clients ADD name VARCHAR(160), ADD UNIQUE KEY fixture_client(tenant_id,id);
    ALTER TABLE agents ADD hostname VARCHAR(160), ADD display_name VARCHAR(160), ADD policy_etag CHAR(12),
        ADD agent_uid VARCHAR(64) NOT NULL DEFAULT 'fixture-device', ADD target_version VARCHAR(20), ADD update_held INT DEFAULT 0;
    ALTER TABLE policies ADD name VARCHAR(160), ADD description TEXT;
    ALTER TABLE scripts ADD created_by INT UNSIGNED NULL, ADD UNIQUE KEY fixture_script_key(tenant_id,catalog_key);
    ALTER TABLE automation_v2_policies DROP FOREIGN KEY fk_autov2policy_automation;
    ALTER TABLE automations MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT, ADD created_by INT UNSIGNED NULL;
    ALTER TABLE automation_v2_policies ADD CONSTRAINT fk_autov2policy_automation FOREIGN KEY (automation_id)
        REFERENCES automations(id) ON DELETE CASCADE ON UPDATE RESTRICT;
    ALTER TABLE westy_diag_probes ADD decided_at DATETIME, ADD seq INT, ADD hypothesis TEXT,
        ADD explanation TEXT, ADD class VARCHAR(20), ADD result_excerpt TEXT;
    CREATE TABLE sites(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    CREATE TABLE device_groups(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    UPDATE clients SET name='Synthetic office' WHERE tenant_id=1 AND id=1;
    UPDATE agents SET agent_version='1.26.9' WHERE tenant_id=1 AND id=1;
    UPDATE alerts SET rule_key='baseline:mem', metric_key='mem', instance='', compare_op='gt', threshold=NULL WHERE agent_id=1 AND id=1;");
foreach (['2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql','2026-11-20_westy_case_log.sql',
          '2026-11-21_recipe_prestate.sql'] as $file) mp_test_execute_sql_file($p,mp_test_migration($file));
$rule='baseline:mem'; $key='maint_memory_helper_baseline';
$queue=repair_test_selected_queue($p,$customer,1,$rule,'Synthetic unusual memory usage');
$GLOBALS['CONFIG']['alerts']['baseline']=['metrics'=>['mem','cpu']];
$entry=array_column(mp_builtin_script_catalog(),null,'key')[$key];
$w=westy_workflow_for_session($p,1);
$session=static fn()=>westy_diag_session_get($p,1,1);
$tick=static fn()=>westy_repair_step($p,$session());
$jobs=static fn()=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
mp_test_execute_sql_file($p,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql'));
check(self_healing_v2_device_wide_ready($p) && !self_healing_v2_device_wide_ready($p,3),'original empty-instance repairs remain available');
if ($scenario==='absent') {
    check(self_healing_v2_profile_bind(1,$entry,$rule,$p)['reason_code']==='device_wide_unavailable','exact v3 profile needs the migration');
    check(westy_repair_choices($p,$w)===[] && $tick() && $session()['status']==='error','missing schema ends the baseline case for a handoff');
    $handed=westy_workflow_reconcile($p,$session(),'repair_test_receiver');
    check($handed['remote_state']==='needs_human' && !$jobs(),'no job and a technician handoff on v2');
    exit(0);
}
mp_test_execute_sql_file($p,mp_test_migration('2026-12-07_self_heal_baseline_trigger.sql'));
check(westy_autonomy_effective($p,$session(),'C1',westy_repair_recipe($rule))['level']==='auto','real client C1 Auto');
check($tick() && $tick() && $tick() && !$jobs(),'three separate settings steps import, create and enable the baseline automation');
$q=$p->prepare('SELECT a.* FROM automations a JOIN scripts s ON s.tenant_id=a.tenant_id AND s.id=a.script_id
    WHERE a.tenant_id=1 AND s.catalog_key=? AND a.is_enabled=1');
$q->execute([$key]); $fix=$q->fetch(PDO::FETCH_ASSOC);
check($fix && $fix['match_rule']===$rule && $fix['scope_type']==='client' && (int)$fix['scope_id']===1,'exact baseline automation');
$id=(int)$fix['id'];
$dispatch=static fn(?int $sid,bool $preview=false)=>automation_dispatch_candidate($id,['id'=>1,'agent_id'=>1],$sid,$preview);
check($dispatch(1,true)['ok'] && $dispatch(null)['reason']==='westy_only' && !$jobs(),'preview succeeds; cron cannot mint');
if ($scenario==='gates') {
    $sqlGate=static function(string $name,string $change,string $restore)use($p,$dispatch,$jobs):void{
        $p->exec($change);
        try {
            $result=$dispatch(1);
            check(!$result['ok'] && $result['reason']!=='internal_error' && !$jobs(),$name.' refuses dispatch');
        } finally { $p->exec($restore); }
        check($dispatch(1,true)['ok'],$name.' has an otherwise eligible control');
    };
    foreach ([
        ['server',"UPDATE agents SET os_name='Windows Server 2022' WHERE id=1","UPDATE agents SET os_name='Windows 11' WHERE id=1"],
        ['old agent',"UPDATE agents SET agent_version='1.26.8' WHERE id=1","UPDATE agents SET agent_version='1.26.9' WHERE id=1"],
        ['isolated','UPDATE agents SET isolated=1 WHERE id=1','UPDATE agents SET isolated=0 WHERE id=1'],
        ['client off',"UPDATE client_autonomy_policies SET level_c1='off' WHERE tenant_id=1 AND client_id=1","UPDATE client_autonomy_policies SET level_c1='auto' WHERE tenant_id=1 AND client_id=1"],
        ['client stopped','UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=1','UPDATE client_autonomy_policies SET stopped_at=NULL WHERE tenant_id=1 AND client_id=1'],
        ['intake stopped',"INSERT INTO westy_automatic_intake(tenant_id,revision,stopped,updated_at) VALUES(1,1,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE stopped=1",'UPDATE westy_automatic_intake SET stopped=0 WHERE tenant_id=1'],
        ['case stop',"UPDATE westy_alert_queues SET status='stopping' WHERE tenant_id=1","UPDATE westy_alert_queues SET status='running' WHERE tenant_id=1"],
        ['moved tenant','UPDATE agents SET tenant_id=2,client_id=NULL WHERE id=1','UPDATE agents SET tenant_id=1,client_id=1 WHERE id=1'],
    ] as [$label,$change,$restore]) $sqlGate($label,$change,$restore);
    $p->exec("UPDATE client_autonomy_policies SET level_c1='auto_notify' WHERE tenant_id=1 AND client_id=1");
    check($dispatch(1,true)['ok'] && !$dispatch(1)['ok'] && !$jobs(),'below Auto the exact baseline card is needed to execute');
    $p->exec("UPDATE client_autonomy_policies SET level_c1='auto' WHERE tenant_id=1 AND client_id=1");
    unset($GLOBALS['CONFIG']['alerts']['baseline']);
    check(!$dispatch(1)['ok'] && !$jobs(),'absent baseline configuration mints nothing');
    $GLOBALS['CONFIG']['alerts']['baseline']=['metrics'=>['cpu']];
    check(!$dispatch(1)['ok'] && !$jobs(),'an unwatched memory metric mints nothing');
    $GLOBALS['CONFIG']['alerts']['baseline']=['metrics'=>['mem']];
    mp_active_tenant_write($p,1,static fn()=>westy_recipe_override_write($p,$key,true,1,null));
    check(westy_repair_recipe_enabled(westy_repair_recipe('mem'),$p) && !$dispatch(1)['ok'] && !$jobs(),'baseline override leaves threshold helper enabled');
    mp_active_tenant_write($p,1,static fn()=>westy_recipe_override_write($p,$key,false,1,null));
    $ordinary=mp_catalog_self_heal_profile('maint_memory_helper_restart');
    foreach ([[$entry,$rule,'mem'],[$ordinary,'mem',$rule]] as [$profile,$own,$wrong]) {
        $bound=self_healing_v2_profile_bind($id,$profile,$own,$p);
        $a=$fix+[MP_SELF_HEALING_V2_POLICY_KEY=>$bound['policy']];
        foreach ([$own,$wrong] as $candidate) check(self_healing_v2_trigger_matches($a,
            ['rule_key'=>$candidate,'metric_key'=>'mem','instance'=>''],static fn()=>true)===($candidate===$own),'exact profile for '.$own.' against '.$candidate);
    }
    $p->exec("INSERT INTO automation_runs(automation_id,alert_id,agent_id,created_at) VALUES(1,88,1,UTC_TIMESTAMP()-INTERVAL 30 MINUTE)");
    $previous=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO automation_run_outcomes(automation_run_id,approval_fingerprint,trigger_rule_key,trigger_metric_key,trigger_instance,verification_timeout_min)
        VALUES(?,?,'mem','mem','',15)")->execute([$previous,str_repeat('a',64)]);
    check($dispatch(1)['reason']==='skipped' && !$jobs(),'30-minute threshold sibling run blocks the baseline automation');
    $p->prepare('UPDATE automation_runs SET created_at=UTC_TIMESTAMP()-INTERVAL 61 MINUTE WHERE id=?')->execute([$previous]);
    check($dispatch(1,true)['ok'],'threshold sibling limit ends after one hour');
    $p->prepare("UPDATE automation_run_outcomes SET trigger_rule_key='baseline:mem' WHERE automation_run_id=?")->execute([$previous]);
    check($dispatch(1)['reason']==='skipped' && !$jobs(),'another baseline automation shares the twelve-hour limit on this device');
    $p->prepare('UPDATE automation_runs SET created_at=UTC_TIMESTAMP()-INTERVAL 13 HOUR WHERE id=?')->execute([$previous]);
    check($dispatch(1,true)['ok'],'baseline sibling limit expires');
    $busy=mp_job_insert($p,1,null,'powershell','Get-Date');
    check($busy>0 && !$dispatch(1)['ok'] && $jobs()===1,'live execution fences a second job');
    exit(0);
}

check($tick() && $jobs()===1,'case dispatches a single reviewed helper');
$r=westy_repair_current_attempt($p,$w); $run=(int)$r['automation_run_id'];
$q=$p->prepare('SELECT ar.job_id,o.* FROM automation_runs ar JOIN automation_run_outcomes o ON o.automation_run_id=ar.id WHERE ar.id=?');
$q->execute([$run]); $snapshot=$q->fetch(); $job=(int)$snapshot['job_id'];
check([$snapshot['trigger_rule_key'],$snapshot['trigger_metric_key'],$snapshot['trigger_instance']]===[
    'baseline:mem','mem',''] && (int)$snapshot['verification_timeout_min']===360,'exact immutable baseline trigger');
$p->beginTransaction();check(repair_execution_claim($p,$job,1),'device claims the reviewed job');$p->commit();

require_once $root.'/lib/baseline_repair.php';
$queueCase=str_starts_with($scenario,'queue_');
$finish=time()-($queueCase?8000:6800); $at=static fn(int $n):string=>gmdate('Y-m-d H:i:s',$finish+$n);
$p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE id=1')->execute([$at(-120)]);
$p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE session_id=1')->execute([$at(-120)]);
$p->prepare('UPDATE automation_runs SET created_at=? WHERE id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE westy_repair_attempts SET created_at=? WHERE automation_run_id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE job_id=? AND delivered_at IS NOT NULL')
    ->execute([$at(-60),$at(-30),$at(240),$job]);
$json='{"total_bytes":4294967296,"top_category":"listed_helper","helper":"WmiPrvSE","helper_bytes":805306368,"action":"end_process","reason":"acted"}';
if ($scenario==='search_failure') {
    $json='{"total_bytes":4294967296,"top_category":"listed_helper","helper":"SearchIndexer","helper_bytes":805306368,"action":"restart_service","reason":"acted"}';
}
$p->prepare("UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=?,status='done',exit_code=0,output=? WHERE id=?")
    ->execute([$at(-60),$at(-60),$at(-30),$at(0),'MP-PRESTATE-V1 '.$json,$job]);
$p->prepare("UPDATE alerts SET opened_at=? WHERE id=1")->execute([$at(-300)]);
if ($scenario==='search_failure') {
    $p->prepare("UPDATE jobs SET status='error',exit_code=1 WHERE id=?")->execute([$job]);
    $decision=westy_repair_reconcile($p,$w);
    $attempt=westy_repair_current_attempt($p,$w);
    $payload=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    check($decision['state']==='failed' && $attempt['prestate_state']==='captured' && $attempt['prestate_json']===$json
        && $payload['action']==='escalate' && str_contains($payload['summary'],'Windows Search may be stopped and must be checked.')
        && $jobs()===1,'failed Windows Search restart hands the saved action to a technician');
    exit(0);
}
repair_observation_record($p,1,'mem','none',42,$at(1));
repair_observation_record($p,1,$rule,'none',42,$at(2));
baseline_repair_observe($p,1,'mem','insufficient',null,$at(3));
baseline_repair_observe($p,1,'mem','no_data',null,$at(4));
check(baseline_repair_targets($p)===[1=>['mem']],'the sweep selects only the live baseline device and metric');
tenant_unbind();tenant_bind(2);
try {
    check(baseline_repair_targets($p)===[],'the tenant sweep cannot select another tenant\'s attempt');
    baseline_repair_observe($p,1,'mem','anomalous',99,$at(5)); }
finally { tenant_unbind();tenant_bind(1); }
check(baseline_repair_evidence($p,$run)===null,'thresholds, missing readings, and foreign tenant sweeps cannot supply baseline evidence');
foreach (['job_done','verification_pending'] as $state) check(self_healing_v2_outcome_reconcile_one($p,$run)['state']===$state,'outcome reaches '.$state);
if ($queueCase) {
    // The first real tick reconciles the completed job. The queue item is already over two hours old.
    $p->exec("INSERT INTO agents(id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence,hostname)
        SELECT 3,tenant_id,client_id,os_name,capabilities_json,agent_version,UTC_TIMESTAMP(),presence,'Second computer' FROM agents WHERE id=1");
    $roleStop=str_starts_with($scenario,'queue_role_');
    $releasedResolve=str_starts_with($scenario,'queue_role_released_resolve_');
    $skip=in_array($scenario,['queue_skip','queue_skip_pending'],true);
    $delivery=str_starts_with($scenario,'queue_verify_then_');
    $freshSelection=$roleStop || $skip || $delivery || in_array($scenario,['queue_new','queue_automatic','queue_stop'],true);
    $newAlert=static fn()=>$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,message,severity,status,opened_at)
        VALUES(2,3,'cpu','cpu','','CPU is high','critical','open',UTC_TIMESTAMP())");
    if (!$freshSelection) {
        $newAlert();
        $p->prepare("INSERT INTO westy_alert_queue_items(tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,device_name,alert_message)
            VALUES(1,?,2,2,3,1,?,'cpu','Second computer','CPU is high')")->execute([$queue,$customer]);
    }
    if ($scenario==='queue_automatic') {
        $p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,message,severity,status,opened_at)
            VALUES(3,1,'cpu','cpu','','CPU warning on the same computer','critical','open',UTC_TIMESTAMP())");
        $p->prepare("INSERT INTO westy_alert_queue_items(tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,device_name,alert_message)
            VALUES(1,?,2,3,1,1,?,'cpu','First computer','CPU warning on the same computer')")->execute([$queue,$customer]);
    }
    $item=static fn()=>westy_queue_item_for_session($p,1);
    westy_queue_tick($p);
    check(westy_repair_current_attempt($p,$w)['state']==='observing' && $item()['reason']==='observing_baseline'
        && time()-strtotime($item()['started_at'].' UTC')>WESTY_QUEUE_ITEM_SECONDS
        && westy_queue_get($p,$queue)['active_item_id']===null && !westy_queue_session_can_dispatch($p,1,false) && $jobs()===1,
        'a delivered baseline case parks on its first observation, even after two hours');
    check(baseline_repair_waiting($p,$w,$finish+26399) && !baseline_repair_waiting($p,$w,$finish+26400),
        'the delivered attempt yields its slot through the last waiting second only');
    if ($freshSelection) $newAlert();
    if ($scenario==='queue_automatic') {
        $p->exec('ALTER TABLE automation_approval_decisions ADD note TEXT NULL,ADD decided_by INT NULL,ADD decided_at DATETIME NULL');
        require_once $root.'/lib/westy_automatic_queue.php';
        // Record each real observer decision. Roll it back before the gate change can end this
        // repair on lost authority, so each independent admission check faces the same live observer.
        $p->exec('SET @observer_visits=0');
        $p->exec("CREATE TRIGGER fixture_admission_visit BEFORE UPDATE ON westy_repair_attempts FOR EACH ROW
            BEGIN IF OLD.state='observing' THEN SET @observer_visits=@observer_visits+1;
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic observer retry'; END IF; END");
        $counts=static fn()=>[(int)$p->query('SELECT COUNT(*) FROM westy_alert_queues WHERE tenant_id=1')->fetchColumn(),
            (int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions WHERE tenant_id=1')->fetchColumn()];
        $original=$counts();
        foreach (['workflow','assistant'] as $n=>$gate) {
            if ($gate==='workflow') $GLOBALS['CONFIG']['westy_workflow']['enabled']=false;
            else $p->exec("UPDATE automation_approval_decisions SET decision='rejected' WHERE tenant_id=1 AND subject_type='assistant'");
            check($gate==='workflow'?!westy_workflow_enabled():!ai_assistant_gate(ai_assistant_approval_state()['state'])['ok'],
                'real admission gate is closed: '.$gate);
            $scheduled=westy_workflow_schedule_tick($p);
            check(!$scheduled['drive'] && !$scheduled['refused'] && $scheduled['blocked']===null && !$scheduled['read_failed'] && $counts()===$original
                && (int)$p->query('SELECT @observer_visits')->fetchColumn()===$n+1
                && $item()['reason']==='observing_baseline' && $jobs()===1,'observer reconciles without admitting a case: '.$gate);
            $GLOBALS['CONFIG']['westy_workflow']['enabled']=true;
            if ($gate==='assistant') approve('assistant',1);
        }
        $p->exec('DROP TRIGGER fixture_admission_visit');
    }
    if ($scenario==='queue_transient') {
        // Throw inside this observer's transaction, once. The next computer must still start in the same tick.
        $p->exec("SET @fail_observer=1");
        $p->exec("CREATE TRIGGER fixture_observer_error BEFORE UPDATE ON westy_repair_attempts FOR EACH ROW
            BEGIN IF OLD.state='observing' AND @fail_observer=1 THEN SET @fail_observer=0;
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic observation error'; END IF; END");
    }
    $nextQueue=$queue;
    if ($roleStop || $skip || $delivery || in_array($scenario,['queue_new','queue_stop'],true)) {
        $fresh=westy_queue_start($p,1,[2],westy_workflow_uuid());
        $nextQueue=$fresh['id'];
        check($nextQueue!==$queue,'a newly admitted selection keeps its own queue and owner');
    }
    if ($scenario==='queue_automatic') {
        $scheduled=westy_workflow_schedule_tick($p);
        check(!$scheduled['drive'] && !$scheduled['refused'] && $scheduled['blocked']===null && !$scheduled['read_failed'],
            'both restored gates admit the next case without a false blocker');
    } else westy_queue_tick($p);
    if ($scenario==='queue_automatic') {
        $nextQueue=westy_queue_active($p)['id'];
        check($nextQueue!==$queue && westy_queue_is_automatic($p,$nextQueue),'automatic intake admitted the fresh case under its own sponsor');
    }
    if ($scenario==='queue_transient') check((int)$p->query('SELECT @fail_observer')->fetchColumn()===0
        && $item()['reason']==='observing_baseline' && $item()['status']==='active','transient failure leaves the original observation parked');
    $sibling=tenant_query($p,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND alert_id=?',[1,$nextQueue,2])->fetch();
    check($sibling['status']==='active' && (int)$sibling['session_id']>1
        && (int)westy_queue_get($p,$nextQueue)['active_item_id']===(int)$sibling['id'] && $jobs()===1,
        'the second computer starts on the very next queue tick');
    // Hold the sibling session lock on another connection. It cannot advance or send a probe;
    // monitoring the first computer must still make progress.
    $siblingLock=diag_lock($other,'session:'.$sibling['session_id']);
    check($siblingLock!==null,'sibling has its own session lock');
    try {
        if ($scenario==='queue_stop') westy_queue_control($p,$queue,1,'admin','stop');
        if ($scenario==='queue_client') $p->exec('UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=1');
        if ($scenario==='queue_intake') {
            $intake=westy_intake_state($p);
            westy_intake_update($p,$intake['revision'],$intake['after_alert_id'],true,1);
        }
        if ($scenario==='queue_persistent') {
            baseline_repair_observe($p,1,'mem','anomalous',96,$at(500));
            $p->exec('SET @observer_failures=0');
            // Fail the reconciliation write on every tick, including its deadline decision.
            $p->exec("CREATE TRIGGER fixture_persistent_error BEFORE UPDATE ON westy_repair_attempts FOR EACH ROW
                BEGIN IF OLD.state='observing' AND NOT (NEW.last_evidence_at <=> OLD.last_evidence_at) THEN
                    SET @observer_failures=@observer_failures+1;
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='persistent observation failure'; END IF; END");
            for ($n=0;$n<5;++$n) westy_queue_tick($p);
            check((int)$p->query('SELECT @observer_failures')->fetchColumn()===5 && $item()['status']==='active'
                && (int)westy_queue_tick_errors($p,$item())['failures']===3 && $jobs()===1,
                'repeated failures keep a live observer until the deadline and bound its audit rows');
            // Also make the independent terminal write unavailable. The case and handoff must still finish.
            $p->exec("CREATE TRIGGER fixture_terminal_write_error BEFORE UPDATE ON westy_repair_attempts FOR EACH ROW
                BEGIN IF OLD.state='observing' AND NEW.state='failed' AND (NEW.last_evidence_at <=> OLD.last_evidence_at) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic terminal record unavailable'; END IF; END");
        }
        if ($scenario==='queue_skip_pending') {
            // A delayed ownership receipt must keep its bytes, but cannot defer an operator's Skip.
            check(westy_workflow_enqueue($p,westy_workflow_for_session($p,1),'status','Check current ticket ownership before continuing the workflow.'),
                'the original session has a pending status request');
            $p->exec("UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP()+INTERVAL 1 HOUR WHERE tenant_id=1 AND session_id=1");
            $pendingStatus=westy_workflow_for_session($p,1)['pending_payload'];
        }
        if ($skip) {
            westy_queue_control($p,$queue,1,'admin','skip',(int)$item()['id']);
            check(westy_queue_get($p,$queue)['active_tenant']===null && $item()['status']==='draining'
                && $item()['reason']==='skipping_baseline','Skip records the decision on the detached observer');
        }
        if (in_array($scenario,['queue_deadline','queue_persistent','queue_role_deadline'],true)) {
            $p->prepare('UPDATE alerts SET opened_at=? WHERE id=1')->execute([$at(-20300)]);
            $p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE id=1')->execute([$at(-20120)]);
            $p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE session_id=1')->execute([$at(-20120)]);
            $p->prepare('UPDATE automation_runs SET created_at=? WHERE id=?')->execute([$at(-20100),$run]);
            $p->prepare('UPDATE westy_repair_attempts SET created_at=? WHERE automation_run_id=?')->execute([$at(-20100),$run]);
            $p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at(-20100),$run]);
            $p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE job_id=?')->execute([$at(-20100),$at(-20030),$at(-19760),$job]);
            $p->prepare('UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=? WHERE id=?')
                ->execute([$at(-20100),$at(-20100),$at(-20030),$at(-20000),$job]);
        }
        if ($roleStop || $skip || $delivery || in_array($scenario,['queue_verified','queue_new','queue_automatic','queue_transient'],true)) {
            check(mp_baseline_alert_resolve($p,1,1,42,$at(3900)),'the sweep closes the original alert');
            foreach ([3900,4800,5700,6600,7500] as $offset) baseline_repair_observe($p,1,'mem','normal',42,$at($offset),$offset===3900?1:null);
        }
        if ($delivery) {
            $sent=[];
            $GLOBALS['queue_handoff_receiver']=static function(string $body)use($w,&$sent):?array {
                $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
                if ($request['workflow_key']!==$w['id'] || !in_array($request['action'],['resolve','escalate'],true)) return null;
                $sent[]=$body;
                return count($sent)===1 ? ['ok'=>false,'error'=>'handoff_http_503'] : null;
            };
            westy_queue_tick($p);
            $pending=westy_workflow_for_session($p,1);
            $frozen=$pending['pending_payload'];
            check($session()['status']==='done' && westy_repair_current_attempt($p,$w)['state']==='verified'
                && $pending['remote_state']==='working' && (int)$pending['attempts']===1 && $pending['next_attempt_at']>gmdate('Y-m-d H:i:s')
                && $sent===[$frozen] && json_decode($frozen,true,32,JSON_THROW_ON_ERROR)['action']==='resolve',
                'verification commits the original resolve before the failed ticket delivery');
            $automations=static fn()=>$p->query('SELECT id,is_enabled FROM automations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $before=$automations();
            $expectedItem=match ($scenario) {
                'queue_verify_then_skip'=>'skipped',
                'queue_verify_then_stop'=>'needs_human',
                'queue_verify_then_error'=>'verified',
            };
            if ($scenario!=='queue_verify_then_error') {
                $skipped=$expectedItem==='skipped';
                if ($skipped) westy_queue_control($p,$queue,1,'admin','skip',(int)$item()['id']);
                else westy_queue_control($p,$queue,1,'admin','stop');
                westy_queue_tick($p);
                check($item()['status']===$expectedItem && westy_queue_get($p,$queue)['status']===($skipped?'completed':'stopped')
                    && westy_workflow_for_session($p,1)['pending_payload']===$frozen && $sent===[$frozen],
                    'the operator decision finishes locally and respects delivery backoff: '.$scenario);
            }
            $p->exec("UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND session_id=1");
            tenant_unbind();tenant_bind(2);
            try { westy_queue_baseline_handoff_outbox($p); }
            finally { tenant_unbind();tenant_bind(1); }
            check($sent===[$frozen],'another tenant cannot send the due event');
            if ($scenario==='queue_verify_then_error') {
                // Safeharbor accepts the retry, but this tick fails before its receipt commits locally.
                $p->exec('SET @fail_receipt=1');
                $p->exec("CREATE TRIGGER fixture_lost_receipt BEFORE UPDATE ON westy_alert_workflows FOR EACH ROW
                    BEGIN IF OLD.session_id=1 AND OLD.pending_payload IS NOT NULL AND NEW.pending_payload IS NULL AND @fail_receipt=1 THEN
                    SET @fail_receipt=0; SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic receipt write failure'; END IF; END");
                westy_queue_tick($p);
                $retry=westy_workflow_for_session($p,1);
                check((int)$p->query('SELECT @fail_receipt')->fetchColumn()===0 && (int)westy_queue_tick_errors($p,$item())['failures']===1
                    && $item()['status']==='active' && $remote==='resolved' && $retry['remote_state']==='working' && $retry['pending_payload']===$frozen
                    && (int)$retry['attempts']===(int)$pending['attempts'] && $retry['next_attempt_at']>gmdate('Y-m-d H:i:s'),
                    'one lost receipt leaves the verified case parked on its delivery backoff');
                westy_queue_tick($p);
                check($sent===[$frozen,$frozen],'a receipt exception cannot resend before the retry is due');
                $p->exec("UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND session_id=1");
            }
            westy_queue_tick($p);
            $ack=westy_workflow_for_session($p,1);
            check($item()['status']===$expectedItem && $session()['status']==='done' && westy_repair_current_attempt($p,$w)['state']==='verified'
                && $remote==='resolved' && $ack['remote_state']==='resolved' && $ack['pending_payload']===null && (int)$ack['attempts']===0
                && $sent===array_fill(0,$scenario==='queue_verify_then_error'?3:2,$frozen),'a later tick acknowledges the same event: '.$scenario);
            $receipts=count($sent);
            westy_queue_tick($p);
            check(count($sent)===$receipts && $jobs()===1 && $automations()===$before,
                'a settled ticket leaves the outbox without a command or automation change');
            return;
        }
        if ($roleStop) {
            if ($releasedResolve) {
                require_once $root.'/lib/westy_self_recovery.php';
                // Take the real resolve bytes, then restore the parked observer to model an older worker's outbox.
                $p->beginTransaction();
                try {
                    $decision=westy_repair_reconcile($p,westy_workflow_for_session($p,1));
                    $frozen=westy_workflow_for_session($p,1)['pending_payload'];
                } finally { $p->rollBack(); }
                $original=json_decode($frozen,true,32,JSON_THROW_ON_ERROR);
                check($decision['state']==='verified' && $original['action']==='resolve' && $original['job_id']===$job,
                    'the frozen resolution belongs to the completed baseline job');
                $seed=tenant_query($p,'UPDATE westy_alert_workflows SET pending_payload=?,next_attempt_at=UTC_TIMESTAMP()
                    WHERE tenant_id=? AND id=? AND session_id=? AND pending_payload IS NULL AND attempts=0',[$frozen,1,$w['id'],1]);
                check($seed->rowCount()===1,'the legacy resolution starts due and unsent');
                $priorAttempts=(int)($scenario==='queue_role_released_resolve_retry');
                if ($priorAttempts===1) {
                    $beforeStop=[];
                    $retry=westy_workflow_deliver($p,1,static function(string $body)use(&$beforeStop):array {
                        $beforeStop[]=$body;
                        repair_test_receiver($body); // Safeharbor applied the event, but the reply was lost.
                        return ['ok'=>false,'error'=>'handoff_timeout'];
                    });
                    check($beforeStop===[$frozen] && $remote==='resolved' && $retry['remote_state']==='working'
                        && (int)$retry['attempts']===1 && $retry['pending_payload']===$frozen,
                        'one attempt sent the original bytes and lost its receipt');
                    tenant_query($p,'UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP()
                        WHERE tenant_id=? AND id=? AND pending_payload=?',[1,$w['id'],$frozen]);
                }
                check(westy_diag_session_close($p,1,1,'done',WESTY_SELF_RECOVERY_RELEASE_REPORT,'closed:alert_cleared')
                    && westy_self_recovery_was_released($p,$w) && westy_repair_current_attempt($p,$w)['state']==='observing',
                    'the diagnostic has its strict release record while the baseline observer is parked');
                $sent=[];
                $GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$sent):?array {
                    $sent[]=$body;
                    return null;
                };
            }
            if ($scenario==='queue_role_delivery') {
                $settled=westy_repair_reconcile($p,westy_workflow_for_session($p,1));
                $frozen=westy_workflow_for_session($p,1)['pending_payload'];
                check($settled['state']==='verified' && json_decode($frozen,true,32,JSON_THROW_ON_ERROR)['action']==='resolve',
                    'the original recovery proof was committed before the role Stop');
            }
            check(westy_queue_get($p,$queue)['active_tenant']===null,'the observer belongs to a detached queue');
            $member=ai_staff_member($p,'l1_tech');
            s3_fixture_post($p,1,['action'=>'ai_staff_stop','ai_staff_id'=>$member['id']]);
            check(ai_staff_member($p,'l1_tech')['status']==='stopped','the staff role Stop is durable');
            if (in_array($scenario,['queue_role_deadline','queue_role_stopping'],true)) {
                check(westy_queue_get($p,$queue)['status']==='running' && baseline_repair_waiting($p,$w,time())===($scenario==='queue_role_stopping'),
                    'the detached queue is running with the expected observation window: '.$scenario);
                if ($scenario==='queue_role_stopping') westy_queue_control($p,$queue,1,'admin','stop');
            }
        }
        westy_queue_tick($p);
        if ($releasedResolve) {
            $held=westy_workflow_deliver($p,1);
            check($held['pending_payload']===$frozen && (int)$held['attempts']===$priorAttempts
                && $held['next_attempt_at']<=gmdate('Y-m-d H:i:s') && $held['remote_state']==='working'
                && $sent===[] && $item()['status']==='active' && $item()['reason']==='observing_baseline',
                'Stop preserves the due bytes and sends nothing on the tick or direct delivery: '.$scenario);
            s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$member['id']]);
            westy_queue_tick($p);
            $resumed=westy_workflow_for_session($p,1);
            $replacement=json_decode($resumed['pending_payload'],true,32,JSON_THROW_ON_ERROR);
            $expectedAction=$priorAttempts===0?'escalate':'status';
            $expectedSummary=$priorAttempts===0?WESTY_SELF_RECOVERY_REVIEW_SUMMARY:'Check current ticket ownership before continuing the workflow.';
            check($replacement['action']===$expectedAction && explode("\n",$replacement['summary'],2)[0]===$expectedSummary
                && $replacement['event_key']!==$original['event_key'] && (int)$resumed['attempts']===0 && $sent===[],
                'Resume replaces the resolution before sending: '.$scenario);
            $receipt=westy_workflow_deliver($p,1);
            check($sent===[$resumed['pending_payload']]
                && $receipt['pending_payload']===null && $receipt['remote_state']===($priorAttempts===0?'needs_human':'resolved')
                && $jobs()===1,'the receiver gets only the review or ownership lookup after Resume: '.$scenario);
            return;
        }
        if ($scenario==='queue_role_delivery') {
            $called=false;
            $held=westy_workflow_deliver($p,1,static function()use(&$called):array { $called=true; return []; });
            check(!$called && $held['remote_state']==='working' && $held['pending_payload']===$frozen && $item()['status']==='active'
                && $jobs()===1,'neither the tick nor a direct retry sends a frozen resolve while L1 is stopped');
            s3_fixture_post($p,1,['action'=>'ai_staff_resume','ai_staff_id'=>$member['id']]);
            westy_queue_tick($p);
            check(westy_workflow_for_session($p,1)['remote_state']==='resolved' && $item()['status']==='verified' && $jobs()===1,
                'Resume can deliver the original frozen proof without another job');
        }
        if (in_array($scenario,['queue_role_deadline','queue_role_stopping'],true)) {
            $handed=westy_workflow_for_session($p,1);
            check($item()['status']==='needs_human' && $session()['status']==='error' && $handed['remote_state']==='needs_human'
                && $handed['pending_payload']===null && $jobs()===1,'stopped L1 hands off the detached observer: '.$scenario);
        }
        if ($scenario==='queue_role_stop') {
            $after=westy_workflow_for_session($p,1);
            check($item()['status']==='active' && westy_repair_current_attempt($p,$w)['state']==='observing'
                && $after['remote_state']==='working' && $after['pending_payload']===null && $jobs()===1,
                'role Stop holds the detached observer despite a full hour of healthy evidence');
        }
        if ($skip) {
            if ($scenario==='queue_skip_pending') {
                check($item()['status']==='skipped' && $session()['status']==='error'
                    && westy_workflow_for_session($p,1)['pending_payload']===$pendingStatus,
                    'Skip commits even while the original status request is held for retry');
                $p->exec("UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND session_id=1");
            }
            westy_queue_tick($p);
            $handed=westy_workflow_for_session($p,1);
            check($item()['status']==='skipped' && $item()['reason']==='skipped' && $session()['status']==='error'
                && westy_repair_current_attempt($p,$w)['state']==='failed' && $handed['remote_state']==='needs_human'
                && $handed['pending_payload']===null && westy_queue_get($p,$queue)['status']==='completed' && $jobs()===1,
                'Skip hands off without a command and completes the detached queue within two ticks: '.$scenario);
        }
        if ($scenario==='queue_persistent') {
            check((int)$p->query('SELECT @observer_failures')->fetchColumn()===6 && $session()['status']==='error'
                && westy_workflow_for_session($p,1)['remote_state']==='needs_human'
                && $item()['status']==='needs_human' && westy_repair_current_attempt($p,$w)['state']==='observing'
                && (int)westy_queue_tick_errors($p,$item())['failures']===3,'persistent deadline failure closes the session and hands off even when the attempt row is unwritable');
            $p->exec('DROP TRIGGER fixture_terminal_write_error');
            westy_queue_tick($p);
            check((int)$p->query('SELECT @observer_failures')->fetchColumn()===6 && (int)westy_queue_tick_errors($p,$item())['failures']===3,
                'the terminal observer is not retried');
        }
        if (!$roleStop && !$skip) {
            $verified=in_array($scenario,['queue_verified','queue_new','queue_automatic','queue_transient'],true);
            check(westy_repair_current_attempt($p,$w)['state']===($verified?'verified':'failed')
                && $item()['status']===($verified?'verified':'needs_human') && $jobs()===1,
                'the parked case reconciles without a command while the second computer owns the slot: '.$scenario);
        }
        if ($scenario==='queue_stop') check(westy_queue_get($p,$queue)['status']==='stopped'
            && (int)westy_queue_get($p,$nextQueue)['active_item_id']===(int)$sibling['id'],
            'Stop reaches the original parked queue and leaves the new queue pointing to its own computer');
        if ($scenario==='queue_deadline') check(westy_repair_current_attempt($p,$w)['reason']==='recovery_not_verified','deadline uses repair evidence');
    } finally { diag_unlock($other,$siblingLock); }
    if ($scenario==='queue_automatic') {
        $pending=static fn()=>tenant_query($p,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND alert_id=?',[1,$queue,3])->fetch();
        check($pending()['status']==='pending','the held computer keeps its original queue position and owner');
        $remote='working';
        check(westy_workflow_deliver($p,(int)$sibling['session_id'])['remote_state']==='working','the foreground claim was acknowledged');
        // A status check now reports a technician taking the foreground case.
        $remote='human_owned';
        westy_queue_tick($p);
        westy_queue_tick($p);
        $remote='working';
        westy_queue_tick($p);
        check(westy_queue_active($p)['id']===$queue && $pending()['status']==='active' && (int)$pending()['session_id']>1
            && $jobs()===1,'the original selection resumes its pending computer after the foreground case finishes');
    }
    exit(0);
}
if ($scenario!=='missing') {
    baseline_repair_observe($p,1,'mem','anomalous',90,$at(900));
    baseline_repair_observe($p,1,'mem','elevated',80,$at(1800));
    $dec=mp_baseline_alert_decisions([1=>['metrics'=>['mem'=>['status'=>'normal','current'=>42]]]],
        [1=>[$rule=>1]],mp_baseline_alert_config($GLOBALS['CONFIG']['alerts']));
    $close=$dec['resolve'][0];
    if ($scenario==='manual') {
        $p->prepare("UPDATE alerts SET status='resolved',resolved_at=? WHERE id=1")->execute([$at(2700)]);
    }
    tenant_unbind();tenant_bind(2);
    try { check(!mp_baseline_alert_resolve($p,$close['agent_id'],$close['alert_id'],$close['current'],$at(2700)),'foreign sweep cannot win the original alert close'); }
    finally { tenant_unbind();tenant_bind(1); }
    $won=mp_baseline_alert_resolve($p,$close['agent_id'],$close['alert_id'],$close['current'],$at(2700));
    check($won===($scenario!=='manual'),'only a sweep that wins the close can supply its proof');
    baseline_repair_observe($p,1,'mem','normal',42,$at(2700),$won?1:null);
    baseline_repair_observe($p,1,'mem','normal',40,$at(3600));
    if ($scenario==='broken') {
        baseline_repair_observe($p,1,'mem','elevated',82,$at(4500));
        baseline_repair_observe($p,1,'mem','normal',50,$at(4500));
        check(baseline_repair_evidence($p,$run)['breach_level']==='warning','unhealthy wins an equal-time duplicate');
    } else foreach ([4500,5400,6300] as $t) baseline_repair_observe($p,1,'mem','normal',40,$at($t));
}
if ($scenario==='verified') {
    check(self_healing_v2_outcome_reconcile_one($p,$run)['state']==='healed','successful sweep clears the v2 outcome');
    $decision=westy_repair_reconcile($p,$w,static fn()=>$finish+6301);
    $payload=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    check($decision['state']==='verified' && $payload['action']==='resolve' && $payload['job_id']===$job
        && $payload['verification_method']==='agent_job_and_alert_recovery' && $jobs()===1,'one standard recovery proof for the delivered job');
    baseline_repair_observe($p,1,'mem','elevated',79,$at(6500));
    westy_repair_recurrences($p);
    check(westy_repair_current_attempt($p,$w)['state']==='recurrence' && $jobs()===1,'the scheduled recurrence reader catches elevation without a reopened alert or second repair');
} else {
    $outcome=self_healing_v2_outcome_reconcile_one($p,$run,$finish+26401);
    check($outcome['state']!=='healed' && ($scenario!=='missing' || $outcome['reason_code']==='no_fresh_evidence'),'no false healed outcome for '.$scenario);
    $decision=westy_repair_reconcile($p,$w,static fn()=>$finish+26401);
    $payload=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    check($decision['state']==='failed' && $payload['action']==='escalate' && str_contains($payload['summary'],'Windows helper starts again by itself')
        && $jobs()===1,'failed baseline monitoring hands off with the typed helper sentence');
}
