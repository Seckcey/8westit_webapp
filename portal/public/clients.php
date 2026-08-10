<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
$user = require_login();

// PRG: read + clear the typed flash stashed by the last POST. ['ok'|'err', msg] or null
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'add') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
        $notes = trim((string)($_POST['notes'] ?? ''));
        if ($name === '') {
            $_SESSION['mp_flash'] = ['err', 'Client name is required.'];
        } else {
            try {
                tenant_query(db(), 'INSERT INTO clients (tenant_id, name, notes) VALUES (?,?,?)', [tenant_require(), $name, $notes]);
                $_SESSION['mp_flash'] = ['ok', 'Client added.'];
            } catch (PDOException $e) { $_SESSION['mp_flash'] = ['err', 'A client with that name already exists.']; }
        }
    } elseif (($_POST['action'] ?? '') === 'delete') {
        tenant_query(db(), 'DELETE FROM clients WHERE id=? AND tenant_id=?', [(int)($_POST['id'] ?? 0), tenant_require()]);
        $_SESSION['mp_flash'] = ['ok', 'Client removed (its computers are now unassigned).'];
    }
    // Post/Redirect/Get — a refresh/Back after this can't re-run the action.
    header('Location: clients.php');
    exit;
}

$clients = tenant_query(db(),
    'SELECT c.*, (SELECT COUNT(*) FROM agents a WHERE a.client_id=c.id AND a.is_archived=0) AS agent_count
       FROM clients c WHERE c.tenant_id = ? ORDER BY c.name',
    [tenant_require()]
)->fetchAll();

// One read-only aggregate over all non-archived agents (plus a pre-grouped alerts subquery),
// keyed by client_id and joined in PHP below — no per-row queries. The online test mirrors
// agent_is_online() in lib/render.php (heartbeat*2.5 grace, 30s floor, 60s default); db()
// pins the session to UTC so UTC_TIMESTAMP matches the stored DATETIMEs.
$health = [];
try {
    $rows = db()->query(
        "SELECT a.client_id,
                COUNT(*) AS total,
                SUM(CASE WHEN a.last_seen_at IS NOT NULL
                          AND TIMESTAMPDIFF(SECOND, a.last_seen_at, UTC_TIMESTAMP())
                              <= GREATEST(30, COALESCE(NULLIF(a.heartbeat_secs, 0), 60)) * 2.5
                     THEN 1 ELSE 0 END) AS online_count,
                COALESCE(SUM(al.open_ct), 0) AS open_alerts
           FROM agents a
           LEFT JOIN (SELECT agent_id, COUNT(*) AS open_ct
                        FROM alerts WHERE status IN ('open','acked') GROUP BY agent_id) al
             ON al.agent_id = a.id
          WHERE a.is_archived = 0 AND a.client_id IS NOT NULL
          GROUP BY a.client_id"
    )->fetchAll();
    foreach ($rows as $h) $health[(int)$h['client_id']] = $h;
} catch (Throwable $e) { $health = []; }

$csrf = csrf_token();
layout_header('Clients', $user);
?>
<div class="page-head"><h2>Clients</h2></div>
<p class="page-sub">The businesses you support, and how their computers are doing.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card">
  <table class="grid">
    <thead><tr><th>Client</th><th>Computers</th><th>Open alerts</th><th>Notes</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($clients as $c):
        $h      = $health[(int)$c['id']] ?? null;
        $total  = (int)($h['total'] ?? 0);
        $online = (int)($h['online_count'] ?? 0);
        $alerts = (int)($h['open_alerts'] ?? 0); ?>
      <tr>
        <td><a href="client.php?id=<?= (int)$c['id'] ?>"><?= e($c['name']) ?></a></td>
        <td>
          <?php if ($total === 0): ?>
            <span class="muted">None yet</span>
          <?php else: ?>
            <span class="dot <?= $online > 0 ? 'dot-on' : 'dot-off' ?>"></span>
            <?= $online ?> of <?= $total ?> online
          <?php endif; ?>
        </td>
        <td><?php if ($alerts > 0): ?><b><?= $alerts ?></b><?php else: ?><span class="muted">0</span><?php endif; ?></td>
        <td class="muted"><?= e($c['notes'] ?? '') ?></td>
        <td>
          <form method="post" data-confirm="Remove <?= e($c['name']) ?>? Its computers stay enrolled but become unassigned.">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn-sm btn-ghost">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$clients): ?>
      <tr><td colspan="5">
        <div class="mp-empty">
          <span class="mp-empty-ico">📁</span>
          <b>No clients yet</b>
          <span class="muted">A client is a business you support — computers get grouped under it.</span>
          <span>Add your first client below.</span>
        </div>
      </td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h3>Add a client</h3>
  <p class="muted small">Create the business first; you can assign its computers when you deploy an agent.</p>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="add">
    <label>Business name<input name="name" required placeholder="Acme Dental"></label>
    <label>Notes (optional)<input name="notes" placeholder="Anything worth remembering"></label>
    <button class="btn-primary">Add client</button>
  </form>
</section>
<script>
// Delegated confirm for the Delete forms (no inline handlers). Message comes from data-confirm.
document.addEventListener('submit', function (ev) {
  var f = ev.target;
  if (f && f.matches && f.matches('form[data-confirm]')) {
    if (!window.confirm(f.getAttribute('data-confirm'))) ev.preventDefault();
  }
});
</script>
<?php layout_footer();
