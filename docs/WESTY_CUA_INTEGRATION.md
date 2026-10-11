# Westy Cua integration: source candidate

This change replaces Westy Companion's custom desktop observer, UIA execution,
browser-address reader, synthetic-input hooks and pointer-takeover detector with
the MIT Cua Driver. Westy continues to own sign-in, actor/device pairing, task
authority, model/provider selection, terminal work, Stop, receipt history,
ordinary-user startup and its installer/update path. This document records
source and isolated test evidence; it is not a deployed or laptop acceptance
receipt. MAIN owns the grouped Milepost/Safeharbor release and physical testing.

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
5. Raw MCP text, DOM/UIA, images and tokens use the existing private, no-swap
   volatile payload store and are delivered once to the current model loop.
   SQL and replay history keep content-free outcomes. `returned` means the
   driver answered, including an actual `isError`; it never proves UI success.
   Safeharbor preserves multiple images and their MIME types without copying
   their base64 into model text. The caller must inspect and verify the effect.

There is no schema migration, separate model runtime, shared Cua daemon or
network listener. Payload limits and finite queue/lease bounds remain explicit.
Cua recording starts disabled in this pinned source; Westy does not enable it
as part of initialization. Any user-requested recording has the upstream
driver's own file behavior, separate from the transient Westy relay.

## Stop, cleanup and failures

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

The source version labels are still Agent 1.26.19 / Companion 0.1.15 and must
receive fresh versions from MAIN before a new package is released. Existing
frozen private-acceptance receipts/allowlists describe the previous exact source
and 11-file payload set. They are deliberately unchanged. MAIN must admit the
new exact source and 14-file payload set, regenerate its inventories/hashes,
and complete normal private signing/serving gates. Historical evidence must not
be rewritten to make the new package pass.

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
