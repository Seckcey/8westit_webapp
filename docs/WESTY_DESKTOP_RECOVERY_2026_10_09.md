# Westy desktop read and connection recovery

**Current acceptance: 1.26.15 failed; 1.26.16 pending.** After installing private Full 1.26.15, Frankie
reported that the browser did nothing and Notepad opened without entering text.
The signed package and earlier source checks did not establish working desktop
or browser control. The exact new failures are recorded below.

Frankie's installed Full 1.26.14 failed browser and Notepad control. The exact
Notepad task activated at 22:59:57 UTC on October 9 and stopped with
connection_lost at 23:00:04, immediately after one native HTTP 503. No observation
request was recorded for that task. The response body and original server
exception were not retained, so this evidence does not identify the server's
503 cause.

The previous native poll/lease failure path permanently stopped an active task
on a temporary connection error. The correction retains that task during a
temporary read/presence failure, pauses input, and restores it only after a fresh
active lease matches the same task, epoch and connection revision. An older
in-flight lease, explicit Stop, expired or mismatched identity, or an uncertain
in-flight action does not restore or replay work.

Separately, a real isolated Windows UI Automation provider reproduced a read
that stayed blocked after its timeout and kept the shared read slot occupied.
Later reads returned observation_busy until that provider returned. This latent
source defect is not proven to have caused the historical browser or Notepad
attempts. The correction runs the UI Automation read in a disposable process
using the shipped Companion executable. The parent terminates only its exact
read child and waits for exit before releasing the slot. Screenshots, input and
task authority stay in the parent. The existing 2.5-second shared read budget
is unchanged, and a five-second child lifetime bounds an orphan if the parent
exits. Bounded UTF-8 pipes preserve Unicode; no user application is terminated.

Content-free local diagnostics use the signed-in user's
LocalAppData/8WestIT/Westy/companion.log. Before appending, a file larger than
256 KiB is truncated; there is no separate rollover file. Records
contain fixed operation/reason fields, validated task IDs, HTTP status and
exception type/HRESULT. They contain no URLs, commands, typed text, window
titles, screenshots, authentication material or exception messages/stacks.
Diagnostic failure does not stop a task. The file is created only when a
diagnostic event is recorded; ordinary successful or refused desktop receipts
do not necessarily create it. An absent file is not proof of a crash or outage.

## Frozen source and actual focused checks

Authored source: 7801d38bb0ac8a855fb2fae1bda2caaec42cf14f over
974dc3fbfa21f1e4b1c80a53d7d2e54744b98d37. Unchanged mechanical integration:
4d8f0c42 over the documentation-only 837733e7 main checkpoint. Thirteen native
runtime and focused-fixture files change. Follow-up source
2cbd014b0618e12c5a1449559784e61550c7d599 adds only the missing linked
CompanionDiagnostics source in Peer.Tests; unchanged integration is 970646e5.
The first hosted launch run found that fixture dependency, which is corrected
before normal merge. Fourteen native runtime and fixture files change in total;
no application backend, schema, provider, prompt, permission preference or
signing-policy edit is included in the native repair itself. The subsequent five-line
version source 93cfa3dd2703e2795b5bab219fa935c957373e26, integrated unchanged as
ad10e81e, prepares Agent 1.26.15, Companion 0.1.11 and Full 1.26.15.0. The frozen
installed-base runtime candidate is 93cfa3dd over d749cd03; unrelated current-main
employee-access and backlog changes are excluded from the corrective installer.
The separately reviewed closed signing-control source 7d363753551cfb3661c1613ddfcb7bb6cf48ddfc
is integrated unchanged as 93fd1820. It binds that exact native source and the
Safeharbor a357c917 cut, preserving existing admission checks and disabled
execution fields. The signing README records the separate packet checks.

Actual worker checks passed: both native and Windows fixture builds with zero
warnings/errors; 323 desktop contract assertions; 42 production takeover
assertions; production poll/lease HTTP 503 recovery with fresh-lease, stale-lease,
Stop, wrong-epoch and uncertain-action cases; and the isolated real UI Automation
provider timeout followed by a fresh read while the original provider remains
held. Unicode accents, Japanese, emoji and combining marks round-tripped. The
actual shipped WinExe reader entrypoint returned the expected refusal for its
own hidden nonforeground target. All seven exact read children exited, peak
concurrency was one, and no test/reader process remained in that worktree.
The dependency correction additionally passed clean peer, native and Windows
fixture builds; 101 peer-policy, 40 pairing-identity and 45 Windows launch
assertions, plus the affected contract/takeover and HTTP 503 cases. The full
synthetic named-service peer scenario remains a disposable hosted-runner CI gate.
The version bump exposed nine current-build fixtures still pinned to 1.26.14.
The worker's separate 84101620d49b84bbf5db71a2e4c3b689a0206915 corrects only 13
version literal/description lines, preserving historical capability minima and
all assertion structures. The actual nine affected files plus private workflow
contracts passed 122 checks against the exact integrated native/version source
and closed packet. The final hosted repository checks remain a merge gate.

