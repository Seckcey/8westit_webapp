<?php
declare(strict_types=1);
require_once __DIR__.'/baseline_alerts.php';
require_once __DIR__.'/repair_observation.php';
require_once __DIR__.'/self_healing.php';

const WESTY_BASELINE_SUSTAIN_SECONDS = 3600;

/** Only the sweep that actually closed an alert can write its resolution-second proof. */
function baseline_repair_observe(PDO $pdo,int $agentId,string $metric,string $status,?float $current,string $at,
    ?int $resolvedAlertId=null): void
{
    if (!in_array($metric,MP_BASELINE_ALERT_METRICS,true) || !in_array($status,['normal','elevated','anomalous'],true)
        || !repair_execution_required($pdo)) return;
    $rule='baseline:'.$metric;
    $healthy=$status==='normal' && westy_repair_sample_healthy(westy_repair_recipe($rule),'none',$current);
    tenant_query($pdo,"INSERT INTO repair_observations (generation,observed_at,healthy)
        SELECT ex.generation,?,? FROM repair_executions ex
        JOIN agents ag ON ag.id=ex.agent_id AND ag.tenant_id=ex.tenant_id AND ag.is_archived=0 AND ag.client_id=ex.client_id
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=ag.tenant_id AND c.suite_customer_id=ex.customer_id
        JOIN automation_runs ar ON ar.job_id=ex.job_id AND ar.agent_id=ag.id AND ar.automation_id=ex.subject_id
        JOIN automations au ON au.id=ar.automation_id AND au.tenant_id=ex.tenant_id
        JOIN automation_run_outcomes o ON o.automation_run_id=ar.id AND BINARY o.trigger_rule_key=?
            AND BINARY o.trigger_metric_key=? AND LENGTH(o.trigger_instance)=0
        JOIN westy_repair_attempts wr ON wr.automation_run_id=ar.id AND wr.tenant_id=ex.tenant_id
        JOIN westy_alert_workflows w ON w.id=wr.workflow_id AND w.tenant_id=wr.tenant_id AND w.session_id=ex.session_id
            AND w.agent_id=ag.id AND w.alert_id=ar.alert_id AND w.customer_id=c.suite_customer_id
        JOIN jobs j ON j.id=ex.job_id AND j.agent_id=ag.id
        JOIN alerts a ON a.id=ar.alert_id AND a.agent_id=ag.id AND BINARY a.rule_key=BINARY o.trigger_rule_key
            AND BINARY a.metric_key=BINARY o.trigger_metric_key AND LENGTH(COALESCE(a.instance,''))=0
        WHERE ex.tenant_id=? AND ag.id=? AND ex.owner_kind='automation' AND ex.delivered_at IS NOT NULL AND ex.refused_at IS NULL
          AND wr.state IN ('dispatched','observing','verified') AND wr.created_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY
          AND j.status='done' AND j.exit_code=0 AND j.finished_at>=ex.delivered_at AND j.finished_at<?
          AND (?=0 OR (a.status='resolved' AND (a.resolved_at<>? OR a.id=?)))
        ON DUPLICATE KEY UPDATE healthy=LEAST(healthy,VALUES(healthy))",
        [$at,(int)$healthy,$rule,$metric,tenant_require(),$agentId,$at,(int)$healthy,$at,$resolvedAlertId]);
}

