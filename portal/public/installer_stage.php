<?php
/** Authenticate the reporting source before reading its stage or touching the audit log. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/installer_funnel.php';
require_once __DIR__.'/../lib/enroll_token.php';
foreach (id_no_store_headers() as $header) header($header);
enforce_https();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_out(['ok'=>false],405);
}
$ticket = id_extract_install_ticket($_SERVER);
$secret = cfg('app_secret','');
if (!id_app_secret_ok($secret)) json_out(['ok'=>false],401);
$src = 'bootstrap';
if ($ticket !== null) {
    $attempt = mp_if_attempt(id_derive_subkey($secret),$ticket);
    if ($attempt === null || !mp_if_in_grace($attempt,time()) || ($owner = mp_if_owner($attempt)) === null) json_out(['ok'=>false],401);
} else {
    $token = mp_et_from_authorization($_SERVER);
    $id = $token === null ? null : mp_et_verify($secret, $token);
    if ($id === null) json_out(['ok'=>false],401);
    $src = 'agent';
    $attempt = ['src'=>$src, 'kid'=>$id];
    $owner = mp_if_owner($attempt, true);
    if ($owner === null) json_out(['ok'=>false],401);
}
$body = file_get_contents('php://input',false,null,0,2049);
$fields = is_string($body) ? mp_if_parse_stage($body, $src) : null;
if ($fields === null) json_out(['ok'=>false],400);
if ($src === 'agent') {
    $attempt['dl'] = mp_et_attempt($secret, $id, $fields['agent_uid']);
    unset($fields['agent_uid']);
}
$status = mp_if_record($attempt,$owner,'installer_stage',$fields);
if ($status !== 204) json_out(['ok'=>false],$status);
security_headers();
http_response_code(204);
