<?php
/** Included with the authenticated HTTP/real MySQL fixture already running.
 * Synthetic retained records must work even when new allocation is inactive. */
declare(strict_types=1);

$deliveryQueued=static function()use($p,$root,$resetV2,$propose):array{
    file_put_contents($root.'/http-workflow.json','{"state":"working"}');
    $resetV2();
    $p->exec("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE action IN ('ai_generate','ai_analyze','assistant_chat','assistant_diag')");
    $queue=queue_start_one();
    // S0: only an exact server catalog check is dispatched without an approval.
    $propose(westy_workflow_checks()['storage']);westy_queue_tick($p);
    $row=$p->query('SELECT * FROM endpoint_shell_actions ORDER BY created_at DESC LIMIT 1')->fetch();
    check(is_array($row)&&$row['state']==='queued','delivery fixture uses the real queue and original job');
    return [$row,$queue];
};
$deliveryBind=static function(array $row,string $id)use($p):array{
    $agent=desktop_agent($p,1,3);$meta=endpoint_terminal_metadata($row);
    $envelope=desktop_transient_read_envelope($row['payload_id']);
    $meta['delivery']=['version'=>1,'id_sha256'=>endpoint_terminal_delivery_hash($agent,$id),
        'expires_at'=>min($envelope['expires'],strtotime($row['expires_at'].' UTC'))];
    $p->prepare("UPDATE endpoint_shell_actions SET state='claimed',claimed_at=UTC_TIMESTAMP(),terminal_json=? WHERE action_id=?")
        ->execute([json_encode($meta,JSON_THROW_ON_ERROR),$row['action_id']]);
    endpoint_shell_event($p,$row,'terminal_claimed',['fingerprint'=>$meta['fingerprint'],'execution_context'=>'system']);
    return $p->query("SELECT * FROM endpoint_shell_actions WHERE action_id='".$row['action_id']."'")->fetch();
};
$deliveryFixture=static function()use($p,$deliveryQueued,$deliveryBind,$pollInput):array{
    [$row,$queue]=$deliveryQueued();$id=bin2hex(random_bytes(16));
    $row=desktop_transaction($p,static fn():array=>$deliveryBind($row,$id));
    $meta=endpoint_terminal_metadata($row);
    return [$row,$queue,$pollInput+['delivery_version'=>1,'delivery_id'=>$id,'delivery_attempt'=>1],
        ['action_id'=>$row['action_id'],'fingerprint'=>$meta['fingerprint'],'delivery_id'=>$id]];
};
$deliveryRow=static fn(string $id):array=>$p->query("SELECT * FROM endpoint_shell_actions WHERE action_id='$id'")->fetch();
$deliverySnapshot=static fn(array $row):array=>[$deliveryRow($row['action_id']),
    $p->query('SELECT * FROM jobs WHERE id='.(int)$row['job_id'])->fetch(),
    $p->query('SELECT * FROM repair_executions WHERE job_id='.(int)$row['job_id'])->fetch()];

[$row]=$deliveryQueued();$unbound=$pollInput+['delivery_version'=>1,'delivery_id'=>bin2hex(random_bytes(16)),'delivery_attempt'=>1];
$GLOBALS['CONFIG']['endpoint_terminal_delivery']=['enabled'=>false];
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
check(!endpoint_terminal_delivery_allocation_enabled($p,['tenant_id'=>1,'id'=>3]),'delivery allocation remains inactive without explicit activation');
check($http('terminal_delivery_capabilities',['runtime'=>ENDPOINT_TERMINAL_RUNTIME])['body']['state']==='unsupported','capability probe cannot activate inactive allocator');
$before=$deliverySnapshot($row);
check($http('terminal_poll',$unbound)['body']['state']==='unsupported','unbound initial request cannot allocate on inactive allocator');
check($http('terminal_poll',array_replace($unbound,['delivery_attempt'=>2]))['body']['state']==='idle','unbound phase two cannot allocate');
check($deliverySnapshot($row)===$before,'inactive protocol leaves original queued action and job unchanged');
unset($GLOBALS['CONFIG']['endpoint_terminal_delivery']);
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
$legacy=$http('terminal_poll',$pollInput)['body'];
check(isset($legacy['terminal'])&&!isset($legacy['delivery']),'legacy poll keeps its original wire contract');
check(!is_file(desktop_transient_directory().'/'.$row['payload_id'])&&!isset($http('terminal_poll',$pollInput)['body']['terminal']),'legacy claim still consumes once and cannot redeliver');

