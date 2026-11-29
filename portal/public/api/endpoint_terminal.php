<?php
declare(strict_types=1);
$requestAt=$_SERVER['REQUEST_TIME_FLOAT']??microtime(true);
require_once __DIR__.'/../../lib/auth.php';
require_once __DIR__.'/../../lib/tenancy.php';
require_once __DIR__.'/../../lib/desktop_http.php';
require_once __DIR__.'/../../lib/endpoint_terminal.php';
enforce_https();desktop_http_headers();
try{
    $body=desktop_http_body(1048576);$agent=require_agent();
    tenant_bind(tenant_of_agent($agent));
    $request=desktop_http_request($body);
    desktop_http_cleanup_gate(is_string($request['operation']??null)?$request['operation']:'');
    echo json_encode(endpoint_terminal_agent(db(),$agent,$request,$requestAt),JSON_THROW_ON_ERROR);
}catch(Throwable $error){desktop_http_fail($error);}
