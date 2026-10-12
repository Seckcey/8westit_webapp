# Windows companion launch and acceptance

The companion launch correction has a verified private Full 1.26.7 artifact,
which the owner installed on 8WV-FRANKIE. Subsequent owner testing found connection,
control and presentation failures. The proposed **1.26.8 / companion 0.1.4**
correction is documented in [acceptance findings and repair candidate](WESTY_ACCEPTANCE_FAILURES.md).
It has no signed artifact or corrected laptop acceptance yet. The 8 West IT 365
coordinator owns integration/release; installation and later live acceptance
remain owner-owned.

## October 7 ordinary-session repair: private 1.26.7

The installed private Full 1.26.6 on 8WV-FRANKIE had the verified signed agent and
companion and a correct `--show` Start shortcut, but no window appeared. A bounded
ordinary-user .NET Framework diagnostic reproduced a valid native logon SID,
zero managed logon-SID groups, and `DesktopObserver.IsOrdinaryProcess` returning
false without an exception. The guard ran before window creation. The earlier
pairing correction had fixed this managed-group limitation in the broker, while
the companion's startup and window-eligibility guard still used that lookup.

The companion now links the existing `DesktopPairingIdentity` source and uses its
strict `TokenLogonSid` query for both process identities. It retains query-only
process/token access and requires matching user, logon and Windows session, with
neither token elevated or SYSTEM. Missing, inaccessible or malformed identity
fails closed. Startup separately continues to reject session zero and
noninteractive execution; accepting a token predicate in a CI service session
does not permit the UI there. Manual identity refusals display fixed support
guidance; background starts remain quiet. No raw identity or exception details
are shown, and no ACL, elevation, impersonation or authentication bypass is added.

The patch declares agent **1.26.7**, MSI **1.26.7.0**, and companion **0.1.3**
(file version **0.1.3.0**). ProductVersion retains the exact source commit suffix.
The broker's existing wire `companion_version` remains **0.1.1**; it is independent
of the assembly version and still accepted by the existing backend. No backend
code or permission change is needed for this launch repair.

The existing disposable Windows peer fixture invokes the actual compiled
companion's static predicate, without running its entry point or constructing
any application UI. Under a real standard-user token it reproduces the missing
managed SID, requires the native identity and a successful guard result, and
checks an inherited-logon child, a separate logon for the same user, an elevated
other-user process, invalid PIDs and mismatched identity/session tuples. The
elevated runner is rejected too. Existing real-token and malformed native-record
tests continue to cover the linked native parser. The distinct-logon check uses
`LogonUser` and bounded impersonation of the existing synthetic CI account under
Windows PowerShell 5.1; it verifies both native SIDs and restores the caller.
Separate credential process launches can share a desktop logon SID and are not
used as evidence of different logons. These are regression checks,
not installed UI, provider or customer acceptance.

