<?php
/**
 * Milepost — Phase 4A.3: Automation Safety Inventory & Review Packet (READ-ONLY).
 *
 * A GET-only review surface for an authenticated operator to understand the CURRENT automation
 * configuration before any future, separately-approved controlled activation. It has no POST handler, no
 * form, no editable input, no save/toggle/delete/activation control, and issues no JavaScript network
 * request. It gathers data through the existing list/read functions and hands it to the PURE
 * automation_review_snapshot() (lib/automation_review.php), which owns the safe schema and the finding rules.
 * It changes nothing, runs nothing, and approves nothing.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/scripts.php';
require_once __DIR__ . '/../lib/automation.php';
require_once __DIR__ . '/../lib/automation_review.php';

// Same authentication + authorization boundary as the Automatic Fixes page — no broadening, no new role.
enforce_https();
$user = require_login();

// M1: this is a READ-ONLY surface. AFTER authenticating, reject every non-GET method BEFORE gathering any
// data — no list/snapshot call and no mutation happens on a rejected method. (A missing REQUEST_METHOD in a
// CLI fixture behaves as GET.) This is not a POST branch: it adds no form, no token, no save/toggle/mutation.
if (!mp_review_method_allowed($_SERVER['REQUEST_METHOD'] ?? null)) {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    echo "405 Method Not Allowed — this is a read-only page. Use GET.\n";
    exit;
}

// Gather via the existing read functions, THEN build the safe snapshot from injected data (DB-free helper).
$snap = automation_review_snapshot(
    ['automation' => cfg('automation'), 'ai' => cfg('ai')],
    scripts_list(),
    schedules_list(),
    automations_list(),
    automation_recent_runs(MP_AUTOMATION_REVIEW_RECENT_LIMIT)
);

// Presentation maps — deliberately NO green "success" styling for a review result.
$gateTag = static function (array $g): array {
    return $g['on'] ? ['On · not yet signed off', 'tag-st-acked'] : ['Off · nothing on it can run', ''];
};
$containMeta = [
    'individually_off'             => ['No · turned off', ''],
    'contained_by_master_switch'   => ['No · master switch is off', 'tag-st-acked'],
    'execution_capable_unverified' => ['Runs if approved', 'tag-st-acked'],
];
$t = $snap['totals'];

layout_header('Automation safety review', $user);
?>
<link rel="stylesheet" href="assets/css/review-tables.css?v=<?= e(MP_ASSET_VER) ?>-review7">
<?php mp_page_head('Automation safety review', ['crumbs' => [['Scripts and fixes', 'automation.php'], ['Safety checks', 'automation.php?tab=safety']]]); ?>
<?= mp_tabs('Scripts and fixes', mp_tab_family('scripts', $user), 'safety') ?>

<section class="mp-panel is-warn" aria-label="Read-only review notice">
  <div class="mp-panel-title"><?= e('Review only — this page approves nothing and turns nothing on') ?></div>
  <div class="mp-panel-sub"><?= e('This page is informational and read-only. It changes nothing, runs nothing, and does not approve any automation. The master switches below show whether scheduled tasks and alert-triggered fixes are switched on. Before one can run on its own, its master switch must be on, the item and the script it runs must both be approved for their current versions on the Automation Approvals page, and the item itself must be turned on. Turning a master switch on remains a separate release decision by the product owners.') ?></div>
  <div class="mp-panel-sub"><?= e('A master switch that shows as on is an operational state — it is not the same as reviewed and approved for production. Historical success below does not mean production approval.') ?></div>
</section>

<section class="card">
  <div class="card-head"><h3>Overall review summary</h3></div>
  <table class="grid mini">
    <tbody>
      <tr><td><b>Review status</b></td><td><span class="tag tag-st-acked"><?= e($snap['status']) ?></span></td></tr>
      <tr><td><b>Ready for production use</b></td><td><span class="tag"><?= $snap['production_ready'] ? 'Yes' : 'No' ?></span> <span class="muted small"><?= e('This page never says yes: it reviews, it does not approve.') ?></span></td></tr>
      <?php foreach (['event' => 'Alert-triggered fixes master switch', 'scheduled' => 'Scheduled tasks master switch', 'ai' => 'Script assistant master switch'] as $gk => $glabel):
        $g = $snap['gates'][$gk]; [$gLabel, $gClass] = $gateTag($g); ?>
      <tr>
        <td><b><?= e($glabel) ?></b></td>
        <td><span class="tag <?= e($gClass) ?>"><?= e($gLabel) ?></span> <span class="muted small"><?= e($g['detail']) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <tr><td><b>Saved scripts</b></td><td><?= (int)$t['scripts'] ?></td></tr>
      <tr><td><b>Scheduled tasks</b></td><td><?= (int)$t['schedules'] ?> total · <?= (int)$t['schedules_on'] ?> On · <?= (int)$t['schedules_off'] ?> Off</td></tr>
      <tr><td><b>Alert-triggered fixes</b></td><td><?= (int)$t['automations'] ?> total · <?= (int)$t['automations_on'] ?> On · <?= (int)$t['automations_off'] ?> Off</td></tr>
      <tr><td><b>Recent automatic runs shown</b></td><td><?= (int)$t['recent_runs'] ?> <span class="muted small"><?= e('(bounded to the most recent ' . MP_AUTOMATION_REVIEW_RECENT_LIMIT . ')') ?></span></td></tr>
    </tbody>
  </table>
  <p class="muted small"><?= e('A switch that is On is described as “On, not yet signed off” — never approved, healthy, safe, or ready. A switch that is Off stops everything that depends on it: nothing on it can run, and nothing on it can be turned on.') ?></p>
  <?php if (($user['role'] ?? '') === 'admin'): ?>
  <details class="mp-adv">
    <summary>Technical details: server setting names</summary>
    <ul class="muted small">
      <?php foreach (['event' => 'Alert-triggered fixes master switch', 'scheduled' => 'Scheduled tasks master switch', 'ai' => 'Script assistant master switch'] as $gk => $glabel): ?>
      <li><?= e($glabel) ?>: <code><?= e($snap['gates'][$gk]['key']) ?></code></li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Saved scripts</h3></div>
  <p class="muted small"><?= e('Safe metadata only — no script body, command text, environment, or payload is shown here or anywhere on this page. “Referenced” means a schedule or alert-triggered fix currently points at the script.') ?></p>
  <?php if (!$snap['scripts']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">📄</span><?= e('No saved scripts.') ?></div>
  <?php else: ?>
    <table class="grid mini">
      <thead><tr><th>Name</th><th>Type</th><th>Version</th><th>Description</th><th>Times&nbsp;run</th><th>Updated</th><th>Reference</th></tr></thead>
      <tbody>
      <?php foreach ($snap['scripts'] as $s): ?>
        <tr>
          <td><b><?= e($s['name']) ?></b></td>
          <td class="muted small"><?= e($s['language']) ?></td>
          <td class="muted small">v<?= (int)$s['version'] ?></td>
          <td class="muted small"><?= e($s['description']) ?></td>
          <td class="muted small"><?= (int)$s['run_count'] ?></td>
          <td class="muted small"><?= $s['updated_at'] !== '' ? e(time_ago($s['updated_at'])) : '—' ?></td>
          <td><?php if ($s['referenced']): ?><span class="tag"><?= e('Referenced') ?></span><?php else: ?><span class="tag tag-st-acked"><?= e('Not referenced — review before use') ?></span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Scheduled tasks — review matrix</h3></div>
  <?php if (!$snap['schedules']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">⏰</span><?= e('No scheduled tasks.') ?></div>
  <?php else: ?>
    <div class="review-table-wrap" tabindex="0" role="region" aria-label="Scheduled tasks review matrix">
    <table class="grid mini review-table">
      <thead><tr><th class="review-col-name">Name</th><th class="review-col-text">Script</th><th class="review-col-text">Applies&nbsp;to</th><th>Cadence</th><th>Last&nbsp;run</th><th>Switch</th><th>Can it run?</th></tr></thead>
      <tbody>
      <?php foreach ($snap['schedules'] as $sc):
        [$cLabel, $cClass] = $containMeta[$sc['containment']] ?? ['Unknown', '']; ?>
        <tr class="has-flags">
          <td class="review-col-name"><b><?= e($sc['name']) ?></b></td>
          <td class="muted small review-col-text"><?= $sc['script_missing'] ? e('(missing)') : e($sc['script_name']) ?></td>
          <td class="muted small review-col-text"><?= e($sc['scope_display']) ?></td>
          <td class="muted small"><?= e($sc['cadence']) ?></td>
          <td class="muted small"><?= $sc['last_run'] !== '' ? e(time_ago($sc['last_run'])) : 'never' ?></td>
          <td><span class="tag"><?= $sc['enabled'] ? 'On' : 'Off' ?></span></td>
          <td class="review-col-state"><span class="tag <?= e($cClass) ?>"><?= e($cLabel) ?></span></td>
        </tr>
        <tr class="review-flags-row"><td colspan="7">
          <?php if (!$sc['findings']): ?><div class="review-flags-none"><?= e('Review flags: None') ?></div><?php endif; ?>
          <?php foreach ($sc['findings'] as $f): ?><div><span class="tag tag-st-acked"><?= e('Review') ?></span> <?= e($f) ?></div><?php endforeach; ?>
        </td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="muted small"><?= e('“Switch” is the task’s own on/off setting. “Can it run?” answers for each task. “No · turned off”: the task itself is off. “No · master switch is off”: the task is on, but the Scheduled tasks master switch is off. “Runs if approved”: the task and the master switch are on, so it runs whenever the task and the script it runs are both approved for their current versions. This page does not read approvals; the Automation Approvals page shows them.') ?></p>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Alert-triggered fixes — review matrix</h3></div>
  <?php if (!$snap['automations']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🩹</span><?= e('No alert-triggered fixes.') ?></div>
  <?php else: ?>
    <div class="review-table-wrap" tabindex="0" role="region" aria-label="Alert-triggered fixes review matrix">
    <table class="grid mini review-table">
      <thead><tr><th class="review-col-name">Name</th><th class="review-col-text">When</th><th>Severity</th><th class="review-col-text">Script</th><th class="review-col-text">Applies&nbsp;to</th><th>Cooldown</th><th>Max/day</th><th>Switch</th><th>Can it run?</th></tr></thead>
      <tbody>
      <?php foreach ($snap['automations'] as $au):
        [$cLabel, $cClass] = $containMeta[$au['containment']] ?? ['Unknown', '']; ?>
        <tr class="has-flags">
          <td class="review-col-name"><b><?= e($au['name']) ?></b></td>
          <td class="muted small review-col-text"><?= $au['match_any'] ? e('any alert name') : e('contains “' . $au['match_rule'] . '”') ?></td>
          <td class="muted small"><?= e($au['severity']) ?></td>
          <td class="muted small review-col-text"><?= $au['script_missing'] ? e('(missing)') : e($au['script_name']) ?></td>
          <td class="muted small review-col-text"><?= e($au['scope_display']) ?></td>
          <td class="muted small"><?= (int)$au['cooldown_min'] ?> min</td>
          <td class="muted small"><?= (int)$au['max_per_day'] === 0 ? e('none') : (int)$au['max_per_day'] ?></td>
          <td><span class="tag"><?= $au['enabled'] ? 'On' : 'Off' ?></span></td>
          <td class="review-col-state"><span class="tag <?= e($cClass) ?>"><?= e($cLabel) ?></span></td>
        </tr>
        <tr class="review-flags-row"><td colspan="9">
          <?php if (!$au['findings']): ?><div class="review-flags-none"><?= e('Review flags: None') ?></div><?php endif; ?>
          <?php foreach ($au['findings'] as $f): ?><div><span class="tag tag-st-acked"><?= e('Review') ?></span> <?= e($f) ?></div><?php endforeach; ?>
        </td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="muted small"><?= e('A flagged condition (global scope, any alert name, any severity, zero cooldown, no daily cap, or a missing script) is not automatically unsafe — it Requires explicit review before any activation.') ?></p>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Recent automatic runs (history)</h3></div>
  <p class="muted small"><?= e('Historical evidence only, bounded to the most recent runs. No script body, command payload, alert payload, output, IP address, or secret is shown. Past success does not mean production approval.') ?></p>
  <?php if (!$snap['recent']): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🕒</span><?= e('No recent automatic runs.') ?></div>
  <?php else: ?>
    <table class="grid mini">
      <thead><tr><th>When</th><th>Alert-triggered&nbsp;fix</th><th>Computer</th><th>Triggering&nbsp;rule</th><th>Severity</th><th>Job</th><th>Result</th></tr></thead>
      <tbody>
      <?php foreach ($snap['recent'] as $r): ?>
        <tr>
          <td class="muted small"><?= $r['at'] !== '' ? e(time_ago($r['at'])) : '—' ?></td>
          <td class="muted small"><?= e($r['automation_name']) ?></td>
          <td class="muted small"><?= e($r['device']) ?></td>
          <td class="muted small"><?= e($r['rule_key']) ?></td>
          <td class="muted small"><?= e($r['severity']) ?></td>
          <td class="muted small"><?= $r['job_id'] === null ? '—' : ('#' . (int)$r['job_id']) ?></td>
          <td class="muted small"><?= e($r['job_status']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>
<?php layout_footer();
