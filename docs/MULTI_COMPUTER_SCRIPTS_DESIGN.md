# Run a saved script on many computers

Design proposal, 2026-11-15. This document does not implement or enable execution.

Source reviewed: `ef421551a9020a608b3fcad4cbb7f54bdf9596de`, branch `codex/mp-multi-run`, equal to the local `origin/main` reference at initial inspection. References below are to that checkout unless an absolute path or different commit is given. The upstream review note below records a subsequently advanced local reference. No remote fetch, server connection, migration, container, commit, or push was performed.

## 1. Recommended shape and current behavior

Add one tenant-owned **script run** containing a frozen script and a frozen selection of computers. Give it a results page. Reuse `jobs` for actual execution and output, adding only a nullable parent reference to that table. Save the selection immediately; materialize a child job when its computer polls and a delivery slot is available. Offline and pilot-held computers therefore do not acquire execution reservations prematurely.

A run with N eligible computers has N execution intents and at most N ordinary child jobs. A computer skipped, cancelled, or expired before delivery has a durable result row in the parent's bounded target record, but no fabricated job. This distinction is necessary to keep a single parent table while reusing the present job and repair ledgers.

The first implementation supports saved Windows PowerShell and Command Prompt scripts. It changes the portal, agent-facing PHP handlers, and a server reconciliation task; it requires no Windows agent protocol or binary change. Mac/Linux arbitrary saved scripts are a separate capability project.

### Findings that affect the design

| Current source | Consequence |
|---|---|
| `portal/public/agent.php:136` and `portal/public/agent.php:1290` restrict the saved-script POST and card to `admin`. | The brief's statement that this is currently admin/tech is incorrect at this head. Technician execution is a proposed permission expansion, requiring a recorded decision before implementation. |
| `portal/lib/auth.php:394`, `portal/lib/auth.php:747`, and `portal/db/schema.sql:18` admit admin/tech, with no local viewer role. | Do not map an external viewer to tech. Adding a general viewer role is outside this feature's small migration. |
| `portal/public/automation.php:612` renders Fix library; its row actions at `portal/public/automation.php:645` are Schedule, Edit, Share, Delete. | Add the requested Run on computers action here. The older audit's collapsed layout is not the current layout. |
| `portal/lib/scripts.php:317` loads a saved script, permits only `powershell`/`cmd`, calls `mp_job_insert()`, and increments its run count. | Extract/use the same script validation, but execute the run's frozen bytes rather than refetching a possibly edited script for every computer. |
| The `queue_job` page action is at `portal/public/agent.php:93`; the canonical row writer is `portal/lib/jobs.php:70`; real-time dispatch is in `portal/lib/job_dispatch.php:30`. | There is no separate `queue_job()` library function to build around. New children use the canonical writer with durable polling. |
| `portal/lib/jobs.php:119` locks the active tenant and current computer; `portal/lib/jobs.php:176` checks the capability contract. | Preserve these checks at actual job creation, not only in the selection UI. |
| `portal/lib/jobs.php:220`, `portal/lib/manual_admin_commands.php:19`, and `portal/lib/repair_execution.php:202` coordinate operator execution and reservations. A reservation currently expires after 300 seconds (`portal/lib/repair_execution.php:224`). | A 24-hour offline queue cannot be implemented by eagerly creating 24-hour-old reservations. Manual actor provenance and Allow/Deny preferences must survive delayed delivery. |
| `portal/public/api/jobs.php:63` locks tenant/computer before claiming; `portal/public/api/jobs.php:235` changes queued to running. | Claim is the atomic boundary between cancellable intent and potentially executing work. It is not an agent acknowledgement that a process started. |
| `portal/public/api/jobs.php:44` expires short running jobs; `portal/public/api/jobs.php:318` accepts late real results for running/expired jobs. | Expiry after delivery means an unknown outcome, not proof of failure or permission to replay. |
| `portal/db/schema.sql:124` defines jobs and output; migrations live in `portal/db/migrations`, not `portal/sql`. | Keep the existing job types and status enum. Add the migration to the actual migration directory in a later PR. |

The original need is documented in `D:/projects/_worktrees/claude/uiux-20261109/spec/audit/milepost-B-fleet-management.md:113`. Vocabulary and presentation follow `D:/projects/_worktrees/claude/uiux-20261109/spec/DESIGN.md:106`: computer, client, Scripts and fixes, Fix library. Its original redesign instructions to commit/push do not apply to this design-only brief.

### Upstream change observed during review

The local `origin/main` reference advanced to `154cbf9751ab612d4174b6bc75c24862931ea943` while this task ran. Read-only comparison found PR #973 (`c814928b`, unified native computer page) and PR #974 (`154cbf97`, real-time wake-up/portal claim). This worktree remains at the original source commit; it was not switched, rebased, or updated.

At that newer commit, `portal/public/api/jobs.php` has a separate `GET ?job_id=N` path before ordinary polling. The new `portal/lib/job_rt_claim.php` function at line 51 only hands out real-time-delivered running jobs (predicate at line 75). The service requeue route also now requires `delivered_via='realtime'`, and the agent records polling IDs atomically before execution. Preserve those changes. Implement lazy run admission in the ordinary polling branch only; a by-ID wake-up must never create a child or adopt a polling run child. Add regression coverage against the new claim helper as well as the ordinary path. Keep run children `delivered_via='poll'` through result handling so a service receipt cannot accidentally make them eligible for real-time requeue.

The newer native-page change does not add a Mac/Linux saved-script runner, and neither change introduces a viewer role or changes the admin-only saved-script POST. The role/platform findings therefore still apply. Before implementation, refresh source references and coordinate the now-overlapping job-claim/UI files with their integration owner. This observation establishes source drift, not a deployed agent version or production release.

## 2. Users, roles, and proposed limits

All permissions are within the authenticated user's tenant and existing account/device access. A client is a business inside that tenant; it is not a substitute for the tenant boundary.

| Person | Current saved-script execution | Proposed multi-computer behavior |
|---|---|---|
| Admin | Allowed on one computer | Run a saved tenant or built-in script on 1-500 selected compatible computers; read results/output; release a chosen pilot; cancel remaining work; retry and export. Keep script management admin-only. |
| Tech | Refused by the current saved-script route | Recommend the same saved-script execution and results capabilities as admin, with the same limit. This specific expansion must be accepted before exposing tech execution. It does not grant raw command entry, script editing, sharing, or unrelated admin permissions. An initial admin-only slice can ship independently. |
| Viewer | No admitted local operator role | No run, release, retry, cancel, output, or export route is granted by this project. If a separately authorized viewer role is introduced, propose tenant-scoped progress summaries only, with output/export permissions decided there. Test that external viewer roles remain unadmitted. |

