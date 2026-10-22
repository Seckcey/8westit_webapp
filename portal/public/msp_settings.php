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
<p class="page-sub">Configuration for your MSP. Your personal preferences are in <a href="account.php">My settings</a>. Normal support tools remain in Technician Workspace.</p>
<?php if ($saved): ?><p class="alert alert-ok" role="status">Operational alert recipients saved. No test email was sent.</p><?php endif; ?>
<?php if ($error !== ''): ?><p class="alert" role="alert"><?= e($error) ?></p><?php endif; ?>
<section class="card" style="max-width:680px"><h2>Operational alert recipients</h2>
<p>These addresses receive your MSP’s eligible operational alerts. Personal notification preferences, weekly reports and mail-delivery credentials are managed separately. Saving recipients does not activate alerts or schedules.</p>
<?php if ($state !== null): ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="version" value="<?= e($state['version']) ?>">
  <label>Email addresses<textarea name="recipients" rows="4" maxlength="8192"><?= e(implode("\n", $state['email_to'])) ?></textarea></label>
  <p class="muted small">Separate addresses with commas or new lines, up to 40. Saving an empty list stops operational alert emails to this MSP; in-app alerts remain available.</p>
  <button class="btn-primary">Save alert recipients</button>
</form>
<?php else: ?><p>Current recipients could not be loaded. No replacement form is shown; existing values remain in effect. <a href="msp_settings.php">Reload settings</a>.</p><?php endif; ?>
</section>
<section class="card"><h2>Team and company</h2><p><a href="users.php">Milepost staff access</a> · <a href="https://id.8westit.com/users.php">Suite team in 8 West ID</a> · <a href="branding.php">Suite company branding</a> · <a href="clients.php">Clients and shared operational details</a></p><p>Suite identities belong to 8 West ID. Customer people and personal settings do not create Milepost operator accounts. Invoice branding and billing details belong to Coastmark.</p></section>
<section class="card"><h2>Monitoring and integrations</h2><p><a href="alerts.php">Monitoring rules and maintenance</a> · <a href="clients.php">Choose a client for monitoring</a> · <a href="policies.php">Policies</a> · <a href="patches.php">Updates</a> · <a href="automation.php">Automation</a> · <a href="westy_settings.php">Westy capabilities</a> · <a href="https://id.8westit.com/ai-settings.php">AI connection</a> · <a href="network_integrations.php">Network integrations</a></p></section>
<?php if (mp_settings_platform($user)): ?><section class="card"><h2>Platform Operations</h2><p>Separate house-platform controls: <a href="tenants.php">MSP tenancy</a> · <a href="email_test.php">Platform mail diagnostics</a></p></section><?php endif; ?>
<?php layout_footer();
