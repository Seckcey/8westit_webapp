<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/auth.php';
require_once __DIR__.'/../../lib/tenancy.php';
require_once __DIR__.'/../../lib/westy_runbook_queue.php';

enforce_https();
session_start_secure();
header('Cache-Control: no-store');
$json = false;
foreach (explode(',', $_SERVER['HTTP_ACCEPT'] ?? '') as $range) {
    if (strtolower(trim(explode(';',$range,2)[0])) === 'application/json' && !preg_match('/;\s*q\s*=\s*0(?:\.0*)?\s*(?:;|$)/i',$range)) {
        $json = true;
        break;
    }
}
$respond = static function (int $status, string $message) use ($json): never {
    if ($json) {
        if ($status === 303) json_out(['ok'=>true]);
        json_err($message, $status);
    }
    if ($status === 303 || in_array($status,[403,404,409],true)) {
        $_SESSION['westy_runbook_flash'] = [$status === 303 ? 'ok' : 'err', $message];
        header('Location: ../westy.php#westy-runbooks', true, 303);
        exit;
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $respond(405, 'POST required.');
}
$user = current_user();
if (!$user) $respond(401, 'Sign in to continue.');
if (($user['role'] ?? '') !== 'admin') $respond(403, 'Only administrators can change runbooks.');
$type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($type !== 'application/x-www-form-urlencoded' || $_FILES) $respond(400, 'Invalid form.');
// Give an expired form the same redirect as other denials before the shared CSRF guard exits.
$sent = $_POST['csrf'] ?? '';
$expected = $_SESSION['csrf'] ?? '';
if (!is_string($sent) || !is_string($expected) || $expected === '' || !hash_equals($expected,$sent)) {
    $respond(403, 'Your form expired. Reload Westy and try again.');
}
csrf_check();
// PHP normalizes field names and collapses duplicates. Check the three wire fields as well.
$stream = PHP_SAPI === 'cli' ? 'php://stdin' : 'php://input';
$raw = file_get_contents($stream, false, null, 0, 513);
$form = [];
if (!is_string($raw) || strlen($raw) > 512 || preg_match('/%(?![0-9a-f]{2})/i', $raw)) $respond(400, 'Invalid form.');
foreach (explode('&', $raw) as $pair) {
    $parts = explode('=', $pair, 2);
    $key = urldecode($parts[0]);
    if (count($parts) !== 2 || isset($form[$key]) || !in_array($key, ['csrf','id','action'], true)) $respond(400, 'Invalid form.');
    $form[$key] = urldecode($parts[1]);
}
if (count($form) !== 3 || $form !== $_POST || !in_array($form['action'], ['withdraw','allow_again'], true)) $respond(400, 'Invalid form.');
$id = filter_var($form['id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($id === false || (string)$id !== $form['id']) $respond(400, 'Invalid runbook.');
$tenantId = tenant_require();
$userId = (int)$user['id'];
$action = $form['action'];
try {
    $status = mp_active_tenant_write(db(), $tenantId, static function (PDO $pdo) use ($tenantId,$userId,$id,$action) {
        // Keep the signed-in administrator's membership current through the guarded change.
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR SHARE' : '';
        $member = tenant_query($pdo, 'SELECT role FROM users WHERE tenant_id=? AND id=? AND is_active=1'.$lock,
            [$tenantId,$userId], $tenantId);
        if ($member->fetchColumn() !== 'admin') return 403;
        $status = mp_westy_runbook_change($pdo, $tenantId, $userId, $id, $action);
        if ($status === 303) audit($userId, null, 'westy_runbook_action', 'id='.$id.' action='.$action);
        return $status;
    });
} catch (PDOException|TenantLifecycleInvalid $error) {
    $respond(503, 'The runbook could not be changed.');
}
$respond($status, match ($status) {
    303 => $action === 'withdraw' ? 'Runbook withdrawn.' : 'Runbook queued to be drafted again.',
    403 => 'Only administrators can change runbooks.',
    404 => 'Runbook not found.',
    409 => 'The runbook has changed. Reload the Westy page.',
});
