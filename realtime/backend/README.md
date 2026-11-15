# Milepost Real-Time Backend

WebSocket server for the Milepost RMM, running on the VPS beside the RustDesk
relay. It gives agents a real-time channel (instant command push, live metrics,
presence) **as an enhancement to** the existing 60-second HTTPS polling — which
never stops. Agents retain polling and reconnect with backoff when this backend
restarts; open RT terminal/viewer sessions disconnect during that restart.

This is component **1 of 4** from `realtime/PHASE1-SPEC.md` (the authoritative
contract). The other three (the .NET agent module, the MySQL migration, and the
portal `/api/svc/*` endpoints) interoperate with this service over the wire
protocol and shared-secret REST contract defined there.

## Architecture in one breath

```
Agent ──WSS──► existing NPM proxy (TLS 443) ──ws://milepost-rt:8090──► this backend
                                                            │
                                          signed HTTPS (X-Milepost-Service + HMAC)
                                                            ▼
                                              PHP Portal  /api/svc/*  (MySQL = source of truth)
```

- **No direct MySQL connection.** This service has **no MySQL driver or MySQL credentials**.
  It authenticates agents and
  persists results by calling the portal's REST API with a shared service
  secret. Live presence/metrics live in memory, with the SQLite cache enabled
  in the current production data bind.
- **TLS terminates at the existing NPM proxy.** The proxy reaches the backend
  over its declared Docker network. The host publishes port 8090 only on
  `127.0.0.1`; it is never exposed publicly.

## Requirements

- Node.js **24.22.1 LTS or a newer supported security release**. The production
  Dockerfile pins both stages to `24.22.1-alpine`.
