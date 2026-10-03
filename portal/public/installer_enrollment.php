<?php
/** Fixed, ticket-authenticated POST. No credentials, device IDs or customer names in responses/logs. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/installer_enrollment.php';
foreach(id_no_store_headers() as $header)header($header);
try{
    enforce_https();tenant_mode();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new CustomerPortalRefused('unavailable',405);
    if(!id_app_secret_ok(cfg('app_secret','')))throw new CustomerPortalRefused('unavailable',401);
    $ticket=id_extract_install_ticket($_SERVER);
    $keyId=$ticket===null?null:id_verify_install_ticket(id_derive_subkey((string)cfg('app_secret','')),$ticket,time());
    if($keyId===null)throw new CustomerPortalRefused('unavailable',401);
    $body=file_get_contents('php://input',false,null,0,4097);
    if(!is_string($body))throw new CustomerPortalRefused('unavailable',400);
    $result=mp_ie_check(db(),$keyId,mp_ie_request($body),time());
    json_out(['ok'=>true]+$result);
}catch(CustomerPortalRefused $e){json_out(['ok'=>false,'reason'=>$e->reason==='existing_identity'?'existing_identity':'unavailable'],$e->status);}
catch(Throwable){json_out(['ok'=>false,'reason'=>'unavailable'],503);}
