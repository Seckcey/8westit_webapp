<?php
/** Bounded expiry of temporary desktop authority, including inactive customers. */
declare(strict_types=1);
require_once __DIR__.'/desktop_sessions.php';

function desktop_prune_tenant(PDO $pdo,int $tenant,int $limit=100):array
{
    if($tenant<1||$limit<1||$limit>100)throw new InvalidArgumentException('cleanup_scope');
    if(tenant_require()!==$tenant)throw new DesktopRefused('tenant_mismatch',403);
    $q=tenant_prepare($pdo,"SELECT session_id,agent_id FROM desktop_interactive_sessions WHERE tenant_id=?
        AND (expires_at<=UTC_TIMESTAMP() OR state IN ('revoked','expired')
        OR (state IN ('active','consent_pending') AND task_expires_at<=UTC_TIMESTAMP()))
        ORDER BY expires_at LIMIT ".$limit);
    $q->execute([$tenant]);$counts=['stopped'=>0,'deleted'=>0];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $candidate){
        $out=desktop_transaction($pdo,static function()use($pdo,$tenant,$candidate):string{
            // Cleanup follows the tenant -> agent -> session -> action lock order.
            // It also runs after deactivation, so these locks grant no runtime authority.
            $agent=$pdo->prepare('SELECT id FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
            $agent->execute([$tenant,$candidate['agent_id']]);$agent->fetchColumn();
            $select=tenant_prepare($pdo,'SELECT * FROM desktop_interactive_sessions WHERE tenant_id=? AND session_id=? FOR UPDATE');
            $select->execute([$tenant,$candidate['session_id']]);$row=$select->fetch(PDO::FETCH_ASSOC);
            if(!$row)return 'unchanged';
            $terminal=in_array($row['state'],['revoked','expired'],true)||strtotime($row['expires_at'].' UTC')<=time();
            $taskExpired=in_array($row['state'],['active','consent_pending'],true)
                &&$row['task_expires_at']!==null&&strtotime($row['task_expires_at'].' UTC')<=time();
            if(!$terminal&&!$taskExpired)return 'unchanged';
            desktop_stop($pdo,$row,$terminal?'session_expired':'task_expired');
            if(!$terminal)return 'stopped';
            // Capability digest, OS identity and copied prompt have no continuing
            // authority after pairing expiry. Content-free receipts are separate.
            tenant_prepare($pdo,'DELETE FROM desktop_interactive_sessions WHERE tenant_id=? AND session_id=?')
                ->execute([$tenant,$row['session_id']]);
            return 'deleted';
        });
        if(isset($counts[$out]))$counts[$out]++;
    }
    return $counts;
}

/** New desktop metadata only: fixed 90 days, no change to legacy audit policy. */
function desktop_prune_metadata(PDO $pdo,int $tenant,int $limit=100):array
{
    if($tenant<1||$limit<1||$limit>100)throw new InvalidArgumentException('cleanup_scope');
    if(tenant_require()!==$tenant)throw new DesktopRefused('tenant_mismatch',403);
    require_once __DIR__.'/endpoint_shell.php';
    endpoint_shell_prune($pdo,$tenant,$limit);
    $cutoff=gmdate('Y-m-d H:i:s',time()-90*86400);
    $actions=tenant_prepare($pdo,"DELETE FROM desktop_interactive_actions WHERE desktop_interactive_actions.tenant_id=?
        AND created_at<=? AND finished_at<=? AND state IN ('executed','refused','unknown','cancelled')
        AND NOT EXISTS (SELECT 1 FROM desktop_interactive_sessions s
            WHERE s.tenant_id=? AND s.session_id=desktop_interactive_actions.session_id)
        ORDER BY finished_at LIMIT ".$limit);
    $actions->execute([$tenant,$cutoff,$cutoff,$tenant]);
    $events=tenant_prepare($pdo,"DELETE FROM desktop_interactive_events WHERE desktop_interactive_events.tenant_id=? AND created_at<=?
        AND NOT EXISTS (SELECT 1 FROM desktop_interactive_sessions s
            WHERE s.tenant_id=? AND s.session_id=desktop_interactive_events.session_id)
        AND NOT EXISTS (SELECT 1 FROM desktop_interactive_actions a
            WHERE a.tenant_id=? AND a.session_id=desktop_interactive_events.session_id AND a.state IN ('queued','claimed'))
        ORDER BY id LIMIT ".$limit);
    $events->execute([$tenant,$cutoff,$tenant,$tenant]);
    return ['actions'=>$actions->rowCount(),'events'=>$events->rowCount()];
}
