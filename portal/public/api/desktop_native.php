<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/bootstrap.php';
require_once __DIR__.'/../../lib/tenancy.php';
require_once __DIR__.'/../../lib/desktop_native.php';
require_once __DIR__.'/../../lib/desktop_http.php';
enforce_https();desktop_http_headers();
try{
    $body=desktop_http_body(4000000);
    $header=$_SERVER['HTTP_AUTHORIZATION']??'';
    if(!is_string($header)||preg_match('/\ABearer ([a-f0-9]{64})\z/D',$header,$matches)!==1)throw new DesktopRefused('unauthorized',401);
    echo json_encode(desktop_native_dispatch(db(),$matches[1],desktop_http_request($body)),JSON_THROW_ON_ERROR);
}catch(Throwable $error){desktop_http_fail($error);}
