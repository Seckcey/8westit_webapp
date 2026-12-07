<?php
/** Reviewed, rule-bound case checks. Only server code selects a check or interprets its evidence. */
declare(strict_types=1);
require_once __DIR__.'/repair_recipes.php';

// Repeated System errors warrant earlier review. An on-demand update service can repeatedly stop while healthy.
const WESTY_EVENTLOG_HANDOFF_OCCURRENCE = 4;
const WESTY_RESTART_SIGNAL_HANDOFF_OCCURRENCE = 3;
const WESTY_UPDATE_SERVICE_HANDOFF_OCCURRENCE = 5;

function westy_case_verdict_checks(?string $kind=null): array
{
    $checks=[];
    foreach (MP_UPDATE_SERVICES as $name=>$entry) $checks['svc_running:'.$name]=['check'=>$entry['check'],'kind'=>'update_service'];
    $checks['eventlog_error_count:System']=['check'=>'diag_eventlog_system_services','kind'=>'eventlog_services'];
    $checks['script_signal']=['check'=>'diag_restart_signal_state','kind'=>'restart_signal'];
    return $kind===null ? $checks : array_filter($checks,static fn(array $entry):bool=>$entry['kind']===$kind);
}

function westy_restart_signal_alert(PDO $pdo,array $alert): bool
{
    if ((int)($alert['tenant_id']??0)!==tenant_require() || ($alert['rule_key']??null)!=='script_signal'
        || !is_string($alert['metric_key']??null) || !preg_match('/\Ascript#([1-9][0-9]{0,9})\z/',$alert['metric_key'],$m)) return false;
    $lock=$pdo->inTransaction() && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR SHARE':'';
    $row=tenant_query($pdo,'SELECT * FROM scripts WHERE tenant_id=? AND id=?'.$lock,[tenant_require(),$m[1]])->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['community_publication_id']??null)!==null || ($row['community_publisher_tenant_id']??null)!==null) return false;
    static $entry;
    $entry??=array_column(mp_builtin_script_catalog(),null,'key')['diag_pending_reboot'];
    return mp_catalog_entry_status($entry,$row)==='up_to_date';
}

function westy_restart_signal_server(PDO $pdo,array $workflow,array $agent): bool
{
    if (!mp_os_name_is_server((string)$agent['os_name']) || (int)$workflow['tenant_id']!==tenant_require()
        || (int)$workflow['agent_id']!==(int)$agent['id']) return false;
    $alert=westy_workflow_alert($pdo,(int)$workflow['alert_id']);
    return $alert && (int)$alert['agent_id']===(int)$agent['id'] && westy_restart_signal_alert($pdo,$alert);
}

function westy_restart_signal_workstation(string $caption): bool
{
    return stripos($caption,'Windows')!==false && !mp_os_name_is_server($caption);
}

