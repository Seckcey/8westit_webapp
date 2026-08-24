<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/linux_installer.php';
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();
$user = require_login();
$fromOnboarding = (string)($_POST['onboarding'] ?? $_GET['onboarding'] ?? '') === '1';

$baseUrl = rtrim((string)cfg('base_url', ''), '/');

// Deployment link builder. In immutable mode the link carries a signed SHARE token derived from the
// row id (NEVER the raw enrollment key); in legacy mode it carries the key as before.
$immutableDelivery = id_mode_is_immutable(cfg('installer_delivery'));
$deployShareSubkey = $immutableDelivery ? id_derive_subkey((string)cfg('app_secret', '')) : '';
$deployLink = static function (int $rowId, string $keyValue) use ($baseUrl, $immutableDelivery, $deployShareSubkey): string {
    if ($immutableDelivery) {
        return $baseUrl . '/download.php?t=' . id_make_share_token($deployShareSubkey, $rowId);
    }
    return $baseUrl . '/download.php?k=' . $keyValue;
};

// macOS one-liner (Slice 7.1b). Behind the mac_agent kill-switch. Always carries a signed SHARE token
// (never the raw key) regardless of the Windows installer_delivery.mode; the Mac endpoint delivers the
// key over a short-lived ticket. Uses its own subkey derivation so it works even in Windows-legacy mode.
$macRaw     = cfg('mac_agent');
$macEnabled = is_array($macRaw) && !empty($macRaw['enabled'])
    && id_app_secret_ok(cfg('app_secret', ''))
    && id_portal_url_is_cmd_safe($baseUrl);
$macSubkey  = $macEnabled ? id_derive_subkey((string)cfg('app_secret', '')) : '';
$macOneLiner = static function (int $rowId) use ($baseUrl, $macSubkey): string {
    return 'curl -fsSL --proto \'=https\' --proto-redir \'=https\' "'
        . $baseUrl . '/mac-install.php?t=' . id_make_share_token($macSubkey, $rowId) . '" | sudo bash';
};

// Linux L1 delivery is independently default-off and does not inherit the Windows delivery mode.
// The UI appears only when the public endpoint has every release precondition: a hardened app secret,
// a safe HTTPS origin, a package version, and reviewed hashes for both supported architectures.
$linuxRaw = cfg('linux_agent');
$linuxEnabled = mp_linux_delivery_enabled($linuxRaw)
    && id_app_secret_ok(cfg('app_secret', ''))
    && id_portal_url_is_cmd_safe($baseUrl)
    && mp_linux_package_version($linuxRaw) !== null
    && mp_linux_package_sha256($linuxRaw, 'amd64') !== null
    && mp_linux_package_sha256($linuxRaw, 'arm64') !== null;
$linuxSubkey = $linuxEnabled ? id_derive_subkey((string)cfg('app_secret', '')) : '';
$linuxOneLiner = static function (int $rowId) use ($baseUrl, $linuxSubkey): string {
    $share = id_make_share_token($linuxSubkey, $rowId);
    return 'curl --proto \'=https\' --tlsv1.2 --fail --show-error --silent "'
        . $baseUrl . '/linux-install.php?t=' . $share . '" | sudo /bin/bash';
};

