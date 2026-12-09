<?php
declare(strict_types=1);

const WESTY_SELF_RECOVERY_RULES = ['cpu','mem','baseline:cpu','baseline:mem'];
const WESTY_SELF_RECOVERY_PASSIVE_JOB_TYPES = ['message','rustdesk_refresh','patch_scan'];
const WESTY_SELF_RECOVERY_REVIEW_SUMMARY = 'Monitoring reported that the alert cleared. A technician must review the case to confirm what resolved it.';

function westy_self_recovery_policy(): array
{
    $defaults=['enabled'=>true,'window_min'=>30,'max_wait_min'=>60,'repeat_limit'=>3];
    $config=cfg('westy_workflow',[]);
    if (!is_array($config)) return array_replace($defaults,['enabled'=>false]);
    if (!array_key_exists('self_recovered',$config)) return $defaults;
    $options=$config['self_recovered'];
    if (!is_array($options) || array_diff_key($options,$defaults)) return array_replace($defaults,['enabled'=>false]);
    $p=$options+$defaults;
    if (!is_bool($p['enabled']) || !is_int($p['window_min']) || !is_int($p['max_wait_min']) || !is_int($p['repeat_limit']))
        return array_replace($defaults,['enabled'=>false]);
    $window=max(15,min(240,$p['window_min']));
    return ['enabled'=>$p['enabled'],'window_min'=>$window,'max_wait_min'=>max($window+15,min(480,$p['max_wait_min'])),
        'repeat_limit'=>max(2,min(10,$p['repeat_limit']))];
}

/** The proof requires a complete record of potential interventions on this computer. */
function westy_self_recovery_ineligible(array $f,int $now): ?string
{
    if (($f['remote_work_clear']??null)!==true) return 'remote_work_unproven';
    $rule=$f['rule_key'];
    if (!in_array($rule,WESTY_SELF_RECOVERY_RULES,true) || $f['metric_key']!==str_replace('baseline:','',$rule)
        || $f['remote_state']!=='working' || $f['pending_payload']!==null || $f['attempts']>=10 || !$f['binding_ok'] || !$f['context_ok'])
        return 'case_changed';
    if ($f['is_archived'] || trim((string)$f['os_name'])==='' || mp_os_name_is_server($f['os_name']) || $f['fenced'] || $f['paused'])
        return 'device_unavailable';
    if (!in_array($f['session_status'],['done','error'],true) || $f['closed_at']===null || !$f['single_current'] || $f['pending_work'])
        return 'session_unsettled';
    if (!$f['can_clear'] || $f['execution_unknown'] || !$f['repairs_clear'] || $f['person_decision'] || $f['foreign_job'] || $f['foreign_run'])
        return 'change_or_intervention';
    $resolved=westy_workflow_utc($f['resolved_at']);
    $started=westy_workflow_utc($f['created_at']);
    if ($f['alert_status']!=='resolved' || $resolved===null || $started===null || $resolved<$started || $resolved>$now
        || $f['acked_by']!==null || $f['manual_resolve']) return 'not_monitoring_resolution';
    return null;
}

function westy_self_recovery_decide(array $f, array $policy, int $now): array
{
    $result=static fn(string $decision,string $reason):array => ['decision'=>$decision,'reason'=>$reason];
    if (!$policy['enabled']) return $result('none','disabled');
    $ineligible=westy_self_recovery_ineligible($f,$now);
    if ($ineligible!==null) return $result('none',$ineligible);
    $resolved=westy_workflow_utc($f['resolved_at']);
    $age=$now-$resolved;
    if ($f['queued_count']>=2 || $age>86400) return $result('handoff_cleared','close_limit');
    $seen=westy_workflow_utc($f['last_seen_at']);
    $sample=westy_workflow_utc($f['sample_at']);
    $healthy=$seen!==null && $seen<=$now && $now-$seen<=max(30,(int)$f['heartbeat_secs'])*2.5;
    if (str_starts_with($f['rule_key'],'baseline:')) {
        $healthy=$healthy && $f['baseline_status']==='normal';
    } else {
        $eval=westy_workflow_utc($f['last_eval_at']);
        $v=$f['last_val']; $t=$f['threshold'];
        $healthy=$healthy && $eval!==null && $eval>=$resolved && $eval<=$now && $now-$eval<=300
            && $f['breach_level']==='none' && $f['breach_since']===null && $f['clear_since']===null
            && is_numeric($v) && is_numeric($t) && match ($f['compare_op']) {
                'gt'=>$v<=$t, 'gte'=>$v<$t, 'lt'=>$v>=$t, 'lte'=>$v>$t, 'eq'=>$v!=$t, default=>false
            };
    }
    if (!$healthy || $age<$policy['window_min']*60 || $f['competing_alert'] || $f['sample_count']<3
        || $sample===null || $sample<$resolved || $sample>$now || $now-$sample>300) {
        return $age<$policy['max_wait_min']*60 ? $result('wait','monitoring_window') : $result('handoff_cleared','monitoring_timeout');
    }
    if ($f['previous_closes']>=$policy['repeat_limit'] && !$f['recurring_handoff']) return $result('handoff_recurring','repeated');
    return $result('close','monitored');
}

function westy_self_recovery_summary(int $windowMin,bool $completedProbe,string $report,string $findings): string
{
    if (!$completedProbe) return "The alert cleared on its own. Westy changed nothing. Monitoring has stayed clear for $windowMin minutes.";
    return westy_self_recovery_report("The alert cleared on its own. Westy checked the computer and changed nothing. Monitoring has stayed clear for $windowMin minutes.",
        $report,$findings);
}

function westy_self_recovery_report(string $summary,string $report,string $findings): string
{
    $lines=[$summary,westy_case_text($report,300),westy_case_text($findings,1600)];
    return implode("\n",array_filter($lines,static fn(string $line):bool=>$line!==''));
}

