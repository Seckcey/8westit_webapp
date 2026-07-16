<?php
/**
 * Milepost — Phase 4A.4: Automation Approvals (ADMIN-ONLY, version-bound production approval).
 *
 * An administrator reviews the EXACT current revision of a script, schedule, or automation and records an
 * append-only approve/reject decision bound to that revision's canonical fingerprint. This page approves a
 * revision; it NEVER turns anything on, creates a job, runs a script, invokes AI, contacts an endpoint, or
 * changes production_ready. Enablement stays the separate, master-gated + approval-gated toggle on the
 * Automatic Fixes page; autonomous dispatch independently reconfirms approval before every job.
 *
 * Contract: existing HTTPS + session boundary, admin-only; GET renders posture + append-only history; POST
 * supports ONLY approve/reject of the exact current revision, CSRF-protected, Post/Redirect/Get, no
 * JavaScript network request, no master-switch/enable/execution/delete/edit/AI/job control. The typed
 * confirmation phrase is required; the fingerprint is recomputed SERVER-SIDE (a browser-submitted fingerprint
 * is never trusted); a decision is read back and confirmed before success is reported and before it is
 * audited. The script body may be shown ESCAPED and read-only for review but never enters approval history,
 * audit text, logs, or query parameters.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/scripts.php';
require_once __DIR__ . '/../lib/automation.php';
require_once __DIR__ . '/../lib/automation_approval.php';

enforce_https();
$user = require_admin();                 // admin-only; techs get 403, same boundary as the rest of the portal
$csrf = csrf_token();
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $kind   = (string)($_POST['subject_type'] ?? '');
    $id     = (int)($_POST['subject_id'] ?? 0);
    $phrase = trim((string)($_POST['confirm_phrase'] ?? ''));
    $note   = (string)($_POST['note'] ?? '');   // bounded + trimmed inside automation_approval_record()

    if (!in_array($kind, ['script', 'schedule', 'automation'], true) || $id <= 0) {
        $_SESSION['mp_flash'] = ['err', 'Unknown item.'];
    } elseif ($action === 'approve' || $action === 'reject') {
        $want   = $action === 'approve' ? 'approved' : 'rejected';
        $expect = $action === 'approve' ? 'APPROVE CURRENT REVISION' : 'REJECT CURRENT REVISION';
        if ($phrase !== $expect) {
            // A speed bump AND an explicit confirmation of intent — the boundary is the server, never JS.
            $_SESSION['mp_flash'] = ['err', 'To ' . $action . ', type the exact phrase: ' . $expect];
        } else {
            // The fingerprint is recomputed server-side inside automation_approval_record(); the browser
            // never supplies one. The insert is read back and confirmed before we report success or audit.
            $r = automation_approval_record($kind, $id, $want, $note, (int)$user['id']);
            if (!empty($r['ok'])) {
                // Audit ONLY a confirmed inserted decision, and only subject type + id + decision — never the
                // script body, fingerprint, note contents, or any other sensitive material.
                audit((int)$user['id'], null, 'automation_approval', $kind . '#' . $id . ' ' . $want);
                $_SESSION['mp_flash'] = ['ok', 'Recorded: ' . $kind . ' #' . $id . ' ' . $want . '. This does not turn anything on.'];
            } else {
                $_SESSION['mp_flash'] = ['err', (string)($r['error'] ?? 'The decision was not recorded.')];
            }
        }
    }
    header('Location: automation_approvals.php');
    exit;
}

/* ── Read the current posture (GET). Approval state is fail-closed; only "Approved" satisfies the gate. ── */
$scripts     = scripts_list();
$schedules   = schedules_list();
$automations = automations_list();

/** Badge [label, css-class] for a state — only existing tag classes; approved is the ONLY positive one. */
$badge = static function (string $state): array {
    $label = automation_approval_label($state);
    if ($state === MP_APPROVAL_APPROVED) return [$label, 'tag-st-resolved'];
    if ($state === MP_APPROVAL_REJECTED) return [$label, 'tag-st-open'];
    return [$label, 'tag-st-acked'];
};

/** Decision history rows for a subject (append-only, newest first); null => storage unavailable. */
$history = static function (string $kind, int $id): ?array {
    return automation_approval_decisions_for($kind, $id);
};

