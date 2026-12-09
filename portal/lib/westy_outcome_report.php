<?php
/** Counts for the cohort of queue items admitted during the requested UTC window. */
declare(strict_types=1);
require_once __DIR__.'/westy_queue_policy.php';
require_once __DIR__.'/repair_recipes.php';
require_once __DIR__.'/westy_adaptive.php';

function westy_outcome_family(string $rule):string
{
    if (in_array($rule,['baseline:cpu','baseline:mem'],true)) return $rule;
    $family=explode(':',$rule,2)[0];
    return in_array($family,['cpu','mem','disk_pct','disk_free_gb','svc_running','proc_running','av_signature_age_days',
        'custom_restart_overdue_days','custom_component_cleanup_due','custom_print_jobs_stuck','agent_update_stalled',
        'win_patch_install_failed','eventlog_error_count','script_signal','native_failed_services','offline'],true)?$family:'other';
}

function westy_outcome_funnel(PDO $pdo,int $tenantId,int $days=90):array
{
    if ($tenantId!==tenant_require() || $days<1) throw new InvalidArgumentException('Invalid report scope');
    $cutoff=gmdate('Y-m-d H:i:s',time()-86400*$days);
    $args=[$tenantId,$cutoff];
    $cohort='FROM westy_alert_queue_items i JOIN westy_alert_queues q ON q.tenant_id=i.tenant_id AND q.id=i.queue_id ';
    $window=' WHERE i.tenant_id=? AND q.created_at>=? ';
    $report=[];$items=[];$sessions=[];$workflows=[];$available=[];$currentMatches=[];
    $add=static function(string $family,string $counter)use(&$report):void{
        $report[$family][$counter]=1+($report[$family][$counter]??0);
    };
    $rows=tenant_query($pdo,'SELECT i.id,i.agent_id,i.alert_id,i.session_id,i.rule_key,i.status,i.reason,s.id AS bound_session_id,s.workflow_key '.$cohort
        .'LEFT JOIN westy_diag_sessions s ON s.tenant_id=i.tenant_id AND s.id=i.session_id AND s.agent_id=i.agent_id'.$window,$args);
    foreach($rows as $row){
        $family=westy_outcome_family($row['rule_key']);$id=(int)$row['id'];
        $items[$id]=[$family,(int)$row['agent_id']];$add($family,'admitted');
        if ($row['workflow_key']!==null) $workflows[$row['workflow_key']]=[$family,(int)$row['agent_id'],(int)$row['alert_id']];
        if ($row['session_id']!==null) {
            $add($family,'session_started');
            if ($row['bound_session_id']!==null) $sessions[(int)$row['bound_session_id']]=[$family,(int)$row['agent_id']];
        }
        if (in_array($row['status'],['verified','seen'],true)) $add($family,$row['status']);
        if ($row['status']==='seen' && in_array($row['reason'],['self_recovered','self_recovered_handoff'],true)) $add($family,'seen.'.$row['reason']);
        if (in_array($row['status'],['deferred','needs_human'],true)) {
            $reason=westy_queue_reason($row['reason'])===westy_queue_reason('')?'other':$row['reason'];
            $add($family,$row['status'].'.'.$reason);
        }
    }
    // Today's enabled exact trigger and scope are separate from observed historical availability.
    $recipes=westy_repair_recipes();
    $configured=tenant_query($pdo,'SELECT DISTINCT i.id,i.rule_key,sc.catalog_key,v.match_rule_key '.$cohort."
        JOIN alerts l ON l.id=i.alert_id AND l.agent_id=i.agent_id
        JOIN agents ag ON ag.id=i.agent_id AND ag.tenant_id=i.tenant_id AND ag.client_id=i.client_id AND ag.is_archived=0
        LEFT JOIN automations au ON au.tenant_id=i.tenant_id AND au.is_enabled=1 AND au.match_rule=i.rule_key
            AND (au.match_severity='any' OR au.match_severity=l.severity)
            AND (au.scope_type='global' OR (au.scope_type='device' AND au.scope_id=ag.id) OR (au.scope_type='client' AND au.scope_id=ag.client_id)
                OR (au.scope_type='group' AND au.scope_id=ag.group_id) OR (au.scope_type='site' AND au.scope_id=ag.site_id))
        LEFT JOIN scripts sc ON sc.tenant_id=au.tenant_id AND sc.id=au.script_id
        LEFT JOIN automation_v2_policies v ON v.automation_id=au.id AND v.match_rule_key=i.rule_key".$window,$args);
    foreach($configured as $row){
        if (!isset($recipes[$row['rule_key']])) continue;
        $id=(int)$row['id'];
        $matches=$row['match_rule_key']===$row['rule_key'] && $row['catalog_key']===$recipes[$row['rule_key']]['catalog_key'];
        $currentMatches[$id]=($currentMatches[$id]??false)||$matches;
    }
    foreach($currentMatches as $id=>$matches)$add($items[$id][0],$matches?'recipe_enabled_now':'recipe_no_enabled_match_now');
    $cards=tenant_query($pdo,'SELECT i.id,c.status,c.kind '.$cohort.'JOIN westy_queue_approvals c
        ON c.tenant_id=i.tenant_id AND c.item_id=i.id AND c.session_id=i.session_id'.$window,$args);
    foreach($cards as $row){
        if ($row['kind']==='recipe') $available[$row['id']]=true;
        if ($row['status']==='expired') $add($items[$row['id']][0],'approval_expired');
    }
    $attempts=tenant_query($pdo,'SELECT i.id,i.rule_key,r.state,r.prestate_state,r.prestate_sha256,r.prestate_json,j.status,j.exit_code '.$cohort."
        JOIN westy_diag_sessions s ON s.tenant_id=i.tenant_id AND s.id=i.session_id AND s.agent_id=i.agent_id
        JOIN westy_repair_attempts r ON r.tenant_id=i.tenant_id AND r.workflow_id=s.workflow_key
        JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=i.agent_id AND ar.alert_id=i.alert_id
        JOIN repair_executions ex ON ex.tenant_id=i.tenant_id AND ex.agent_id=i.agent_id AND ex.session_id=s.id AND ex.job_id=ar.job_id AND ex.owner_kind='automation'
        JOIN jobs j ON j.id=ex.job_id AND j.agent_id=ex.agent_id".$window,$args);
    foreach($attempts as $row){
        $available[$row['id']]=true;
        if ($row['state']!=='failed' || $row['prestate_state']!=='captured' || !isset($recipes[$row['rule_key']],$row['prestate_json'],$row['prestate_sha256'])
            || !in_array($row['status'],['done','error'],true) || (string)$row['exit_code']!=='1') continue;
        $recipe=$recipes[$row['rule_key']];
        $parsed=westy_repair_prestate_parse($recipe,$row['rule_key'],'MP-PRESTATE-V1 '.$row['prestate_json']);
        if ($parsed['state']!=='captured' || !hash_equals($parsed['sha256'],$row['prestate_sha256'])) continue;
        $v=$parsed['values'];$reason=null;
        if (($v['action']??null)==='none' && in_array($v['reason']??null,['below_threshold','not_main_cause','not_workstation','service_unavailable'],true))
            $reason=$v['reason'];
        if (mp_catalog_restart_service_name($recipe['catalog_key'])!==null && isset($v['start_type']) && $v['start_type']!=='Automatic') $reason='nonautomatic';
        if (mp_catalog_data_drive_letter($recipe['catalog_key'])!==null && westy_repair_data_drive_failure_note($row['rule_key'],$row,$row['status'],$row['exit_code'])!=='')
            $reason=$v['workstation']?'below_threshold':'not_workstation';
        if ($reason!==null) $add($items[$row['id']][0],'recipe_no_action.'.$reason);
    }
    foreach($available as $id=>$_)$add($items[$id][0],'recipe_available');
    $unknown=tenant_query($pdo,'SELECT i.id,p.terminal_review_json '.$cohort."
        JOIN westy_diag_sessions s ON s.tenant_id=i.tenant_id AND s.id=i.session_id AND s.agent_id=i.agent_id
        JOIN westy_diag_probes p ON p.session_id=s.id
        JOIN repair_executions ex ON ex.tenant_id=i.tenant_id AND ex.agent_id=i.agent_id AND ex.session_id=s.id AND ex.job_id=p.job_id
            AND ex.owner_kind='westy' AND ex.subject_id=p.id AND ex.delivered_at IS NOT NULL AND ex.refused_at IS NULL
        JOIN jobs j ON j.id=ex.job_id AND j.agent_id=i.agent_id AND j.status='expired' AND j.exit_code IS NULL AND j.picked_at IS NOT NULL".$window,$args);
    foreach($unknown as $row)$add($items[$row['id']][0],'probe_unknown.'.(westy_adaptive_saved_stage($row)['name']??'unstaged'));
    $audit=$pdo->prepare("SELECT agent_id,action,detail FROM audit_log WHERE tenant_id=? AND created_at>=?
        AND action IN ('westy_repair','westy_queue_tick_error','westy_install_deferred')");
    $audit->execute($args);
    foreach($audit as $row){
        if ($row['action']==='westy_install_deferred') {
            if (preg_match('/\Asession=([1-9][0-9]*) reason=outside_window\z/',$row['detail'],$m)
                && isset($sessions[$m[1]]) && $sessions[$m[1]][1]===(int)$row['agent_id']) {
                $add($sessions[$m[1]][0],'install_deferred.outside_window');
                unset($sessions[$m[1]]);
            }
        } elseif ($row['action']==='westy_queue_tick_error') {
            if (!preg_match('/\Aitem=(\d+) class=(\S+)\z/D',$row['detail'],$m) || !isset($items[$m[1]]) || $items[$m[1]][1]!== (int)$row['agent_id']) continue;
            $class=in_array($m[2],['RuntimeException','PDOException','Error','TypeError','LogicException','WestyQueueRefused','DesktopRefused','JsonException'],true)?$m[2]:'other';
            $add($items[$m[1]][0],'tick_error.'.$class);
        } elseif (preg_match('/\Aworkflow=([0-9a-f-]{36}) alert=(\d+)(?: run=\d+)?(?: rollback_job_id=\d+)? event=refused reason=(\S+)\z/D',$row['detail'],$m)
            && isset($workflows[$m[1]]) && $workflows[$m[1]][1]===(int)$row['agent_id'] && $workflows[$m[1]][2]===(int)$m[2]) {
            $reason=in_array($m[3],['approval_blocked','stale','missing_reference','storage_unavailable','malformed','safety_blocked','westy_only','skipped','internal_error'],true)?$m[3]:'other';
            $add($workflows[$m[1]][0],'recipe_refused.'.$reason);
        }
    }
    ksort($report);
    foreach($report as &$counts)ksort($counts);
    return $report;
}
