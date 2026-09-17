# Westy historical job closeout — September 17, 2026

## Scope and current boundary

Frankie approved implementation after the read-only investigation. This release
adds a deliberate administrator closeout for four reviewed historical jobs on
`8WV-FRANKIE` (agent 4, tenant 1, client 2, customer
`d2cd5603-512e-46ab-b4c4-469563695b2e`). Deployment alone does not apply a migration,
close any job, enable the new closeout switch, or activate automatic repair.

## Current live acceptance — 15:58 UTC

Frankie authorized reconciliation and bounded pilot activation. The normal protected
workflow applied the receipt migration and released PR #512 as
`02596e63919ce4871baeb46c38d704642c0fca49` at 15:55 UTC. PR #511's server-enforced
checkbox had already shipped as `c1d4fa2`. The package allowlist correction below
was included; no migration SQL or checksum was changed.

The signed-in administrator page recorded all four receipts at 15:56:18–15:56:31 UTC,
using authenticated diagnostic 4639 and fresh device continuity. Audits 131410–131413
each record `ended_result_unknown`. There are exactly four receipts, no reruns, and
the SHA-256 of the four original complete job rows remains
`9ceac326c6e77becfeaeb871c280c7b9f83ee80d45433114faf338a98949ed41`.
Closeout writing was disabled immediately afterward; reload retained all four
recorded conclusions and removed the write controls. Receipt validity was checked
again after disabling writes. No successful historical command or repair is claimed.

