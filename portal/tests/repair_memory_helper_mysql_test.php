<?php
/** Actual case setup, approval, claim, observation and billing evidence in the disposable repair fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'), ['127.0.0.1','localhost'], true)) exit(2);
$scenarios = ['absent','server','rejected','verified','verified_v3','adaptive'];
if ($argc === 1) {
    foreach ($scenarios as $scenario) {
        $child = proc_open([PHP_BINARY,__FILE__,$scenario],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child) !== 0) exit(1);
    }
    exit(0);
}
if ($argc !== 2 || !in_array($argv[1],$scenarios,true)) exit(2);
$scenario=$argv[1];
if ($scenario==='adaptive') { $helperRule='mem'; require __DIR__.'/repair_helper_no_action_mysql_fixture.php'; return; }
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
    UPDATE alerts SET rule_key='mem', metric_key='mem', instance='', compare_op='gt', threshold=97 WHERE agent_id=1 AND id=1;");
foreach (['2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql','2026-11-20_westy_case_log.sql',
          '2026-11-21_recipe_prestate.sql'] as $file) mp_test_execute_sql_file($p,mp_test_migration($file));
repair_test_selected_queue($p,$customer,1,'mem','Synthetic high memory');
$key='maint_memory_helper_restart';
$entry=array_column(mp_builtin_script_catalog(),null,'key')[$key];
$session=static fn()=>westy_diag_session_get($p,1,1);
$workflow=westy_workflow_for_session($p,1);
$jobs=static fn()=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
$settingsLedger=static fn()=>$p->query("SELECT action FROM ai_actions WHERE tenant_id=1 AND session_id=1
    AND action_class IN ('A1','A2') AND phase='recorded' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$tick=static fn()=>westy_repair_step($p,$session());
$caseLines=static fn()=>westy_case_log_rows($p,$workflow['id']);
check(westy_autonomy_effective($p,$session(),'C1',westy_repair_recipe('mem'))['level']==='auto','real client C1 Auto');

// The older outcome CHECK rejects even a correctly bound dispatch. Exercise the actual snapshot table.
$snapshotAccepted=static function(string $rule,string $metric,string $instance,int $timeout=15) use ($p): bool {
    $p->beginTransaction();
    try {
        $p->exec('INSERT INTO automation_runs(automation_id,alert_id,agent_id) VALUES(1,1,1)');
        $id=(int)$p->lastInsertId();
        $q=$p->prepare('INSERT INTO automation_run_outcomes(automation_run_id,approval_fingerprint,trigger_rule_key,
            trigger_metric_key,trigger_instance,verification_timeout_min) VALUES(?,?,?,?,?,?)');
        $q->execute([$id,str_repeat('a',64),$rule,$metric,$instance,$timeout]);
        return true;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1]??0)!==3819) throw $e;
        return false;
    } finally { $p->rollBack(); }
};
check(!$snapshotAccepted('mem','mem','') && $snapshotAccepted('mem:x','mem','x'),'old snapshot CHECK reproduced');
check(!self_healing_v2_device_wide_ready($p),'schema starts without whole-computer support');
if ($scenario!=='absent') {
    $migration=mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql');
    mp_test_execute_sql_file($p,$migration);
    mp_test_execute_sql_file($p,$migration);
    check(self_healing_v2_device_wide_ready($p),'the same connection observes both migrations');
    check($snapshotAccepted('mem','mem','') && $snapshotAccepted('cpu','cpu','') && $snapshotAccepted('mem:x','mem','x')
        && !$snapshotAccepted('disk_pct','disk_pct','') && !$snapshotAccepted('svc_running','svc_running','')
        && !$snapshotAccepted('cpu','mem','') && !$snapshotAccepted('MEM','MEM','') && !$snapshotAccepted('mem ','mem','')
        && !$snapshotAccepted('mem','mem','',0),'the outcome CHECK preserves exact keys and timeout bounds');
}
if ($scenario==='verified_v3') {
    mp_test_execute_sql_file($p,mp_test_migration('2026-12-07_self_heal_baseline_trigger.sql'));
    check(self_healing_v2_device_wide_ready($p,3),'verify the original memory helper through setup, delivery and recovery on v3');
}
if ($scenario==='absent' || $scenario==='server') {
    if ($scenario==='server') $p->exec("UPDATE agents SET os_name='Windows Server 2022' WHERE tenant_id=1 AND id=1");
    else {
        check(self_healing_v2_profile_bind(1,$entry,'mem',$p)['reason_code']==='device_wide_unavailable','bind refuses absent checks');
        $policy=self_healing_v2_policy_fetch($p,1);
        $p->beginTransaction();
        try {
            check(!self_healing_v2_policy_save($p,1,array_replace($policy,
                ['match_rule_key'=>'mem','match_metric_key'=>'mem','match_instance'=>''])), 'locked save refuses absent checks');
        } finally { $p->rollBack(); }
        check(self_healing_v2_policy_fetch($p,1)===$policy,'old policy preserved');
    }
    check(westy_repair_choices($p,$workflow)===[],'no eligible choice for '.$scenario);
    if ($scenario==='absent') {
        check($tick() && $session()['status']==='error' && !$tick(),'missing migration closes the session once for handoff');
        $handed=westy_workflow_reconcile($p,$session(),'repair_test_receiver');
        check($handed['remote_state']==='needs_human' && $handed['pending_payload']===null,
            'the ordinary ticket workflow hands the case to a technician');
    } else {
        check(!$tick() && !$tick(),'a known server cannot set up this fix');
    }
    $notes=array_column($caseLines(),'summary','step_key');
    $expected=$scenario==='server' ? 'This fix requires a workstation with a whole-computer memory alert.'
        : 'Whole-computer repair storage is unavailable. A technician must review this alert.';
    check(($notes['setup:import:suggested']??null)===$expected && $settingsLedger()===[] && !$jobs()
        && (int)$p->query("SELECT COUNT(*) FROM scripts WHERE tenant_id=1 AND catalog_key='maint_memory_helper_restart'")->fetchColumn()===0,
        'technician receives the reason with no imported fix, settings action or job');
    exit(0);
}

check($tick() && $settingsLedger()===['catalog_import'],'case imports the exact memory script');
$q=$p->prepare('SELECT * FROM scripts WHERE tenant_id=? AND catalog_key=?');
$q->execute([1,$key]); $script=$q->fetch();
check($script['body']===$entry['body'] && $tick() && $settingsLedger()===['catalog_import','automation_create'],'case creates the fix');
$q=$p->prepare('SELECT * FROM automations WHERE tenant_id=? AND script_id=?');
$q->execute([1,$script['id']]); $fix=$q->fetch(); $id=(int)$fix['id'];
$policy=self_healing_v2_policy_fetch($p,$id);
check((int)$fix['is_enabled']===0 && $fix['match_rule']==='mem' && $fix['scope_type']==='client' && (int)$fix['scope_id']===1
    && $policy['match_rule_key']==='mem' && $policy['match_metric_key']==='mem' && $policy['match_instance']==='',
    'case saves a client-only fix Off with a literal empty instance');
check($tick() && $settingsLedger()===['catalog_import','automation_create','automation_enable'] && !$jobs(),
    'case enables in a separate audited step');
$dispatch=static fn(?int $sid,bool $preview=false)=>automation_dispatch_candidate($id,['id'=>1,'agent_id'=>1],$sid,$preview);
$preview=$dispatch(1,true);
check($preview['ok'] && $preview['standing_approval']['item']==='standing' && $preview['standing_approval']['script']==='standing',
    'standing approval covers both exact materials');
check(!$dispatch(null)['ok'] && !$dispatch(null,true)['ok'] && !$jobs(),'standalone dispatch and preview refused');
$caps=westy_policy_read($p);
$off=$caps['capabilities']; $off['low_risk_actions']=false;
westy_policy_save($p,1,$caps['revision'],$off);
check(westy_repair_choices($p,$workflow)===[] && !$dispatch(1)['ok'] && !$jobs(),'revoking low-risk actions blocks the fix');
westy_policy_save($p,1,westy_policy_read($p)['revision'],$caps['capabilities']);
if ($scenario==='rejected') {
    mp_active_tenant_write($p,1,static fn()=>repair_test_reject_current($p,'script',(int)$script['id']));
    $refused=$dispatch(1);
    check(!$refused['ok'] && $refused['script_state']===MP_APPROVAL_REJECTED && !$jobs(),'reviewer refusal wins');
    exit(0);
}
check($tick() && $jobs()===1,'one job reserved');
$attempt=static fn()=>westy_repair_current_attempt($p,$workflow);
$run=(int)$attempt()['automation_run_id'];
$q=$p->prepare('SELECT ar.job_id,o.trigger_rule_key,o.trigger_metric_key,o.trigger_instance FROM automation_runs ar
    JOIN automation_run_outcomes o ON o.automation_run_id=ar.id WHERE ar.id=? AND ar.automation_id=? AND ar.agent_id=1');
$q->execute([$run,$id]); $receipt=$q->fetch(); $job=(int)$receipt['job_id'];
check($receipt['trigger_rule_key']==='mem' && $receipt['trigger_metric_key']==='mem' && $receipt['trigger_instance']===''
    && $tick() && $jobs()===1,'snapshot preserves the exact alert and a repeated tick creates no second job');
$p->beginTransaction();
try {
    $p->exec("UPDATE agents SET os_name='Windows Server' WHERE tenant_id=1 AND id=1");
    check(!repair_execution_claim($p,$job,1),'changed server inventory blocks delivery');
} finally { $p->rollBack(); }
$json='{"total_bytes":4294967296,"top_category":"listed_helper","helper":"WmiPrvSE","helper_bytes":805306368,"action":"end_process","reason":"acted"}';
$searchJson=str_replace(['WmiPrvSE','end_process'],['SearchIndexer','restart_service'],$json);
foreach ([
    ['MP-PRESTATE-V1 '.$searchJson, 'captured', 'Windows Search may be stopped and must be checked.'],
    ['MP-PRESTATE-V1 '.$json, 'captured', 'Nothing was undone: the Windows helper starts again by itself.'],
    ['Untrusted device text', 'missing', 'The computer did not report its state before the fix. Windows Search may be stopped and must be checked.'],
] as [$output,$prestate,$expected]) {
    $p->beginTransaction();
    try {
        check(repair_execution_claim($p,$job,1),'claim the memory fix before testing its failed handoff');
        $p->prepare("UPDATE jobs SET status='error',picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=-2,output=? WHERE id=? AND agent_id=1")
            ->execute([$output."\nUntrusted endpoint detail",$job]);
        if ($output==='MP-PRESTATE-V1 '.$json) {
            $r=$attempt();
            westy_repair_record_facts($p,$workflow,$r,westy_repair_evidence($p,$workflow,$r),$r['state']);
            check($attempt()['prestate_json']===$json,'process action already captured before the failed tick');
        }
        $result=westy_repair_reconcile($p,$workflow);
        $row=$attempt();
        $event=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
        check($result['state']==='failed' && $row['prestate_state']===$prestate && $row['rollback_state']==='none_declared'
            && $row['rollback_job_id']===null && $jobs()===1 && $event['action']==='escalate'
            && $event['summary']==='The repair did not produce verified sustained recovery. Frankie must review the saved attempt. '.$expected,
            'failed memory repair sends the fixed action-specific technician note');
    } finally { $p->rollBack(); $GLOBALS['remote']='working'; }
}
$p->beginTransaction();
check(repair_execution_claim($p,$job,1),'the workstation claims its exact job');
$p->commit();
repair_test_recovered_job($p,$workflow,$job,'mem',52,'MP-PRESTATE-V1 '.$json."\nThe memory helper action completed.");
require_once $root.'/lib/baseline_repair.php';
$observations=static fn()=>$p->query('SELECT generation,observed_at,healthy FROM repair_observations ORDER BY generation,observed_at')->fetchAll();
$thresholdRows=$observations();
baseline_repair_observe($p,1,'mem','anomalous',99,gmdate('Y-m-d H:i:s'));
check($observations()===$thresholdRows,'baseline assessments never write to a threshold helper receipt');
$services=static fn()=>array_values(array_filter($caseLines(),static fn($r)=>str_contains((string)$r['milepost_ref'],';service:')));
check(!$dispatch(1,true)['ok'] && westy_case_log_sync($p,$workflow) && $services()===[],
    'a resolved alert alone grants neither dispatch nor billing');
$result=westy_repair_reconcile($p,$workflow); $after=$attempt();
check($result['state']==='verified' && $after['prestate_json']===$json && $after['prestate_sha256']===hash('sha256',$json)
    && $after['rollback_state']==='not_needed' && $after['rollback_job_id']===null,'sustained healthy memory verifies the exact claimed repair');
$q=$p->prepare("SELECT action_class FROM ai_actions WHERE tenant_id=1 AND session_id=1 AND phase='delivered' AND job_id=?");
$q->execute([$job]);
check($q->fetchColumn()==='C1' && count(repair_test_policy_audits($p))>0,'C1 delivery and policy use audited');
check(westy_case_log_sync($p,$workflow) && westy_case_log_sync($p,$workflow),'replay the ordinary billing evidence producer');
$billed=$services();
check(count($billed)===1 && $billed[0]['kind']==='verify' && $billed[0]['step_key']==='outcome:'.$run
    && str_ends_with($billed[0]['milepost_ref'],';service:memory_helper_restart')
    && json_decode($billed[0]['evidence_ref'],true,32,JSON_THROW_ON_ERROR)['service']==='memory_helper_restart'
    && westy_case_log_verify($workflow['id'],$caseLines()) && $jobs()===1,'one hash-chained billing reference for the verified run');
$reopen=$p->prepare("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status='open',a.resolved_at=NULL
    WHERE ag.tenant_id=? AND ag.id=? AND a.id=?");
$reopen->execute([1,$workflow['agent_id'],$workflow['alert_id']]);
check(westy_repair_reconcile($p,$workflow)['state']==='recurrence' && westy_case_log_sync($p,$workflow)
    && $services()===$billed && $jobs()===1,'recurrence retains the original verified outcome exactly once');
