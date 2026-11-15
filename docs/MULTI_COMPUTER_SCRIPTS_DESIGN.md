# Run a saved script on many computers

Design proposal, Revision 2, 2026-11-15. This document does not implement or enable execution.

Source reviewed for this revision: already-fetched `origin/main` at `154cbf9751ab612d4174b6bc75c24862931ea943`, including #973 and #974. Source file:line references below refer to that commit unless an absolute path is given. The assigned worktree/branch is `D:/projects/_worktrees/codex/mp-multi-run`, `codex/mp-multi-run`, HEAD `bc9f5ae2efcae31d497adc48ab8957bc6b9dcf21` (the coordinator's original design commit). The requested merge was attempted with `git merge --no-commit origin/main` to honor the no-commit instruction; Git could not create `D:/projects/8_west_milepost/.git/worktrees/mp-multi-run/ORIG_HEAD.lock` because metadata is read-only. This revision therefore uses the brief's `git show origin/main:<path>` fallback. No fetch, server connection, migration, container, commit, or push was performed.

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

The original need is documented in `D:/projects/_worktrees/claude/uiux-20261109/spec/audit/milepost-B-fleet-management.md:113`. Vocabulary and presentation follow `D:/projects/_worktrees/claude/uiux-20261109/spec/DESIGN.md:106`: computer, client, Scripts and fixes, Fix library. Its original redesign instructions to commit/push do not apply to this design-only brief.

### Required integration with #973 and #974

This revision incorporates PR #973 (`c814928b`, unified native computer page) and PR #974 (`154cbf97`, real-time wake-up/portal claim), read from the pinned `origin/main` above. The checkout remains at the coordinator's design commit because the merge could not write metadata.

`portal/public/api/jobs.php:34` has a separate `GET ?job_id=N` path before ordinary polling. `portal/lib/job_rt_claim.php:51` only hands out real-time-delivered running jobs (predicate at line 75). The service requeue route also requires `delivered_via='realtime'`, and the agent records polling IDs atomically before execution. Preserve those changes. Implement lazy run admission in the ordinary polling branch only; add an explicit linked-run refusal to the by-ID helper, even if a corrupted row claims a real-time channel. A by-ID wake-up must never create or adopt a run child. Keep run children `delivered_via='poll'` through result handling so a service receipt cannot make them eligible for real-time requeue.

The native-page change does not add a Mac/Linux saved-script runner, and neither change introduces a viewer role or changes the admin-only saved-script POST. Preserve the native page routing and security headers while adding the Windows saved-script entry. Before implementation, recheck the head and coordinate overlapping job-claim/UI files with their integration owner. These are source findings, not evidence of a deployed agent version or production release.

## 2. Users, roles, and proposed limits

All permissions are within the authenticated user's tenant and existing account/device access. A client is a business inside that tenant; it is not a substitute for the tenant boundary.

| Person | Current saved-script execution | Decided execution behavior after PR T |
|---|---|---|
| Admin | Allowed on one computer | Run a saved tenant or built-in script on 1-500 selected compatible computers; read results/output; release a chosen pilot; resume a paused run; cancel remaining work; retry and export. Keep script management admin-only. |
| Tech | Refused by the current saved-script route | Same saved-script execution, results, pilot release, pause/resume, cancellation, retry and export as admin, on one or 1-500 computers and with identical concurrency/rate/deadline limits. This is Frank's recorded decision, not an open permission question. Raw command entry and script edit/share/delete remain admin-only. |
| Viewer | No admitted local operator role | No run, release, retry, cancel, output, or export route is granted by this project. If a separately authorized viewer role is introduced, propose tenant-scoped progress summaries only, with output/export permissions decided there. Test that external viewer roles remain unadmitted. |

Use a single server-side `script_run_can_execute()` decision across single/multi creation, pilot release, resume, retry, child admission, and UI controls. Reading results uses the current admitted operator roles. Re-read the creating account's current tenant, active status, and admitted role at each delayed claim. Changing admin to tech retains saved-script authority after PR T; removal, deactivation or loss of both admitted roles closes pending work as “Access changed”. Completed evidence stays visible to authorized colleagues.

### PR T: exact technician-access changes and tests

PR T is a separate permission PR after the storage, hooks and first complete run UI (PRs 1, 2a, 2b). Those earlier slices retain an admin-only execution predicate; T makes the approved change in one reviewable diff. The final capability is not complete until T ships. Reuse run storage for one-computer execution, so a technician never gets an arbitrary-body exception to the manual-command helper.

| Source seam | Required change in PR T |
|---|---|
| `portal/public/agent.php:152`, `portal/public/agent.php:1306` | Replace only the saved-script handler/card admin check with the shared active admin/tech predicate. Accept CSRF, saved-script ID and a server-prepared idempotency key, never POSTed body, role or actor. Create a singleton run via `script_run_create_single()` and redirect/link to its run result; do not promise an immediately created child ID. Keep the raw `queue_job` handler at `portal/public/agent.php:109` and its raw-command form admin-only. Preserve native routing. |
| `portal/lib/scripts.php:317` and new `portal/lib/script_runs.php` | Route this interactive single-computer action through the same frozen-script/target service, default deadline and admission budgets as the multi-computer flow. The current `script_run_on_agent()` mints without explicit operator provenance; do not extend that path to techs. Audit its other callers before changing its API; system/scheduled callers retain their existing contracts. Add shared current-role checks for create, resume, release, retry, and mint/claim; do not treat an admin-to-tech change as revocation. |
| `portal/lib/manual_admin_commands.php:19`, `portal/lib/manual_admin_commands.php:27`, `portal/lib/manual_admin_commands.php:68` | Keep `manual_admin_command_assert_idle()` and `manual_admin_command_authorized()` fixed to admin for unlinked raw commands. Extract their current-user, suite-subject guard and active-work checks into an internal shared helper. The separate `manual_saved_script_command_assert_idle()` wrapper introduced in 2a may admit admin/tech only after verifying the locked parent/target and its frozen script; change its previously admin-only role set in T. No public `allow_tech` flag and no broad replacement of the raw helper's `role='admin'` predicate. |
| `portal/lib/jobs.php:78`, `portal/lib/jobs.php:240` | 2a adds a validated server-only `script_run_id` option and saved-run mint path. T qualifies that path for the creating technician. Require matching parent creator, target, language/body hash and `execution={kind:operator, subject_id:actual_user_id}`; preserve the option allowlist and the raw operator branch. Force a repair reservation for linked script children even when an unrelated rollout switch would skip legacy coordination. |
| `portal/lib/repair_execution.php:298` | 2a dispatches a persisted linked job to `saved_script_command_authorized()` before the raw `manual_admin_command_authorized()` branch. In T, the saved-script check accepts a current active admin or tech, while verifying `jobs.created_by = repair_executions.subject_id = script_runs.created_by`, target/job/agent/tenant links, frozen payload, client/credential binding, Stop and the original user's current Allow/Deny setting. At reserve time, re-read the just-inserted job because the passed job array contains only ID/payload; never trust a caller hint as saved-script proof. Unlinked raw jobs keep the current admin check at mint and claim. |
| `portal/public/automation.php:30`, `portal/public/automation.php:645`, new run controls | Expose the existing run-only row action/results controls to tech through the shared predicate. Keep Schedule/Edit/Share/Delete inside their existing admin checks and retain all management POST guards, including direct publish/edit/delete endpoints. No script editing, sharing, raw input, general viewer-role or scheduled-automation authority expansion. |

