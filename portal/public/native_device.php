<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/native_view.php';
require_once __DIR__ . '/../lib/native_westy.php';
enforce_https();
$user = require_login();
if (!in_array($user['role'] ?? '', ['admin', 'tech'], true)) { http_response_code(403); exit('Staff access required.'); }
header('Cache-Control: no-store');
$id = (int)($_GET['id'] ?? 0);
$q = tenant_prepare(db(), 'SELECT a.id,a.tenant_id,a.client_id,a.hostname,a.display_name,a.os_name,a.agent_version,a.capabilities_json,c.name AS client_name FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=? WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0');
$q->execute([tenant_require(), tenant_require(), $id]);
$agent = $q->fetch(PDO::FETCH_ASSOC);
if (!is_array($agent) || !in_array(mp_agent_platform($agent), ['linux', 'macos'], true)) { http_response_code(404); exit('Device not found.'); }
$platform = mp_agent_platform($agent);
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
        $_SESSION['mp_flash'] = ['ok', 'Operation queued as job #' . $jobId . '. The result will appear after the agent reports it.'];
        header('Location: native_device.php?id=' . $id . '#history'); exit;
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
    $trendSql = <<<'SQL'
SELECT s.metric_key,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(s.sampled_at)/600)*600) AS sampled_at,AVG(s.value) AS v FROM agent_metric_samples s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=? JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id AND n.client_id=a.client_id WHERE s.agent_id=? AND s.metric_key IN ('cpu','mem') AND s.instance='' AND s.sampled_at>=n.binding_since AND s.sampled_at > DATE_SUB(NOW(),INTERVAL 24 HOUR) GROUP BY s.metric_key,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(s.sampled_at)/600)*600) ORDER BY sampled_at LIMIT 288
SQL;
    $t = tenant_prepare(db(), $trendSql);
    $t->execute([tenant_require(), $id]); $trends = $t->fetchAll(PDO::FETCH_ASSOC);
    $alerts = tenant_prepare(db(), 'SELECT l.severity,l.message,l.opened_at FROM alerts l JOIN agents a ON a.id=l.agent_id AND a.tenant_id=? JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id AND n.client_id=a.client_id WHERE l.agent_id=? AND l.opened_at>=n.binding_since AND l.status IN ("open","acked") ORDER BY l.opened_at DESC LIMIT 20');
    $alerts->execute([tenant_require(), $id]); $openAlerts = $alerts->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $unavailable = true; }
