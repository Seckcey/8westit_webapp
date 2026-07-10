<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
enforce_https();
$user = require_login();

$id = (int)($_GET['id'] ?? 0);
// Archived endpoints are 404 (same contract as agent.php): a stored RustDesk ID is not
// proof the endpoint still exists — never offer a remote session to a retired device.
$stmt = db()->prepare('SELECT * FROM agents WHERE id = ? AND is_archived = 0');
$stmt->execute([$id]);
$agent = $stmt->fetch();
if (!$agent) { http_response_code(404); exit('Agent not found.'); }

if (!$agent['rustdesk_id']) {
    layout_header('Remote', $user);
    echo '<div class="alert alert-info">Remote access is still being set up on this computer — '
       . 'it usually finishes within about 10 minutes of install. Check back shortly.</div>';
    echo '<p><a class="btn-ghost" href="agent.php?id=' . $id . '">&larr; Back</a></p>';
    layout_footer();
    exit;
}

audit((int)$user['id'], $id, 'remote_open', 'rd=' . $agent['rustdesk_id']);
$rdUri = 'rustdesk://' . rawurlencode($agent['rustdesk_id']);

// Honest pre-flight state: a stored ID/password is NOT proof the endpoint is reachable
// or that the credential ever applied. Warn before the tech burns time on a dead session.
$online   = agent_is_online($agent);
$rdStatus = json_decode((string)($agent['rustdesk_status_json'] ?? ''), true);
$rdStatus = is_array($rdStatus) ? $rdStatus : null;
$rdProv   = $rdStatus ? (string)($rdStatus['provision_status'] ?? '') : '';

layout_header('Remote · ' . ($agent['display_name'] ?: $agent['hostname']), $user);
?>
<?php if (!$online): ?>
  <div class="alert alert-warning">This computer hasn't checked in since
    <b><?= e(time_ago($agent['last_seen_at'])) ?></b> — it may be offline or retired, and the
    connection below will likely fail until it comes back.</div>
<?php endif; ?>
<?php if ($rdProv === 'failed'): ?>
  <div class="alert alert-warning">Remote-access credential setup <b>failed</b> on this endpoint —
    the password shown below may not work.
    <span class="muted small"><?= e((string)($rdStatus['provision_detail'] ?? '')) ?></span>
    Use “Repair remote-access credentials” on the <a href="agent.php?id=<?= $id ?>">device page</a>.</div>
<?php elseif ($rdProv === 'legacy'): ?>
  <div class="alert alert-info">This password was stored by an older agent before apply-verification
    existed. If RustDesk says “Wrong password”, run “Repair remote-access credentials” on the
    <a href="agent.php?id=<?= $id ?>">device page</a>.</div>
<?php endif; ?>
<div class="page-head">
  <h2>Remote In — <?= e($agent['display_name'] ?: $agent['hostname']) ?></h2>
  <a class="btn-ghost" href="agent.php?id=<?= $id ?>">&larr; Back</a>
</div>

<section class="card remote-card">
  <p>Connect using the RustDesk client (configured for your 8 West relay). Click <b>Launch</b>,
     or open RustDesk and enter the ID below.</p>

  <div class="creds">
    <div class="cred">
      <label>RustDesk ID</label>
      <div class="copy-row"><code id="rd-id"><?= e($agent['rustdesk_id']) ?></code>
        <button class="btn-sm btn-ghost" data-copy="rd-id">Copy</button></div>
    </div>
    <div class="cred">
      <label>Password (unattended)</label>
      <div class="copy-row"><code id="rd-pass"><?= e($agent['rustdesk_pass'] ?: '— set on agent —') ?></code>
        <button class="btn-sm btn-ghost" data-copy="rd-pass">Copy</button></div>
    </div>
  </div>

  <p style="margin-top:18px">
    <a class="btn-primary btn-lg" href="<?= e($rdUri) ?>">Launch RustDesk</a>
  </p>
  <p class="muted small">
    The “Launch” link opens your installed RustDesk client. If nothing happens, open RustDesk
    manually and paste the ID. Don’t have it? Download from
    <a href="https://rustdesk.com/" target="_blank" rel="noopener">rustdesk.com</a> and point it at your relay.
  </p>
</section>
<?php layout_footer();
