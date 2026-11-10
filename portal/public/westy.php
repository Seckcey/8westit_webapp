<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/westy_hub.php';
require_once __DIR__ . '/../lib/westy_opportunities_render.php';
require_once __DIR__ . '/../lib/westy_feedback.php';
require_once __DIR__ . '/../lib/westy_feedback_render.php';
require_once __DIR__ . '/../lib/native_management.php';
require_once __DIR__ . '/../lib/activity_events.php';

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
        $feedbackData = mp_feedback_read($feedbackActor,$feedbackQuery);
        $freshUser = require_login();
        if (mp_feedback_current_actor($freshUser,tenant_require())!==$feedbackActor) throw new MpFeedbackException('scope_changed',409);
        mp_feedback_check_customers($feedbackData,mp_feedback_scope_customers($pdo,$tenantId));
    }
} catch (InvalidArgumentException $error) { $feedbackError = $error->getMessage(); }
catch (MpFeedbackException $error) { $feedbackData = null; $feedbackError = mp_feedback_error_message($error->reason); }
catch (RuntimeException $error) { $feedbackData = null; $feedbackError = mp_feedback_error_message($error->getMessage()); }
catch (Throwable) { $feedbackData = null; $feedbackError = mp_feedback_error_message('feedback_unavailable'); }
$name = static fn(array $row): string => trim((string)($row['display_name'] ?? '')) ?: (string)$row['hostname'];
layout_header('Westy',$user);
?>
<div class="westy-hub" style="overflow-wrap:anywhere">
<div class="page-head"><h2>Westy</h2><a class="btn-sm btn-ghost" href="work_queue.php">Needs attention</a></div>
<p class="page-sub">Choose a computer, ask Westy for help, and follow the work already underway.</p>
<nav class="filters" aria-label="Westy sections">
  <a href="#westy-recommendations">Recommended next steps</a> · <a href="#westy-computers">Computers</a> · <a href="#westy-alerts">Alerts</a> · <a href="#westy-queries">Saved diagnostics</a> · <a href="#westy-tasks">Tasks &amp; history</a> · <a href="westy.php?fb_sort=date_desc#westy-feedback">Reply feedback</a>
</nav>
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
<?php mp_westy_opportunities_render($recommendations,$recommendationsUnavailable); ?>
<section class="card" id="westy-computers" aria-labelledby="westy-computers-title">
  <h3 id="westy-computers-title">Computers</h3>
  <form method="get" action="westy.php" class="inline-form">
    <label for="westy-search">Find a computer or client
      <input id="westy-search" name="q" value="<?= e($search) ?>" maxlength="128" type="search"></label>
    <?php if ($agentId): ?><input type="hidden" name="agent_id" value="<?= $agentId ?>"><?php endif; ?>
    <button type="submit" class="btn-ghost">Search</button>
  </form>
  <?php if (!$devices): ?><p class="muted">No permitted computers match this search.</p><?php endif; ?>
  <ul><?php foreach ($devices as $device): ?><li>
    <a href="westy.php?agent_id=<?= (int)$device['id'] ?>"><?= e($name($device)) ?></a>
    <span class="muted small">— <?= e((string)($device['client_name'] ?? 'Unassigned')) ?> · <?= agent_is_online($device) ? 'Online' : 'Offline' ?></span>
  </li><?php endforeach; ?></ul>
  <?php if ($moreDevices): ?><p class="muted small">Showing the first 100 matches. Narrow your search to find another computer.</p><?php endif; ?>
</section>
<section class="card" id="westy-alerts" aria-labelledby="westy-alerts-title">
  <h3 id="westy-alerts-title">Alerts</h3>
  <p class="muted small">From the latest 200 active alerts in Needs attention<?= $selected ? ', filtered to this computer' : '' ?>.</p>
  <?php if (!$alerts): ?><p class="muted">No active alerts found in these recent results.</p><?php endif; ?>
  <ul><?php foreach ($alerts as $alert): ?><li>
    <a href="agent.php?id=<?= (int)$alert['agent_id'] ?>&amp;tab=timeline"><?= e((string)$alert['message']) ?></a>
    <span class="muted small">— <?= e($name($alert)) ?> · <?= e((string)$alert['severity']) ?> · <?= e((string)$alert['status']) ?></span>
  </li><?php endforeach; ?></ul>
  <a href="work_queue.php">Review alerts and existing Westy queues</a>
</section>
<section class="card" id="westy-queries" aria-labelledby="westy-queries-title">
  <h3 id="westy-queries-title">Saved diagnostics</h3>
  <p class="muted small">Your latest 20 saved sessions<?= ($user['role'] ?? '') === 'admin' ? ' and sessions available to administrators' : '' ?>. Quick chat replies remain in the existing chat window.</p>
  <?php if ($sessionsUnavailable): ?><p role="status">Saved diagnostics are unavailable on this installation.</p>
  <?php elseif (!$sessions): ?><p class="muted">No saved diagnostic sessions found.</p><?php endif; ?>
  <ul><?php foreach ($sessions as $session): ?><li>
    <a href="westy_diag.php?session=<?= (int)$session['id'] ?>"><?= e((string)$session['problem']) ?></a>
    <span class="muted small">— <?= e($name($session)) ?> · <?= e((string)$session['status']) ?> · <?= e((string)$session['created_at']) ?> UTC</span>
  </li><?php endforeach; ?></ul>
  <a href="westy_diag.php<?= $agentId ? '?agent_id=' . $agentId : '' ?>">Open Westy troubleshooting</a>
</section>
<section class="card" id="westy-tasks" aria-labelledby="westy-tasks-title">
  <h3 id="westy-tasks-title">Tasks &amp; history</h3>
  <p class="muted small">Latest 20 stored computer tasks. A completed task is a recorded result; recovery still needs its existing monitoring evidence.</p>
  <?php if ($jobsUnavailable): ?><p role="status">Task history is unavailable on this installation.</p>
  <?php elseif (!$jobs): ?><p class="muted">No recent computer tasks found.</p><?php endif; ?>
  <ul><?php foreach ($jobs as $job): $event = mp_event_from_job($job); ?><li>
    <a href="agent.php?id=<?= (int)$job['agent_id'] ?>&amp;tab=timeline"><?= e($event['title']) ?></a>
    <span class="muted small">— <?= e($name($job)) ?> · <?= e($event['detail']) ?> · <?= e($event['ts']) ?> UTC</span>
  </li><?php endforeach; ?></ul>
  <?php if ($selected): ?><a href="agent.php?id=<?= $agentId ?>&amp;tab=timeline">Open this computer’s full activity</a><?php endif; ?>
</section>
<?php mp_feedback_render($feedbackQuery,$feedbackData,$feedbackError); ?>
</div>
<?php layout_footer(); ?>