$csrf = csrf_token();
$healthPreview = mp_native_westy_health_evidence($snapshot);
$previewKey = bin2hex(random_bytes(16));
$_SESSION['native_westy_previews'] = array_slice(array_filter($_SESSION['native_westy_previews'] ?? [], static fn($p) => is_array($p) && ($p['expires_at'] ?? 0) >= time()), -9, null, true);
$_SESSION['native_westy_previews'][$previewKey] = ['tenant_id'=>tenant_require(),'client_id'=>(int)$agent['client_id'],'agent_id'=>$id,'user_id'=>(int)$user['id'],'expires_at'=>time()+900,'evidence'=>$healthPreview];
$formStart = static function (string $op) use ($csrf): void { ?>
  <form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="operation" value="<?= e($op) ?>"><input type="hidden" name="request_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
<?php };
$approval = static function () use ($id): void { ?><label>Approve this device operation: type <b>RUN <?= $id ?></b><input name="confirmation" autocomplete="off" required pattern="RUN <?= $id ?>" placeholder="RUN <?= $id ?>"></label><?php };
layout_header('Native device management', $user, true, true);
?>
<div class="page-head"><h2><?= e($agent['display_name'] ?: $agent['hostname']) ?></h2><a href="agent.php?id=<?= $id ?>">Back to computer</a></div>
<p class="page-sub"><?= e($agent['client_name']) ?> · <?= $platform === 'macos' ? 'Mac' : 'Linux' ?> · Agent <?= e($agent['agent_version']) ?></p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>
<?php if ($unavailable): ?><div class="alert">Some management records are unavailable. No missing reading is treated as healthy.</div><?php endif; ?>
<?php mp_native_render_summary($agent, $snapshot); ?>
<section class="card"><h3>Work through a problem with Westy</h3>
<p>Westy can suggest another diagnostic check and propose an unprivileged repair script for your review.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="westy_advice"><input type="hidden" name="preview_key" value="<?= e($previewKey) ?>"><label>What is happening?<textarea name="problem" maxlength="2000" rows="3" required><?= e($_POST['problem'] ?? '') ?></textarea></label><p class="muted small">Your description goes to the configured assistant. You can paste a diagnostic excerpt here after checking it for secrets. Stored job output is never sent automatically.</p>
<?php if ($healthPreview): ?><details><summary>Preview the optional health readings</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:20rem;overflow:auto"><?= e(json_encode($healthPreview,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)) ?></pre></details><label><input type="checkbox" name="share_health" value="1">Include exactly these health readings with my description</label><?php endif; ?>
<button class="btn-ghost">Ask Westy</button></form>
<?php if ($advice): ?><p style="white-space:pre-wrap"><?= e($advice['summary']) ?></p><p><?= e($advice['rationale']) ?></p>
<?php if ($advice['next_check'] !== 'none'): $next = $advice['next_check']; $nextDecision = mp_native_operation_decision($agent,$next,$user['role'],mp_native_config()); $formStart($next); ?><button class="btn-primary"<?= $nextDecision['ok'] ? '' : ' disabled' ?>>Run requested check: <?= e(mp_native_operations()[$next]['label']) ?></button></form><?php endif; ?>
<?php if ($advice['shell_script'] !== ''): ?><p>Westy's proposed script appears in the command review below. Read the complete script before approving it. No action has been queued.</p><?php endif; ?>
<?php endif; ?></section>
<section class="card"><h3>Trends and alerts</h3>
<?php mp_native_render_trend($trends, 'cpu', 'CPU usage'); mp_native_render_trend($trends, 'mem', 'Memory usage'); ?>
<?php if (!$openAlerts): ?><p class="muted">No open alerts in the available records.</p><?php endif; ?>
<?php foreach ($openAlerts as $alert): ?><p><b><?= e(ucfirst($alert['severity'])) ?></b> · <?= e($alert['message']) ?> · <?= e($alert['opened_at']) ?> UTC</p><?php endforeach; ?>
<p class="muted small">CPU and memory alert after sustained pressure; disk thresholds use each real mount. Load, swap, failed services and unhealthy containers have native thresholds. Unknown observations do not open or resolve alerts.</p></section>
<section class="card"><h3>Diagnostics</h3><p>Collect current observations without changing the device. Logs are limited to the local agent's access.</p>
<?php foreach (['diagnostics', 'services', 'processes', 'package_scan', 'logs'] as $operation): $decision = mp_native_operation_decision($agent, $operation, $user['role'], mp_native_config()); $formStart($operation); ?>
  <?php if ($operation === 'logs' && $platform === 'linux'): ?><label>Optional systemd unit<input name="unit" maxlength="128" placeholder="example.service"></label><?php endif; ?>
  <button class="btn-ghost"<?= $decision['ok'] ? '' : ' disabled' ?>><?= e(mp_native_operations()[$operation]['label']) ?></button>
  <?php if (!$decision['ok']): ?><span class="muted small"><?= e($decision['reason']) ?></span><?php endif; ?></form>
