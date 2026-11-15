<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/native_workspace.php';
require_once __DIR__ . '/../lib/native_westy.php';
enforce_https();
$user = require_login();
if (!in_array($user['role'] ?? '', ['admin', 'tech'], true)) { http_response_code(403); exit('Staff access required.'); }
header('Cache-Control: no-store');
$id = (int)($_GET['id'] ?? 0);
$q = tenant_prepare(db(), 'SELECT a.*,c.name AS client_name FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=? WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0');
$q->execute([tenant_require(), tenant_require(), $id]);
$agent = $q->fetch(PDO::FETCH_ASSOC);
if (!is_array($agent) || !in_array(mp_agent_platform($agent), ['linux', 'macos'], true)) { http_response_code(404); exit('Computer not found.'); }
$platform = mp_agent_platform($agent);
// An old section link lands on its section: Services is part of Run now, and Performance part of Details.
$tabAlias = ['services' => ['run', 'services'], 'performance' => ['details', 'performance']][(string)($_GET['tab'] ?? '')] ?? null;
if ($tabAlias !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Location: native_device.php?id=' . $id . '&tab=' . $tabAlias[0] . '#' . $tabAlias[1]);
    exit;
}
$flash = null;
$advice = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'westy_advice') {
            $selectedEvidence = [];
            if (($_POST['share_health'] ?? '') === '1') {
                $preview = $_SESSION['native_westy_previews'][(string)($_POST['preview_key'] ?? '')] ?? null;
                if (!is_array($preview) || $preview['expires_at'] < time() || $preview['tenant_id'] !== tenant_require() || $preview['client_id'] !== (int)$agent['client_id'] || $preview['agent_id'] !== $id || $preview['user_id'] !== (int)$user['id']) throw new RuntimeException('The health preview expired or the device ownership changed. Review the current preview and try again.');
                $selectedEvidence = $preview['evidence'];
            }
            $advice = mp_native_westy_recommend(db(), $agent, $user, (string)($_POST['problem'] ?? ''), $selectedEvidence);
        } else {
        $op = (string)($_POST['operation'] ?? '');
        $args = [];
        if ($op === 'command') $args['script'] = (string)($_POST['script'] ?? '');
        if ($op === 'service_control') $args = ['name' => (string)($_POST['service_name'] ?? ''), 'action' => (string)($_POST['service_action'] ?? '')];
        if ($op === 'reboot') $args = ['delay_seconds' => 60];
        if ($op === 'logs') {
            $args = ['lines' => 100];
            if ($platform === 'linux' && trim((string)($_POST['unit'] ?? '')) !== '') $args['unit'] = trim((string)$_POST['unit']);
        }
        if ($op === 'package_install') {
            $selection = trim((string)($_POST['packages'] ?? ''));
            $args = $platform === 'linux' ? ['packages' => preg_split('/\s+/', $selection, -1, PREG_SPLIT_NO_EMPTY)] : ['kind' => 'softwareupdate', 'label' => $selection, 'restart' => 'never'];
        }
        $payload = ['schema' => 'milepost.native_job.v1', 'operation' => $op, 'args' => $args];
        if ($op === 'command') $payload['timeout_seconds'] = filter_var($_POST['timeout'] ?? 60, FILTER_VALIDATE_INT) ?: 60;
        $jobId = mp_native_request(db(), $id, (int)$user['id'], (string)($_POST['request_key'] ?? ''), $payload, (string)($_POST['confirmation'] ?? ''));
        $_SESSION['mp_flash'] = ['ok', 'Request sent. This computer will report its progress in Activity.'];
        header('Location: native_device.php?id=' . $id . '&tab=activity&job=' . $jobId . '#result-' . $jobId); exit;
        }
    } catch (InvalidArgumentException|RuntimeException $e) { $flash = ['err', $e instanceof PDOException ? 'Operation could not be queued.' : $e->getMessage()]; }
    catch (Throwable $e) { $flash = ['err', 'Operation could not be queued.']; }
}
if (!$flash && isset($_SESSION['mp_flash'])) { $flash = $_SESSION['mp_flash']; unset($_SESSION['mp_flash']); }
$snapshot = null; $history = []; $trends = []; $openAlerts = []; $unavailable = false;
try {
    $snapshot = mp_native_snapshot(db(), $id);
    $h = tenant_prepare(db(), 'SELECT j.id,j.status,j.exit_code,j.output,j.created_at,j.finished_at,r.operation FROM native_job_requests r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=? AND r.client_id=? ORDER BY j.id DESC LIMIT 30');
    $h->execute([tenant_require(), $id, (int)$agent['client_id']]); $history = $h->fetchAll(PDO::FETCH_ASSOC);
    if (native_auto_update_storage_ready(db())) {
      try {
        $h = tenant_prepare(db(), "SELECT j.id,j.status,j.exit_code,j.output,j.created_at,j.finished_at,'agent_update' AS operation FROM agent_auto_updates r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=? AND r.client_id=? ORDER BY j.id DESC LIMIT 30");
        $h->execute([tenant_require(), $id, (int)$agent['client_id']]);
        $history = array_merge($history, $h->fetchAll(PDO::FETCH_ASSOC));
        usort($history, static fn(array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);
        $history = array_slice($history, 0, 30);
      } catch (Throwable $e) { /* Update tracking must not hide unrelated telemetry or diagnostics. */ }
    }
    $t = tenant_prepare(db(), "SELECT s.metric_key,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(s.sampled_at)/600)*600) AS sampled_at,AVG(s.value) AS v FROM agent_metric_samples s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=? JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id AND n.client_id=a.client_id WHERE s.agent_id=? AND s.metric_key IN ('cpu','mem') AND s.instance='' AND s.sampled_at>=n.binding_since AND s.sampled_at > DATE_SUB(NOW(),INTERVAL 24 HOUR) GROUP BY s.metric_key,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(s.sampled_at)/600)*600) ORDER BY sampled_at LIMIT 288");
    $t->execute([tenant_require(), $id]); $trends = $t->fetchAll(PDO::FETCH_ASSOC);
    $alerts = tenant_prepare(db(), 'SELECT l.severity,l.message,l.opened_at,l.metric_key,l.instance FROM alerts l JOIN agents a ON a.id=l.agent_id AND a.tenant_id=? JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id AND n.client_id=a.client_id WHERE l.agent_id=? AND l.opened_at>=n.binding_since AND l.status IN ("open","acked") ORDER BY l.opened_at DESC LIMIT 20');
    $alerts->execute([tenant_require(), $id]); $openAlerts = $alerts->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $unavailable = true; }
$csrf = csrf_token();
$healthPreview = mp_native_westy_health_evidence($snapshot);
$previewKey = bin2hex(random_bytes(16));
$_SESSION['native_westy_previews'] = array_slice(array_filter($_SESSION['native_westy_previews'] ?? [], static fn($p) => is_array($p) && ($p['expires_at'] ?? 0) >= time()), -9, null, true);
$_SESSION['native_westy_previews'][$previewKey] = ['tenant_id'=>tenant_require(),'client_id'=>(int)$agent['client_id'],'agent_id'=>$id,'user_id'=>(int)$user['id'],'expires_at'=>time()+900,'evidence'=>$healthPreview];
$inventory = []; $inventoryAt = null;
try {
    $inv = tenant_prepare(db(), 'SELECT i.data_json,i.updated_at FROM inventory i JOIN agents a ON a.id=i.agent_id AND a.tenant_id=? LEFT JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id WHERE a.id=? AND a.client_id=? AND (n.agent_id IS NULL OR (n.client_id=a.client_id AND i.updated_at>=n.binding_since))');
    $inv->execute([tenant_require(),$id,(int)$agent['client_id']]);
    $row=$inv->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) { $inventory=json_decode($row['data_json'],true)?:[]; $inventoryAt=$row['updated_at']; }
} catch (Throwable $e) { $unavailable=true; }
// The head's Connect on a Mac: the central decision over the latest receipt, the same tenant-scoped read the
// Windows page and remote.php make. Linux has no remote access. A read that fails offers no Connect.
$remoteDecision = ['launch_allowed' => false];
if ($platform === 'macos') {
    try { $remoteDecision = mp_remote_access_decision($agent, mp_remote_latest_receipt(db(), tenant_require(), $id), agent_is_online($agent)); }
    catch (Throwable $e) { $remoteDecision = ['launch_allowed' => false]; }
}
$tab = (string)($_GET['tab'] ?? 'overview');
$selectedJob = (int)($_GET['job'] ?? 0);
// Native job results poll our tenant-scoped endpoint. Keep external scripts and connections blocked.
layout_header($agent['display_name'] ?: $agent['hostname'], $user, true, true, '', true);
echo '<link rel="stylesheet" href="assets/css/computer.css?v=' . e(MP_ASSET_VER) . '-c13">';
mp_native_workspace(compact('agent','user','flash','snapshot','history','trends','openAlerts','unavailable','csrf','healthPreview','previewKey','advice','inventory','inventoryAt','tab','selectedJob','remoteDecision'));
layout_footer(true);
