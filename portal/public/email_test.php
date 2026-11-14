<?php
/**
 * Milepost — outbound-email delivery check (ADMIN-ONLY; UX-sweep backlog #5 "send/verify path").
 *
 * GET shows the current NON-SECRET delivery configuration (from address, SMTP host/port/mode, whether
 * a username/password are set — never their values) plus the alerts email-lifecycle state. POST sends
 * ONE plain-text test message to a single admin-entered address through the exact same mailer_send()
 * path the alerts dispatch cron uses, and reports success or the mailer's precise error verbatim.
 *
 * Contract: existing HTTPS + session boundary, admin-only, CSRF-protected, PRG. This page changes no
 * configuration and flips no switch: SMTP settings live only in gitignored config.php (server-side),
 * and alert-email delivery remains governed by `alerts.enabled` + `alerts.email_to`. Sending a test
 * does NOT require `alerts.enabled` — the mailer is config-driven and gate-free by design, so delivery
 * can be verified before the alert-email lifecycle is turned on. Audited (recipient only, no body).
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/mailer.php';

enforce_https();
$user = require_admin();
require_once __DIR__ . '/../lib/settings_access.php';
if (!mp_settings_platform($user)) {
    http_response_code(403);
    exit('Email delivery checks are available only to the house platform administrator.');
}
$csrf = csrf_token();
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $to = trim((string)($_POST['to'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['mp_flash'] = ['err', 'Enter one valid email address.'];
    } else {
        $body = "This is a Milepost outbound-email delivery test.\n\n"
              . 'Sent by: ' . (string)($user['username'] ?? 'admin') . "\n"
              . 'Portal:  ' . (string)($_SERVER['SERVER_NAME'] ?? '') . "\n"
              . 'Time:    ' . gmdate('Y-m-d H:i:s') . " UTC\n\n"
              . 'If you received this, SMTP delivery from the Milepost portal is working.';
        $err = null;
        $ok = mailer_send([$to], 'Milepost test email', $body, $err);
        audit((int)$user['id'], null, 'email_test', 'to=' . $to . ' result=' . ($ok ? 'ok' : 'fail'));
        $_SESSION['mp_flash'] = $ok
            ? ['ok', "Test email accepted for delivery to {$to}. Check the inbox (and spam folder)."]
            : ['err', 'Send failed: ' . (string)($err ?? 'unknown error') . ' — check the SMTP settings in config.php.'];
    }
    // Post/Redirect/Get — a refresh/Back can't re-send the test message.
    header('Location: email_test.php');
    exit;
}

/* ── GET: non-secret delivery summary. Values of user/pass are NEVER rendered — only set/not set. ── */
$a    = cfg('alerts', []);
$a    = is_array($a) ? $a : [];
$smtp = (isset($a['smtp']) && is_array($a['smtp'])) ? $a['smtp'] : [];
$host = trim((string)($smtp['host'] ?? ''));
$graph = mailer_graph_config();
$mode = $graph !== null ? 'Microsoft Graph API (OAuth app-only; no mailbox password stored)'
      : ($host === '' ? 'PHP mail() fallback (no SMTP host configured)' : 'SMTP');
$emailTo = array_values(array_filter((array)($a['email_to'] ?? []), 'is_string'));

layout_header('Email delivery', $user);
?>
<?php mp_page_head('Email delivery', [
    'crumbs' => [['Platform operations', 'tenants.php']],
    'note' => function (): void { ?><p class="page-sub">Verify the portal can send mail. Settings live server-side in <code>config.php</code>; this page only reads their state and sends a test.</p><?php },
]); ?>
<?= mp_tabs('Platform operations', mp_tab_family('platform', $user), 'email_test.php') ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card">
  <div class="card-head"><h3>Current delivery configuration</h3></div>
  <dl class="kv">
    <dt>Delivery mode</dt><dd><?= e($mode) ?></dd>
    <?php if ($graph !== null): ?>
    <dt>Graph sender</dt><dd><?= e($graph['sender']) ?> (app <?= e(substr($graph['client_id'], 0, 8)) ?>…)</dd>
    <?php elseif ($host !== ''): ?>
    <dt>SMTP host</dt><dd><?= e($host) ?>:<?= (int)($smtp['port'] ?? 587) ?> (<?= e((string)($smtp['secure'] ?? 'tls') !== '' ? (string)($smtp['secure'] ?? 'tls') : 'no encryption') ?>)</dd>
    <dt>Authentication</dt><dd><?= trim((string)($smtp['user'] ?? '')) !== '' ? 'username + password configured' : 'none configured' ?></dd>
    <?php endif; ?>
    <dt>From</dt><dd><?= e((string)($a['from_name'] ?? 'Milepost Alerts')) ?> &lt;<?= e((string)($a['from'] ?? 'milepost-alerts@localhost')) ?>&gt;</dd>
    <dt>Alert emails</dt><dd><?= !empty($a['enabled']) ? 'alerts enabled' : 'alerts disabled (<code>alerts.enabled</code> off)' ?> · <?= count($emailTo) ?> configured recipient(s)</dd>
  </dl>
  <p class="muted small">Secrets are never shown here. With Microsoft 365, the From address must be the authenticated mailbox (or one of its aliases), or Exchange rejects the message.</p>
</section>

<section class="card">
  <div class="card-head"><h3>Send a test email</h3></div>
  <form method="post" class="inline-form" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label>Send to<input type="email" name="to" required placeholder="you@8westit.com" value="<?= e((string)($emailTo[0] ?? '')) ?>"></label>
    <button class="btn-primary">Send test email</button>
  </form>
  <p class="muted small">Sends one plain-text message through the same mailer the alert dispatcher uses. A failure shows the SMTP server's exact response, which usually names the problem (bad password, SMTP AUTH disabled on the mailbox, wrong From address).</p>
</section>
<?php layout_footer();