Evidence: [PR #511](https://github.com/Seckcey/8westit_webapp/pull/511),
[PR #512](https://github.com/Seckcey/8westit_webapp/pull/512),
[exact-main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35241745894),
[pre-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/35242699354),
[migration and deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/35243283653),
[post-deploy audit](https://github.com/Seckcey/8westit_webapp/actions/runs/35243413985).
The verified logical backup and migration receipt use timestamp `20260917T155516Z`
and the full release SHA under the existing protected deployment-state directory.

## Earlier release evidence

The September 17 follow-up migration audit refused the closeout package before any
database access: its pinned file was missing from the receiver's archive-entry
allowlist. The rollout follow-up adds that exact basename and tests both actual
repair packages through safe archive extraction, including rejection of traversal,
unknown files and suffix lookalikes. Payload hashes and migration SQL are unchanged.

The subsequent closeout operation is authorized by Frankie. Before any live write,
the confirmation was changed from a native browser dialog to a required, explicitly
labeled checkbox, checked again by the server. The isolated Coastline browser test
proved unchecked submission is blocked, a confirmed submission creates one receipt,
reload preserves that receipt and unknown original outcome, and disabling writes
removes the forms while preserving the receipt. Request tests also reject missing,
wrong and array-valued acknowledgement. That follow-up and the live operation are
now complete as recorded above.

[PR #509](https://github.com/Seckcey/8westit_webapp/pull/509) shipped as `7135ab5`
to the verified Milepost EC2 application at 09:05 UTC on September 17.
[PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35201668045),
[merged-release CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35202464885),
[pre-release audit](https://github.com/Seckcey/8westit_webapp/actions/runs/35203065299),
[protected deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/35203158999),
and [post-release audit](https://github.com/Seckcey/8westit_webapp/actions/runs/35203278541)
passed. Deployment selected `migration=none` and retained its verified backup and
receipt under the normal external deployment-state directory.

At 09:06–09:07 UTC, the signed-in Frankie administrator page displayed all four
actual tasks, their pinned diagnostic evidence and original unknown results.
It explicitly said closeout was not activated and offered no write buttons.
The deployed evidence checks accepted each exact job and fresh device continuity.
All four original job records remained unchanged; no receipt table or receipt
was created. Closeout and both repair switches remained absent/off. Configuration
and scheduled-task fingerprints matched the pre-release baseline. Apache, MySQL,
alert and automation workers were healthy; the Westy pull service exited successfully.
No new device job, repair, invoice or customer-message delivery occurred.

Final repository CI passed 1,499 checks, with 23 planned platform/scope skips and
zero failures. All merged-release check groups passed, including database isolation,
browser contracts and agent builds. Another 230 focused repair/deployment checks
and protected migration package validation passed on Coastline. Initial CI exposed
a test-only recurrence timestamp assumption; the fixture now anchors both timestamps
to the same clock. A redundant documentary checksum also triggered the conservative
secret scanner and was removed from prose. Production time checks, verification pins
and secret guards were unchanged.

The original computer evidence was also parsed through the shipped validator from
its retained authenticated receipt, without sending another device command. This
acceptance proves evidence review, not a successful repair or a completed closeout.
The synthetic browser submission limitation below remains an activation check.
Temporary Coastline containers and their synthetic databases were removed. The
production acceptance tab was closed; the browser tool could not close two earlier
unmarked temporary test tabs after its stalled native dialog. No user tab was closed.

The original [repair release](WESTY_REPAIR_SLICE_2026_09_17.md) remains the source
for delivery fencing, exact repair approvals and sustained recovery requirements.
This exception cannot retire a newer fenced execution or an automation run.
It is deliberately not a general-purpose stuck-job override.

## Evidence and honest disposition

Jobs 426, 432 and 438 were August 2 firewall/service connectivity drills. Job 1497
was an August 13 read-only pending-reboot check. All four were delivered, expired,
and have no result. Their original rows must remain unchanged.

After exact one-time approval, diagnostic job 4639 ran through Frankie's normal
signed-in device command form at 07:49:19 UTC and completed at 07:49:31 UTC, exit 0.
The queue contains exactly one copy. Audit IDs 130337 and 130338 record dispatch
and real-time result persistence. It reported:

- Actual device boot: September 16 at 02:30:33.500 UTC, after all four old jobs.
- Agent and Spooler running; related processes created after boot, no old drill marker.
- Successful active firewall enumeration with no `MP-DRILL4 Block` or `MP-DRILL5*` rules.
- Agent state file present, with none of the four old results in its outbox.

Frankie's subsequent local Codex handoff found start/connectivity-failure entries
in `C:\ProgramData\8WestIT\Agent\agent.log` and `agent.log.1`, but no exit or
acknowledged result for these IDs in either logs or current/backup state. The two
logs contained the same historical records and count as one source. This handoff
was supplied by Frankie; the original task directly verified the diagnostic and
server receipt, not those local files.

The defensible conclusion is **execution ended; original result unknown**.
Neither a connectivity failure nor a later reboot establishes command success.
No repair or customer-delivery success is claimed.

## How closeout works

The reviewed manifest in `portal/resources/repair_reconciliation_20260917.json`
pins the exact device/customer, four job IDs, original command hashes and delivery
timestamps, and diagnostic 4639's actual stored script/output hashes. The normal
HTML form converted the approved script's LF line endings to CRLF; its normalized
hash matched the exactly approved script retained with the diagnostic receipt.
The manifest pins the actual stored bytes, not a permissive text comparison.

An administrator reviews the evidence through `repair_reconciliation.php`, linked
from this device's Console. The page uses the existing signed-in admin boundary,
CSRF protection, a bounded single-use server-side review token and a fresh locked
authority check. The browser submits no script, job identity, evidence or fingerprint.

The server locks tenant then device, verifies the exact original job and trusted
diagnostic result, requires a recent heartbeat and uptime sample consistent with
the same or a later boot, and refuses current queued/running shell work. The
historical reboot is a durable cessation fact; it need not be repeated. Fresh
telemetry establishes current continuity. Clock disagreement or missing evidence
refuses closeout.

One transaction inserts an append-only `repair_reconciliations` receipt and its
operator audit. The original job status, exit code, output, timestamps and approval
records are untouched. Retries read the same receipt. The shared device ownership
check accepts only a matching receipt for a reviewed expired legacy job; every
remaining unresolved job still blocks. New workers retain their normal generation
and delivery fence. A late actual result remains authoritative and cannot be
rewritten into success by the receipt.

Receipts grant no execution permission. Changing customer/device binding, original
job material or diagnostic evidence invalidates their use. Disabling the closeout
write switch stops further records, while already established cessation facts
remain readable. Existing repair approval, takeover, maintenance, cooldown and
failure gates still decide whether any later work is allowed. Closeout calls no
learning, case-resolution, invoice or customer-message delivery hook.

## Verification

The isolated Coastline MySQL suite executes production helpers with synthetic
job/evidence data and an isolated manifest. It tests stale/altered evidence,
changed customer/tenant, revoked/inactive admin, current work, competing database
connections, duplicate requests, receipt persistence after a killed worker,
unchanged original job rows, late actual failure, and exclusive fenced successors.
The full existing repair cases remain in the same suite. All 144 CI-selected PHP
test files passed, including 79 repair/closeout checks. No production database was
used for these tests and desktop Docker was not started.

The initial native-dialog preview was not counted as verified. PR #511's replacement
passed synthetic checkbox submission, reload and disable checks. The normal live
page then recorded each of the four real receipts. The final Coastline MySQL suite
passes 91 checks after adding bounded rollout and tenant-reassignment coverage.

## Protected operation and continuing boundary

The additive migration is fixed-selection `repair_reconciliation`, independently
pinned from the unchanged `repair_execution` migration. It creates one empty
receipt table with exact ownership/foreign-key signatures. Existing or changed
objects require protected receipt verification or operator recovery. Use the
normal backup/restore and exact-SHA protected workflow with matching server tools:

- `SYNCED MILEPOST REPAIR RECONCILIATION TOOLS FOR <sha>`
- `APPLY MILEPOST REPAIR RECONCILIATION MIGRATION`

With Frankie's operational approval, the write switch was enabled only for the
four reviewed closeouts and then disabled. The code release itself grants no
approval. No follow-up
endpoint command is required merely to reproduce already authenticated evidence.
If the pinned evidence or current continuity check fails, stop and investigate.

The separately protected repair coordination migration and Spooler-only pilot
activation completed afterward; see the repair slice record. The unrelated 38
queued jobs were preserved through explicit internal-only coordination scope.
No other application's database, reports, credentials,
financial controls or unrelated device jobs are part of this closeout.