[$row,$queue,$poll,$identity]=$deliveryFixture();$path=desktop_transient_directory().'/'.$row['payload_id'];
$bytes=file_get_contents($path);$mtime=filemtime($path);$before=$deliverySnapshot($row);
$first=$http('terminal_poll',$poll);usleep(2000);
$second=$http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]));
check($first['status']===200&&isset($first['body']['terminal'])&&$second['status']===200,'both requests can read a previously bound claim');
check($first['body']['terminal']===$second['body']['terminal']&&count($first['body']['terminal'])===5,'retained grant preserves the exact five-field frame');
check($first['body']['delivery']===$second['body']['delivery']&&$second['body']['delivery']===['version'=>1,'delivery_id'=>$identity['delivery_id']]+$identity,'grant echoes the exact delivery/action/fingerprint binding');
check($second['body']['server_unix_ms']>$first['body']['server_unix_ms'],'each retained response has a fresh server clock');
check(file_get_contents($path)===$bytes&&filemtime($path)===$mtime&&$deliverySnapshot($row)===$before,'redelivery changes no payload bytes, TTL, mtime, action, job or lease');
check((int)$p->query("SELECT COUNT(*) FROM desktop_interactive_events WHERE action_id='".$row['action_id']."' AND event='terminal_claimed'")->fetchColumn()===1,'repeated retained reads do not create another claim event');
check(!isset($system(1,'terminal_poll',$poll)['terminal']),'another authenticated device cannot take the binding');
check($http('terminal_poll',array_replace($poll,['delivery_id'=>str_repeat('a',32)]))['body']['state']==='unsupported','another delivery identity cannot adopt the claim');
foreach([['delivery_version'=>2],['delivery_attempt'=>3],['delivery_id'=>'invalid']] as $bad)
    check($http('terminal_poll',array_replace($poll,$bad))['status']===400,'invalid delivery request is refused');
$missing=$poll;unset($missing['delivery_attempt']);
check($http('terminal_poll',$missing)['status']===400,'partial delivery request is refused');
check(denied(static function()use($p,$poll):void{
    desktop_transaction($p,static fn()=>endpoint_terminal_peer($p,desktop_agent($p,1,3),['session_id'=>str_repeat('b',32)],'terminal_poll',$poll));
}),'user-context peer cannot opt into SYSTEM delivery');
foreach([null,str_repeat('b',32)] as $wrong){
    $bad=$identity;unset($bad['delivery_id']);if($wrong!==null)$bad['delivery_id']=$wrong;
    check($http('terminal_start',$bad+['approved'=>false])['status']===403,'start requires the bound delivery owner');
    check($http('terminal_stop',$bad)['status']===403,'stop requires the bound delivery owner');
}
check($deliverySnapshot($row)===$before,'losing start and Stop requests leave the original owner untouched');
// Start checks the retained owner and the live workflow proof before checking the HTTP budget.
touch($root.'/http-start-late');
try{
    $late=$http('terminal_start',$identity+['approved'=>false]);
    check($late['status']===409&&($late['body']['reason']??null)==='terminal_start_late'&&$deliverySnapshot($row)===$before,
        'a verified retained HTTP start at 3000 ms rolls back the original grant (HTTP '.$late['status'].', '.($late['body']['reason']??$late['body']['state']??'no response').')');
}finally{unlink($root.'/http-start-late');}
$reply=$http('terminal_start',$identity+['approved'=>false]);
check($reply['status']===200&&$reply['body']['state']==='running'&&$reply['body']['delivery']===['version'=>1,'delivery_id'=>$identity['delivery_id']]+$identity,'authenticated start returns one matching binding acknowledgment');
$started=$deliveryRow($row['action_id']);
$startedMeta=endpoint_terminal_metadata($started);$boundWorkflow=westy_workflow_for_session($p,(int)$row['staff_session_id']);
check(!isset(endpoint_terminal_metadata($row)['ownership'])&&$boundWorkflow!==null&&$startedMeta['start_ms']===125
    &&($startedMeta['ownership']['workflow_id']??null)===$boundWorkflow['id']
    &&$startedMeta['ownership']['remote_version']===(int)$boundWorkflow['remote_version'],'a retained claim without saved ownership acquires its own verified workflow/version inside the HTTP start budget');