/** Render the approve + reject forms and the append-only decision history for one subject. */
$decisionUi = static function (string $kind, int $id) use ($csrf, $history, $badge): string {
    $rows = $history($kind, $id);
    ob_start(); ?>
    <details class="mp-adv">
      <summary>Review &amp; decide</summary>
      <div class="rule-editor" style="margin-top:8px">
        <p class="muted small">Approving records the <b>exact current revision</b>. Any later edit changes its fingerprint and makes this approval stale, so it must be approved again. Approving never turns anything on.</p>
        <form method="post" style="margin:6px 0">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="approve">
          <input type="hidden" name="subject_type" value="<?= e($kind) ?>">
          <input type="hidden" name="subject_id" value="<?= (int)$id ?>">
          <label>Note (optional)<input name="note" maxlength="500" placeholder="optional context"></label>
          <label>Type <code>APPROVE CURRENT REVISION</code><input name="confirm_phrase" autocomplete="off" placeholder="APPROVE CURRENT REVISION"></label>
          <button class="btn-sm btn-primary">Approve current revision</button>
        </form>
        <form method="post" style="margin:6px 0">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="reject">
          <input type="hidden" name="subject_type" value="<?= e($kind) ?>">
          <input type="hidden" name="subject_id" value="<?= (int)$id ?>">
          <label>Reason (required)<input name="note" maxlength="500" placeholder="why this revision is rejected" required></label>
          <label>Type <code>REJECT CURRENT REVISION</code><input name="confirm_phrase" autocomplete="off" placeholder="REJECT CURRENT REVISION"></label>
          <button class="btn-sm btn-danger">Reject current revision</button>
        </form>
        <div class="muted small" style="margin-top:6px"><b>Decision history</b> (append-only — decisions are never edited or deleted):</div>
        <?php if ($rows === null): ?>
          <p class="muted small">Approval history is currently unavailable.</p>
        <?php elseif (!$rows): ?>
          <p class="muted small">No decisions recorded yet.</p>
        <?php else: ?>
          <table class="grid mini" style="margin-top:4px">
            <thead><tr><th>When</th><th>Decision</th><th>Matches current?</th><th>Note</th></tr></thead>
            <tbody>
            <?php
              // The current fingerprint (recomputed server-side) tells the reviewer which historical
              // decisions still apply to the exact current revision and which have gone stale.
              $curFp = automation_approval_current_fingerprint($kind, $id);
              foreach ($rows as $d):
                $matches = $curFp !== '' && hash_equals($curFp, (string)($d['fingerprint'] ?? ''));
                [$dl, $dc] = $badge($d['decision'] === 'approved' ? MP_APPROVAL_APPROVED : MP_APPROVAL_REJECTED);
            ?>
              <tr>
                <td class="muted small"><?= e(time_ago((string)($d['decided_at'] ?? ''))) ?></td>
                <td><span class="tag <?= e($dc) ?>"><?= e(ucfirst((string)$d['decision'])) ?></span></td>
                <td class="muted small"><?= $matches ? 'current revision' : 'older revision' ?></td>
                <td class="muted small"><?= e((string)($d['note'] ?? '')) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </details>
    <?php
    return (string)ob_get_clean();
};

$DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$fmtScope = static function (array $s): string {
    if (($s['scope_type'] ?? 'global') === 'global') return 'All devices';
    return ucfirst((string)$s['scope_type']) . ' #' . (int)($s['scope_id'] ?? 0);
};
$fmtCadence = static function (array $s) use ($DOW): string {
    if (($s['recurrence'] ?? '') === 'interval') return 'every ' . (int)($s['interval_min'] ?? 0) . ' min';
    $t = substr((string)($s['at_time'] ?? '00:00:00'), 0, 5);
    return ($s['recurrence'] ?? '') === 'weekly' ? ('weekly ' . ($DOW[(int)($s['dow'] ?? 0)] ?? '?') . ' ' . $t . ' UTC') : ('daily ' . $t . ' UTC');
};

