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
- the runtime dispatch path **independently reconfirms** all of the above **atomically** — inside one
  database transaction that holds the exact subject and referenced-script rows under lock — immediately
  before it creates a job.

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
- **The approval boundary is atomic — there is no time-of-check/time-of-use gap.** Every approval-governed
  mutation — turning a schedule/automation ON, recording an approve/reject decision, and each autonomous
  dispatch — runs inside a single database transaction that locks the exact subject row and its referenced
  script row (and the relevant append-only decision range) `FOR UPDATE`, recomputes both fingerprints and both
  approval states **from the locked rows**, and proceeds only while both remain `approved`. A concurrent edit,
  rejection, or script-body change cannot slip between the approval check and the action: it blocks on the lock
  and is re-evaluated, so the **exact approved revision** is the one enabled or dispatched — or nothing happens
  at all and the transaction rolls back. The lock order is fixed and deadlock-safe — subject row → referenced
  script row → subject decisions → script decisions — and no driver, lock, or fingerprint detail is ever
  surfaced (a failure fails closed with safe English only).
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
  and its referenced script. The revalidation and the `is_enabled` write happen **inside one locked
  transaction** (the shared guarded context), so a row can never be enabled against a revision that was edited
  or rejected a moment earlier. A same-state ON still revalidates every prerequisite under lock (it can never
  report "already on" for a stale/rejected/unapproved revision). Approval never writes `is_enabled` outside
  that guarded callback. The Phase 4A.2 contract holds: new rows save Off, edits never activate, enablement
  stays a separate action, and turning OFF is unconditional and never enters the transaction.
