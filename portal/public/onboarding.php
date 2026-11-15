<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/onboarding.php';
require_once __DIR__ . '/../lib/home.php';
enforce_https();
$user = require_login();
$tenantId = tenant_require();
$state = mp_onboarding_snapshot(db(), $tenantId);

if (!$state['eligible'] || ($user['role'] ?? '') !== 'admin') {
    header('Location: index.php');
    exit;
}
$presentation = mp_onboarding_presentation(db(), $tenantId, (int)($user['id'] ?? 0));
$tenantStmt = db()->prepare('SELECT name FROM tenants WHERE id = ? AND status = \'active\'');
$tenantStmt->execute([$tenantId]);
$tenantName = trim((string)($tenantStmt->fetchColumn() ?: 'your business'));

// What is done comes only from $state. The route's names and addresses come from the same function
// Home uses (mp_home_first_steps_route), so the two pages cannot name step 1 differently: one client is
// named, several are counted, and step 2 opens Add a computer for the client, or continues the setup
// link that is already waiting, without asking "Who is this computer for?" again. Only row numbers enter
// an address; a setup link's secret is never read here.
$route = ['client_href' => 'clients.php?onboarding=1', 'computer_href' => 'deploy.php?onboarding=1',
    'client_name' => '', 'link_ready' => false];
try {
    $route = mp_home_first_steps_route(mp_home_snapshot(
        $tenantId,
        mp_home_clients_read(db(), $tenantId),
        [],
        $state['agent_seen'] ? [] : mp_home_setups_read(db(), $tenantId, gmdate('Y-m-d H:i:s')),
        []
    ), true);
} catch (TenantScopeMissing|TenantNotScoped $e) {
    throw $e;
} catch (Throwable $e) {
    // The route still works without the name: step 2 asks which client, as it always could.
}
$route = array_merge($route, ['computer_done' => $state['agent_seen'], 'tour' => true, 'label' => 'Setup steps']);

layout_header('Get set up', $user);
?>
<?php mp_page_head('Get set up', [
    'crumbs' => [['Home', 'index.php']],
    'summary' => $state['complete']
        ? $tenantName . ' is looking after its first computer. You can come back here whenever you want.'
        : 'Three steps and ' . $tenantName . ' is looking after its first computer.',
]); ?>

<section class="card" data-mp-tour="onboarding-overview">
  <?php /* The same route as Home's first run: one component, the same words. Done steps are green with
           a check, the step you are on is blue with its number and has the one filled button. */
        $canAddClient = true; $clientsKnown = true; $hasClient = $state['client_created'];
        $inviteUrl = mp_onboarding_team_url();
        require __DIR__ . '/../resources/views/home_first_steps.php'; ?>
</section>

<?php if ($state['agent_seen']): ?>
<?php /* Setup ends on the new computer's own page, with what Milepost now does for it one click away:
         connect to it, and its alerts and its updates (the lists, opened on its client). Without a computer
         of this MSP's own to show (one moved to the house during a suspension), the computer list. */
      $firstComputer = mp_onboarding_first_computer(db(), $tenantId);
      $firstClient = $firstComputer !== null && $firstComputer['client_id'] > 0 ? '?client=' . $firstComputer['client_id'] : '';
      $firstAlerts = 'alerts.php' . $firstClient;
      $firstUpdates = 'patches.php' . $firstClient;
      // Connect, worded and offered exactly as the computer's own page offers it, from the same decision
      // (mp_remote_access_decision()), and never for a computer with no client: remote.php opens a
      // computer through its client. No button there, no pointer here.
      $firstConnect = $firstComputer !== null && $firstComputer['client_id'] > 0
          ? mp_onboarding_remote_label($firstComputer['agent'], mp_remote_access_decision($firstComputer['agent'],
              mp_remote_latest_receipt(db(), $tenantId, $firstComputer['id']), agent_is_online($firstComputer['agent'])))
          : ''; ?>
<section class="card mp-onboarding-success" data-mp-tour="onboarding-success">
  <div class="mp-panel-title">Your first computer is connected</div>
  <p class="muted">Milepost received its first check-in. It now watches the computer for problems and keeps track of its updates.</p>
  <?php if ($firstComputer !== null): ?>
  <ul class="mp-onboarding-next">
    <?php if ($firstConnect !== ''): ?>
    <li><a href="remote.php?id=<?= (int)$firstComputer['id'] ?>"><?= e($firstConnect) ?></a>: <?= str_starts_with($firstConnect, 'Connect')
        ? 'work on the computer from Milepost.' : 'what it needs before you can connect to it from Milepost.' ?></li>
    <?php endif; ?>
    <li><a href="<?= e($firstAlerts) ?>">Its alerts</a>: when something goes wrong on it, the alert shows up there and in Needs attention.</li>
    <li><a href="<?= e($firstUpdates) ?>">Its updates</a>: which updates it is waiting for, and when they install.</li>
  </ul>
  <?php endif; ?>
  <p><a class="btn-primary" data-mp-tour="onboarding-computer" href="<?= $firstComputer !== null ? 'agent.php?id=' . (int)$firstComputer['id'] : 'computers.php' ?>">Show me my computer</a></p>
</section>
<?php elseif ($state['deployment_created']): ?>
<section class="card mp-onboarding-wait" data-mp-tour="onboarding-wait">
  <div class="mp-panel-title">Waiting for the first computer</div>
  <p class="muted">Run the installer on the computer. This page looks again every 10 seconds while it is open, and shows the computer as soon as it checks in.</p>
  <a class="btn-sm btn-ghost" data-mp-tour="onboarding-poll" href="onboarding.php">Check now</a>
</section>
<?php endif; ?>
<p class="mp-route-tour">Want a guided tour? <button type="button" class="btn-sm btn-ghost" data-mp-tour-replay>Show me around</button></p>
<?php /* The tour starts only when the person asks for it: this button, or a link that carries tour=1. */ ?>
<div id="mp-westy-onboarding"
     data-page="onboarding" data-autostart="<?= (string)($_GET['tour'] ?? '') === '1' ? '1' : '0' ?>"
     data-status="<?= e($presentation['status']) ?>" data-scene="<?= e($presentation['last_scene']) ?>"
     data-state-url="onboarding_state.php" data-csrf="<?= e(csrf_token()) ?>"
     data-client-created="<?= $state['client_created'] ? '1' : '0' ?>"
     data-deployment-created="<?= $state['deployment_created'] ? '1' : '0' ?>"
     data-agent-seen="<?= $state['agent_seen'] ? '1' : '0' ?>"></div>
<?php layout_footer();
