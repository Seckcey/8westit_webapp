# Staff-selected Westy alert queues

Persistent, finite queues are available in **Needs attention**. Production activation completed on October 2, 2026 Pacific time (October 3 at 02:58:53 UTC), covering all nine remaining ordinary customer records and eleven compatible Windows endpoints. The existing automatic-start policy remains limited to agent 4 / 8 West Ventures.

New installations still default off. Deployment, schema installation and permission to use a client/computer remain separate gates. The Mac and Linux endpoints do not support this Windows PowerShell troubleshooting queue; offline devices and unresolved execution history retain their existing admission checks.

## Behavior

An active administrator or technician with `auto` or `yolo` permission can select 1–50 alerts and click **Start Westy**. The list shows execution order, client, computer and device ID. Select visible respects filters; selection survives refresh and suspends automatic page refresh. An idempotency key recovers the same queue after an uncertain Start response.

One queue reserves a tenant. Existing sessions, unsettled jobs and unfinished ticket claims must be reconciled first. The existing `cron/westy_workflow.php` advances one bounded transition per invocation, normally once per minute. Closing the browser does not stop it. Queue snapshots and saved-session views only read evidence.

Before each item, the worker checks client identity, exact customer/device scope, staff permission, assistant approval, Windows PowerShell capability, fresh heartbeat and live command connectivity. Offline or unconfigured items become **deferred**, with a specific reason. Explicit Retry is limited to unstarted deferred items. No identity, scope grant, recipe or unattended-start policy is created.

Only the existing exact-byte storage, memory, services and processes checks run automatically. Every other operation, including an otherwise approved repair recipe, needs this queue's per-action approval. The card shows the bound client/device, alert, rationale, exact script, impact and expiry. Unknown effects and reversal remain unverified. Reviewed recipes describe known interruption and recovery limitations. Model output and YOLO cannot expand automatic authority.

Approval lasts 15 minutes, is single use, and binds the operation, target, policy, assistant/recipe fingerprints and queue generation. Accepting it does not send a command. The worker and existing delivery path revalidate authority and conditions. Pause/resume invalidates outstanding approvals. Changed or expired proposals require fresh review. Decline remains available without connectivity or unexpired execution authority.

**Pause** prevents new work and retains the tenant reservation. **Stop** cancels only never-delivered work and prevents later items from starting. **Skip** hands off an item after delivered work is accounted for. A delivered command with an unknown result keeps its device fence through lease expiry, stop, worker restart or tenant reassignment. Only real result evidence or the existing protected reconciliation process can settle it.

The next item starts after verified recovery or a bounded technician handoff. A successful job or generated report alone does not verify recovery. The original alert/rule must retain its identity, fresh healthy monitoring must follow the linked job, and Safeharbor must confirm the result. C: evidence cannot verify E:. The original monitoring threshold is frozen at start. The two-hour deadline sends settled work to review; it never releases unknown delivered work. Saved queue sessions remain read-only: technicians review evidence and take over the ticket using existing supported controls.

## Release gates

Review the exact final PR head, CI, source gap from the actual running release, ownership, health and active jobs with the project coordinator. Use the established protected backup/archive/receipt procedure for migration `westy_alert_queue`. It creates only `westy_alert_queues`, `westy_alert_queue_items` and `westy_queue_approvals`; no existing tables or application rows change.

Sync and hash-check these server tools at the exact target SHA: `migration_lib.sh`, `remote_migrate.sh`, `apply_westy_alert_queue_migration.php`, `westy_alert_queue_migration_contract.php`, its catalog JSON and shared `westy_diagnostics_migration_contract.php`. Tooling attestation: `SYNCED MILEPOST WESTY ALERT QUEUE TOOLS FOR <target SHA>`. Apply phrase: `APPLY MILEPOST WESTY ALERT QUEUE MIGRATION`. The PHP applier alone does not replace the receiver lock, verified backup or receipt procedure.

Only exact pristine S0 is admitted for initial DDL; exact empty S2 is required afterward. Partial creation, drift, bad hashes and missing prerequisites refuse. Preserve the original backup after interruption and arrange operator recovery. Partial DDL never resumes automatically. Do not replay the generic first-apply path over populated queue tables.

For a new installation, deploy with `westy_queue.enabled=false` or absent before applying its reviewed migration and activation. All three absent tables are supported only while disabled; partial or unreadable storage refuses rather than losing fences. An authorized activation requires the migration, `repair_execution.enabled=true`, installed execution/reconciliation ledgers, a healthy existing worker and signed Safeharbor integration. Use verified active customer/device lists and preserve repair-recipe switches. Each `auto_start` entry now requires its own exact `customer_ids` and `agent_ids`, intersected with the global workflow scope. Missing policy lists stop automatic starts. Populate them with the previously approved pilot scope before deploying an existing enabled policy. Broad selected-queue access does not expand those lists or `auto_start.rule_keys`.

