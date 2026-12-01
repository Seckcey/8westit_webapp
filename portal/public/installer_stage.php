<?php
/** A ticket can report an install stage during grace. It cannot obtain installer media or a key here. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/installer_funnel.php';
foreach (id_no_store_headers() as $header) header($header);
enforce_https();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_out(['ok'=>false],405);
}
$ticket = id_extract_install_ticket($_SERVER);
$secret = cfg('app_secret','');
$attempt = id_app_secret_ok($secret) ? mp_if_attempt(id_derive_subkey($secret),$ticket) : null;
if ($attempt === null || !mp_if_in_grace($attempt,time()) || ($owner = mp_if_owner($attempt)) === null) {
    json_out(['ok'=>false],401);
}
$body = file_get_contents('php://input',false,null,0,2049);
$fields = is_string($body) ? mp_if_parse_stage($body) : null;
if ($fields === null) json_out(['ok'=>false],400);
$status = mp_if_record($attempt,$owner,'installer_stage',$fields);
if ($status !== 204) json_out(['ok'=>false],$status);
security_headers();
http_response_code(204);
