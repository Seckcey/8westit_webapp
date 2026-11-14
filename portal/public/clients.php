<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/managed_customer_identity.php';
require_once __DIR__ . '/../lib/managed_customer_web_onboarding.php';
require_once __DIR__ . '/../lib/suite_managed_provider.php';
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();
$user = require_login();
$isAdmin = ($user['role'] ?? '') === 'admin';
$actorUserId = (int)($user['id'] ?? 0);
$providerInvitations = false;
$houseOwnerChoice = false;
try {
    $providerSlug = mp_managed_customer_active_tenant_slug(db(), tenant_require());
    $houseOwnerChoice = $providerSlug === '8west';
    $providerInvitations = !$houseOwnerChoice && suite_managed_provider(db(), $providerSlug) !== null;
} catch (Throwable) { /* The normal create path still enforces provider authority. */ }
$fromOnboarding = (string)($_POST['onboarding'] ?? $_GET['onboarding'] ?? '') === '1';
$returnToDeploy = (string)($_POST['return'] ?? $_GET['return'] ?? '') === 'deploy';
$createdClientId = 0;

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
        $_SESSION['mp_customer_onboarding_input'] = [
            'tenant_id' => tenant_require(), 'actor_user_id' => $actorUserId,
            'name' => mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128),
            'identity_tenant_slug' => mb_substr(trim((string)($_POST['identity_tenant_slug'] ?? '')), 0, 63),
            'weekly_report_email' => mb_substr(trim((string)($_POST['weekly_report_email'] ?? '')), 0, 190),
            'owner_invite_email' => mb_substr(trim((string)($_POST['owner_invite_email'] ?? '')), 0, 190),
            'invite_owner' => (string)($_POST['invite_owner'] ?? '') === '1',
            'portal_only' => (string)($_POST['portal_only'] ?? '') === '1',
        ];
        try {
            $_SESSION['mp_customer_onboarding_plan'] = mp_managed_customer_web_onboarding_plan(
                db(),
                tenant_require(),
                $actorUserId,
                $_POST
            );
            $_SESSION['mp_flash'] = ['ok', 'Review the client details, then choose Add client to finish.'];
        } catch (InvalidArgumentException | TenantLifecycleInvalid $e) {
            $_SESSION['mp_flash'] = ['err', $e->getMessage()];
        } catch (Throwable $e) {
            $_SESSION['mp_flash'] = ['err', 'Customer planning is temporarily unavailable. Nothing was created.'];
        }
    } elseif ($action === 'apply_identity') {
        $plan = $_SESSION['mp_customer_onboarding_plan'] ?? null;
        try {
            if (!is_array($plan)) {
                throw new TenantLifecycleInvalid('The customer review expired. Please review it again.');
            }
            $created = mp_managed_customer_web_onboarding_apply(
                db(),
                tenant_require(),
                $actorUserId,
                $plan
            );
            $createdClientId = (int)($created['client_id'] ?? 0);
            unset($_SESSION['mp_customer_onboarding_input'], $_SESSION['mp_customer_onboarding_plan']);
            $_SESSION['mp_flash'] = [
                'ok',
                'Client added. You can now add its first computer.',
            ];
        } catch (InvalidArgumentException | TenantLifecycleInvalid $e) {
            $_SESSION['mp_flash'] = ['err', $e->getMessage() . ' Saved client records are retained.'];
        } catch (Throwable $e) {
            $_SESSION['mp_flash'] = ['err', 'We could not confirm client setup. Retry this review; an already saved client will be reused.'];
        }
    } elseif ($action === 'cancel_identity') {
        unset($_SESSION['mp_customer_onboarding_plan'], $_SESSION['mp_customer_onboarding_input']);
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
    if ($createdClientId > 0 && $returnToDeploy) {
        header('Location: deploy.php?client_id=' . $createdClientId . ($fromOnboarding ? '&onboarding=1' : ''));
        exit;
    }
    $redirectQuery = $fromOnboarding ? ['onboarding' => '1'] : [];
    if ($returnToDeploy) $redirectQuery['return'] = 'deploy';
    if ($createdClientId > 0) $redirectQuery['created'] = $createdClientId;
    if ($action === 'plan_identity') $redirectQuery['add'] = '1';
    header('Location: clients.php' . ($redirectQuery ? '?' . http_build_query($redirectQuery) : ''));
    exit;
}

