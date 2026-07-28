# Phase 1 — Real-Time Compatibility Boundary

**Status:** Descriptive. **This document changes nothing.** It records the architecture that exists at
commit `5a468f5`, and marks what is implemented versus what is verified in production.
**Produced:** 2026-07-12, Phase 1A documentation-and-test-only sprint.

> **Phase 1: Real-Time Foundation and Core Hardening.** Significant Phase 1 functionality has already been
> implemented in code and exercised in production, while verification, documentation, architectural
> consolidation, security hardening, and rollout controls remain in progress.

**Mission Control is not part of this architecture.** It is a separate product. It is **not** in the command
path, **not** in the result path, and **not** a trust participant here. It appears in this document only to be
excluded.

---

## 1. The three channels

Real-time is **purely additive**. The HTTPS polling channel is the always-on floor and is never removed.

```
   ┌────────────────┐                                        ┌──────────────────────────────┐
   │  .NET Agent    │   (1) HTTPS POLL  — the floor          │   PHP Portal (HostGator)     │
   │  EightWestAgent│──────────────────────────────────────► │   MySQL = SOURCE OF TRUTH    │
   │  net48, 1.6.0  │   enroll / heartbeat / jobs / result   │   /api/*.php     (agent auth)│
   │                │                                        │   /api/svc/*.php (svc auth)  │
   │                │   (2) WSS — real-time, OPTIONAL        └──────────────────────────────┘
   │                │═════════════════╗                                  ▲
   └────────────────┘                 ▼                                  ║ (3) HTTPS + HMAC
                          ┌──────────────────────────────┐               ║  X-Milepost-Sign
                          │  milepost-rt (Node + ws)     │═══════════════╝
                          │  in-memory presence/metrics  │
                          │  NO DATABASE DRIVER          │
                          └──────────────────────────────┘

   ┌───────────────────────────────────────────────────────────────────────────────────────┐
   │  Mission Control — SEPARATE PRODUCT. NOT in the command path. NOT in the result path.  │
   │  Read-only consumer of summaries only. Never writes. Never actuates a device.          │
   └───────────────────────────────────────────────────────────────────────────────────────┘
```

1. **Agent ⇄ Portal (HTTPS polling)** — the existing, always-on floor. **Never removed.**
2. **Agent ⇄ milepost-rt (WSS)** — the additive real-time channel. Optional. Degrades to (1).
3. **milepost-rt ⇄ Portal (HTTPS + HMAC)** — the **only** path by which live data reaches MySQL.

---

## 2. Trust boundaries

| Boundary | Credential | Verifier | Evidence |
|---|---|---|---|
| Agent → Portal | Bearer token; portal stores only `sha256(token)` in `agents.auth_token_hash`, filtered `is_archived = 0` | `authenticate_agent()` | `portal/lib/auth.php:120-136` |
| Agent → RT backend | The **same** bearer token, sent inside the first `hello` frame — **never in the URL** (no proxy-log leakage) | Backend has no DB → delegates to `POST /api/svc/verify_agent.php`, caches on `sha256(token)` | `agent/EightWestAgent/RealtimeClient.cs:530-542`; `realtime/backend/src/wsAuth.js:57-101`; `realtime/PROTOCOL.md:58-60` |
| RT backend ⇄ Portal | Static secret header **plus** HMAC-SHA256 signature | `require_service()` | `portal/lib/svc_auth.php:19-65` |
| Browser → Portal | PHP session cookie `EIGHTWEST_RMM` + CSRF | `require_login()` / `csrf_check()` | `portal/lib/auth.php` |
| **Mission Control → Milepost** | **An existing read-only database connection to Milepost source data.** It is **live and load-bearing** and must remain operational. **Read-only, always:** no write permission, and **no job-creation, command, remote-action, or autonomous-remediation path.** Milepost must not change its DB user, grants, connection method, integration path, or the meanings of the fields it consumes. | The database grant itself (read-only) | `CLAUDE.md` → *Mission Control protection rules*; `docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md` |

> **Correction (2026-07-13).** This row previously read **"None. No path exists in this architecture."**
> **That was factually wrong and is withdrawn.** A read-only Mission Control database connection to Milepost
> exists today. Recording it as non-existent is how a live consumer gets broken by a schema change nobody
> thought could affect anything. It also cited identity-record §7 — the bullet that has itself been
> withdrawn and now says the opposite.