T must test actual controllers and durable claim, not only hidden buttons: admin and tech succeed for a saved tenant/built-in Windows script on one and many computers; both enforce 1/500/501, identical tenant budgets, CSRF and capability checks. Tech attempts to submit raw text, forge another creator/parent/target/hash, call management routes, run foreign-tenant scripts/computers, or act as an inactive/viewer account insert nothing. Between create and claim, test deactivation, removal, tenant/client move, Stop and Deny, plus admin-to-tech and tech-to-admin changes that retain valid saved-script authority. Mint and claim must both preserve the real technician audit identity.

Extend `portal/tests/manual_admin_command_mysql_cases.php:84` without weakening its raw-tech rejection; add linked saved-script cases through `portal/tests/repair_execution_mysql_test.php:477`, controller tests and new run MySQL tests. Prove a forged linked option cannot turn raw text into saved-script authority, a missing parent cannot fall back to the raw path, and the reservation re-read works before the target gets its job link. Browser/gallery tests show both roles' saved-script entry on Windows, tech management/raw controls absent, native pages unchanged, and one/many results readable. Wire each new PHP/MySQL test into CI.

Suggested operational values, to confirm during design review:

| Setting | Proposal | Meaning |
|---|---|---|
| Selection size | 1-500 distinct computers per run, for both execution roles | Bounds review and row creation. Explain a larger selection and offer to split it; never silently truncate or submit several runs. |
| Concurrent deliveries | Default 10 per run; selectable 1-25; maximum 25 across the tenant's script runs | Counts recent claimed children awaiting a result. This is a dispatch budget, not a promise about all processes on every computer. |
| Start rate | At most 60 child claims per rolling minute per tenant | Smooths a burst of check-ins; waiting computers retain their intent. Other product job categories keep their existing rules. |
| Result-wait slot | 360 seconds from committed delivery | Five-minute agent timeout plus one minute for receipt/grace; no 15-minute capacity hold. Unknown remains evidence, never an automatic replay instruction. |
| Automatic admission pause | 3 failed/unknown outcomes or 20% of evaluated outcomes, whichever occurs first | Run-local, latched pause; review and explicit Resume required. Exact denominator, boundaries and resume baseline are in §6. |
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

The following is the complete proposed SQL for `portal/db/migrations/2026-11-15_multi_computer_script_runs.sql`. It is documentation only; **do not create or apply that migration in this design task**. Frank's migration approval is required at release. Keep fresh-install schema parity in PR 1.

```sql
SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET @script_runs_old_lock_wait_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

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
  script_risk           VARCHAR(16) NOT NULL,
  script_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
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
  CONSTRAINT fk_script_runs_tenant_id FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_script_runs_created_by FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_released_by FOREIGN KEY (released_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_resumed_by FOREIGN KEY (resumed_by)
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

-- Separate metadata-only column addition. Append at the end for MySQL 8.0.12+.
-- INSTANT fails explicitly if this table/version cannot support it.
ALTER TABLE jobs
  ADD COLUMN script_run_id INT UNSIGNED NULL,
  ALGORITHM=INSTANT;

-- Separate online index build; no silent COPY or write-blocking fallback.
ALTER TABLE jobs
  ADD UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
  ADD KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
  ALGORITHM=INPLACE, LOCK=NONE;

-- Deliberately no jobs -> script_runs FK; see the integrity contract below.
SET SESSION lock_wait_timeout = @script_runs_old_lock_wait_timeout;
```

### Migration choice, integrity and estimated lock time

