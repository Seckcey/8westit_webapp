# Phase 4A.7 — Approval Coverage Roll-up (read-only)

**Status: released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27,
deploy `20260728T015051Z`); read-only; activates nothing. Phase 4A remains incomplete.** This slice answers
one question truthfully on the Automatic Fixes readiness panel: **how much of the script library / scheduled
scripts / event automations is actually approved under the version-bound Phase 4A.4 system** — so the panel
shows real coverage instead of only "gate on unverified."

New module: `portal/lib/automation_rollup.php`, consumed by the readiness panel on
`portal/public/automation.php`.

## 1. What it reports

- **Per-kind coverage** for the three approval subject kinds — script library, scheduled scripts, and event
  automations — each as an item count plus state/label counts in the fixed Phase 4A.4 state order
  (approved-current, stale, rejected, unreviewed, AI-blocked, storage-unavailable, …; unknown states are
  surfaced last, never dropped).
- **Effective states, never over-reported.** A schedule/automation's coverage state combines its own decision
  state with its referenced script's state via `automation_approval_effective_state()`, so an item whose
  script is rejected/stale/unreviewed/missing can never count as approved.
- **The assistant is NOT a coverage row** — it is a singleton feature, reported separately through its own
  Phase 4A.8 approval state.

An "Approved" count is **one prerequisite among several** (master switch, individual enablement, AI review).
It never means anything is turned on, runnable, safe, healthy, or production-ready.

## 2. Safety model

- **Read-only**: the module enables no feature, queues no work, writes nothing, and contacts no endpoint or
  AI provider.
- **Pure helpers** (`automation_rollup_script_items`, `automation_rollup_subject_items`,
  `automation_rollup_counts`) compute exclusively over injected rows + decision lists through the Phase 4A.4
  helpers — no DB access, no re-implemented approval policy — and are exhaustively unit-tested.
- **Fail closed**: the DB-backed loader returns `null` on ANY query failure (missing tables, unreachable
  DB), and the panel then states the approval status is **unavailable — treated as unverified**; it never
  implies coverage from a failed query. A missing decisions key for a subject is treated as
  storage-unavailable, never as "unreviewed".
- **Nothing sensitive leaves the loader**: only ids, names, state labels, and counts — never a script body,
  fingerprint, decision note, config value, or driver error.

## 3. Verification

`portal/tests/phase4a7_approval_rollup_test.php` — fully hermetic (private fixture tree under the OS temp
dir, unreachable fixture DB, never touches the checkout's real `config.php`): pure-helper fixtures cover
approved-current, stale-after-edit, rejected, unreviewed, and AI-blocked states; the DB-backed loader is
proven fail-closed against the unreachable database. **46/46 checks pass** (re-verified against the deployed
release with PHP 8.3.6 CLI on the production host, 2026-07-27).

## 4. Files

`portal/lib/automation_rollup.php` (new); `portal/public/automation.php` (coverage table on the readiness
panel); `portal/tests/phase4a7_approval_rollup_test.php` (new);
`docs/PHASE_4A7_APPROVAL_COVERAGE_ROLLUP.md` (this document); `docs/MILEPOST_PRODUCT_ROADMAP.md` (status
entry). No engine, migration, schema, switch, or Mission Control change.