$customerOnboardingPlan = $_SESSION['mp_customer_onboarding_plan'] ?? null;
if (!$isAdmin
    || !is_array($customerOnboardingPlan)
    || !mp_managed_customer_web_onboarding_plan_current(
        $customerOnboardingPlan,
        tenant_require(),
        $actorUserId,
        null,
        db()
    )) {
    unset($_SESSION['mp_customer_onboarding_plan']);
    $customerOnboardingPlan = null;
}

$clients = tenant_query(db(),
    'SELECT c.*, (SELECT COUNT(*) FROM agents a WHERE a.client_id=c.id AND a.tenant_id=c.tenant_id AND a.is_archived=0) AS agent_count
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
    $rows = tenant_query(db(),
        "SELECT a.client_id,
                COUNT(*) AS total,
                SUM(CASE WHEN a.last_seen_at IS NOT NULL
                          AND TIMESTAMPDIFF(SECOND, a.last_seen_at, UTC_TIMESTAMP())
                              <= GREATEST(30, COALESCE(NULLIF(a.heartbeat_secs, 0), 60)) * 2.5
                     THEN 1 ELSE 0 END) AS online_count,
                COALESCE(SUM(al.open_ct), 0) AS open_alerts
           FROM agents a JOIN clients c ON c.id = a.client_id
           LEFT JOIN (SELECT agent_id, COUNT(*) AS open_ct
                        FROM alerts WHERE status IN ('open','acked') GROUP BY agent_id) al
             ON al.agent_id = a.id
          WHERE a.is_archived = 0 AND c.tenant_id = ? AND a.tenant_id = ?
          GROUP BY a.client_id",
        [tenant_require(), tenant_require()]
    )->fetchAll();
    foreach ($rows as $h) $health[(int)$h['client_id']] = $h;
} catch (Throwable $e) { $health = []; }

// Shared active/inactive state is the latest frozen directory event, kept apart from local notes.
$sharedStatus = [];
try {
    $statusRows = tenant_query(db(),
        'SELECT o.suite_customer_id, o.status
           FROM managed_customer_outbox o
           JOIN clients c ON c.suite_customer_id = o.suite_customer_id AND c.suite_customer_version = o.source_version
          WHERE c.tenant_id = ? AND o.tenant_id = ?',
        [tenant_require(), tenant_require()]
    )->fetchAll();
    foreach ($statusRows as $s) $sharedStatus[(string)$s['suite_customer_id']] = (string)$s['status'];
} catch (Throwable $e) { $sharedStatus = []; }
$internalCount = count(array_filter($clients, static fn(array $c): bool => mp_house_reclaim_client_row_reserved($c)));
$businessCount = count($clients) - $internalCount;

$csrf = csrf_token();
$editReview = $customerOnboardingPlan !== null && (string)($_GET['edit'] ?? '') === '1';
$draft = $_SESSION['mp_customer_onboarding_input'] ?? [];
if (!is_array($draft) || ($draft['tenant_id'] ?? null) !== tenant_require() || ($draft['actor_user_id'] ?? null) !== $actorUserId) $draft = [];
if ($editReview) $draft = ['name' => $customerOnboardingPlan['display_name'],
    'identity_tenant_slug' => $customerOnboardingPlan['identity_tenant_slug'],
    'weekly_report_email' => $customerOnboardingPlan['weekly_report_email'],
    'owner_invite_email' => $customerOnboardingPlan['owner_invite_email'],
    'invite_owner' => $customerOnboardingPlan['owner_invite_email'] !== null,
    'portal_only' => $customerOnboardingPlan['weekly_report_email'] === null];
