<?php
/** Server-selected support cases; customer/model input never supplies these identifiers. */
declare(strict_types=1);
require_once __DIR__.'/westy_workflow.php';

function mp_co_ownership_headers(string $body,?int $now=null): array
{
    $secret=westy_workflow_config()['hmac_secret']??'';
    if(!is_string($secret)||strlen($secret)<32)throw new RuntimeException('integration_not_configured');
    $ts=(string)($now??time());
    $signature=hash_hmac('sha256',"safeharbor-westy-device-ownership-v1\nPOST\n/api/svc/westy_device_ownership.php\n".$ts."\n".$body,$secret);
    return ['Content-Type: application/json','X-8W-Service: milepost-workflow','X-8W-Timestamp: '.$ts,'X-8W-Signature: '.$signature];
}

function mp_co_ownership_send(string $body): array
{
    if(!function_exists('curl_init'))return ['ok'=>false];
    $headers=mp_co_ownership_headers($body);
    $ch=curl_init('https://safeharbor.8westit.com/api/svc/westy_device_ownership.php');$response='';
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>8,
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response):int{if(strlen($response)+strlen($chunk)>32768)return 0;$response.=$chunk;return strlen($chunk);}]);
    try{$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);}
    finally{curl_close($ch);}
    if($ok===false||$status!==200)return ['ok'=>false];
    try{$r=json_decode($response,true,6,JSON_THROW_ON_ERROR);}catch(JsonException){return ['ok'=>false];}
    return is_array($r)?$r:['ok'=>false];
}

function mp_co_ownership_clear(array $workflows,?callable $sender=null): void
{
    if(!$workflows)return;
    if(count($workflows)>50)throw new CustomerPortalRefused('support_status_unavailable',409);
    $request=['schema_version'=>1,'request_key'=>westy_workflow_uuid(),'tenant_slug'=>$workflows[0]['tenant_slug'],'workflows'=>[]];
    foreach($workflows as $w){
        if($w['tenant_slug']!==$request['tenant_slug']||(int)$w['ticket_id']<1||(int)$w['remote_version']<1)throw new CustomerPortalRefused('support_status_unavailable',409);
        $request['workflows'][]=['workflow_key'=>$w['id'],'customer_id'=>$w['customer_id'],'alert_key'=>'alert:'.(int)$w['alert_id'],
            'ticket_id'=>(int)$w['ticket_id'],'expected_version'=>(int)$w['remote_version']];
    }
    try{$result=($sender??'mp_co_ownership_send')(json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));}
    catch(Throwable){throw new CustomerPortalRefused('support_status_unavailable',409);}
    if(!is_array($result)||!suite_revocation_exact_keys($result,['ok','contract','request_key','states'])||$result['ok']!==true
        ||$result['contract']!=='westy-device-ownership-v1'||$result['request_key']!==$request['request_key']
        ||!is_array($result['states'])||!array_is_list($result['states'])||count($result['states'])!==count($workflows))throw new CustomerPortalRefused('support_status_unavailable',409);
    foreach($result['states'] as $i=>$state){
        $expected=$request['workflows'][$i];
        if(!is_array($state)||!suite_revocation_exact_keys($state,['workflow_key','customer_id','alert_key','ticket_id','version','state','ticket_status'])
            ||$state['workflow_key']!==$expected['workflow_key']||$state['customer_id']!==$expected['customer_id']
            ||$state['alert_key']!==$expected['alert_key']||$state['ticket_id']!==$expected['ticket_id']
            ||!is_int($state['version'])||$state['version']<$expected['expected_version']
            ||!in_array($state['state'],['working','needs_human','human_owned','resolved','closed_no_action'],true)
            ||($state['state']==='closed_no_action' && $state['ticket_status']!=='resolved')
            ||!in_array($state['ticket_status'],['open','in_progress','waiting','resolved'],true))throw new CustomerPortalRefused('support_status_unavailable',409);
        if($state['ticket_status']!=='resolved'&&in_array($state['state'],['human_owned','working'],true))throw new CustomerPortalRefused('support_busy',409);
    }
}
