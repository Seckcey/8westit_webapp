# Phase 6.4 — Real-Time Interactive Terminal (ConPTY over milepost.v1)

**Status: SPEC, implementation-ready.** Extends the live `milepost.v1` WSS channel
(realtime/PROTOCOL.md, realtime/PHASE1-SPEC.md) with an interactive terminal between a
portal browser and a Windows agent. Precedence rule from PROTOCOL.md stands: if anything here
disagrees with the SPEC/PROTOCOL on existing messages, the SPEC/PROTOCOL wins; every message type
introduced here is NEW and additive. The HTTPS polling channel and existing job flow are
untouched, and a missing/failed terminal never degrades anything else (constraint 3's spirit:
terminal failure is terminal-only).

## 0. What this is / is not

- **Is:** an interactive character-mode shell (PowerShell) on a managed Windows device, streamed
  live to an authorized portal user via the existing RT backend. Same trust boundaries as the
  rest of milepost.v1: the backend holds no DB credentials and no long-lived secrets; the portal
  authorizes every session open; the agent executes only after a portal-signed grant.
- **Is not (v1):** session recording to MySQL, file transfer, Linux/macOS terminals (agent-side
  ConPTY is Windows-only), multi-user attach, or terminal-over-polling fallback (a dead WSS
  channel means no terminal, honestly reported — never silently degrading to something slower).

## 1. Message types (new, additive to PROTOCOL.md §4)

All use the §3 envelope. Byte payloads are **base64 in `d.data`** (frames stay UTF-8 text JSON).

### Backend → Agent
| `t` | `d` | Notes |
|---|---|---|
| `term_open` | `{sid, cols, rows}` | Open a ConPTY session id `sid` (uuid) at the given size. Agent replies `term_open_ack`. Requires the portal-granted token carried in `d.grant` (§3). |
| `term_in` | `{sid, data}` | stdin bytes (base64). Fire-and-forget (`id:null`). |
| `term_resize` | `{sid, cols, rows}` | Resize the pseudo-console. |
| `term_close` | `{sid, reason}` | Backend-initiated close (user closed tab, idle timeout, portal revoke). |

### Agent → Backend
| `t` | `d` | Notes |
|---|---|---|
| `term_open_ack` | `{sid, accepted, reason?}` | `ref` = the `term_open` id. Reasons: `unsupported`, `grant_invalid`, `busy`, `conpty_failed`. |
| `term_out` | `{sid, data}` | stdout bytes (base64), chunked ≤ 32 KB decoded per frame. Fire-and-forget. |
| `term_close` | `{sid, reason, exit_code?}` | Agent-initiated (shell exited, error, socket teardown). |

### Backend ⇄ Browser (new WSS route `/term`)
| Direction | `t` | `d` |
|---|---|---|
| Browser → Backend | `term_hello` | `{ticket}` — first frame, auth (§3). Never in the URL (same rule as agent `hello`). |
| Backend → Browser | `term_ready` | `{sid, cols, rows}` after the agent's `term_open_ack accepted:true`. |
| Browser → Backend | `term_in` / `term_resize` | relayed to the agent. |
| Backend → Browser | `term_out` / `term_close` | relayed from the agent. |
| Backend → Browser | `error` | existing vocabulary: closed with PROTOCOL §7 codes (`4401` bad/expired ticket, `4404` agent offline, `4409` busy). |

Unknown `sid`, frames for a session the browser doesn't own, or binary frames → close per
existing §3/§7 rules. Frame size cap stays 256 KB (term_out chunks are far under it).

## 2. Agent side (`agent/EightWestAgent/TerminalManager.cs`, new)

- ConPTY via P/Invoke: `CreatePseudoConsole` (kernel32), pipes via `CreatePipe`, shell =
  `powershell.exe -NoLogo -NoProfile` launched with `PROC_THREAD_ATTRIBUTE_PSEUDOCONSOLE`.
  Requires Windows 10 1809+; anything older → `term_open_ack accepted:false reason:"unsupported"`.
- One session per `sid`; max **2 concurrent** sessions per agent (single-flight for opens;
  `busy` beyond that). Sessions run as the service account (SYSTEM), same as jobs.
- Output pump: async read thread → base64 chunks (≤ 32 KB decoded) → `term_out` frames over the
  existing RealtimeClient socket send gate (frames interleave safely with `metrics` etc.).
- Input: `term_in` → decode → write to the ConPTY input pipe. `term_resize` → `ResizePseudoConsole`.
- Lifecycle: process exit or pipe EOF → `term_close{reason:"shell_exited", exit_code}`.
  **Socket teardown kills every session** (no orphan SYSTEM shells): on RealtimeClient
  disconnect, all sessions close with `reason:"socket_lost"` and the ConPTY processes are killed.
  Idle timeout 15 min (no `term_in`) → close `reason:"idle"`. Hard cap 2 h → `reason:"max_age"`.
- The grant (§3) is validated before any ConPTY work: wrong/expired → `grant_invalid`, nothing
  spawned.
- Pure seams for tests: frame (de)chunking, base64 round-trip, grant-shape validation, close
  reason mapping, cap enforcement. ConPTY itself is covered by a smoke test that opens a session
  running `cmd /c echo` and asserts the byte stream (skipped on non-Windows build hosts).

## 3. Authorization (grant + ticket, both short-lived, portal-minted)

