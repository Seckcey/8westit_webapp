<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/managed_customer_identity.php';
require_once __DIR__ . '/../lib/managed_customer_web_onboarding.php';
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();
$user = require_login();
$isAdmin = ($user['role'] ?? '') === 'admin';
$actorUserId = (int)($user['id'] ?? 0);
$fromOnboarding = (string)($_POST['onboarding'] ?? $_GET['onboarding'] ?? '') === '1';

// PRG: read + clear the typed flash stashed by the last POST. ['ok'|'err', msg] or null
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete' && !$isAdmin) {
        unset($_SESSION['mp_customer_onboarding_plan']);
        $_SESSION['mp_flash'] = ['err', 'Only an admin can remove a customer.'];
    } elseif (in_array($action, ['plan_identity', 'apply_identity', 'cancel_identity', 'add'], true)
        && !$isAdmin) {
        unset($_SESSION['mp_customer_onboarding_plan']);
        $_SESSION['mp_flash'] = ['err', 'Only an admin can add a customer.'];
    } elseif ($action === 'plan_identity') {
        unset($_SESSION['mp_customer_onboarding_plan']);
        try {
            $_SESSION['mp_customer_onboarding_plan'] = mp_managed_customer_web_onboarding_plan(
                db(),
                tenant_require(),
                $actorUserId,
                $_POST
            );
            $_SESSION['mp_flash'] = ['ok', 'Nothing has been created yet. Check the customer details below.'];
        } catch (InvalidArgumentException | TenantLifecycleInvalid $e) {
            $_SESSION['mp_flash'] = ['err', $e->getMessage()];
        } catch (Throwable $e) {
            $_SESSION['mp_flash'] = ['err', 'Customer planning is temporarily unavailable. Nothing was created.'];
        }
    } elseif ($action === 'apply_identity') {
        $plan = $_SESSION['mp_customer_onboarding_plan'] ?? null;
        unset($_SESSION['mp_customer_onboarding_plan']);
        try {
            if (!is_array($plan)) {
                throw new TenantLifecycleInvalid('The customer review expired. Please review it again.');
            }
            mp_managed_customer_web_onboarding_apply(
                db(),
                tenant_require(),
                $actorUserId,
                $plan
            );
            $_SESSION['mp_flash'] = [
                'ok',
                'Customer created. Safeharbor and 8 West ID delivery will use the reviewed rollout gates.',
            ];
        } catch (InvalidArgumentException | TenantLifecycleInvalid $e) {
            $_SESSION['mp_flash'] = ['err', $e->getMessage() . ' Nothing was created; please review again.'];
        } catch (Throwable $e) {
            $_SESSION['mp_flash'] = ['err', 'Customer creation was refused. Nothing was created; please review again.'];
        }
    } elseif ($action === 'cancel_identity') {
        unset($_SESSION['mp_customer_onboarding_plan']);
        $_SESSION['mp_flash'] = ['ok', 'Customer setup cancelled. Nothing was created.'];
    } elseif ($action === 'add') {
        unset($_SESSION['mp_customer_onboarding_plan']);
        $_SESSION['mp_flash'] = ['err', 'The old name-only customer path is closed. Use Review customer below.'];
    } elseif ($action === 'delete') {
        $clientId = (int)($_POST['id'] ?? 0);
        try {
            $deleted = mp_active_tenant_write(
                db(),
                tenant_require(),
                static function (PDO $pdo) use ($clientId): array {
                    return mp_managed_customer_identity_delete_client($pdo, tenant_require(), $clientId);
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

$customerOnboardingPlan = $_SESSION['mp_customer_onboarding_plan'] ?? null;
if (!$isAdmin
    || !is_array($customerOnboardingPlan)
    || !mp_managed_customer_web_onboarding_plan_current(
        $customerOnboardingPlan,
        tenant_require(),
        $actorUserId
    )) {
    unset($_SESSION['mp_customer_onboarding_plan']);
    $customerOnboardingPlan = null;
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
          <?php elseif ($isAdmin): ?>
          <form method="post" data-confirm="Remove <?= e($c['name']) ?>? Only an empty client can be removed.">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn-sm btn-ghost">Delete</button>
          </form>
          <?php else: ?>
            <span class="muted small">Admin only</span>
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

<?php if ($customerOnboardingPlan !== null): ?>
<section class="card" data-mp-tour="clients-card">
  <h3>Review this customer</h3>
  <p>Nothing has been created yet. Check these permanent starting details:</p>
  <dl class="kv">
    <dt>Business</dt><dd><?= e($customerOnboardingPlan['display_name']) ?></dd>
    <dt>8 West ID name</dt><dd><?= e($customerOnboardingPlan['identity_tenant_slug']) ?></dd>
    <dt>Weekly reports</dt><dd><?= e($customerOnboardingPlan['weekly_report_email']) ?></dd>
    <dt>Customer portal owner</dt><dd><?= $customerOnboardingPlan['owner_invite_email'] === null
        ? 'No invitation requested'
        : e($customerOnboardingPlan['owner_invite_email']) . ' (request recorded; no email sent yet)' ?></dd>
  </dl>
  <p class="muted small">Create customer makes the Milepost record and durable Safeharbor/8 West ID delivery jobs together. It does not send an email, create billing, post an invoice, or control a computer.</p>
  <div class="inline-form">
    <form method="post" data-confirm="Create this customer with these permanent starting details?">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="apply_identity">
      <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
      <button class="btn-primary" data-mp-tour="clients-submit">Create customer</button>
    </form>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="cancel_identity">
      <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
      <button class="btn-sm btn-ghost">Cancel</button>
    </form>
  </div>
</section>
<?php elseif ($isAdmin): ?>
<section class="card" data-mp-tour="clients-card">
  <h3>Add a customer</h3>
  <p class="muted small">This becomes the shared customer identity used by Milepost, Safeharbor, 8 West ID, and the customer workspace. You will review everything before it is created.</p>
  <form method="post" class="inline-form" id="customer-onboarding-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="plan_identity">
    <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
    <label data-mp-tour="clients-name">Business name<input id="customer-name" name="name" required maxlength="128" autocomplete="organization" placeholder="Acme Dental"></label>
    <label>Permanent 8 West ID name<input id="customer-id-slug" name="identity_tenant_slug" required maxlength="63" pattern="[a-z0-9][a-z0-9-]{1,62}" autocomplete="off" placeholder="acme-dental"><span class="muted small">Lowercase letters, numbers, and dashes. This cannot be renamed later.</span></label>
    <label>Admin / weekly report email<input name="weekly_report_email" type="email" required maxlength="190" autocomplete="email" placeholder="admin@acme.example"></label>
    <label class="checkbox"><input name="invite_owner" type="checkbox" value="1" checked> Record this admin as the future customer-portal owner <span class="muted small">No invitation email is sent by this step.</span></label>
    <button class="btn-primary" data-mp-tour="clients-submit">Review customer</button>
  </form>
</section>
<?php else: ?>
<section class="card" data-mp-tour="clients-card">
  <h3>Add a customer</h3>
  <p class="muted">Only an admin can add a customer because this creates the permanent customer identity used across the suite.</p>
</section>
<?php endif; ?>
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

// Suggest a readable permanent slug until the admin edits it. The server still validates
// and binds the exact reviewed value; this helper performs no request and creates nothing.
(function () {
  var name = document.getElementById('customer-name');
  var slug = document.getElementById('customer-id-slug');
  if (!name || !slug) return;
  var manuallyEdited = false;
  slug.addEventListener('input', function () { manuallyEdited = slug.value !== ''; });
  name.addEventListener('input', function () {
    if (manuallyEdited) return;
    slug.value = name.value.toLowerCase().normalize('NFKD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .slice(0, 63);
  });
})();
</script>
<?php layout_footer();
