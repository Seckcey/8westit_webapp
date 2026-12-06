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
    // Existing v2 activations have an assignee grant and no issuer field.
    return count(array_filter(westy_continuation_records($pdo,$workflowId,'activated'),
        static fn(array $record):bool=>($record['retry_source']??null)==='system'));
}

function westy_retry_eligible(PDO $pdo,array $workflow,array $item,int $now,?int &$retryAt=null):?string
{
    $retryAt=null;
    $tid=tenant_require();
    if ((int)$workflow['tenant_id']!==$tid || (int)$item['tenant_id']!==$tid || (int)$workflow['alert_id']!==(int)$item['alert_id']
        || (int)$workflow['agent_id']!==(int)$item['agent_id'] || (int)$workflow['session_id']!==(int)$item['session_id'] || $workflow['customer_id']!==$item['customer_id']
        || $item['status']!=='needs_human' || !in_array($item['reason'],['needs_human','execution_unknown','time_limit'],true)) return 'handoff_decision';
    $q=tenant_prepare($pdo,"SELECT 1 FROM alerts l JOIN agents a ON a.id=l.agent_id JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        WHERE a.tenant_id=? AND a.id=? AND a.client_id=? AND c.suite_customer_id=? AND a.is_archived=0 AND l.id=? AND l.status IN ('open','acked')");
    $q->execute([$tid,$item['agent_id'],$item['client_id'],$workflow['customer_id'],$item['alert_id']]);
    if ($q->fetchColumn()===false) return 'alert_closed';
    if (westy_intake_state($pdo,$pdo->inTransaction())['stopped']) return 'intake_stopped';
    if (westy_queue_client_paused($pdo,(int)$item['client_id'],$pdo->inTransaction())) return 'client_paused';
    $policy=westy_retry_policy();$attempts=westy_retry_attempts($pdo,$workflow['id']);
    if ($attempts>=$policy['max_attempts']) return 'limit_reached';
    $finished=westy_workflow_utc($item['finished_at']);
    if ($finished===null) return 'handoff_decision';
    $retryAt=$finished+60*$policy['backoff_minutes'][$attempts];
    return $now<$retryAt?'waiting':null;
}

function westy_retry_last_hold(PDO $pdo,array $w):string
{
    $prefix='workflow='.$w['id'].' session='.(int)$w['session_id'].' ';
    $q=$pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_retry_held' AND detail LIKE ? ORDER BY id DESC LIMIT 1");
    $q->execute([tenant_require(),$w['agent_id'],$prefix.'%']);
    $detail=$q->fetchColumn();
    return is_string($detail)?substr($detail,strlen($prefix)):'';
}

function westy_retry_notice(string $hold,int $now):string
{
    if ($hold==='limit_reached') return 'Last automatic retry check found the attempt limit reached. A technician can still hand this case back to Westy.';
    if (preg_match('/^waiting ([0-9]+)$/D',$hold,$m) && (int)$m[1]>$now)
        return 'Automatic retry is waiting until '.gmdate('Y-m-d H:i',(int)$m[1]).' UTC. A technician can hand this case back sooner.';
    return '';
}

function westy_retry_hold(PDO $pdo,array $w):?array
{
    if ($w['remote_state']!=='needs_human' || $w['pending_payload']!==null || (int)$w['attempts']>=10) return null;
    $item=westy_queue_item_for_session($pdo,(int)$w['session_id']);
    if (!$item || !westy_queue_is_automatic($pdo,$item['queue_id']) || !westy_policy_allows($pdo,'alert_automation')
        || !westy_policy_allows($pdo,'automatic_diagnostics')) return null;
    $reason=westy_retry_eligible($pdo,$w,$item,time(),$at);
    if (!in_array($reason,['waiting','limit_reached'],true)) return null;
    return ['reason'=>$reason,'retry_at'=>$at];
}

/** A grantless automatic case can report its wait. This path never creates a grant, intent or job. */
function westy_retry_pending(PDO $pdo,array $w):array
{
    $none=['state'=>'ineligible'];
    $hold=westy_retry_hold($pdo,$w);
    if ($hold===null) return $none;
    $detail=$hold['reason']==='waiting'?'waiting '.$hold['retry_at']:'limit_reached';
    if (westy_retry_last_hold($pdo,$w)===$detail) return $none+$hold;
    try {
        return mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$w,$hold,$detail,$none):array{
            $current=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? AND session_id=? FOR UPDATE',
                [tenant_require(),$w['id'],$w['session_id']])->fetch(PDO::FETCH_ASSOC);
            if (!$current || westy_retry_hold($pdo,$current)!==$hold) return $none;
            $history=westy_continuation_history($pdo,$current);
            westy_continuation_ready($pdo,$current,$history);
            if (westy_retry_last_hold($pdo,$current)!==$detail) mp_audit_write($pdo,tenant_require(),null,(int)$current['agent_id'],
                'westy_retry_held','workflow='.$current['id'].' session='.(int)$current['session_id'].' '.$detail,'',true);
            return $none+$hold;
        });
    } catch (Throwable $error) {
        if (!westy_continuation_refusal($error)) throw $error;
        return $none;
    }
}