These checks used owned hidden fixtures and recording senders. No OS input was
injected into user applications, no paid provider was called, and no laptop
acceptance, screenshot, backup or unknown-action replay occurred.

## Remaining release and acceptance work

Normal integration, private signing and delivery remain pending. A single
subsequent laptop browser request at 23:58:38.944 UTC reached
window inventory and Chrome selection. Its executed selection receipt recorded
post_observation_unavailable with the specific observation reason
controller_surface. The server completed the response and stopped the task at
23:59:22. Accessibility reported Select window / Working at 00:06:17.675, but a
visual comparison at 00:16:05.763 showed connected status, the composer and Send
arrow, with no active-control or Stop warning, while accessibility still reported
the old pending state. That stale accessibility view does not establish a stuck
Companion UI or leaked control. The actual browser receipt/recovery defect is
under the same repair assignment; this native slice does not claim to correct it.

The browser's historical provider request did not retain its offered
tool names, so browser failure attribution remains open. Safeharbor's separately
reviewed bounded tool-availability diagnostics and a real request are intended
to establish that fact. The existing laptop Codex chat has demonstrated its
own official browser interface and native window inventory; that capability
does not establish working Westy control.

The accepted recovery backup, held MP610/SH181 work and unknown job 4446 remain
unchanged. Ordinary authorized user work remains allowed by default. Explicit
Stop/Take control, account/device access and actual Windows elevation boundaries
remain in force. No all-clear or completed Codex parity is claimed.

The final closed 1.26.15 policy also exposed a historical backend-route fixture
that loaded the current allowlist. The worker's separate 0f78b67be8a75a0046baac2834668cbecc302f22
pins the 1.26.14 case to its genuine closed controller 5b66a331270d8b5b9dd61452080f94af15fdd0b9.
It changes one controller pin and two comment lines; both actual 1.26.13/1.26.14
source-proof cases pass, including controller, dirty-source, wrong-source and
policy-drift refusals. Current signing controls and application sources remain
unchanged. Safeharbor's separately reviewed a357c917 browser recovery was
installed on October 10 at approximately 00:49 UTC under the existing release
locks; the full deployed artifact is e527150e6cdb4ce032933a8a0e819d91671f26ec5d2d4dfec6dacff111ce4d29.
Scheduled reports were restored with their original settings and genuine
provider/recipient timestamps. Native signing, delivery and laptop acceptance
remain separate pending steps.

## Subsequent private signing and verification

The native repair normal-merged through PR672 at
4c356b8de04ecfb44df9dbd5f8a82b98633ebab7. The four-field private authorization
normal-merged through PR673 at 4aa21e36ddaaf58680e57fda0d8619068282f925.
Current-main CI38013247508 passed, including actual Windows 2025 runtime
concurrency, ConPTY input/exit/Stop and SYSTEM storage. The earlier main4c
readiness-deadline failure remains retained; an unchanged-runtime repeat passed
without changing assertions, deadlines or source. Its exact host cause is not
established.

Private signing run38014012325 succeeded for frozen native
93cfa3dd2703e2795b5bab219fa935c957373e26 and reviewed/deployed Safeharbor
a357c91748384750d15c40650805db2c5d6e22e3. The Full x64 MSI is 1.26.15.0;
Agent is 1.26.15 and Companion is 0.1.11, both carrying the frozen native source
commit. Its SHA-256 is
0a8c1f90017b31fa2fbfc613919d0d9b6dafe378cf712997e1eb76b93a231b41
and size is 116903936 bytes. Agent, Companion and MSI have valid timestamped
8 West Ventures, LLC signatures with matching native peer signer
B3567B019D5736855E5682C9184E4227979925A0.