function westy_self_recovery_proof(array $facts,int $windowMin): array
{
    $basis=str_starts_with($facts['rule_key'],'baseline:')?'baseline':'threshold';
    $evidence=[$facts['workflow_id'],(int)$facts['tenant_id'],(int)$facts['agent_id'],(int)$facts['alert_id'],
        $facts['rule_key'],$facts['resolved_at'],$basis,$facts['sample_at'],$windowMin];
    return ['verification_method'=>'alert_self_recovery','job_id'=>null,'job_completed_at'=>null,
        'alert_resolved_at'=>gmdate('Y-m-d\TH:i:s\Z',westy_workflow_utc($facts['resolved_at'])),
        'evidence_sha256'=>hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR))];
}

/** Take the same workflow -> session locks for a close, a handoff, and release of a live diagnostic. */
function westy_self_recovery_case(PDO $pdo,array $expected): ?array
{
    $tid=tenant_require();
    if ((int)$expected['tenant_id']!==$tid) return null;
    $lock=westy_queue_lock_suffix($pdo);
    $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? AND session_id=? AND agent_id=? AND alert_id=?'.$lock,
        [$tid,$expected['id'],$expected['session_id'],$expected['agent_id'],$expected['alert_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$w) return null;
    $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=? AND agent_id=? AND workflow_key=?'.$lock,
        [$tid,$w['session_id'],$w['agent_id'],$w['id']])->fetch(PDO::FETCH_ASSOC);
    return $s?[$w,$s]:null;
}

/** The close cause is written strictly, in the same transaction that ends the session. */
function westy_self_recovery_was_released(PDO $pdo,array $w): bool
{
    $auditAvailable=true;
    try {
        $q=$pdo->prepare("SELECT 1 FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_session_closed' AND detail=? LIMIT 1");
        $q->execute([tenant_require(),$w['agent_id'],'session='.$w['session_id'].' cause=closed:alert_cleared']);
        if ($q->fetchColumn()!==false) return true;
    } catch (PDOException $error) {
        if (!westy_self_recovery_missing_evidence($pdo,$error)) throw $error;
        $auditAvailable=false;
    }
    // A system release and an ordinary report using the same words have distinct private decisions.
    $key='session:'.$w['session_id'];
    try {
        $marker=tenant_query($pdo,"SELECT l.step_key FROM westy_diag_sessions s JOIN westy_case_log_entries l
            ON l.tenant_id=s.tenant_id AND l.case_id=s.workflow_key
            WHERE s.tenant_id=? AND s.id=? AND s.agent_id=? AND s.workflow_key=? AND l.kind='decision'
            AND l.actor_type='system' AND l.step_key IN (?,?) ORDER BY l.step_key LIMIT 1",
            [tenant_require(),$w['session_id'],$w['agent_id'],$w['id'],$key.':alert_cleared',$key.':reported'])->fetchColumn();
        if ($marker!==false) return $marker===$key.':alert_cleared';
    } catch (PDOException $error) {
        if (!westy_self_recovery_missing_evidence($pdo,$error)) throw $error;
    }
    if ($auditAvailable) return false;
    // Older releases had only the strict audit and the fixed report. Preserve them through an audit outage.
    $session=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=? AND agent_id=? AND workflow_key=?',
        [tenant_require(),$w['session_id'],$w['agent_id'],$w['id']])->fetch(PDO::FETCH_ASSOC);
    return ($session['status']??null)==='done' && ($session['report']??null)===WESTY_SELF_RECOVERY_RELEASE_REPORT;
}

function westy_self_recovery_missing_evidence(PDO $pdo,PDOException $error): bool
{
    require_once __DIR__.'/westy_stop.php';
    return westy_stop_missing_table($pdo,$error) || in_array($error->getCode(),['42S02','42S22'],true)
        || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' && str_contains($error->getMessage(),'no such column'));
}

/** The workflow row and its frozen request are locked by the sender. The monitoring
 * evidence belongs to the original event; recheck the authority to send it on this attempt. */
function westy_self_recovery_can_send(PDO $pdo,array $w,string $action): bool
{
    if ($action==='resolve') return !westy_self_recovery_was_released($pdo,$w);
    if (!westy_self_recovery_policy()['enabled']) return false;
    $now=time();
    $f=westy_self_recovery_facts($pdo,$w,$now);
    if (!$f) return false;
    $f['pending_payload']=null; // This is the already-proved event itself.
    return westy_self_recovery_ineligible($f,$now)===null;
}

/** Re-read ownership under the same locks as a close. A lost race leaves the winning event alone. */
function westy_self_recovery_review(PDO $pdo,array $w): string
{
    return mp_active_tenant_write($pdo,tenant_require(),static function() use ($pdo,$w):string {
        $case=westy_self_recovery_case($pdo,$w);
        if (!$case || $case[0]['remote_state']!=='working' || $case[0]['pending_payload']!==null) return 'wait';
        [$current,$session]=$case;
        require_once __DIR__.'/westy_adaptive.php';
        try {
            $findings=westy_adaptive_ticket_note($pdo,$session);
        } catch (PDOException $error) {
            if (!westy_self_recovery_missing_evidence($pdo,$error)) throw $error;
            $findings='';
        }
        $summary=westy_self_recovery_report(WESTY_SELF_RECOVERY_REVIEW_SUMMARY,(string)$session['report'],$findings);
        return westy_workflow_enqueue($pdo,$current,'escalate',$summary)?'handoff':'wait';
    });
}

