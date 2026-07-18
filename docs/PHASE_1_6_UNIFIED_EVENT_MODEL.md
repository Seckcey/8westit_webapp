# Phase 1.6 — Unified event model: the shared normalization lib

**Scope:** a bounded, portal-side, read-only slice of capability 1.6 ("unified event and
job/automation model"). It turns the *implicit* unified event shape — buried inline in one HTTP
handler — into an *explicit, reusable, unit-tested* library, with no schema change, no new write
path, no activation, and nothing Mission Control reads touched.

## The disunity this addresses

A common event shape already existed, but only as emergent behaviour: `agent_timeline.php`
hand-inlined the mapping of four sources (jobs, alerts, automation_runs, an audit keep-list) into
one `{ts, epoch, source, type, title, detail, severity, status, actor, icon, job_id, alert_id,
cursor}` shape — and **two other consumers** (`work_queue.php`, `agent_workspace.php`'s summary)
re-implement their own source→shape mapping. There was no reusable "one event model": every view
re-mapped the sources itself.

## What changed

- **New `portal/lib/activity_events.php`** — pure (no DB/bootstrap/I-O), the single place that maps
  a source row into the common event shape:
  - `mp_event_from_job / _from_alert / _from_automation_run / _from_audit` — row → event,
    copied verbatim from the timeline (same titles, severities, safe audit-token formatting).
  - `mp_events_merge` — the newest-first sort (epoch DESC, then source rank, then BIGINT-safe id).
  - `mp_event_public` — projection to the public output fields (drops internal sort keys).
  - `mp_event_cursor_parse` / `mp_event_cursor` / `mp_event_numcmp` — the opaque-cursor + BIGINT
    helpers. `MP_EVENT_RANK`, `MP_EVENT_JOB_LABEL/SEV`, and `MP_EVENT_AUDIT_KEEP` are the shared
    taxonomy constants.
- **`portal/public/agent_timeline.php`** now **consumes** the lib: it keeps only auth, the
  leak-safe SELECT column lists (the leak boundary stays in the endpoint), the keyset-pagination
  boundary SQL, and pagination; each fetched row goes through the shared mapper, and the result is
  merged/projected by the lib. **Output is byte-identical.**
- **Tests:** `portal/tests/activity_events_test.php` (30 hermetic, DB-free checks — every mapper's
  shape/labels/severities, the merge ordering incl. same-second cross-source tie-break and BIGINT
  ids, the cursor round-trip, and the **leak proofs**: a mapper handed a row that also carries
  `payload`/`output`/a raw secret detail NEVER emits it) exercised in CI by
  `tests/repo/phase1_6_activity_events.test.js`, which also pins that the timeline delegates to the
  lib (the inline mapper/merge are gone → no drift) and keeps its leak-safe SELECTs and auth.

## Deliberately out of scope (why 1.6 stays PARTIAL)

- **Converging the other two hand-mergers** (`work_queue_snapshot`, `mp_workspace_summary`) onto
  the shared model — a good next slice, but they have their own pinned output contracts, so it's a
  separate, careful refactor.
- **A single `mp_job_enqueue()` helper** over the ~13 scattered `INSERT INTO jobs` sites — advances
  the *job* side of "one model", but touches many live write paths (and `live_terminal.test.js`
  pins exact INSERT SQL), so it warrants its own sprint.
- **Cross-phase orchestration** (patch/security/service-ops/AI sharing the event model) lands with
  those phases.

## Mission Control

MC reads `jobs` (id/status only, per the contract) but **none** of this changed how jobs are
written or what columns exist — the timeline is read-only and its SELECTs are unchanged. No schema
change, no `jobs.status` ENUM change, no write path. Nothing MC depends on moved.

## Verification

- Hermetic mapper suite: **30/30** (incl. leak proofs).
- The `agent_timeline.php` freeze in the workspace-completion guard is marker-gated (skipped — this
  sprint doesn't touch that marker), and the guard's unconditional timeline-auth assertions still
  pass (the auth block is byte-identical).
- Full repository guard suite + PHP lint + hosted CI.
