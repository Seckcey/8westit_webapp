<?php
/**
 * JSON: Automation Assistant actions (session-authed, CSRF-checked). POST only.
 *   action=generate   goal, platform, context?, constraints?                 (internal users)
 *   action=analyze    script, platform?                                       (internal users)
 *   action=save       source(generated|analyzed), name, description?,
 *                     language, platform, body, risk_level?                   (ADMIN only)
 *
 * ACCESS MODEL:
 *   - Admins: generate, analyze, save to the script library.
 *   - Internal technicians (non-admin logged-in): generate + analyze only.
 *   - Client/customer users (a FUTURE role): no access.
 * The role system today is admin vs. tech, so any known non-admin role is treated as an internal
 * technician; anything NOT a known internal role is denied — see $internalRoles, so future
 * client/customer roles are denied without further code changes.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';    // current_user()/csrf_check() live here (ai.php alone doesn't pull them in)
require_once __DIR__ . '/../lib/ai.php';
require_once __DIR__ . '/../lib/scripts.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
csrf_check();

$uid     = (int)$user['id'];
$role    = (string)($user['role'] ?? '');
$isAdmin = $role === 'admin';

// Internal-only: deny anything that isn't a known internal role (future client/customer roles get 403).
$internalRoles = ['admin', 'tech'];
if (!in_array($role, $internalRoles, true)) json_err('Your account cannot use the Automation Assistant.', 403);

if (!ai_enabled()) json_err('The Automation Assistant is not set up on this Milepost installation.', 503);

// Phase 4A.8: the assistant's activation is bound to the version-bound approval gate. Generate/analyze —
// the actions that actually invoke the AI provider — are refused unless the assistant's EXACT current
// configuration (provider/model/system-prompt/script-types) is approved for its current fingerprint on the
// Automation Approvals page. Unreachable/absent approval storage, unreviewed, rejected, and stale all fail
// closed. The admin 'save' action below stores already-produced text and never invokes AI, so it is not an
// assistant activation (saved AI scripts stay separately approval-bound downstream).
$assistantGate = ai_assistant_gate((string)(ai_assistant_approval_state()['state'] ?? ''));

$action = (string)($_POST['action'] ?? '');

if ($action === 'generate' || $action === 'analyze') {
    // The approval gate runs BEFORE validation/rate-limit/audit: an unapproved assistant must never invoke
    // the provider, consume budget, or write an ai_generate/ai_analyze audit row.
    if (empty($assistantGate['ok'])) json_err((string)$assistantGate['error'], 403);
    // Build the request, then VALIDATE first (400) — a malformed request must NOT consume the user's
    // rate-limit budget or write an audit row (that's the reserve-then-act ledger). Only after it validates
    // do we run the abuse gate and reserve.
    // Provider/model/effort selection (Claude|ChatGPT|Grok → model → effort). Validated + defaulted
    // server-side by ai_resolve_selection(); an unknown/absent value simply falls back. Keys never
    // come from the browser — only the CHOICE of a configured provider does.
    $selIn = [
        'provider' => (string)($_POST['provider'] ?? ''),
        'model'    => (string)($_POST['model'] ?? ''),
        'effort'   => (string)($_POST['effort'] ?? ''),
    ];
    if ($action === 'generate') {
        $in = $selIn + [
            'goal'        => (string)($_POST['goal'] ?? ''),
            'platform'    => (string)($_POST['platform'] ?? ''),
            'context'     => (string)($_POST['context'] ?? ''),
            'constraints' => (string)($_POST['constraints'] ?? ''),
        ];
        $vErr = ai_generate_error($in);
    } else {
        $in = $selIn + [
            'script'   => (string)($_POST['script'] ?? ''),
            'platform' => (string)($_POST['platform'] ?? ''),
        ];
        $vErr = ai_analyze_error($in);
    }
    if ($vErr !== null) json_err($vErr, 400);   // client validation error — no budget consumed

    // Server-side abuse/cost gate (independent of the frontend).
    if (!ai_rate_ok($uid)) json_err('AI request limit reached. Please try again in a little while.', 429);

    // Reserve-then-act: log the attempt BEFORE the provider call so even a slow/failed call still counts.
    // Record the resolved provider/model (non-secret) so the audit trail shows which model was used.
    $sel = ai_resolve_selection($in);
    $act = $action === 'generate' ? 'ai_generate' : 'ai_analyze';
    audit($uid, null, $act, 'platform=' . (string)($_POST['platform'] ?? '')
        . ' provider=' . $sel['provider'] . ' model=' . $sel['model']
        . ($sel['effort'] !== '' ? ' effort=' . $sel['effort'] : ''));
    $r = $action === 'generate' ? ai_generate($in) : ai_analyze($in);

    if (!empty($r['ok']))         json_out(['ok' => true, 'review' => $r['data']]);
    if (!empty($r['refusal']))    json_out(['ok' => false, 'refusal' => true, 'error' => (string)$r['error']], 200);
    if (!empty($r['validation'])) json_err((string)$r['error'], 400);          // defensive (pre-validated above)
    json_err((string)($r['error'] ?? 'AI request failed.'), 502);              // real provider/network/API failure
}

if ($action === 'save') {
    if (!$isAdmin) json_err('Only admins can save to the script library.', 403);
    $source   = ((string)($_POST['source'] ?? '')) === 'analyzed' ? 'analyzed' : 'generated';
    $name     = (string)($_POST['name'] ?? '');
    $desc     = (string)($_POST['description'] ?? '');
    $language = (string)($_POST['language'] ?? 'powershell');            // runnable execution type
    if (!in_array($language, ['powershell', 'cmd'], true)) $language = 'powershell';
    $platform = (string)($_POST['platform'] ?? $language);               // true type (may be non-runnable)
    $body     = (string)($_POST['body'] ?? '');
    $risk     = (string)($_POST['risk_level'] ?? '');

    $meta = ai_save_meta($source, $platform, $risk !== '' ? $risk : null);
    $res  = script_save(0, $name, $desc, $language, $body, $uid, $meta);   // create only — never overwrites (unique name)
    if (!empty($res['ok'])) {
        audit($uid, null, 'ai_script_save', 'script#' . $res['id'] . ' ' . $source . ' ' . $platform);
        json_out(['ok' => true, 'id' => $res['id']]);
    }
    json_err((string)($res['error'] ?? 'Save failed.'), 400);
}

json_err('Unknown action', 400);