Do not combine `ADD COLUMN` with `ADD FOREIGN KEY` on `jobs`: adding an FK with checks enabled requires COPY and can copy the `MEDIUMTEXT` payload/output table while writes wait. Keep the column and indexes separate and specify algorithms that fail instead of degrading. INSTANT supports this append on eligible MySQL 8.0.12+ tables; incompatible table formats/versions require a separately rehearsed `ADD COLUMN ... ALGORITHM=INPLACE, LOCK=NONE` alternative, not an automatic retry or combined ALTER. These algorithm constraints come from the [MySQL 8.0 online DDL operations reference](https://dev.mysql.com/doc/refman/8.0/en/innodb-online-ddl-operations.html).

**Choose no FK on `jobs.script_run_id` for v1.** Enforce the association in the one canonical mint transaction, every claim/result reader, and reconciliation. Require a locked same-tenant parent and exact target before INSERT; atomically link both directions; refuse missing/mismatched parents instead of treating the job as legacy. Never hard-delete runs/targets through an application route. Add an orphan/mismatch diagnostic to reconciliation that reports corruption and prevents delivery without deleting evidence. The unique job `(script_run_id, agent_id)` and target `job_id` keys remain database duplicate defenses. The composite FK on the new target table enforces target/parent tenant consistency. Agent/client snapshot IDs and target `job_id` intentionally have no FKs: hard computer/job deletion must leave the historical selection, claim and result summary intact. Legacy jobs retain NULL and their existing FKs/behavior.

If a later review requires the jobs FK, it must be a **third, separate ALTER after column and indexes**, never folded into their statement. MySQL permits an INPLACE FK addition with session `foreign_key_checks=0`; restoring checks does not validate rows admitted while disabled. That alternative requires an independently verified orphan-free set, serialized writers and restoration on every exit. This design does not disable checks or choose that path. See [MySQL 8.0 foreign-key validation behavior](https://dev.mysql.com/doc/refman/8.0/en/create-table-foreign-keys.html).

Planning estimates below are assumptions for a healthy server, not measured production promises; this task does not inspect table sizes or connect to a database.

| Step | Expected duration / write impact | Release evidence required |
|---|---|---|
| Create the two empty tables | Normally milliseconds to under a second each, plus metadata-lock waits on referenced tables. | Fresh/upgrade schema parity and exact constraint/type checks. |
| INSTANT nullable column append | Normally milliseconds to under a second once locks are granted; no payload/output copy. | Verify actual MySQL version, table format and algorithm support on a representative test copy. |
| INPLACE secondary/unique indexes | Scan/build may take seconds to minutes or longer as row count grows; DML remains permitted during the build. Budget brief metadata-lock phases, typically under a second when uncontended, separately from build time. | Measure duration, disk/online-log pressure, concurrent result writes, and lock waits at representative row/output sizes. |
| jobs FK | Omitted: no third operation or FK-related copy/validation window in this migration. | Canonical-link, corruption, deletion and orphan-detection tests. |

Even online DDL needs exclusive metadata locks, and a waiting DDL can queue later requests. The session's five-second `lock_wait_timeout` bounds each metadata-lock wait, not total build time or all user-visible delay. Abort/replan on contention rather than killing unrelated transactions; always restore the session setting or close the migration connection. This is why INSTANT/LOCK=NONE is not a zero-downtime guarantee. [MySQL 8.0 DDL concurrency and metadata locks](https://dev.mysql.com/doc/refman/8.0/en/innodb-online-ddl-performance.html)

DDL statements commit independently. After interruption, inspect actual definitions and resume only unapplied statements through the release procedure; `CREATE IF NOT EXISTS` does not validate an existing definition. No unsupported `ADD COLUMN IF NOT EXISTS`, down-migration, history deletion or production SQL is authorized here. Applying the migration still needs Frank's approval, a measured rehearsal and the established backup/rollback procedure.

### Row contracts, credential changes and tenant boundaries

- **Frozen script and creator:** preserve exact body bytes/hash, language/platform/risk/name/version and the original local ID, suite subject, display name and role. Current rows decide execution authority. `selection_json` contains only entry/filter provenance, original script ID and optional source run; it is not executable SQL or a membership/state store. The request hash covers sorted target identities, snapshot and options. Deleting/editing the library item cannot substitute bytes in an accepted run.
- **Frozen target:** `(run_id, agent_id)` is immutable. Store the original tenant/client/site/group/agent UID and display names. No target may be added by heartbeat, claim or refresh. `target_count` equals all rows including disclosed exclusions; progress comes from row states rather than independent success counters. Register **both** new tables in `tenant_scoped_tables()` (`portal/lib/tenancy.php:127`) and scanner definitions; every query explicitly scopes parent and target aliases (`portal/lib/tenancy.php:586`).
- **Credential fingerprint decision:** keep a server-only SHA-256 of a purpose prefix, agent UID and `auth_token_hash`, not raw tokens or auth hashes. It is deliberately a *credential-generation* binding, not a stable installation identity. Both re-enrollment (`portal/public/api/enroll.php:174`) and **reset_token** (`portal/public/agent.php:375`, `portal/public/agent.php:384`) change it. A pending mismatch becomes `state=not_started, reason_code=credential_changed`, displayed exactly as **“Not started: computer re-registered”** with detail “The computer's registration or connection key changed. Select it again to start a new run.” Never silently drop the row or send the old intent using new credentials. Cron detects this even without a poll. Update reset-token handling in 2a to serialize credential rotation under the tenant-then-agent lock, preserving its admin-only permission; if claim wins first, that delivery cannot be undone. Already-delivered work retains its result/unknown history; a later mismatched-credential receipt is refused rather than misattributed.
- **Target state:** `pending`, `sent`, `succeeded`, `failed`, `unknown`, `skipped`, `not_started`, or `unavailable`. `pending` includes check-in, capacity, pilot, guard and pause waits with a controlled `reason_code`; no reservation exists. `sent` means committed delivery, not process start. At claim set immutable `job_id`, `sent_at` and `slot_expires_at=sent_at+360 seconds`. Receipt summaries retain status, nullable exit, receipt digest/time and finish time without a second output store. A missing child never resets to pending; preserve a known outcome or show unavailable/unknown as appropriate.
- **Parent state:** `phase=all|pilot|awaiting_release|rest|closed`; `paused_at/pause_reason` suspend admission without losing the pilot phase. `closed_at` ends admission permanently for finish, cancellation, deadline or authority change. `settled_at` means no pending target/normal result wait remains. Late receipts may revise outcomes without reopening. `review_epoch` supports explicit resume after reviewing outcomes (§6); it is never shown as a product concept. Parent `revision` supports refresh/change detection.
- **Retention and readers:** no target FK to current agents/jobs means the existing `jobs.agent_id` cascade (`portal/db/schema.sql:141`) cannot erase the target summary or claim/rate evidence. Missing output is shown as “Output no longer available”. No indefinite output retention is promised. Job lookup/export requires a same-tenant parent and matching target/job pair. Existing job-history readers, including `portal/public/agent.php:436`, must exclude linked jobs from another tenant after reassignment; audit other readers in 2a. Use frozen labels in old runs rather than new-owner computer data. Poll receipts require the original tenant/client/credential binding before any output write.


## 5. Creation, dispatch, and failure recovery

Proposed server code lives in `portal/lib/script_runs.php`, with pure validation/presentation helpers separated from transactional storage. Proposed operator routes are `script_run_new.php`, `script_runs.php`, `script_run.php`, `api/script_runs.php`, and `script_run_export.php`. They are future implementation files. PR 2a provides hooks/refusals/cron with **no create route**; PR 2b adds creation and the first UI.

### Create one run

1. Require login, the shared current execution-role predicate and CSRF. Resolve an already accepted request key before requiring a live prepared review for a new run. Take only the key and permitted choices from the request; script bytes, actor and tenant are server-owned.
2. Begin a transaction and lock the active tenant. Re-read the actor and script; lock selected computers in ascending ID order and validate current ownership/capability/credential against review. Obtain advisory real-time presence before locks, never through a network call inside the transaction. Changed script/assignment refreshes the review; connectivity follows the chosen policy.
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
  AND r.closed_at IS NULL AND r.paused_at IS NULL
  AND r.expires_at>UTC_TIMESTAMP()
  AND (r.phase IN ('all','rest')
       OR (r.phase='pilot' AND r.pilot_agent_id=st.agent_id))
  AND r.script_language IN (?, ?)
LIMIT 1;
```

Bind tenant from authenticated agent scope and language placeholders from supported `powershell`/`cmd` job types (adapt placeholder count to the supported subset). The `(agent_id, state, ...)` index leads to relevant target rows and primary-key parent probes. No `FOR UPDATE`, JSON parse, script-body read or per-tenant run scan belongs in this hint. It may be stale or advertise a target that subsequently waits for capacity/guard; only claim grants execution. No pending hint for a held pilot remainder, paused/closed/expired parent or incompatible platform. Preserve #974's version-gated real-time URL advertisement separately.

### Materialize and claim one child

1. Preserve ordinary queued jobs first. The ordinary claim/refusal/15-minute sweep must exclude `script_run_id IS NOT NULL`; only the run handlers may mutate linked jobs. Finish the existing ordinary-claim transaction before attempting lazy run admission when it selected no deliverable ordinary job. The by-ID branch at `portal/public/api/jobs.php:34` never enters this flow, and `job_rt_claim.php` explicitly refuses any non-NULL run link.
2. Find pending candidates through `script_run_targets` for this agent and tenant, joined to admissible parents as in the hint. Select only narrow columns, ordered by `last_considered_at, run_id`; inspect a bounded page, e.g. 32. Update the considered timestamp/reason under each selected parent lock so capacity-held early runs rotate behind other candidates on later polls. Do not scan every tenant run, parse JSON, or load all script bodies. Validate query plans with realistic history sizes; the target index includes the ordering columns.
3. For a candidate use a new transaction with **tenant, parent, target, current agent/actor, then job/repair** locks. Parent/target IDs are sorted when a mutation touches several rows. Require the tenant to be active for admission, lock/re-read the parent and exact target, and revalidate the authenticated credential/current computer after the first transaction. No payload leaves before commit. The ordinary no-job transaction is split out so its earlier agent/job locks cannot invert this order.
4. Reconcile due sent targets of this parent and evaluate its automatic-pause threshold before considering another dispatch. Check phase, pause/cancel/deadline, exact client/credential binding, current creator role, capability and Stop. Permanent changes close the pending target with an explicit reason. Busy work and a user's Deny remain waiting. Persist `reason_code=execution_guard_deny` for the latter and show the guard explanation in §6. A refusal does not consume a slot or count as a failed script.
5. Under the tenant mutex count target rows with `state='sent' AND slot_expires_at>UTC_TIMESTAMP()` for the per-run and tenant caps, and target `sent_at` within the last rolling 60 seconds for rate. Include delivered children of paused/closed/cancelled parents. Use `idx_script_run_targets_tenant_slot`, `idx_script_run_targets_tenant_sent` and the run/state index; retain target rows after child deletion so rate cannot be reset by deleting a job. Never use local process counters or cached progress as capacity authority.
6. Call `mp_job_insert()` with frozen language/body, original `created_by`, polling and validated server-only `script_run_id`. Extend its allowlist/INSERT shape only when that option is present. The run wrapper already owns tenant/parent/target locks. Validate target identity and creator before mint; force operator coordination/reservation for linked children. On INSERT the persisted job association is available to `repair_execution_reserve()`'s authority re-read, even before the target's job link is filled. Only this mint path may accept a pending target with a NULL job link, while holding it and verifying the just-inserted canonical job. Normal claim always requires both links.
7. Set the target's immutable job link in the same transaction, claim the 300-second repair reservation, transition the queued job to running, and set `state=sent`. Copy the actual `jobs.picked_at` into target `sent_at` and derive its 360-second slot deadline from that same timestamp; do not sample two potentially different seconds. Increment the live library row's run count only if still in the permitted catalog and write the dispatch audit. Commit all job/reservation/target/count/audit changes before returning the ordinary `{id, job_type, payload}` wire shape. Roll back everything on refusal/failure; no linked child is intentionally left queued between commits.

`saved_script_command_authorized()` checks the canonical job/parent/target association, matching creator/operator subject, frozen payload/type, current role, Stop and current suite-subject Allow/Deny setting at mint and claim. PR T's exact permission delta is in §2. The raw operator path stays admin-only, and scheduled/automatic jobs retain their own provenance. Linked children never get `script_dispatch_links` or borrowed automation approvals (`portal/public/api/jobs.php:357`, `portal/cron/script_dispatch.php:115`).

The unique `(script_run_id, agent_id)` and `(run_id, agent_id)` keys defend against duplicate minting. Once a job ID was assigned, neither a missing row nor an unknown result permits a replacement in that run. A retry creates a new parent. A response lost after commit can become an unknown outcome; neither job-ID deduplication nor a timeout proves exactly-once execution or physical completion.

### Result POST: lock before updating the job

Intercept a linked run receipt after input normalization and **before** the generic UPDATE at `portal/public/api/jobs.php:333`. A preliminary non-locking, agent-scoped lookup may discover its run ID; that lookup grants no authority. Begin the receipt transaction and take **tenant lock, then parent lock, then target/current-agent locks, then job/repair locks, and only then the job UPDATE**. Re-read all links and original credential/client/tenant binding under those locks. Do not update the job first and then try to acquire tenant/parent from a completion callback.

Require an immutable committed delivery marker (`target.sent_at`, matching `jobs.picked_at` and delivered repair receipt), and refuse never-delivered expiry/cancellation. Keep `delivered_via='poll'`. Atomically persist job output/status, target summary/digest, slot release, parent phase/pause/progress revision and receipt audit. A failed audit rolls back the receipt. Duplicate canonical status/nullable-exit/truncated-output digest returns success without another event; a conflicting terminal receipt preserves the first receipt. Late real results can replace a timeout-derived unknown, including after cancellation/deadline; they do not reopen admission or auto-resume a pause. Current creator revocation does not discard a legitimate result from previously delivered work.

Handle linked jobs entirely in this branch and return; do not run a second generic write or scheduled-script hook. `api/svc/job_result.php` and `api/svc/job_requeue.php` refuse linked children **before any mutation**, including a malformed linked row claiming real-time delivery. Missing/corrupt required run storage is an explicit unavailable/refusal response, never a fallback to unlinked execution or a generic result write. Existing NULL-associated jobs retain their prior receipt contract.

### Reconciliation and the six-minute slot

Add CLI-only `portal/cron/script_run_reconcile.php` with the active-tenant fan-out pattern at `portal/cron/script_dispatch.php:59`. Once per minute it pages due parents and sent targets through indexed deadline/slot queries, then takes the same tenant-parent-target-job lock order. It closes never-started targets at deadline, records credential/access/assignment changes, folds real receipts, evaluates pauses, and converges parent state. It never creates/replays jobs and no results-page GET mutates state. Include previously delivered outstanding rows when admission has closed; receipt authentication still follows existing tenant access rules.

For **linked script children only**, when DB time reaches `sent_at+360 seconds` without a trustworthy terminal result, change `sent` to `unknown`, mark an otherwise-running job `expired` without a fabricated exit/output, and release its dispatch slot. Keep the original job/reservation/history and accept a valid later polling result. The agent's process cap is five minutes (`agent/EightWestAgent/JobRunner.cs:107`); the extra minute is receipt grace, not proof the process stopped. Keep the existing `MP_SHORT_JOB_RUNNING_TIMEOUT_MINUTES=15` for unrelated job categories (`portal/lib/repair_execution.php:5`). The run receipt/cron/claim helpers implement their own six-minute deadline rather than changing that global constant.

Slot counts use the absolute deadline even if cron is late; a candidate's own due outcomes and pause decision are reconciled before its next admission, so a delayed cron cannot let that run skip its failure threshold. At 359 seconds a sent child holds a slot; at 360 it does not; normal cron visibility may lag by up to its one-minute tick. Admission still honors current computer work and any explicit Deny. A freed tenant slot may admit work on another computer; it never authorizes replay of the unknown child. Claims independently enforce offline deadlines, so late cron cannot deliver expired intent. A strict physical process-start deadline or cancellation would require agent work.


## 6. Pilot, automatic pause, cancellation, expiry, and retries

### Optional pilot

The review step offers “Try on one computer first”, unchecked by default. The user chooses one compatible target, preferably online. Only that row is eligible in `phase=pilot`; other targets stay pending with no jobs/reservations. An offline pilot displays its deadline and does not silently get replaced.

When a pilot result arrives, move to `awaiting_release`, show its output and “Run on the remaining 23 computers”. There is no automatic promotion in v1. Release is a CSRF-protected, idempotent POST by a current authorized operator; record who released it and when. The original creator remains the execution actor. A failed or unknown pilot also meets the pause rule below; show that reason and make the explicit remainder-release action acknowledge the pause, recording both release and resume atomically. It neither reruns the pilot nor overrides Deny. The deadline does not reset. If it has passed, prepare a new run with a fresh review.

### Automatic admission pause and explicit resume

This run-local behavior is requested by brief 2. It does not enable a blanket unresolved-work guard or block other independently authorized runs. Evaluate after each first result, each six-minute unknown transition and before a new child claim, under the same tenant/parent locks:

- `evaluated` is the number of distinct delivered targets in the current `review_epoch` with a known success, known failure or unknown outcome. Delivered missing-result evidence counts as unknown; pending/sent-within-grace/skipped/not-started targets are excluded. Each target counts once; a late receipt changes its category rather than adding another outcome.
- `bad = failed + unknown`. Pause at **`bad >= 3 OR (evaluated > 0 AND bad * 100 >= evaluated * 20)`**, whichever occurs first. The percentage uses evaluated outcomes, not the full selected fleet or in-flight jobs. There is no hidden minimum-sample floor: one bad first outcome is 100% and pauses admission. Example: 1 bad of 5 evaluated pauses at exactly 20%; 3 bad of 20 pauses by the absolute count even at 15%. The review page explains the early-stop behavior.
- When pending targets remain, set `paused_at`/`pause_reason=outcome_threshold` and an audit event once. They stay pending and the original deadline keeps running. With no pending targets, keep collecting already-sent results and finish with the true counts; do not offer Resume for zero remaining computers. Already-sent scripts can finish; this does not claim to terminate them. A receipt that crosses the threshold serializes with claim: once pause commits, no later claim in that run can pass; already-committed claims remain accounted for.

Show a persistent banner: **“Paused: 2 failed and 1 unknown result. Review the results before sending to the remaining 7 computers.”** Include the applicable count/percentage, pause time, failed/unknown filters, output/details, **Resume remaining computers**, and **Cancel remaining work**. Pending rows show “Waiting: run paused after failed or unknown results”. Late successes update the evidence but do not silently clear the pause.

Resume is an explicit CSRF-protected operator POST available to admin/tech after PR T. Lock tenant/parent, fold due receipts/unknowns, revalidate the operator and original creator, and show/require the current parent revision so a changed result set is refreshed instead of silently acknowledged. Atomically increment parent `review_epoch`, assign that epoch to still-pending and sent-within-grace rows, clear the pause, record the resuming person/time and acknowledge the displayed terminal outcomes in the audit. A repeated resume at the accepted revision/epoch is a no-op; it must not advance twice. Known outcomes from the prior epoch stay in history and totals, while new outcomes (including outstanding deliveries carried into the new epoch) can trigger another pause. Previously acknowledged unknowns are not automatically re-counted on a late receipt, and are never replayed. Resume cannot revive a closed/expired run, reset deadlines, bypass a pilot release, change the creator's guard or cancel already-sent work.

### Visible execution-guard wait

If the creator's explicit Deny holds a target, keep `state=pending`, `reason_code=execution_guard_deny` and show **“Waiting: execution guard is set to Deny because earlier work has an unknown result.”** Attribute the setting to the initiating person; link to the earlier work when the viewer has access. The initiating person may review/resolve that work or use their existing preference control to select Allow. Another operator's Resume does not change someone else's preference. Recheck on the next claim; missing/unset still means Allow. Waiting for this reason contributes neither a slot nor a failed/unknown outcome for this run. Do not hide it behind generic “Waiting for a slot”.

### Cancellation and claim races

“Cancel remaining work” sets `phase=closed`, `close_reason=cancelled`, actor/time and all never-delivered target outcomes atomically. Expire any linked child that is still queued with `picked_at IS NULL`, retaining its cancellation reason in the target state. Do not write a nonexistent `cancelled` value into `jobs.status`.

Cancel and claim compete for the same tenant lock. If cancellation commits first, no further child is admitted. If claim commits first, that child may execute: the response says, for example, “18 cancelled; 2 already sent and awaiting results.” There is no remote process-stop message in this protocol. Do not label an already-delivered script “Stopped” or suggest its changes were undone. Real results continue to update its row after cancellation.

The feature uses polling only. The generic service requeue path at `portal/public/api/svc/job_requeue.php:69` must reject a linked script-run child rather than clearing `picked_at` and redelivering it. Check this association before changing any state. Audit an attempted unsupported requeue; leave the actual outcome unchanged. Real-time dispatch and native claimant routes must never adopt a run child.

### Evidence-based result vocabulary

| Evidence | Shown to the person | Retry selection |
|---|---|---|
| Eligible target row, no recorded job | Waiting for check-in / Waiting for a slot / Waiting for pilot release / Waiting: run paused / Waiting: execution guard is set to Deny, with the specific reason | Not a failure; resolve the stated wait, cancel or wait. |
| Deliberate incompatible/offline exclusion | Skipped, with a reason | Not selected by “Run again on failed”. |
| Deadline or cancellation before delivery | Expired before starting / Cancelled before starting | Separate “Not started” filter; may prepare a new run explicitly. |
| Credential fingerprint changed before delivery | Not started: computer re-registered; explain registration or connection-key change | No silent removal or automatic replay; select again in a new run. |
| Claimed job, fewer than 360 seconds without a terminal receipt | Sent, waiting for result | Holds a dispatch slot until result or the six-minute deadline. |
| `done` and integer exit 0 | Succeeded | Never selected by failed-only retry. This proves a script exit, not every intended business outcome. |
| `error` with a reported exit, or `done` with a nonzero exit | Failed, with exit code and output | Included in failed-only retry. `-2` is the current runner's five-minute timeout; `-3` is its launch/exception failure. |
| Terminal status with NULL exit | Finished without an exit code; outcome unknown | Not silently treated as success or definite failure. |
| Six-minute result deadline reached with a committed delivery and no terminal receipt | Result unknown; no result returned in time | Slot released; contributes to automatic pause. Excluded from failed-only retry; an explicit new run is possible under Allow. Never automatic replay. |
| Recorded child ID missing from jobs | Result unavailable, with any preserved summary | Never converted back to pending or recreated. |

Run headers show totals for succeeded, failed, unknown, waiting, skipped, and not started. Every target is in exactly one category; a delivered unavailable result is unknown unless a prior definite summary survives. Completion means no pending intent or normal result wait remains; a pause with pending targets is not completion. “Finished with unknown results” differs from “All succeeded”. `jobs.status=running` begins at server claim, not precise process start. Show “Sent at” for `picked_at`.

The Windows legacy result route currently accepts expired rows without distinguishing never-delivered expiry (`portal/public/api/jobs.php:333`). For linked run children, enforce a non-NULL committed delivery marker and the original installation/tenant binding before any output write. An unsolicited receipt cannot turn a cancelled, never-started child into a success. Accept late real receipts for previously delivered children after the parent deadline/cancellation, and recompute summaries. Identical receipt retries return success without duplicate audit; conflicting terminal receipts preserve the first receipt and record the conflict.

For v1, `api/svc/job_result.php` must return 409 “Polling result required” for a linked run child before any generic result write, following the existing polling-only precedent at `portal/public/api/svc/job_result.php:51`. Its current generic writer changes `delivered_via` to real-time (`portal/public/api/svc/job_result.php:59`), which would destroy the run's channel provenance. Polling run results remain on the authenticated polling route. This is a protocol boundary, not another operator permission prompt.

“Run again on failed” creates a review for the failed subset using the **original frozen script**, new request key, new deadline, current operator and current target validation. Persist `retry_of_run_id`; the original run and output stay intact. Show that the library script may since have changed and offer a separate explicit choice to use its latest version. Revalidate the failed subset on submission so a late success can be shown as a changed selection instead of rerun blindly. Unknown, skipped, cancelled, and never-started targets require an explicit selection from their own filters. No background retry of a script execution is part of this design.

## 7. Entry points and results wireframes

All numbers and names below are synthetic. Reuse Milepost's existing tokens, focus styles, tabs, and table/phone patterns. Use one filled action per step, sentence case, 14px body text, visible control borders, and 44px phone targets. Preserve shared `assets/w365/` files unchanged. Show local dates with timezone context; keep UTC in storage/export. Do not expose database IDs, hashes, raw state enums, or migration details in the ordinary user flow.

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

Output opens in an accessible details panel or separate page with computer, script, sent/finished times, exit code, escaped plain-text output, Copy and Download. Load one output on demand rather than every child's potentially large payload. The API caps output at approximately 1 MB and appends a truncation marker (`portal/public/api/jobs.php:311`); display that marker and do not promise complete logs. Render via `e()`/textContent, never HTML. Keep NULL exit codes distinct from zero.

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
| `script_run_paused` / `script_run_resumed` | System pause: failed/unknown/evaluated counts, threshold and epoch. Resume: current person, original creator, reviewed revision/outcome counts, old/new epoch and pending count. No execution replay. |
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
| `portal/lib/script_runs.php` and focused pure helpers | Scoped selection, snapshots, role checks, idempotency, admission budgets, phase transitions, result fold, CSV. |
| `portal/lib/jobs.php`, `portal/lib/repair_execution.php` | Nullable parent option and narrowly attributed operator admission/claim; preserve existing callers and Allow/Deny behavior. |
| `portal/public/api/heartbeat.php`, `portal/public/api/jobs.php` | Indexed target hint; lazy child creation/claim; tenant/parent locks before result UPDATE; run-only six-minute timeout. |
| `portal/lib/job_rt_claim.php` | Preserve #974's by-ID wake-up claim and explicitly refuse linked run jobs; never invoke lazy creation. |
| `portal/public/api/svc/job_requeue.php`, `portal/public/api/svc/job_result.php` | Refuse linked run children on these service routes; preserve polling provenance and prevent redelivery. |
| `portal/cron/script_run_reconcile.php` | Tenant-scoped deadline/unknown/aggregate convergence without remote execution. |
| `portal/lib/tenancy.php`, tenancy test/scanner definitions | Register both tenant-owned tables; ensure suspended/closed tenants cannot start pending work. |
| New run pages/API/assets; `automation.php`, `computers.php`, `client_dashboard.php`, `agent.php` | Shared entry/results; scope existing history to parent tenant; serialize token reset in 2a; saved-script role parity and singleton routing only in T. |
| Migration, schema and operational docs | Additive storage, reconciliation schedule, rollout/rollback, truthful permission and platform documentation. |

Install schema first (1), then all admission/result/refusal/cron hooks (2a), then the create route and UI (2b). Each may ship independently in that order; **all hooks must be present before any creation surface exists**. Missing required storage/helpers yield a clear unavailable-feature error and never fall through to unlinked jobs. NULL-associated jobs retain their behavior.

Rollback is not simply replacing PHP with a pre-feature version: that version cannot enforce parent deadlines/identity on a linked queued child. Stop new run submissions/admission, close never-started intents, expire and verify any unclaimed linked children, and let already-delivered work settle through the compatible receipt code. Keep the additive schema/history. Prefer a compatible forward fix while receipts are outstanding; do not drop storage or reset delivered jobs. Rehearse this alongside normal deployment health/rollback gates after separate release authorization.

## 10. Test and gallery plan

This section specifies future implementation qualification. None of these runtime tests was executed for this document-only task.

### PHP and repository checks

- Add pure tests for the current admin-only baseline and PR T's decided saved-script parity; preserve raw/management admin-only checks. Cover Allow/Deny, compatibility, selection deduplication, 0/1/500/501, nullable exits, stable totals, pilot phases, deadline/retry boundaries and distinct unknown/failure outcomes. Verify pause math at 0 evaluated, 1/1, 1/5, 2/11 and 3/20; skipped, pending and within-grace sent targets do not dilute or inflate it.
- Exercise real controller handlers with synthetic sessions: unauthenticated/viewer/tech/admin, CSRF failures, foreign run/client/site/group/agent IDs, missing scope, forged request hashes, changed script revision, expired review and accepted-key recovery. Verify output and exports use the same tenant boundary.
- Extend `portal/tests/jobs_lib_test.php` for the new optional association and prove existing INSERT shapes are unchanged. Extend capability, operator/repair, scheduled-script and service-route tests rather than weakening old assertions to fit a new bypass.
- Test escaped output and Unicode names, NULL versus 0 exits, formula-safe CSV, atomic audit rollback, receipt retry/conflict handling, unavailable storage versus an empty list, and target summaries after child deletion. Pin guard-wait and credential-change wording. Missing run parents and forged saved-script associations never fall back to legacy execution.
- Run PHP syntax checks and existing repository/tenancy scanners. Add explicit new tests to `.github/workflows/ci.yml:56`; the CI lists PHP tests individually, so adding a file alone does not run it.

### MySQL integration and races

Use a disposable MySQL 8 schema with two synthetic tenants and genuine InnoDB transactions, following `portal/tests/script_dispatch_mysql_test.php:19`. No real computers execute jobs. Add migration and run-lifecycle tests to the existing MySQL job at `.github/workflows/ci.yml:226`.

Required cases:

1. Upgrade populated old tables and create a fresh schema; verify NULL legacy jobs, exact FK types/names (no jobs-parent FK), indexes, unchanged job enum, multiple legacy jobs per agent, unique child association and interrupted migration resume. Rehearse separate INSTANT column / INPLACE indexes on representative large-output history with concurrent writers; prove unsupported algorithms fail, metadata waits time out, and no automatic COPY occurs. Test composite target/parent tenant integrity and orphan diagnostics. Measure row-based 500-target creation and update costs.
2. Two create requests with the same key produce one parent, N targets and one audit. Different hash/actor cannot adopt it. Fail after parent insert, halfway through targets, after audit and around commit; recover with the same key. Selection count, frozen fields and parent/target tenant relation must remain consistent.
3. Two polling workers for one target produce at most one child and one reservation. Fail after INSERT, association, dispatch-count change, reservation or audit: all roll back. Fail after committed delivery: no replacement or automatic replay.
4. Many connections contend for run/tenant capacity and the rolling-minute quota. Count actual target claims including paused/closed/cancelled parents and missing child rows. Test 359/360/361-second boundaries, delayed cron, receipt just before/after timeout, and late success releasing no slot twice. Unknown retains job/repair evidence; unrelated jobs retain 15 minutes. Prove a freed slot can serve another computer without replaying the old child. Use EXPLAIN and realistic historical runs to prove heartbeat/candidate lookup starts from `(agent_id,state)` and budget queries use target indexes; no JSON extraction/full tenant-parent scan. Capacity-held early candidates rotate fairly.
5. Deterministic barriers force cancel/pause/resume/result/cron-versus-claim, deadline-versus-claim, account revocation, tenant suspension/reclaim, client move, archive, re-enrollment, **reset_token**, Stop, capability change and script-edit-versus-create races. Force result and claim on separate connections; both take tenant then parent before any linked job UPDATE. Pending credential changes show “Not started: computer re-registered”; they never vanish or execute with a new key. Delivered work keeps its evidence. Each outcome matches the transaction that won.
6. Offline intent waits without a repair reservation, then claims after heartbeat. Never-returning targets expire via cron. Delayed cron cannot permit late claim. Offline pilot does not release the rest; pilot release is idempotent and retains the original deadline.
7. Force creator guard Allow and Deny with prior unknown work for admin and tech. Deny leaves a pending target with its exact reason, no child/reservation/slot, and no failed-script contribution. Resume by another operator cannot change the creator's setting. Missing/unset or an explicitly chosen Allow permits otherwise eligible new work; current busy work still coordinates. No cross-fleet unresolved-history block. Retain all existing raw-command rejection assertions and add every T case in §2.
8. Receipt tests cover wrong tenant/credential/job, never-delivered cancelled expiry, late result after cancellation/deadline/pause, identical/conflicting receipts, audit failure, job deletion and summary survival. Inspect transaction order before writes. Reject service results/requeue and by-ID real-time claim for linked children even when a row is incorrectly labelled real-time; preserve #974's ordinary real-time tests. No branch may invoke lazy creation from `?job_id=` or rewrite polling provenance.
9. Script edit/delete after accepted creation leaves frozen execution bytes unchanged; no accidental new approvals or scheduled-script signal links. Failed-only retry uses new IDs and original script bytes, excludes unknowns, and detects a late changed result.
10. Cross-tenant result/history/export access stays closed even after a device moves. Current computer job history must not expose an old tenant's linked run. Audit failure and result reconciliation cannot launder another tenant's output.
11. Automatic pause occurs at either threshold exactly once, including six-minute unknowns, first-outcome failure and failed/unknown pilot. Already-sent work can report; remaining targets cannot claim after pause commits. Duplicate/late receipts never double count. Resume acknowledges an exact revision, retains history/deadline, carries outstanding sent targets into the new epoch, and can pause again on new outcomes. Test stale/repeated resume, a terminal late result after acknowledgement, pilot-release/resume atomicity, cancellation/deadline while paused and unavailable delivered outcomes.

Container execution belongs only to a separately authorized CI/Coastline task with its own disposable schema/Compose project/unused loopback port and cleanup. The present brief forbids Docker and server access; it grants no test-host allocation. Do not start Docker Desktop or use production/old rollback containers. Rehearse live check-in and script completion on an explicitly allocated synthetic/test computer only in the later implementation/release workflow.

### Browser behavior and gallery states

Extend the existing Playwright workflow (`.github/workflows/browser.yml:37`) and computer-list/run coverage (`.github/workflows/browser.yml:70`, `.github/workflows/browser.yml:99`). Test actual POST/controller behavior and rendered fixtures: all entry points, single/multi admin/tech parity, management/raw refusals, selection persistence, stale script/review, duplicate/lost-response recovery, pause banner/filters, stale-revision resume, pilot release, guard-wait detail, credential-change message, cancellation race, failed-only retry, output/export, refresh recovery and keyboard navigation. Verify no new frontend dependency.

Add deterministic synthetic seeds/states in `portal/tests/screens_gallery_seed.php`, its DB/stubs, and `portal/tests/screens_gallery.mjs:197`. Capture at 1440px and 390px in light and dark; the current common gallery views at `portal/tests/screens_gallery.mjs:74` include desktop light/dark and mobile light, so add mobile dark explicitly for these states. Exercise high contrast, reduced motion, focus and 200% zoom separately. Run the existing overflow/button/table checks.

| Gallery group | Required states |
|---|---|
| Entry/selection | Library runnable/artifact rows; zero computers; all matching; mixed clients; site/group; 501 selected; hidden selected rows; all incompatible. |
| Review | Online-only; mixed offline; skip offline; 24-hour wait; optional pilot; large count with default guidance; stale selection/script correction. |
| Active run | Partial successes; many waiting; rate-limited; guard Deny with reason; automatic pause at each threshold; resume/stale resume/re-pause; offline pilot; pilot success/failure/unknown; waiting for release; cancellation with already-sent work. |
| Outcomes | All succeeded; mixed failure; no computers started; all skipped error before creation; six-minute unknown; late result while paused; computer re-registered after reset; output truncated/unavailable; NULL exit. |
| Access/errors | Admin/tech execution parity after T; current admin-only earlier slices; unadmitted viewer; foreign run; tech direct raw/edit/share/delete refusals; schema unavailable; refresh failure preserving rows. |
| History/export | Empty history; multiple runs with long synthetic names; filtered failed subset; linked retry; export menu; output panel with long lines and malicious-looking text. |

Review actual renders before integration. A screenshot is UI evidence, not proof of tenant isolation, migration safety, agent completion, or customer acceptance.

## 11. Ordered shippable PR slices and dependencies

Each slice has documented behavior and validation. This is a future plan; this task opens no PR. Brief 2's split of PR 2 into 2a/2b and its separate technician-access PR expand the earlier five-slice plan to seven. Keep the labels below so dependencies are unambiguous. These are seven ordered PRs, not permission to implement them in this design task.

| Order / PR | Dependencies | Deliverable | Shippable boundary and checks |
|---|---|---|---|
| 1 / PR 1. Storage and scoped foundation | Current main including #973/#974. | Parent/target schema, separate jobs column/index DDL, canonical association/row helpers, tenant registration, snapshot/audit/result contracts and migration/rollback docs. | No run-producing route. Legacy NULL jobs unchanged. Real MySQL fresh/populated migration, lock/algorithm/index-plan and idempotency tests. Frank approves eventual migration application. |
| 2 / PR 2a. Hooks, refusals and cron | PR 1 schema/helpers installed. | Indexed heartbeat hint, lazy claim, saved-script operator reservation/authority seam (still admin-only), six-minute target slots, pause evaluator, tenant-parent-before-result-update handling, service/by-ID refusals, generic-sweep exclusions, history scoping, serialized token reset, reconciliation and corruption diagnostics. | **No create route, create POST action or execution button.** Synthetic test fixtures may seed runs. All lifecycle/race/refusal and #974 regressions pass; rollback/late receipt rehearsal and cron installation documented. Existing ordinary jobs work. |
| 3 / PR 2b. Create route and first complete UI | PRs 1 and 2a, including installed cron and all result/refusal hooks. | Admin one-client selection from Fix library, review/create, offline deadline, results/output/history, cancel, visible guard/credential reasons, automatic-pause banner and explicit resume. | First usable end-to-end multi-run. Creation cannot ship with partial hooks. Real controller/MySQL/browser/gallery evidence, duplicate-submit/claim/receipt/pause/cancel tests. No temporary extra activation approval. |
| 4 / PR T. Technician saved-script access | PRs 1, 2a and 2b. | All exact §2 changes: active admin/tech parity for saved scripts on one/many, singleton-parent path from `agent.php`, narrow mint/claim authorization and truthful technician attribution; script management/raw commands remain admin-only. | Its **own PR**, separate from selection/UI additions. Preserve raw-tech refusal tests; qualify direct controller and claim-time role/guard/revocation matrix, equal budgets and native-page regression. The role decision is already made; no second role approval gate. |
| 5 / PR 3. Selection everywhere | PR T and 2b shared flow. | Site/group/filtered/all-client selection, computer-list multi-select, client-page entry and multi-client counts. | Same normalized frozen-target resolver for all entries and both roles. Cross-tenant, stale selection, hidden selection, pagination and phone/keyboard tests; no new permission changes. |
| 6 / PR 4. Optional pilot and continuation | PRs 2a/2b and T; integrate after PR 3 in this sequence. | Pilot choice, held remainder, pilot output, explicit release, failed/unknown pause acknowledgement and attribution. | All-mode unchanged; no automatic promotion/deadline reset. Offline pilot and release/resume/cancel/result races plus full gallery. |
| 7 / PR 5. Result follow-up and exports | PRs 2b, T and 4; follows PR 3/4 in integration order. | Full outcome filters, failed-only new run with original snapshot, linked history, CSV, output download and final accessibility/responsive/error review. | No source-run mutation/replay; qualify export tenant scope/formula escaping and late-result selection. Complete operator/operations docs and acceptance evidence. Earlier slices already provide usable accessible results and pause/guard explanations. |

Execution-role parity, normalized target storage and the separate permission/hooks/UI slices are decided by brief 2. Review the proposed numerical budgets and exact pause denominator, preserve typed confirmation as absent unless Frank asks for it, and obtain migration approval only when a release would apply SQL. Refresh shared ownership and exact source before implementation/integration. No source or design evidence establishes production/customer acceptance.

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
