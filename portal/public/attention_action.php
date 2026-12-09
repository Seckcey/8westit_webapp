<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/alert_ignore.php';
enforce_https();
$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('POST required'); }
csrf_check();
$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);
$scope = $_POST['scope'] ?? '';
if (!in_array($scope, ['once', 'device', 'client'], true)) $scope = '';
$role = $user['role'] ?? '';
$clientScopeDenied = false;
if ($action === 'ignore' && $scope === 'client') {
    $clientScopeDenied = $role !== 'admin';
} elseif (!in_array($role, ['admin','tech'], true)) {
    http_response_code(403);
    exit('Operator access required');
}
$tid = tenant_require();
$actorId = (int)$user['id'];
$closed = 0;
try {
    $ok = $action === 'restore'
        ? alert_ignore_restore(db(),$tid,$id,$actorId)
        : ($action === 'ignore' && !$clientScopeDenied && alert_ignore_save(db(),$tid,$id,$scope,$actorId,$clientScopeDenied,$closed));
    if ($clientScopeDenied) {
        audit($actorId, null, 'alert_ignore_denied', 'id=' . $id . ' scope=client');
    } elseif ($ok) {
        $detail = 'id=' . $id;
        if ($scope !== '') $detail .= ' scope=' . $scope;
        if ($action === 'ignore') $detail .= ' closed=' . $closed;
        audit($actorId, null, 'alert_ignore_' . $action, $detail);
    }
} catch (Throwable $e) { $ok = false; }
if ($clientScopeDenied) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Only an active administrator can ignore alerts for an entire client.');
}
$_SESSION['attention_notice'] = ['tenant_id'=>$tid,'message'=>$ok ? ($action === 'restore' ? 'Ignore removed. Matching active alerts can appear again.' : 'Alert ignored. Monitoring and history are retained.') : 'The change could not be saved. Refresh and try again.'];
header('Location: work_queue.php' . ($action === 'restore' ? '?view=ignored' : ''),true,303);
