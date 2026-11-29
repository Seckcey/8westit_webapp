<?php
/** Real case setup, standing approval, endpoint claim, monitoring and escalation on a disposable MySQL database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || !in_array(getenv('MILEPOST_TEST_DB_HOST'), ['localhost','127.0.0.1'], true)) exit(2);
$scenarios=['percent','free','propose','reject'];
if ($argc===1) {
    foreach ($scenarios as $scenario) {
        $child=proc_open([PHP_BINARY,__FILE__,$scenario],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child)!==0) exit(1);
    }
    exit(0);
}
if ($argc!==2 || !in_array($argv[1],$scenarios,true)) exit(2);
$scenario=$argv[1];
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
// The shared repair fixture requires the disposable schema/drop opt-in and seeds the medium policy.
$argv[]='--standing';
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once $root.'/lib/westy_case_setup.php';
require_once $root.'/lib/westy_cleanup_stop.php';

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
    CREATE TABLE sites(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    CREATE TABLE device_groups(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    UPDATE clients SET name='Synthetic north office' WHERE tenant_id=1 AND id=1;");
foreach (['2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql','2026-11-20_westy_case_log.sql','2026-11-21_recipe_prestate.sql'] as $file) {
    mp_test_execute_sql_file($p,mp_test_migration($file));
}
$hardware=file_get_contents(mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
check(preg_match('/^CREATE TABLE westy_device_cleanup_stops \([\s\S]*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/m',$hardware,$definition)===1,'actual cleanup Stop schema');
$p->exec($definition[0]);
$metric=$scenario==='free' ? 'disk_free_gb' : 'disk_pct';
$rule=$metric.':D:';
$key='maint_recycle_cleanup_d';
$body=mp_catalog_data_drive_cleanup_body('D');
$p->prepare("UPDATE alerts SET rule_key=?,metric_key=?,instance='D:',compare_op=?,threshold=? WHERE id=1 AND agent_id=1")
    ->execute([$rule,$metric,$metric==='disk_pct'?'gt':'lt',$metric==='disk_pct'?95:5]);
repair_test_selected_queue($p,$customer,1,$rule,'Synthetic low data drive');
$session=static fn()=>westy_diag_session_get($p,1,1);
$workflow=westy_workflow_for_session($p,1);
$jobs=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
$cards=static fn():array=>$p->query('SELECT * FROM westy_queue_approvals WHERE tenant_id=1 ORDER BY id')->fetchAll();
$decisions=static fn():array=>$p->query('SELECT * FROM automation_approval_decisions WHERE tenant_id=1 ORDER BY id')->fetchAll();
$ledger=static fn():array=>$p->query("SELECT action FROM ai_actions WHERE tenant_id=1 AND session_id=1 AND action_class IN ('A1','A2') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$tick=static fn():bool=>westy_repair_step($p,$session());
$attempt=static fn()=>westy_repair_current_attempt($p,$workflow);
$policy=automation_standing_read($p);
check((int)$policy['enabled']===1 && $policy['max_risk']==='medium'
    && westy_autonomy_effective($p,$session(),'C1',westy_repair_recipe($rule))['level']==='auto','medium standing policy and client C1 Auto');
$originalDecisions=$decisions();
check($tick() && $ledger()===['catalog_import'],'case imports only its reviewed repair');
$q=$p->prepare('SELECT * FROM scripts WHERE tenant_id=1 AND catalog_key=?');
$q->execute([$key]); $script=$q->fetch(); $scriptId=(int)$script['id'];
check($script['body']===$body && $tick() && $ledger()===['catalog_import','automation_create'],'case creates its fix after import');
$q=$p->prepare('SELECT * FROM automations WHERE tenant_id=1 AND script_id=?');
$q->execute([$scriptId]); $fix=$q->fetch(); $id=(int)$fix['id'];
check($fix['match_rule']===$rule && $fix['scope_type']==='client' && (int)$fix['scope_id']===1 && (int)$fix['is_enabled']===0,'created OFF for this client and exact alert');
check($tick() && $ledger()===['catalog_import','automation_create','automation_enable'] && $decisions()===$originalDecisions
    && !$jobs() && !$cards() && $attempt()===null,'separate enable step creates no job or human approval');
$alert=['id'=>1,'agent_id'=>1];
$dispatch=static fn(?int $sid, bool $preview=false):array=>automation_dispatch_candidate($id,$alert,$sid,$preview);
$authority=static function(array $fixDelta=[],array $scriptDelta=[]) use ($p,$id,$scriptId):bool {
    return mp_active_tenant_write($p,1,static function() use ($p,$id,$scriptId,$fixDelta,$scriptDelta):bool {
        return westy_repair_authority($p,1,array_replace(mp_lock_row($p,'automations',$id),$fixDelta),
            array_replace(mp_lock_row($p,'scripts',$scriptId),$scriptDelta));
    });
};
$preview=$dispatch(1,true);
check($authority() && $preview['ok'] && $preview['reason']==='eligible' && $preview['standing_approval']['item']==='standing'
    && $preview['standing_approval']['script']==='standing','enabled material is eligible under standing approval in the selected case');
check($dispatch(null)===['ok'=>false,'reason'=>'safety_blocked'] && $dispatch(null,true)===['ok'=>false,'reason'=>'safety_blocked']
    && !$jobs(),'standalone dispatch and preview cannot borrow case authority');
$otherRule=$metric.':E:';
check(!$authority(['match_rule'=>$otherRule]) && !$authority(['v2_policy'=>null])
    && !$authority([],['body'=>mp_catalog_data_drive_cleanup_body('E')]),'different rule, legacy policy and swapped drive body are refused');
$otherMetric=($metric==='disk_pct'?'disk_free_gb':'disk_pct').':D:';
$alternate=self_healing_v2_profile_bind($id,mp_catalog_self_heal_profile($key),$otherMetric);
check($alternate['ok'] && !$authority(['match_rule'=>$otherMetric,'v2_policy'=>$alternate['policy']]),
    'even a valid v2 contract for the other metric on this drive has no authority for this alert');
$setMatch=$p->prepare('UPDATE automations SET match_rule=? WHERE tenant_id=1 AND id=?');
$setMatch->execute([$otherRule,$id]);
check(!$dispatch(1)['ok'] && !$jobs() && !$cards(),'persisted E: rule cannot dispatch the D: cleanup');
$setMatch->execute([$rule,$id]);
$changed=preg_replace('/\n/',"\r\n",$body,1);
check(strlen($changed)===strlen($body)+1 && mp_catalog_self_heal_profile_for_script(array_replace($script,['body'=>$changed]))!==null
    && !$authority([],['body'=>$changed]),'one extra CR still passes normalized provenance but fails exact repair authority');
$p->prepare('UPDATE scripts SET body=? WHERE tenant_id=1 AND id=?')->execute([$changed,$scriptId]);
check(!$dispatch(1)['ok'] && !$jobs() && !$cards(),'changed stored script cannot queue a job');
$p->prepare('UPDATE scripts SET body=? WHERE tenant_id=1 AND id=?')->execute([$body,$scriptId]);
check($authority(),'restoring the single byte restores eligibility');

$cap=static function(bool $allowed) use ($p):void {
    $policy=westy_policy_read($p);
    $caps=$policy['capabilities']; $caps['temporary_cleanup']=$allowed;
    westy_policy_save($p,1,$policy['revision'],$caps);
};
$cap(false);
check(!westy_repair_recipe_enabled(westy_repair_recipe($rule),$p) && !$authority() && !$dispatch(1)['ok'] && !$jobs(),'temporary_cleanup off blocks selection and dispatch');
$cap(true);
mp_cleanup_save_stop($p,1,1,true,0,'Synthetic device Stop','Test case');
check(!$authority() && !$dispatch(1)['ok'] && !$jobs() && mp_cleanup_payload_stopped($p,1,$body)
    && mp_cleanup_script_hash_stopped($p,1,hash('sha256',$body)),'device Stop covers the job, body and native digest');
mp_cleanup_save_stop($p,1,1,false,1,'Synthetic device Allow','Test case');
check($authority(),'ordinary authority restored after explicit Allow');

$trial=static function(callable $test) use ($p):void {
    $p->beginTransaction();
    try { $test(); } finally { $p->rollBack(); $GLOBALS['remote']='working'; }
};
if ($scenario==='reject') {
    mp_active_tenant_write($p,1,static fn()=>repair_test_reject_current($p,'script',$scriptId));
    $refused=$dispatch(1);
    check(!$refused['ok'] && $refused['script_state']===MP_APPROVAL_REJECTED && !$jobs(),'a personal refusal wins over the medium policy');
    exit(0);
}
if ($scenario==='propose') {
    $p->exec("UPDATE client_autonomy_policies SET level_c1='propose',revision=revision+1 WHERE tenant_id=1 AND client_id=1");
    check($tick(),'Propose creates the repair card');
    $rows=$cards();
    check(count($rows)===1 && $rows[0]['status']==='pending' && $rows[0]['job_id']===null && $rows[0]['script']===$body
        && $rows[0]['impact']==='Permanently removes Recycle Bin items that were deleted more than 30 days ago on this drive. They cannot be restored.'
        && !$jobs(),'exact card, impact and zero jobs at Propose');
    exit(0);
}
check($tick() && $jobs()===1 && !$cards() && $attempt()['state']==='dispatched','Auto creates one job');
$q=$p->prepare('SELECT job_id FROM automation_runs WHERE id=? AND automation_id=? AND agent_id=1');
$q->execute([$attempt()['automation_run_id'],$id]); $job=(int)$q->fetchColumn();
check($tick() && $jobs()===1 && (int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn()===1,'repeat tick cannot duplicate the run');
$trial(static function() use ($p,$job):void {
    mp_cleanup_save_stop($p,1,1,true,2,'Synthetic late Stop','Test case');
    check(!repair_execution_claim($p,$job,1),'a Stop after reservation prevents endpoint delivery');
});
$pre=['drive'=>'D:','free_bytes'=>1024,'size_bytes'=>10737418240,'candidate_items'=>2,'candidate_bytes'=>1073741824,'workstation'=>true];
foreach ([[false,1073741824,'This computer is a server. Nothing was changed.'],
          [true,1073741823,'Recycle Bin items older than 30 days on drive D: total less than 1 GB. Nothing was changed.']] as [$workstation,$bytes,$note]) {
    $trial(static function() use ($p,$job,$workflow,$attempt,$pre,$workstation,$bytes,$note,$jobs):void {
        check(repair_execution_claim($p,$job,1),'the exact job is delivered before it can report a refusal');
        $json=json_encode(array_replace($pre,['candidate_bytes'=>$bytes,'workstation'=>$workstation]),JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE jobs SET status='error',picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=1,output=? WHERE id=? AND agent_id=1")
            ->execute(['MP-PRESTATE-V1 '.$json."\nUntrusted endpoint detail",$job]);
        $result=westy_repair_reconcile($p,$workflow); $row=$attempt();
        $event=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
        check($result['state']==='failed' && $row['prestate_state']==='captured' && $row['prestate_sha256']===hash('sha256',$json)
            && $row['rollback_state']==='none_declared' && $row['rollback_reason']==='recycled_items_not_restorable' && $row['rollback_job_id']===null
            && $event['action']==='escalate' && $event['summary']==='The repair did not produce verified sustained recovery. Frankie must review the saved attempt.'
                .westy_repair_failure_note('captured','recycled_items_not_restorable').' '.$note && $jobs()===1,'fixed evidence-based escalation: '.$note);
    });
}
$p->beginTransaction(); check(repair_execution_claim($p,$job,1),'real endpoint delivery'); $p->commit();
$json=json_encode($pre,JSON_THROW_ON_ERROR);
repair_test_recovered_job($p,$workflow,$job,$rule,50,'MP-PRESTATE-V1 '.$json."\nOld Recycle Bin items removed from drive D:.");
check(!$dispatch(1,true)['ok'],'resolved alert confers no fresh dispatch authority');
$result=westy_repair_reconcile($p,$workflow); $row=$attempt();
check($result['state']==='verified' && $row['verified_at']!==null && $row['prestate_json']===$json && $row['prestate_sha256']===hash('sha256',$json)
    && $row['rollback_state']==='not_needed' && $row['rollback_job_id']===null && $jobs()===1,'one completed job plus sustained original-drive measurements verifies');
$q=$p->prepare("SELECT action_class FROM ai_actions WHERE tenant_id=1 AND session_id=1 AND phase='delivered' AND job_id=?");
$q->execute([$job]);
check($q->fetchColumn()==='C1' && count(repair_test_policy_audits($p))>0,'C1 delivery and standing approval are both audited');
