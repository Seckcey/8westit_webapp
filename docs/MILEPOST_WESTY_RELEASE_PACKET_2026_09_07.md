# Milepost Westy release and activation packet

Application source from [PR 466](https://github.com/Seckcey/8westit_webapp/pull/466)
merged as `a4d075338e3e329ce5a36a23102824aba916ae19`. Exact-main
[CI 34109375756](https://github.com/Seckcey/8westit_webapp/actions/runs/34109375756)
passed, including 16 real MySQL migration checks, nine actual two-connection
start-lock checks, 87 workflow, 23 driver, 21 actual worker and 36 browser
checks, plus the existing tenancy, repository and selected platform suites.
The actual signed Milepost/Safeharbor exchange passed 90 checks and the fresh
Coastmark HTTP import/handoff/replay passed 13 assertions on synthetic data.

**Released with founder approval on 2026-09-08 UTC.** The reviewed combined
migration/application release passed `34174528232`; the current app is
`6808dc10eecc641d479dd2271e816bb023cf3d3f` after the phone-only follow-up.
The final workflow schema is S2 without drift. Customer workflow, automatic
start, billing handoff, posting and sending remain disabled.
See [actual release and backup receipts](WESTY_PRODUCTION_RELEASE_2026_09_08.md).
The earlier refused source-only audit is historical evidence of the required
first-release ordering; it is no longer an outstanding deployment blocker.

## Historical starting point and first-release procedure

The following preflight and initial migration procedure describe the now-completed
release. Do not reuse the old baseline as the current production SHA.

Read-only inventory on 2026-09-07 at 10:02 UTC verified `milepost-ec2` as
`ip-172-31-31-195`, application root `/srv/8west/apps/milepost/current`, and
protected live SHA `ce25e36c011d4f404171e1dc3f05122f34c73960`. The exact
reviewed introspector returned S0, `prerequisites_ok=true`, `drift=false`,
no mismatches, one existing diagnostic session and zero workflow/marked rows.
Configuration and both Milepost cron definitions had identical hashes and
metadata before/after. No SQL, installed-tool, application or service mutation
occurred. Re-read the baseline before execution.

Evidence is retained in
`D:/projects/_codex_closeout/suite-ux-20260907/westy-workflow-readonly-preflight-fd629200.json`.
The isolated introspection tooling has the same Git bytes as the merge; it is
under `/tmp/westy-workflow-preflight-fd629200-OOM3tQgU`, not installed in the
live deploy tool directory. The Docker/application data volume had
2,419,556,352 free bytes; root/tmp had 4,000,272,384. Do not prune other
products' rollback images to make space.

The protected release guard is
`tools/deploy/confirm_migration.sh`: it requires the fixed workflow migration
when the accepted production tree does not yet contain the workflow. A
`mode=migrate` operation alone does not advance that accepted application SHA;
therefore follow a migration-only step with `mode=deploy` and the same fixed
migration selection, allowing the verified completed receipt to make the
second migration invocation a no-op. Alternatively use one reviewed combined
`mode=deploy` operation selecting the migration. Never select `none` for the
first application release. The preflight audit uses the same migration
selection after exact server-tool sync.

The application itself defaults off and the pre-schema UI fallback is tested,
but that compatibility does not override the protected release order. Preserve
configuration, installer artifacts, agent versions and `/etc/cron.d/milepost`.
The worker is not installed by deploying its source. No customer command,
ticket close, invoice posting or email is part of this schema/source release.

## Exact protected migration

Only the following fixed selection is part of this packet:

| Field | Reviewed value |
| --- | --- |
| Migration selection | `westy_alert_workflows` |
| Git artifact | `portal/db/migrations/2026-09-07_westy_alert_workflows.sql` |
| Size | 1,477 bytes, LF Git blob |
| Full SHA-256 | `1dda6b355e9d1ab46fa629e55f9298f50f9916b467999535c7f4d331de8f8f5d` |
| Executable SHA-256 | `faa08c39637631c49ffe8cf42ef7233b5d60a74fa8be55c39228cd3a83ebeec5` |
| Existing object change | Nullable `CHAR(36)` workflow marker on `westy_diag_sessions` |
| New object | Empty tenant-owned `westy_alert_workflows` table with exact unique keys and restrictive foreign keys |

No existing diagnostic session, probe, alert, agent job or client value is
rewritten. The protected verifier checks the existing diagnostics shape and
receipt before proceeding. It recognizes only the exact initial shape (S0),
the interrupted nullable-marker-only shape with no marked sessions (S1), and
the final exact table/marker shape (S2). Existing unexpected objects, schema
drift and unexplained populated state are refused. A repeated final-state
application requires the protected successful receipt; an interrupted
continuation requires the recorded backup and intent.

Production SQL must go through the repository's protected migration workflow.
First sync and hash-check the approved server tooling from the exact target:
`migration_lib.sh`, `remote_migrate.sh`,
`apply_westy_alert_workflows_migration.php`, and
`westy_alert_workflows_migration_contract.php`, including their already
installed verified diagnostics dependencies. Preserve the prior tool bundle.
Then use the fixed workflow fields:

| Field | Value |
| --- | --- |
| `expected_sha` | Exact reviewed green current main SHA |
| `expected_current_sha` | Freshly verified deployed application SHA |
| `mode` | `migrate` |
| `confirmation` | `MIGRATE MILEPOST DATABASE ONLY` |
| `migration` | `westy_alert_workflows` |
| `migration_confirmation` | `APPLY MILEPOST WESTY ALERT WORKFLOWS MIGRATION` |
| `migration_server_tooling_confirmation` | `SYNCED MILEPOST WESTY ALERT WORKFLOWS TOOLS FOR <expected_sha>` |

The fixed applier takes/verifies its protected backup, serializes the change,
checks exact postflight shape and unchanged session count, and writes an
auditable receipt. For a combined release, use `mode=deploy` and `confirmation=DEPLOY MILEPOST PRODUCTION` with the same migration selection and both migration confirmations. Retain the protected database and application backups and verify the final receipt and deployed SHA. Do not paste the SQL into a database shell or interpret this packet as approval.

The exact `a4d0753` release tooling and protected migration package were also
built locally without installing anything on production. The package SHA-256
is `cc5a030d8cc4c11c67ded5cf630c6cc532edbfab04d6cea4f4e5712a2ba12035`.
The complete package, per-tool hashes, prior server-tool inventory and release
manifest are retained in
`D:/projects/_codex_closeout/suite-ux-20260907/milepost-migration-a4d0753/`.
If a documentation merge advances main, verify identical application,
migration and deploy-tool trees, rebuild the package for that exact green
main SHA and retain the refreshed manifest before the protected release.

## Integration and customer activation

Safeharbor's [reviewed migration and activation packet](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/westy-workflow-release-packet.md)
covers migration 025, its narrow runtime health-function grant and signed
workflow/billing receiver. Its source is deployed at
`d32d66ea50c9bc6a807d947e51213db7604c8cb2` with migration 025 applied and those new gates off.
Coastmark's [reviewed billing release packet](https://github.com/Seckcey/coastmark/blob/main/docs/MSP_WORKFLOW_RELEASE_PACKET_2026_09_07.md)
covers the handoff/delivery evidence migration and the separate immutable
posting-receipt migration, forced organization isolation, exact prebuilt
runtime image, invoice review, and separately approved posting and sending
policies. Both migrations are now applied and source `0e73d195f78ec15f170bc6288a05c5995d5407c2` is live with the new gates off.
The financial policy extension is merged in
[PR 79](https://github.com/Seckcey/coastmark/pull/79). Neither this source
release nor a schema approval grants authority to post or send an invoice.

Milepost's protected `westy_workflow` configuration starts with `enabled=false`,
an unset dedicated `hmac_secret`, and empty `tenant_slugs`, `customer_ids`,
`escalation_assignees` and `auto_start` collections. Activation must identify
the actual MSP/tenant, permanent customer UUID, named Windows computer,
active sponsor, allowed alert rules and exact fallback technician identity.
Do not infer these from names or grant all clients access. Configure the
matching dedicated service identities and keys through each application's
protected mechanism, without logging their values.

Confirm the billing basis, actual agreement rates, recipient, posting and
sending limits, named approving owner, policy revision and expiration before
financial activation. The implemented billing source is existing approved
Safeharbor time. A repair without approved billable time pauses for review;
automatic elapsed-time billing and fixed repair fees are not implemented.
Retain the full reviewed policy and approval record in the protected operator
record so its receipt hash can be reconciled later. Do not store private
policy values or keys in this public release packet.

Approve the current assistant revision after enabling the intended scope;
the workflow prompt and exact reviewed catalog are included in that revision.
Only exact reviewed storage, memory, service and process checks may run under
an automatic-check permission. Every generated script waits for its exact
hash-bound approval, including users whose standalone preference is YOLO.
Do not approve a placeholder script or issue a live command merely to prove
that a page works.

The CLI worker has no enabled dry-run mode. While disabled it exits before
database work. Once enabled, invoking it can create a ticket, call the model,
queue reviewed checks or deliver closure evidence. Installing or invoking it
therefore belongs to the named pilot activation. It processes at most two
new alerts per policy and five current sessions per tenant per tick. A broken
session is retained on an operator hold while other sessions continue; the
worker reports the hold and exits unsuccessfully so monitoring can notice.

## Acceptance, containment and recovery

The [suite sweep](SUITE_UX_SWEEP_2026_09_07.md) records desktop/phone UX,
actual source tests and the first-MSP acceptance sequence. The named live
pilot must still prove alert intake, one ticket, ownership/takeover, one
approved command, fresh monitoring recovery, correct approved time and the
specifically agreed invoice recipient. Provider acceptance is not a claim
that the client read or received the message in their inbox.

For containment, disable new automatic-start policies and Milepost's worker,
Safeharbor's separate billing dispatcher, and Coastmark's separate posting and
sending workers/schedules. Disable the respective workflow, billing handoff,
posting and sending gates. Stopping Milepost alone does not stop queued
financial work. Preserve every ticket, command job,
pending request and receipt for reconciliation. A command already sent may
finish; switching off Westy cannot retract it. Never remove a workflow marker,
reset a delivery claim or retry an ambiguous command/mail outcome to make a
queue look clean. The UI shows uncertain handoffs as requiring an operator.

Before any workflow is activated, source recovery may use the protected
pre-release application backup while retaining empty additive schema. After
activation, old source does not enforce the workflow marker/catalog rules;
do not roll back to it while workflows or standalone command entry points
remain active. Prefer disabled gates and a reviewed forward fix. Any database
restore or compatibility rollback requires review of newer business writes;
never overwrite them with the pre-migration backup automatically.