$showAdd = (string)($_GET['add'] ?? '') === '1' || !$clients || $editReview || $draft !== [];
$createdClient = null;
$createdRequest = $_GET['created'] ?? null;
foreach ($clients as $c) if (is_string($createdRequest) && (string)$c['id'] === $createdRequest) $createdClient = $c;
$houseOwnerStatusUrl = null;
if ($isAdmin && $houseOwnerChoice && $createdClient !== null) {
    $houseOwnerStatusUrl = mp_managed_customer_web_owner_status_url(db(), tenant_require(), (int)$createdClient['id']);
}
$addQuery = 'add=1' . ($fromOnboarding ? '&onboarding=1' : '') . ($returnToDeploy ? '&return=deploy' : '');
// "More options" (the client ID and who owns the customer portal) stays closed until it is needed: when
// editing a review, when the server refused the form, or when an owner address was already typed.
$moreOpen = $editReview || ($flash !== null && ($flash[0] ?? '') === 'err' && $draft !== [])
    || trim((string)($draft['owner_invite_email'] ?? '')) !== '';
// The guided tour runs only for a person who started it: a saved position that is still active.
$tourLive = !empty($onboardingPresentation['persisted']) && ($onboardingPresentation['status'] ?? '') === 'active';
layout_header('Clients & computers', $user);
?>
<link rel="stylesheet" href="assets/css/setup.css?v=<?= e(MP_ASSET_VER) ?>">
<?php mp_page_head('Clients & computers', [
    'summary' => 'Choose a client to see its computers, or add a business you support.',
    'actions' => function () use ($isAdmin, $showAdd, $customerOnboardingPlan, $createdClient, $addQuery): void { ?>
  <div class="clients-toolbar"><a class="btn-ghost" href="computers.php">All computers</a><?php if ($isAdmin): /* filled only while no add form, review or "is saved" step is open: those carry the page's one primary */ ?><a class="<?= $showAdd || $customerOnboardingPlan !== null || $createdClient !== null ? 'btn-ghost' : 'btn-primary' ?>" href="clients.php?<?= e($addQuery) ?>#add-client">+ Add client</a><?php endif; ?></div>
<?php }]); ?>
<?php if ($fromOnboarding): ?><p><a class="btn-sm btn-ghost" href="onboarding.php<?= $tourLive ? '?tour=1' : '' ?>">Back to Get set up</a></p><?php endif; ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>" role="status"><?= e($flash[1]) ?></div><?php endif; ?>
<?php if ($createdClient !== null): /* the one next step after adding a client */ ?>
<div class="mp-callout client-saved"><div><h3><?= e($createdClient['name']) ?> is saved</h3>
  <p><?= $providerInvitations ? 'Portal setup continues automatically for an active MSP workspace. You can add its first computer while setup finishes.' : 'The next step creates a setup link for its first computer.' ?></p>
  <?php if ($providerInvitations): ?><a href="https://id.8westit.com/managed-clients.php">MSP owner: check client access &amp; invitations</a><?php endif; ?></div>
  <a class="btn-primary" href="deploy.php?client_id=<?= (int)$createdClient['id'] ?><?= $fromOnboarding ? '&amp;onboarding=1' : '' ?>"<?= $onboardingEligible ? ' data-mp-tour="clients-navigate"' : '' ?>>Add first computer</a></div>
<?php endif; ?>
<?php if ($houseOwnerStatusUrl !== null): ?><p><a class="btn-ghost" href="<?= e($houseOwnerStatusUrl) ?>">Manage Users for This Client</a><span class="muted small">8 West ID checks your current access to this client. Saving owner intent does not confirm delivery or acceptance.</span></p><?php endif; ?>

