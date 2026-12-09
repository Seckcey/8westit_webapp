# Self-Healing v2 — Slice 1 safety and outcome contract

**Status (updated 2026-08-24): Slice 1 is deployed, canary-proven, and live for both active tenants.** The application
was dark-deployed first, and the source chain plus all four ordered database foundations remain live at portal
release `17b8fadf7eb1f468b7e9760aa32a488c36686b3e`. The passive verifier and event runner execute every minute.
The named Spooler canary first produced `healed / alert_resolved` on `8WV-FRANKIE` with no foreign-device or
foreign-tenant job. Frankie then authorized direct pre-launch activation: each active tenant now has all 47
Built-in scripts and one global production-signal policy. Production feedback showed that stopped
Manual/Trigger Start services are not valid outage signals: BITS and Windows Update monitoring and
automations were contained on 2026-08-24. Each tenant now has four enabled rules covering three guarded
repairs.

## What Slice 1 adds

Slice 1 turns an automatic-fix job into a measured recovery workflow instead of treating process exit code
zero as proof that the problem was fixed. It adds:

- an exact, catalog-bound repair policy for approved Windows repairs;
- exact alert rule, metric, and instance matching (the legacy substring engine remains compatible);
- recent-online, Windows capability, isolation, maintenance-window, tenant-rate, daily-rate, cooldown, and
  circuit-breaker checks before a job reservation;
- a five-minute queued-job claim deadline with a second current safety/kill-switch check before the agent
  may receive the repair payload;
- an immutable dispatch snapshot tied to the version-bound automation approval fingerprint;
- a seven-state outcome lifecycle; and
- a passive verifier that converges outcomes even when the dispatch master switch is off.

The built-in library contains 69 scripts. Seventeen have v2 profiles for low-disk temp cleanup,
Print Spooler recovery, Defender signature update, print queue clear, Windows Audio, Windows Search,
overdue computer restart, component cleanup, Windows helper memory and CPU recovery, Recycle Bin cleanup on drives D: through H:, and disabled Windows Update and BITS services. Three undo scripts cover Spooler and the two update services.

## Windows Update and Background Intelligent Transfer services

For `svc_running:wuauserv` and `svc_running:BITS`, Westy requests an independently reviewed, read-only check of the named service. A workstation with Manual or Automatic startup and a Running or Stopped service can close its case without a repair. A known server, missing service or unreadable service state goes to a technician. Domain membership or any Windows Update, AU or MDM update policy value protects a Disabled setting. Unreadable management information receives the same protection.

Only a Disabled service on an unmanaged workstation qualifies for the C1 fix. Auto setup imports the reviewed material and creates the exact client automation Off. A separate audited step can enable it. The script records the original state before setting the one service to Manual, starting it and checking its local interface. Windows Update reads its local history count. BITS enumerates local transfer jobs. A failed start or interface check triggers restoration to Disabled.

The `windows_update_repair` service reference requires a delivered zero-exit fix, the captured Disabled pre-state showing the change, and a fresh Running sample after the fix with the original alert resolved. The first qualifying sample establishes recovery. A later idle stop is normal. An unverified change goes through the existing approval-bound undo and technician handoff. Another verified repair on that computer and service within seven days prevents a second dispatch.

## Windows helper memory recovery

The `mem` alert identifies the entire computer and carries an empty instance. A C1 Auto case can set up
this fix when low-risk actions are allowed and the built-in scripts policy covers medium risk. Setup
imports the pinned script, creates a client-scoped automation Off, then checks approval before enabling
it. Inventory excludes known servers. On the computer, Windows must report a workstation before the
script reads memory or processes.

The script chooses the largest listed helper by working set. It can end one `WmiPrvSE.exe` in the
Windows `System32\wbem` or `SysWOW64\wbem` directory, end one `CompatTelRunner.exe` in `System32`,
or restart `WSearch` for `SearchIndexer.exe` in `System32`. Both the image name and full path must
match, and that one process must use at least 500 MB and at least 15% of installed memory. If Windows
cannot report the memory module capacities, the script uses the computer's reported total physical
memory. If both measurements fail, it stops. Windows Search must be running with an enabled startup
type and must report the selected process as its own. The script waits up to two minutes for the
restart and confirmation that Search is running. A refusal leaves the case for a technician.
The script records its prestate before acting and emits only fixed categories, counts and sentences.

