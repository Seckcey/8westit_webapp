<?php
/** Bounded automatic intake uses the same durable queue, approvals and Stop controls as staff. */
declare(strict_types=1);
require_once __DIR__.'/automation_alert_age.php';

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
function westy_automatic_queue_predecessor(PDO $pdo,array $context,int $userId): int|false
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
    // The staff check honors current native leases without expiring historical rows.
    try{repair_execution_staff_assert_idle($pdo,(int)$agent['id'],$userId);}
    catch(RuntimeException){return false;}
    return (int)$last;
}

/** Caller owns the shared queue mutex. Continuations receive fresh identities;
 * existing sessions, human decisions and actual execution fences are never reset.
 */
function westy_automatic_queue_start(PDO $pdo): ?array
{
    require_once __DIR__.'/ai_staff.php';
    if(!ai_staff_intake_allowed($pdo))return null;
    try{return westy_automatic_queue_start_scoped($pdo);}
    catch(AiStaffRefused $e){return null;}
}

function westy_automatic_queue_start_scoped(PDO $pdo): ?array
{
    require_once __DIR__.'/westy_adaptive.php';
    // The cron normally has this loaded through the driver; intake must not depend on that.
    if(!function_exists('westy_sponsor_active'))require_once __DIR__.'/westy_sponsor.php';
    $policy=westy_policy_read($pdo);
    if($policy===null||!$policy['capabilities']['alert_automation']||!$policy['capabilities']['diagnostics']
        ||!$policy['capabilities']['automatic_diagnostics']||!westy_queue_enabled()||westy_queue_active($pdo))return null;
    $state=westy_intake_state($pdo);
    if($state['stopped'])return null;
    // The resolver owns signed tenant binding and setup state. No legacy global
    // credential fallback may create tickets for an unconfigured external MSP.
    $ai=function_exists('ai_tenant_readiness')?ai_tenant_readiness(tenant_require()):['ready'=>false];
    if(($ai['ready']??false)!==true)return null;
    // Windows PowerShell is the existing command driver. Linux inventory remains
    // readable; this worker must not invent a Linux shell execution capability.
    $candidates=tenant_query($pdo,"SELECT al.id FROM alerts al JOIN agents a ON a.id=al.agent_id
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        WHERE a.tenant_id=? AND c.tenant_id=? AND al.id>? AND a.is_archived=0 AND a.isolated=0
        AND a.os_name LIKE '%Windows%' AND a.last_seen_at>=UTC_TIMESTAMP()-INTERVAL 5 MINUTE
        AND al.status IN ('open','acked') AND c.suite_customer_id IS NOT NULL
        AND al.opened_at>=?
        AND NOT EXISTS(SELECT 1 FROM westy_alert_workflows w WHERE w.tenant_id=? AND w.alert_id=al.id)
        AND NOT EXISTS(SELECT 1 FROM westy_alert_queue_items q WHERE q.tenant_id=? AND q.alert_id=al.id
            AND (q.status<>'deferred' OR q.reason NOT IN ('device_busy','device_offline') OR q.session_id IS NOT NULL))
        ORDER BY al.id LIMIT 50",[tenant_require(),tenant_require(),$state['after_alert_id'],automation_alert_age_cutoff(),tenant_require(),tenant_require()])->fetchAll(PDO::FETCH_COLUMN);
    $ids=[];
    $cursor=0;
    foreach($candidates as $id){
        $cursor=(int)$id;
        $context=westy_queue_alert($pdo,(int)$id);
        if(!$context||!automation_alert_age_eligible($context['alert'])||!westy_adaptive_intake_ready($pdo,$context['agent'])||!westy_automatic_rule_supported((string)$context['alert']['rule_key'])
            ||westy_queue_readiness($pdo,$context,true)!==[])continue;
        $ids[]=(int)$id;if(count($ids)>=20)break;
    }
    // Persist forward progress even when this page has no ready items. At the end
    // wrap once on the next tick, never in an unbounded loop inside a cron run.
    return mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$ids,$cursor,$state,$policy,$ai):?array{
        if(!westy_policy_allows($pdo,'alert_automation')||!westy_policy_allows($pdo,'automatic_diagnostics'))throw new WestyQueueRefused('policy_restricted');
        $fresh=westy_intake_state($pdo,true);
        if($fresh['stopped']||$fresh['revision']!==$state['revision'])throw new WestyQueueRefused('policy_restricted');
        if(westy_policy_read($pdo,true)['revision']!==$policy['revision'])throw new WestyQueueRefused('policy_restricted');
        $currentAI=ai_tenant_readiness(tenant_require());
        if(($currentAI['ready']??false)!==true||$currentAI!==$ai)return null;
        $sponsor=westy_sponsor_active($pdo,true);
        $uid=$sponsor?(int)$sponsor['user_id']:(int)tenant_query($pdo,"SELECT id FROM users WHERE tenant_id=? AND is_active=1 AND role='admin' ORDER BY id LIMIT 1 FOR UPDATE",[tenant_require()])->fetchColumn();
        if($uid<1)return null;
        $mode=$sponsor?'sponsored':'propose';
        $ready=[];$predecessors=[];
        foreach($ids as $id){
            $context=westy_queue_alert($pdo,$id);
            if(!$context||!automation_alert_age_eligible($context['alert'])||!westy_adaptive_intake_ready($pdo,$context['agent'])||westy_queue_readiness($pdo,$context)!==[])continue;
            $previous=westy_automatic_queue_predecessor($pdo,$context,$uid);
            if($previous===false)continue;
            $ready[]=$id;
            if($previous>0)$predecessors[$id]=$previous;
        }
        westy_intake_update($pdo,$state['revision'],$cursor,false);
        if(!$ready){if(!ai_staff_intake_allowed($pdo,true))throw new AiStaffRefused('role_stopped');return null;}
        $start=static function()use($pdo,$uid,$ready,$policy,$mode,$predecessors):array{
        $queue=westy_queue_start($pdo,$uid,$ready,westy_workflow_uuid(),true);
        tenant_query($pdo,'INSERT INTO westy_automatic_queue_origins(tenant_id,queue_id,policy_revision,created_at) VALUES(?,?,?,?)',[tenant_require(),$queue['id'],$policy['revision'],gmdate('Y-m-d H:i:s')]);
        westy_queue_event($pdo,$queue,'automatic_started',$mode,$uid);
        foreach($predecessors as $alertId=>$previous){
            $next=tenant_query($pdo,'SELECT id FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND alert_id=?',
                [tenant_require(),$queue['id'],$alertId])->fetchColumn();
            mp_audit_write($pdo,tenant_require(),$uid,null,'westy_queue_continued',
                'queue='.$queue['id'].' alert='.$alertId.' previous_item='.$previous.' item='.(int)$next,'',true);
        }
        if(ai_staff_current())ai_staff_action($pdo,ai_staff_current(),'recorded','automatic_queue_start',['detail'=>['queue_id'=>$queue['id'],'mode'=>$mode]]);
        // Last locks: all queue/item/user writes precede the member/caps recheck.
        if(!ai_staff_intake_allowed($pdo,true))throw new AiStaffRefused('role_stopped');
        return $queue;
        };
        if(!ai_staff_installed($pdo))return $start();
        $actor=ai_staff_member($pdo,'dispatcher');
        if(!$actor)throw new AiStaffRefused('role_stopped');
        // The queue's owner is the case owner. Who it is on behalf of is read when each row is written.
        $actor['case_owner_user_id']=$uid;
        return ai_staff_scope($pdo,$actor,$start);
    });
}
