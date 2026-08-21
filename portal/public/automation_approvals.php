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
 * JavaScript network request, no master-switch/enable/execution/delete/edit/AI/job control. Confirmation is
 * a plain browser "Are you sure?" popup (founder decision 2026-07-29 — typed phrases removed everywhere).
 * The fingerprint is recomputed SERVER-SIDE (a browser-submitted fingerprint
 * is never trusted); a decision is read back and confirmed before success is reported and before it is
 * audited. The script body may be shown ESCAPED and read-only for review but never enters approval history,
 * audit text, logs, or query parameters.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/scripts.php';
require_once __DIR__ . '/../lib/automation.php';
require_once __DIR__ . '/../lib/automation_approval.php';
require_once __DIR__ . '/../lib/ai.php';   // Phase 4A.8 — the Automation Assistant subject ('assistant', id 1)
require_once __DIR__ . '/../lib/guide.php';   // UX sweep 2026-07-29 — the step-by-step setup bar

enforce_https();
$user = require_admin();                 // admin-only; techs get 403, same boundary as the rest of the portal
mp_guide_handle_dismiss('automation_approvals.php');
$csrf = csrf_token();
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

/* ── Server-bound review tokens (bind a decision to the exact revision the administrator reviewed). Each GET
   mints an opaque, single-use token per reviewable subject, storing SERVER-SIDE the subject type + id, the
   expected canonical fingerprint (recomputed server-side — the browser never supplies one), the issuing admin,
   and a short expiry. The POST submits only the opaque token; its server-stored expected fingerprint is passed
   to automation_approval_record(), which recomputes the fingerprint from the locked rows and refuses if it
   changed since review. The store is pruned of expired tokens every request and capped, so it cannot grow
   without bound. */