// PRG: read + clear the typed flash and any freshly-created key id stashed by the last POST.
$flash    = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);          // ['ok'|'err', msg] or null
$newKeyId = (int)($_SESSION['mp_deploy_newkey'] ?? 0); unset($_SESSION['mp_deploy_newkey']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        // Resolve client (existing or new).
        $clientId = ($_POST['client_id'] ?? '') !== '' ? (int)$_POST['client_id'] : null;
        $newClient = trim((string)($_POST['new_client'] ?? ''));
        $reservedClient = $newClient !== ''
            && mp_house_reclaim_client_name_reserved(tenant_require(), $newClient);
        $tenantWriteRefused = false;
        if ($newClient !== '' && !$reservedClient) {
            try {
                mp_active_tenant_write(db(), tenant_require(), static function (PDO $pdo) use ($newClient): void {
                    tenant_prepare($pdo, 'INSERT INTO clients (tenant_id, name) VALUES (?,?)')
                        ->execute([tenant_require(), $newClient]);
                });
                $clientId = (int)db()->lastInsertId();
            } catch (PDOException $e) {
                // Name exists — reuse it (within this tenant only; another MSP's identically-named
                // client must never be resolved here).
                $s = tenant_prepare(db(), 'SELECT id FROM clients WHERE name = ? AND tenant_id = ?');
                $s->execute([$newClient, tenant_require()]);
                $clientId = (int)$s->fetchColumn();
            } catch (Throwable $e) {
                $tenantWriteRefused = true;
                $clientId = null;
            }
        }
        // OWNERSHIP, not existence: client_id can arrive straight from the form. A client belonging
        // to another tenant must read as invalid BEFORE a machine credential is minted against it —
        // every downstream enrollment gate would faithfully execute that poisoned root (pre-flight
        // finding #3).
        $ownOk = false;
        if ($clientId) {
            $own = tenant_prepare(db(), 'SELECT id, tenant_id, name, notes FROM clients WHERE id = ? AND tenant_id = ?');
            $own->execute([$clientId, tenant_require()]);
            $ownedClient = $own->fetch();
            $ownOk = is_array($ownedClient) && !mp_house_reclaim_client_row_reserved($ownedClient);
        }
        if ($tenantWriteRefused) {
            $_SESSION['mp_flash'] = ['err', 'Client creation was refused because the tenant is no longer active.'];
        } elseif ($reservedClient || (isset($ownedClient) && is_array($ownedClient) && mp_house_reclaim_client_row_reserved($ownedClient))) {
            $_SESSION['mp_flash'] = ['err', 'The reserved reclaim client cannot issue enrollment keys.'];
        } elseif (!$ownOk) {
            $_SESSION['mp_flash'] = ['err', 'Pick an existing client or enter a new client name.'];
        } else {
            $site   = mb_substr(trim((string)($_POST['site'] ?? '')), 0, 128);
            $prefix = mb_substr(trim((string)($_POST['name_prefix'] ?? '')), 0, 32);
            $tags   = mb_substr(trim((string)($_POST['tags'] ?? '')), 0, 255);
            $bundle = isset($_POST['bundle']) ? 1 : 0;
            $expDays = (int)($_POST['expires_days'] ?? 0);
            $expires = $expDays > 0 ? gmdate('Y-m-d H:i:s', time() + $expDays * 86400) : null;
            $label  = $site !== '' ? $site : 'Deployment';
            $key    = bin2hex(random_bytes(32));
            try {
                $newId = mp_active_tenant_write(
                    db(),
                    tenant_require(),
                    static function (PDO $pdo) use ($clientId, $label, $site, $prefix, $tags, $bundle, $expires, $key, $user): int {
                        $client = tenant_prepare(
                            $pdo,
                            'SELECT id, tenant_id, name, notes FROM clients
                              WHERE id = ? AND tenant_id = ? FOR UPDATE',
                            tenant_require()
                        );
                        $client->execute([$clientId, tenant_require()]);
                        $row = $client->fetch();
                        if (!is_array($row) || mp_house_reclaim_client_row_reserved($row)) {
                            throw new TenantLifecycleInvalid('client cannot issue enrollment keys');
                        }
                        $insert = $pdo->prepare(
                            'INSERT INTO enrollment_keys
                               (client_id, label, site, name_prefix, tags, bundle_rustdesk, expires_at, key_value)
                             VALUES (?,?,?,?,?,?,?,?)'
                        );
                        $insert->execute([$clientId, $label, $site, $prefix, $tags, $bundle, $expires, $key]);
                        // Capture before audit(), which inserts on this same transaction connection.
                        $keyId = (int)$pdo->lastInsertId();
                        if ($keyId <= 0) throw new RuntimeException('deployment key insert produced no id');
                        audit((int)$user['id'], null, 'deploy_create', "client=$clientId site=$site bundle=$bundle");
                        return $keyId;
                    }
                );
                // Stash the row id, never the key value, for the post-redirect ready card.
                $_SESSION['mp_deploy_newkey'] = $newId;
                $_SESSION['mp_flash'] = ['ok', 'Deployment created. Share the link or QR below.'];
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Deployment creation was refused because the tenant or client is no longer active.'];
            }
        }
    } elseif ($action === 'toggle') {
        // Absolute target value (idempotent) rather than a flip, so a refresh/Back can't re-toggle.
        // OWNERSHIP on the write (pre-flight finding #3: this was an unscoped update-by-id).
        // Activation requires a key whose client belongs to the acting tenant; DEACTIVATION is
        // containment and additionally covers the client-less key (retiring the orphan must never
        // be blocked — same principle as every other always-permitted OFF).
        $to  = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;
        $kid = (int)($_POST['id'] ?? 0);
        if ($to === 1) {
            try {
                mp_enrollment_key_activate_atomic(db(), tenant_require(), $kid);
                $_SESSION['mp_flash'] = ['ok', 'Updated.'];
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Key activation was refused because the tenant or client is no longer active.'];
            }
        } else {
            tenant_prepare(db(), 'UPDATE enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id SET k.is_active = 0 WHERE k.id = ? AND (c.tenant_id = ? OR k.client_id IS NULL)')
                ->execute([$kid, tenant_require()]);
            $_SESSION['mp_flash'] = ['ok', 'Updated.'];
        }
    }
    // Post/Redirect/Get — a refresh/Back after this can't re-run the action.
    header('Location: deploy.php' . ($fromOnboarding ? '?onboarding=1' : ''));
    exit;
}