An exhausted legacy first claim can be retired with `portal/cron/westy_retire_handoff.php` only by an active tenant administrator, using exact tenant/user/session/workflow IDs, the original pending-body SHA-256, an authorization reference and `--confirm="RETIRE UNCLAIMED WESTY HANDOFF"`. This is an operator CLI and must never be scheduled. Without `--confirm`, it returns a snapshot only. Coordinate the operation and retain a verified backup first. The CLI holds the existing queue/session locks and refuses any command, repair or queue-item history. Safeharbor must authoritatively return `workflow_not_found` for the exact signed status request; a transport failure, existing remote workflow or uncertain result refuses retirement. The session becomes `aborted`; its original pending claim, attempt count and remote facts remain unchanged. A payload-bound local marker and administrator audit release only this stale handoff's queue fence. This does not delete a ticket, resolve an alert or claim repair success.

When rolling back to a version that predates separate automatic-start scope, disable automatic-start policies or restore the prior global customer/device allowlists before switching source. Older versions ignore per-policy lists. Retired handoffs retain ten exhausted attempts and therefore remain unable to replay under the older runtime, although its queue may still display them as blocking operator holds.

Historical context: the original E: inspection concerned Trueskil client 10 / endpoint 15 (`DESKTOP-FB8I8FE`). On October 2, 2026, the owner authorized removing that client and archiving the endpoint. The supported lifecycle completed at 01:53:14 UTC on October 3: endpoint history was retained under reserved client 13, two setup keys were invalidated, 52 LAN-discovery rows were preserved, and both original undelivered directory/identity events were retained alongside inactive version-2 events. Trueskil is no longer an activation target; its retired identity must stay outside broad dispatch lists. No E: repair or recovery is claimed. The verified root-only rollback and receipt are under `/srv/8west/apps/milepost/deploy-state/backups/westy-cleanup-20261003-01a0fd64/trueskil-apply-01/`. Ticket 488 was preserved.

The same authorized cleanup deleted only Safeharbor ticket 392 and its single owned intake message, while aborting local session 4 in one transaction. The deployed operator CLI then received signed authoritative confirmation that the remote workflow did not exist and retired the stale local handoff. Its original pending bytes, ten attempts and remote facts remain intact. The alert was not resolved and no repair success was recorded.

## Rollback

The older runtime does not understand queue approvals or `westy_queue.enabled`; retaining additive tables alone is insufficient. Prefer keeping the new runtime with queue admission disabled while draining and reconciling work.

Before an older-runtime switch, record releases, configuration values, queue/session/job IDs, receipt states and verified backup hashes without secrets. In a coordinated maintenance window disable **all** execution entry gates understood by the old runtime: `westy_queue.enabled`, `westy_workflow.enabled`, `westy_repairs.enabled`, `repair_execution.enabled` and `ai.enabled`. Account for the temporary effect on ordinary Westy chat/diagnostics. Suspend workflow/provider advancement and confirm no old worker can continue with cached configuration. Leave agent result ingestion available.

Under the new runtime, stop queues and refuse only never-delivered jobs through their existing transaction/fence path. Retain delivered uncertainty. Hold the runtime switch if an in-flight action or provider turn cannot be safely accounted for. Do not fabricate results, reset ownership, delete approvals, drop ledgers, broaden repair scope or release on a timer.

Keep all queue, approval, session, workflow, job, execution and observation tables through rollback. The old execution ledger must refuse automated delivery with its gate off and block successors on unknown delivered jobs. Verify actual job delivery and portal health on the rollback release. Keep gates off until the queue-aware runtime and permissions are revalidated; restoring old configuration blindly can restart older behavior.

## Validation

The isolated Coastline fixture uses synthetic MySQL, presence, AI and Safeharbor responses. It issues no customer endpoint command, identity write, scope expansion, billing or customer message.

- `portal/tests/westy_alert_queue_mysql_test.php` exercises real worker/dispatcher transactions: idempotency, overlap, live readiness races, concurrent controls, tenant movement, approvals/policy changes, single consumption, delivered uncertainty, recipe review and two alerts verified in order. It also applies the pinned migration and refuses partial/drifting schemas.
- `MP_QUEUE_ROLLBACK_SOURCE` enables release rehearsal against an independently extracted older portal. Predecessor `f7dbdce47f4709a6622445eee55817c6669374f8` refused reserved and delivered commands with shutdown gates off and retained evidence in the synthetic fixture. This is not an executed production rollback.
- `portal/tests/westy_alert_queue_browser_test.mjs` renders actual pages/JS/API boundaries, production CSRF functions and scoped readers at 1440/390 pixels. UI state changes use a synthetic model; MySQL tests supply execution proof. The linked evidence path exercises the diagnostic API while provider locks are unavailable.
- Existing command, workflow, tenancy, migration and browser regressions plus exact PR/default-branch CI remain release requirements. Record final results and the live marker separately.

Automated browser tests use Playwright. The coordinator independently reviewed the private synthetic preview in the in-app browser, and the production activation received a signed-in Chrome check of cross-customer selection without starting work. Stop task containers and the loopback SSH tunnel, and close task preview tabs after acceptance. Desktop Docker remains disabled.
