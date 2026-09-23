# Ventures activation and suite workspace provisioning — September 23, 2026

Updated 23 September 2026, 11:45 UTC. This is a working record; the overall request is not complete. Existing-client activation is restricted to 8 West Ventures, LLC (customer UUID d2cd5603-512e-46ab-b4c4-469563695b2e).

## Deployed source

| App | Revision | Verification / recovery |
|---|---|---|
| ID | ee7e67bd081cbdd1e0ce12fb27f57d15db29c653 | Exact master Validate 35855333252; backup /srv/8west/backups/ewid/readiness-20260923T113805Z; artifact 9ce69e44b2952a3b6a1d35f28266449e9a1d4cd60ad9727227b1ffce261dbe04; config preserved during source release, then setup_tenant_ids=[1] only. Unrelated config compared unchanged. |
| Safeharbor | 0bf6e16e464bbbb976caffb028260bbe92063087 | Exact main Validate 35850853654; backup /srv/8west/backups/safeharbor/suite-onboarding-20260923T110346Z; source digest 939f5ad8bd8676713209c3e4ad616db810e8d163b5664aeb4af841d157751b66; deployed digest e239266053adb7286c480fc9287da51105f6726bd4783a7e025e7be6347fa87c. Existing report scheduler rebound and active. |
| Coastmark | aef9bf99f71c2430bd1935ec2737cd36c29475b8 | Exact main CI 35851098875; image sha256:e164a985958b7a088c7a9d3da37b10776778eb066e6ea4578a9ed7855c5bb8a9; normal Git-backed updater; backup /var/backups/coastmark/coastmark-20260923T110719Z.*; no pending migration, public login and origin health pass. |
| Cloudline | febef019d49d3a1c82da414cbcdd3e3ade289284 | Exact main CI 35851106930; image sha256:84f03e360e8832371016b01c70950e6de67072b1d85f84d4baccff9e46402a49; backup /srv/8west/backups/mission-control/suite-onboarding-20260923T111036Z; both public aliases and exact release pass, DB identity/migrations/runtime unchanged, sync timer active/successful. |
| Control Panel | ffa5f9bb9fa48e318e0e452f1884ade267de91f4 | Validate 35851381538 and approved image workflow 35852432947; image sha256:851e6387b6853cb76c124054dae03d31616e511ad773972760814c29ae4d8732; protected cold backup /srv/8west/backups/control-panel/suite-onboarding-20260923T111128Z; root deployment receipt /var/lib/8west-control-panel/releases/20260923T111206Z-ffa5f9bb9fa4-d404a48d42741387c00c5ad63635fd96-deploy.env; public /healthz passes. |
| Logbook | db5bd0a58a974ac592530af9b8fe88025fb4863b | Exact main CI 35851374837; app sha256:898746f2de849970005a7346b2d50c14536c2dc89727c6e9b9d8926d3d13ed30; web sha256:fa10a200a20d690fe4f1c3ced812b42de2a90a097ee7d072dce4f06788254bda; backup /srv/8west/backups/logbook/suite-onboarding-20260923T111418Z; actual scratch restore passed, new role constraint migrated, 29 migrations/0 pending, restricted role/RLS pass, all six services healthy, PostgreSQL/ClamAV unchanged. |
| Milepost | c29a4a533a1514464f1d77849f23be8e275e3414 | PR 521 / exact main CI 35853098957 passed; protected deployment 35854049091 succeeded. Live current.sha is exact revision. Backup /srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260923T112204Z-c29a4a533a1514464f1d77849f23be8e275e3414.tYbdjv. |
| Westy | Existing embedded release/pilot retained | No Westy source release in this change. Ventures repair pilot remains scoped as previously approved. |

## Activated for Ventures

- Existing ongoing Milepost to Safeharbor directory channel: MP tenant 1/client 2 to SH tenant 1/client 16, exact UUID.
- ID identity tenant 6 (`8-west-ventures`), active managed projection. Owner invitation request exists; no invitation email or acceptance proved.
- Safeharbor portal binding 2 and weekly report schedule `managed-weekly-v3:d2cd5603-512e-46ab-b4c4-469563695b2e`, Wednesday 09:00 America/Los_Angeles. Existing Lifestyle schedule/recipient/evidence preserved. Ventures report recipient delivery is not yet proved.
- Managed lifecycle containment/restoration gated to the exact Ventures UUID, Safeharbor actor 1.
- Shared mailbox `safeharbor@8westit.com`; workspace route `safeharbor+w365-1@8westit.com`. Microsoft Graph send accepted 202 and actual inbox delivery retained the tagged recipient. The single service-to-itself test was dropped as self mail by the live support worker; replay created no duplicates. No human ticket/reply round trip is proved.
- Support routing is enabled only for Safeharbor tenant 1/client 16. Unknown/cross-client senders are held. Existing general mail and report senders unchanged.
- `/etc/cron.d/8west-ventures-workers` installs five bounded workers: support polling, managed portal activation, Safeharbor lifecycle, exact UUID ID lifecycle, MP identity dispatch. Real scheduled ticks have passed. Existing directory cron remains separate.
- Critical unacknowledged-alert reminders: first after 30 minutes, repeat after 60 minutes. Patch health holds prevent promotion of an explicitly Ventures-scoped rollout with active critical alerts. Both effective database selectors returned only Milepost client 2; other existing tenants returned no clients. Backup /srv/8west/backups/ventures-milepost-scopes-20260923T112308Z. Scheduled alert dispatcher passed at 11:25 UTC; no qualifying reminder or endpoint action was enqueued.