The fix uses the service-restart limits, including a 60-minute cooldown and three runs per day.
Recovery requires 15 minutes of healthy memory readings against the original alert threshold, with
at most two minutes between samples. A verified run contributes one `memory_helper_restart` service
code to the case log. The recipe has no undo job. The WMI and compatibility helpers start again by
themselves. If the Search restart fails or the action is unknown, the technician must check Windows Search.

The `2026-11-29_self_heal_device_wide_trigger.sql` migration updates the trigger checks on the policy
and run-outcome tables. Each permits an empty instance only for the exact whole-computer `mem` or `cpu`
identity. The two metrics have separate recipes and approval fingerprints. Until both checks are installed and enforced,
an eligible case for either metric records the reason and hands the ticket to a technician. The migration copies each table in turn and can
resume after an interruption. Allow space for the run history and a period when writes to it must wait.

## Windows helper CPU recovery

An eligible `cpu` alert on an Auto client's workstation can open a C1 repair. Setup requires the
existing whole-computer migration, the low-risk actions capability and medium-risk standing coverage.
The case imports `maint_cpu_helper_restart`, creates the client fix Off and enables it in a separate
audited step. Reservation and delivery recheck authority and workstation eligibility.

The script checks Windows product type first. A server reports `not_workstation`, with
`total_cpu_pct` set to `0` and `logical_processors` set to the placeholder `1`. A workstation
queries its processor count and stops with a measurement failure if the count is invalid.
It measures CPU time for processes with the same PID and start time in two samples taken 10 seconds
apart. It divides each process's CPU time by the actual elapsed time and the number of logical
processors. The eligible images are `WmiPrvSE.exe`
under `System32\wbem` or `SysWOW64\wbem`,
and `SearchIndexer.exe` or `CompatTelRunner.exe` under `System32`, all beneath the Windows directory.
An unreadable path or a same-named program elsewhere is classified as an ordinary program. If the
two-sample inventory takes more than a minute, the script discards the partial measurement.

Over the 10 seconds, all measured processes together must use at least 75% of total CPU. The
script skips Idle and processes without two usable readings. It adds the remaining shares before
rounding down and caps the recorded total at 100%. One listed helper must use at least 25% and
beat every other measured process after their shares are rounded down to whole percentages.
If a helper reaches 25% but ties, trails another process, or the total is below 75%, the script
records `not_main_cause` and exits with “No CPU helper was changed.” If no listed helper reaches 25%, the reason is `below_threshold`.
An eligible adaptive case resumes diagnosis when the server verifies either no-action reason against the
delivered job and the captured pre-state. The case log records which condition the helper found. The
attempt remains failed and counts toward the existing repair limits.

After recording the planned action, the script checks the held process identity and measures
that helper alone for five more seconds. It must still use at least 25%. The script can end that
one WMI or compatibility process, or restart `WSearch` if the running, enabled service still owns
the Search process. After 120 seconds the parent ends a timed-out worker and reports that Windows Search
needs checking. If the parent exits first, the worker stops polling at its own 150-second deadline.
The technician receives fixed categories, counts and sentences. The recipe declares no rollback.

The fix allows three runs per day with a 60-minute cooldown. Closing the alert alone produces no
billing line. Recovery needs 15 minutes of healthy CPU readings that also clear the original alert
threshold, with gaps of at most 120 seconds. A verified healed run records `service:cpu_helper_restart`
once in the case log, including when the log is synced again.

## Allowlisted service start (Windows Audio, Windows Search)

Westy can start Windows Audio (`Audiosrv`) and Windows Search (`WSearch`). Each has its own reviewed
script, exact alert rule and automation. BITS and Windows Update can stop while idle because they use
Manual or trigger-start modes. A stopped reading alone gives Westy no reason to start them.

The script first reads the named service and records its name, status and start type. It leaves a
running service alone. If an Automatic service is down, it requests one start and watches for Running
for up to 30 seconds. If the last reading still shows a known non-running state, it requests one
restart and watches for another 30 seconds. It never changes the startup setting or forces a dependent
service to stop. A missing or unreadable service, or a service set to anything other than Automatic,
causes the script to exit before changing the computer. The technician sees guidance to remove an
absent service from the watch list, or to review the startup setting and watch list for a
non-Automatic service. These two repairs have no undo. Stopping the service later would interrupt
users and cannot restore its previous process.