function westy_case_verdict_context(PDO $pdo,array $workflow,string $rule): array
{
    if ((int)$workflow['tenant_id']!==tenant_require()) return [];
    if ($rule==='script_signal') {
        $rows=tenant_query($pdo,"SELECT original.id AS signal_id,related.id AS restart_id,st.last_eval_at
            FROM westy_alert_workflows w JOIN agents ag ON ag.id=w.agent_id AND ag.tenant_id=w.tenant_id AND ag.is_archived=0
            JOIN alerts original ON original.id=w.alert_id AND original.agent_id=ag.id AND BINARY original.rule_key='script_signal'
            LEFT JOIN alerts related ON related.agent_id=ag.id AND BINARY related.rule_key='custom_restart_overdue_days:Windows'
                AND BINARY related.metric_key='custom_restart_overdue_days' AND BINARY related.instance='Windows'
                AND related.status IN ('open','acked') AND related.resolved_at IS NULL
            LEFT JOIN alert_state st ON st.agent_id=ag.id AND BINARY st.rule_key='custom_restart_overdue_days:Windows'
            WHERE w.tenant_id=? AND w.id=? AND w.agent_id=? AND w.alert_id=? ORDER BY related.id"
            .($pdo->inTransaction()?' FOR UPDATE':''),
            [tenant_require(),$workflow['id'],$workflow['agent_id'],$workflow['alert_id']])->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return [];
        $ids=array_map('intval',array_filter(array_column($rows,'restart_id')));
        $eval=westy_workflow_utc($rows[0]['last_eval_at']);
        $now=time();
        return ['signal_id'=>(int)$rows[0]['signal_id'],'restart_alert_ids'=>$ids,'restart_alert_open'=>$ids!==[],
            'restart_check_fresh'=>$eval!==null && $eval>=$now-180*60 && $eval<=$now];
    }
    if ($rule!=='eventlog_error_count:System') return [];
    $rules=array_map(static fn(string $name):string=>'svc_running:'.$name,MP_EVENTLOG_SERVICES);
    $rows=tenant_query($pdo,"SELECT original.opened_at, related.rule_key, related.id
        FROM westy_alert_workflows w JOIN agents ag ON ag.id=w.agent_id AND ag.tenant_id=w.tenant_id
        JOIN alerts original ON original.id=w.alert_id AND original.agent_id=ag.id AND BINARY original.rule_key=BINARY ?
        LEFT JOIN alerts related ON related.agent_id=ag.id AND related.status IN ('open','acked') AND related.resolved_at IS NULL
            AND BINARY related.rule_key IN (?,?,?) AND BINARY related.rule_key=BINARY CONCAT('svc_running:',related.instance)
            AND related.metric_key='svc_running'
        WHERE w.tenant_id=? AND w.id=? AND w.agent_id=? AND w.alert_id=? ORDER BY related.id"
        .($pdo->inTransaction()?' FOR UPDATE':''),
        [$rule,...$rules,tenant_require(),$workflow['id'],$workflow['agent_id'],$workflow['alert_id']])->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    // Include alert identity so a replacement alert cannot authorize a previously reviewed close.
    $open=[];
    foreach ($rows as $row) if ($row['rule_key']!==null) $open[(int)$row['id']]=$row['rule_key'];
    return ['opened_at'=>$rows[0]['opened_at'],'open_rules'=>$open];
}

function westy_case_verdict(string $ruleKey, array $parsed, array $context=[]): array
{
    $check = westy_case_verdict_checks()[$ruleKey] ?? null;
    $eventlog=($check['kind']??null)==='eventlog_services';
    $unknown = ['verdict'=>$eventlog?'continue':'person','reason'=>'unreadable'];
    if (!$check || ($parsed['state'] ?? null) !== 'captured' || !is_string($parsed['json'] ?? null)) return $unknown;
    $bound = westy_case_check_parse($check['kind'], $ruleKey, 'MP-CHECK-V1 '.$parsed['json']);
    if ($bound !== $parsed) return $unknown;
    $v = $bound['values'];
    if ($check['kind']==='restart_signal') {
        if (!$v['workstation']) return ['verdict'=>'person','reason'=>'not_workstation'];
        if (!is_bool($context['restart_alert_open']??null) || !is_bool($context['restart_check_fresh']??null)) return $unknown;
        if (!$v['cbs_pending'] && !$v['wu_pending'])
            return $v['file_renames'] || $v['rename_pending'] ? ['verdict'=>'person','reason'=>'other_restart_reason']
                : ['verdict'=>'seen_no_action','reason'=>'not_pending_now'];
        if ($context['restart_alert_open']) return ['verdict'=>'seen_no_action','reason'=>'deferred'];
        return $context['restart_check_fresh'] ? ['verdict'=>'seen_no_action','reason'=>'watched']
            : ['verdict'=>'person','reason'=>'restart_check_missing'];
    }
    if ($eventlog) {
        if (!$v['workstation']) return ['verdict'=>'continue','reason'=>'not_workstation'];
        $opened=westy_workflow_utc($context['opened_at']??null);
        $finished=westy_workflow_utc($context['job_finished_at']??null);
        if ($opened===null || $finished===null || $finished<$opened || $finished-$opened>3000) return ['verdict'=>'continue','reason'=>'stale'];
        $total=0;
        $down=false;
        $deferred=false;
        if (!is_array($context['open_rules']??null)) return $unknown;
        foreach (MP_EVENTLOG_SERVICES as $name) {
            $events=$v[$name.'_events'];
            $missing=$v[$name.'_status']==='Missing';
            if ($missing!==($v[$name.'_start_type']==='Missing') || ($missing && $events>0)) return $unknown;
            if (!$events) continue;
            $total+=$events;
            if (in_array('svc_running:'.$name,$context['open_rules'],true)) $deferred=true;
            elseif ($v[$name.'_status']!=='Running') $down=true;
        }
        if (!$v['errors'] || $v['listed']!==$v['errors'] || $total!==$v['listed']) return ['verdict'=>'continue','reason'=>'unlisted'];
        if ($down) return ['verdict'=>'person','reason'=>'service_down'];
        return ['verdict'=>'seen_no_action','reason'=>$deferred?'deferred':'recovered'];
    }
    if (!$v['workstation']) return ['verdict'=>'person','reason'=>'not_workstation'];
    if ($v['start_type'] === 'Disabled') return $v['policy_managed']
        ? ['verdict'=>'person','reason'=>'policy_managed'] : ['verdict'=>'repair','reason'=>'disabled'];
    if (in_array($v['status'],['Running','Stopped'],true) && in_array($v['start_type'],['Automatic','Manual'],true))
        return ['verdict'=>'seen_no_action','reason'=>'healthy_idle'];
    return $unknown;
}

