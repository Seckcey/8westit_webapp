<?php
/** Actual signed service HTTP and actual agent job HTTP handlers against synthetic data. */
declare(strict_types=1);
if(!defined('WESTY_QUEUE_TEST_BOOTSTRAP'))exit(2);
$p->exec('CREATE TABLE service_nonces (nonce CHAR(32) PRIMARY KEY)');
mkdir($root.'/public/api/svc',0700,true);
copy(__DIR__.'/../public/api/svc/customer_portal.php',$root.'/public/api/svc/customer_portal.php');
mkdir($root.'/cron',0700,true);
copy(__DIR__.'/../cron/customer_device_operations.php',$root.'/cron/customer_device_operations.php');
$listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
if($listener===false)throw new RuntimeException('HTTP fixture listen');
$address=stream_socket_get_name($listener,false);fclose($listener);
$serverProcess=proc_open([PHP_BINARY,'-S',$address,'-t',$root.'/public'],[0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$serverPipes);
if(!is_resource($serverProcess))throw new RuntimeException('HTTP fixture server');fclose($serverPipes[0]);
try {
    $ready=false;for($attempt=0;$attempt<50;$attempt++){$socket=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);if($socket){fclose($socket);$ready=true;break;}usleep(20000);}
    if(!$ready)throw new RuntimeException('HTTP fixture startup');
    $call=static function(string $action,array $input,array $actor,?string $nonce=null)use($address,$config):array{
        $body=json_encode(['action'=>$action,'scope'=>$actor,'input'=>$input]);$ts=(string)time();$nonce??=bin2hex(random_bytes(16));
        $headers="Content-Type: application/json\r\nX-Portal-Timestamp: $ts\r\nX-Portal-Nonce: $nonce\r\nX-Portal-Signature: ".hash_hmac('sha256',mp_cp_preimage($ts,$nonce,$body),$config['secret']);
        $context=stream_context_create(['http'=>['method'=>'POST','header'=>$headers,'content'=>$body,'ignore_errors'=>true,'timeout'=>5]]);
        $reply=file_get_contents('http://'.$address.MP_CP_PATH,false,$context);
        preg_match('~HTTP/\S+ ([0-9]+)~',$http_response_header[0]??'',$match);
        return [(int)($match[1]??0),json_decode($reply,true,32,JSON_THROW_ON_ERROR)];
    };
    $device=co_device();$request=['device_reference'=>$device['reference'],'request_key'=>bin2hex(random_bytes(16))];
    $limited=$scope;$limited['role']='client_viewer';
    check($call('health_start',$request,$limited)[0]===403,'signed HTTP viewer cannot authorize device work');
    check($call('health_start',$request+['script'=>'arbitrary'],$scope)[0]===400,'signed HTTP refuses customer-supplied command field');
    $other=$scope;$other['customer_id']='22222222-2222-4222-8222-222222222222';
    check($call('health_start',$request,$other)[0]===403,'signed HTTP cannot change the bound customer');
    $nonce=bin2hex(random_bytes(16));[$status,$reply]=$call('health_start',$request,$scope,$nonce);
    check($status===200&&($reply['result']['state']??null)==='queued','signed HTTP starts the exact authorized health operation');
    check($call('health_start',$request,$scope,$nonce)[0]===401,'signed HTTP nonce cannot be replayed');
    check($call('health_start',$request,$scope)[1]['result']['reference']===$reply['result']['reference'],'signed HTTP retry uses same durable request');
    $history=$call('operations',['device_reference'=>$device['reference']],$scope);
    check($history[0]===200&&count($history[1]['result']['items'])===1&&$history[1]['result']['available'],'signed HTTP operation history is per computer');
    $job=co_poll($device['token'])['job'];co_result($device,(int)$job['id']);
    $cron=proc_open([PHP_BINARY,$root.'/cron/customer_device_operations.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$cronPipes);
    if(!is_resource($cron))throw new RuntimeException('Actual reconciliation cron startup');
    fclose($cronPipes[0]);$out=stream_get_contents($cronPipes[1]);$err=stream_get_contents($cronPipes[2]);fclose($cronPipes[1]);fclose($cronPipes[2]);
    check(proc_close($cron)===0&&$err===''&&str_contains($out,'failures=0'),'actual reconciliation cron advances only persisted customer work');
    tenant_bind(1);$health=mp_co_get($p,$s,$reply['result']['reference']);
    check($health['state']==='completed','actual cron turns the recorded health result into a completed projection');
    [$status,$reply]=$call('repair_propose',['device_reference'=>$device['reference'],'request_key'=>bin2hex(random_bytes(16)),'health_reference'=>$health['reference']],$scope);
    check($status===200&&$reply['result']['state']==='awaiting_approval'&&$reply['result']['can_approve'],'signed HTTP review creates approval without a command');
    $approval=['reference'=>$reply['result']['reference'],'approval_fingerprint'=>$reply['result']['approval_fingerprint']];
    check($call('repair_approve',$approval,$scope)[1]['result']['state']==='queued','signed HTTP exact approval reaches durable polling only');
    $job=co_poll($device['token'])['job'];
    check($job['payload']===mp_co_recipe('spooler_restart')['script'],'HTTP-approved repair reaches agent as exact reviewed script');
} finally {proc_terminate($serverProcess);proc_close($serverProcess);}
