<?php
/** JSON original-principal boundary; no local session admission or cookie fallback. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/suite_client_company.php';
enforce_https();
security_headers();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST'); throw new MpCustomerMetadataException('invalid_request',405);
    }
    if (strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') throw new MpCustomerMetadataException('invalid_request',415);
    $authorization=$_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($authorization) || strlen($authorization)>16400
        || preg_match('/\ABearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\z/D',$authorization,$matches)!==1) throw new MpCustomerMetadataException('sign_in',401);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>8192) throw new MpCustomerMetadataException('invalid_request',413);
    $body=file_get_contents('php://input',false,null,0,8193);
    if (!is_string($body)) throw new MpCustomerMetadataException('invalid_request',400);
    $request=mp_client_company_decode($body);
    json_out(mp_client_company_dispatch(db(),$matches[1],$request));
} catch (MpCustomerMetadataException $error) {
    json_out(['ok'=>false,'reason'=>$error->reason],$error->status);
} catch (Throwable) {
    error_log('[client-company] projection_unavailable');
    json_out(['ok'=>false,'reason'=>'projection_unavailable'],503);
}
