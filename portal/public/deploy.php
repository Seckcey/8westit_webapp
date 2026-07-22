<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
enforce_https();
$user = require_login();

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

// PRG: read + clear the typed flash and the freshly-created key id + raw key stashed by the
// last POST. The raw key survives the redirect ONLY via this one-shot session stash — the DB
// holds just its hash (migration 2026-07-22), so the link can never be rebuilt later.
$flash    = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);          // ['ok'|'err', msg] or null
$newKeyId = (int)($_SESSION['mp_deploy_newkey'] ?? 0); unset($_SESSION['mp_deploy_newkey']);
$newKeyRaw = (string)($_SESSION['mp_deploy_newkey_value'] ?? ''); unset($_SESSION['mp_deploy_newkey_value']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        // Resolve client (existing or new).
        $clientId = ($_POST['client_id'] ?? '') !== '' ? (int)$_POST['client_id'] : null;
        $newClient = trim((string)($_POST['new_client'] ?? ''));
        if ($newClient !== '') {
            try {
                db()->prepare('INSERT INTO clients (name) VALUES (?)')->execute([$newClient]);
                $clientId = (int)db()->lastInsertId();
            } catch (PDOException $e) {
                // Name exists — reuse it.
                $s = db()->prepare('SELECT id FROM clients WHERE name = ?');
                $s->execute([$newClient]);
                $clientId = (int)$s->fetchColumn();
            }
        }
        if (!$clientId) {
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

            db()->prepare(
                'INSERT INTO enrollment_keys
                   (client_id, label, site, name_prefix, tags, bundle_rustdesk, expires_at, key_value)
                 VALUES (?,?,?,?,?,?,?,?)'
            )->execute([$clientId, $label, $site, $prefix, $tags, $bundle, $expires, hash('sha256', $key)]);
            // Capture the enrollment_keys id BEFORE audit() — audit() INSERTs into audit_log on the same
            // PDO connection, which would otherwise move lastInsertId() to the audit row.
            $newId = (int)db()->lastInsertId();
            audit((int)$user['id'], null, 'deploy_create', "client=$clientId site=$site bundle=$bundle");
            // Stash the new key id AND the raw key so the post-redirect GET can render the
            // ready card. The raw key exists only here — the DB stores just its hash above.
            $_SESSION['mp_deploy_newkey'] = $newId;
            $_SESSION['mp_deploy_newkey_value'] = $key;
            $_SESSION['mp_flash'] = ['ok', 'Deployment created. Share the link or QR below.'];
        }
    } elseif ($action === 'toggle') {
        // Absolute target value (idempotent) rather than a flip, so a refresh/Back can't re-toggle.
        $to = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;
        db()->prepare('UPDATE enrollment_keys SET is_active=? WHERE id=?')->execute([$to, (int)($_POST['id'] ?? 0)]);
        $_SESSION['mp_flash'] = ['ok', 'Updated.'];
    }
    // Post/Redirect/Get — a refresh/Back after this can't re-run the action.
    header('Location: deploy.php');
    exit;
}

// GET: prepare the "Deployment ready" card for a freshly-created deployment. In immutable mode the link
// is built from the row id (a share token), so the raw key is not needed at all; in legacy mode the raw
// key comes from the one-shot session stash (show-once) — never from the DB, which holds only its hash.
$newKey = '';
$newReady = false;
if ($newKeyId > 0) {
    if ($immutableDelivery) {
        $s = db()->prepare('SELECT id FROM enrollment_keys WHERE id=?');
        $s->execute([$newKeyId]);
        $newReady = (bool)$s->fetchColumn();
    } else {
        $newKey = $newKeyRaw;
        $newReady = preg_match('/^[a-f0-9]{64}$/', $newKey) === 1;
    }
}
$newUrl = $newReady ? $deployLink($newKeyId, $newKey) : '';

