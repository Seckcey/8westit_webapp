<?php
/** Explicit root-operated hold seed; no target, artifact, job, or global-policy mutation. */
declare(strict_types=1);
function aup_seed_hold(PDO $p, int $tenantId, int $agentId, string $hostname, string $revision, string $reason, bool $apply): array
{
    if ($tenantId < 1 || $agentId < 1 || $hostname === '' || !ctype_digit($revision)
        || $reason === '' || mb_strlen($reason) > 255 || preg_match('/[\x00-\x1f\x7f]/u', $reason)) throw new RuntimeException('Seed identity invalid.');
    return mp_active_tenant_write($p, $tenantId, static function(PDO $pdo) use($tenantId,$agentId,$hostname,$revision,$reason,$apply):array {
        $q=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 FOR UPDATE');
        $q->execute([$tenantId,$agentId]);$a=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($a)||!hash_equals((string)$a['hostname'],$hostname))throw new RuntimeException('Seed device identity changed.');
        $state=agent_update_policy_state($a);
        if(!$state['available'])throw new RuntimeException('Policy schema unavailable.');
        if($state['held'])return ['held'=>true,'changed'=>false,'tenant_id'=>$tenantId,'agent_id'=>$agentId];
        if($state['revision']!==$revision)throw new RuntimeException('Seed policy revision changed.');
        if($apply){
            $pdo->prepare('UPDATE agents SET update_held=1,update_hold_reason=?,update_policy_revision=update_policy_revision+1,update_policy_changed_at=NOW() WHERE tenant_id=? AND id=?')
                ->execute([$reason,$tenantId,$agentId]);
            mp_audit_write($pdo,$tenantId,null,$agentId,'agent_update_hold_seed','revision='.((int)$revision+1).' explicit_owner_exception=1',null,true);
        }
        return ['held'=>$apply,'changed'=>$apply,'tenant_id'=>$tenantId,'agent_id'=>$agentId];
    });
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()!==0){fwrite(STDERR,"Root CLI required.\n");exit(1);}
    try{
        $args=getopt('',['portal-root:','expect-config-sha256:','tenant-id:','agent-id:','hostname:','revision:','reason:','apply']);
        $root=rtrim((string)($args['portal-root']??''),'/');$pin=(string)($args['expect-config-sha256']??'');
        if(!preg_match('/^[a-f0-9]{64}$/D',$pin)||!is_file($root.'/config/config.php')||!hash_equals($pin,hash_file('sha256',$root.'/config/config.php')))throw new RuntimeException('Configuration identity refused.');
        require_once $root.'/lib/update_policy.php';
        $au=cfg('agent_update',[]);
        if(!empty($au['enabled'])&&($au['fleet_wide']??true)===true)throw new RuntimeException('Pause automatic rollout before seeding exceptions.');
        $result=aup_seed_hold(db(),(int)($args['tenant-id']??0),(int)($args['agent-id']??0),(string)($args['hostname']??''),(string)($args['revision']??''),(string)($args['reason']??''),array_key_exists('apply',$args));
        echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),"\n";
    }catch(Throwable$e){fwrite(STDERR,"Hold seed refused; verify identity, paused policy and revision.\n");exit(1);}
}
