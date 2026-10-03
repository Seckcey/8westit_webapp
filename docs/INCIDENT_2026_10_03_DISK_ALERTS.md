# October 3, 2026: disk capacity and repeated alert email

## Findings

The EC2 data volume on `milepost-ec2` (`ip-172-31-31-195`, instance
`i-0aca036629e5f6ea5`) reached 92% usage, with about 3.9 GiB available.
The existing daily image-retention service had succeeded earlier that day;
release backups and temporary restore-check extractions accounted for the new pressure.

The Milepost alert outbox independently established a notification defect:
archived agent 15 continued reporting telemetry. On October 3 between
01:54:02 and 16:30:10 UTC, each of its `disk_pct:E:` and `disk_free_gb:E:`
rules created 873 separate alerts and accepted email deliveries. The minute's
retired-device cleanup resolved each incident, then the next telemetry sample
opened it again. This was not 873 retries of the same email. The same archived
device also generated 345 memory-alert opens over the two-day inspection window.
Its last telemetry preceded the investigation; no pending storm backlog remained.

The coordinator independently inspected the mailbox read-only and found the
matching alternating critical free-space and warning disk-usage messages from
`milepost@8westit.com`, including the final 16:31:04 UTC arrival for the
16:30:10 UTC incident. This corroborates actual inbox delivery. The computer
generating the storm and the EC2 server with genuine capacity pressure are
different machines.

## Alert lifecycle correction

- Evaluation locks the active tenant and current device before reading incident
  state. Archived, missing, or foreign devices cannot create an incident.
- State and active incidents are current locking reads, including when a caller
  already has a repeatable-read transaction snapshot. Parallel callbacks reuse
  the same incident; an enqueue failure rolls back its creation.
- Enqueue rechecks device ownership and archive status. Dispatch checks again
  under lock and terminalizes already-pending retired or moved-device deliveries
  as `skipped`, with a reason, before invoking a transport.
- Offline sweeps share the detection transaction boundary. Reminder candidates
  exclude archived devices and recheck status, severity, maintenance, dependency
  suppression, and the previous reminder after acquiring the enqueue lock.
- Archiving remains quiet. Restoring a device permits a new incident. Normal
  recovery, escalation, acknowledgement, reminder cadence, and retry backoff
  remain in effect. No mail channel, configuration, or schema migration is added.

The transport still uses the existing delivery protocol. These changes prevent
concurrent duplicate sends and retries after a committed success; they do not
claim atomic exactly-once delivery across an external mail service and MySQL if
the process dies between provider acceptance and the database commit.

## Capacity recovery and retention boundary

The coordinator's final reviewed operations recovered approximately 3.7 GiB:
usage fell from 92% to 84%, with about 7.6 GiB available. Four redundant restore-check
extraction trees were removed only after a complete comparison against their
retained, hash-pinned archives. Twenty-five historical Milepost SQL dumps from
August 22 through September 25 were compressed losslessly, with original byte
hashes, decompressed-byte verification, ownership, mode, and modification times.
An intermediate result was 81% usage and 9.2 GiB available. Subsequent inspection
found that 24 compressed backups were referenced by migration receipts or recovery
intents whose existing verifier requires an uncompressed SQL path. Those 24 originals
were restored and their exact hashes, ownership, modes, sizes, and modification times
verified; only their redundant gzip copies were removed. One unreferenced historical
SQL dump remains compressed. No migration verifier was weakened.

The coordinator then removed unused BuildKit cache under the release and retention
locks. Docker reported 1.174 GB reclaimed; all 57 image IDs and 26 container IDs
remained unchanged. Current October 2–3 rollback backups, customer databases,
binlogs, application archives, containers, and images were preserved.

The host's incident evidence is under
`/srv/8west/ops/disk-alert-incident-20261003/`:
`historical-dumps-before.tsv`, `historical-dumps-verified.tsv`,
`RESTORE-NOTES.txt`, `restore-copy-cleanup.log`,
`referenced-historical-restored.tsv`, and `disk-after-cache-clean.txt`.
Follow the restore notes and verify the original byte hash when decompressing
historical SQL. Never use a file deletion or blanket Docker prune as a substitute
for the host identity, release ownership, rollback, and backup checks.

For future releases, remove task-owned restore-test extractions after the retained
archive passes a full comparison. Keep only eligible, unreferenced historical SQL
compressed with a restore hash manifest; preserve all receipt/intent references,
current rollback material, and the newest backups. Verify capacity before creating
another backup. The separately reviewed [backup compression helper](MILEPOST_BACKUP_COMPRESSION.md)
uses these boundaries and may correctly find no candidates. It is not installed by
an application deployment or by the alert patch.

## Validation and release

`portal/tests/alert_lifecycle_mysql_test.php` executes real InnoDB transactions
and concurrent PHP workers in a disposable database. It covers the archived
telemetry/cleanup cycle, single-incident creation, concurrent reminders and fake
transports, retry backoff, archive/restore, recovery/rearm, tenant reassignment,
suspension, enqueue rollback, and a preexisting transaction snapshot. No test
contacts a customer mailbox. CI runs it in the existing MySQL lane.

The coordinator verified the alert correction live at
`c4b0dd7664fc3792b94e41761f7e4b74c7f27879` on October 3, 2026. Main CI
`37146220090`, the protected pre-audit `37146698177`, and deployment
`37146801126`, and protected post-audit `37146890050` succeeded. The 19:09 UTC scheduled dispatcher completed without
errors. At that checkpoint, agent 15's historical 2,161 delivery rows and zero
pending rows were unchanged; its last created delivery was 16:30:10 UTC and
last accepted send was 16:31:03 UTC. No production test email was sent.

Verified deployed SHA-256 values:

- `lib/alerts.php`: `39731f9a8d02263d3e8b1b41c7113b485535e50466a965ab8945314f708da675`
- `cron/alerts_dispatch.php`: `75e93b33df02832f3871034a9065ed90a615c1ef59ff599cf3398d18cf9915cd`
- Unchanged private configuration: `0bf82d442202d75a2e4f5e8495643e535f886e5d8c53a0d4e6e489c67b500181`

The separate backup-helper merge, host installation, and verification must be
recorded by their integration owner; this application release does not install it.