$clients = db()->query('SELECT id, name FROM clients ORDER BY name')->fetchAll();
$keys = db()->query(
    'SELECT k.*, c.name AS client_name FROM enrollment_keys k
       LEFT JOIN clients c ON c.id = k.client_id
      ORDER BY k.is_active DESC, k.created_at DESC'
)->fetchAll();
$csrf = csrf_token();
layout_header('Agent Deployment', $user);
?>
<div class="page-head"><h2>Agent Deployment</h2></div>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<?php if ($newReady): $url = $newUrl; ?>
<section class="card deploy-ready">
  <h3>✅ Deployment ready</h3>
  <?php if ($immutableDelivery): ?>
  <p class="muted">Send this link to the client, or scan the QR on the computer you're setting up.
     Download &amp; run the single <code>.cmd</code> — it downloads the verified installer and enrolls under
     the client. No extra steps.</p>
  <?php else: ?>
  <p class="muted">Send this link to the client, or scan the QR on the computer you're setting up.
     Download &amp; run the single <code>.msi</code> — it installs and auto-enrolls under the client. No extra steps.</p>
  <p class="muted small"><strong>Shown once:</strong> this link is not recoverable afterwards (only the key's hash is stored). Save it now, or create a new deployment later.</p>
  <?php endif; ?>
  <p class="muted small">After the install finishes, the computer appears on your Dashboard within a minute.</p>
  <div class="deploy-share">
    <div class="qr" id="qr-new"></div>
    <div class="deploy-link">
      <label>Download link</label>
      <div class="copy-row"><code id="dl-url"><?= e($url) ?></code>
        <button class="btn-sm btn-ghost" data-copy="dl-url">Copy</button></div>
      <p><a class="btn-primary" href="<?= e($url) ?>">Download the installer</a></p>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="card">
  <h3>New deployment</h3>
  <form method="post" class="deploy-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="create">
    <div class="form-grid">
      <label>Client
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
      <label>Site / location <span class="opt">(optional)</span>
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
    <button class="btn-primary">Generate deployment</button>
  </form>
</section>

<section class="card">
  <h3>Deployments</h3>
  <table class="grid">
    <thead><tr><th>Client</th><th>Site</th><th>Options</th><th>Installs</th><th>Link</th><th></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($keys as $k):
        // Only immutable-mode rows can render their link here (share tokens derive from the row
        // id). Legacy-mode links embed the raw key, which the DB no longer holds (hash only) —
        // they were shown once at creation and cannot be rebuilt.
        $expd = !empty($k['expires_at']);
        $expired = $expd && strtotime($k['expires_at'] . ' UTC') < time(); ?>
      <tr class="<?= $k['is_active'] ? '' : 'row-off' ?>">
        <td><?= e($k['client_name'] ?? '—') ?></td>
        <td><?= e($k['site'] ?: '—') ?></td>
        <td class="small muted">
          <?= ((int)($k['bundle_rustdesk'] ?? 1) === 1) ? 'Full (RustDesk)' : 'Lite' ?>
          <?php if (!empty($k['name_prefix'])): ?> · prefix <code><?= e($k['name_prefix']) ?></code><?php endif; ?>
          <?php if ($expd): ?> · <?= $expired ? '<span class="tag tag-error">expired</span>' : 'expires ' . e(date('M j', strtotime($k['expires_at'].' UTC'))) ?><?php endif; ?>
          <?php if (!$k['is_active']): ?> · <span class="tag">disabled</span><?php endif; ?>
        </td>
        <td><?= (int)($k['use_count'] ?? 0) ?></td>
        <?php if ($immutableDelivery): $url = $deployLink((int)$k['id'], ''); ?>
        <td><code class="key" id="u<?= (int)$k['id'] ?>"><?= e($url) ?></code>
            <button class="btn-sm btn-ghost" data-copy="u<?= (int)$k['id'] ?>">Copy</button></td>
        <td><button class="btn-sm btn-ghost qr-btn" data-url="<?= e($url) ?>">QR</button></td>
        <?php else: ?>
        <td colspan="2" class="muted small">link shown once at creation — create a new deployment for a new link</td>
        <?php endif; ?>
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
    <?php if (!$keys): ?><tr><td colspan="7" class="muted">No deployments yet.</td></tr><?php endif; ?>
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
