<?php
/** Baseline case setup, dispatch, sweep evidence and handoff in the disposable repair fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'), ['127.0.0.1','localhost'], true)) exit(2);
$scenarios = ['absent','gates','verified','broken','missing','manual'];
if ($argc === 1) {
    foreach ($scenarios as $scenario) {
        $child = proc_open([PHP_BINARY,__FILE__,$scenario],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child) !== 0) exit(1);
    }
    exit(0);
}
if ($argc !== 2 || !in_array($argv[1],$scenarios,true)) exit(2);
$scenario=$argv[1];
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
$finish=time()-6800; $at=static fn(int $n):string=>gmdate('Y-m-d H:i:s',$finish+$n);
$p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE id=1')->execute([$at(-120)]);
$p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE session_id=1')->execute([$at(-120)]);
$p->prepare('UPDATE automation_runs SET created_at=? WHERE id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE westy_repair_attempts SET created_at=? WHERE automation_run_id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE job_id=? AND delivered_at IS NOT NULL')
    ->execute([$at(-60),$at(-30),$at(240),$job]);
$json='{"total_bytes":4294967296,"top_category":"listed_helper","helper":"WmiPrvSE","helper_bytes":805306368,"action":"end_process","reason":"acted"}';
$p->prepare("UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=?,status='done',exit_code=0,output=? WHERE id=?")
    ->execute([$at(-60),$at(-60),$at(-30),$at(0),'MP-PRESTATE-V1 '.$json,$job]);
$p->prepare("UPDATE alerts SET opened_at=? WHERE id=1")->execute([$at(-300)]);
repair_observation_record($p,1,'mem','none',42,$at(1));
repair_observation_record($p,1,$rule,'none',42,$at(2));
baseline_repair_observe($p,1,'mem','insufficient',null,$at(3));
baseline_repair_observe($p,1,'mem','no_data',null,$at(4));
tenant_unbind();tenant_bind(2);
try { baseline_repair_observe($p,1,'mem','anomalous',99,$at(5)); }
finally { tenant_unbind();tenant_bind(1); }
check(baseline_repair_evidence($p,$run)===null,'thresholds, missing readings, and foreign tenant sweeps cannot supply baseline evidence');
foreach (['job_done','verification_pending'] as $state) check(self_healing_v2_outcome_reconcile_one($p,$run)['state']===$state,'outcome reaches '.$state);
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
    $p->prepare("UPDATE westy_repair_attempts SET state='observing' WHERE automation_run_id=?")->execute([$run]);
    check(baseline_repair_waiting($p,$w,$finish+8000) && !baseline_repair_waiting($p,$w,$finish+26401),
        'baseline observation survives the ordinary two-hour queue cut only through its bounded deadline');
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
