<?php
/** Synthetic future customer SYSTEM binding; original service/actor checks are real. */
declare(strict_types=1);
$deliveryCustomer=static function()use($p,$terminalInput,$shellSvc,$review):array{
    $input=$terminalInput('system');$prepared=$shellSvc('terminal_queue',$input);$review($input);
    $id=bin2hex(random_bytes(16));
    $row=desktop_transaction($p,static function()use($p,$prepared,$id):array{
        $agent=desktop_agent($p,1,1);
        $q=$p->prepare('SELECT * FROM endpoint_shell_actions WHERE action_id=? FOR UPDATE');$q->execute([$prepared['action_id']]);$row=$q->fetch();
        $meta=endpoint_terminal_metadata($row);$envelope=desktop_transient_read_envelope($row['payload_id']);
        $meta['delivery']=['version'=>1,'id_sha256'=>endpoint_terminal_delivery_hash($agent,$id),
            'expires_at'=>min($envelope['expires'],strtotime($row['expires_at'].' UTC'))];
        $p->prepare("UPDATE endpoint_shell_actions SET state='claimed',claimed_at=UTC_TIMESTAMP(),terminal_json=? WHERE action_id=?")
            ->execute([json_encode($meta),$row['action_id']]);
        return array_replace($row,['terminal_json'=>json_encode($meta)]);
    });
    return [$input,$row,['action_id'=>$row['action_id'],'fingerprint'=>endpoint_terminal_metadata($row)['fingerprint'],'delivery_id'=>$id],
        ['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false,'recovery_version'=>1,'delivery_version'=>1,'delivery_id'=>$id,'delivery_attempt'=>2]];
};
[$deliveryInput,$deliveryRecord,$deliveryIdentity,$deliveryPoll]=$deliveryCustomer();
$deliveryGrant=$system('terminal_poll',$deliveryPoll);
dx_check(isset($deliveryGrant['terminal'])&&$deliveryGrant['delivery']['delivery_id']===$deliveryIdentity['delivery_id'],'retained customer SYSTEM grant uses its authenticated device delivery binding');
dx_check(dx_denied(fn()=>$shellNative('terminal_poll',$deliveryPoll)),'customer user-context peer cannot adopt a SYSTEM delivery');
dx_check($system('terminal_start',$deliveryIdentity+['approved'=>false])['state']==='running','retained customer SYSTEM grant starts with current original authority');
dx_check(!is_file(desktop_transient_directory().'/'.$deliveryRecord['payload_id']),'customer SYSTEM committed start also retires retained content');
$shellSvc('terminal_cancel',$terminalIdentity($deliveryInput));
$deliveryOriginal=array_diff_key($deliveryIdentity,['delivery_id'=>true]);
$system('terminal_recovery',$deliveryOriginal+['lease_released'=>true,'method'=>'released_runtime_lease','progress'=>null]);
$deliveryProgress=$deliveryOriginal+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>0,'stdout'=>'synthetic recovered customer result','stderr'=>'','duration_ms'=>1,'truncated'=>false];
$deliveryRecovered=$system('terminal_recovery',$deliveryOriginal+['lease_released'=>true,'method'=>'final_receipt','progress'=>$deliveryProgress]);
dx_check($deliveryRecovered['state']==='completed','evidence-only recovery settles a future bound record without delivery identity or execution');

[$deliveryInput,$deliveryRecord,$deliveryIdentity,$deliveryPoll]=$deliveryCustomer();
$deliveryPrefs=$shellSvc('terminal_preferences',[]);$deliveryRestrictions=$deliveryPrefs['restrictions'];$deliveryRestrictions['system']=false;
$shellSvc('terminal_preferences',['revision'=>$deliveryPrefs['revision'],'restrictions'=>$deliveryRestrictions]);
dx_check(!isset($system('terminal_poll',$deliveryPoll)['terminal']),'retained customer grant rechecks current personal SYSTEM restriction');
$deliveryPrefs=$shellSvc('terminal_preferences',[]);$deliveryRestrictions['system']=true;
$shellSvc('terminal_preferences',['revision'=>$deliveryPrefs['revision'],'restrictions'=>$deliveryRestrictions]);

[$deliveryInput,$deliveryRecord,$deliveryIdentity,$deliveryPoll]=$deliveryCustomer();
$deliverySession=$p->prepare('SELECT expires_at FROM desktop_interactive_sessions WHERE session_id=?');$deliverySession->execute([$deliveryRecord['session_id']]);$deliverySessionExpiry=$deliverySession->fetchColumn();
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL 1 SECOND WHERE session_id=?')->execute([$deliveryRecord['session_id']]);
try{dx_check(!isset($system('terminal_poll',$deliveryPoll)['terminal']),'retained customer grant cannot outlive the current connection duration');}
finally{$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=? WHERE session_id=?')->execute([$deliverySessionExpiry,$deliveryRecord['session_id']]);}

// Actual allocation for customer-originated SYSTEM work keeps the original
// service actor, personal restrictions and connection-duration authority.
$GLOBALS['CONFIG']['endpoint_terminal_delivery']=['enabled'=>true,'devices'=>[['tenant_id'=>1,'agent_id'=>1]]];
$deliverySavedGuard=$shellSvc('terminal_preferences',[])['execution_guard'];
$deliverySetGuard=static function(string $guard)use($shellSvc):void{
    $prefs=$shellSvc('terminal_preferences',[]);
    $shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>$prefs['restrictions'],'execution_guard'=>$guard]);
};
try{
    dx_check($shellNative('terminal_delivery_capabilities',['runtime'=>ENDPOINT_TERMINAL_RUNTIME])['state']==='unsupported','customer user-context peer retains the legacy protocol during a SYSTEM pilot');
    $deliveryInput=$terminalInput('system');$deliveryPrepared=$shellSvc('terminal_queue',$deliveryInput);$review($deliveryInput);
    $deliveryPoll=['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false,'recovery_version'=>1,
        'delivery_version'=>1,'delivery_id'=>bin2hex(random_bytes(16)),'delivery_attempt'=>1];
    $allocated=$system('terminal_poll',$deliveryPoll);
    dx_check(isset($allocated['terminal'])&&$allocated['delivery']['action_id']===$deliveryPrepared['action_id'],'actual customer SYSTEM first claim binds its original approved action');
    $independentInput=$terminalInput('system');$deliverySetGuard('deny');
    dx_check(dx_denied(fn()=>$shellSvc('terminal_queue',$independentInput)),'an explicit user Deny still guards independent admission during retained delivery');
    $deliverySetGuard('allow');
    $independentPrepared=$shellSvc('terminal_queue',$independentInput);$review($independentInput);
    $independentPoll=array_replace($deliveryPoll,['delivery_id'=>bin2hex(random_bytes(16))]);
    $independent=$system('terminal_poll',$independentPoll);
    dx_check(isset($independent['terminal'])&&$independent['delivery']['action_id']===$independentPrepared['action_id']
        &&$independentPrepared['action_id']!==$deliveryPrepared['action_id'],'a retained claim does not block independently authorized same-device work under Allow');
    $shellSvc('terminal_cancel',$terminalIdentity($independentInput));
    dx_check(!isset($system('terminal_poll',array_replace($independentPoll,['delivery_attempt'=>2]))['terminal']),'operator cancellation prevents retained redelivery without affecting another owner');
    $GLOBALS['CONFIG']['endpoint_terminal_delivery']['devices']=[];
    dx_check($system('terminal_delivery_capabilities',['runtime'=>ENDPOINT_TERMINAL_RUNTIME])['state']==='unsupported','withdrawing the selected device disables new capability advertisement');
    $retried=$system('terminal_poll',array_replace($deliveryPoll,['delivery_attempt'=>2]));
    dx_check($retried['terminal']===$allocated['terminal']&&$retried['delivery']===$allocated['delivery'],'pilot withdrawal preserves a bound customer attempt and exact grant bytes');
    $deliveryIdentity=['action_id'=>$deliveryPrepared['action_id'],'fingerprint'=>$allocated['terminal']['fingerprint'],'delivery_id'=>$deliveryPoll['delivery_id']];
    dx_check($system('terminal_start',$deliveryIdentity+['approved'=>false])['state']==='running','bound customer attempt starts after pilot withdrawal with original current authority');
    $deliveryProgress=array_diff_key($deliveryIdentity,['delivery_id'=>true])+['state'=>'completed','sequence'=>1,'input_sequence'=>0,
        'exit_code'=>0,'stdout'=>'synthetic allocated customer result','stderr'=>'','duration_ms'=>1,'truncated'=>false];
    dx_check($system('terminal_progress',$deliveryIdentity+['progress'=>$deliveryProgress])['state']==='completed','allocated customer result settles the same action');
    $system('terminal_stop',$deliveryIdentity);
}finally{$deliverySetGuard($deliverySavedGuard);unset($GLOBALS['CONFIG']['endpoint_terminal_delivery']);}
