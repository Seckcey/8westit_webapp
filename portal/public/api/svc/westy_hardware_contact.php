<?php
/** Signed read-only current device contact. No session or recipient fallback. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/westy_hardware.php';
enforce_https();
header('Content-Type: application/json');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');http_response_code(405);exit;}
    if(strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]))!=='application/json')throw new InvalidArgumentException('invalid_request');
    $body=file_get_contents('php://input',false,null,0,8193);
    if(!is_string($body)||strlen($body)>8192)throw new InvalidArgumentException('invalid_request');
    $secret=westy_workflow_config()['hmac_secret']??'';
    if(!is_string($secret)||strlen($secret)<32)throw new RuntimeException('contact_unavailable');
    mp_hw_contact_auth($body,$_SERVER,$secret,time());
    $request=mp_hw_contact_request(mp_hw_json($body,8192));
    $pdo=db();
    if($pdo->inTransaction())throw new RuntimeException('contact_unavailable');
    $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
    try{$result=mp_hw_resolve_contact($pdo,$request,time());}finally{if($pdo->inTransaction())$pdo->rollBack();}
    $response=json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);$ts=(string)time();
    header('X-8W-Service: milepost-workflow');header('X-8W-Timestamp: '.$ts);
    header('X-8W-Signature: '.mp_hw_contact_signature($response,$ts,$secret,true));
    echo $response;
}catch(InvalidArgumentException|JsonException){http_response_code(400);echo '{"ok":false,"error":"invalid_request"}';}
catch(Throwable $e){http_response_code($e->getMessage()==='unauthorized'?401:503);echo '{"ok":false,"error":"contact_unavailable"}';}
