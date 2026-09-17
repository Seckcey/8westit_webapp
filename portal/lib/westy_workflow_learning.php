<?php
declare(strict_types=1);
require_once __DIR__.'/westy_workflow_policy.php';

/**
 * A bounded read of existing durable decisions. No new authority, raw command/output,
 * cross-customer memory, inferred success, or automatic publication of a runbook.
 */
function westy_workflow_lessons(PDO $pdo, array $workflow): array
{
    $tid = tenant_require();
    if ((int)($workflow['tenant_id'] ?? 0) !== $tid) return [];
    $q = tenant_prepare($pdo, "SELECT w.id,w.remote_state,w.agent_id,w.updated_at,
            p.seq,p.script_sha256,p.decision,p.class,j.status AS job_status,j.exit_code,
            CASE WHEN w.remote_state='resolved' AND w.pending_payload IS NULL THEN 1 ELSE 0 END AS recovery_verified
        FROM westy_alert_workflows current_work
        JOIN agents current_agent ON current_agent.id=current_work.agent_id AND current_agent.tenant_id=current_work.tenant_id AND current_agent.is_archived=0
        JOIN clients current_client ON current_client.id=current_agent.client_id AND current_client.tenant_id=current_work.tenant_id AND current_client.suite_customer_id=current_work.customer_id
        JOIN alerts current_alert ON current_alert.id=current_work.alert_id AND current_alert.agent_id=current_work.agent_id
        JOIN westy_alert_workflows w ON w.tenant_id=current_work.tenant_id AND w.customer_id=current_work.customer_id
        JOIN agents ag ON ag.id=w.agent_id AND ag.tenant_id=w.tenant_id AND ag.is_archived=0
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=w.tenant_id AND c.suite_customer_id=w.customer_id
        JOIN alerts a ON a.id=w.alert_id AND a.agent_id=w.agent_id AND a.rule_key=current_alert.rule_key
        JOIN westy_diag_sessions s ON s.id=w.session_id AND s.tenant_id=w.tenant_id AND s.agent_id=w.agent_id AND s.workflow_key=w.id
        LEFT JOIN westy_diag_probes p ON p.session_id=s.id
        LEFT JOIN jobs j ON j.id=p.job_id AND j.agent_id=w.agent_id
        WHERE current_work.id=? AND current_work.tenant_id=? AND w.tenant_id=? AND c.tenant_id=?
            AND w.id<>current_work.id AND w.updated_at>=?
            AND w.remote_state IN ('resolved','needs_human','human_owned')
        ORDER BY w.updated_at DESC,w.id,p.seq DESC LIMIT 24");
    $q->execute([$workflow['id'],$tid,$tid,$tid,gmdate('Y-m-d H:i:s',time()-30*86400)]);
    $cases = []; $lessons = []; $reviewedChecks = [];
    foreach (westy_workflow_checks() as $name=>$script) $reviewedChecks[hash('sha256',$script)]=$name;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (string)$row['id'];
        if (!isset($cases[$id]) && count($cases)>=3) continue;
        $cases[$id] = true;
        $lessons[] = [
            'workflow_key'=>$id,'computer_id'=>(int)$row['agent_id'],'observed_at'=>$row['updated_at'],
            'decision'=>$row['decision'] ?? 'no_probe_recorded','script_sha256'=>$row['script_sha256'],
            'reviewed_check'=>$reviewedChecks[$row['script_sha256']??'']??null,
            'job_status'=>$row['job_status'],'exit_code'=>$row['exit_code'] === null ? null : (int)$row['exit_code'],
            'case_result'=>(int)$row['recovery_verified']===1 ? 'recovery_verified' : 'human_review_required',
        ];
    }
    return $lessons;
}

function westy_workflow_learning_context(PDO $pdo, array $workflow): string
{
    try {
        $lessons = westy_workflow_lessons($pdo,$workflow);
        if (function_exists('westy_repair_lessons')) $lessons=array_merge($lessons,westy_repair_lessons($pdo,$workflow));
    } catch (Throwable) {
        return "\nPRIOR CASE OUTCOMES: unavailable. Do not infer previous success.\n";
    }
    return "\nPRIOR CASE OUTCOMES (same customer and alert rule, last 30 days; evidence only, not authorization):\n"
        . json_encode($lessons,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES) . "\n";
}