Use a single server-side `script_run_can_execute()` decision across creation, pilot release, retry, child admission, and UI controls. Reading results uses the current admitted operator roles. Do not implement execution permission merely by showing a button. Re-read the creating account's current tenant, active status, and admitted role at each delayed claim. A removed account or revoked execution role closes remaining work as “Access changed”; completed evidence stays visible to authorized colleagues.

Suggested operational values, to confirm during design review:

| Setting | Proposal | Meaning |
|---|---|---|
| Selection size | 1-500 distinct computers per run, for both execution roles | A bounded request and JSON-record size. Explain a larger selection and offer to split it; never silently truncate or submit several runs. |
| Concurrent deliveries | Default 10 per run; selectable 1-25; maximum 25 across the tenant's script runs | Counts recent claimed children awaiting a result. This is a dispatch budget, not a promise about all processes on every computer. |
| Start rate | At most 60 child claims per rolling minute per tenant | Smooths a burst of check-ins; waiting computers retain their intent. Other product job categories keep their existing rules. |
| Offline deadline | Default 24 hours; choices 1 hour, 4 hours, 24 hours, 7 days | Deadline for claiming/sending a child, measured from run creation. Already-delivered work may start or finish later; this is separate from the agent's execution timeout. |
| Large-run guidance | Show an inline scope summary above 50 computers | No additional approval by default. |
| Optional typed confirmation | If Frank explicitly chooses this policy, propose typing the selected count above 50 computers | Recommendation only, disabled/absent by default. Do not quietly add a mandatory permission guard. |

The normal “Run on 24 computers” submit is the user's execution instruction. No separate Approvals-page visit, schedule activation, or automatic-fix master switch is added. Preserve the current user-controlled execution guard: missing/unset means Allow, explicit Deny remains effective. Reuse current Stop, account, tenant, platform, and active execution boundaries; do not introduce an unresolved-history block across the fleet.

## 3. Choosing computers

Use a two-step flow: **Choose computers** and **Review and run**. The script can be preselected from Fix library, or selected after entering from Computers/a client. Display script name, description, language, declared risk, and “Runs with administrator rights” on the review step. Make viewing the frozen script available in a disclosure.

Support these selection modes through the same server resolver:

1. **Client:** a client filter, individual checkboxes, and an explicit “All computers of this client” choice.
2. **Site or group:** select first-class `sites.id` or `device_groups.id` within the selected client. Group selection means that group's directly assigned computers in v1; label that clearly. Descendant groups are not silently included. Legacy free-text `agents.site` remains a separate visible site-text filter and is not treated as a first-class site ID.
3. **Filtered list:** reuse the Computers search/attention/online/client vocabulary. Select visible rows, or explicitly select all matches. Show “24 selected across 2 clients”, including selected rows hidden by a subsequent filter. Clear selection is always available.
4. **Explicit selection:** the computer list passes selected IDs through a CSRF-protected preparation POST. It cannot pass a tenant ID or trusted client/compatibility verdict. No execution occurs in this preparation step.

`portal/public/computers.php:19` provides the current tenant-scoped fleet query, `portal/lib/computer_list.php:133` supplies its display/search model, and `portal/lib/client_dashboard.php:139` resolves one tenant-owned client. The client agent reader at `portal/lib/client_dashboard.php:183` relies on a previously resolved client; do not copy its client-only predicate into a new execution endpoint. The new resolver explicitly checks both `a.tenant_id` and the requested client, and validates site/group ownership through `clients` as the current option queries do at `portal/public/automation.php:288`.

At review, resolve filters on the server into a deduplicated, sorted, explicit ID list. Store that review material in a bounded server session with a random request key and ten-minute review lifetime. At final submit, re-read those exact IDs and script revision under locks. Added computers do not join the run. Missing/reassigned computers or changed script bytes require a refreshed review with the difference explained; never silently substitute targets or execute the latest script. Connectivity changes are expected and follow the selected offline policy. Expired review material has no execution effect.

The accepted parent stores the actual target list, original client/site/group membership, computer names, and an installation identity fingerprint. Filters are provenance, not a live subscription. A later site/group change within the same original client does not retarget a frozen ID selection; a client/tenant reassignment, archive, or re-enrollment prevents that intent from starting.

### Compatibility and offline handling

| Script/computer | v1 handling |
|---|---|
| PowerShell or cmd on a compatible Windows computer | Eligible only if `mp_agent_job_decision()` permits that exact job type at review and again at claim. |
| Mac or Linux computer | Show “This saved script requires Windows”; retain the exclusion count and reason. Never translate it into a native job or send PowerShell because a capability string looks similar. |
| Bash, Terraform, Intune, or another stored artifact | Explain that this item cannot run through saved-script jobs; no run submission. |
| Unknown platform or missing capability | Show the actual compatibility reason; no job. Use `portal/lib/capabilities.php:297`, including its legacy capability handling, rather than a second OS heuristic. |
| Offline, “Wait for offline computers” selected (default) | Save the intent and deadline now. It can be sent on a later authenticated check-in before that deadline. No reservation or child job exists while it waits. |
| Offline, “Skip offline computers” selected | Determine offline state at accepted submission, record “Skipped: offline”, and never add that computer later. An included online computer that subsequently disconnects can still receive its job before the displayed run deadline. Say this in help text. |

Preview presence follows the shared polling-plus-real-time helper at `portal/lib/render.php:37` and `portal/lib/render.php:45`. Presence is advisory; actual delivery requires an authenticated agent poll. Incompatible/offline-skipped selections remain visible in results and are excluded from the runnable count. Zero runnable targets returns an actionable empty state and creates no run.

For all target endpoints: resolve tenant via `tenant_require()`, never POST/GET; validate IDs and filter enums; scope every alias; reject an explicitly supplied foreign target with a generic unavailable-selection error without revealing its name. Do not run the valid subset of a forged cross-tenant request. An intentionally selected same-tenant incompatible computer is different: show it as skipped before the final instruction.

## 4. Data model and exact proposed migration