<?php if ($customerOnboardingPlan !== null && !$editReview): ?>
<section class="card client-onboarding" id="add-client" data-mp-tour="clients-card">
  <h3>Review <?= e($customerOnboardingPlan['display_name']) ?></h3>
  <dl class="client-review-summary">
    <dt>Business name</dt><dd><?= e($customerOnboardingPlan['display_name']) ?></dd>
    <dt>Weekly report goes to</dt><dd><?= $customerOnboardingPlan['weekly_report_email'] === null ? 'Nobody yet. No report is sent until you add a contact.' : e($customerOnboardingPlan['weekly_report_email']) ?></dd>
    <dt>Customer portal owner <?= $customerOnboardingPlan['owner_invite_email'] !== null && $providerInvitations ? '(will be invited)' : '(no invitation)' ?></dt><dd><?= $customerOnboardingPlan['owner_invite_email'] === null ? 'Nobody yet' : e($customerOnboardingPlan['owner_invite_email']) ?></dd>
    <dt>Client ID (permanent)</dt><dd><?= e($customerOnboardingPlan['identity_tenant_slug']) ?></dd>
  </dl>
  <p>Nothing has been created yet.</p>
  <div class="setup-actions">
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="apply_identity">
      <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
      <?php if ($returnToDeploy): ?><input type="hidden" name="return" value="deploy"><?php endif; ?>
      <button class="btn-primary" data-mp-tour="clients-submit">Add client<?= $returnToDeploy ? ' & continue' : '' ?></button>
    </form>
    <a class="btn-ghost" href="clients.php?<?= e($addQuery) ?>&amp;edit=1#add-client">Edit details</a>
    <form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="cancel_identity"><?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?><button class="btn-ghost">Cancel</button></form>
  </div>
  <details class="setup-details"><summary>What else does Add client do?</summary><div class="setup-details-content">
    <p class="muted small">This adds a client inside your current Milepost organization. It does not create another Milepost tenant.</p>
    <p class="muted small">The client ID name cannot be renamed later. No invitation email is sent by this step.</p>
    <?php if ($houseOwnerChoice && $customerOnboardingPlan['owner_invite_email'] !== null): ?><p class="muted small">This saves the selected first-owner address separately from the report contact. The initial owner choice cannot be changed here after saving. It does not queue or send an owner invitation. After saving, review the invitation in 8 West ID, which checks your access before you send it. Delivery and acceptance are separate.</p><?php endif; ?>
    <p class="muted small">It creates the client record and records the shared customer setup for Safeharbor and 8 West ID together. Their existing delivery rules still apply. This step does not create billing, post an invoice, or control a computer.</p>
  </div></details>