**Service-auth scheme** (defense in depth — HostGator can strip `Authorization`, so the HMAC is the real check):

```
X-Milepost-Service:   <64-hex shared secret>        # constant-time compared
X-Milepost-Timestamp: <unix seconds>                # replay window ±300 s
X-Milepost-Nonce:     <uuidv4>                      # single-use, table service_nonces
X-Milepost-Sign:      hex HMAC-SHA256( secret,
                        METHOD "\n" PATH "\n" TS "\n" NONCE "\n" sha256(body) )
```
— `portal/lib/svc_auth.php:26-57`; `realtime/backend/src/serviceSign.js`.
The backend holds **no DB credentials** — only this secret.

---

## 3. The `milepost.v1` wire protocol

**Version is pinned at the WebSocket handshake, not in the envelope.** There is no `v` field.

| Property | Value | Evidence |
|---|---|---|
| Subprotocol | `Sec-WebSocket-Protocol: milepost.v1` — **required**; the server echoes it | `realtime/backend/src/protocol.js:20`; `src/server.js:60-63` |
| Missing/wrong subprotocol | `handleProtocols` returns `false` → handshake rejected; a mismatch that slips through → close `1002` | `src/server.js:60-63, 75-78` |
| Frames | UTF-8 **text**, exactly one JSON object per frame. Binary → close `1003` | `src/connection.js:111` |
| Frame cap | 256 KB (`MAX_WS_PAYLOAD_BYTES`) → oversize closes `1009` | `.env.sample:15`; `src/connection.js:29` |
| Envelope | `{ "t":<type>, "id":<uuid|null>, "ts":<unix-sec>, "ref":<uuid|null>, "d":{} }` | `src/protocol.js:80-89` |

**Envelope validation** (`decode()`, `src/protocol.js:113-149`) rejects only structural failures — non-JSON,
non-object, array, or a missing/empty string `t`. Everything else parses.

**Forward compatibility — mandatory, and implemented:**

- **Unknown `t` values MUST be ignored, never crash.** `decode()` deliberately does *not* reject an unknown
  type (`src/protocol.js:105-111`); the dispatcher ignores it.
- **Unknown fields inside `d` MUST be ignored.** `d` is passed through as-is.
- `ts` is **advisory only — never used for authorization** (`src/protocol.js:12`).

**Message catalog** — agent→backend: `hello`, `metrics`, `cmd_ack`, `cmd_result`, `event`, `pong`, `bye`.
Backend→agent: `welcome`, `command`, `set_metrics_interval`, `ping`, `cmd_result_ack`, `error`.
(`src/protocol.js:23-41`.)

**Close codes** (`src/connection.js:27-33`):
`1000` normal/bye · `1002` protocol · `1003` binary · `1009` too large · `1011` internal/portal-unreachable ·
`4401` auth failed (**stop WS, keep polling**) · `4408` no `hello` within the deadline · `4409` duplicate
connection (the **older** socket is closed).

---

## 4. Command idempotency and canonical `job_id`

**`jobs.id` — minted by MySQL `AUTO_INCREMENT` — is the canonical, end-to-end idempotency key.**
The RT backend cannot mint job ids; it has no database. It only carries a portal-minted id.
— `portal/public/api/svc/job_create.php:62` (`lastInsertId()`); `portal/db/schema.sql:107`.

**No double execution.** Two independent, layered mechanisms:

**(a) Portal-side — structural.** An RT job is created **already claimed**:

```sql
-- dispatch = 'realtime'  →  job is minted RUNNING, not QUEUED
INSERT INTO jobs (... status, picked_at, delivered_via)
VALUES (..., 'running', NOW(), 'realtime');            -- job_create.php:44-51
```

The polling GET only ever claims `queued`, with an atomic compare-and-set:

```sql
SELECT id, job_type, payload FROM jobs
 WHERE agent_id = ? AND status = 'queued' ORDER BY id ASC LIMIT 1;
UPDATE jobs SET status = 'running', picked_at = NOW()
 WHERE id = ? AND status = 'queued';                   -- jobs.php:42-53  (0 rows ⇒ someone else won)
```