Add `script_runs` plus `jobs.script_run_id`. No target table, new job type, or altered job status enum is needed at this bounded size. The tradeoff is a parent JSON update for target outcomes; serialize it under the parent lock, cap the selection at 500, and measure it in MySQL. A normalized target table is a later scaling choice, not an unmentioned dependency of this proposal.

The following is the complete proposed SQL for `portal/db/migrations/2026-11-15_multi_computer_script_runs.sql`. It is included here only; **do not create or apply that migration in this design task**. Frank's migration approval is required at release. Align the fresh-install schema in that implementation PR.

```sql
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS script_runs (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  created_by            INT UNSIGNED NULL,
  creator_snapshot_json JSON NOT NULL,
  request_key           CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  retry_of_run_id        INT UNSIGNED NULL,
  script_id             INT UNSIGNED NULL,
  script_name           VARCHAR(160) NOT NULL,
  script_version        INT UNSIGNED NOT NULL,
  script_language       VARCHAR(16) NOT NULL,
  script_platform       VARCHAR(32) NOT NULL,
  script_risk            VARCHAR(16) NOT NULL,
  script_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  script_body           MEDIUMTEXT NOT NULL,
  selection_json        JSON NOT NULL,
  target_manifest_json  JSON NOT NULL,
  target_state_json     JSON NOT NULL,
  target_count          SMALLINT UNSIGNED NOT NULL,
  offline_policy        VARCHAR(16) NOT NULL,
  concurrency_limit     TINYINT UNSIGNED NOT NULL DEFAULT 10,
  phase                 VARCHAR(24) NOT NULL,
  pilot_agent_id        INT UNSIGNED NULL,
  expires_at            DATETIME NOT NULL,
  released_by           INT UNSIGNED NULL,
  released_at           DATETIME NULL,
  cancel_requested_by   INT UNSIGNED NULL,
  cancel_requested_at   DATETIME NULL,
  closed_at             DATETIME NULL,
  close_reason          VARCHAR(32) NOT NULL DEFAULT '',
  settled_at            DATETIME NULL,
  last_claim_at         DATETIME NULL,
  revision              INT UNSIGNED NOT NULL DEFAULT 1,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_script_runs_request (tenant_id, request_key),
  KEY idx_script_runs_dispatch (tenant_id, phase, expires_at, id),
  KEY idx_script_runs_history (tenant_id, created_at, id),
  KEY idx_script_runs_claimed (tenant_id, last_claim_at, id),
  KEY idx_script_runs_retry (retry_of_run_id),
  CONSTRAINT fk_script_runs_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_script_runs_creator FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_releaser FOREIGN KEY (released_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_canceller FOREIGN KEY (cancel_requested_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_script FOREIGN KEY (script_id)
    REFERENCES scripts(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_retry FOREIGN KEY (retry_of_run_id)
    REFERENCES script_runs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE jobs
  ADD COLUMN script_run_id INT UNSIGNED NULL,
  ADD UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
  ADD KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
  ADD CONSTRAINT fk_jobs_script_run FOREIGN KEY (script_run_id)
    REFERENCES script_runs(id) ON DELETE RESTRICT;
```

This adds a table, nullable column, indexes, and a foreign key; it rewrites no existing job payload/status and backfills nothing. Legacy rows retain NULL, including multiple jobs for the same computer. All referenced IDs match the existing `INT UNSIGNED` types. Explicit role/enum/count validation belongs in the library; the SQL does not claim that foreign keys prove same-tenant ownership.

MySQL DDL is not one rollbackable application transaction. Run once under the migration procedure; after an interrupted apply, inspect exact columns/indexes/constraints and resume the unapplied statement. `CREATE IF NOT EXISTS` is not a schema-validation check, and MySQL 8 does not support the convenient `ADD COLUMN IF NOT EXISTS` syntax used by some other databases (the repository documents this at `portal/db/migrations/2026-06-30_phase1_realtime.sql:9`). Rehearse lock time and backup/restore on the actual supported MySQL version before release. No SQL down-migration or history deletion is part of rollback.

### Column and JSON contracts

- **Frozen script:** name, version, language, platform, risk, body, and SHA-256 of exact body bytes. The canonical request hash additionally covers language/platform, sorted target identities, creator, and options. Later editing/deleting a library entry does not change this already-instructed run. Retain the original script ID in `selection_json` even if its nullable FK becomes NULL. Cancelling a run is the explicit way to stop its pending execution. Library delete/edit UI should link to active runs and explain this.
- **Creator snapshot:** original local user ID, immutable suite subject if present, display name, and role at creation. Current user rows decide authority; the snapshot records history only. Never store a session token. Release/cancel actor IDs also go into the audit record, which survives account deletion.
- **Selection:** versioned JSON with entry point, filter descriptions, original script ID, exclusions, and optional source-run ID. Filter descriptions cannot be executed as SQL. All identifiers must be resolved afresh before creation/retry.
- **Manifest:** an immutable object keyed by decimal agent ID. Each value contains original tenant/client IDs, client/computer names, agent UID, site/group IDs, compatibility at submission, and an installation fingerprint. Compute that fingerprint server-side from a purpose prefix, agent UID, and the existing authentication-hash value; persist only the resulting one-way digest, never the token or authentication hash. Re-enrollment rotates that value (`portal/public/api/enroll.php:174`), so a replacement installation cannot inherit an old pending instruction.
- **Target state:** versioned object keyed by the same IDs. Initial exclusions carry `state=skipped`, reason and time; otherwise an absent job/state means pending. After a claim, persist its immutable job ID and delivery time. Store bounded terminal summaries (status, nullable exit, reason, timestamps), but not another copy of output. A recorded job ID that has disappeared means “Result unavailable”, never a pending intent to recreate. Updating a target cannot add a new manifest member.
- **Phase:** `all`, `pilot`, `awaiting_release`, `rest`, or `closed`. `pilot_agent_id` is a manifest member, not a foreign key to current ownership. `close_reason` is empty while open, then `finished`, `cancelled`, `deadline`, or `authority_changed`. `closed_at` ends new admission; `settled_at` means no child is still awaiting its normal result window, not that every execution succeeded. Late receipts may revise outcomes without reopening admission.
- **Counts:** `target_count` equals the manifest size, including disclosed exclusions. Derive progress from the manifest and child evidence, not independently incremented success counters. `revision` supports refresh/change detection; it is not displayed as a product concept.

