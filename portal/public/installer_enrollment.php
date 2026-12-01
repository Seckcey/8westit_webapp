<?php
/** Fixed, ticket-authenticated POST. No credentials, device IDs or customer names in responses/logs. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/installer_enrollment.php';
require_once __DIR__.'/../lib/installer_funnel.php';
foreach(id_no_store_headers() as $header)header($header);
$attempt = null;
$phase = 'preflight';
$record = static function (string $result) use (&$attempt,&$phase): void {
    mp_if_after_response($attempt,'installer_enrollment_check',['phase'=>$phase,'result'=>$result]);
};
try{
    enforce_https();tenant_mode();
    $ticket=id_extract_install_ticket($_SERVER);
    $secret=cfg('app_secret','');
    $subkey=id_app_secret_ok($secret)?id_derive_subkey($secret):null;
    $attempt=$subkey===null?null:mp_if_attempt($subkey,$ticket);
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new CustomerPortalRefused('unavailable',405);
    if($subkey===null)throw new CustomerPortalRefused('unavailable',401);
    $keyId=$ticket===null?null:id_verify_install_ticket($subkey,$ticket,time());
    // Even a refused authentic ticket may label its phase, never its proof or device identity.
    $body=$attempt===null?false:file_get_contents('php://input',false,null,0,4097);
    $decoded = is_string($body) ? json_decode($body,true,8) : null;
    if (is_array($decoded) && ($decoded['phase'] ?? null) === 'verify') $phase = 'verify';
    if($keyId===null)throw new CustomerPortalRefused('unavailable',401);
    if(!is_string($body))throw new CustomerPortalRefused('unavailable',400);
    $result=mp_ie_check(db(),$keyId,mp_ie_request($body),time());
    $record('ok');
    json_out(['ok'=>true]+$result);
}catch(CustomerPortalRefused $e){
    $reason=$e->reason==='existing_identity'?'existing_identity':'unavailable';
    $record($reason);
    json_out(['ok'=>false,'reason'=>$reason],$e->status);
}catch(Throwable){$record('unavailable');json_out(['ok'=>false,'reason'=>'unavailable'],503);}