So an RT-dispatched job is **structurally invisible** to the poller. The CAS also protects two concurrent
pollers from each other.

**(b) Agent-side — defensive.** `AgentState.SeenJobIds`, an on-disk LRU (cap **256**):
`HasSeenJob(jobId)` / `MarkJobSeen(jobId)` — `AgentState.cs:100,105,208-223`.
The RT path marks a job seen **before** executing it (`RealtimeClient.cs:464-481`), so if the same `job_id`
also reaches the poller, `Worker.DrainJobs` recognizes it, **re-reports the cached result instead of
re-running** (`Worker.cs:504-544`). Additionally, both paths acquire the **same** `JobRunner.ExecGate`
`SemaphoreSlim(1,1)` (`JobRunner.cs:24`), so two SYSTEM shells can never overlap.

> **Test-coverage caveat, stated honestly:** mechanism **(a)** is enforced in SQL and is covered indirectly by
> the RT suite. Mechanism **(b)** — the agent-side LRU and `ExecGate` — has **no automated test coverage at
> all** at `5a468f5`, and cannot get any without adding a test seam to runtime code. Phase 1A documents this
> rather than fixing it. See `docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`.

---

## 5. Result acknowledgement, and why no result is lost

Two-phase ownership:

1. Agent executes and sends `cmd_result`.
2. Backend **first** persists to the portal (`POST /api/svc/job_result.php`), and **only on success** sends
   `cmd_result_ack`. If the portal write fails, it **does not ack** — deliberately.
   — `realtime/backend/src/dispatch.js:93-147`.
3. The agent holds the result in its outbox until acked, or until `RESULT_FALLBACK_GRACE_SECS` (default 30 s)
   elapses — then it writes the result via the normal REST path `POST /api/jobs.php`.
   — `.env.sample:16`; `Worker.cs:320` (`DrainResultOutboxViaRest`, "safe whether WS is up or down").

The eventual double-write is **safe** because `job_result.php` is idempotent by `job_id`:

```php
UPDATE jobs SET status=?, ... WHERE id=? AND agent_id=? AND status IN ('queued','running');
$already = $stmt->rowCount() === 0;   // 0 rows ⇒ already terminal ⇒ no-op
// responds 200 {ok:true, already:true} — a repeat delivery is never an error
```
— `portal/public/api/svc/job_result.php:29-35,50`.

---

## 6. Failure modes and polling continuity

**The guarantee: polling never stops.** `Heartbeat()` and `DrainJobs()` run **unconditionally** on every
main-loop cycle — there is no gate on RT state (`Worker.cs:312-315`). RT startup failure is caught and
swallowed: *"Realtime start failed (polling continues)"* (`Worker.cs:178`). `RealtimeClient` states the
invariant in its own header: *"this class NEVER stops polling and NEVER executes a job that the poller could
also claim twice"* (`RealtimeClient.cs:24-26`).

| # | Failure | Behavior | Evidence |
|---|---|---|---|
| A | **RT backend down / unreachable** | Agent keeps heartbeating and polling jobs over HTTPS. `last_seen_at` — the truth — stays fresh. Dashboard degrades to "last seen" instead of live metrics. Reconnect with randomized backoff (base 5 s → cap 60 s; after 10 failures cap → 5 min). | `Worker.cs:312-324`; `realtime/PROTOCOL.md:456-483` |
| B | **RT command undeliverable** (agent offline at "Run now") | `/internal/dispatch` → `delivered:false` → backend calls `job_requeue.php`: `running` → `queued`, `delivered_via='poll'`. The poller picks it up next cycle. | `portal/public/api/svc/job_requeue.php:23-27`; `src/dispatch.js:150-172` |
| C | **Result unacked** (no `cmd_result_ack` in 30 s, or socket died) | Agent writes the result over REST. Idempotent by `job_id` → the second write no-ops. **No lost result, no double-apply.** | `src/dispatch.js:121-130`; `job_result.php:29-35` |
| D | **Agent disconnects with a command in flight** | Backend requeues everything still in that agent's outbox to poll. | `src/dispatch.js:164-172` |
| E | **Agent silently ignores a command** (socket alive, answering pings) | Stale-command sweep requeues after `timeout_secs × 2 + 60 s`. Without this the job would sit `running` forever, because the portal's expired-sweep only fires on a poll GET that never happens for an RT-claimed job. | `src/dispatch.js:180-211` |
| F | **Portal unreachable from the backend** during `verify_agent` | Transient — **not** cached as a bad token; close `1011`. Agent keeps polling and retries WS later. | `src/wsAuth.js:68-78` |
| G | **Token revoked / agent archived** | `verify_agent` → `ok:false` → `error{not_authenticated}` → close **4401**. Agent **stops WS for that token but keeps polling**; restarts WS only after the token rotates. | `src/wsAuth.js:96-100`; `src/connection.js:177` |
| H | **Duplicate connection** (agent reconnects before the backend noticed the dead socket) | The **older** socket is closed `4409`; the new one proceeds. | `src/hub.js:17-22` |
| I | **Backpressure** (`ws.bufferedAmount` > 1 MB) | Non-critical frames stop; `error{code:"backpressure"}`. **Metrics are droppable; command/result frames are never silently dropped.** | `.env.sample:14`; `realtime/PROTOCOL.md:386-388` |
| J | **Backend wiped entirely** | Presence/latest-metrics are ephemeral and rebuildable. MySQL is intact. Product still fully works on polling. | `realtime/PROTOCOL.md:43-45` |