/** Return the original alert's exact registered rule even if a queue snapshot was altered. */
function westy_case_check_rule(PDO $pdo, array $workflow, ?array &$record=null): ?string
{
    $record=null;
    if (!isset($workflow['alert_id'])) return null;
    if ((int)$workflow['tenant_id']!==tenant_require()) return null;
    $alert = westy_workflow_alert($pdo,(int)$workflow['alert_id']);
    $rule = $alert['rule_key'] ?? '';
    if ($rule==='eventlog_error_count:System' || $rule==='script_signal') {
        if ($rule==='script_signal' && !westy_restart_signal_alert($pdo,$alert)) return null;
        if ((int)$alert['agent_id']!==(int)$workflow['agent_id']) return null;
        $q=$pdo->prepare('SELECT id,os_name,agent_version FROM agents WHERE tenant_id=? AND id=? AND is_archived=0');
        $q->execute([tenant_require(),$workflow['agent_id']]);
        $agent=$q->fetch(PDO::FETCH_ASSOC);
        if (!$agent || trim((string)$agent['os_name'])==='' || mp_os_name_is_server((string)$agent['os_name'])
            || ($rule==='script_signal' && !westy_restart_signal_workstation((string)$agent['os_name']))) return null;
        $record=westy_case_check_record($pdo,$workflow,$rule);
        if ($record!==null) {
            if (!$record['owned'] || westy_diag_probe_count($pdo,(int)$workflow['session_id'])>1
                || (!$record['pending'] && westy_case_verdict($rule,$record['parsed'],$record['context'])['verdict']==='continue')) return null;
        } elseif (!endpoint_terminal_alert_target($pdo,$agent) || !repair_execution_required($pdo,(int)$agent['id'])) return null;
    }
    return isset(westy_case_verdict_checks()[$rule]) ? $rule : null;
}

/** Only the first probe stamped by the case driver may use this catalog identity. */
function westy_case_eventlog_probe_owned(PDO $pdo,int $agent,int $sid,int $probe): bool
{
    return westy_case_first_probe_owned($pdo,$agent,$sid,$probe,'diag_eventlog_system_services');
}