clearstatcache(true,$path); // The authenticated HTTP worker deleted the file.
check($started['payload_id']===null&&$started['terminal_dispatched_at']!==null&&!is_file($path),'committed start clears SQL reference and retires volatile bytes');
check($p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.(int)$row['job_id'])->fetchColumn()!==null,'start delivers only the original job');
check($http('terminal_start',$identity+['approved'=>false])['status']!==200,'duplicate retained start never returns a second acknowledgment');
check(!isset($http('terminal_poll',$poll)['body']['terminal']),'running action is never granted again');
$progress=array_diff_key($identity,['delivery_id'=>true])+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>0,'stdout'=>'synthetic retained result','stderr'=>'','duration_ms'=>10,'truncated'=>false];
$reply=$http('terminal_progress',$identity+['progress'=>$progress]);
check($reply['status']===200&&$reply['body']['state']==='completed'&&$reply['body']['delivery']===['version'=>1,'delivery_id'=>$identity['delivery_id']]+$identity,'bound progress settles the original action');
$completed=$deliverySnapshot($row);$http('terminal_stop',$identity);
check($deliverySnapshot($row)===$completed,'cleanup Stop does not rewrite a completed result');

foreach(['missing','pruned','expired'] as $loss){
    [$row,$queue,$poll,$identity]=$deliveryFixture();$path=desktop_transient_directory().'/'.$row['payload_id'];
    $before=$deliverySnapshot($row);
    if($loss==='missing')unlink($path);
    if($loss==='pruned'){touch($path,time()-31);desktop_transient_prune();}
    if($loss==='expired'){
        $meta=endpoint_terminal_metadata($row);$meta['delivery']['expires_at']=time()-1;
        $p->prepare('UPDATE endpoint_shell_actions SET terminal_json=? WHERE action_id=?')->execute([json_encode($meta),$row['action_id']]);
        $before=$deliverySnapshot($row);
    }
    $reply=$http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]));
    check($reply['status']===200&&!isset($reply['body']['terminal'])&&$reply['body']['state']==='idle',"$loss retained copy cannot redeliver or reconstruct");
    check($deliverySnapshot($row)===$before,"$loss retained copy cannot cancel a grant already in flight");
    check($http('terminal_start',$identity+['approved'=>false])['body']['state']==='running',"$loss retained copy preserves previously delivered grant start authority");
}

[$row,$queue,$poll,$identity]=$deliveryFixture();$path=desktop_transient_directory().'/'.$row['payload_id'];$bytes=file_get_contents($path);$before=$deliverySnapshot($row);
$p->exec("CREATE TRIGGER delivery_test_rollback BEFORE INSERT ON desktop_interactive_events FOR EACH ROW BEGIN IF NEW.event='terminal_started' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic start rollback'; END IF; END");
try{check($http('terminal_start',$identity+['approved'=>false])['status']===503,'injected start transaction failure reaches HTTP failure');}
finally{$p->exec('DROP TRIGGER delivery_test_rollback');}
check($deliverySnapshot($row)===$before&&file_get_contents($path)===$bytes,'rollback restores action/job/lease and does not delete retained bytes');
check(isset($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['terminal']),'rollback leaves the original retained grant readable');

// Simulate a process exiting after commit and before the wrapper's file cleanup.
$retire=[];
desktop_transaction($p,static function()use($p,$identity,&$retire):void{
    endpoint_terminal_peer($p,desktop_agent($p,1,3),null,'terminal_start',$identity+['approved'=>false],$retire);
});
check($retire===[$row['payload_id']]&&is_file($path)&&$deliveryRow($row['action_id'])['payload_id']===null,'post-commit crash can leave only an unreferenced volatile orphan');
check(!isset($http('terminal_poll',$poll)['body']['terminal']),'post-commit orphan cannot become another grant');
touch($path,time()-31);desktop_transient_prune();check(!is_file($path),'unchanged volatile prune removes a post-commit orphan');

foreach(['authority','stop','reassigned','action_expired','human_owner'] as $change){
    [$row,$queue,$poll,$identity]=$deliveryFixture();
    if($change==='authority')$p->exec('UPDATE users SET is_active=0 WHERE id=1');
    if($change==='stop')westy_queue_control($p,$queue['id'],1,'admin','stop');
    if($change==='reassigned')$p->exec('UPDATE agents SET client_id=2 WHERE id=3');
    if($change==='action_expired')$p->exec("UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND");
    if($change==='human_owner')file_put_contents($root.'/http-workflow.json','{"state":"human_owned"}');
    $reply=$http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]));
    check(!isset($reply['body']['terminal']),"$change revalidation prevents retained delivery");
    check($p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.(int)$row['job_id'])->fetchColumn()===null,"$change never dispatches the original job");
}

