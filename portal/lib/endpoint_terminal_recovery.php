<?php
/** Recovery reads evidence; it never re-dispatches an action or grants execution. */
declare(strict_types=1);

function endpoint_terminal_recovery_owner(array $row, array $scope, array $binding): bool
{
    return (int)$row['tenant_id'] === (int)$binding['tenant_id']
        && (int)$row['client_id'] === (int)$binding['client_id']
        && $row['subject'] === $scope['subject'] && $row['job_id'] === null
        && in_array($row['origin_channel'], ['portal', 'companion'], true)
        && desktop_actor_matches(json_decode($row['actor_scope_json'], true, 16, JSON_THROW_ON_ERROR), $scope);
}

function endpoint_terminal_recovery_valid(mixed $value): bool
{
    return is_array($value) && endpoint_terminal_keys($value, ['state','method','observed_at'])
        && in_array($value['state'], ['lease_released','unavailable'], true)
        && in_array($value['method'], ['final_receipt','released_runtime_lease','no_local_evidence'], true)
        && is_int($value['observed_at']) && $value['observed_at'] > 0
        && (($value['state'] === 'unavailable') === ($value['method'] === 'no_local_evidence'));
}

/** Bounded evidence for the independent reviewer; no command or output is retained here. */
function endpoint_terminal_recovery_evidence(PDO $pdo, int $agent): array
{
    $rows = tenant_query($pdo, "SELECT action_id,effect,script_sha256,state,terminal_json FROM endpoint_shell_actions
        WHERE tenant_id=? AND agent_id=? AND state='unknown' ORDER BY created_at DESC LIMIT 20", [tenant_require(),$agent])->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static function(array $row): array {
        $meta = $row['terminal_json'] === null ? [] : endpoint_terminal_metadata($row);
        return ['outcome'=>'unknown','effect'=>$row['effect'],'command_sha256'=>$row['script_sha256'],
            'execution_state'=>$meta['recovery']['state'] ?? 'unresolved'];
    }, $rows);
}

/** Read/cancel past tasks by server-owned identity, after current actor/device checks. */
function endpoint_terminal_recovery_service(PDO $pdo, array $scope, array $binding, string $operation, array $input): array
{
    $keys = $operation === 'terminal_tasks' ? ['device_reference'] : ['device_reference','action_id'];
    if (!desktop_keys($input,$keys) || !is_string($input['device_reference'])
        || ($operation !== 'terminal_tasks' && !desktop_id($input['action_id']))) throw new DesktopRefused('invalid_request',400);
    return desktop_transaction($pdo, static function() use ($pdo,$scope,$binding,$operation,$input): array {
        $agent = mp_co_agent($pdo,$binding+$scope,$input['device_reference'],mp_cp_config(cfg('customer_portal',[]))['secret']);
        desktop_agent($pdo,$binding['tenant_id'],(int)$agent['id']);
        $values=[$binding['tenant_id'],$binding['client_id'],$agent['id'],$scope['subject']];
        if ($operation !== 'terminal_tasks') $values[]=$input['action_id'];
        $rows=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND client_id=? AND agent_id=? AND subject=?
            AND terminal_json IS NOT NULL AND job_id IS NULL'.($operation==='terminal_tasks'?'':' AND action_id=?')
            .' ORDER BY created_at DESC,action_id DESC LIMIT 20 FOR UPDATE',$values)->fetchAll(PDO::FETCH_ASSOC);
        $items=[];
        foreach ($rows as $row) {
            if (!endpoint_terminal_recovery_owner($row,$scope,$binding)) continue;
            $row=endpoint_shell_expire($pdo,$row);
            if ($operation==='terminal_task_cancel' && in_array($row['state'],['queued','claimed','running'],true))
                $row=endpoint_shell_terminate($pdo,$row,$row['state']==='running'?'unknown':'cancelled','terminal_recovery_stop');
            $items[]=endpoint_terminal_receipt($row);
        }
        if ($operation!=='terminal_tasks' && $items===[]) throw new DesktopRefused('action_unavailable',404);
        $preference=['execution_guard'=>endpoint_execution_guard_allows($pdo,$binding+$scope)?'allow':'deny'];
        return ($operation==='terminal_tasks' ? ['tasks'=>$items,'limit'=>20] : $items[0])+$preference;
    });
}

