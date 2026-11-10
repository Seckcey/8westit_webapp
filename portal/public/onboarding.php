<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/onboarding.php';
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

$steps = [
    [
        'done' => $state['client_created'],
        'title' => 'Add the first client',
        'text' => 'Create the first business whose computers you will manage.',
        'href' => 'clients.php?onboarding=1',
        'action' => 'Add a client',
    ],
    [
        'done' => $state['deployment_created'],
        'title' => 'Create a deployment link',
        'text' => 'Choose that client and create the secure installer link.',
        'href' => 'deploy.php?onboarding=1',
        'action' => 'Create deployment',
    ],
    [
        'done' => $state['agent_seen'],
        'title' => 'Connect the first computer',
        'text' => 'Run the installer. This step completes after the computer checks in once.',
        'href' => 'onboarding.php',
        'action' => 'Check again',
    ],
    [
        'done' => false,
        'optional' => true,
        'title' => 'Invite your team',
        'text' => 'Optional: manage technicians and licensed seats in 8 West ID.',
        'href' => mp_onboarding_team_url(),
        'action' => 'Manage team',
    ],
];

layout_header('Get started', $user);
?>
<div class="page-head"><h2><?php if ($state['complete']): ?><?= e($tenantName) ?> is ready in Milepost<?php else: ?>Set up <?= e($tenantName) ?> in Milepost<?php endif; ?></h2></div>
<p class="page-sub"><?= $state['complete']
    ? 'Your first computer has checked in. You can return here whenever you want.'
    : 'Follow these steps to start managing your first computer.' ?></p>

<section class="card" data-mp-tour="onboarding-overview">
  <?php /* A route of mile markers: done steps are green with a check, the step you are on is blue with
           its number, later steps are outlined. Only the step you are on has the filled button. */ ?>
  <ol class="mp-route" aria-label="Setup steps">
  <?php $nowShown = false; foreach ($steps as $number => $step):
      $done = !empty($step['done']); $optional = !empty($step['optional']);
      $isNow = !$done && !$optional && !$nowShown;
      if ($isNow) $nowShown = true; ?>
    <li class="<?= $done ? 'is-done' : ($isNow ? 'is-now' : '') ?>">
      <span class="mp-route-mark" aria-hidden="true"><?= $done ? '&#10003;' : $number + 1 ?></span>
      <div class="mp-route-copy">
        <b><?php if ($done): ?><span class="mp-visually-hidden">Done: </span><?php endif; ?><?= e($step['title']) ?><?= $optional ? ' <span class="tag">Optional</span>' : '' ?></b>
        <p><?= e($step['text']) ?></p>
      </div>
      <a class="btn-sm <?= $isNow ? 'btn-primary' : 'btn-ghost' ?>" href="<?= e($step['href']) ?>" <?= !$done && !$optional ? 'data-mp-tour="onboarding-navigate"' : '' ?>>
        <?= $done ? 'Review' : e($step['action']) ?>
      </a>
    </li>
  <?php endforeach; ?>
  </ol>
</section>

<?php if (!$state['agent_seen']): ?>
<section class="card mp-onboarding-wait" data-mp-tour="onboarding-wait">
  <div class="mp-panel-title">Waiting for your first computer</div>
  <p class="muted">Run the installer on the computer. Milepost will recognize it here after it connects.</p>
  <button class="btn-sm btn-ghost" type="button" data-mp-tour="onboarding-poll" onclick="window.location.reload()">Check again</button>
</section>
<p class="muted small">Westy checks for the first connection automatically while this page is open.</p>
<?php else: ?>
<section class="card mp-onboarding-success" data-mp-tour="onboarding-success">
  <div class="mp-panel-title">Your first computer is connected</div>
  <p class="muted">Milepost received its first check-in. You can now see it in your computer list.</p>
  <p><a class="btn-primary" data-mp-tour="onboarding-dashboard" href="computers.php">Show me my computer</a></p>
</section>
<?php endif; ?>
<p><button type="button" class="btn-sm btn-ghost" data-mp-tour-replay>Show the Westy tutorial</button></p>
<div id="mp-westy-onboarding"
     data-page="onboarding" data-autostart="<?= $presentation['status'] === 'active' || (string)($_GET['tour'] ?? '') === '1' ? '1' : '0' ?>"
     data-status="<?= e($presentation['status']) ?>" data-scene="<?= e($presentation['last_scene']) ?>"
     data-state-url="onboarding_state.php" data-csrf="<?= e(csrf_token()) ?>"
     data-client-created="<?= $state['client_created'] ? '1' : '0' ?>"
     data-deployment-created="<?= $state['deployment_created'] ? '1' : '0' ?>"
     data-agent-seen="<?= $state['agent_seen'] ? '1' : '0' ?>"></div>
<?php layout_footer();