Register `script_runs` in `tenant_scoped_tables()` (`portal/lib/tenancy.php:127`) and the repository's tenancy checks. The seam verifies explicit predicates; it does not insert missing tenant filters (`portal/lib/tenancy.php:586`). Every new run read/write goes through `tenant_prepare()`/`tenant_query()` with `r.tenant_id=?`. Every child lookup joins its parent and checks the requested run/target identity; never expose arbitrary `jobs.id` through a new output or export route. Jobs themselves continue using the existing canonical raw-PDO writer after its tenant/computer locks, since they have no tenant column.

The run tenant is immutable even if its computer later moves. An old run's page uses its frozen names and original child summaries, never a join that exposes the new owner's computer details. Output belongs to the original run's tenant. A new tenant must not see old output through either the new run routes or the existing computer job-history query (`portal/public/agent.php:420`); add a predicate that excludes linked jobs whose parent tenant differs from the current tenant. Revalidate the installation identity on incoming polling run results before accepting output. The service result route must refuse these polling-only children before its generic write.

The existing agent FK deletes jobs on hard computer deletion (`portal/db/schema.sql:141`). Preserve bounded target summaries in the parent and show “Output no longer available” after such deletion. This proposal does not promise indefinite output retention or introduce a second output store. The normal archive path retains jobs. Deletion/result races must not erase an already recorded summary or cause a replacement child.

## 5. Creation, dispatch, and failure recovery

Proposed server code lives in `portal/lib/script_runs.php`, with pure validation/presentation helpers separated from transactional storage. New operator routes are `script_run_new.php`, `script_runs.php`, `script_run.php`, `api/script_runs.php`, and `script_run_export.php`. These names are proposed files, not existing capabilities.

### Create one run

1. Require login, explicit execution role and CSRF. Resolve an already accepted request key before requiring a still-live prepared review for a new run. Accept only the request key and allowed form choices; authoritative script bytes, target identities, and tenant come from the server.
2. Begin a transaction and lock the active tenant. Re-read the current actor, script, and selected computers with explicit tenant ownership; lock computers in ascending ID order. Verify the review hash and capture the exact script/target snapshot. Apply offline-skip choices using the current accepted presence observation. Obtain advisory real-time presence before taking database locks; do not make network calls while holding them.
3. Insert the parent and `script_run_created` audit row on the same PDO. No child or repair reservation is created yet. Commit and redirect to the run's stable results URL.
4. A unique `(tenant_id, request_key)` makes double clicks and lost HTTP responses return the same run for the same originating actor and request hash. A reused key with different material returns 409. Look up an existing accepted key before rejecting its now-expired review session; an uncertain response never requires a new key to discover whether it succeeded.
5. On any write/audit failure, roll back the whole parent creation. Never display a successful zero-job run because persistence failed. If commit outcome is unknown, resolve the same key on a fresh connection before attempting another creation.

### Materialize and claim one child

The existing agent calls DrainJobs when heartbeat reports pending work (`agent/EightWestAgent/Worker.cs:638`); heartbeat currently counts only queued jobs (`portal/public/api/heartbeat.php:256`). Add an eligibility hint for this computer's pending run intents to that existing count. It is only a hint: no job is created or trusted from that read.

Inside the authenticated GET claim path:

1. Preserve existing queued work and its claim rules. Once no older deliverable ordinary job is selected, find the oldest eligible run intent for this agent. Query only the authenticated tenant's indexed open runs and this manifest key, using parameterized JSON-path construction from a validated integer. Paginate candidate scans with a cursor so a bounded page of busy/held runs cannot permanently hide later eligible runs.
2. Use the existing tenant-first database lock (`portal/public/api/jobs.php:63`) as the common mutex across all script-run create/admit/cancel/release/reconcile paths and across web processes. Under it, lock the selected parent, current actor, computer, and child/repair rows. Recheck all earlier reads. Existing job claim/mint code locks tenant before agent; taking a parent lock within that same tenant lock must not invert any path that enters through results. New run result handling must also acquire the tenant lock first.
3. Check parent phase/deadline, cancellation, exact manifest membership/client/installation fingerprint, current capability, explicit Stop, and creator's current role and execution-guard preference. Do not use schedule/automation provenance to execute this human instruction. A busy computer stays pending; an ownership/permission change gets a durable “Not started: access or assignment changed” result. Unknown history under Allow does not block new authorized work; explicit Deny is honored for that user's affected computer.
4. Count unexpired in-flight script-run claims across the tenant and this run. Count child claims in the last rolling minute for rate control. Include recently claimed children of closed/cancelled parents until their result/window resolves. Serialize admission and counters under the same tenant lock; no process-local semaphore can enforce this across PHP workers. Use `last_claim_at` to bound parent scans, then actual jobs for counts; never trust a cache as capacity authority.
5. Call `mp_job_insert()` with the frozen language/body, original `created_by`, durable polling, and the new server-only `script_run_id` option. Extend its option whitelist and INSERT shape to include that nullable association **before** repair reservation checks. Keep ordinary callers' SQL shapes unchanged. Persist the per-target job ID, update `last_claim_at`, increment the live library row's dispatch count when it still exists in the permitted catalog, and write the dispatch audit in the same transaction.
6. Run the existing reservation claim and queued-to-running transition in that transaction. The 300-second reservation remains short-lived because it is created at delivery. Commit before returning `{id, job_type, payload}`. Roll back job, reservation, target link, count, and audit together on failure. In v1 a newly created run child is not intentionally left queued across commits.

Extend the operator-provenance seam narrowly. `jobs.php` currently sends `kind=operator, subject_id=<user>` to an admin-only admission helper (`portal/lib/jobs.php:240`), and repair claim checks it again (`portal/lib/repair_execution.php:298`). For a verified linked script-run child, call a run-specific actor/admission helper at both points. It validates the parent/creator, frozen payload, allowed role, Stop and Allow/Deny preference and current execution conflicts. Unlinked manual commands retain their current admin-only contract. Do not bypass the reservation ledger, invent a customer actor, or make all operator jobs tech-capable. This is required even for an admin-only first slice, because delayed execution has no browser session to supply the actor.

The unique `(script_run_id, agent_id)` is the final duplicate defense. It permits at most one child per target in one run, while unrelated old jobs keep NULL. A retry creates a different parent and new children. A duplicate poll after a committed claim does not mint or deliver that target again. A response lost after commit produces an eventually unknown result; job-ID deduplication is useful but does not establish exactly-once execution across crashes.

