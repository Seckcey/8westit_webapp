<?php
/** Exercise the case driver, real v2 reservation, delivery, sustained verification and billing producer. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'), ['127.0.0.1','localhost'], true)) exit(2);
$scenarios=['absent','server','rejected','memory_fix','verified','verified_v3','adaptive'];
if ($argc===1) {
    foreach ($scenarios as $scenario) {
        $child=proc_open([PHP_BINARY,__FILE__,$scenario],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child)!==0) exit(1);
    }
    exit(0);
}
if ($argc!==2 || !in_array($argv[1],$scenarios,true)) exit(2);
$scenario=$argv[1];
if ($scenario==='adaptive') { $helperRule='cpu'; require __DIR__.'/repair_helper_no_action_mysql_fixture.php'; return; }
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
    UPDATE clients SET name='Synthetic office' WHERE tenant_id=1 AND id=1;");
foreach (['2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql','2026-11-20_westy_case_log.sql',
          '2026-11-21_recipe_prestate.sql'] as $file) mp_test_execute_sql_file($p,mp_test_migration($file));
$rule=$scenario==='memory_fix' ? 'mem' : 'cpu';
$key=$rule==='mem' ? 'maint_memory_helper_restart' : 'maint_cpu_helper_restart';
$catalog=array_column(mp_builtin_script_catalog(),null,'key');
$setAlert=static function(string $metric) use ($p): void {
    $p->prepare("UPDATE alerts SET rule_key=?,metric_key=?,instance='',compare_op='gt',threshold=97 WHERE id=1 AND agent_id=1")
        ->execute([$metric,$metric]);
    $p->prepare('UPDATE westy_alert_queue_items SET rule_key=? WHERE tenant_id=1 AND session_id=1 AND alert_id=1')->execute([$metric]);
};
repair_test_selected_queue($p,$customer,1,$rule,'Synthetic high resource use');
$setAlert($rule);
$session=static fn()=>westy_diag_session_get($p,1,1);
$workflow=westy_workflow_for_session($p,1);
$tick=static fn()=>westy_repair_step($p,$session());
$jobs=static fn()=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
$ledger=static fn()=>$p->query("SELECT action FROM ai_actions WHERE tenant_id=1 AND session_id=1
    AND action_class IN ('A1','A2') AND phase='recorded' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$lines=static fn()=>westy_case_log_rows($p,$workflow['id']);
check(westy_autonomy_effective($p,$session(),'C1',westy_repair_recipe($rule))['level']==='auto','C1 Auto client');
check(!self_healing_v2_device_wide_ready($p),'storage starts without the whole-computer migration');
if ($scenario==='absent') {
    check(self_healing_v2_profile_bind(1,$catalog[$key],'cpu',$p)['reason_code']==='device_wide_unavailable','CPU binding requires both checks');
    check($tick() && $session()['status']==='error' && !$tick(),'missing storage closes the case once');
    $handoff=westy_workflow_reconcile($p,$session(),'repair_test_receiver');
    check($handoff['remote_state']==='needs_human' && $handoff['pending_payload']===null
        && (array_column($lines(),'summary','step_key')['setup:import:suggested']??null)===
            'Whole-computer repair storage is unavailable. A technician must review this alert.'
        && $ledger()===[] && !$jobs() && !(int)$p->query("SELECT COUNT(*) FROM scripts WHERE tenant_id=1 AND catalog_key='maint_cpu_helper_restart'")->fetchColumn(),
        'a person receives the case before import, enable or dispatch');
    exit(0);
}
mp_test_execute_sql_file($p,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql'));
check(self_healing_v2_device_wide_ready($p),'both existing checks are enforced');
if ($scenario==='verified_v3') {
    mp_test_execute_sql_file($p,mp_test_migration('2026-12-07_self_heal_baseline_trigger.sql'));
    check(self_healing_v2_device_wide_ready($p,3),'verify the original CPU helper through setup, delivery and recovery on v3');
}
if ($scenario==='server') {
    $p->exec("UPDATE agents SET os_name='Windows Server 2022' WHERE tenant_id=1 AND id=1");
    check(!$tick() && !$tick() && !$jobs() && $ledger()===[]
        && (array_column($lines(),'summary','step_key')['setup:import:suggested']??null)==='This fix requires a workstation with a whole-computer CPU alert.',
        'known server cannot set up CPU recovery');
    exit(0);
}
check($tick() && $ledger()===['catalog_import'],'case imports the reviewed script');
$q=$p->prepare('SELECT * FROM scripts WHERE tenant_id=? AND catalog_key=?');
$q->execute([1,$key]); $script=$q->fetch();
check($script['body']===$catalog[$key]['body'] && $tick() && $ledger()===['catalog_import','automation_create'],'audited creation');
$q=$p->prepare('SELECT * FROM automations WHERE tenant_id=? AND script_id=?');
$q->execute([1,$script['id']]); $fix=$q->fetch(); $id=(int)$fix['id'];
$policy=self_healing_v2_policy_fetch($p,$id);
check((int)$fix['is_enabled']===0 && $fix['scope_type']==='client' && (int)$fix['scope_id']===1 && $fix['match_rule']===$rule
    && $policy['match_rule_key']===$rule && $policy['match_metric_key']===$rule && $policy['match_instance']==='','exact client fix is created Off');
$enabled=$tick();
$q->execute([1,$script['id']]);
check($enabled && (int)$q->fetch()['is_enabled']===1 && $ledger()===['catalog_import','automation_create','automation_enable'] && !$jobs(),
    'separate audited step enables the fix');
$dispatch=static fn(?int $sid,bool $preview=false)=>automation_dispatch_candidate($id,['id'=>1,'agent_id'=>1],$sid,$preview);
$preview=$dispatch(1,true);
check($preview['ok'] && $preview['standing_approval']['item']==='standing' && $preview['standing_approval']['script']==='standing',
    'both exact materials have standing coverage');
check(!$dispatch(null,true)['ok'] && !$dispatch(null)['ok'] && !$jobs(),'standalone preview and reservation refused');

// In each direction the same case, device, scope, enabled automation and approvals first work above.
$other=$rule==='cpu'?'mem':'cpu';
$setAlert($other);
check(!self_healing_v2_profile_bind($id,$catalog[$key],$other,$p)['ok'] && westy_repair_choices($p,$workflow,false)===[]
    && !$dispatch(1,true)['ok'] && !$dispatch(1)['ok'] && !$jobs(),"a $other alert cannot bind or dispatch the $rule fix");
if ($scenario==='memory_fix') exit(0);
$setAlert('cpu');
if ($scenario==='rejected') {
    mp_active_tenant_write($p,1,static fn()=>repair_test_reject_current($p,'script',(int)$script['id']));
    $refused=$dispatch(1);
    check(!$refused['ok'] && $refused['script_state']===MP_APPROVAL_REJECTED && !$jobs(),'reviewer refusal survives Auto');
    exit(0);
}
$caps=westy_policy_read($p);
$off=$caps['capabilities']; $off['low_risk_actions']=false;
westy_policy_save($p,1,$caps['revision'],$off);
check(westy_repair_choices($p,$workflow)===[] && !$dispatch(1)['ok'] && !$jobs(),'revoking low-risk actions prevents CPU repair');
westy_policy_save($p,1,westy_policy_read($p)['revision'],$caps['capabilities']);
check($tick() && $jobs()===1,'case reserves one CPU job');
$attempt=static fn()=>westy_repair_current_attempt($p,$workflow);
$run=(int)$attempt()['automation_run_id'];
$q=$p->prepare('SELECT ar.job_id,o.trigger_rule_key,o.trigger_metric_key,o.trigger_instance FROM automation_runs ar
    JOIN automation_run_outcomes o ON o.automation_run_id=ar.id WHERE ar.id=? AND ar.automation_id=? AND ar.agent_id=1');
$q->execute([$run,$id]); $receipt=$q->fetch(); $job=(int)$receipt['job_id'];
check($receipt['trigger_rule_key']==='cpu' && $receipt['trigger_metric_key']==='cpu' && $receipt['trigger_instance']===''
    && $tick() && $jobs()===1,'immutable CPU snapshot and one job on replay');
$p->beginTransaction();
try {
    $p->exec("UPDATE agents SET os_name='Windows Server' WHERE tenant_id=1 AND id=1");
    check(!repair_execution_claim($p,$job,1),'workstation gate rechecked at delivery');
} finally { $p->rollBack(); }
$json='{"logical_processors":4,"total_cpu_pct":80,"top_category":"listed_helper","helper":"WmiPrvSE","helper_cpu_pct":28,"action":"end_process","reason":"acted"}';
$searchJson=str_replace(['WmiPrvSE','end_process'],['SearchIndexer','restart_service'],$json);
$noCause='{"logical_processors":4,"total_cpu_pct":74,"top_category":"listed_helper","helper":"WmiPrvSE","helper_cpu_pct":30,"action":"none","reason":"not_main_cause"}';
foreach ([[$json,'Nothing was undone: the Windows helper starts again by itself.'],
    [$searchJson,'Windows Search may be stopped and must be checked.'],[$noCause,'No CPU helper was changed.']] as [$facts,$note]) {
    $p->beginTransaction();
    try {
        check(repair_execution_claim($p,$job,1),'failure belongs to a delivered CPU job');
        $p->prepare("UPDATE jobs SET status='error',picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=1,output=? WHERE id=? AND agent_id=1")
            ->execute(['MP-PRESTATE-V1 '.$facts."\nPrivate endpoint detail",$job]);
        $result=westy_repair_reconcile($p,$workflow);
        $event=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
        check($result['state']==='failed' && $attempt()['prestate_json']===$facts && $attempt()['rollback_job_id']===null
            && $event['action']==='escalate' && $event['summary']==='The repair did not produce verified sustained recovery. Frankie must review the saved attempt. '.$note
            && $jobs()===1,'CPU escalation uses the verified action and keeps the device output private');
        if ($facts===$noCause) {
            check(westy_case_log_sync($p,$workflow) && westy_case_log_sync($p,$workflow),'refusal case log syncs twice');
            $findings=array_values(array_filter($lines(),static fn($row)=>$row['kind']==='finding' && $row['summary']===$note));
            check(count($findings)===1 && $findings[0]['evidence_sha256']===hash('sha256',$facts)
                && !array_filter($lines(),static fn($row)=>str_contains((string)$row['milepost_ref'],';service:')),
                'the refusal records the fixed sentence once and bills nothing');
        }
    } finally { $p->rollBack(); $GLOBALS['remote']='working'; }
}
$p->beginTransaction();
check(repair_execution_claim($p,$job,1),'workstation claims this exact CPU job');
$p->commit();
repair_test_recovered_job($p,$workflow,$job,'cpu',52,'MP-PRESTATE-V1 '.$json."\nThe CPU helper action completed.");
$bills=static fn()=>array_values(array_filter($lines(),static fn($row)=>str_contains((string)$row['milepost_ref'],';service:')));
check(!$dispatch(1,true)['ok'] && westy_case_log_sync($p,$workflow) && $bills()===[],'resolved alert and healed v2 outcome alone do not bill');
$p->beginTransaction();
try {
    $p->prepare('DELETE FROM repair_observations WHERE generation=(SELECT generation FROM repair_executions WHERE job_id=? AND tenant_id=1)')->execute([$job]);
    check(westy_repair_reconcile($p,$workflow)['state']!=='verified' && westy_case_log_sync($p,$workflow) && $bills()===[],
        'without the monitoring window reconciliation cannot verify or bill');
} finally { $p->rollBack(); $GLOBALS['remote']='working'; }
check(westy_repair_reconcile($p,$workflow)['state']==='verified' && $attempt()['prestate_sha256']===hash('sha256',$json)
    && $attempt()['rollback_state']==='not_needed','sustained CPU recovery verifies the delivered action');
$q=$p->prepare("SELECT action_class FROM ai_actions WHERE tenant_id=1 AND session_id=1 AND phase='delivered' AND job_id=?");
$q->execute([$job]);
check($q->fetchColumn()==='C1' && count(repair_test_policy_audits($p))>0,'C1 delivery and policy use audited');
check(westy_case_log_sync($p,$workflow) && westy_case_log_sync($p,$workflow),'second billing sync succeeds');
$billed=$bills();
check(count($billed)===1 && $billed[0]['kind']==='verify' && $billed[0]['step_key']==='outcome:'.$run
    && str_ends_with($billed[0]['milepost_ref'],';service:cpu_helper_restart')
    && json_decode($billed[0]['evidence_ref'],true,32,JSON_THROW_ON_ERROR)['service']==='cpu_helper_restart'
    && westy_case_log_verify($workflow['id'],$lines()) && $jobs()===1,'exactly one verified, hash-bound CPU billing line');
$reopen=$p->prepare("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status='open',a.resolved_at=NULL
    WHERE ag.tenant_id=? AND ag.id=? AND a.id=?");
$reopen->execute([1,$workflow['agent_id'],$workflow['alert_id']]);
check(westy_repair_reconcile($p,$workflow)['state']==='recurrence' && westy_case_log_sync($p,$workflow)
    && $bills()===$billed && $jobs()===1,'recurrence retains the original verified outcome exactly once');
