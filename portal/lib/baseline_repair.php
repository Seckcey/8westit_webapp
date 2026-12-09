<?php
declare(strict_types=1);
require_once __DIR__.'/baseline_alerts.php';
require_once __DIR__.'/repair_observation.php';
require_once __DIR__.'/self_healing.php';

const WESTY_BASELINE_SUSTAIN_SECONDS = 3600;

/** The sweep also watches recently verified attempts for recurrence. The observation write rechecks lineage. */
function baseline_repair_targets(PDO $pdo): array
{
    if (!repair_execution_required($pdo)) return [];
    $rules=array_map(static fn(string $metric)=>MP_BASELINE_ALERT_PREFIX.$metric,MP_BASELINE_ALERT_METRICS);
    $marks=implode(',',array_fill(0,count($rules),'?'));
    $rows=tenant_query($pdo,"SELECT DISTINCT w.agent_id,o.trigger_rule_key FROM westy_repair_attempts wr
        JOIN westy_alert_workflows w ON w.tenant_id=wr.tenant_id AND w.id=wr.workflow_id
        JOIN agents ag ON ag.tenant_id=w.tenant_id AND ag.id=w.agent_id AND ag.is_archived=0
        JOIN automation_runs ar ON ar.id=wr.automation_run_id AND ar.alert_id=w.alert_id AND ar.agent_id=ag.id
        JOIN automations au ON au.id=ar.automation_id AND au.tenant_id=wr.tenant_id
        JOIN automation_run_outcomes o ON o.automation_run_id=ar.id
        WHERE wr.tenant_id=? AND wr.state IN ('dispatched','observing','verified')
          AND wr.created_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY AND BINARY o.trigger_rule_key IN ($marks)",
        [tenant_require(),...$rules]);
    $targets=[];
    foreach ($rows as $row) $targets[(int)$row['agent_id']][]=mp_baseline_alert_metric($row['trigger_rule_key']);
    return $targets;
}

/** Open a decision from mp_baseline_alert_decisions() if it still applies under the tenant lock. */
function mp_baseline_alert_open(PDO $pdo, array $decision, string $severity, string $now): bool
{
    $message = mp_baseline_alert_message($decision['metric'], $decision['current'], $decision['expected'],
                                         $decision['band_lo'], $decision['band_hi'], $decision['sigma']);
    $tenantId = tenant_require();
    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $tx) use ($tenantId, $decision, $severity, $message, $now): bool {
        $agentId = $decision['agent_id'];
        $metric = $decision['metric'];
        $ruleKey = MP_BASELINE_ALERT_PREFIX . $metric;
        // The assessment precedes this lock. Recheck a removal or an incident another sweep just opened.
        $device = $tx->prepare("SELECT ag.id FROM agents ag WHERE ag.id=? AND ag.tenant_id=? AND ag.is_archived=0
            AND NOT EXISTS (SELECT 1 FROM alerts a WHERE a.agent_id=ag.id AND HEX(a.rule_key)=HEX(?) AND a.status IN ('open','acked'))"
            . ($tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'));
        $device->execute([$agentId, $tenantId, $ruleKey]);
        if (!$device->fetchColumn()) return false;
        if (alert_ignore_blocks_open($tx, $agentId, $ruleKey, $metric)) return false;
        $id = alert_insert($tx, $agentId, $ruleKey, $metric, '', $severity, 'gt', null, $decision['current'], $message, $now);
        alert_enqueue($tx, $id, 'open', [], alert_dependency_reason($tx, $agentId));
        svc_notify_alert_event($tx, $id, 'opened');
        return true;
    });
}

