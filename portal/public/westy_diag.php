<?php
/**
 * Phase 6.3 — Westy Remote Diagnostics: the session UI (spec docs/PHASE_6_3_WESTY_DIAGNOSTICS.md §4).
 *
 * This page is a THIN SHELL. Every decision — device validation, the probe loop, the permission
 * check re-read fresh from the DB at every probe, the approval-hash re-validation, the job
 * dispatch — lives server-side in api/assistant_diag.php (parallel slice). The browser:
 *
 *   1. picks a device from a tenant-scoped, Windows-only picker (online state shown; offline
 *      devices are disabled here AND re-checked server-side at start via rt_agent_online);
 *   2. writes the problem statement;
 *   3. watches the live hypothesis/probe/result feed (poll-driven; the session lives in
 *      westy_diag_sessions / westy_diag_probes, so a page refresh resumes via ?session=NNN);
 *   4. approves or denies each mutating proposal from a per-action card that shows the EXACT
 *      script body — approval posts the script's sha256, so approving a mutated script is
 *      impossible (spec §4 step 4);
 *   5. reads the final report card; any fix remains a link into the existing human-gated flows;
 *   6. can abort at any time (spec §7: jobs already running finish and are honestly reported).
 *
 * The permission-level picker (ask/auto/yolo, spec §3) appears inline in the session header and
 * in My Account; it is a plain page POST (never routed through the loop API), persists via
 * westy_permission_set() in lib/westy_perm.php (permission slice), and the level is re-read from
 * the DB on the very next probe — flipping yolo→ask mid-session takes effect immediately.
 *
 * yolo honesty (spec §3): the red label is deliberate and must never be softened, and a yolo
 * session always starts behind the red risk banner below.
 *
 * JS API CONTRACT (what assets/js/westy_diag.js speaks to api/assistant_diag.php — form POST +
 * CSRF; every response is the same session snapshot so one render path serves all actions):
 *   action=start    {agent_id, problem}
 *   action=poll     {session_id}
 *   action=approve  {session_id, probe_id, script_sha256}
 *   action=deny     {session_id, probe_id}
 *   action=abort    {session_id}
 *   action=followup {session_id, question}   (done sessions only; answers from the session's own
 *                                            evidence — the follow-up schema has no probe_script)
 * Response: {ok, session_id, status: active|awaiting_approval|done|aborted|error, permission,
 *            agent:{id,name}, probes:[{id,seq,hypothesis,explanation,script,script_sha256,
 *            class:read_only|mutating|unknown, decision:auto|approved|denied|pending, job_id,
 *            result_excerpt|null}], pending:null|{probe_id,seq,hypothesis,explanation,script,
 *            script_sha256,class}, report:null|string, followups:[{id,seq,question,answer,
 *            created_at}], followups_left:int, error:null|string}
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam — mandatory on every tenant-bounded read
require_once __DIR__ . '/../lib/westy_workflow.php';
require_once __DIR__ . '/../lib/westy_alert_queue.php';
enforce_https();
$user = require_login();

// Internal roles only — mirrors the API endpoint's own gate (future client/customer roles get 403).
$role = (string)($user['role'] ?? '');
if (!in_array($role, ['admin', 'tech'], true)) {
    http_response_code(403);
    exit('Westy diagnostics are available only to authorized support staff.');
}

$pdo      = db();
$tenantId = tenant_require();
$uid      = (int)$user['id'];

/**
 * lib/westy_perm.php is the permission slice's file, built in parallel — load it defensively so
 * this page degrades to a read-mostly shell (level display falls back to the session's user row,
 * the picker refuses to save) instead of fataling if slices ever deploy out of order. The API
 * endpoint enforces the real level server-side regardless of what this page displays.
 */
$__wp = __DIR__ . '/../lib/westy_perm.php';
if (is_file($__wp)) { require_once $__wp; }
unset($__wp);
$permReady = function_exists('westy_permission_set');

// The follow-up Q&A ledger rides its OWN migration (2026-09-04_westy_diag_followups): until it is
// applied the composer below stays hidden and the endpoint refuses follow-ups with an honest 503,
// so code and schema can deploy in either order. Same degrade-never-fatal discipline as $permReady.
$__wd = __DIR__ . '/../lib/westy_diag.php';
if (is_file($__wd)) { require_once $__wd; }
unset($__wd);
$followupsReady = false;
if (function_exists('westy_diag_followups_available')) {
    try { $followupsReady = westy_diag_followups_available($pdo); } catch (Throwable $e) { $followupsReady = false; }
}