These are manual jobs: do not insert `script_dispatch_links` or borrow autonomous approvals. Those links drive scheduled-script signal/metric hooks (`portal/public/api/jobs.php:345`), and the scheduler deliberately uses `created_by=NULL` plus approved snapshots (`portal/cron/script_dispatch.php:115`). Preserve those existing contracts.

### Reconciliation without a connected computer

Add a CLI-only `portal/cron/script_run_reconcile.php`, following the existing active-tenant fan-out pattern in `portal/cron/script_dispatch.php:59`. Once per minute, page through due runs, take the same locks, close past-deadline intents, converge received outcomes, and expire short running child waits according to the existing short-job timeout. It never creates/replays jobs. A worker crash is retried idempotently on the next tick; no browser page load mutates results.

The agent's normal GET timeout sweep remains, and a new run result handler folds actual receipts promptly. The cron is essential: a computer that never returns must not leave the page waiting forever. A delayed cron cannot authorize late delivery because claim independently compares the database time to the deadline. Already-delivered work can wait behind the agent's execution gate and start later: a strict process-start deadline would require a separate polling-agent protocol change. If reconciliation is delayed, show the last refresh and pending/unknown evidence honestly; no fabricated success.

## 6. Pilot, cancellation, expiry, and retries

### Optional pilot

The review step offers “Try on one computer first”, unchecked by default. The user chooses one compatible target, preferably online. Only that member is eligible in `phase=pilot`; the rest stay in the manifest with no jobs/reservations. An offline pilot displays its deadline and does not silently get replaced.

When a pilot result arrives, show its output and “Run on the remaining 23 computers”. There is no automatic promotion in v1. Release is a CSRF-protected, idempotent POST by a current authorized operator; record who released it and when. The original creator remains the execution actor. A failed or unknown pilot shows the evidence and leaves the choice to continue/cancel with the operator; releasing the rest does not rerun the pilot or override a selected Deny on an affected computer. The original run deadline does not reset at release. If it has passed, prepare a new run for the remaining computers with a fresh review instead.

### Cancellation and claim races

“Cancel remaining work” sets `phase=closed`, `close_reason=cancelled`, actor/time and all never-delivered target outcomes atomically. Expire any linked child that is still queued with `picked_at IS NULL`, retaining its cancellation reason in the target state. Do not write a nonexistent `cancelled` value into `jobs.status`.

Cancel and claim compete for the same tenant lock. If cancellation commits first, no further child is admitted. If claim commits first, that child may execute: the response says, for example, “18 cancelled; 2 already sent and awaiting results.” There is no remote process-stop message in this protocol. Do not label an already-delivered script “Stopped” or suggest its changes were undone. Real results continue to update its row after cancellation.

The feature uses polling only. The generic service requeue path at `portal/public/api/svc/job_requeue.php:68` must reject a linked script-run child rather than clearing `picked_at` and redelivering it. Check this association before changing any state. Audit an attempted unsupported requeue; leave the actual outcome unchanged. Real-time dispatch and native claimant routes must never adopt a run child.

### Evidence-based result vocabulary

| Evidence | Shown to the person | Retry selection |
|---|---|---|
| Eligible manifest member, no recorded job | Waiting for check-in / Waiting for a slot / Waiting for pilot release | Not a failure; cancel or wait. |
| Deliberate incompatible/offline exclusion | Skipped, with a reason | Not selected by “Run again on failed”. |
| Deadline or cancellation before delivery | Expired before starting / Cancelled before starting | Separate “Not started” filter; may prepare a new run explicitly. |
| Claimed job, result not received within normal window | Sent, waiting for result | Not selected by failed-only retry. |
| `done` and integer exit 0 | Succeeded | Never selected by failed-only retry. This proves a script exit, not every intended business outcome. |
| `error` with a reported exit, or `done` with a nonzero exit | Failed, with exit code and output | Included in failed-only retry. `-2` is the current runner's five-minute timeout; `-3` is its launch/exception failure. |
| Terminal status with NULL exit | Finished without an exit code; outcome unknown | Not silently treated as success or definite failure. |
| `expired` with `picked_at` set, no terminal receipt | Result unknown; no result returned in time | Excluded from failed-only retry; an explicit separately reviewed new run is possible under Allow. Never automatic replay. |
| Recorded child ID missing from jobs | Result unavailable, with any preserved summary | Never converted back to pending or recreated. |

Run headers show totals for succeeded, failed, unknown, waiting, skipped, and not started. Every manifest member is in exactly one category. Completion means no pending intent or normal result wait remains; “Finished with unknown results” is different from “All succeeded”. `jobs.status=running` begins at server claim, so the UI must not claim precise process start time. Show “Sent at” for `picked_at`.

The Windows legacy result route currently accepts expired rows without distinguishing never-delivered expiry (`portal/public/api/jobs.php:321`). For linked run children, enforce a non-NULL committed delivery marker and the original installation/tenant binding before any output write. An unsolicited receipt cannot turn a cancelled, never-started child into a success. Accept late real receipts for previously delivered children after the parent deadline/cancellation, and recompute summaries. Identical receipt retries return success without duplicate audit; conflicting terminal receipts preserve the first receipt and record the conflict.

For v1, `api/svc/job_result.php` must return 409 “Polling result required” for a linked run child before any generic result write, following the existing polling-only precedent at `portal/public/api/svc/job_result.php:51`. Its current generic writer changes `delivered_via` to real-time (`portal/public/api/svc/job_result.php:59`), which would destroy the run's channel provenance. Polling run results remain on the authenticated polling route. This is a protocol boundary, not another operator permission prompt.

“Run again on failed” creates a review for the failed subset using the **original frozen script**, new request key, new deadline, current operator and current target validation. Persist `retry_of_run_id`; the original run and output stay intact. Show that the library script may since have changed and offer a separate explicit choice to use its latest version. Revalidate the failed subset on submission so a late success can be shown as a changed selection instead of rerun blindly. Unknown, skipped, cancelled, and never-started targets require an explicit selection from their own filters. No background retry of a script execution is part of this design.

## 7. Entry points and results wireframes