**Rollback of real-time** needs no code change: set `realtime.enabled = false` in `config.php` (agents drop
the WS within one heartbeat), or stop the container (agents detect a dead socket in ~45 s).
— `DEPLOYMENT.md:384-389`; `realtime/backend/README.md:171-176`.

---

## 7. Source-of-truth rule

- **The PHP portal + MySQL are the single source of truth, always.**
- Backend state (presence, latest metrics, in-flight commands) is **ephemeral and rebuildable**.
- The backend has **no MySQL driver and no DB credentials** — `realtime/backend/package.json` declares exactly
  one runtime dependency, `ws` (plus optional `better-sqlite3` for a local disposable cache).
- **Every** live write reaches MySQL through a signed `/api/svc/*` call, and the portal **independently
  re-authorizes** each one.
- **Presence and latest metrics are written by exactly one endpoint** — `metrics_snapshot.php`, throttled to
  ≤ 1 write/agent/60 s and batched. It is the only place `agents.presence` is assigned
  (`metrics_snapshot.php:5,28-36`). Net effect: **a WS-connected agent writes to MySQL *less* than a 60 s
  poller, not more.**
- **Live per-push metrics are never written** to MySQL — they live in backend memory.

---

## 8. Implemented vs. verified in production

| Property | Implemented in source? | Verified in production? |
|---|---|---|
| `milepost.v1` envelope + forward-compat | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| Subprotocol required at handshake | ✅ REPOSITORY-VERIFIED (now also test-covered) | ❌ PRODUCTION-UNVERIFIED |
| Bearer auth over `hello`; 4401 on bad token | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| Canonical portal-minted `job_id` | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| Portal-side no-double-execution (RT minted `running`) | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| Agent-side dedupe LRU + `ExecGate` | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED — **and untested at any level** |
| Result ack + REST fallback | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| Requeue-to-poll on undeliverable/refused/disconnect/stale | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| Polling continuity when RT is down | ✅ REPOSITORY-VERIFIED | ❌ PRODUCTION-UNVERIFIED |
| **Is `milepost-rt` running right now?** | n/a | **UNKNOWN — not probed (forbidden).** |

**No production system was accessed to produce this document.** "Exercised in production" in the official
Phase 1 status is a founder statement, not something Phase 1A re-verified.

---

## 9. Explicit Mission Control exclusion

- Mission Control is **not** a node in any diagram above, by design.
- Mission Control **never** dispatches a command, **never** receives a result, **never** authenticates an
  agent, and **never** writes to Milepost's database.
- Its only sanctioned relationship is as a **read-only consumer of summaries**, governed by
  [`../contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`](../contracts/MISSION_CONTROL_READ_CONTRACT_V1.md).
- **Update 2026-07-28:** the former do-not-access ban is lifted (founder directive; see `CLAUDE.md`) —
  Mission Control may now be inspected and developed. This section's *architectural* exclusion is
  unchanged: Mission Control stays out of the command path, the result path, agent authentication, and
  Milepost's database writes.
