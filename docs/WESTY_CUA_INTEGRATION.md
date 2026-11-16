# Westy Cua integration

This change replaces Westy Companion's custom desktop observer, UIA execution,
browser-address reader, synthetic-input hooks and pointer-takeover detector with
the MIT Cua Driver. Westy continues to own sign-in, actor/device pairing, task
authority, model/provider selection, terminal work, Stop, receipt history,
ordinary-user startup and its installer/update path. This document records source and isolated
test evidence alongside the publication checkpoint below. MAIN owns the grouped release;
Frankie owns actual customer/device acceptance.

## Published source and package checkpoint — October 11, 2026 Pacific

The normal 1.26.21 release was published at 17:14:07 Pacific with
frozen native source `ede94f2c7ad10f61eed76e30201e1d8b4f0f0687`, Agent 1.26.21 / Companion 0.1.17,
normal signing `38183099769`, catalog `0ef6610…` and configuration `e4060b9…`.
The existing `www-data` serving check passed at 17:14:37. Portal runtime remains
`40473617`; real-time remains `2b71fb0`. Later docs commits do not change those identities.
The 1.26.20 release and the original
isolated-test/preparation evidence below retain their historical source and acceptance boundaries.

Frankie's browser and Notepad retests were **FAILED, unchanged before publication**. No 1.26.21
physical installation was observed; those reports do not establish an installed 1.26.21 failure.
The latest decision is to finish this signed release and stop: no further Cua diagnosis,
implementation, retesting, native/source fixes or new development is assigned this round.
Real Cua interaction, provider-backed work, Stop/cleanup and both actual customer delivery paths
remain unaccepted. Actual SYSTEM close/failure retention, rollback/nested uninstall and installed
open-app upgrade remain **Not performed / Not tested**. PR #695's local selection was included;
full RustDesk employee remote access is explicitly deferred, and its `58db` prototype was not delivered.
Any post-1.26.21 recovery must be reviewed against the actual installed-client and backend contract;
the older 1.26.19 containment procedure is not automatic authority for a new rollback.

## Runtime and license

