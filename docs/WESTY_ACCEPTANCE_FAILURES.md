# Westy acceptance findings and release history

The owner installed private Full **1.26.7**, companion **0.1.3**, on
**8WV-FRANKIE** and then reported the failures below. The first correction merged
in [Milepost PR #621](https://github.com/Seckcey/8westit_webapp/pull/621) and
[Safeharbor PR #183](https://github.com/Seckcey/8_west_helpdesk/pull/183).
The final private signing admission binds Milepost source
`96a758c888bd324d0be1769437255d89f4808b2b` and Safeharbor source
`1da4f750eb5aeb4581bddc96957fdca445132596`. It produced agent **1.26.8**,
MSI **1.26.8.0**, and companion **0.1.4**. The paired application releases were
verified at Milepost `38083a15820bcbadd2ab31a3c026c853e029f0d4` and Safeharbor
`979f9f2ae7055e029aa467a8784e6e9dd20acdd9`.

[Private signing run 37718271692](https://github.com/Seckcey/8westit_webapp/actions/runs/37718271692)
succeeded. The coordinator independently verified the signed package and staged
it on the laptop; the owner retains installation and physical acceptance.
[PR #624](https://github.com/Seckcey/8westit_webapp/pull/624) closed the signing
window, with default-branch CI
[37719924610](https://github.com/Seckcey/8westit_webapp/actions/runs/37719924610)
successful at `2223fbe099db0460a6e2065e3e1c4d5aff3f6748`.
No corrected laptop acceptance is claimed.

The owner subsequently reported unresolved-execution refusals for user-temp
cleanup, browser navigation and Notepad interaction. The current full-control
follow-up has been handed off for release; no new deployment or signed installer
is claimed here. See
[Westy's global local-control requirement](WESTY_LOCAL_CONTROL.md).

## Recorded failures

| Finding | Observation | What the evidence establishes |
|---|---|---|
| WB-001 / test 4 | Windows temporary-file preview found 104 eligible files, 24.1 MB. Approval later expired, with no cleanup result. A disabled approval showed a technician banner; refreshed status did not show a current technician case. | Preview did not delete files. Expiry alone is expected. The stale banner and approval presentation require correction. |
| WB-002 / test 4 | A request concerning user temporary files produced a Windows system-temp proposal. | The fixed `C:\Windows\Temp` recipe must not silently substitute for the signed-in user's requested location. |
| WB-003 / tests 5–6 | Browser windows were listed, but selection stopped. The Notepad connection also stopped. Backend events recorded `user_took_over`. | The owner reports no mouse or keyboard use. The exact triggering input was not retained; a false takeover remains the suspected cause. No browser destination or Notepad edit was completed. |
| WB-004 / test 7 | Sampling disconnected and showed the connection-expired welcome screen. | Pairing expired during execution. A native process crash is not supported by the retained metadata. |
| WB-005 / test 7 | Reconnect showed partial output, an unknown outcome, repeated output/Stop cards and an another-tab message. | Repeated cards do not prove repeated execution or another tab. Historical unknown work must remain unknown and must not be replayed. |
| WB-006 / test 8 | The troubleshooting link opened stopped session 4 with an administrator-retired handoff. | This was historical work, created September 23 and retired October 3. No new laptop diagnosis, repair or recovery was recorded for that test. |

Read-only laptop metadata at **2026-10-07 23:08:26 UTC** found installed agent
1.26.7.0 and companion 0.1.3.0 sourced from `8b3799ff`, with Westy PID 23132
running continuously since 22:28:45 UTC. No matching Application/System crash
events were returned from 22:45 UTC through observation. This does not exclude a
WebView or server-session failure. These UTC values are audit timestamps, not a
claim that the companion displayed the computer's local time correctly.

Backend correlation at **23:12:38 UTC** found the original pairing created at
22:28:53 UTC with expiry at 22:58:53 UTC. The sampling command began at
22:58:14 UTC, leaving **39 seconds** for a requested **60-second** run. At expiry
it became `unknown` with reason `shell_expired`, 813 output bytes and no exit
code. The owner's approximate 20-second disconnect estimate does not change
the recorded authority cutoff. Preserve that receipt without retrying its command.
The owner did not press Stop because the task already appeared stopped;
manual laptop Stop acceptance remains untested. Tests 1–3 have no explicit
owner pass report in this record.

## Released correction behavior (1.26.8)

Connection renewal is separate from task permission. An explicitly approved,
one-use companion handoff retains the original verified identity and deadline,
binds them to the regenerated PHP session and exact pairing, and permits only
bounded connection-expiry updates after current authorization checks. Ordinary
browser sign-in, a companion marker, legacy polling or a delayed reply cannot
create renewal authority. The original identity deadline is not extended.
Renewal does not change a task, grant, epoch, approval, journal or Stop outcome.

The new companion sends a negotiated connection check every five seconds,
independently of terminal polling. A failed check has a 2.5-second timeout and
uses the existing fail-closed disconnect behavior. A transient failed check may
therefore still require reconnection; this patch does not promise uninterrupted
operation through network failure. Reconnect never replays execution.

Terminal admission requires enough currently authorized lifetime for the full
requested runtime, both after independent policy review and immediately before
payload release. Insufficient lifetime returns `connection_expiring`; the server
does not clip a one-minute request to the remaining lease. Shortened or revoked
authority and expiry gaps remain refusals.

Input observation captures its cursor and held-input baseline synchronously
before a task becomes active and after human review. Stationary mouse callbacks
and the first release of input already held at activation do not create takeover.
New movement, clicks, wheel input, keys or uncertain input still stop immediately,
without a grace period. This fixes a demonstrated source behavior; it does not
prove which event caused the historical laptop stops.

The chat refreshes approvals while awaiting review, explains expiry, and replaces
stale approval status after receipt refresh. Support-hold wording describes a
workflow requiring review rather than asserting a technician is currently using
the computer. The fixed system-temp preview requires an explicit system-temp
request. User-temp work uses the existing general tools in user context, with
normal independent review and exact approval for dangerous actions.

Output reads for the same process render one current output/Stop card while
retaining the original tool history. Access loss, conversation changes, expired
content and expired conversations have separate explanations. Alert start refuses
a retired or closed historical handoff and offers its history without reviving it.
Actual background alert repair remains an owner acceptance limitation.

## Focused validation and release boundaries

The implementation worker reported these checks at the frozen functional pair:

- 176 portable native assertions, six callbacks through the production Windows
  input monitor, and 919 existing agent assertions.
- Milepost synthetic MySQL renewal/runtime checks: 241 cumulative assertions;
  existing desktop-control baseline: 253; workflow checks: 114.
- Safeharbor renewal policy: 32; real handoff/session checks: 50 cumulative;
  workspace checks: 136 cumulative, including the production inner approval guard;
  AI receipt checks: 21.
- Real PHP HTTP streaming and desktop/mobile UI fixtures, covering timely renewal,
  expiry gaps, changed identity/provenance, Stop/logout, expired approval and one
  output card per process.

These are implementation and synthetic integration results, not laptop
acceptance. Containers belonged only to the worker's isolated Coastline test
resources. Final PR review, hosted CI and paired backend deployment completed
for 1.26.8 as recorded above. The existing Milepost material dependencies `ai.php`,
`westy_diag.php`, `westy_workflow_policy.php` and `endpoint_terminal_policy.php`
are unchanged by this patch; no new approval-61 timestamp is manufactured.

The coordinator owns documentation, PR integration and serialized release order;
the Astra/Max implementation worker owns application changes. Source admission
and private signing are closed after the verified 1.26.8 package. A subsequent
candidate requires its own exact source admission and genuine backend readiness.
Separate UID/cache/JWKS work, unknown device holds and
unresolved job 4446 are excluded. No fleet publication is authorized.

The owner accepted the existing successful recovery capture and waived separate
backup verification. Installation and the later command, browser, desktop, Stop
and alert-repair checks are owner-owned. No additional backup or repeated broad
manual suite is part of this correction. The remaining product requests are
tracked separately in [the pre-marketing backlog](MILEPOST_PRE_MARKETING_BACKLOG.md).

## 1.26.9 hosted command-startup correction

The subsequent full-control source encountered a hosted Windows command-discovery
delay. Both processes entered their scripts, but ordinary unqualified cmdlets
did not complete within the concurrency fixture's 15-second window. Those failed
diagnostic results remain retained; changing output markers alone did not fix it.

Corrective source `10087237dc70b381c6e6338ffa6c00a5310961ec` preloads the built-in
PowerShell Utility module without replacing the module path, disabling automatic
loading or restricting commands. Run 37739704678 passed both Windows jobs:
144 native and 923 Agent assertions on Windows 2022; 148 native and 65 actual
SYSTEM storage assertions on Windows 2025. Ordinary cmdlets, follow-up input,
custom modules, two live processes and their termination after Stop are covered.
Backend deployment, signing, installer staging and owner laptop acceptance remain
separate evidence tiers; these job results alone do not close this release.

The full implementation workflow 37739704678 subsequently completed successfully.
PR #627 merged the documented candidate `954d8f701f2e37be51b276c93635b4c5f3bf357d`
at `51913acb9030095d85949aed08ecbd6dfc0e3882`. The separate closed admission in
PR #628 pins that candidate, replacing the earlier 1.26.9 source and native
archive. The deployed backends now match their reviewed runtime pins. Genuine
material approval 62 was recorded at 2026-10-08 16:19:48 UTC, and both actual
provider connection tests passed at 16:37:57 UTC and 16:38:09 UTC. Historical
approval 61 remains unchanged. PR #629 activates only the four signing fields
using the root's 16:41:24.5726385 UTC evidence review and four-hour window.
Private signing run 37812644920 passed. The coordinator independently verified
the downloaded Full1.26.9 installer, native signatures/source versions and all
eleven MSI payload files. The laptop staging owner created and verified
`Westy-Full-1.26.9-37812644920.msi` in Downloads at 2026-10-08 17:12:48 UTC;
no installer execution or physical acceptance result is claimed. PR #630 closes
only the temporary signing activation. Original unknown outcomes, held security
work and unresolved job 4446 remain untouched.
