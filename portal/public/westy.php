<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/westy_hub.php';
require_once __DIR__ . '/../lib/westy_intake_notice.php';
require_once __DIR__ . '/../lib/westy_runbook_queue.php';
require_once __DIR__ . '/../lib/westy_opportunities_render.php';
require_once __DIR__ . '/../lib/westy_feedback.php';
require_once __DIR__ . '/../lib/westy_feedback_render.php';
require_once __DIR__ . '/../lib/westy_help_health.php';
require_once __DIR__ . '/../lib/westy_help_health_render.php';
require_once __DIR__ . '/../lib/native_management.php';
require_once __DIR__ . '/../lib/activity_events.php';
require_once __DIR__ . '/../lib/westy_alert_queue.php';   // read only here: is a queue open to this person, and is an approval waiting in it?

enforce_https();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$user = require_login();
if (!in_array($user['role'] ?? '', ['admin','tech'], true)) {
    http_response_code(403); exit('Westy is available only to authorized support staff.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); header('Allow: GET'); exit; }
$pdo = db(); $tenantId = tenant_require();
$agentId = 0;
if (isset($_GET['agent_id'])) {
    $agentId = client_dashboard_positive_id($_GET['agent_id']) ?? 0;
    if (!$agentId) { http_response_code(404); exit('Computer not found.'); }
}
$selected = $agentId ? mp_westy_hub_device($pdo,$tenantId,$agentId) : null;
if ($agentId && !$selected) { http_response_code(404); exit('Computer not found.'); }
$search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,128) : '';
$devices = mp_westy_hub_devices($pdo,$tenantId,$search);
$moreDevices = count($devices) > 100; $devices = array_slice($devices,0,100);
$alerts = mp_westy_hub_alerts($pdo,$tenantId,alerts_list('active',200,true),$agentId);
$sessions = $jobs = []; $sessionsUnavailable = $jobsUnavailable = false;
$recommendations=[];$recommendationsUnavailable=false;
try{$recommendations=mp_westy_hub_opportunities($pdo,$tenantId,$user,$agentId);}
catch(TenantScopeMissing|TenantNotScoped $error){throw $error;}
catch(PDOException $error){$recommendationsUnavailable=true;}
try { $sessions = mp_westy_hub_sessions($pdo,$tenantId,$user,$agentId); }
catch (TenantScopeMissing|TenantNotScoped $error) { throw $error; }
catch (PDOException $error) { $sessionsUnavailable = true; }
try { $jobs = mp_westy_hub_jobs($pdo,$tenantId,$agentId); }
catch (TenantScopeMissing|TenantNotScoped $error) { throw $error; }
catch (PDOException $error) { $jobsUnavailable = true; }
$feedbackQuery = mp_feedback_query([]); $feedbackData = null; $feedbackError = null;
try {
    $feedbackQuery = mp_feedback_query($_GET);
    // Load on the review link or filter submission; ordinary hub navigation stays a local read.
    if (array_filter(array_keys($_GET),static fn($key): bool => is_string($key) && str_starts_with($key,'fb_'))) {
        $feedbackActor = mp_feedback_current_actor($user,$tenantId);
        $feedbackClients = mp_feedback_scope_customers($pdo,$tenantId);
        $feedbackData = mp_feedback_read($feedbackActor,$feedbackQuery,false,mp_feedback_scoped_transport($feedbackActor,$tenantId,$feedbackClients));
        $freshUser = require_login();
        if (mp_feedback_current_actor($freshUser,tenant_require())!==$feedbackActor) throw new MpFeedbackException('scope_changed',409);
        mp_feedback_check_customers($feedbackData,mp_feedback_scope_customers($pdo,$tenantId));
    }
} catch (InvalidArgumentException $error) { $feedbackError = $error->getMessage(); }
catch (MpFeedbackException $error) { $feedbackData = null; $feedbackError = mp_feedback_error_message($error->reason); }
catch (RuntimeException $error) { $feedbackData = null; $feedbackError = mp_feedback_error_message($error->getMessage()); }
catch (Throwable) { $feedbackData = null; $feedbackError = mp_feedback_error_message('feedback_unavailable'); }
$showHelpHealth = $user['role'] === 'admin';
$healthDays = 7; $healthPage = 1; $healthView = null; $healthError = null;
if ($showHelpHealth) {
    try {
        [$healthDays,$healthPage] = mp_help_health_controls($_GET);
        $loadPortal = (isset($_GET['hh_days']) || isset($_GET['hh_page'])) && ($_GET['hh_local'] ?? '') !== '1';
        $source = $loadPortal ? 'all' : 'local';
        $healthView = mp_help_health_view($pdo, $user, $tenantId, $healthDays, $healthPage, source: $source);
    } catch (InvalidArgumentException $error) { $healthError = $error->getMessage(); }
    catch (PDOException) { $healthError = 'Help health is unavailable right now.'; }
    $fresh = require_login();
    $showHelpHealth = $fresh['role']==='admin' && (int)$fresh['id']===(int)$user['id'] && tenant_require()===$tenantId;
}
$name = static fn(array $row): string => trim((string)($row['display_name'] ?? '')) ?: (string)$row['hostname'];

// An approval waiting in this person's alert queue is said once, near the top. Who may be told is the
// queue's own owner rule; anything else, or any failure, simply shows no reminder (lib/westy_hub.php).
$waiting = mp_westy_hub_waiting($pdo,$user);
// The Alert queue tab, while a queue runs that this person may open (the same owner rule, lib/westy_hub.php).
$queueOpen = mp_westy_hub_queue_open($pdo,$user);
// Saved sessions in two lists: what Westy is still working on, and what is finished.
$inProgress = $finished = [];
foreach ($sessions as $session) {
    $state = mp_westy_hub_session_state((string)$session['status']);
    if ($state['open']) $inProgress[] = $session + ['_state' => $state]; else $finished[] = $session + ['_state' => $state];
}
// With nothing typed, the first few computers are enough to start from; a search shows every match.
$deviceTotal = count($devices);
$devicesShown = $search === '' && !$selected ? array_slice($devices,0,8) : $devices;
// A stored UTC time as "2h ago", with the stored value on it.
$when = static function (?string $utc): string {
    $utc = (string)$utc;
    return $utc === '' ? '<span class="muted">Not recorded</span>'
        : '<time datetime="' . e(str_replace(' ','T',$utc) . 'Z') . '" title="' . e($utc) . ' UTC">' . e(time_ago($utc)) . '</time>';
};
$sessionRows = static function (array $rows) use ($name,$when): void { ?>
  <table class="grid mini westy-list" data-phone="stack">
    <thead><tr><th>Problem</th><th>Computer</th><th>Status</th><th>Started</th></tr></thead>
    <tbody><?php foreach ($rows as $session): ?><tr>
      <td data-label="Problem"><a href="westy_diag.php?session=<?= (int)$session['id'] ?>"><?= e((string)$session['problem']) ?></a></td>
      <td data-label="Computer"><?= e($name($session)) ?></td>
      <td data-label="Status"><span class="tag <?= e($session['_state']['tone']) ?>"><?= e($session['_state']['label']) ?></span></td>
      <td data-label="Started" class="muted small"><?= $when($session['created_at'] ?? null) ?></td>
    </tr><?php endforeach; ?></tbody>
  </table>
<?php };
layout_header('Westy',$user);
?>
<div class="westy-hub" style="overflow-wrap:anywhere">
<?php mp_page_head('Westy', [
    'summary' => 'Ask Westy to look into a problem, and follow what it is working on.',
    'actions' => function (): void { ?><a class="btn-sm btn-ghost" href="work_queue.php">Needs attention</a><?php },
]); ?>
<?= mp_tabs('Westy', mp_tab_family('westy', $user, [], ['queue' => $queueOpen]), 'westy.php') ?>
<?php westy_render_intake_notices($pdo,$user); ?>
<?php if ($selected): ?>
<section class="card" aria-labelledby="westy-selected">
  <h3 id="westy-selected"><?= e($name($selected)) ?></h3>
  <p class="muted"><?= e((string)($selected['client_name'] ?? 'Unassigned')) ?> · <?= e((string)$selected['os_name']) ?> · <?= agent_is_online($selected) ? 'Online' : 'Offline' ?></p>
  <p><a class="btn-sm btn-primary" href="agent.php?id=<?= $agentId ?>">Open computer</a>
  <?php if (mp_agent_supports_capability($selected,'powershell_jobs')): ?><a class="btn-sm" href="westy_diag.php?agent_id=<?= $agentId ?>">Ask Westy about this computer</a><?php endif; ?>
  <a class="btn-sm btn-ghost" href="agent.php?id=<?= $agentId ?>&amp;tab=timeline">Activity</a>
  <a class="btn-sm btn-ghost" href="westy.php">All permitted computers</a></p>
  <?php if (!agent_is_online($selected)): ?><p class="muted small">This computer is offline. Its saved results remain available; diagnostics require an online supported computer.</p><?php endif; ?>
</section>
<?php endif; ?>
<section class="card westy-ask" id="westy-computers" aria-labelledby="westy-computers-title">
  <h3 id="westy-computers-title">What should Westy look into?</h3>
  <p class="muted">Start with the computer.</p>
  <form method="get" action="westy.php" class="inline-form">
    <label for="westy-search">Find a computer or client
      <input id="westy-search" name="q" value="<?= e($search) ?>" maxlength="128" type="search"></label>
    <?php if ($agentId): ?><input type="hidden" name="agent_id" value="<?= $agentId ?>"><?php endif; ?>
    <button type="submit" class="btn-ghost">Search</button>
  </form>
  <?php if (!$devices): ?><p class="muted">No permitted computers match this search.</p><?php endif; ?>
  <?php /* Each computer is one row. A computer that is online and can run Westy's checks goes straight to
           asking; any other opens its own page, and the row says why Westy cannot start there. */ ?>
  <ul class="westy-ask-list"><?php foreach ($devicesShown as $device):
      $online = agent_is_online($device); $capable = mp_agent_supports_capability($device,'powershell_jobs'); ?><li>
    <a class="westy-ask-name" href="westy.php?agent_id=<?= (int)$device['id'] ?>"><?= e($name($device)) ?></a>
    <span class="muted small westy-ask-client"><?= e((string)($device['client_name'] ?? 'Unassigned')) ?></span>
    <span class="small westy-ask-state"><span class="dot <?= $online ? 'dot-on' : 'dot-off' ?> dot-lead" aria-hidden="true"></span><?= $online ? 'Online' : 'Offline' ?></span>
    <?php if ($online && $capable): ?><a class="btn-sm westy-ask-go" href="westy_diag.php?agent_id=<?= (int)$device['id'] ?>" aria-label="Ask Westy about <?= e($name($device)) ?>">Ask Westy</a>
    <?php else: ?><a class="btn-sm btn-ghost westy-ask-go" href="agent.php?id=<?= (int)$device['id'] ?>" aria-label="Open <?= e($name($device)) ?>">Open computer</a>
      <?php if (!$capable): ?><span class="muted small westy-ask-why">Westy can't run checks on this computer yet</span><?php endif; ?><?php endif; ?>
  </li><?php endforeach; ?></ul>
  <?php if (count($devicesShown) < $deviceTotal): ?><p class="muted small">Showing <?= count($devicesShown) ?> of <?= $moreDevices ? 'more than 100' : $deviceTotal ?> computers. Search to find another.</p>
  <?php elseif ($moreDevices): ?><p class="muted small">Showing the first 100 matches. Narrow your search to find another computer.</p><?php endif; ?>
</section>
<?php if ($waiting): ?>
<div class="mp-callout mp-callout-caution" role="status" data-westy-waiting><div>
  <strong><?= (int)$waiting['count'] ?> <?= $waiting['count'] === 1 ? 'action is' : 'actions are' ?> waiting for <?= $waiting['own'] ? 'your approval' : 'approval' ?>.</strong>
  <p><?= e($waiting['alert_message']) ?><?= $waiting['device_name'] !== '' ? ' on ' . e($waiting['device_name']) : '' ?></p></div>
  <a class="btn-ghost" href="westy_queue.php?id=<?= e(rawurlencode($waiting['queue_id'])) ?>">Review</a></div>
<?php endif; ?>
<nav class="westy-jump" aria-label="Westy sections">
  <?php /* A jump is offered only to a place that is on the page. The two lists of saved sessions are
           there only when there are saved sessions; without any, one jump goes to the section itself. */ ?>
  <?php if ($sessions): ?>
  <a class="btn-sm btn-ghost" href="#westy-progress">In progress<?= $inProgress ? ' ' . count($inProgress) : '' ?></a>
  <a class="btn-sm btn-ghost" href="#westy-finished">Finished</a>
  <?php else: ?>
  <a class="btn-sm btn-ghost" href="#westy-queries">Saved diagnostics</a>
  <?php endif; ?>
  <a class="btn-sm btn-ghost" href="#westy-alerts">Alerts<?= $alerts ? ' ' . count($alerts) : '' ?></a>
  <a class="btn-sm btn-ghost" href="#westy-recommendations">Recommended next steps</a>
  <a class="btn-sm btn-ghost" href="#westy-tasks">Tasks &amp; history</a>
  <a class="btn-sm btn-ghost" href="#westy-runbooks">Lessons and runbooks</a>
  <a class="btn-sm btn-ghost" href="westy.php?fb_sort=date_desc#westy-feedback">Reply feedback</a>
  <a class="btn-sm btn-ghost" href="westy.php?fb_reaction=down&amp;fb_sort=date_desc#westy-feedback">Not helpful replies</a>
  <?php if ($showHelpHealth): ?><a class="btn-sm btn-ghost" href="<?= e(mp_help_health_link($healthDays,$healthPage)) ?>">Help health</a><?php endif; ?>
</nav>
<section class="card" id="westy-queries" aria-labelledby="westy-queries-title">
  <h3 id="westy-queries-title">Saved diagnostics</h3>
  <p class="muted small">Your latest 20 saved sessions<?= ($user['role'] ?? '') === 'admin' ? ' and sessions available to administrators' : '' ?><?= $selected ? ', for this computer' : '' ?>. Quick chat replies remain in the existing chat window.</p>
  <?php if ($sessionsUnavailable): ?><p role="status">Saved diagnostics are unavailable on this installation.</p>
  <?php elseif (!$sessions): ?><p class="muted">Westy hasn't looked into anything yet. Choose a computer above to start.</p>
  <?php else: ?>
  <h4 id="westy-progress">In progress</h4>
  <?php if ($inProgress): $sessionRows($inProgress); else: ?><p class="muted">Nothing is in progress.</p><?php endif; ?>
  <h4 id="westy-finished">Finished</h4>
  <?php if ($finished): $sessionRows($finished); else: ?><p class="muted">Nothing has finished yet.</p><?php endif; ?>
  <?php endif; ?>
  <p><a href="westy_diag.php<?= $agentId ? '?agent_id=' . $agentId : '' ?>">Open Westy troubleshooting</a></p>
</section>
<section class="card" id="westy-alerts" aria-labelledby="westy-alerts-title">
  <h3 id="westy-alerts-title">Alerts</h3>
  <p class="muted small">From the latest 200 active alerts in Needs attention<?= $selected ? ', filtered to this computer' : '' ?>.</p>
  <?php if (!$alerts): ?><p class="muted">No active alerts found in these recent results.</p><?php else: ?>
  <table class="grid mini westy-list" data-phone="stack">
    <thead><tr><th>Alert</th><th>Computer</th><th>Severity</th><th>Status</th></tr></thead>
    <tbody><?php foreach ($alerts as $alert): $severity = mp_event_alert_sev($alert['severity'] ?? ''); $status = (string)$alert['status']; ?><tr>
      <td data-label="Alert"><a href="agent.php?id=<?= (int)$alert['agent_id'] ?>&amp;tab=timeline"><?= e((string)$alert['message']) ?></a></td>
      <td data-label="Computer"><?= e($name($alert)) ?></td>
      <td data-label="Severity"><span class="tag tag-sev-<?= e($severity) ?>"><?= e(ucfirst($severity)) ?></span></td>
      <td data-label="Status"><?= e(['open' => 'Open', 'acked' => 'Acknowledged', 'resolved' => 'Resolved'][$status] ?? $status) ?></td>
    </tr><?php endforeach; ?></tbody>
  </table>
  <?php endif; ?>
  <p><a href="work_queue.php">Review alerts and existing Westy queues</a></p>
</section>
<?php mp_westy_opportunities_render($recommendations,$recommendationsUnavailable); ?>
<section class="card" id="westy-tasks" aria-labelledby="westy-tasks-title">
  <h3 id="westy-tasks-title">Tasks &amp; history</h3>
  <p class="muted small">Latest 20 stored computer tasks. A completed task is a recorded result; recovery still needs its existing monitoring evidence.</p>
  <?php if ($jobsUnavailable): ?><p role="status">Task history is unavailable on this installation.</p>
  <?php elseif (!$jobs): ?><p class="muted">No recent computer tasks found.</p><?php else: ?>
  <table class="grid mini westy-list" data-phone="stack">
    <thead><tr><th>Task</th><th>Computer</th><th>Result</th><th>Started</th></tr></thead>
    <tbody><?php foreach ($jobs as $job): $event = mp_event_from_job($job); ?><tr>
      <td data-label="Task"><a href="agent.php?id=<?= (int)$job['agent_id'] ?>&amp;tab=timeline"><?= e($event['title']) ?></a></td>
      <td data-label="Computer"><?= e($name($job)) ?></td>
      <td data-label="Result"><?= e($event['detail']) ?></td>
      <td data-label="Started" class="muted small"><?= $when($event['ts']) ?></td>
    </tr><?php endforeach; ?></tbody>
  </table>
  <?php endif; ?>
  <?php if ($selected): ?><p><a href="agent.php?id=<?= $agentId ?>&amp;tab=timeline">Open this computer’s full activity</a></p><?php endif; ?>
</section>
<section id="westy-runbooks" class="card" aria-labelledby="westy-runbooks-title">
  <h3 id="westy-runbooks-title">Lessons and runbooks</h3>
  <?php if (isset($_SESSION['westy_runbook_flash'])):
      [$kind,$message] = $_SESSION['westy_runbook_flash'];
      unset($_SESSION['westy_runbook_flash']); ?>
    <div class="alert <?= e($kind === 'ok' ? 'alert-ok' : 'alert-err') ?>" role="status"><?= e($message) ?></div>
  <?php endif; ?>
  <?php mp_westy_runbook_queue_render($pdo, $tenantId, $user['role'] === 'admin'); ?>
</section>
<?php mp_feedback_render($feedbackQuery,$feedbackData,$feedbackError); ?>
<?php if ($showHelpHealth) mp_help_health_render($healthView,$healthDays,$healthPage,$healthError); ?>
</div>
<?php layout_footer(); ?>