/** Display metadata for the three §3 levels. Display only — the DB value is authoritative. */
function westy_diag_level_meta(string $level): array
{
    $meta = [
        'ask'  => ['label' => 'Ask first', 'red' => false,
                   'desc' => 'Westy asks before EVERY probe, even read-only ones.'],
        'auto' => ['label' => 'Auto', 'red' => false,
                   'desc' => 'Read-only probes run right away; anything that changes the device still asks.'],
        'yolo' => ['label' => 'YOLO — Westy runs mutating fixes without asking', 'red' => true,
                   'desc' => 'Mutating scripts run immediately inside a session you started. Every run is audit-logged with this level recorded.'],
    ];
    return $meta[$level] ?? $meta['ask'];
}

/** The user's CURRENT level, fresh from the DB when the permission slice is loaded. */
function westy_diag_current_level(PDO $pdo, int $uid, array $user): string
{
    $level = '';
    if (function_exists('westy_permission_level')) {
        // Display only: westy_permission_level() is deliberately LOUD while the migration's column
        // is absent; the page degrades to the session's user row rather than 500ing the picker.
        try { $level = (string)westy_permission_level($pdo, $uid); } catch (Throwable $e) { $level = ''; }
    }
    if ($level === '') $level = (string)($user['westy_permission'] ?? '');
    // Unknown/absent → 'ask' (the most restrictive display; the API enforces the real value).
    return in_array($level, ['ask', 'auto', 'yolo'], true) ? $level : 'ask';
}

$flash = ''; $err = '';
if (isset($_SESSION['westy_diag_flash'])) {
    [$flashKind, $flash] = $_SESSION['westy_diag_flash'];
    if ($flashKind !== 'ok') { $err = $flash; $flash = ''; }
    unset($_SESSION['westy_diag_flash']);
}

// Inline permission change — a plain page POST (PRG), never the loop API. ?session=NNN rides the
// redirect so a mid-session flip reloads straight back into the live feed.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $level  = (string)($_POST['level'] ?? '');
    $resume = (int)($_POST['resume_session'] ?? 0);
    if (!in_array($level, ['ask', 'auto', 'yolo'], true)) {
        $err = 'Pick a valid Westy permission level.';
    } elseif (!$permReady) {
        $err = 'The Westy permission service is not available on this install yet.';
    } else {
        // The setter is void + throwing and writes its own atomic tenant-stamped audit row —
        // success means no exception. Actor == the session user (self-service only on this page).
        try {
            westy_permission_set($pdo, $uid, $level, $uid);
            $_SESSION['westy_diag_flash'] = ['ok', 'Westy permission set to "' . westy_diag_level_meta($level)['label'] . '". It applies from the very next probe.'];
        } catch (Throwable $e) {
            $_SESSION['westy_diag_flash'] = ['err', 'Could not save the permission level — try again in a minute.'];
        }
        header('Location: westy_diag.php' . ($resume > 0 ? '?session=' . $resume : ''), true, 303);
        exit;
    }
}

$level     = westy_diag_current_level($pdo, $uid, $user);
$levelMeta = westy_diag_level_meta($level);

