# Run a saved script on many computers

Design proposal, Revision 4, 2026-11-15. Brief 4 authorizes PR 1's schema, dormant helpers and tests only; this document does not enable execution.

Numbered source references retain the review baseline `154cbf9751ab612d4174b6bc75c24862931ea943`, including #973 and #974, unless otherwise labelled. The assigned worktree/branch is `D:/projects/_worktrees/codex/mp-multi-run`, `codex/mp-multi-run`, HEAD `65162439abbceb1d87c4254c45ff7787b6fa97f8` (Revision 3, committed by the coordinator). Earlier briefs' read-only Git-metadata fallback still applies; no merge is retried. Local `origin/main` was `84b19aac122a65a7a6b0a71a9d03f234413f2943` at inspection. PR 1 adds no job-path integration; the coordinator still owns reconciling source with current main. Release/config references in §9 were also read from this checkout. No server connection, migration application, container, commit, or push is authorized here.

## 1. Recommended shape and current behavior

Add a tenant-owned **script run** with a frozen script and one indexed `script_run_targets` row per selected computer. Give it a results page. Reuse `jobs` for actual execution and output, adding a nullable parent reference to that table. Save the selection immediately; materialize a child job when its computer polls and a delivery slot is available. Offline and pilot-held computers therefore do not acquire execution reservations prematurely.

A run with N eligible computers has N execution intents and at most N ordinary child jobs. Skipped, cancelled, or expired selections retain their target rows without fabricated jobs. Heartbeat and claim read indexed target rows, never a fleet-sized target JSON document under the tenant lock. This second table replaces the original parent-JSON proposal as requested in brief 2.

The first implementation supports saved Windows PowerShell and Command Prompt scripts. It changes the portal, agent-facing PHP handlers, and a server reconciliation task; it requires no Windows agent protocol or binary change. Mac/Linux arbitrary saved scripts are a separate capability project.

### Findings that affect the design

| Current source | Consequence |
|---|---|
| `portal/public/agent.php:152` and `portal/public/agent.php:1306` restrict the saved-script POST and card to `admin`. | Frank decided on 2026-11-15 that admins and technicians may run saved scripts on one or many computers with identical limits. Implement the permission change in its own PR T (§2 and §11); current source has not yet gained it. |
| `portal/lib/auth.php:394`, `portal/lib/auth.php:747`, and `portal/db/schema.sql:18` admit admin/tech, with no local viewer role. | Do not map an external viewer to tech. Adding a general viewer role is outside this feature's small migration. |
| `portal/public/automation.php:612` renders Fix library; its row actions at `portal/public/automation.php:645` are Schedule, Edit, Share, Delete. | Add the requested Run on computers action here. The older audit's collapsed layout is not the current layout. |
| `portal/lib/scripts.php:317` loads a saved script, permits only `powershell`/`cmd`, calls `mp_job_insert()`, and increments its run count. | Extract/use the same script validation, but execute the run's frozen bytes rather than refetching a possibly edited script for every computer. |
| The `queue_job` page action is at `portal/public/agent.php:109`; the canonical row writer is `portal/lib/jobs.php:70`; real-time dispatch is in `portal/lib/job_dispatch.php:30`. | There is no separate `queue_job()` library function to build around. New children use the canonical writer with durable polling. |
| `portal/lib/jobs.php:119` locks the active tenant and current computer; `portal/lib/jobs.php:176` checks the capability contract. | Preserve these checks at actual job creation, not only in the selection UI. |
| `portal/lib/jobs.php:220`, `portal/lib/manual_admin_commands.php:19`, and `portal/lib/repair_execution.php:202` coordinate operator execution and reservations. A reservation currently expires after 300 seconds (`portal/lib/repair_execution.php:224`). | A 24-hour offline queue cannot be implemented by eagerly creating 24-hour-old reservations. Manual actor provenance and Allow/Deny preferences must survive delayed delivery. |
| `portal/public/api/jobs.php:75` locks tenant/computer before claiming; `portal/public/api/jobs.php:247` changes queued to running. | Claim is the atomic boundary between cancellable intent and potentially executing work. It is not an agent acknowledgement that a process started. |
| `portal/public/api/jobs.php:56` expires short running jobs; `portal/public/api/jobs.php:330` accepts late real results for running/expired jobs. | Expiry after delivery means an unknown outcome, not proof of failure or permission to replay. |
| `portal/db/schema.sql:124` defines jobs and output; migrations live in `portal/db/migrations`, not `portal/sql`. | Keep the existing job types and status enum. Add the migration to the actual migration directory in a later PR. |

The original need is documented in `D:/projects/_worktrees/claude/uiux-20261109/spec/audit/milepost-B-fleet-management.md:113`. Vocabulary and presentation follow `D:/projects/_worktrees/claude/uiux-20261109/spec/DESIGN.md:106`: computer, client, Scripts and fixes, Fix library. Its original redesign instructions to commit/push do not apply to this no-commit/no-push assignment.

### Required integration with #973 and #974

This revision incorporates PR #973 (`c814928b`, unified native computer page) and PR #974 (`154cbf97`, real-time wake-up/portal claim), read from the pinned source above. The checkout remains at the coordinator's Revision 3 design commit; source integration is still the coordinator's responsibility.

`portal/public/api/jobs.php:34` has a separate `GET ?job_id=N` path before ordinary polling. `portal/lib/job_rt_claim.php:51` only hands out real-time-delivered running jobs (predicate at line 75). The service requeue route also requires `delivered_via='realtime'`, and the agent records polling IDs atomically before execution. Preserve those changes. Implement lazy run admission in the ordinary polling branch only; add an explicit linked-run refusal to the by-ID helper, even if a corrupted row claims a real-time channel. A by-ID wake-up must never create or adopt a run child. Keep run children `delivered_via='poll'` through result handling so a service receipt cannot make them eligible for real-time requeue.

The native-page change does not add a Mac/Linux saved-script runner, and neither change introduces a viewer role or changes the admin-only saved-script POST. Preserve the native page routing and security headers while adding the Windows saved-script entry. Before implementation, recheck the head and coordinate overlapping job-claim/UI files with their integration owner. These are source findings, not evidence of a deployed agent version or production release.

## 2. Users, roles, and proposed limits

All permissions are within the authenticated user's tenant and existing account/device access. A client is a business inside that tenant; it is not a substitute for the tenant boundary.

| Person | Current saved-script execution | Decided execution behavior after PR T |
|---|---|---|
| Admin | Allowed on one computer | Preserve today's single-computer saved-script path and its existing approval behavior. The new run workflow (including a one-target selection within it) requires a currently approved, non-AI-pending catalog script; 1-500 compatible computers, results/output, release, resume, cancel, retry and export. Script management stays admin-only. |
| Tech | Refused by the current saved-script route | Frank's “Yes, techs too” decision permits saved-script execution on one or many computers, using the new run service with the same limits as admins. The coordinator's approval ruling requires a currently approved, non-AI-pending script for every technician run. Results/output and run controls are allowed; script text is readable after PR T; management and raw commands remain admin-only. |
| Viewer | No admitted local operator role | No run, release, retry, cancel, output, or export route is granted by this project. If a separately authorized viewer role is introduced, propose tenant-scoped progress summaries only, with output/export permissions decided there. Test that external viewer roles remain unadmitted. |

Use a single server-side `script_run_can_execute()` decision for all new linked runs across creation, pilot release, resume, retry, mint, claim, and UI controls. The admin-only legacy single-computer path is the explicit exception above, not a way for technicians or multi-run callers to bypass this predicate. Re-read the creating account's current tenant, active status, and admitted role at each delayed claim. Changing admin to tech retains saved-script authority after PR T; removal, deactivation or loss of both admitted roles closes pending work as “Access changed”. Completed evidence stays visible to authorized colleagues.

### Library approval and version contract (H1)

For **create, retry, resume, release, mint and claim**, lock/re-read the script from the permitted catalog (`tenant_id=current tenant OR tenant_id IS NULL`, as at `portal/lib/scripts.php:213`), its current tenant-owned approval decisions, and its material fingerprint. Use `automation_approval_ai_blocked()` (`portal/lib/automation_approval.php:271`) and require `automation_approval_script_state(...) === MP_APPROVAL_APPROVED` (`portal/lib/automation_approval.php:284`). Thus rejected, unreviewed, stale, malformed, missing approval storage and AI review pending all refuse admission. This is the same **script eligibility** required by automation at `portal/lib/repair_execution.php:316`; interactive runs do not acquire automation/schedule enablement or maintenance-window requirements. This is the coordinator's explicit ruling, not an added discretionary execution guard.

Require both the current exact-body SHA-256 and the material approval fingerprint (`portal/lib/automation_approval.php:104`) to match the frozen values. The latter includes version, language, platform, risk and AI/review provenance, so unchanged bytes alone cannot preserve a stale approval. Freeze the approval decision ID, approver identity/display name and time for display/audit; recheck current approval at every admission boundary rather than treating that historical stamp as authority. An idempotent lookup of an already-created run may return its historical URL even after withdrawal, but cannot admit another child.

- **Deleted, inaccessible or currently rejected script:** close all never-delivered targets as `not_started/script_withdrawn`, displayed **“Not started: script withdrawn”**, and close further parent admission. Keep delivered jobs, output and late receipts. A failed deletion that leaves the catalog item in place is not a withdrawal. Later reapproval does not reopen this closed run.
- **Edited/hash or fingerprint changed, AI-pending, stale/unreviewed approval:** hold admission with a visible script-version/review reason, leaving the original deadline in force. Resume/release cannot bypass it. Missing storage shows “Script approval unavailable”; do not mislabel a query failure as deletion. No frozen snapshot remains executable merely because it was approved in the past.
- **Explicit “Use the latest version”:** refresh review and require that exact current version to be approved and not AI-blocked. Create a new run with newly frozen bytes, approval and targets; never rewrite an accepted run's snapshot. For continuation, select only the old run's never-delivered remainder and atomically close that remainder as superseded when accepting the successor. For retry, use only currently failed targets (§6). A second edit during review requires another refresh. This is the explicit version-change exception, not a floating “always latest” choice at claim.