/** Only a ready native peer can prove its own exact action no longer owns a runtime.
 * A new pairing may return old evidence only for the same authenticated actor.
 */
function endpoint_terminal_recovery_candidate(PDO $pdo, array $agent, ?array $session, string $context): ?array
{
    $scope=$session===null?null:json_decode($session['actor_scope_json'],true,16,JSON_THROW_ON_ERROR);
    $values=[$agent['tenant_id'],$agent['id'],$agent['client_id']];
    if($scope!==null)$values[]=$scope['subject'];$values[]=$context;
    $rows=tenant_query($pdo,"SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND client_id=?".($scope===null?'':' AND subject=?')."
        AND job_id IS NULL AND terminal_json IS NOT NULL AND state IN ('unknown','running','claimed')
        AND (state='unknown' OR expires_at<=UTC_TIMESTAMP()) AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.execution_context'))=?
        ORDER BY COALESCE(JSON_EXTRACT(terminal_json,'$.recovery.observed_at'),0),created_at LIMIT 20 FOR UPDATE",
        $values)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if ($session!==null&&!endpoint_terminal_recovery_owner($row,$scope,$session)) continue;
        $row=endpoint_shell_expire($pdo,$row);$meta=endpoint_terminal_metadata($row);
        if ($row['state']!=='unknown' || ($meta['recovery']['state']??null)==='lease_released'
            || ($meta['recovery']['observed_at']??0)>time()-60) continue;
        return ['action_id'=>$row['action_id'],'fingerprint'=>$meta['fingerprint'],
            'session_id'=>$row['session_id'],'execution_context'=>$context];
    }
    return null;
}

function endpoint_terminal_recovery_record(PDO $pdo, array $row, array $input): array
{
    if (!desktop_keys($input,['action_id','fingerprint','lease_released','method','progress']) || !is_bool($input['lease_released'])
        || !in_array($input['method'],['final_receipt','released_runtime_lease','no_local_evidence'],true)
        || ($input['lease_released'] === ($input['method']==='no_local_evidence'))
        || ($input['progress']!==null && !is_array($input['progress']))) throw new DesktopRefused('invalid_result',400);
    if ($row['state']!=='unknown' || $row['job_id']!==null) return ['ok'=>true,'state'=>$row['state']];
    $meta=endpoint_terminal_metadata($row);
    if (($meta['recovery']['state']??null)==='lease_released' && !$input['lease_released']) return ['ok'=>true,'state'=>$row['state']];
    if ($input['progress']!==null) {
        $progress=endpoint_terminal_progress($input['progress']);
        if ($progress['state']==='running' || !$input['lease_released'] || $input['method']!=='final_receipt') throw new DesktopRefused('invalid_result',400);
        // Never replace a recorded result with different bytes. A durable final
        // result can fill a lost receipt, but cannot manufacture a successful rerun.
        endpoint_terminal_exchange($pdo,$row,$progress);
        $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=? FOR UPDATE',[$row['tenant_id'],$row['action_id']])->fetch(PDO::FETCH_ASSOC);
        $meta=endpoint_terminal_metadata($row);
    }
    $meta['recovery']=['state'=>$input['lease_released']?'lease_released':'unavailable','method'=>$input['method'],'observed_at'=>time()];
    tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_json=? WHERE tenant_id=? AND action_id=?',
        [json_encode($meta,JSON_THROW_ON_ERROR),$row['tenant_id'],$row['action_id']]);
    endpoint_shell_event($pdo,$row,'terminal_reconciled',['execution_state'=>$meta['recovery']['state'],'method'=>$input['method'],'outcome'=>$row['state']]);
    return ['ok'=>true,'state'=>$row['state']];
}
