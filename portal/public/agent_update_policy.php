<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/update_policy.php';
enforce_https();
$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('POST required.'); }
csrf_check();
if (!in_array($_POST['action'] ?? '', ['hold', 'resume'], true)) { http_response_code(400); exit('Invalid policy action.'); }
$id = filter_var($_POST['agent_id'] ?? '', FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(400); exit('Invalid device.'); }
$q = db()->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? AND is_archived=0');
$q->execute([tenant_require(), $id]);
$agent = $q->fetch(PDO::FETCH_ASSOC);
if (!is_array($agent)) { http_response_code(404); exit('Device not found.'); }
try {
    agent_update_change(db(), $id, (int)$user['id'], (string)($_POST['revision'] ?? ''),
        (string)($_POST['action'] ?? ''), (string)($_POST['reason'] ?? ''));
    $_SESSION['mp_flash'] = ['ok', ($_POST['action'] ?? '') === 'hold'
        ? 'Updates are held until an administrator resumes them. An upgrade already executing may finish.'
        : 'Updates resumed. This computer follows the current published release policy when it checks in.'];
} catch (Throwable $e) {
    $_SESSION['mp_flash'] = ['err', $e instanceof PDOException ? 'Update policy could not be saved.' : $e->getMessage()];
}
$page = in_array(mp_agent_platform($agent), ['linux', 'macos'], true) ? 'native_device.php' : 'agent.php';
header('Location: ' . $page . '?id=' . $id . '&tab=details#agent-update');