PR 2a-ii must integrate withdrawal with `script_delete()` / `script_delete_routed()` (`portal/lib/scripts.php:283`, `portal/lib/scripts.php:291`) and rejection (`portal/lib/automation_approval.php:838`). These paths must take tenant → affected runs → targets before acquiring library/decision and job locks; refactor the script-decision branch's present subject-first order (`portal/lib/automation_approval.php:856`) before adding a run callback. Revalidate affected runs after locking the tenant; never enter a run callback while holding a script lock acquired first. For tenant-owned scripts, claim holds the script and decision range through commit with `FOR UPDATE`. For a built-in (`tenant_id IS NULL`), use **`LOCK IN SHARE MODE` / `FOR SHARE` on both the script and the current tenant's decision range**, then re-check current approval, body hash and fingerprint immediately before commit. The existing helpers (`portal/lib/automation_approval.php:733`, `portal/lib/automation_approval.php:761`) always use `FOR UPDATE`, so 2a-ii needs an explicit shared-read variant rather than calling them unchanged for built-ins. Claims for different tenants can then share the catalog read. Keep `FOR UPDATE` for changed rows, including edit/reject/delete and tenant-owned run-count updates. Do not upgrade the shared built-in lock to update a global run counter in the claim transaction: count linked built-in dispatches from committed targets; any later counter maintenance uses its own short exclusive transaction. Whichever transaction commits first determines whether a child was already delivered. Cron catches out-of-band catalog removal/rejection, and every claim independently refuses it even before cron updates the visible rows. Built-in maintenance must serialize affected tenants in ascending ID order before touching shared script rows; ordinary tenant operators cannot edit/delete built-ins. See the [MySQL locking-read contract](https://dev.mysql.com/doc/refman/8.0/en/innodb-locking-reads.html).

### Script body visibility (M3)

**Frank decided on 2026-11-15 that technicians may see script text.** PR T grants technician read access to saved and frozen script bodies and exact latest-version text differences within their existing tenant/account access, alongside the name, description, version, SHA-256, language/platform/risk and approval attribution. Management (edit, share, delete), raw command entry and arbitrary-body execution remain admin-only. Reading a script does not authorize an unapproved or changed version to execute. PR 2a-ii changes this design wording only; permission code stays unchanged until PR T.

### PR T: exact technician-access changes and tests

PR T is a separate permission PR after the storage, hooks and first complete run UI (PRs 1, 2a-i, 2a-ii, 2b). Those earlier slices retain an admin-only execution predicate; T makes the approved role change in one reviewable diff. Reuse run storage for technician single-computer execution, so a technician never gets an arbitrary-body exception. Preserve the admin's existing single-computer route/behavior; new linked runs use §2's stricter approval rule regardless of role or target count.

| Source seam | Required change in PR T |
|---|---|
| `portal/public/agent.php:152`, `portal/public/agent.php:1306` | Admit active techs to the saved-script card/POST only through `script_run_create_single()`, with approved catalog ID, CSRF and server-prepared idempotency key, never POSTed body/role/actor. Link to its run result; do not promise an immediate child ID. The admin branch preserves today's single-computer behavior. Keep raw `queue_job` (`portal/public/agent.php:109`) and its form admin-only; preserve native routing. |
| `portal/lib/scripts.php:317` and new `portal/lib/script_runs.php` | The technician singleton uses the frozen-script/target service, default deadline and budgets shared with multi-runs. Do not extend the existing unlinked `script_run_on_agent()` path to techs or change its admin/system/scheduled callers' contracts. Apply current role plus §2 approval checks for every linked create, resume, release, retry, mint and claim; admin-to-tech retains linked saved-script authority. |
| `portal/lib/manual_admin_commands.php:19`, `portal/lib/manual_admin_commands.php:27`, `portal/lib/manual_admin_commands.php:68` | Keep `manual_admin_command_assert_idle()` and `manual_admin_command_authorized()` fixed to admin for unlinked raw commands. Extract their current-user, suite-subject guard and active-work checks into an internal shared helper. The separate `manual_saved_script_command_assert_idle()` wrapper introduced in 2a-ii may admit admin/tech only after verifying the locked parent/target and its frozen script; change its previously admin-only role set in T. No public `allow_tech` flag and no broad replacement of the raw helper's `role='admin'` predicate. |
| `portal/lib/jobs.php:78`, `portal/lib/jobs.php:240` | 2a-ii adds a validated server-only `script_run_id` option and saved-run mint path. T qualifies that path for the creating technician. Require matching parent creator, target, language/body hash and `execution={kind:operator, subject_id:actual_user_id}`; preserve the option allowlist and the raw operator branch. Force a repair reservation for linked script children even when an unrelated rollout switch would skip legacy coordination. |
| `portal/lib/repair_execution.php:298` | 2a-ii dispatches a persisted linked job to `saved_script_command_authorized()` before the raw operator branch. T admits current admin/tech while verifying `jobs.created_by = repair_executions.subject_id = script_runs.created_by`, all links, current catalog/approval and frozen hashes, pre-delivery client/credential binding, Stop, full ExecGate busy check, and both creator and current admission actor's own guard (§6). At reserve time re-read the inserted canonical job; never trust a caller hint. Unlinked raw jobs retain their admin check. |
| `portal/public/automation.php:30`, `portal/public/automation.php:645`, new run controls | Expose the existing run-only row action/results controls to tech through the shared predicate. Keep Schedule/Edit/Share/Delete inside their existing admin checks and retain all management POST guards, including direct publish/edit/delete endpoints. No script editing, sharing, raw input, general viewer-role or scheduled-automation authority expansion. |
| New run review/detail, latest-version comparison and body read/download projections | In PR T, permit technicians to read tenant-accessible script text and exact differences. Keep current permission code unchanged in 2a-ii; retain admin-only management and raw command execution. Test both roles and foreign-tenant refusals. |

T must test actual controllers and durable claim, not only hidden buttons: admin and tech succeed for a saved tenant/built-in Windows script on one and many computers; both enforce 1/500/501, identical tenant budgets, CSRF and capability checks. Tech attempts to submit raw text, forge another creator/parent/target/hash, call management routes, run foreign-tenant scripts/computers, or act as an inactive/viewer account insert nothing. Between create and claim, test deactivation, removal, tenant/client move, Stop and Deny, plus admin-to-tech and tech-to-admin changes that retain valid saved-script authority. Mint and claim must both preserve the real technician audit identity.

Extend `portal/tests/manual_admin_command_mysql_cases.php:84` without weakening its raw-tech rejection; add linked saved-script cases through `portal/tests/repair_execution_mysql_test.php:477`, controller tests and new run MySQL tests. Prove a forged linked option cannot turn raw text into saved-script authority, a missing parent cannot fall back to the raw path, and the reservation re-read works before the target gets its job link. Browser/gallery tests show both roles' saved-script entry on Windows, tech management/raw controls absent, native pages unchanged, and one/many results readable. Wire each new PHP/MySQL test into CI.

Suggested operational values, to confirm during design review:

| Setting | Proposal | Meaning |
|---|---|---|
| Selection size | 1-500 distinct computers per run, for both execution roles | Bounds review and row creation. Explain a larger selection and offer to split it; never silently truncate or submit several runs. |
| Concurrent deliveries | Default 10 per run; selectable 1-25; maximum 25 across the tenant's script runs | Counts recent claimed children awaiting a result. This is a dispatch budget, not a promise about all processes on every computer. |
| Dispatch rate | At most 60 child claims per rolling minute per tenant | Limits sending, not physical process starts; other job categories retain their rules. |
| Result-wait slot | 360 seconds from committed delivery | Releases dispatch capacity after six minutes without a result. The five-minute script timer starts only after ExecGate is acquired; neither timer bounds delivery-to-start delay. Unknown is never a replay instruction. |
| Automatic admission pause | Initially 3 failed/unknown outcomes or 20% of evaluated outcomes, whichever occurs first | After every Resume or Pilot Release, pause at 3 new unknowns independently, or when new failures plus unknowns reach `max(5, ceil(2% of remaining targets))` and the ordinary threshold is met. §6 defines the epoch and floor. |
| Offline deadline | Default 24 hours; choices 1 hour, 4 hours, 24 hours, 7 days | Deadline for claiming/sending a child, measured from run creation. Already-delivered work may start or finish later; this is separate from the agent's execution timeout. |
| Large-run guidance | Show an inline scope summary above 50 computers | No additional approval by default. |
| Optional typed confirmation | If Frank explicitly chooses this policy, propose typing the selected count above 50 computers | Recommendation only, disabled/absent by default. Do not quietly add a mandatory permission guard. |

The normal “Run on 24 computers” submit is the user's execution instruction. It requires the script's existing approval eligibility (§2), not a new per-run Approvals-page visit or schedule activation. The feature's own default-off release switch is specified in §5 and §9. Preserve the current user-controlled execution guard: missing/unset means Allow, explicit Deny remains effective. Reuse Stop, account, tenant, platform and active-execution boundaries without adding a fleet-wide unresolved-history block.

## 3. Choosing computers

Use a two-step flow: **Choose computers** and **Review and run**. The script can be preselected from Fix library, or selected after entering from Computers/a client. Display name, description, version/hash, approval attribution, language, declared risk and “Runs with administrator rights”. Both execution roles may inspect frozen script text after PR T (§2).

Support these selection modes through the same server resolver:

1. **Client:** a client filter, individual checkboxes, and an explicit “All computers of this client” choice.
2. **Site or group:** select first-class `sites.id` or `device_groups.id` within the selected client. Group selection means that group's directly assigned computers in v1; label that clearly. Descendant groups are not silently included. Legacy free-text `agents.site` remains a separate visible site-text filter and is not treated as a first-class site ID.
3. **Filtered list:** reuse the Computers search/attention/online/client vocabulary. Select visible rows, or explicitly select all matches. Show “24 selected across 2 clients”, including selected rows hidden by a subsequent filter. Clear selection is always available.
4. **Explicit selection:** the computer list passes selected IDs through a CSRF-protected preparation POST. It cannot pass a tenant ID or trusted client/compatibility verdict. No execution occurs in this preparation step.

`portal/public/computers.php:19` provides the current tenant-scoped fleet query, `portal/lib/computer_list.php:133` supplies its display/search model, and `portal/lib/client_dashboard.php:139` resolves one tenant-owned client. The client agent reader at `portal/lib/client_dashboard.php:183` relies on a previously resolved client; do not copy its client-only predicate into a new execution endpoint. The new resolver explicitly checks both `a.tenant_id` and the requested client, and validates site/group ownership through `clients` as the current option queries do at `portal/public/automation.php:288`.

At review, resolve filters on the server into a deduplicated, sorted, explicit ID list. Store that review material in a bounded server session with a random request key and ten-minute review lifetime. At final submit, re-read those exact IDs and script revision under locks. Added computers do not join the run. Missing/reassigned computers or changed script bytes require a refreshed review with the difference explained; never silently substitute targets or execute the latest script. Connectivity changes are expected and follow the selected offline policy. Expired review material has no execution effect.

The accepted target rows store the explicit IDs, original client/site/group membership, computer names and credential fingerprint. Filters are provenance, not a live subscription. A later site/group change within the same original client does not retarget a frozen ID selection; a client/tenant reassignment, archive, re-enrollment or token reset prevents that intent from starting with a visible reason (§4).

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

Add `script_runs`, normalized `script_run_targets`, and nullable `jobs.script_run_id`. The parent holds the frozen script and run controls; each target holds immutable selection identity and its execution/result state. There is no target manifest or target-state JSON. This removes JSON membership searches and whole-manifest rewrites from heartbeat, claim and receipt transactions.

The following is the exact SQL for `portal/db/migrations/2026-11-15_multi_computer_script_runs.sql`, authored in PR 1 under brief 4. **Applying it still requires Frank's migration approval at release.** The idempotent wrapper checks the existing jobs column/index definitions and resumes a partially applied addition; it does not rebuild a correct existing index. Fresh-install definitions in `schema.sql` must match.

```sql
-- Multi-computer script runs, slice 1. MySQL 8.0.12+ / InnoDB.
-- Apply only in the approved stopped-portal deploy.sh --migrate window.
-- Down/rollback: retain these additive tables, nullable column and indexes.
-- Roll code back only while there are no linked jobs, or use compatible runtime
-- with admission disabled and preserve receipts/history. No destructive down SQL.
-- DDL commits independently. Reruns resume missing column/index additions; existing
-- jobs definitions are verified. CREATE IF NOT EXISTS does not validate table drift.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS mp_migrate_script_runs_20261115;
DELIMITER $$
CREATE PROCEDURE mp_migrate_script_runs_20261115()
BEGIN
  DECLARE prior_lock_wait BIGINT DEFAULT 60;
  DECLARE unique_parts INT DEFAULT 0;
  DECLARE status_parts INT DEFAULT 0;
  DECLARE index_definition TEXT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    SET SESSION lock_wait_timeout = prior_lock_wait;
    RESIGNAL;
  END;
  SET prior_lock_wait = @@SESSION.lock_wait_timeout;
  SET SESSION lock_wait_timeout = 60;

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
  script_description    VARCHAR(500) NOT NULL,
  script_version        INT UNSIGNED NOT NULL,
  script_language       VARCHAR(16) NOT NULL,
  script_platform       VARCHAR(32) NOT NULL,
  script_risk           VARCHAR(16) NOT NULL,
  script_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  approval_fingerprint  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  approval_snapshot_json JSON NOT NULL,
  script_body           MEDIUMTEXT NOT NULL,
  selection_json        JSON NOT NULL,
  target_count          SMALLINT UNSIGNED NOT NULL,
  offline_policy        VARCHAR(16) NOT NULL,
  concurrency_limit     TINYINT UNSIGNED NOT NULL DEFAULT 10,
  phase                 VARCHAR(24) NOT NULL,
  pilot_agent_id        INT UNSIGNED NULL,
  expires_at            DATETIME NOT NULL,
  released_by           INT UNSIGNED NULL,
  released_at           DATETIME NULL,
  paused_at             DATETIME NULL,
  pause_reason          VARCHAR(32) NOT NULL DEFAULT '',
  review_epoch          INT UNSIGNED NOT NULL DEFAULT 1,
  resume_sample_floor   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  admission_actor_id    INT UNSIGNED NULL,
  admission_actor_json  JSON NOT NULL,
  admission_revision    INT UNSIGNED NOT NULL DEFAULT 1,
  resumed_by            INT UNSIGNED NULL,
  resumed_at            DATETIME NULL,
  cancel_requested_by   INT UNSIGNED NULL,
  cancel_requested_at   DATETIME NULL,
  closed_at             DATETIME NULL,
  close_reason          VARCHAR(32) NOT NULL DEFAULT '',
  settled_at            DATETIME NULL,
  revision              INT UNSIGNED NOT NULL DEFAULT 1,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_script_runs_id_tenant (id, tenant_id),
  UNIQUE KEY uq_script_runs_request (tenant_id, request_key),
  KEY idx_script_runs_due (tenant_id, closed_at, expires_at, id),
  KEY idx_script_runs_history (tenant_id, created_at, id),
  KEY idx_script_runs_retry (retry_of_run_id),
  KEY idx_script_runs_catalog (script_id, tenant_id, closed_at, id),
  CONSTRAINT fk_script_runs_tenant_id FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_script_runs_created_by FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_released_by FOREIGN KEY (released_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_resumed_by FOREIGN KEY (resumed_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_admission_actor FOREIGN KEY (admission_actor_id)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_cancel_requested_by FOREIGN KEY (cancel_requested_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_script_id FOREIGN KEY (script_id)
    REFERENCES scripts(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_retry_of_run_id FOREIGN KEY (retry_of_run_id)
    REFERENCES script_runs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS script_run_targets (
  run_id                INT UNSIGNED NOT NULL,
  tenant_id             INT UNSIGNED NOT NULL,
  agent_id              INT UNSIGNED NOT NULL,
  client_id_snapshot    INT UNSIGNED NULL,
  site_id_snapshot      INT UNSIGNED NULL,
  group_id_snapshot     INT UNSIGNED NULL,
  agent_uid_snapshot    VARCHAR(128) NOT NULL,
  computer_name         VARCHAR(255) NOT NULL,
  client_name           VARCHAR(255) NOT NULL,
  credential_sha256     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state                 VARCHAR(24) NOT NULL DEFAULT 'pending',
  reason_code           VARCHAR(64) NOT NULL DEFAULT '',
  job_id                INT UNSIGNED NULL,
  job_status            VARCHAR(16) NULL,
  exit_code             INT NULL,
  sent_at               DATETIME NULL,
  slot_expires_at       DATETIME NULL,
  result_received_at    DATETIME NULL,
  result_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  admission_actor_json  JSON NULL,
  admission_revision    INT UNSIGNED NULL,
  finished_at           DATETIME NULL,
  review_epoch          INT UNSIGNED NOT NULL DEFAULT 1,
  last_considered_at    DATETIME NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (run_id, agent_id),
  UNIQUE KEY uq_script_run_targets_job (job_id),
  KEY idx_script_run_targets_parent_tenant (run_id, tenant_id),
  KEY idx_script_run_targets_agent_state
    (agent_id, state, last_considered_at, run_id),
  KEY idx_script_run_targets_tenant_slot
    (tenant_id, state, slot_expires_at, run_id),
  KEY idx_script_run_targets_tenant_sent (tenant_id, sent_at, run_id),
  KEY idx_script_run_targets_run_state (run_id, state, review_epoch),
  CONSTRAINT fk_script_run_targets_run_id FOREIGN KEY (run_id, tenant_id)
    REFERENCES script_runs(id, tenant_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

  -- Metadata-only append, separate from the potentially long index build.
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND COLUMN_NAME='script_run_id') THEN
    ALTER TABLE jobs ADD COLUMN script_run_id INT UNSIGNED NULL, ALGORITHM=INSTANT;
  ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND COLUMN_NAME='script_run_id'
        AND DATA_TYPE='int' AND COLUMN_TYPE LIKE '%unsigned'
        AND IS_NULLABLE='YES' AND COLUMN_DEFAULT IS NULL AND EXTRA=''
        AND GENERATION_EXPRESSION='') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='jobs.script_run_id definition mismatch';
  END IF;

  SELECT COUNT(*), GROUP_CONCAT(CONCAT(COLUMN_NAME, ':', NON_UNIQUE, ':',
      COALESCE(SUB_PART, ''), ':', COLLATION, ':', INDEX_TYPE, ':', IS_VISIBLE)
      ORDER BY SEQ_IN_INDEX SEPARATOR ',') INTO unique_parts, index_definition
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND INDEX_NAME='uq_jobs_script_run_agent';
  IF unique_parts > 0 AND (unique_parts <> 2 OR NOT (index_definition <=>
      'script_run_id:0::A:BTREE:YES,agent_id:0::A:BTREE:YES')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='uq_jobs_script_run_agent definition mismatch';
  END IF;
  SELECT COUNT(*), GROUP_CONCAT(CONCAT(COLUMN_NAME, ':', NON_UNIQUE, ':',
      COALESCE(SUB_PART, ''), ':', COLLATION, ':', INDEX_TYPE, ':', IS_VISIBLE)
      ORDER BY SEQ_IN_INDEX SEPARATOR ',') INTO status_parts, index_definition
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND INDEX_NAME='idx_jobs_script_run_status';
  IF status_parts > 0 AND (status_parts <> 4 OR NOT (index_definition <=>
      'script_run_id:1::A:BTREE:YES,status:1::A:BTREE:YES,picked_at:1::A:BTREE:YES,id:1::A:BTREE:YES')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='idx_jobs_script_run_status definition mismatch';
  END IF;

  -- One index build on normal upgrade; only the missing index on partial rerun.
  -- Never combine the INSTANT column append with this ALTER, or fall back to COPY.
  IF unique_parts = 0 AND status_parts = 0 THEN
    ALTER TABLE jobs
      ADD UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
      ADD KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
      ALGORITHM=INPLACE, LOCK=NONE;
  ELSEIF unique_parts = 0 THEN
    ALTER TABLE jobs ADD UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
      ALGORITHM=INPLACE, LOCK=NONE;
  ELSEIF status_parts = 0 THEN
    ALTER TABLE jobs ADD KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
      ALGORITHM=INPLACE, LOCK=NONE;
  END IF;
  -- Deliberately no jobs -> script_runs FK. Canonical later writers enforce links.
  SET SESSION lock_wait_timeout = prior_lock_wait;
END$$
DELIMITER ;
CALL mp_migrate_script_runs_20261115();
DROP PROCEDURE IF EXISTS mp_migrate_script_runs_20261115;
```

### Migration choice, integrity and actual outage (M1)

**Use the existing `deploy.sh --migrate` path (recommended), after Frank approves the migration and measured outage.** `deploy/deploy.sh:251` pauses jobs, sets the marker, stops the portal and drains work; `deploy/deploy.sh:258` then backs up the whole database, not just `jobs`. It applies SQL with `lock_wait_timeout=60` at `deploy/deploy.sh:262`, replaces/verifies files and restarts/health-checks the portal at `deploy/deploy.sh:265`. The SQL above uses the same 60-second timeout, replacing Revision 2's five-second override.

Portal downtime is **drain + whole-database dump/compression + DDL (principally the jobs index build) + file verification/restart/health checks**. Large `jobs.payload`/`jobs.output` text makes the table and dump large; it is not included in the new index keys, but representative history size and I/O still matter when building them. `LOCK=NONE` permits concurrent DML at the database level; the stopped portal cannot serve DML during this release path. Do not present “DML continues”, a metadata-only column append, or a short metadata lock as the outage estimate.

Keep the column append separate from the index build, with explicit algorithms. On eligible MySQL 8.0.12+ tables the append is INSTANT; unsupported formats must fail and be separately rehearsed, not silently use COPY. FK addition with checks enabled requires COPY, so do not combine it with the column. See the [MySQL 8.0 online DDL operations reference](https://dev.mysql.com/doc/refman/8.0/en/innodb-online-ddl-operations.html).

**Choose no FK on `jobs.script_run_id` for v1.** Enforce the association in the one canonical mint transaction, every claim/result reader, and reconciliation. Require a locked same-tenant parent and exact target before INSERT; atomically link both directions; refuse missing/mismatched parents instead of treating the job as legacy. Never hard-delete runs/targets through an application route. Add an orphan/mismatch diagnostic to reconciliation that reports corruption and prevents delivery without deleting evidence. The unique job `(script_run_id, agent_id)` and target `job_id` keys remain database duplicate defenses. The composite FK on the new target table enforces target/parent tenant consistency. Agent/client snapshot IDs and target `job_id` intentionally have no FKs: hard computer/job deletion must leave the historical selection, claim and result summary intact. Legacy jobs retain NULL and their existing FKs/behavior.

If a later review requires the jobs FK, it must be a **third, separate ALTER after column and indexes**, never folded into their statement. MySQL permits an INPLACE FK addition with session `foreign_key_checks=0`; restoring checks does not validate rows admitted while disabled. That alternative requires an independently verified orphan-free set, serialized writers and restoration on every exit. This design does not disable checks or choose that path. See [MySQL 8.0 foreign-key validation behavior](https://dev.mysql.com/doc/refman/8.0/en/create-table-foreign-keys.html).

No table sizes or times were measured in this task. Empty-table creation/column metadata will usually be small compared with the dump and index scan, but do not quote a production window until the coordinator completes this procedure:

1. In the later authorized release inspection, use the established database connection (never print config/credentials) and select the actual application database. Record the version, table format, approximate row count, table/index bytes, and whole-database bytes with the following read-only SQL. **The §4 rehearsal must record the production MySQL version and `jobs` row format before `ALGORITHM=INSTANT` is used.** MySQL 8.0.29 had INSTANT-column bugs; validate the specific version/format combination on the copy before approving INSTANT. `TABLE_ROWS` is an estimate for InnoDB; no expensive output scan is needed on production.

   ```sql
   SELECT VERSION() AS mysql_version, @@innodb_page_size AS page_size;
   SELECT TABLE_NAME, ENGINE, ROW_FORMAT, TABLE_ROWS, AVG_ROW_LENGTH,
          DATA_LENGTH, INDEX_LENGTH, DATA_FREE,
          DATA_LENGTH + INDEX_LENGTH AS total_bytes
   FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs';
   SELECT SUM(DATA_LENGTH + INDEX_LENGTH) AS database_bytes
   FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE();
   SHOW CREATE TABLE jobs;
   SHOW INDEX FROM jobs;
   ```

2. The coordinator must take the **claude-slot** using `ssh coastline /srv/8west/testing/claude-slot/slot acquire …` with the supported task/owner arguments, then reserve an isolated task directory/Compose project/database/volume and unused loopback port. Verify slot ownership before starting the rehearsal and release only that allocation after cleanup. Fit the whole rehearsal, including MySQL, any test portal and index-build peaks, inside **about 3.5 GB of available headroom**; do not displace another task. Build a **synthetic, production-sized copy** of the measured schema/history; preserve MySQL version, row format, existing indexes, job count and representative payload/output length distribution. Match other tables too for the full-database dump estimate. Do not export customer scripts/output into an ordinary test stack. If the production-sized copy cannot fit that headroom or only a smaller/differently provisioned copy is possible, label its timings a **lower-bound rehearsal**, not an accepted production outage. Record VM/storage differences, memory limits/peak usage and free space for dump plus index-build temporary files. This task does not acquire the slot or run the rehearsal.
3. On the copy only, record exact `COUNT(*)`, `SUM(OCTET_LENGTH(payload))`, `SUM(COALESCE(OCTET_LENGTH(output),0))` and maximum lengths, plus the metadata query above. This proves the copy includes large text rather than an empty jobs table. Stop the **test** portal and its writers. Time the same `mysqldump --single-transaction --quick --routines --triggers --events | gzip` operation used at `deploy/deploy.sh:454`, then the column and index statements separately. Example commands below are for the coordinator's future test allocation only; paths identify a prepared synthetic database and a protected client option file, not production defaults:

   ```bash
   task_db=mp_script_runs_rehearsal
   task_cnf=/absolute/task/path/mysql-test.cnf
   task_dir=/absolute/task/path/timings
   # The allocated task directory already exists; option file holds test credentials.
   /usr/bin/time -f 'dump_seconds=%e' -o "$task_dir/dump.time" \
     bash -o pipefail -c 'mysqldump --defaults-extra-file="$1" --single-transaction --quick --routines --triggers --events "$2" | gzip -c > "$3"' \
     _ "$task_cnf" "$task_db" "$task_dir/database.sql.gz"
   # column.sql = the INSTANT ALTER above; indexes.sql = the combined two-index INPLACE ALTER.
   /usr/bin/time -f 'column_seconds=%e' -o "$task_dir/column.time" \
     mysql --defaults-extra-file="$task_cnf" --init-command='SET SESSION lock_wait_timeout=60' "$task_db" < "$task_dir/column.sql"
   /usr/bin/time -f 'indexes_seconds=%e' -o "$task_dir/indexes.time" \
     mysql --defaults-extra-file="$task_cnf" --init-command='SET SESSION lock_wait_timeout=60' "$task_db" < "$task_dir/indexes.sql"
   ```

4. Verify both indexes/column with `SHOW CREATE TABLE jobs` and `SHOW INDEX FROM jobs`; retain timings, exit codes and disk observations. Rebuild a second fresh disposable copy, apply the **entire** idempotent migration, then verify a second application preserves definitions and data, and time test shutdown → dump → all DDL → verification → restart/health. Rehearse interrupted-apply inspection and the compatible rollback. Report dump, index and total outage separately with a measured margin; do not silently extrapolate one small-table timing. Stop the allocated test containers when finished.
5. Present the measured window, source/backup identity and additive SQL to Frank. After approval the release owner uses `bash deploy/deploy.sh --migrate portal/db/migrations/2026-11-15_multi_computer_script_runs.sql <approved-main-sha>` under the existing release lock. No such command is run by this task. A separately approved **online apply** is an alternative only if the measured outage is unacceptable; it needs its own writer/backup/metadata-lock plan and is not selected here.

The 60-second setting bounds each metadata-lock wait, not index-build time or total downtime; DDL can still wait on another session. See [MySQL DDL concurrency and metadata locks](https://dev.mysql.com/doc/refman/8.0/en/innodb-online-ddl-performance.html). Do not kill unrelated sessions to fit an estimate. DDL commits independently; after interruption inspect definitions and resume only unapplied statements. `CREATE IF NOT EXISTS` does not validate definitions. Keep this migration additive: no jobs FK, status-enum rewrite, data deletion or down-migration. Preserve the database backup and schema/history on rollback.

### Row contracts, credential changes and tenant boundaries

- **Frozen script and creator:** preserve exact body/hash, approval fingerprint/decision/approver snapshot, description, language/platform/risk/name/version and the original creator's local ID, suite subject, display name and role. Current catalog/approval and user rows still decide execution authority (§2). `selection_json` holds only entry/filter provenance, original script ID and optional source run, never membership/state. The request hash covers targets, snapshot, explicit version choice and options. Withdrawal closes pending work; edits cannot substitute bytes in an accepted run.
- **Frozen target:** `(run_id, agent_id)` is immutable. Store the original tenant/client/site/group/agent UID and display names. No target may be added by heartbeat, claim or refresh. `target_count` equals all rows including disclosed exclusions; progress comes from row states rather than independent success counters. Register **both** new tables in `tenant_scoped_tables()` (`portal/lib/tenancy.php:127`) and scanner definitions; every query explicitly scopes parent and target aliases (`portal/lib/tenancy.php:586`).
- **Credential fingerprint decision:** keep a server-only SHA-256 of a purpose prefix, agent UID and `auth_token_hash`, not raw credentials. Re-enrollment (`portal/public/api/enroll.php:174`) and **reset_token** (`portal/public/agent.php:375`, `portal/public/agent.php:384`) change this pre-delivery binding. A pending mismatch becomes `not_started/credential_changed`, displayed **“Not started: computer re-registered”** with detail “The computer's registration or connection key changed. Select it again to start a new run.” Cron detects it without a poll. Serialize reset-token under tenant-then-agent locks while retaining admin-only permission; do not take run locks from that agent-locked path. Claim independently rechecks. **After delivery**, accept a currently authenticated receipt when the original tenant and agent ID still match, even after same-tenant client change or token reset (§5); the frozen credential/client is not a receipt gate. Revoked old tokens still fail normal authentication; a valid new token may report the already-delivered job.
- **Target state:** `pending`, `sent`, `succeeded`, `failed`, `unknown`, `skipped`, `not_started`, or `unavailable`. `pending` includes check-in, capacity, pilot, guard and pause waits with a controlled `reason_code`; no reservation exists. `sent` means committed delivery, not process start. At claim set immutable `job_id`, `sent_at` and `slot_expires_at=sent_at+360 seconds`. Receipt summaries retain status, nullable exit, receipt digest/time and finish time without a second output store. A missing child never resets to pending; preserve a known outcome or show unavailable/unknown as appropriate.
- **Parent state:** `phase=all|pilot|awaiting_release|rest|closed`; pause suspends admission without losing pilot phase; closure permanently ends admission. `settled_at` means no pending target/normal result wait. Late receipts may revise evidence, never reopen admission. `review_epoch` and frozen `resume_sample_floor` govern §6. `revision` detects changed reviews. `admission_actor_id/json` initially identifies the creator and changes on an accepted Resume/Release; `admission_revision` increases once per accepted authorization action. Each sent target freezes that actor snapshot/revision, and its dispatch audit records both original execution actor and acting person. Body/approval/actor snapshots are bounded per-run/per-target metadata, not target-list JSON.
- **Retention and readers:** no target FK to agents/jobs means the `jobs.agent_id` cascade (`portal/db/schema.sql:141`) cannot erase target summaries. Show “Output no longer available” if missing; never fabricate replacement work. Job lookup/export requires a same-tenant parent and matching target/job pair; existing history (`portal/public/agent.php:436`) excludes another tenant's run after reassignment. Frozen labels remain in old runs. Delivered receipts use original tenant and agent ID plus valid current agent authentication, not frozen client or token.


## 5. Creation, dispatch, and failure recovery

Proposed server code lives in `portal/lib/script_runs.php`, with pure validation/presentation helpers separated from transactional storage. Proposed operator routes are `script_run_new.php`, `script_runs.php`, `script_run.php`, `api/script_runs.php`, and `script_run_export.php`. The runtime routes are future implementation files; PR 1 adds only the dormant library. PR 2a-i installs only schema-aware exclusions/refusals, scanner, switch and probes. PR 2a-ii adds admission/claim/receipt/withdrawal/floor/cron with **no create route**. PR 2b adds creation and the first UI, including latest-version continuation.

### Feature switch and partial-schema compatibility (H3)

Copy the activation-versus-installed-ownership distinction in `repair_execution_enabled()` / `repair_execution_required()` (`portal/lib/repair_execution.php:8`, `portal/lib/repair_execution.php:14`). Add `script_runs_enabled()` using `cfg('script_runs', [])`: only an array containing strict boolean `enabled === true` enables admission; missing, malformed or unset means **off**. The sample config is now `'script_runs' => ['enabled' => true]`: Frank's 2026-11-16 direction is to ship the complete creation/UI release ON. Missing or malformed deployed configuration still refuses admission; the release owner must explicitly install and verify the ON setting. This switch is independent of scheduled/automatic fixes and the user's Allow/Deny preference.

Probe storage before generating SQL that references it. Cache only within the request, and separately know (a) whether `SELECT script_run_id FROM jobs LIMIT 0` works and (b) whether required parent/target columns and indexes are installed. Bounded zero-row probes must recognize MySQL error **1146** (missing table) and **1054** (unknown column) as unavailable feature storage. Never append an unconditional `script_run_id IS NULL` predicate on a database without that column. Claim/settlement SQL and connection errors retain their existing error handling. The optional heartbeat hint is the exception: catch failures across its entire storage/query path, add zero to the ordinary count, and log one bounded diagnostic per connection/request without SQL, exception text, scripts or credentials. Invalid partial schema must not make an otherwise functional ordinary agent poll/heartbeat return 503.

| Installed state / switch | Poll and heartbeat behavior | Linked children and receipts |
|---|---|---|
| No link column; either switch value | Original ordinary SQL/counts; no target query, lazy creation or run hint. Operator create reports feature unavailable. | No row can have that column's link; do not reference it. |
| Link column exists, parent/target storage absent or incomplete; either switch value | Ordinary paths exclude non-NULL links, with no run hint or admission. Legacy NULL jobs work. | Refuse/quarantine linked claim, service/by-ID, requeue and generic mutation using the column alone; linked receipt reports storage unavailable for retry, never writes generically. |
| Complete storage, switch off | No new create/retry/resume/release or lazy admission and no run hint. Ordinary jobs retain their behavior, always excluding linked children. | Existing run history, Cancel, legitimate delivered receipts and reconciliation still work. Never reinterpret a linked job as ordinary because the switch is off. |
| Complete storage, switch on | Add indexed, capacity-aware hints and canonical lazy admission. | All run authority/identity/receipt rules apply. |

Use a canonical schema-aware legacy-query builder/guard for **every** writer in the inventory below, including the service/by-ID helpers. Where the column exists, non-NULL means linked even if storage is broken or the switch is off. Reconciliation with absent storage does no run work and reports bounded diagnostics; with full storage it continues expiry/receipt convergence while admission is disabled. A disabled-feature message on run pages must not replace successful ordinary-agent responses.

**PR 2a-i must not merge until PR 1's migration has been applied and verified in production; PR 2a-ii follows 2a-i.** Missing-schema tolerance is still required for old test databases, partial rollout and rollback. **PR 2b is gated by the switch** and cannot expose an operational create route until full storage/hooks/cron are verified; it may deploy disabled. §9 lists the release items and switch-off rollback.

### One lock order for all run mutations (L4)

The invariant is **tenant → run → target → job**, followed by repair receipt/audit writes. Lock multiple tenants, runs, targets and jobs in ascending keys within each class. Ancillary current agent/user/script/decision checks occur after run/target locks and before job/repair locks, using one consistent order; never enter a run helper after taking a job or agent lock first. Reuse already-held locks only in this order. Heartbeat is read-only and takes none.

Apply this to candidate rotation (even just `last_considered_at`), create/continuation, Cancel, pause/resume/release, claim, result, cron, withdrawal and tenant lifecycle. Non-locking reads may discover IDs but grant no authority; re-read under locks. Ordinary claims/results finish or branch **before** their legacy job/agent locks when handling a run. A target-only rotation UPDATE and a result callback acquiring parent locks after the job UPDATE both violate this contract. Bounded retry on a deadlock replays the database transaction only, never an already-committed delivery.

### Busy computers and the Windows execution lock (H2)

The new linked-child helper must treat **any queued or running job with one of these 17 types** as busy, whether polling or real-time, excluding only its own just-inserted child during claim recheck:

| Types using `JobRunner.ExecGate` | Agent source |
|---|---|
| `powershell`, `cmd`, `restart`, `message`, `wol_send` | Generic branch at `agent/EightWestAgent/Worker.cs:1472`; executable cases at `agent/EightWestAgent/JobRunner.cs:34`. |
| `patch_scan`, `patch_install`, `patch_rollback` | `agent/EightWestAgent/Worker.cs:1231`, `agent/EightWestAgent/Worker.cs:1242`, `agent/EightWestAgent/Worker.cs:1253`. |
| `winget_scan`, `winget_install` | `agent/EightWestAgent/Worker.cs:1264`, `agent/EightWestAgent/Worker.cs:1275`, `agent/EightWestAgent/Worker.cs:1286`. |
| `bitdefender_install` | `agent/EightWestAgent/Worker.cs:1300`, `agent/EightWestAgent/Worker.cs:1307`. |
| `lan_scan`, `lan_deploy` | `agent/EightWestAgent/Worker.cs:1329`, `agent/EightWestAgent/Worker.cs:1340`, `agent/EightWestAgent/Worker.cs:1365`, `agent/EightWestAgent/Worker.cs:1372`. |
| `rustdesk_refresh`, `rustdesk_update` | `agent/EightWestAgent/Worker.cs:1394`, `agent/EightWestAgent/Worker.cs:1401`. |
| The host-isolation job types listed in `Worker.cs` | `agent/EightWestAgent/Worker.cs:1434`, `agent/EightWestAgent/Worker.cs:1441`. |

Real-time execution shares the same gate at `agent/EightWestAgent/RealtimeClient.cs:630`. The existing manual busy check only enumerates PowerShell/cmd (`portal/lib/manual_admin_commands.php:45`); leave raw-command policy intact and give the linked-run helper this complete set, plus existing active endpoint-shell coordination. Under the tenant and agent locks query all matching queued/running jobs and recheck at mint/claim. Return `pending/computer_busy`, **“Waiting: another job is queued or running on this computer”**, without a child/reservation/slot. In particular a background patch already marked running prevents a script from being delivered into its gate wait. Do not expire that patch to make room. Add a source-contract test for the type list so future gated branches force review.

This detects known queued/running work, not the semaphore's live state. Concurrent local work, delayed/lost receipts or a generic timeout of older work can still leave physical execution uncertain. Honor Allow/Deny for unknown history without inventing an always-on unresolved guard. `DrainJobs` can continue claiming while background work holds the lock (`agent/EightWestAgent/Worker.cs:1184`); a polling child already delivered has no start acknowledgement or revocable start lease. **Sent means the server committed its handoff; the script may start later, including after Cancel or after six minutes.** The five-minute process timeout starts after lock acquisition. The six-minute server window only frees a result-wait slot. Help text, result labels and acceptance tests must preserve these distinctions.

### Create one run

1. Require login, the shared current execution-role predicate and CSRF. Resolve an already accepted request key before requiring a live prepared review for a new run. Take only the key and permitted choices from the request; script bytes, actor and tenant are server-owned.
2. Require switch/full storage, then lock the active tenant. For a new parent there are no run/target rows yet; serialize idempotency and catalog mutations through that tenant, validate current actor/catalog approval/hash and selected computers in ascending ID order, then insert the parent/targets before any child/job lock. A continuation of an existing run first locks that run and targets under the common order. Obtain advisory real-time presence before locks, never a network call inside the transaction. Changed script/assignment refreshes review; connectivity follows the chosen policy.
3. Insert one parent and N target rows (including skipped rows), plus `script_run_created` audit on the same PDO. Check the complete target set and count. There is no child or repair reservation yet. Commit and redirect to the stable run URL.
4. Unique `(tenant_id, request_key)` makes a repeated submit return the same run only for its original actor and hash. A conflicting hash/actor returns 409. A lost response or expired review never requires a new key to find an already accepted run. Failure after any target/audit insert rolls back the entire parent and all targets; uncertain commit is resolved using the same key on a new connection.

### Indexed heartbeat hint

The agent drains jobs when heartbeat advertises pending work (`agent/EightWestAgent/Worker.cs:638`); heartbeat currently counts queued jobs (`portal/public/api/heartbeat.php:256`). Add at most one hint to that count using an indexed existence query for this authenticated computer:

```sql
SELECT 1
FROM script_run_targets st
JOIN script_runs r ON r.id=st.run_id AND r.tenant_id=st.tenant_id
WHERE st.tenant_id=? AND r.tenant_id=? AND st.agent_id=?
  AND st.state='pending' AND st.job_id IS NULL
  AND st.sent_at IS NULL
  AND st.reason_code NOT IN ('script_review_required','script_version_changed',
      'script_approval_unavailable','admission_access_changed','stopped',
      'execution_guard_deny','capability_changed')
  AND r.closed_at IS NULL AND r.paused_at IS NULL
  AND r.expires_at>UTC_TIMESTAMP()
  AND (r.phase IN ('all','rest')
       OR (r.phase='pilot' AND r.pilot_agent_id=st.agent_id))
  AND r.script_language IN (?, ?)
LIMIT 1;
```

This is the candidate existence query, not the whole hint. First require switch/full storage and use indexed non-locking counts of target rows with `state='sent' AND slot_expires_at>UTC_TIMESTAMP()` plus `sent_at` in the rolling minute. If tenant capacity or rate is full, return no run hint. For each bounded candidate parent check its own concurrency cap; skip full runs and hint only if at least one candidate has capacity. The same read snapshot can check the ExecGate busy set. Preserve ordinary queued-job counts; when the link column exists count only legacy NULL jobs there, and add at most one run hint.

Recorded persistent waits are excluded from both hint and claim candidate pages. Catalog/review/approval-storage/admission-actor waits apply to all never-delivered unlinked pending targets in the run, while only the considered target gets a rotation timestamp. Stop, capability and personal Deny remain per computer. Reconciliation rechecks recorded waits and clears only resolved causes; Stop/Deny history checks run only for targets already carrying those waits. An accepted Resume/Release clears prior admission-actor/guard waits for a fresh claim check without changing preferences. Changed script bytes/fingerprint remain held. Recovery can take the next cron tick; a hint is still advisory and never replaces current locked claim authorization.

Bind authenticated tenant and supported language placeholders. The `(agent_id,state,...)` index and primary-key parent probes drive selection; target slot/sent indexes drive capacity counts. No lock, write, JSON parse, body read or fleet-wide parent scan belongs in heartbeat. This is advisory and can race later claims/guard changes; claim recomputes all budgets under the tenant lock. No hint for off/missing storage, full capacity/rate, held pilot, pause, closure, deadline or incompatible platform. Preserve #974's real-time URL advertisement separately.

### Materialize and claim one child

1. Preserve ordinary queued jobs first using the schema-aware compatibility rules. Where the column exists, ordinary claim/refusal/sweeps exclude all linked jobs. Finish that ordinary transaction before lazy admission when no deliverable ordinary job was selected. Off/incomplete run storage returns the ordinary no-job response. By-ID (`portal/public/api/jobs.php:34`) never enters lazy admission and refuses non-NULL links.
2. Find pending candidates for this agent/tenant through the indexed query; narrow columns ordered by `last_considered_at, run_id`, bounded pages (e.g. 32) with a read-only keyset cursor. Skip full parents while looking for another admissible candidate; never fetch bodies fleet-wide. **If capacity/rate is the only refusal, perform no target/parent/`last_considered_at` write.** Tenant saturation exits early; per-run saturation advances the read cursor. Durable rotation for other consideration reasons uses tenant → run → target → job ordering (no job lock when none is involved). A capacity observation must not hide a real due timeout/withdrawal transition; those still reconcile normally.
3. For a candidate begin a fresh transaction with **tenant → run → target → job**, acquiring ancillary agent/actor/script/approval locks before job/repair as above. Require active tenant, full storage and switch; revalidate the parent/target and current authenticated agent. No payload leaves before commit. The ordinary no-job transaction is already finished so earlier agent/job locks cannot invert this order.
4. Reconcile due sent targets and pause threshold (including resume floor) before another dispatch. Check phase/pause/cancel/deadline, pre-delivery client/credential binding, current creator and admission actor roles/own guards, **current catalog existence, approved/non-AI-blocked state and frozen hash/fingerprint**, capability and Stop. Withdrawal closes pending targets visibly. Busy ExecGate work or an applicable Deny remains waiting with the exact reason. Refusals consume no slot and are not failed script outcomes.
5. Under the tenant mutex count target rows with `state='sent' AND slot_expires_at>UTC_TIMESTAMP()` for the per-run and tenant caps, and target `sent_at` within the last rolling 60 seconds for rate. Include delivered children of paused/closed/cancelled parents. Use `idx_script_run_targets_tenant_slot`, `idx_script_run_targets_tenant_sent` and the run/state index; retain target rows after child deletion so rate cannot be reset by deleting a job. Never use local process counters or cached progress as capacity authority.
6. Call `mp_job_insert()` with frozen language/body, original `created_by`, polling and validated server-only `script_run_id`. Extend its allowlist/INSERT shape only when that option is present. The run wrapper already owns tenant/parent/target locks. Validate target identity and creator before mint; force operator coordination/reservation for linked children. On INSERT the persisted job association is available to `repair_execution_reserve()`'s authority re-read, even before the target's job link is filled. Only this mint path may accept a pending target with a NULL job link, while holding it and verifying the just-inserted canonical job. Normal claim always requires both links.
7. Set immutable target/job links, claim the 300-second repair reservation, transition queued to running and set target `sent`. Copy `jobs.picked_at` into `sent_at` and derive its 360-second slot deadline from that timestamp. Freeze the current admission actor/revision in the target; audit that person alongside the original execution actor for every child. Increment a tenant-owned library row's run count under its exclusive lock; built-in linked counts come from committed targets without updating the shared script row (§2). Re-check the shared-locked built-in script and tenant decision range before commit. Commit job/reservation/target/count/audit before returning `{id, job_type, payload}`. Roll back failures; no linked child is intentionally left queued between commits.

`saved_script_command_authorized()` checks canonical associations, creator/operator subject, frozen payload/type plus current §2 script approval, current creator/admission actor roles and guards, full busy set and Stop at mint and claim. PR T changes only its admitted roles. Raw commands remain admin-only; scheduled/automatic jobs retain their provenance. Linked children never get `script_dispatch_links`, schedule/automation approval identities or automatic activation (`portal/public/api/jobs.php:357`, `portal/cron/script_dispatch.php:115`); they do require their own script's existing approval.

The unique `(script_run_id, agent_id)` and `(run_id, agent_id)` keys defend against duplicate minting. Once a job ID was assigned, neither a missing row nor an unknown result permits a replacement in that run. A retry creates a new parent. A response lost after commit can become an unknown outcome; neither job-ID deduplication nor a timeout proves exactly-once execution or physical completion.

### Result POST: lock before updating the job

Intercept linked receipts after normalization and **before** generic UPDATE (`portal/public/api/jobs.php:334`). A non-locking agent-scoped lookup only discovers the run ID. Begin **tenant → run → target → job**, with current-agent authentication revalidation before job/repair locks, and only then UPDATE. Require the authenticated **tenant and agent ID** to match the immutable target/run and job agent ID. For an already-delivered child, **do not require the frozen client ID or credential fingerprint**: a same-tenant client move or valid replacement token must not discard its result. Normal authentication still rejects invalid/revoked tokens; cross-tenant reassignment or a different agent ID is refused. Pending targets continue to use the stricter pre-delivery binding. Never acquire run locks from a job-first completion callback.

Require an immutable committed delivery marker (`target.sent_at`, matching `jobs.picked_at` and delivered repair receipt), and refuse never-delivered expiry/cancellation. Keep `delivered_via='poll'`. Atomically persist job output/status, target summary/digest, slot release, parent phase/pause/progress revision and receipt audit. A failed audit rolls back the receipt. Duplicate canonical status/nullable-exit/truncated-output digest returns success without another event; a conflicting terminal receipt preserves the first receipt. Late real results can replace a timeout-derived unknown, including after cancellation/deadline; they do not reopen admission or auto-resume a pause. Current creator revocation does not discard a legitimate result from previously delivered work.

Handle linked jobs entirely in this branch and return; do not run a second generic write or scheduled-script hook. `api/svc/job_result.php` and `api/svc/job_requeue.php` refuse linked children **before any mutation**, including a malformed linked row claiming real-time delivery. Missing/corrupt required run storage is an explicit unavailable/refusal response, never a fallback to unlinked execution or a generic result write. Existing NULL-associated jobs retain their prior receipt contract.

### Reconciliation and the six-minute slot

Add CLI-only `portal/cron/script_run_reconcile.php` with explicit per-tenant scope following `portal/cron/script_dispatch.php:59`. Once per minute it pages due parents/sent targets by indexes and takes tenant → run → target → job locks. Close never-started targets at deadline/withdrawal; record credential/access/assignment holds, fold receipts, evaluate pause/floor and converge parent state. It never creates/replays jobs and GET never mutates. Unlike an admission-only active-tenant loop, include tenants with retained outstanding delivery evidence even after suspension/closure, solely for settlement under that original tenant scope. No disabled tenant gains admission. Keep receipt authentication under existing tenant access rules.

For **linked script children only**, at `sent_at+360 seconds` without a trustworthy terminal result, set target `unknown`, mark an otherwise-running job `expired` without fabricated exit/output, and release its dispatch slot. Retain job/reservation/history and accept a valid late polling result. The five-minute process cap (`agent/EightWestAgent/JobRunner.cs:107`) starts only after gate acquisition; the six-minute handoff-to-result window is a capacity policy, **not a bound on process start or finish**. Keep `MP_SHORT_JOB_RUNNING_TIMEOUT_MINUTES=15` for unrelated jobs (`portal/lib/repair_execution.php:5`). Run receipt/cron/claim helpers own the separate six-minute window.

Slot counts use the absolute deadline even if cron is late; a candidate's own due outcomes and pause decision are reconciled before its next admission, so a delayed cron cannot let that run skip its failure threshold. At 359 seconds a sent child holds a slot; at 360 it does not; normal cron visibility may lag by up to its one-minute tick. Admission still honors current computer work and any explicit Deny. A freed tenant slot may admit work on another computer; it never authorizes replay of the unknown child. Claims independently enforce offline deadlines, so late cron cannot deliver expired intent. A strict physical process-start deadline or cancellation would require agent work.

### Complete portal job-writer inventory (M2)

At the pinned source, case-insensitive text matching finds **30 `UPDATE jobs` occurrences in 14 production PHP files**. PHP comment-aware inspection leaves **29 executable SQL statements in 13 files**: `portal/lib/native_auto_update.php:156` says “Skip paused update jobs” in a comment and is not a writer. Include it below to reconcile the review's 14-file count. Test fixtures are excluded from the production inventory, not from testing. All statements within each file are listed; a file-level allowlist alone is insufficient.

PR 2a-i implementation inspection also found `repair_execution_assert_idle()` in `portal/lib/repair_execution.php`: its `UPDATE repair_executions r JOIN jobs j` sets both reservation and job fields. That joined writer is excluded with the same schema-aware `j.script_run_id IS NULL` predicate. The reviewed executable inventory is therefore **30 statements in 13 files**: the 29 direct writers below plus this joined writer. The scanner discovers joined aliases rather than relying on the original text-search count.

**Exclude** means that exact UPDATE and its candidate/refusal side effects are limited to legacy jobs with a schema-aware `script_run_id IS NULL` predicate; a linked child is refused/skipped **before** any job/repair/other-domain mutation. It does not update the target/run because it never owns them. **Delegate** means branch to the canonical run transition before acquiring legacy job/agent locks; update child, target summary/reason, run phase/revision/pause and audit atomically under tenant → run → target → job. If the link column exists but parent storage is absent, refuse linked work without touching it. PR 2a-i excludes/refuses linked work at all 29 legacy writers before any side effect; it performs no linked transition or admission. PR 2a-ii installs the canonical delegates described below, retaining the exclusions. Both are independently safe with the switch off, before creation exists.

| Writer and every SQL site | Linked-child rule and target/run consequence |
|---|---|
| `portal/lib/customer_device_operations.php:355` (1) | **Exclude.** Customer-operation cancellation owns only its customer jobs. Reject a malformed cross-linked operation before repair refusal or parent-operation settlement; no run mutation. |
| `portal/lib/customer_security_installations.php:171`, `portal/lib/customer_security_installations.php:254` (2) | **Exclude** authorization refusal and protected installer results. A script-run child cannot be an installation receipt; refuse before installation/repair state changes; no run mutation. |
| `portal/lib/customer_security_order_recovery.php:59` (1) | **Exclude** superseded-installation expiry, including its preceding installation state write. A linked child cannot be recovered/replayed here; no run mutation. |
| `portal/lib/endpoint_shell_alert.php:120`, `portal/lib/endpoint_shell_alert.php:130`, `portal/lib/endpoint_shell_alert.php:138` (3) | **Exclude** shell claim, completion and expiry. Check the link before `repair_execution_claim`, action/receipt updates and callbacks; script-run jobs never acquire endpoint-shell provenance. No run mutation. |
| `portal/lib/jobs.php:361`, `portal/lib/jobs.php:392` (2) | **Exclude** capability-refusal side effects and demotion to poll. Reject linked jobs at entry to `mp_job_active_tenant_effect()` / `mp_job_demote_to_poll()` before their legacy locks. Never reset a linked job to queued or clear picked time. Canonical run admission handles capability refusal instead. |
| `portal/lib/native_management.php:211` (1) | **Exclude** native result updates and related receipt mutations. Windows saved-script children cannot enter a native result path, even with forged type/provenance. No run mutation. |
| `portal/lib/repair_execution.php:378`, `portal/lib/repair_execution.php:386` (2) | **Delegate** linked claim refusal. For never-delivered children atomically expire/refuse the job/reservation, set target `not_started` with the actual authority/withdrawal reason, and recompute/close the run as appropriate. During a newly minted attempt, roll back child/reservation/target-link inserts, then record the refusal through an ordered run transaction if needed. Busy/Deny waits retain a pending target without a job. A refusal must not expire or relabel already-delivered evidence; its result/unknown is owned by the receipt/reconciliation handler. Legacy updates exclude links. |
| `portal/lib/self_healing.php:1177`, `portal/lib/self_healing.php:1231` (2) | **Exclude** self-healing claim-refusal and stale-run expiry (including associated automation-state effects). A linked child cannot borrow an automation run identity; no run mutation. Passive sweeps skip linked rows, count them as unchanged and log once per tenant sweep so ordinary work continues. Single-job by-ID claim/result paths still refuse. |
| `portal/lib/tenancy.php:1789` (1) | **Delegate** linked tenant shutdown/reclaim before later agent reassignment (`portal/lib/tenancy.php:1801`). Acquire affected runs/targets before any job/agent mutation. Close never-delivered intents as `not_started/tenant_access_changed`; expire only genuinely unclaimed linked jobs; close parent admission and audit. Preserve delivered jobs/target evidence and their normal unknown/receipt timing; do not fabricate failure or cancellation of executing work. The bulk legacy UPDATE excludes links. Cross-tenant receipts still fail the original-tenant check after reclaim. Until 2a-ii installs that delegate, refuse only while linked jobs are unsettled: queued/running, done/error without an exit code, or expired after delivery (`picked_at` present). Settled done/error receipts and expiry before delivery do not permanently block suspend/close; retained history is unchanged. |
| `portal/lib/westy_alert_queue.php:555` (1) | **Exclude** unsent cancellation, including its preceding repair receipt refusal. Westy queues cannot adopt/cancel a linked script run; use the run Cancel service only. Skip linked rows before either write, log once per sweep, retain their unsettled disposition and continue processing ordinary rows. No run mutation here. |
| `portal/public/api/jobs.php:51`, `portal/public/api/jobs.php:57` (2 of 10) | **Exclude** both generic 90-minute and 15-minute sweeps. Run-only six-minute reconciliation updates the linked job, target unknown, capacity, parent/pause and audit atomically instead. |
| `portal/public/api/jobs.php:102`, `portal/public/api/jobs.php:116`, `portal/public/api/jobs.php:162`, `portal/public/api/jobs.php:228`, `portal/public/api/jobs.php:238`, `portal/public/api/jobs.php:286` (6 of 10) | **Exclude** broad/typed platform refusals, cleanup Stop, installer/native authorization failure and LAN-credential failure. Filter selection and UPDATE, and reject a forged linked row before each related receipt/hook. Canonical run admission handles its own platform/Stop reasons and target/run changes. |
| `portal/public/api/jobs.php:247`, `portal/public/api/jobs.php:334` (2 of 10) | **Delegate** linked claim/result to the ordered run transactions above; legacy SQL excludes links. A committed claim records target sent/slot/actor plus parent revision/audit. A receipt atomically updates job/output, target digest/summary/slot, parent totals/pause and audit, including legitimate late results. |
| `portal/public/api/svc/job_requeue.php:69`, `portal/public/api/svc/job_requeue.php:76` (2) | **Exclude** both requeue and capability-refusal branch. Return a linked-job refusal before either mutation regardless of reported delivery channel; no run mutation and no redelivery. |
| `portal/public/api/svc/job_result.php:59` (1) | **Exclude** real-time result UPDATE and endpoint-shell wrapper. Return “Polling result required” before any mutation; no run mutation or provenance rewrite. |
| `portal/lib/native_auto_update.php:156` (comment only; 0) | Not an SQL writer. Its claim-deferral query must not authorize a linked child; the explicit native-type/linked-job refusal remains. The scanner ignores this comment, not the file. |

The new run library's child UPDATEs join this inventory when implemented; it is the only location allowed to change linked lifecycle state (API/cron/lifecycle callers delegate). Add a **repository scanner test** in PR 2a-i and wire it into the explicit PHP CI list:

1. Scan all production `portal/**/*.php` (plus executable SQL sources if introduced), using PHP tokens to discard comments and collect SQL literals/concatenations, including multiline statements, aliases, backticks and UPDATE modifiers. Bound heredoc/nowdoc at their own closing tokens. Only decoded SQL beginning with `UPDATE <table-ref> ... SET <column>=...` is a candidate; prose/HTML containing “update” is not. Detect both `UPDATE jobs ...` and updates through joined jobs aliases, including an unqualified assignment that could address jobs. Table identifiers must be literal: reject `sprintf('UPDATE %s SET ...', 'jobs')` and other formatted/dynamic table names rather than evaluating PHP. Reject unresolved query assembly unless a named, tested canonical query builder constructs it; a nearby comment containing `script_run_id` does not satisfy handling.
2. Maintain a reviewed manifest keyed by file, enclosing function/route branch and normalized statement signature, classified **exclude** or **delegate/canonical linked transition**. A new statement anywhere, an extra statement in an existing file, an unclassified query builder or a changed signature fails CI until its rule and tests are reviewed. No blanket directory/file exemption.
3. For exclude statements assert the generated installed-schema SQL contains a NULL-link predicate on the correct jobs alias and the absent-column SQL omits that reference. Pair each writer/helper with a seeded linked-child fixture to prove no job/target/run/repair/foreign-domain mutation. For delegates assert branching precedes the legacy mutation and run race/transaction tests prove target/run/audit convergence. The scanner is a coverage tripwire, not a proof of lock safety by itself.
4. Scanner self-tests inject a new writer in a new file, another UPDATE in an allowed file, a concatenated/aliased variant and a fake comment-only “guard”: each unsafe case must fail. Comment-only text such as `native_auto_update.php` must not register as an executable writer. Exercise switch off, full schema, absent column and partial schema without weakening ordinary-agent regressions.


## 6. Pilot, automatic pause, cancellation, expiry, and retries

### Optional pilot

The review step offers “Try on one computer first”, unchecked by default. The user chooses one compatible target, preferably online. Only that row is eligible in `phase=pilot`; other targets stay pending with no jobs/reservations. An offline pilot displays its deadline and does not silently get replaced.

When a pilot result arrives, move to `awaiting_release`, show its output and “Run on the remaining 23 computers”. No automatic promotion. Release is a CSRF-protected, idempotent POST under tenant → run → target → job order. Require switch/storage, current catalog approval/hash, and current operator and creator authority. **Do not scan all remaining targets' execution guards under the tenant lock or refuse the whole Release because one target has unresolved work.** Save the releasing person as the current admission actor/revision. At each later claim, evaluate that person's own guard and the original creator's guard for that target/client; an applicable Deny holds only that target with the normal visible guard-wait reason. Other eligible targets may proceed; no preference changes or borrowed Allow. The creator remains the child execution actor. Every Pilot Release starts the same new-epoch floor and independent three-unknown trigger as Resume below; a failed/unknown pilot additionally requires explicit pause acknowledgement. Neither rerun the pilot nor reset the deadline. Expired or changed-script continuation needs a fresh run review (§2).

### Automatic admission pause and explicit resume

This run-local behavior is requested by brief 2. It does not enable a blanket unresolved-work guard or block other independently authorized runs. Evaluate after each first result, each six-minute unknown transition and before a new child claim, under the same tenant/parent locks:

- `evaluated` is the number of distinct delivered targets in the current `review_epoch` with a known success, known failure or unknown outcome. Delivered missing-result evidence counts as unknown; pending/sent-within-grace/skipped/not-started targets are excluded. Each target counts once; a late receipt changes its category rather than adding another outcome.
- Track `failed` and `unknown` separately; `bad = failed + unknown` is used only for the requested combined pause threshold. Pause at **`bad >= 3 OR (evaluated > 0 AND bad * 100 >= evaluated * 20)`**, subject to the post-resume floor below. The percentage uses evaluated outcomes, not total selection or in-flight jobs. At initial creation `resume_sample_floor=0`, so one bad first outcome is 100% and can pause. Examples: 1 bad / 5 evaluated pauses at 20%; 3 bad / 20 pauses at the absolute count despite 15%. Unknown is never labelled a script failure.
- When pending targets remain, set `paused_at`/`pause_reason=outcome_threshold` and an audit event once. They stay pending and the original deadline keeps running. With no pending targets, keep collecting already-sent results and finish with the true counts; do not offer Resume for zero remaining computers. Already-sent scripts can finish; this does not claim to terminate them. A receipt that crosses the threshold serializes with claim: once pause commits, no later claim in that run can pass; already-committed claims remain accounted for.

Show a persistent banner: **“Paused: 2 failed and 1 unknown result. Review the results before sending to the remaining 7 computers.”** Include the applicable count/percentage, pause time, failed/unknown filters, output/details, **Resume remaining computers**, and **Cancel remaining work**. Pending rows show “Waiting: run paused after failed or unknown results”. Late successes update the evidence but do not silently clear the pause.

Resume is an explicit CSRF-protected POST available to admin/tech after PR T. Take tenant → run → target → job locks, fold due outcomes, require switch/full storage and current §2 approval/hash, and revalidate creator **and acting person**. Record the acting person; **remove the all-targets guard scan from this tenant-locked action**. A Deny affecting one pending computer must not refuse the whole Resume. At claim, evaluate the saved acting person's own guard and the creator's guard for that target/client; hold only affected targets as `pending/execution_guard_deny` with the existing visible reason. Neither missing/unset Allow nor another person's preference may overwrite an explicit Deny. Require the displayed parent revision; a changed result set needs refresh.

Atomically increment `review_epoch`, assign it to pending and sent-within-grace targets, clear the outcome pause, record the resuming person/time and reviewed outcomes, and set `admission_actor_id/json` to this person with an incremented `admission_revision`. A repeated accepted revision/action is a no-op. At **every later mint/claim**, revalidate the current admission actor's role and own guard as well as the creator's; freeze that acting person's snapshot/revision on the child target and include it in each dispatch audit. A later Release/Resume replaces the admission actor only for future deliveries; earlier child attribution stays immutable. Revoked admission-actor authority holds pending work for an authorized explicit continuation; it cannot silently revert to the creator's Allow. This satisfies L3 without relabelling original execution history.

**Post-resume floor and unknown trigger (M4 / N1):** at every accepted Resume **or Pilot Release**, let `R` be pending plus already-sent-within-grace targets carried into the new epoch. Store `N = max(5, ceil(R * 0.02))` as `resume_sample_floor`. For distinct current-epoch targets, let `F=failed`, `U=unknown`, `B=F+U`, and `E=succeeded+F+U`. Re-pause while pending work remains exactly when **`U >= 3 OR (B >= N AND (B >= 3 OR (E > 0 AND B * 100 >= E * 20)))`**. This follows brief 4's failures-plus-unknowns floor: successes remain in the percentage denominator, but do not advance B. Timeout-only unknowns and NULL-exit receipts count as unknown outcomes, including toward B, without inventing received results. Three unknowns pause independently of N, even when no script ever reports. Keep received counts separate for display/audit. Each target counts once; duplicate receipts and prior-epoch acknowledged outcomes do not advance any new-epoch counter. A late receipt replaces its target's category rather than adding a second outcome.

Keep N fixed as the remainder shrinks. R=240 gives N=5; R=500 gives N=10. With N=5, four failures and no unknown wait; a fifth failure pauses. Three timeout-only unknowns pause even with zero receipts and N=10. Two failures plus two unknowns wait below N=5; three failures plus two unknowns reach the floor and pause. A small remainder can settle before N, but three new unknowns still pause if pending targets remain. Cancel and the original deadline remain effective throughout. This rule is identical after a successful pilot release and a release acknowledging a failed/unknown pilot.

Old outcomes remain in history/totals; an acknowledged old unknown's late receipt updates history without joining the new epoch. Resume cannot revive closed/expired work, reset deadlines, bypass pilot release, change anyone's preference or cancel already-sent work. The UI says “Sending resumed. Sending pauses again after 3 unknown results, or after 5 failed or unknown results meet the pause threshold” (substitute stored N). Show failed, unknown, received and remaining counts separately.

### Visible execution-guard wait

If the creator's or current admission actor's explicit Deny holds a target, keep `pending/execution_guard_deny` and show **“Waiting: execution guard is set to Deny because earlier work has an unknown result.”** Identify whose setting applies (initiator or named person who resumed/released); link to earlier work only with access. That person may resolve work or choose Allow through their existing preference control. Resume never changes someone else's preference and cannot borrow their Allow. Recheck both applicable settings at claim; missing/unset means Allow. A guard wait contributes no slot or failed/unknown outcome for this run. Do not hide it behind “Waiting for a slot”.

### Cancellation and claim races

“Cancel remaining work” takes **tenant → run → target → job** locks and sets `phase=closed`, `close_reason=cancelled`, actor/time and never-delivered target outcomes atomically. Expire only a linked queued child with `picked_at IS NULL`, retaining its target reason. Do not add a nonexistent `cancelled` jobs status. Cancel/history/receipt convergence remain available when the admission switch is off.

Cancel and claim compete for the same tenant lock. If cancellation commits first, no further child is admitted. If claim commits first, that child may execute: the response says, for example, “18 cancelled; 2 already sent and awaiting results.” There is no remote process-stop message in this protocol. Do not label an already-delivered script “Stopped” or suggest its changes were undone. Real results continue to update its row after cancellation.

The feature uses polling only. The generic service requeue path at `portal/public/api/svc/job_requeue.php:69` must reject a linked script-run child rather than clearing `picked_at` and redelivering it. Check this association before changing any state. Audit an attempted unsupported requeue; leave the actual outcome unchanged. Real-time dispatch and native claimant routes must never adopt a run child.

### Evidence-based result vocabulary

| Evidence | Shown to the person | Retry selection |
|---|---|---|
| Eligible target row, no recorded job | Waiting for check-in / Waiting for a slot / Waiting for pilot release / Waiting: run paused / Waiting: execution guard is set to Deny, with the specific reason | Not a failure; resolve the stated wait, cancel or wait. |
| Deliberate incompatible/offline exclusion | Skipped, with a reason | Not selected by “Run again on failed”. |
| Deadline or cancellation before delivery | Expired before starting / Cancelled before starting | Separate “Not started” filter; may prepare a new run explicitly. |
| Credential fingerprint changed before delivery | Not started: computer re-registered; explain registration or connection-key change | No silent removal or automatic replay; select again in a new run. |
| Deleted/inaccessible/rejected catalog script before delivery | Not started: script withdrawn | Cannot run from the historical snapshot. Select an eligible approved script in a fresh review. |
| Another queued/running ExecGate job before delivery | Waiting: another job is queued or running on this computer | No child or result-wait slot; not a failure. |
| Claimed job, fewer than 360 seconds without a terminal receipt | Sent, waiting for result; start time is unknown | Holds a dispatch slot until result or the six-minute result-wait limit; no start deadline is implied. |
| `done` and integer exit 0 | Succeeded | Never selected by failed-only retry. This proves a script exit, not every intended business outcome. |
| `error` with a reported exit, or `done` with a nonzero exit | Failed, with exit code and output | Included in failed-only retry. `-2` is the current runner's five-minute timeout; `-3` is its launch/exception failure. |
| Terminal status with NULL exit | Finished without an exit code; outcome unknown | Not silently treated as success or definite failure. |
| Six-minute result-wait limit reached after committed handoff without a terminal receipt | Result unknown; the script may still start or finish later | Slot released; counts separately as unknown under §6's pause/floor rule. Excluded from failed-only retry; an explicit new run still needs current script approval and the normal Allow/Deny rule. Never automatic replay. |
| Recorded child ID missing from jobs | Result unavailable, with any preserved summary | Never converted back to pending or recreated. |

Run headers show totals for succeeded, failed, unknown, waiting, skipped, and not started. Every target is in exactly one category; a delivered unavailable result is unknown unless a prior definite summary survives. Completion means no pending intent or normal result wait remains; a pause with pending targets is not completion. “Finished with unknown results” differs from “All succeeded”. `jobs.status=running` begins at server claim, not precise process start. Show “Sent at” for `picked_at`.

The legacy result route accepts expired rows without distinguishing never-delivered expiry (`portal/public/api/jobs.php:333`). Linked receipts require a committed delivery marker and original **tenant plus agent ID**, with valid current authentication (§5). Client changes or token reset within that tenant do not discard already-delivered results. An unsolicited receipt cannot turn a never-delivered cancelled child into success. Accept late real receipts after deadline/cancellation/withdrawal, recompute summaries, deduplicate identical receipts and preserve the first conflicting terminal receipt with conflict audit.

For v1, `api/svc/job_result.php` must return 409 “Polling result required” for a linked run child before any generic result write, following the existing polling-only precedent at `portal/public/api/svc/job_result.php:51`. Its current generic writer changes `delivered_via` to real-time (`portal/public/api/svc/job_result.php:59`), which would destroy the run's channel provenance. Polling run results remain on the authenticated polling route. This is a protocol boundary, not another operator permission prompt.

“Run again on failed” creates a new review/key/deadline for the currently failed subset, with `retry_of_run_id` and current operator/target validation. Offer **“Use the latest version”** and show old/new version, hash, metadata and approval attribution. Admins and technicians may inspect the exact body diff after PR T (§2). If unchanged and still approved/non-AI-blocked, the original frozen version is selectable. If changed, withdrawn, rejected or no longer approved, the old snapshot is **not executable**; explain why. Explicit latest selection freezes the eligible current version in a **new** run; deletion/rejection cannot be bypassed by retrying historical bytes. Recheck approval/hash and failed membership at submit, including late-result changes. Unknown/skipped/not-started selections use their own explicit review, never automatic replay. Original run/output remain intact.

## 7. Entry points and results wireframes

All numbers and names below are synthetic. Reuse existing tokens, focus styles, tabs and table/phone patterns. One filled action per step, sentence case, 14px body, visible borders and 44px phone targets. Preserve `assets/w365/`. Show local dates with timezone context and UTC in storage/export. Keep database IDs, raw state enums and migration details out of ordinary flows. Script version/hash and approval metadata are intentionally available in the review/detail disclosure for both roles; both roles may inspect script bodies after PR T under Frank’s decision.

### Entry points

- **Fix library:** “Run on computers...” beside each runnable saved script (`portal/public/automation.php:645`). A non-runnable artifact has explanatory text instead of an executable action. Imported community/built-in scripts enter through the saved library; this feature does not skip an import/review by executing a remote catalog item directly.
- **Computers:** add selection checkboxes to `portal/public/computers.php:85` and its phone renderer, plus a selection bar. Keep all existing data attributes used for filtering/live refresh. Do not make every row click toggle selection; row links still open the computer.
- **Client page:** “Run script on computers...” in the existing dashboard action area (`portal/lib/client_dashboard.php:321`), prefilled to that exact tenant-owned client. Offer “All computers of this client” and exclusions on the next page.
- **History:** add “Script runs” within Scripts and fixes using its existing tab/navigation helper. Link each run's child from the computer's recent-command list (`portal/public/agent.php:1341`) to the aggregate page when the parent belongs to the current tenant. Keep manual one-computer runs working.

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
Version 3 | SHA-256 [show full hash] | Approved by Morgan Lee
22 Windows computers at Cedar Studio
2 computers will be skipped: this script requires Windows

Offline computers
(o) Wait for them to check in   ( ) Skip those offline now
Send waiting work within [24 hours v]
Nothing more is sent after tomorrow, Nov 16, 10:00 AM Pacific
Scripts already sent may start or finish later

[ ] Try on one computer first   Computer [Front desk v]
More options: up to [10] computers at a time
Sending pauses after 3 failed or unknown results, or 20% of
results received or timed out, whichever happens first.
An early first failure can pause the run. You can review and resume.
Description and approval details     View script (admins only)

Back                               [Run on 22 computers]
```

The count on the submit button is the runnable set, and the results page still accounts for all 24 selected computers. If pilot is selected, change the filled action to “Run on Front desk first”. Do not stack another confirmation dialog after this review unless Frank explicitly enables the optional large-run policy.

### Run results

```text
Scripts and fixes / Script runs
Clear the DNS cache
Started by Alex Chen today at 10:00 AM Pacific
Version 3 | Description, hash and approval details
24 computers selected    Stop waiting tomorrow at 10:00 AM

12 succeeded   2 failed   1 unknown   7 waiting   2 skipped
[==============----------------]
Updated just now                         Cancel remaining work
Paused: 2 failed and 1 unknown result (20% of 15 evaluated).
Review before sending to the remaining 7 computers.
[Resume remaining computers]

All (24) | Failed (2) | Unknown (1) | Waiting (7) | Skipped (2)
Search computers [                    ]   Client [All v]
Computer        Client         Result               Exit    Output
Front desk      Cedar Studio   Succeeded              0      View output
Design laptop   Cedar Studio   Waiting for check-in   --     --
Office PC       Cedar Studio   Failed                  1      View output
Accounts        Cedar Studio   Result unknown         --     View details

[Run again on 2 failed computers]                 Export results
```

On a paused run, Resume is the one filled action; failed-only retry is secondary and makes a separate run. Show guard-held targets' actual reason in the row/details. On a pilot run, put the pilot result/output above the table and use “Run on the remaining computers”; if paused, explain that this explicitly resumes admission too. For cancellation, show its actor/time and any already-sent work still awaiting a result.

**PR 2b includes “Use the latest version” directly on the results page** when an edit freezes the pending remainder. It opens §2's role-appropriate old/new version and approval review, selects only never-delivered targets, and atomically supersedes that remainder when the new run is accepted. This continuation must not wait for PR 5's failed-only retries and exports.

Output opens in an accessible details panel or separate page with computer, script, sent/finished times, exit code, escaped plain-text output, Copy and Download. Load one output on demand rather than every child's potentially large payload. The API caps output at approximately 1 MB and appends a truncation marker (`portal/public/api/jobs.php:311`); display that marker and do not promise complete logs. Render via `e()`/textContent, never HTML. Keep NULL exit codes distinct from zero.

Sent/unknown help text: **“Sent means the job was handed to the computer. It may be waiting for other work. After six minutes without a result we show Unknown and free a sending slot; the script may still start or finish later. Cancel only prevents work that has not been sent.”** Show the broader busy wait, script-withdrawal and approval/version holds, and the post-resume sample counter. Do not label the six-minute interval a start timeout.

Poll progress every five seconds while visible and active, then back off when hidden/settled. Preserve the last successful snapshot during network errors; show “Could not refresh” with Retry, never replace it with zero rows. Return 404 for an inaccessible run. Use an accessible live region for summarized changes without moving focus or announcing every table cell. Provide a server-rendered refresh path without JavaScript.

At 390px, replace the wide results table with stacked computer rows, labelled values, and full-width actions; no page-wide horizontal scroll. Preserve checkbox focus and selection through filter/refresh changes. Include keyboard-only selection, indeterminate select-all, count announcements and focus return after output closes. High contrast and reduced motion must retain status text and focus indicators.

### Export

Offer a UTF-8 CSV summary with run/script name, original client/computer name, human-readable state, reason, nullable exit code, created/sent/finished UTC timestamps, and output availability. Export the current filter or all rows, labelled explicitly. Use a consistent read snapshot and state its generated-at time. Quote fields correctly and neutralize spreadsheet formulas in untrusted names/reasons beginning with `=`, `+`, `-`, `@`, tab, or carriage return; emit validated numeric exit codes as numbers. Full output is a separate authorized plain-text download per computer, not a giant CSV cell. Send private/no-store responses and never put output into a public URL. Audit export actor, run, scope and row count without copying output into the audit log.

## 8. Audit and attribution

Use the existing `audit_log` and `mp_audit_write()` with the same transaction PDO, explicit tenant, and `tenantColumnRequired=true` (`portal/lib/bootstrap.php:175`). The existing wrapper can fall back to tenant-less storage, so it is insufficient for a new run's atomic required audit. Keep detail within 512 characters (`portal/db/schema.sql:209`); link by run/job identifiers rather than embedding scripts, target lists, output or credentials.

| Event | Person/device attribution and detail |
|---|---|
| `script_run_created` | Creating user, tenant, parent ID, script ID/version/hash, approval decision/fingerprint, selected/runnable/skipped counts, deadline, pilot. |
| `script_run_dispatched` | Original execution actor plus **current acting person who created/resumed/released admission**, frozen admission revision, computer/run/job IDs, script hash/approval decision and handoff time. One per actual child; later deliveries never omit the technician who resumed/released. |
| `script_run_released` | Current person who released the remainder, original creator, pilot job/result summary, remaining count. |
| `script_run_paused` / `script_run_resumed` | Pause: separate failed/unknown/evaluated/received counts, threshold and epoch. Resume: acting person for per-target claim-time guard checks, creator, reviewed revision/counts, old/new epoch, R/N floor and admission revision. No replay. |
| `script_run_withdrawn` / `script_run_superseded` | Catalog deletion/rejection actor when known, reason/approval revision, number not started and already delivered; or explicit latest-version successor/actor. Preserve original evidence. |
| `script_run_cancelled` | Cancelling person, parent, counts cancelled before start and already delivered. Repeated cancellation is a no-op, not another transition event. |
| `script_run_target_closed` | System actor for expiry/assignment/authority/compatibility changes; original parent/actor reference, computer, controlled reason, and whether delivery occurred. |
| `script_run_result` | Authenticated computer polling receipt, parent/job, reported status/exit, first receipt time; no claim that a human supplied the result. |
| `script_run_retried` | New submitting person, source/new parent IDs, confirmed-failure subset and script hash. |
| `script_run_exported` | Exporting person, parent, chosen filter, row count, generated-at time. |
| `script_run_settled` / `script_run_late_result` | System/receipt actor, aggregate counts and whether a late receipt changed a previously unknown row. |

Creation, dispatch, pause, resume, release and cancellation must not commit without their audit row. A run receipt's job/target-state/audit writes also commit atomically; retrying an identical persisted receipt is idempotent. Reconciliation repairs derived state after a crash using actual job evidence, never by inventing receipts. Do not duplicate or alter unrelated legacy audit events. Retain identity snapshots after user deletion, and distinguish system activity from the person who instructed execution.

## 9. Agent impact and bounded integration surface

No agent update is needed for this first capability. `agent/EightWestAgent/JobRunner.cs:19` executes these scripts as the service account/SYSTEM; its `ExecGate` at line 28 serializes polling and real-time execution. It runs PowerShell/cmd at line 34, merges stdout/stderr, and applies a five-minute process timeout at line 107. `agent/EightWestAgent/Worker.cs:1467` invokes it and posts status, exit and output. Keep this exact wire shape.

Do not advertise custom script timeout, live streamed output, an execution-start acknowledgement, reliable process-tree termination, or remote cancellation: those require separate agent work. A lost result remains unknown even if a timeout normally kills the launched process. Windows-only script support is established by both `portal/lib/scripts.php:324` and `portal/lib/capabilities.php:262`; native Linux/Mac operations at `portal/lib/capabilities.php:287` are not an arbitrary Bash runner.

| Planned location | Responsibility |
|---|---|
| `portal/lib/script_runs.php` and focused pure helpers | Feature/schema probes, scoped selection, frozen approval/actor snapshots, role checks, idempotency, ExecGate busy set, budgets, pause floor, canonical linked transitions, result fold and CSV. |
| `portal/lib/jobs.php`, `portal/lib/repair_execution.php` | Nullable parent option and narrowly attributed operator admission/claim; preserve existing callers and Allow/Deny behavior. |
| `portal/public/api/heartbeat.php`, `portal/public/api/jobs.php` | Indexed target hint; lazy child creation/claim; tenant/parent locks before result UPDATE; run-only six-minute timeout. |
| `portal/lib/job_rt_claim.php` | Preserve #974's by-ID wake-up claim and explicitly refuse linked run jobs; never invoke lazy creation. |
| `portal/public/api/svc/job_requeue.php`, `portal/public/api/svc/job_result.php` | Refuse linked run children on these service routes; preserve polling provenance and prevent redelivery. |
| `portal/cron/script_run_reconcile.php` | Tenant-scoped deadline/unknown/aggregate convergence without remote execution. |
| `portal/lib/tenancy.php`, all §5 job writers, repository scanner | Register both tenant-owned tables; ordered shutdown/refusal delegation; schema-aware NULL-link exclusions; ensure suspended/closed tenants cannot start pending work. |
| `portal/lib/scripts.php`, `portal/lib/automation_approval.php` | Current script eligibility and withdrawal integration with correct run lock order; retain admin-only library management. |
| New run pages/API/assets; `automation.php`, `computers.php`, `client_dashboard.php`, `agent.php` | Shared entry/results and tenant-scoped body reading for both roles after PR T; parent-tenant history; serialized token reset in 2a; technician single/multi permission in T while preserving legacy admin single runs. |
| Migration, schema and operational docs | Additive storage, reconciliation schedule, rollout/rollback, truthful permission and platform documentation. |

Install/verify production schema first (1), **before 2a-i merges**, then the 29 writer exclusions, scanner, service/by-ID refusals, switch and probes (2a-i), then admission/claim/receipt/withdrawal/floor/cron (2a-ii), then the switch-gated create route/UI (2b). Each half of 2a must remain safe independently with the switch off. All hooks must exist before creating a run. Off/absent/partial storage follows §5's compatibility matrix: ordinary polls/heartbeats still work, and known linked children never fall through to legacy execution. This required ordering does not replace missing-schema tests.

### Release items for Frank (H3 / Also)

These are the complete feature-specific release items to review together, in addition to ordinary source/CI/ownership/health gates. None is applied by this task; PR 1 authors the migration only.

| Item | Required release action |
|---|---|
| **Migration** | Approve the additive SQL in §4 and measured stopped-portal window; apply through `deploy.sh --migrate` with its full-database backup, then verify definitions/indexes/legacy polling. Record production evidence **before PR 2a-i may merge**. |
| **Restart after migration** | After applying the migration, restart the Milepost PHP-FPM runtime and its long-running cron workers before verifying the release or enabling runs. Column/full-storage probe results are cached per PDO connection, including absence: a process opened before migration can otherwise keep emitting unfiltered legacy SQL. Verify old worker processes have exited and fresh web/cron processes see the installed column/storage. Use the verified Milepost service/scheduler procedure; do not restart unrelated apps. |
| **Manual pool preflight before migration** | Until the 2026-11-15 migration is applied, `portal/cron/tenancy_pool_preflight.php` with `--stage=house-only` or `--stage=rollback-eligibility` reports **NO-GO** because the owner-table set is incomplete without `script_runs` and `script_run_targets`. This fails safe. Neither `deploy.sh` nor any timer runs this manual preflight. Rerun it manually after applying and verifying the migration. |
| **Cron entry** | Install one every-minute CLI reconciliation entry under `eightwest-milepost`, invoking `/usr/bin/php /srv/8west/apps/milepost/current/cron/script_run_reconcile.php` through the established managed scheduler. The new command itself fans out tenant scope; no HTTP entry. Verify actual ticks, bounded error counts and deadline/late-result convergence. It settles retained work even when admission is disabled. |
| **Config switch** | Add `script_runs.enabled` in the live application config and sample. Enable strict boolean `true` only after full schema, 2a-i exclusions/refusals/scanner, 2a-ii lifecycle/cron and 2b qualification are verified. PR 2b creation/retry/continuation and all lazy claims require it; it is separate from automation and user guards. |
| **Release and rollback control** | **Ship ON** with PR 2b creation/UI, per Frank's 2026-11-16 direction; the sample is `true`. Missing/malformed deployed settings still mean off; verify explicit `true` at release. The documented **“Stop new runs” rollback is to set `script_runs.enabled=false`**, reload php-fpm as described below, and verify both creation and new pending-child claims stop. No additional admin UI is required in v1. History, Cancel, committed-delivery receipts and reconciliation remain available. |

**Config reload procedure (N5):** require a graceful PHP-FPM reload after a production `config.php` switch edit, both enable and disable. `deploy/README.md` identifies the app-only runtime as `8west-php-milepost.service` and explicitly leaves `config/config.php` outside code deploys. `docs/deployment/MILEPOST_FEATURE_ACTIVATION_20261105.md` records a graceful Milepost-only runtime reload after a config edit. The repo does not establish the current effective OPcache timestamp settings or a no-reload guarantee; therefore **reload php-fpm explicitly**, using the release owner's verified graceful reload for `8west-php-milepost.service` (check the installed unit's supported reload action), after PHP syntax validation. Verify the effective switch through a fresh web request and a fresh CLI reconciliation invocation. Do not assume a CLI config read proves FPM adopted it, or reload other apps. No production setting/unit was read or changed by this task.

Turning the switch off does not undo or stop delivered scripts. While disabled, close never-delivered intents through the compatible run Cancel service, expire/verify any unclaimed linked children, and let delivered work settle. Retain additive schema/history. Do not install pre-feature PHP while linked work remains: it lacks these refusals and may redeliver queued children. Prefer a compatible forward fix while receipts are outstanding; never reset delivered jobs or drop storage. Rehearse the compatible rollback and ordinary-agent continuity on the copy before release.

## 10. Test and gallery plan

This section specifies qualification by slice. PR 1 implements the foundation tests listed below; later lifecycle/UI tests remain future work. Actual local execution and limitations are recorded in the Revision 4 report, not inferred from this plan.

### PHP and repository checks

- Add pure tests for the current admin-only baseline, preserved admin legacy single-run behavior and T's technician approved-script permission; preserve raw/management restrictions and qualify technician body reading in PR T. Cover Allow/Deny for creator and acting person, compatibility, 0/1/500/501 selection, nullable exits, pilot/deadline/retry boundaries. Pin the full 17-type ExecGate set to agent-source branches. Verify initial pause math at 0, 1/1, 1/5, 2/11 and 3/20, then R/N floor boundaries, receipt deduplication and separately counted unknowns.
- Exercise real controller handlers with synthetic sessions: unauthenticated/viewer/tech/admin, CSRF failures, foreign run/client/site/group/agent IDs, missing scope, forged request hashes, changed script revision, expired review and accepted-key recovery. Verify output and exports use the same tenant boundary.
- Extend `portal/tests/jobs_lib_test.php` for the new optional association and prove existing INSERT shapes are unchanged. Extend capability, operator/repair, scheduled-script and service-route tests rather than weakening old assertions to fit a new bypass.
- Test escaped output/Unicode, NULL versus 0, formula-safe CSV, atomic audit, receipt retries/conflicts and retained summaries. Pin busy/guard/credential/withdrawal/unknown wording. Exercise strict boolean switch values and MySQL 1146/1054 probes: no unconditional missing-column SQL, no run hint/admission when off/unavailable, and continued ordinary jobs. Known non-NULL links never fall back even with absent parents/off switch. Assert unrelated database failures are not hidden as absent schema.
- Implement §5's complete writer scanner and its adversarial fixtures. Prove each exclusion/delegate at all 29 baseline statement sites plus new run writers; detect additional writers inside existing files. Scanner and source-list tests are implementation requirements, deferred to PR 2a-i/2a-ii, not implemented by PR 1.
- Run PHP syntax checks and existing repository/tenancy scanners. Add explicit new tests to `.github/workflows/ci.yml:56`; the CI lists PHP tests individually, so adding a file alone does not run it.

### MySQL integration and races

Use a disposable MySQL 8 schema with two synthetic tenants and genuine InnoDB transactions, following `portal/tests/script_dispatch_mysql_test.php:19`. No real computers execute jobs. Add migration and run-lifecycle tests to the existing MySQL job at `.github/workflows/ci.yml:226`.

Required cases:

1. Upgrade populated old tables and create fresh schema; verify legacy NULL jobs, exact FKs (no jobs-parent FK), indexes, unchanged enums, uniqueness, interrupted apply and target/parent tenant integrity. Rehearse §4's actual stopped-portal/full-database-dump/index-build path on representative large-output history and measure all durations. Separately use synthetic concurrent writers to test metadata contention/algorithm failure; do not call this the chosen release mode. Test old schema, link-column-only and partial parent/target schema with switch off/on across all ordinary poll/heartbeat routes; no run work and no unknown-column 503. Complete schema/off must still accept delivered results, settle/cancel and refuse generic linked writers.
2. Two create requests with the same key produce one parent, N targets and one audit. Different hash/actor cannot adopt it. Fail after parent insert, halfway through targets, after audit and around commit; recover with the same key. Selection count, frozen fields and parent/target tenant relation must remain consistent.
3. Two polling workers for one target produce at most one child and one reservation. Fail after INSERT, association, dispatch-count change, reservation or audit: all roll back. Fail after committed delivery: no replacement or automatic replay.
4. Contend for run/tenant capacity and rolling-minute quota; count claims even from closed/paused parents/missing children. Test 359/360/361 seconds, delayed cron and late result releasing no slot twice. Unknown retains evidence; unrelated jobs retain 15 minutes. EXPLAIN indexed target/hint/budget plans; no JSON/fleet-parent scan. Saturated capacity produces no run hint and no `last_considered_at`/target/parent write when it is the only refusal. Read-cursor skipping full parents finds later eligible candidates. Test all 17 busy job types, especially queued/running patch and pushed/background jobs: no linked child minted. Gate delay beyond six minutes stays unknown, never “cancelled/stopped”; no timing promise or automatic replay.
5. Deterministic barriers force cancel/pause/resume/result/cron/rotation versus claim, deadline, revocation, tenant reclaim, client move, archive, enrollment/reset, Stop, capability and catalog edits. Every run mutation uses tenant → run → target → job, including lifecycle and withdrawal; assert no job-first callback or target-only rotation. Pending credential changes show the exact re-registration reason and cannot execute with the new binding. Already-delivered results survive same-tenant client/token change; cross-tenant or agent-ID change refuses. Each result follows the transaction that won.
6. Offline intent waits without a repair reservation, then claims after heartbeat. Never-returning targets expire via cron. Delayed cron cannot permit late claim. Offline pilot does not release the rest; pilot release is idempotent and retains the original deadline.
7. Force creator **and separate acting person's** Allow/Deny for admin/tech, including creator Allow + technician resumer/releaser Deny. Accept Resume/Release and persist the acting person without a fleet-wide guard scan; at claim hold only the affected target under that actor's own Deny. Verify another unaffected target proceeds; no borrowed creator authority or preference mutation. After accepted continuation change the actor's guard/role before later claims; those claims recheck and audit the saved acting person/revision. Waits add no slot/failure. Test all PR T cases and preserve existing raw-tech rejection plus admin single-run behavior. No blanket unresolved-history block under Allow.
8. Receipt matrix: invalid/revoked token refused; valid replacement token with same tenant/agent accepted after delivery; same-tenant client move accepted; wrong tenant/agent/job or never-delivered expiry refused. Test late receipts after cancel/deadline/pause/withdrawal/switch-off, duplicate/conflicting receipts, audit rollback and missing output. Service result/requeue/by-ID must refuse links even if falsely labelled real-time or schema incomplete. Preserve #974 and polling provenance; no lazy creation from `?job_id=`.
9. For create/retry/resume/release/mint/claim test approved, rejected, AI-pending, unreviewed, stale, malformed, unavailable, deleted and foreign catalog items. Cover same-body metadata/fingerprint changes and body edits. Withdrawal closes pending rows with the exact reason but accepts delivered receipts. Current approval cannot authorize stale frozen bytes. Latest-version review shows the role-appropriate diff and creates new IDs/frozen snapshots; detect another edit or late success before submit. PR T permits tenant-scoped technician body/diff reads through the reviewed HTML, API and download paths; foreign-tenant reads remain refused. No borrowed schedule identities or automatic replay.
10. Cross-tenant result/history/export access stays closed even after a device moves. Current computer job history must not expose an old tenant's linked run. Audit failure and result reconciliation cannot launder another tenant's output.
11. Initial pause occurs once at either threshold, including unknowns and failed/unknown pilot. Resume acknowledges the exact revision, preserves deadline/history, carries outstanding deliveries into the new epoch and freezes N. Test R=1,4,5,240,251,500 (N=5,5,5,5,6,10), N-1/N failures-plus-unknowns, duplicate/late acknowledged receipts, NULL-exit receipts, timeout-only unknowns advancing the floor, the independent third-unknown pause even with zero receipts/N=10, and completion with fewer than N possible outcomes. Test success-heavy epochs with B below N, then threshold evaluation at B=N; no immediate one-failure re-pause before N. Apply all cases identically to Resume and every Pilot Release. Test stale/repeated resume, pilot release/resume, Cancel/deadline/withdrawal and actor audit throughout.

Container execution belongs only to a separately authorized CI/Coastline task with its own disposable schema/Compose project/unused loopback port and cleanup. The present brief forbids Docker and server access; it grants no test-host allocation. Do not start Docker Desktop or use production/old rollback containers. Rehearse live check-in and script completion on an explicitly allocated synthetic/test computer only in the later implementation/release workflow.

### Browser behavior and gallery states

Extend the Playwright workflow (`.github/workflows/browser.yml:37`, `.github/workflows/browser.yml:70`, `.github/workflows/browser.yml:99`). Test actual controllers and rendered fixtures: entries, tech approved single/multi runs, admin legacy single behavior, management/raw refusals, metadata/approval display, body/diff reading for both roles after PR T, latest-version review, withdrawal, duplicate recovery, initial/resume-floor pauses, acting-person guard, pilot release, busy/credential reasons, truthful sent/unknown/cancel wording, receipts after reset/client move, output/export, switch/schema availability, refresh and keyboard use. No new frontend dependency.

Add deterministic synthetic seeds/states in `portal/tests/screens_gallery_seed.php`, its DB/stubs, and `portal/tests/screens_gallery.mjs:197`. Capture at 1440px and 390px in light and dark; the current common gallery views at `portal/tests/screens_gallery.mjs:74` include desktop light/dark and mobile light, so add mobile dark explicitly for these states. Exercise high contrast, reduced motion, focus and 200% zoom separately. Run the existing overflow/button/table checks.

| Gallery group | Required states |
|---|---|
| Entry/selection | Library runnable/artifact rows; zero computers; all matching; mixed clients; site/group; 501 selected; hidden selected rows; all incompatible. |
| Review | Online/offline/skip/deadline/pilot/large count; stale selection/version; approval metadata; admin and technician body/diff and latest-version choice after PR T. |
| Active run | Partial results; capacity/rate waits; patch/ExecGate busy; creator/acting-person Deny; initial pause and post-resume N counter/re-pause; pilot states; cancel with already-sent work; approval/version hold. |
| Outcomes | All/mixed/no-start; withdrawal; six-minute unknown explicitly may still start; late receipt after client move/token reset; pending re-registration; output unavailable/truncated; NULL exit. |
| Access/errors | Tech approved single/multi; preserved admin legacy single; admin-only earlier slices; unadmitted viewer/foreign run; tech raw/manage refusals and permitted body reads after PR T; default-off, no/partial schema, stale approval and refresh failure. |
| History/export | Empty history; multiple runs with long synthetic names; filtered failed subset; linked retry; export menu; output panel with long lines and malicious-looking text. |

Review actual renders before integration. A screenshot is UI evidence, not proof of tenant isolation, migration safety, agent completion, or customer acceptance.

## 11. Ordered shippable PR slices and dependencies

Each slice has documented behavior and validation. Brief 4 split 2a into two independently shippable PRs, making eight ordered PRs, and authorized PR 1. Brief 6 authorizes **PR 2a-i only**, with no commit or push. The implementation remains unqualified until PHP/MySQL CI executes; the production migration and merge gate below still apply.

| Order / PR | Dependencies | Deliverable | Shippable boundary and checks |
|---|---|---|---|
| 1 / PR 1. Storage and scoped foundation | Coordinator integrates current main including #973/#974. | Additive parent/target schema and separately added jobs column/indexes; dormant helpers for validation, frozen snapshots, request hashes/idempotency, result vocabulary, pause math, tenant-scoped reads and atomic audit; register table names with tenancy/scanners. | **No admission, claim, UI, cron, switch activation or existing job-path change.** No running caller loads the new library or queries its storage before migration. PHP foundation and fresh/populated/idempotent/interrupted MySQL tests below. Frank approves migration application and measured outage; production schema verified before 2a-i. |
| 2 / PR 2a-i. Exclusions, refusals and compatibility | PR 1 merged **and migration applied/verified in production before this PR merges**. | Schema-aware exclusions at all 29 legacy job writers and their preceding side effects; scanner and adversarial fixtures; by-ID/service refusals; default-off switch and column/full-storage probes. | **No admission, lazy claim, lifecycle delegate, create route or cron.** Safe alone with switch off. Existing linked rows refuse at every legacy path; ordinary jobs pass with absent/partial/full storage. No unconditional missing-column SQL. |
| 3 / PR 2a-ii. Run lifecycle and cron | PR 2a-i installed and verified. | Admission, indexed capacity-aware hint, all 17 busy types, lazy claim (admin-only), current approval/shared built-in locks, receipt, withdrawal, six-minute slots, pause floor/three-unknown trigger, per-target actor guard/audit, canonical delegates, history, token-reset ordering and cron. | **No create route or execution button.** Safe alone with switch off; no admission while off, but installed receipt/cancel/reconcile remains usable. Seeded lifecycle/races/#974/writer tests and compatible rollback/cron evidence. |
| 4 / PR 2b. Create route and first complete UI | PRs 1/2a-i/2a-ii installed and cron verified; **gated by `script_runs.enabled`**. | Admin one-client selection, approved review/create, deadline/results/history/cancel, visible holds, pause/resume/floor and **direct "Use the latest version" continuation for edit-frozen pending targets**. | May deploy disabled. Explicit latest-version review creates a successor and atomically closes its never-delivered source remainder; role-appropriate difference, approval and edit-race tests are part of 2b, not deferred to PR 5. Controller/MySQL/browser/gallery qualification before enablement. |
| 5 / PR T. Technician saved-script access | PRs 1, 2a-i, 2a-ii, 2b and the same switch. | Exact §2 permission change: technician approved scripts on one/many, singleton routing and narrow mint/claim authority; creator/acting-person per-target guard/audit. | Its **own PR**. Preserve admin legacy single behavior and admin-only raw/manage access. Grant technician script-text and exact-diff reading as Frank decided on 2026-11-15. Qualify approval/role/revocation/budget matrix and native-page regression. |
| 6 / PR 3. Selection everywhere | PR T and 2b shared flow. | Site/group/filtered/all-client selection, computer-list multi-select, client-page entry and multi-client counts. | Same normalized frozen-target resolver for both roles. Tenant, stale/hidden selection, pagination, phone and keyboard tests. |
| 7 / PR 4. Optional pilot and continuation | PRs 2a-ii/2b and T; follows PR 3. | Pilot choice, held remainder, output and explicit release; every release records its actor and starts the same epoch/floor/unknown rule as Resume. | No automatic promotion/deadline reset. Per-target Deny allows unaffected targets through. Offline pilot, release/resume/cancel/result races and gallery. |
| 8 / PR 5. Result follow-up and exports | PRs 2b, T and 4; follows PR 3/4. | Filters, failed-only review with approved original-or-explicit-latest selection, linked history, CSV/output download and accessibility review. | Extends 2b's existing latest-version continuation to failed-only retries; no historical-body approval bypass/replay. Qualify body permissions, exports and late-result selection. |

### PR 2a-ii settlement sub-boundary (parts 1 and 2a)

Parts 1 and 2a established the reviewable settlement boundary permitted by the 2a-ii brief. `portal/lib/script_run_lifecycle.php` owns delivered polling receipts, duplicate/conflict handling, cancel, deadline/inactive-tenant settlement, six-minute unknown outcomes, epoch-aware pause evaluation and pilot result holds. The polling POST delegates before legacy mutations. Computer history requires the original parent/target tenant. The CLI reconciler has an every-minute scheduler example and runs with admission off. All 30 legacy exclusions remain; three exact canonical job writers join the manifest. Those parts added **no admission, lazy claim, heartbeat hint, creation route or button**. The admission/claim boundary below now supplies the first three, still without a create route or button.

The part-2 review-fix slice retains that boundary. A first receipt locks its own job/repair and only due sent siblings (plus linked pending children when parent closure is due), in ascending job order before any repair lock. All target summaries remain locked in agent order for consistent outcome/pause evaluation. An omitted healthy or finished child is not treated as a missing child. A previously committed identical digest returns after current authentication and target lookup, before delivery-record comparison, without child locks or new writes. Full reconciliation and cancellation may still inspect all associated children to recover installed evidence.

A due delivered child whose stored job/repair provenance is inconsistent becomes `unavailable/delivery_inconsistent`, with a `script_run_target_closed` audit, released slot and preserved immutable links. Its outcome counts as unknown; no exit, receipt or result is invented, and the untrusted job/repair is not rewritten. Other valid receipts and the run's reconciliation continue. A genuine late receipt can replace that unavailable evidence if it independently passes delivery validation; it cannot reopen admission or clear a pause. An inconsistent receipt's own child still refuses. Audit/database failures still roll back the complete transition rather than being mislabeled as bad target evidence.

Receipt, Cancel and reconciliation now share at most three fresh transaction attempts for MySQL 1213 (deadlock) or 1205 (lock wait timeout). A surviving transaction is fully rolled back before the next attempt; 20 ms and 40 ms backoffs occur outside locks. Every attempt re-locks tenant → run → targets → ancillary authentication → sorted jobs → repairs and reads a fresh clock. Permission/storage/other database errors, failed rollback, and commit-stage errors are not replayed. Exhaustion preserves the final error; this is not a guarantee of receipt recovery during a persistent outage. No delivery, network effect or uncertain commit is replayed. Pure tests exercise the bounded policy; the CI-only lifecycle suite adds real two-session timeout/deadlock, partial-write rollback, sibling-lock and quarantine cases with worker/lock diagnostics. PHP/MySQL execution of this slice remains a CI qualification gate.

### PR 2a-ii admission/claim sub-boundary (part 2b, 2026-11-16)

`portal/lib/script_run_admission.php` adds ordinary-poll lazy dispatch and an indexed, read-only heartbeat hint. Both require a strict boolean ON switch, complete run storage and the required delivery-ledger columns. The ordinary claim transaction and its side effects finish first. By-ID and service routes still refuse linked children. No create route, UI, execution button or technician permission expansion is included.

The tenant mutex serializes the 25-slot and rolling-60-claims-per-minute limits across all parents, including closed/paused runs and targets whose jobs were deleted. Per-run capacity remains 1-25. Candidate reads use keyset pages of 32, at most four pages per request. Capacity-only refusal does not rotate or write a target/parent; full parents are skipped. Other waits rotate the considered target under the ordered root locks. All 17 Windows gate-sharing job types and active native shell actions prevent delivery. A personal Deny is checked independently for creator and current admission actor, only for the affected computer; missing preferences remain Allow.

Ancillary claim locks are agent, users in ascending ID, client, personal preferences in the same user order, native actions, cleanup Stop, catalog and decisions, before jobs and repair rows. Due siblings settle in a transaction that ends before attempting mint in a fresh transaction; this prevents a new job insertion after an earlier sibling repair lock. Every attempt revalidates the parent, authentication, credential/client binding, current admin roles, approval, exact body hash and material fingerprint. A deadline/slot boundary crossed while waiting for ancillary/job locks causes fresh reconsideration. Claim-time withdrawal closes pending targets; part 2c below integrates deletion/rejection and cron detection.

A private, transaction-scoped admission context limits the `script_run_id` mint option and the linked repair delegates to that ordered path. Reservation re-reads the canonical inserted job while the target link is still NULL; repair claim requires both persisted links. An optional historical reconciliation snapshot read preserves the existing narrowly reviewed release evidence without acquiring older client/evidence-job locks after a new child. Its existing callers retain their locking behavior. A Deny found in repair history rolls back the tentative mint to a local savepoint and records only a waiting reason. Database contention escapes that handler: `script_run_retry_transaction()` still rolls back and retries the entire transaction, and never replays an uncertain commit.

Built-in catalog and current-tenant decision reads have explicit `FOR SHARE` helpers and a final locked recheck. Built-in dispatch never updates the global catalog counter; tenant-owned counters retain exclusive locking. Job picked time, target sent time, repair delivered time and the target's exact 360-second deadline all derive from one database timestamp. Original creator and current admission actor/revision are persisted separately in the child/audit. The scanner now enumerates 30 legacy exclusions plus four individually signed canonical writers; it grants no file-wide exemption.

The lifecycle MySQL suite includes `script_run_admission_mysql_cases.php` inside its guarded, disposable CI schema. It adds admission, off-switch, exact-clock receipt compatibility, all 17 busy types, approval/hash/fingerprint holds, actor/credential/client checks, per-person Deny/Allow, budget/no-write checks, required-audit rollback, duplicate-poll and budget/busy/cancel/catalog races, and cross-tenant shared built-in locking. Workers retain session, exact row-lock, process and stderr diagnostics. PHP/MySQL execution is not qualified in this local-only worktree; CI must run lint, scanner, compatibility, lifecycle and race suites at the integrated head.

### PR 2a-ii remaining backend controls (part 2c)

`portal/lib/script_run_controls.php` completes the remaining row-3 source paths. Both library deletion entry points and script approve/reject transactions lock the tenant, re-read and lock affected parents in ID order, and lock all target sets before taking the library/decision locks. Rejection and deletion close pending intentions and expire only unpicked queued children through the existing signed canonical writer. Delivered jobs and their timing remain intact. Required run audits, decisions and deletion commit together; a retained-history FK or audit failure rolls everything back. Closed parent references are locked too, since catalog deletion nulls their FK.

Tenant shutdown/reclaim uses the same three-attempt transaction wrapper. After registry locks it acquires run roots/targets, then the existing house-client and endpoint locks. It runs the existing bulk expiry of queued/running legacy jobs before locking pending linked jobs in ID order and their repairs. It does not walk and individually lock each computer's historical jobs. Pending intentions close as `tenant_access_changed` before endpoint reassignment. Original delivered evidence retains its receipt/unknown timing. Incomplete linked storage or orphan links still refuse; a fully installed valid run no longer causes the temporary 2a-i lifecycle refusal. The maintenance seam restores the previous explicit tenant binding on every exit.

`mp_script_run_builtin_delete()` is a CLI-only maintenance service, with no operator route. It deliberately locks the entire tenant registry in ascending order before discovering affected runs, then all parents in global ID order, targets, the shared catalog row, and globally sorted jobs before repairs. This rare operation includes currently unaffected tenants so a new run cannot appear under an undiscovered tenant while deletion waits. Ordinary tenant library deletion still cannot delete built-ins; tenant approval decisions affect only that tenant.

`script_run_resume()` and `script_run_release()` take the displayed revision and authenticated actor ID; the future controller owns CSRF. They revalidate active admin/creator and current catalog, fold due child outcomes using a database clock refreshed after lock waits, and require refresh if that changes the review. Each accepted action records the current admission actor/revision, old/new epoch, reviewed counts and fixed floor. Pending and still-within-grace sent targets enter the new epoch; acknowledged older outcomes and all dispatch attribution remain unchanged. Repeating the same accepted action/actor/revision is a no-write success proved by the transactional audit. Release requires an actually completed pilot and explicit acknowledgment of failed/unknown pilot evidence. Resume cannot release a pilot or reopen closed/expired work. There is no fleet-wide personal-guard scan; the existing claim checks both people's preferences for each computer.

The existing admin token-reset route now uses tenant -> agent -> current admin locks and a required audit within the retry wrapper, written only after exactly one token row changes. It never enters a run callback from the agent-locked path. Typed access/storage refusals use the page's normal error flash and redirect.

Cron pages open parents as well as due slots/deadlines. Before entering a transaction it takes one indexed, nonlocking snapshot per parent, joining current pending bindings and catalog/actor evidence. Its agent snapshot includes the canonical mint's `id, os_name, capabilities_json, agent_version, client_id` plus the credential, archive and isolation fields used by the locked review. The installed agent schema has no `platform` column: compatibility derives from `os_name` and needs no optional-column probe. Unchanged idle and paused parents take one read and no tenant, endpoint, user, catalog or child locks, including on a fresh connection. Previously held Stop/capability/Deny targets may require extra nonlocking cause reads; unresolved waits still skip the full transaction. Both preview and locked review use the same paused-run rule to defer wait recovery to continuation while still applying current catalog, actor and binding invalidations. Due slots, terminal child evidence, deadlines, parent completion, invalid pending credentials/assignment/access and resolvable waits still enter the existing ordered reconciliation, which re-reads all authority before any write. Missing ancillary schema falls back to that existing compatibility path; other database errors remain visible in the cron error count. The `examined` counter counts parents entering locked reconciliation. This converges offline targets without polling, creates no persisted target manifest and still runs with admission off. The guarded MySQL suite compares preview against actual locked reconciliation for every persisted hold in held, resolved and withdrawn states, both active and paused, on the installed schema.

No additional job UPDATE is introduced: all 30 legacy exclusions and four individually signed canonical statements remain, with an adversarial scanner case for the new controls library. `script_run_controls_mysql_cases.php` is included by the existing isolated lifecycle suite; it covers real entry points, rollback, floor/epoch controls, personal Deny, and diagnosed two-session withdrawal/lifecycle/claim/receipt/reset/duplicate-action races. These PHP/MySQL cases and lint are authored, **not locally executed**. Full row-3 runtime qualification, integrated CI, cron installation/rollback evidence and the actual release remain the coordinator's gates. No row-3 backend feature is intentionally deferred. PR 2b proper owns creation/UI and must ship the qualified feature ON; PR T owns technician execution permissions.

### PR #995 admission review fixes carried in part 2c (2026-11-16)

The heartbeat calls the fault-contained hint helper without an earlier unprotected full-storage probe. A storage, capacity or candidate read failure contributes zero to the existing ordinary pending count; the bounded log contains only the agent ID and database error number. Claim and settlement still propagate infrastructure errors. The existing full-storage `WeakMap` already caches `information_schema.STATISTICS` per connection/request; a regression covers repeated hints and empty polls rather than adding a process-global schema cache.

Persistent reason codes now remove held targets from the indexed candidate pages. Run-wide catalog and admission-actor holds are written to all unlinked, never-delivered pending siblings once. Only the considered target's rotation time changes. Cron revalidates current actor snapshots and catalog state; for already held Stop, capability or Deny targets it also checks the specific cause. Deny recovery shares the claim's unresolved-history rules, uses nonlocking job/repair snapshots before child locks, and grants no execution authority. Current preferences/native actions/Stop are read under the ordered ancestors before catalog locks. Only resolved waits clear. Resume/Release replace prior actor/guard waits for a new locked claim without changing either person's saved preference. No fleet-wide preference scan was added to those operator actions.

Expected archive/credential/client refusals close only obsolete pending intent with the existing access/credential/assignment reason. Stale request authentication ends that poll without delivering any other run or invalidating replacement-token intent. A typed `ScriptRunRefused` during mint rolls back its savepoint, records the never-delivered target as `unavailable/delivery_inconsistent`, and continues candidate selection. It creates neither a failed script result nor a committed job/reservation. A typed refusal outside mint rolls back the whole attempt, then records a run-local pause and, when safe, an unavailable target in a fresh tenant -> run -> target transaction. That fallback accepts inconsistent target counts without touching children or trusting outcome totals; it compares against the failed attempt's locked revision, including any earlier committed reconsideration, so a newer transition after rollback is preserved. Absent parents are skipped. Required-audit, database, retry-exhaustion and uncertain-commit failures are not converted into candidate refusals.

The canonical mint retains its explicit locked agent read: `id, os_name, capabilities_json, agent_version, client_id`. Admission, heartbeat compatibility and pending-review decisions project those same five fields before using the shared job classifier. Poll candidate discovery includes pending PowerShell/cmd runs even when the authentication-time snapshot is incompatible, so fresh incompatible intent reaches the current locked check and records `capability_changed` before mint. Heartbeat candidates retain their compatibility filter and give no hint for that computer; persisted holds remain excluded from both candidate paths until reconciliation clears them. The preview and locked review recover the hold after the OS/capability data becomes compatible. A defensive `MpJobContractRefused` at mint also rolls back the savepoint and records that recoverable wait, then lets the same poll consider another run. It never creates an unavailable/result outcome or hides a database failure. The lifecycle MySQL cases cover unknown, ambiguous, empty and non-Windows OS names, missing capability, recovery, stale authentication-time capability snapshots, real contract loss injected at mint, rollback/next-run/recovery, and SQL failure propagation. One explicitly hypothetical future-column case proves an added `platform` value cannot change these OS-based decisions; it is not a production schema dependency. Hermetic mint tests cover both supported script languages, the exact projection and caller-owned transaction behavior, and the existing dispatch suite retains its agent-version read assertion. These PHP/MySQL cases still require execution on the supported CI runner.

`script_run_admission_review_mysql_cases.php` is included in the guarded lifecycle suite. It covers real-MySQL hint fault injection and redacted bounded logging; the existing probe cache; repeated run-wide and target-specific waits, recovery and more than one page of held parents; Resume actor replacement; malformed-run isolation; a trigger-induced post-mint refusal and rollback; required refusal-audit rollback; stale authentication and replacement intent; archive/client refusals; stale-refusal revision protection; and a two-session tenant-first refusal/next-run claim with existing process/lock diagnostics. These cases, PHP lint and the PHP token scanner still require CI execution. The source changes add no production job writer, migration, creation/UI surface, permission expansion or live setting change.

### PR 2a-i implementation boundary and tests

PR 2a-i source adds `script_runs_enabled()`, independent request/connection-scoped column and full-storage probes, and the canonical `script_runs_legacy_sql()` slot builder. The absent-column builder returns the original SQL; installed-column exclusions remain active with the switch off or parent storage incomplete. Generic linked receipts return a retryable unavailable response until 2a-ii supplies the canonical receipt handler. By-ID and service delivery refuse linked jobs. Tenant shutdown refuses before any domain write/reclaim only while linked jobs are unsettled as defined in §5, pending 2a-ii's ordered delegate. Related installation, native, shell, repair and tool-expiry paths refuse before their side effects; passive automation and Westy sweeps skip linked rows and log once while continuing ordinary work. This PR adds no run lifecycle transition.

`portal/tests/script_run_writer_scan_test.php` runs the PHP-token scanner and adversarial self-tests against the statement-level manifest `portal/tests/script_run_writers.json`. `portal/tests/script_runs_compatibility_test.php` covers the strict switch, bounded probes, error propagation and both SQL shapes. Both are explicitly listed in the PHP CI job. The existing **CI-only** `portal/tests/job_rt_claim_mysql_test.php` includes `script_runs_legacy_mysql_cases.php`: actual ordinary poll/heartbeat/by-ID/service routes across absent, column-only, partial and complete storage with both switch values; execution of all 30 source-discovered writer statements against legacy and linked fixtures; and helper-side-effect refusals. It requires CLI, `CI=true`, loopback MySQL, the disposable test-name pattern and explicit drop opt-in, matching the foundation isolation policy. These are source-level test deliverables, not a claim that MySQL or PHP ran locally.

### PR 1 exact foundation boundary and tests

The following paragraphs describe the already-merged PR 1 boundary; PR 2a-i deliberately replaces its no-runtime-caller guard with an exclusions-only/no-admission guard.

`portal/lib/script_runs.php` is a dormant, explicitly included library. It opens no connection, loads no portal bootstrap/config, probes no schema and registers no hooks at include time. Pure helpers normalize IDs/options, freeze already-validated script/approval/actor/computer material, hash requests deterministically, compare idempotent ownership, classify nullable results and compute §6's threshold. A snapshot is evidence, **not approval or admission**: later locked callers must still use the canonical library approval predicate. Explicit-PDO scoped readers and required transactional audit are callable only by tests until later slices. No run or child creation, job writer, auth permission change, schema probe, switch helper or caller is added in PR 1. Registering table names is static vocabulary and does not query them.

PHP tests cover 0/1/500/501 and duplicate/malformed IDs; exact frozen bytes and credential-purpose binding; actor/approval snapshots without credential leaks; deterministic hashes across equivalent input ordering and different hashes for changed targets/version/options; idempotency actor/tenant/hash conflicts; nullable exits; initial pause examples and all resumed/pilot floor/unknown boundaries. Test transactional audit requirements, bounded non-secret details, and inclusion without config/schema or database I/O. Pin storage definitions to the design and schema, and ensure the library has no production caller.

The CI-only MySQL suite executes the actual migration on populated legacy jobs and an empty fresh install; checks unchanged payload/output/enums and legacy NULL links, exact columns/indexes/FKs, per-run agent uniqueness and unique target job links, parent/target tenant integrity, reruns and partial column/index recovery, definition-drift refusal and lock-timeout restoration. Exercise two tenants with real scoped readers, same-key conflicts, snapshot retention after user/script/job/computer deletion, and parent/target/audit rollback on audit failure using a **test-only insert fixture**, not a production create service. Compare fresh schema plus migration with the upgrade definitions. Loading the helper before migration must leave ordinary legacy queries usable. Wire both PHP and MySQL tests into their existing CI jobs. Full admission/controller/race/rehearsal tests stay in later slices and coordinator release work.

`schema.sql` predates the tenant and script-library tables. To keep its fresh import executable with the new FKs, include those two prerequisite CREATE definitions from their existing migrations, without seeding data or modifying existing installations. Later historical migrations still own their tenant/catalog extensions. Fresh-install tests verify parity specifically for the new run tables and jobs association, not a claim that this legacy schema is a complete replacement for every historical migration.

Execution permissions and normalized targets follow earlier briefs; brief 4 corrects unknown re-pausing, per-target guards, slice boundaries, shared built-in reads, explicit config reload/rehearsal limits and the first-UI version continuation. Production/customer acceptance is still separate from source work.

### PR 2b create and UI source (2026-11-16)

The owner-directed PR 2b release is intended to turn `script_runs.enabled` **ON**. This source change does not alter a live configuration, merge, deploy, apply schema or claim a production acceptance result. The coordinator owns integration after #996, exact-candidate CI/browser qualification, the already-required migration/cron/rollback evidence and the established release procedure. The strict boolean switch remains a compatible admission stop; history, delivered receipts and cancellation remain available while it is off.

`script_run_create.php` now owns preparation and creation. Preparation freezes one client's 1–500 deduplicated computers, the current approved Windows saved script, approval/actor evidence and options in a ten-minute server-session review. The browser supplies only its opaque request key and hash at final creation. Review storage evicts expired reviews and bounds retained reviews by count and serialized size. The current script **and approval snapshot** must still match the reviewed material; current ownership, registration, compatibility, administrator authority and offline policy are rechecked. A zero-runnable selection refuses as a whole. Incompatible and deliberately skipped offline computers remain in the results with reasons.

Both operations use the existing whole-transaction retry wrapper. Locks are tenant mutex → optional source parent and all source targets → selected agents in numeric order → current actor → client → catalog and decisions. Shared built-ins retain their shared catalog/decision locks. Newly inserted parent/target rows precede any existing child locks; creation makes no job, reservation, network call or execution side effect. Required creation audit commits with all selected targets. Accepted keys resolve the original run before requiring an unexpired review or enabled admission, but only for the original currently authorized administrator, tenant and exact hash. Uncertain commits are not retried inside the service; resubmission resolves that same key.

Latest-version continuation uses this same create endpoint. The server reviews exact old/new script and approval material and the source revision, accepts only its complete never-delivered pending remainder, creates a linked successor and closes the source remainder as superseded in one transaction. Source queued/unpicked children are closed through the canonical lifecycle helper after ordered child locks. Delivered children are retained on the original run and can still report late results. A changed source, second edit, failed audit or duplicate final request cannot produce a partially superseded source or a second successor.

The admin-only entry points are the saved library, selected computers and a client's dashboard. Script runs is a Scripts and fixes tab; each visible child in computer history links to its tenant-owned aggregate. Six HTTP routes use one reviewed HTTPS/session/current-administrator boundary, documented in [the endpoint inventory](contracts/CONTROL_PLANE_API_V1.md). POST preparation and every control require CSRF. PR T's technician permission expansion is not included.

Results retain all selected computers and distinguish pending, sent, received, failed, unknown, skipped and never-started work. The first computer's result is visible before release. The page offers Cancel, Pause, Resume, Pilot Release and explicit latest-version review, with the existing pause floor and independent third-unknown rule explained in plain words. Polling preserves focus, filters and the last good rows on an error; its JSON excludes script bodies, output and credential evidence. Output is a separate escaped page or private text download. Original parent/target tenant ownership governs results, exports and output even after a computer moves. CSV includes UTC generation time, declared result/search filters, formula-safe text and a required transactional export audit; the audit records a search digest instead of arbitrary search text. See [the administrator guide](MULTI_COMPUTER_SCRIPTS_USER_GUIDE.md).

Qualification added in this slice:

- `script_run_ui_test.php`: pure evidence/NULL-exit labels, skip/pilot selection, CSV text, review-cache bounds and the gallery's index model.
- `script_run_create_mysql_cases.php`, included by the existing CI-only disposable lifecycle suite: full 500-target creation, refusal/permission/CSRF cases, actual create/control/download controllers, changed approval/material, exact-key recovery, atomic audit failures, original-tenant export/output, atomic continuation and real tenant-mutex duplicate/edit races. Existing lifecycle/claim tests continue to qualify delivery, guards, floor and receipt convergence.
- `screens_gallery.mjs` and `script_run_browser_contracts.mjs`: choose/review, running/paused/mixed results, latest review, pilot release, history and output across desktop light/dark and phone; role refusal, keyboard/selection retention, CSRF, duplicate submit, filters, refresh failure/focus, overflow and escaped output. The private gallery fixture uses real preparation/create services against its synthetic SQLite copy. Its adapter retains the three ledger tables' ordinary index metadata so real readiness checks run. It does **not** qualify MySQL locking or constraints.
- Repository guards document the closed auth helper, new shared-shell pages, the computers selection-only handoff and the private historical gallery fixture. The legacy job-writer and no-autonomy boundaries remain unchanged.

These are authored source checks and fixtures. The local worker cannot execute PHP/MySQL or the gallery in its sandbox; the report separates locally observed Node checks from the CI and browser evidence required before enabling the release.

The run pages share `script_run_web_head()`, which calls the existing `layout_header()`, `mp_page_head()` and Scripts and fixes tabs. They retain the sensitive shell's local scripts, private/no-store responses and no-referrer policy. History and output use the plain four-argument sensitive shell. Creation and results explicitly name `api/script_runs.php` through the existing endpoint-specific connection option so browser creation and result refresh can reach that API. The setup-status page retains its separate `setup_status.php` connection. Gallery creation checks use browser fetch under the real CSP, and result checks require a real successful refresh as well as outage recovery. Gallery route contracts retain the existing refusal screenshots and assert their exact HTTP status and response; unexpected screen or contract failures now fail the gallery after writing its diagnostics. PHP header/controller checks and all three gallery views still require CI execution.

## 12. Later

These are outside the initial Windows saved-script capability and have no implied implementation or release authorization.

| Capability | Later design work | Agent work? |
|---|---|---|
| Mac and Linux shell scripts | Explicit shell/platform contract, capability negotiation, encoding, exit/output and polling receipt parity; do not reinterpret current native operations as arbitrary shell execution. | **Yes**, runners and capability/protocol support in both native agents. |
| Script parameters | Saved parameter schema, typed review/validation, secret handling and immutable per-run parameter snapshot. | Not necessarily for bounded server-side template expansion into existing payloads; **yes** for typed argument/secret delivery requiring a new wire contract. Do not claim existing support. |
| Run as signed-in user | Choose a supported user/session, define logged-out behavior and attribute execution without borrowing SYSTEM authority. | **Yes**, session-aware execution/Companion integration and receipts. |
| Timeouts over five minutes | Per-script/run timeout limits, capacity/unknown deadlines and result retention appropriate to longer work. | **Yes**, change the fixed Windows runner cap and qualify its timeout/termination behavior. Portal-only timeout controls cannot extend it. |
| Scheduled and maintenance-window runs | Separate future create-time schedule/window policy, timezone/DST, approval/activation rules, delayed identity validation and occurrence-specific idempotency. | Usually portal/cron work for the same jobs; **yes** if a hard physical start/stop boundary is promised on offline/delayed agents. Existing schedule semantics remain unchanged. |
| Saved dynamic groups | Define saved predicates, tenant scope, preview and exactly when membership is frozen for each run. Current groups select present membership only. | No for queries over already reported data; new inventory facts may need agent support separately. |
| Completion notifications | Recipient/channel preferences, settled-versus-unknown wording, late-result updates, delivery deduplication and audit. | No; portal/notification worker work. Provider acceptance must not be described as inbox delivery. |
