# Private Full 1.26.17

## Scope and current state

This candidate combines the reviewed Companion control and launch changes in
PR #679 with the native text insertion repair in PR #682. The Agent version is
1.26.17, Full MSI version 1.26.17.0, and Companion version 0.1.13. Delivery is
restricted to 8WV-FRANKIE through the existing private acceptance signing lane.
Source preparation and standalone diagnostics do not establish installed
browser or desktop acceptance.

The selected immutable native source is
`bae174d40683238b9841c6bcec974b5d45d3c2d0`, comprising two new commits above the
installed 1.26.16 source `5ee83951ef8c7df21cecba0027513483c46d4246`. There are 24
incremental paths, all under `agent`, and 34 cumulative admission paths across
seven parent links from the established source base. The selected branch keeps
its historical backend tree; it must never replace the normal application main
branch or be deployed wholesale as the web application.

The separate normal integration contains version metadata, matching version
fixtures, source inventories and the closed signing policy/checker/workflow
bindings. Its Agent, Companion, installer and affected native test trees match
the selected source exactly. Policy enforcement, artifact extraction, signature
verification and private-only delivery remain in place.

## Intended behavior

- Launching an application produces a fresh observation for the next action.
- Eligible focused Windows Edit/RichEdit controls receive one native text
  insertion, preserving selection and Undo. Uncertain insertion is not replayed.
- The control bar is compact, draggable and initially placed at the lower right;
  Companion caption controls remain within the work area.
- Ordinary physical input does not silently end the requested control task.
  Explicit Take control and Stop remain effective.
- Browser continuation also depends on the separately deployed Safeharbor fix;
  a desktop-open receipt alone does not prove navigation or interaction.

Implementation details and limits are in
[native text insertion](WESTY_NATIVE_TEXT_INSERTION_2026_10_10.md) and
[launch freshness](WESTY_LAUNCH_FRESHNESS_2026_10_09.md).

## Paired backend deployment

Milepost's one-file launch fix is live as
`4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537`, deployed by protected run
`38033455685` at 2026-10-10 07:10:30 UTC. Safeharbor's continuation fix is live as
`4b1ff4fdf7efc4519f140de78f4d2cde6494c6bc`, deployed at 06:47:47 UTC.
Both applications passed their recorded health checks; configuration and
restored scheduled-report controls were preserved. Native source, reviewed
backend source and actual deployed source are recorded separately.

Actual provider tests passed at 07:18:49 UTC for Milepost and 07:21:05 UTC for
Safeharbor, one request each. Authenticated service checks, account bindings,
the unchanged approval 62 from 2026-10-08 16:19:48 UTC, and cleanup checks passed.
The original schema inspector returned T1 at 07:18:14 UTC, with five rows and
matching table/trigger definitions. No migration or unknown-action replay ran.
Milepost's 33 historical agent jobs remain recorded; global idle is not claimed.

MAIN's new source-bound readiness attestation was issued at 07:22:27 UTC,
SHA-256 `95ec012ba16b86d3fb5282faf6260789dc061120b16f01037c9a204e74869141`.
The raw Milepost helper retains its historical source labels; its 13 file pins
and successful connection evidence are distinguished from the separately
verified current deployment. Safeharbor's 17 file pins match the new backend.
The private signing authorization was issued for 07:22:27-09:22:27 UTC. The
accompanying closure restores `signingAuthorized=false` and sets
`executionApproval`, `backendReadyReceipt` and `expiresAtUtc` to null after the
successful reviewed run. Every other policy value is unchanged. Original human
approval times have not been changed.

## Signed private package

