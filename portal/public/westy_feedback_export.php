<?php
/** Same reviewer, projection and filters as the existing Westy hub; a bounded CSV download. */
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/westy_feedback.php';
enforce_https();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD']??'')!=='GET') { header('Allow: GET'); http_response_code(405); exit; }
$user=require_login();
if (!in_array($user['role']??'',['admin','tech'],true)) { http_response_code(403); exit('Reply feedback is available only to authorized support staff.'); }
try {
    $tenantId=tenant_require(); $query=mp_feedback_query($_GET);
    $actor=mp_feedback_current_actor($user,$tenantId);
    $data=mp_feedback_read($actor,$query,true);
    $freshUser=require_login();
    if (mp_feedback_current_actor($freshUser,tenant_require())!==$actor) throw new MpFeedbackException('scope_changed',409);
    mp_feedback_check_customers($data,mp_feedback_scope_customers(db(),$tenantId));
    $export=mp_feedback_csv($data,$query);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.mp_feedback_export_filename($query).'"');
    header('X-Feedback-Exported-Count: '.$export['count']);
    header('X-Feedback-Row-Cap: '.MP_FEEDBACK_EXPORT_ROWS);
    header('X-Feedback-Truncated: '.($export['truncated']?'true':'false'));
    echo $export['body'];
} catch (InvalidArgumentException $error) { http_response_code(400); header('Content-Type: text/plain; charset=UTF-8'); echo $error->getMessage(); }
catch (MpFeedbackException $error) { http_response_code($error->status); header('Content-Type: text/plain; charset=UTF-8'); echo mp_feedback_error_message($error->reason); }
catch (RuntimeException $error) { http_response_code(503); header('Content-Type: text/plain; charset=UTF-8'); echo mp_feedback_error_message($error->getMessage()); }
catch (Throwable) { http_response_code(503); header('Content-Type: text/plain; charset=UTF-8'); echo mp_feedback_error_message('feedback_unavailable'); }
