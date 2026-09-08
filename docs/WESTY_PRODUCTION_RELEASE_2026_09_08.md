# Westy approved production release — 8 September 2026 UTC

The founder explicitly approved the reviewed Milepost, Safeharbor and Coastmark
database/application releases and Control Panel update to Milepost EC2 production.
All four releases are live. Customer activation remains disabled, as requested.
No endpoint command, ticket mutation, invoice posting, invoice sending or payment
was performed during this release. The named live pilot has not passed yet.

## Current application releases

| App | Live source | Evidence |
| --- | --- | --- |
| Milepost | `6808dc10eecc641d479dd2271e816bb023cf3d3f` | Workflow/database deploy 34174528232; phone repair deploy 34176074284 |
| Safeharbor | `d32d66ea50c9bc6a807d947e51213db7604c8cb2` | [Production record](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/WESTY_PRODUCTION_RELEASE_2026_09_08.md) |
| Coastmark | `0e73d195f78ec15f170bc6288a05c5995d5407c2` | [Production record](https://github.com/Seckcey/coastmark/blob/main/docs/WESTY_PRODUCTION_RELEASE_2026_09_08.md) |
| Control Panel | `5222a801b52397c6b3eadef82c8235c2e4ad57e4` | [Production record](https://github.com/Seckcey/8_west_control_panel/blob/main/docs/WESTY_PRODUCTION_RELEASE_2026_09_08.md) |

Later documentation-only main commits do not replace these runtime identities.
8 West ID, Logbook and Cloudline UX releases remain live as recorded in the
[suite sweep](SUITE_UX_SWEEP_2026_09_07.md). Repositories, databases and images
remain separate; original checkouts and rollback artifacts were preserved.

## Milepost migration and release evidence

The exact approved four-file deploy-tool update was installed after verifying
host `ip-172-31-31-195`, instance `i-0aca036629e5f6ea5`, prior source and existing
diagnostics dependency. Prior tools are retained at
`/srv/8west/apps/milepost/deploy-state/backups/westy-tools-20260908T004720Z`.
The protected directory lock was held during installation.

Protected audit [34174464641](https://github.com/Seckcey/8westit_webapp/actions/runs/34174464641)
and combined migration/deploy [34174528232](https://github.com/Seckcey/8westit_webapp/actions/runs/34174528232)
passed for `ba4d9c4bc082db8a749a57abb58d9d3da1442f43`, from `ce25e36c011d4f404171e1dc3f05122f34c73960`.
Migration package SHA-256:
`81a189cd2cbafd17b2ae65c02cbc0e5e688016139d74dbbf469a7bdf0135e538`.
Database backup under `/srv/8west/apps/milepost/deploy-state/backups`:
`milepost-dbbackup-20260908T004902Z-ba4d9c4bc082db8a749a57abb58d9d3da1442f43.sql`,
107,512,781 bytes, SHA-256 `a4dffb13cdc436c96122ad4ce4f506244e9d68819e9982c0ca87d53bfbbf7688`.
Intent and successful migration receipts are retained beside it.
The exact final S2 schema has no drift: one existing diagnostic session,
zero marked sessions and zero workflow rows. No existing customer rows were rewritten.

Application backup:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260908T004910Z-ba4d9c4bc082db8a749a57abb58d9d3da1442f43.UGRZEk`.
Post-release protected audit 34175034730 passed.

## Phone correction and acceptance

Signed-in device inventory exceeded a 390px viewport (403px page width).
PR [468](https://github.com/Seckcey/8westit_webapp/pull/468) lets inventory grid
columns shrink and long values wrap, with stylesheet cache version `20260908a`.
Only the stylesheet and render cache revision changed.
Exact-main CI [34175646700](https://github.com/Seckcey/8westit_webapp/actions/runs/34175646700)
and protected source-only deploy [34176074284](https://github.com/Seckcey/8westit_webapp/actions/runs/34176074284)
passed. No further migration ran. Its receipt records two changes, zero deletions,
at 2026-09-08T01:16:39Z. Backup:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260908T011638Z-6808dc10eecc641d479dd2271e816bb023cf3d3f.YhTJR2`.
Final protected audit [34176195101](https://github.com/Seckcey/8westit_webapp/actions/runs/34176195101)
passed with both expected source values set to the current `6808dc10` release.

The actual signed-in pilot device page loaded the new stylesheet and measured
375px document width inside a 390px viewport (scrollbar included), with the
correct customer, live status and inventory visible. Local actual-template
fixtures fit at 320, 390, 780 and 1440px; synthetic identifiers were used.
Safeharbor Team, Coastmark client/agreements navigation and Control Panel
Applications also passed signed-in read-only checks after their releases.
Owner checks do not certify restricted-user or live repair/billing acceptance.

## Preserved controls and backup limitation

Milepost configuration SHA-256 remained
`c357959fdefd55d9ed20b389398c38de550b07b29c33bed7e9096cb72e06f7da`;
both existing cron hashes match the preflight. Workflow enabled=false,
automatic-start policies=0, workflow rows=0. Safeharbor workflow and billing
gates remain off; its existing report scheduler was restored with its scope
and prior canary evidence preserved. No new Westy billing cron was installed.
Coastmark handoff/post/send gates are false with zero posting/sending policies;
existing time import remains unchanged. Only its image-tag environment value changed.
Its full PostgreSQL backup parses successfully; checked financial rows retain
their pre-release counts and digests, and all new receipt tables are empty.

Control Panel's installed wrapper preserved the previous image and configuration
but did not create a fresh pre-release data snapshot. This was discovered in
final verification. A separate **post-release** cold volume backup was made at
`/srv/8west/backups/control-panel/post-westy-ux-20260908T011019Z`:
SHA-256 `421eafbc6412a7171abd6db9e679d6558481fafd32c2bca47ca416d4834d37c0`.
Restored file hashes matched and SQLite quick_check passed. Only Control Panel
was briefly stopped; the same container returned healthy. This backup is not
represented as a pre-release rollback snapshot. No Control Panel schema migration ran.

## Pilot remains gated

The founder supplied the real MSP/customer/computer, approved-time billing basis,
default remote/onsite rates, 24/7 support, restart restriction and manual invoice
sending. The existing owner sign-in is confirmed; the other address is an alias.
Private identifiers and the proposed settings are in the protected operator
review, not this public release record. No separate user was created.

Before activation, reconcile legacy alert tickets that belong to the intake
customer; review agreement/approved-time mapping, terms, tax, amount cap and
policy expiration; validate owner/restricted-technician access and exact command
denial/takeover. Current code does not implement a timezone-aware restart window;
the first pilot must exclude restarts until that enforcement is implemented and
tested. Keep sending disabled: this pilot requires the owner to review and send
inside Coastmark. See the [pilot runbook](FIRST_MSP_PILOT_RUNBOOK_2026_09_07.md).
