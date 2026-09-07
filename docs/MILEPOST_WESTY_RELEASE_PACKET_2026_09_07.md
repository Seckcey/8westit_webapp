# Milepost Westy release and activation packet

Prepared 2026-09-07 for [PR 466](https://github.com/Seckcey/8westit_webapp/pull/466).
The source defaults are disabled. This packet does not approve a production
database change, a customer command, a worker schedule or an invoice send.
Exact merged CI and application deployment receipts will be recorded at closeout.

## Verified starting point and source release

Read-only inventory on 2026-09-07 at approximately 09:37 UTC verified
`milepost-ec2` as `ip-172-31-31-195`, with application root
`/srv/8west/apps/milepost/current` and public directory `current/public`.
The protected `deploy-state/current.sha` was
`ce25e36c011d4f404171e1dc3f05122f34c73960`. Re-read this marker before
dispatching the protected workflow; do not assume it remains current.

The source-only release uses the existing manual **Milepost Production
Deployment** workflow on the exact green main commit, with `migration=none`.
Run a protected read-only audit, the approved application deployment, then a
post-deployment audit. Keep the existing configuration, installer artifacts,
agent versions and `/etc/cron.d/milepost` unchanged. The new worker is not
installed merely because its source exists. Retain the release's verified
backup and exact prior source; do not prune other products' rollback images
to make space. The shared data volume had about 2.3 GiB free at inventory.

Before a schema exists, the default-off source shows a clear alert-workflow
setup blocker and offers existing standalone diagnostics. It does not attach
a workflow or issue a command on page load. Existing diagnostic sessions have
no workflow marker and retain their existing behavior. A previously marked
workflow can never fall through to standalone permissions if its ledger or
configuration later becomes unavailable.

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
auditable receipt. An application deployment is a separate operation. Do not
paste the SQL into a database shell or interpret this packet as approval.

## Integration and customer activation

Safeharbor's [reviewed migration and activation packet](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/westy-workflow-release-packet.md)
covers migration 025, its narrow runtime health-function grant and signed
workflow/billing receiver. Its source is deployed at
`8e8cff9cc3c2d0ef29090b2cf761246b7c7f3891` with those new gates off.
Coastmark's [reviewed billing release packet](https://github.com/Seckcey/coastmark/blob/main/docs/MSP_WORKFLOW_RELEASE_PACKET_2026_09_07.md)
covers its two evidence tables, forced organization isolation, runtime image,
invoice review and separately approved sending policy. Coastmark source
cannot deploy before its new schema exists.

Milepost's protected `westy_workflow` configuration starts with `enabled=false`,
an unset dedicated `hmac_secret`, and empty `tenant_slugs`, `customer_ids`,
`escalation_assignees` and `auto_start` collections. Activation must identify
the actual MSP/tenant, permanent customer UUID, named Windows computer,
active sponsor, allowed alert rules and exact fallback technician identity.
Do not infer these from names or grant all clients access. Configure the
matching dedicated service identities and keys through each application's
protected mechanism, without logging their values.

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

For containment, disable new automatic-start policies and the worker, and
disable the workflow integration. Preserve every ticket, command job,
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