To enable a service, import and approve **Repair — Start Windows Audio** or **Repair — Start Windows
Search** in the Script Library. Add `Audiosrv` or `WSearch` to the policy's `monitor_services`
using that exact spelling and case. Create a self-healing automation for its exact service rule,
approve it and turn it on. Repeat these steps for each service you intend to watch.

The default service alert opens after three minutes down. Both recipes use C1 and the
`low_risk_actions` capability. At client level `auto`, an eligible queue can act without a card at
any hour. At `auto_notify`, the service needs a queue approval and the restart window is before
07:00 or from 19:00 Pacific. The cooldown is 60 minutes, with at most three runs a day and ten
tenant runs an hour. Three failures within 360 minutes trip the circuit. The computer must have
been seen within five minutes. The verification window is 15 minutes.

Under an installed queue, Windows Audio, Windows Search and Print Spooler can now verify a delivered,
successful service repair after its alert resolves. Westy checks the current case, authority and exact
job again. Ordinary monitoring must show Running for the full window with no gap over two minutes.
A verified Spooler repair resolves the case without escalating it. When the run used an approval
card, that card must still be current. Its 15-minute lifetime can expire while Westy waits for the
full recovery window. A resolved alert still blocks new device work. C: temporary-file cleanup and Defender
still fail their queue authority check after alert resolution.

## Recycle Bin cleanup on data drives

Each drive from D through H has one reviewed C1 recipe for its exact percentage-used and free-GB
alerts. A case can set up a client-scoped v2 fix under the medium built-in scripts policy. It creates
the fix off and enables it in a separate step at client level Auto. The case, its exact script and
the temporary-cleanup permission are checked at dispatch and delivery. A device cleanup Stop blocks
the recipe. At Propose, a technician receives a card describing the permanent removal.

The workstation records drive capacity and the count and total header size of eligible pairs before
cleanup. It requires a fixed NTFS data drive and at least 1 GB of items deleted more than 30 days
ago. It preserves unpaired, malformed and young items, and leaves link targets untouched. The
result reports removed and skipped pairs and the measured change in free space. There is no undo.

Windows agents 1.31.0 and later run these five cleanup bodies inside the signed agent when their
exact bytes match the compiled SHA-256 hashes. Update the compiled hashes together with the catalog
pins when a body changes. Earlier agents and unmatched bodies use the existing script runner, where
Constrained Language Mode stops this repair before files change and Windows PowerShell 5.1 is required.

The profile allows one run per day with a 24-hour cooldown. Two failures in 24 hours open the
circuit. The tenant cap is ten runs per hour and the last device reading must be within five
minutes. Verification uses 15 minutes of healthy samples from the original drive and metric,
with gaps of at most two minutes. Westy can verify the exact delivered job after its alert resolves.

## Current material and its execution effect

The current `maint_clear_temp` requires its reviewed v2 profile and `temporary_cleanup` permission. It measures files older than seven days in Windows Temp and signed-out workstation users’ Temp folders. It keeps a whole folder if any entry is recent, linked, unreadable or in use. Servers clean only ordinary files directly in Windows Temp. Below 100 MiB of eligible files the job reports its measurement and exits successfully. Each unattended run needs the client administrator’s allow for the current script or a person’s exact approval for that run. The separate customer cleanup continues to use its file manifest.

The Spooler recipe reads the service name, status and start type before restarting it. Temp cleanup measures free and total bytes on C: and counts the bytes and files eligible under its existing cutoff. The Defender recipe checks that Defender antivirus and its service are active and reads the signature version, engine version and signature age before updating. Each script emits its measurement on the first output line. A failed pre-state read stops the script before the fix.

**S12 pre-state rollout.** The release that added pre-state capture changed all three fix bodies. Frank must import those versions using **Import selected scripts** in **Script catalog** and approve their current versions in **Approvals**. Both low-disk rules use the same temp script. Review each affected automatic fix and any schedule that uses the updated script.

Deploy the compatible code before applying `2026-11-21_recipe_prestate.sql`. Once all six columns exist and the original job has finished or expired, reconcile saves the validated measurement and its SHA-256 on the attempt. The server accepts only the exact JSON it produces for those values. A failed fix's escalation names a missing or invalid measurement. A verified fix still requires sustained monitoring and records `not_needed`. A fix that never reached the computer records `not_run` and `not_needed`. If the case closed while the job was queued or running, a passive sweep fills missing facts after the job becomes terminal. It checks up to 50 attempts from the last three days per tenant and never queues work.