The workflow independently verified source, signatures and all eleven extracted
MSI payload files. MAIN verified the downloaded artifact again using the trusted
read-only MSI model/payload helpers, matching source archives, pinned runtime and
RustDesk bytes, native source versions and actual signatures. Evidence is retained
under Documents/Codex/2026-10-09/westy-12615-main, including
downloaded-artifact-verification-38014012325.json. The private GitHub artifact
is retained for seven days; there is no fleet publication or automatic installation.

The execution authorization is returned to its original closed four-field values
after signing. The repository remains private. The accepted backup and existing
held/unknown work remain unchanged. Installation and real browser/Notepad/control
acceptance on 8WV-FRANKIE remain with Frankie; neither this signed artifact nor
the separately demonstrated Codex controls establishes working Westy parity.

## Owner's 1.26.15 failures, October 9 at 7:05-7:08 p.m. Pacific

Passive laptop evidence confirmed signed Agent 1.26.15 and Companion 0.1.11
files from 93cfa3dd, with both processes starting after installation. Their
hashes matched the delivered package. This is disk identity and process evidence,
not an independent measurement of the loaded image. No matching application-error
event appeared in the bounded read; the optional Companion diagnostic log was
absent and the ordinary-user connection could not read the protected Agent log.

The browser task 469d0321107a9c8add5dcf8c81d4c4c6 selected Chrome and received
controller_surface. The unavailable observation was consumed, and a stale
inventory was refreshed. The fallback launch then passed the bare application
name chrome and returned application_start_failed. There was no verified
navigation, heading, information-link click or destination.

The Notepad task 139244af97ccddeb3d5a12cee7c7adeb launched Notepad, selected its
window and completed an initial click. Complete available observations carried
timestamps approximately nine seconds older than their server completion times.
The requested typing was refused as observation_stale. A fresh read followed;
the later click 638322fa9974ac8695a2f87063302132 became unknown when a native_stop
arrived at 7:07:39 p.m. Pacific. Whether that stop was an owner action remains
unconfirmed. It is not evidence that the click executed, and it must not be
replayed. A subsequent open reported desktop_upgrade_required despite the
session's control_version 2; that message does not prove the installed binary
needed an upgrade.

The actual provider-boundary records offered all six desktop control tools
throughout both active tasks. Availability changed to inactive only after the
stop. Retained evidence is in westy-12615-main/owner-failed-*; Safeharbor turns
53 and 54 and session 9e5efc559ba6769a9238eef8fa328ac4 identify these attempts.
These are distinct from the historical 1.26.14 failures above. The same sole
Astra Max worker owns the demonstrated native clock and executable-resolution
corrections. The repository and signing window remain private and closed.

## Prepared 1.26.16 correction

Frozen native source 5ee83951ef8c7df21cecba0027513483c46d4246 is directly over
installed 93cfa3dd through the functional correction and version commits. It
prepares Agent 1.26.16, Companion 0.1.12 and Full 1.26.16.0. The incremental
12-path delta is entirely under agent/: three runtime files, four regression
fixture files and five version lines. The cumulative reviewed delta from d749
contains 22 paths. Milepost's deployed backend remains d749; Safeharbor remains
a357. No backend deployment is required for these two native fixes.

The parent observer retains its authenticated server-clock capture-start time
when accepting the disposable reader's result. The child has no pairing clock
sample. Its local wall clock must not replace that timestamp. The correction
includes elapsed reading time in the observation's age; it does not refresh an
old observation at completion or enlarge the existing 15-second freshness limit.

A bare application name can now resolve to the executable image of a matching
window in the current inventory. The native reader confirms the window's process,
same Windows session and application name. Explicit paths stay as requested;
unmatched or ambiguous names retain ordinary process lookup. The existing task
and input checks still apply immediately before a single direct launch. Arguments
are passed literally, without a command shell or a speculative launch retry.

Actual old-source runs failed both new regression cases. On the exact corrected
build, the real reader retained parent capture time with clock offsets of plus
and minus nine seconds and one day; retained observations still expired. The
production launch path started an owned hidden fixture outside PATH once and
preserved literal argument punctuation. Stale or mismatched inventory, repeated
claims and Stop did not launch it. Portable contracts passed 334 checks; all
seven owned isolation readers exited; explicit takeover and connection recovery
checks also passed. These are focused source checks, not laptop acceptance.

Closed-packet verification matched the clean source, five ancestry records,
22-path inventory and canonical archives. Policy checks passed 246 cases in
each of PowerShell 7 and Windows PowerShell 5.1; 122 affected repository checks
passed. Evidence is retained under westy-desktop-availability-01a122ef/private-12616.
Signing and delivery of this candidate remain pending. The unexplained later
native_stop and its unknown click remain recorded separately and unchanged.

