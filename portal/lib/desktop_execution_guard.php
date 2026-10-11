<?php
/** Native input shares current execution/support restrictions, not SYSTEM authority. */
declare(strict_types=1);
require_once __DIR__.'/repair_execution.php';
require_once __DIR__.'/customer_device_operations.php';
require_once __DIR__.'/customer_device_ownership.php';

function desktop_action_mutates(array $action):bool
{
    if(($action['kind']??null)==='cua')return ($action['method']??null)==='tools/call'
        &&!in_array($action['tool']??null,['list_apps','list_windows','get_window_state','get_browser_state','start_session','end_session'],true);
    // Focus, scroll and the separately origin-checked navigation primitive remain
    // available for reading. Arbitrary keys, typing and clicks may change state.
    return !in_array($action['kind']??null,['focus','scroll','navigate','select'],true);
}

function desktop_execution_clear(PDO $pdo,array $session,array $action,?callable $ownershipSender=null,?string $shellAction=null):void
{
    if(!$pdo->inTransaction()||tenant_require()!==(int)$session['tenant_id'])throw new DesktopRefused('execution_unavailable',409);
    try{repair_execution_assert_idle($pdo,(int)$session['agent_id'],false,$shellAction,null,$session);}
    catch(Throwable){throw new DesktopRefused('execution_busy',409);}
    if(($action['kind']??null)==='launch')desktop_control_launch_authority($pdo,$session,$action['application']??null);
    // Case/diagnostic history is not current input ownership. V2 customer work
    // honors the same explicit Allow/Deny preference as terminal/repair work.
    // This neither changes a case nor replays or resolves an older execution.
    if(desktop_control_v2($session)&&endpoint_execution_guard_allows($pdo,$session))return;
    if(!desktop_action_mutates($action))return;
    $queue=westy_queue_active($pdo);
    if($queue){
        $q=tenant_query($pdo,"SELECT id FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND agent_id=? AND status='active' LIMIT 1 FOR UPDATE",
            [tenant_require(),$queue['id'],$session['agent_id']]);
        if($q->fetchColumn()!==false)throw new DesktopRefused('support_busy',409);
    }
    $q=tenant_query($pdo,"SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND agent_id=? AND status IN ('active','awaiting_approval') LIMIT 1 FOR UPDATE",
        [tenant_require(),$session['agent_id']]);
    if($q->fetchColumn()!==false)throw new DesktopRefused('support_busy',409);
    $scope=json_decode($session['actor_scope_json'],true,16,JSON_THROW_ON_ERROR);
    $q=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND agent_id=? ORDER BY id LIMIT 51 FOR UPDATE',
        [tenant_require(),$session['agent_id']]);
    $history=$q->fetchAll(PDO::FETCH_ASSOC);$ownership=[];
    if(count($history)>50)throw new DesktopRefused('support_status_unavailable',409);
    foreach($history as $workflow){
        if(mp_co_workflow_retired($pdo,$workflow))continue;
        $s=tenant_query($pdo,'SELECT status,closed_at,workflow_key,agent_id FROM westy_diag_sessions WHERE tenant_id=? AND id=? FOR UPDATE',
            [tenant_require(),$workflow['session_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$s||!in_array($s['status'],['done','aborted','error'],true)||$s['closed_at']===null
            ||$s['workflow_key']!==$workflow['id']||(int)$s['agent_id']!==(int)$session['agent_id']
            ||$workflow['pending_payload']!==null||$workflow['remote_state']==='unclaimed'
            ||$workflow['tenant_slug']!==$scope['provider_slug']||$workflow['customer_id']!==$scope['customer_id']
            ||(int)$workflow['ticket_id']<1||(int)$workflow['remote_version']<1)throw new DesktopRefused('support_busy',409);
        $ownership[]=$workflow;
    }
    try{mp_co_ownership_clear($ownership,$ownershipSender);}
    catch(CustomerPortalRefused $error){throw new DesktopRefused($error->reason,409);}
}