// GET: prepare the "Deployment ready" card for a freshly-created deployment. In immutable mode the link
// is built from the row id (a share token), so the raw key is NOT fetched here at all; in legacy mode the
// raw key is needed for the ?k= link.
$newKey = '';
$newReady = false;
if ($newKeyId > 0) {
    if ($immutableDelivery) {
        $s = db()->prepare('SELECT id FROM enrollment_keys WHERE id=?');
        $s->execute([$newKeyId]);
        $newReady = (bool)$s->fetchColumn();
    } else {
        $s = db()->prepare('SELECT key_value FROM enrollment_keys WHERE id=?');
        $s->execute([$newKeyId]);
        $newKey = (string)($s->fetchColumn() ?: '');
        $newReady = ($newKey !== '');
    }
}
$newUrl = $newReady ? $deployLink($newKeyId, $newKey) : '';

$clients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
$onboardingState = ['eligible' => false, 'client_created' => false, 'deployment_created' => false,
    'agent_seen' => false, 'complete' => false];
$onboardingPresentation = mp_onboarding_tutorial_default_state();
$onboardingEligible = false;
if ($fromOnboarding && ($user['role'] ?? '') === 'admin') {
    $onboardingState = mp_onboarding_snapshot(db(), tenant_require());
    $onboardingEligible = $onboardingState['eligible'];
    if ($onboardingEligible) {
        $onboardingPresentation = mp_onboarding_presentation(db(), tenant_require(), (int)($user['id'] ?? 0));
    }
}
// Own keys plus client-less keys (the orphan renders "no client — enrollment refused"); another
// tenant's keys must not appear at all, so the predicate sits in the WHERE, not the join.
// T-SR remediation round 2 (2026-08-10): the orphan disjunct is HOUSE-TENANT-ONLY here for the
// same reason as enroll-keys.php — `SELECT k.*` carries `key_value`. See that file for the full
// rationale and the durable schema fix. Byte-identical at one tenant.
$keys = tenant_query(db(), 'SELECT k.*, c.name AS client_name FROM enrollment_keys k
       LEFT JOIN clients c ON c.id = k.client_id
      WHERE (c.tenant_id = ? OR (k.client_id IS NULL AND ? = ?))
      ORDER BY k.is_active DESC, k.created_at DESC',
    [tenant_require(), tenant_require(), MP_SINGLE_TENANT_ID]
)->fetchAll();
$csrf = csrf_token();
layout_header('Add Computers', $user);
?>
<div class="page-head"><h2>Add Computers</h2></div>
<p class="page-sub">Create a download link and run it on the computer you want to manage.</p>
<?php if ($fromOnboarding): ?>
<p><a class="btn-sm btn-ghost" href="onboarding.php">Back to setup checklist</a></p>
<?php endif; ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<?php if ($newReady): $url = $newUrl; ?>
<section class="card deploy-ready" data-mp-tour="deploy-ready">
  <h3>✅ Deployment ready</h3>
  <?php if ($immutableDelivery): ?>
  <p class="muted">Send this link to the client, or scan the QR on the computer you're setting up.
     Download &amp; open the single <code>.cmd</code>, then approve the Windows administrator prompt. It asks
     before downloading or writing anything, verifies the installer, and enrolls under the client.</p>
  <p class="muted small">Keep the installer windows open until Milepost reports completion. If it fails,
     the error stays visible and points to a safe local result log for support.</p>
  <?php else: ?>
  <p class="muted">Send this link to the client, or scan the QR on the computer you're setting up.
     Download &amp; run the single <code>.msi</code> — it installs and auto-enrolls under the client. No extra steps.</p>
  <?php endif; ?>
  <p class="muted small">After the install finishes, the computer appears on your Dashboard within a minute.</p>
  <div class="deploy-share">
    <div class="qr" id="qr-new"></div>
    <div class="deploy-link">
      <div data-mp-tour="deploy-windows"><label>Windows — download link</label>
      <div class="copy-row"><code id="dl-url"><?= e($url) ?></code>
        <button class="btn-sm btn-ghost" data-copy="dl-url">Copy</button></div>
      <p><a class="btn-primary" href="<?= e($url) ?>">Download the installer</a></p></div>
      <?php if ($macEnabled): ?>
      <div data-mp-tour="deploy-mac"><label style="margin-top:.75rem;">macOS — paste in Terminal (no key needed)</label>
      <div class="copy-row"><code id="mac-cmd"><?= e($macOneLiner($newKeyId)) ?></code>
        <button class="btn-sm btn-ghost" data-copy="mac-cmd">Copy</button></div>
      <p class="muted small">On the Mac: open Terminal, paste, press Return, enter the Mac password when
        asked. Presence &amp; inventory only — no remote control.</p></div>
      <?php endif; ?>
      <?php if ($linuxEnabled): ?>
      <div data-mp-tour="deploy-linux"><label style="margin-top:.75rem;">Linux — paste in a terminal (no key needed)</label>
      <div class="copy-row"><code id="linux-cmd"><?= e($linuxOneLiner($newKeyId)) ?></code>
        <button class="btn-sm btn-ghost" data-copy="linux-cmd">Copy</button></div>
      <p class="muted small">Supported L1 hosts: Debian/Ubuntu-style systemd systems on amd64 or arm64.
        Presence, inventory, and read-only host health only — no remote session, shell, service action,
        update installation, or reboot control.</p></div>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="card">
  <h3>Create a download link</h3>
  <form method="post" class="deploy-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="create">
    <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
    <div class="form-grid">
      <label data-mp-tour="deploy-client">Client
        <select name="client_id" id="client_id">
          <option value="">— choose existing —</option>
          <?php foreach ($clients as $c): ?>
            <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>…or new client
        <input name="new_client" placeholder="Tanner Engineering">
      </label>
      <label data-mp-tour="deploy-options">Site / location <span class="opt">(optional)</span>
        <input name="site" placeholder="Main Office">
      </label>
      <label>Computer name prefix <span class="opt">(optional)</span>
        <input name="name_prefix" placeholder="TANNER-">
      </label>
      <label>Tags <span class="opt">(optional, comma-separated)</span>
        <input name="tags" placeholder="workstation, reception">
      </label>
      <label>Deployment link expires
        <select name="expires_days">
          <option value="0">Never</option>
          <option value="7">In 7 days</option>
          <option value="30">In 30 days</option>
          <option value="90">In 90 days</option>
        </select>
      </label>
    </div>
    <label class="check"><input type="checkbox" name="bundle" checked>
      Include remote-support client in the installer
      <span class="opt">(~24&nbsp;MB, works on offline/locked-down networks; uncheck for a ~1&nbsp;MB installer that fetches it on first run)</span>
    </label>
    <button class="btn-primary" data-mp-tour="deploy-submit">Generate deployment</button>
  </form>