[Private signing run 38035081595](https://github.com/Seckcey/8westit_webapp/actions/runs/38035081595)
completed successfully at 2026-10-10 07:41:46 UTC. Its trusted main was
`bca25a5dd750c8c59a68c9c74de00de2f8a92699`, the normal squash of reviewed PR #683.
All selected PR checks passed, including full CI `38034298884`, Windows launch
`38034298984` and mobile `38034298864`. Existing path selection skipped the
broader native suites; those are not represented as hosted passes.

MAIN downloaded the private artifact and independently verified the following:

| Item | Bytes | SHA-256 |
| --- | ---: | --- |
| Full MSI 1.26.17.0 x64 | 116,924,416 | `45ee6a9e9f32e5246ffc7c349cf55d68314892e0835d9f747a8212e8e7c62d3e` |
| Agent 1.26.17 | 530,744 | `6724b2bb56fab23d37df2b7e55e0d0957f2d4384cd01bee4d0b30317b3319969` |
| Companion 0.1.13 | 2,003,768 | `3846bf0c24bff00996829ec210908c2a40b8012e34cdb67c1daf24b565a7679c` |

All three signatures are valid and timestamped for `8 West Ventures, LLC`,
certificate thumbprint `C8C4C3CFDC63199A463BB9F0EC8F534B09AEF4CE`. Both native
product versions contain the exact selected source commit. All 11 extracted
MSI payloads match the independently hashed build files. The pinned Codex
runtime, notice files and both canonical source archives also match.
The repository remains private. This proves the package, not installation or
the requested browser and desktop behavior. The signing receipt's
`installationAuthorized=false` means signing itself grants no installation
authority; Frankie's later direct delegation separately authorizes the bounded
update and focused laptop testing through the existing operator.

## Installation on 8WV-FRANKIE

Milepost device 4 command `10813` requested the reviewed one-use scheduler action
once. Its independent installer finished at 2026-10-10 07:54:25.0784114 UTC
(12:54 AM Pacific) with MSI exit code 0 and no reboot. The final receipt reports
`installed-local-checks-passed`, verified binaries, preserved enrolled identity
and configuration, the expected service running, and no error. MAIN read that
complete protected receipt through read-only command `10815`; the earlier full
reader command `10814` had an intentionally truncated console preview and was
not treated as complete evidence.

The laptop operator independently verified the installed Agent and Companion
hashes, full source-bearing versions and valid new signer. The accepted recovery
backup remains retained. The remote interface could not reach the tray Exit
command, so MAIN used the owner's unattended update authority for one normal
stop of the positively identified idle Companion, after confirming an empty
draft and exact process identity. This was recorded as a process-stop fallback,
not a tray exit; no force or process-tree termination occurred. All existing
unsaved Notepad tabs and other applications were preserved.

The ordinary-user Companion reconnected. Its first two actual product tests
failed on the requested action steps:

| Test on 2026-10-10 | Actual outcome |
| --- | --- |
| Chrome, submitted 08:00:12.106 UTC; terminal observed 08:02:19.722 UTC | Two new Chrome tabs remained at `https://example.com/`, title `Example Domain`. Westy reported unavailable page controls and did not verify/follow the link. |
| Notepad, submitted 08:03:00.107 UTC; control released by 08:04:26.003 UTC | Two outcome-unknown entries and two additional blank tabs. The selected tab contained 0 characters; neither requested phrase was present. |

Both tasks released control automatically without the operator pressing Stop.
Caption Close was accessible; Companion was connected and idle at
08:05:19.205 UTC (1:05 AM Pacific). Existing V3-V6 unsaved tabs remained present.
The operator did not assist the requested browser or editing actions or replay
an uncertain action. These results establish control-release improvement, not
successful browser or Notepad acceptance. Correlation of the saved native and
backend action receipts continues; unresolved outcomes remain preserved.
MAIN retrieved the operator's acceptance receipt unchanged and independently
verified SHA-256
`69aa8001d766bbbf32285d23f874e9c35a47a16d0e1169d14c45c4d6e478ce1f`.

## Validation and acceptance boundary

The source worker passed five builds, 348 portable contracts, 10 native insertion
gates, 245 isolated desktop UI assertions, launch and capture-clock checks,
246 policy assertions on PowerShell 7 and Windows PowerShell 5.1, and the
affected version/signing checks. MAIN independently verified the selected
source's clean state, full ancestry/delta inventory and canonical full/native
archives, and the exact integrated native/runtime/installer/test tree equality.

The actual laptop V6 diagnostic at 2026-10-10 06:58 UTC successfully inserted
`Westy desktop interaction test 1.26.16`, selected it and replaced it with
`Desktop interaction passed 1.26.16`, with complete observations and exact
readback at 120 DPI. It used an isolated diagnostic grant and the reviewed
insertion code; it was not a signed 1.26.17 product test. Signed 1.26.16 was
restored afterward. The later geometry-only archive was not the executed test.

Before claiming acceptance of a correction, exercise Westy's actual browser and
Notepad prompts on the verified installed package, confirm the reached page and
edited text, and observe control ending on task completion or explicit Stop. Preserve
existing unsaved documents and previous unknown outcomes. The accepted laptop
backup remains sufficient; no additional pre-installation backup is required.
