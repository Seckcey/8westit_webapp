# Phase 6 build 6.0c — Westy chat bubble (spec)

Founder request 2026-07-29: "Can we get a chat bubble for Westy, Milepost's AI assistant?"

> **Current implementation note (2026-08-12):** the original fixed-position bubble described below
> now uses the suite-wide shared Westy v1 browser layout. It is draggable, resizable on desktop,
> remembers its position across navigation, and becomes a safe near-full-screen sheet on mobile.
> Milepost's chat endpoint, provider dispatch, permissions, prompt, audit behavior, and data remain
> local. Release/evidence details: [`SHARED_WESTY_LAYOUT.md`](SHARED_WESTY_LAYOUT.md).

## 1. What it is

A floating chat bubble that starts bottom-right on **every** eligible Milepost page and can be moved.
Click it → a small panel opens:
a conversation with Westy, Milepost's AI assistant, for **questions and how-to help** ("how do I
schedule a script?", "what does 'On but blocked by approval' mean?"). Westy answers in plain,
founder-friendly language grounded in Milepost's ACTUAL UI — the assistant must never invent menu
names (the exact failure class the 2026-07-29 UX sweep eliminated from the product's own copy).

## 2. What it is NOT (hard boundaries)

- **Read-only advice.** Westy explains HOW; it never DOES. No action execution, no approvals, no
  toggles, no SQL. Every mutating path stays behind the existing Phase 4A approval gates.
- **Not a new provider integration.** The build reuses the existing multi-provider layer
  (`lib/ai.php`: `ai_provider_catalog`, `ai_provider_ready`, `ai_resolve_selection`,
  `ai_provider_complete`). OpenAI and Anthropic keys already live in the server config (verified
  2026-07-29); **no secret is ever pasted into chat, committed, or sent to the browser.**
- **Not a replacement for the Assistant page.** `automation_assistant.php` (script writing + AI
  review) is untouched.

## 3. Architecture

- **Endpoint:** `portal/public/api/assistant_chat.php` — POST `{message}` (session-authed, CSRF-checked,
  admin-or-any-authed-user TBD in build; rate-limited via the existing `ai_rate_ok`). Calls
  `ai_provider_complete()` with a small JSON schema `{reply: string, links?: string[]}` so responses
  stay structured. Errors fail soft: a friendly "Westy is unavailable right now" — never a raw
  exception, never a stack trace.
- **System prompt:** a new `ai_chat_system_prompt()` in `lib/ai.php`, seeded from the real page
  inventory (sidebar items, hub tiles, approval flow) so Westy's vocabulary matches the shipped UI.
- **UI:** one shared include (`public/partials/westy_bubble.php`) rendered by the site layout on
  every authed page: bubble button + collapsible panel + `assets/js/westy.js` + a few lines of
  `app.css`. History is **session-only** (no DB table in 6.0c; a later build may persist chats).
- **Audit:** each exchange writes one `audit_log` row (`action='assistant_chat'`, detail bounded —
  message length + provider, never the message body) so usage is visible without storing content.

## 4. Tests and guards

- Hermetic PHP suite `portal/tests/assistant_chat_test.php`: endpoint contract (auth, CSRF, schema
  shape, soft-fail), system-prompt grounding (mentions real UI names; forbidden-invention list),
  rate-limit path, audit row written with bounded detail. Stubs for the provider — no network.
- Repo guard `tests/repo/westy_chat_bubble.test.js`: pins the read-only boundary (no POST action in
  the bubble JS other than the chat endpoint; no secrets; layout include present on the shared
  render path; `assistant_action.php` and approvals untouched).

## 5. Ship plan

Standard: branch → PR → CI → merge → main CI → `deploy-production.yml` dispatch. No migration
(session-only history), no config change (keys already present).

The 2026-08-12 shared-layout release followed that same path with `migration=none`: PR #320,
push-to-main CI `31585538096`, read-only production audit `31585753803`, protected deployment
`31585818642`, accepted production SHA `e72cad03df9656903f3bb7998e8f3d914f7c9685`.
