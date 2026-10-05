<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/auth.php';
require_once __DIR__.'/../../lib/tenancy.php';
require_once __DIR__.'/../../lib/desktop_sessions.php';
require_once __DIR__.'/../../lib/desktop_http.php';
enforce_https();desktop_http_headers();
try{
    $body=desktop_http_body(4096);$agent=require_agent();
    tenant_bind(tenant_of_agent($agent));
    desktop_http_cleanup_gate('pair');
    desktop_transient_prune();
    echo json_encode(desktop_pair(db(),$agent,desktop_http_request($body)),JSON_THROW_ON_ERROR);
}catch(Throwable $error){desktop_http_fail($error);}