</section>
<?php elseif ($isAdmin): ?>
<details class="card client-onboarding" id="add-client" data-mp-tour="clients-card" <?= $showAdd ? 'open' : '' ?>>
  <summary>Add a client</summary>
  <p class="muted">A client is a business you support.</p>
  <form method="post" class="setup-form" id="customer-onboarding-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="plan_identity">
    <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
    <?php if ($returnToDeploy): ?><input type="hidden" name="return" value="deploy"><?php endif; ?>
    <label data-mp-tour="clients-name">Business name<input id="customer-name" name="name" required maxlength="128" autocomplete="organization" placeholder="Harbor Dental" value="<?= e($draft['name'] ?? '') ?>"></label>
    <label>Who gets this client’s weekly report?<input id="customer-report-email" name="weekly_report_email" type="email" required maxlength="190" autocomplete="email" placeholder="name@example.com" value="<?= e($draft['weekly_report_email'] ?? '') ?>"></label>
    <label class="checkbox"><input id="customer-portal-only" name="portal_only" type="checkbox" value="1" <?= !empty($draft['portal_only']) ? 'checked' : '' ?>><span>Add the report contact later<span class="muted small">No report is sent and nobody is invited until you add one.</span></span></label>
    <?php /* Who owns the customer portal. Outside the house workspace this box starts ticked, and with
             invitations on it invites the report contact: nobody may be invited by a control they did not
             see, so there it sits in plain sight, above "More options". In the house workspace it starts
             unticked, has its own address box and sends nothing, so it stays with the other rare choices. */
          ob_start(); ?>
    <label class="checkbox"><input id="customer-invite-owner" name="invite_owner" type="checkbox" value="1" <?= ($draft['invite_owner'] ?? !$houseOwnerChoice) ? 'checked' : '' ?>><span><?= $houseOwnerChoice ? 'Choose who owns the customer portal' : ($providerInvitations ? 'Invite this contact to the customer portal as its owner' : 'Make this contact the customer portal owner later') ?><span class="muted small"><?= $providerInvitations ? 'After you confirm, eligible workspace setup prepares the invitation. Your MSP owner can check client access in 8 West ID for its delivery status.' : 'This records your choice. No invitation email is sent now.' ?></span></span></label>
    <?php if ($houseOwnerChoice): ?><label>First-owner email<input id="customer-owner-email" name="owner_invite_email" type="email" maxlength="190" autocomplete="off" placeholder="owner@example.com" value="<?= e($draft['owner_invite_email'] ?? '') ?>"><span class="muted small">Choose this address explicitly. It can differ from the report contact. A report contact is still required to request an owner invitation.</span></label><?php endif; ?>
    <?php $ownerChoice = (string)ob_get_clean(); if (!$houseOwnerChoice) echo $ownerChoice; ?>
    <details class="setup-details" id="customer-more-options" <?= $moreOpen ? 'open' : '' ?>>
      <summary>More options</summary>
      <div class="setup-details-content">
        <label>Client ID<input id="customer-id-slug" name="identity_tenant_slug" required maxlength="63" pattern="[a-z0-9][a-z0-9\-]{1,62}" autocomplete="off" placeholder="harbor-dental" value="<?= e($draft['identity_tenant_slug'] ?? '') ?>"><span class="muted small">Suggested from the business name. It links this client across 8 West apps and can’t be changed later.</span></label>
        <?php if ($houseOwnerChoice) echo $ownerChoice; ?>
      </div>
    </details>
    <div class="setup-actions"><button class="btn-primary" data-mp-tour="clients-submit">Review client</button><?php if ($editReview): /* editing a review: the way out is back to it. Discarding the client is the review's own Cancel. */ ?><a class="btn-ghost" href="clients.php?<?= e($addQuery) ?>#add-client">Back to review</a><?php else: ?><button type="submit" class="btn-ghost" form="customer-cancel-form" formnovalidate>Cancel</button><?php endif; ?></div>
    <p class="muted small">You will review the details before anything is created.</p>
  </form>
  <?php /* Cancel is its own small form: it clears what was typed (the same cancel_identity the review uses).
           It is offered on a fresh form only, never while a review is being edited. */ ?>
  <form method="post" id="customer-cancel-form"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="cancel_identity"><?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?></form>
</details>
<?php else: ?>
<div class="client-review-note client-onboarding" data-mp-tour="clients-card">Need to add a client? Ask an admin to create its shared customer identity. You can add computers to an existing client.</div>
<?php endif; ?>

