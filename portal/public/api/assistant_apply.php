<?php
/**
 * JSON: apply a Westy-drafted policy proposal (Phase 6.2b) — ADMIN-ONLY, POST + CSRF.
 *
 * The human's approval click is the ONLY thing that persists anything Westy drafts (founder directive
 * 2026-07-30: Westy writes the machine documents; humans approve). This endpoint NEVER trusts the
 * proposal as received: it re-runs the full normalizer (shape → the strict policy_validate_doc — THE
 * single final gate → scope existence re-checked against the DB), then calls the SAME shared writers
 * the Policies page uses (policy_admin_create / policy_admin_assign). One behavior, two front doors.
 *
 * mode=draft    — save the policy with NO assignments (nothing changes on any device).
 * mode=activate — save + assign (enabled, priority 100) in one go; a 'global' scope additionally
 *                 requires the explicit confirm_global flag (fleet-wide changes get fleet-wide honesty).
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
