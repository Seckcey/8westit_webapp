<?php
/** Real first binding, cold authenticated HTTP and synthetic commands only. */
declare(strict_types=1);
$setDeliveryAllocation=static function(bool $enabled,array $devices=[['tenant_id'=>1,'agent_id'=>3]])use($root):void{
    $GLOBALS['CONFIG']['endpoint_terminal_delivery']=['enabled'=>$enabled,'devices'=>$devices];
    file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
};
$newDeliveryPoll=static fn():array=>$pollInput+['delivery_version'=>1,'delivery_id'=>bin2hex(random_bytes(16)),'delivery_attempt'=>1];
$setDeliveryAllocation(true);
try{
    foreach([[],[['tenant_id'=>1,'agent_id'=>4]],[['tenant_id'=>2,'agent_id'=>3]],[['tenant_id'=>'1','agent_id'=>3]]] as $selection){
        $setDeliveryAllocation(true,$selection);
        check(!endpoint_terminal_delivery_allocation_enabled(['tenant_id'=>1,'id'=>3]),'only an exact typed tenant/device pair selects the new protocol');
        check($http('terminal_delivery_capabilities',['runtime'=>ENDPOINT_TERMINAL_RUNTIME])['body']['state']==='unsupported','out-of-pilot capability selects the ordinary legacy protocol');
    }
    [$row]=$deliveryQueued();$before=$deliverySnapshot($row);
    check($http('terminal_poll',$newDeliveryPoll())['body']['state']==='unsupported'&&$deliverySnapshot($row)===$before,'out-of-pilot first request cannot allocate or consume authorized work');
    check(isset($http('terminal_poll',$pollInput)['body']['terminal']),'out-of-pilot legacy path still receives its authorized work');
    $setDeliveryAllocation(true);
    check(endpoint_terminal_delivery_allocation_enabled(['tenant_id'=>1,'id'=>3]),'selected pair enables allocation in the actual parent helper');
    $capability=$http('terminal_delivery_capabilities',['runtime'=>ENDPOINT_TERMINAL_RUNTIME]);
    check($capability['body']===['ok'=>true,'state'=>'ready','delivery_version'=>1],'explicit activation advertises only typed SYSTEM version one: '.json_encode($capability));
    [$row]=$deliveryQueued();$poll=$newDeliveryPoll();$path=desktop_transient_directory().'/'.$row['payload_id'];$bytes=file_get_contents($path);$envelope=json_decode($bytes,true);
    $first=$http('terminal_poll',$poll);
    check($first['status']===200&&isset($first['body']['terminal']),'real initial request allocates a future retained claim');
    $bound=$deliveryRow($row['action_id']);$meta=endpoint_terminal_metadata($bound);
    check($bound['state']==='claimed'&&$bound['payload_id']===$row['payload_id']&&$bound['terminal_dispatched_at']===null,'first binding claims without dispatching or consuming the payload');
    check($meta['delivery']['expires_at']===min($envelope['expires'],strtotime($row['expires_at'].' UTC'))&&file_get_contents($path)===$bytes,'first binding preserves the original payload deadline and exact bytes');
    check($meta['delivery']['id_sha256']===endpoint_terminal_delivery_hash(['tenant_id'=>1,'client_id'=>1,'id'=>3],$poll['delivery_id']),'first binding hashes the exact tenant/client/device/SYSTEM scope');
    $before=$deliverySnapshot($row);
    foreach([1,2] as $phase){
        $repeat=$http('terminal_poll',array_replace($poll,['delivery_attempt'=>$phase]));
        check($repeat['body']['terminal']===$first['body']['terminal']&&$repeat['body']['delivery']===$first['body']['delivery'],"bound phase $phase returns only the identical original grant");
    }
    check($deliverySnapshot($row)===$before&&(int)$p->query("SELECT COUNT(*) FROM desktop_interactive_events WHERE action_id='".$row['action_id']."' AND event='terminal_claimed'")->fetchColumn()===1,'repeated first/second phases retain one claim and one original job');
    check(!isset($http('terminal_poll',$newDeliveryPoll())['body']['terminal']),'fresh process identity cannot adopt another live delivery');
    $setDeliveryAllocation(false);
    check(isset($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['terminal']),'disabling new allocation preserves the already-bound attempt');
    check($http('terminal_poll',$newDeliveryPoll())['body']['state']==='unsupported','disabled mode refuses another new versioned allocation');
    $identity=['action_id'=>$row['action_id'],'fingerprint'=>$first['body']['terminal']['fingerprint'],'delivery_id'=>$poll['delivery_id']];
    check($http('terminal_start',$identity+['approved'=>false])['body']['state']==='running','in-flight owner can still start after allocation is disabled');
    $setDeliveryAllocation(true);

    // A reply lost before any binding committed has no durable identity tombstone.
    $resetV2();$idlePoll=$newDeliveryPoll();
    check($http('terminal_poll',$idlePoll)['body']['state']==='idle','initial idle response allocates no binding');
    [$row]=$deliveryQueued();$before=$deliverySnapshot($row);
    check($http('terminal_poll',array_replace($idlePoll,['delivery_attempt'=>2]))['body']['state']==='idle'&&$deliverySnapshot($row)===$before,'retry after a lost idle response cannot take newly queued work');
    check(isset($http('terminal_poll',$idlePoll)['body']['terminal']),'deliberately replayed unbound phase one demonstrates the finite identity boundary');

    foreach(['commit','rollback'] as $outcome){
        [$row]=$deliveryQueued();$poll=$newDeliveryPoll();
        $p->beginTransaction();$agent=desktop_agent($p,1,3);
        $original=endpoint_terminal_peer($p,$agent,null,'terminal_poll',$poll);
        check(isset($original['terminal']),'actual phase-one writer prepares one claim inside the device transaction');
        $curl=curl_init('http://'.$address.'/api/endpoint_terminal.php');
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$token],
            CURLOPT_POSTFIELDS=>json_encode(['contract'=>ENDPOINT_TERMINAL_CONTRACT,'operation'=>'terminal_poll','data'=>array_replace($poll,['delivery_attempt'=>2])])]);
        $multi=curl_multi_init();curl_multi_add_handle($multi,$curl);
        try{
            $until=microtime(true)+0.1;
            do{curl_multi_exec($multi,$running);usleep(1000);}while($running&&microtime(true)<$until);
            check($running===1,'phase two waits while the actual first writer holds the device lock');
            if($outcome==='commit')$p->commit();else $p->rollBack();
            do{curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.1);}while($running);
            $response=json_decode(curl_multi_getcontent($curl),true,32,JSON_THROW_ON_ERROR);
            check((int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200,'phase two completes after first writer releases the lock');
            check($outcome==='commit'?($response['terminal']===$original['terminal']):($response['state']==='idle'&&!isset($response['terminal'])),"actual phase-one $outcome cannot cause phase two to allocate different work");
            check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'concurrent writer/retry keeps one original job');
        }finally{
            if($p->inTransaction())$p->rollBack();curl_multi_remove_handle($multi,$curl);curl_close($curl);curl_multi_close($multi);
        }
    }

    [$row]=$deliveryQueued();$poll=$newDeliveryPoll();$before=$deliverySnapshot($row);
    check($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['state']==='idle'&&$deliverySnapshot($row)===$before,'phase two arriving before phase one never allocates');
    check(isset($http('terminal_poll',$poll)['body']['terminal']),'only the later initial request can bind its own grant');
    $p->prepare("UPDATE endpoint_shell_actions SET state='cancelled',finished_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE action_id=?")->execute([$row['action_id']]);
    endpoint_shell_prune($p,1,100);desktop_transient_forget($row['payload_id']);
    check((int)$p->query("SELECT COUNT(*) FROM endpoint_shell_actions WHERE action_id='".$row['action_id']."'")->fetchColumn()===0,'ordinary history prune removes the eligible binding');
    [$nextRow]=$deliveryQueued();$before=$deliverySnapshot($nextRow);
    check($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['state']==='idle'&&$deliverySnapshot($nextRow)===$before,'phase two after actual binding pruning cannot take a new queued action');
    $replayed=$http('terminal_poll',$poll)['body'];
    check(isset($replayed['terminal'])&&$replayed['delivery']['action_id']===$nextRow['action_id']&&$nextRow['action_id']!==$row['action_id'],'deliberately replayed initial ID after pruning may bind a new action; no forever-deduplication claim');

    foreach(['authority','stop','reassigned','expired'] as $change){
        [$row,$queue]=$deliveryQueued();$poll=$newDeliveryPoll();
        if($change==='authority')$p->exec('UPDATE users SET is_active=0 WHERE id=1');
        if($change==='stop')westy_queue_control($p,$queue['id'],1,'admin','stop');
        if($change==='reassigned')$p->exec('UPDATE agents SET client_id=2 WHERE id=3');
        if($change==='expired')$p->exec("UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND");
        check(!isset($http('terminal_poll',$poll)['body']['terminal']),"new first claim honors current $change");
        check(!isset(endpoint_terminal_metadata($deliveryRow($row['action_id']))['delivery']),"$change cannot create a delivery binding");
    }
    [$row]=$deliveryQueued();$legacy=$http('terminal_poll',$pollInput)['body'];
    check(isset($legacy['terminal'])&&!isset($legacy['delivery'])&&!isset(endpoint_terminal_metadata($deliveryRow($row['action_id']))['delivery']),'old native still uses one-shot delivery while versioned allocation is enabled');
    check(!isset($http('terminal_poll',$newDeliveryPoll())['body']['terminal']),'enabled allocator never enrolls a consumed legacy claim');
}finally{
    unset($GLOBALS['CONFIG']['endpoint_terminal_delivery']);
    file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
}
echo "PASS real SYSTEM delivery allocation cases\n";
