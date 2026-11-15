<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/policy_admin.php';
require_once __DIR__ . '/../lib/customer_monitoring.php';
require_once __DIR__ . '/../lib/customer_monitoring_view.php';
enforce_https();
$user = require_admin();
$clientId = client_dashboard_requested_id($_GET, $_SERVER['QUERY_STRING'] ?? null);
$client = $clientId === null ? null : client_dashboard_find_client(db(), $clientId);
if (!$client) { http_response_code(404); layout_header('Client unavailable', $user); echo '<p>Client unavailable.</p>'; layout_footer(); exit; }
$tid = tenant_require();
$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    try {
        $revision = $_POST['revision'] ?? '';
        if (!is_string($revision)) throw new DomainException('Monitoring form unavailable. Reload this page before saving.');
        mp_customer_monitoring_save(db(), $tid, $clientId, (int)$user['id'], $revision, $_POST);
        $thresholdNotice = empty(mp_customer_monitoring_validate($_POST)['thresholds']) ? '' : ' Threshold rules with values are now on for this client.';
        $_SESSION['mp_flash'] = ['ok', 'Monitoring settings saved for this client.' . $thresholdNotice . ' Fresh computer reports confirm coverage below.'];
        header('Location: customer_monitoring.php?id=' . $clientId); exit;
    } catch (DomainException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { $error = 'Monitoring settings could not be saved. Reload and try again.'; }
}
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);
$row = null; $available = true;
try { $row = mp_customer_monitoring_find(db(), $tid, $clientId); }
catch (Throwable $e) { $available = false; $error = 'This monitoring policy needs review in Policies before editing.'; }
$doc = $row['doc'] ?? [];
$formValue = static function (string $key, string $fallback) use ($error): string {
    return $error !== null && is_string($_POST[$key] ?? null) ? $_POST[$key] : $fallback;
};
$servicesMode = $formValue('services_mode', array_key_exists('monitor_services', $doc) ? 'replace' : 'inherit');
$devices = mp_customer_monitoring_devices(db(), $tid, $clientId);
$assignments = policy_load_assignments();
layout_header('Client monitoring', $user);
?>
<link rel="stylesheet" href="assets/css/customer-monitoring.css?v=<?= e(MP_ASSET_VER) ?>-inherit1">
<div class="customer-monitoring">
<?php mp_page_head($client['name'] . ' — monitoring', [
    'crumbs' => [['Clients & computers', 'clients.php'], [(string)$client['name'], 'client.php?id=' . $clientId]],
    'summary' => 'Choose what matters for this client. Site, group and computer policies can override these settings.',
]); ?>
<?= mp_tabs((string)$client['name'], client_dashboard_tab_family($user, $clientId), 'customer_monitoring.php?id=' . $clientId) ?>
<?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($flash): ?><div class="alert alert-ok" role="status"><?= e($flash[1]) ?></div><?php endif; ?>
<?php if ($available): ?>
<form method="post" class="card">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="revision" value="<?= e($formValue('revision', mp_customer_monitoring_revision($row))) ?>">
  <h2>Important Windows services</h2>
  <label for="services-mode">Service list</label>
  <select id="services-mode" name="services_mode"><option value="inherit" <?= $servicesMode === 'inherit' ? 'selected' : '' ?>>Use inherited settings</option><option value="replace" <?= $servicesMode === 'replace' ? 'selected' : '' ?>>Use the list below (an empty list watches none)</option></select>
  <label for="services">Service names, one per line</label>
  <textarea id="services" name="services" rows="4" maxlength="2200" placeholder="Spooler"><?= e($formValue('services', implode("\n", $doc['monitor_services'] ?? []))) ?></textarea>
  <p class="muted small">Use the service name from Windows, up to 32 names. Watch services that should stay running; BITS and Windows Update normally stop when idle.</p>
  <h2>Alert thresholds</h2>
  <p class="muted">Leave both boxes empty to use the inherited values shown below. Entering both values turns that rule on for this client. Site, group and computer overrides still apply. CPU and memory must stay above the threshold for 10 minutes; disk thresholds apply on the next reading.</p>
  <div class="table-wrap"><table><thead><tr><th>Reading</th><th>Warning</th><th>Critical</th></tr></thead><tbody>
  <?php foreach (mp_customer_monitoring_metrics() as $key => [$label, $op, $max]): ?><tr><th><?= e($label) ?></th>
    <?php foreach (['warning', 'critical'] as $level): ?><td><input type="number" step="0.01" min="0" max="<?= $max ?>" name="<?= $key ?>_<?= $level ?>" aria-label="<?= e($label . ' ' . $level) ?>" placeholder="<?= e(mp_monitoring_inherited_placeholder($assignments, $key, $level, $clientId, isset($row['assignment']['id']) ? (int)$row['assignment']['id'] : null)) ?>" value="<?= e($formValue($key . '_' . $level, isset($doc['thresholds'][$key][$level]) ? (string)$doc['thresholds'][$key][$level] : '')) ?>"></td><?php endforeach; ?>
  </tr><?php endforeach; ?>
  </tbody></table></div>
  <label for="av-mode">Windows antivirus status monitoring</label>
  <select id="av-mode" name="av_mode"><?php $avMode = $formValue('av_mode', isset($doc['sensor_av_posture']) ? (!empty($doc['sensor_av_posture']['enabled']) ? 'on' : 'off') : 'inherit'); foreach (['inherit' => 'Use inherited settings', 'on' => 'Check every 15 minutes', 'off' => 'Off for this client'] as $value => $label): ?><option value="<?= $value ?>" <?= $value === $avMode ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
  <p class="muted small">This reports antivirus status. Saving monitoring does not install protection or authorize a repair.</p>
  <button class="btn-primary" <?= $row && (int)$row['assignment']['is_enabled'] !== 1 ? 'disabled' : '' ?>>Save monitoring</button>
  <?php if ($row && (int)$row['assignment']['is_enabled'] !== 1): ?><p>This policy is disabled. Review it in Policies before enabling it.</p><?php endif; ?>
