# Phase 4A.4 — Version-Bound Automation Approval Gate

**Status: installed in code; activates nothing; `production_ready` remains false. Phase 4A remains
incomplete.** This slice adds the durable, version-bound production-approval boundary that any *future*
controlled automation activation will require. It approves nothing, enables nothing, deploys nothing, and
runs nothing. The migration is repository implementation only — **applying it is a separate,
Frankie-authorized database change, not part of this sprint.** Accepted production remains
`28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`.

---

## 1. Why this exists — five concepts that must never be conflated

Before Phase 4A.4, the only things standing between a saved automation and autonomous execution were the
master switch and the per-row `is_enabled` flag. That is not enough to safely activate autonomous execution,
because these five concepts were being treated as interchangeable:

1. **Code presence** — the feature exists in the repository.
2. **AI review status** — an AI-generated script's `ai_review_status`.
3. **Master-switch state** — `automation.enabled` / `automation.scheduled_enabled`.
4. **Individual row enabled state** — a schedule/automation's `is_enabled`.
5. **Production approval of the *exact current revision*** — the new boundary this slice adds.

None of these implies another. Phase 4A.4 makes (5) an explicit, separate, **version-bound** prerequisite.

An automation may become execution-capable in a **future** release only when **all** applicable conditions
are true at once:

- the relevant master switch is on;
- the schedule or event automation is individually enabled;
- the **exact current** schedule/automation revision is production-approved;
- the **exact current** referenced script revision is production-approved;
- an AI-generated script requiring AI review has `ai_review_status = approved`;
- the runtime dispatch path **independently reconfirms** all of the above immediately before it creates a job.

This sprint adds those mechanics and **turns nothing on**.

## 2. The non-negotiable safety model

- **Approval is bound to the exact current material revision.** A canonical, deterministic **SHA-256
  fingerprint** is computed over an explicitly-ordered whitelist of *material* fields. Editing any material
  field changes the fingerprint automatically, so a decision recorded for an older fingerprint **can never**
  authorize the new revision. Approval never survives a changed script body merely because the script keeps
  the same id or name: the **script** fingerprint binds a normalized SHA-256 of the body, and the
  **schedule/automation** fingerprint binds the script fingerprint transitively.
- **Only `approved` satisfies the prerequisite.** Every other state fails closed for turning ON and for
  autonomous dispatch: `rejected`, `unreviewed`, `stale`, `missing_reference`, `ai_review_required`,
  `storage_unavailable`, `malformed`. Missing approval storage (the table not yet applied), a query failure,
  malformed data, a missing referenced script, a stale fingerprint, an unknown decision value, or any other
  uncertainty is **fail-closed**.
- **Approval alone never** turns on a master switch, enables a schedule or automation, creates a job, runs a
  script, invokes AI, contacts an endpoint, or changes `production_ready` to true.
- **Turning OFF is always available** — regardless of approval state, approval-storage availability,
  master-switch state, malformed data, or a missing referenced script. Containment is never blocked, and the
  OFF path never queries approval storage.
- **Manual technician/admin script execution is out of scope and behaviourally unchanged.** The shared runner
  `script_run_on_agent()` is byte-identical to `main`; this gate governs **autonomous** scheduled and
  event-driven execution only.

## 3. What was installed (repository only)

- **Append-only decision table** — `portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql`
  creates `automation_approval_decisions` (`CREATE TABLE IF NOT EXISTS`, MySQL 8.0.46 / Percona safe). Every
  approve/reject is a **new row**; there is **no update and no delete path**. The newest decision whose
  `fingerprint` equals the subject's exact current fingerprint wins; older-fingerprint decisions remain
  historical evidence but never authorize the current revision. The raw script body is **never** stored — only
  a fingerprint. `subject_id` is heterogeneous and therefore carries **no** foreign key; a uniquely-named
  users FK (`fk_aad_decided_by`) records the deciding admin. **The migration inserts no approval and modifies
  no existing row.**
- **Approval library** — `portal/lib/automation_approval.php`: deterministic fingerprint helpers, the fixed
  eight-state model, newest-exact-fingerprint decision resolution, the pure ON/dispatch gate, and fail-closed
  DB wrappers. It returns and displays only known labels, booleans, bounded notes, and safe English — never a
  raw script body, command payload, secret, token, credential, stdout/stderr, IP address, raw config, DB
  error, stack trace, or full PDO message.
- **Toggle enforcement** — the schedule ON path (`schedule_set_enabled`) and the event-automation ON path
  (`automation_set_enabled`) now require the master gate **and** version-bound approval of both the subject
  and its referenced script. A same-state ON still revalidates every prerequisite (it can never report
  "already on" for a stale/rejected/unapproved revision). Approval never writes `is_enabled`. The Phase 4A.2
  contract holds: new rows save Off, edits never activate, enablement stays a separate action.
- **Runtime dispatch enforcement** — both autonomous engines (`portal/cron/script_dispatch.php`,
  `portal/cron/automation_run.php`) independently reconfirm the **same** approval prerequisites **immediately
  before** any job is created. A non-approved row is skipped: no job, no `run_count` increment, no schedule
  claim. Cron output reports only bounded aggregate counts by safe reason (`approval_blocked`, `stale`,
  `missing_reference`, `storage_unavailable`, `malformed`) — never names, bodies, fingerprints, payloads,
  secrets, SQL, PDO errors, or stack traces. Cooldown, daily cap, alert matching, scope, idempotency, and
  claim behaviour are preserved.
- **Admin approval page** — `portal/public/automation_approvals.php`: admin-only, behind the existing
  HTTPS + session boundary. GET renders the current approval posture and the append-only decision history;
  POST supports only **approve** or **reject** of the exact current revision. It is CSRF-protected, uses
  Post/Redirect/Get, issues no JavaScript network request, and has no master-switch, enable/disable,
  execution, history-delete/edit, AI, or job-creation control. Approval requires the typed phrase
  `APPROVE CURRENT REVISION`; rejection requires `REJECT CURRENT REVISION` and a non-empty reason. The
  fingerprint is **recomputed server-side** (a browser-submitted fingerprint is never trusted); the inserted
  decision is read back and confirmed before success is reported and before it is audited. The audit line
  records only subject type, subject id, and the decision. The exact script body may be shown to the
  administrator for informed review, **escaped** in a non-editable `<pre>` — it never enters approval history,
  audit text, logs, or query parameters.
- **Automatic Fixes page** — a link to the approvals page, safe approval-state badges beside scripts,
  schedules, and automations, and readiness copy stating that version-bound approval enforcement is installed,
  that approval is one prerequisite (not authorization to activate), that the master gates remain separate
  release controls, and that **no automation has been approved or activated by this change**.

## 4. What this slice does NOT do

- It does not apply the migration, query production, access production, deploy, flip any master switch,
  approve any production item, enable any schedule or automation, or run any script/job/playbook/AI request/
  endpoint action.
- `production_ready` remains hard-coded false. No automation is approved for unrestricted production use.
- Phase 4A remains incomplete. The next Phase 4A slice — deciding what automation should be approved for
  production and under what controls, and the controlled activation itself — requires a **separate Mary +
  Frankie product and architecture decision** and is not started here.

## 5. Applying the migration and activating later — both separately authorized

Applying `automation_approval_decisions` to the production database is a **separate, Frankie-authorized
database change**. Until then, the approval library reads the absent table as `storage_unavailable` and every
autonomous path stays **fail-closed** (nothing runs on its own). Even after the table exists and revisions are
approved, turning anything on remains a master-gated, approval-gated release requiring Mary + Frankie
approval, and no CLAUDE.md kill-switch is flipped by this sprint.