/** Return true only for the tenant's sweep that actually closed this baseline alert. */
function mp_baseline_alert_resolve(PDO $pdo,int $agentId,int $alertId,?float $current,string $at): bool
{
    $marks=implode(',',array_fill(0,count(MP_BASELINE_ALERT_METRICS),'?'));
    $st=$pdo->prepare("UPDATE alerts SET status='resolved',last_val=?,resolved_at=?
        WHERE id=? AND agent_id=? AND status IN ('open','acked') AND LENGTH(COALESCE(instance,''))=0
          AND BINARY rule_key=BINARY CONCAT(?,metric_key) AND BINARY metric_key IN ($marks)
          AND EXISTS (SELECT 1 FROM agents ag WHERE ag.id=alerts.agent_id AND ag.tenant_id=? AND ag.is_archived=0)");
    $st->execute([$current,$at,$alertId,$agentId,MP_BASELINE_ALERT_PREFIX,...MP_BASELINE_ALERT_METRICS,tenant_require()]);
    return $st->rowCount()===1;
}

/** Only the sweep that actually closed an alert can write its resolution-second proof. */
function baseline_repair_observe(PDO $pdo,int $agentId,string $metric,string $status,?float $current,string $at,
    ?int $resolvedAlertId=null): void
{
    if (!in_array($metric,MP_BASELINE_ALERT_METRICS,true) || !in_array($status,['normal','elevated','anomalous'],true)
        || !repair_execution_required($pdo)) return;
    $rule=MP_BASELINE_ALERT_PREFIX.$metric;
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
    $marks=implode(',',array_fill(0,count(MP_BASELINE_ALERT_METRICS),'?'));
    $args=[MP_BASELINE_ALERT_PREFIX,...MP_BASELINE_ALERT_METRICS,tenant_require(),$automationRunId];
    if ($at!==null) $args[]=$at;
    $row=tenant_query($pdo,"SELECT ob.observed_at AS last_eval_at,IF(ob.healthy=1,'none','warning') AS breach_level
        FROM automation_runs ar JOIN automations au ON au.id=ar.automation_id
        JOIN agents ag ON ag.id=ar.agent_id AND ag.tenant_id=au.tenant_id AND ag.is_archived=0
        JOIN repair_executions ex ON ex.job_id=ar.job_id AND ex.agent_id=ag.id AND ex.tenant_id=au.tenant_id
            AND ex.client_id=ag.client_id AND ex.owner_kind='automation' AND ex.subject_id=au.id
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=ag.tenant_id AND c.suite_customer_id=ex.customer_id
        JOIN automation_run_outcomes o ON o.automation_run_id=ar.id AND LENGTH(o.trigger_instance)=0
            AND BINARY o.trigger_rule_key=BINARY CONCAT(?,o.trigger_metric_key) AND BINARY o.trigger_metric_key IN ($marks)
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
    return baseline_repair_waiting_evidence($r,westy_repair_evidence($pdo,$workflow,$r,false),$now);
}

function baseline_repair_waiting_evidence(array $r,array $e,int $now): bool
{
    $finish=self_healing_v2_utc_parse($e['finished_at']??null);
    $recipe=westy_repair_recipe($e['rule_key']??'');
    $delivered=self_healing_v2_utc_parse($e['delivered_at']??null);
    return $r['state']==='observing' && $finish!==null && $delivered!==null && $finish>=$delivered && $e['lineage_valid'] && ($recipe['value_kind']??null)==='baseline_band'
        && $e['job_status']==='done' && (string)$e['exit_code']==='0'
        && $now<$finish+60*(int)$e['verification_timeout_min']+WESTY_BASELINE_SUSTAIN_SECONDS+$recipe['max_gap_seconds'];
}

/** Use a current member read when the caller is about to commit a closure or deliver it. */
function baseline_repair_role_stopped(PDO $pdo): bool
{
    return ai_staff_installed($pdo) && (ai_staff_member($pdo,'l1_tech',$pdo->inTransaction())['status']??null)==='stopped';
}

function baseline_repair_item_matches(array $item,array $w): bool
{
    return (int)$w['agent_id']===(int)$item['agent_id'] && (int)$w['alert_id']===(int)$item['alert_id']
        && (int)$w['session_id']===(int)$item['session_id'] && $w['customer_id']===$item['customer_id']
        && mp_baseline_alert_metric($item['rule_key'])!==null;
}

/** Once verified, a frozen final event or its receipt needs only ticket delivery and local queue completion. */
function baseline_repair_final_ticket(array $w,?array $attempt): bool
{
    if (($attempt['verified_at']??null)===null) return false;
    if ($w['pending_payload']===null) return in_array($w['remote_state'],['resolved','needs_human','human_owned','closed_no_action','closed_self_recovered'],true);
    $event=json_decode($w['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    return $w['remote_state']==='working' && in_array($event['action']??null,['resolve','escalate'],true);
}

/** A terminal item can deliver only the resolution already recorded for its own completed repair job. */
function baseline_repair_terminal_resolve_matches(PDO $pdo,array $item,array $w,array $request): bool
{
    if (!baseline_repair_item_matches($item,$w) || ($request['verification_method']??null)!=='agent_job_and_alert_recovery'
        || !is_int($request['job_id']??null)) return false;
    require_once __DIR__.'/westy_repair.php';
    if (!westy_repair_prestate_columns($pdo)) return false;
    return tenant_query($pdo,"SELECT 1 FROM westy_diag_sessions s
        JOIN westy_repair_attempts r ON r.tenant_id=s.tenant_id AND r.workflow_id=s.workflow_key AND r.verified_at IS NOT NULL
        JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=s.agent_id
        WHERE s.tenant_id=? AND s.id=? AND s.agent_id=? AND s.workflow_key=? AND s.status='done' AND ar.alert_id=? AND ar.job_id=?",
        [tenant_require(),$w['session_id'],$w['agent_id'],$w['id'],$w['alert_id'],$request['job_id']])->fetchColumn()!==false;
}

/** End the queue case independently of the monitoring operation that failed. Never dispatch or infer recovery. */
function baseline_repair_handoff(PDO $pdo,array $item): void
{
    $tid=tenant_require();
    $sid=(int)$item['session_id'];
    $closed=mp_active_tenant_write($pdo,$tid,static function()use($pdo,$item,$tid,$sid):bool {
        $current=westy_queue_item_for_session($pdo,$sid);
        if (!$current || (int)$current['id']!==(int)$item['id'] || !in_array($current['status'],['active','draining'],true)
            || !in_array($current['reason'],['observing_baseline','skipping_baseline'],true)) return false;
        $session=westy_diag_session_get($pdo,$tid,$sid);
        if (!$session || (int)$session['agent_id']!==(int)$current['agent_id']) {
            westy_queue_finish_item($pdo,$current,'needs_human','alert_changed');
            return false;
        }
        $skip=$current['reason']==='skipping_baseline';
        westy_diag_session_close($pdo,$tid,$sid,'error',null,$skip?'escalation:stopped':'escalation:not_verified');
        westy_queue_finish_item($pdo,$current,$skip?'skipped':'needs_human',$skip?'skipped':'needs_human');
        return true;
    });
    // The local disposition is durable even if recording the attempt or sending the handoff fails.
    if ($closed) westy_repair_sweep_row($pdo,'baseline handoff',static fn()=>baseline_repair_deliver_handoff($pdo,$item));
}

/** Flush a previous status first. An uncertain event keeps its original identity and backoff. */
function baseline_repair_deliver_handoff(PDO $pdo,array $item): void
{
    // The next event must commit before its first send, including after a delayed status receipt.
    for ($pass=0;$pass<2;++$pass) {
        $queued=mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$item):bool {
            $sid=(int)$item['session_id'];
            $current=westy_queue_item_for_session($pdo,$sid);
            if (!$current || (int)$current['id']!==(int)$item['id'] || !in_array($current['status'],['needs_human','skipped'],true)) return false;
            $w=westy_workflow_for_session($pdo,$sid);
            if (!$w || !baseline_repair_item_matches($current,$w)) return false;
            $attempt=null;
            try {
                $attempt=westy_repair_current_attempt($pdo,$w,true);
                if (($attempt['state']??null)==='observing') {
                    $reason=$current['status']==='skipped'?'authority_or_ownership_changed':'recovery_not_verified';
                    tenant_query($pdo,"UPDATE westy_repair_attempts SET state='failed',reason=?
                        WHERE tenant_id=? AND workflow_id=? AND automation_run_id=? AND state='observing'",
                        [$reason,tenant_require(),$w['id'],$attempt['automation_run_id']]);
                    westy_repair_event($pdo,$w,'failed',$reason);
                }
            } catch (PDOException $e) {
                if (!$pdo->inTransaction() || westy_stop_retryable_database_error($e)) throw $e;
                if ($w['remote_state']==='working' && $w['pending_payload']===null)
                    error_log('[milepost] Baseline handoff committed. The attempt record needs a retry.');
            }
            if ($w['remote_state']!=='working' || !westy_workflow_delivery_binding($pdo,$w)) return false;
            if ($w['pending_payload']!==null) {
                $action=json_decode($w['pending_payload'],true,32,JSON_THROW_ON_ERROR)['action'];
                if (!in_array($action,['status','progress','escalate','resolve'],true)) return false;
                $w=westy_workflow_deliver($pdo,$sid);
            }
            if ($w && $w['remote_state']==='working' && $w['pending_payload']===null) {
                westy_repair_escalate($pdo,$w,' '.westy_repair_helper_failure_sentence($item['rule_key'],$attempt??[]));
                return true;
            }
            return false;
        });
        if (!$queued) return;
    }
}

/** Called under the tenant queue mutex on every tick, even while another case owns the command slot. */
function baseline_repair_tick_parked(PDO $pdo,array $item): void
{
    $tid=tenant_require();
    $sid=(int)$item['session_id'];
    $lock=diag_lock($pdo,'session:'.$sid);
    if ($lock===null) return;
    try {
        $session=westy_diag_session_get($pdo,$tid,$sid);
        if (!$session || (int)$session['agent_id']!==(int)$item['agent_id']) {
            westy_queue_finish_item($pdo,$item,'needs_human','alert_changed');
            return;
        }
        ai_staff_session_scope($pdo,$session,static function()use($pdo,$item,$sid,$tid):void {
            $q=westy_queue_get($pdo,$item['queue_id']);
            $w=westy_workflow_for_session($pdo,$sid);
            $attempt=$w?westy_repair_current_attempt($pdo,$w):null;
            if (!$q || !$attempt || !baseline_repair_item_matches($item,$w)
                || !in_array($attempt['state'],['observing','verified','failed','recurrence'],true)) {
                westy_diag_session_close($pdo,$tid,$sid,'error',null,'escalation:gate_refused');
                if ($w && (int)$w['alert_id']===(int)$item['alert_id'] && $w['customer_id']===$item['customer_id']
                    && westy_workflow_delivery_binding($pdo,$w)) {
                    westy_repair_escalate($pdo,$w,'');
                    westy_workflow_deliver($pdo,$sid);
                }
                westy_queue_finish_item($pdo,$item,'needs_human','alert_changed');
                return;
            }
            if ($item['reason']==='skipping_baseline') {
                baseline_repair_handoff($pdo,$item);
                return;
            }
            if (baseline_repair_final_ticket($w,$attempt)) {
                if ($q['status']==='stopping' && $w['pending_payload']!==null) {
                    baseline_repair_handoff($pdo,$item);
                    return;
                }
                // A receipt can commit one tick before the queue item finishes.
                if ($w['pending_payload']!==null) $w=westy_workflow_deliver($pdo,$sid);
                if ($w && $w['pending_payload']!==null && (int)$w['attempts']<10) return;
                $status=$attempt['state']==='verified' && ($w['remote_state']??null)==='resolved' ? 'verified' : 'needs_human';
                westy_queue_finish_item($pdo,$item,$status,$status);
                return;
            }
            if (baseline_repair_role_stopped($pdo)) {
                if ($attempt['state']==='verified' && $w['pending_payload']!==null) return;
                if ($q['status']==='stopping' || !baseline_repair_waiting($pdo,$w,time())) {
                    baseline_repair_handoff($pdo,$item);
                }
                return;
            }
            // A delayed ticket receipt can be retried without losing the observation to the two-hour limit.
            $bound=westy_workflow_delivery_binding($pdo,$w);
            if ($w['pending_payload']!==null && $bound) {
                $w=westy_workflow_deliver($pdo,$sid);
                if (!$w) {
                    westy_queue_finish_item($pdo,$item,'needs_human','alert_changed');
                    return;
                }
            }
            if ($bound && $attempt['state']==='observing' && $q['status']==='running' && $item['status']==='active'
                && $w['pending_payload']!==null && (int)$w['attempts']<10 && baseline_repair_waiting($pdo,$w,time())
                && westy_automatic_queue_permitted($pdo,$q['id']) && !westy_queue_client_paused($pdo,(int)$item['client_id'])) return;
            // Reconcile the original receipt and observations only. No planner, probe or recipe dispatch runs here.
            $decision=westy_repair_reconcile($pdo,$w);
            if (($decision['state']??null)==='observing') return;
            $w=westy_workflow_for_session($pdo,$sid);
            if ($w && $w['pending_payload']!==null && westy_workflow_delivery_binding($pdo,$w)) {
                $w=westy_workflow_deliver($pdo,$sid);
                if ($w && $w['pending_payload']!==null && (int)$w['attempts']<10) return;
            }
            if (($decision['state']??null)==='verified' && ($w['remote_state']??null)==='resolved')
                westy_queue_finish_item($pdo,$item,'verified','verified');
            else westy_queue_finish_item($pdo,$item,'needs_human',$q['status']==='stopping'?'stopped':'needs_human');
        });
    } catch (Throwable $e) {
        if ($e instanceof TenantScopeMissing || $e instanceof TenantNotScoped || $pdo->inTransaction()) throw $e;
        // One bad receipt cannot keep the tenant's foreground or the observer's own device fenced forever.
        if (westy_queue_tick_failure($pdo,$item,$e)) {
            baseline_repair_handoff($pdo,$item);
        }
    } finally { diag_unlock($pdo,$lock); }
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
    if ($now>=$deadline) return ['state'=>'failed','reason'=>$healthy?'recovery_window_incomplete':'recovery_not_verified']+$out;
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
