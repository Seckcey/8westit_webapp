<?php
declare(strict_types=1);
require_once __DIR__.'/westy_eval_schema.php';
require_once __DIR__.'/westy_routes.php';
require_once __DIR__.'/capabilities.php';
require_once __DIR__.'/repair_recipes.php';
require_once __DIR__.'/westy_adaptive.php';
require_once __DIR__.'/westy_workflow_policy.php';
require_once __DIR__.'/westy_workflow_continuation.php';

/** Only fixed, operator-facing reason codes are used at the throw sites. */
final class WestyEvalInvalidRecord extends UnexpectedValueException {}

/** Use a dedicated connection. Its read-only and isolation defaults last until disconnect. */
function westy_eval_read_only_begin(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Snapshot already open');
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    try {
        if (!$pdo->beginTransaction() || (int)$pdo->query('SELECT @@session.transaction_read_only')->fetchColumn() !== 1) {
            throw new RuntimeException('Read-only snapshot unavailable');
        }
    } catch (Throwable $e) {
        westy_eval_read_only_end($pdo);
        throw $e;
    }
}

function westy_eval_read_only_end(PDO $pdo): void
{
    if ($pdo->inTransaction() && !$pdo->rollBack()) throw new RuntimeException('Snapshot rollback failed');
}

/** One batch per relation, all in the caller's snapshot. Only scrubbed records leave the tenant. */
function westy_eval_export_tenant(PDO $pdo, int $tenantId, int $days, int $now, string $key): array
{
    if ($tenantId !== tenant_require() || !$pdo->inTransaction() || $days<1 || $days>365) throw new LogicException('Invalid export scope');
    $window=[$tenantId,gmdate('Y-m-d H:i:s',$now-86400*$days),gmdate('Y-m-d H:i:s',$now)];
    $rows=tenant_query($pdo,"SELECT l.id AS alert_id,l.agent_id,a.tenant_id,a.os_name,l.rule_key,l.message,l.severity,l.compare_op,
        l.threshold,l.trigger_value,l.status AS alert_end,l.opened_at,l.resolved_at,
        i.status AS item_status,i.reason AS item_reason,i.started_at,i.finished_at,
        CASE WHEN i.id IS NULL THEN NULL WHEN o.queue_id IS NULL THEN 'staff' ELSE 'automatic' END AS queue_origin,
        w.remote_state,w.qa_state,c.cause_code,r.automation_run_id,r.state AS repair_state,r.reason AS repair_reason,r.rollback_state,
        r.prestate_json,COALESCE(v.trigger_rule_key,i.rule_key,l.rule_key) AS recipe_rule,v.outcome_state AS verify_outcome
        FROM alerts l JOIN agents a ON a.id=l.agent_id AND a.tenant_id=?
        LEFT JOIN westy_alert_queue_items i ON i.tenant_id=a.tenant_id AND i.agent_id=a.id AND i.alert_id=l.id AND i.id=(
            SELECT MAX(q.id) FROM westy_alert_queue_items q WHERE q.tenant_id=a.tenant_id AND q.agent_id=a.id AND q.alert_id=l.id)
        LEFT JOIN westy_automatic_queue_origins o ON o.tenant_id=i.tenant_id AND o.queue_id=i.queue_id
        LEFT JOIN westy_alert_workflows w ON w.tenant_id=a.tenant_id AND w.alert_id=l.id AND w.agent_id=a.id
        LEFT JOIN westy_repair_attempts r ON r.tenant_id=w.tenant_id AND r.workflow_id=w.id AND r.automation_run_id=(
            SELECT recent.automation_run_id FROM westy_repair_attempts recent WHERE recent.tenant_id=w.tenant_id AND recent.workflow_id=w.id
            ORDER BY recent.created_at DESC,recent.automation_run_id DESC LIMIT 1)
        LEFT JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=a.id AND ar.alert_id=l.id
        LEFT JOIN automation_run_outcomes v ON v.automation_run_id=ar.id
        LEFT JOIN westy_case_log_entries c ON c.tenant_id=w.tenant_id AND c.case_id=w.id AND c.seq=(
            SELECT COALESCE(MAX(CASE WHEN entry.cause_code<>'unknown' AND entry.cause_code NOT LIKE 'escalation:%' THEN entry.seq END),MAX(entry.seq))
            FROM westy_case_log_entries entry WHERE entry.tenant_id=w.tenant_id AND entry.case_id=w.id)
        WHERE l.opened_at BETWEEN ? AND ? ORDER BY l.id",$window)->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];

    $facts=[];
    foreach ($rows as $row) $facts[$row['alert_id']]=['sessions'=>0,'retries_system'=>0,'probes'=>0,'probes_unknown'=>0,'unknown_stage'=>null,'settled'=>0,'tick_errors'=>0];
    $probes=tenant_query($pdo,"SELECT l.id AS alert_id,s.id AS session_id,p.id AS probe_id,p.terminal_review_json,
        CASE WHEN j.status='expired' AND j.exit_code IS NULL AND j.picked_at IS NOT NULL AND ex.delivered_at IS NOT NULL
            AND ex.refused_at IS NULL THEN 1 ELSE 0 END AS outcome_unknown
        FROM alerts l JOIN agents a ON a.id=l.agent_id AND a.tenant_id=?
        JOIN westy_alert_workflows w ON w.tenant_id=a.tenant_id AND w.alert_id=l.id AND w.agent_id=a.id
        JOIN westy_diag_sessions s ON s.tenant_id=w.tenant_id AND s.workflow_key=w.id AND s.agent_id=a.id
        LEFT JOIN westy_diag_probes p ON p.session_id=s.id
        LEFT JOIN repair_executions ex ON ex.tenant_id=s.tenant_id AND ex.agent_id=a.id AND ex.session_id=s.id
            AND ex.job_id=p.job_id AND ex.owner_kind='westy' AND ex.subject_id=p.id
        LEFT JOIN jobs j ON j.id=ex.job_id AND j.agent_id=a.id
        WHERE l.opened_at BETWEEN ? AND ? ORDER BY l.id,s.id,p.id",$window);
    $lastSession=null;
    foreach ($probes as $row) {
        $id=$row['alert_id'];
        if ($lastSession!==$row['session_id']) ++$facts[$id]['sessions'];
        $lastSession=$row['session_id'];
        if ($row['probe_id']!==null) ++$facts[$id]['probes'];
        if ((int)$row['outcome_unknown']===1) {
            ++$facts[$id]['probes_unknown'];
            $facts[$id]['unknown_stage']=westy_adaptive_saved_stage($row)['name']??'unstaged';
        }
    }
    $settled=tenant_query($pdo,"SELECT l.id AS alert_id,COUNT(DISTINCT ex.generation) AS n FROM alerts l
        JOIN agents a ON a.id=l.agent_id AND a.tenant_id=?
        JOIN westy_alert_workflows w ON w.tenant_id=a.tenant_id AND w.agent_id=a.id AND w.alert_id=l.id
        JOIN westy_diag_sessions s ON s.tenant_id=w.tenant_id AND s.workflow_key=w.id AND s.agent_id=a.id
        JOIN repair_executions ex ON ex.tenant_id=s.tenant_id AND ex.agent_id=a.id AND ex.session_id=s.id
        JOIN audit_log h ON h.tenant_id=ex.tenant_id AND h.agent_id=ex.agent_id AND h.action='repair_auto_settled'
            AND HEX(h.detail) IN (HEX(CONCAT('job=',ex.job_id,' generation=',ex.generation,' sha=',ex.script_sha256,' outcome=ended_unknown basis=reboot_proven')),
                HEX(CONCAT('job=',ex.job_id,' generation=',ex.generation,' sha=',ex.script_sha256,' outcome=ended_unknown basis=read_only_deadline')))
        WHERE l.opened_at BETWEEN ? AND ? GROUP BY l.id",$window);
    foreach ($settled as $row) $facts[$row['alert_id']]['settled']=(int)$row['n'];
    $errors=tenant_query($pdo,"SELECT l.id AS alert_id,COUNT(h.id) AS n FROM alerts l
        JOIN agents a ON a.id=l.agent_id AND a.tenant_id=?
        JOIN westy_alert_queue_items i ON i.tenant_id=a.tenant_id AND i.agent_id=a.id AND i.alert_id=l.id
        JOIN audit_log h ON h.tenant_id=i.tenant_id AND h.agent_id=i.agent_id AND h.action='westy_queue_tick_error'
            AND h.detail LIKE CONCAT('item=',i.id,' class=%')
        WHERE l.opened_at BETWEEN ? AND ? GROUP BY l.id",$window);
    foreach ($errors as $row) $facts[$row['alert_id']]['tick_errors']=(int)$row['n'];

    // An activation spends the retry, including when the first grant reply was lost.
    $archive=tenant_query($pdo,"SELECT l.id AS alert_id,w.id AS workflow_id,h.action,h.detail FROM alerts l
        JOIN agents a ON a.id=l.agent_id AND a.tenant_id=?
        JOIN westy_alert_workflows w ON w.tenant_id=a.tenant_id AND w.agent_id=a.id AND w.alert_id=l.id
        JOIN audit_log h ON h.tenant_id=w.tenant_id AND h.agent_id=w.agent_id AND SUBSTR(h.detail,4,36)=w.id
            AND h.action IN ('westy_continue_record','westy_continue_data') AND h.detail LIKE 'v1|%|%|activated|%'
        WHERE l.opened_at BETWEEN ? AND ? ORDER BY h.id",$window);
    $groups=[];
    foreach ($archive as $row) {
        $parts=explode('|',$row['detail'],5);
        if (count($parts)!==5 || $parts[1]!==$row['workflow_id'] || !westy_workflow_uuid_valid($parts[2])) throw new WestyEvalInvalidRecord('invalid_activation_ledger');
        $groupKey=$row['workflow_id'].'|'.$parts[2];
        $groups[$groupKey]??=['alert'=>$row['alert_id'],'workflow'=>$row['workflow_id'],'key'=>$parts[2]];
        $groups[$groupKey][$row['action']][]=$row['detail'];
    }
    foreach ($groups as $parts) {
        if (count($parts['westy_continue_record']??[])!==1) throw new WestyEvalInvalidRecord('invalid_activation_ledger');
        try {
            $data=westy_continuation_unpack($parts['workflow'],$parts['key'],'activated',$parts['westy_continue_record'][0],$parts['westy_continue_data']??[]);
        } catch (RuntimeException|JsonException $e) { throw new WestyEvalInvalidRecord('invalid_activation_ledger',0,$e); }
        if (($data['retry_source']??null)==='system') ++$facts[$parts['alert']]['retries_system'];
    }
    $records=[];
    foreach ($rows as $row) $records[]=westy_eval_record($row+$facts[$row['alert_id']],$key,$now);
    return $records;
}

function westy_eval_record(array $row, string $key, int $now): array
{
    $schema=westy_eval_schema();
    $enum=static function(string $field,mixed $value) use ($schema): ?string {
        return in_array($value,$schema[$field],true) ? $value : 'other';
    };
    $time=static fn($value): int => westy_workflow_utc($value)??throw new WestyEvalInvalidRecord('invalid_cohort_time');
    $num=static fn($value): ?float => $value===null ? null : (is_numeric($value) ? (float)$value : throw new WestyEvalInvalidRecord('invalid_measurement'));
    $opened=$time($row['opened_at']);
    $end=$row['resolved_at']===null ? $now : $time($row['resolved_at']);
    if ($end<$opened) throw new WestyEvalInvalidRecord('invalid_alert_duration');
    $recipe=$row['automation_run_id']===null ? null : (westy_repair_recipe($row['recipe_rule'])['catalog_key']??'other');
    $prestate=[];
    if ($row['prestate_json']!==null) {
        $prestate=json_decode($row['prestate_json'],true,32);
        if (!is_array($prestate)) throw new WestyEvalInvalidRecord('invalid_prestate');
    }
    $cause=$row['cause_code'];
    if ($cause!==null) $cause=westy_repair_recipe($cause)['cause_code']??$cause;
    $platform=mp_platform_from_os_name((string)$row['os_name']);
    $rule=$row['rule_key'];
    $itemMinutes=null;
    if ($row['started_at']!==null) {
        $seconds=($row['finished_at']===null ? $now : $time($row['finished_at']))-$time($row['started_at']);
        if ($seconds<0) throw new WestyEvalInvalidRecord('invalid_item_duration');
        $itemMinutes=intdiv($seconds,60);
    }
    return [
        'v'=>1,'tenant'=>1, // Replaced with the keyed ordinal after collecting all tenants.
        'case'=>westy_eval_id($key,(int)$row['tenant_id'],'case',$row['alert_id']),
        'device'=>westy_eval_id($key,(int)$row['tenant_id'],'device',$row['agent_id']),
        'family'=>westy_eval_family($rule),'instance_class'=>westy_eval_instance_class($rule),'signal_class'=>westy_eval_signal_class($rule,$row['message']),
        'severity'=>$enum('severity',$row['severity']),'compare_op'=>$enum('compare_op',$row['compare_op']),
        'threshold'=>$num($row['threshold']),'trigger_value'=>$num($row['trigger_value']),'alert_end'=>$enum('alert_end',$row['alert_end']),
        'open_minutes'=>intdiv($end-$opened,60),'opened_day'=>intdiv($now-$opened,86400),'platform'=>$platform,
        'device_class'=>westy_eval_device_class((string)$row['os_name']),'win_major'=>$platform==='windows'?westy_eval_win_major($row['os_name']):null,
        'route'=>westy_route_mode($rule,$platform)??'none','item_status'=>$enum('item_status',$row['item_status']),
        'item_reason'=>$enum('item_reason',$row['item_reason']),'queue_origin'=>$row['queue_origin'],'item_minutes'=>$itemMinutes,
        'remote_state'=>$enum('remote_state',$row['remote_state']),'qa_state'=>$enum('qa_state',$row['qa_state']),
        'sessions'=>$row['sessions'],'retries_system'=>$row['retries_system'],'cause_code'=>$enum('cause_code',$cause),'recipe_key'=>$recipe,
        'repair_state'=>$enum('repair_state',$row['repair_state']),'repair_reason'=>$enum('repair_reason',$row['repair_reason']),
        'rollback_state'=>$enum('rollback_state',$row['rollback_state']),...westy_eval_prestate($recipe??'',$prestate),
        'verify_outcome'=>$enum('verify_outcome',$row['verify_outcome']),'probes'=>$row['probes'],'probes_unknown'=>$row['probes_unknown'],
        'unknown_stage'=>$enum('unknown_stage',$row['unknown_stage']),'settled'=>$row['settled'],'tick_errors'=>$row['tick_errors'],
    ];
}