layout_header('Automation Approvals', $user);
?>
<div class="page-head"><h2>Automation Approvals</h2><a class="btn-sm btn-ghost" href="automation.php">Back to Automatic Fixes</a></div>
<p class="muted small">Version-bound production approval. Approval binds the <b>exact current revision</b>: a later edit changes its fingerprint and the approval goes stale, so it must be approved again. <b>Approving turns nothing on</b> — enabling a schedule or automation is a separate action that also requires its master switch, and the background dispatchers re-check approval before every run. <b>No automation is production-ready.</b></p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card">
  <div class="card-head"><h3>Scripts</h3></div>
  <p class="muted small">The exact script body is shown for review. Approving a script binds this exact body and its type/risk/AI metadata — any edit invalidates the approval.</p>
  <?php if (!$scripts): ?>
    <div class="mp-empty"><span class="mp-empty-ico">📄</span>No scripts to review.</div>
  <?php else: foreach ($scripts as $s):
    $sid = (int)$s['id'];
    $st  = automation_approval_state('script', $sid)['state'];
    [$lbl, $cls] = $badge($st);
    $full = script_get($sid);        // full row incl. body — shown ESCAPED, never stored/audited/logged
  ?>
    <div class="mp-panel" style="margin-top:10px">
      <div class="mp-panel-title"><?= e((string)$s['name']) ?> <span class="tag <?= e($cls) ?>"><?= e($lbl) ?></span></div>
      <div class="mp-panel-sub muted small">
        v<?= (int)$s['version'] ?> · <?= e((string)($s['language'] ?? '')) ?>
        <?php if (!empty($s['platform']) && $s['platform'] !== ($s['language'] ?? '')): ?> · platform <?= e((string)$s['platform']) ?><?php endif; ?>
        <?php if (!empty($s['risk_level'])): ?> · risk <?= e((string)$s['risk_level']) ?><?php endif; ?>
        <?php if (!empty($s['generated_by_ai'])): ?> · AI-generated · AI review: <?= e((string)($s['ai_review_status'] ?? 'none')) ?><?php endif; ?>
      </div>
      <?php if ($full && isset($full['body'])): ?>
      <details class="mp-adv"><summary>Show script body</summary>
        <pre style="white-space:pre-wrap;word-break:break-word;overflow:auto;max-height:340px;border:1px solid var(--border,#ccc);padding:8px;border-radius:6px"><?= e((string)$full['body']) ?></pre>
      </details>
      <?php endif; ?>
      <?= $decisionUi('script', $sid) ?>
    </div>
  <?php endforeach; endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Scheduled tasks</h3></div>
  <p class="muted small">A schedule is production-approved only when both the schedule and its referenced script are approved for their exact current revisions.</p>
  <?php if (!$schedules): ?>
    <div class="mp-empty"><span class="mp-empty-ico">⏰</span>No scheduled tasks to review.</div>
  <?php else: foreach ($schedules as $sc):
    $scid = (int)$sc['id'];
    $info = automation_approval_state('schedule', $scid);
    // The headline badge is the EFFECTIVE prerequisite — approved ONLY when BOTH the schedule and its
    // referenced script are approved — so it can never read "Approved" while the script is not. The separate
    // "script:" badge still shows the referenced script's own state for detail.
    $eff  = automation_approval_effective_state((string)$info['state'], (string)$info['script_state']);
    [$lbl, $cls] = $badge($eff);
    [$slbl, $scls] = $badge($info['script_state']);
  ?>
    <div class="mp-panel" style="margin-top:10px">
      <div class="mp-panel-title"><?= e($sc['name'] !== '' ? (string)$sc['name'] : ('#' . $scid)) ?> <span class="tag <?= e($cls) ?>"><?= e($lbl) ?></span></div>
      <div class="mp-panel-sub muted small">
        script: <?= e((string)($sc['script_name'] ?? '')) ?> <span class="tag <?= e($scls) ?>"><?= e('script: ' . $slbl) ?></span>
        · <?= e($fmtScope($sc)) ?> · <?= e($fmtCadence($sc)) ?> · currently <?= !empty($sc['is_enabled']) ? 'On' : 'Off' ?>
        <?php if (!empty($sc['is_enabled']) && $eff !== MP_APPROVAL_APPROVED): ?> · <b>On but blocked by approval</b> (<?= e((string)$info['state'] !== MP_APPROVAL_APPROVED ? 'this schedule is not approved' : 'the referenced script is not approved') ?> — the dispatcher will not run it)<?php endif; ?>
      </div>
      <?= $decisionUi('schedule', $scid) ?>
    </div>
  <?php endforeach; endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Automatic fixes (event-driven)</h3></div>
  <p class="muted small">An automatic fix is production-approved only when both the rule and its referenced script are approved for their exact current revisions.</p>
  <?php if (!$automations): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🩹</span>No automatic fixes to review.</div>
  <?php else: foreach ($automations as $au):
    $auid = (int)$au['id'];
    $info = automation_approval_state('automation', $auid);
    // EFFECTIVE prerequisite for the headline badge (this automatic fix AND its referenced script); the
    // separate "script:" badge keeps the referenced script's own state visible for detail.
    $eff  = automation_approval_effective_state((string)$info['state'], (string)$info['script_state']);
    [$lbl, $cls] = $badge($eff);
    [$slbl, $scls] = $badge($info['script_state']);
    $trig = ($au['match_rule'] !== '' ? ('alert contains “' . $au['match_rule'] . '”') : 'any alert') . ($au['match_severity'] !== 'any' ? (' · ' . $au['match_severity']) : '');
  ?>
    <div class="mp-panel" style="margin-top:10px">
      <div class="mp-panel-title"><?= e($au['name'] !== '' ? (string)$au['name'] : ('#' . $auid)) ?> <span class="tag <?= e($cls) ?>"><?= e($lbl) ?></span></div>
      <div class="mp-panel-sub muted small">
        script: <?= e((string)($au['script_name'] ?? '')) ?> <span class="tag <?= e($scls) ?>"><?= e('script: ' . $slbl) ?></span>
        · <?= e($trig) ?> · <?= e($fmtScope($au)) ?> · cooldown <?= (int)$au['cooldown_min'] ?> min · max/day <?= (int)$au['max_per_day'] ?> · currently <?= !empty($au['is_enabled']) ? 'On' : 'Off' ?>
        <?php if (!empty($au['is_enabled']) && $eff !== MP_APPROVAL_APPROVED): ?> · <b>On but blocked by approval</b> (<?= e((string)$info['state'] !== MP_APPROVAL_APPROVED ? 'this automatic fix is not approved' : 'the referenced script is not approved') ?> — the dispatcher will not run it)<?php endif; ?>
      </div>
      <?= $decisionUi('automation', $auid) ?>
    </div>
  <?php endforeach; endif; ?>
</section>
<?php layout_footer();
