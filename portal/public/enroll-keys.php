<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
// Administrators only (Frankie, 2026-11-11): this page shows and makes the keys that decide which
// client an enrolling computer belongs to. A technician gets the same refusal every other
// administrator-only page gives, and is shown no link to it (palette_data.php).
$user = require_admin();

// PRG: read + clear the typed flash from the last POST. ['ok'|'err', msg] or null.
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $label = mb_substr(trim((string)($_POST['label'] ?? '')), 0, 128);
        $cid   = ($_POST['client_id'] ?? '') !== '' ? (int)$_POST['client_id'] : null;
        // T-4 (founder ruling 2026-08-09): every enrollment key must belong to a client — the
        // key's client is where an enrolling device gets its OWNER (and, under tenancy, its
        // tenant). A client-less key would mint machines the fail-closed device pages cannot
        // even show, and enrollment now refuses such keys outright; stop making them here too.
        $c = $cid !== null
            ? tenant_query(db(), 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?', [$cid, tenant_require()])->fetch()
            : false;
        if (!$c) {
            $_SESSION['mp_flash'] = ['err', 'Pick a client — every enrollment key must belong to one, because the key decides which customer (and tenant) an enrolling computer belongs to.'];
        } else {
            try {
                $key = bin2hex(random_bytes(32));
                mp_active_tenant_write(db(), tenant_require(), static function (PDO $pdo) use ($cid, $label, $key): void {
                    $client = tenant_prepare(
                        $pdo,
                        'SELECT id, tenant_id, name, notes FROM clients
                          WHERE id = ? AND tenant_id = ? FOR UPDATE',
                        tenant_require()
                    );
                    $client->execute([$cid, tenant_require()]);
                    $row = $client->fetch();
                    if (!is_array($row) || mp_house_reclaim_client_row_reserved($row)) {
                        throw new TenantLifecycleInvalid('client cannot issue enrollment keys');
                    }
                    $pdo->prepare('INSERT INTO enrollment_keys (client_id, label, key_value) VALUES (?,?,?)')
                        ->execute([$cid, $label, $key]);
                });
                $_SESSION['mp_flash'] = ['ok', 'Key created.'];
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Key creation was refused because the tenant or client is no longer active.'];
            }
        }
    } elseif ($action === 'toggle') {
        // Absolute target value (idempotent), not a flip — a refresh/Back can't re-toggle
        // (same fix deploy.php carries for its own toggles). Ownership on the write mirrors
        // deploy.php: activation needs an owned client-bearing key; deactivation is containment
        // and also covers the client-less orphan key.
        $to  = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;
        $kid = (int)($_POST['id'] ?? 0);
        if ($to === 1) {
            try {
                mp_enrollment_key_activate_atomic(db(), tenant_require(), $kid);
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Key activation was refused because the tenant or client is no longer active.'];
            }
        } else {
            tenant_prepare(db(), 'UPDATE enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id SET k.is_active = 0 WHERE k.id = ? AND (c.tenant_id = ? OR k.client_id IS NULL)')
                ->execute([$kid, tenant_require()]);
        }
    }
    // Post/Redirect/Get — a refresh/Back can't re-run the action.
    header('Location: enroll-keys.php');
    exit;
}

