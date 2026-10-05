# Capability and desktop migration-only writer boundary

This runbook defines the release owner's affected-writer proof for the first
`westy_capability_policy` and `desktop_sessions` migrations. It is an acceptance
procedure, not a record that production passed. It authorizes no host operation
by itself. The coordinator remains the sole host and release owner.

The reviewed application source for this procedure is
`95237e86d5221a62076dae53c1ad453a775708ff`; the required unchanged live executable
source during this migration-only window is
`5c7ffc0f5c3738822f68935130e58e021add8621`. The owner must select the actual exact,
green main commit for the protected workflow and record it in the packet. If its
SQL, contracts, receiver tools or deployable application differ from the reviewed
candidate, stop and review that difference before using this procedure.

## Meaning and limits of the freeze

Here, **write freeze means proven and maintained closure of every writer that
could change the six target tables**, plus serialized schema/release operations.
It does not require blanket denial of Milepost HTTP, stopping every cron, locking
the general application database account, or stopping shared Apache/MySQL.
An affected writer that has never been installed can be closed by evidence of
its absence, provided no other executable path can perform that write and the
owner prevents its introduction throughout the window. This is not an S0-only
exception: a missing table can acquire writers immediately after `CREATE TABLE`.

The targets are exactly:

| Migration | New tables |
|---|---|
| `westy_capability_policy` | `westy_tenant_policies`, `westy_automatic_intake`, `westy_automatic_queue_origins` |
| `desktop_sessions` | `desktop_interactive_sessions`, `desktop_interactive_actions`, `desktop_interactive_events` |

Each pinned payload contains session settings and three additive table creates;
neither changes existing rows. Their empty postflight counts cover their own new
tables. The queue predecessor check requires its exact schema and original
receipt, not a frozen copy of all old queue rows. No other DDL, schema edit,
restore or competing migration may touch the selected production database during
this window; no deployment may change a participating runtime. The isolated
scratch restore below is outside that production boundary.

Normal agent polling and result delivery stay available. Preserve the existing
32 queued jobs and one running job as the reported starting inventory, without
canceling, requeuing, modifying payloads or releasing delivered fences. Refresh
the actual IDs/statuses before the window; natural progress is allowed and must
be reconciled to ordinary execution receipts, not forced back to these counts.
Require no active alert queues or diagnostic sessions before each migration;
check pending workflow/approval ownership too. New such work holds the migration
for review; do not abort it or stop the old worker to manufacture an empty state.
Keep agent 4 bound to client 12, the SH614 human/write hold, and the retired
agent 16/job 4446 preservation boundary. No endpoint command is created here.

## Evidence packet supplied by the release owner

Keep one root-private packet outside application roots, linked to the coordinator's
ownership record. Give every artifact a UTC observation time, observer, source,
SHA-256 and PASS/HOLD disposition. Record the server/account/database identity
privately. Publish only artifact names/hashes, counts, commit IDs, reason codes
and the permitted invariant IDs. Do not publish credentials, raw configuration,
process arguments/environments, SQL bodies, customer rows, prompts or job output.
Private definition review is still required; redaction is not a substitute for it.

The packet must contain all of the following. An empty inventory is a measured
result, not an omitted check. A partial inventory, permission error, unclassified
entry or uncertain dependency is HOLD for these migrations only.

