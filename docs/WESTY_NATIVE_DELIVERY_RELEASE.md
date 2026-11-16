# SYSTEM delivery native release

## Current release boundary

The next normal release allocates Agent **1.27.0**, MSI **1.27.0.0** and Companion
**0.1.21**. The Codex execution runtime remains **0.160.1**. This is source
preparation, not a signing, publication or installed-device receipt. The final
merged main SHA, signing run, signed catalog digest and production publication
must be recorded by the release executor after the normal gates pass.

This release includes the integrated native changes after `8cd4c435`, including
hello v2 and one-time token rotation (#969/#977), LAN deployment (#970), SYSTEM
shell work, and Companion refusal/held-poll/action-plus-screenshot changes
(#982/#983). Companion receives a new version because its executable changed;
the already allocated Agent/MSI versions remain 1.27.0 / 1.27.0.0.

Frankie has approved rolling this release out to the whole fleet through the
[existing automatic-update policy](AGENT_AUTOMATIC_UPDATES.md), preserving
explicit device holds. 8WV-FRANKIE, tenant 1 / agent 4, may be the first device.
This approval does not establish successful installation or Companion pairing.
Keep `lan_deploy.enabled` off; shipping the deployer does not activate that feature.

Before offering **any** 1.27.0 installation, both the portal and realtime backend
must accept hello v2. The release brief reports the portal side live; the
coordinator's separate realtime deployment remains blocked on SSH host-key
verification. Without that backend, new agents fall back to HTTPS polling.
Recheck both deployed identities and hello v2 acceptance in the release window.
Keep the existing SYSTEM delivery server floor below and all later compatibility
requirements when selecting a rollback. Use the normal
[signing workflow](../.github/workflows/sign-release.yml) and
[immutable package publication contract](WINDOWS_MODULAR_PACKAGING.md#build-and-publication-contract);
do not reopen historical private signing allowlists or replace signed bytes.

## Previous published release: 1.26.24 / Companion 0.1.20

[PR #782](https://github.com/Seckcey/8westit_webapp/pull/782) adds one bounded way
for the SYSTEM peer to recover the same short-lived claim after a lost HTTP
response. It creates no second job or execution. The
[protocol contract](WESTY_TERMINAL_DELIVERY.md) records the exact transport,
ownership, authority and rollback behavior.

The release lead allocated Agent **1.26.24**, MSI **1.26.24.0** and Companion
**0.1.20**. Both Windows assemblies link the changed peer code, so both need new
normal package identities. The Codex execution runtime remains **0.160.1**.
The versioned release merged as `8cd4c4358ca5d81e2d9329004e6f0258ab77dcc3`.
All ten main CI jobs and 87 steps passed. The normal signing workflow
[run 41930589618](https://github.com/Seckcey/8westit_webapp/actions/runs/41930589618)
produced the verified packages; the portal and signed media were published on
November 4, 2026 UTC. The sealed source inventory, six valid signatures,
timestamps, package payloads and unchanged execution runtime were independently
verified. The signing artifact contains a source-inventory binding, not a source
archive.

Completed classic inspection **11520** verified Agent 1.26.24 and Companion
0.1.20 installed on agent 4, their exact signed payloads, and the running SYSTEM
agent service. It found no running Companion process. That inspection does not
prove native command execution or user-context Companion/Cua acceptance.

Only **8WV-FRANKIE, tenant 1 / agent 4**, is in the internal device test scope.
The single controlled case passed; supported tenant-1 automatic alert intake
subsequently resumed. Legacy event fixes remain off. Frankie later authorized
weekly maintenance, signed automatic updates, terminal delivery for future tenant-1
Windows enrollments, the two existing RPM health targets, and clearing the named
NEXGEN-JOSHK cleanup Stop and NEXGEN-TOUCHSCR update hold. Those changes are
verified in the [feature activation record](deployment/MILEPOST_FEATURE_ACTIVATION_20261105.md).
There was no client-PC test or manual cleanup. The acceptance record below
distinguishes the operator-approved update from automatic repair.

The portal outcome update was published at
`1ec0d75d9e4ea800c0150a98c8def5c6c8116f5d`. It preserves the signed native
packages above. Existing repair and hardware cases now expose their retained
evidence to later scoped reasoning; the hardware-options email has separate
provider-acceptance and mailbox-receipt evidence below. The later feature repair
is published at `9378ac46d3889563404b9177fd6ecca0629608e0`; it retains the same
signed packages and has a separate activation and recovery record linked above.

## Qualified source and running server floor

Implementation head `f15cf3d12226d4b20d7dc284390eeb4bf72fad9b` was independently
reviewed across all 22 changed files. All nine CI jobs and 75 steps passed with
no skips: [Milepost CI](https://github.com/Seckcey/8westit_webapp/actions/runs/41921404602),
[Windows](https://github.com/Seckcey/8westit_webapp/actions/runs/41921404403) and
[browser contracts](https://github.com/Seckcey/8westit_webapp/actions/runs/41921404317).
This qualification preceded the lead's version and documentation commit; the
final versioned source and its main qualification are recorded above.

The actual SYSTEM lane passed 132 identity, storage and delivery checks. It tested
initial and retried claims creating one receipt, Start and executor, plus receipt
contention in another Windows process. The Windows agent harness passed 957
assertions. Canonical server suites passed cumulative totals of 330 alert SYSTEM,
325 terminal/customer, 450 desktop/Cua and 438 connection assertions. The focused
parser/lifecycle and real loopback modes passed 48 and 23 checks. These are
disposable CI/fixture results, not installed-device acceptance.

The server compatibility floor is already published and verified at
`3b022025a86dde3209e59e7f8be2282d72100789`: 493 runtime files, stock zero-drift and
HTTPS health checks, allocation hard-disabled, rollback archive readback and
preserved controls/history. Publication proof SHA-256 is
`79cb8ca300895d0062827542e72d6ee09bd462ecea45264c96e4133c4c9d1546`.
After any delivery-v1 record exists, actual server source rollback must remain at
this floor or a later compatible source. Configuration OFF alone is not rollback.

## Internal activation and routing correction

The protocol selector was activated for tenant 1 / agent 4 only at
**2026-11-05 02:14:29 UTC**, after live ownership, readiness, source and idle checks.
The protected configuration inverse remains available; every other evaluated
setting, the installer catalogue and all six trusted certificates were preserved.
Activation proof SHA-256 is
`8ed2c16c3bcad9f3c349ec79de06aab52e6106e821f9ee37d1b3dd73999d0b86`.
This narrow activation is not fleet rollout.

The first freeform check, session **36** / probe **61**, exposed a source routing
gap: native selection required an alert workflow, so **Ask Westy about this
computer** used the older command gate. At 02:33:26 UTC it remained pending with
no job, native action or execution receipt. Browser confirmation handling also
prevented the normal Abort action from saving. Those facts are not an execution
failure or a successful diagnostic result.

[PR #783](https://github.com/Seckcey/8westit_webapp/pull/783) merged the correction:
new supported staff sessions use native review whether or not they have a ticket,
and the explicit Approve and run and Abort buttons use their existing handlers
without a second browser dialog. Current actor, device, policy and ticket ownership
when present are still rechecked. Pending legacy proposals retain their original
bytes, review and decision; publication does not convert or execute them.
The new regression failed against unchanged source, then the synthetic SYSTEM
suite passed 349 assertions, including ordinary maintenance, Ask, explicit Deny,
Stop and changed authority. These fixture results are not device acceptance.

Its merge commit is `d8cfdf31344ad852ed9db8ee0733ff0b086f4413`; final main CI
passed six jobs and 41 steps. The separate publication was held before invoking
the publisher when Frankie requested one consolidated workflow. The running
source remained `8cd4c4358ca5d81e2d9329004e6f0258ab77dcc3` at November 5,
03:42 UTC. The routing correction is included in the consolidated release;
it is not reported as independently deployed.

## Consolidated workflow preparation

The existing driver now owns the source path for Windows/driver update
assessment and installation, fresh symptom checks, adaptive diagnosis and repair,
ticket evidence, staff recommendations and useful case recall. It reuses the
existing probe, job, native action, receipt and workflow records. Version 3
review metadata binds the stage, bounded timeout, preceding evidence and selected
update identities; old version 2 reviews remain readable and unchanged.

The new long-operation path requires Agent 1.26.9 or later and current SYSTEM
runtime availability. It reuses the native renewable lease protocol rather than
introducing another executor. The update scan receives a bounded scan interval;
installation receives up to one hour, with ordinary authenticated progress
renewing the same action after current authority is rechecked. No customer
pairing or new native build is required for that server change. The later
controlled case 37 demonstrated installed execution on the approved laptop,
including a renewed update operation and independent service recovery.

The intermediate source fixture passed 365 queue/native MySQL assertions,
including long staff execution and useful same-customer recall. These checks
precede final integration and are not qualification of the complete release.
The [workflow guide](WESTY_MSP_WORKFLOW.md#one-update-first-investigation)
describes the intended operator behavior and its actual evidence boundaries.

A November 5, 03:45 UTC read of existing production records found 18 Windows
workstations. Four of ten Windows 11 devices met the stated native version floor;
six still ran Agent 1.25.2. Four of eight Windows 10 devices met that floor.
Version alone is not final eligibility: fresh runtime presence, current authority
and retained work still matter. These observations sent no endpoint command.
The six older Windows 11 devices have an agent-upgrade dependency. The normal
published 1.26.24 package provides an embedded bridge for clients below 1.26.19;
only newer clients receive modular media. No fleet installation is inferred
from preparing this dependency list.

The portal's pre-dispatch rollback remains separate from post-use compatibility.
Once version 3 probes or renewable staff actions exist, older server code cannot
be called a transparent continuation: it does not understand the new review
metadata and its staff renewal path expects a customer session. Retain compatible
source for outstanding work and inspect actual state before recovery. Preserve
original results and unknown outcomes; disabling intake or changing source is
not proof that an endpoint action never ran.

## Verified publication and single-case acceptance

The consolidated portal release was published once through the unchanged stock
publisher at `4ea0b77074edfda3deb173eb2ecb3f93089d325a`, November 5, 2026,
06:29:27 UTC. PRs #783–#786 are included. The final PR and main checks each passed
six jobs and 41 steps; the earlier quiet-update candidate also passed its required
Windows/PowerShell checks. All 495 runtime hashes and the stock zero-drift check
passed. The publisher retained the eighteen replaced files (518,713 raw bytes)
in `20261105T062921Z-8cd4c4358ca5-to-4ea0b77074ed`. Only the approved old
source-only backup `20261103T184415Z-92119851dcff-to-156213cc9ea5` was retired;
the other nine and the protected November 4 database backup were verified intact.
Configuration, certificates, installers and schema were unchanged by this
publication. Original schedules and production locks were restored.

Assistant revision `5b6f01ae3d212f935cdfc39a67a042d34a40bf190f174f9d8b07296bbf7527ed`
was approved through the normal UI with OpenAI `gpt-6.1-sol` / medium unchanged.
Unused session 36 was aborted through the normal UI; probe 61 never acquired a job.

The sole live demonstration was tenant 1 / agent 4, 8WV-FRANKIE, session **37**,
original alert **3232**, linked Safeharbor ticket **3104**. It was explicitly
labeled as a controlled owner-laptop case. Setup job 11523 stopped Spooler only
after confirming zero print jobs and running dependents; Automatic startup was
preserved and no file was deleted. Actual monitoring then raised the service alert.

| Step | Job | Observed result (UTC, November 5) |
| --- | --- | --- |
| Assess | 11524 | Four applicable update identities; no pending restart |
| Install updates | 11525 | All four installed, exit 0 at 06:47:29; no restart required |
| Recheck updates | 11526 | Fresh scan found zero offered updates; no pending restart |
| Diagnose Spooler | 11527 | Stopped, Automatic, prerequisites running |
| Repair | 11528 | Started Spooler, exit 0 at 06:49:07; startup unchanged |
| Separate verification | 11529 | Running with a live service process and Automatic preserved at 06:49:23 |

All six jobs completed through native SYSTEM execution. The update installed
Defender intelligence KB2267602 version 1.463.134.0, BenQ GL2760, Microsoft
AudioProcessingObject 1.0.4.55794 and ASIX network 4.20.2.0. Each Windows Update
item reported success and HRESULT 0. Windows was not restarted.

The update step was **operator-approved**, not unattended: saved probe 63 review
classified the display/audio/network-driver changes as potentially disruptive
on the active laptop. The lead used **Approve and run** once under the owner's
existing update authorization. A queue-busy page refresh was a separate action.
The other five probes, including the Spooler start, were reviewed as ordinary
and ran automatically. The shared driver supports automatic dispatch when the
current independent review and staff policy allow it; this case does not prove
an update-first sequence without operator involvement when a driver change is
judged disruptive. Intake activation leaves that review policy intact.

Normal monitoring resolved the original alert at **06:52:25 UTC**. Safeharbor
accepted `resolved` version **8** at **06:52:56 UTC**, with no pending handoff or
retry. The signed-in ticket displayed **Resolved / Recovery verified**. The
2,079-byte report and one useful saved follow-up survived a page reload. The
report and answer preserve the evidence available when they were generated;
the later monitoring/ticket outcome is recorded separately in workflow history.
No second live incident or device check was created to demonstrate recall.
Focused synthetic tests cover future same-customer matching and evidence limits.

The supported tenant-1 shared-driver rollout then resumed through the normal
**Resume alert investigation** control. At 06:56:54 UTC the saved intake was
revision **9633**, `stopped=false`; capability revision zero was unchanged.
All legacy event fixes, weekly schedule 6 and fleet updates remained off. Josh's
device-23 cleanup Stop remained revision 1; original stopped queues and uncertain
command history were retained. This activation does not replay prior cases.

The 06:52:07 UTC inventory read found eighteen Windows workstations: eight met
the native version floor and four had fresh SYSTEM presence. Ten need native
agent upgrades, including six Windows 11 devices on Agent 1.25.2. Current
authority, supported alerts, runtime presence and explicit Stop determine actual
eligibility. No broader installation, client-PC test or universal coverage claim
is included. This case proves service recovery, not end-to-end printing or
USER-context Companion/Cua control. Billing remained waiting for approved time;
no financial action was performed.

An existing-record read at **07:40:05 UTC** confirmed the same eight compatible
workstations, with fresh SYSTEM presence on agents 2, 4, 23 and 26. The other
four compatible devices were offline; ten workstations still had older agents.
Agent 23 retained its cleanup-specific Stop. Neither that Stop nor the shared
intake control stops Windows or normal monitoring. Current supported alert,
sponsor, account/device authority, runtime presence, idle state and applicable
Stop determine whether any particular new case can actually run. Only agent 4
has demonstrated the complete updated path; these counts are not proof of
successful client dispatch.

The `endpoint_terminal_delivery` selection of tenant 1 / agent 4 controls only
new **delivery-v1** claim allocation. It does not restrict the shared native
SYSTEM workflow to that laptop. The server retains the existing native
`terminal_poll` claim path for compatible peers. New peers use that path only
after an explicit non-dispatch capability response says delivery-v1 is
unsupported; they never fall back after an uncertain dispatch. Long-operation
lease renewal does not depend on that selector. The shared update-first planner
still requires Windows, Agent 1.26.9 or later and current authority/presence.
This native compatibility route is distinct from generic classic script delivery.
No broader selector change, client test or native installation was performed.

The private release-lead evidence packet is `westy-one-case37-acceptance.json`,
SHA-256 `ce8c88b2fcb5ba13f4b142c53e144aabdc67ff1e8fd6b9539bdd4fc0bb5da455`.
Publication verification is `westy-consolidated-v2-publication-verified.json`,
SHA-256 `6e035690267e385ca946e6d6f94ceb510f44f46ca852c006e15506a69121f1d6`.
The rollout readback is `westy-consolidated-v2-after-supported-intake.json`,
SHA-256 `869c1c0a0ab8be6d089d1d8f4d939dc0c9bcd83473f1b960799f3b86ebd40bf1`.
Retained per-step approval reasons are in `westy-case37-review-routing.json`,
SHA-256 `736688b0d6082781e27daa2d54d1fa506ed2bfe17ac5c8a2f36d09290d8e40ab`.
The fresh coverage packet is
`westy-runtime-coverage-v2-review-context-coverage-before.json`, SHA-256
`531d1c58489e577ad438d2304b9afff6e8310a119cbb6d0dfef6d9d9c3c0ae81`.
These contain no new endpoint action; they retain the existing evidence.

## Update authorization context correction

[PR #787](https://github.com/Seckcey/8westit_webapp/pull/787), source head
`06d840ebc6301aaafe67f0c482bc17be7c0dbaec`, addresses the repeat-approval gap
found in case 37. The trusted linked-alert scope had omitted the owner's
Windows/driver update-first authorization. The independent reviewer therefore
treated possible display/audio/network interruption as missing authorization.
The corrected scope names the authorized maintenance and its limits, and the
validated server stage is included in the review input and its hash. The shared
reviewer prompt and its ordinary/approval/refuse decisions are unchanged.

Only three production PHP files change: `ai.php`, `endpoint_terminal_alert.php`
and `endpoint_terminal_policy.php`. Generated Windows scripts, native packages,
protocols, schema and configuration are unchanged. Standalone staff exclusions,
explicit Stop/Deny, current account/device authority, actual Windows requirements
and concrete effects outside the task remain effective. The new trusted scope
is part of the Assistant fingerprint; old approval material becomes stale and
must receive the normal current-revision review after publication.

The real regression failed against unchanged `4ea0b770`. The corrected isolated
Coastline run passed 506 SYSTEM, 325 terminal, 450 desktop/Cua, 438 connection and
300 policy/fairness/Stop checks, with 20 local material and 50 policy assertions.
Those tests use synthetic provider/endpoint results to prove context, binding
and actual routing for ordinary, approval, refused and unavailable reviews.
They do not claim another live-model or endpoint acceptance test. Case 37 stays
the sole runtime proof; its real operator-approved update history is unchanged.
No second case or installed-update replay is part of this correction.

The source proof is `westy-update-review-source-06d840eb.json`, SHA-256
`402be9e15db9d5f37f750a688f5dce4bbf3a77c7629169ba4ce343990a478b06`.
The reviewed material ingredients are `material-ingredients-v7.json`, SHA-256
`734ce0f10526d9d72e7c34ff318b69e9f0fa97845d01c8e831df8c24cf4b5bfb`.
The combined PR head `a4eacad3a752cebae24430a0722434dfdb9aa21b` passed all six
jobs and 41 steps. Normal merge produced
`5786da26ffc4e82966875bbaadb388904cdd95da`; its six main jobs and 41 steps also
passed. One unchanged-stock publication ran **07:56:31–07:56:38 UTC on November
5**, followed by independent verification of all 495 runtime hashes, zero drift
and HTTPS health. The three prior PHP files, totaling 81,844 raw bytes, are in
`20261105T075632Z-4ea0b77074ed-to-5786da26ffc4`. Keep-ten retention retired only
the inspected source-only `20261104T005059Z-156213cc9ea5-to-1225cf9aed7a`
archive (296,960 bytes) and metadata (708 bytes). The other nine backup directory
identities, 456 non-retention entries and protected November 4 database backup
were unchanged. No database migration, configuration, certificate or installer
change occurred. The stock cron/timer pause and service restart completed and
their original state was restored.

Normal signed-in UI review recorded **Assistant decision 69 at 07:57:50 UTC**,
fingerprint `53790a14c8bd1bae8c9555883c2aa207f72bc94a371ebbe2ff528ef9e30f866b`,
OpenAI `gpt-6.1-sol` / medium. Readback confirmed Approved with the prior history
preserved. Supported intake remained enabled; legacy event fixes, weekly schedule
6 and fleet updates stayed off, and agent 23's cleanup Stop remained revision 1.
No endpoint action, second case or installed-update replay accompanied this
correction. The publication proof is `westy-review-context-publication-verified.json`,
SHA-256 `5c19389621395adc11ccb8435db82ff80d74ae19a2a2b8a9c4b43c34aa8fbdc2`.
The saved-review closeout is `westy-review-context-release-complete.json`, SHA-256
`2aede1f5766e0742810660b61431fd2cbebe3a6c76bf132323dd12a9fb93c283`.

## Retained repair and hardware outcomes

Frankie's November 5 clarification requires later troubleshooting to use the
evidence and outcome of each repair or upgrade suggestion. Learning here is
retrieval from retained case history; it does not retrain model weights. A later
eligible investigation receives bounded prior-case knowledge through the existing
reasoning path, after tenant, customer and current device ownership are checked.
Reading that knowledge creates no diagnostic session, endpoint job or email.

[PR #789](https://github.com/Seckcey/8westit_webapp/pull/789) adds native assessment
suggestions and immutable hardware recommendation revisions to the existing
repair history. Each hardware record carries its measured constraint, saved
options, source execution, ticket acceptance, notice observations and unresolved
follow-up. A recommendation does not become an installed upgrade, and command
success does not become verified symptom recovery. Historical failure and
uncertainty remain available. Focused qualification covers later reasoning-input
retrieval, immutable history, wrong-tenant/replaced-device cases, no-job reads
and conflicting receipt combinations.

[PR #790](https://github.com/Seckcey/8westit_webapp/pull/790) adds the opt-in signed
`hardware_staff_status` read. Safeharbor's original version 3 device notice stays
unchanged. An accepted, validated `no_device_contact` finding can obtain a
separate staff receipt through the existing five-row hardware tick. The cache
uses `current_status_json.staff_status`, with a check time, check state and the
last verified observation. It adds no Milepost schema or outbound email path.
Its focused qualification exercises SQLite, MySQL and the frozen Safeharbor wire
examples, including the immutable original-notice binding.

The staff receipt identifies the original notice, recommendation, recorded staff
user, queue row and attempt. It carries no recipient address or message body.
Queued and retryable failed attempts are checked after 30 seconds; no staff
record yet is checked after five minutes; unsupported or unavailable reads are
checked after 15 minutes. Settled terminal evidence needs no further scheduled
read. A failed current check keeps the earlier observation as history and makes
the current result unknown. Impossible or mismatched receipt combinations also
remain unknown in later reasoning.

Safeharbor owns staff selection and sending through its normal outbound cron.
For a genuine hardware case without a linked device contact, it selects the
current assigned active tenant owner/admin/technician with a recorded address,
or the sole eligible tenant owner. Missing or ambiguous recipients produce a
distinct no-recipient result. The recipient is frozen for the notification;
changed authority or address suppresses it. Known failed transport attempts may
retry on the same queue and recipient, up to five attempts. Accepted or uncertain
attempts are retained without blind resending. The original `no_device_contact`
notice is preserved even when a separate staff email succeeds. Provider
acceptance means submission to the email provider, not inbox delivery or a
completed hardware upgrade.

The combined Milepost source merged as
`1ec0d75d9e4ea800c0150a98c8def5c6c8116f5d`, after the consumer merge
`a160d74ca464a39abf5220258a9a22f2a24a726c`. All six main jobs and 41 steps passed:
[Milepost CI](https://github.com/Seckcey/8westit_webapp/actions/runs/42003165425)
and [browser contracts](https://github.com/Seckcey/8westit_webapp/actions/runs/42003165407).
Safeharbor's compatible receiver and sender correction were published first.
The unchanged stock publisher ran once on November 5, **09:47:55–09:48:02 UTC**.
All **495 runtime file hashes**, zero drift and service health passed readback.

Only `lib/westy_hardware.php` and `lib/westy_workflow_learning.php` changed in
the runtime. Their two prior files, **60,713 bytes**, remain in
`deploy-state/backups/20261105T094759Z-5786da26ffc4-to-1ec0d75d9e4e`.
Stock retention removed only the reviewed source-only backup
`20261104T025642Z-1225cf9aed7a-to-0665f75af42f`; the other nine backup directories
and the protected November 4 database backup remain. There was no Milepost
migration, configuration, installer, certificate or endpoint change. Current
Assistant material and its saved approval stayed unchanged. Supported intake
stayed enabled; legacy fixes, weekly maintenance and fleet updates stayed off,
and the original cleanup Stop and execution history remained intact.
Publication proof: `westy-outcome-publication-verified.json`, SHA-256
`5fbef2ae6e14ccea41d3de08986842ccdc87aac710e0628ab8ecb595a5d6bcd3`.

At **09:49:18 UTC**, the live retained-knowledge projection returned both existing
cases in a read-only transaction:

- **Session 37 / ticket 3104:** `recovery_verified`, six completed commands,
  the saved Running/Automatic Spooler observation, and accepted monitoring
  recovery. The controlled-case label remains part of the symptom evidence.
- **Session 33 / ticket 3096:** `hardware_upgrade_required`, the original measured
  capacity constraint, useful upgrade options, successful source check, accepted
  ticket handoff and unresolved follow-up. The original notice still says
  `no_device_contact`. A separate staff observation, cached by the normal tick
  at **09:49:02 UTC**, records notice 1 / queue 34 / attempt 5 as
  `provider_accepted`, Graph HTTP 202. Earlier uncertain execution remains
  inconclusive; hardware installation and symptom recovery remain unverified.

The inspection made zero writes, provider calls, status refreshes, new sessions
or endpoint actions. Live existing-case retrieval and the qualified synthetic
later-reasoning-input tests are distinct evidence; no second live case was
created. Acceptance proof: `westy-outcome-learning-acceptance-verified.json`,
SHA-256 `fa5b49a8b12fc01ba8d8787d18f24c6cd6d22ec09a63e604f814a1d6e991bdbd`.
Source recovery preserves saved findings and staff observations; Safeharbor's
source inverse retains its new notice/attempt tables and held queue rows.

### Verified hardware-options email

The original storage case **3096** has a genuine capacity constraint and remains
open for the hardware decision and eventual recovery. The saved measurements
were a 479.3 GB C: drive with 32.2 GB free, 93.29% used, and about 39.7 GB needed
to reach the 85% threshold. The measured logical temporary-file size was only
288 MB, under 1% of that gap, and was not a promise of reclaimable space. This
hardware recommendation and release added no cleanup; prior uncertain execution
retains its original status. The saved options call for checking compatibility and
serviceability before selecting a larger SSD, preserving required data through
a verified backup/migration, and comparing replacement if upgrading is unsuitable.

Safeharbor published its staff fallback with migration 038 at
`072c9b19551f9405ae0b3c67513a57e575008a1c`. The first four normal attempts failed
definitively with Graph HTTP 404 because the old default mailbox was unavailable.
The narrowly scoped sender correction, PR #285, was published at
`789eaca0bf922c5aa26789a8b4bb47b053afbff7` on November 5, 09:39:55 UTC. It uses
the already configured Safeharbor support mailbox for this staff path and
preserves the default sender and legacy intake configuration.

The **fifth normal scheduled attempt** succeeded at **09:40:02 UTC**, with Graph
HTTP 202. Staff notice 1 and the original queue row 34 recorded
`provider_accepted` and `sent_at`; the earlier four failures remain unchanged.
Connected Outlook search independently found the message in Frankie's mailbox
at **09:40:04 UTC**, from `safeharbor@8westit.com`, with subject
`[#3096] Hardware upgrade options for staff review` and the matching recommendation
preview. The message was not marked read. No operator-assisted submission,
counter reset, replacement queue, guessed client contact or direct cron call
was used.

The original device notice 1 still records `no_device_contact`; its recommendation
339038 and no-contact message 339039 remain intact. The separate staff email does
not create a device-owner contact, change case ownership, install hardware or
close the original symptom. The recipient is Frankie's recorded active staff
account. This is one actual automated staff-mail outcome, not evidence that all
clients or mailbox configurations have been exercised.

Evidence: `hardware-staff-sender-outcome-20261105T094021Z.json`, SHA-256
`14d78aa2282f21dee62096fa060101f8a64ead0a1101b89e56997bb3767f0663`,
and `hardware-staff-outlook-receipt.json` in the Safeharbor release evidence.
The transport receipt proves provider acceptance; the separate Outlook metadata
and preview prove mailbox receipt, not that Frankie read the email.

## Selected-device updates and remaining offline installations

Six Windows 11 PCs still reported Agent 1.25.2 in the source-bound existing-record
snapshot at **07:58:05 UTC on November 5**. This is below the shared native
workflow floor of 1.26.9. All six had no update hold, selected target, active job,
active staff/native/desktop session or cleanup Stop. Agents 7 and 12 were online;
5, 6, 13 and 14 were offline. These are time-labeled portal records, not fresh
endpoint inspections or evidence of successful dispatch.

The existing direct release-completion and client-rollout authority was
reconciled against this bounded packet. Six normal update selections were then
saved once, with policy revision 1 on each device. At **08:33:55 UTC**:

| Client | Device | Recorded result |
| --- | --- | --- |
| RPM | 7 — RPM-STEPH | Agent 1.26.24 reported; fresh SYSTEM presence; selected target consumed |
| Soft Tissue | 12 — PTSERVER | Agent 1.26.24 reported; fresh SYSTEM presence; selected target consumed |
| RPM | 5 — RPM-001; 6 — RALLS-HOME | Offline; target 1.26.24 saved; installation pending |
| Soft Tissue | 13 — DESKTOP-MR73Q97 | Offline; target 1.26.24 saved; installation pending |
| Thornton Mortgage Inc | 14 — S16 | Offline; target 1.26.24 saved; installation pending |

The concrete decision packet is `westy-six-windows11-selected-agent-decision.json`,
SHA-256 `e7597c221ead0b938818b065efeefc1d6f8e3ea8dfbd07c34ca25fa3320bc333`.
It binds those six device identities, this qualified portal release, case 37 and
the normally signed Agent 1.26.24 / Companion 0.1.20 package. Because 1.25.2
predates modular prefetch 1.26.19, the existing resolver selects the full embedded
MSI: 127,635,456 bytes, SHA-256
`804319ea05ebd847b49e405c8d7e61016af40d0fb0c20f6affca496e6b8e7f3b`.

The normal path used each computer's
**Device details → Advanced device details → Update to latest (1.26.24)**.
The current administrator, device ownership, policy revision, holds and package
pin must be rechecked. A selected offline update remains pending until check-in;
an uncertain result is inspected, never blindly resubmitted. Monitoring software
briefly restarts. No Windows reboot, diagnostic test, cleanup, new pairing or
fleet-wide switch is included. Once a selected device has compatible SYSTEM
presence, the already enabled supported intake may process genuine eligible
alerts under current authority, independent review and Stop/Deny. Installation
alone does not prove a completed client case. Four older Windows 10 workstations,
the server and non-Windows devices are outside this six-device decision.

No hidden policy write or repeated uncertain selection was used. The normal
Chrome confirmation was accepted once per device; server readback verified each
saved revision and the two reported installations. The read verified all 495
runtime hashes at `5786da26ffc4e82966875bbaadb388904cdd95da` and the unchanged
configuration. A separate 08:38:06 UTC controls read confirmed supported intake
on, legacy fixes off, weekly schedule 6 off, fleet-wide updates false, Josh's
cleanup Stop at revision 1, and no active staff/native investigation.

Evidence: `westy-selected-agent-authority-reconciliation.json`, SHA-256
`377b05b12fb2f456e561cb4b16e8f37ab12a7edbcb114ff41ed00252fcc42260`;
`westy-six-selected-agent-updates-verified.json`, SHA-256
`c8ee8267343548b24411e9736c03ff444e72bef6f56c0e6dcf1156605a8eac82`;
and `westy-review-context-post-selected-controls.json`, SHA-256
`e31cbdcde638de1122909b311aef7945c1684068b2b6a80afbf80a85707d7f70`.
The installation evidence is normal portal telemetry, not a new endpoint
inspection or proof of a completed client repair. The four offline outcomes
remain pending.

## Historical evidence boundaries

The prior installed Agent 1.26.23 / Companion 0.1.19 checks do not attest to this
new candidate. Historical job 11518 remains stored expired, with its native action
cancelled after expiry. Its physical outcome and cause remain unproved; it must
not be reconstructed or replayed. The later successful classic read-only job 11519
is a separate evidence tier and does not prove native execution.

The required native execution, applicable repair, symptom-specific recovery and
accepted linked ticket evidence are established by session 37 above, not by the
older expired actions. Frankie authorized controlled
repair testing on 8WV-FRANKIE and a complete investigation, repair, verification
and case-learning loop. Controlled cases must be labeled; they cannot establish
recovery of an unrelated historical alert. Frankie explicitly reduced acceptance
to **one live case** on that laptop. Its useful findings must be saved and
retrievable; focused synthetic tests cover recall, with no second live incident
or reuse demonstration. Learning means retained case evidence, not model-weight
retraining. A confirmed hardware limit requires an upgrade and remains unresolved
until actual recovery; escalation alone does not satisfy the software-repair
proof. The already-authorized supported tenant-1 shared-driver rollout followed
the single successful repair/recovery/ticket result. Weekly maintenance remained
off in that acceptance window, and broader native agent installation was a
separate bounded dependency. The subsequent owner-authorized
[feature activation record](deployment/MILEPOST_FEATURE_ACTIVATION_20261105.md)
tracks the current weekly switch, fleet update, future terminal selection and
the two named device-control changes separately from this historical case.