// Device picker: tenant-scoped through the seam (agents carry tenant_id; clients joined with the
// same belt-and-suspenders predicate as index.php), Windows-only by the CAPABILITY that actually
// matters — powershell_jobs (capabilities.php registry: Windows-only, no version floor) — so a
// device that cannot run a probe is never offered. Online state is the shared heartbeat rule.
$devices = [];
$st = tenant_prepare($pdo,
    'SELECT a.id, a.hostname, a.display_name, a.os_name, a.capabilities_json, a.last_seen_at, a.heartbeat_secs, c.name AS client_name
       FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
      WHERE a.is_archived = 0 AND a.tenant_id = ?
      ORDER BY c.name IS NULL, c.name, a.hostname');
$st->execute([$tenantId, $tenantId]);
foreach ($st->fetchAll() as $a) {
    if (!mp_agent_supports_capability($a, 'powershell_jobs')) continue;   // probes are PowerShell jobs
    $a['_online'] = agent_is_online($a);
    $devices[] = $a;
}
$anyOnline = false;
foreach ($devices as $a) { if ($a['_online']) { $anyOnline = true; break; } }

$resumeSession = (int)($_GET['session'] ?? 0);
$workflowKey = (string)($_GET['workflow'] ?? '');
if ($workflowKey !== '') {
    if (!westy_workflow_uuid_valid($workflowKey) || !westy_workflow_available($pdo)) {
        http_response_code(404); exit('Workflow not found.');
    }
    $lookup = tenant_prepare($pdo, 'SELECT session_id FROM westy_alert_workflows WHERE id=? AND tenant_id=?');
    $lookup->execute([$workflowKey, $tenantId]);
    $resumeSession = (int)$lookup->fetchColumn();
    if ($resumeSession < 1) { http_response_code(404); exit('Workflow not found.'); }
}
$alertId = (int)($_GET['alert_id'] ?? 0);
$alertContext = $alertId > 0 ? westy_workflow_alert($pdo, $alertId) : null;
if ($alertId > 0 && !$alertContext) { http_response_code(404); exit('Alert not found.'); }
$selectedAgent = $alertContext ? (int)$alertContext['agent_id'] : (int)($_GET['agent_id'] ?? 0);
$workflowMode = $alertId > 0 || ($resumeSession > 0 && westy_workflow_for_session($pdo, $resumeSession) !== null);
$workflowReady = !$alertContext || (westy_workflow_available($pdo) && westy_workflow_allowed($alertContext, $pdo));
$workflowReasons = $alertContext ? westy_workflow_readiness($alertContext,westy_workflow_config(),westy_workflow_available($pdo),westy_workflow_managed_admitted($pdo,$alertContext)) : [];
$queueItem = $resumeSession > 0 ? westy_queue_item_for_session($pdo,$resumeSession) : null;
$initialProblem = $alertContext ? mb_substr('Troubleshoot this alert: ' . (string)$alertContext['message'], 0, 2000) : '';
$csrf = csrf_token();
layout_header('Westy Troubleshooting', $user);
?>
<div class="page-head"><h2>Westy Troubleshooting</h2><a class="btn-sm btn-ghost" href="work_queue.php">Back to work</a></div>
<?php if ($workflowMode): ?>
<p class="page-sub">Westy opens or claims the Safeharbor ticket, checks this computer, and asks you to approve proposed changes. Fresh monitoring must confirm recovery before the ticket closes. Coastmark handles reviewed billing.</p>
<?php if (!$workflowReady): ?><div class="alert" role="status"><strong>Westy needs setup for this alert.</strong><ul><?php foreach ($workflowReasons as $reason): ?><li><?= e(westy_queue_reason($reason)) ?></li><?php endforeach; ?></ul><a href="westy_diag.php?agent_id=<?= $selectedAgent ?>">Open standalone diagnostics</a></div><?php endif; ?>
<?php else: ?>
<p class="page-sub">Describe the problem, pick a device, and Westy works the loop with you — form a
  hypothesis, run a probe, read the result, repeat — up to 8 probes, then a plain-English report.
  Read-only checks run under your permission level; anything that would change the device shows its
  exact script here for your approval first<?= $level === 'yolo' ? ' (except under YOLO)' : '' ?>.</p>
<?php endif; ?>

<?php if ($flash): ?><div class="alert alert-ok"><?= e($flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert"><?= e($err) ?></div><?php endif; ?>

<?php if ($queueItem): ?><p class="alert" role="status">This is the saved evidence for a queue item. <a href="westy_queue.php?id=<?= e($queueItem['queue_id']) ?>">Open the alert queue to approve, pause, or stop work</a>.</p><?php endif; ?>
<div id="westy-diag" data-csrf="<?= e($csrf) ?>" data-session="<?= $resumeSession > 0 ? $resumeSession : '' ?>" data-alert="<?= $alertId ?>" data-workflow="<?= $workflowMode ? '1' : '0' ?>" data-readonly="<?= $queueItem ? '1' : '0' ?>" data-followups="<?= $followupsReady ? '1' : '' ?>">

  <section class="card" id="wd-start-card"<?= $resumeSession > 0 ? ' hidden' : '' ?>>
    <h3>Start a diagnostic session</h3>
    <?php if ($level === 'yolo' && !$workflowMode): ?>
      <?php /* Mandatory pre-session banner (spec §3) — yolo relaxes the per-action prompt INSIDE a
               session the user started; it never lets Westy start anything unprompted (§9). */ ?>
      <div class="westy-yolo-banner">
        YOLO is on: Westy will run MUTATING scripts on this device without asking each time.
        Every run is audit-logged with the level recorded. Switch back to Ask first or Auto anytime below.
      </div>
    <?php endif; ?>
    <form id="wd-start-form">
      <label>Device
        <select id="wd-agent" required>
          <option value="">Pick a Windows device…</option>
          <?php $lastClient = null;
          foreach ($devices as $a):
            $client = (string)($a['client_name'] ?? '');
            if ($client !== $lastClient):
              if ($lastClient !== null) echo '</optgroup>';
              echo '<optgroup label="' . e($client !== '' ? $client : 'Unassigned') . '">';
              $lastClient = $client;
            endif;
            $name = (string)(($a['display_name'] ?? '') ?: ($a['hostname'] ?? 'Computer')); ?>
            <option value="<?= (int)$a['id'] ?>"<?= $a['_online'] ? '' : ' disabled' ?><?= (int)$a['id'] === $selectedAgent ? ' selected' : '' ?>>
              <?= e($name) ?><?= $a['_online'] ? '' : ' (offline)' ?>
            </option>
          <?php endforeach;
          if ($lastClient !== null) echo '</optgroup>'; ?>
        </select>
      </label>
    <?php if (!$devices): ?>
      <p class="alert alert-info">No Windows agents in your tenant can run PowerShell probes yet.
        Diagnostics need an enrolled Windows device (Linux and macOS agents are out of scope for this phase).</p>
    <?php elseif (!$anyOnline): ?>
      <p class="alert alert-info">Every probe-capable device is offline right now — Westy can only work a live device.</p>
    <?php endif; ?>
      <label>What's wrong?
        <textarea id="wd-problem" rows="3" maxlength="2000" required
          placeholder="e.g. The server has been slow since the weekend — SQL feels stuck."><?= e($initialProblem) ?></textarea>
      </label>
      <?php if (!$workflowMode): ?>
      <p class="muted small">Your Westy permission: <strong class="<?= $levelMeta['red'] ? 'westy-perm-yolo' : '' ?>"><?= e($levelMeta['label']) ?></strong>
        — <?= e($levelMeta['desc']) ?> Change it in <a href="account.php">My Account</a> or inline once the session starts.</p>
      <?php endif; ?>
      <div id="wd-start-err"></div>
      <?php if ($workflowMode): ?><p class="muted small">Westy can run reviewed diagnostic checks automatically. Every other command shows its exact script and needs your approval before it runs.</p><?php endif; ?>
      <button class="btn-primary" id="wd-start"<?= $anyOnline && $workflowReady ? '' : ' disabled' ?>><?= $workflowMode ? 'Ask Westy to troubleshoot this alert' : 'Start diagnosing' ?></button>
    </form>
  </section>

  <section class="card" id="wd-session-card"<?= $resumeSession > 0 ? '' : ' hidden' ?>>
    <div class="card-head">
      <h3>Session <span class="tag" id="wd-status">starting…</span></h3>
      <div class="wd-session-tools">
        <?php if ($workflowMode): ?>
        <span class="muted small">Changes require your approval</span>
        <?php else: ?>
        <form method="post" class="wd-perm-form">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="resume_session" id="wd-resume" value="<?= $resumeSession > 0 ? $resumeSession : '' ?>">
          <label for="wd-level">Westy permission</label>
          <select name="level" id="wd-level">
            <?php foreach (['ask', 'auto', 'yolo'] as $l): $m = westy_diag_level_meta($l); ?>
              <option value="<?= $l ?>"<?= $l === $level ? ' selected' : '' ?><?= $m['red'] ? ' class="westy-perm-yolo"' : '' ?>><?= e($m['label']) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn-sm btn-ghost">Save</button>
        </form>
        <?php endif; ?>
        <button class="btn-sm btn-danger" id="wd-abort" type="button">Abort session</button>
      </div>
    </div>
    <div class="westy-yolo-banner" id="wd-yolo-banner"<?= $level === 'yolo' && !$workflowMode ? '' : ' hidden' ?>>
      YOLO is on for this session: mutating scripts run without a per-action prompt. Every run is audit-logged.
    </div>
    <p class="muted small" id="wd-agent-line"></p>
    <div id="wd-workflow-status" role="status" aria-live="polite"></div>
    <div class="wd-feed" id="wd-feed" aria-live="polite"></div>
    <div id="wd-approval"></div>
    <div id="wd-report"></div>

    <?php /* Follow-up Q&A (spec §10): answers from the session's OWN evidence once it closes
             'done'. Rendered always, unhidden by JS only when the migration is live (root
             data-followups) and the session is done — the server re-checks both at the API. */ ?>
    <div class="wd-followups" id="wd-followups" hidden>
      <h3>Follow-up questions</h3>
      <div class="wd-followup-feed" id="wd-followup-feed"></div>
      <form id="wd-followup-form">
        <label for="wd-followup-q">Ask about this diagnosis
          <textarea id="wd-followup-q" rows="2" maxlength="2000" required
            placeholder="e.g. Which of these should I fix first, and how?"></textarea>
        </label>
        <div id="wd-followup-err"></div>
        <button class="btn-sm btn-primary" id="wd-followup-send">Ask Westy</button>
        <p class="muted small" id="wd-followup-left"></p>
        <p class="muted small">Westy answers from this session's evidence only — it cannot run new
          checks here. To probe the device again, start a new diagnostic session above.</p>
      </form>
    </div>
  </section>
</div>

<script src="assets/js/westy_diag.js?v=<?= MP_ASSET_VER ?>"></script>
<?php layout_footer();