function westy_case_first_probe_owned(PDO $pdo,int $agent,int $sid,int $probe,string $key): bool
{
    require_once __DIR__.'/script_catalog_pins.php';
    $restart=$key==='diag_restart_signal_state';
    if (!$restart && $key!=='diag_eventlog_system_services') return false;
    $row=tenant_query($pdo,"SELECT a.rule_key,a.metric_key,a.instance,s.tenant_id,ag.os_name FROM westy_diag_sessions s JOIN westy_alert_workflows w
        ON w.tenant_id=s.tenant_id AND w.id=s.workflow_key AND w.session_id=s.id AND w.agent_id=s.agent_id
        JOIN agents ag ON ag.id=s.agent_id AND ag.tenant_id=s.tenant_id AND ag.is_archived=0
        JOIN alerts a ON a.id=w.alert_id AND a.agent_id=s.agent_id
        JOIN westy_diag_probes p ON p.session_id=s.id AND p.seq=1
        JOIN audit_log l ON l.tenant_id=s.tenant_id AND l.agent_id=s.agent_id AND l.action='westy_case_check' AND l.detail=?
        WHERE s.tenant_id=? AND s.id=? AND s.agent_id=? AND p.id=? AND p.script_sha256=? AND SHA2(p.script,256)=p.script_sha256 LIMIT 1",
        ['session='.$sid.' probe='.$probe.' check='.$key,tenant_require(),$sid,$agent,$probe,MP_SCRIPT_CATALOG_PINS[$key]])->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    return $restart ? westy_restart_signal_workstation((string)$row['os_name']) && westy_restart_signal_alert($pdo,$row)
        : $row['rule_key']==='eventlog_error_count:System' && $row['metric_key']==='eventlog_error_count' && $row['instance']==='System';
}

/** An exact check selected by this driver has a durable audit marker and its own delivered job.
 * An identical script proposed by a model, a job from another case or a copied excerpt is not proof.
 */