The functional source is frozen at `8b3799ff1a46871908ca4876652a34253209bd08`.
A separate main-controlled admission updates the complete source inventory,
independent trusted constants, archives and candidate versions for that exact
head. The functional source does not admit itself. The reviewed admission produced
private signed run [37681533788](https://github.com/Seckcey/8westit_webapp/actions/runs/37681533788).
The coordinator independently verified the downloaded MSI, native versions and
signatures, both source archives and all eleven embedded payload files. The
four-field signing authorization is returned to its closed state. See
[private admission and artifact evidence](WESTY_PRIVATE_GENERAL_ACCEPTANCE.md)
for exact identities and the separate CI/staging status. The owner's later
screenshots demonstrate the 1.26.7 chat opened; they also record the subsequent
failures linked above. They do not establish complete live acceptance.
Historical release evidence below remains tied to its original versions.

## User behavior

The MSI adds **Milepost - Westy** to the Windows Start menu. It opens the chat
window as the ordinary signed-in user, without restarting the service or logging
out. Opening it again reveals the same window and conversation. The tray's
**Open Westy** does the same. Close hides the window; **Exit companion** exits it.
At Windows logon, the existing `8WestWesty` Run entry uses `--background` so the
tray appears without opening a window. The manual shortcut uses `--show`.

In the reviewed 1.26.14 candidate, each manual, `--show` or enabled
`--background` launch makes one ordinary connection through the existing agent
broker. An existing authenticated portal session can bind silently; otherwise
sign-in waits in the Westy window. A failed attempt exposes Reconnect. Startup
does not start a computer task or retry a previous action. Hidden startup creates
the real window's handles before initializing WebView2, without showing or
activating the window. These are source behaviors; installed startup acceptance
remains with the owner.

The native welcome, connection status and reconnect button remain usable before
the chat loads. Revoked/expired pairings and failed WebView navigation expose
Reconnect. Reconnection waits for preceding native polls/leases to settle and
does not retry an action, renew consent or resume a previous task. Both the
native chat and existing control bar provide Stop. Previously dispatched
privileged jobs still need their existing outcome checks; Stop does not undo them.

No installer custom action launches the companion. SYSTEM, session 0 and elevated
processes remain refused. The activation event is private to the current Windows
user/session and carries only a show-window signal, never commands, URLs, tokens
or approvals. Native artwork reuses the existing Westy avatar.

## Existing integration

### Automatic close for installer maintenance

The incoming MSI requests normal Companion exit before product removal or replacement. New
Companion instances expose a PID/creation-bound shutdown event to their exact Windows user and
SYSTEM. The existing launch timer consumes that request before a show request and calls the same
`ExitThread` path as **Exit companion**. Cleanup still stops control, ends/disposes its owned Cua
session, cancels transport work and disposes its windows; persistent profile and task receipts remain.

An already-loaded legacy version has no new event. The installer uses a helper with that process's
exact ordinary-user primary token to invoke its existing tray Exit through supported UI Automation.
The helper verifies notification identity and the resulting menu's owning PID, including hidden icons,
and restores only an overflow container it opened. It sends no keyboard sequence, cursor move or
arbitrary click and injects no application code. An unavailable or unsupported notification UI produces
a bounded update failure before product changes. The installer never force-kills or relaunches Companion
as SYSTEM. Reopen with the existing Start shortcut or next logon after maintenance or rollback.

The source correction adds an earlier graceful entry before Windows Installer costing. It uses the
actual already-admitted caller and retains the old transactional SYSTEM rescan. Ordinary callers must
match all six token fields before event or tray delivery; SYSTEM or actual elevated administrators
can use the retained exact target token only when Windows grants image/process access. The same-session
admin fallback specifies `winsta0\default`, uses no profile/credential/session change, and occurs only
after a definite creation failure. A created but uncertain child never gets another launch.

The pre-cost helper uses MSI's already-extracted image under a read-only hash-bound lease and a
shared absolute monotonic deadline. That lease lasts only while its process/handle lives. An unknown
child is reported with its exact process/image; the helper does not claim durable ownership of MSI's
image or control its later cleanup. No task registration or persistent image stage is added. Compiled
order and owned fixtures do not prove all actual MSI caller contexts or laptop replacement.

The future event and owned legacy-menu fixtures have separate evidence from published 0.1.16.
Hosted CI compiles/inspects the new maintenance fixture; actual SYSTEM delivery and installed
legacy-to-new acceptance remain **Not performed / Not tested** for Frankie's post-release acceptance.
Source fixtures do not establish installed acceptance; existing signing/publication gates remain unchanged.

The native title and inventory report use the loaded assembly version. Installed file metadata is
reported separately; an updater launch or MSI exit code never substitutes for a running-version
report. Windows self-update receipts distinguish completed, restart-required, failed and unknown
MSI outcomes while retaining the actual prior attempt identity. A laptop showing the old version
after publication still needs installation/process evidence; do not assume a stale label.

The signed companion still pairs through `DesktopPairingBroker`, which verifies
its path, publisher, Windows SID/logon and session. Agent bearer tokens and AI
keys never enter the UI. WebView host objects/messages remain disabled.

The ordinary-user connection fix, native logon SID correction, safe failure
diagnostics, SCM/pipe identity checks, threat model,
disposable Windows tests and separate endpoint gate are documented in
[service peer verification](WESTY_SERVICE_PEER_TRUST.md).

Safeharbor `/portal/desktop.php` retains genuine browser sign-in, the one-use
handoff and the existing server-side tenant AI/streaming/Stop/tool flow. Portal
questions retain portal replies; companion questions retain companion replies.
Diagnostic scopes, exact repair approval, category policies and central audit
association are unchanged. See the [desktop contract](WESTY_DESKTOP_CONTRACT_V1.md)
and [integration map](WESTY_INTEGRATION_2026-10-04.md). The combined base already
contains that provider integration; PR #588 and all tenant-AI files are untouched.

## Evidence correction

The actual signed 1.26 MSI from run `37354644683`, artifact `11363589131`, is
24,940,544 bytes, SHA-256
`dd0626525adc1d504bbb8c57209018d0554e6914ef9524d4e9c5e2f345210924`.
Candidate source is `a0b53d50bee6450daa2bfcff7fd6652f7114b202`; workflow source is
`2cbbb2d41447f50cc3253b551e910cbd8dc31d8d`.

Read-only MSI database inspection verified WestyDesktop.exe, its config and all
three WebView2 DLLs. All five unconditional components belong to MainFeature at
level 1 and resolve under ProgramFiles64Folder/8 West IT/Agent/Westy. The package
also contains the HKLM Run entry. No authored INSTALLLEVEL/ADDLOCAL/REMOVE
override or component condition explains omitting only Westy. The old package
has no Start menu shortcut.

These are package facts, not laptop acceptance. The conflicting recent file and
registry probes ran locally on Frankie_DESKTOP, so they cannot establish what is
installed on 8WV-FRANKIE. A reported 1.26 agent heartbeat likewise does not prove
that Westy has launched or passed sign-in/consent. Do not rerun an installer based
on either inference.

## Checks

The dedicated `Windows companion launch` CI uses a disposable Windows runner.
It has no signing, MSI installation, customer credentials or deployment:

```powershell
dotnet build agent/WestyDesktop/WestyDesktop.csproj -c Release
dotnet run --project agent/WestyDesktop.Tests/WestyDesktop.Tests.csproj -c Release
dotnet build agent/WestyDesktop.Windows.Tests/WestyDesktop.Windows.Tests.csproj -c Release
& ./agent/WestyDesktop.Windows.Tests/bin/Release/net48/WestyDesktop.Windows.Tests.exe "$env:TEMP/westy-launch-fixture"
& ./agent/WestyDesktop.Windows.Tests/bin/Release/net48/WestyDesktop.Windows.Tests.exe --takeover ./agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe
./agent/installer/tests/Test-InstallerArchitecture.ps1
```

The portable suite covers launcher arguments, safe messages, existing identity,
approval, expiry, cancellation and no-replay behavior. The Windows fixture tests
two real processes, one-use activation, independent instances, the event ACL,
window reopening and synthetic welcome/reconnect images. It never connects to
an agent/backend. MSI tests inspect unsigned packages without installing them.
Six altered copies verify refusal of missing payload/feature links, conditional
components, disabled features, hidden manual launch and absent logon registration.

For the 1.26.14 native candidate, reopen, restore, end-of-move and display/DPI/work-
area changes also correct an unreachable caption using the nearest work area.
Valid placement and the existing HWND/WebView are preserved. Synthetic monitor
geometry and a separate fixture window cover this behavior; actual laptop
monitor/DPI acceptance remains Frankie's. The five focused native checks and
their limits are recorded in [the candidate review](WESTY_NATIVE_REVIEW_1_26_14.md).
This check list is not the complete workflow: `.github/workflows/companion-launch.yml`
also owns the existing shell, service-peer and unsigned installer checks.

For PR #595 at `7439b4131b58535315eb4267ad31795e902735d5`, the hosted Windows
launch run `37379371221` passed 110 portable assertions, 25 Windows process,
event-ACL and window assertions, and the unsigned MSI checks including all six
negative controls. The final welcome and reconnect images were visually checked
at default and minimum window sizes. Milepost CI `37379371200` and mobile
isolation `37379371275` also passed. Coastline cross-builds of both .NET
Framework 4.8 projects succeeded with zero warnings or errors; the 110 portable
assertions and 68 focused repository guards passed locally. These results do not
replace the actual endpoint and provider acceptance below.

Local containers belong on `ssh coastline`, under the shared test lock in a
task directory, and are removed after use. Coastline can cross-build net48 and
run the portable suite; Windows synchronization/UI and MSI COM proofs need the
Windows workflow. No native companion test runs on the user's laptop.

## Historical 1.26.3 release preparation and human acceptance

The agent project and runtime fallback now declare candidate **1.26.3**, with
MSI version **1.26.3.0**, above the installed **1.26.2** on **8WV-FRANKIE**.
This is the smallest patch increment that makes the pipe logon identity fix eligible
for the installer's strict older-version major upgrade. It retains the companion
launch correction merged in PR #595 at `f9f56b4aa9a6d627a631c588fa18f9ee615a27e9`.
It also retains the service peer correction merged in PR #597 at
`3e0bed2a01621d4f1b8725d70b5e8aaa5569b939`. A real Windows regression proves
the old managed-group lookup drops the required logon SID; candidate 1.26.3 uses
the dedicated native token query while keeping the user/session binding.
The companion's separate assembly version remains 0.1.0; the existing major
upgrade removes the old product inside the transaction before installing files.
The official release-signing workflow requires its requested agent version to
match all three committed source declarations exactly.

This version preparation does not sign artifacts, publish public installers,
authorize installation or establish endpoint acceptance. The coordinator retains
integration, release and human acceptance ownership; the prior private 1.26.0
signing authorization remains closed and unchanged.

On a separately authorized endpoint, verify the actual hostname, MSI identity,
Westy subtree and Run entry first. Then check ordinary-user Start/tray/taskbar
launch, close/reopen and a second shortcut click without UAC.

Genuine browser sign-in, correct client/device/user association, streamed replies
on the originating surface, Stop, provider-disabled/offline/revoked states and
no replay after reconnect still require human acceptance. Separately authorized
read-only checks and an exact-approved safe repair must retain category limits
and matching central audit receipts. Human login/MFA stays with the user.
Synthetic launch checks do not establish these provider/endpoint outcomes.

## Control placement and launch follow-up

The follow-up source integrates native launch freshness (`46f2fff4`) and the
control placement corrections (`87b7faaf`, `6bc4805e`, `9e477d97`). The control
bar starts as a compact panel at the lower-right edge of the current work area.
Its label can be dragged without activating the bar or moving keyboard focus.
The Companion constrains its minimum size to the available work area so a small
or scaled display can keep the title and Close button reachable.

Physical pointer movement can approach the control bar without ending Westy's
task. An accepted press or drag on the bar takes precedence over the next task
mouse batch. The mouse callback uses a separate receipt without waiting for the
session lock held by injection; uncertain or partial delivery is retained rather
than replayed. Keyboard handling, explicit Stop, task deadlines and typing helpers
are unchanged by the placement correction.

The combined source at `de2f0bdc` builds without warnings or errors and passes
348 portable contract assertions, 245 private-desktop UI assertions and 61
existing caption/restore/takeover assertions. Those private tests reproduce the
old press race and hook lock conflict. They do not prove real device timing,
mixed-DPI placement, screenshot composition or reliable Notepad text delivery.
A newly signed package and controlled laptop acceptance remain pending; installed
Full 1.26.16 is still the separate `5ee83951` build. The reported typing corruption
remains under investigation.