### Print queue clear

**Clearing the queue permanently discards every user's pending print jobs on the computer. People must print again.** Before stopping Spooler, the repair records its service name, status and the number of files in the spool folder. If it cannot read those values, it stops before changing anything. A failed clear has no undo. The escalation says “Nothing was undone: deleted print jobs cannot be restored.”

**Check — Stuck print jobs** only reads. It counts jobs submitted more than 15 minutes ago whose current status includes Error or Deleting. Windows provides the submission time and current status. It does not report when a job entered that status. The check excludes paused jobs and jobs flagged offline, out of paper or waiting for a person. It reports one count capped at 9999. An unreadable queue produces no sample.

The server attaches the fixed instance `Spooler` to the scheduled check's count so the alert and repair can match one exact rule, `custom_print_jobs_stuck:Spooler`. On the 15-minute schedule, two consecutive counts of at least one open a critical **Print jobs stuck** alert. Two zeros clear it. Both timers use 10 minutes so an early second result still counts. A zero or a gap of more than 20 minutes restarts the opening timer. Computers with no check produce no alert for missing data. An operator can change the threshold.

The repair uses **C2** and the existing **Print-service repair** capability. **Off** disables it. **Ask first** (the default) and **Automatic when the reviewer clears it** require a person's approval card for each run. These levels also respect the 7 p.m. to 7 a.m. Pacific restart window. **Automatic unless the reviewer refuses** permits an approved automatic Westy queue to run it unattended, including during the day. Existing client choices apply, including the house clients seeded to this level. A standalone automation tick cannot dispatch this repair.

For each participating tenant, import and approve **Check — Stuck print jobs**. Choose **Interval** and set it to 1 through 15 minutes for the intended Windows computers. The same limit applies when you save a schedule or turn an existing one on. Approve the schedule and turn it on. Import and approve the current **Maintenance — Clear print queue**. Create and approve the automatic fix for the exact print alert and intended devices, then turn it on. Turn existing referring rows off before approving a changed script or automation. The import itself creates no schedule, approval or execution.

A successful script exit only confirms Spooler was running at the final check. While the active queue waits to verify the clear, other computers keep running their usual schedules. On the case computer, only the approved **Check — Stuck print jobs** schedule can run alongside the queue’s own work. Westy rechecks the case before delivering a scheduled job. Recovery requires a full hour of zero stuck jobs, even if someone raised the alert threshold. Five zeros 15 minutes apart cover that hour. A nonzero count or a gap of more than 20 minutes breaks it.

### Undo after a failed Spooler repair

**Frank must import and approve “Undo — Start Print Spooler” in each participating tenant before any undo can run.** Select that entry in **Script catalog**, choose **Import selected scripts**, then approve its current version in **Approvals**. The undo release uses the existing pre-state columns and preserves the three fix bodies and their approvals.

When a Spooler fix fails, Westy checks the original run and revalidates the saved pre-state and its hash. The service must have been Running with Automatic or Manual startup. If a sample taken after the fix already shows it running, Westy records `not_needed`. A fix that failed because its authority or ownership changed records `unavailable` and is closed. Otherwise an eligible attempt enters `undoing` with a pending undo. The session stays open. Only its driver may queue one copy of the fixed, parameterless script for that run. If a new sample shows the service running before that copy is queued, Westy queues nothing and records `not_needed`. The script reads Spooler, starts it if needed and waits up to 30 seconds for Running. Temp cleanup and Defender updates record `none_declared` and the reason a failed fix has no undo.

At reservation and again at delivery, Westy checks the exact approved script, original fix and device, active case and session, operator access, current recipe and capability, client autonomy for the action class, Stop controls, isolation and maintenance windows. A tenant with installed policy must also have a current, eligible queue item for the session. In a queue, the undo needs the same standing permission the fix needs to run with no card. A fix that a person approved on a card never gets an automatic undo, whatever the levels are later. The class must allow automatic action. An approval for the original fix grants no authority for the undo. A delivery counts against the ordinary AI staff caps.

