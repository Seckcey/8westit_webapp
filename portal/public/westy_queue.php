<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/westy_diag_driver.php';
enforce_https();
$user=require_login();
if (!in_array($user['role']??'',['admin','tech'],true)) {http_response_code(403);exit('Only authorized support staff can use Westy queues.');}
$pdo=db(); $id=(string)($_GET['id']??'');
try {
    if (!westy_queue_installed($pdo)) throw new WestyQueueRefused('storage_unavailable');
    $queue=$id!==''?westy_queue_get($pdo,$id):westy_queue_active($pdo);
    if (!$queue) {http_response_code(404);exit('Queue not found. Return to Needs attention to select alerts.');}
    westy_queue_assert_owner($pdo,$queue,(int)$user['id'],(string)$user['role']);
} catch (WestyQueueRefused $e) {http_response_code(409);exit(e($e->getMessage()));}
layout_header('Westy alert queue',$user);
?>
<link rel="stylesheet" href="assets/css/westy_queue.css?v=20261002">
<main class="westy-queue" id="westy-queue" data-queue="<?= e($queue['id']) ?>" data-csrf="<?= e(csrf_token()) ?>">
  <div class="page-head"><div><p class="muted small">Each computer stays tracked</p><h2>Westy alert queue</h2></div><a class="btn-sm btn-ghost" href="work_queue.php">Needs attention</a></div>
  <p class="page-sub">Westy investigates alerts and performs ordinary authorized repairs on supported computers. Actions that need approval hold only that computer while other computers continue. You can leave this page; the background worker continues.</p>
  <div id="westy-queue-error" class="alert" role="alert" hidden></div>
  <section class="card westy-queue-summary" aria-labelledby="westy-queue-state">
    <h3 id="westy-queue-state">Loading your queue…</h3><p id="westy-queue-message" role="status" aria-live="polite"></p>
    <div class="westy-queue-controls"><button class="btn-sm" data-command="pause" hidden>Pause</button><button class="btn-sm btn-primary" data-command="resume" hidden>Resume</button><button class="btn-sm btn-ghost" data-command="stop" hidden>Stop queue</button></div>
    <p class="muted small">Pause and stop prevent new commands. Work already delivered stays tracked until its result is known. A paused queue reserves this team until you resume or stop it.</p>
  </section>
  <section class="card westy-queue-approval" id="westy-queue-approval" aria-labelledby="westy-approval-title" hidden>
    <h3 id="westy-approval-title">Review this action</h3><p id="westy-approval-target"></p>
    <dl><dt>Why Westy proposed it</dt><dd id="westy-approval-reason"></dd><dt>Expected impact</dt><dd id="westy-approval-impact"></dd><dt>Approval expires</dt><dd id="westy-approval-expiry"></dd></dl>
    <p class="muted small">Review the complete operation. Approval covers these exact bytes on this computer once. If the effect or reversal is unclear, decline and let a technician continue.</p>
    <pre id="westy-approval-script" tabindex="0" aria-label="Exact proposed PowerShell operation"></pre>
    <div class="westy-queue-controls"><button class="btn-sm btn-primary" data-command="approve">Approve this action once</button><button class="btn-sm btn-ghost" data-command="deny">Decline</button><button class="btn-sm btn-ghost" data-command="skip-current">Skip this alert</button></div>
  </section>
  <section aria-labelledby="westy-items-title"><h3 id="westy-items-title">Selected alerts</h3><ol id="westy-queue-items" class="westy-queue-items"></ol></section>
  <p class="muted small">Offline and unconfigured items are deferred. Retry them explicitly after the displayed issue is addressed. “Verified” requires fresh monitoring of the original symptom; a report alone is not a repair.</p>
</main>
<script src="assets/js/westy_queue.js?v=<?= e(substr(hash_file('sha256',__DIR__.'/assets/js/westy_queue.js'),0,20)) ?>" defer></script>
<?php layout_footer(); ?>