/** Include earlier sessions of a continued case. A delivered helper or a rollback may have no probe row. */
function westy_self_recovery_pending(PDO $pdo,array $w): bool
{
    return tenant_query($pdo,"SELECT s.id FROM westy_diag_sessions s WHERE s.tenant_id=? AND s.workflow_key=? AND (
        EXISTS (SELECT 1 FROM westy_diag_probes p LEFT JOIN jobs j ON j.id=p.job_id AND j.agent_id=s.agent_id
            WHERE p.session_id=s.id AND (p.decision='pending' OR (p.decision IN ('auto','approved') AND j.id IS NULL)
                OR j.status IN ('queued','running')))
        OR EXISTS (SELECT 1 FROM westy_queue_approvals c LEFT JOIN jobs j ON j.id=c.job_id AND j.agent_id=s.agent_id
            WHERE c.tenant_id=s.tenant_id AND c.session_id=s.id AND (c.status IN ('pending','approved') OR j.status IN ('queued','running')))
        OR EXISTS (SELECT 1 FROM repair_executions ex JOIN jobs j ON j.id=ex.job_id AND j.agent_id=s.agent_id
            WHERE ex.tenant_id=s.tenant_id AND ex.session_id=s.id AND j.status IN ('queued','running'))
        OR EXISTS (SELECT 1 FROM westy_repair_attempts r WHERE r.tenant_id=s.tenant_id AND r.workflow_id=s.workflow_key
            AND r.state IN ('dispatched','observing','undoing'))) LIMIT 1",[$w['tenant_id'],$w['id']])->fetchColumn()!==false;
}