An undo that exits successfully records `done`. An unsuccessful exit records `failed`, and refusal or expiry records `expired`. A pending or dispatched undo still waiting after 15 minutes records `unavailable`. If the computer already has the undo when it expires or times out, the reason is `undo_no_result`: the handoff says the undo reported no result, not that it never started. The attempt keeps its original failure reason, and its `failed` audit event is written when the undo ends. Westy closes the session and sends the handoff with the undo outcome while it owns the case. The ledger keeps one `recipe_rollback` row for the decision. An attempt that entered `undoing` also gets one `recipe_rollback_outcome` row with how it ended and, if an undo was queued, its job ID. The job has its own execution history. A successful undo restores the service and leaves the original fix classified as failed.

The existing approval control refuses script approval while any enabled schedule or automatic fix references it, and refuses approval of a rule while that rule is On. Turn the actual referring rows Off, preview and import the exact catalog material, approve the current script and automation fingerprints, then use the separate Turn on action for the deliberately selected scope. Import and review create no job. That final activation can make the ordinary rule eligible on the next scheduler tick when its master switch and current execution checks allow it, even without a Westy queue session. A later scope change needs another Off/edit/current-version review/explicit On sequence because scope is part of the automation fingerprint. The operator choice must cover those automatic execution effects. Never silently change scope, switches or schedules, grandfather approvals, or expand an ordinary global rule beyond its tenant.

## Outcome lifecycle

```text
dispatched -> job_done -> verification_pending -> healed
       |              |                       -> not_healed
       |              |                       -> no_fresh_evidence
       +--------------+-----------------------+-> failed
```

The agent's terminal result may advance a run to `job_done`, or to `failed` for an error/non-zero exit. Only
the passive verifier may declare `healed`. It requires all of the following evidence after the job terminal
time:

1. a fresh evaluation of the original agent and exact alert rule, no later than the verification deadline;
2. the original alert is explicitly resolved after the job finished and no later than that deadline;
3. the fresh alert state is clear; and
4. no newer open/acknowledged alert exists for that same agent and rule.

At the deadline, fresh telemetry with the condition still open becomes `not_healed`; no fresh evaluation
becomes `no_fresh_evidence`. Missing or contradictory references become `failed`. No state contains raw job
output, script bodies, payloads, credentials, or driver errors.

`done` therefore means only that the script process completed. It never means the alert recovered.

## Dispatch boundary

Every v2 dispatch is still protected by the existing master switch and exact version-bound approvals. Inside
the same transaction that locks those approvals, the engine must re-read and verify:

- the alert is still open and matches the exact approved rule/metric/instance;
- the endpoint still belongs to the bound active tenant and is not archived or isolated;
- it is a recently seen Windows endpoint advertising `powershell_jobs`;
- no matching maintenance window is active (a storage error refuses dispatch);
- the automation cooldown and daily cap remain available;
- the tenant-wide hourly ceiling remains available; and
- the automation's consecutive-failure circuit is closed.

The run reservation, locked script job, approval fingerprint, trigger snapshot, and initial `dispatched`
outcome are one atomic unit. A failure rolls the whole unit back. Slice 1 has no automatic retry and never
auto-disables a rule; the bounded circuit simply refuses more work until a verified recovery resets it or the
failure window expires.

Case authority follows the actual operation origin. At automation reservation, the server validates its freshly created run under the same tenant, automation, agent and alert transaction. At claim, it derives that origin from the durable run/job link. Only that alert's current workflow can supply case authority; a different old assigned or unresolved case cannot veto unrelated newly authorized work. A schedule without an originating case does not invent one, while a session-based Westy recipe requires its exact verified current workflow. Missing or ambiguous required origin evidence refuses rather than guessing.

These origin checks do not remove an active queue reservation or a real exclusive device/native execution lease. Same-origin human ownership and Stop still prevent delivery, and an earlier unknown action is never replayed or relabeled to qualify a new repair.

Reservation is not permission to execute forever. A queued v2 repair is claimable for five minutes only. At
claim time Milepost must still see the original alert open, the same active tenant and eligible endpoint, no
isolation or maintenance window, the current exact catalog/approval contract, the automation row On, and the
master switch On. A failed claim check expires the job without returning its payload and records a failed,
expired outcome. The passive verifier provides the same expiry backstop when an offline agent never polls.
A claimed PowerShell/CMD repair that never reports a result is likewise expired after the existing 15-minute
shell-job cutoff and converges to `failed/job_expired`; long-running installer job classes keep their existing
90-minute behavior and are not shortened by this v2 sweep.