/** With a timestamp, read the observation made by the sweep that won the resolution, if any. */
function baseline_repair_evidence(PDO $pdo,int $automationRunId,?string $at=null): ?array
{
    $where=$at===null?'':' AND ob.observed_at=?';
    $args=[tenant_require(),$automationRunId];
    if ($at!==null) $args[]=$at;
    $row=tenant_query($pdo,"SELECT ob.observed_at AS last_eval_at,IF(ob.healthy=1,'none','warning') AS breach_level
        FROM automation_runs ar JOIN automations au ON au.id=ar.automation_id
        JOIN agents ag ON ag.id=ar.agent_id AND ag.tenant_id=au.tenant_id AND ag.is_archived=0
        JOIN repair_executions ex ON ex.job_id=ar.job_id AND ex.agent_id=ag.id AND ex.tenant_id=au.tenant_id
            AND ex.client_id=ag.client_id AND ex.owner_kind='automation' AND ex.subject_id=au.id
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=ag.tenant_id AND c.suite_customer_id=ex.customer_id
        JOIN automation_run_outcomes o ON o.automation_run_id=ar.id AND LENGTH(o.trigger_instance)=0
            AND ((BINARY o.trigger_rule_key='baseline:mem' AND BINARY o.trigger_metric_key='mem')
              OR (BINARY o.trigger_rule_key='baseline:cpu' AND BINARY o.trigger_metric_key='cpu'))
        JOIN westy_repair_attempts wr ON wr.automation_run_id=ar.id AND wr.tenant_id=ex.tenant_id
        JOIN westy_alert_workflows w ON w.id=wr.workflow_id AND w.tenant_id=wr.tenant_id AND w.session_id=ex.session_id
            AND w.agent_id=ag.id AND w.alert_id=ar.alert_id AND w.customer_id=c.suite_customer_id
        JOIN repair_observations ob ON ob.generation=ex.generation
        WHERE au.tenant_id=? AND ar.id=? AND ex.delivered_at IS NOT NULL AND ex.refused_at IS NULL".$where." ORDER BY ob.observed_at DESC LIMIT 1",$args)->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** A delivered baseline repair is allowed its full observation window even after the ordinary queue timeout. */
function baseline_repair_waiting(PDO $pdo,array $workflow,int $now): bool
{
    $r=westy_repair_current_attempt($pdo,$workflow);
    if (!$r || $r['state']!=='observing') return false;
    $e=westy_repair_evidence($pdo,$workflow,$r);
    $finish=self_healing_v2_utc_parse($e['finished_at']??null);
    $recipe=westy_repair_recipe($e['rule_key']??'');
    $delivered=self_healing_v2_utc_parse($e['delivered_at']??null);
    return $finish!==null && $delivered!==null && $finish>=$delivered && $e['lineage_valid'] && ($recipe['value_kind']??null)==='baseline_band'
        && $e['job_status']==='done' && (string)$e['exit_code']==='0'
        && $now<=$finish+60*(int)$e['verification_timeout_min']+WESTY_BASELINE_SUSTAIN_SECONDS+$recipe['max_gap_seconds'];
}

function westy_baseline_recovery(array $r,array $e,int $now): array
{
    $out=array_intersect_key($r,array_flip(['state','reason','healthy_since','last_evidence_at','verified_at']));
    if (in_array($r['state'],['failed','recurrence','undoing'],true)) return $out;
    $recipe=westy_repair_recipe($e['rule_key']??'');
    if (($e['lineage_valid']??false)!==true || ($recipe['value_kind']??null)!=='baseline_band')
        return ['state'=>'failed','reason'=>'lineage_changed']+$out;
    if (in_array($e['job_status']??'',['error','expired'],true) || (($e['job_status']??'')==='done' && (string)($e['exit_code']??'')!=='0'))
        return ['state'=>'failed','reason'=>'execution_not_successful']+$out;
    $finish=self_healing_v2_utc_parse($e['finished_at']??null);
    if (($e['job_status']??'')!=='done' || $finish===null) return $out;
    $samples=$e['samples']??[];
    if ($out['state']==='verified') {
        $verified=self_healing_v2_utc_parse($out['verified_at']);
        foreach ($samples as $sample) {
            $at=self_healing_v2_utc_parse($sample['observed_at']);
            if ($verified!==null && $at>$verified && $at<=$now && (int)$sample['healthy']!==1)
                return ['state'=>'recurrence','reason'=>'symptom_returned']+$out;
        }
        return $out;
    }
    $gap=$recipe['max_gap_seconds'];
    $window=60*(int)($e['verification_timeout_min']??0);
    if ($window<=0) return ['state'=>'failed','reason'=>'lineage_changed']+$out;
    $deadline=$finish+$window+WESTY_BASELINE_SUSTAIN_SECONDS+$gap;
    $resolved=self_healing_v2_utc_parse($e['resolved_at']??null);
    $observed=repair_observation_window($samples,$now,$gap);
    $since=$observed['since'];
    $last=$observed['last'];
    $healthy=$since!==null && $since>$finish && $last===self_healing_v2_utc_parse($e['last_eval_at']??null)
        && ($e['breach_level']??null)==='none';
    $out['healthy_since']=$healthy?self_healing_v2_utc($since):null;
    if ($last!==null) $out['last_evidence_at']=self_healing_v2_utc($last);
    if ($now>$deadline) return ['state'=>'failed','reason'=>$healthy?'recovery_window_incomplete':'recovery_not_verified']+$out;
    // A later tick may recognize a full hour earned inside the outcome window, but cannot extend it.
    $inWindow=$last;
    if ($healthy && $last>$finish+$window) {
        $inWindow=null;
        foreach ($samples as $sample) {
            $at=self_healing_v2_utc_parse($sample['observed_at']);
            if ($at>$finish+$window) break;
            $inWindow=$at;
        }
    }
    if ($healthy && $resolved!==null && $inWindow!==null && $inWindow-max($since,$resolved)>=WESTY_BASELINE_SUSTAIN_SECONDS
        && ($e['alert_status']??null)==='resolved'
        && $resolved>$finish && $resolved<=$finish+$window && $resolved<=$last && (int)($e['active_same_rule_count']??-1)===0
        && ($e['outcome_state']??null)==='healed')
        return ['state'=>'verified','reason'=>'sustained_monitoring','verified_at'=>self_healing_v2_utc($now)]+$out;
    return ['state'=>'observing']+$out;
}
