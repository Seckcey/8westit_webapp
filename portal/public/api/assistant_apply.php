<?php
/**
 * JSON: apply a Westy-drafted proposal (Phase 6.2b policy docs; Phase 6.2c schedules, automatic
 * fixes, and alert rules) — ADMIN-ONLY, POST + CSRF.
 *
 * The human's approval click is the ONLY thing that persists anything Westy drafts (founder directive
 * 2026-07-30: Westy writes the machine documents; humans approve). This endpoint NEVER trusts the
 * proposal as received: it re-runs the full normalizer (shape → the strict per-kind gate → scope and
 * script existence re-checked against the DB), then calls the SAME shared writers the owning pages
 * use (policy_admin_create / policy_admin_assign for policies; schedule_save for schedules). One
 * behavior, two front doors.
 *
 * mode=draft    — policies: save with NO assignments (nothing changes on any device).
 *                 schedules: identical to activate — a schedule save NEVER activates (Phase 4A.2);
 *                 the row is born OFF and only a human's gated toggle can turn it on.
 * mode=activate — policies: save + assign (enabled, priority 100) in one go; a 'global' scope
 *                 additionally requires the explicit confirm_global flag (fleet-wide changes get
 *                 fleet-wide honesty). schedules: same as draft; a global scope still requires
 *                 confirm_global.
 *
 * No provider is invoked here and no Assistant approval gate applies: the human's click plus the
 * strict validator IS the approval. Every save is audited with via=westy.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';    // api/ is TWO levels below portal/
require_once __DIR__ . '/../../lib/westy.php';
require_once __DIR__ . '/../../lib/policy_admin.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
csrf_check();

// Policy authoring is admin-only (mirrors policies.php's require_admin): the bubble may show a
// draft to a tech, but only an admin's click can save it.
if ((string)($user['role'] ?? '') !== 'admin') json_err('Only an admin can save a Westy draft.', 403);
$uid = (int)$user['id'];

$mode = (string)($_POST['mode'] ?? '');
if (!in_array($mode, ['draft', 'activate'], true)) json_err('Unknown save mode.', 400);

// Second independent validation pass — the proposal is untrusted input here, exactly as if it had
// been typed into the Policies page by hand.
$raw  = json_decode((string)($_POST['proposal'] ?? ''), true);
$norm = westy_proposal_normalize($raw);
if (empty($norm['ok'])) json_err((string)($norm['error'] ?? 'That proposal was not understandable.'), 422);
if (empty($norm['approvable'])) json_err('Westy could not build that safely: ' . (string)$norm['error'], 422);
$p = $norm['proposal'];

$res = westy_proposal_resolve_scopes($p['scopes']);
if (empty($res['ok'])) json_err((string)$res['error'], 422);

$hasGlobal = false;
foreach ($p['scopes'] as $s) { if (($s['type'] ?? '') === 'global') { $hasGlobal = true; break; } }

// ── kind="schedule" (Phase 6.2c) ────────────────────────────────────────────────────────────────
// Saved through the SAME schedule_save() the Scheduled tasks tile uses. A save NEVER activates
// (Phase 4A.2): the row is born OFF, and enablement stays a human, approval-gated toggle on the
// Automatic Fixes page (the gated enable function is deliberately NEVER reachable from any Westy path).
if (($p['kind'] ?? '') === 'schedule') {
    if (!function_exists('schedule_save')) require_once __DIR__ . '/../../lib/scripts.php';
    $script = westy_proposal_resolve_script((int)$p['schedule']['script_id']);
    if (empty($script['ok'])) json_err((string)$script['error'], 422);
    if ($hasGlobal && (string)($_POST['confirm_global'] ?? '') !== '1') {
        json_err('This affects EVERY device — tick the global confirmation first.', 409);
    }
    $s = $p['schedule'];
    $scope = $p['scopes'][0];
    $r = schedule_save([
        'script_id'    => (int)$s['script_id'],
        'name'         => $p['name'],
        'scope_type'   => (string)$scope['type'],
        'scope_id'     => $scope['id'] === null ? null : (int)$scope['id'],
        'recurrence'   => (string)$s['recurrence'],
        'interval_min' => $s['interval_min'],
        'at_time'      => $s['at_time'],
        'dow'          => $s['dow'],
    ], $uid);
    if (empty($r['ok'])) json_err('The schedule did not save: ' . (string)($r['error'] ?? 'unknown'), 409);
    audit($uid, null, 'schedule_save', 'schedule=' . (int)$r['id'] . ' via=westy');
    $schedLabels = [];
    foreach ($res['scopes'] as $sc) $schedLabels[] = (string)$sc['label'];
    json_out([
        'ok'          => true,
        'schedule_id' => (int)$r['id'],
        'message'     => "Saved '" . $p['name'] . "' — it runs '" . (string)$script['label'] . "' on "
            . implode(', ', $schedLabels) . ". It is saved turned OFF, and nothing ran. To get it going: "
            . "approve it on the Approvals page (top menu), then turn it on in Scripts and fixes → Scheduled tasks.",
    ]);
}

// ── kind="automation" (Phase 6.2c r2) ───────────────────────────────────────────────────────────
// Saved through the SAME automation_save() the Alert-triggered fixes tile uses. A save NEVER
// activates (Phase 4A.2): the row is born OFF, and enablement stays a human, approval-gated toggle
// on the Automatic Fixes page (the gated enable function is deliberately NEVER reachable from any
// Westy path). Prerequisite honesty: missing pieces ride the confirmation message in plain words.
if (($p['kind'] ?? '') === 'automation') {
    if (!function_exists('automation_save')) require_once __DIR__ . '/../../lib/automation.php';
    if (!function_exists('automation_approval_state')) {
        $__ap = __DIR__ . '/../../lib/automation_approval.php';
        if (is_file($__ap)) require_once $__ap;
        unset($__ap);
    }
    $script = westy_proposal_resolve_script((int)$p['automation']['script_id']);
    if (empty($script['ok'])) json_err((string)$script['error'], 422);
    if ($hasGlobal && (string)($_POST['confirm_global'] ?? '') !== '1') {
        json_err('This affects EVERY device — tick the global confirmation first.', 409);
    }
    $a = $p['automation'];
    $scope = $p['scopes'][0];
    $r = automation_save([
        'script_id'      => (int)$a['script_id'],
        'name'           => $p['name'],
        'match_rule'     => (string)$a['match_rule'],
        'match_severity' => (string)$a['match_severity'],
        'scope_type'     => (string)$scope['type'],
        'scope_id'       => $scope['id'] === null ? null : (int)$scope['id'],
        'cooldown_min'   => (int)$a['cooldown_min'],
        'max_per_day'    => (int)$a['max_per_day'],
    ], $uid);
    if (empty($r['ok'])) json_err('The alert-triggered fix did not save: ' . (string)($r['error'] ?? 'unknown'), 409);
    audit($uid, null, 'automation_save', 'automation=' . (int)$r['id'] . ' via=westy');
    $autoLabels = [];
    foreach ($res['scopes'] as $sc) $autoLabels[] = (string)$sc['label'];
    $pre  = westy_proposal_fix_prereqs((int)$a['script_id']);
    $next = " It is saved turned OFF, and nothing ran. To get it going: approve it on the Approvals page"
          . " (top menu), then turn it on in Scripts and fixes → Alert-triggered fixes.";
    if (!empty($pre['missing'])) {
        $next .= " Before it can run: " . implode(' ', array_map(static function ($m) { return (string)$m; }, $pre['missing']));
    }
    json_out([
        'ok'           => true,
        'automation_id' => (int)$r['id'],
        'ready'        => !empty($pre['ok']),
        'missing'      => $pre['missing'],
        'message'      => "Saved '" . $p['name'] . "' — when an alert matching '" . (string)$a['match_rule']
            . "' fires on " . implode(', ', $autoLabels) . ", it runs '" . (string)$script['label']
            . "' (at most " . (int)$a['max_per_day'] . "×/day, " . (int)$a['cooldown_min'] . "-minute cooldown)."
            . $next,
    ]);
}

// ── kind="alert_rule" (Phase 6.2c r3) ───────────────────────────────────────────────────────────
// Saved through the SAME alert_rule_save() the Alerts page's rule_save uses — a thresholds-only
// policy-doc carrier, so operational keys can never be smuggled. An alert rule EXECUTES NOTHING:
// it only alerts, never repairs — no born-OFF doctrine here because nothing runs; the on/off
// toggle stays on the Alerts page, exactly as a hand-saved rule.
if (($p['kind'] ?? '') === 'alert_rule') {
    if (!function_exists('alert_rule_save')) require_once __DIR__ . '/../../lib/alerts.php';
    if ($hasGlobal && (string)($_POST['confirm_global'] ?? '') !== '1') {
        json_err('This affects EVERY device — tick the global confirmation first.', 409);
    }
    $scope = $p['scopes'][0];
    $r = alert_rule_save([
        'name'       => $p['name'],
        'scope_type' => (string)$scope['type'],
        'scope_id'   => $scope['id'] === null ? null : (int)$scope['id'],
        'thresholds' => $p['thresholds'],
    ], $uid);
    if (empty($r['ok'])) json_err('The alert rule did not save: ' . (string)($r['error'] ?? 'unknown'), 409);
    audit($uid, null, 'alert_rule_save', 'policy=' . (int)$r['policy_id'] . ' via=westy');
    $ruleLabels = [];
    foreach ($res['scopes'] as $sc) $ruleLabels[] = (string)$sc['label'];
    json_out([
        'ok'        => true,
        'policy_id' => (int)$r['policy_id'],
        'message'   => "Saved '" . $p['name'] . "' on " . implode(', ', $ruleLabels)
            . " — it only alerts, it never repairs anything. It starts watching now; you can turn it "
            . "off or tune it anytime on the Alerts page under Alert rules.",
    ]);
}

if ($mode === 'activate' && $hasGlobal && (string)($_POST['confirm_global'] ?? '') !== '1') {
    json_err('This affects EVERY device — tick the global confirmation first.', 409);
}

$pid = policy_admin_create($p['name'], $p['description'], $p['doc'], $uid);
audit($uid, null, 'policy_save', 'policy=' . $pid . ' via=westy mode=' . $mode);

if ($mode === 'draft') {
    json_out([
        'ok'        => true,
        'policy_id' => $pid,
        'message'   => "Saved '" . $p['name'] . "' as a draft on the Policies page. It is assigned nowhere, so nothing changed on any device.",
    ]);
}

foreach ($p['scopes'] as $s) {
    $r = policy_admin_assign($pid, (string)$s['type'], $s['id'] === null ? null : (int)$s['id'], 100);
    if (empty($r['ok'])) {
        audit($uid, null, 'policy_assign_add', 'policy=' . $pid . ' via=westy error=' . (string)$r['error']);
        json_err("The policy was saved, but assigning it failed: " . (string)$r['error'], 409);
    }
    audit($uid, null, 'policy_assign_add', 'policy=' . $pid . ' scope=' . (string)$s['type'] . ':' . ($s['id'] === null ? '' : (int)$s['id']) . ' via=westy');
}

$labels = [];
foreach ($res['scopes'] as $s) $labels[] = (string)$s['label'];
json_out([
    'ok'        => true,
    'policy_id' => $pid,
    'message'   => "Done — '" . $p['name'] . "' is live on: " . implode(', ', $labels) . ". Nothing else changed.",
]);