- One runtime dependency: [`ws`](https://www.npmjs.com/package/ws).
- Optional locally: `better-sqlite3` (native) — only used when `SQLITE_PATH` is set, for
  a metrics + result-outbox cache that survives a restart. Absent = pure
  in-memory; everything still works.

The production image installs the committed lock with `npm ci` and verifies the
native SQLite module can open a database during the build. Production has this
cache enabled; do not accept an image that silently omits the optional package.
`better-sqlite3` 12.11.1 supplies Node 24 support and newer bundled SQLite fixes;
`ws` remains at the observed
production version 8.22.0. See the [October 2026 security release record](../../docs/deployment/MILEPOST_RT_NODE_SECURITY_20261023.md)
for source reconciliation, qualification and the production release status.

## Quick start (local)

This example creates an isolated development instance. Production releases retain
the existing service settings and use the image-only procedure below.

```bash
cd realtime/backend
cp .env.sample .env
# generate the shared secret and paste it into BOTH .env (MILEPOST_SERVICE_SECRET)
# and the portal config.php ('service_secret'):
openssl rand -hex 32
npm ci
npm start
```

Health check:

```bash
curl -s http://127.0.0.1:8090/healthz | jq
# { "ok": true, "connections": 0, "portal_reachable": true, "uptime_s": 3 }
```

## Configuration (`.env` only)

Config is **strictly** via environment variables. See `.env.sample` for the full
list with defaults. The required keys:

| Key | Meaning |
|---|---|
| `PORTAL_BASE_URL` | Portal origin, e.g. `https://support.8westit.com`. Service calls go to `<base>/api/svc/*.php`. |
| `MILEPOST_SERVICE_SECRET` | 64-hex shared secret. **Must be byte-identical** to the portal's `service_secret`. The process refuses to start with the placeholder or a non-64-hex value. |

Other notable keys: `PORT`/`BIND`/`WS_PATH` (listener), `PING_INTERVAL_SECS`
(keepalive), `VERIFY_CACHE_TTL_SECS` (token verify cache), `VERIFY_CACHE_TTL_V2_SECS` (the shorter cache for hello v2 credentials, default 60), `VERIFY_CACHE_MAX_ENTRIES` (the most verify results kept, default 10000), `METRICS_SNAPSHOT_THROTTLE_SECS`
+ `PORTAL_MAX_WRITE_RPS` (write-rate protection for shared MySQL),
`MAX_WS_PAYLOAD_BYTES` (256 KB frame cap), `SQLITE_PATH` (blank = in-memory).

## The shared service secret

Generate once and put the **same** value in two places:

```bash
openssl rand -hex 32
```

- backend `.env` → `MILEPOST_SERVICE_SECRET`
- portal `config.php` → `'service_secret'`

Every backend→portal request carries a static header **and** an HMAC signature
(`X-Milepost-Service` + `X-Milepost-Timestamp` + `X-Milepost-Nonce` +
`X-Milepost-Sign`). The HMAC is the real check — HostGator sometimes strips
`Authorization`, and a stolen static header alone is replay-safe-rejected
(±300 s window, single-use nonce). The portal→backend `/internal/*` calls use
the identical scheme in reverse, verified here.

## Wire protocol (subprotocol `milepost.v1`)

One persistent WebSocket per agent, UTF-8 **text** frames, one JSON envelope
each:

```json
{ "t": "<type>", "id": "<uuid|null>", "ts": 1719600000, "ref": "<id|null>", "d": {} }
```

Lifecycle: `hello` (raw bearer token) → backend verifies via the portal →
`welcome`. Then `ping`/`pong` (30 s), `metrics` (cadence-driven, lossy),
`command`/`cmd_ack`/`cmd_result`/`cmd_result_ack` (durable, idempotent by
`job_id`), `event`, `bye`. Unknown types and unknown fields are ignored
(forward-compatible). Full message catalog + close codes are in
`realtime/PHASE1-SPEC.md` §1.

### Correctness guarantees (implemented here)

- **No double execution** — RT jobs are minted `running` by the portal; the
  poller only claims `queued`; the agent dedupes by `job_id`.
- **No lost results** — `cmd_result` is persisted to the portal *before* acking;
  the agent's REST fallback (30 s) is the backstop; idempotent by `job_id`. The
  optional SQLite ring keeps unacked results across a restart.
- **No lost commands** — per-agent outbox; on refusal or disconnect, undelivered
  RT jobs are requeued to the polling path (`job_requeue.php`).
- **No DB overload** — live metrics never hit MySQL per-push; only a **batched,
  throttled, rate-capped** snapshot does (≤ 1 write/agent/60 s), which is *fewer*
  writes than today's polling.

## Portal-facing REST (this backend hosts these)

Guarded by the service secret (except `/healthz`):

- `POST /internal/dispatch` — portal "Run now" pushes a job to an online agent.
  Returns `{ ok, delivered }`; `delivered:false` ⇒ agent offline, portal leaves
  it queued for polling.
- `GET /internal/presence?agent_ids=42,43` — live tiles for the dashboard.
- `GET /healthz` — `{ ok, connections, portal_reachable, uptime_s }`.

This backend **calls** the portal at: `verify_agent`, `job_result`,
`job_requeue`, `metrics_snapshot` (and `job_create` is portal-side). See
spec §2–§3.

## Current production release (AWS, image only)

The verified SSH alias is `app-relay` (`app-relay-aws`, AWS). Its current Compose
file is `/opt/milepost/realtime/docker-compose.aws.json`, project `realtime`,
sole service `milepost-rt`. Production runs Node 24.22.1 LTS, `ws` 8.22.0 and
`better-sqlite3` 12.11.1 / SQLite 3.53.2. The service was technically verified
after publication; customer acceptance remains **Frankie: Not tested**.

**Do not build from the host's copied backend:** four source files differ from
the reconciled running source. Build and qualify exact Git bytes on Coastline,
then transfer the verified image archive. The [release record](../../docs/deployment/MILEPOST_RT_NODE_SECURITY_20261023.md)
binds the published tag, image/config/layers, Git source, CI and archive hashes.

Under the agreed release slot and the existing
`/run/lock/milepost-rt-release.lock`, verify current source, workload, health,
retained rollback and archive identity. Hold the same lock FD through the
service-only replacement, readbacks, scoped post-update capture and cleanup.
The stock carrier is:

```bash
sudo -n docker image load -i /path/to/verified-image.tar
sudo -n docker image tag milepost-rt:security-20261023-75c5c69c realtime-milepost-rt:latest
sudo -n docker compose -p realtime \
  -f /opt/milepost/realtime/docker-compose.aws.json \
  up -d --no-build --pull never --no-deps --force-recreate milepost-rt
```

The tag above identifies the published security release. Use each future
release's reviewed immutable candidate. Retain the existing 18 service settings,
Compose file, `/opt/milepost/realtime/backend/data:/app/data` bind, both
`realtime_default` and `8westbio-lots_default`, and loopback-only 8090 mapping.
The current container runs as `node` with an ordinary writable container layer.
NPM, RustDesk and the portal/agents are separate from this service replacement.

Read back actual Node/native SQLite/source/image identities, both networks,
unchanged settings/mounts and unrelated containers, plus local and public HTTPS
`/healthz`. The recorded release restored all five connections and reported
`portal_reachable:true`, SQLite enabled and zero startup errors/warnings. No
endpoint command or customer acceptance campaign is part of that technical check.

The Caddy and nginx-proxy snippets under `realtime/deploy/` are historical or
new-install examples; they are not the current AWS publication procedure.

## Tests

```bash
npm test          # node --test
```

Coverage (`test/`):

- `protocol.test.js` — envelope framing + unknown-type/field ignore.
- `svcsign.test.js` — HMAC sign/verify round-trip + replay/timestamp rejection.
- `auth.test.js` — `hello` accept (mock portal) + reject (bad token / portal down) + verify cache.
- `presence.test.js` — connect → presence online → `/internal/presence` + `/healthz`.
- `command.test.js` — full `command` → `cmd_ack` → `cmd_result` → `job_result.php` → `cmd_result_ack` round-trip with a mock WS agent.
- `idempotency.test.js` — duplicate `job_id` result dedupe (`already:true`).
- `dispatch_requeue.test.js` — undeliverable/refused command requeues to poll.
- `sqlite_persistence.test.js` — native cache/outbox persistence across restart.
  Shared CI's `--ignore-scripts` install can skip the optional native binding;
  production-image qualification sets `MILEPOST_RT_REQUIRE_SQLITE=1` and requires
  the test to run. The released image passed all 89 tests without skips.

## Rollback

The retained predecessor is immutable image
`sha256:3c2bf0efe4d4139fa5302d9f40a0372308bb232ba488f6ab6cfd85bdda026132`,
also tagged `milepost-rt:2b71fb06702f3898311527c0dfec7f4c98eea428`.
It runs Node 20.20.2 and is retained for recovery. Under the same release custody,
retag that exact image as `realtime-milepost-rt:latest` and use the same
service-only Compose command above. Inspect an unknown command outcome before
any replay. Keep settings, data and networks intact; the synthetic old/new/old
SQLite recovery check passed without a schema change.

The verified private post-update archive and its integrity/readback evidence are
listed in the release record. HTTPS polling remains available throughout the
additive RT channel's lifecycle. No rollback was needed for this release.
