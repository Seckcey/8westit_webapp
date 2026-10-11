<?php
/** Canonical read-only staff visibility callback for the Safeharbor feedback consumer. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/westy_feedback.php';
enforce_https();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST'); json_out(['ok'=>false,'reason'=>'method'],405); }
try {
    if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json') throw new MpFeedbackException('invalid_request',415);
    $authorization=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if (!is_string($authorization) || strlen($authorization)>16400 || preg_match('/\ABearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\z/D',$authorization,$matches)!==1) {
        throw new MpFeedbackException('sign_in',401);
    }
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>128) throw new MpFeedbackException('invalid_request',413);
    $body=file_get_contents('php://input',false,null,0,129);
    if (!is_string($body) || strlen($body)>128) throw new MpFeedbackException('invalid_request',413);
    mp_feedback_scope_request($body);
    json_out(mp_feedback_scope_reply(db(),$matches[1]));
} catch (MpFeedbackException $error) { json_out(['ok'=>false,'reason'=>$error->reason],$error->status); }
catch (Throwable) { error_log('[milepost-feedback-scope] request_failed'); json_out(['ok'=>false,'reason'=>'scope_unavailable'],503); }