// A blocked second HTTP request observes the transaction's committed binding.
foreach(['commit','rollback'] as $outcome){
    [$row]=$deliveryQueued();$id=bin2hex(random_bytes(16));
    $p->beginTransaction();$deliveryBind($row,$id);
    $curl=curl_init('http://'.$address.'/api/endpoint_terminal.php');
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$token],
        CURLOPT_POSTFIELDS=>json_encode(['contract'=>ENDPOINT_TERMINAL_CONTRACT,'operation'=>'terminal_poll',
            'data'=>$pollInput+['delivery_version'=>1,'delivery_id'=>$id,'delivery_attempt'=>2]])]);
    $multi=curl_multi_init();curl_multi_add_handle($multi,$curl);
    try{
        $until=microtime(true)+0.1;
        do{curl_multi_exec($multi,$running);usleep(1000);}while($running&&microtime(true)<$until);
        check($running===1,'second HTTP request waits behind the existing device transaction');
        if($outcome==='commit')$p->commit();else $p->rollBack();
        do{curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.1);}while($running);
        $response=json_decode(curl_multi_getcontent($curl),true,32,JSON_THROW_ON_ERROR);
        check((int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200,'serialized second request completes');
        check($outcome==='commit'?isset($response['terminal']):($response['state']==='idle'&&!isset($response['terminal'])),"phase two after $outcome only reads a committed binding");
        check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'serialized retry never allocates a second job');
    }finally{
        if($p->inTransaction())$p->rollBack();curl_multi_remove_handle($multi,$curl);curl_close($curl);curl_multi_close($multi);
    }
}

[$row,$queue,$poll,$identity]=$deliveryFixture();
$meta=endpoint_terminal_metadata($row);
foreach([['version'=>2],['id_sha256'=>'bad'],['expires_at'=>'123'],['extra'=>true]] as $invalid){
    $bad=$meta;$bad['delivery']=array_replace($meta['delivery'],$invalid);
    check(denied(static fn()=>endpoint_terminal_metadata(array_replace($row,['terminal_json'=>json_encode($bad)]))),'malformed persisted delivery metadata is rejected');
}
$otherMeta=$meta;unset($otherMeta['delivery']);$otherMeta['authority_kind']='customer';
for($index=0;$index<533;$index++){
    $copy=$row;$copy['action_id']=bin2hex(random_bytes(16));$copy['request_key']=bin2hex(random_bytes(16));
    $copy['agent_id']=$index<21?3:1;
    $copy['origin_channel']='portal';$copy['job_id']=null;$copy['execution_generation']=null;$copy['staff_session_id']=null;$copy['staff_user_id']=null;
    $copy['state']='cancelled';$copy['finished_at']=gmdate('Y-m-d H:i:s');$copy['payload_id']=null;$copy['terminal_json']=json_encode($otherMeta);
    $p->prepare('INSERT INTO endpoint_shell_actions (`'.implode('`,`',array_keys($copy)).'`) VALUES ('.implode(',',array_fill(0,count($copy),'?')).')')->execute(array_values($copy));
}
check(isset($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['terminal']),'exact binding remains readable beyond twenty unrelated retained rows');
$plan=$p->prepare("EXPLAIN SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND client_id=? AND terminal_json IS NOT NULL
    AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.execution_context'))='system'
    AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.delivery.id_sha256'))=? LIMIT 2 FOR UPDATE");
$plan->execute([1,3,1,$meta['delivery']['id_sha256']]);$queryPlan=$plan->fetch();
check($queryPlan['key']==='endpoint_shell_device','retained-history lookup uses the existing tenant/device index without a schema change');
$lookupStarted=microtime(true);
for($lookup=0;$lookup<10;$lookup++)check(isset($system(3,'terminal_poll',$poll)['terminal']),'repeated indexed lookup retains the same grant');
echo 'Delivery lookup fixture: 534 retained rows, ten indexed reads in '.(int)ceil((microtime(true)-$lookupStarted)*1000)." ms\n";
$p->prepare("UPDATE endpoint_shell_actions SET state='unknown',finished_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE action_id=?")->execute([$row['action_id']]);
endpoint_shell_prune($p,1,100);
check($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['state']==='unknown','normal pruning preserves a bound UNKNOWN record without granting it');
$p->prepare("UPDATE endpoint_shell_actions SET state='cancelled',finished_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE action_id=?")->execute([$row['action_id']]);
endpoint_shell_prune($p,1,100);
check($http('terminal_poll',array_replace($poll,['delivery_attempt'=>2]))['body']['state']==='idle','phase two cannot allocate after normal history pruning');
check($http('terminal_poll',$poll)['body']['state']==='unsupported','inactive allocator still cannot allocate a replayed initial request after pruning');
desktop_transient_forget($row['payload_id']);
// This is finite retention, not permanent initial-request deduplication. An
// enabled allocator needs its own explicit post-prune phase-one test.

file_put_contents($root.'/http-workflow.json','{"state":"working"}');
echo "PASS retained SYSTEM delivery compatibility cases\n";
require __DIR__.'/endpoint_terminal_delivery_allocation_mysql_cases.php';
