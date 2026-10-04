<?php
/** Bounded automatic intake uses the same durable queue, approvals and Stop controls as staff. */
declare(strict_types=1);

function westy_automatic_rule_supported(string $rule): bool
{
    return in_array($rule,['cpu','mem','av_signature_age_days:Microsoft Defender Antivirus'],true)
        ||preg_match('/^(disk_pct|disk_free_gb):[A-Za-z]:$/D',$rule)===1
        ||preg_match('/^(svc_running|proc_running):[A-Za-z0-9_.-]{1,128}$/D',$rule)===1;
}

/** Caller owns the shared queue mutex. No retries of stopped, deferred or uncertain work. */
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
        AND NOT EXISTS(SELECT 1 FROM westy_alert_queue_items q WHERE q.tenant_id=? AND q.alert_id=al.id)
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
        westy_intake_update($pdo,$state['revision'],$cursor,false);
        if(!$ids)return null;
        $queue=westy_queue_start($pdo,$uid,$ids,westy_workflow_uuid());
        tenant_query($pdo,'INSERT INTO westy_automatic_queue_origins(tenant_id,queue_id,policy_revision,created_at) VALUES(?,?,?,?)',[tenant_require(),$queue['id'],$policy['revision'],gmdate('Y-m-d H:i:s')]);
        westy_queue_event($pdo,$queue,'automatic_started','none',$uid);
        return $queue;
    });
}