<section class="card" <?= $onboardingEligible && $onboardingState['client_created'] ? 'data-mp-tour="clients-success"' : '' ?>>
  <div class="card-head"><h3>Your clients</h3><span class="muted small"><?= $businessCount ?> business<?= $businessCount === 1 ? '' : 'es' ?><?= $internalCount > 0 ? ' · ' . $internalCount . ' internal' : '' ?></span></div>
  <link rel="stylesheet" href="assets/css/client.css?v=<?= e(MP_ASSET_VER) ?>">
  <?php if (count($clients) > 1): ?>
  <label class="client-search" for="client-filter">Find a client
    <input type="search" id="client-filter" autocomplete="off" placeholder="Type a name" data-client-filter></label>
  <p class="muted" data-client-filter-none hidden role="status">No client matches. Clear the box to see them all.</p>
  <?php endif; ?>
  <div class="setup-table-scroll"><table class="grid" data-phone="stack" data-client-list>
    <thead><tr><th>Client</th><th>Computers</th><th>Needs attention</th><th>Next step</th><th></th></tr></thead><tbody>
    <?php foreach ($clients as $c):
        $h = $health[(int)$c['id']] ?? null;
        $total = (int)($h['total'] ?? $c['agent_count'] ?? 0);
        $online = (int)($h['online_count'] ?? 0);
        $alerts = (int)($h['open_alerts'] ?? 0); ?>
      <tr>
        <td><a href="client.php?id=<?= (int)$c['id'] ?>"><strong><?= e($c['name']) ?></strong></a>
          <?php $sharedId = is_string($c['suite_customer_id'] ?? null) && mp_managed_customer_uuidv4_valid((string)$c['suite_customer_id'])
              && (int)($c['suite_customer_version'] ?? 0) >= 1 ? (string)$c['suite_customer_id'] : null; ?>
          <?php /* A line under the name only when there is something to say. A client that is linked to the
                   other apps and active says nothing. */
          $reserved = mp_house_reclaim_client_row_reserved($c);
          $state = $sharedId !== null ? ($sharedStatus[$sharedId] ?? null) : null;
          $note = $reserved ? 'Used by Milepost for recovered computers'
              : ($sharedId === null ? 'Not linked to other apps'
              : ($state === 'inactive' ? 'Inactive' : ($state === 'active' ? '' : 'Status unavailable')));
          if ($note !== ''): ?><div class="client-row-tags"><span class="tag"><?= e($note) ?></span></div><?php endif; ?>
          <?php if (!empty($c['notes']) && !mp_house_reclaim_client_row_reserved($c)): ?><details class="client-notes"><summary>Notes</summary><p><?= e($c['notes']) ?></p></details><?php endif; ?></td>
        <td><?php if ($total === 0): ?><span class="muted">No computers yet</span><?php elseif ($h === null): ?><?= $total ?> · status unavailable<?php else: ?><span class="dot dot-lead <?= $online > 0 ? 'dot-on' : 'dot-off' ?>" aria-hidden="true"></span><?= $online ?> of <?= $total ?> online<?php endif; ?></td>
        <td><?php if ($total > 0 && $h === null): ?><span class="muted">Unavailable</span><?php elseif ($alerts > 0): ?><a href="client.php?id=<?= (int)$c['id'] ?>"><?= $alerts ?> open alert<?= $alerts === 1 ? '' : 's' ?></a><?php else: ?><span class="muted">No open alerts</span><?php endif; ?></td>
        <td><?php if ($reserved): ?><span class="muted" aria-hidden="true">—</span><?php elseif ($total === 0): ?><a class="client-list-empty-link" href="deploy.php?client_id=<?= (int)$c['id'] ?>">Add first computer →</a><?php else: ?><a class="client-list-empty-link" href="client.php?id=<?= (int)$c['id'] ?>">View computers →</a><?php endif; ?></td>
        <?php /* The row's menu holds what the row offered before: the shared details (for anyone who saw that
                 link) and, for an administrator, removing the client. Who may do either is unchanged. */
        $mayRemove = $isAdmin && !mp_house_reclaim_client_row_reserved($c); ?>
        <td><?php if ($mayRemove || (!$reserved && $sharedId !== null)): ?><details class="client-row-menu"><summary aria-label="Manage <?= e($c['name']) ?>">Manage</summary><div class="client-row-menu-items"><?php if (!$reserved && $sharedId !== null): ?><a class="btn-sm btn-ghost" href="suite_customer_metadata.php?customer_id=<?= e($sharedId) ?>&amp;expected_version=<?= (int)$c['suite_customer_version'] ?>">Shared details</a><?php endif; ?><?php if ($isAdmin && !mp_house_reclaim_client_row_reserved($c)): ?><form method="post" data-confirm="Remove <?= e($c['name']) ?>? Only a client with no assigned computers can be removed. All its enrollment keys will be deleted and existing setup links will stop working."><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn-sm btn-ghost">Remove client</button></form><?php endif; ?></div></details><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$clients): ?><tr><td colspan="5"><div class="mp-empty"><b>Your first client starts here</b><span class="muted">Add a business you support, then connect its first computer.</span><?php if ($isAdmin): ?><a class="btn-ghost" href="clients.php?add=1#add-client">Add client →</a><?php endif; ?></div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<?php if ($onboardingEligible): ?>