All numbers and names below are synthetic. Reuse Milepost's existing tokens, focus styles, tabs, and table/phone patterns. Use one filled action per step, sentence case, 14px body text, visible control borders, and 44px phone targets. Preserve shared `assets/w365/` files unchanged. Show local dates with timezone context; keep UTC in storage/export. Do not expose database IDs, hashes, raw state enums, or migration details in the ordinary user flow.

### Entry points

- **Fix library:** “Run on computers...” beside each runnable saved script (`portal/public/automation.php:645`). A non-runnable artifact has explanatory text instead of an executable action. Imported community/built-in scripts enter through the saved library; this feature does not skip an import/review by executing a remote catalog item directly.
- **Computers:** add selection checkboxes to `portal/public/computers.php:85` and its phone renderer, plus a selection bar. Keep all existing data attributes used for filtering/live refresh. Do not make every row click toggle selection; row links still open the computer.
- **Client page:** “Run script on computers...” in the existing dashboard action area (`portal/lib/client_dashboard.php:321`), prefilled to that exact tenant-owned client. Offer “All computers of this client” and exclusions on the next page.
- **History:** add “Script runs” within Scripts and fixes using its existing tab/navigation helper. Link each run's child from the computer's recent-command list (`portal/public/agent.php:1325`) to the aggregate page when the parent belongs to the current tenant. Keep manual one-computer runs working.

### Choose computers

```text
Scripts and fixes / Fix library
Run Clear the DNS cache on computers
Windows PowerShell    Runs with administrator rights

Client [Cedar Studio v]  Site [All v]  Group [All v]
Search computers [                    ]  Status [All v]

[ ] Select these 20 rows    Select all 24 matching computers
    Computer          Client         System      Last seen
[x] Front desk        Cedar Studio   Windows     Online
[x] Design laptop     Cedar Studio   Windows     2 hours ago
[ ] Design Mac        Cedar Studio   Mac         Online
    This saved script requires Windows

24 selected    22 compatible    2 cannot run this script
Clear selection                              [Review run]
```

### Review and optional pilot

```text
Review your run
Clear the DNS cache
22 Windows computers at Cedar Studio
2 computers will be skipped: this script requires Windows

Offline computers
(o) Wait for them to check in   ( ) Skip those offline now
Send waiting work within [24 hours v]
Nothing more is sent after tomorrow, Nov 16, 10:00 AM Pacific
Scripts already sent may start or finish later

[ ] Try on one computer first   Computer [Front desk v]
More options: up to [10] computers at a time
View script

Back                               [Run on 22 computers]
```

The count on the submit button is the runnable set, and the results page still accounts for all 24 selected computers. If pilot is selected, change the filled action to “Run on Front desk first”. Do not stack another confirmation dialog after this review unless Frank explicitly enables the optional large-run policy.

### Run results

```text
Scripts and fixes / Script runs
Clear the DNS cache
Started by Alex Chen today at 10:00 AM Pacific
24 computers selected    Stop waiting tomorrow at 10:00 AM

12 succeeded   2 failed   1 unknown   7 waiting   2 skipped
[==============----------------]
Updated just now                         Cancel remaining work

All (24) | Failed (2) | Unknown (1) | Waiting (7) | Skipped (2)
Search computers [                    ]   Client [All v]
Computer        Client         Result               Exit    Output
Front desk      Cedar Studio   Succeeded              0      View output
Design laptop   Cedar Studio   Waiting for check-in   --     --
Office PC       Cedar Studio   Failed                  1      View output
Accounts        Cedar Studio   Result unknown         --     View details

[Run again on 2 failed computers]                 Export results
```

On a pilot run, put the pilot result/output above the table and replace the filled retry action with “Run on the remaining computers”. On failure/unknown, explain that evidence in plain text. For cancellation, show its actor/time and any already-sent work still awaiting a result.

Output opens in an accessible details panel or separate page with computer, script, sent/finished times, exit code, escaped plain-text output, Copy and Download. Load one output on demand rather than every child's potentially large payload. The API caps output at approximately 1 MB and appends a truncation marker (`portal/public/api/jobs.php:299`); display that marker and do not promise complete logs. Render via `e()`/textContent, never HTML. Keep NULL exit codes distinct from zero.

Poll progress every five seconds while visible and active, then back off when hidden/settled. Preserve the last successful snapshot during network errors; show “Could not refresh” with Retry, never replace it with zero rows. Return 404 for an inaccessible run. Use an accessible live region for summarized changes without moving focus or announcing every table cell. Provide a server-rendered refresh path without JavaScript.

At 390px, replace the wide results table with stacked computer rows, labelled values, and full-width actions; no page-wide horizontal scroll. Preserve checkbox focus and selection through filter/refresh changes. Include keyboard-only selection, indeterminate select-all, count announcements and focus return after output closes. High contrast and reduced motion must retain status text and focus indicators.

### Export

Offer a UTF-8 CSV summary with run/script name, original client/computer name, human-readable state, reason, nullable exit code, created/sent/finished UTC timestamps, and output availability. Export the current filter or all rows, labelled explicitly. Use a consistent read snapshot and state its generated-at time. Quote fields correctly and neutralize spreadsheet formulas in untrusted names/reasons beginning with `=`, `+`, `-`, `@`, tab, or carriage return; emit validated numeric exit codes as numbers. Full output is a separate authorized plain-text download per computer, not a giant CSV cell. Send private/no-store responses and never put output into a public URL. Audit export actor, run, scope and row count without copying output into the audit log.

## 8. Audit and attribution

Use the existing `audit_log` and `mp_audit_write()` with the same transaction PDO, explicit tenant, and `tenantColumnRequired=true` (`portal/lib/bootstrap.php:175`). The existing wrapper can fall back to tenant-less storage, so it is insufficient for a new run's atomic required audit. Keep detail within 512 characters (`portal/db/schema.sql:209`); link by run/job identifiers rather than embedding scripts, target lists, output or credentials.

