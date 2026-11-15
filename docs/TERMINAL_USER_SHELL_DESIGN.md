# PowerShell from Milepost without RustDesk: admin shell and user shell

Status: design, ruled on by the coordinator (§10). Builder: mp-shell. Base: `main` at `ab76df3f`.

> **Scope decision (Frank, 2026-11-15): "Admin shell only for now."** The user shell is deferred:
> `'user'` stays out of `mp_term_mode_roles()`, and no technician can open any shell. Everything in this
> document about the user shell (§2's second column, §7, the user-mode refusals) is the recorded design
> for when it is taken up again, not something being built now. The security work is NOT deferred,
> because it protects the admin (SYSTEM) shell: grant v2 on a per-agent terminal key, the agent's signed
> answer, the realtime hello v2 and the token rotation (§5, §6, §6.1). The capability that gates grant v2
> is the mode-neutral `terminal_v2`.

Frank's request (2026-11-15): "We need to be able to open a powershell in windows, as admin or not,
in milepost without having to use rustdesk." His permission ruling: "only admins can access the
admin shell and techs can access the non-admin". Reading used here: admins may open either shell,
technicians only the user shell.

## 1. What exists today

| Piece | What it does |
|---|---|
| `portal/public/terminal.php` + `assets/js/terminal.js` | Device picker and xterm.js console |
| `portal/public/terminal_open.php` | `open`: checks, audits `terminal_open`, mints grant + ticket, calls the RT backend `POST /svc-term-open`. `close`: audits `terminal_close` |
| `portal/lib/terminal_grant.php` | Grant (agent-verified, keyed from `agents.auth_token_hash`, 120 s) and ticket (backend-verified, keyed from `service_secret`, 60 s), bound by a shared session nonce |
| `realtime/backend/src/terminal.js` | Pairs browser `/term` socket with the agent session; parses the grant's shape, does not verify its HMAC |
| `agent/EightWestAgent/TerminalManager.cs` | Verifies the grant, spawns `powershell.exe -NoLogo -NoProfile` under ConPTY **as SYSTEM**; 2 sessions, 15 min idle, 2 h cap, all torn down on socket loss |

Defects this work fixes:

- **The SYSTEM shell is open to technicians.** `terminal_open.php`, `terminal.php` and `agent.php`
  (`$canTerminal`) all allow `admin` and `tech`. Frank's ruling makes the SYSTEM shell admin-only.
- **`terminal_action.php` is a dead side door.** Admin-only and behind `terminal.enabled`, it queues raw
  PowerShell/cmd jobs on any agent in the tenant without `agent.php`'s platform check. Nothing posts
  to it (no page, no JS). PR 1 deletes it together with `lib/terminal_panel.php`'s
  enqueue path if nothing else uses it.

## 2. The two modes

| | Admin shell (`system`) | User shell (`user`) |
|---|---|---|
| Runs as | `NT AUTHORITY\SYSTEM`, session 0 (today's behaviour) | The signed-in Windows user, **non-elevated**, in that user's session |
| Who may open | `admin` only | `admin` and `tech` |
| Agent capability | `terminal` (1.24.0+); `terminal_v2` (1.27.0+) for the signed open | deferred; needs `terminal_v2` too |
| Limits | unchanged: 2 sessions per device (both modes share the cap), 15 min idle, 2 h max, killed on socket loss | same |

## 3. Role gate, enforced on the server

The button is a convenience. The decision is made in three places, each of which refuses alone:

1. **`terminal_open.php`** takes `mode=system|user` (missing or unknown → 400). `system` requires
   `role === 'admin'` (403 otherwise); `user` requires `admin` or `tech`. The check runs before any
   ticket or grant is minted, and before the audit row.
2. **The grant binds the mode and the opener's role** (format in §5), so a grant minted for a
   technician's user shell can never be replayed or rewritten into a SYSTEM shell: the agent
   recomputes the HMAC over the mode field.
3. **The agent refuses** `mode=system` unless the grant's role is `admin`, and refuses a grant it
   cannot parse. Belt and braces against a portal bug.

`terminal.php` lists computers per mode the person may open; `agent.php`'s `$canTerminal` becomes
two flags (`$canSystemShell` admin-only, `$canUserShell` admin+tech) if the user shell is taken up.
Today there is one flag. Both pages compute them from one helper in `terminal_grant.php`
(`mp_term_allowed_modes(string $role): array`) so the page and the endpoint can't drift.

## 4. Typed confirmation, audit, recording

**Confirmation, checked on the server.** The open request carries `confirm`, which must equal the
computer's name (display name or hostname, case-insensitive, trimmed). `terminal_open.php` compares
it; a mismatch is 400 before anything is minted. The dialog text differs per mode:

- Admin shell: "This opens PowerShell as SYSTEM on <name>. Commands have full control of the computer.
  Type the computer name to continue."
- User shell: "This opens PowerShell as the person signed in to <name>, without admin rights. It runs as
  them, so they could find it in Task Manager, and programs running as them can see what you type.
  Type the computer name to continue." No notice appears on the user's screen in v1 (the same as the
  SYSTEM shell).

**Audit** (existing `audit()` rows; content is still never recorded):

- `terminal_open`: `mode=system|user cols=N rows=N` (written before minting, as today).
- `terminal_opened` (new, after the agent's signed ack, §6): `mode=… session=<WTS id> user=<DOMAIN\name>`
  for user mode; `mode=system` for system. The user name is limited to `[A-Za-z0-9 ._@\\-]`, 64 chars.
  It is the same fact the computer page already shows as "signed-in user".
- `terminal_close`: `mode=… reason=… duration=…` (closed reason vocabulary gains `no_user_session`,
  `ambiguous_session`, `user_is_admin`, `user_token_failed`, `mode_unsupported`, `ack_invalid`).

**Recording: none.** Keystrokes and output stay out of MySQL and logs, the same leak policy as
today. Keeping session recordings would be a new data-retention decision for Frank, not part of
this work.

## 5. Grant v2

```
v2.<agent_id>.<user_id>.<tenant_id>.<mode>.<role>.<snonce>.<exp>.<sig>
mode ∈ {system, user}    role ∈ {admin, tech}
sig = lowercase-hex HMAC-SHA256(term_key, ASCII of everything before the last dot)
term_key = HMAC-SHA256(key: config terminal.key_secret,
                       msg: 'milepost-term-v2|' + agent_id + '|' + agents.auth_token_hash)
key_id   = first 16 lowercase hex of SHA-256(term_key)
```

**Why a separate key (review of PR 2, 2026-11-15).** The v1 grant key, and the first v2 draft, came from
`sha256(agent token)`. The RT backend receives the agent's raw token in `hello`, so it could derive that
key and mint any SYSTEM grant or forge any proof. `term_key` instead comes from a portal-only secret that
the RT backend never sees, and it rotates with the agent token, with no migration.

- **Delivery:** only over HTTPS, in the bearer-authenticated heartbeat response, never over the realtime
  socket. The portal sends `terminal_key` when the agent's heartbeat does not report the current `key_id`.
  The agent keeps it in its machine-only `state.json`.
- **Confirmation without a migration (approved by the coordinator):** the agent reports
  `terminal_key_id` in each heartbeat. `heartbeat.php` stores the `terminal_v2` capability in the
  existing `capabilities_json` only when that id matches the agent's current `term_key`; otherwise it
  strips it. The portal mints v2 only for an agent whose stored capabilities include `terminal_v2`.
  The capability is mode-neutral on purpose: it gates how any shell is opened, the SYSTEM shell included.
- **Downgrade:** an agent that holds a `term_key` refuses v1 grants. Older agents (no key) keep v1:
  SYSTEM + admin only.
- With `terminal.key_secret` unset, the portal sends no key and mints only v1 (SYSTEM, admins); the
  user shell stays off. Setting it is one of Frank's switch-on steps.
- A test proves that a grant and a proof built from `sha256(token)` alone fail verification.
- The RT backend's `parseGrant` learns the 9-part v2 shape (it routes and pairs only; it still does
  not verify the HMAC). This is a backend change that must ship on the RT box before the portal mints v2.

## 6. How the agent proves which mode it ran

`term_open_ack` gains `proof` for v2 grants:

```
proof = hex HMAC-SHA256(term_key, 'ack.v2.<snonce>.<mode>.<wts_session>.<b64url(user)>')
```

The agent checks the user name against the audit charset before it starts anything (review item 5),
and the audit row base64url-encodes the user name so spaces are unambiguous (review item 4).
If the `/svc-term-close` call is not confirmed, the portal writes a `terminal_close_unconfirmed` audit row. The RT backend also closes any session
that has no browser attached once the ticket's lifetime (60 s) has passed, so an orphan cannot hold a slot.

The backend passes `mode`, `session`, `user` and `proof` back in the `/svc-term-open` answer untouched.
`terminal_open.php` recomputes the proof with the agent's key; if it is missing, wrong, or the mode
differs from the one requested, it asks the backend to close the session (`POST /svc-term-close`, new,
service-signed), audits `terminal_close reason=ack_invalid`, and never returns the ticket. So the
browser only ever reaches a shell whose mode the agent itself signed for. The RT backend sees the agent
token but never `terminal.key_secret`, so it cannot derive `term_key` and cannot forge a grant or a proof.

### 6.1 Still open: the RT backend can ask for the key (re-review of PR 2, 2026-11-15)

The RT backend receives each agent's **raw bearer token** in `hello`. With that token it can call the
portal's heartbeat as the agent, leave out `terminal_key_id`, and be handed `terminal_key`. So the
per-agent key alone does not close the finding: whoever holds an agent's bearer token can act as that
agent towards the portal, and a token the backend captured earlier stays valid.

**Switch-on is blocked until this lands. `terminal.key_secret` stays unset until then**, so no key is
delivered and no v2 grant is minted; only the SYSTEM shell on the v1 grant is reachable, for admins.

The fix ships with the agent work (PR 3):

- **RT hello v2:** the agent sends `agent_uid` and `rt_cred = HMAC-SHA256(key: raw sha256(token),
  'milepost-rt-hello-v1|' + agent_uid)`, never the raw token. (The uid, not the integer id: the agent knows
  its GUID, and `agents.agent_uid` is unique.) The RT backend forwards the pair to `verify_agent.php`, which
  recomputes it from the stored `auth_token_hash` and compares with `hash_equals`; an unknown uid and a
  wrong credential get the same answer. A rotated agent is refused on the raw-token path. No migration.
- **Token rotation:** on first start with the new version the agent rotates its bearer token over HTTPS,
  so any token the backend may have captured stops working. `term_key` follows the new `auth_token_hash`.
- **Key delivery only after rotation:** the portal hands out `term_key` only to an agent that has rotated
  on the new version, recorded by the rotation endpoint itself, not by the agent's own claim.
- **Old agents** keep the raw-token hello and never get v2 or a key.
- **Rotation is one re-enrollment** through `enroll.php`, with the enrollment key from the registry (the one
  credential the RT backend never sees). The marker is `token_rotated_v2` in `capabilities_json`, written
  only by `enroll.php` for agent 1.27.0+, dropped from an agent's own heartbeat claim and kept when stored.
  If the key is expired or inactive (for example the per-approval keys mp-autoinstall issues), rotation and
  the agent's 401 recovery fail closed: the agent keeps its current token and is never handed the terminal
  key. It logs a plain line and tries again on the next start.
- **Order:** the portal (`verify_agent.php`) and the RT box must accept hello v2 before agent 1.27.0 ships,
  or 1.27.0 agents fall back to HTTPS polling until they do.
- **The marker can be taken back.** It is revoked when a heartbeat reports a version below 1.27.0 (an older
  build sends its raw token to the RT backend again), and when a raw-token hello arrives that carries the
  agent's current token (that token has now reached the backend). A hello-v2 agent without the marker is
  told `rotate_token` in its heartbeat response and re-enrolls again; it retries at most once an hour and
  logs whether the portal refused the key or could not be reached. A wrong hello-v2 credential changes
  nothing, so it cannot be used to strip an agent's marker.
- **Key bootstrap.** A new agent advertises `terminal_v2_capable` from the start. The portal sends the
  terminal key to an agent that is capable and carries the marker whenever the reported `terminal_key_id`
  is missing or wrong. `terminal_v2` is stored only with the current key id, and that stored capability
  (with the marker) is what a v2 grant is minted on. `terminal_v2_capable` proves nothing.
- **The heartbeat response carries the integer `agent_id`,** so the agent can check that a grant names it
  (the agent otherwise knows only its GUID).
- **What a database read gives away.** `rt_cred` is computed from `agents.auth_token_hash`, so anyone who can
  read that column can forge a realtime hello for that agent (connect as it on the realtime channel). They
  still cannot call the portal's agent endpoints, which need the token itself, and with #974 a realtime
  connection cannot choose what a computer runs. No pepper is added for now; a database read is already
  outside what this design defends against.
- **Follow-up, not built:** job results still return through the realtime backend (`cmd_result` →
  `job_result.php`). A hostile backend could misreport a result. Moving results to HTTPS is recorded here
  as a later change; it matters far less than choosing what runs.
- **The agent's data folder** (`%ProgramData%\8WestIT\Agent`, which holds the token) is set to SYSTEM and
  Administrators only, and verified, at every service start.

A close is matched to its own open by a session reference (a one-way label of the session nonce carried
in the `terminal_open` row), not by "this person's latest open", so two sessions on one computer cannot be
mislabelled.

### 6.2 Before agent 1.27.0 is rolled out (final review of PR #969, 2026-11-15)

- **A computer that can never rotate must not block its site.** Its enrollment key may be a one-time
  client-portal key, expired, turned off, or belong to a client the computer was moved away from. A
  re-enrollment that presents the bearer token the portal holds for its `agent_uid` is a rotation.
  When the portal refuses one, it records `token_rotation_refused` (`reason=<code>`) on that computer
  in the activity trail, and does not count it toward `enroll.php`'s per-address limit. Past six
  refusals in ten minutes a further refusal is answered 429 and not recorded. Nothing is refused
  before the enrollment key has been evaluated, so a request whose key is accepted is never held
  back: a leaked old token cannot be used to block the real computer's rotation. The computer page
  shows the reason. The heartbeat keeps sending `rotate_token` while a rotation is owed (a refusal on
  record never silences it); the agent remembers the request until a rotation succeeds and paces its
  own attempts, an hour apart and doubling to a day while it keeps being refused. The agent spreads
  its first rotation attempt over fifteen minutes.
- **A token the portal has replaced is never put back.** If the agent cannot write the new token, it
  keeps it in memory, uses it at once, and retries the save every cycle. Until it is saved, the
  agent does not update or restart itself, so a restart cannot load the replaced token from disk.
- **`state.json` is protected whenever it holds a secret** (the bearer token or the terminal key), so a
  failed data-folder lock cannot expose a fresh token.
- **The realtime backend keeps a hello v2 verify result for 60 seconds**, not 300
  (`VERIFY_CACHE_TTL_V2_SECS`). So a hello v2 credential retired by a rotation is refused on a NEW
  connection within a minute. Two limits remain: a raw-token (v1) verify result is still kept for
  300 seconds, and a socket that is already open is not checked again after a rotation; it lasts
  until it closes. The cache holds at most `VERIFY_CACHE_MAX_ENTRIES` results.
- **A terminal delivery request runs on its own thread.** It used two thread-pool threads for up to
  three seconds; on a two-processor computer that starved the pool and added about a second between a
  delivery's two polls, against an eight-second window. One pool thread still watches the request's
  deadline.

## 7. Starting the user shell (agent)

The agent service runs as SYSTEM in session 0. Running ConPTY there with the child moved into the
user's session would leave a SYSTEM-owned `conhost` serving a user-level client across sessions:
an elevation surface, and not a supported shape. So the user shell gets **its own small host process
in the user's session**:

1. **Pick the session** (`WTSEnumerateSessions`):
   - the active console session (`WTSGetActiveConsoleSessionId`) if it is `WTSActive` with a user;
   - otherwise the single `WTSActive` session with a user (one RDP user, no console user);
   - none → refuse `no_user_session` ("Nobody is signed in to this computer"); several active and none on
     the console → refuse `ambiguous_session` ("Several people are signed in; this version opens only the
     console session"). Disconnected and locked-out sessions are not used. A locked console is still
     `WTSActive` and is used: the person is signed in.
2. **Get the token**: `WTSQueryUserToken(session)` (SYSTEM holds `SeTcbPrivilege`). This returns the
   user's filtered token when UAC is on. Then `GetTokenInformation`:
   - `TokenElevation` says elevated (UAC off, or the built-in Administrator) → refuse `user_is_admin`.
     Never touch `TokenLinkedToken`.
   - `TokenElevationType == Limited` means the user is a local admin with UAC filtering. UAC is not a
     security boundary (Microsoft's own position; scripted bypasses exist), so a technician in that shell
     could reach admin. **Proposed rule: refuse `user_is_admin` when the grant's role is `tech`; allow it
     when the role is `admin`** (they could open SYSTEM anyway). **This is the ruling I most need.**
3. **Start the host**: `CreateProcessAsUser(token, "<agent dir>\EightWestAgent.exe --term-host", …)` with
   `CreateEnvironmentBlock(token)`, working directory = the user's profile, `lpDesktop = winsta0\default`,
   `CREATE_UNICODE_ENVIRONMENT | EXTENDED_STARTUPINFO_PRESENT | CREATE_NO_WINDOW`, and
   `PROC_THREAD_ATTRIBUTE_HANDLE_LIST` holding exactly two anonymous pipe ends (no other handle is
   inherited). The exe is the signed agent binary in Program Files, so the user cannot replace it.
   The host is put in a job object with `KILL_ON_JOB_CLOSE`, so the agent's teardown kills the whole tree.
4. **Inside the host** (running as the user, in their session): `CreatePseudoConsole` +
   `powershell.exe -NoLogo -NoProfile`, relaying over the two pipes with a fixed frame:
   `[type:1][len:4 LE][payload]`, types `data`/`resize`/`exit`, `len ≤ 65536`. The agent treats every byte
   from the host as untrusted (the user owns that process): it checks frame bounds, forwards only
   `term_out` data, and tears the session down on any malformed frame.
5. Teardown, idle, max-age and socket loss work as today: the agent kills the job object.

What the user can do: they own the host and shell processes, so they could find and end them in Task
Manager, and anything typed there is visible to programs running as them. The confirmation text says so.
Technicians should not type passwords into a user shell.

**Host mode rules (ruling 2):** `--term-host` is checked first in `Main`, before any service, config or
logging code. It reads nothing from the agent's data directory (no auth token, config or logs), opens
no network connection, and talks only over the two inherited pipe handles; if they are not valid pipes
it exits. The agent's token and config files are ACL'd to SYSTEM and Administrators only (a test pins
this), so a user who starts `--term-host` themselves gets nothing but their own shell.

Fallback considered and rejected: ConPTY in session 0 + `CreateProcessAsUser` into the user's session
(simpler, but the cross-session SYSTEM `conhost` above).

## 8. Why the live terminal is off, and what turns it on

Read-only checks on 2026-11-15:

- `https://rt.8westit.com/healthz` answers `ok:true`, **13 agent connections**, `portal_reachable:true`,
  uptime about 22 days. The backend is up and agents are connected.
- The portal's `rt_enabled()` reads `config.php` → `realtime.enabled`. Production says no, so
  `terminal_open.php` answers 503 and `agent.php` hides the button: hence 0 opens in 30 days. Agents
  stay connected because they keep the realtime URL they were given earlier (heartbeat stops advertising
  it while the switch is off).
- I could not read production `config.php` (reading it was refused, correctly). Not yet verified: that
  `service_secret` is set, that `term_ws_url` is present, and that the RT box runs a backend with
  `terminal.js` (`/svc-term-open`, `/term`). The RT box has no git and has had mixed source before.

Turning it on is a `config.php` feature switch, so it is Frank's: `realtime.enabled = true` (plus
`term_ws_url`). That also turns on real-time job dispatch and presence, not just the terminal. The
exact steps go in the last PR, for the coordinator.

## 9. Work plan

| PR | Content |
|---|---|
| 1 | SYSTEM shell admin-only on the server (`terminal_open.php`, `terminal.php`, `agent.php` `$canTerminal`), shared `mp_term_allowed_modes()`, server-checked typed confirmation, `mode` in audit; delete `terminal_action.php`; tests |
| 2 | Grant v2 + signed ack in the portal and the RT backend (`parseGrant`, `/svc-term-close`); tests |
| 3 | Realtime hello v2 and one-time token rotation (portal, RT backend, agent); the agent's registry key ACL (separate PR) |
| 3b | Agent: fetch the terminal key over the heartbeat, verify v2 grants for `system`, sign the answer, refuse v1 once a key is held; `terminal_v2` capability |
| deferred | User shell (agent `--term-host`, session pick, token checks, framing) and the mode picker: Frank, 2026-11-15 |
| 5 | Switch-on steps for the coordinator (not run by me) |

## 10. Security ruling (coordinator, 2026-11-15): approved as written, with these conditions

1. Limited admin (UAC filtering) as the signed-in user: refuse `user_is_admin` for role `tech`, allow for
   role `admin`. Never the elevated or full token, never `TokenLinkedToken`. Unit tests cover the decision
   table: elevation type × role, and elevated user × either role.
2. `--term-host` in the signed agent exe: approved under the host mode rules in §7.
3. User name in the `terminal_opened` audit row: approved, with the character set and 64-character limit.
4. Typed confirmation = the computer name for both modes: approved, with the wording in §4.

Also ruled:
- v1 grants stay accepted by new agents, as system + admin only, and are minted only for admins.
- The RT backend change (`parseGrant` v2, `/svc-term-close`) is live on the RT box before the portal mints
  v2. PR 2 lists the exact backend files and a check (`/svc-term-close` without a signature → 401).
  Deploying the RT box is a coordinator release step.
- `realtime.enabled` also turns on real-time dispatch and presence, so switching on goes to Frank with
  the PR 5 steps.
