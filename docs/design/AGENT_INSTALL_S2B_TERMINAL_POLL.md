# Agent install overhaul S2b: quieter terminal polling

Status: design for build. Base: `origin/main` 2164013a. Follows section 9 of
[AGENT_INSTALL_S6_UPDATER.md](AGENT_INSTALL_S6_UPDATER.md).

## 1. The problem, measured

The Windows service's `EndpointTerminalWorker` asks the portal for SYSTEM terminal work every
2 seconds, on every computer, all day. Each tick is **two** POSTs to `/api/endpoint_terminal.php`
(`terminal_delivery_capabilities`, then `terminal_poll`), so one idle computer sends 60 requests a
minute. That is the 12.3 million POSTs in 14 days from the diagnosis.

What this channel carries: Westy checks and fixes started by a technician (the Westy diagnostics
page), Westy's automatic queue (cron, every minute), alert fixes, and Safeharbor's signed customer
commands. It does **not** carry the technician's Terminal page: that page uses the real-time
service (`term_*` frames) and is not touched by this slice.

## 2. What changes

### 2.1 Agent (ships inside 1.29.0, no version bump)

The scheduler keeps its loop and its limit of 20 sessions, but the wait between polls depends on
what the computer is doing:

| State | Wait between polls |
|---|---|
| **Active**: a terminal session is running on this computer | 2 seconds (as today) |
| **Recent**: within 60 seconds of the last activity | 2 seconds |
| **Idle**: everything else | a random 9.0 to 10.0 seconds, picked fresh for every wait |

"Activity" is any of: a session is running (`TerminalPeer.ActiveCount > 0`), or a poll came back
with any state other than `idle` or `unsupported` (so `awaiting_approval`, `reconciled`, `busy`, and
every end state of a session count). A poll that throws is not activity.

Rules:

1. The first poll after the service starts is immediate, as today.
2. The idle wait is never longer than 10.0 seconds. The jitter only shortens it. Section 3 depends
   on this bound.
3. If a session starts during an idle wait, the next poll goes out no later than 2 seconds after
   the session became active. The scheduler finds this out by looking at local state, not by a
   callback from the peer's claim path.
4. Service stop still ends the wait at once.
5. **No change on the wire.** Same operations, same request keys, same reply keys. Both sides
   reject unknown keys today (`desktop_keys` on the portal, `TerminalReply.Parse` on the agent), and
   that strictness stays. Nothing under `agent/EndpointRuntime/` changes: the delivery probe, its
   2 second retry and its 8 second acceptance window are as they were.
6. No back-off on errors is added. A failed poll is followed by the next poll at the current rate.