| Artifact | Required observation and acceptance |
|---|---|
| `release-identity` | Exact host, selected database, live source `5c7ffc0`, proposed workflow target, selected payload/tool hashes, current CI, named owner and agreed window. Existing source/runtime, agent binding and SH614 holds are confirmed, not inferred from a Git branch. |
| `executable-source-closure` | An actual full deployable-tree comparison against the old Git blob, including untracked executable additions, symlinks/resolved roots and effective Apache vhost/Alias/handler/PATH_INFO mappings. Enumerate every served or CLI-reachable PHP tree, include path, prepend/append/preload hook and private config include dependency. Hash private files without disclosing contents. Review executable config separately; it is not covered by the Git manifest. No unexplained executable path may remain. A release metadata file alone is insufficient. |
| `php-process-closure` | Map every relevant Apache/mod_php, PHP-FPM, long-running PHP/CLI worker and child to its user, executable, start time and approved source root. Establish the code actually usable by running workers, including OPcache/preload and retained/deleted script cases. File equality alone does not prove cached code equality. Pass only with verified cache/process provenance; inability to prove it is HOLD, not authority to reload, kill or restart anything. |
| `scheduler-and-cli-closure` | Inventory system and per-user cron/anacron/at jobs, enabled/active systemd services/timers plus overrides/transient units, supervisors, custom CLI/wrappers and alternate release roots that can reach the selected DB. Resolve scripts, working directories and include/config dependencies privately. Include the old Westy worker and not-yet-installed new cleanup jobs. For each entry record old-source-only, demonstrably unable to write targets, or a separately reviewed closed control with restoration proof. An inactive timer alone is insufficient if its service or another invocation can still run. |
| `database-writer-closure` | Inventory relevant writable principals and live connections, database events, triggers, routines and indirect/cross-schema callers that can write the selected DB. Review definitions and call chains privately, including dynamic SQL, definer privileges and generic/custom SQL execution. Classify every reachable path; absence of the six literal table names alone cannot clear dynamic code. Explain privileged administrative sessions and external callers under named ownership. Zero discovered objects passes only if enumeration was complete. |
| `target-and-predecessor-state` | Independent selected-DB introspection shows all six targets absent before the first migration, exact prerequisite queue schema and valid original protected receipt/backup. Record only bounded schema/count results. Before desktop, require the original newly issued capability receipt and exact capability schema with no feature writes; the three desktop tables must still be absent. Never treat partial creates, wrong DB or unreceipted S2 as pristine S0. |
| `work-and-holds` | Fresh bounded inventory of the reported 32 queued/one running jobs, zero active queue/diagnostic sessions and pending ownership, normal poll/result health, agent 4/client 12, retired agent 16/job 4446, and the independent SH614 hold. Reconcile natural job transitions without changing history. Do not copy job/customer content into this packet. |
| `ownership-and-continuity` | Current same-project claims resolved; technical release/migration locking and the single owner prevent competing source/schema operations. Record actual lock acquisition, ownership and release evidence, not only a note. Inventory administrative/scheduled paths outside that lock and record how the owner keeps them closed or unchanged. The runner's cooperative lock and MySQL `GET_LOCK` serialize cooperating operations; neither proves writer closure. |
| `backup-and-restore-proof` | A fresh protected source/config/grant and trigger/routine/event-inclusive DB backup, exact artifact hashes, and an actual isolated scratch restore checked against that snapshot's schema and data. Record definition/engine coverage and the consistency method; unexplained nontransactional data or concurrent DDL invalidates proof. Prevent restored events, workers and outbound integrations from running. Compare restored data to the backup snapshot, not later live telemetry. Identify the retained recovery artifacts and safe forward-recovery boundary. A successful dump or checksum alone is not a restore test. |
| `migration-execution-and-closeout` | Exact workflow/run/target/payload IDs, tool attestation, receiver audit, locked preflight, verified backup, pre-DDL intent, apply result, independent exact empty-S2 check and original protected receipt for each migration. Then repeat source/worker/hold checks and record whether the no-feature-writer boundary still holds. Any interruption retains original evidence and closes further migration admission; never fabricate a receipt or rerun partial DDL. |

No general-purpose writer detector is supplied: enumerating names cannot prove
that dynamic PHP/SQL, an alternate runtime or a privileged session cannot write.
The finite acceptance record is the complete inventory, dependency classification
and owner-reviewed evidence above. Do not replace an unknown with a successful
grep result or an unsupported automated PASS.

## Ordered acceptance and handoff

1. **Prepare without changing production.** Collect the full inventories and
   draft the packet, candidate/source comparison and existing control/lock plan.
   The owner supplies the actual artifacts above. Check another release or
   recovery window is not still open. Missing evidence holds migration dispatch;
   unrelated normal service continues. If closure would require a new operational
   change, review it through the existing release authority before performing it.
