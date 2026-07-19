# Phase 1.6 slice 2 — the canonical job-mint helper

**Scope:** a bounded, portal-side slice of capability 1.6 ("unified event and job/automation model"),
the follow-up the Phase 1.6 doc named: `jobs.id` is the portal-minted canonical end-to-end idempotency
key, but the INSERT that mints it was hand-inlined at **17 call sites across five files**, in four
column shapes. This slice makes minting a jobs row **one reviewed operation**: the pure
`portal/lib/jobs.php` (`mp_job_insert()` + `mp_job_demote_to_poll()`), consumed by every non-frozen
call site, with database behaviour unchanged. No schema change, no `jobs.status`/`job_type` ENUM
change, no new write path, no activation, no config change.

## What changed

- **New `portal/lib/jobs.php`** — pure plumbing over an injected PDO (no `db()`, no `cfg()`, no
  bootstrap; authorization, kill-switches, CSRF, payload validation, and audit stay at the call sites):
  - `mp_job_insert(PDO, agentId, ?createdBy, jobType, payload, opts): int` — mints one jobs row in
    exactly one of the four pre-existing reviewed shapes and returns the id:
    | shape | opts | row semantics (unchanged) |
    |---|---|---|
    | plain | *(none)* | DB defaults: `status='queued'`, `queued_at` **NULL**, `delivered_via='poll'` |
    | queued-explicit | `status='queued'` | `queued_at=NOW()` (the svc poll mint) |
    | pre-claimed RT | `status='running'` | `queued_at=NOW(), picked_at=NOW()` — born claimed so the 60s poller (which only claims `status='queued'`) can never double-grab |
    | + optional | `delivered_via`, `tool_action_id` | appended exactly as the inline variants did |
  - **Fail-closed:** a non-positive agent id, an unknown option key, a status/delivered_via outside
    the reviewed vocabulary, or an empty `tool_action_id` **throws** — the helper can never silently
    mint an unreviewed row shape.
  - `mp_job_demote_to_poll(PDO, jobId)` — the guarded RT→poll demotion. The `AND status='running'`
    WHERE guard is load-bearing (a job that completed between dispatch and fallback must never be
    reverted — it would run twice) and is pinned by both test layers.
- **Routed call sites (17 mints + 2 demotions; behaviour byte-identical):**
  - `portal/public/agent.php` — 9 mints (queue_job RT + poll fallback, patch_scan/install/rollback,
    winget_scan/install, rustdesk_refresh/update) + the RT demotion.
  - `portal/lib/tools.php` — `tool_invoke()`'s RT and offline-poll mints + the RT demotion.
  - `portal/public/patches_action.php` — the rollout-rollback per-target mint.
  - `portal/cron/patch_rollout.php` — patch_install / winget_install / restart mints (`created_by`
    NULL preserved as the system actor).
  - `portal/public/api/svc/job_create.php` — the service-signed realtime/poll mints. One deliberate
    tightening: an **empty-string** `tool_action_id` in the request body is now normalized to *absent*
    (previously it inserted a meaningless `''` link; the helper fails closed on `''`).
- **Tests:**
  - `portal/tests/jobs_lib_test.php` — hermetic, DB-free (a capture-only PDO double, never a
    connection): each shape's exact SQL columns/literals/param order — in particular that the plain
    shape uses **no `NOW()`** (so `queued_at` stays NULL, preserving polling-era row semantics) —
    the fail-closed rejections mint nothing, and the demotion keeps its guard.
  - `tests/repo/phase1_6_job_mint.test.js` — runs the hermetic suite in CI and statically pins: lib
    purity + fail-closed posture; every routed file requires the lib, mints only via the helper
    (exact per-file call counts), and demotes only via the helper; the RT mints stay born-claimed;
    and a **repo-wide sweep** proving the only raw `INSERT INTO jobs` left in `portal/` are the two
    reviewed exclusions below — any new raw insert anywhere fails the guard.

## Deliberately NOT routed (each has its own unconditional repository guard)

- **`portal/lib/scripts.php`** (`script_run_on_agent()`, `mp_enqueue_locked_script()`) — the Phase 4A
  reviewed execution engine. `script_run_on_agent` is SHA-256-frozen byte-identical by
  `phase4a2_containment.test.js` ("re-review, do not simply re-pin"), and the locked-snapshot enqueue
  is pinned by `phase4a4_automation_approval.test.js`. Touching them is a Phase 4A decision about the
  reviewed engine, not a refactor; they stay frozen.
- **`portal/lib/terminal_panel.php`** (`mp_terminal_enqueue()`) — `live_terminal.test.js` pins its
  INSERT SQL in-body. Its docblock already tracks the convergence as follow-up work; adopting it
  means renegotiating that guard in its own slice.
- **`portal/public/api/svc/job_requeue.php`** — not a mint, and its demotion deliberately differs
  from `mp_job_demote_to_poll()`: it additionally binds `agent_id` in the WHERE (a stronger contract
  for an externally-triggered service call) and reads `rowCount()` for audit. Left intact.

## Still open for capability 1.6 (why it stays PARTIAL)

- Converging the other two hand-mergers (`work_queue_snapshot`, `mp_workspace_summary`) onto
  `lib/activity_events.php` (from slice 1).
- The terminal/queue_job/tools **RT-first orchestration** convergence (mint → dispatch → demote as
  one helper) — now much smaller since the mint and demotion halves are shared.
- Cross-phase orchestration (patch/security/service-ops/AI sharing the model) lands with those phases.

## Mission Control

MC reads `jobs` (id/status only, per the contract). Nothing changed in what columns exist, what
values they take, or when rows appear — the same INSERTs now execute from one function instead of 17
inline copies. No schema change, no ENUM change, no new write path, no cron/config change.

## Verification

- Hermetic mint suite: all checks green (shapes, fail-closed, demotion guard).
- Full repository guard suite green — including the unchanged `phase4a2_containment.test.js` engine
  freeze and `live_terminal.test.js` in-body pins (proof the frozen sites are byte-identical).
- PHP lint across `portal/`; hosted CI.
