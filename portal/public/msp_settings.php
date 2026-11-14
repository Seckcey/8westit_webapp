<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/msp_settings.php';
require_once __DIR__ . '/../lib/user_accounts.php';   // whether "removed" exists yet, asked the way Team asks it
require_once __DIR__ . '/../lib/westy_capability_policy.php';   // Westy's switches, read as Westy settings reads them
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
// What is set today, shown beside each row. A value whose read fails is left out; it never blocks the page.
$summary = mp_msp_settings_summary(db(), $tenantId);
// How many of Westy's switches are on: this MSP's own policy, read the way Westy settings reads it.
$summary['westy'] = null;
try {
    $summary['westy'] = mp_msp_westy_switches(westy_policy_read(db()));
} catch (TenantScopeMissing|TenantNotScoped $refusal) {
    throw $refusal;   // a refusal must never read as "nothing to show"
} catch (Throwable) {
    $summary['westy'] = null;
}
layout_header('MSP settings', $user);
?>
<div class="page-head"><h1>MSP settings</h1></div>
<p class="page-sub">Settings for your MSP. Everyday support tools are under Technician tools.</p>
<?php
// Each row below is one place to change something: its name (the same as on the rail and on the page it
// opens), one line about it, and what is set now when that is cheap to know.
$people = $summary['people'] ?? null; $clients = $summary['clients'] ?? null; $logo = $summary['logo'] ?? null;
$westy = $summary['westy'] ?? null;
$addresses = is_array($state ?? null) ? count($state['email_to']) : null;
?>
<?php if ($saved): ?><p class="alert alert-ok" role="status">Alert emails saved. No test email was sent.</p><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert" role="alert"><p><?= e($error) ?></p><a class="btn-ghost" href="msp_settings.php">Reload current settings</a></div><?php endif; ?>
<div class="settings-index">
<section class="card settings-section" aria-labelledby="settings-team"><h2 id="settings-team">Team and company</h2>
<ul class="settings-list">
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('users') ?></span><a class="settings-row-name" href="users.php">Team</a><span class="settings-row-what">Who can sign in to Milepost</span><?php if ($people !== null): ?><span class="settings-row-value"><?= (int)$people ?> <?= (int)$people === 1 ? 'person' : 'people' ?></span><?php endif; ?></li>
  <li class="settings-row is-external"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('person') ?></span><a class="settings-row-name" href="https://id.8westit.com/users.php">Suite team</a><span class="settings-row-what">Invite or remove people, in 8 West ID</span></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('brand') ?></span><a class="settings-row-name" href="branding.php">Company branding</a><span class="settings-row-what">The logo your clients see</span><?php if ($logo !== null): ?><span class="settings-row-value"><?= $logo ? 'Your logo' : 'The Milepost logo' ?></span><?php endif; ?></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('clients') ?></span><a class="settings-row-name" href="clients.php">Clients &amp; computers</a><span class="settings-row-what">The businesses you look after</span><?php if ($clients !== null): ?><span class="settings-row-value"><?= (int)$clients ?> <?= (int)$clients === 1 ? 'client' : 'clients' ?></span><?php endif; ?></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('alert') ?></span><a class="settings-row-name" href="#alert-emails">Alert emails</a><span class="settings-row-what">Who is emailed when a computer needs attention</span><?php if ($addresses !== null): ?><span class="settings-row-value"><?= $addresses === 0 ? 'No one' : (int)$addresses . ($addresses === 1 ? ' address' : ' addresses') ?></span><?php endif; ?></li>
</ul>
<p class="muted small">Sign-in accounts belong to 8 West ID. Invoice branding and billing details belong to Coastmark. Customer people and personal settings do not create Milepost operator accounts.</p></section>
<section class="card settings-section" aria-labelledby="settings-monitoring"><h2 id="settings-monitoring">Monitoring and automation</h2>
<ul class="settings-list">
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('alerts') ?></span><a class="settings-row-name" href="alerts.php">Monitoring rules and maintenance</a><span class="settings-row-what">What raises an alert, and quiet times, on the Alerts page</span></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('policies') ?></span><a class="settings-row-name" href="policies.php">Policies</a><span class="settings-row-what">Settings shared by groups of computers</span></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('updates') ?></span><a class="settings-row-name" href="patches.php">Updates</a><span class="settings-row-what">Windows and app updates</span></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('fixes') ?></span><a class="settings-row-name" href="automation.php">Scripts and fixes</a><span class="settings-row-what">Scripts, schedules and automatic fixes</span></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('tune') ?></span><a class="settings-row-name" href="westy_settings.php">Westy settings</a><span class="settings-row-what">What Westy may do</span><?php if ($westy !== null): ?><span class="settings-row-value"><?= (int)$westy['on'] ?> of <?= (int)$westy['all'] ?> on</span><?php endif; ?></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('network') ?></span><a class="settings-row-name" href="network_integrations.php">Network integrations</a><span class="settings-row-what">Switches, firewalls and access points</span></li>
  <li class="settings-row is-external"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('assistant') ?></span><a class="settings-row-name" href="https://id.8westit.com/ai-settings.php">AI connection</a><span class="settings-row-what">In 8 West ID</span></li>
</ul>
<p class="muted small">For client monitoring settings, select a client through Clients &amp; computers under Team and company.</p></section>
<section class="card settings-section" aria-labelledby="settings-records"><h2 id="settings-records">Records</h2>
<ul class="settings-list">
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('audit') ?></span><a class="settings-row-name" href="audit_trail.php">Audit trail</a><span class="settings-row-what">Who did what, and when</span></li>
</ul></section>
<?php if (mp_settings_platform($user)): ?><section class="card settings-section" aria-labelledby="settings-platform"><h2 id="settings-platform">Platform operations</h2><p class="muted">House platform administrators only. These controls apply beyond the current MSP.</p>
<ul class="settings-list">
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('tenants') ?></span><a class="settings-row-name" href="tenants.php">Platform operations</a><span class="settings-row-what">Every MSP on this platform</span></li>
  <li class="settings-row"><span class="settings-row-icon" aria-hidden="true"><?= mp_nav_icon('alert') ?></span><a class="settings-row-name" href="email_test.php">Email delivery</a><span class="settings-row-what">Send a test email</span></li>
</ul></section><?php endif; ?>
<section class="card settings-section" id="alert-emails" aria-labelledby="settings-alert-emails"><h2 id="settings-alert-emails">Alert emails</h2>
<p>These addresses get an email when a computer needs attention. Leave it empty to stop the emails; alerts still show in Milepost.</p>
<?php if ($state !== null): ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="version" value="<?= e($state['version']) ?>">
  <label>Email addresses<textarea name="recipients" rows="4" maxlength="8192" aria-describedby="recipients-help"><?= e(implode("\n", $state['email_to'])) ?></textarea></label>
  <p class="muted small" id="recipients-help">Separate addresses with commas or new lines, up to 40. Saving does not turn alerts or schedules on, and sends no test email.</p>
  <div class="settings-actions"><button class="btn-primary" type="submit">Save alert emails</button><button class="btn-ghost" type="reset">Cancel changes</button></div>
</form>
<?php else: ?><p>Current recipients could not be loaded. Existing values remain in effect.</p><a class="btn-ghost" href="msp_settings.php">Reload settings</a><?php endif; ?>
</section>
</div>
<?php layout_footer();
