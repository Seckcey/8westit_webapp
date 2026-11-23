<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/auth.php';
require_once __DIR__.'/../../lib/tenancy.php';
require_once __DIR__.'/../../lib/westy_runbook_queue.php';

enforce_https();
session_start_secure();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_err('POST required.', 405);
}
$user = current_user();
if (!$user) json_err('Sign in to continue.', 401);
if (($user['role'] ?? '') !== 'admin') json_err('Only administrators can change runbooks.', 403);
$type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($type !== 'application/x-www-form-urlencoded' || $_FILES) json_err('Invalid form.', 400);
csrf_check();
// PHP normalizes field names and collapses duplicates. Check the three wire fields as well.
$stream = PHP_SAPI === 'cli' ? 'php://stdin' : 'php://input';
$raw = file_get_contents($stream, false, null, 0, 513);
$form = [];
if (!is_string($raw) || strlen($raw) > 512 || preg_match('/%(?![0-9a-f]{2})/i', $raw)) json_err('Invalid form.', 400);
foreach (explode('&', $raw) as $pair) {
    $parts = explode('=', $pair, 2);
    $key = urldecode($parts[0]);
    if (count($parts) !== 2 || isset($form[$key]) || !in_array($key, ['csrf','id','action'], true)) json_err('Invalid form.', 400);
    $form[$key] = urldecode($parts[1]);
}
if (count($form) !== 3 || $form !== $_POST || !in_array($form['action'], ['withdraw','allow_again'], true)) json_err('Invalid form.', 400);
$id = filter_var($form['id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($id === false || (string)$id !== $form['id']) json_err('Invalid runbook.', 400);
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
    json_err('The runbook could not be changed.', 503);
}
if ($status === 403) json_err('Only administrators can change runbooks.', 403);
if ($status === 404) json_err('Runbook not found.', 404);
if ($status === 409) json_err('The runbook has changed. Reload the Westy page.', 409);
header('Location: ../westy.php#westy-runbooks', true, 303);
