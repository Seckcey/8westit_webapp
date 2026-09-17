# Westy approved repair slice — September 17, 2026

## Release boundary

This is the next implementation after the September 14 diagnostic pilot. The
portal code was deployed with `migration=none`: repair activation remains off.
This document does not authorize migration, change pilot scope, clear uncertain
jobs, or cause a production incident. The main checkout's unrelated deleted
probe test and untracked research directory were preserved in a separate worktree.

## Production release and acceptance

[PR 507](https://github.com/Seckcey/8westit_webapp/pull/507) shipped as
`4672b0ea1a5e33e5d25b4818cfa57ab91f76744f` at 03:35 UTC on September 17.
[PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35177517797),
[exact-main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35178057598),
[pre-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/35178616511),
[deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/35178674723), and
[post-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/35178742441) passed.
The protected audit verifies the complete deployed baseline, not just HTTP status.
The release changed 17 deployable files and deleted none. Backup/receipt:

`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260917T033505Z-4672b0ea1a5e33e5d25b4818cfa57ab91f76744f.ek27Mk`

At 03:35–03:36 UTC, the marker matched the released SHA, both repair switches
remained absent/off, all three repair tables were absent, and pilot settings were
unchanged. Checksums of Milepost/Safeharbor config and both Westy/report cron files
matched the pre-release values. The new live helper, running as `www-data` in a
read-only transaction, returned repair disabled, coordination not installed, and
zero eligible repair choices for real session 3/ticket 618. No device job was
created by this acceptance check. The 03:36 worker tick completed with
`tenants=3 failed=0 start_failed=0 held=0`. Agent 4 checked in at 03:35:32 and
its service sample at 03:35:31 still showed Spooler running. The prior case and
covered-service outcomes remained intact. This is live abstention/continuity
proof, **not a real repair trial**.

All 144 PHP test files selected by the CI workflow passed on isolated Coastline,
including 44 executed repair checks plus protected migration verification. The
full required PR/main CI passed. This task's three test containers and temporary
network were removed after testing; desktop Docker was never started. No browser
tabs were opened. The unrelated main-checkout deletion and research folder remain.

## Smallest repair path

The sole selectable recipe is `fix_restart_spooler`, for the exact
`svc_running:Spooler` symptom. The server selects a currently eligible automation
and its locked script body; the language model cannot supply a repair script or
parameters. Existing script and automation fingerprint approvals, tenant/device
and suite customer bindings, sponsor permission, Windows capability, maintenance
windows, cooldown, attempt/day and tenant/hour caps, and failure stops all remain.
The existing internal restriction also prevents restarts from 07:00 through 18:59
America/Los_Angeles. Current authority is checked at queueing, delivery and outcome
reconciliation. Human takeover, revocation or disabled gates stop further action.

`automation_dispatch_candidate()` is the former guarded cron dispatch callback,
shared by scheduled self-healing and Westy's deterministic recipe controller.
Preview runs the same gates without creating a job. One transaction binds the
original alert, workflow/Safeharbor case, automation run, exact script SHA, device
job and durable execution receipt. Repeated or uncertain dispatch reconciles the
same job. Westy probe retries likewise reconcile their saved probe job.

Once the coordination schema exists, all PowerShell and command jobs from Westy,
scheduled scripts, self-healing and manual shell execution share the tenant/device
lock and durable ledger. Shell commands use polling delivery with one fenced claim.
Each receipt has an immutable generation/token and a five-minute reservation.
Only an expired **never-delivered** reservation can be retired automatically.
A delivered job without a real terminal result blocks successors indefinitely,
even after timeout, worker death or a feature switch being disabled. A stale
owner cannot claim or cancel a newer receipt. A missing receipt refuses delivery.
Other typed job families retain their existing controls; this slice is not fleet
patching, Bitdefender installation, or general device orchestration.

A fix requires a successful device result, the original self-healing verifier,
and stored service samples spanning the full configured recovery window (currently
15 minutes). Values must show Spooler running, the alert must be resolved with no
active recurrence, measurements must be fresh, and no gap may exceed two minutes.
Missing samples, nonzero execution, transient improvement and AI prose are not
proof. Observation is bounded to two recovery windows plus two minutes. Failure
closes the diagnostic session and uses the existing exception handoff. Stronger
failed/recurrence outcomes contribute to the existing failure-circuit decision.
Passive recurrence detection continues for 30 days and never dispatches a retry.

Choices/refusals and state transitions are audited. Same-customer/same-symptom
history supplies bounded lessons; it cannot change approvals. Verified resolution
uses the existing `agent_job_and_alert_recovery` proof and immutable Safeharbor
outbox event. Uncertain delivery retries the same event body. This adds no invoice,
new labor, financial posting, or customer messaging provider. System case notes
are not customer email delivery receipts.

## Recipe review and current authorization

Fresh read-only production inspection found automation 5 and script 15/version 1,
with current exact approval and script body SHA-256:

`a8cebb84edc0801e613dbf0c37503530032faf1664d123d1acd534089ca75e78`

The script restarts Spooler, waits two seconds, and checks service status. It does
not purge print jobs. The approved v2 profile requires 15-minute verification,
60-minute cooldown, three attempts/day, three failures/360 minutes, ten tenant
runs/hour, and a device seen within five minutes. Existing approved automation
is distinct from authorizing Westy to use it in this one-computer pilot.

The temporary-file cleanup candidate was rejected: its current behavior traverses
all user Temp folders, recursively deletes aged files, suppresses errors, and
lacks explicit reparse-path safeguards. It is not a CPU, memory or database fix.
No database repair is included; exact server/application identity remains required.

## Current production evidence

Read on `milepost-ec2` (`ip-172-31-31-195`) on September 17 around 03:03 UTC:

- Milepost deployment marker before this release: `f17c5b0dd23dcde6c28d6f3b2b12081fdfdb5c04`.
- Safeharbor protected manifest: `d011ae0c67cf6c5fb3f418d2e70ad489c4b8c7ca`.
- Coastmark web/queue image revision: `edaca5e655c1376b48a49c7410577c5649fe7574`.
- Pilot: tenant 1/`8west`, client 2, customer
  `d2cd5603-512e-46ab-b4c4-469563695b2e`, agent 4/`8WV-FRANKIE`, sponsor 1.
  Automatic rules remain CPU, memory and C: disk only. Both new repair gates are
  absent/off, and all three new tables are absent.
- Device agent 1.24.0 checked in at 03:03:31 UTC. CPU and memory were below alert
  thresholds; Spooler reported running with a fresh service sample. No Spooler
  case exists. BITS, Windows Update and script-signal alerts are outside this slice.
- The minute worker reported `tenants=3 failed=0 start_failed=0 held=0`.
- Since activation: alert 640/session 2 became Safeharbor 614/`needs_human`;
  alert 644/session 3 became 618/`resolved`, with diagnostic job 4543 done at
  04:30:36 UTC and alert recovery at 04:39:14 UTC on September 16.
- Safeharbor retains claim/escalate or claim/resolve receipts for those cases.
  Ticket 618's accounting outbox is accepted, `included_service_recorded`, one
  attempt, additional amount 0, invoice null. Case messages are system records;
  no customer inbox claim is made.
- Delivered shell jobs 426, 432, 438 and 1497 expired without an exit result in
  August. The new guard deliberately treats these as unresolved. Their age alone
  cannot release ownership or justify inventing a successful result.

No repair was run and no outage was created during this implementation.

## Isolated verification

Tests run on Coastline in `/home/seckcey/westy-repair-20260916`, with unique Compose
project `westy-repair-20260916`, synthetic MySQL databases, no exposed application
port, and PHP 8.3/Node 22. Desktop Docker remains stopped.

`portal/tests/repair_execution_mysql_test.php` executes the real production
helpers and migration. Only external Safeharbor transport and the test clock's
restart-window choice are controlled. It covers competing connections, rollback,
a killed worker process, durable ownership after expiry, stale-generation refusal,
exact approvals, scope/permission revocation, takeover, command/PowerShell exclusion,
canonical retry, fresh monitoring, missing recovery, recurrence, failure-stop
accounting, identical case-event retries, session closure, and unchanged covered
service proof. The migration test verifies pristine apply, exact signatures,
partial-DDL refusal and schema drift. Existing self-healing and Westy focused
regressions also pass. CI runs the MySQL test in the two-tenant suite.

## Exact remaining activation decision

The follow-up bounded rollout adds `repair_execution.scope=internal_pilot`. With
that setting, coordination begins only on the fixed computer in the reviewed
reconciliation manifest (production agent 4). Other computers retain their existing
queue and delivery behavior. Any computer already holding a durable execution stays
coordinated even after narrowing scope, switching automatic repair off, or changing
its tenant binding. Current locking reads prevent an old worker snapshot from missing
a newly committed fence. An unknown scope fails closed; omitted scope retains the
original all-device behavior. This setting grants no script or case authority.

Fresh September 17 inspection found 38 legacy queued jobs on three other computers.
Therefore set the bounded scope before the coordination migration. The isolated
MySQL suite now passes 91 checks, including unchanged unrelated queues, preserved
fences after scope removal, tenant reassignment and stale transaction snapshots.
The protected migration payload is unchanged. Production activation is still pending.

Activation requires a separately reviewed operational step. First reconcile the
four uncertain jobs using fresh device/process evidence and an auditable disposition;
do not delete them or fabricate exit codes. Installing the schema enforces
coordination for all shell writers, including when repair switches are off, so
inventory unresolved shell work across tenants before scheduling that migration.
After schema installation, `repair_execution.enabled=false` also refuses automatic
shell queues; coordinate the migration and config decision explicitly so existing
automation is not inadvertently paused. This switch never grants script approval.

Then obtain explicit approval for the protected `repair_execution` migration and
Westy's Spooler rule on **agent 4 only**, the customer above, sponsor 1, and the exact
currently approved script/automation fingerprint. Recheck hashes and approvals at
that time; the historical SHA is not a substitute for current approval. Keep the
07:00–19:00 Pacific exclusion and all existing limits. A healthy service is not a
reason to execute a restart; wait for a genuine eligible incident.

The migration is fixed-selection and byte-pinned. Use the normal protected
workflow, a verified backup/restore, exact target SHA and matching server tools:
`SYNCED MILEPOST REPAIR EXECUTION TOOLS FOR <sha>` and
`APPLY MILEPOST REPAIR EXECUTION MIGRATION`. Partial DDL refuses automatic replay
and retains the backup for operator recovery. No other application's database is
part of this migration. A rollout can be stopped with both new gates off, but
unresolved delivered jobs retain their ownership until positively reconciled.

Customer-result email with bound recipients and provider/inbox evidence remains a
separate delivery slice. Current system notes and accounting acceptance do not
complete that work.