// T-SR remediation round 2 (2026-08-10): the client-less-orphan disjunct is HOUSE-TENANT-ONLY.
// The row set is `SELECT k.*`, which includes `key_value` — the enrollment secret — so showing
// every tenant every orphan handed other MSPs a credential they had no business seeing (dead by
// T-4's client-less refusal, but a secret is not something to disclose on the strength of it being
// currently unusable). An orphan belongs to no tenant, and 8 West operates the platform, so the
// house tenant keeps the visibility it needs to retire the one production orphan — which is the
// operator step NEXT.md still tracks. Byte-identical at one tenant. The durable fix is a
// `tenant_id` of its own on enrollment_keys (the R3 argument: the client parent can vanish), which
// is a schema change and belongs to the inheriting-table re-baseline, not here.
// DEACTIVATION is deliberately NOT narrowed: turning a key OFF is containment, always permitted.
$keys = tenant_query(db(), 'SELECT k.*, c.name AS client_name FROM enrollment_keys k
       LEFT JOIN clients c ON c.id=k.client_id
      WHERE (c.tenant_id = ? OR (k.client_id IS NULL AND ? = ?))
      ORDER BY k.created_at DESC',
    [tenant_require(), tenant_require(), MP_SINGLE_TENANT_ID]
)->fetchAll();
$clients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
$csrf = csrf_token();
$baseUrl = cfg('base_url', '');
// Every key on this page is in its markup (Reveal only puts it on screen), so the page draws the
// secret-page shell: a self-only policy, no Westy, no search, nothing cached. Reveal and Copy are
// app.js's own click handlers and connect nowhere; the two forms post back to this page.
layout_header('Enrollment keys', $user, false, true);
?>
<?php mp_page_head('Enrollment keys', [
    'crumbs' => [['Clients & computers', 'clients.php'], ['Add a computer', 'deploy.php']],
    'summary' => 'The keys that let a new computer join Milepost, for the rare time you need one by hand.',
]); ?>
<div class="mp-callout"><div><strong>You probably want Add a computer.</strong>
  <p>It makes the key, gives you the installer and shows the computer when it checks in. This page is the older way, kept for manual installs.</p>
  <a href="deploy.php">Add a computer</a></div></div>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card">
  <h3>How a key is used</h3>
  <ol class="steps">
    <li>Create a key for a client. The key decides which client a new computer belongs to.</li>
    <li>Install Milepost on the computer with that key. <a href="deploy.php">Add a computer</a> does this step for you.</li>
    <li>The computer shows up under its client within about a minute.</li>
  </ol>
  <details class="mp-adv">
    <summary>Installing by hand</summary>
    <p>Build the installer with the key in it (see <code>agent/build-agent.ps1</code>),
       or give the key when you install:</p>
    <p><code>msiexec /i EightWestAgent.msi ENROLLKEY=&lt;key&gt; PORTAL=<?= e($baseUrl) ?></code></p>
  </details>
</section>

<section class="card">
  <h3>Create a key</h3>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="create">
    <label>Label<input name="label" placeholder="Acme front desk"></label>
    <label>Client
      <select name="client_id" required>
        <option value="">Choose a client</option>
        <?php foreach ($clients as $c): ?>
          <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn-primary">Create key</button>
  </form>
</section>

<section class="card">
  <table class="grid" data-phone="stack">
    <thead><tr><th>Label</th><th>Client</th><th>Key</th><th>Status</th><th>Created</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($keys as $k): ?>
      <tr>
        <td><?= e($k['label'] ?: '—') ?></td>
        <td><?php if ($k['client_name'] !== null): ?><?= e($k['client_name']) ?><?php else: ?><span class="tag">No client: this key cannot add a computer</span><?php endif; ?></td>
        <td><span class="mp-secret" data-hidden="1"><code class="key" id="k<?= (int)$k['id'] ?>" data-secret="<?= e($k['key_value']) ?>">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code>
              <button type="button" class="btn-sm btn-ghost" data-reveal="k<?= (int)$k['id'] ?>">Reveal</button></span>
            <span id="kv<?= (int)$k['id'] ?>" hidden><?= e($k['key_value']) ?></span>
            <button type="button" class="btn-sm btn-ghost" data-copy="kv<?= (int)$k['id'] ?>">Copy</button></td>
        <td><?= $k['is_active'] ? '<span class="tag tag-done">On</span>' : '<span class="tag">Off</span>' ?></td>
        <td class="muted"><?= e(time_ago($k['created_at'])) ?></td>
        <td>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
            <input type="hidden" name="is_active" value="<?= $k['is_active'] ? 0 : 1 ?>">
            <button class="btn-sm btn-ghost"><?= $k['is_active'] ? 'Turn off' : 'Turn on' ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$keys): ?><tr><td colspan="6" class="muted">No keys yet. Add a computer makes one for you.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>
<?php layout_footer(true);
