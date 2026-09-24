# Automatic managed-client onboarding — September 23, 2026

> Historical release record. The [September 24 integration activation](../SUITE_INTEGRATION_ACTIVATION_2026_09_23.md) supersedes the disabled-enrollment statements below. New eligible MSP enrollment and Cloudline/Logbook registration are now enabled; existing-client scope remains Ventures-only.

Verified September 24, 2026 at 00:07 UTC (September 23 in Los Angeles). This bounded Milepost → ID → Safeharbor slice is implemented, merged, deployed and accepted within the scope below. Full eight-app onboarding and automatic enrollment of future production signups remain incomplete and disabled.

## Result and admission boundary

An admitted, entitled MSP can enter its client and contact in Milepost once. The coordinator and existing delivery workers reconcile the permanent ID client identity, Safeharbor client, customer portal binding, signed report-contact evidence, weekly schedule and suspension/restoration without per-client operator configuration. Retries resume existing work rather than creating duplicate identities or schedules.

Each application now has an immutable provider registry containing the local workspace, ID workspace, provider slug and verified owner binding. Admission requires the current owner and current ID subscription/product authority; replicas expire after at most 300 seconds. The coordinator refreshes authority between registration and reconciliation stages. Inactive owners, revoked access, expired admission and denied products fail closed. Database guards independently preserve provider ownership, immutable client identity and sequential events. External identity slugs include the issuer workspace ID.

ID's original internal-provider lifecycle routine and 16 canary slots remain intact. Admitted external providers use a separate guarded routine and do not consume those slots. Safeharbor derives each external client's exact activation and report scope from the identity binding and authenticated ID contact evidence, while retaining global generation/delivery gates and human holds. No billing record, invoice, payment, invitation email or fabricated time entry is part of client onboarding.

Setup distinguishes missing customer input, provisioning, failure, held admission and verified completion. Stale completion/provisioning evidence is downgraded. A disabled enrollment lane is `not_enrolled`; the production setup page does not present it as finished client onboarding.

## Exact releases

