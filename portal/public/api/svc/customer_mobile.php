<?php
declare(strict_types=1);
require_once __DIR__.'/../../../lib/bootstrap.php';
require_once __DIR__.'/../../../lib/customer_mobile.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
try {
    enforce_https();
    if ((cfg('customer_mobile', [])['enabled'] ?? false) !== true) throw new CustomerPortalRefused('connection_unavailable', 503);
    $config = mp_cp_config(cfg('customer_portal', []));
    $body = file_get_contents('php://input', false, null, 0, 4097);
    if (!is_string($body)) throw new CustomerPortalRefused('invalid_request', 400);
    mp_mobile_auth(db(), $config, $body, $_SERVER, time());
    $result = mp_mobile_handle(db(), $config, mp_mobile_request($body));
    echo json_encode(['contract'=>MP_MOBILE_CONTEXT,'ok'=>true,'result'=>$result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (CustomerPortalRefused $e) {
    http_response_code($e->status); echo json_encode(['ok'=>false,'reason'=>$e->reason], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503); echo '{"ok":false,"reason":"service_unavailable"}';
}
