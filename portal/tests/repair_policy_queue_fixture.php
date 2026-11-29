<?php
/** Shared disposable MySQL setup for repair cases under the installed queue policy. */
declare(strict_types=1);

function repair_test_queue_policy(PDO $p,string $customer): void
{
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
}

function repair_test_selected_queue(PDO $p,string $customer,int $alertId,string $rule,string $message): string
{
    $queue=westy_workflow_uuid();
    $p->prepare("INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256,active_tenant,active_item_id)
        VALUES(?,1,1,?,?,1,1)")->execute([$queue,westy_workflow_uuid(),hash('sha256','selected synthetic alert')]);
    $p->prepare("INSERT INTO westy_alert_queue_items(id,tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,
        rule_key,device_name,alert_message,status,session_id,started_at)
        VALUES(1,1,?,1,?,1,1,?,?,'Test computer',?,'active',1,UTC_TIMESTAMP())")->execute([$queue,$alertId,$customer,$rule,$message]);
    $p->prepare('INSERT INTO westy_automatic_queue_origins VALUES(1,?,0,UTC_TIMESTAMP())')->execute([$queue]);
    return $queue;
}

/** Replay ordinary monitoring against one genuinely claimed job. Leave its Westy attempt undecided
 * so each control can change a single fact before the first reconciliation. */
function repair_test_recovered_job(PDO $p,array $w,int $job,string $rule,float $value,string $output): void
{
    $run=(int)westy_repair_current_attempt($p,$w)['automation_run_id'];
    $profile=mp_catalog_self_heal_profile(westy_repair_recipe($rule)['catalog_key']);
    $window=$profile['verification_timeout_min']*60;
    [$metric,$instance]=array_pad(explode(':',$rule,2),2,'');
    $cadence=$metric==='av_signature_age_days'?900:60;
    $now=time();
    $firstSample=$now-$window;
    $finish=$firstSample-$cadence;
    $resolved=$firstSample+60*alert_lookup_rule([],$metric,$instance)['clear_min'];
    $at=static fn(int $stamp):string=>gmdate('Y-m-d H:i:s',$stamp);
    $p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE id=?')->execute([$at($finish-120),$w['session_id']]);
    $p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE session_id=?')->execute([$at($finish-120),$w['session_id']]);
    $p->prepare('UPDATE automation_runs SET created_at=? WHERE id=?')->execute([$at($finish-60),$run]);
    $p->prepare('UPDATE westy_repair_attempts SET created_at=? WHERE automation_run_id=?')->execute([$at($finish-60),$run]);
    $p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at($finish-60),$run]);
    $q=$p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE job_id=? AND delivered_at IS NOT NULL');
    $q->execute([$at($finish-60),$at($finish-30),$at($finish+240),$job]);
    check($q->rowCount()===1,'historical timeline belongs to the delivered receipt');
    $p->prepare("UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=?,status='done',exit_code=0,output=? WHERE id=?")
        ->execute([$at($finish-60),$at($finish-60),$at($finish-30),$at($finish),$output,$job]);
    $p->prepare("UPDATE alerts SET opened_at=?,status='resolved',resolved_at=? WHERE id=?")->execute([$at($finish-300),$at($resolved),$w['alert_id']]);
    $p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(?,?,'none',?,?)
        ON DUPLICATE KEY UPDATE breach_level='none',last_val=VALUES(last_val),last_eval_at=VALUES(last_eval_at)")
        ->execute([$w['agent_id'],$rule,$value,$at($resolved)]);
    foreach (['job_done','verification_pending','healed'] as $expected) {
        check(self_healing_v2_outcome_reconcile_one($p,$run)['state']===$expected,'actual v2 outcome reaches '.$expected);
    }
    for ($sample=$firstSample;$sample<=$now;$sample+=$cadence) {
        repair_observation_record($p,(int)$w['agent_id'],$rule,'none',$value,$at($sample));
    }
    $p->prepare('UPDATE alert_state SET last_eval_at=? WHERE agent_id=? AND rule_key=?')->execute([$at($now),$w['agent_id'],$rule]);
    $q=$p->prepare('SELECT COUNT(*) FROM repair_observations ob JOIN repair_executions ex ON ex.generation=ob.generation
        WHERE ex.job_id=? AND ob.healthy=1');
    $q->execute([$job]);
    $expected=$metric==='av_signature_age_days'?27:16;
    check((int)$q->fetchColumn()===$expected && westy_repair_current_attempt($p,$w)['state']==='dispatched',
        "$expected healthy samples at {$cadence}-second intervals span the window before Westy decides $rule");
}
