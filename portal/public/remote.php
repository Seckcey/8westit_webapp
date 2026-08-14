<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
$user = require_login();

$id = (int)($_GET['id'] ?? 0);
// Archived endpoints are 404 (same contract as agent.php): a stored RustDesk ID is not
// proof the endpoint still exists — never offer a remote session to a retired device.
// Ownership, not existence. This page hands out a REMOTE SESSION, so "the device exists" is the
// wrong question — through the seam via `clients`, so T-2's tenant predicate lands here unedited.
$stmt = tenant_prepare(db(), 'SELECT a.* FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id = ? AND a.is_archived = 0');
$stmt->execute([tenant_require(), $id]);
$agent = $stmt->fetch();
if (!$agent) { http_response_code(404); exit('Agent not found.'); }

// Remote In currently has accepted Windows and macOS implementations. A stale/forged RustDesk
// field on Linux, an unsupported OS, or an ambiguous label must never expose stored credentials.
$remotePlatform = mp_agent_platform($agent);
if (!in_array($remotePlatform, ['windows', 'macos'], true)) {
    http_response_code(404);
    exit('Remote access is not available for this device.');
}

if (!$agent['rustdesk_id']) {
    layout_header('Connect', $user);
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

layout_header('Connect · ' . ($agent['display_name'] ?: $agent['hostname']), $user);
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
    <?php if ($remotePlatform === 'windows'): ?>
    Use “Repair remote-access credentials” on the <a href="agent.php?id=<?= $id ?>">device page</a>.</div>
    <?php else: ?>
    Review the setup detail on the <a href="agent.php?id=<?= $id ?>">device page</a>, then complete
    RustDesk setup locally on the Mac.</div>
    <?php endif; ?>
<?php elseif ($rdProv === 'legacy'): ?>
  <div class="alert alert-info">This password was stored by an older agent before apply-verification
    existed.
    <?php if ($remotePlatform === 'windows'): ?>
    If the remote-desktop app says “Wrong password”, run “Repair remote-access credentials” on the
    <a href="agent.php?id=<?= $id ?>">device page</a>.</div>
    <?php else: ?>
    Confirm the unattended password in RustDesk on the Mac before relying on it.</div>
    <?php endif; ?>
<?php endif; ?>
<div class="page-head">
  <h2>Connect · <?= e($agent['display_name'] ?: $agent['hostname']) ?></h2>
  <a class="btn-ghost" href="agent.php?id=<?= $id ?>">&larr; Back</a>
</div>
<p class="page-sub">Open a remote-desktop session to see and control this computer’s screen.</p>

<section class="card remote-card">
  <p>Click <b>Connect to this computer</b> to open a remote-desktop session, or enter the ID and
     password below in the remote-desktop app.</p>

  <div class="creds">
    <div class="cred">
      <label>Device ID</label>
      <div class="copy-row"><code id="rd-id"><?= e($agent['rustdesk_id']) ?></code>
        <button class="btn-sm btn-ghost" data-copy="rd-id">Copy</button></div>
    </div>
    <div class="cred">
      <label>Password (unattended)</label>
      <?php if ($agent['rustdesk_pass']): ?>
      <div class="copy-row">
        <span class="mp-secret" data-hidden="1"><code id="rd-pass" data-secret="<?= e($agent['rustdesk_pass']) ?>">••••••••</code>
          <button type="button" class="btn-sm btn-ghost" data-reveal="rd-pass">Reveal</button></span>
        <span id="rd-pass-copy" hidden><?= e($agent['rustdesk_pass']) ?></span>
        <button class="btn-sm btn-ghost" data-copy="rd-pass-copy">Copy</button></div>
      <?php else: ?>
      <div class="copy-row"><span class="muted">Not set yet — it’s applied on the computer itself.</span></div>
      <?php endif; ?>
    </div>
  </div>

  <p style="margin-top:18px">
    <a class="btn-primary btn-lg" href="<?= e($rdUri) ?>">Connect to this computer</a>
  </p>
  <p class="muted small">
    The button opens the remote-desktop app already installed on your machine. If nothing happens,
    see “Using the remote-desktop app” below.
  </p>

  <details class="mp-adv">
    <summary>Using the remote-desktop app</summary>
    <p>Remote sessions use the <b>RustDesk</b> client, configured for your 8 West relay. If the
       Connect button does nothing, open RustDesk manually and paste the Device ID above. Don’t have
       it installed? Download it from
       <a href="https://rustdesk.com/" target="_blank" rel="noopener">rustdesk.com</a> and point it
       at your relay.</p>
  </details>
</section>
<?php layout_footer();
