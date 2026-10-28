<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/msp_settings.php';
enforce_https();
$user = require_admin();
$tenantId = tenant_require();
$error = ''; $saved = false; $state = null;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        csrf_check();
        if (!is_string($_POST['version'] ?? null) || !is_string($_POST['recipients'] ?? null)) {
            throw new InvalidArgumentException('Reload the recipient form before saving.');
        }
        mp_msp_recipient_save(db(), (int)$user['id'], $_POST['version'], $_POST['recipients']);
        $saved = true;
    }
    $state = mp_msp_recipient_state(db(), $tenantId);
} catch (InvalidArgumentException $exception) {
    http_response_code(422); $error = $exception->getMessage();
} catch (Throwable $exception) {
    http_response_code(409); $error = 'Settings could not be saved. Reload the current values and try again.';
}
layout_header('MSP Admin', $user);
?>
<div class="page-head"><h1>MSP Admin</h1></div>
<p class="page-sub">Configuration for your current MSP. Normal support tools remain in Technician Workspace.</p>
<p class="settings-actions"><a class="btn-ghost" href="account.php">My Milepost preferences</a></p>
<?php if ($saved): ?><p class="alert alert-ok" role="status">Operational alert recipients saved. No test email was sent.</p><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert" role="alert"><p><?= e($error) ?></p><a class="btn-ghost" href="msp_settings.php">Reload current settings</a></div><?php endif; ?>
<div class="settings-layout">
<section class="card settings-section"><h2>Operational alert recipients</h2>
<p>These addresses receive your MSP’s eligible operational alerts. Personal notification preferences, weekly reports and mail-delivery credentials are managed separately. Saving recipients does not activate alerts or schedules.</p>
<?php if ($state !== null): ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="version" value="<?= e($state['version']) ?>">
  <label>Email addresses<textarea name="recipients" rows="4" maxlength="8192" aria-describedby="recipients-help"><?= e(implode("\n", $state['email_to'])) ?></textarea></label>
  <p class="muted small" id="recipients-help">Separate addresses with commas or new lines, up to 40. Saving an empty list stops operational alert emails to this MSP; in-app alerts remain available.</p>
  <div class="settings-actions"><button class="btn-primary" type="submit">Save alert recipients</button><button class="btn-ghost" type="reset">Cancel changes</button></div>
</form>
<?php else: ?><p>Current recipients could not be loaded. Existing values remain in effect.</p><a class="btn-ghost" href="msp_settings.php">Reload settings</a><?php endif; ?>
</section>
<section class="card settings-section"><h2>Team and company</h2><p>Manage staff access, company appearance and client details. Suite identities belong to 8 West ID; invoice branding and billing details belong to Coastmark.</p>
<nav class="settings-links" aria-label="Team and company">
  <a class="btn-ghost" href="users.php">Milepost staff access</a>
  <a class="btn-ghost" href="https://id.8westit.com/users.php">Suite team <span class="settings-link-hint">In 8 West ID</span></a>
  <a class="btn-ghost" href="branding.php">Suite company branding</a>
  <a class="btn-ghost" href="clients.php">Clients and shared operational details</a>
</nav><p class="muted small">Customer people and personal settings do not create Milepost operator accounts.</p></section>
<section class="card settings-section"><h2>Monitoring and integrations</h2><p>Configure monitoring and tools for your MSP, or choose a client for its monitoring settings.</p>
<nav class="settings-links" aria-label="Monitoring and integrations">
  <a class="btn-ghost" href="alerts.php">Monitoring rules and maintenance</a>
  <a class="btn-ghost" href="clients.php">Choose a client for monitoring</a>
  <a class="btn-ghost" href="policies.php">Policies</a>
  <a class="btn-ghost" href="patches.php">Updates</a>
  <a class="btn-ghost" href="automation.php">Automation</a>
  <a class="btn-ghost" href="westy_settings.php">Westy capabilities</a>
  <a class="btn-ghost" href="https://id.8westit.com/ai-settings.php">AI connection <span class="settings-link-hint">In 8 West ID</span></a>
  <a class="btn-ghost" href="network_integrations.php">Network integrations</a>
</nav></section>
<?php if (mp_settings_platform($user)): ?><section class="card settings-section"><h2>Platform Operations</h2><p class="muted">House platform administrators only. These controls apply beyond the current MSP.</p><nav class="settings-links" aria-label="Platform Operations"><a class="btn-ghost" href="tenants.php">MSP tenancy</a><a class="btn-ghost" href="email_test.php">Platform mail diagnostics</a></nav></section><?php endif; ?>
</div>
<?php layout_footer();
