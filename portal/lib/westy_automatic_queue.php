<?php
/** Bounded automatic intake uses the same durable queue, approvals and Stop controls as staff. */
declare(strict_types=1);

function westy_automatic_rule_supported(string $rule): bool
{
    return in_array($rule,['cpu','mem','av_signature_age_days:Microsoft Defender Antivirus'],true)
        ||preg_match('/^(disk_pct|disk_free_gb):[A-Za-z]:$/D',$rule)===1
        ||preg_match('/^(svc_running|proc_running):[A-Za-z0-9_.-]{1,128}$/D',$rule)===1;
}

/** 0 is a new alert; a positive id is an untouched, never-started predecessor.
 * false leaves manual, stopped, historical, reassigned or uncertain work alone.
 * The caller holds the tenant transaction as well as the shared queue mutex.
 */
function westy_automatic_queue_predecessor(PDO $pdo,array $context): int|false
{
    if(!$pdo->inTransaction())throw new LogicException('Continuation requires the intake transaction');
    $tenant=tenant_require();$alert=$context['alert'];$agent=$context['agent'];
    if(tenant_query($pdo,'SELECT id FROM westy_alert_workflows WHERE tenant_id=? AND alert_id=? LIMIT 1 FOR UPDATE',
        [$tenant,$alert['id']])->fetchColumn()!==false)return false;
    $last=tenant_query($pdo,'SELECT id FROM westy_alert_queue_items WHERE tenant_id=? AND alert_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE',
        [$tenant,$alert['id']])->fetchColumn();
    if($last===false)return 0;
    // Every previous item must have stopped before creating a session. Looking
    // only at the latest row could hide a prior human decision or execution.
    $blocked=tenant_query($pdo,"SELECT i.id FROM westy_alert_queue_items i
        JOIN westy_alert_queues q ON q.id=i.queue_id AND q.tenant_id=i.tenant_id
        LEFT JOIN westy_automatic_queue_origins o ON o.queue_id=q.id AND o.tenant_id=q.tenant_id
        WHERE i.tenant_id=? AND i.alert_id=? AND (i.status<>'deferred'
            OR i.reason NOT IN ('device_busy','device_offline') OR i.session_id IS NOT NULL
            OR i.started_at IS NOT NULL OR i.finished_at IS NULL OR q.status<>'completed'
            OR q.reason<>'complete' OR q.active_tenant IS NOT NULL OR o.queue_id IS NULL
            OR i.agent_id<>? OR i.client_id<>? OR NOT(i.customer_id<=>?) OR i.rule_key<>?)
        LIMIT 1 FOR UPDATE",[$tenant,$alert['id'],$agent['id'],$agent['client_id'],$alert['suite_customer_id'],$alert['rule_key']])->fetchColumn();
    if($blocked!==false)return false;
    // Leave active native ownership to its existing lifecycle; intake must not
    // expire it. Historical UNKNOWN rows follow the existing caller-specific
    // staff ownership check below, not a new blanket history restriction.
    if(endpoint_shell_installed($pdo)&&tenant_query($pdo,"SELECT action_id FROM endpoint_shell_actions
        WHERE tenant_id=? AND agent_id=? AND state IN ('queued','claimed','running') LIMIT 1 FOR UPDATE",
        [$tenant,$agent['id']])->fetchColumn()!==false)return false;
    try{repair_execution_assert_idle($pdo,(int)$agent['id'],false);}
    catch(RuntimeException){return false;}
    return (int)$last;
}

/** Caller owns the shared queue mutex. Continuations receive fresh identities;
 * existing sessions, human decisions and actual execution fences are never reset.
 */
function westy_automatic_queue_start(PDO $pdo): ?array
{
    $policy=westy_policy_read($pdo);
    if($policy===null||!$policy['capabilities']['alert_automation']||!$policy['capabilities']['diagnostics']
        ||!$policy['capabilities']['automatic_diagnostics']||!westy_queue_enabled()||westy_queue_active($pdo))return null;
    $state=westy_intake_state($pdo);
    if($state['stopped'])return null;
    // The resolver owns signed tenant binding and setup state. No legacy global
    // credential fallback may create tickets for an unconfigured external MSP.
    $ai=function_exists('ai_tenant_readiness')?ai_tenant_readiness(tenant_require()):['ready'=>false];
    if(($ai['ready']??false)!==true)return null;
    $actors=tenant_query($pdo,"SELECT id,westy_permission FROM users WHERE tenant_id=? AND is_active=1 AND role IN ('admin','tech') ORDER BY CASE WHEN role='admin' THEN 0 ELSE 1 END,id LIMIT 50",[tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    $uid=null;
    foreach($actors as $actor)if(in_array(westy_policy_user_level($pdo,(int)$actor['id'],$actor['westy_permission']),['auto','yolo'],true)){$uid=(int)$actor['id'];break;}
    if($uid===null)return null;
    // Windows PowerShell is the existing command driver. Linux inventory remains
    // readable; this worker must not invent a Linux shell execution capability.
    $candidates=tenant_query($pdo,"SELECT al.id FROM alerts al JOIN agents a ON a.id=al.agent_id
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        WHERE a.tenant_id=? AND c.tenant_id=? AND al.id>? AND a.is_archived=0 AND a.isolated=0
        AND a.os_name LIKE '%Windows%' AND a.last_seen_at>=UTC_TIMESTAMP()-INTERVAL 5 MINUTE
        AND al.status IN ('open','acked') AND c.suite_customer_id IS NOT NULL
        AND NOT EXISTS(SELECT 1 FROM westy_alert_workflows w WHERE w.tenant_id=? AND w.alert_id=al.id)
        AND NOT EXISTS(SELECT 1 FROM westy_alert_queue_items q WHERE q.tenant_id=? AND q.alert_id=al.id
            AND (q.status<>'deferred' OR q.reason NOT IN ('device_busy','device_offline') OR q.session_id IS NOT NULL))
        ORDER BY al.id LIMIT 50",[tenant_require(),tenant_require(),$state['after_alert_id'],tenant_require(),tenant_require()])->fetchAll(PDO::FETCH_COLUMN);
    $ids=[];
    $cursor=0;
    foreach($candidates as $id){
        $cursor=(int)$id;
        $context=westy_queue_alert($pdo,(int)$id);
        if(!$context||!westy_automatic_rule_supported((string)$context['alert']['rule_key'])
            ||westy_queue_readiness($pdo,$context,true)!==[])continue;
        $ids[]=(int)$id;if(count($ids)>=20)break;
    }
    // Persist forward progress even when this page has no ready items. At the end
    // wrap once on the next tick, never in an unbounded loop inside a cron run.
    return mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$uid,$ids,$cursor,$state,$policy,$ai):?array{
        if(!westy_policy_allows($pdo,'alert_automation')||!westy_policy_allows($pdo,'automatic_diagnostics'))throw new WestyQueueRefused('policy_restricted');
        $fresh=westy_intake_state($pdo,true);
        if($fresh['stopped']||$fresh['revision']!==$state['revision'])throw new WestyQueueRefused('policy_restricted');
        if(westy_policy_read($pdo,true)['revision']!==$policy['revision'])throw new WestyQueueRefused('policy_restricted');
        $currentAI=ai_tenant_readiness(tenant_require());
        if(($currentAI['ready']??false)!==true||$currentAI!==$ai)return null;
        $ready=[];$predecessors=[];
        foreach($ids as $id){
            $context=westy_queue_alert($pdo,$id);
            if(!$context||westy_queue_readiness($pdo,$context)!==[])continue;
            $previous=westy_automatic_queue_predecessor($pdo,$context);
            if($previous===false)continue;
            $ready[]=$id;
            if($previous>0)$predecessors[$id]=$previous;
        }
        westy_intake_update($pdo,$state['revision'],$cursor,false);
        if(!$ready)return null;
        $queue=westy_queue_start($pdo,$uid,$ready,westy_workflow_uuid());
        tenant_query($pdo,'INSERT INTO westy_automatic_queue_origins(tenant_id,queue_id,policy_revision,created_at) VALUES(?,?,?,?)',[tenant_require(),$queue['id'],$policy['revision'],gmdate('Y-m-d H:i:s')]);
        westy_queue_event($pdo,$queue,'automatic_started','none',$uid);
        foreach($predecessors as $alertId=>$previous){
            $next=tenant_query($pdo,'SELECT id FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND alert_id=?',
                [tenant_require(),$queue['id'],$alertId])->fetchColumn();
            mp_audit_write($pdo,tenant_require(),$uid,null,'westy_queue_continued',
                'queue='.$queue['id'].' alert='.$alertId.' previous_item='.$previous.' item='.(int)$next,'',true);
        }
        return $queue;
    });
}
