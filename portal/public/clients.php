<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();
$user = require_login();
$fromOnboarding = (string)($_POST['onboarding'] ?? $_GET['onboarding'] ?? '') === '1';

// PRG: read + clear the typed flash stashed by the last POST. ['ok'|'err', msg] or null
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'add') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
        $notes = trim((string)($_POST['notes'] ?? ''));
        if ($name === '') {
            $_SESSION['mp_flash'] = ['err', 'Client name is required.'];
        } elseif (mp_house_reclaim_client_name_reserved(tenant_require(), $name)) {
            $_SESSION['mp_flash'] = ['err', 'That client name is reserved for tenant lifecycle recovery.'];
        } else {
            try {
                mp_active_tenant_write(db(), tenant_require(), static function (PDO $pdo) use ($name, $notes): void {
                    tenant_query(
                        $pdo,
                        'INSERT INTO clients (tenant_id, name, notes) VALUES (?,?,?)',
                        [tenant_require(), $name, $notes]
                    );
                });
                $_SESSION['mp_flash'] = ['ok', 'Client added.'];
            } catch (PDOException $e) {
                $_SESSION['mp_flash'] = ['err', 'A client with that name already exists.'];
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Client creation was refused because the tenant is no longer active.'];
            }
        }
    } elseif (($_POST['action'] ?? '') === 'delete') {
        $clientId = (int)($_POST['id'] ?? 0);
        try {
            $deleted = mp_active_tenant_write(
                db(),
                tenant_require(),
                static function (PDO $pdo) use ($clientId): array {
                    $owned = tenant_prepare(
                        $pdo,
                        'SELECT c.id, c.tenant_id, c.name, c.notes,
                                (SELECT COUNT(*) FROM agents a WHERE a.client_id = c.id) AS agent_count,
                                (SELECT COUNT(*) FROM enrollment_keys k WHERE k.client_id = c.id) AS key_count
                           FROM clients c WHERE c.id = ? AND c.tenant_id = ? FOR UPDATE',
                        tenant_require()
                    );
                    $owned->execute([$clientId, tenant_require()]);
                    $client = $owned->fetch();
                    if (!$client) return ['ok' => false, 'error' => 'Unknown client.'];
                    if (mp_house_reclaim_client_row_reserved($client)) {
                        return ['ok' => false, 'error' => 'The reserved reclaim client cannot be deleted.'];
                    }
                    if ((int)$client['agent_count'] > 0 || (int)$client['key_count'] > 0) {
                        return ['ok' => false, 'error' => 'Move every device and remove every enrollment key before deleting this client.'];
                    }
                    $delete = tenant_prepare(
                        $pdo,
                        'DELETE FROM clients WHERE id = ? AND tenant_id = ?',
                        tenant_require()
                    );
                    $delete->execute([$clientId, tenant_require()]);
                    if ($delete->rowCount() !== 1) {
                        throw new TenantLifecycleInvalid('client deletion was not committed');
                    }
                    return ['ok' => true, 'error' => null];
                }
            );
            $_SESSION['mp_flash'] = !empty($deleted['ok'])
                ? ['ok', 'Client removed.']
                : ['err', (string)$deleted['error']];
        } catch (Throwable $e) {
            $_SESSION['mp_flash'] = ['err', 'Client deletion was refused because the tenant changed.'];
        }
    }
    // Post/Redirect/Get — a refresh/Back after this can't re-run the action.
    header('Location: clients.php' . ($fromOnboarding ? '?onboarding=1' : ''));
    exit;
}

$clients = tenant_query(db(),
    'SELECT c.*, (SELECT COUNT(*) FROM agents a WHERE a.client_id=c.id AND a.is_archived=0) AS agent_count
       FROM clients c WHERE c.tenant_id = ? ORDER BY c.name',
    [tenant_require()]
)->fetchAll();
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
<?php if ($fromOnboarding): ?>
<p><a class="btn-sm btn-ghost" href="onboarding.php">Back to setup checklist</a></p>
<?php endif; ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card" <?= $onboardingEligible && $onboardingState['client_created'] ? 'data-mp-tour="clients-success"' : '' ?>>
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
          <?php if (mp_house_reclaim_client_row_reserved($c)): ?>
            <span class="muted small">Reserved</span>
          <?php else: ?>
          <form method="post" data-confirm="Remove <?= e($c['name']) ?>? Only an empty client can be removed.">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn-sm btn-ghost">Delete</button>
          </form>
          <?php endif; ?>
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

<section class="card" data-mp-tour="clients-card">
  <h3>Add a client</h3>
  <p class="muted small">Create the business first; you can assign its computers when you deploy an agent.</p>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="add">
    <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
    <label data-mp-tour="clients-name">Business name<input name="name" required placeholder="Acme Dental"></label>
    <label>Notes (optional)<input name="notes" placeholder="Anything worth remembering"></label>
    <button class="btn-primary" data-mp-tour="clients-submit">Add client</button>
  </form>
</section>
<?php if ($onboardingEligible): ?>
<p data-mp-tour="clients-navigate"><a class="btn-sm btn-primary" href="deploy.php?onboarding=1">Continue to Add Computers</a></p>
<div id="mp-westy-onboarding"
     data-page="clients" data-autostart="<?= $onboardingPresentation['status'] === 'active' ? '1' : '0' ?>"
     data-status="<?= e($onboardingPresentation['status']) ?>" data-scene="<?= e($onboardingPresentation['last_scene']) ?>"
     data-state-url="onboarding_state.php" data-csrf="<?= e($csrf) ?>"
     data-client-created="<?= $onboardingState['client_created'] ? '1' : '0' ?>"
     data-deployment-created="<?= $onboardingState['deployment_created'] ? '1' : '0' ?>"
     data-agent-seen="<?= $onboardingState['agent_seen'] ? '1' : '0' ?>"></div>
<?php endif; ?>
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