$MP_REVIEW_TTL = 1800;   // review tokens live 30 minutes
$MP_REVIEW_CAP = 200;    // most-recent review tokens retained (bounded session storage)
$nowTs = time();
if (!isset($_SESSION['mp_review_tokens']) || !is_array($_SESSION['mp_review_tokens'])) $_SESSION['mp_review_tokens'] = [];
foreach ($_SESSION['mp_review_tokens'] as $tk => $meta) {
    if (!is_array($meta) || (int)($meta['exp'] ?? 0) <= $nowTs) unset($_SESSION['mp_review_tokens'][$tk]);   // expire
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $kind   = (string)($_POST['subject_type'] ?? '');
    $id     = (int)($_POST['subject_id'] ?? 0);
    $note   = (string)($_POST['note'] ?? '');   // bounded + trimmed inside automation_approval_record()

    // Consume the opaque review token FIRST (single-use after any decision attempt): look it up and remove it,
    // so a token can authorize at most one attempt. It binds this decision to the exact revision that was
    // rendered for review; the expected fingerprint is server-stored and never supplied by the browser.
    $token = (string)($_POST['review_token'] ?? '');
    $tmeta = is_array($_SESSION['mp_review_tokens'] ?? null) ? ($_SESSION['mp_review_tokens'][$token] ?? null) : null;
    if ($token !== '') unset($_SESSION['mp_review_tokens'][$token]);

    if (!in_array($kind, ['script', 'schedule', 'automation', 'assistant'], true) || $id <= 0
        || ($kind === 'assistant' && $id !== MP_ASSISTANT_SUBJECT_ID)) {
        $_SESSION['mp_flash'] = ['err', 'Unknown item.'];
    } elseif ($action === 'approve' || $action === 'reject') {
        $want   = $action === 'approve' ? 'approved' : 'rejected';
        $tokenOk = is_array($tmeta)
            && (string)($tmeta['t'] ?? '') === $kind
            && (int)($tmeta['id'] ?? 0) === $id
            && (int)($tmeta['uid'] ?? -1) === (int)$user['id']
            && (int)($tmeta['exp'] ?? 0) > time()
            && preg_match('/^[0-9a-f]{64}$/', (string)($tmeta['fp'] ?? '')) === 1;   // stored fingerprint must be well-formed
        // Confirmation is the plain "Are you sure?" popup on the form (founder decision 2026-07-29);
        // the real boundary stays server-side: CSRF + single-use review token + recomputed fingerprint.
        if (!$tokenOk) {
            // No valid review token for THIS admin + item, or it expired / was already used: the administrator
            // must reload and consciously review the current revision before a decision is bound to it.
            $_SESSION['mp_flash'] = ['err', 'Please reload this page and review the current revision before deciding — your review session expired, did not match this item, or was already used.'];
        } else {
            // The inserted fingerprint is recomputed server-side inside the recorder (the assistant's from
            // its current non-secret material — it has no DB row to lock); the token's server-stored expected
            // fingerprint is passed in so a revision changed since review is refused. The insert is read back
            // and confirmed before we report success or audit.
            $r = $kind === 'assistant'
                ? ai_assistant_record_decision($want, $note, (int)$user['id'], (string)($tmeta['fp'] ?? ''))
                : automation_approval_record($kind, $id, $want, $note, (int)$user['id'], (string)($tmeta['fp'] ?? ''));
            if (!empty($r['ok'])) {
                // Audit ONLY a confirmed inserted decision, and only subject type + id + decision — never the
                // script body, fingerprint, note contents, effective state, token, or any other material.
                audit((int)$user['id'], null, 'automation_approval', $kind . '#' . $id . ' ' . $want);
                // Truthful success copy: the recorded decision + the ACTUAL effective state + that nothing was
                // turned on. A schedule/automation whose OWN decision is approved but whose referenced script is
                // not is reported as blocked by that script. The assistant has no referenced script.
                $eff    = (string)($r['effective_state'] ?? $r['state'] ?? '');
                $subjSt = (string)($r['subject_state'] ?? '');
                $blockedByScript = !in_array($kind, ['script', 'assistant'], true) && $eff !== MP_APPROVAL_APPROVED && $subjSt === MP_APPROVAL_APPROVED;
                $msg = mp_approval_success_flash($want, mp_approval_effective_label($eff, $blockedByScript));
                if ($action === 'approve' && $kind !== 'assistant') {
                    // Approving is a door too (founder 2026-07-29: "I approved the script and then
                    // nothing happened. It should take me to whatever page is next"): the Setting-up
                    // bar picks up right here and points at the exact next click on the next page load.
                    mp_guide_set($kind, $id);
                    $msg .= ' The Setting-up bar below shows your next step.';
                }
                $_SESSION['mp_flash'] = ['ok', $msg];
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
$aCtx        = ai_assistant_review_context();   // hoisted: the "needs OK" list and the Assistant card share it

/* UX sweep 2026-07-29 (founder: "Approval on WHAT?"): ONE plain list of everything still waiting for a
   human OK. Names come from each item's ONE review context (never the collection list row — the same
   discipline as the panels below); each entry links to its panel's anchor with a server-side focus. */
$needsOk = [];
if ((string)($aCtx['effective_state'] ?? '') !== MP_APPROVAL_APPROVED) $needsOk[] = ['assistant', 'Automation Assistant (AI)'];
foreach ($scripts as $s) {
    $sid = (int)$s['id'];   // list row: iteration order + subject id ONLY
    $nk  = automation_approval_review_context('script', $sid);
    $ns  = is_array($nk['script'] ?? null) ? $nk['script'] : null;
    if ((string)$nk['script_state'] !== MP_APPROVAL_APPROVED)
        $needsOk[] = ['script-' . $sid, 'Script — ' . ($ns !== null && trim((string)($ns['name'] ?? '')) !== '' ? (string)$ns['name'] : ('#' . $sid))];
}
foreach ($schedules as $sc) {
    $scid = (int)$sc['id'];
    $nk   = automation_approval_review_context('schedule', $scid);
    $ns   = is_array($nk['subject'] ?? null) ? $nk['subject'] : null;
    if (automation_approval_effective_state((string)$nk['subject_state'], (string)$nk['script_state']) !== MP_APPROVAL_APPROVED)
        $needsOk[] = ['schedule-' . $scid, 'Schedule — ' . ($ns !== null && trim((string)($ns['name'] ?? '')) !== '' ? (string)$ns['name'] : ('#' . $scid))];
}
foreach ($automations as $au) {
    $auid = (int)$au['id'];
    $nk   = automation_approval_review_context('automation', $auid);
    $ns   = is_array($nk['subject'] ?? null) ? $nk['subject'] : null;
    if (automation_approval_effective_state((string)$nk['subject_state'], (string)$nk['script_state']) !== MP_APPROVAL_APPROVED)
        $needsOk[] = ['automation-' . $auid, 'Automatic fix — ' . ($ns !== null && trim((string)($ns['name'] ?? '')) !== '' ? (string)$ns['name'] : ('#' . $auid))];
}

/* Server-side focus (this page runs NO JavaScript — the 4A.4 contract forbids any script tag here): a
   "Needs your OK" link or a deep-linked badge carries ?focus=kind-id; the matching panel is ringed
   server-side and its review fold is rendered OPEN, while the #kind-id fragment scrolls it into view
   natively. Strict whitelist. */
$focus = (string)($_GET['focus'] ?? '');
if ($focus !== 'assistant' && preg_match('/^(script|schedule|automation)-[1-9]\d*$/', $focus) !== 1) $focus = '';

/** Badge [label, css-class] for a state — only existing tag classes; approved is the ONLY positive one. */
$badge = static function (string $state): array {
    $label = automation_approval_label($state);
    if ($state === MP_APPROVAL_APPROVED) return [$label, 'tag-st-resolved'];
    if ($state === MP_APPROVAL_REJECTED) return [$label, 'tag-st-open'];
    return [$label, 'tag-st-acked'];
};

/** Render the approve + reject forms and the append-only decision history for one subject, ALL from the one
    review context $ctx (its 'history' + 'fingerprint' — never a separate fetch), so the badge, history, visible
    fields, and token are built from the same fetched data. $token is the opaque, single-use review token bound
    server-side to the exact revision shown here; it is submitted with each decision so the POST can prove the
    administrator reviewed this revision. When '' the item cannot be reviewed right now (its current revision did
    not validate), so no decision form is offered. */
$decisionUi = static function (array $ctx, string $token, bool $open = false) use ($csrf, $badge): string {
    $kind  = (string)$ctx['kind'];
    $id    = (int)$ctx['id'];
    $rows  = $ctx['history'] ?? null;                 // subject decision history from the SAME context
    $curFp = (string)($ctx['fingerprint'] ?? '');     // the reviewed-revision fingerprint (no separate fetch)
    ob_start(); ?>
    <details class="mp-adv mp-decide"<?= $open ? ' open' : '' ?>>
      <summary>👀 Review &amp; approve / reject</summary>
      <div class="rule-editor" style="margin-top:8px">
        <p class="muted small">Look over the exact current version shown above, then click <b>Approve</b>. Approving only records your OK — it <b>never turns anything on</b>. If it changes later, your OK expires by itself and it will need a new one.</p>
        <?php if ($token === ''): ?>
        <p class="muted small">This item can't be reviewed for approval right now — its current revision couldn't be validated. Correct it, then reload this page.</p>
        <?php else: ?>
        <form method="post" style="margin:6px 0" onsubmit="return confirm('Approve this exact revision?\n\nThis records your approval — it does not turn anything on.');">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="review_token" value="<?= e($token) ?>">
          <input type="hidden" name="action" value="approve">
          <input type="hidden" name="subject_type" value="<?= e($kind) ?>">
          <input type="hidden" name="subject_id" value="<?= (int)$id ?>">
          <label>Note (optional)<input name="note" maxlength="500" placeholder="optional context"></label>
          <button class="btn-sm btn-primary<?= $open ? ' mp-btn-highlight' : '' ?>">Approve current revision</button>
        </form>
        <form method="post" style="margin:6px 0" onsubmit="return confirm('Reject this exact revision?\n\nAnything currently ON that depends on it will be blocked from running.');">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="review_token" value="<?= e($token) ?>">
          <input type="hidden" name="action" value="reject">
          <input type="hidden" name="subject_type" value="<?= e($kind) ?>">
          <input type="hidden" name="subject_id" value="<?= (int)$id ?>">
          <label>Reason (required)<input name="note" maxlength="500" placeholder="why this revision is rejected" required></label>
          <button class="btn-sm btn-danger">Reject current revision</button>
        </form>
        <?php endif; ?>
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
              // $curFp is the reviewed-revision fingerprint from THIS context (no separate current-fingerprint
              // fetch), so the "matches" label is consistent with the badge, the visible fields, and the token.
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

/** Mint one opaque, single-use review token for a review context, storing the expected fingerprint SERVER-side
    (bound to this admin + subject + a short expiry). Returns '' when the context is not reviewable (no valid
    fingerprint), so no usable token — and no decision form — is offered for an unreviewable item. The store is
    capped: when full the oldest tokens are dropped so it stays bounded. */
$issueReviewToken = static function (array $ctx) use ($user, $nowTs, $MP_REVIEW_TTL, $MP_REVIEW_CAP): string {
    $fp = (string)($ctx['fingerprint'] ?? '');
    if (empty($ctx['ok']) || !preg_match('/^[0-9a-f]{64}$/', $fp)) return '';
    if (count($_SESSION['mp_review_tokens']) >= $MP_REVIEW_CAP) {
        $_SESSION['mp_review_tokens'] = array_slice($_SESSION['mp_review_tokens'], -($MP_REVIEW_CAP - 1), null, true);
    }
    $tok = bin2hex(random_bytes(32));
    $_SESSION['mp_review_tokens'][$tok] = ['t' => (string)$ctx['kind'], 'id' => (int)$ctx['id'], 'fp' => $fp,
                                           'uid' => (int)$user['id'], 'exp' => $nowTs + $MP_REVIEW_TTL];
    return $tok;
};

$DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$fmtScope = static function (array $row): string {
    if (($row['scope_type'] ?? 'global') === 'global') return 'All devices';
    return ucfirst((string)$row['scope_type']) . ' #' . (int)($row['scope_id'] ?? 0);
};
$fmtCadence = static function (array $row) use ($DOW): string {
    if (($row['recurrence'] ?? '') === 'interval') return 'every ' . (int)($row['interval_min'] ?? 0) . ' min';
    $t = substr((string)($row['at_time'] ?? '00:00:00'), 0, 5);
    return ($row['recurrence'] ?? '') === 'weekly' ? ('weekly ' . ($DOW[(int)($row['dow'] ?? 0)] ?? '?') . ' ' . $t . ' UTC') : ('daily ' . $t . ' UTC');
};

layout_header('Automation Approvals', $user);
?>
<div class="page-head"><h2>Automation Approvals</h2><a class="btn-sm btn-ghost" href="automation.php">Back to Automatic Fixes</a></div>
<p class="muted small">This page is the safety OK list: <b>nothing automatic can run until a person clicks Approve here</b>. Approving only says “I looked at this exact version” — it <b>never turns anything on</b> (turning on is the separate switch back on the Automatic Fixes page, and the background dispatcher re-checks approval before every run). If something changes after you approve it, your OK expires by itself and it needs a new one — that is the seatbelt working, not a bug.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<?php
/* Guided setup bar — it follows the operator here from the Automatic Fixes hub and keeps pointing at the
   next click. Recomputed from live state every load; it never approves or changes anything itself. */
$mpGuide = mp_guide_current();
if ($mpGuide): ?>
<section class="card mp-guide" id="mp-guide" data-target="<?= e((string)($mpGuide['target'] ?? '')) ?>" style="border:1px solid <?= $mpGuide['done'] ? 'var(--green)' : 'var(--blue)' ?>">
  <a class="mp-guide-x" href="?guide_dismiss=1" title="Stop the tutorial" aria-label="Stop the tutorial">✕</a>
  <div class="card-head"><h3><?= $mpGuide['done'] ? '🎉 All set!' : ('🧭 Setting up "' . e($mpGuide['name']) . '" — step ' . (int)$mpGuide['step'] . ' of ' . (int)$mpGuide['total']) ?></h3></div>
  <p class="muted small" style="margin:6px 0"><?= e($mpGuide['text']) ?> <span class="muted"><?= e($mpGuide['detail']) ?></span></p>
  <p style="margin:6px 0"><a class="btn-sm btn-primary" href="<?= e($mpGuide['href']) ?>"><?= e($mpGuide['cta']) ?></a>
  <?php if (!$mpGuide['done']): ?><a class="btn-sm btn-ghost" href="?guide_dismiss=1">Stop guiding me</a><?php endif; ?></p>
</section>
<?php endif; ?>

<?php if ($needsOk): ?>
<section class="card" style="border:1px solid var(--blue)">
  <div class="card-head"><h3>👉 Needs your OK (<?= count($needsOk) ?>)</h3></div>
  <p class="muted small">Click a name — its panel below opens and gets a blue ring. Look at it, then click <b>Approve current revision</b> inside <b>Review &amp; approve / reject</b>. After the OK, go back to Automatic Fixes to turn it on.</p>
  <ul class="muted small" style="margin:4px 0 0 18px">
    <?php foreach ($needsOk as [$anchor, $label]): ?>
    <li style="margin:2px 0"><a href="?focus=<?= e($anchor) ?>#<?= e($anchor) ?>"><?= e($label) ?></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-head"><h3>Automation Assistant (AI)</h3></div>
  <p class="muted small">The Assistant is a singleton feature — its approval binds the <b>exact current non-secret configuration</b>: the resolved provider and model, the system prompt, and the script-type catalog. Changing any of them makes the approval stale. API keys and endpoints are never part of the fingerprint and are never shown here. Approving does not turn the Assistant on — <code>ai.enabled</code> stays a separate switch, and the Assistant re-checks approval on every request.</p>
  <?php
    // $aCtx was fetched once above (shared with the "Needs your OK" list) — do not fetch it again here.
    $aMat   = is_array($aCtx['subject'] ?? null) ? $aCtx['subject'] : [];
    [$albl, $acls] = $badge((string)$aCtx['effective_state']);
    $aToken = $issueReviewToken($aCtx);
    $aCat   = ai_provider_catalog();
    $aProv  = (string)($aMat['provider'] ?? '');
    $aProvLabel = (string)($aCat[$aProv]['label'] ?? $aProv);
  ?>
  <div class="mp-panel<?= $focus === 'assistant' ? ' mp-focus' : '' ?>" id="assistant" style="margin-top:10px">
    <div class="mp-panel-title"><?= e('Automation Assistant') ?> <span class="tag <?= e($acls) ?>"><?= e($albl) ?></span></div>
    <div class="mp-panel-sub muted small">
      provider: <?= e($aProvLabel) ?> · model: <?= e((string)($aMat['model'] ?? '')) ?>
      · system prompt: sha-256 <?= e(substr(hash('sha256', (string)($aMat['system_prompt'] ?? '')), 0, 12)) ?>…
      · script types: <?= e(implode(', ', array_map('strval', (array)($aMat['script_types'] ?? [])))) ?>
      · currently <?= ai_enabled() ? 'configured (ai.enabled on)' : 'not configured (ai.enabled off)' ?>
    </div>
    <?= $decisionUi($aCtx, $aToken, $focus === 'assistant') ?>
  </div>
</section>

<section class="card">
  <div class="card-head"><h3>Scripts</h3></div>
  <p class="muted small">The exact script body is shown for review. Approving a script binds this exact body and its type/risk/AI metadata — any edit invalidates the approval.</p>
  <?php if (!$scripts): ?>
    <div class="mp-empty"><span class="mp-empty-ico">📄</span>No scripts to review.</div>
  <?php else: foreach ($scripts as $s):
    $sid = (int)$s['id'];             // list row used ONLY for iteration order + subject id
    // ONE internally-consistent review context. EVERY material field, the badge, the body, the history, and the
    // review token's expected fingerprint come from this fetched revision — never from the $s list row.
    $ctx = automation_approval_review_context('script', $sid);
    $sub = $ctx['script'];            // the fetched script revision (== subject) — all material fields + body
    [$lbl, $cls] = $badge((string)$ctx['script_state']);
    $token = $issueReviewToken($ctx);
  ?>
    <div class="mp-panel<?= $focus === ('script-' . $sid) ? ' mp-focus' : '' ?>" id="script-<?= $sid ?>" style="margin-top:10px">
      <?php if ($sub === null): ?>
      <div class="mp-panel-title">#<?= $sid ?> <span class="tag tag-st-acked">Current revision unavailable</span></div>
      <div class="mp-panel-sub muted small">This script's current revision could not be read for review — reload this page. No decision can be recorded for it.</div>
      <?php else: ?>
      <div class="mp-panel-title"><?= e((string)($sub['name'] ?? '')) ?> <span class="tag <?= e($cls) ?>"><?= e($lbl) ?></span></div>
      <div class="mp-panel-sub muted small">
        v<?= (int)($sub['version'] ?? 0) ?> · <?= e((string)($sub['language'] ?? '')) ?>
        <?php if (!empty($sub['platform']) && $sub['platform'] !== ($sub['language'] ?? '')): ?> · platform <?= e((string)$sub['platform']) ?><?php endif; ?>
        <?php if (!empty($sub['risk_level'])): ?> · risk <?= e((string)$sub['risk_level']) ?><?php endif; ?>
        <?php if (!empty($sub['generated_by_ai'])): ?> · AI-generated · AI review: <?= e((string)($sub['ai_review_status'] ?? 'none')) ?><?php endif; ?>
      </div>
      <?php if (isset($sub['body'])): ?>
      <details class="mp-adv"><summary>Show script body</summary>
        <pre style="white-space:pre-wrap;word-break:break-word;overflow:auto;max-height:340px;border:1px solid var(--border,#ccc);padding:8px;border-radius:6px"><?= e((string)$sub['body']) ?></pre>
      </details>
      <?php endif; ?>
      <?= $decisionUi($ctx, $token, $focus === ('script-' . $sid)) ?>
      <?php endif; ?>
    </div>
  <?php endforeach; endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Scheduled tasks</h3></div>
  <p class="muted small">A schedule is production-approved only when both the schedule and its referenced script are approved for their exact current revisions.</p>
  <?php if (!$schedules): ?>
    <div class="mp-empty"><span class="mp-empty-ico">⏰</span>No scheduled tasks to review.</div>
  <?php else: foreach ($schedules as $sc):
    $scid = (int)$sc['id'];           // list row used ONLY for iteration order + subject id
    // ONE consistent review context. EVERY material field, both badges, the history, and the token fingerprint
    // come from the fetched schedule row ($ctx['subject']) and referenced script ($ctx['script']) — never $sc.
    $ctx  = automation_approval_review_context('schedule', $scid);
    $sub  = $ctx['subject'];          // fetched schedule row
    $scr  = $ctx['script'];           // fetched referenced script row (may be null if missing)
    // The headline badge is the EFFECTIVE prerequisite — approved ONLY when BOTH the schedule and its
    // referenced script are approved — so it can never read "Approved" while the script is not. The separate
    // "script:" badge still shows the referenced script's own state for detail.
    $eff  = automation_approval_effective_state((string)$ctx['subject_state'], (string)$ctx['script_state']);
    [$lbl, $cls] = $badge($eff);
    [$slbl, $scls] = $badge((string)$ctx['script_state']);
    $token = $issueReviewToken($ctx);
  ?>
    <div class="mp-panel<?= $focus === ('schedule-' . $scid) ? ' mp-focus' : '' ?>" id="schedule-<?= $scid ?>" style="margin-top:10px">
      <?php if ($sub === null): ?>
      <div class="mp-panel-title">#<?= $scid ?> <span class="tag tag-st-acked">Current revision unavailable</span></div>
      <div class="mp-panel-sub muted small">This scheduled task's current revision could not be read for review — reload this page. No decision can be recorded for it.</div>
      <?php else: ?>
      <div class="mp-panel-title"><?= e(($sub['name'] ?? '') !== '' ? (string)$sub['name'] : ('#' . $scid)) ?> <span class="tag <?= e($cls) ?>"><?= e($lbl) ?></span></div>
      <div class="mp-panel-sub muted small">
        script: <?= e($scr !== null ? (string)($scr['name'] ?? '') : ('#' . (int)($sub['script_id'] ?? 0) . ' (missing)')) ?> <span class="tag <?= e($scls) ?>"><?= e('script: ' . $slbl) ?></span>
        · <?= e($fmtScope($sub)) ?> · <?= e($fmtCadence($sub)) ?> · currently <?= !empty($sub['is_enabled']) ? 'On' : 'Off' ?>
        <?php if (!empty($sub['is_enabled']) && $eff !== MP_APPROVAL_APPROVED): ?> · <b>On but blocked by approval</b> (<?= e((string)$ctx['subject_state'] !== MP_APPROVAL_APPROVED ? 'this schedule is not approved' : 'the referenced script is not approved') ?> — the dispatcher will not run it)<?php endif; ?>
      </div>
      <?= $decisionUi($ctx, $token, $focus === ('schedule-' . $scid)) ?>
      <?php endif; ?>
    </div>
  <?php endforeach; endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Automatic fixes (event-driven)</h3></div>
  <p class="muted small">An automatic fix is production-approved only when both the rule and its referenced script are approved for their exact current revisions.</p>
  <?php if (!$automations): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🩹</span>No automatic fixes to review.</div>
  <?php else: foreach ($automations as $au):
    $auid = (int)$au['id'];           // list row used ONLY for iteration order + subject id
    // ONE consistent review context. EVERY material field, both badges, the history, and the token fingerprint
    // come from the fetched automation row ($ctx['subject']) and referenced script ($ctx['script']) — never $au.
    $ctx  = automation_approval_review_context('automation', $auid);
    $sub  = $ctx['subject'];          // fetched automation row
    $scr  = $ctx['script'];           // fetched referenced script row (may be null if missing)
    // EFFECTIVE prerequisite for the headline badge (this automatic fix AND its referenced script); the
    // separate "script:" badge keeps the referenced script's own state visible for detail.
    $eff  = automation_approval_effective_state((string)$ctx['subject_state'], (string)$ctx['script_state']);
    [$lbl, $cls] = $badge($eff);
    [$slbl, $scls] = $badge((string)$ctx['script_state']);
    $token = $issueReviewToken($ctx);
    $v2Policy = $sub !== null && is_array($sub['v2_policy'] ?? null) ? $sub['v2_policy'] : null;
    $validV2 = $v2Policy !== null && $scr !== null
        && automation_approval_v2_contract_valid('automation', $sub, $scr);
    $trig = $sub === null ? '' : ($v2Policy !== null
        ? ('exact alert “' . (string)$v2Policy['match_rule_key'] . '”')
        : ((((string)($sub['match_rule'] ?? '')) !== '' ? ('legacy alert contains “' . (string)$sub['match_rule'] . '”') : 'legacy: any alert')));
    if ($sub !== null && ((string)($sub['match_severity'] ?? 'any')) !== 'any') $trig .= ' · ' . (string)$sub['match_severity'];
  ?>
    <div class="mp-panel<?= $focus === ('automation-' . $auid) ? ' mp-focus' : '' ?>" id="automation-<?= $auid ?>" style="margin-top:10px">
      <?php if ($sub === null): ?>
      <div class="mp-panel-title">#<?= $auid ?> <span class="tag tag-st-acked">Current revision unavailable</span></div>
      <div class="mp-panel-sub muted small">This automatic fix's current revision could not be read for review — reload this page. No decision can be recorded for it.</div>
      <?php else: ?>
      <div class="mp-panel-title"><?= e(($sub['name'] ?? '') !== '' ? (string)$sub['name'] : ('#' . $auid)) ?> <span class="tag <?= e($cls) ?>"><?= e($lbl) ?></span></div>
      <div class="mp-panel-sub muted small">
        script: <?= e($scr !== null ? (string)($scr['name'] ?? '') : ('#' . (int)($sub['script_id'] ?? 0) . ' (missing)')) ?> <span class="tag <?= e($scls) ?>"><?= e('script: ' . $slbl) ?></span>
        · <?= e($trig) ?> · <?= e($fmtScope($sub)) ?> · cooldown <?= (int)($sub['cooldown_min'] ?? 0) ?> min · max/day <?= (int)($sub['max_per_day'] ?? 0) ?> · currently <?= !empty($sub['is_enabled']) ? 'On' : 'Off' ?>
        <?php if ($validV2): ?>
          · <b>Outcome-verified v2</b>
          · verify <?= (int)$v2Policy['verification_timeout_min'] ?> min
          · circuit <?= (int)$v2Policy['circuit_failure_limit'] ?>/<?= (int)$v2Policy['circuit_window_min'] ?> min
          · tenant max <?= (int)$v2Policy['tenant_hourly_cap'] ?>/hour
          · must be online within <?= (int)$v2Policy['eligible_seen_within_min'] ?> min
        <?php elseif ($v2Policy !== null): ?>
          · <b>V2 blocked: the saved script, trigger, or safety profile no longer matches the approved catalog entry</b>
        <?php else: ?> · legacy trigger; alert recovery is not tracked<?php endif; ?>
        <?php if (!empty($sub['is_enabled']) && $eff !== MP_APPROVAL_APPROVED): ?> · <b>On but blocked by approval</b> (<?= e((string)$ctx['subject_state'] !== MP_APPROVAL_APPROVED ? 'this automatic fix is not approved' : 'the referenced script is not approved') ?> — the dispatcher will not run it)<?php endif; ?>
      </div>
      <?= $decisionUi($ctx, $token, $focus === ('automation-' . $auid)) ?>
      <?php endif; ?>
    </div>
  <?php endforeach; endif; ?>
</section>
<?php layout_footer();
