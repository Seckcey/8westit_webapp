# Phase 1.6 R2 — Activity-event convergence: Work Queue + Workspace summary

**Status: implemented (2026-07-30); the Phase 6 readiness gate's R2 item.** This slice finishes the
event-model convergence the 1.6 base slice deliberately deferred ("converging the other two
hand-mergers … a separate, careful refactor"). It routes the two remaining hand-mergers — the
**Work Queue** (`lib/work_queue.php`) and the **Workspace summary** (`agent.php` +
`lib/agent_workspace.php`) — through the shared normalization in `lib/activity_events.php`, so the
Timeline, the Work Queue, and the Workspace summary render **the same event from the same row**.
It is read-only, activates nothing, and changes nothing about how any surface gathers or writes data.

## The disunity this closes

Three views mapped the same four sources three ways:

- the **Timeline** used the shared mappers (since the 1.6 base slice);
- the **Work Queue** re-whitelisted alert severity/status and failed-job status with its own
  literals (`['critical','warning','info']`, `['open','acked','resolved']`, `['error','expired']`);
- the **Workspace summary** consumed a *hand-assembled shape* — `agent.php` read
  `SELECT severity, status FROM alerts` inline and the summary re-implemented the failed-job
  vocabulary — a third dialect neither the Timeline's events nor the Work Queue's items.

Phase 6/8/9 surfaces must never grow another dialect; this slice removes the two that remained.

## What changed (and what provably did not)

- **`lib/activity_events.php` — the one source vocabulary.** New shared taxonomy:
  `MP_EVENT_ALERT_SEV` / `MP_EVENT_ALERT_STATUS` / `MP_EVENT_JOB_FAILED` and the
  `mp_event_alert_sev()` helper (the alert mapper now delegates to it). All four mappers are
  hardened for sparse rows (`??` defaults) — missing keys degrade to safe defaults **with zero PHP
  warnings** instead of notices; full rows (the Timeline's SELECTs) are completely unaffected.
- **Work Queue** delegates: alert severity flows through `mp_event_alert_sev()`, alert status
  through `MP_EVENT_ALERT_STATUS`, failed-job status through `MP_EVENT_JOB_FAILED`. Its own
  whitelist literals are gone. Presentation (titles, ranks, deep links, `status_label` fallback)
  stays in the view — that is its contract, not a dialect.
- **Workspace summary** consumes **shared events**: `agent.php` maps the (unchanged, still
  `severity + status` only) bounded alert read and the device's job rows through
  `mp_event_from_alert` / `mp_event_from_job` at the call site — the summary renders the same
  events the Timeline renders from the same rows. `mp_workspace_summary()`'s signature and body
  semantics are unchanged (it reads only `severity`/`status`); its failed-job count uses
  `MP_EVENT_JOB_FAILED`.
- **Output is byte-identical.** Every pinned fixture in the three hermetic suites produces exactly
  the same output as before; the suites pass unmodified in expectation. The one deliberate
  *behavior improvement*: a malformed (non-ENUM) alert severity now classifies as `warning` in the
  summary, matching the Timeline and the Work Queue (previously it silently behaved as `info`).
  No real row can carry a non-ENUM severity; no fixture changes.
- The Timeline endpoint (`agent_timeline.php`) is **byte-identical to main** — the guard proves it.

## Tests and guards

- `portal/tests/activity_events_test.php` — extended: shared-taxonomy pins, `mp_event_alert_sev`
  clamping, sparse-row mapping with a zero-PHP-warnings proof (an error handler fails the suite on
  any notice), and event-shape preservation for sparse rows. The original 30 checks are untouched.
- `portal/tests/work_queue_test.php` — the fixture now also copies/requires the event lib; two new
  checks prove the queue's severity/status decisions ARE the shared vocabulary's.
- `portal/tests/workspace_completion_test.php` — the fixture copies/requires the event lib; new
  checks prove chips built from shared events are byte-identical to chips built from rows, that
  event-mode chips are sentinel-free, and that a sparse alert row still clamps to a warning chip.
- `tests/repo/phase1_6_r2_convergence.test.js` (new) — runs all three suites; pins the vocabulary
  lives only in the lib; pins both consumers delegate and **no hand-whitelist survives** (the old
  literal arrays may not appear outside the event lib); pins agent.php's event feed; freezes the
  Timeline byte-identical; scope/freeze/doc/baseline pins. The two Phase 5.1 scoped guards were
  renegotiated the way prior 1.6 slices did: their marker-gated scope assertions stand down for the
  R2 change set, which this guard scope-keeps instead.
- The 1.6 baseline row now honestly reads **COMPLETE** (portal event/job/automation model).

## Deliberately out of scope

- **No new hand-merge / dialect** may be introduced by future consumers — the guard's absence-of-
  literal pins are the tripwire; new views consume the shared mappers or vocabulary.
- Cross-phase orchestration (patch/security/service-ops/AI sharing the model) lands with those
  phases, unchanged from the base slice's scoping.
- The pinned per-device alert read (`SELECT severity, status`, open+acked, LIMIT 50) stays as-is:
  it is a bounded, fail-closed gather with its own pinned contract — the events are built from its
  rows, not by widening it.
- No write path, no schema change, no cron, no UI/asset change, no Mission Control surface.
