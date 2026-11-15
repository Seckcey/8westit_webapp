<?php
/**
 * Milepost — Phase 4A.5: Script Library Safety Audit (READ-ONLY).
 *
 * A GET-only review surface for an authenticated operator to understand the RISK POSTURE of every saved
 * library script before any future, separately-approved controlled activation. It has no POST handler, no
 * form, no editable input, no save/toggle/delete/activation control, and issues no JavaScript network
 * request. It gathers script metadata + bodies through the existing read functions and hands them to the
 * PURE script_safety_snapshot() (lib/script_audit.php), which owns the safe schema and NEVER emits a body,
 * command, or secret. It changes nothing, runs nothing, and approves nothing.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/scripts.php';
require_once __DIR__ . '/../lib/automation.php';
require_once __DIR__ . '/../lib/script_audit.php';

// Same authentication + authorization boundary as the Automatic Fixes page — no broadening, no new role.
enforce_https();
$user = require_login();

// This is a READ-ONLY surface. AFTER authenticating, reject every non-GET method BEFORE gathering any data —
// no list/read/snapshot call happens on a rejected method. (A missing REQUEST_METHOD in a CLI fixture behaves
// as GET.) This is not a POST branch: it adds no form, no token, and no save/toggle/mutation.
if (!mp_script_audit_method_allowed($_SERVER['REQUEST_METHOD'] ?? null)) {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    echo "405 Method Not Allowed — this is a read-only page. Use GET.\n";
    exit;
}

// Gather via the existing read functions, THEN build the safe snapshot from injected data (DB-free helper).
// Bodies are needed only to derive risk signals; script_get() returns the full row (body included). The body
// never leaves the snapshot — it is read once, classified into fixed signal labels, and discarded.
$full = [];
foreach (scripts_list() as $meta) {
    $row = script_get((int)($meta['id'] ?? 0));
    if ($row !== null) { $full[] = $row; }
}
$snap = script_safety_snapshot($full, schedules_list(), automations_list());
$t = $snap['totals'];

// Presentation maps — deliberately NO green "success" styling for a review result.
$attentionMeta = [
    'high'     => ['High — review first', 'tag-st-acked'],
    'elevated' => ['Elevated', 'tag-st-acked'],
    'baseline' => ['No automated signals', ''],
];
$riskMeta = [
    'high'       => ['High', 'tag-st-acked'],
    'medium'     => ['Medium', ''],
    'low'        => ['Low', ''],
    'undeclared' => ['Undeclared', 'tag-st-acked'],
];

layout_header('Script safety audit', $user);
?>
<link rel="stylesheet" href="assets/css/review-tables.css?v=<?= e(MP_ASSET_VER) ?>-review7">
<?php mp_page_head('Script safety audit', ['crumbs' => [['Scripts and fixes', 'automation.php'], ['Safety checks', 'automation.php?tab=safety']]]); ?>
<?= mp_tabs('Scripts and fixes', mp_tab_family('scripts', $user), 'safety') ?>

<section class="mp-panel is-warn" aria-label="Read-only audit notice">
  <div class="mp-panel-title"><?= e('Review only — this page approves nothing and turns nothing on') ?></div>
  <div class="mp-panel-sub"><?= e('This page is informational and read-only. It reads each script only to derive risk signals — it never shows a script body, command text, or secret — and it changes nothing, runs nothing, and does not approve or activate any script. Scripts and fixes shows whether scheduled tasks and alert-triggered fixes are switched on. Before one can run on its own, its master switch must be on, the item and the script it runs must both be approved for their current versions on the Automation Approvals page, and the item itself must be turned on. Turning a master switch on remains a separate release decision by the product owners.') ?></div>
  <div class="mp-panel-sub"><?= e('A detected signal is a prompt for human review, not a verdict that a script is unsafe. The absence of signals is not a verdict that a script is safe or approved — every script still requires human review before activation.') ?></div>
</section>

<section class="card">
  <div class="card-head"><h3>Overall audit summary</h3></div>
  <table class="grid mini">
    <tbody>
      <tr><td><b>Review status</b></td><td><span class="tag tag-st-acked"><?= e($snap['status']) ?></span></td></tr>
      <tr><td><b>Ready for production use</b></td><td><span class="tag"><?= $snap['production_ready'] ? 'Yes' : 'No' ?></span> <span class="muted small"><?= e('This page never says yes: it reviews, it does not approve.') ?></span></td></tr>
      <tr><td><b>Saved scripts</b></td><td><?= (int)$t['scripts'] ?></td></tr>
      <tr><td><b>With risk signals</b></td><td><?= (int)$t['with_risk_signals'] ?></td></tr>
      <tr><td><b>AI-generated, not AI-approved</b></td><td><?= (int)$t['ai_unreviewed'] ?></td></tr>
      <tr><td><b>No declared risk level</b></td><td><?= (int)$t['undeclared_risk'] ?></td></tr>
      <tr><td><b>Reachable by an enabled schedule / fix</b></td><td><?= (int)$t['referenced_by_enabled'] ?></td></tr>
      <tr><td><b>High-attention scripts</b></td><td><?= (int)$t['high_attention'] ?></td></tr>
    </tbody>
  </table>
  <p class="muted small"><?= e('“High attention” = a script that carries risk signals, is AI-generated but not AI-approved, or is declared high risk, AND is already reachable by an enabled schedule or alert-triggered fix. It is a review-priority hint, not a safety verdict.') ?></p>
</section>

<section class="card">
  <div class="card-head"><h3>Script library — risk posture</h3></div>
  <p class="muted small"><?= e('Safe metadata and derived risk signals only. No script body, command, environment, or payload is shown here or anywhere on this page. Signals are heuristic and err toward flagging; each is a prompt to review, never a verdict.') ?></p>
  <?php if (!$snap['scripts']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">📄</span><?= e('No saved scripts.') ?></div>
  <?php else: ?>
    <div class="review-table-wrap" tabindex="0" role="region" aria-label="Script library risk posture">
    <table class="grid mini review-table">
      <thead><tr><th class="review-col-name">Name</th><th>Type</th><th>Times&nbsp;run</th><th>Declared&nbsp;risk</th><th>AI</th><th>Reachable</th><th class="review-col-signals">Risk&nbsp;signals</th><th>Attention</th></tr></thead>
      <tbody>
      <?php foreach ($snap['scripts'] as $s):
        [$aLabel, $aClass] = $attentionMeta[$s['attention']] ?? ['Unknown', ''];
        [$rLabel, $rClass] = $riskMeta[$s['declared_risk']] ?? [ucfirst($s['declared_risk']), '']; ?>
        <tr class="has-flags">
          <td class="review-col-name"><b><?= e($s['name']) ?></b> <span class="muted small"><?= e('v' . (int)$s['version']) ?></span></td>
          <td class="muted small"><?= e($s['platform'] !== '' ? $s['platform'] : $s['language']) ?></td>
          <td class="muted small"><?= (int)$s['run_count'] ?></td>
          <td><span class="tag <?= e($rClass) ?>"><?= e($rLabel) ?></span></td>
          <td class="muted small"><?php if ($s['ai_generated']): ?><?= e('AI · ' . $s['ai_review_status']) ?><?php if ($s['ai_unreviewed']): ?> <span class="tag tag-st-acked"><?= e('not approved') ?></span><?php endif; ?><?php else: ?><?= e('hand-authored') ?><?php endif; ?></td>
          <td class="muted small"><?php if ($s['referenced_by_enabled']): ?><span class="tag tag-st-acked"><?= e('enabled') ?></span><?php elseif ($s['referenced']): ?><span class="tag"><?= e('referenced') ?></span><?php else: ?><?= e('not referenced') ?><?php endif; ?></td>
          <td class="review-col-signals"><?php if (!$s['signals']): ?><span class="muted small"><?= e('none detected') ?></span><?php else: ?>
            <?php foreach ($s['signals'] as $sig): ?><div><span class="tag tag-st-acked"><?= e($sig) ?></span></div><?php endforeach; ?>
          <?php endif; ?></td>
          <td><span class="tag <?= e($aClass) ?>"><?= e($aLabel) ?></span></td>
        </tr>
        <tr class="review-flags-row"><td colspan="8">
          <?php if (!$s['findings']): ?><div class="review-flags-none"><?= e('Review flags: None') ?></div><?php endif; ?>
          <?php foreach ($s['findings'] as $f): ?><div><span class="tag tag-st-acked"><?= e('Review') ?></span> <?= e($f) ?></div><?php endforeach; ?>
        </td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>What the risk signals mean</h3></div>
  <p class="muted small"><?= e('Each signal is a category of command pattern the audit looks for. Presence of a signal does not mean a script is malicious — many legitimate repair scripts stop services or delete files. It means the script warrants explicit human review before it is approved or activated.') ?></p>
  <table class="grid mini">
    <thead><tr><th>Signal</th></tr></thead>
    <tbody>
      <?php foreach ($snap['legend'] as $key => $label): ?>
      <tr><td><span class="tag tag-st-acked"><?= e($label) ?></span></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php layout_footer();
