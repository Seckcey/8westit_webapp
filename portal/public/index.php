<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/onboarding.php';
require_once __DIR__ . '/../lib/work_queue.php';
require_once __DIR__ . '/../lib/home.php';
require_once __DIR__ . '/../lib/freshness.php';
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
// Home never sends anyone anywhere: it always opens. Get set up is reached from Home's own first steps
// and from the rail. A tour that ends normally before a computer checks in is saved as "active", so a
// redirect on that state sent an administrator back to Get set up every time they chose Home. A tour
// the person started and has not put aside (a saved, active position, the same rule as on Clients and
// Add a computer) gets a reminder on Home that offers to continue it. "active" with nothing saved is an
// administrator who never started the tour: no reminder.
$guidedSetup = ($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete'];
$tourRunning = $guidedSetup && !empty($onboardingPresentation['persisted']) && $onboardingPresentation['status'] === 'active';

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
try { $alerts = alerts_list('active', 200, true); }
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $sources['alerts'] = false; }
$sources['alerts_limited'] = count($alerts) >= 200;
$ids = array_map(static fn(array $row): int => (int)$row['id'], $agents);
$live = rt_enabled() ? rt_presence($ids, tenant_effective()) : [];
$recentEndpoints = [];
$recentEndpointsAvailable = true;
try { $recentEndpoints = mp_home_recent_endpoints_read(db(), $tenantId, (int)$user['id']); }
catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
catch (Throwable $e) { $recentEndpointsAvailable = false; }
foreach ($recentEndpoints as &$endpoint) $endpoint['_online'] = agent_is_online_with_presence($endpoint, $live);
unset($endpoint);
foreach ($agents as &$agent) $agent['_online'] = agent_is_online_with_presence($agent, $live);
unset($agent);
$patchOn = patch_enabled();
$patchFleet = $patchOn ? patch_fleet() : [];
if (function_exists('alert_ignore_queue_agents')) $agents = alert_ignore_queue_agents(db(),tenant_require(),$agents,$alerts);
$queue = work_queue_snapshot($alerts, $patchFleet, $agents, work_queue_recent_failed_jobs(40), $patchOn);
$networkAlerts = (function_exists('snmp_network_alerts_open_count') ? snmp_network_alerts_open_count() : 0)
    + (function_exists('snmp_network_rule_alerts_open_count') ? snmp_network_rule_alerts_open_count() : 0);
$home = mp_home_snapshot($tenantId, $clients, $agents, $setups, $queue, $sources, $networkAlerts);
$preferences = is_array($_SESSION['suite_preferences'] ?? null) ? $_SESSION['suite_preferences'] : [];
$greeting = mp_home_greeting($user, (string)($preferences['time_zone'] ?? 'UTC'), time());
$hasWesty = in_array($user['role'] ?? '', ['admin', 'tech'], true) && ai_enabled();
$canAddClient = ($user['role'] ?? '') === 'admin';
$canAddComputer = in_array($user['role'] ?? '', ['admin', 'tech'], true);
$setup = $home['setup'];
// Reopening a setup link is an administrator's (deploy.php). A technician's "finish setting up" goes to
// Add a computer for that client, where they can make a link of their own.
if (!$canAddClient && $setup !== null) $setup['href'] = 'deploy.php?client_id=' . (int)$setup['id'];
$showFirstComputer = $home['computer_count'] === 0 && $home['sources']['agents'];
// The one-time "Find your way around" card: for an administrator or a technician who has not put it
// away, except an administrator still on the guided first-run setup, whose guide is Get set up. It
// waits for the MSP's first computer (one that is not archived): until one checks in there is nothing
// to find your way around, and a new workspace has Get set up. Its computer row opens the computer this
// person last connected to (Home's recent computers), else the one that checked in most recently.
$findYourWay = $canAddComputer && !$guidedSetup && $home['computer_count'] > 0
    && !mp_find_your_way_seen(db(), $tenantId, (int)($user['id'] ?? 0));