Shape (names are binding, bodies are the builder's):

- `EndpointTerminalScheduler.Run(Func<CancellationToken, Task> claimOnce, int pollMilliseconds, CancellationToken shutdown)`
  stays, with today's behaviour, for the existing test.
- A new overload takes the cadence instead of a fixed number.
- `EndpointTerminalCadence` (new, in `agent/EightWestAgent/`): pure and testable with an injected
  monotonic clock, random source and active-session counter. Constants
  `ActiveMilliseconds = 2000`, `IdleMilliseconds = 10000`, `IdleJitterMilliseconds = 1000`,
  `RecentMilliseconds = 60000`. It records activity, and answers "how long until the next poll".
- `EndpointTerminalWorker.Run()` uses the cadence, fed by `peer.ActiveCount` and each
  `peer.RunOnce` result.

### 2.2 Portal

The portal treats the SYSTEM terminal as available when the service's presence row is newer than
15 seconds. With a 10 second idle poll that leaves no room for one lost request, so the SYSTEM
window becomes **35 seconds**. That survives two lost polls in a row: 3 × 10 s plus 5 s for slow
requests.

Only the SYSTEM service's presence row gets 35 seconds. The signed-in Companion (user context)
polls every 1.2 seconds and keeps 15 seconds. The older `policy_version = 1` readers
(`endpoint_shell.php`, `endpoint_shell_alert.php`, `desktop_sessions.php`, `desktop_service.php`)
and every `last_native_at` rule are not touched.

Every reader of the rule, and what it becomes:

| Reader | Today | After |
|---|---|---|
| `endpoint_terminal_alert_presence()` in `endpoint_terminal_alert.php` (Westy queue, diagnostics driver, alert-fix job reserve, parked-item resume) | 15 s | 35 s (always the service row) |
| `endpoint_terminal_tty_observed()` in `endpoint_terminal.php` (peer row and TTY marker row) | 15 s | 35 s when `$peer` is the service row, else 15 s |
| `endpoint_terminal_capabilities()` `expires_at` (`observed + 15`) | 15 s | `system`: observed + 35; `user`: observed + 15 |
| `endpoint_terminal_service()` presence check before a customer command is queued | 15 s | 35 s for `execution_context = system`, 15 s for `user` |

Shape:

- Two constants in `endpoint_terminal.php`: `ENDPOINT_TERMINAL_SYSTEM_PRESENCE_SECONDS = 35` and
  `ENDPOINT_TERMINAL_PEER_PRESENCE_SECONDS = 15`.
- One function, `endpoint_terminal_presence_seconds(int $tenant, int $agent, string $peer): int`,
  which answers 35 only when `$peer` is exactly `endpoint_terminal_presence($tenant, $agent, null)`
  and 15 for anything else. All four readers get their number from it. No reader keeps its own
  literal.
- The number in the SQL is one of those two integer constants, never a request value. Every query
  keeps its `tenant_id` predicate and goes through `tenant_query` as today.

Nothing else on the portal changes: no new reply state, no new operation, no migration, no config
key, no page, CSS or JS.

## 3. Checks the coordinator asked for

**A technician's wait.** The Terminal page is not affected (real-time path). On the Westy
diagnostics page, the first check sent to a computer that has been idle is picked up within about
10 seconds instead of 2. During that wait the step shows the tag it already shows today: `queued`,
then `start recorded`. Follow-on checks in the same conversation land inside the 60 second "recent"
window and are picked up within 2 seconds, as today. The proposal's separate "starting" answer is
therefore dropped: the page already says `queued`, and a new reply state or field would be rejected
by every agent in the field.

**Westy, AI fixes, saved scripts, alert fixes.** None of them wait on the server for the agent.
They queue an action and look again later. The windows that matter are all far wider than 10
seconds and none changes: 180 s for a staff or alert action to be claimed, 900 s for a customer
command, 20 s from claim to start (the agent starts at once after claiming), and a 30 s running
lease renewed about twice a second by progress frames. So nothing fails. The only slowdown is the
first action after idle, by up to 8 seconds. The automatic queue runs once a minute and does not
notice.

**A computer that just went offline** now counts as "terminal available" for up to 35 seconds
instead of 15. An action queued in that gap is not claimed and expires as `cancelled` after its
claim window, which is the path a 15 second gap takes today. Whether the computer is online at all
is a separate real-time check (`device_offline`) and is unchanged.

**Old agents (2 s) with the new portal.** No wire change, so they work as before and keep sending
60 requests a minute until they update. The saving arrives with 1.29.0.

**New agents with the old portal** (a portal rollback after 1.29.0 is out). The terminal still
works: a 10 second poll keeps a 15 second window fresh. One lost poll then shows the SYSTEM runtime
as offline for up to about 8 seconds; Westy parks the item and resumes it by itself. So: portal
first, and do not roll the portal back past this change once 1.29.0 is in the field.

**Many computers in step.** The loop is timer-driven and never re-times itself from a portal
answer, so a portal restart does not line computers up. A site-wide power-on can. The random
9 to 10 second wait is picked per wait, so computers that start together drift apart within a few
polls.

**Authentication and session checks.** Not touched. `require_agent`, the device checks, the
contract and key checks, fingerprints, delivery ownership, approval, claim, start and lease rules
are byte-for-byte the same. Presence is an availability hint for queueing, not a credential: every
claim and start still re-checks authority on its own.

## 4. What the tests must prove

Agent (`agent/EightWestAgent.Tests`, new file plus a registration line):

- A1. Idle waits are all between 9000 and 10000 ms, never above 10000, and vary.
- A2. A running session gives 2000 ms; after it ends, 2000 ms for 60 s, then idle.
- A3. `awaiting_approval`, `reconciled`, `busy`, `completed`, `cancelled`, `unknown` each start the
  recent window; `idle`, `unsupported` and a thrown poll do not.
- A4. **Measurement.** A simulated idle hour on a virtual clock: count the polls and print
  `terminal idle polls per hour: N (was 1800), P% fewer`. Assert at least 78 % fewer. A second
  simulated hour with one five-minute session prints its own line.
- A5. A session that starts during an idle wait is followed by a poll within 2 s.
- A6. The existing `TerminalScheduling` test passes unedited; shutdown during a 10 s wait settles
  promptly.

Portal (MySQL suites on the lab):

- P1. Service presence 34 s old: `endpoint_terminal_alert_presence` true. 36 s old: false, and the
  queue parks the item as `terminal_offline` (`westy_recipe_first_mysql_test.php` ages presence by
  30 s today and must age past 35).
- P2. `endpoint_terminal_tty_observed` for the service row: fresh at 34 s, null when either row is
  36 s old. For a Companion row the existing 16 s cases pass unedited.
- P3. `endpoint_terminal_capabilities`: `user` expires 15 s after observed (existing assertion,
  unedited), `system` 35 s.
- P4. `endpoint_terminal_service`: a system-context command is queued with service presence 34 s
  old and refused `terminal_offline` at 36 s; a user-context command is still refused at 16 s.
- P5. The SQLite fixture (`westy_admin_actions_sqlite_fixture.php`) rewrites the exact text
  `UTC_TIMESTAMP()-INTERVAL 15 SECOND`; it must keep translating whatever the readers now emit, and
  the SQLite suites that use it stay green.

Repository guard (`tests/repo`, new): reads the agent's idle constant and the portal's SYSTEM
window from source and fails unless `3 × idle + 5 s ≤ window`, so neither side can be changed alone.
It also fails if a SYSTEM reader in the three terminal files carries its own `INTERVAL … SECOND`
literal on `endpoint_shell_presence`.

Not proven by tests: the production request count. It is checked read-only after rollout (section 6).

## 5. Left out on purpose

- **A push through the real-time service.** The real-time socket can already wake an agent for a
  job (`command` frame, agents 1.27.0 and up), but nothing connects it to the terminal worker. A
  "poll now" nudge needs a new frame in the real-time backend, a send on the portal when an action
  is queued, and a handler in the agent: three components and their own release. It would remove
  the 10 second wait and allow a much slower idle poll, with polling kept as the fallback. Worth a
  slice of its own; not added here.
- **The second POST per tick.** Remembering the delivery probe's answer for a while would halve the
  remaining requests. It sits inside the delivery state machine, so it is not touched here.
- Error back-off, and the macOS and Linux agents (they do not use this endpoint).

## 6. Release

1. **Portal first**: `bash deploy/deploy.sh` from the merged commit. No migration, no config, no
   asset version bump. Check: the login page, then one Westy check on a dogfood computer runs to
   `completed`.
2. **Agent**: the agent half rides in 1.29.0, which is unsigned and waits for S5. No version bump.
3. After a 1.29.0 computer is live, read-only: its `endpoint_terminal.php` requests in the access
   log fall from about 60 a minute to about 13 while idle, and a Westy check on it still completes.

Rollback: `deploy.sh --rollback` is safe while no 1.29.0 agent is in the field. After that, fix
forward (section 3, "new agents with the old portal").

Help articles: none. Optional staff note: the first Westy check on an idle computer can show
`queued` for about 10 seconds.