</section>

<?php if ($onboardingEligible): ?>
<p data-mp-tour="deploy-navigate"><a class="btn-sm btn-primary" href="onboarding.php">I ran the installer — check for my computer</a></p>
<div id="mp-westy-onboarding"
     data-page="deploy" data-autostart="<?= $onboardingPresentation['status'] === 'active' ? '1' : '0' ?>"
     data-status="<?= e($onboardingPresentation['status']) ?>" data-scene="<?= e($onboardingPresentation['last_scene']) ?>"
     data-state-url="onboarding_state.php" data-csrf="<?= e($csrf) ?>"
     data-client-created="<?= $onboardingState['client_created'] ? '1' : '0' ?>"
     data-deployment-created="<?= $onboardingState['deployment_created'] ? '1' : '0' ?>"
     data-agent-seen="<?= $onboardingState['agent_seen'] ? '1' : '0' ?>"
     data-new-ready="<?= $newReady ? '1' : '0' ?>" data-mac-enabled="<?= $macEnabled ? '1' : '0' ?>"
     data-linux-enabled="<?= $linuxEnabled ? '1' : '0' ?>"></div>
<?php endif; ?>

<section class="card" data-mp-tour="deploy-existing">
  <h3>Your download links</h3>
  <p class="muted small">After downloading the Windows installer, transfer and run that downloaded file within four hours. If it expires, download a fresh copy from the same active link.</p>
  <table class="grid">
    <thead><tr><th>Client · Site</th><th>Installer</th><th>Status</th><th>Installs</th><th>Link</th><th></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($keys as $k):
        $url = $deployLink((int)$k['id'], (string)$k['key_value']);
        $expd = !empty($k['expires_at']);
        $expired = $expd && strtotime($k['expires_at'] . ' UTC') < time(); ?>
      <tr class="<?= $k['is_active'] ? '' : 'row-off' ?>">
        <td><strong><?= e($k['client_name'] ?? '—') ?></strong><?php if ($k['site'] !== '' && $k['site'] !== null): ?> · <?= e($k['site']) ?><?php endif; ?></td>
        <td class="small muted">
          <?= ((int)($k['bundle_rustdesk'] ?? 1) === 1) ? 'Includes remote support' : 'Small installer (no remote support)' ?>
          <?php if (!empty($k['name_prefix'])): ?> · prefix <code><?= e($k['name_prefix']) ?></code><?php endif; ?>
          <?php if ($expd && !$expired): ?> · expires <?= e(date('M j', strtotime($k['expires_at'].' UTC'))) ?><?php endif; ?>
        </td>
        <td>
          <?php if ($expired): ?><span class="tag tag-expired">Expired</span>
          <?php elseif (!$k['is_active']): ?><span class="tag">Disabled</span>
          <?php else: ?><span class="tag tag-done">Active</span><?php endif; ?>
        </td>
        <td><?= (int)($k['use_count'] ?? 0) ?></td>
        <td><span id="u<?= (int)$k['id'] ?>" hidden><?= e($url) ?></span>
            <button class="btn-sm btn-ghost" data-copy="u<?= (int)$k['id'] ?>" title="Windows installer link">Copy</button>
            <?php if ($macEnabled): ?>
            <span id="m<?= (int)$k['id'] ?>" hidden><?= e($macOneLiner((int)$k['id'])) ?></span>
            <button class="btn-sm btn-ghost" data-copy="m<?= (int)$k['id'] ?>" title="macOS Terminal one-liner">Mac</button>
            <?php endif; ?>
            <?php if ($linuxEnabled): ?>
            <span id="l<?= (int)$k['id'] ?>" hidden><?= e($linuxOneLiner((int)$k['id'])) ?></span>
            <button class="btn-sm btn-ghost" data-copy="l<?= (int)$k['id'] ?>" title="Linux terminal one-liner">Linux</button>
            <?php endif; ?></td>
        <td><button class="btn-sm btn-ghost qr-btn" data-url="<?= e($url) ?>">QR</button></td>
        <td>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
            <input type="hidden" name="is_active" value="<?= $k['is_active'] ? 0 : 1 ?>">
            <button class="btn-sm btn-ghost"><?= $k['is_active'] ? 'Disable' : 'Enable' ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$keys): ?><tr><td colspan="7"><div class="mp-empty">No download links yet — create the first one above.</div></td></tr><?php endif; ?>
    </tbody>
  </table>
</section>

<!-- QR modal -->
<div id="qr-modal" class="qr-modal" hidden>
  <div class="qr-modal-box">
    <div id="qr-modal-canvas"></div>
    <p class="muted small">Scan on the computer you're setting up.</p>
    <button class="btn-sm btn-ghost" id="qr-close">Close</button>
  </div>
</div>

<script src="assets/js/qrcode.min.js"></script>
<script>
(function(){
  // Inline QR for a freshly-created deployment.
  var qn = document.getElementById('qr-new');
  if (qn && window.QRCode) new QRCode(qn, { text: <?= json_encode($newUrl) ?>, width:180, height:180 });

  // QR modal for any row.
  var modal = document.getElementById('qr-modal');
  var canvas = document.getElementById('qr-modal-canvas');
  var current = null;
  document.addEventListener('click', function(ev){
    var b = ev.target.closest('.qr-btn');
    if (b) {
      canvas.innerHTML = '';
      if (current) current = null;
      new QRCode(canvas, { text: b.getAttribute('data-url'), width:200, height:200 });
      modal.hidden = false;
    }
    if (ev.target.id === 'qr-close' || ev.target === modal) modal.hidden = true;
  });
})();
</script>
<?php layout_footer();