2. **Establish and refresh the boundary.** The owner obtains the agreed release
   slot using the existing lock protocol. Do not pre-acquire a lock in a way that
   makes the protected receiver deadlock on its own lock; record the existing
   owner-to-runner handoff and verify no unowned gap. Recheck source, running-code
   provenance, schedulers, database writers, work/holds and targets after ownership
   is established and immediately before each protected dispatch. The packet is
   valid only while these controls remain continuously true; an unclassified
   process or timer, source/config change, unidentified DB writer, competing owner or active queue
   invalidates it and holds the next operation. Do not mutate a competing lock.
   Ordinary worker/connection churn is allowed only when its executable, source,
   cache/config provenance and caller still fit the recorded approved class;
   it is not permission to admit an unknown program.
3. **Prove recoverability.** Obtain the fresh backup and real scratch-restore
   receipt under the established consistency/ownership conditions. The receiver
   still takes and verifies its own per-migration backup and intent; preparation
   evidence does not replace them. Recovery must preserve later legitimate
   telemetry and command results. A full DB rollback over new writes is not an
   automatic recovery option even though the six feature tables remain empty.
4. **Capability migration only.** Use the existing protected workflow in
   `mode: migrate`, with `MIGRATE MILEPOST DATABASE ONLY`, selection
   `westy_capability_policy`, the exact apply phrase and target-bound tooling
   attestation documented in [the capability release contract](westy-capability-policy.md).
   Require pristine S0, successful apply, exact empty S2 and its original receipt.
   The package audit validates pins/manifest and does not connect to the database;
   it cannot substitute for the independent live-state or writer checks.
5. **Desktop migration only.** Refresh the packet and capability prerequisite
   receipt. Use the same protected migration-only flow with selection
   `desktop_sessions`, phrase `APPLY MILEPOST DESKTOP SESSIONS MIGRATION` and
   `SYNCED MILEPOST DESKTOP SESSIONS TOOLS FOR <exact target SHA>`.
   Require pristine desktop S0, exact empty desktop S2 and its original receipt.
   Do not combine SQL payloads, use standalone appliers or complete partial tables.
6. **Close or hold before source exposure.** Reconfirm old executable source and
   code provenance, target emptiness, receipts, active work and named holds. Record
   the release owner's closeout and actual lock disposition. Keep the new feature
   writers absent/closed. This packet ends here: it does not authorize the later
   source deployment, configuration, cleanup installation, signing or endpoint use.

For each check, FAIL and UNKNOWN both mean HOLD. Preserve the evidence and report
which check failed. Do not make all Milepost traffic unavailable merely to turn
this narrow proof green. An already running protected operation must reach its
documented safe stop/recovery state; do not interrupt DDL or erase its intent.
Re-run only the invalidated observations and dependent checks after a reviewed
correction, retaining prior packet revisions and actual outcomes.

## Boundary before installing new source

Old-source absence is no longer proof once any new code becomes reachable.
In the reviewed candidate, `cron/westy_workflow.php` invokes automatic intake,
`public/westy_settings.php` writes policy/intake, the queue Stop path can write
intake state, and desktop routes and cleanup write their corresponding tables.
Installed policy with no restriction row enables supported capabilities by
default; an empty policy table is not a runtime disable switch.

The owner must separately review the source-transition writer inventory, active
work, exact effective controls and reopening order before exposing that source.
Do not freeze the old queue worker or suppress endpoint results as an improvised
substitute. Preserve the existing queue ledger and command fences. The related
[customer-workspace release procedure](customer-workspace.md) explicitly keeps
normal agent polling/results available and freezes only its own route/reconciler;
that is a scoped precedent, not an already-approved control plan for this release.

The [cleanup installation runbook](WESTY_DESKTOP_CLEANUP_OPERATIONS.md), Safeharbor
tenant-AI/desktop prerequisites, protected consumer configuration, SH614 hold,
and genuine native acceptance remain separate gates. This migration packet
neither changes the frozen native candidate nor opens its disabled signing lane.
