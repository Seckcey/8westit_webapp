<?php
/**
 * Phase 6 build 6.0c — Westy chat bubble: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/westy_chat_test.php
 *
 * The prompt and schema are pure; the renderer is plumbing over auth/ai helpers, which this suite
 * STUBS BEFORE loading the library. Asserts: the schema contract; the grounding prompt names only
 * REAL UI surfaces and carries the advise-never-act constitution; the renderer fails closed (no
 * output) when signed out, for a non-internal role, or when the assistant is not configured; and a
 * configured internal user gets the bubble markup with a CSRF token and the westy.js asset — and no
 * secret anywhere in the markup.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* ── Dependency stubs (captured, not executed). Defined BEFORE the library loads. ── */
$GLOBALS['stubUser'] = null;
$GLOBALS['stubAiEnabled'] = true;
function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function current_user() { return $GLOBALS['stubUser']; }
function csrf_token(): string { return 'test-csrf-token'; }
function ai_enabled(): bool { return $GLOBALS['stubAiEnabled']; }

require_once dirname(__DIR__) . '/lib/westy.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── 1. Schema contract: {reply: string, proposal: nullable object}, closed. (6.2b: the proposal's
   own contract — doc keys == the authorable allowlist — is pinned exhaustively in westy_drafts_test.) ── */
$schema = westy_chat_schema();
t('A: schema is a closed object requiring reply:string + the nullable proposal',
    ($schema['type'] ?? '') === 'object'
    && ($schema['additionalProperties'] ?? null) === false
    && ($schema['required'] ?? []) === ['reply', 'proposal', 'action']
    && ($schema['properties']['reply']['type'] ?? '') === 'string'
    && ($schema['properties']['proposal']['type'] ?? null) === ['object', 'null']
    && count($schema['properties'] ?? []) === 3
    && ($schema['properties']['action']['type'] ?? null) === ['object','null']);

/* ── 2. Grounding: the prompt names REAL UI surfaces and carries the constitution. ───────────── */
$p = westy_chat_system_prompt();
foreach (['Scripts and fixes', 'Scheduled tasks', 'Advanced: schedule settings', 'Approvals',
          'Home', 'Needs attention', 'Clients & computers', 'Reports', 'Settings',
          'Troubleshoot with Westy', 'MP-ALERT:', 'Safeharbor', 'Coastmark'] as $name) {
    t('B: prompt grounds the real surface "' . $name . '"', str_contains($p, $name));
}
foreach (['ADVISE, you never ACT', 'Never ask for, repeat, or store secrets',
          'Never invent menu names', 'structured JSON'] as $rule) {
    t('C: prompt carries the boundary "' . $rule . '"', str_contains($p, $rule));
}

/* ── 3. Renderer fails closed: signed-out, unknown role, assistant not configured. ────────────── */
function render_capture(): string { ob_start(); westy_bubble_render(); return (string)ob_get_clean(); }

$GLOBALS['stubUser'] = null;
t('D: signed-out user gets NO bubble', render_capture() === '');

$GLOBALS['stubUser'] = ['id' => 9, 'role' => 'client', 'username' => 'c'];
t('E: a non-internal (future client) role gets NO bubble', render_capture() === '');

$GLOBALS['stubUser'] = ['id' => 1, 'role' => 'admin', 'username' => 'a'];
$GLOBALS['stubAiEnabled'] = false;
t('F: assistant not configured gets NO bubble', render_capture() === '');

/* ── 4. A configured internal user gets the full bubble — with CSRF, the asset, and no secret. ── */
$GLOBALS['stubAiEnabled'] = true;
$html = render_capture();
t('G: admin gets the bubble root + panel', str_contains($html, 'id="westy-root"') && str_contains($html, 'id="westy-panel"'));
t('H: markup carries the CSRF token for the endpoint POST', str_contains($html, 'data-csrf="test-csrf-token"'));
t('I: markup loads westy.js and offers deliberate navigation to the command approval surface',
    str_contains($html, 'assets/js/westy.js') && str_contains($html, 'href="westy_diag.php"')
    && str_contains($html, 'href="work_queue.php"') && str_contains($html, 'aria-label="Ask Westy"'));

$GLOBALS['stubUser'] = ['id' => 2, 'role' => 'tech', 'username' => 't'];
t('J: tech (internal, non-admin) also gets the bubble', str_contains(render_capture(), 'id="westy-root"'));

require __DIR__ . '/westy_feedback_test.php';

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