$findYourWayComputer = null;
if ($findYourWay) {
    $wayPick = $recentEndpoints[0] ?? null;
    if ($wayPick === null) {
        foreach ($agents as $wayAgent) {
            if ($wayPick === null || (string)($wayAgent['last_seen_at'] ?? '') > (string)($wayPick['last_seen_at'] ?? '')) $wayPick = $wayAgent;
        }
    }
    if ($wayPick !== null) {
        $findYourWayComputer = ['id' => (int)$wayPick['id'], 'name' => (string)(($wayPick['display_name'] ?? '') ?: ($wayPick['hostname'] ?? ''))];
    }
}
layout_header('Home', $user);
?>
<link rel="stylesheet" href="assets/css/home.css?v=<?= e(MP_ASSET_VER) ?>">
<div class="mp-home">
  <section class="home-welcome" aria-labelledby="home-greeting">
    <div class="home-welcome-copy">
      <h1 id="home-greeting"><?= e($greeting) ?></h1>
      <p>A clear next step for every client.</p>
    </div>
    <div class="home-coast" aria-hidden="true">
      <img class="home-coast-day" src="assets/img/experience-coast-day.png" alt="" width="720" height="320" fetchpriority="high">
      <img class="home-coast-night" src="assets/img/experience-coast-night.png" alt="" width="720" height="320">
      <img class="home-coast-westy" src="assets/img/westy/westy-wave.png?v=<?= e(MP_ASSET_VER) ?>" alt="" width="88" height="88">
    </div>
  </section>

  <?php if ($findYourWay) require __DIR__ . '/../resources/views/home_find_your_way.php'; ?>

  <section class="home-number-tiles" aria-label="Your work at a glance">
    <a class="home-number-tile" href="computers.php#k=offline" data-home-tile="computers">
      <span class="home-number-label">Computers online</span>
      <?php if ($home['sources']['agents']): ?>
      <strong><span data-home-count><?= (int)$home['online_count'] ?></span> <small>of <?= (int)$home['computer_count'] ?></small></strong>
      <meter min="0" max="<?= max(1, (int)$home['computer_count']) ?>" value="<?= (int)$home['online_count'] ?>" aria-label="Computers online"></meter>
      <span class="home-number-note"><?= (int)$home['computer_count'] - (int)$home['online_count'] ?> offline — view computers</span>
      <?php else: ?><strong>Unavailable</strong><span class="home-number-note">Computer reports could not load.</span><?php endif; ?>
    </a>
    <a class="home-number-tile" href="work_queue.php" data-home-tile="attention">
      <span class="home-number-label">Needs attention</span>
      <?php if ($home['can_show_empty']): ?>
      <strong data-home-count><?= max(0, (int)$home['attention_count'] - (int)$home['network_alerts']) ?></strong>
      <span class="home-number-note"><?= (int)($queue['totals']['critical'] ?? 0) ?> urgent in the list<?php if ($home['network_alerts'] > 0): ?>; <?= (int)$home['network_alerts'] ?> network <?= $home['network_alerts'] === 1 ? 'alert' : 'alerts' ?> also open<?php endif; ?>.</span>
      <?php if ($home['attention_limited']): ?><span class="home-number-note">The list shows a limited set of reports.</span><?php endif; ?>
      <?php else: ?><strong>Unavailable</strong><span class="home-number-note">Some reports could not load.</span><?php endif; ?>
    </a>
    <a class="home-number-tile" href="work_queue.php#k=patch" data-home-tile="updates">
      <span class="home-number-label">Updates waiting</span>
      <?php if (!$home['sources']['agents'] || !$home['sources']['alerts']): ?><strong>Unavailable</strong><span class="home-number-note">Some reports could not load.</span>
      <?php elseif (!$patchOn): ?><strong>Not reporting</strong><span class="home-number-note">Update reporting is off.</span>
      <?php else: ?><strong data-home-count><?= (int)$home['updates_count'] ?></strong><span class="home-number-note">Computers in the list with updates or a restart waiting.</span><?php endif; ?>
    </a>
    <a class="home-number-tile" href="#home-pending-clients" data-home-tile="setups">
      <span class="home-number-label">Clients to finish</span>
      <?php if ($home['sources']['setups'] && $home['sources']['agents'] && $home['sources']['clients']): ?>
      <strong data-home-count><?= (int)$home['setup_count'] ?></strong><span class="home-number-note">Waiting for their first computer to connect.</span>
      <?php else: ?><strong>Unavailable</strong><span class="home-number-note">Setup reports could not load.</span><?php endif; ?>
    </a>
  </section>

  <section class="home-pending-clients" id="home-pending-clients" aria-labelledby="home-pending-title">
    <h2 id="home-pending-title">Clients to finish</h2>
    <?php if (!$home['sources']['setups'] || !$home['sources']['agents'] || !$home['sources']['clients']): ?><p>Setup reports could not load. <a href="index.php">Try again</a></p>
    <?php elseif ($home['pending_clients'] === []): ?><p>No clients are waiting for their first connection.</p>
    <?php else: ?><ul>
      <?php foreach ($home['pending_clients'] as $pendingClient): ?>
      <li><span><?= e($pendingClient['name']) ?><small><?= e($pendingClient['description']) ?></small></span>
        <?php if ($canAddComputer): ?><a class="btn-sm btn-ghost home-review" href="<?= e($canAddClient ? $pendingClient['href'] : 'deploy.php?client_id=' . (int)$pendingClient['id']) ?>">Continue setup<span class="sr-only"> for <?= e($pendingClient['name']) ?></span></a><?php endif; ?></li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </section>

  <?php if (($user['role'] ?? '') === 'admin' && $onboarding['eligible'] && !$onboarding['complete']
      && ($tourRunning || in_array($onboardingPresentation['status'], ['paused', 'skipped'], true))): ?>
  <div class="mp-next" data-mp-onboarding-reminder>
    <div class="mp-next-body"><span class="mp-next-label">Finish setting up Milepost</span>
      <span class="mp-next-text"><?= $onboarding['client_created'] ? 'Next: connect its first computer.' : 'Next: add a client.' ?></span></div>
    <?php /* A tour that is still running is continued; one the person paused or skipped is not started again. */ ?>
    <?php if ($tourRunning): ?>
    <a class="btn-sm <?= $showFirstComputer && $home['top_items'] === [] && $home['network_alerts'] === 0 ? 'btn-ghost' : 'btn-primary' ?>" href="onboarding.php?tour=1">Continue the tour</a>
    <?php else: ?>
    <a class="btn-sm <?= $showFirstComputer && $home['top_items'] === [] && $home['network_alerts'] === 0 ? 'btn-ghost' : 'btn-primary' ?>" href="onboarding.php">Continue setup</a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="home-start-grid">
    <section class="home-panel home-work" aria-labelledby="home-start-title">
      <div class="home-panel-heading"><h2 id="home-start-title">Start here</h2><a href="work_queue.php">See all work</a></div>
      <?php if (!$home['can_show_empty']): ?>
      <div class="home-source-note" role="status"><strong>Some reports didn't load</strong><p>What you see may be incomplete. <a href="index.php">Try again</a></p></div>
      <?php endif; ?>
      <?php foreach ($home['top_items'] as $item):
          $kind = (string)($item['kind'] ?? 'alert');
          $isRestart = $kind === 'patch' && stripos((string)$item['title'], 'restart') !== false;
          $severity = (string)($item['severity'] ?? 'info');
          $priority = ['critical' => 'Urgent', 'warning' => 'Can wait', 'info' => 'For information'][$severity] ?? 'For information';
          $tone = ['critical' => 'urgent', 'warning' => 'caution', 'info' => 'neutral'][$severity] ?? 'neutral';
          $context = implode(' — ', array_filter([(string)$item['client'], (string)$item['device']], static fn(string $part): bool => $part !== ''));
      ?>
      <article class="home-work-row">
        <span class="home-priority is-<?= e($tone) ?>"><?= e($priority) ?></span>
        <div class="home-work-copy"><h3><?= e($item['title']) ?></h3><p><?= e($context) ?></p>
          <p class="home-work-age"><?php if ($isRestart): ?>Check with the person using it first<?php elseif (!empty($item['age_label'])): ?><?= e(($item['age_context'] ?? 'Reported') . ' ' . $item['age_label']) ?><?php elseif (!empty($item['at'])): ?>Reported <?= e(time_ago($item['at'])) ?><?php else: ?>Report time unavailable<?php endif; ?></p>
        </div>
        <a class="btn btn-ghost btn-sm home-review" href="<?= e($item['href']) ?>">Review<span class="sr-only">: <?= e($item['device']) ?></span></a>
      </article>
      <?php endforeach; ?>
      <?php if ($home['network_alerts'] > 0): ?>
      <article class="home-work-row"><span class="home-priority is-neutral">Network</span>
        <div class="home-work-copy"><h3><?= (int)$home['network_alerts'] ?> open network <?= $home['network_alerts'] === 1 ? 'alert' : 'alerts' ?></h3><p>Review the reported network equipment issue.</p></div>
        <a class="btn btn-ghost btn-sm home-review" href="alerts.php">Review<span class="sr-only"> network alerts</span></a></article>
      <?php endif; ?>
      <?php if ($home['top_items'] === [] && $home['network_alerts'] === 0): ?>
      <?php if ($showFirstComputer): ?>
      <div class="home-no-work home-first-run">
        <span class="home-empty-icon" aria-hidden="true"><?= mp_nav_icon('deploy') ?></span>
        <h3>Let’s connect your first computer.</h3>
        <?php ['known' => $clientsKnown, 'has_client' => $hasClient] = mp_home_first_step_clients($home);
              $inviteUrl = suite_issuer_base_url() . '/users.php';
              $route = mp_home_first_steps_route($home, $guidedSetup, $canAddClient);
              require __DIR__ . '/../resources/views/home_first_steps.php'; ?>
      </div>
      <?php else: ?>
      <div class="home-no-work">
        <span class="home-empty-icon" aria-hidden="true"><?= mp_nav_icon('deploy') ?></span>
        <?php // The plain thing is said only when every report loaded. Otherwise the callout above says some
              // did not, and this says what the rest shows. ?>
        <h3><?= $home['can_show_empty'] ? 'Nothing needs you right now.' : 'No work in the reports that loaded.' ?></h3>
        <p>You can check the computers or review all alerts for more detail.</p>
        <a class="btn btn-ghost" href="computers.php">All computers</a>
      </div>
      <?php endif; ?>
      <?php endif; ?>
      <?php $homeReadAt = time(); ?>
      <div class="home-report-note">Based on reports received by <time datetime="<?= e(gmdate('Y-m-d\TH:i:s\Z', $homeReadAt)) ?>" data-fresh-time><?= e(mp_fresh_clock($homeReadAt)) ?></time>. <a href="index.php" aria-label="Refresh Home reports">Refresh</a><?php if (!alerts_enabled()): ?> New alert checking is off.<?php endif; ?><?php if (!$patchOn): ?> Update reporting is off.<?php elseif ($patchFleet === [] && $home['computer_count'] > 0): ?> No update reports have arrived.<?php endif; ?></div>
    </section>

    <?php require __DIR__ . '/../resources/views/home_recent_endpoints.php'; ?>
  </div>

  <section class="home-clients" aria-labelledby="home-clients-title">
    <div class="home-section-heading"><h2 id="home-clients-title">Your clients</h2><a href="clients.php">View all <?= count($home['clients']) > 6 ? count($home['clients']) . ' ' : '' ?>clients <span aria-hidden="true">›</span></a></div>
    <div class="home-client-table-wrap">
      <?php if (!$home['sources']['clients']): ?><p class="home-client-empty">The client list could not load. Use View all clients to try again.</p>
      <?php elseif ($home['clients'] === []): ?><div class="home-client-empty"><p><?= $canAddClient ? 'Add the first business you support, then connect its computers.' : 'Ask an administrator to add the first client. You can then connect its computers.' ?></p><?php if ($canAddClient): ?><a class="btn btn-ghost" href="<?= $guidedSetup ? 'clients.php?onboarding=1' : 'clients.php?add=1' ?>">Add client</a><?php endif; ?></div>
      <?php else: ?>
      <table class="home-client-table"><thead><tr><th scope="col">Client</th><th scope="col">Computers</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Open client</span></th></tr></thead><tbody>
        <?php foreach (array_slice($home['clients'], 0, 6) as $i => $client): ?>
        <tr><th scope="row"><a href="<?= e($client['href']) ?>" class="home-client-name"><span class="home-client-avatar color-<?= $i % 4 ?>" aria-hidden="true"><?= e($client['initials']) ?></span><span><?= e($client['name']) ?></span></a></th>
          <td><span class="home-client-computers"><?= mp_nav_icon('deploy') ?><span><?= !$home['sources']['agents'] ? 'Unavailable' : ($client['computers'] === 0 ? 'No computers yet' : ((int)$client['online'] . ' of ' . (int)$client['computers'] . ' online')) ?></span></span></td>
          <td><span class="home-client-status is-<?= e($client['tone']) ?>"><span class="home-status-symbol" aria-hidden="true"><?= match ($client['tone']) { 'attention' => '!', 'warning' => '↻', 'setup' => '›', 'online' => '✓', default => '•' } ?></span><?= e($client['status']) ?></span></td>
          <td><a class="home-client-open" href="<?= e($client['href']) ?>" aria-label="Open <?= e($client['name']) ?>">›</a></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </div>
  </section>
  <aside class="home-help" aria-label="Help getting started"><img src="assets/img/westy-avatar.png?v=<?= e(MP_ASSET_VER) ?>" width="72" height="72" alt="">
    <p><?= $hasWesty ? 'Need a hand? I can explain this screen.' : 'One step at a time. Start with the work that needs attention.' ?></p>
    <?php if ($hasWesty): ?><button type="button" class="btn btn-ghost" data-mp-ask-westy>Ask Westy</button><?php else: ?><a class="btn btn-ghost" href="work_queue.php">See your next step</a><?php endif; ?>
  </aside>
</div>
<?php layout_footer();