- **Portal page** `portal/public/terminal.php`: admin/tech only, tenant-scoped agent picker,
  agent must be RT-online (`rt_agent_online($id, $tenant)`). Open = POST+CSRF → audit
  (`terminal_open`, user+agent) → mints:
  - a **grant** the AGENT can verify. The agent never sees `service_secret`, so the grant is
    rooted in the one secret all three parties hold — `SHA-256(raw bearer token)`, which the
    portal stores as `agents.auth_token_hash` and the agent recomputes from its own token:
    `grant_key = HMAC-SHA256(key: token digest, msg: 'milepost-terminal-grant-v1')`;
    `grant = 'v1.<agent_id>.<user_id>.<tenant_id>.<snonce>.<exp≤120s>' + '.' +` lowercase-hex
    HMAC-SHA256 over the ASCII payload. The portal hands it to the backend with the open
    request; the backend puts it in `term_open.d.grant` (it only shape-checks — as a
    service-sign-guarded portal-only caller it needs no key of its own); the agent verifies
    HMAC+expiry BEFORE any ConPTY work. The agent never opens a shell for an ungranted
    request. The `snonce` rides inside the grant signature, binding grant↔ticket.
  - a **ticket** the BACKEND can verify (b64url-JSON envelope, HMAC under a key derived from
    `service_secret` via `'milepost-terminal-v1'`, bound to `{agent_id, tenant_id, snonce,
    exp≤60s}`) given to the browser; the browser's `term_hello` presents it; the backend
    verifies HMAC locally (it already shares `service_secret` with the portal) and pairs the
    browser socket to the pending session on the shared `snonce`. It never calls the portal
    per keystroke.
- Terminal open requires the same role+tenant checks as running a script on the device. No new
  config gate: if the RT channel is configured, terminal is available; the page shows an honest
  "agent offline" otherwise.
- No keystroke/output persistence: `term_in`/`term_out` bytes NEVER touch MySQL or backend disk
  logs. Open/close audits record user, agent, duration, close reason — never content.

## 4. Backend (`realtime/backend/src/terminal.js`, new; server.js wires routes)

- New WSS route `/term` (browser side) alongside `/agent`; same subprotocol `milepost.v1`.
- Session registry: `{sid → {agentSocket, browserSocket, grantExp, idleTimer, openedAt}}`,
  in-memory only (source-of-truth principle — nothing rebuildable needed after a wipe).
- Relay: `term_in/term_resize` browser→agent after ticket+ownership check; `term_out/term_close`
  agent→browser after sid ownership check. Malformed/oversized → close, per §3 rules.
- On either socket's close: close the paired session honestly (both sides get `term_close`).
- Portal open call: new signed service route `POST /svc-term-open` mirroring the existing
  portal⇄backend signing (`serviceSign.js`), body `{agent_id, grant, cols, rows}` → resolves to
  the agent's live socket or 404 → emits `term_open` → resolves when `term_open_ack` arrives
  (10 s timeout → `conpty_failed`/offline honesty).
- Tests: ticket HMAC verify + grant shape-parse (match portal's PHP construction byte-for-byte), ownership
  enforcement, idle/max-age timers, relay fan-in/out, close propagation. Existing backend test
  suite stays green.

## 5. Portal page + JS

- `terminal.php` (admin/tech, tenant-scoped): device card grid of RT-online Windows agents,
  "Open terminal" → xterm.js pane (xterm via existing asset pipeline; if not vendored yet, vendor
  pinned xterm.js + xterm.css under `portal/public/assets/vendor/xterm/` with integrity comment).
- `portal/public/assets/js/terminal.js`: WSS to `wss://rt.8westit.com/term`, `term_hello` with
  the minted ticket, xterm attach, resize observer → `term_resize`, page unload → explicit close.
- All markup escaped via `e()`, CSRF on open, audits per §3. The page states plainly that
  sessions are not recorded.

## 6. Failure honesty (v1 contract)

| Condition | User sees |
|---|---|
| Agent offline / no RT socket | "agent offline" before any ticket is minted |
| Grant expired (user sat on the page) | `grant_invalid` → "session grant expired, reopen" |
| Agent too old for ConPTY | `unsupported` → "agent too old for terminal (needs ≥1.24.0)" |
| 2 sessions already open | `busy` |
| Socket drops mid-session | xterm shows `term_close reason=socket_lost`; reconnect does NOT resume |

## 7. Versioning + rollout

- Agent 1.24.0 (TerminalManager). Capabilities: add `terminal` to the agent's advertised
  capability set (the version-pinned compile-time constant), so the portal can gate the button
  honestly instead of trying and failing.
- No DB migration. No jobs ENUM change. No polling-path change.
- Deploy order: portal+backend first (they tolerate absent terminal support), agent 1.24.0 via
  the normal signed-MSI chain.

## 8. Tests

- Agent: pure seams + ConPTY smoke (§2); all existing 821 assertions stay green.
- Backend: terminal.js unit tests + integration relay test with a fake agent socket (§4).
- Portal: `php -l` all touched; repo JS guards for the new page (auth, escaping, no-content-
  logging invariant asserted statically), following `tests/repo/westy_diagnostics_ui.test.js`.
- Protocol: PROTOCOL.md §4 gains the §1 tables verbatim; a contract test
  (`tests/repo/`) pins the new type names against the backend's allowed set.