<?php if ($createdClient === null && $onboardingState['client_created']):
    /* Back on this page with a client and no "is saved" card: the next step is still one click away and
       still knows the client, so Add a computer does not ask "Who is this computer for?" again. */
    $nextClients = array_values(array_filter($clients, static fn(array $c): bool => !mp_house_reclaim_client_row_reserved($c))); ?>
<p data-mp-tour="clients-navigate"><a class="btn-sm btn-ghost" href="deploy.php?onboarding=1<?= count($nextClients) === 1 ? '&amp;client_id=' . (int)$nextClients[0]['id'] : '' ?>">Add first computer</a></p>
<?php endif; ?>
<div id="mp-westy-onboarding"
     data-page="clients" data-autostart="<?= $tourLive ? '1' : '0' ?>"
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
  var manuallyEdited = slug.value !== '';
  slug.addEventListener('input', function () { manuallyEdited = slug.value !== ''; });
  // The client ID sits inside "More options". A required box inside a closed section fails without a
  // word in the browser, so the section opens by itself whenever a box in it needs the person: the
  // suggestion came out empty, or the browser refused what is in the box.
  var more = document.getElementById('customer-more-options');
  var reveal = function () { if (more) more.open = true; };
  name.addEventListener('input', function () {
    if (manuallyEdited) return;
    slug.value = name.value.toLowerCase().normalize('NFKD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .slice(0, 63);
    if (slug.value === '' && name.value.trim() !== '') reveal();
  });
  // The browser tells every refused box at once, but shows its message on, and puts the person in, the
  // first one only. So only the first refused box is acted on here: with an empty form that is the
  // business name, which is in plain view, and nothing may pull the person away from it.
  var firstRefused = function (form) {
    if (!form) return null;
    for (var i = 0; i < form.elements.length; i++) {
      var control = form.elements[i];
      if (control.willValidate && !control.validity.valid) return control;
    }
    return null;
  };
  if (more) Array.prototype.forEach.call(more.querySelectorAll('input'), function (box) {
    box.addEventListener('invalid', function () {
      if (more.open) return;            // in view already: the browser shows its own message
      if (firstRefused(box.form) !== box) return;   // the browser is already showing an earlier box
      more.open = true;
      // The browser could not show its message on a box nobody could see. The box is in view now, so
      // put the person in it and have the browser say what is wrong, on this same press of the button.
      window.setTimeout(function () {
        box.focus();
        if (typeof box.reportValidity === 'function') box.reportValidity();
      }, 0);
    });
  });
})();

// The explicit no-contact choice sends neither a report address nor an invitation choice.
// The server still decides; this only keeps the form consistent with that choice.
(function () {
  var portalOnly = document.getElementById('customer-portal-only');
  var email = document.getElementById('customer-report-email');
  var invite = document.getElementById('customer-invite-owner');
  var owner = document.getElementById('customer-owner-email');
  if (!portalOnly || !email || !invite) return;
  var sync = function () {
    email.required = !portalOnly.checked;
    email.disabled = portalOnly.checked;
    invite.disabled = portalOnly.checked;
    if (owner) {
      owner.required = !portalOnly.checked && invite.checked;
      owner.disabled = !owner.required;
    }
  };
  portalOnly.addEventListener('change', sync);
  invite.addEventListener('change', sync);
  sync();
})();
</script>
<script>
// Find a client: narrows the list as you type. It reads the names already on the page and asks nothing.
(function () {
  var box = document.querySelector('[data-client-filter]');
  var list = document.querySelector('[data-client-list] tbody');
  var none = document.querySelector('[data-client-filter-none]');
  if (!box || !list) return;
  box.addEventListener('input', function () {
    var want = box.value.trim().toLowerCase(), shown = 0;
    Array.prototype.forEach.call(list.rows, function (row) {
      var name = row.cells.length ? row.cells[0].querySelector('strong') : null;
      var hit = !name || want === '' || name.textContent.toLowerCase().indexOf(want) !== -1;
      row.hidden = !hit;
      if (hit) shown++;
    });
    if (none) none.hidden = shown > 0;
  });
})();
</script>
<?php layout_footer();
