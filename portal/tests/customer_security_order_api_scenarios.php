<?php
/** Real authenticated agent entry points, with no live service requests. */
$p->exec('ALTER TABLE agents ADD auth_token_hash CHAR(64),ADD heartbeat_secs INT DEFAULT 60');
$signal=file_get_contents(__DIR__.'/../db/migrations/2026-07-29_phase6a_script_signal.sql');
if(!preg_match('/CREATE TABLE IF NOT EXISTS script_dispatch_links \([\s\S]*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',$signal,$definition))throw new RuntimeException('Signal fixture definition missing');
$p->exec($definition[0]);
mkdir($root.'/resources',0700,true);mkdir($root.'/public/api',0700,true);
copy(__DIR__.'/../resources/repair_reconciliation_20260917.json',$root.'/resources/repair_reconciliation_20260917.json');
foreach(['jobs.php','bd_install.php'] as $file)copy(__DIR__.'/../public/api/'.$file,$root.'/public/api/'.$file);
function order_api(string $page,string $token,?array $body=null):array {
    global $root;
    $process=proc_open([PHP_BINARY,__DIR__.'/run_page.php',$root.'/public/api/'.$page,
        base64_encode(json_encode(['method'=>$body===null?'GET':'POST','auth'=>$token]))],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if($body!==null)fwrite($pipes[0],json_encode($body,JSON_THROW_ON_ERROR));
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($process)!==0 || $err!=='')throw new RuntimeException('Authenticated endpoint fixture failed: '.substr($err,0,1500));
    return json_decode($out,true,16,JSON_THROW_ON_ERROR);
}
function order_agent_token(int $id):string {
    global $p;
    $token=bin2hex(random_bytes(32));$p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=?')->execute([hash('sha256',$token),$id]);return $token;
}
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
$raceToken=order_agent_token($raceDevice['id']);
$result=order_api('jobs.php',$raceToken,['job_id'=>(int)$raceJob['id'],'status'=>'error','exit_code'=>1,
    'output'=>'outcome=installer_timeout https://download.invalid/customer-private-never-persist']);
check(($result['ok']??false) && $result['state']==='unknown','actual authenticated polling result uses the protected customer receipt');
check(!str_contains((string)$p->query('SELECT output FROM jobs WHERE id='.(int)$raceJob['id'])->fetchColumn(),'download.invalid'),
    'actual result endpoint discards private agent text before generic output storage');
$payload=json_decode($raceJob['payload'],true);
$result=order_api('bd_install.php',$raceToken,['job_id'=>(int)$raceJob['id'],'action'=>'link','ticket'=>$payload['ticket']]);
check(($result['ok']??null)===false && !isset($result['installation_link']),'actual installation endpoint refuses a consumed ticket');
$otherToken=order_agent_token($revokedDevice['id']);
$result=order_api('jobs.php',$otherToken,['job_id'=>(int)$raceJob['id'],'status'=>'done','exit_code'=>0,'output'=>'outcome=ok']);
check(($result['ok']??null)===false,'actual result endpoint refuses another authenticated device');
$movedToken=order_agent_token($movedDevice['id']);
$result=order_api('jobs.php',$movedToken,['job_id'=>(int)$moveJob['id'],'status'=>'done','exit_code'=>0,'output'=>'outcome=ok']);
check(($result['ok']??null)===false,'actual reassigned-tenant result cannot fall through to generic handling');

[$apiDevice,$apiApproval]=order_ready_fixture();mp_csi_install($p,$s,$apiApproval,$transport);
$apiJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$apiDevice['id'])->fetch(PDO::FETCH_ASSOC);
$apiToken=order_agent_token($apiDevice['id']);order_feed(false);
$result=order_api('jobs.php',$apiToken);
check(($result['ok']??false) && ($result['job']??null)===null
    && mp_csi_for_job($p,$apiDevice['id'],(int)$apiJob['id'])['state']==='refused',
    'actual polling refuses revoked approval before dispatch');order_feed();

$remote->expires=gmdate('Y-m-d\TH:i:s\Z',time()+10);
[$expiredDevice,$expiredApproval]=order_ready_fixture();mp_csi_install($p,$s,$expiredApproval,$transport);
$expiredJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$expiredDevice['id'])->fetch(PDO::FETCH_ASSOC);
// Let the original signed short lease expire; never rewrite immutable authority
// or relax a production trigger to manufacture this scenario.
$wait=max(0,strtotime($remote->expires)-time()+1);unset($remote->expires);sleep($wait);
$result=order_api('jobs.php',order_agent_token($expiredDevice['id']));
check(($result['ok']??false) && ($result['job']??null)===null
    && mp_csi_for_job($p,$expiredDevice['id'],(int)$expiredJob['id'])['state']==='refused',
    'actual polling refuses an expired queued installation');

$GLOBALS['CONFIG']['customer_security_orders']['enabled']=false;
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
$result=order_api('jobs.php',$raceToken,['job_id'=>(int)$raceJob['id'],'status'=>'error','exit_code'=>1,'output'=>'https://download.invalid/customer-private-never-persist']);
check(($result['ok']??false) && !str_contains((string)$p->query('SELECT output FROM jobs WHERE id='.(int)$raceJob['id'])->fetchColumn(),'download.invalid'),
    'disabling the commercial gate preserves typed result sanitization');
