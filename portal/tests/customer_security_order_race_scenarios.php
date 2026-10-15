<?php
// Competing PHP processes meet after external validation, then race production
// tenant/agent locks and the unique installation/job receipt in a disposable DB.
function order_ready_fixture():array {
    global $p,$s,$transport;
    $device=order_device();
    $review=mp_cso_review($p,$s,['request_key'=>bin2hex(random_bytes(16)),'device_reference'=>$device['reference']],$transport);
    $approval=['reference'=>$review['reference'],'approval_fingerprint'=>$review['approval_fingerprint']];
    mp_cso_accept($p,$s,$approval,$transport);mp_cso_fulfill($p,$s,$review['reference'],$transport);mp_cso_fulfill($p,$s,$review['reference'],$transport);
    return [$device,$approval];
}
function order_race(array $device,array $approval,string $action,?array $competing=null):array {
    global $p,$s,$remote,$root;
    $row=mp_cso_get($p,$s,$approval['reference']);$receipt=null;
    foreach($remote->receipts as $candidate)if($candidate['reference']===$row['commercial_reference'])$receipt=$candidate;
    $fixture=['scope'=>$s,'approval'=>$approval,'agent_id'=>$device['id'],'responses'=>[
        'status'=>['ok'=>true,'state'=>'accepted','order'=>$receipt,'fulfillment_authorized'=>true],
        'validate-installation'=>['operation'=>json_decode($row['gateway_json'],true)],
        'installation-link'=>['installation_url'=>'https://download.invalid/customer-private-never-persist']]];
    if($action==='renew') {
        $fixture['approvals']=['1'=>$approval,'2'=>$competing];
        $prior=tenant_query($p,'SELECT gateway_json FROM customer_security_orders WHERE tenant_id=? AND id=?',[$s['tenant_id'],$row['predecessor_id']])->fetchColumn();
        $fixture['responses']['activation-status']=['state'=>'not_activated','operation'=>null];
        $fixture['responses']['authorize-existing']=['operation'=>json_decode($prior,true)];
    }
    if($action==='associate') {
        // Each contender relays its own freshly signed envelope; Coastmark answers both with its one original association.
        $fixture['responses']=$competing['responses']+$fixture['responses'];$fixture['slots']=$competing['slots'];
    }
    if($action==='link') {
        $job=$p->query('SELECT * FROM jobs WHERE agent_id='.(int)$device['id'])->fetch(PDO::FETCH_ASSOC);
        $fixture['job_id']=(int)$job['id'];$payload=json_decode($job['payload'],true);
        $fixture['input']=['job_id'=>(int)$job['id'],'action'=>'link','ticket'=>$payload['ticket']];
    }
    file_put_contents($root.'/config/config.php',"<?php\nreturn ".var_export($GLOBALS['CONFIG'],true).';');
    file_put_contents($root.'/race.json',json_encode($fixture,JSON_THROW_ON_ERROR));
    foreach(['race-go','race-ready-1','race-ready-2'] as $name)if(is_file($root.'/'.$name))unlink($root.'/'.$name);
    $workers=[];
    try {
        foreach(['1','2'] as $slot) {
            $pipes=[];$process=proc_open([PHP_BINARY,__DIR__.'/customer_security_order_race_worker.php',$root,$action,$slot],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Cannot launch race contender');
            fclose($pipes[0]);$workers[]=[$process,$pipes];
        }
        $deadline=microtime(true)+8;
        while(!is_file($root.'/race-ready-1')||!is_file($root.'/race-ready-2')) {
            foreach($workers as [$process,$pipes])if(!proc_get_status($process)['running']) {
                throw new RuntimeException('Contender exited before barrier: '.stream_get_contents($pipes[1]).' '.stream_get_contents($pipes[2]));
            }
            if(microtime(true)>$deadline)throw new RuntimeException('Both contenders must reach the service barrier');usleep(10000);
        }
        file_put_contents($root.'/race-go','go');$results=[];
        foreach($workers as [$process,$pipes]) {
            $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            $code=proc_close($process);
            if($code!==0)throw new RuntimeException('Race contender failed: '.$stderr);
            $results[]=json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
        }
        $workers=[];return $results;
    }finally{foreach($workers as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}}
}
// One benefit start in its own PHP process and MySQL connection while the independent $holder keeps the given rows
// locked (A105). Its wait on $table must be observed in performance_schema; the rows are released only once the clock
// has passed $deadline. Returns the contender's answer and when its wait was first observed.
function order_held_start(PDO $holder,array $locks,string $table,string $body,int $deadline):array {
    global $p,$root,$schema;
    file_put_contents($root.'/config/config.php',"<?php\nreturn ".var_export($GLOBALS['CONFIG'],true).';');
    file_put_contents($root.'/race.json',json_encode(['body'=>$body],JSON_THROW_ON_ERROR));
    if(is_file($root.'/race-ready-1'))unlink($root.'/race-ready-1');
    $waits=$p->prepare('SELECT COUNT(*) FROM performance_schema.data_lock_waits waits
        JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID=waits.REQUESTING_ENGINE_LOCK_ID
        WHERE requested.OBJECT_SCHEMA=? AND requested.OBJECT_NAME=?');
    $process=null;$pipes=[];$holder->beginTransaction();
    try {
        foreach($locks as [$sql,$args]){$q=$holder->prepare($sql);$q->execute($args);if($q->fetchAll()===[])throw new RuntimeException('Held row missing');}
        $process=proc_open([PHP_BINARY,__DIR__.'/customer_security_order_race_worker.php',$root,'benefit-start','1'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot launch benefit start');
        fclose($pipes[0]);$limit=microtime(true)+10;
        do {
            if(!proc_get_status($process)['running'])throw new RuntimeException('Benefit start exited before waiting: '.stream_get_contents($pipes[1]).' '.stream_get_contents($pipes[2]));
            if(microtime(true)>$limit)throw new RuntimeException('Benefit start never waited on '.$table);
            usleep(20000);$waits->execute([$schema,$table]);
        } while((int)$waits->fetchColumn()<1);
        $observed=time();
        while(time()<=$deadline)usleep(50000);
        $holder->rollBack();
        $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        $code=proc_close($process);$process=null;
        if($code!==0)throw new RuntimeException('Benefit start failed: '.$stderr);
        return ['observed'=>$observed]+json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
    }finally{
        if($holder->inTransaction())$holder->rollBack();
        if(is_resource($process)){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    }
}
[$raceDevice,$raceApproval]=order_ready_fixture();
$results=order_race($raceDevice,$raceApproval,'install');
check(count(array_filter($results,fn($r)=>$r['ok']&&$r['state']==='queued'))===2
    && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id='.$raceDevice['id'])->fetchColumn()===1,
    'concurrent approved install requests return the same single native job');
$raceJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$raceDevice['id'])->fetch(PDO::FETCH_ASSOC);
$raceInstall=mp_csi_for_job($p,$raceDevice['id'],(int)$raceJob['id']);
mp_active_tenant_write($p,1,static function()use($p,$raceInstall,$raceJob,$transport):void{
    if(!mp_csi_claim($p,$raceInstall,$raceJob,$transport))throw new RuntimeException('Race claim');
    $p->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$raceJob['id']]);
});
$results=order_race($raceDevice,$raceApproval,'link');
check(count(array_filter($results,fn($r)=>$r['ok']&&($r['delivered']??false)))===1
    && count(array_filter($results,fn($r)=>!$r['ok']&&$r['reason']==='installation_unavailable'))===1,
    'concurrent ticket requests expose the private URL to exactly one response');
$raceInstall=mp_csi_for_job($p,$raceDevice['id'],(int)$raceJob['id']);
mp_csi_report($p,$raceInstall,['job_id'=>(int)$raceJob['id'],'action'=>'progress','outcome'=>'installer_timeout']);
$before=count($remote->calls);$view=mp_csi_reconcile($p,$s,$raceApproval['reference'],$transport);
check($view['installation']['state']==='unknown' && count($remote->calls)===$before,'timed-out installer cannot release its fence using preexisting provider enrollment');
check(denied(fn()=>$p->prepare("UPDATE customer_security_installations SET outcome='ok',installer_exit_code=0 WHERE id=?")->execute([$raceInstall['id']])),
    'database pins the first terminal outcome and exit');

[$revokedDevice,$revokedApproval]=order_ready_fixture();
$revokeTransport=static function(...$args)use($transport):array {
    $r=$transport(...$args);if(str_ends_with($args[0],'/validate-installation'))order_feed(false);return $r;
};
check(denied(fn()=>mp_csi_install($p,$s,$revokedApproval,$revokeTransport))
    && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id='.$revokedDevice['id'])->fetchColumn()===0,
    'issuer revocation during installation validation cannot mint a job');order_feed();
mp_csi_install($p,$s,$revokedApproval,$transport);
$revokeJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$revokedDevice['id'])->fetch(PDO::FETCH_ASSOC);
$revokeInstall=mp_csi_for_job($p,$revokedDevice['id'],(int)$revokeJob['id']);
order_feed(false);$before=count($remote->calls);
$claimed=mp_active_tenant_write($p,1,fn()=>mp_csi_claim($p,$revokeInstall,$revokeJob,$transport));
check(!$claimed && count($remote->calls)===$before && mp_csi_for_job($p,$revokedDevice['id'],(int)$revokeJob['id'])['state']==='refused',
    'revocation before claim refuses dispatch without a provider read');order_feed();

[$movedDevice,$movedApproval]=order_ready_fixture();mp_csi_install($p,$s,$movedApproval,$transport);
$moveJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$movedDevice['id'])->fetch(PDO::FETCH_ASSOC);
$moveInstall=mp_csi_for_job($p,$movedDevice['id'],(int)$moveJob['id']);
mp_active_tenant_write($p,1,static function()use($p,$moveInstall,$moveJob,$transport):void{
    if(!mp_csi_claim($p,$moveInstall,$moveJob,$transport))throw new RuntimeException('Move claim');
    $p->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$moveJob['id']]);
});
$moveTransport=static function(...$args)use($transport,$p,$movedDevice):array {
    $r=$transport(...$args);if(str_ends_with($args[0],'/installation-link'))$p->prepare('UPDATE agents SET client_id=NULL WHERE id=?')->execute([$movedDevice['id']]);return $r;
};
$movePayload=json_decode($moveJob['payload'],true);
check(denied(fn()=>mp_csi_link($p,$moveInstall,['job_id'=>(int)$moveJob['id'],'action'=>'link','ticket'=>$movePayload['ticket']],$moveTransport)),
    'ownership change while private URL is in flight prevents delivery');
check(mp_csi_for_job($p,$movedDevice['id'],(int)$moveJob['id'])['link_delivered_at']===null,'refused private response has no delivery receipt');
$p->prepare('UPDATE agents SET tenant_id=2 WHERE id=?')->execute([$movedDevice['id']]);tenant_unbind();tenant_bind(2);
check(denied(fn()=>mp_csi_for_job($p,$movedDevice['id'],(int)$moveJob['id'])),'reassigned tenant cannot read the old receipt or fall through to generic output handling');
check(tenant_device_has_customer_installation($p,$movedDevice['id'],(int)$moveJob['id']),'current owner sees only existence of a prior installation fence');
tenant_unbind();tenant_bind(1);
check(!tenant_device_has_customer_installation($p,$movedDevice['id'],(int)$moveJob['id']),'former owner cannot probe a device now belonging to another tenant');
$private='customer-private-never-persist';
foreach(['customer_security_orders','customer_security_installations','audit_log','jobs'] as $table) {
    check(!str_contains(json_encode($p->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC)),$private),'private URL absent from '.$table);
}
