<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/onboarding.php';
require_once __DIR__ . '/../lib/work_queue.php';
require_once __DIR__ . '/../lib/home.php';
require_once __DIR__ . '/../lib/ai.php';
enforce_https();
$user = require_login();
$tenantId = tenant_require();

// Preserve receipt-bound first-run onboarding for automatically provisioned owners.
// The house staff Home uses client facts below and does not create a tenant or an enrollment.
$onboarding = mp_onboarding_snapshot(db(), tenant_require());
$onboardingPresentation = mp_onboarding_tutorial_default_state();
if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']) {
    $onboardingPresentation = mp_onboarding_presentation(db(), tenant_require(), (int)($user['id'] ?? 0));
}
if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']
    && $onboardingPresentation['status'] === 'active') {
    header('Location: onboarding.php');
    exit;
}

$sources = ['clients' => true, 'agents' => true, 'setups' => true, 'alerts' => true];
$clients = []; $agents = []; $setups = []; $alerts = [];
try { $clients = mp_home_clients_read(db(), $tenantId); }
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $sources['clients'] = false; }
try {
    $agents = tenant_query(db(),
        'SELECT a.id, a.tenant_id, a.client_id, a.hostname, a.display_name, a.last_seen_at,
                a.heartbeat_secs, a.is_archived, c.name AS client_name
           FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE a.is_archived = 0 AND a.tenant_id = ? ORDER BY c.name, a.hostname',
        [$tenantId, $tenantId]
    )->fetchAll();
}
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $sources['agents'] = false; }
try { $setups = mp_home_setups_read(db(), $tenantId, gmdate('Y-m-d H:i:s')); }
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $sources['setups'] = false; }
try { $alerts = alerts_list('active', 500); }
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $sources['alerts'] = false; }
$sources['alerts_limited'] = count($alerts) >= 500;
$ids = array_map(static fn(array $row): int => (int)$row['id'], $agents);
$live = rt_enabled() ? rt_presence($ids, tenant_effective()) : [];
foreach ($agents as &$agent) $agent['_online'] = agent_is_online_with_presence($agent, $live);
unset($agent);
$patchOn = patch_enabled();
$patchFleet = $patchOn ? patch_fleet() : [];
$queue = work_queue_snapshot($alerts, $patchFleet, $agents, work_queue_recent_failed_jobs(40), $patchOn);
$networkAlerts = (function_exists('snmp_network_alerts_open_count') ? snmp_network_alerts_open_count() : 0)
    + (function_exists('snmp_network_rule_alerts_open_count') ? snmp_network_rule_alerts_open_count() : 0);
