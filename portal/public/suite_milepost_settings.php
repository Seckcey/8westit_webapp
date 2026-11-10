<?php
/** Fixed private original-principal settings boundary; no browser session fallback. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/suite_milepost_settings.php';
enforce_https();
security_headers();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST'); throw new MpSuiteSettingsException('invalid_request', 405);
    }
    if (strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
        throw new MpSuiteSettingsException('invalid_request', 415);
    }
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($authorization) || strlen($authorization) > 16400
        || preg_match('/\ABearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\z/D', $authorization, $matches) !== 1) {
        throw new MpSuiteSettingsException('sign_in', 401);
    }
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MP_SUITE_SETTINGS_BODY_BYTES) throw new MpSuiteSettingsException('invalid_request', 413);
    $body = file_get_contents('php://input', false, null, 0, MP_SUITE_SETTINGS_BODY_BYTES + 1);
    if (!is_string($body)) throw new MpSuiteSettingsException('invalid_request', 400);
    $response = mp_suite_settings_dispatch(db(), $matches[1], $body);
    $status = 200;
} catch (MpSuiteSettingsException $error) {
    $response = ['ok'=>false, 'reason'=>$error->reason];
    $status = $error->status;
} catch (Throwable) {
    error_log('[suite-milepost-settings] settings_unavailable');
    $response = ['ok'=>false, 'reason'=>'settings_unavailable'];
    $status = 503;
}
// json_out() reapplies the general same-origin referrer policy; keep this private boundary's policy.
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($response, JSON_UNESCAPED_SLASHES);
