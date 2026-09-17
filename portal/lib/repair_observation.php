<?php
declare(strict_types=1);
require_once __DIR__.'/repair_execution.php';

/** Called by real alert evaluation, never by an AI report or a worker's wall clock. */
function repair_observation_record(PDO $pdo, int $agentId, string $rule, string $level, ?float $value, string $at): void
{
    if ($rule!=='svc_running:Spooler' || !repair_execution_required($pdo)) return;
    $rows=tenant_query($pdo,"SELECT r.generation FROM repair_executions r
        JOIN automation_runs ar ON ar.job_id=r.job_id AND ar.agent_id=r.agent_id
        JOIN westy_repair_attempts wr ON wr.automation_run_id=ar.id AND wr.tenant_id=r.tenant_id
        JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
        WHERE r.tenant_id=? AND r.agent_id=? AND wr.tenant_id=? AND wr.state IN ('dispatched','observing','verified')
          AND wr.created_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY AND j.status='done' AND j.exit_code=0 AND j.finished_at<?",
        [tenant_require(),$agentId,tenant_require(),$at])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $generation) {
        // Conflicting duplicate measurements become unhealthy; no later write can erase a breach.
        $q=$pdo->prepare('INSERT INTO repair_observations (generation,observed_at,healthy) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE healthy=LEAST(healthy,VALUES(healthy))');
        $q->execute([$generation,$at,$level==='none' && $value===1.0 ? 1 : 0]);
    }
}

/** Derive a continuous suffix from persisted telemetry, rejecting gaps and duplicate timestamps. */
function repair_observation_window(array $samples, int $now): array
{
    $since=null; $last=null; $breach=false;
    foreach ($samples as $s) {
        $at=strtotime((string)$s['observed_at'].' UTC');
        if ($at===false || $at>$now || $last!==null && $at<=$last) return ['since'=>null,'last'=>null,'breach'=>true];
        if ((int)$s['healthy']!==1) { $since=null; $breach=true; }
        else {
            if ($last===null || $at-$last>120) $since=null;
            $since??=$at;
        }
        $last=$at;
    }
    if ($last===null || $now-$last>120) $since=null;
    return ['since'=>$since,'last'=>$last,'breach'=>$breach];
}
