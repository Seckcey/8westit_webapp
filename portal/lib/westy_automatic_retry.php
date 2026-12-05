<?php
declare(strict_types=1);

function westy_retry_policy(): array
{
    $config=cfg('westy_queue',[])['retry']??[];
    $lower=static fn($value,int $ceiling):int=>is_int($value)?max(0,min($value,$ceiling)):$ceiling;
    return ['max_attempts'=>$lower($config['max_attempts']??null,2),'backoff_minutes'=>[
        $lower($config['backoff_minutes'][0]??null,360),$lower($config['backoff_minutes'][1]??null,1440)]];
}

function westy_retry_attempts(PDO $pdo,string $workflowId):int
{
    return count(westy_continuation_records($pdo,$workflowId,'activated'));
}

function westy_retry_eligible(PDO $pdo,array $workflow,array $item,int $now):?string
{
    $tid=tenant_require();
    if ((int)$workflow['tenant_id']!==$tid || (int)$item['tenant_id']!==$tid || (int)$workflow['alert_id']!==(int)$item['alert_id']
        || (int)$workflow['agent_id']!==(int)$item['agent_id'] || (int)$workflow['session_id']!==(int)$item['session_id']
        || $item['status']!=='needs_human' || !in_array($item['reason'],['needs_human','execution_unknown','time_limit'],true)) return 'handoff_decision';
    $q=$pdo->prepare("SELECT 1 FROM alerts l JOIN agents a ON a.id=l.agent_id WHERE a.tenant_id=? AND a.id=? AND a.client_id=?
        AND a.is_archived=0 AND l.id=? AND l.status IN ('open','acked')");
    $q->execute([$tid,$item['agent_id'],$item['client_id'],$item['alert_id']]);
    if ($q->fetchColumn()===false) return 'alert_closed';
    if (westy_intake_state($pdo,$pdo->inTransaction())['stopped']) return 'intake_stopped';
    if (westy_queue_client_paused($pdo,(int)$item['client_id'],$pdo->inTransaction())) return 'client_paused';
    $policy=westy_retry_policy();$attempts=westy_retry_attempts($pdo,$workflow['id']);
    if ($attempts>=$policy['max_attempts']) return 'attempt_limit';
    $finished=westy_workflow_utc($item['finished_at']);
    return $finished===null || $now<$finished+60*$policy['backoff_minutes'][$attempts]?'backoff':null;
}
