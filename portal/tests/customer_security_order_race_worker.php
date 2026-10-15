<?php
/** CLI-only contender for the disposable real-MySQL order integration test. */
declare(strict_types=1);
if(PHP_SAPI!=='cli' || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES' || count($argv)!==4)exit(2);
[$script,$root,$action,$slot]=$argv;
if(!preg_match('~^/tmp/mp-repair-[a-f0-9]{12}$~D',$root) || !in_array($action,['install','link','renew','associate','benefit-start'],true) || !in_array($slot,['1','2'],true))exit(2);
require $root.'/lib/westy_diag_driver.php';
require $root.'/lib/customer_security_installations.php';
if($action==='benefit-start')require_once $root.'/lib/bitdefender_deploy_store.php';
$fixture=json_decode(file_get_contents($root.'/race.json'),true,32,JSON_THROW_ON_ERROR);
tenant_bind(1);$pdo=db();
$transport=static function($url,$headers,$timeout,$max,$method,$body)use($fixture,$root,$action,$slot):array {
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $route=str_contains($url,'gateway.')?basename($url):$request['action'];
    $response=$fixture['slots'][$slot][$route]??$fixture['responses'][$route]??throw new RuntimeException('Unexpected race service route');
    if($route===match($action){'install'=>'validate-installation','associate'=>'associate',default=>'installation-link'}) {
        file_put_contents($root.'/race-ready-'.$slot,'ready');
        $deadline=microtime(true)+10;
        while(!is_file($root.'/race-go')) {if(microtime(true)>$deadline)throw new RuntimeException('Race barrier timeout');usleep(10000);}
    }
    return ['status'=>200,'body'=>json_encode($response,JSON_THROW_ON_ERROR),'error'=>''];
};
try {
    if($action==='renew') {
        file_put_contents($root.'/race-ready-'.$slot,'ready');
        $deadline=microtime(true)+10;
        while(!is_file($root.'/race-go')) {if(microtime(true)>$deadline)throw new RuntimeException('Renewal barrier timeout');usleep(10000);}
        $result=mp_cso_accept($pdo,$fixture['scope'],$fixture['approvals'][$slot],$transport);
        echo json_encode(['ok'=>true,'state'=>$result['state']]);
    }elseif($action==='install') {
        $result=mp_csi_install($pdo,$fixture['scope'],$fixture['approval'],$transport);
        echo json_encode(['ok'=>true,'state'=>$result['installation']['state']]);
    }elseif($action==='associate') {
        $result=mp_cso_associate($pdo,$fixture['scope'],$fixture['approval']['reference'],$transport);
        echo json_encode(['ok'=>true]+$result);
    }elseif($action==='benefit-start') {
        // The Gateway's typed bridge start, on this process's own connection, while the coordinator holds its rows.
        file_put_contents($root.'/race-ready-'.$slot,'ready');
        $result=mp_cbp_bridge_dispatch($pdo,mp_cbp_bridge_request($fixture['body']),time(),true);
        echo json_encode(['ok'=>true,'disposition'=>$result['disposition']]);
    }else{
        $i=mp_csi_for_job($pdo,$fixture['agent_id'],$fixture['job_id']);
        $result=mp_csi_link($pdo,$i,$fixture['input'],$transport);
        echo json_encode(['ok'=>true,'delivered'=>isset($result['installation_link'])]);
    }
}catch(CustomerPortalRefused|MpCbpRefused $e){echo json_encode(['ok'=>false,'reason'=>$e->reason]);}
