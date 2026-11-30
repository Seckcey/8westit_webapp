<?php
/** Reviewed, rule-bound case checks. Only server code selects a check or interprets its evidence. */
declare(strict_types=1);
require_once __DIR__.'/repair_recipes.php';

function westy_case_verdict_checks(): array
{
    $checks = [];
    foreach (MP_UPDATE_SERVICES as $name=>$entry) $checks['svc_running:'.$name] = ['check'=>$entry['check'],'kind'=>'update_service'];
    return $checks;
}

function westy_case_verdict(string $ruleKey, array $parsed): array
{
    $unknown = ['verdict'=>'person','reason'=>'unreadable'];
    $check = westy_case_verdict_checks()[$ruleKey] ?? null;
    if (!$check || ($parsed['state'] ?? null) !== 'captured' || !is_string($parsed['json'] ?? null)) return $unknown;
    $bound = westy_case_check_parse($check['kind'], $ruleKey, 'MP-CHECK-V1 '.$parsed['json']);
    if ($bound !== $parsed) return $unknown;
    $v = $bound['values'];
    if (!$v['workstation']) return ['verdict'=>'person','reason'=>'not_workstation'];
    if ($v['start_type'] === 'Disabled') return $v['policy_managed']
        ? ['verdict'=>'person','reason'=>'policy_managed'] : ['verdict'=>'repair','reason'=>'disabled'];
    if (in_array($v['status'],['Running','Stopped'],true) && in_array($v['start_type'],['Automatic','Manual'],true))
        return ['verdict'=>'seen_no_action','reason'=>'healthy_idle'];
    return $unknown;
}

/** Return the original alert's exact registered rule even if a queue snapshot was altered. */
function westy_case_check_rule(PDO $pdo, array $workflow): ?string
{
    if (!isset($workflow['alert_id'])) return null;
    if ((int)$workflow['tenant_id']!==tenant_require()) return null;
    $alert = westy_workflow_alert($pdo,(int)$workflow['alert_id']);
    $rule = $alert['rule_key'] ?? '';
    return isset(westy_case_verdict_checks()[$rule]) ? $rule : null;
}

/** An exact check selected by this driver has a durable audit marker and its own delivered job.
 * An identical script proposed by a model, a job from another case or a copied excerpt is not proof.
 */