The first hosted run of the newly added clock regression (38018276370,
job 114113361393) failed because the ordinary-user reader was invoked by the
hosted administrator. It returned observation_unavailable with the parent's
refusal timestamp; this did not establish that the child clock test ran. Existing
ordinary-user and elevated-token behavior is intentional. The same source worker
corrected only CI placement into the existing Users-only client harness,
preserving the actual reader and launch assertions. Both unchanged cases passed
locally on the frozen build. This failed hosted run is retained; a corrected
hosted pass remains required before integration.

MAIN's new backend review at 2026-10-10T02:55:36Z records the new native source
separately from unchanged deployed backends. All 30 current runtime file pins
match. Fresh read-only observations confirm the original material decision 62,
current identity-service configuration, actor binding, schema state and actual
cleanup health. The real prior provider probes keep their original 00:53:10Z and
01:04:53Z timestamps; no new paid provider request or relabeled old attestation
is claimed. A fresh root plan-only schema read returns T1, four rows and the
unchanged content digest. Evidence is private under westy-12616-main. This review
does not establish a working installed 1.26.16 browser or Notepad request.

## Verified private 1.26.16 package and delegated laptop work

The corrected ordinary-user hosted run 38019015809, job 114115644360,
passed the actual reader-clock and executable-resolution regressions, service
peer checks and MSI wiring. PR675 merged as 1afceeb8; its temporary signing
authorization PR676 merged as 24d59ba3. Current-main CI38019980494 and mobile
38019980479 both passed. The earlier elevated-reader CI failure remains in the
evidence; it was corrected by moving the tests into the existing ordinary-user
harness, without changing the frozen native candidate.

Private signing run38020711720 succeeded on trusted main
24d59ba340fb100250ca9a13aea012c2c1560241 and native
5ee83951ef8c7df21cecba0027513483c46d4246. The Full x64 MSI is 1.26.16.0,
116,903,936 bytes, SHA-256
`b197a27c3413667ddbbdf052e65a01f1d5c57214dbd7d39eccb97e565e6d1df3`.
Agent 1.26.16 and Companion 0.1.12 carry that exact source commit. All three
have valid timestamped 8 West Ventures, LLC signatures, with matching native
peer signer `B3567B019D5736855E5682C9184E4227979925A0`.

MAIN independently verified the downloaded source archives, native versions,
signatures and all eleven extracted MSI payload files. Its retained record is
westy-12616-main/downloaded-artifact-verification-38020711720.json, SHA-256
`bb3272e8a518ac580604d7a12f92dd31eda1ad9876030372f881d65d3b3dbf72`.
The private artifact is not a fleet release. The accompanying policy change
closes only the four temporary signing fields and preserves the reviewed pins.

Frankie subsequently delegated unattended laptop installation and focused live
testing to MAIN, including use of the existing Milepost agent. This supersedes
the earlier owner-only testing allocation for this repair. The accepted backup
remains sufficient. MAIN uses the existing laptop operational session and the
same sole Astra Max source worker. Installation and successful browser/Notepad
tasks through Westy are still pending at this checkpoint; direct Codex control
does not establish Westy acceptance. Unknown prior actions remain unreplayed.

## Installed 1.26.16 and live observations, October 9 evening

Frankie installed the signed Full 1.26.16 package at 9:10:07 p.m. Pacific
(2026-10-10T04:10:07Z). Windows Installer reports success. The installed Agent
1.26.16 and Companion 0.1.12 hashes and valid signatures match the verified
private artifact; the service is running and Milepost receives the 1.26.16
heartbeat. The operational session detected Frankie's installer and did not
launch a second installation. The prepared service-side installation command
was never queued or executed and must not be submitted now.

Frankie reports that Notepad succeeded on one of two attempts and that Chrome
reached https://www.iana.org/help/example-domains. These are meaningful owner
observations, not a claim of repeatable acceptance. Native receipts include
`text_mismatch` and executed actions whose following observation was unavailable.
The existing laptop operator is assigned focused tests through Westy, using
passive observation during active tasks. Direct Codex input must not complete or
correct the tested work. Frankie has delegated laptop control while away and
authorized email only when a concrete hands-on step is needed.