<?php endforeach; ?></section>
<section class="card"><h3>Approved operations</h3><p>Each operation applies only to this computer. The local helper checks its own service and package policy again. A successful launch alone is not proof of a completed repair.</p>
<?php foreach (['command', 'service_control', 'package_install', 'reboot', 'agent_update'] as $operation): $decision = mp_native_operation_decision($agent, $operation, $user['role'], mp_native_config()); ?>
<details><summary><?= e(mp_native_operations()[$operation]['label']) ?></summary>
<?php if (!$decision['ok']): ?><p class="muted"><?= e($decision['reason']) ?></p><?php else: $formStart($operation); ?>
<?php if ($operation === 'command'): ?><p>Runs as a separate unprivileged account with no agent credentials. Do not include passwords, keys, or enrollment tokens.</p><label>Shell script<textarea name="script" rows="7" maxlength="32768" required spellcheck="false"><?= e($advice['shell_script'] ?? '') ?></textarea></label><label>Timeout in seconds<input type="number" name="timeout" min="1" max="300" value="60"></label><?php endif; ?>
<?php if ($operation === 'service_control'): ?><label>Approved service name<input name="service_name" maxlength="128" required></label><label>Action<select name="service_action"><option value="restart">Restart</option><option value="start">Start</option><option value="stop">Stop</option></select></label><?php endif; ?>
<?php if ($operation === 'package_install'): ?><label><?= $platform === 'linux' ? 'Approved package names, separated by spaces' : 'Exact softwareupdate label from the scan' ?><input name="packages" maxlength="2048" required></label><p class="muted small">No automatic reboot. Additional Apple authorization may require a local user.</p><?php endif; ?>
<?php if ($operation === 'reboot'): ?><p>This schedules a restart in 60 seconds and interrupts work on this computer.</p><?php endif; ?>
<?php if ($operation === 'agent_update'): ?><p>Installs the current signed Milepost release, preserves identity, and reports verification or recovery status.</p><?php endif; ?>
<?php $approval(); ?><button class="btn-primary">Approve and queue</button></form><?php endif; ?></details>
<?php endforeach; ?></section>
<?php $data = $snapshot['data'] ?? []; if ($snapshot): ?>
<section class="card"><h3>Mounts, network and collection coverage</h3>
<div style="overflow-x:auto"><table><thead><tr><th>Mount</th><th>Filesystem</th><th>Capacity</th><th>Available</th></tr></thead><tbody>
<?php foreach ($data['disks'] ?? [] as $disk): ?><tr><td><?= e($disk['mountpoint']) ?></td><td><?= e($disk['fs_type'] ?? 'Unknown') ?></td><td><?= isset($disk['total_bytes']) ? e(round($disk['total_bytes']/1073741824,1).' GiB') : 'Unknown' ?></td><td><?= isset($disk['available_bytes']) ? e(round($disk['available_bytes']/1073741824,1).' GiB') : 'Unknown' ?></td></tr><?php endforeach; ?></tbody></table></div>
<details><summary>Interface counters</summary><div style="overflow-x:auto"><table><thead><tr><th>Interface</th><th>Up</th><th>Received bytes</th><th>Sent bytes</th><th>Receive errors</th><th>Transmit errors</th></tr></thead><tbody>
<?php foreach ($data['network']['interfaces'] ?? [] as $n): ?><tr><?php foreach (['name','up','rx_bytes','tx_bytes','rx_errors','tx_errors'] as $field): ?><td><?= e(mp_native_display($n[$field] ?? null)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details>
<p class="muted small">Collection notes: <?= e(implode(', ', $data['collection_status'] ?? []) ?: 'No collection warnings reported.') ?></p>
</section><?php endif; ?>
<section class="card" id="history"><h3>Operation history</h3><p class="muted">Refresh this page to see newly delivered results. Jobs are not rerun automatically after an uncertain interruption.</p>
<?php if (!$history): ?><p>No native jobs have been requested for this device.</p><?php endif; ?>
<?php foreach ($history as $job): ?><details><summary>#<?= (int)$job['id'] ?> · <?= e($job['operation']) ?> · <?= e($job['status']) ?> · <?= e($job['created_at']) ?> UTC</summary><p>Exit code: <?= e(mp_native_display($job['exit_code'])) ?></p><pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:30rem;overflow:auto"><?= e($job['output'] ?? 'Awaiting agent result.') ?></pre></details><?php endforeach; ?></section>
<?php layout_footer(true); ?>