function westy_case_check_record(PDO $pdo, array $workflow, string $rule): ?array
{
    $check = westy_case_verdict_checks()[$rule] ?? null;
    $tid = tenant_require();
    if (!$check || (int)$workflow['tenant_id'] !== $tid) return null;
    $row = tenant_query($pdo,"SELECT p.id,p.decision,p.script_sha256,j.id AS job_id,j.status,
            j.finished_at,j.exit_code,j.output,ex.generation,ex.delivered_at,ex.refused_at,ex.expires_at,
            w.created_at AS case_created_at,s.created_at AS session_created_at,al.rule_key,al.metric_key,al.instance
        FROM westy_alert_workflows w JOIN westy_diag_sessions s ON s.tenant_id=w.tenant_id AND s.id=w.session_id AND s.workflow_key=w.id AND s.agent_id=w.agent_id
        JOIN agents ag ON ag.tenant_id=s.tenant_id AND ag.id=s.agent_id AND ag.is_archived=0
        JOIN clients c ON c.tenant_id=ag.tenant_id AND c.id=ag.client_id AND c.suite_customer_id=w.customer_id
        JOIN alerts al ON al.agent_id=ag.id AND al.id=w.alert_id
        JOIN westy_diag_probes p ON p.session_id=s.id
        LEFT JOIN jobs j ON j.id=p.job_id AND j.agent_id=s.agent_id AND j.job_type='powershell' AND BINARY j.payload=BINARY p.script AND SHA2(p.script,256)=p.script_sha256
        LEFT JOIN repair_executions ex ON ex.tenant_id=s.tenant_id AND ex.session_id=s.id AND ex.agent_id=s.agent_id AND ex.job_id=j.id
            AND ex.owner_kind='westy' AND ex.subject_id=p.id AND ex.script_sha256=p.script_sha256 AND ex.client_id=c.id AND ex.customer_id=w.customer_id
        WHERE w.tenant_id=? AND w.id=? AND w.session_id=? AND w.agent_id=? AND w.alert_id=? ORDER BY p.id LIMIT 1",
        [$tid,$workflow['id'],$workflow['session_id'],$workflow['agent_id'],$workflow['alert_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $key=$check['check'];
    $missing = westy_case_check_parse($check['kind'],$rule,null);
    require_once __DIR__.'/script_catalog_pins.php';
    $digest=MP_SCRIPT_CATALOG_PINS[$key];
    $marker=$pdo->prepare("SELECT id FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_case_check' AND detail=? LIMIT 1");
    $marker->execute([$tid,$workflow['agent_id'],'session='.$workflow['session_id'].' probe='.$row['id'].' check='.$key]);
    $owned = $row['rule_key'] === $rule && $row['metric_key'].':'.$row['instance'] === $rule
        && hash_equals($digest,$row['script_sha256'])
        && $marker->fetchColumn() !== false;
    $now=gmdate('Y-m-d H:i:s');
    $pending = $owned && ($row['decision'] === 'pending' || ($row['generation'] !== null && $row['refused_at'] === null
        && (($row['status']==='queued' && $row['expires_at']>$now) || ($row['status']==='running' && $row['delivered_at']!==null))));
    $parsed = $owned && in_array($row['decision'],['auto','approved'],true) && $row['delivered_at'] !== null && $row['refused_at'] === null
        && $row['finished_at']!==null && $row['finished_at']<=$now
        && $row['finished_at']>=max($row['delivered_at'],$row['case_created_at'],$row['session_created_at'])
        && $row['status'] === 'done' && (string)$row['exit_code'] === '0'
        ? westy_case_check_parse($check['kind'],$rule,$row['output']) : $missing;
    return ['probe_id'=>(int)$row['id'],'pending'=>$pending,'parsed'=>$parsed,
        'sentences'=>$owned?westy_update_service_output($digest,'',(string)$row['output']):'','evidence'=>[
        'job_id'=>(int)$row['job_id'],'job_finished_at'=>$row['finished_at'],'check_sha256'=>$parsed['sha256']]];
}

/** A settled check can close or hand off after the terminal disconnects. No repair may start on this path. */
function westy_case_check_can_finish_offline(PDO $pdo,array $workflow,string $rule): bool
{
    if (westy_repair_current_attempt($pdo,$workflow)!==null) return false;
    $record=westy_case_check_record($pdo,$workflow,$rule);
    return $record!==null && !$record['pending']
        && in_array(westy_case_verdict($rule,$record['parsed'])['verdict'],['seen_no_action','person'],true);
}

function westy_case_recent_repair(PDO $pdo,int $agentId,string $rule,string $excludeWorkflow=''): bool
{
    $recipe=westy_repair_recipe($rule);
    if (($recipe['value_kind']??null)!=='service_startable') return false;
    return tenant_query($pdo,"SELECT r.workflow_id FROM westy_repair_attempts r
        JOIN westy_alert_workflows w ON w.id=r.workflow_id AND w.tenant_id=r.tenant_id
        JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=w.agent_id AND ar.alert_id=w.alert_id
        JOIN alerts a ON a.id=ar.alert_id AND a.agent_id=ar.agent_id
        WHERE r.tenant_id=? AND w.agent_id=? AND w.id<>? AND BINARY a.rule_key=BINARY ?
          AND r.state='verified' AND r.verified_at BETWEEN ? AND ? LIMIT 1",
        [tenant_require(),$agentId,$excludeWorkflow,$rule,
         gmdate('Y-m-d H:i:s',time()-604800),gmdate('Y-m-d H:i:s')])->fetchColumn() !== false;
}

function westy_case_escalate_check(PDO $pdo,array $session,array $workflow,string $reason): void
{
    $tid=tenant_require();
    if ((int)$session['tenant_id']!==$tid || (int)$workflow['tenant_id']!==$tid) return;
    mp_active_tenant_write($pdo,$tid,static function()use($pdo,$tid,$session,$workflow,$reason):void{
        $sid=(int)$session['id'];
        $w=westy_workflow_for_session($pdo,$sid);
        $s=westy_diag_session_get($pdo,$tid,$sid);
        if (!$s || !$w || $w['id']!==$workflow['id'] || $w['remote_state']!=='working' || $w['pending_payload']!==null
            || $s['status']!=='active' || $s['workflow_key']!==$w['id'] || (int)$s['agent_id']!==(int)$w['agent_id']
            || westy_stop_fence($pdo,$s)!==null || !westy_queue_session_can_dispatch($pdo,$sid)
            || !westy_workflow_delivery_binding($pdo,$w)) return;
        if (westy_diag_session_close($pdo,$tid,$sid,'error',null,'escalation:'.$reason))
            westy_workflow_enqueue($pdo,$w,'escalate',westy_case_verdict_sentence($reason));
    });
}

/** Shared no-charge close for reviewed read-only checks. Re-derive the reason, job, time and digest
 * from this case in the transaction. Only the finding, local closure, queue result and outbox commit.
 */
function westy_case_close_no_action(PDO $pdo,array $session,array $workflow,string $reasonCode,array $evidence): bool
{
    $tid=tenant_require();
    if ((int)$session['tenant_id']!==$tid || (int)$workflow['tenant_id']!==$tid) return false;
    return mp_active_tenant_write($pdo,$tid,static function()use($pdo,$tid,$session,$workflow,$reasonCode,$evidence):bool{
        $sid=(int)$session['id'];
        $w=tenant_query($pdo,"SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? AND session_id=? AND agent_id=? FOR UPDATE",
            [$tid,$workflow['id'],$sid,$session['agent_id']])->fetch(PDO::FETCH_ASSOC);
        if (!$w || $w['remote_state']!=='working' || $w['pending_payload']!==null || !westy_workflow_delivery_binding($pdo,$w)) return false;
        $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=? AND agent_id=? FOR UPDATE',[$tid,$sid,$w['agent_id']])->fetch(PDO::FETCH_ASSOC);
        if (!$s || $s['status']!=='active' || $s['workflow_key']!==$w['id'] || westy_stop_fence($pdo,$s)!==null) return false;
        $alert=westy_workflow_alert($pdo,(int)$w['alert_id']);
        if (!$alert || (int)$alert['agent_id']!==(int)$w['agent_id']) return false;
        $cleared=$alert['status']==='resolved' && $alert['resolved_at']!==null;
        if (!westy_queue_session_can_dispatch($pdo,$sid,true,$cleared)) return false;
        $rule=$alert['rule_key'];
        $record=westy_case_check_record($pdo,$w,$rule);
        if (!$record || $record['evidence']!==$evidence || westy_case_verdict($rule,$record['parsed'])!==['verdict'=>'seen_no_action','reason'=>$reasonCode]
            || (!$cleared && (!in_array($alert['status'],['open','acked'],true) || $alert['resolved_at']!==null))
            || tenant_query($pdo,"SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND workflow_key=? AND id<>? LIMIT 1",[$tid,$w['id'],$sid])->fetchColumn()!==false
            || westy_diag_probe_count($pdo,$sid)!==1 || westy_repair_current_attempt($pdo,$w)!==null) return false;
        if ($cleared) {
            if (!westy_diag_session_close($pdo,$tid,$sid,'error',null,'escalation:cleared_unverified')) return false;
            if (!westy_workflow_enqueue($pdo,$w,'escalate',WESTY_WORKFLOW_CLEARED_SUMMARY)) throw new RuntimeException('Cleared alert handoff changed');
            return true;
        }
        $seen=tenant_query($pdo,"SELECT COUNT(*) FROM westy_case_log_entries e JOIN westy_alert_workflows w ON w.tenant_id=e.tenant_id AND w.id=e.case_id
            JOIN alerts a ON a.id=w.alert_id AND a.agent_id=w.agent_id WHERE e.tenant_id=? AND w.agent_id=? AND BINARY a.rule_key=BINARY ?
            AND (w.remote_state='closed_no_action' OR (w.remote_state='working' AND JSON_UNQUOTE(JSON_EXTRACT(w.pending_payload,'$.action'))='close_no_action'))
            AND e.kind='finding' AND e.step_key='close:seen_no_action'
            AND e.occurred_at BETWEEN ? AND ?",[$tid,$w['agent_id'],$rule,gmdate('Y-m-d H:i:s',time()-604800),gmdate('Y-m-d H:i:s')])->fetchColumn();
        if ((int)$seen>3) {
            westy_case_escalate_check($pdo,$s,$w,'seen_repeated');
            return true;
        }
        $summary=westy_case_verdict_sentence($reasonCode);
        $finished=westy_workflow_utc($evidence['job_finished_at']);
        $now=time();
        if ($finished===null || $finished<(westy_workflow_utc($w['created_at'])??PHP_INT_MAX) || $finished>$now) {
            westy_case_escalate_check($pdo,$s,$w,'unreadable');
            return true;
        }
        if ($finished<$now-3600) {
            westy_case_escalate_check($pdo,$s,$w,'check_too_old');
            return true;
        }
        $proof=['verification_method'=>'agent_read_only_check','job_id'=>$evidence['job_id'],
            'job_completed_at'=>gmdate('Y-m-d\TH:i:s\Z',$finished),
            'evidence_sha256'=>hash('sha256',json_encode([$w['id'],$tid,(int)$w['agent_id'],$rule,'MP-CHECK-V1 '.$record['parsed']['json'],$evidence],JSON_THROW_ON_ERROR))];
        if (!westy_diag_session_close($pdo,$tid,$sid,'done',$summary,'closed:seen_no_action')) return false;
        $finding=westy_case_log_step($pdo,$w['id'],'close:seen_no_action','finding',$summary,['system'=>true,
            'evidence_ref'=>['job'=>$evidence['job_id']],'evidence_sha256'=>$proof['evidence_sha256']]);
        if (($finding['kind']??null)!=='finding') throw new RuntimeException('Case finding unavailable');
        westy_workflow_enqueue($pdo,$w,'close_no_action',$summary,$proof);
        $pending=westy_workflow_for_session($pdo,$sid)['pending_payload']??null;
        if (!is_string($pending) || (json_decode($pending,true)['action']??null)!=='close_no_action') throw new RuntimeException('Ticket closure changed');
        $item=westy_queue_item_for_session($pdo,$sid);
        if ($item) {
            westy_queue_finish_item($pdo,$item,'seen','seen');
            if ((westy_queue_item_for_session($pdo,$sid)['status']??null)!=='seen') throw new RuntimeException('Queue closure changed');
        }
        return true;
    });
}

function westy_case_verdict_sentence(string $reason): string
{
    return match ($reason) {
        'healthy_idle'=>'The service is available on demand. No repair was needed.',
        'gate_refused'=>'The service check found a healthy state, but the case could not be closed. A technician must review the case.',
        'policy_managed'=>'The service is disabled on a managed computer. A technician must check the intended policy.',
        'not_workstation'=>'This service repair is for workstations. A technician must review this computer.',
        'seen_repeated'=>'This alert keeps firing on a healthy service. A technician should review the watched-services list.',
        'check_too_old'=>'The service was available when checked, but the result is over an hour old. A technician must review the current state.',
        'repair_unavailable'=>'The service needs a repair. A technician must review the available fix and permissions.',
        'repair_repeated'=>'Something on this computer keeps disabling the service. A technician must investigate.',
        'disabled'=>'The service is disabled on an unmanaged workstation.',
        'unreadable'=>'The check could not establish a supported service state. A technician must review the computer.',
        default=>throw new InvalidArgumentException('Unknown case check reason'),
    };
}