| Event | Person/device attribution and detail |
|---|---|
| `script_run_created` | Creating user, tenant, parent ID, script ID/version/hash, selected/runnable/skipped counts, offline deadline, optional pilot. |
| `script_run_dispatched` | Original execution actor in the child and detail, claimed computer, parent/job IDs, snapshot hash, system delivery time. One per actual child. |
| `script_run_released` | Current person who released the remainder, original creator, pilot job/result summary, remaining count. |
| `script_run_cancelled` | Cancelling person, parent, counts cancelled before start and already delivered. Repeated cancellation is a no-op, not another transition event. |
| `script_run_target_closed` | System actor for expiry/assignment/authority/compatibility changes; original parent/actor reference, computer, controlled reason, and whether delivery occurred. |
| `script_run_result` | Authenticated computer polling receipt, parent/job, reported status/exit, first receipt time; no claim that a human supplied the result. |
| `script_run_retried` | New submitting person, source/new parent IDs, confirmed-failure subset and script hash. |
| `script_run_exported` | Exporting person, parent, chosen filter, row count, generated-at time. |
| `script_run_settled` / `script_run_late_result` | System/receipt actor, aggregate counts and whether a late receipt changed a previously unknown row. |

Creation, dispatch, release and cancellation must not commit without their audit row. A run receipt's job/result-state/audit writes also commit atomically; retrying an identical persisted receipt is idempotent. Reconciliation repairs derived state after a crash using actual job evidence, never by inventing receipts. Do not duplicate or alter unrelated legacy audit events. Retain the identity snapshots when a user is deleted, and keep system activity distinct from the person who originally instructed execution.

## 9. Agent impact and bounded integration surface

No agent update is needed for this first capability. `agent/EightWestAgent/JobRunner.cs:19` executes these scripts as the service account/SYSTEM; its `ExecGate` at line 28 serializes polling and real-time execution. It runs PowerShell/cmd at line 34, merges stdout/stderr, and applies a five-minute process timeout at line 107. `agent/EightWestAgent/Worker.cs:1465` invokes it and posts status, exit and output. Keep this exact wire shape.

Do not advertise custom script timeout, live streamed output, an execution-start acknowledgement, reliable process-tree termination, or remote cancellation: those require separate agent work. A lost result remains unknown even if a timeout normally kills the launched process. Windows-only script support is established by both `portal/lib/scripts.php:324` and `portal/lib/capabilities.php:262`; native Linux/Mac operations at `portal/lib/capabilities.php:287` are not an arbitrary Bash runner.

| Planned location | Responsibility |
|---|---|
| `portal/lib/script_runs.php` and focused pure helpers | Scoped selection, snapshots, role checks, idempotency, admission budgets, phase transitions, result fold, CSV. |
| `portal/lib/jobs.php`, `portal/lib/repair_execution.php` | Nullable parent option and narrowly attributed operator admission/claim; preserve existing callers and Allow/Deny behavior. |
| `portal/public/api/heartbeat.php`, `portal/public/api/jobs.php` | Pending-intent hint; transactional lazy child creation/claim; scoped receipt handling. |
| `portal/public/api/svc/job_requeue.php`, `portal/public/api/svc/job_result.php` | Refuse linked run children on these service routes; preserve polling provenance and prevent redelivery. |
| `portal/cron/script_run_reconcile.php` | Tenant-scoped deadline/unknown/aggregate convergence without remote execution. |
| `portal/lib/tenancy.php`, tenancy test/scanner definitions | Register the new tenant-owned parent; ensure suspended/closed tenants cannot start pending work. |
| New run pages/API/assets; `automation.php`, `computers.php`, `client_dashboard.php`, `agent.php` | Shared entry flow and results/history; no duplication of execution logic in page handlers; scope existing child history to its parent tenant. |
| Migration, schema and operational docs | Additive storage, reconciliation schedule, rollout/rollback, truthful permission and platform documentation. |

Release must install schema and all admission/result hooks together before the new UI can create runs. A missing required run table or helper yields a clear unavailable-feature error for new run operations; it must not fall through to unlinked jobs. Ordinary jobs with NULL association retain their behavior.

Rollback is not simply replacing PHP with a pre-feature version: that version cannot enforce parent deadlines/identity on a linked queued child. Stop new run submissions/admission, close never-started intents, expire and verify any unclaimed linked children, and let already-delivered work settle through the compatible receipt code. Keep the additive schema/history. Prefer a compatible forward fix while receipts are outstanding; do not drop storage or reset delivered jobs. Rehearse this alongside normal deployment health/rollback gates after separate release authorization.

## 10. Test and gallery plan

This section specifies future implementation qualification. None of these runtime tests was executed for this document-only task.

### PHP and repository checks

- Add pure tests for role matrix (including actual current admin-only behavior), allow/deny defaults, script/artifact compatibility, selection deduplication, 0/1/500/501 boundaries, null exits, all result categories, stable totals, pilot phases, deadline boundaries and retry selection. Test unknown results separately from known failures.
- Exercise real controller handlers with synthetic sessions: unauthenticated/viewer/tech/admin, CSRF failures, foreign run/client/site/group/agent IDs, missing scope, forged request hashes, changed script revision, expired review and accepted-key recovery. Verify output and exports use the same tenant boundary.
- Extend `portal/tests/jobs_lib_test.php` for the new optional association and prove existing INSERT shapes are unchanged. Extend capability, operator/repair, scheduled-script and service-route tests rather than weakening old assertions to fit a new bypass.
- Test escaped output and Unicode names, NULL versus 0 exits, formula-safe CSV, audit failures rolling back mutations, receipt retry/conflict handling, unavailable storage versus a legitimate empty list, and preserved target summaries after child deletion.
- Run PHP syntax checks and existing repository/tenancy scanners. Add explicit new tests to `.github/workflows/ci.yml:56`; the CI lists PHP tests individually, so adding a file alone does not run it.

### MySQL integration and races

Use a disposable MySQL 8 schema with two synthetic tenants and genuine InnoDB transactions, following `portal/tests/script_dispatch_mysql_test.php:19`. No real computers execute jobs. Add migration and run-lifecycle tests to the existing MySQL job at `.github/workflows/ci.yml:224`.

Required cases:

