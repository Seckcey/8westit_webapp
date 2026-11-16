<?php
declare(strict_types=1);
require_once __DIR__.'/../../../lib/bootstrap.php';
require_once __DIR__.'/../../../lib/tenancy.php';
require_once __DIR__.'/../../../lib/desktop_service.php';
require_once __DIR__.'/../../../lib/desktop_http.php';
enforce_https();desktop_http_headers();
try{
    $body=desktop_http_body(131072);desktop_service_auth(db(),$body,$_SERVER,time());
    $request=desktop_http_request($body);
    $action=is_string($request['action']??null)?$request['action']:'';
    desktop_http_cleanup_gate($action);
    // Stop/read-only receipts must survive a missing or failed volatile mount.
    if(!in_array($action,['preview','stop','sign_out','state','result','shell_result','shell_cancel','shell_preferences','terminal_result','terminal_cancel','terminal_preferences','control_result','control_cancel'],true))desktop_transient_prune();
    $result=desktop_service_dispatch(db(),$request);
    echo json_encode(['contract'=>MP_DESKTOP_SERVICE_CONTEXT,'ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR);
}catch(Throwable $error){desktop_http_fail($error);}