/** Same hourly profile and recent average as the baseline sweep, for one tenant-owned series. */
function westy_self_recovery_baseline_status(PDO $pdo,int $agentId,string $metric,int $now): ?string
{
    require_once __DIR__.'/baseline.php';
    $end=gmdate('Y-m-d H:i:s',$now);
    $profile=$pdo->prepare("SELECT r.agent_id,r.metric_key,HOUR(r.bucket_at) AS hod,r.avg_v AS v
        FROM agent_metric_rollup r JOIN agents a ON a.id=r.agent_id
        WHERE a.tenant_id=? AND a.is_archived=0 AND r.agent_id=? AND r.metric_key=? AND r.bucket='hour'
            AND r.bucket_at BETWEEN ? AND ? AND r.avg_v IS NOT NULL");
    $profile->execute([tenant_require(),$agentId,$metric,gmdate('Y-m-d H:i:s',$now-14*86400),$end]);
    $recent=$pdo->prepare('SELECT AVG(s.value) FROM agent_metric_samples s JOIN agents a ON a.id=s.agent_id
        WHERE a.tenant_id=? AND a.is_archived=0 AND s.agent_id=? AND s.metric_key=? AND s.sampled_at BETWEEN ? AND ? AND s.value IS NOT NULL');
    $recent->execute([tenant_require(),$agentId,$metric,gmdate('Y-m-d H:i:s',$now-10800),$end]);
    $value=$recent->fetchColumn();
    $band=baseline_assess(baseline_stats($profile->fetchAll(PDO::FETCH_ASSOC)),$value===null?[]:[$agentId=>[$metric=>(float)$value]],(int)gmdate('G',$now));
    return $band[$agentId]['metrics'][$metric]['status']??null;
}

/** A proved no-action helper can excuse only its own job. All other delivered changes still count. */
function westy_self_recovery_helper_only(PDO $pdo,array $w,array $jobs): bool
{
    $marks=implode(',',array_fill(0,count($jobs),'?'));
    return tenant_query($pdo,"SELECT s.id FROM westy_diag_sessions s WHERE s.tenant_id=? AND s.workflow_key=? AND (
        EXISTS (SELECT 1 FROM ai_actions x WHERE x.tenant_id=s.tenant_id AND x.session_id=s.id
            AND x.phase='delivered' AND x.action='execution' AND x.action_class<>'C0' AND (x.job_id IS NULL OR x.job_id NOT IN ($marks)))
        OR EXISTS (SELECT 1 FROM repair_executions r WHERE r.tenant_id=s.tenant_id AND r.session_id=s.id
            AND r.delivered_at IS NOT NULL AND r.job_id NOT IN ($marks) AND NOT EXISTS (SELECT 1 FROM ai_actions x WHERE x.tenant_id=r.tenant_id
                AND x.agent_id=r.agent_id AND x.session_id=r.session_id AND x.job_id=r.job_id AND x.phase='delivered'
                AND x.action='execution' AND x.action_class='C0'))) LIMIT 1",
        [$w['tenant_id'],$w['id'],...$jobs,...$jobs])->fetchColumn()===false;
}

/** A direct viewer reconnect has no Milepost receipt. The heartbeat retains the last
 * nonempty ID and version; require both a clean history and a recent absence report. */
function westy_self_recovery_rustdesk_absent(array $agent,int $resolved,int $now): bool
{
    if (($agent['rustdesk_id']??null)!=='' || ($agent['rustdesk_version']??null)!=='') return false;
    $platform=mp_agent_platform($agent);
    if ($platform==='linux') return true; // Milepost offers no RustDesk route on Linux.
    $raw=$agent['rustdesk_status_json']??null;
    $status=is_string($raw)?json_decode($raw,true):null;
    if (($status['installed']??null)!==false || ($status['id_present']??null)!==false
        || ($status['credential_present_current_heartbeat']??null)!==false) return false;
    $stamp=$status['status_received_at']??null;
    $observed=is_string($stamp)?strtotime($stamp):false;
    if ($observed===false || gmdate('Y-m-d\TH:i:s\Z',$observed)!==$stamp || $observed<$resolved || $observed>$now
        || $now-$observed>max(30,(int)$agent['heartbeat_secs'])*2.5) return false;
    return match ($platform) {
        'windows'=>($status['service']??null)==='not-installed',
        'macos'=>($status['remote']['artifact']['installed']??null)==='missing',
        default=>false,
    };
}

/** A supported Windows watch must account for the entire closed alert interval. */
function westy_self_recovery_inbound_clear(array $agent, int $opened, int $resolved, int $now): bool
{
    $raw = $agent['rustdesk_status_json'] ?? null;
    if ($opened > $resolved || $resolved > $now || !is_string($raw)) return false;
    // Keep JSON objects distinct from lists, including an empty object in place of intervals.
    $watch = json_decode($raw)->inbound ?? null;
    $capabilities = $agent['capabilities_json'] ?? null;
    if (!$watch instanceof stdClass || !is_string($agent['agent_version'] ?? null)
        || !is_string($capabilities) || !is_array(json_decode($capabilities))) return false;

    require_once __DIR__ . '/remote_readiness.php';
    if (!mp_agent_supports_capability($agent, 'rustdesk_inbound_watch_v1')
        || !mp_remote_exact_keys((array)$watch, ['contract', 'received_at', 'watch_started_at', 'truncated', 'intervals'])
        || $watch->contract !== MP_REMOTE_INBOUND_CONTRACT || !is_bool($watch->truncated)
        || !is_array($watch->intervals) || count($watch->intervals) > MP_REMOTE_INBOUND_MAX_INTERVALS) return false;

    $cadence = $agent['heartbeat_secs'] ?? null;
    if (!is_int($cadence) && !is_string($cadence)) return false;
    $cadence = filter_var($cadence, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $received = mp_remote_rfc3339_parse($watch->received_at);
    $watchStart = mp_remote_rfc3339_parse($watch->watch_started_at);
    if ($cadence === false || $received === null || $received < $resolved || $received > $now
        || $now - $received > max(30, $cadence) * 2.5
        || $watchStart === null || $watchStart > $opened || $watchStart < $received - MP_REMOTE_INBOUND_MAX_AGE_SECS) return false;

    $oldestStart = null;
    foreach ($watch->intervals as $interval) {
        if (!$interval instanceof stdClass || !mp_remote_exact_keys((array)$interval, ['kind', 'start_at', 'end_at'])
            || !in_array($interval->kind, MP_REMOTE_INBOUND_KINDS, true)) return false;
        $start = mp_remote_rfc3339_parse($interval->start_at);
        $end = mp_remote_rfc3339_parse($interval->end_at);
        // A null end means still open, even when the session started after resolution.
        if ($start === null || $end === null || $start > ($oldestStart ?? $received)
            || $start < $received - MP_REMOTE_INBOUND_MAX_AGE_SECS || $end < $start || $end > $received
            || ($start <= $resolved && $end >= $opened)) return false;
        $oldestStart = $start;
    }
    return !$watch->truncated || ($oldestStart !== null && $oldestStart <= $opened);
}

/** A session or command may straddle either end of the alert interval. */
function westy_self_recovery_remote_work_clear(PDO $pdo,array $w,array $agent,array $alert,int $now): bool
{
    require_once __DIR__.'/terminal_grant.php';
    $opened=westy_workflow_utc($alert['opened_at']);
    $resolved=westy_workflow_utc($alert['resolved_at']);
    // A live terminal records opens and closes, not keystrokes. Include opens that could
    // still be live, using the same maximum lifetime and allowance as terminal_open.php.
    $terminalLookback=MP_TERM_MAX_AGE_SECS+600;
    // Desktop metadata lasts 90 days. A renewable connection can span 30 days and 8 hours.
    $oldestCompleteWindow=$now-90*86400+30*86400+8*3600;
    if ($opened===null || $resolved===null || $opened>$resolved || $resolved>$now
        || $opened<=$oldestCompleteWindow
        || (!westy_self_recovery_rustdesk_absent($agent,$resolved,$now)
            && !westy_self_recovery_inbound_clear($agent,$opened,$resolved,$now))) return false;

    // The agent lock used by shell and desktop writers is already held. The event ledgers survive pairing cleanup.
    $query=tenant_query($pdo,"WITH case_shell AS (
            SELECT n.action_id FROM westy_diag_sessions h JOIN westy_diag_probes p ON p.session_id=h.id
            JOIN endpoint_shell_actions n ON n.tenant_id=h.tenant_id AND n.agent_id=h.agent_id
                AND n.staff_session_id=h.id AND n.job_id=p.job_id AND n.origin_channel='alert' AND n.terminal_control_json IS NULL
            WHERE h.tenant_id=? AND h.workflow_key=? AND h.agent_id=?
        ) SELECT ag.id FROM agents ag JOIN alerts a ON a.agent_id=ag.id
            WHERE ag.tenant_id=? AND ag.id=? AND a.id=?
            AND NOT EXISTS (SELECT 1 FROM endpoint_shell_actions sh WHERE sh.tenant_id=ag.tenant_id AND sh.agent_id=ag.id
                AND NOT EXISTS (SELECT 1 FROM case_shell cp WHERE cp.action_id=sh.action_id)
                AND sh.created_at<=a.resolved_at AND (sh.state='unknown' OR sh.finished_at>=a.opened_at
                    OR (sh.finished_at IS NULL AND (sh.state IN ('claimed','running') OR sh.expires_at>=a.opened_at))))
            AND NOT EXISTS (SELECT 1 FROM desktop_interactive_sessions s WHERE s.tenant_id=ag.tenant_id AND s.agent_id=ag.id
                AND (s.actor_scope_json IS NOT NULL OR s.task_id IS NOT NULL OR s.consented_at IS NOT NULL
                    OR s.origin_channel IS NOT NULL OR s.state IN ('paired','consent_pending','active'))
                AND s.created_at<=a.resolved_at AND s.expires_at>=a.opened_at)
            AND NOT EXISTS (SELECT 1 FROM desktop_interactive_actions d WHERE d.tenant_id=ag.tenant_id AND d.agent_id=ag.id
                AND d.created_at<=a.resolved_at AND (d.state='unknown' OR d.finished_at>=a.opened_at
                    OR (d.finished_at IS NULL AND (d.state='claimed' OR d.expires_at>=a.opened_at))))
            AND NOT EXISTS (SELECT 1 FROM desktop_interactive_events e WHERE e.tenant_id=ag.tenant_id AND e.agent_id=ag.id
                AND (e.origin_channel IS NOT NULL OR e.action_id IS NOT NULL OR e.task_id IS NOT NULL OR e.event IN ('paired','connection_authorized'))
                AND NOT EXISTS (SELECT 1 FROM case_shell cp WHERE e.origin_channel='alert' AND cp.action_id=e.action_id
                    AND e.event IN ('shell_alert_routed','shell_queued','shell_claimed','shell_started','shell_result',
                        'terminal_queued','terminal_reviewed','terminal_claimed','terminal_started','terminal_result'))
                AND e.created_at<=a.resolved_at AND (e.created_at>=a.opened_at OR (e.event IN ('task_requested','local_consent','authorized_task_started')
                    AND e.created_at>=a.opened_at-INTERVAL 15 MINUTE) OR (e.event='paired' AND e.created_at>=a.opened_at-INTERVAL 30 MINUTE)
                    OR (e.event='connection_authorized' AND (NOT (JSON_TYPE(JSON_EXTRACT(e.details_json,'$.expires_at')) <=> 'INTEGER')
                        OR CAST(JSON_UNQUOTE(JSON_EXTRACT(e.details_json,'$.expires_at')) AS SIGNED)>=UNIX_TIMESTAMP(a.opened_at)))))
            AND NOT EXISTS (SELECT 1 FROM audit_log l WHERE l.tenant_id=ag.tenant_id AND l.agent_id=ag.id AND l.created_at<=a.resolved_at
                AND (l.action IN ('remote_open','remote_test_launch')
                    OR (l.action IN ('terminal_open','terminal_opened') AND l.created_at>=?)
                    OR (l.created_at>=a.opened_at AND l.action IN ('terminal_run','terminal_close','terminal_close_unconfirmed',
                        'remote_verification_receipt','remote_credential_recorded','remote_credential_replaced','remote_credential_reset',
                        'rustdesk_repair','rustdesk_update'))))",
            [tenant_require(),$w['id'],$agent['id'],tenant_require(),$agent['id'],$alert['id'],gmdate('Y-m-d H:i:s',$opened-$terminalLookback)]);
    return $query->fetchColumn()!==false;
}

function westy_self_recovery_facts(PDO $pdo,array $w,int $now): ?array
{
    $tid=tenant_require();
    if ((int)$w['tenant_id']!==$tid) return null;
    if (!$pdo->inTransaction()) {
        return mp_active_tenant_write($pdo,$tid,static fn()=>westy_self_recovery_facts($pdo,$w,$now));
    }
    $case=westy_self_recovery_case($pdo,$w);
    if (!$case) return null;
    [$w,$s]=$case;
    $ctx=westy_queue_alert($pdo,(int)$w['alert_id']);
    if (!$ctx || (int)$ctx['agent']['id']!==(int)$w['agent_id']) return null;
    try {
        return westy_self_recovery_observations($pdo,$w,$s,$ctx,$now);
    } catch (PDOException $error) {
        if (!westy_self_recovery_missing_evidence($pdo,$error)) throw $error;
        return ['remote_work_clear'=>false,'workflow'=>$w,'session'=>$s];
    }
}

/** Collect evidence only after binding and locking the workflow, session and computer. */
function westy_self_recovery_observations(PDO $pdo,array $w,array $s,array $ctx,int $now): ?array
{
    $tid=tenant_require();
    $a=$ctx['alert']; $agent=$ctx['agent']; $sid=(int)$s['id']; $aid=(int)$agent['id'];
    if (!in_array($a['rule_key'],WESTY_SELF_RECOVERY_RULES,true) || $a['status']!=='resolved' || $a['resolved_at']===null
        || trim((string)$agent['os_name'])==='' || mp_os_name_is_server($agent['os_name'])) return null;
    require_once __DIR__.'/westy_stop.php';
    $remoteClear=westy_self_recovery_remote_work_clear($pdo,$w,$agent,$a,$now);
    if (!$remoteClear) return ['remote_work_clear'=>false,'workflow'=>$w,'session'=>$s];
    $history=westy_workflow_change_history($pdo,$w);
    if ($history===null) return ['remote_work_clear'=>false,'workflow'=>$w,'session'=>$s];
    require_once __DIR__.'/westy_repair.php';
    $item=westy_queue_item_for_session($pdo,$sid);
    $contextOk=true;
    if ($item) {
        try {
            westy_queue_context($pdo,$item);
            $contextOk=$item['rule_sha256']!==null && (int)$item['alert_id']===(int)$w['alert_id'] && (int)$item['agent_id']===$aid
                && $item['customer_id']===$w['customer_id'];
        } catch (WestyQueueRefused) { $contextOk=false; }
    }
    $attempts=tenant_query($pdo,'SELECT r.*,ar.job_id AS helper_job FROM westy_repair_attempts r
        LEFT JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=? AND ar.alert_id=?
        WHERE r.tenant_id=? AND r.workflow_id=?',[$aid,$w['alert_id'],$tid,$w['id']])->fetchAll(PDO::FETCH_ASSOC);
    $helpers=[]; $repairsClear=true;
    foreach ($attempts as $attempt) {
        if (!$attempt['helper_job'] || westy_repair_no_action($pdo,$w,$attempt)===null) { $repairsClear=false; break; }
        $helpers[(int)$attempt['automation_run_id']]=(int)$attempt['helper_job'];
    }
    $canClear=(bool)$history['can_clear'] || ($helpers && $repairsClear && westy_self_recovery_helper_only($pdo,$w,array_values($helpers)));
    // Older diagnostic pickups may predate the execution ledger. Only a read-only probe or a C0 receipt proves its class.
    if ($canClear) {
        $canClear=tenant_query($pdo,"SELECT p.id FROM westy_diag_sessions h JOIN westy_diag_probes p ON p.session_id=h.id
            JOIN jobs j ON j.id=p.job_id AND j.agent_id=h.agent_id WHERE h.tenant_id=? AND h.workflow_key=?
            AND j.picked_at IS NOT NULL AND COALESCE(p.class,'unknown')<>'read_only' AND NOT EXISTS (
                SELECT 1 FROM ai_actions x WHERE x.tenant_id=h.tenant_id AND x.agent_id=h.agent_id AND x.session_id=h.id
                    AND x.job_id=j.id AND x.phase='delivered' AND x.action='execution' AND x.action_class='C0') LIMIT 1",
            [$tid,$w['id']])->fetchColumn()===false;
    }
    $personDecision=tenant_query($pdo,"SELECT s.id FROM westy_diag_sessions s WHERE s.tenant_id=? AND s.workflow_key=? AND (
        s.status='aborted' OR EXISTS (SELECT 1 FROM westy_diag_probes p WHERE p.session_id=s.id AND p.decision='denied')
        OR EXISTS (SELECT 1 FROM westy_alert_queue_items i WHERE i.tenant_id=s.tenant_id AND i.session_id=s.id
            AND i.reason IN ('permission_changed','approval_denied','stopped','skipped','skipping'))
        OR EXISTS (SELECT 1 FROM audit_log l WHERE l.tenant_id=s.tenant_id AND l.agent_id=s.agent_id AND
            ((l.action='assistant_diag_abort' AND l.detail LIKE CONCAT('session=',s.id,' cancelled_pending=%'))
            OR (l.action='westy_queue_unknown' AND l.detail LIKE CONCAT('% workflow=',s.workflow_key,' session=',s.id,' jobs=%'))
            OR (l.action='westy_session_closed' AND l.detail IN (CONCAT('session=',s.id,' cause=escalation:stopped'),
                CONCAT('session=',s.id,' cause=escalation:ai_hold'),CONCAT('session=',s.id,' cause=escalation:autonomy_off'),
                CONCAT('session=',s.id,' cause=escalation:execution_unknown')))))) LIMIT 1",[$tid,$w['id']])->fetchColumn()!==false;
    $passive=implode(',',array_fill(0,count(WESTY_SELF_RECOVERY_PASSIVE_JOB_TYPES),'?'));
    $marks=implode(',',array_fill(0,max(1,count($helpers)),'?'));
    $foreign=tenant_query($pdo,"SELECT j.id FROM westy_alert_workflows w JOIN jobs j ON j.agent_id=w.agent_id
        WHERE w.tenant_id=? AND w.id=? AND j.picked_at<=? AND (j.finished_at IS NULL OR j.finished_at>=?)
        AND j.id NOT IN ($marks) AND j.job_type NOT IN ($passive)
        AND NOT EXISTS (SELECT 1 FROM westy_diag_sessions h JOIN westy_diag_probes p ON p.session_id=h.id
            WHERE h.tenant_id=w.tenant_id AND h.agent_id=w.agent_id AND h.workflow_key=w.id AND p.job_id=j.id) LIMIT 1",
        [$tid,$w['id'],$a['resolved_at'],$a['opened_at'],...($helpers?array_values($helpers):[0]),...WESTY_SELF_RECOVERY_PASSIVE_JOB_TYPES])->fetchColumn()!==false;
    $run=tenant_query($pdo,"SELECT ar.id FROM westy_alert_workflows w JOIN automation_runs ar ON ar.alert_id=w.alert_id
        JOIN agents ag ON ag.id=ar.agent_id AND ag.tenant_id=w.tenant_id WHERE w.tenant_id=? AND w.id=? AND ar.id NOT IN ($marks) LIMIT 1",
        [$tid,$w['id'],...($helpers?array_keys($helpers):[0])])->fetchColumn()!==false;
    $monitor=$pdo->prepare("SELECT st.breach_level,st.breach_since,st.clear_since,st.last_eval_at,st.last_val,
        EXISTS (SELECT 1 FROM alerts other WHERE other.agent_id=a.agent_id AND other.metric_key=a.metric_key
            AND (other.status IN ('open','acked') OR other.opened_at>a.opened_at)) AS competing_alert,
        EXISTS (SELECT 1 FROM audit_log l WHERE l.tenant_id=ag.tenant_id AND l.action='alert_resolve' AND l.detail=?) AS manual_resolve
        FROM alerts a JOIN agents ag ON ag.id=a.agent_id LEFT JOIN alert_state st ON st.agent_id=a.agent_id AND st.rule_key=a.rule_key
        WHERE ag.tenant_id=? AND a.id=? AND ag.id=?");
    $monitor->execute(['alert#'.$a['id'],$tid,$a['id'],$aid]);
    $state=$monitor->fetch(PDO::FETCH_ASSOC);
    if (!$state) return null;
    $facts=$state+[
        'workflow'=>$w,'session'=>$s,'workflow_id'=>$w['id'],'tenant_id'=>$tid,'agent_id'=>$aid,'alert_id'=>$a['id'],
        'remote_state'=>$w['remote_state'],'pending_payload'=>$w['pending_payload'],'attempts'=>$w['attempts'],
        'rule_key'=>$a['rule_key'],'metric_key'=>$a['metric_key'],'binding_ok'=>(int)$w['remote_version']>0 && westy_workflow_delivery_binding($pdo,$w),'context_ok'=>$contextOk,
        'os_name'=>$agent['os_name'],'is_archived'=>$agent['is_archived'],'fenced'=>westy_stop_fence($pdo,$s)!==null,
        'paused'=>westy_queue_client_paused($pdo,(int)$agent['client_id'],true),'session_status'=>$s['status'],'closed_at'=>$s['closed_at'],
        'single_current'=>tenant_query($pdo,"SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND workflow_key=? AND id<>?
            AND (closed_at IS NULL OR status IN ('active','awaiting_approval')) LIMIT 1",[$tid,$w['id'],$sid])->fetchColumn()===false,
        'pending_work'=>westy_self_recovery_pending($pdo,$w),'can_clear'=>$canClear,'execution_unknown'=>(bool)$history['execution_unknown'],
        'repairs_clear'=>$repairsClear,'person_decision'=>$personDecision,'foreign_job'=>$foreign,'foreign_run'=>$run,'remote_work_clear'=>true,
        'alert_status'=>$a['status'],'resolved_at'=>$a['resolved_at'],'created_at'=>$w['created_at'],'acked_by'=>$a['acked_by'],
        'heartbeat_secs'=>$agent['heartbeat_secs'],'last_seen_at'=>$agent['last_seen_at'],'threshold'=>$a['threshold'],'compare_op'=>$a['compare_op']];
    if (westy_self_recovery_ineligible($facts,$now)!==null) return $facts;
    $end=gmdate('Y-m-d H:i:s',$now);
    $samples=$pdo->prepare('SELECT COUNT(*) AS sample_count,MAX(m.sampled_at) AS sample_at FROM agent_metric_samples m
        JOIN agents ag ON ag.id=m.agent_id WHERE ag.tenant_id=? AND m.agent_id=? AND m.metric_key=? AND m.instance=?
        AND m.value IS NOT NULL AND m.sampled_at BETWEEN ? AND ?');
    $samples->execute([$tid,$aid,$a['metric_key'],$a['instance'],$a['resolved_at'],$end]);
    $reporting=$samples->fetch(PDO::FETCH_ASSOC);
    $baseline=str_starts_with($a['rule_key'],'baseline:')?westy_self_recovery_baseline_status($pdo,$aid,$a['metric_key'],$now):null;
    $week=gmdate('Y-m-d H:i:s',$now-604800);
    $repeat=tenant_query($pdo,"SELECT COUNT(CASE WHEN w.remote_state='closed_self_recovered' AND EXISTS (
            SELECT 1 FROM westy_case_log_entries e WHERE e.tenant_id=w.tenant_id AND e.case_id=w.id AND e.step_key='close:self_recovered'
            AND e.kind='finding' AND e.occurred_at BETWEEN ? AND ?) THEN 1 END) AS previous_closes,
        COUNT(CASE WHEN EXISTS (SELECT 1 FROM audit_log l WHERE l.tenant_id=w.tenant_id AND l.agent_id=w.agent_id
            AND l.action='westy_self_recovery' AND l.detail LIKE CONCAT('workflow=',w.id,' % event=handoff_recurring')
            AND l.created_at BETWEEN ? AND ?) THEN 1 END) AS recurring_handoff
        FROM westy_alert_workflows w JOIN alerts a ON a.id=w.alert_id AND a.agent_id=w.agent_id
        WHERE w.tenant_id=? AND w.agent_id=? AND w.id<>? AND BINARY a.rule_key=BINARY ?",
        [$week,$end,$week,$end,$tid,$aid,$w['id'],$a['rule_key']])->fetch(PDO::FETCH_ASSOC);
    $queued=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_self_recovery' AND detail LIKE ?");
    $queued->execute([$tid,$aid,'workflow='.$w['id'].' % event=queued %']);
    return $facts+$reporting+$repeat+['baseline_status'=>$baseline,'queued_count'=>(int)$queued->fetchColumn()];
}

function westy_self_recovery_audit(PDO $pdo,array $w,string $event,string $detail=''): void
{
    mp_audit_write($pdo,tenant_require(),null,(int)$w['agent_id'],'westy_self_recovery',
        'workflow='.$w['id'].' session='.$w['session_id'].' alert='.$w['alert_id'].' event='.$event.$detail,'',true);
}

function westy_self_recovery_close(PDO $pdo,array $session,array $w,string $evidenceSha): bool
{
    $tid=tenant_require();
    if ((int)($session['tenant_id']??0)!==$tid || (int)$w['tenant_id']!==$tid || (int)$session['id']!==(int)$w['session_id']
        || (int)$session['agent_id']!==(int)$w['agent_id'] || ($session['workflow_key']??null)!==$w['id']) return false;
    return mp_active_tenant_write($pdo,$tid,static function() use ($pdo,$w,$evidenceSha):bool {
        $policy=westy_self_recovery_policy();
        if (!$policy['enabled']) return false;
        $now=time();
        $f=westy_self_recovery_facts($pdo,$w,$now);
        if (!$f || westy_self_recovery_decide($f,$policy,$now)['decision']!=='close') return false;
        $window=$policy['window_min'];
        $proof=westy_self_recovery_proof($f,$window);
        if (!hash_equals($proof['evidence_sha256'],$evidenceSha)) return false;
        require_once __DIR__.'/westy_adaptive.php';
        require_once __DIR__.'/westy_case_log.php';
        $w=$f['workflow']; $s=$f['session'];
        $findings=westy_adaptive_ticket_note($pdo,$s);
        $completedProbe=tenant_query($pdo,"SELECT p.id FROM westy_diag_sessions h
            JOIN westy_diag_probes p ON p.session_id=h.id JOIN jobs j ON j.id=p.job_id AND j.agent_id=h.agent_id
            WHERE h.tenant_id=? AND h.workflow_key=? AND h.agent_id=? AND p.decision IN ('auto','approved')
            AND j.status IN ('done','error') AND j.exit_code IS NOT NULL AND j.picked_at IS NOT NULL
            AND j.finished_at BETWEEN j.picked_at AND ? LIMIT 1",
            [$w['tenant_id'],$w['id'],$w['agent_id'],gmdate('Y-m-d H:i:s',$now)])->fetchColumn()!==false;
        $summary=westy_self_recovery_summary($window,$completedProbe,(string)$s['report'],$findings);
        // A version conflict may authorize one new proof. Keep both findings append-only.
        $step=$f['queued_count']===0?'close:self_recovered':'close:self_recovered:retry';
        $finding=westy_case_log_step($pdo,$w['id'],$step,'finding',$summary,['system'=>true,'evidence_sha256'=>$evidenceSha]);
        if (($finding['kind']??null)!=='finding') throw new RuntimeException('Self-recovery finding unavailable');
        $basis=str_starts_with($f['rule_key'],'baseline:')?'baseline':'threshold';
        westy_self_recovery_audit($pdo,$w,'queued',' basis='.$basis.' window_min='.$window);
        if (!westy_workflow_enqueue($pdo,$w,'close_self_recovered',$summary,$proof)) throw new RuntimeException('Self-recovery outbox changed');
        $pending=westy_workflow_for_session($pdo,(int)$s['id'])['pending_payload']??null;
        if (!is_string($pending) || (json_decode($pending,true,32,JSON_THROW_ON_ERROR)['action']??null)!=='close_self_recovered')
            throw new RuntimeException('Self-recovery event unavailable');
        return true;
    });
}

function westy_self_recovery_handoff(PDO $pdo,array $w,string $kind,string $findings): bool
{
    $tid=tenant_require();
    if ((int)$w['tenant_id']!==$tid || !in_array($kind,['handoff_recurring','handoff_cleared'],true)) return false;
    return mp_active_tenant_write($pdo,$tid,static function() use ($pdo,$w,$kind,$findings):bool {
        $policy=westy_self_recovery_policy();
        if (!$policy['enabled']) return false;
        $now=time(); $f=westy_self_recovery_facts($pdo,$w,$now);
        if (!$f || westy_self_recovery_decide($f,$policy,$now)['decision']!==$kind) return false;
        $summary=$kind==='handoff_recurring'?WESTY_WORKFLOW_RECURRING_SUMMARY:WESTY_WORKFLOW_CLEARED_SUMMARY;
        $findings=westy_case_text($findings,1600);
        if ($findings!=='') $summary.="\n".$findings;
        if (!westy_workflow_enqueue($pdo,$f['workflow'],'escalate',$summary)) throw new RuntimeException('Self-recovery handoff changed');
        westy_self_recovery_audit($pdo,$f['workflow'],$kind);
        return true;
    });
}

function westy_self_recovery_step(PDO $pdo,array $session,array $w): ?string
{
    $policy=westy_self_recovery_policy();
    if (!$policy['enabled'] || (int)$w['tenant_id']!==tenant_require() || (int)($session['tenant_id']??0)!==(int)$w['tenant_id']
        || (int)$session['id']!==(int)$w['session_id'] || (int)($session['agent_id']??0)!==(int)$w['agent_id']
        || ($session['workflow_key']??null)!==$w['id']) return null;
    $alert=westy_workflow_alert($pdo,(int)$w['alert_id']);
    if (!in_array($alert['rule_key']??null,WESTY_SELF_RECOVERY_RULES,true) || $alert['status']!=='resolved') return null;
    $now=time(); $f=westy_self_recovery_facts($pdo,$w,$now);
    if (!$f) return null;
    $decision=westy_self_recovery_decide($f,$policy,$now)['decision'];
    if ($decision==='none') return null;
    require_once __DIR__.'/westy_case_log.php';
    if (!westy_case_log_available($pdo)) return null;
    if ($decision==='close') {
        $hash=westy_self_recovery_proof($f,$policy['window_min'])['evidence_sha256'];
        return westy_self_recovery_close($pdo,$f['session'],$w,$hash)?'queued':'wait';
    }
    if ($decision==='wait') return 'wait';
    require_once __DIR__.'/westy_adaptive.php';
    return westy_self_recovery_handoff($pdo,$w,$decision,westy_adaptive_ticket_note($pdo,$f['session']))?'handoff':'wait';
}

function westy_self_recovery_release(PDO $pdo,array $session,array $w): bool
{
    if (!westy_self_recovery_policy()['enabled'] || $session['status']!=='active' || (int)($w['tenant_id']??0)!==tenant_require()
        || (int)($session['tenant_id']??0)!==tenant_require() || (int)$session['id']!==(int)($w['session_id']??0)
        || (int)$session['agent_id']!==(int)($w['agent_id']??0) || ($session['workflow_key']??null)!==$w['id']) return false;
    $alert=westy_workflow_alert($pdo,(int)$w['alert_id']);
    if (!in_array($alert['rule_key']??null,WESTY_SELF_RECOVERY_RULES,true) || $alert['status']!=='resolved') return false;
    return mp_active_tenant_write($pdo,tenant_require(),static function() use ($pdo,$w):bool {
        $case=westy_self_recovery_case($pdo,$w);
        if (!$case) return false;
        [$w,$s]=$case; $sid=(int)$s['id'];
        $ctx=westy_queue_alert($pdo,(int)$w['alert_id']);
        $item=westy_queue_item_for_session($pdo,$sid);
        if (!$ctx || $s['status']!=='active' || $w['remote_state']!=='working' || $w['pending_payload']!==null || (int)$w['attempts']>=10
            || !$item || (int)$item['alert_id']!==(int)$w['alert_id'] || (int)$item['agent_id']!==(int)$w['agent_id']
            || $item['customer_id']!==$w['customer_id'] || $item['rule_sha256']===null
            || $ctx['alert']['status']!=='resolved' || $ctx['alert']['resolved_at']===null || !in_array($ctx['alert']['rule_key'],WESTY_SELF_RECOVERY_RULES,true)
            || trim((string)$ctx['agent']['os_name'])==='' || mp_os_name_is_server($ctx['agent']['os_name'])
            || !westy_workflow_delivery_binding($pdo,$w) || westy_stop_fence($pdo,$s)!==null || westy_queue_session_can_dispatch($pdo,$sid)
            || !westy_queue_session_can_dispatch($pdo,$sid,true,true) || westy_self_recovery_pending($pdo,$w)) return false;
        require_once __DIR__.'/westy_case_log.php';
        $marker=westy_case_log_step($pdo,$w['id'],'session:'.$sid.':alert_cleared','decision',WESTY_SELF_RECOVERY_RELEASE_REPORT,['system'=>true]);
        if (($marker['kind']??null)!=='decision') return false;
        if (!westy_diag_session_close($pdo,tenant_require(),$sid,'done',WESTY_SELF_RECOVERY_RELEASE_REPORT,'closed:alert_cleared'))
            throw new RuntimeException('Self-recovery release changed');
        return true;
    });
}