1. Upgrade populated old tables and create a fresh schema; verify NULL legacy jobs, FK types/names, indexes, no enum change, multiple legacy jobs per agent, unique child association, and interrupted migration resume instructions. Measure migration and parent JSON update costs at the 500-target boundary.
2. Two create requests with the same key produce one parent/audit. Different hash/actor does not adopt it. Inject failure after parent insert/audit and around commit; recover by the same key.
3. Two polling workers for one target produce at most one child and one reservation. Fail after INSERT, association, dispatch-count change, reservation or audit: all roll back. Fail after committed delivery: no replacement or automatic replay.
4. Many independent connections contend for run/tenant capacity and the rolling-minute quota. Count actual committed claims; include active children of a cancelled parent. Short windows expiring release dispatch capacity but leave unknown evidence intact. Verify selection fairness and no starvation from skipped/busy intents.
5. Deterministic barriers force cancel-versus-claim, deadline-versus-claim, account revocation, tenant suspension/reclaim, client move, archive, re-enrollment, Stop, capability change and script-edit-versus-create races. Each outcome matches the transaction that won; no payload escapes after a losing claim.
6. Offline intent waits without a repair reservation, then claims after heartbeat. Never-returning targets expire via cron. Delayed cron cannot permit late claim. Offline pilot does not release the rest; pilot release is idempotent and retains the original deadline.
7. Force user execution guard Allow and Deny with prior unknown work. Allow permits new independently authorized work; Deny preserves the user's chosen restriction on affected computers. Current busy work is still coordinated. No cross-fleet unresolved-history block.
8. Receipt tests cover wrong tenant/installation/job, never-delivered cancelled expiry, real late result after cancellation/deadline, duplicate and conflicting terminal results, job deletion and summary survival. Accept only legitimate polling receipts; reject service results/requeue of a linked child without changing its channel. Against the newer upstream head, prove the by-ID real-time claim neither adopts a run child nor invokes lazy creation.
9. Script edit/delete after accepted creation leaves frozen execution bytes unchanged; no accidental new approvals or scheduled-script signal links. Failed-only retry uses new IDs and original script bytes, excludes unknowns, and detects a late changed result.
10. Cross-tenant result/history/export access stays closed even after a device moves. Current computer job history must not expose an old tenant's linked run. Audit failure and result reconciliation cannot launder another tenant's output.

Container execution belongs only to a separately authorized CI/Coastline task with its own disposable schema/Compose project/unused loopback port and cleanup. The present brief forbids Docker and server access; it grants no test-host allocation. Do not start Docker Desktop or use production/old rollback containers. Rehearse live check-in and script completion on an explicitly allocated synthetic/test computer only in the later implementation/release workflow.

### Browser behavior and gallery states

Extend the existing Playwright workflow (`.github/workflows/browser.yml:37`) and computer-list/run coverage (`.github/workflows/browser.yml:70`, `.github/workflows/browser.yml:96`). Test actual POST/controller behavior as well as rendered fixtures: all three entry points, selection persistence across filters/pages, script change at submit, double-click/lost-response recovery, pilot release, cancellation race message, failure-only retry, output loading/copy/download, export, refresh failure/recovery and keyboard navigation. Verify there is no new third-party frontend dependency.

Add deterministic synthetic seeds/states in `portal/tests/screens_gallery_seed.php`, its DB/stubs, and `portal/tests/screens_gallery.mjs:197`. Capture at 1440px and 390px in light and dark; the current common gallery views at `portal/tests/screens_gallery.mjs:74` include desktop light/dark and mobile light, so add mobile dark explicitly for these states. Exercise high contrast, reduced motion, focus and 200% zoom separately. Run the existing overflow/button/table checks.

| Gallery group | Required states |
|---|---|
| Entry/selection | Library runnable/artifact rows; zero computers; all matching; mixed clients; site/group; 501 selected; hidden selected rows; all incompatible. |
| Review | Online-only; mixed offline; skip offline; 24-hour wait; optional pilot; large count with default guidance; stale selection/script correction. |
| Active run | Partial successes; many waiting; rate-limited; offline pilot; pilot success/failure/unknown; waiting for release; cancellation with already-sent work. |
| Outcomes | All succeeded; mixed failure; no computers started; all skipped error before creation; delivered unknown; late result; output truncated/unavailable; NULL exit. |
| Access/errors | Admin; tech before/after the explicitly accepted permission expansion; unadmitted viewer; foreign run; schema unavailable; refresh failure preserving existing rows. |
| History/export | Empty history; multiple runs with long synthetic names; filtered failed subset; linked retry; export menu; output panel with long lines and malicious-looking text. |

Review actual renders before integration. A screenshot is UI evidence, not proof of tenant isolation, migration safety, agent completion, or customer acceptance.

## 11. Five shippable PR slices

Each slice has its own documented behavior and validation. These are a future plan; this task opens no PR. Do not expose a half-working execution button between slices.

| PR | Deliverable | Shippable boundary and checks |
|---|---|---|
| 1. Storage and scoped run foundation | Additive migration, fresh-schema parity, tenant registration, snapshot/role/result helpers, audit contracts and migration/rollback docs. | No run-producing route exposed yet. Existing jobs unchanged. PHP/tenancy checks and real MySQL migration/idempotency tests. Applying the migration still needs Frank's release approval. |
| 2. Complete admin run from Fix library | One-client explicit selection, review/create, lazy admission, heartbeat hint, result/service/requeue hooks, existing-history tenant scoping, reconciliation, cancellation, offline deadline, basic aggregate/per-computer output and history. | First usable end-to-end capability; ship only with all admission/receipt hooks, reservation handling and rollback rehearsal. Existing agent binary; synthetic claim/cancel/expiry/race tests plus browser/gallery render. |
| 3. Selection everywhere and agreed role parity | Site/group/filtered/all-client selection, computer-list multi-select, client-page entry, multi-client counts; technician execution only if the role proposal is explicitly accepted. | Every entry uses the same resolver and frozen manifest. No auth-role enum migration or raw-command permission expansion. Cross-tenant and selection/UI tests; update role documentation and the single-computer saved-script route only if same-role parity is explicitly included in that decision. |
| 4. Optional pilot and continuation | Pilot selection, held remainder, pilot output, explicit release, failed/unknown pilot messaging and attribution. | All-mode runs still work unchanged. No automatic promotion and no deadline reset. MySQL release/cancel races and full pilot gallery. |
| 5. Result follow-up and exports | Failure/unknown/not-started filters, failed-only new run with original snapshot, linked history, CSV summary, per-computer output download, complete accessibility/responsive/error polish. | Earlier run data remains readable. Retry cannot mutate/replay the source run; export tenant scope/formula escaping and late-result cases qualified. Complete operator/operations guide and acceptance evidence. |

Decisions for the coordinating review: accept or retain admin-only saved-script execution; accept the proposed resource/deadline values; keep typed confirmation absent unless explicitly requested; confirm the bounded parent-JSON tradeoff; and obtain Frank's migration approval at the eventual release. None is resolved by silently changing production or by treating the older audit's assumptions as current code.
