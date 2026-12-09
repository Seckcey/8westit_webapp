<?php
/** An explicit device cleanup Stop, never a consequence of a hardware finding. Default: Allow. */
declare(strict_types=1);
const MP_CLEANUP_CATALOG_KEYS=['maint_clear_temp','maint_empty_recycle_bin','maint_reset_wu_cache','maint_component_cleanup','fix_component_cleanup_low_disk','fix_compact_os','maint_clear_browser_caches','maint_milepost_disposable_staging_cleanup',
    'maint_recycle_cleanup_d','maint_recycle_cleanup_e','maint_recycle_cleanup_f','maint_recycle_cleanup_g','maint_recycle_cleanup_h'];
// Historical identity for Stop only. A catalog update can replace the saved body while an
// older job still exists. Native receipts can retain any of the three textarea line endings.
const MP_CLEANUP_PRE_S12_TEMP_HASHES = [
    'lf'=>'4f5215dac4bf8b3e04403d4d84a672855d23b8c06665fb6efee03a06c012eda5',
    'crlf'=>'b0eb7af5fb1ea46036071e46248ee5fba9f31a57c7999d70b95c6d77c41fd757',
    'cr'=>'018ecedb6d49f700027d3dfe4a9721c6f8c67c1b5cb5cb484f59cafbfd976591',
];
const MP_CLEANUP_PRE_DISK_TEMP_HASHES = [
    'lf'=>'0476e4d4d39b82d8da31a511476cc0e30e46d121638d2dbaae15089b86f9066f',
    'crlf'=>'f31d5ad7705a4924d5ad0b0368babcd254695b1c417e5d98e0ec9186f1b5cd4f',
    'cr'=>'24845b24e3a635284b5fb074667a99e776d204f8ebe3ef25b2d7881e9cdea037',
];
function mp_cleanup_storage(PDO $pdo): bool
{
    return (bool)($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='westy_device_cleanup_stops'")
        :$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='westy_device_cleanup_stops'"))->fetchColumn();
}
function mp_cleanup_stop_row(PDO $pdo,int $agentId): ?array
{
    if(!mp_cleanup_storage($pdo))return null;
    $suffix=$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $row=tenant_query($pdo,'SELECT s.*,a.agent_uid AS current_agent_uid FROM westy_device_cleanup_stops s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=?
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE s.tenant_id=? AND a.id=? AND a.is_archived=0 AND s.client_id=a.client_id AND s.customer_id=c.suite_customer_id'.$suffix,[tenant_require(),tenant_require(),tenant_require(),$agentId])->fetch(PDO::FETCH_ASSOC)?:null;
    if(!$row||!hash_equals($row['agent_identity_sha256'],hash('sha256',$row['current_agent_uid'])))return null;
    unset($row['current_agent_uid']);return $row;
}
function mp_cleanup_stopped(PDO $pdo,int $agentId): bool
{ $row=mp_cleanup_stop_row($pdo,$agentId);return $row&&(int)$row['stopped']===1; }
function mp_cleanup_catalog_stopped(PDO $pdo,int $agentId,array $script): bool
{ return in_array($script['catalog_key']??null,MP_CLEANUP_CATALOG_KEYS,true)&&mp_cleanup_stopped($pdo,$agentId); }
function mp_cleanup_payload_stopped(PDO $pdo,int $agentId,string $payload): bool
{
    if(!mp_cleanup_stopped($pdo,$agentId))return false;
    require_once __DIR__.'/script_catalog.php';
    // Classification alone treats ordinary textarea newline encodings as equivalent.
    // The original payload, signed hashes, approvals and job history are never rewritten.
    $normalized=str_replace(["\r\n","\r"],"\n",$payload);
    $hash=hash('sha256',$normalized);
    if(in_array($hash,[MP_CLEANUP_PRE_S12_TEMP_HASHES['lf'],MP_CLEANUP_PRE_DISK_TEMP_HASHES['lf']],true))return true;
    foreach(mp_builtin_script_catalog() as $script)if(in_array($script['key'],MP_CLEANUP_CATALOG_KEYS,true)
        &&hash_equals(hash('sha256',str_replace(["\r\n","\r"],"\n",$script['body'])),hash('sha256',$normalized)))return true;
    // Retained old imported catalog versions remain known cleanup after a later library revision.
    $placeholders=implode(',',array_fill(0,count(MP_CLEANUP_CATALOG_KEYS),'?'));
    return tenant_query($pdo,"SELECT id FROM scripts WHERE tenant_id=? AND HEX(REPLACE(REPLACE(body,?,?),?,?))=HEX(?) AND catalog_key IN ($placeholders) LIMIT 1",
        [tenant_require(),"\r\n","\n","\r","\n",$normalized,...MP_CLEANUP_CATALOG_KEYS])->fetchColumn()!==false;
}

/** Native tasks retain the original command digest separately from their opaque wire JSON. */
function mp_cleanup_script_hash_stopped(PDO $pdo,int $agentId,string $sha): bool
{
    if(preg_match('/^[a-f0-9]{64}$/D',$sha)!==1||!mp_cleanup_stopped($pdo,$agentId))return false;
    if(in_array($sha,MP_CLEANUP_PRE_S12_TEMP_HASHES,true)||in_array($sha,MP_CLEANUP_PRE_DISK_TEMP_HASHES,true))return true;
    require_once __DIR__.'/script_catalog.php';
    $matches=static function(string $body)use($sha):bool{
        $lf=str_replace(["\r\n","\r"],"\n",$body);
        foreach([$body,$lf,str_replace("\n","\r\n",$lf),str_replace("\n","\r",$lf)] as $wire)if(hash_equals(hash('sha256',$wire),$sha))return true;
        return false;
    };
    foreach(mp_builtin_script_catalog() as $script)if(in_array($script['key'],MP_CLEANUP_CATALOG_KEYS,true)&&$matches($script['body']))return true;
    $placeholders=implode(',',array_fill(0,count(MP_CLEANUP_CATALOG_KEYS),'?'));
    $q=tenant_query($pdo,"SELECT body FROM scripts WHERE tenant_id=? AND catalog_key IN ($placeholders)",[tenant_require(),...MP_CLEANUP_CATALOG_KEYS]);
    while($body=$q->fetchColumn())if($matches($body))return true;
    return false;
}

function mp_cleanup_save_stop(PDO $pdo,int $agentId,int $uid,bool $stopped,int $expected,string $reason,string $authority): void
{
    require_once __DIR__.'/westy_hardware.php';
    if(!mp_hw_text($reason,1000)||!mp_hw_text($authority,255))throw new InvalidArgumentException('Record the cleanup instruction and its source.');
    mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo)use($agentId,$uid,$stopped,$expected,$reason,$authority):void{
        mp_hw_actor($pdo,$uid);$a=mp_hw_device($pdo,$agentId);
        $old=tenant_query($pdo,'SELECT * FROM westy_device_cleanup_stops WHERE tenant_id=? AND agent_id=?'.mp_hw_lock($pdo),[tenant_require(),$agentId])->fetch(PDO::FETCH_ASSOC)?:null;
        if(($old?(int)$old['revision']:0)!==$expected)throw new RuntimeException('The cleanup instruction changed. Reload before saving.');
        $params=[$a['client_id'],$a['suite_customer_id'],hash('sha256',$a['agent_uid']),$stopped?1:0,$reason,$authority,$uid,gmdate('Y-m-d H:i:s')];
        if($old)tenant_query($pdo,'UPDATE westy_device_cleanup_stops SET client_id=?,customer_id=?,agent_identity_sha256=?,stopped=?,reason=?,authority_ref=?,updated_by=?,updated_at=?,revision=revision+1 WHERE tenant_id=? AND agent_id=?',array_merge($params,[tenant_require(),$agentId]));
        else tenant_query($pdo,'INSERT INTO westy_device_cleanup_stops(client_id,customer_id,agent_identity_sha256,stopped,reason,authority_ref,updated_by,updated_at,tenant_id,agent_id,revision) VALUES(?,?,?,?,?,?,?,?,?,?,1)',array_merge($params,[tenant_require(),$agentId]));
    });
}