The claim-time libraries are mandatory dependencies of the polling endpoint. A partial code release that is
missing the v2 provenance or approval runtime fails closed before any payload is returned. A future rollback
after activation must first turn the gates Off and prove there are no queued or running v2 repairs; reverting
to older claim code while managed work remains is not a supported rollback path.

PowerShell/CMD execution remains Windows-only through the existing platform and `powershell_jobs` capability
gate. Mac and Linux endpoints are ineligible by construction.

## Database and compatibility boundary

The dated Slice 1 migration creates two empty, additive tables:

- one v2 policy row per opted-in automation; and
- one outcome row per v2 automation run.

There is no backfill. Historical automation runs remain explicitly untracked, and existing automations keep
their legacy substring semantics and existing approval fingerprints unless an operator deliberately converts
one to v2. Both new tables inherit tenant ownership through the existing automation/run lineage; every runtime
query must join through a tenant-predicated automation row.

Outcome history is retained with that lineage. Once a v2 outcome exists, the database refuses deletion of
its automation run and any parent automation or script whose cascade would erase it. The operator must turn
the automatic fix Off instead. Automations and legacy runs with no v2 outcome remain deletable. A future
retention/purge feature would need a separately designed tenant-owned snapshot ledger; Slice 1 does not
silently discard recovery evidence.

Creating or editing any automation still leaves it **Off**. An imported catalog script is still inert. A v2
policy must use a byte-current, human-authored catalog script and one of that script's exact approved triggers;
legacy aliases and modified copies are not eligible.

## Migration

`portal/db/migrations/2026-08-21_self_healing_v2.sql` adds the two tables. Production got it on 2026-08-22
through the old protected migration path described below; that path was removed on 2026-10-19. A new server
applies the file as plain SQL with
`bash deploy/deploy.sh --migrate portal/db/migrations/2026-08-21_self_healing_v2.sql`, which backs up the
database first.

MySQL can commit the first CREATE even if the second later fails. If a run stops early, look at which of the
two tables exist (and that they are empty) before running anything again; never drop or hand-edit a table that
holds rows.

The database portion of this deployment plumbing is now live. Production-side tools were synchronized from
exact source target `2470415280e8eda2638d62c5a9ad17ca2d7fe36a` and hash-verified, then protected database-only
run [`32554087421`](https://github.com/Seckcey/8westit_webapp/actions/runs/32554087421) made a verified backup,
applied the migration, verified both exact tables empty, and wrote receipt
`milepost-migration-receipt-20260822T052054Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.json`. The dark portal
code later deployed at `17b8fadf7eb1f468b7e9760aa32a488c36686b3e` through run `32556446765`, with
zero-delta post-audit `32556536097`. On
2026-08-22 the passive verifier was installed every minute, the event runner was corrected from every 24
minutes to every minute, and the bounded Frankie success canary produced one retained `healed` outcome.

## Separate gates after Slice 1

1. Review and merge the implementation and follow-on source chain. **Complete in GitHub through PR #384 at
   `2470415280e8eda2638d62c5a9ad17ca2d7fe36a`; this is merge evidence, not portal-deployment evidence.**
2. Synchronize and hash-check the exact protected migration/deployment tools as one reviewed unit.
   **Complete for the four-migration chain.** Archive SHA-256
   `f4a1abb2fcbf1f99c79a0ff8b3bbed133e1c86bf121d098dcb3ee9bb09f3e793`; the prior tools remain in a
   server-side rollback directory.
3. Reconcile the current production host, checkout, exact SHA, database state, cron inventory, automation
   switches, enabled rows, and approval inventory. **Complete for the dark release: the live portal is
   `17b8fadf7eb1f468b7e9760aa32a488c36686b3e`; exact-tree and zero-delta post-audit evidence passed.**
4. Deploy dark. **Complete.** The pinned v2 migration and all three dependent script-library migrations are
   verified and the portal source is deployed.
5. Separately authorize one named Windows house device and exact repair. **Complete:** the Frankie Spooler
   canary proved fresh recovery, outcome verification, tenant/device isolation, and zero jobs to foreign or
   ineligible endpoints; its temporary controls are back Off.
6. Expand only after explicit approval. **Complete for the two active pre-launch tenants on 2026-08-22, then
   narrowed from production feedback on 2026-08-24.** The BITS and Windows Update rules are Off; the remaining
   four rules per tenant cover three repairs. Future real alerts remain the feedback loop.
