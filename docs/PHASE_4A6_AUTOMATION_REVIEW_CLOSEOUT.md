# Phase 4A.6 — Automation Review Closeout (read-only)

**Status: implemented in code; read-only; activates nothing; `production_ready` remains false. Phase 4A
remains incomplete.** This slice closes out the last two Phase 4A `audit_pending` surfaces — **self-healing
playbooks** and **automation activity history** — by delivering one bounded, read-only review page. It
changes no execution engine, applies no migration, flips no switch, approves nothing, and runs nothing.

New surface: a GET-only page `portal/public/automation_closeout.php` (linked from the Automatic Fixes hub as
"Playbooks & activity"), driven by two PURE snapshots in `portal/lib/automation_closeout.php`.

## 1. Self-healing playbook review

For every built-in playbook (`automation_playbook_templates()`, consumed read-only) it shows:

- **Classified actions** — the Phase 4A.5 risk-signal catalogue is reused (`mp_script_risk_signals()`), so a
  playbook's destructive / service / registry / remote-exec / elevation signals surface as labels (never the
  raw body).
- **Likely operational impact** — a coarse high / moderate / low estimate derived from those signals.
- **Library presence** — whether the playbook has been saved as a script (matched by name, since
  `playbook_add` saves the script under the playbook's name).
- **References** — which schedule or automatic fix points at that saved script, and whether it is **enabled**
  (a playbook already reachable by an enabled automation is flagged for review).

No script body, command, or secret is shown; the empirical test plants a secret sentinel in a playbook body
and proves it never reaches the snapshot output.

## 2. Automation activity-history verification

For the recent automation runs (`automation_recent_runs()`, consumed read-only), each row is a **dispatch**
(an automation fired), and its outcome is classified **strictly from real job evidence** using the actual
`jobs.status` vocabulary (`queued`, `running`, `done`, `error`, `expired`) plus the two NULL cases:

| Class | Evidence |
|---|---|
| **Successful** | job status is exactly `done` — the ONLY success |
| **Failed** | `error` or `expired` |
| **Pending** | `queued` or `running` |
| **Evidence missing** | a job id is recorded but the job row is absent (LEFT JOIN → NULL status) |
| **No job** | no job id was bound (reservation only) |
| **Unrecognized** | a status outside the known vocabulary — reported truthfully, never guessed |

**Success is never invented.** A missing, absent, pending, or unrecognized job is never counted as a success.
These counts describe **only the returned recent-history window** (at most `MP_AUTOMATION_CLOSEOUT_RECENT_LIMIT`
rows), **not all-time totals**. And because the engine reader (`automation_recent_runs()`) returns an empty
result for BOTH "no rows" and a failed query, an **empty result is ambiguous**: it can mean either that no
automation activity is recorded, or that recent history is currently **unavailable**, and the two are
indistinguishable here. An empty result is therefore **not** reported as "nothing dispatched," and it infers
no success, no failure, and no all-time dispatch count.

## 3. Safety model

- **Read-only / GET-only**: no POST/form/CSRF/mutation/execution/activation control; a non-GET method → 405
  (`Allow: GET`) after authentication and before any data is gathered. Same `require_login()` boundary as the
  hub (no role broadening).
- **Pure, DB-free** snapshots; the page injects data via the existing read functions.
- **The engine is untouched.** The SHA-frozen functions in `portal/lib/automation.php`
  (`automation_recent_runs`, `automation_playbook_templates`, matching/cooldown/dispatch) are byte-identical
  to main; the only edit to that file flips three readiness-item statuses (below). `scripts.php`, both cron
  dispatchers, and the 4A.4 approval library are unchanged. **No migration, no schema, no new infrastructure.**

## 4. Phase 4A readiness

`phase4_readiness_snapshot()` now reports **all three** non-gated audit surfaces — `script_library`
(Phase 4A.5), `self_healing_playbooks`, and `activity_history` (Phase 4A.6) — as **`review_available`**
instead of `audit_pending`, because each now has a delivered read-only review surface. This status means
*"a read-only review surface exists"* — it does **not** mean the items are reviewed, approved, safe, or
production-ready; explicit human review and controlled activation remain required. **`production_ready` stays
hard-coded false.** Flipping these statuses does not enable, approve, or activate any schedule, automation,
script, AI feature, or playbook, and changes no Mission Control resource.

**Phase 4A remains incomplete.** Wiring a playbook to run on its own, or enabling any schedule/automation,
remains a master-gated, 4A.4-approval-gated release requiring separate Mary + Frankie authorization.

## 5. Files

`portal/lib/automation_closeout.php`, `portal/public/automation_closeout.php` (new); `portal/lib/automation.php`
(two readiness statuses only), `portal/public/automation.php` (one nav anchor + one status label, no new POST
action), `portal/tests/phase4_readiness_test.php` (status assertions); `portal/tests/automation_closeout_test.php`,
`tests/repo/automation_review_closeout.test.js`, `docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md` (new);
`docs/MILEPOST_PRODUCT_ROADMAP.md` (status entry).