$home = mp_home_snapshot($tenantId, $clients, $agents, $setups, $queue, $sources, $networkAlerts);
$preferences = is_array($_SESSION['suite_preferences'] ?? null) ? $_SESSION['suite_preferences'] : [];
$greeting = mp_home_greeting($user, (string)($preferences['time_zone'] ?? 'UTC'), time());
$hasWesty = in_array($user['role'] ?? '', ['admin', 'tech'], true) && ai_enabled();
$canAddClient = ($user['role'] ?? '') === 'admin';
$hasSetupClient = array_filter($home['clients'], static fn(array $client): bool => $client['setup_allowed']) !== [];
$setup = $home['setup'];
$showFirstComputer = $home['computer_count'] === 0 && $home['sources']['agents'];
layout_header('Home', $user);
?>
<link rel="stylesheet" href="assets/css/home.css?v=<?= e(MP_ASSET_VER) ?>">
<div class="mp-home">
  <section class="home-welcome" aria-labelledby="home-greeting">
    <div class="home-welcome-copy">
      <h1 id="home-greeting"><?= e($greeting) ?></h1>
      <p>A clear next step for every client.</p>
      <div class="home-summary" aria-label="Your work at a glance">
        <a href="work_queue.php" class="home-summary-item"><span class="home-summary-icon is-attention" aria-hidden="true">!</span>
          <span><?php if ($home['can_show_empty']): ?><strong><?= (int)$home['attention_count'] ?><?= $home['attention_limited'] ? '+' : '' ?></strong> <?= $home['attention_count'] === 1 ? 'item needs' : 'items need' ?> attention<?php else: ?>Some reports unavailable<?php endif; ?></span></a>
        <?php if ($home['sources']['setups'] && $home['sources']['agents'] && $home['sources']['clients']): ?>
        <a href="<?= e($setup['href'] ?? 'clients.php') ?>" class="home-summary-item"><span class="home-summary-icon is-setup" aria-hidden="true"><?= mp_nav_icon('settings') ?></span>
          <span><strong><?= (int)$home['setup_count'] ?></strong> <?= $home['setup_count'] === 1 ? 'client' : 'clients' ?> to finish setting up</span></a>
        <?php endif; ?>
      </div>
    </div>
    <div class="home-coast" aria-hidden="true">
      <img class="home-coast-day" src="assets/img/experience-coast-day.png" alt="" width="720" height="320" fetchpriority="high">
      <img class="home-coast-night" src="assets/img/experience-coast-night.png" alt="" width="720" height="320">
      <img class="home-coast-westy" src="assets/img/westy/westy-wave.png?v=<?= e(MP_ASSET_VER) ?>" alt="" width="88" height="88">
    </div>
  </section>

  <?php if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']
      && in_array($onboardingPresentation['status'], ['paused', 'skipped'], true)): ?>
  <div class="mp-next" data-mp-onboarding-reminder>
    <div class="mp-next-body"><span class="mp-next-label">Finish setting up Milepost</span>
      <span class="mp-next-text">Your guided introduction is ready when you are.</span></div>
    <a class="btn-sm btn-primary" href="onboarding.php?tour=1">Continue setup</a>
  </div>
  <?php endif; ?>

  <div class="home-start-grid">
    <section class="home-panel home-work" aria-labelledby="home-start-title">
      <div class="home-panel-heading"><h2 id="home-start-title">Start here</h2><a href="work_queue.php">See all work <span aria-hidden="true">›</span></a></div>
      <?php if (!$home['can_show_empty']): ?>
      <div class="home-source-note" role="status"><strong>Some reports could not load.</strong><p>The work below may be incomplete. <a href="index.php">Refresh Home</a> to try again.</p></div>
      <?php endif; ?>
      <?php foreach ($home['top_items'] as $item):
          $kind = (string)($item['kind'] ?? 'alert');
          $isRestart = $kind === 'patch' && stripos((string)$item['title'], 'restart') !== false;
          $tone = ($item['severity'] ?? '') === 'critical' ? 'attention' : ($kind === 'offline' ? 'neutral' : 'warning');
          $label = (string)($item['review_label'] ?? ($isRestart ? 'Review restart' : 'Review issue'));
          $context = implode(' · ', array_filter([(string)$item['client'], (string)$item['device']], static fn(string $part): bool => $part !== ''));
      ?>
      <article class="home-work-row">
        <span class="home-work-icon is-<?= e($tone) ?>" aria-hidden="true"><?= $isRestart ? '↻' : ($kind === 'offline' ? mp_nav_icon('deploy') : '!') ?></span>
        <div class="home-work-copy"><h3><?= e($item['title']) ?></h3><p><?= e($context) ?></p>
          <p class="home-work-age"><?php if ($isRestart): ?>Check with the person using it first<?php elseif (!empty($item['age_label'])): ?><?= e(($item['age_context'] ?? 'Reported') . ' ' . $item['age_label']) ?><?php elseif (!empty($item['at'])): ?>Reported <?= e(time_ago($item['at'])) ?><?php else: ?>Report time unavailable<?php endif; ?></p>
        </div>
        <a class="btn btn-primary home-review" href="<?= e($item['href']) ?>"><?= e($label) ?><span class="sr-only">: <?= e($item['device']) ?></span></a>
      </article>
      <?php endforeach; ?>
      <?php if ($home['network_alerts'] > 0): ?>
      <article class="home-work-row"><span class="home-work-icon is-attention" aria-hidden="true">!</span>
        <div class="home-work-copy"><h3><?= (int)$home['network_alerts'] ?> open network <?= $home['network_alerts'] === 1 ? 'alert' : 'alerts' ?></h3><p>Review the reported network equipment issue.</p></div>
        <a class="btn btn-primary home-review" href="alerts.php">Review alerts</a></article>
      <?php endif; ?>
      <?php if ($home['top_items'] === [] && $home['network_alerts'] === 0): ?>
      <div class="home-no-work">
        <span class="home-empty-icon" aria-hidden="true"><?= mp_nav_icon('deploy') ?></span>
        <h3><?= $showFirstComputer ? 'Let’s connect your first computer.' : 'No work found in the available reports.' ?></h3>
        <p><?= $showFirstComputer ? ($hasSetupClient || $canAddClient ? 'Choose its client, then follow the setup steps.' : 'Ask an administrator to add the client first. You can then connect its computer.') : 'You can check the computers or review all alerts for more detail.' ?></p>
        <a class="btn btn-primary" href="<?= $showFirstComputer ? ($hasSetupClient || $canAddClient ? 'deploy.php' : 'clients.php') : 'computers.php' ?>"><?= $showFirstComputer ? ($hasSetupClient || $canAddClient ? 'Add computer' : 'View clients') : 'View computers' ?></a>
      </div>
      <?php endif; ?>
      <div class="home-report-note">Based on the latest available reports. <a href="index.php" aria-label="Refresh Home reports">Refresh</a><?php if (!alerts_enabled()): ?> · New alert checking is off.<?php endif; ?><?php if (!$patchOn): ?> · Update reporting is off.<?php elseif ($patchFleet === [] && $home['computer_count'] > 0): ?> · No update reports available.<?php endif; ?></div>
    </section>

    <section class="home-panel home-setup" aria-labelledby="home-setup-title">
      <h2 id="home-setup-title"><?= $setup !== null ? 'Continue setup' : 'Your next connection' ?></h2>
      <?php if (!$home['sources']['setups'] || !$home['sources']['clients'] || !$home['sources']['agents']): ?>
      <div class="home-setup-message"><h3>Setup progress is unavailable.</h3><p>Your saved setup links are still on Add computer.</p><a class="btn btn-ghost" href="deploy.php">View setup links</a></div>
      <?php elseif ($setup !== null): ?>
      <ol class="home-setup-steps" aria-label="Setup progress for <?= e($setup['name']) ?>">
        <li class="is-complete"><span class="home-step-dot" aria-hidden="true">✓</span><span>Client added<span class="sr-only"> — complete</span></span></li>
        <li class="<?= $setup['enrollment_id'] !== null ? 'is-complete' : 'is-current' ?>"><span class="home-step-dot" aria-hidden="true"><?= $setup['enrollment_id'] !== null ? '✓' : '2' ?></span><span>Installer ready<span class="sr-only"><?= $setup['enrollment_id'] !== null ? ' — complete' : ' — next step' ?></span></span></li>
        <li class="<?= $setup['enrollment_id'] !== null ? 'is-current' : '' ?>"><span class="home-step-dot" aria-hidden="true">3</span><span>Computer connected<span class="sr-only"> — waiting</span></span></li>
      </ol>
      <p class="home-setup-client"><strong><?= e($setup['name']) ?></strong><span><?= e($setup['description']) ?></span></p>
      <a class="btn btn-ghost home-continue" href="<?= e($setup['href']) ?>">Continue setup</a>
      <?php if ($home['setup_count'] > 1): ?><p class="home-setup-more"><a href="clients.php"><?= (int)$home['setup_count'] - 1 ?> more <?= $home['setup_count'] - 1 === 1 ? 'client is' : 'clients are' ?> waiting for a first computer</a></p><?php endif; ?>
      <?php else: ?>
      <div class="home-setup-message"><span class="home-empty-icon" aria-hidden="true"><?= mp_nav_icon('deploy') ?></span><h3><?= !$hasSetupClient ? 'Start with a client.' : 'Ready for another computer?' ?></h3>
        <p><?= !$hasSetupClient ? ($canAddClient ? 'A client is the business whose computers you support.' : 'An administrator can add the business whose computers you support.') : 'Keep every computer connected to the business it belongs to.' ?></p>
        <a class="btn btn-ghost home-continue" href="<?= !$hasSetupClient ? ($canAddClient ? 'clients.php?add=1' : 'clients.php') : 'deploy.php' ?>"><?= !$hasSetupClient ? ($canAddClient ? 'Add client' : 'View clients') : 'Add computer' ?></a></div>
      <?php endif; ?>
    </section>
  </div>

  <section class="home-clients" aria-labelledby="home-clients-title">
    <div class="home-section-heading"><h2 id="home-clients-title">Your clients</h2><a href="clients.php">View all clients <span aria-hidden="true">›</span></a></div>
    <div class="home-client-table-wrap">
      <?php if (!$home['sources']['clients']): ?><p class="home-client-empty">The client list could not load. <a href="clients.php">Open clients</a> to try again.</p>
      <?php elseif ($home['clients'] === []): ?><div class="home-client-empty"><p><?= $canAddClient ? 'Add the first business you support, then connect its computers.' : 'Ask an administrator to add the first client. You can then connect its computers.' ?></p><?php if ($canAddClient): ?><a class="btn btn-primary" href="clients.php?add=1">Add client</a><?php else: ?><a class="btn btn-ghost" href="clients.php">View clients</a><?php endif; ?></div>
      <?php else: ?>
      <table class="home-client-table"><thead><tr><th scope="col">Client</th><th scope="col">Computers</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Open client</span></th></tr></thead><tbody>
        <?php foreach (array_slice($home['clients'], 0, 6) as $i => $client): ?>
        <tr><th scope="row"><a href="<?= e($client['href']) ?>" class="home-client-name"><span class="home-client-avatar color-<?= $i % 4 ?>" aria-hidden="true"><?= e($client['initials']) ?></span><span><?= e($client['name']) ?></span></a></th>
          <td><span class="home-client-computers"><?= mp_nav_icon('deploy') ?><span><?= !$home['sources']['agents'] ? 'Unavailable' : ($client['computers'] === 0 ? 'No computers yet' : ((int)$client['computers'] . ' computer' . ($client['computers'] === 1 ? '' : 's'))) ?></span></span></td>
          <td><span class="home-client-status is-<?= e($client['tone']) ?>"><span class="home-status-symbol" aria-hidden="true"><?= match ($client['tone']) { 'attention' => '!', 'warning' => '↻', 'setup' => '›', 'online' => '✓', default => '•' } ?></span><?= e($client['status']) ?></span></td>
          <td><a class="home-client-open" href="<?= e($client['href']) ?>" aria-label="Open <?= e($client['name']) ?>">›</a></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php if (count($home['clients']) > 6): ?><a class="home-all-clients" href="clients.php">View all <?= count($home['clients']) ?> clients <span aria-hidden="true">›</span></a><?php endif; ?>
      <?php endif; ?>
    </div>
  </section>
  <aside class="home-help" aria-label="Help getting started"><img src="assets/img/westy-avatar.png?v=<?= e(MP_ASSET_VER) ?>" width="72" height="72" alt="">
    <p><?= $hasWesty ? 'Need a hand? I can explain this screen.' : 'One step at a time. Start with the work that needs attention.' ?></p>
    <?php if ($hasWesty): ?><button type="button" class="btn btn-ghost" data-mp-ask-westy>Ask Westy</button><?php else: ?><a class="btn btn-ghost" href="work_queue.php">See your next step</a><?php endif; ?>
  </aside>
</div>
<?php layout_footer();