Two additional Astra Max workers have separately scoped native launch-freshness
and Safeharbor refusal/cleanup repairs. Those candidates are independent of the
installed package and are not yet deployed. Other development remains on hold.

## Manual admin command recovery candidate

The supported admin console POST at 2026-10-10T03:48:26Z failed with
`DesktopRefused: execution_unresolved` before inserting a job. The failure came
from missing authenticated admin context in the manual dispatch path; it was
not an executed installer failure. The correction supplies and rechecks the
actual admin identity, honors the existing Allow/Deny preference, preserves
active-command conflicts, and reports typed admission failures in the UI.
Earlier unknown history, including job 4446, is not changed or replayed.

The normal source is `865c240a7504d7d07c24e5eab4b1eda8b89cbdfa` on base
`ba956785ba48b1be80b04bb5ee78ed9c98d57c5e`. The deployable candidate is the
separate single-parent commit `f7522b44a2d4380238400b6f8cff63af64a6c168`,
based on actual live `d749cd03674e7a13982296f28c5155f323fd67e4`. It changes
only these five production files: `endpoint_execution_preferences.php`,
`jobs.php`, `manual_admin_commands.php`, `repair_execution.php`, and
`public/agent.php`. The first four are under `portal/lib`; the public page is
under `portal`. The sixteen unrelated, undeployed customer-access/schema paths
on main are excluded. No native, signing-policy or schema change is included.

Both candidates passed 170 real MySQL checks, including 28 new manual-admin
cases. Restoring the old production blobs reproduced the reported failure.
PHP lint and focused Node checks passed. The optional broader terminal fixture
did not reach assertions because the Coastline Docker daemon rejected its
required `noswap` tmpfs option; that limitation is retained. Normal hosted CI
remains a separate integration gate. Test containers and the task's test volume
were removed after their logs were retained.

The new `deploy-manual-admin-backend.yml` controller accepts only the fixed
forward or inverse source pair, defaults to a read-only receiver audit, and
retains current-main push-CI, production-environment, confirmation, serialized
release and restricted-receiver checks. Publish the frozen candidate as well as
the normal integration branch. After normal merge and green current-main CI,
run the audit with that exact main SHA, inspect the receiver's result, then
deploy in an owned quiet window. The artifact verifier checks the complete
five-file source scope, payload inventory and pinned manifests; local forward
and inverse archives passed and eight deliberate tampering cases were refused.
The old backend controller and private signing policy remain unchanged.

Rollback uses the fixed inverse to d749 and requires no queued or running new
manual-admin commands: old d749 does not understand the new claim-time admin
authorization. Use supported cancellation for any such new commands and confirm
they have stopped; never clear historical unknown work to manufacture a quiet
window. Source integration, receiver audit/deployment and a successful live
admin command are separate outcomes. None is claimed completed by this prepared
candidate record. The accepted laptop backup remains sufficient.

## Current native browser and pointer correction

The private 1.26.18 patch combines browser source `3e304015` and pointer source
`76aa940d`. A complete ordinary browser document now takes priority over
unfocused browser fields that contain controller URLs. The original source
failed that regression; the correction passed 373 contract assertions. The
private 1.26.17 receipts did not retain the selected window's metadata, so this
source defect is not proof of the exact historical laptop cause.

A single earlier local Windows diagnostic showed that the upper 32 bits of
the mouse input marker were discarded. Private 1.26.17 could consequently send
a click without recognizing its confirmation. The correction uses identities
that fit in the preserved 32 bits and closes failed batches before logging.
The completed 41 confirmation and 64 boundary assertions preserve truthful
partial/unknown results, Stop, Take control, and no automatic replay. Those
checks preceded the owner's instruction to add no further checks or tooling.

Existing `companion.log` failure records now include fixed pointer labels,
validated task/action IDs and numeric delivery counters, within its existing
256-KiB convention. The separate `browser-address.log` records fixed metadata
classifications and numeric target identifiers, truncating above 64 KiB before
the next append. Neither records typed text, URLs, page contents or exception
messages. The two workers' source builds succeeded with no warnings or errors.

MAIN is completing only this private patch through the existing release
process. Extra diagnostics and manual test rounds are stopped. After this
release is ready for Frankie to test, work pauses until he responds. Source
checks do not establish installed browser or Notepad acceptance; the actual
release and download evidence belongs in `WESTY_PRIVATE_1_26_18.md`. Frankie
will download the private GitHub package and handle installation and testing;
MAIN will not deliver, stage or install this patch on the laptop.

