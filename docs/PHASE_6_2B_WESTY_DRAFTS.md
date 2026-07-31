# Phase 6.2b — Westy Drafts: Westy writes, humans approve (spec)

Status: **APPROVED + IMPLEMENTED 2026-07-30** — founder directive ("build it right away; integrating
Westy as much as possible is a key feature"). The implementation rides the PR that carries this line.
Builds on `docs/PHASE_6_2_WESTY_CHAT_BUBBLE.md` (the bubble, 6.0c) and the founder directive of 2026-07-30: *"No human, outside of a software developer,
will know what `{"sensor_av_posture": ...}` is. We need Westy to be generating the policies, not a
human. Human can approve but Westy needs to be writing the JSON."*

## 1. What it is

Type a wish in plain English into the Westy bubble — *"watch the print spooler on the front-desk
PCs and page me if it stops"* — and Westy replies with a **plan card**: a plain-words summary of
what it will set up, the exact machine-readable document underneath (collapsed; readable but never
required reading), and three buttons: **Approve & save**, **Save as draft**, **Discard**.

The first draft type is **policy documents** — the exact pain that triggered this spec. The
pattern is built to extend to the other "developer-speak" surfaces later (scheduled tasks,
automatic-fix setup, alert rules) without new doctrine.

**The human never sees raw JSON unless they open the collapsed details. The human always has the
last word. Westy never touches the database.**

## 2. Why (the product principle)

Milepost's power surfaces were built developer-first: policy docs are raw JSON, schedules assume
cron literacy, fix setup assumes you know what a "library script" is. The 2026-07-29/30 UX sweeps
proved the cost: the founder himself called the product "impossible to understand." The principle
this spec installs permanently:

> **Humans describe intent in words. Westy translates intent into machine documents. Humans
> approve. Machines never require humans to speak machine.**

## 3. Hard boundaries (copied from 6.0c, sharpened)

1. **Westy never writes to the DB.** The chat endpoint returns a *proposal*; only the human's
   approval click (CSRF-checked, session-authed, audited) persists anything.
2. **The strict validator is the final gate.** Every proposed policy doc passes
   `policy_validate_doc()` BEFORE it is even shown as approvable. Westy literally cannot invent
   keys, smuggle `thresholds`/`patch_settings`, or exceed bounds — the allowlist refuses, and the
   proposal renders as "Westy couldn't build that safely" with the validator's plain error.
3. **Approval is a separate, explicit, human click.** No auto-approve, no "Westy already turned it
   on." Approving is a real POST to the existing policy writer (`policies.php`'s `policy_save`
   path), carrying a `westy_proposal` audit marker — never a parallel write path.
4. **Grounding, not imagination.** Westy's proposal prompt is seeded from
   `policy_admin_authorable_keys()` + the devices/clients/groups that ACTUALLY exist, so it
   proposes only real keys against real scopes. The 6.0c rule stands: never invent menu names,
   never invent capabilities.
5. **No secrets in chat.** Provider keys stay server-side (6.0c doctrine). The browser only ever
   sees the proposal, never provider traffic.
6. **Scope humility (v1).** Westy may propose *device*, *group*, or *site* scopes. **Global**
   ("Everyone") proposals are allowed but render with an extra red confirm line ("this affects
   EVERY device") — fleet-wide changes get fleet-wide honesty.
7. **Rate limits + audit** exactly as 6.0c: `ai_rate_ok` on proposals; one bounded `audit_log` row
   per proposal and one per approval decision (metadata only, never bodies).

## 4. The v1 flow (policy documents)

1. User types intent in the bubble.
2. `api/assistant_chat.php` calls the provider with a structured schema:
   `{reply: string, proposal?: {kind: "policy_doc", name, description, doc: object, scopes: [{type, id}], human_summary: string}}`.
3. Server-side (never client-side): `doc` is run through `policy_validate_doc()`. On failure the
   proposal is marked **not approvable** and Westy's reply explains why in words ("I tried to use
   a setting Milepost doesn't have — here's the closest thing that exists…").
4. The bubble renders the plan card: `human_summary` prominent; name/description/doc as collapsed
   details; the scope line in words ("Devices: FRANKIE_DESKTOP").
5. **Approve & save** POSTs to a thin new endpoint `api/assistant_apply.php` (CSRF, authed):
   re-validates the doc server-side a second time (never trust the first pass), then calls the
   SAME `policy_save` + `assign_add` internals the Policies page uses — one behavior, two front
   doors. The audit row carries `via=westy`.
6. Westy confirms in words: "Done — 'Spooler watch' is live on FRANKIE_DESKTOP. It will page you
   if Spooler stops for 3+ minutes. Nothing else changed."

## 5. What Westy must explain (anti-"impossible" checklist)

Every plan card answers, in this order, in plain words: **what** it watches/changes, **where** it
applies, **when** it acts (cadence/threshold), **what happens** when it fires (alert? ticket?
nothing?), and **what it will never do** (the boundary). If any answer is missing, the card is not
approvable. This is the checklist the 2026-07-30 tutorial work applied to wizards, applied to
proposals.

## 6. Later draft types (extension points, NOT v1)

- **Scheduled tasks** ("run the disk cleanup every Sunday at 2am") — same plan-card pattern over
  the scheduled-task writer.
- **Automatic fixes** ("if the spooler stops, restart it") — same pattern over the script +
  approval + fix-enable chain, with the existing 8.x approval gates unchanged.
- **Alert rules** ("only page me if disk is under 5%") — same pattern over the Alerts writer.
Each lands as its own build with its own hermetic suite; the doctrine (§3) is inherited, not
re-invented.

## 7. Dependency: Westy must be answering (RESOLVED 2026-07-31)

The 6.0c bubble shipped with provider keys present in the server config; one transient provider
failure on 2026-07-29 surfaced in the bubble as "unavailable" (one `provider call failed` audit
row) and was misread as Westy being not-connected. Verified live end-to-end on 2026-07-31: the
approval gate resolves `approved` (current fingerprint matches the recorded decision), provider
keys are set, and a real session chat round-trip returned a reply. No code or config change was
needed. One residual polish item: a transient provider blip currently shows "unavailable" with no
retry — a one-time auto-retry in the bubble is folded into the 6.2b build as a small inclusion.

## 8. Tests and guards (the usual shape)

- Hermetic `portal/tests/westy_drafts_test.php`: proposal schema → validator round-trip (valid
  renders approvable; invalid renders not-approvable with the plain error); the apply endpoint
  re-validates (a tampered proposal is refused); CSRF/auth gates; audit rows bounded; global-scope
  extra confirm present.
- Repo guard `tests/repo/phase6_2b_westy_drafts.test.js`: no direct DB writes from the chat
  endpoint (the apply path is the only writer and it reuses `policy_save` internals);
  `policy_validate_doc` is the single gate; grounding prompt is seeded from the authorable-keys
  list + real scope inventory; no secrets in the bubble JS; 6.0c boundaries untouched.

## Non-goals (explicit)

No autonomous action — ever. No Westy-initiated approvals, assignments, or enables. No direct SQL.
No `thresholds`/`patch_settings` through Westy (their own pages own them). No customer-visible
Westy (Safe Harbor remains the boundary). No persisted chat history in this build (session-only,
per 6.0c). No fleet-global changes without the extra red confirm.
