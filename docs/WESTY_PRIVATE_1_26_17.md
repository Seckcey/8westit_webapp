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
The private signing authorization expires at 09:22:27 UTC and must be closed
after the reviewed run. Original human approval times have not been changed.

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

Before claiming acceptance, install the verified private package and exercise
Westy's actual browser and Notepad prompts, confirm the reached page and edited
text, and observe control ending on task completion or explicit Stop. Preserve
existing unsaved documents and previous unknown outcomes. The accepted laptop
backup remains sufficient; no additional pre-installation backup is required.