</form>
<?php endif; ?>
<section class="card"><h2>Computer coverage</h2>
<p>These are current computer reports, separate from saved settings. A recent reading shows data is arriving; it does not mean every condition is healthy.</p>
<p class="muted small">Windows sends computer details every six hours. Mac and Linux normally send them every 30 minutes.</p>
<?php if ($assignments === null): ?><p role="alert">Effective policies are unavailable. Coverage cannot be confirmed.</p><?php endif; ?>
<?php if (!$devices): ?><p>No computers are assigned to this client yet. <a href="deploy.php?client_id=<?= $clientId ?>">Add a computer</a>.</p><?php else: ?>
<div class="table-wrap"><table data-phone="stack"><thead><tr><th>Computer</th><th>Last check-in</th><th>Inventory</th><th>Last alert evaluation</th><th>Effective services</th></tr></thead><tbody>
<?php foreach ($devices as $device): $effective = $assignments === null ? null : policy_resolve(policy_scope_chain($device), $assignments); ?>
<tr><td><a href="agent.php?id=<?= (int)$device['id'] ?>"><?= e($device['display_name'] ?: $device['hostname']) ?></a><br><small><?= e($device['os_name']) ?></small></td>
<?php foreach (['last_seen_at', 'inventory_at', 'monitoring_at'] as $field):
    $stamp = $device[$field] ? strtotime($device[$field] . ' UTC') : false;
    $limit = $field === 'last_seen_at' ? max(150, min(3600, (int)$device['heartbeat_secs'] * 3)) : ($field === 'inventory_at' ? mp_computer_inventory_max_age($device) : 1800);
    $recent = $stamp !== false && $stamp <= time() && time() - $stamp <= $limit;
    $state = $stamp === false ? 'none' : ($recent ? 'recent' : 'late');
?><td><span class="cm-age"><?= $stamp === false ? 'No report yet' : e(time_ago($device[$field])) ?></span><span class="tag cm-report cm-report-<?= $state ?>"><?= $stamp === false ? 'Not received' : ($recent ? 'Recent' : 'Late') ?></span></td><?php endforeach; ?>
<td><?= $effective === null ? 'Unavailable' : e(implode(', ', mp_monitor_services_sanitize($effective['monitor_services'] ?? [])) ?: 'None configured') ?><br><small>Windows service watch only</small></td></tr>
<?php endforeach; ?>
</tbody></table></div><p class="muted small">Showing up to 200 computers. Open a computer to inspect individual readings and capabilities.</p>
<?php endif; ?></section>
<section class="card"><h2>More setup for this client</h2><ul class="cm-setup">
<li><a href="network_integrations.php?id=<?= $clientId ?>">Network monitoring</a> — select exact targets and a collector, then test the connection.</li>
<li><a href="alerts.php">Alert delivery and maintenance windows</a> — review recipients and choose this client when creating a window.</li>
<li><a href="policies.php">Advanced policies</a> — review inherited settings and gateway dependencies.</li>
</ul><p>Network polling, repair approvals, and external account consent remain separate setup steps.</p></section>
</div>
<?php layout_footer(); ?>