The pinned upstream is [Cua Driver 0.34.0](https://github.com/trycua/cua/releases/tag/cua-driver-rs-v0.34.0),
source commit `b0968e1b12834e485dda68789541a3cc57664a9f`. This is the prerelease
used in the separate trial, not a claim that it is the latest upstream release.
`agent/CuaRuntime/runtime.json` holds the download and verification inputs:

| Input | Bytes | SHA-256 |
| --- | ---: | --- |
| Windows x64 binary ZIP | 31,314,221 | `bcc520e50861c7092cf775846fec76ae386d7dcd6b5b408608b0ea4423a8b888` |
| `cua-driver.exe` | 35,312,976 | `77f5cac754b42b6a8bae126414fc8f7487432ace93466967965188e24e9e53fb` |

Only the main executable and the MIT license/provenance notices are installed in
the protected `Agent/Cua` directory. Fetching verifies the archive hash, exact
entry, executable hash/length and valid original Cua AI, Inc. signature. A
mismatched existing file is preserved and the build fails. The original vendor
signature is never replaced. Companion checks the executable hash/length before
starting it. No UIAccess helper, SDK DLL, Node module, cursor-theme executable,
Cua Spaces service or optional perception package is included. The upstream
license is preserved as `CUA-LICENSE.txt`, with provenance in `CUA-NOTICE.txt`.

Codex 0.160.1 remains necessary for `TerminalPeer`/`CodexExecutionRuntime`; removing
the desktop engine does not remove that independent terminal dependency. Cua
uses the existing execution cabinet in modular packages and the existing
embedded cabinet in bridge packages. It adds no service or startup entry, and
the MSI never runs it.

An initial unsigned embedded Lite development comparison using the same Agent/Codex
inputs measured 92,909,568 bytes before and 102,539,264 bytes with Cua, a
9,629,696-byte increase (about 10.36%). This is a package-size measurement, not
a signed release artifact; final versioning, source and signing can change its
size. The uncompressed driver adds 35,312,976 bytes. Excluding the optional
helpers avoids their additional payloads.

## Task and data flow

1. The paired native Companion advertises `westy-cua-v1` through `cua_ready`.
   Safeharbor then offers `desktop_cua` and `desktop_stop` for that active task.
   Older Companions continue to use the existing desktop tools.
2. `desktop_cua` relays `tools/list`, `resources/list`, `resources/read` and
   `tools/call` using the existing authenticated desktop queue. The model reads
   Cua's actual tool schemas and bundled SKILL/RUNTIME/WINDOWS/BROWSER resources.
   Resource contents describe tool usage and cannot grant new user authority.
3. Companion starts one owned ordinary-user child with
   `cua-driver.exe mcp --direct --grant existing-profile`, initializes MCP
   `2025-06-18`, and creates a task-named session. Calls are serialized and the
   adapter replaces any caller session with that owned session. Cua owns real
   observations, refs, snapshot tokens, coordinates and input behavior.
4. The existing actor, device, task/epoch, expiry and one-time claim checks stay
   in force. Existing user Browser/Desktop/Launch choices are carried from the
   server and rechecked at queue, dispatch and lease. A mixed category Deny uses
   exact native PIDs or browser tools; broad display actions cannot bypass it.
   Full Allow adds no new target restriction. The optional unresolved-history
   guard retains its existing default of Allow.

   A task is authorized once, in full, when it starts. Its steps (the
   Companion's poll and lease, queueing a call, the call's result) then rest on
   one full proof for 5 seconds (`MP_DESKTOP_AUTHORITY_RECENT_SECONDS`): a
   marker row in `endpoint_shell_presence`, written inside the proving request's
   own transaction. Nothing else rests on it: pairing, renewal, `state`,
   delivering or accepting a task, diagnostics, shell and terminal always prove
   in full.

   | Change | Ends computer control |
   |---|---|
   | Stop, sign-out, a revoked or expired pairing, task expiry | on the next step |
   | The computer is isolated, archived or moved to another client; the provider is suspended | on the next step |
   | The person turns Browser or Desktop off | on the next step |
   | The sign-in is revoked, or the customer link or role changes | within 5 seconds on the Companion's steps; at once on Safeharbor's requests, which read the sign-in themselves |
   | The provider turns screen reading or computer use off | within 5 seconds |
5. Raw MCP text, DOM/UIA, images and tokens use the existing private, no-swap
   volatile payload store and are delivered once to the current model loop.
   SQL and replay history keep content-free outcomes. `returned` means the
   driver answered, including an actual `isError`; it never proves UI success.
   Safeharbor preserves multiple images and their MIME types without copying
   their base64 into model text. The caller must inspect and verify the effect.

### Waiting in place of polling, and the read after an action

These are additions. An older Companion and an older Safeharbor never send them
and are answered exactly as before. Polling stays as the fallback.

- **Held poll.** A Companion that advertised `westy-cua-v2` through `cua_ready`
  may send `poll` with `{clock_version: 1, wait_ms: N}`. While a task is running
  and nothing is queued, the server may hold the request and answer the moment
  a call is queued or the task changes. A held poll never hands out work: it
  answers `again: true`, and the Companion's next poll claims the call in the
  ordinary way, on a fresh request. A connection that dropped during the wait
  therefore loses nothing. The wait takes no MySQL lock and holds no
  transaction: two cheap reads every 100 ms decide only when to answer. The
  reply's `desktop_clock` gains `held_ms`, so the Companion measures only the
  network when it samples server time. A server that refuses `westy-cua-v2` is
  an older server: the Companion advertises `westy-cua-v1` and keeps the
  one-second poll.
- **Wait for the receipt.** The signed service actions `cua` and `cua_result`
  accept `wait_ms`. The server queues the call and answers when its result
  arrives (3 seconds at most per request): `{action_id, state, receipt}`. A wait
  that runs out returns `{action_id, state}` with the call still queued or
  claimed, never a refusal, and the caller waits again on `cua_result`. If the
  receipt cannot be read (the sign-in ended during the wait), the reply still
  says the call ran and carries no private result.
- **Held requests are rationed.** Each one keeps a PHP worker busy, and the
  pool is small. So a pairing holds one poll and one receipt wait at a time, and
  the whole server holds `desktop_companion.hold_slots` requests at once
  (default 2; 0 turns every hold off). A request that gets no place is answered
  at once, and the caller polls as it always has. The places are advisory file
  locks in the volatile directory, so a worker that dies frees its place.
  `desktop_companion.poll_hold_ms` is how long a poll may be held. **It is 0
  (off) unless the operator sets it**; size the PHP pool first.
- **Read after an action.** `cua` accepts `observe`: `null`, or
  `{params_json, settle_ms}` naming one read-only `tools/call`
  (`get_window_state`, `get_browser_state` or `list_windows`). It is part of the
  request's identity and obeys the same Browser choice as a read sent alone. A
  v2 Companion receives it in the command (`contract: westy-cua-v2`), runs the
  action, waits `settle_ms`, runs the read and returns both. The receipt then
  carries `response` and `observation`, each delivered once.
- **What Safeharbor sees.** `state` reports `desktop_features`: `cua_wait`
  unless holds are off, and `cua_observe` when the pairing's Companion is v2.
  `desktop_engine` and the receipt's `contract` stay `westy-cua-v1` for both.

There is no schema migration, separate model runtime, shared Cua daemon or
network listener. Payload limits and finite queue/lease bounds remain explicit.
Cua recording starts disabled in this pinned source; Westy does not enable it
as part of initialization. Any user-requested recording has the upstream
driver's own file behavior, separate from the transient Westy relay.

## Stop, cleanup and failures

While the control bar is shown, the edges of every monitor glow blue
(`agent/WestyDesktop/ControlGlow.cs`), so control is visible on whichever screen the person
is using. The glow follows the bar exactly, takes no input or focus, has no window title,
and asks Windows to keep it out of screen captures. It pulses slowly unless Windows
animations are turned off.

The glow uses four non-overlapping, premultiplied BGRA strips per monitor, scaled
from that monitor's actual PerMonitorV2 window DPI. Each strip retains one memory
DC and DIB while visible. Pulses submit the same source DC to
[UpdateLayeredWindow](https://learn.microsoft.com/en-us/windows/win32/api/winuser/nf-winuser-updatelayeredwindow)
with a changed constant alpha; no pixels or GDI objects are allocated per tick.
Native allocation, selection and update failures are checked, and hiding,
rebuilding or disposing releases owned windows and GDI resources. A native glow
failure leaves the existing Take control bar available. Display/DPI/settings
notifications schedule rebuilding on the UI timer, including rereading Windows'
animation preference. All-work Stop and session loss hide the bar/glow immediately
even while terminal cancellation is settling; delayed terminal UI callbacks from
that stopped generation cannot bring them back. Cancellation, saved results and
future work keep their existing behavior.

Capture exclusion is a request, not verified screenshot privacy. In pinned Cua
0.34.0 source `b0968e1b12834e485dda68789541a3cc57664a9f`, both Win32 and UIA
window enumeration skip empty captions. Its Windows desktop capture reads the
primary display through GDI `BitBlt` (`SRCCOPY`); window capture also uses
`PrintWindow` and screen-region fallbacks. The driver's own overlay-exclusion
handling does not prove omission of Companion's separate windows. See the pinned
[window enumeration](https://github.com/trycua/cua/blob/b0968e1b12834e485dda68789541a3cc57664a9f/libs/cua-driver/rust/crates/platform-windows/src/win32/windows.rs),
[UIA enumeration](https://github.com/trycua/cua/blob/b0968e1b12834e485dda68789541a3cc57664a9f/libs/cua-driver/rust/crates/platform-windows/src/uia/windows_enum.rs)
and [capture implementation](https://github.com/trycua/cua/blob/b0968e1b12834e485dda68789541a3cc57664a9f/libs/cua-driver/rust/crates/platform-windows/src/capture.rs).
An accepted `WDA_EXCLUDEFROMCAPTURE` affinity, an untitled HWND or a successful
native update is not evidence that actual driver screenshots omit the glow.
Installed-device capture, visible pulse, mixed-DPI/hotplug and physical-input
acceptance remain separate release checks.

`WestyDesktop.Ui.Tests` runs the production glow and Stop presentation methods
only on its private `WestyUiFixture-*` desktop. It checks native update success and
failure, actual DIB memory/stride, Win32 layouts, HWND styles and focus, real timer
delivery, notification-triggered rebuilds, repeated owned-resource cleanup, and
Stop/lock/late-callback presentation. Its Stop fixture supplies in-memory context
dependencies without starting the Companion's broker, provider, hooks or network.
Synthetic 4K/8K timings include creating, painting and disposing private-desktop
strip windows; they are not physical-monitor composition or customer acceptance.
Run the fixture with the **full absolute path** to the newly built
`agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe`; rerun on the exact final
versioned source before signing.

Stop remains available in chat, the control bar/tray and Ctrl+Alt+F12. Moving the
physical pointer alone does not cancel or suppress Westy's input. The removed
global hook no longer implements Escape as Stop. Lock/logoff, task expiry,
authority loss and explicit Stop still end control.

Normal task completion asks `end_session`, then closes stdin and waits briefly
for the owned process. An in-flight action, blocked pipe, transport loss or
deadline kills only the owned driver root. It does not kill a user's browser,
applications or a shared process tree. Since upstream direct MCP handles calls
serially, an interrupted call cannot also acknowledge cleanup. Its Windows
effects and browser/profile restoration remain unconfirmed. A later task must
observe fresh state; no uncertain action is replayed. Repeating cleanup cannot
turn an earlier unconfirmed outcome into a success.

## Evidence and release handoff

Local/isolated validation covers:

- Companion build with zero warnings; 231 portable authority/clock assertions.
- 17 stdio/lifecycle assertions using owned fake children, including UTF-8
  console/preamble isolation through the existing anonymous-pipe launcher,
  a two-million-character reply, session injection, preserved driver errors,
  response IDs, serialization, blocked writes, Stop and cleanup uncertainty.
- 112 peer policy/wire assertions, plus 114 UI assertions on a separate test desktop
  for control-bar layout, Stop callbacks and capture exclusion.
- The existing real-MySQL desktop/terminal suite on Coastline with Cua queue,
  actor/epoch, category Deny, one-time delivery, privacy and unknown-result cases.
  Its temporary containers, volume and network are removed after execution.
- Safeharbor's 161 synthetic provider/continuation assertions, including real
  provider-body construction and durable replay redaction.
- The existing MSI architecture fixture: compiled/extracted vendor payload and
  notices, feature membership, disk placement, rollback sequence and negative
  controls; 24 existing Authenticode-readiness source tests.

These are not proof of real Cua Windows interaction, provider credentials,
installation/upgrade, signing or customer acceptance. The full service-peer
installation fixture, cross-architecture install/rollback fixture and disposable
signing fixture belong to their existing hosted jobs. No installer, service,
signing credential or installed Companion was exercised on the developer PC.

Deploy the compatible Milepost backend, then the linked Safeharbor consumer,
then the newly versioned native package through the existing release process.
Backend rollback while new Companions remain installed is not a compatible
rollout: the new Companion deliberately refuses legacy desktop actions and
requires the Cua advertisement endpoint. Preserve compatible backend source or
roll back the native package as well; older Companions remain supported by the
new servers. No fleet publication is authorized by this PR.

## Historical normal 1.26.20 release preparation

The following preparation snapshot predates the final `2b71fb0` freeze and publication.
Its pending integration/signing checklist is retained as history, not a current instruction to
resume the deferred employee remote work or repeat release operations. Current delivery proof
and remaining acceptance are recorded in the published checkpoint above.

MAIN allocated Agent **1.26.20**, MSI **1.26.20.0** and Companion **0.1.16** for
the next combined release. The source declarations and existing version
assertions agree. These are candidate labels, not a signed or published release.
The published normal 1.26.19 release
remains unchanged. Final source and package inventory must be frozen only after
the remaining MeshCentral employee-access source and any agreed delivery
dependencies are integrated. This preparation records no final package hashes,
sizes, signing receipt or admission timestamps.

Use the existing normal release path from 1.26.19:

- `.github/workflows/sign-release.yml` accepts an exact current-main SHA and
  expected Agent version. It invokes `build-templates.ps1` with both Lite/Full
  variants and both embedded/modular layouts. First-party executables are signed
  before packaging; all four MSIs are signed afterward. Embedded aliases,
  cabinets, catalog, normal receipts and immutable-artifact evidence are emitted.
- `agent/signing/signing-manifest.json` already classifies `cua-driver-exe` as
  required third-party content with `neverResign`. `CuaRuntime/Fetch-Runtime.ps1`
  validates its pinned size/hash and original valid Cua AI, Inc. signature on
  every fetch/reuse. It supplies the existing execution cabinet along with the
  two source-controlled notices. No Cua manifest or signing-workflow change is
  needed for the currently integrated packaging source.
- The existing catalog keeps the `agent`, `westy`, `execution` feature set and
  Codex executor version. It binds source inventory and cabinet hashes; it does
  not add a separate Cua version/hash field or a per-file Cua signature receipt.
  Actual extracted Cua bytes and vendor signature still need verification in
  the final signed artifact. Cabinets and the catalog are hash-bound; they are
  not separately Authenticode-signed.

The current WiX `File` inventory is **13 files for Lite and 14 for Full** in
either layout. These counts describe the current source, not a final signed
1.26.20 package or a fixed inventory for the pending MeshCentral integration.

| Current package group | Files | Modular location |
| --- | ---: | --- |
| `EightWestAgent.exe`, `SharpSnmpLib.dll` | 2 | Core MSI |
| Companion EXE/config and three WebView2 DLLs | 5 | Core MSI |
| Codex EXE, license and notice | 3 | Execution cabinet |
| Cua EXE, license and notice | 3 | Execution cabinet |
| Existing RustDesk installer, Full only | 1 | Remote cabinet |

The existing `Test-MilepostMsi.ps1` checks Cua's exact three file/component
identities, protected directory, x64 membership, size and execution-media
placement. The normal pipeline has no eleven-file private-receipt interlock.
Historical private allowlists and receipts remain unchanged and must not be
refreshed or repurposed to authorize this normal release.

Remaining MAIN release checklist:

1. Integrate the remaining remote source, resolve any package-file overlap, and
   review the exact final Milepost/Safeharbor combination. Reconcile the actual
   final file inventory and run the existing required checks at that source.
2. At the agreed source freeze, use the normal signing workflow with that exact
   current-main SHA and `expected_version=1.26.20`. Verify the emitted Agent,
   Companion and MSI versions, first-party signatures/timestamps, catalog source
   identity and all four package variants. Keep Cua's original vendor signature.
3. Inspect the actual MSI/cabinet contents against the final source and runtime
   pins, including Cua's executable and notices. Derive hashes, sizes and
   timestamp evidence from those final artifacts and preserve their normal
   receipts. Earlier unsigned measurements and private receipts are not release
   evidence for these bytes.
4. Follow the existing normal publication procedure: publish a new immutable
   directory keyed by the final source, then its catalog and reviewed activation
   configuration. Preserve the published 1.26.19 media and existing rollout
   controls. Verify actual serving and both update/package-creator delivery
   paths before claiming the new package is available and accepted.

MAIN's laptop acceptance must exercise both the Milepost update and package
creator paths, signed-in native and browser work with verified text/URL changes,
fresh-token recovery, explicit Stop, cleanup and continued chat/terminal use.
A successful launch, pointer movement or tool receipt alone is insufficient.

## Cleanup review of the October 8–10 Companion additions

The cleanup is part of this same Cua change. References and actual callers were
checked against the recent read-recovery, browser-address, text-insertion,
positioned-input and control-bar work, rather than deleting code by age.

Removed:

- The old observer/UIA/browser-address engine; detached screen-read worker and
  its single-provider queue; native text insertion, action preparation and
  executable launching; physical-input monitoring and pointer-batch arbitration.
- Their window, observation, element, action, approval-fingerprint and result
  data types; unused keyboard/application/origin/controller helpers; old
  observation limits and read-recovery exception handling. Cua owns those
  observation/input semantics now.
- Browser/pointer-specific diagnostic writers, the unused diagnostic test sink,
  obsolete read/hook/pointer fixtures and test entry points, and unused source
  links. Live task/result/cleanup diagnostics remain bounded and content-free.
- `UIAutomationClient`, `UIAutomationTypes` and `WindowsBase` references. No
  new NuGet dependency or test framework was introduced.

Retained because they still have real consumers:

- `TerminalPeer` and `CodexExecutionRuntime`, including mandatory job containment
  for commands. Cua reuses only the byte-exact pipe launcher through an explicit
  root-only entry point; it does not replace the command executor. The shell
  fallback and its approval/journal remain reachable from `PollTerminal`.
- Sign-in/pairing and actor/device/task/clock validation; ordinary-user/logon and
  default-desktop checks; launch-once, hidden startup, WebView recovery and the
  existing MSI/update/signature gates. Historical private release evidence and
  frozen signing policies are preserved.
- The working window-caption, resize/DPI and control-bar placement fixes, real
  Stop controls, running-version label and branding. `Branding/westy-1.png` is
  still required by the icon validation fixture; it is not an orphaned asset.
- One opaque legacy-request marker, sufficient to stop an unsupported stale
  task without retaining an executable legacy action model or logging the user
  out. A reply cannot mix a Cua call with a legacy action/observation request.
- Safeharbor and server legacy tools for older installed Companions. Removing
  those would break a supported rollout path and is outside this replacement.

Measured against source base `ca50e6c1c615f454292a6a3379b6b96ac2d44586`:

| Measure | Before | After cleanup | Change |
| --- | ---: | ---: | ---: |
| Companion C# files | 33 | 23 | -10 |
| Companion C# source lines | 4,913 | 2,708 | -2,205 |
| C# files in the four existing Companion test projects | 14 | 7 | -7 |
| C# lines in those fixtures | 3,813 | 1,394 | -2,419 |
| Release `WestyDesktop.exe` bytes | 1,995,264 | 1,911,808 | -83,456 |

Line counts include blanks/comments, exclude generated files, and describe those
directories rather than all server/packaging changes. The small shared pipe
launcher extension is outside the Companion directory. The package comparison
above predates the final cleanup; the final signed package size remains a release
measurement. The separate Cua executable still adds 35,312,976 uncompressed
bytes. The final focused build is zero-warning net48/x64; there is no measured
runtime-memory or clean-build timing claim.

Cleanup reuses the existing checks: 231 task/connection/Cua assertions, 112 peer
policy/wire assertions and 17 stdio/lifecycle assertions pass. Eight obsolete
legacy-read/takeover assertions were removed and four real wire-refusal cases
cover the remaining compatibility marker. No working feature or necessary
current-engine test was removed to reduce counts.
