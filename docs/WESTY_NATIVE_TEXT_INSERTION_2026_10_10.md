# Focused native text insertion

Installed Full 1.26.16 could corrupt text in the laptop's modern Notepad even
when the recorded Unicode keyboard events were correct. Two owned diagnostic
documents reproduced that failure. A paced keyboard candidate also failed and
is excluded from this change. Those observations do not establish that every
application has the same input problem.

Source `cd27902ddf0967a2471162d6689cd6c2ed55d76f` inserts requested text at the
existing selection of a focused native Edit or supported RichEdit control.
It uses the control's normal replacement message and keeps native Undo,
surrounding text and the clipboard intact. This is general text insertion,
not a Notepad-specific phrase or fixed test script. Other controls and browser
address-bar navigation retain their existing keyboard path.

The target is bound to its current window, process, focused editor, owning
threads and class. Disabled, read-only and password controls do not use the
native replacement path. Existing Stop, expiry, account/device boundaries and
text readback remain effective. A send that times out stays uncertain and is
not replayed through another input method. The bounded send runs off the UI
thread so connection and takeover processing can continue.

## Demonstrated laptop result

One standalone trial ran on 8WV-FRANKIE at 11:58 p.m. Pacific on October 9
(`2026-10-10T06:58:08Z` through `06:58:17Z`). It used the reviewed native source
above, not an installed update. In a fresh owned document it:

1. Inserted `Westy desktop interaction test 1.26.16` exactly.
2. Sent Ctrl+A and verified the selection.
3. Replaced it with `Desktop interaction passed 1.26.16` exactly.

All three actions returned `executed` without a failure reason. Independent
readback and the visible final document agreed. Before and after observations
remained available with pixels for the same window at 120 DPI. No recovery or
input replay was needed. The document was left open without saving; prior
documents were preserved. Original signed Full 1.26.16 was restored, connected
and idle at `2026-10-10T06:59:20.889Z`, with its installed bytes unchanged.

The earlier V5 trial already inserted the first phrase correctly but stopped
after an unavailable post-action observation. Read-only geometry measurements
found different coordinates in DPI-unaware and PerMonitorV2 diagnostic contexts.
V6 aligned the diagnostic with the native application's existing PerMonitorV2
manifest. Its three-step pass required no product observation change. The old
trial did not retain enough detail to prove its exact observation failure cause.

Private evidence identifies run `5dafee93ddc347529598f094520288e7`, executed ZIP
`880fc508b6713aed268ac788e4dd5800070cf6cfaf76abb3539cd56ae816fcfd`, result
`4c774a2a280a7e82f450ebc4273922b7b3c75855c2fa85546482f8330e2baa50`, and steps
`6419ce4c727dc55773939572b47b15beaf1cc7b4e6b31e483601550a6809a719`.
The later archive that also includes geometry evidence was not executed.

This evidence establishes the owned standalone trial, not the installed
Companion conversation, browser workflow or release acceptance. Private 1.26.17
preparation combines this repair with the separately reviewed
[launch and control-bar changes](WESTY_LAUNCH_FRESHNESS_2026_10_09.md).
Signing, installation and live product results must be recorded separately.

The worker's focused validation includes ten no-input Stop/expiry/target/timeout
checks, 348 contract assertions and 207 hidden native-control fixture checks.
Native mixed-script Undo behavior remains that of the underlying control;
the implementation does not introduce an application-wide atomic Undo layer.

No API, schema or user setting is added. MAIN retains documentation, normal
integration and private release ownership. Held security claims, accepted
backup and historical unknown executions remain unchanged.