function westy_case_check_record(PDO $pdo, array $workflow, string $rule): ?array
{
    $check = westy_case_verdict_checks()[$rule] ?? null;
    $tid = tenant_require();
    if (!$check || (int)$workflow['tenant_id'] !== $tid) return null;
    $first=in_array($check['kind'],['eventlog_services','restart_signal'],true);
    $sequence=$first?'p.seq,':'';
    $row = tenant_query($pdo,"SELECT p.id,{$sequence}p.decision,p.script_sha256,j.id AS job_id,j.status,
            j.finished_at,j.exit_code,j.output,ex.generation,ex.delivered_at,ex.refused_at,ex.expires_at,
            w.created_at AS case_created_at,s.created_at AS session_created_at,ag.os_name,al.rule_key,al.metric_key,al.instance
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
    $identity=$rule==='script_signal' ? westy_restart_signal_workstation((string)$row['os_name']) && westy_restart_signal_alert($pdo,$row+['tenant_id'=>$tid])
        : $row['metric_key'].':'.$row['instance'] === $rule;
    $owned = (!$first || (int)$row['seq']===1) && $row['rule_key'] === $rule && $identity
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
    $context=westy_case_verdict_context($pdo,$workflow,$rule);
    $evidence=['job_id'=>(int)$row['job_id'],'job_finished_at'=>$row['finished_at'],'check_sha256'=>$parsed['sha256']];
    if ($first) {
        $evidence['alert_context']=$context;
        $context['job_finished_at']=$row['finished_at'];
    }
    return ['probe_id'=>(int)$row['id'],'owned'=>$owned,'pending'=>$pending,'parsed'=>$parsed,'context'=>$context,
        'sentences'=>$owned?westy_update_service_output($digest,'',(string)$row['output']):'','evidence'=>$evidence];
}

/** A settled check can close or hand off after the terminal disconnects. No repair may start on this path. */
function westy_case_check_can_finish_offline(PDO $pdo,array $workflow,string $rule): bool
{
    if (westy_repair_current_attempt($pdo,$workflow)!==null) return false;
    $record=westy_case_check_record($pdo,$workflow,$rule);
    return $record!==null && !$record['pending']
        && in_array(westy_case_verdict($rule,$record['parsed'],$record['context'])['verdict'],['seen_no_action','person'],true);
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

function westy_case_escalate_check(PDO $pdo,array $session,array $workflow,string $reason,?string $summary=null): void
{
    $tid=tenant_require();
    if ((int)$session['tenant_id']!==$tid || (int)$workflow['tenant_id']!==$tid) return;
    mp_active_tenant_write($pdo,$tid,static function()use($pdo,$tid,$session,$workflow,$reason,$summary):void{
        $sid=(int)$session['id'];
        try { $w=westy_workflow_for_session($pdo,$sid,true); }
        catch (PDOException $e) {
            // A competing delivery holds the workflow. Leave this handoff for the next tick.
            if ((int)($e->errorInfo[1]??0)===3572) return;
            throw $e;
        }
        $s=westy_diag_session_get($pdo,$tid,$sid);
        if (!$s || !$w || $w['id']!==$workflow['id'] || $w['remote_state']!=='working' || $w['pending_payload']!==null
            || $s['status']!=='active' || $s['workflow_key']!==$w['id'] || (int)$s['agent_id']!==(int)$w['agent_id']
            || westy_stop_fence($pdo,$s)!==null || !westy_queue_session_can_dispatch($pdo,$sid)
            || !westy_workflow_delivery_binding($pdo,$w)) return;
        if (westy_diag_session_close($pdo,$tid,$sid,'error',null,'escalation:'.$reason)) {
            if ($summary===null) {
                $rule=westy_workflow_alert($pdo,(int)$w['alert_id'])['rule_key']??'';
                $summary=westy_case_verdict_sentence($reason,westy_case_verdict_checks()[$rule]['kind']??'update_service');
            }
            if (!westy_workflow_enqueue($pdo,$w,'escalate',$summary)) throw new RuntimeException('Check handoff changed');
        }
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
        if (!$record || $record['evidence']!==$evidence || westy_case_verdict($rule,$record['parsed'],$record['context'])!==['verdict'=>'seen_no_action','reason'=>$reasonCode]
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
        $kind=westy_case_verdict_checks()[$rule]['kind'];
        $limit=match ($kind) {
            'restart_signal'=>WESTY_RESTART_SIGNAL_HANDOFF_OCCURRENCE,
            'eventlog_services'=>WESTY_EVENTLOG_HANDOFF_OCCURRENCE,
            default=>WESTY_UPDATE_SERVICE_HANDOFF_OCCURRENCE,
        };
        if ((int)$seen+1 >= $limit) {
            westy_case_escalate_check($pdo,$s,$w,'seen_repeated');
            return true;
        }
        $summary=westy_case_verdict_sentence($reasonCode,$kind);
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

function westy_case_finish_seen(PDO $pdo,array $session,array $workflow,string $reason,array $evidence): void
{
    if (!westy_case_close_no_action($pdo,$session,$workflow,$reason,$evidence))
        westy_case_escalate_check($pdo,$session,$workflow,'gate_refused');
}

function westy_case_verdict_sentence(string $reason,string $kind='update_service'): string
{
    if ($kind==='restart_signal') return match ($reason) {
        'not_pending_now'=>'Windows reports no pending restart. No action was needed.',
        'other_restart_reason'=>'Windows reports pending file renames or a computer rename only. The restart fix acts only on Windows Update and servicing restarts.',
        'deferred'=>"The pending restart has its own open restart-overdue alert on this computer. That alert's case handles the restart.",
        'watched'=>"A restart is pending and the hourly restart check is watching this computer. Westy restarts it in the client's restart window if the restart stays pending.",
        'restart_check_missing'=>"A restart is pending and no restart check is running for this computer. Schedule 'Check — Restart overdue' hourly for this client so Westy can handle it.",
        'not_workstation'=>'This computer is a server. A technician must review it.',
        'seen_repeated'=>'This computer keeps reporting a pending restart. A technician must investigate.',
        'check_too_old'=>'The restart check is over an hour old. A technician must review the current state.',
        'gate_refused'=>'The restart check finished, but the case could not be closed. A technician must review the case.',
        'unreadable'=>'The Windows restart indicators could not be read. A technician must review this computer.',
        default=>throw new InvalidArgumentException('Unknown restart signal reason'),
    };
    if ($kind==='eventlog_services') return match ($reason) {
        'recovered'=>'The event log shows a service failure, and the service is running again. No repair was needed.',
        'deferred'=>"The event log shows a service failure that has its own open alert on this computer. That alert's case handles the repair.",
        'service_down'=>'The event log shows a service failure, the service is not running, and no alert of its own is open. A technician must review this computer.',
        'seen_repeated'=>'This computer keeps logging the same service failures. A technician must investigate.',
        'check_too_old'=>'The event-log check is over an hour old. A technician must review the current state.',
        'gate_refused'=>'The event-log check finished, but the case could not be closed. A technician must review the case.',
        'unreadable'=>'The System event log or service state could not be checked. A technician must review this computer.',
        default=>throw new InvalidArgumentException('Unknown event-log check reason'),
    };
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
