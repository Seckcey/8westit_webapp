<?php
/**
 * JSON: Westy chat (session-authed, CSRF-checked). POST only.
 *   message  — the user's question (<= 2000 chars)
 *   history  — optional JSON array of recent {q,a} pairs (<= 6, each side <= 500 chars) for context
 *
 * Westy ADVISES, it never ACTS (founder directive 2026-07-29): this endpoint's only effect is one
 * provider call plus one bounded audit row — it cannot click, approve, schedule, run, or change
 * anything. The provider keys live only in the server config and are never sent to the browser.
 *
 * Access + cost discipline mirrors assistant_action.php: internal roles only; ai_enabled required;
 * the Assistant's version-bound approval gate runs BEFORE validation/rate-limit so an unapproved
 * assistant configuration never invokes a provider; chat exchanges count toward the same per-user
 * sliding-window budget as generate/analyze; the audit row records lengths only — never the message
 * body (usage is visible without storing content).
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';    // current_user()/csrf_check() live here (api/ is TWO levels below portal/)
require_once __DIR__ . '/../../lib/ai.php';
require_once __DIR__ . '/../../lib/westy.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
csrf_check();

$uid  = (int)$user['id'];
$role = (string)($user['role'] ?? '');

// Internal-only: deny anything that isn't a known internal role (future client/customer roles get 403).
if (!in_array($role, ['admin', 'tech'], true)) json_err('Your account cannot use Westy.', 403);
if (!ai_enabled()) json_err('Westy is not set up on this Milepost installation.', 503);

// The approval gate runs BEFORE validation/rate-limit/audit: an unapproved assistant must never invoke
// the provider, consume budget, or write an assistant_chat audit row.
$gate = ai_assistant_gate((string)(ai_assistant_approval_state()['state'] ?? ''));
if (empty($gate['ok'])) json_err((string)$gate['error'], 403);

$msg = trim((string)($_POST['message'] ?? ''));
if ($msg === '') json_err('Say something first.', 400);
if (mb_strlen($msg) > 2000) json_err('Keep it under 2000 characters.', 400);

// Optional short-term memory: the last few exchanges, sent by the client each time (session-only —
// nothing is stored server-side). Hard-bounded so history can never become a payload.
$hist = [];
$rawH = (string)($_POST['history'] ?? '');
if ($rawH !== '') {
    $dec = json_decode($rawH, true);
    if (is_array($dec)) {
        foreach (array_slice($dec, -6) as $h) {
            if (!is_array($h)) continue;
            $q = mb_substr(trim((string)($h['q'] ?? '')), 0, 500);
            $a = mb_substr(trim((string)($h['a'] ?? '')), 0, 500);
            if ($q !== '' && $a !== '') $hist[] = ['q' => $q, 'a' => $a];
        }
    }
}

// Rate limit: chat exchanges share the generate/analyze per-user budget (audit_log sliding window).
$c      = ai_config();
$limit  = (int)($c['rate_limit'] ?? 20);
$window = max(1, (int)($c['rate_window_min'] ?? 60));
if ($limit > 0) {
    $cutoff = gmdate('Y-m-d H:i:s', time() - $window * 60);
    $st = db()->prepare(
        "SELECT COUNT(*) FROM audit_log
          WHERE user_id = ? AND action IN ('ai_generate','ai_analyze','assistant_chat') AND created_at >= ?"
    );
    $st->execute([$uid, $cutoff]);
    if ((int)$st->fetchColumn() >= $limit) {
        json_err('Westy needs a breather — the assistant rate limit is reached. Try again a little later.', 429);
    }
}

// Fold the bounded history into the single user turn (the provider call is stateless).
$userTurn = $msg;
if ($hist) {
    $lines = [];
    foreach ($hist as $h) { $lines[] = 'User: ' . $h['q'] . "\nWesty: " . $h['a']; }
    $userTurn = "Earlier in this chat:\n" . implode("\n", $lines) . "\n\nCurrent question: " . $msg;
}

$r = ai_provider_complete(westy_chat_system_prompt(), $userTurn, westy_chat_schema());
if (empty($r['ok'])) {
    audit($uid, null, 'assistant_chat', 'error: provider call failed');
    json_err('Westy is unavailable right now — try again in a minute.', 502);
}
$reply = trim((string)($r['data']['reply'] ?? ''));
if ($reply === '') {
    audit($uid, null, 'assistant_chat', 'error: empty reply');
    json_err('Westy came back speechless — try rephrasing the question.', 502);
}

// Bounded audit: lengths only, never the message body.
audit($uid, null, 'assistant_chat', 'msg_len=' . mb_strlen($msg) . ' reply_len=' . mb_strlen($reply));
json_out(['ok' => true, 'reply' => $reply]);
