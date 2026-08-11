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
<div class="page-head"><h2><?= $state['complete'] ? 'Milepost is ready' : 'Set up Milepost' ?></h2></div>
<p class="page-sub"><?= $state['complete']
    ? 'Your first computer has checked in. You can return here whenever you want.'
    : 'Follow these steps to start managing your first computer.' ?></p>

<section class="card">
  <ol class="mp-onboarding-list">
  <?php foreach ($steps as $step): ?>
    <li style="margin-bottom:1.25rem;">
      <div class="mp-panel-title">
        <?= !empty($step['done']) ? '&#10003;' : (!empty($step['optional']) ? '&#9675;' : '&#8226;') ?>
        <?= e($step['title']) ?><?= !empty($step['optional']) ? ' <span class="muted small">Optional</span>' : '' ?>
      </div>
      <p class="muted"><?= e($step['text']) ?></p>
      <a class="btn-sm <?= !empty($step['done']) ? 'btn-ghost' : 'btn-primary' ?>" href="<?= e($step['href']) ?>">
        <?= !empty($step['done']) ? 'Review' : e($step['action']) ?>
      </a>
    </li>
  <?php endforeach; ?>
  </ol>
</section>

<?php if (!$state['agent_seen']): ?>
<p class="muted small">Waiting for the first computer? This page refreshes automatically.</p>
<script>window.setTimeout(function () { window.location.reload(); }, 15000);</script>
<?php else: ?>
<p><a class="btn-primary" href="index.php">Open the dashboard</a></p>
<?php endif; ?>
<?php layout_footer();
