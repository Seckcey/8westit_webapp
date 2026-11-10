<?php
/** Included by the explicit disposable-MySQL fixture only. */
declare(strict_types=1);
if (!isset($mysql) || !$mysql) throw new RuntimeException('Disposable MySQL fixture required');

// Independent process uses the real configured verifier, then waits on the actual SQL locks.
$childSource = <<<'PHP'
<?php
require __DIR__.'/lib/suite_milepost_settings.php';
$input=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
$pdo=db();
$pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
try {
    $bound=mp_suite_settings_bind($pdo,$input['token'],$input['request']['expected_subject']);
    file_put_contents($argv[1].'.ready',(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
    $result=mp_suite_settings_run($pdo,$bound,$input['request']);
    echo json_encode(['status'=>200,'result'=>$result]);
} catch (MpSuiteSettingsException $error) {
    echo json_encode(['status'=>$error->status,'reason'=>$error->reason,'transaction'=>$pdo->inTransaction()]);
} catch (Throwable $error) { fwrite(STDERR,get_class($error).': '.$error->getMessage()); exit(1); }
PHP;
file_put_contents($root.'/child.php',$childSource);
$holder=new PDO($dsn.';dbname='.$schema,$dbUser,$dbPassword,$options);
$waitFor=static function(callable $condition,string $name):void {
    $until=microtime(true)+8;
    do { if($condition()) return; usleep(20000); } while(microtime(true)<$until);
    throw new RuntimeException('Timed out: '.$name);
};
$race=static function(string $row,callable $change,int $expected,string $reason,?array $raceClaims=null) use(
    $holder,$pdo,$root,$read,$call,$save,$sign,$claims,$waitFor,$snapshot,$configuration
):void {
    $request=$save;
    // Match the HTTP/child config fallback, which is deliberately immutable per process.
    global $CONFIG;
    $CONFIG['alerts']=$configuration['alerts'];
    $request['expected_version']=$call($read)['state']['version'];
    $request['recipients']='blocked-race@example.invalid';
    $input=$root.'/race-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($input,json_encode(['token'=>$sign($raceClaims??$claims),'request'=>$request]));
    $holder->beginTransaction();
    $holder->query('SELECT * FROM '.$row.' FOR UPDATE')->fetchAll();
    $child=proc_open([PHP_BINARY,$root.'/child.php',$input],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($child)) throw new RuntimeException('Child process failed');
    fclose($pipes[0]);
    try {
        $waitFor(static fn()=>is_file($input.'.ready'),'child bound');
        $connection=(int)file_get_contents($input.'.ready');
        $q=$pdo->prepare('SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID=?');
        $waitFor(static function()use($q,$connection):bool{$q->execute([$connection]);return (int)$q->fetchColumn()>0;},'observed MySQL lock wait');
        $change($holder);
        $holder->commit();
        $before=$snapshot();
        $output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($child);$child=null;
        $result=json_decode($output,true);
        mps_check('real lock wait '.$row.' refuses '.$reason,$exit===0&&$errors===''&&($result['status']??null)===$expected
            &&($result['reason']??null)===$reason&&($result['transaction']??true)===false&&$before===$snapshot());
    } finally {
        if($holder->inTransaction())$holder->rollBack();
        if(is_resource($child)){proc_terminate($child);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($child);}
    }
};
$race('tenants WHERE id=1',static fn(PDO $p)=>$p->exec("UPDATE tenants SET status='suspended' WHERE id=1"),403,'not_permitted');
$pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
$race('users WHERE id=11',static fn(PDO $p)=>$p->exec("UPDATE users SET role='tech' WHERE id=11"),403,'not_permitted');
$pdo->exec("UPDATE users SET role='admin' WHERE id=11");
$race('tenant_settings WHERE tenant_id=1',static fn(PDO $p)=>$p->exec("UPDATE tenant_settings SET alert_email_to='{\"contract\":\"msp-alert-recipients-v1\",\"email_to\":[\"winner@example.invalid\"]}' WHERE tenant_id=1"),409,'stale_version');
$race('tenant_settings WHERE tenant_id=1',static function()use($feedPayload,$writeFeed):void {
    $changed=$feedPayload;$changed['authorizations'][0]['session_version']='1.3';$writeFeed($changed);
},403,'not_permitted');$writeFeed();
$race('tenant_settings WHERE tenant_id=1',static function()use($feedPayload,$writeFeed):void {
    $changed=$feedPayload;$changed['generated_at']=gmdate('Y-m-d\TH:i:s\Z',time()-301);$writeFeed($changed);
},503,'authorization_unavailable');$writeFeed();
$expiring=array_replace($claims,['exp'=>time()+3]);
$race('tenant_settings WHERE tenant_id=1',static function()use($expiring):void {
    while(time()<=$expiring['exp'])usleep(50000);
},401,'sign_in',$expiring);

// Commit may succeed even when its acknowledgement is lost. A generic failure is not rollback proof.
class MpsCommitAcknowledgementLost extends PDO
{
    public function commit(): bool
    {
        parent::commit();
        throw new PDOException('Synthetic lost commit acknowledgement');
    }
}
$uncertainPdo=new MpsCommitAcknowledgementLost($dsn.';dbname='.$schema,$dbUser,$dbPassword,$options);
$unknownSave=array_replace($save,['expected_version'=>$call($read)['state']['version'],'recipients'=>'unknown-result@example.invalid']);
$auditBefore=(int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$lostAcknowledgement=false;
try { mp_suite_settings_dispatch($uncertainPdo,$token,json_encode($unknownSave)); }
catch (PDOException $error) { $lostAcknowledgement=$error->getMessage()==='Synthetic lost commit acknowledgement'; }
mps_check('lost commit acknowledgement produces no successful save response',$lostAcknowledgement&&!$uncertainPdo->inTransaction()&&tenant_bound()===null);
$currentAfterUnknown=$call($read);
mps_check('read-current after unknown can match desired without an intent receipt',
    $currentAfterUnknown['state']['email_to']===['unknown-result@example.invalid']&&!isset($currentAfterUnknown['intent_id'])&&!isset($currentAfterUnknown['result'])
    &&(int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===$auditBefore+1);

// Real HTTP boundary: no session fallback, exact statuses, private JSON, no Set-Cookie.
$socket=stream_socket_server('tcp://127.0.0.1:0');if($socket===false)throw new RuntimeException('Loopback port');
$address=stream_socket_get_name($socket,false);fclose($socket);
$server=proc_open([PHP_BINARY,'-S',$address,'-t',$root.'/public'],[0=>['pipe','r'],1=>['file',$root.'/http.out','a'],2=>['file',$root.'/http.err','a']],$pipes);
if(!is_resource($server))throw new RuntimeException('HTTP process');fclose($pipes[0]);
try {
    $waitFor(static function()use($address):bool{$s=@stream_socket_client('tcp://'.$address,timeout:0.1);if(!$s)return false;fclose($s);return true;},'HTTP ready');
    $http=static function(string $body,?string $bearer,string $method='POST',string $type='application/json')use($address):array {
        $headers=['Content-Type: '.$type,'X-Forwarded-Proto: https','Connection: close','Cookie: PHPSESSID=synthetic-untrusted'];
        if($bearer!==null)$headers[]='Authorization: Bearer '.$bearer;
        $response=file_get_contents('http://'.$address.'/suite_milepost_settings.php',false,stream_context_create(['http'=>[
            'method'=>$method,'header'=>$headers,'content'=>$body,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5]]));
        $status=(int)explode(' ',$http_response_header[0]??'')[1];$headers=strtolower(implode("\n",$http_response_header));
        mps_check('HTTP private JSON '.$status,str_contains($headers,'content-type: application/json')&&str_contains($headers,'cache-control: no-store, private')
            &&str_contains($headers,'referrer-policy: no-referrer')&&!str_contains($headers,'set-cookie:'));
        return [$status,json_decode($response,true,512,JSON_THROW_ON_ERROR)];
    };
    $raw=json_encode($request);
    [$status,$response]=$http($raw,$token);mps_check('HTTP discover',$status===200&&$response['actor_subject']===$claims['sub']);
    foreach ([[$raw,null,'POST','application/json',401,'sign_in'],[$raw,$token,'GET','application/json',405,'invalid_request'],
        [$raw,$token,'POST','text/plain',415,'invalid_request'],['{}',$token,'POST','application/json',400,'invalid_request'],
        [str_repeat(' ',16385),$token,'POST','application/json',413,'invalid_request']] as [$body,$auth,$method,$type,$code,$reason]) {
        [$status,$response]=$http($body,$auth,$method,$type);mps_check('HTTP exact refusal '.$code,$status===$code&&$response===['ok'=>false,'reason'=>$reason]);
    }
    [$status,$response]=$http(json_encode($read),$token);mps_check('HTTP read',$status===200&&isset($response['state']['version']));
    $httpSave=array_replace($save,['expected_version'=>$response['state']['version'],'recipients'=>'http@example.invalid']);
    [$status,$response]=$http(json_encode($httpSave),$token);mps_check('HTTP save committed',$status===200&&$response['state']['email_to']===['http@example.invalid']&&$response['intent_id']===$save['intent_id']);
    [$status,$response]=$http(json_encode($httpSave),$token);mps_check('HTTP stale form exact refusal',$status===409&&$response===['ok'=>false,'reason'=>'stale_version']);
    $httpSave['recipients']='invalid';[$status,$response]=$http(json_encode($httpSave),$token);mps_check('HTTP validation exact refusal',$status===422&&$response===['ok'=>false,'reason'=>'validation_failed']);
    $bad=$feedPayload;$bad['authorizations'][0]['session_version']='1.3';$writeFeed($bad);
    [$status,$response]=$http($raw,$token);mps_check('HTTP changed authorization',$status===403&&$response===['ok'=>false,'reason'=>'not_permitted']);$writeFeed();
    $bad=$feedPayload;$bad['generated_at']=gmdate('Y-m-d\TH:i:s\Z',time()-301);$writeFeed($bad);
    [$status,$response]=$http($raw,$token);mps_check('HTTP stale authorization',$status===503&&$response===['ok'=>false,'reason'=>'authorization_unavailable']);$writeFeed();
    $pdo->exec('DROP TABLE audit_log');$httpSave['recipients']='rollback@example.invalid';$httpSave['expected_version']=$call($read)['state']['version'];
    $before=$pdo->query('SELECT alert_email_to FROM tenant_settings WHERE tenant_id=1')->fetchColumn();
    [$status,$response]=$http(json_encode($httpSave),$token);mps_check('HTTP storage failure rolls back',$status===503&&$response===['ok'=>false,'reason'=>'settings_unavailable']
        &&$pdo->query('SELECT alert_email_to FROM tenant_settings WHERE tenant_id=1')->fetchColumn()===$before);
} finally {proc_terminate($server);proc_close($server);}