## Suite workspace coordinator

Installed reviewed ID controls under /usr/local/lib/8west-suite-onboarding, root configuration /etc/8west-suite-onboarding.json, systemd service/timer, root:www-data private receipts /var/lib/8west/suite-onboarding.

Current selector is only ID tenant 1; include_new_tenants=false. The timer is enabled and active since 11:23:33 UTC. All six adapters reconciled the verified immutable owner t1u1; normal repeats and scheduled ticks passed. One-time `--adopt-house` options were removed immediately afterward. Receipt 1.json is root:www-data 0640. ID's setup page is enabled only for that existing workspace's owner/admin roles; another tenant and customer-owner were denied. New-signup enrollment and Logbook external MSP onboarding remain false. Apache/public ID login and the coordinator remained healthy after the final ID update.

This is workspace/owner provisioning. General managed-client Add Client identity/report/contact propagation across newly subscribed MSPs is NOT complete. Existing managed identity protocol is still restricted to provider `8west`, and Logbook/Cloudline source registrations remain internal. Do not label this full automatic tenant onboarding.

## Remaining gates and work

1. Complete fresh-MSP Add Client identity/report/contact propagation and per-MSP source registration. The shipped coordinator provisions workspaces/owners; it does not replace these remaining client contracts.
2. Exercise fresh signup and Add Client before enabling future-MSP defaults. ID's v2 database constraints currently accept only provider `8west`; lifecycle admission has 16 operator canary slots. Logbook's connector is bound to one configured MSP credential. These require source/schema work, not a global switch or reuse of the internal credential.
3. User sign-in/MFA is pending for signed-in setup acceptance and Ventures Microsoft tenant-management consent. Existing stale sessions were not bypassed.
4. Billing: monthly subscription authority remains ID; Coastmark owns client invoicing and 2% on Stripe-collected payments. Manual/offline collected payments currently accrue zero platform fee. Latest user answer: fee only when payment collected. New question pending whether offline fees belong on the next monthly subscription bill or a separate monthly fee invoice. No payment, invoice, historical fee backfill or customer charge was made.
5. Ventures SNMP device targets/credentials and Microsoft consent are not supplied. RustDesk pinned upgrade source and Linux artifacts remain absent; no active Ventures Linux device. Retired Cloudline Inbox Watch is not an active deployable product feature and remains off.
6. Westy provider-failure reporting remains tenant-level; not broadened under customer-only scope. Strict MFA/session enforcement and Control Panel emergency/mutation policies remain shared controls.
7. No invented billable labor rate, auto-post/send financial policy, or repurposed other-client integration.

## Recovery/cleanup

Reviewed operational scripts and evidence are retained in the protected server backup paths. Unrelated dirty local work was preserved. All builds occurred on Coastline.

Own disposable Coastline containers suite-onboarding-pg, suite-onboarding-mysql and suite-onboarding-cm-pg were stopped after testing; all three were verified running=false. Never start the old Coastline Logbook/Cloudline production copies or desktop Docker. Four verified task transfer image archives were removed from production /tmp after load/release verification, reclaiming 716,943,804 bytes. Root filesystem was 72% used with 3.9 GB available afterward. All production rollback images and backups were retained.

The original audit is a pre-activation snapshot. This record does not claim full task completion.

## Reviewed changes

- [Milepost PR 521](https://github.com/Seckcey/8westit_webapp/pull/521): workspace owner adapter and customer-scoped reminder/patch holds.
- [ID PR 127](https://github.com/Seckcey/8_west_id/pull/127) and [128](https://github.com/Seckcey/8_west_id/pull/128): verified workspace export/coordinator, setup status, exact existing-workspace view gate.
- [Safeharbor PR 138](https://github.com/Seckcey/8_west_helpdesk/pull/138): workspace setup and scoped tagged support mailbox transport.
- [Coastmark PR 94](https://github.com/Seckcey/coastmark/pull/94) and [95](https://github.com/Seckcey/coastmark/pull/95): workspace provisioning and CLI packaging.
- [Cloudline PR 227](https://github.com/Seckcey/8_west_cloudline/pull/227) and [228](https://github.com/Seckcey/8_west_cloudline/pull/228): workspace provisioning and CLI packaging; no retired Inbox Watch activation.
- [Control Panel PR 57](https://github.com/Seckcey/8_west_control_panel/pull/57): immutable-owner workspace provisioning.
- [Logbook PR 103](https://github.com/Seckcey/8_west_logbook/pull/103): restricted-database workspace provisioning and MSP role constraint.

## Verification limits

The source checks include isolated database provisioning/retry/collision tests, scope selection and worker behavior. Coastmark passed its PostgreSQL suite (488 tests / 3,126 assertions) and focused SQLite checks. Milepost's complete platform/repository CI passed, and its real MySQL CLI test confirmed different ID/local tenant numbers, replay, cross-workspace refusal and inactive-owner refusal. Logbook passed restricted PostgreSQL/RLS tests and a real backup restore. The final host check showed Apache, MySQL, cron, the coordinator, all application containers, and all six Logbook services healthy.

Workspace receipts mean the workspace and owner exist. Static requirements such as Add Clients or Connect Microsoft are instructions, not a live per-client completeness assessment. Signed-in acceptance, customer portal delivery, human support correspondence, and the full new-MSP workflow are not proven by HTTP health or a workspace receipt.