- **Runtime dispatch enforcement** — both autonomous engines (`portal/cron/script_dispatch.php`,
  `portal/cron/automation_run.php`) reconfirm the **same** approval prerequisites **inside one transaction per
  candidate** (the shared guarded context) that locks the exact schedule/automation and its referenced script
  `FOR UPDATE`, and then create the job from that **locked, approved script snapshot** — never a re-fetch, via
  a dedicated autonomous-only enqueue helper (`mp_enqueue_locked_script`, which now takes the guarded
  transaction's own PDO and returns a **structured result**, never `0`). **A dispatch is counted as fired only
  when the job was actually inserted from the locked snapshot and the run-count and claim/reservation updates
  all committed.** A failed enqueue — a non-runnable locked snapshot (wrong platform/language or a missing
  body), no positive job id, or a run-count update that did not affect the locked row — returns a failed
  protected result, so the **whole transaction rolls back**: no job, no `run_count` increment, no schedule
  claim, no reservation, and it is **not** counted as fired. A multi-agent schedule is all-or-nothing (any one
  agent's enqueue failure rolls back the claim and every job already inserted that tick). **A scheduled dispatch
  is reported and committed as fired only when at least one autonomous job was actually created:** the scheduled
  engine resolves the in-scope, non-archived targets from the locked schedule row **before** claiming
  `last_run_at`, and a **zero-target schedule returns skipped before the claim** — so it creates no job,
  increments no `run_count`, leaves `last_run_at` unchanged (via rollback), and is never counted as fired; for a
  non-empty target list it counts the confirmed successful enqueues and returns fired only when that count is
  greater than zero. The event engine additionally **re-reads the candidate alert under the transaction** before reserving — it must still exist,
  still be `open`, and its agent still be non-archived — and matches and targets that current row, so a stale
  candidate never fires; it then binds the confirmed positive job id to the `automation_runs` reservation and
  confirms that binding update landed before reporting fired. The manual `script_run_on_agent()` runner is not
  called by either engine and stays byte-identical to `main`. Cron output reports only bounded aggregate counts
  by safe reason (`approval_blocked`, `stale`, `missing_reference`, `storage_unavailable`, `malformed`,
  `internal_error`) — never names, bodies, fingerprints, payloads, secrets, SQL, PDO errors, or stack traces —
  and a top-level failure exits non-zero without leaking detail. Cooldown, daily cap, alert matching, scope,
  idempotency, and claim behaviour are preserved.
- **Admin approval page** — `portal/public/automation_approvals.php`: admin-only, behind the existing
  HTTPS + session boundary. GET renders the current approval posture and the append-only decision history;
  POST supports only **approve** or **reject** of the exact current revision. It is CSRF-protected, uses
  Post/Redirect/Get, issues no JavaScript network request, and has no master-switch, enable/disable,
  execution, history-delete/edit, AI, or job-creation control. Confirmation is a plain browser
  "Are you sure?" popup on each decision form (founder decision 2026-07-29 — typed phrases removed
  everywhere); rejection additionally requires a non-empty reason.
  **The decision is bound to the exact revision the administrator was shown, not to whatever is current at
  POST.** When a subject is rendered for review, GET builds **one internally-consistent review context** — the
  current subject row, the current referenced-script row, the canonical fingerprint, the subject/script states,
  **and the append-only decision history** — all derived from the *same* fetched revision. **Every operator-
  visible material field renders exclusively from that context** (the script's name/version/language/platform/
  risk/AI flags/body; the schedule/automation's name/referenced-script/scope/cadence/limits/enabled state; the
  badges; the history and its “matches current revision?” label, which compares against the *same* context
  fingerprint with no separate fetch). The collection lists are used **only** to establish iteration order and
  subject ids — never to display a possibly-stale field. When the context is not reviewable, the row shows a
  neutral “current revision unavailable” state, mints **no token**, and offers **no decision form** (it never
  falls back to a collection-row value). GET mints a cryptographically-random, **single-use, opaque review
  token** whose expected fingerprint, subject type/id, issuing admin, and short expiry are stored **server-
  side**; only the opaque token is submitted with the form (the expected fingerprint never travels to the
  browser, and a browser-submitted fingerprint is never trusted). On POST the token is validated (right admin,
  matching subject, unexpired, **and a well-formed 64-hex stored fingerprint**) and **consumed** (single-use),
  and its server-stored expected fingerprint is passed into the recorder. **The recorder fails closed without a
  valid reviewed-revision fingerprint** — a missing or malformed expected fingerprint is refused before any
  database work, and the under-lock comparison against it is unconditional — so no decision-recording path can
  operate without a reviewed revision. The whole decision is then recorded **inside one locked transaction**: the
  fingerprint is **recomputed server-side** from the locked subject (and referenced-script) rows, **compared
  under lock against the expected fingerprint** — if the revision changed since review the transaction rolls
  back and the administrator is told to reload and review the current revision — the append-only row (carrying
  the recomputed locked fingerprint, never a browser value) is inserted and read back and confirmed
  field-by-field, the fingerprint is recomputed while the rows stay locked and confirmed unchanged, and the
  inserted row is confirmed to be the newest decision for that fingerprint — only then does it commit. The
  server-side token store is pruned of expired tokens and capped so it cannot grow without bound.
  **Recording an approval can never itself make an already-live item executable.** Under lock, an *approval*
  (never a rejection — rejection safely blocks execution and stays allowed) is refused when the schedule or
  automation being approved is already On (turn it Off, review, approve, then use the separate Turn on action),
  and a *script* approval is refused while any enabled schedule or automation still references it (those must be
  turned Off first). Because turning ON needs the same locked script row through the guarded context, a
  concurrent ON toggle either waits for the approval transaction and then performs its own fully-revalidated
  activation, or fails closed. Any mismatch or concurrent-state anomaly rolls the insert back with a generic
  message; success is reported and audited only **after** the commit. The audit line records only subject type,
  subject id, and the decision — never the token, fingerprint, note, body, or effective-state internals. The
  success message states the **actual effective state** and explicitly that **nothing was turned on** (e.g.
  *“Decision recorded: approved. Effective state: Not reviewed, because the referenced script is not approved.
  Nothing was turned on.”*) — an approved decision may still be blocked by AI review or an unapproved referenced
  script, so the copy never implies the item can now run, is enabled, is activated, is safe, or is
  production-ready. The exact script body may be shown to the administrator for informed review, **escaped** in
  a non-editable `<pre>` — it never enters approval history, audit text, logs, or query parameters.
- **Automatic Fixes page** — a link to the approvals page and safe approval-state badges beside scripts,
  schedules, and automations. A schedule/automation badge shows the **effective** state — approved only when
  **both** the subject and its referenced script are approved — so it can never read "Approved" while the
  referenced script is rejected, unreviewed, stale, AI-review-blocked, missing, malformed, or unavailable. A
  row that is On but not effectively approved is plainly labelled **"On but blocked by approval"** and names
  the blocking side (this item, or the referenced script), so a running-looking row that the dispatcher will
  refuse can never read as ready. Readiness copy states that version-bound approval enforcement is installed,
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

## 5. Migration-application boundary — the artifact is unapplied and this sprint authorizes no procedure

The SQL artifact `automation_approval_decisions` is **implemented in the repository but remains unapplied.**
**Phase 4A.4 authorizes no production database procedure** — this doc and the migration file deliberately
define no runner, workflow, shell command, hosting-control-panel step, browser-database-console step, direct
database session, or manual SQL process, and none is authorized by merging this work.

**Migration application, and the protected mechanism by which it is ever applied, remain a separate Mary +
Frankie architecture and release decision.** Any future application must go through a separately approved,
**protected and auditable** migration mechanism; no ad hoc path is sanctioned here.

Until the table exists, the approval library reads it as `storage_unavailable`, so **runtime behavior fails
closed while approval storage is absent** — every autonomous path refuses to run on its own, and the approval
posture is never reported as ready. Even once the table exists and revisions are approved, turning anything on
remains a master-gated, approval-gated release; no CLAUDE.md kill-switch is flipped by this sprint.

**Merge, migration application, deployment, approval, and activation remain five separate decisions.** None of
them is taken by this sprint, and completing any one of them never implies the next.

## 6. Production evidence — first supervised approval (Phase 6 gate R1, 2026-07-29 UTC)

The machinery was exercised end-to-end in production by the founder (user id 1), closing the Phase 6
readiness-gate item R1 (`docs/PHASE_6_KICKOFF.md` §2). Append-only `automation_approval_decisions`:

| id | subject | decision | decided_at (UTC) |
|----|---------|----------|------------------|
| 1 | assistant/1 | approved | 2026-07-29 05:51:44 |
| 2 | script/13 ("Diagnostics — Pending reboot check") | approved | 2026-07-29 05:52:26 |
| 3 | schedule/1 ("Test", device agent 4, 15-min interval) | approved | 2026-07-29 07:35:41 |
| 4 | script/13 | rejected | 2026-07-29 09:20:08 |

- **Enable + run:** schedule 1 enabled ~07:38; the dispatcher fired it **08:00:01**; the agent
  (8WV-FRANKIE) picked it up **08:00:18** (job #66, delivered via poll), exit code 0, output
  `REBOOT PENDING. Reasons: Component Based Servicing; Pending file renames` — a true finding on the
  founder workstation, visible in the device Console and in `script_schedules.last_run_at`.
- **Revoke + refuse:** decision 4 (reject) flipped the enabled schedule to On-but-blocked — the
  fail-closed effective state — and the founder deleted the schedule. Separately, two pre-approval
  enable attempts that night were refused by the server-side gate with the production-approval
  banner: the gate refused activation before approval **and** refused dispatch after revocation.
- **UX fallout (founder directives, shipped the same night, separate commits):** type-to-confirm was
  removed from every approve/reject at every risk level in favor of plain "Are you sure?" popups
  (main `9d88b82`; the reject still requires a free-text reason for the audit trail), and the
  Automatic Fixes hub became collapse-by-default with a section-nav row (main `075492b`, tile
  summaries `5c63d47`). The version-bound machinery above is unchanged by both.