| Application | Merged application revision | Required CI and release evidence |
| --- | --- | --- |
| Milepost | `931d866756e92ad545a5186e7f584908f78c4d36` | [PR 523](https://github.com/Seckcey/8westit_webapp/pull/523), exact-main [CI 35935185541](https://github.com/Seckcey/8westit_webapp/actions/runs/35935185541); protected audit 35935927841; [migration 35936165129](https://github.com/Seckcey/8westit_webapp/actions/runs/35936165129) attempt 2 and [source deployment 35936555560](https://github.com/Seckcey/8westit_webapp/actions/runs/35936555560) passed. |
| ID | `a43f5811b282099eec6231e1a1751811f1eb1751` | [PR 130](https://github.com/Seckcey/8_west_id/pull/130), exact-master [CI 35933814813](https://github.com/Seckcey/8_west_id/actions/runs/35933814813); normal physical-current installer and public health passed. |
| Safeharbor | `266cd496710568328977ceab2d6052a70bbd05f1` | [PR 139](https://github.com/Seckcey/8_west_helpdesk/pull/139), exact-main [CI 35933818574](https://github.com/Seckcey/8_west_helpdesk/actions/runs/35933818574); normal artifact installer and scheduler verification passed. |

ID retains the independently released Central changes from its immediately preceding production revision `84145c555016d2a25d350cbf9051acbfeaa0d581`. The previous Milepost application was `c29a4a533a1514464f1d77849f23be8e275e3414`; previous Safeharbor was `0bf6e16e464bbbb976caffb028260bbe92063087`. Later documentation commits are not application release markers.

ID artifact SHA-256: `fcd2023403e99ac18fb27aac986715c99bf3f2af9f8f876f2c8fa6a6a8078f02`. All 299 packaged files were compared with production. Safeharbor source artifact SHA-256: `586913018b478fe78f90d4cfe6436f473b3495edfb9038a47512f04cc97bbd17`; deployed digest: `7b29b9d0d528383ce318303a94edde1907f09eb2773e187a34baf6af55872d75`; transfer archive SHA-256: `195c453b47fa2ebaf654105ebca82bcacc3cbadca91c0377a176cf23ce80aaf5`.

Milepost's source artifact SHA-256 is `cd51058610bf79b6fc022e0740e54d365583cdb46eacd0feba72540b92c92b0b` (10 changed files, no deletions). All 332 deployable source files were compared with the canonical merged Git bytes after deployment. Its protected source rollback directory is `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260924T000328Z-931d866756e92ad545a5186e7f584908f78c4d36.2awFNz`.

## Migration and recovery evidence

Verified production host: `ip-172-31-31-195` through `ssh milepost-ec2`. Protected backup root:

`/srv/8west/backups/managed-client-onboarding-20260923T232808Z`

Each application subdirectory contains the application/config/release backup, complete logical database dump including triggers/routines/events, principal and grant backup, checksum manifest and actual scratch-restore proof. These files are root-only; authentication material was never copied into source, chat or local evidence. Restores verified all table row counts and object inventories: Milepost 89 tables/5 triggers/0 routines; ID 36/27/2; Safeharbor 63/152/6. All three scratch schemas were removed afterward. These are pre-migration counts.

Forward migrations are `2026-09-23_managed_providers.sql` in Milepost, `20260923_managed_providers.sql` in ID, and `030_managed_providers.sql` in Safeharbor. The reviewed appliers pin SQL bytes and the complete catalog, including ordered trigger bodies, tables, routine parameters and definitions. They admit only the reviewed complete DDL prefixes, reject drift and populated partial states, preserve existing client/event counts, and replay without DDL. Milepost uses the fixed protected selection `managed_providers`, target-bound tooling attestation and original verified backup/intent on interrupted recovery. Historical migrations were not rewritten.

Only the five reviewed Milepost migration tool files were synchronized to the exact target; the receiver configuration and unchanged dependencies were hash-verified. Narrow existing worker principals gained the provider/owner reads and ID lifecycle EXECUTE needed by this slice, with no credential reads or base-table DML grants.

Milepost's first protected migration attempt stopped at exact empty `PREFIX_3` with MySQL error 1419: binary logging was enabled and the application account could not create triggers. The original workflow backup (`70bd9a5f75f384295954b0c082a26fd35093c98cd9bb071ab9395706dc777c00`) and target-bound intent were retained and reverified. The same reviewed pinned applier's existing root-only `--admin-socket` path resumed and replayed successfully. The protected workflow then reverified the complete catalog and original evidence through its recovery path. `log_bin_trust_function_creators=0` and application-account grants were preserved; no global database policy or SUPER grant was introduced. Root recovery details are in `milepost/migration-admin-recovery.json` under the protected backup root.

ID's installer now freezes and drains only its own Apache vhost, keeps shared Apache running, preserves physical rollback/config/uploads behavior, and refuses coordinator overlap. A disposable two-vhost Apache test proved the other site remained available. Safeharbor used its own scoped maintenance pause. Milepost's enabled vhost is a physical file separate from `sites-available`; its effective pause was verified against that served file before migration. Both original files are retained for byte-identical restoration. No shared security policy was changed.

ID rollback: `/srv/8west/apps/ewid/rollback-20260923T233627Z-a43f5811b282`. Safeharbor release controls and source backup remain under its protected backup subdirectory. Do not blindly restore whole databases over later production writes; use the retained restore proofs, reconcile subsequent writes and follow the reviewed recovery procedures.

## Acceptance evidence

All container tests/builds ran on Coastline in `/tmp/managed-client-onboarding-20260923`, with an isolated database, network, volume and loopback ports. No Desktop Docker or old production copy was started.

- Two synthetic entitled MSPs used different ID, Milepost and Safeharbor workspace numbers. Eighteen clients under one MSP proved the external path does not depend on the 16 legacy operator slots. Client UUIDs, identity slugs, contacts, report bindings and schedules remained tenant-isolated.
- Lost acknowledgements after commit, repeated delivery and reconciliation created no duplicate client, identity, binding or schedule. Immutable binding changes and cross-provider ownership were refused.
- Inactive owners, revoked users, expired leases, product denial and subscription trial/grace/cancellation boundaries were exercised. Current eligibility is rechecked rather than inferred from an old receipt.
- Sequential client suspension/restoration retained Safeharbor human portal/report holds and did not restore an ID user whose access was revoked.
- Onboarding produced no financial identity fields, invoice, payment, ticket, outgoing mail, fabricated time, report generation or report delivery in the isolated acceptance run.
- All 34 reviewed DDL prefixes across the three apps resumed and replayed; altered table/trigger state was refused. Production-equivalent restricted DB users passed necessary reads/EXECUTE/column-only bookkeeping and were denied credential reads/base DML.
- Coordinator unit tests, focused PHP contracts, tenancy guards, executed two-tenant MySQL isolation and all selected repository/platform CI passed. Historical foundation/lifecycle fixtures also pass with absent provider registries admitting nobody.
- Signed-in setup fixtures verified input/provisioning/failure/completion/stale states and account-menu interaction without console errors. Production ID setup and Safeharbor Clients/Ventures pages passed under the existing signed-in account. No new production MSP was enrolled to create acceptance evidence. Mobile layout was not part of this slice's acceptance.

All 15 Safeharbor report/portal evidence tables, including Lifestyle configuration and delivery evidence, were compared with the pre-release dump and were unchanged. Protected configuration for all three applications remained byte-identical.

## Production scope and remaining work

Production retains ID workspace selector `[1]`, coordinator `include_new_tenants=false`, disabled managed-client enrollment, ID `setup_tenant_ids=[1]`, and Logbook external-MSP onboarding off. All three provider registries remain empty. Existing-client activation stays restricted to Ventures UUID `d2cd5603-512e-46ab-b4c4-469563695b2e`: Milepost tenant 1/client 2, ID client tenant 6/slug `8-west-ventures`, Safeharbor tenant 1/client 16/portal binding 2. Master UUID `4ebaeefa-b101-47f8-ac76-e49ab309d272` is not repurposed.

The next bounded slice is Logbook and Cloudline per-MSP integration registration. Full fresh-signup/Add Client acceptance across all eight applications must pass before future production enrollment is enabled. Microsoft consent, customer API keys, network credentials and agent installation remain legitimate customer input. Ventures invitation acceptance, recipient report delivery and a human support ticket/reply round trip remain unproved. Cloudline Inbox Watch remains retired. Westy's existing repair pilot and shared security policies are unchanged.

ID remains the suite subscription authority; Coastmark owns client invoices and the 2% fee only when invoice payment is collected. Offline-payment fee collection is a separate unfinished slice and did not block this release.

## Final production verification and cleanup

Both paused cron files were restored byte-identically and the coordinator timer was restarted at 00:04 UTC. A bounded service execution and later actual scheduled ticks succeeded for workspace 1 only, with all six workspace adapters ready/waiting for legitimate customer input and managed-client enrollment `not_enrolled`. Actual directory/identity ticks reported zero sent/deferred/dead events; the ID lifecycle was current and support polling created/appended/held/dropped zero records. Safeharbor activation/lifecycle workers exited 0 with no candidate work. The report scheduler is active with its previous customer/contact/schedule scope.

All provider registries were empty, database accounts unlocked, protected configs and served vhosts restored, and Ventures/master mappings verified. Shared Apache retained parent PID 999793 throughout. Apache, MySQL, cron, the coordinator timer, all application containers and all six Logbook containers were healthy. Seven public entry/health routes passed. Source markers and live file hashes, rather than HTTP alone, establish the deployed revisions.

Signed-in production acceptance covered ID setup, Safeharbor Clients/Ventures and Milepost Clients/Add Client form, including the contact field, permanent identity name and portal-owner choice. The form was inspected without submission. No new production client, invitation, report, charge or human correspondence was created for acceptance. Sanitized runtime evidence is in `production-postflight.json`, `preservation-postflight.json`, `worker-postflight.json`, `workers-restored.json` and the per-app release receipts under the protected backup root; local copies are under `D:/temp/managed-client-onboarding-20260923` and the current activation handoff directory.

The task's Coastline UI/database containers were stopped and verified `running=false`; its local SSH preview tunnel was stopped. Source artifacts, backup/restore evidence and rollback material are retained. Original dirty worktrees, including the existing Milepost test-file deletion, were preserved.
