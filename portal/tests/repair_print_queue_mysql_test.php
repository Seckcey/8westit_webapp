<?php
/** Real approved check, alert, repair card/claim and persisted evidence in a disposable MySQL schema. */
declare(strict_types=1);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true); // Share the restart clock already used by the autonomy fixture.
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once $root.'/lib/script_metric.php';
$automatic=in_array('--auto',$argv,true);
$cardVerify=in_array('--card-verify',$argv,true);
$verify=$automatic || $cardVerify;
$key='custom_print_jobs_stuck';
$rule=$key.':Spooler';
$catalog=array_column(mp_builtin_script_catalog(),null,'key');
$fix=$catalog['maint_clear_print_queue'];
$diagnostic=$catalog['diag_print_jobs_stuck'];

// Install S4 before naming the house tenant so this is the genuine no-row C2 default.
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
repair_test_queue_policy($p,$customer);
foreach (['2026-11-21_recipe_prestate.sql','2026-07-01_phase2_telemetry.sql','2026-07-29_phase6a_script_signal.sql',
    '2026-07-01_phase2_alerting.sql'] as $migration) mp_test_execute_sql_file($p,mp_test_migration($migration));
$p->exec('ALTER TABLE alert_deliveries ADD tenant_id INT UNSIGNED NOT NULL');
$GLOBALS['CONFIG']['alerts']=['enabled'=>true];
check((int)$p->query('SELECT COUNT(*) FROM client_autonomy_policies')->fetchColumn()===0,'the fixture starts with the actual default C2 policy');
foreach ([2=>$fix,3=>$diagnostic] as $id=>$entry) {
    $p->prepare('INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level,review_required,catalog_key,catalog_revision,catalog_imported_at)
        VALUES(?,1,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([$id,$entry['name'],$entry['description'],$entry['language'],
        $entry['language'],$entry['body'],$entry['risk_level'],(int)($entry['risk_level']!=='low'),$entry['key'],mp_catalog_revision($entry)]);
    approve('script',$id);
}
// Two independently approved automations stress the rolling per-computer limit.
foreach ([2,3] as $aid) {
    $p->prepare("INSERT INTO automations VALUES(?,1,'Synthetic print repair',2,1,'device',1,?,'critical',1440,1)")->execute([$aid,$rule]);
    $bound=self_healing_v2_profile_bind($aid,mp_catalog_self_heal_profile($fix['key']),$rule);
    check($bound['ok'],'canonical queue profile binds to the exact rule');
    $p->beginTransaction(); self_healing_v2_policy_save($p,$aid,$bound['policy']); $p->commit();
    approve('automation',$aid);
}
// The shared repair fixture never ran the scheduler. Give it the real recurrence column names.
$p->exec('ALTER TABLE script_schedules RENAME COLUMN schedule_type TO recurrence, RENAME COLUMN time_of_day TO at_time, RENAME COLUMN days_of_week TO dow');
$p->exec("UPDATE script_schedules SET script_id=3,interval_min=15 WHERE id=1");
approve('schedule',1);
$jobs=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
mkdir($root.'/cron',0700);
copy(__DIR__.'/../cron/script_dispatch.php',$root.'/cron/script_dispatch.php');
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
$dispatch=static function(string $counts) use ($root):void {
    $process=proc_open([PHP_BINARY,$root.'/cron/script_dispatch.php'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start the fixture dispatcher');
    $out=trim(stream_get_contents($pipes[1])); $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($process)===0 && $err==='' && str_ends_with($out,'] done. '.$counts),
        'real scheduler reports '.$counts.' (received '.$out.')');
};
$lastCheck=static fn():int=>(int)$p->query('SELECT MAX(job_id) FROM script_dispatch_links WHERE schedule_id=1 AND script_id=3 AND agent_id=1')->fetchColumn();
$countAlerts=static function() use ($p,$rule):int {
    $s=$p->prepare('SELECT COUNT(*) FROM alerts WHERE agent_id=1 AND rule_key=?');
    $s->execute([$rule]); return (int)$s->fetchColumn();
};
$evaluate=static function(int $value,int $time) use ($p,$key):void {
    alerts_evaluate($p,1,script_metric_eval('MP-METRIC: '.$key.'='.$value),gmdate('Y-m-d H:i:s',$time));
};
$now=time();
$evaluate(1,$now-4500);
check($countAlerts()===0,'one breach opens nothing');
$evaluate(1,$now-2700);
check($countAlerts()===0,'a missed 15-minute check breaks the built-in dwell');
$evaluate(0,$now-1800);
$evaluate(2,$now-900);
check($countAlerts()===0,'an intervening zero restarts the dwell');
$dispatch('fired=1');
$checkJob=$lastCheck();
$p->beginTransaction();
check(repair_execution_claim($p,$checkJob,1),'the scheduled diagnostic passes the real polling claim');
$p->prepare("UPDATE jobs SET status='done',exit_code=0,picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),output=?
    WHERE id=?")->execute(['MP-METRIC: '.$key.'=1',$checkJob]);
$p->commit();
script_metric_handle_completion($p,$checkJob,1,'done','MP-METRIC: '.$key.'=1');
$st=$p->prepare('SELECT * FROM alerts WHERE agent_id=1 AND rule_key=?'); $st->execute([$rule]); $alert=$st->fetch();
check($countAlerts()===1 && $alert['status']==='open' && $alert['severity']==='critical' && $alert['metric_key']===$key
    && $alert['instance']==='Spooler' && $alert['compare_op']==='gte' && (float)$alert['threshold']===1.0,
    'second scheduled count opens the exact critical alert');
$st=$p->prepare('SELECT instance,value FROM agent_metric_samples WHERE agent_id=1 AND metric_key=?'); $st->execute([$key]);
$sample=$st->fetch();
check($sample && $sample['instance']==='Spooler' && (float)$sample['value']===1.0,'the time series stores the server-assigned instance');
// An attributed different scheduled script keeps its own custom metric but cannot spoof this key.
$p->beginTransaction();
$p->prepare('UPDATE jobs SET payload=? WHERE id=?')->execute(['Write-Output 42',$checkJob]);
script_metric_handle_completion($p,$checkJob,1,'done',"MP-METRIC: custom_print_jobs_stuck=7\nMP-METRIC: custom_fixture=42");
check((int)$p->query("SELECT COUNT(*) FROM agent_metric_samples WHERE metric_key='custom_print_jobs_stuck' AND value=7")->fetchColumn()===0
    && (int)$p->query("SELECT COUNT(*) FROM agent_metric_samples WHERE metric_key='custom_fixture' AND instance='' AND value=42")->fetchColumn()===1,
    'another scheduled body cannot supply print evidence and still supplies unrelated metrics');
$p->rollBack();
$sessionless=automation_dispatch_candidate(2,$alert);
check(empty($sessionless['ok']) && ($sessionless['reason']??null)==='safety_blocked' && $jobs()===1,
    'sessionless automation cannot clear the queue ahead of C2');
$p->prepare('UPDATE westy_alert_workflows SET alert_id=? WHERE tenant_id=1 AND session_id=1')->execute([$alert['id']]);
$queue=repair_test_selected_queue($p,$customer,(int)$alert['id'],$rule,'Print jobs stuck');
$w=westy_workflow_for_session($p,1);
$session=static fn():array=>westy_diag_session_get($p,1,1);
$recipe=westy_repair_recipe($rule);
$changeC2=static function(string $level) use ($p):void {
    $p->prepare("INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,reason,updated_at)
        VALUES(1,1,'auto','auto_notify','propose',?,'propose','propose',1,'Synthetic class choice',UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE level_c2=?,revision=revision+1")->execute([$level,$level]);
};
$cards=static fn():array=>tenant_query($p,"SELECT * FROM westy_queue_approvals WHERE tenant_id=? AND item_id=1 AND kind='recipe'",[1])->fetchAll();
check(westy_autonomy_effective($p,$session(),'C2',$recipe)['level']==='propose','installed policy without a client row asks for each run');
if ($automatic) {
    $changeC2('off');
    check(!westy_repair_step($p,$session()) && $jobs()===1 && !$cards(),'C2 Off offers no execution');
    $changeC2('auto_notify');
    check(!westy_queue_recipe_automatic($p,westy_queue_item_for_session($p,1),2,$fix['body']),
        'auto_notify cannot run the destructive recipe on standing authority');
    $changeC2('auto');
    check(westy_autonomy_effective($p,$session(),'C2',$recipe)['level']==='auto','only raising C2 enables the automatic queue path');
}
check(westy_repair_step($p,$session()),'the queue considers the exact recipe');
if (!$automatic) {
    $pending=$cards();
    check(count($pending)===1 && $pending[0]['status']==='pending' && $pending[0]['job_id']===null && $jobs()===1,
        'default C2 proposes one card and reserves no clear job');
    $card=$pending[0];
    check(str_contains($card['impact'],'every') && str_contains(strtolower($card['impact']),'cannot be undone')
        && str_contains(strtolower($card['impact']),'print again'),'the exact card explains permanent loss and reprinting');
    westy_queue_decide($p,$queue,1,'admin',(int)$card['id'],$card['script_sha256'],true);
    check($jobs()===1 && $cards()[0]['status']==='approved','a human decision alone does not deliver a job');
    westy_queue_approval_step($p,westy_queue_item_for_session($p,1));
}
$attempt=static fn():array=>westy_repair_current_attempt($p,$w);
$run=(int)$attempt()['automation_run_id'];
$st=$p->prepare('SELECT job_id FROM automation_runs WHERE id=?'); $st->execute([$run]); $job=(int)$st->fetchColumn();
check($job>0 && $jobs()===2 && ($automatic ? !$cards() : ($cards()[0]['status']==='consumed' && (int)$cards()[0]['job_id']===$job)),
    $automatic?'C2 auto reserves exactly one fix with no card':'the worker consumes the human-approved card for exactly one fix');
if ($automatic) {
    $retry=automation_dispatch_candidate(2,$alert,1,true);
    check(!empty($retry['ok']) && $retry['reason']==='reconciled' && (int)$retry['job_id']===$job && $jobs()===2,
        'retrying the same approved automation finds its existing run before the rolling limit');
    $duplicate=automation_dispatch_candidate(3,$alert,1,true);
    check(empty($duplicate['ok']) && $duplicate['reason']==='skipped','a second approved automation cannot clear the same computer twice in a rolling day');
}
if ($verify) {
    $p->exec("INSERT INTO agents(id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence)
        SELECT 3,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence FROM agents WHERE id=1");
    $p->exec("UPDATE script_schedules SET scope_type='global',scope_id=NULL,last_run_at=NULL WHERE id=1");
    approve('schedule',1);
    foreach ([4=>['powershell',$diagnostic['body'].' '],5=>['powershell','Write-Output 42'],6=>['cmd',$diagnostic['body']]] as $id=>[$language,$body]) {
        $p->prepare("INSERT INTO scripts(id,tenant_id,name,language,platform,body,risk_level,review_required)
            VALUES(?,1,'Synthetic read-only check',?,?,?,'low',0)")->execute([$id,$language,$language,$body]);
        approve('script',$id);
    }
    foreach ([2=>[5,1],3=>[3,3],4=>[4,1],5=>[6,1]] as $id=>[$scriptId,$device]) {
        $p->prepare("INSERT INTO script_schedules(id,tenant_id,script_id,is_enabled,scope_type,scope_id,recurrence,interval_min)
            VALUES(?,1,?,1,'device',?,'interval',15)")->execute([$id,$scriptId,$device]);
        approve('schedule',$id);
    }
    $dispatch('skipped=5');
    check($jobs()===2 && $lastCheck()===$checkJob,'even the due global check is held before the fix finishes');
}
$canonical='{"name":"Spooler","status":"Running","job_files":3}';
$p->beginTransaction();
check(repair_execution_claim($p,$job,1),'the endpoint can receive the approved print repair');
$st=tenant_query($p,"SELECT action_class FROM ai_actions WHERE tenant_id=? AND job_id=? AND phase='delivered'",[1,$job]);
check($st->fetchColumn()==='C2','the delivered job counts as C2 in the ordinary action ledger');
$finish=time()-($verify?900:60);
$at=static fn(int $ts):string=>gmdate('Y-m-d H:i:s',$ts);
// The outcome constraint requires creation before the terminal job time. Give the synthetic
// alert and run their chronological history before advancing the monitoring clock.
$p->prepare('UPDATE alerts SET opened_at=? WHERE id=?')->execute([$at($finish-900),$alert['id']]);
$p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at($finish-60),$run]);
$p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE job_id=?')
    ->execute([$at($finish-60),$at($finish-30),$at($finish+240),$job]);
$p->prepare('UPDATE jobs SET status=?,exit_code=?,picked_at=?,finished_at=?,output=? WHERE id=?')
    ->execute([$verify?'done':'error',$verify?0:1,$at($finish-30),$at($finish),'MP-PRESTATE-V1 '.$canonical,$job]);
if ($verify) {
    // A late but delivered clear: the fourth sample will land beyond two hours from item start.
    $p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE id=1')->execute([$at($finish-4200)]);
    $p->prepare('UPDATE alert_state SET last_eval_at=?,breach_since=? WHERE agent_id=1 AND rule_key=?')
        ->execute([$at($finish-900),$at($finish-1800),$rule]);
    $p->prepare('UPDATE agent_metric_samples SET sampled_at=? WHERE agent_id=1 AND metric_key=?')->execute([$at($finish-900),$key]);
    if ($cardVerify) {
        $p->prepare("UPDATE westy_queue_approvals SET created_at=?,decided_at=?,expires_at=? WHERE status='consumed' AND job_id=?")
            ->execute([$at($finish-915),$at($finish-35),$at($finish-15),$job]);
    }
}
$p->commit();
if (!$verify) {
    check(westy_repair_reconcile($p,$w)['state']==='failed','a failed queue clear closes the attempt without entering undoing');
    $r=$attempt(); $note=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true,16,JSON_THROW_ON_ERROR);
    check($r['prestate_state']==='captured' && $r['prestate_json']===$canonical && $r['prestate_sha256']===hash('sha256',$canonical)
        && $r['rollback_state']==='none_declared' && $r['rollback_reason']==='deleted_print_jobs_not_restorable'
        && $r['rollback_job_id']===null && $jobs()===2,'failure saves the captured pre-state, hash and irreversible decision without a new job');
    check($note['action']==='escalate' && str_ends_with($note['summary'],'Nothing was undone: deleted print jobs cannot be restored.'),
        'the escalation includes the fixed no-undo sentence');
    echo "PASS print queue default/card/failure ($pass checks)\n";
    return;
}

$waiting=static fn():?int=>westy_queue_print_verify_agent($p,westy_queue_active($p),$diagnostic['body']);
$item=static fn():array=>westy_queue_item_for_session($p,1);
$p->beginTransaction();
check($waiting()===1,'only the case computer qualifies with the delivered, completed catalog clear');
$p->rollBack();
// A connection-local shadow exercises a missing required column without changing the installed table.
$p->exec('CREATE TEMPORARY TABLE automation_runs (id INT PRIMARY KEY)');
$p->beginTransaction();
check($waiting()===null,'a missing run column with an otherwise eligible case holds the check without throwing');
$p->rollBack();
$p->exec('DROP TEMPORARY TABLE automation_runs');

// The two bodies differ by exactly one appended byte and both have current approvals.
// Call the ordinary mint directly as well: a later receipt refusal gives a different error.
foreach ([[2,1,null],[3,3,null],[4,1,null],[5,1,null],[1,1,1]] as [$scheduleId,$target,$sid]) {
    $p->beginTransaction();
    try {
        $sc=mp_lock_row($p,'script_schedules',$scheduleId);
        $script=mp_lock_row($p,'scripts',(int)$sc['script_id']);
        mp_job_insert($p,$target,null,$script['language'],$script['body'],['execution'=>[
            'kind'=>'schedule','session_id'=>$sid,'subject_id'=>$scheduleId,'fingerprint'=>mp_locked_fingerprint('schedule',$sc,$script)]]);
        $message='';
    } catch (RuntimeException $e) { $message=$e->getMessage(); }
    $p->rollBack();
    check($message==='A staff-selected Westy queue reserves automatic execution for this tenant.',
        'mint gate itself refuses approved schedule '.$scheduleId.' on computer '.$target);
}

// Keep every other piece of the successful fix intact so a weakened predicate is observable.
$refusals=[
    'exit code'=>["UPDATE jobs SET exit_code=1 WHERE id=?",[$job]],
    'unfinished job'=>["UPDATE jobs SET status='running' WHERE id=?",[$job]],
    'one-byte fix edit'=>["UPDATE jobs SET payload=CONCAT(payload,' ') WHERE id=?",[$job]],
    'undelivered fix'=>['UPDATE repair_executions SET delivered_at=NULL WHERE job_id=?',[$job]],
    'finish before delivery'=>['UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP() WHERE job_id=?',[$job]],
    'different run alert'=>['UPDATE automation_runs SET alert_id=1 WHERE id=?',[$run]],
    'terminal attempt'=>["UPDATE westy_repair_attempts SET state='verified' WHERE automation_run_id=?",[$run]],
    'paused queue'=>["UPDATE westy_alert_queues SET status='paused' WHERE id=?",[$queue]],
    'parked item'=>['UPDATE westy_alert_queues SET active_item_id=NULL WHERE id=?',[$queue]],
    'withdrawn sponsor'=>['UPDATE westy_tenant_sponsors SET revoked_at=UTC_TIMESTAMP() WHERE tenant_id=?',[1]],
    'expired observation window'=>['UPDATE jobs j JOIN repair_executions ex ON ex.job_id=j.id
        SET j.finished_at=UTC_TIMESTAMP()-INTERVAL 8401 SECOND,ex.delivered_at=UTC_TIMESTAMP()-INTERVAL 8431 SECOND WHERE j.id=?',[$job]],
];
foreach ($refusals as $name=>[$sql,$params]) {
    $p->beginTransaction();
    $p->prepare($sql)->execute($params);
    check($waiting()===null,'waiting check refused for '.$name);
    $p->rollBack();
}
$p->beginTransaction();
$policy=westy_policy_read($p,true);
$limits=$policy['capabilities']; $limits['print_repair']=false;
westy_policy_save($p,1,$policy['revision'],$limits);
check($waiting()===null,'revoking print repair ends the exception');
$p->rollBack();
$p->beginTransaction();
$changeC2('off');
check($waiting()===null,'turning C2 Off while the clear is waiting ends the exception');
$p->rollBack();

// Use an internally matching Spooler item and alert. A mismatch in the ordinary queue
// context must not be what holds these due, approved schedules.
$setRule=static function(string $identity,string $metric) use ($p,$alert):void {
    $p->prepare('UPDATE westy_alert_queue_items SET rule_key=? WHERE id=1')->execute([$identity]);
    $p->prepare('UPDATE alerts SET rule_key=?,metric_key=? WHERE id=?')->execute([$identity,$metric,$alert['id']]);
};
$setRule('svc_running:Spooler','svc_running');
$dispatch('skipped=5');
check($jobs()===2,'an active Spooler restart item holds every schedule');
$setRule($rule,$key);
if ($cardVerify) {
    $GLOBALS['s4_restart_clock']=strtotime('2026-09-17 18:00:00 UTC');
    check(!westy_repair_window_open($GLOBALS['s4_restart_clock']),'the delivery window has closed before observing the approved clear');
    check(strtotime($cards()[0]['expires_at'].' UTC')<time(),'the consumed card has passed its original delivery deadline');
    $p->beginTransaction();
    $p->prepare('UPDATE westy_queue_approvals SET expires_at=? WHERE job_id=?')->execute([$at($finish-31),$job]);
    check(westy_repair_reconcile($p,$w)['reason']==='authority_or_ownership_changed',
        'observation still refuses a consumed card that had expired before the recorded delivery');
    $p->rollBack();
}

// Move only this case's existing timestamps back between real completions. Preserve all
// outcome constraints and the exact relationships between the alert, samples and receipt.
$ageQuarterHour=static function() use ($p,$job,$run,$key,$rule,$alert):void {
    $p->beginTransaction();
    $p->exec('UPDATE script_schedules SET last_run_at=last_run_at-INTERVAL 15 MINUTE WHERE id=1');
    $p->exec('UPDATE westy_alert_queue_items SET started_at=started_at-INTERVAL 15 MINUTE WHERE id=1');
    $p->prepare('UPDATE jobs SET picked_at=picked_at-INTERVAL 15 MINUTE,finished_at=finished_at-INTERVAL 15 MINUTE
        WHERE id=? OR id IN (SELECT job_id FROM script_dispatch_links)')->execute([$job]);
    $p->prepare('UPDATE repair_executions SET created_at=created_at-INTERVAL 15 MINUTE,delivered_at=delivered_at-INTERVAL 15 MINUTE,
        expires_at=expires_at-INTERVAL 15 MINUTE WHERE job_id=? OR job_id IN (SELECT job_id FROM script_dispatch_links)')->execute([$job]);
    $p->prepare('UPDATE westy_queue_approvals SET created_at=created_at-INTERVAL 15 MINUTE,decided_at=decided_at-INTERVAL 15 MINUTE,
        expires_at=expires_at-INTERVAL 15 MINUTE WHERE job_id=?')->execute([$job]);
    $p->prepare('UPDATE automation_run_outcomes SET created_at=created_at-INTERVAL 15 MINUTE,job_terminal_at=job_terminal_at-INTERVAL 15 MINUTE,
        verification_due_at=verification_due_at-INTERVAL 15 MINUTE,evidence_observed_at=evidence_observed_at-INTERVAL 15 MINUTE,
        terminal_at=terminal_at-INTERVAL 15 MINUTE WHERE automation_run_id=?')->execute([$run]);
    $p->prepare('UPDATE alerts SET opened_at=opened_at-INTERVAL 15 MINUTE,resolved_at=resolved_at-INTERVAL 15 MINUTE WHERE id=?')->execute([$alert['id']]);
    $p->prepare('UPDATE alert_state SET last_eval_at=last_eval_at-INTERVAL 15 MINUTE,clear_since=clear_since-INTERVAL 15 MINUTE,
        breach_since=breach_since-INTERVAL 15 MINUTE WHERE agent_id=1 AND rule_key=?')->execute([$rule]);
    $p->prepare('UPDATE agent_metric_samples SET sampled_at=sampled_at-INTERVAL 15 MINUTE WHERE agent_id=1 AND metric_key=?
        ORDER BY sampled_at')->execute([$key]);
    $p->prepare('UPDATE repair_observations SET observed_at=observed_at-INTERVAL 15 MINUTE
        WHERE generation=(SELECT generation FROM repair_executions WHERE job_id=?) ORDER BY observed_at')->execute([$job]);
    $p->commit();
};

$checks=[];
for ($i=1;$i<=5;$i++) {
    if ($i>1) $ageQuarterHour();
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=1');
    $before=$jobs();
    $dispatch('fired=1, skipped=4');
    $id=$lastCheck();
    check($jobs()===$before+1 && $id>$checkJob && !in_array($id,$checks,true),
        'only the in-scope case computer gets a new check on due tick '.$i);
    $checks[]=$id;
    check((int)$p->query('SELECT COUNT(*) FROM script_schedules WHERE id IN (2,3,4,5) AND last_run_at IS NOT NULL')->fetchColumn()===0,
        'different body, second computer, one-byte copy and wrong interpreter all stay due');
    if ($i===1) {
        $p->beginTransaction();
        $r=tenant_query($p,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=?',[1,$id])->fetch();
        $j=$p->query('SELECT * FROM jobs WHERE id='.$id)->fetch();
        check(westy_queue_execution_approval($p,$r,$j)
            && !westy_queue_execution_approval($p,$r,array_replace($j,['payload'=>$j['payload'].' ']))
            && !westy_queue_execution_approval($p,$r,array_replace($j,['job_type'=>'cmd']))
            && !westy_queue_execution_approval($p,array_replace($r,['session_id'=>1]),$j)
            && !westy_queue_execution_approval($p,array_replace($r,['agent_id'=>3]),array_replace($j,['agent_id'=>3])),
            'the receipt gate independently requires the exact PowerShell check and case computer');
        // Stop writes in the caller's transaction. Roll back this branch after claim so the
        // very same receipt is the positive control at delivery.
        westy_queue_control($p,$queue,1,'admin','stop');
        check(westy_queue_get($p,$queue)['status']==='stopping' && !repair_execution_claim($p,$id,1)
            && $p->query('SELECT status FROM jobs WHERE id='.$id)->fetchColumn()==='expired',
            'Stop refuses and expires the reserved check at delivery');
        $p->rollBack();
    }
    $p->beginTransaction();
    $result='MP-METRIC: '.$key.'=0';
    check(repair_execution_claim($p,$id,1),'real polling claim accepts waiting check '.$i);
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),output=? WHERE id=?")
        ->execute([$result,$id]);
    $p->commit();
    script_metric_handle_completion($p,$id,1,'done',$result);
    $sampleCount=$p->prepare("SELECT COUNT(*) FROM agent_metric_samples WHERE agent_id=1 AND metric_key=? AND instance='Spooler' AND value=0");
    $sampleCount->execute([$key]);
    check((int)$sampleCount->fetchColumn()===$i,'the real completion hook stored zero number '.$i);
    if ($i===5) {
        // Exercise a due schedule racing the queue tick after the final result. The extra
        // reservation remains undelivered and contributes no monitoring sample.
        $p->exec('UPDATE script_schedules SET last_run_at=NULL WHERE id=1');
        $dispatch('fired=1, skipped=4');
        $late=$lastCheck();
        check($late>$id,'a final check is genuinely reserved while the attempt is still observing');
    }
    westy_queue_tick($p);
    $state=$attempt()['state'];
    check($state===($i<5?'observing':'verified') && $session()['status']===($i<5?'active':'done')
        && $item()['status']===($i<5?'active':'verified'),'queue tick records attempt, session and item after zero '.$i);
    if ($i===2) {
        check(westy_workflow_alert($p,(int)$alert['id'])['status']==='resolved' && !westy_queue_session_can_dispatch($p,1),
            'two zeros resolve the alert while normal fix dispatch is still refused');
    }
    if ($i===4) check(time()-strtotime($item()['started_at'].' UTC')>WESTY_QUEUE_ITEM_SECONDS && (int)westy_queue_get($p,$queue)['active_item_id']===1,
        'only the waiting clear retains its selected item beyond the ordinary two-hour limit');
}
$proof=westy_repair_evidence($p,$w,$attempt());
$st=$p->prepare('SELECT observed_at,healthy FROM repair_observations WHERE generation=? ORDER BY observed_at'); $st->execute([$proof['generation']]);
$samples=$st->fetchAll(); $times=array_map(static fn($row)=>strtotime($row['observed_at'].' UTC'),$samples);
$gaps=[];
for ($i=1;$i<count($times);$i++) $gaps[]=$times[$i]-$times[$i-1];
check(count($samples)===5 && array_sum(array_column($samples,'healthy'))===5 && $times[4]-$times[0]>=3600
    && min($gaps)>=900 && max($gaps)<=1200 && $times[4]<=strtotime($proof['finished_at'].' UTC')+8400
    && $proof['outcome_state']==='healed' && westy_workflow_for_session($p,1)['remote_state']==='resolved',
    'five attributed healthy observations span an hour and the ticket receiver acknowledged resolution');
$p->exec('UPDATE script_schedules SET last_run_at=NULL WHERE id=1');
$dispatch('skipped=5');
if ($automatic) westy_queue_control($p,$queue,1,'admin','stop');
westy_queue_tick($p);
check(westy_queue_active($p)===null && westy_queue_get($p,$queue)['status']===($automatic?'stopped':'completed'),
    'the stopped or normally completed queue released the tenant before the last claim');
$p->beginTransaction();
check(!repair_execution_claim($p,$late,1) && $p->query('SELECT status FROM jobs WHERE id='.$late)->fetchColumn()==='expired',
    'a receipt reserved for the finished case cannot fall back to ordinary delivery after the slot is released');
$p->commit();
echo "PASS print queue ".($automatic?'automatic':'approved card')."/verified ($pass checks)\n";
