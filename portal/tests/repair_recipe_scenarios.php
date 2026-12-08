<?php
/** Included by the synthetic MySQL harness after the original safety scenarios. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($schema, $p, $customer)) exit(2);
$remote='working'; $aid=10;
$p->prepare('UPDATE clients SET suite_customer_id=? WHERE id=1')->execute([$customer]);
$p->exec("UPDATE users SET is_active=1,westy_permission='auto',role='admin' WHERE id=1");
$CONFIG['repair_execution']['enabled']=true; $CONFIG['westy_repairs']['enabled']=true;
$catalog=array_column(mp_builtin_script_catalog(),null,'key');
require_once $root.'/lib/alerts.php';
foreach (['disk_pct:C:'=>50.0,'disk_free_gb:C:'=>30.0,'av_signature_age_days:Microsoft Defender Antivirus'=>1.0] as $rule=>$value) {
    $aid++;
    $recipe=westy_repair_recipe($rule); $entry=$catalog[$recipe['catalog_key']];
    [$metric,$instance]=explode(':',$rule,2);
    $CONFIG['westy_workflow']['agent_ids'][]=$aid;
    $CONFIG['westy_workflow']['auto_start'][0]['rule_keys'][]=$rule;
    unset($CONFIG['westy_repairs']['recipes'][$entry['key']]);
    $p->prepare("INSERT INTO agents (id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence) VALUES (?,1,1,'Windows 11','[\"powershell_jobs\"]','1.24.0',UTC_TIMESTAMP(),'online')")->execute([$aid]);
    $p->prepare("INSERT INTO alerts (id,agent_id,rule_key,metric_key,instance,severity,status,opened_at) VALUES (?,?,?,?,?,'critical','open',UTC_TIMESTAMP())")->execute([$aid,$aid,$rule,$metric,$instance]);
    $p->prepare('INSERT INTO scripts (id,tenant_id,name,description,language,platform,body,risk_level,catalog_key,catalog_revision,catalog_imported_at) VALUES (?,1,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([$aid,$entry['name'],$entry['description'],$entry['language'],$entry['language'],$entry['body'],$entry['risk_level'],$entry['key'],mp_catalog_revision($entry)]);
    $p->prepare('UPDATE scripts SET review_required=? WHERE id=?')->execute([$entry['risk_level']==='low'?0:1,$aid]);
    $p->prepare('UPDATE alerts SET compare_op=?,threshold=? WHERE id=?')->execute([$metric==='disk_free_gb'?'lt':'gt',$metric==='disk_free_gb'?5:($metric==='disk_pct'?95:14),$aid]);
    $profile=self_healing_v2_profile_bind($aid,mp_catalog_self_heal_profile($entry['key']),$rule)['policy'];
    $p->prepare("INSERT INTO automations VALUES (?,1,?,?,1,'device',?,?,'critical',?,?)")->execute([$aid,$entry['name'],$aid,$aid,$rule,$entry['self_heal']['cooldown_min'],$entry['self_heal']['max_per_day']]);
    $p->beginTransaction(); self_healing_v2_policy_save($p,$aid,$profile); $p->commit();
    $workflow=sprintf('%08d-2222-4222-8222-%012d',$aid,$aid);
    $p->prepare("INSERT INTO westy_diag_sessions (id,tenant_id,user_id,agent_id,status,workflow_key) VALUES (?,1,1,?,'active',?)")->execute([$aid,$aid,$workflow]);
    $p->prepare("INSERT INTO westy_alert_workflows (id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,ticket_id) VALUES (?,1,?,?,?,'test',?,'working',10)")->execute([$workflow,$aid,$aid,$aid,$customer]);
    foreach(['script','automation'] as $kind) approve($kind,$aid); approve('assistant',1);
    $w=westy_workflow_for_session($p,$aid);
    check(westy_repair_choices($p,$w)===[],$rule.' stays off without recipe opt-in');
    $CONFIG['westy_repairs']['recipes'][$entry['key']]=true;
    if ($entry['key']==='maint_clear_temp') repair_fixture_allow_temp_dispatch($p,$aid,['id'=>$aid,'agent_id'=>$aid],$aid);
    $preview=automation_dispatch_candidate($aid,['id'=>$aid,'agent_id'=>$aid],$aid,true);
    if (empty($preview['ok'])) echo json_encode($preview).PHP_EOL;
    check(count(westy_repair_choices($p,$w))===1,$rule.' offers exact approved recipe');
    $result=automation_dispatch_candidate($aid,['id'=>$aid,'agent_id'=>$aid],$aid);
    if (empty($result['ok'])) echo json_encode($result).PHP_EOL;
    check(!empty($result['ok']),$rule.' dispatch uses shared execution lease');
    $job=(int)$result['job_id'];
    $payloadQuery=$p->prepare('SELECT payload FROM jobs WHERE id=? AND agent_id=?');
    $payloadQuery->execute([$job,$aid]);
    check($payloadQuery->fetchColumn()===$entry['body'],$rule.' dispatches the exact parameterless catalog body');
    $run=(int)$p->query('SELECT id FROM automation_runs WHERE job_id='.$job)->fetchColumn();
    $CONFIG['westy_repairs']['recipes'][$entry['key']]=false;
    $p->beginTransaction(); check(!repair_execution_claim($p,$job,$aid),$rule.' opt-out blocks queued claim'); $p->rollBack();
    $CONFIG['westy_repairs']['recipes'][$entry['key']]=true;
    $p->beginTransaction(); check(repair_execution_claim($p,$job,$aid),$rule.' approved generation claims'); $p->commit();
    $window=$profile['verification_timeout_min']*60; $now=time();
    $finish=gmdate('Y-m-d H:i:s',$now-$window-60); $resolved=gmdate('Y-m-d H:i:s',$now-$window);
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,picked_at=?,finished_at=? WHERE id=?")->execute([$finish,$finish,$job]);
    $p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=(SELECT id FROM automation_runs WHERE job_id=?)')->execute([$finish,$job]);
    $p->prepare("UPDATE alerts SET status='resolved',resolved_at=? WHERE id=?")->execute([$resolved,$aid]);
    // Defender normally samples every 15 minutes; never invent minute-by-minute readings.
    $step=$recipe['value_kind']==='signature_age'?900:60;
    for($ago=$window;$ago>=0;$ago-=$step) {
        alerts_evaluate($p,$aid,[[$metric,$instance,$value]],gmdate('Y-m-d H:i:s',$now-$ago));
        // Replay the passive worker with the sample's synthetic clock. The original verifier
        // must see timely recovery before the longer sustained-observation window completes.
        for($n=0;$n<3;$n++) self_healing_v2_outcome_reconcile_one($p,$run,$now-$ago);
    }
    $before=(int)$p->query('SELECT COUNT(*) FROM repair_observations')->fetchColumn();
    repair_observation_record($p,$aid,'svc_running:Spooler','none',1.0,gmdate('Y-m-d H:i:s',$now));
    check((int)$p->query('SELECT COUNT(*) FROM repair_observations')->fetchColumn()===$before,$rule.' ignores another symptom');
    $next=westy_repair_reconcile($p,$w);
    if ($next['state']!=='verified') echo json_encode($next).PHP_EOL;
    check($next['state']==='verified',$rule.' verifies sustained symptom-specific recovery');
    $payload=json_decode($p->query("SELECT pending_payload FROM westy_alert_workflows WHERE session_id=$aid")->fetchColumn(),true);
    check($payload['action']==='resolve' && $payload['job_id']===$job,$rule.' preserves Safeharbor closure contract');
}
