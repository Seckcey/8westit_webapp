<?php
/**
 * Milepost — Phase 4A.6: Automation Review Closeout (READ-ONLY).
 *
 * A GET-only surface with two review sections for an authenticated operator, closing out the last two
 * Phase 4A audit_pending surfaces:
 *   1. Self-healing playbooks — every built-in playbook, its classified actions + operational impact, and
 *      whether it is in the library / referenced by an enabled schedule or alert-triggered fix.
 *   2. Automation activity — recent runs verified strictly from real job evidence (dispatched / successful /
 *      failed / pending / missing / no-job), with an honest empty state and no invented success.
 *
 * It has no POST handler, no form, no editable input, no save/toggle/delete/activation control, and issues
 * no JavaScript network request. It gathers via the existing read functions and hands the data to the PURE
 * snapshots in lib/automation_closeout.php. It changes nothing, runs nothing, and approves nothing.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/scripts.php';
require_once __DIR__ . '/../lib/automation.php';
require_once __DIR__ . '/../lib/automation_closeout.php';

// Same authentication + authorization boundary as the Automatic Fixes page — no broadening, no new role.
enforce_https();
$user = require_login();

// READ-ONLY: after authenticating, reject every non-GET method BEFORE gathering any data.
if (!mp_closeout_method_allowed($_SERVER['REQUEST_METHOD'] ?? null)) {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    echo "405 Method Not Allowed — this is a read-only page. Use GET.\n";
    exit;
}

// Gather via the existing read functions, THEN build the safe snapshots from injected data (DB-free helpers).
$playbookSnap = playbook_review_snapshot(
    automation_playbook_templates(),
    scripts_list(),
    schedules_list(),
    automations_list()
);
$activitySnap = activity_history_snapshot(automation_recent_runs(MP_AUTOMATION_CLOSEOUT_RECENT_LIMIT));

$impactMeta = [
    'high'     => ['High impact', 'tag-st-acked'],
    'moderate' => ['Moderate impact', 'tag-st-acked'],
    'low'      => ['Low impact', ''],
];
$evidenceMeta = [
    'successful' => ['Succeeded', ''],
    'failed'     => ['Failed', 'tag-st-acked'],
    'pending'    => ['Pending', 'tag-st-acked'],
    'missing'    => ['Evidence missing', 'tag-st-acked'],
    'no_job'     => ['No job recorded', 'tag-st-acked'],
    'unknown'    => ['Unrecognized status', 'tag-st-acked'],
];
$pt = $playbookSnap['totals'];
$at = $activitySnap['totals'];

layout_header('Automation review closeout', $user);
?>
<link rel="stylesheet" href="assets/css/review-tables.css?v=<?= e(MP_ASSET_VER) ?>-review7">
<?php mp_page_head('Automation review closeout', ['crumbs' => [['Scripts and fixes', 'automation.php'], ['Safety checks', 'automation.php?tab=safety']]]); ?>
<?= mp_tabs('Scripts and fixes', mp_tab_family('scripts', $user), 'safety') ?>

<section class="mp-panel is-warn" aria-label="Read-only closeout notice">
  <div class="mp-panel-title"><?= e('Review only — this page approves nothing and turns nothing on') ?></div>
  <div class="mp-panel-sub"><?= e('This page is informational and read-only. It changes nothing, runs nothing, wires no playbook to run on its own, and does not approve or activate any automation. Scripts and fixes shows whether scheduled tasks and alert-triggered fixes are switched on. Before one can run on its own, its master switch must be on, the item and the script it runs must both be approved for their current versions on the Automation Approvals page, and the item itself must be turned on. Turning a master switch on remains a separate release decision by the product owners.') ?></div>
  <div class="mp-panel-sub"><?= e('Automation activity below is verified from real job evidence: success is shown only for a job whose status is exactly “done”. A missing or absent job is never counted as a success.') ?></div>
</section>

<!-- ── Section 1: Self-healing playbook review ─────────────────────────────────────────────────────── -->
<section class="card">
  <div class="card-head"><h3>Self-healing playbooks — review</h3></div>
  <p class="muted small"><?= e('Every built-in playbook, with its actions classified using the same risk signals as the Script safety audit and a coarse operational-impact estimate. “In library” means the playbook has been saved as a script; “referenced by” lists any schedule or alert-triggered fix that points at that saved script. No script body is shown.') ?></p>
  <table class="grid mini">
    <tbody>
      <tr><td><b>Built-in playbooks</b></td><td><?= (int)$pt['playbooks'] ?></td></tr>
      <tr><td><b>With risk signals</b></td><td><?= (int)$pt['with_signals'] ?></td></tr>
      <tr><td><b>Saved to the library</b></td><td><?= (int)$pt['in_library'] ?></td></tr>
      <tr><td><b>Reachable by an enabled schedule / fix</b></td><td><?= (int)$pt['reachable_enabled'] ?></td></tr>
    </tbody>
  </table>
  <?php if (!$playbookSnap['playbooks']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🩹</span><?= e('No built-in playbooks.') ?></div>
  <?php else: ?>
    <div class="review-table-wrap" tabindex="0" role="region" aria-label="Self-healing playbooks review">
    <table class="grid mini review-table">
      <thead><tr><th class="review-col-name">Playbook</th><th>Type</th><th class="review-col-text">What&nbsp;it&nbsp;does</th><th class="review-col-signals">Actions&nbsp;(signals)</th><th>Impact</th><th>In&nbsp;library</th><th class="review-col-text">Referenced&nbsp;by</th></tr></thead>
      <tbody>
      <?php foreach ($playbookSnap['playbooks'] as $p):
        [$iLabel, $iClass] = $impactMeta[$p['impact']] ?? ['Unknown', '']; ?>
        <tr class="has-flags">
          <td class="review-col-name"><b><?= e($p['name']) ?></b></td>
          <td class="muted small"><?= e($p['language']) ?></td>
          <td class="muted small"><?= e($p['description']) ?></td>
          <td><?php if (!$p['signals']): ?><span class="muted small"><?= e('none detected') ?></span><?php else: ?>
            <?php foreach ($p['signals'] as $sig): ?><div><span class="tag tag-st-acked"><?= e($sig) ?></span></div><?php endforeach; ?>
          <?php endif; ?></td>
          <td><span class="tag <?= e($iClass) ?>"><?= e($iLabel) ?></span></td>
          <td class="muted small"><?php if ($p['in_library']): ?><span class="tag"><?= e('saved') ?></span><?php else: ?><?= e('not saved') ?><?php endif; ?></td>
          <td class="muted small"><?php if (!$p['referenced_by']): ?>—<?php else: ?>
            <?php foreach ($p['referenced_by'] as $rf): ?><div><?= e($rf['name']) ?> <span class="muted small"><?= e('(' . $rf['type'] . ($rf['enabled'] ? ', enabled' : ', off') . ')') ?></span></div><?php endforeach; ?>
          <?php endif; ?></td>
        </tr>
        <tr class="review-flags-row"><td colspan="7">
          <?php if (!$p['findings']): ?><div class="review-flags-none"><?= e('Review flags: None') ?></div><?php endif; ?>
          <?php foreach ($p['findings'] as $f): ?><div><span class="tag tag-st-acked"><?= e('Review') ?></span> <?= e($f) ?></div><?php endforeach; ?>
        </td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</section>

<!-- ── Section 2: Automation activity verification ─────────────────────────────────────────────────── -->
<section class="card">
  <div class="card-head"><h3>Automation activity — verification</h3></div>
  <p class="muted small"><?= e('These counts describe only the returned recent-history window (at most ' . MP_AUTOMATION_CLOSEOUT_RECENT_LIMIT . ' rows) — not all-time totals. Every row is a dispatch record — an automation fired. Its outcome is classified strictly from real job evidence (job status: queued/running/done/error/expired), or flagged when that evidence is missing or absent. No script body, command payload, output, IP, or secret is shown.') ?></p>
  <table class="grid mini">
    <tbody>
      <tr><td><b>Dispatch records shown</b></td><td><?= (int)$at['dispatched'] ?> <span class="muted small"><?= e('(recent window, not all-time)') ?></span></td></tr>
      <tr><td><b>Succeeded</b></td><td><?= (int)$at['successful'] ?> <span class="muted small"><?= e('(job status “done” only)') ?></span></td></tr>
      <tr><td><b>Failed</b></td><td><?= (int)$at['failed'] ?> <span class="muted small"><?= e('(error / expired)') ?></span></td></tr>
      <tr><td><b>Pending</b></td><td><?= (int)$at['pending'] ?> <span class="muted small"><?= e('(queued / running)') ?></span></td></tr>
      <tr><td><b>Evidence missing</b></td><td><?= (int)$at['missing'] ?> <span class="muted small"><?= e('(job id recorded, job row absent)') ?></span></td></tr>
      <tr><td><b>No job recorded</b></td><td><?= (int)$at['no_job'] ?> <span class="muted small"><?= e('(reservation only)') ?></span></td></tr>
      <?php if ((int)$at['unknown'] > 0): ?><tr><td><b>Unrecognized status</b></td><td><?= (int)$at['unknown'] ?></td></tr><?php endif; ?>
    </tbody>
  </table>
  <?php if ($activitySnap['empty']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🕒</span><?= e('No recent activity evidence was returned. This can mean either no recorded automation activity, or that recent history is currently unavailable — the two are indistinguishable here. No success, failure, or all-time dispatch count is inferred.') ?></div>
  <?php else: ?>
    <p class="muted small"><?= e('Showing the most recent ' . MP_AUTOMATION_CLOSEOUT_RECENT_LIMIT . ' runs at most.') ?></p>
    <table class="grid mini">
      <thead><tr><th>When</th><th>Alert-triggered&nbsp;fix</th><th>Computer</th><th>Trigger</th><th>Severity</th><th>Job</th><th>Outcome (from evidence)</th></tr></thead>
      <tbody>
      <?php foreach ($activitySnap['runs'] as $r):
        [$eLabel, $eClass] = $evidenceMeta[$r['evidence_class']] ?? ['Unknown', 'tag-st-acked']; ?>
        <tr>
          <td class="muted small"><?= $r['at'] !== '' ? e(time_ago($r['at'])) : '—' ?></td>
          <td class="muted small"><?= e($r['automation_name']) ?></td>
          <td class="muted small"><?= e($r['device']) ?></td>
          <td class="muted small"><?= e($r['trigger']) ?></td>
          <td class="muted small"><?= e($r['severity']) ?></td>
          <td class="muted small"><?= $r['job_id'] === null ? e('none') : ('#' . (int)$r['job_id'] . ($r['job_status'] !== '' ? ' ' . e($r['job_status']) : '')) ?></td>
          <td><span class="tag <?= e($eClass) ?>"><?= e($eLabel) ?></span> <span class="muted small"><?= e($r['evidence_label']) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>
<?php layout_footer();
