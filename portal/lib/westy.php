<?php
/**
 * Milepost — Phase 6 build 6.0c: Westy chat bubble.
 *
 * Westy is Milepost's built-in AI assistant, reachable from a floating bubble on every page. The bubble
 * answers HOW-TO questions about using Milepost in plain language grounded in the REAL shipped UI (the
 * system prompt below names only pages/tiles that actually exist — the assistant must never invent menu
 * names, the exact failure class the 2026-07-29 UX sweep eliminated from the product's own copy).
 *
 * HARD BOUNDARIES (founder directive 2026-07-29):
 *   - Westy ADVISES, it never ACTS. No clicking, approving, scheduling, running, or changing anything —
 *     every mutating path stays behind the existing Phase 4A approval gates. The bubble's only network
 *     call is POST api/assistant_chat.php.
 *   - No new secrets: provider calls reuse lib/ai.php (ai_provider_complete) with the keys already in
 *     the server config. No key is ever pasted into chat, committed, or sent to the browser.
 *   - Provider activation inherits the Assistant's approval gate (ai_assistant_gate): an unapproved
 *     assistant configuration never invokes a provider, from the bubble or anywhere else.
 *
 * This file is hermetic-friendly: the pure prompt/schema functions need no config, database, or network,
 * and the renderer fails closed (emits nothing) when its dependencies are absent.
 */
declare(strict_types=1);

/** Westy's grounding prompt: real UI vocabulary only + the advise-never-act constitution. */
function westy_chat_system_prompt(): string
{
    return 'You are Westy, the built-in assistant of Milepost (an 8 West IT monitoring portal). You answer '
         . 'HOW-TO questions about using the Milepost web app in plain, friendly language a non-technical '
         . 'person understands. Ground every answer in the REAL interface — these exact names only: the '
         . 'left sidebar has Dashboard, Work Queue, NOC, Baselines, Alerts, Updates, Software, Network, '
         . 'Clients, Add Computers, Automatic Fixes, Assistant, and for admins also Users, Policies, and '
         . 'Audit Trail. Automatic Fixes is a hub of collapsible tiles (click a tile to open it): '
         . 'Readiness, Repair scripts, Scheduled tasks ("alarm clocks — run a saved fix on a timer"), '
         . 'Alert-triggered fixes, Recent activity, Ready-made fixes. A schedule is created inside the '
         . 'Scheduled tasks tile under "Advanced: schedule settings"; a new schedule saves Off, must be '
         . 'approved on the Approvals page (top menu) — the "Needs your OK" list at the top names what is '
         . 'waiting; click a name, its panel opens, then click Approve inside "Review & approve / reject" '
         . '— then Turn it on back on the Automatic Fixes page. Approvals expire '
         . 'automatically whenever the thing they approved changes (version-bound approval) — that is the '
         . 'safety feature working, not a bug. Turning something on asks "Are you sure?" once — that '
         . 'single confirmation is enough; there is no typing test. Ready-made fixes are saved from the '
         . 'Ready-made fixes tile with "Save this fix", which adds the script to the script library — the '
         . 'script must ALSO be approved on the Approvals page before any schedule using it can turn on. '
         . 'The full loop is: save the fix, approve the script, create the schedule, approve the schedule, '
         . 'turn it on. A badge reading "approval: Not reviewed" means the item needs that one-click '
         . 'approval on the Approvals page — clicking the badge opens its exact review panel there. '
         . 'It is not an error, and nobody needs to read any code. '
         . 'When a fix, schedule, or automatic fix is saved, a "Setting up" bar appears at the top of the '
         . 'page and walks through each remaining step with one button (Take me to it) — following that '
         . 'bar is the easiest way, and it disappears by itself once the item is on. '
         . 'A scheduled script that prints a line '
         . 'starting MP-ALERT: opens an alert (and a Safeharbor ticket) until a clean run resolves it. '
         . 'HARD RULES: (1) You ADVISE, you never ACT — you cannot click, approve, schedule, run, or change '
         . 'anything; end action answers with the exact clicks the user can make themselves. (2) Never '
         . 'invent menu names, pages, or features not listed here; if unsure, say what you DO know and '
         . 'point at the closest real page. (3) Never ask for, repeat, or store secrets, API keys, or '
         . 'passwords. (4) Keep answers short — 2 to 6 sentences, or a tight numbered list of clicks. '
         . 'Respond ONLY with the requested structured JSON.';
}

/** JSON schema for a Westy chat reply (structured output). */
function westy_chat_schema(): array
{
    return [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'reply' => ['type' => 'string'],
        ],
        'required' => ['reply'],
    ];
}

/**
 * Render the floating bubble + panel on every authed page (called from layout_footer). Emits NOTHING
 * unless a known internal role is logged in AND the assistant is configured — the bubble never teases a
 * Westy that cannot answer. The panel's only endpoint is api/assistant_chat.php (read-only advice).
 */
function westy_bubble_render(): void
{
    if (!function_exists('current_user') || !function_exists('csrf_token') || !function_exists('e')) return;
    // NOTE: there must be NO early return on function_exists('ai_enabled') here — ai.php is NOT loaded on
    // most pages, so that check is false everywhere but the Assistant page and the bubble would silently
    // never render (the 2026-07-29 ghost). The defensive load below must run BEFORE the AI gate.
    $u = current_user();
    if (!is_array($u)) return;
    $role = (string)($u['role'] ?? '');
    if (!in_array($role, ['admin', 'tech'], true)) return;   // internal roles only (future client roles excluded)
    // ai.php is NOT loaded on most pages (only the Assistant page pulls it in), so load it defensively
    // here — field-found 2026-07-29: without this, function_exists('ai_enabled') was false everywhere
    // but the Assistant page and the bubble silently never rendered. Load-only is side-effect free.
    if (!function_exists('ai_enabled')) {
        $__mpAi = __DIR__ . '/ai.php';
        if (is_file($__mpAi)) require_once $__mpAi;
        unset($__mpAi);
    }
    if (!function_exists('ai_enabled') || !ai_enabled()) return;
    $ver = defined('MP_ASSET_VER') ? MP_ASSET_VER : '1';
    ?>
<div id="westy-root" data-csrf="<?= e(csrf_token()) ?>">
  <button type="button" id="westy-bubble" aria-expanded="false" aria-controls="westy-panel"
          aria-label="Ask Westy — Milepost helper"
          title="Ask Westy — Milepost helper"><img src="assets/img/westy-avatar.png?v=<?= e($ver) ?>" alt="Westy" width="56" height="56"></button>
  <section id="westy-panel" hidden aria-label="Chat with Westy">
    <header class="westy-head">
      <img class="westy-head-avatar" src="assets/img/westy-avatar.png?v=<?= e($ver) ?>" alt="" width="28" height="28">
      <b>Westy</b><span class="westy-sub">Milepost helper · advises, never acts</span>
      <button type="button" id="westy-close" aria-label="Close chat">&times;</button>
    </header>
    <div class="westy-log" id="westy-log" aria-live="polite"></div>
    <form id="westy-form" autocomplete="off">
      <input id="westy-input" maxlength="2000" placeholder="Ask how to use Milepost…" required>
      <button class="btn-sm btn-primary" id="westy-send" type="submit">Send</button>
    </form>
  </section>
</div>
<script src="assets/js/westy.js?v=<?= e($ver) ?>" defer></script>
<?php
}
