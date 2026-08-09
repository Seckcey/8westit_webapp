# Phase 7 / T-5 — real-time + service-channel scoping: the machine door learns tenants

**Status: DESIGN + IMPLEMENTATION 2026-08-09 (this PR).** Authorised by the founder setting
ultracode effort and directing T-5 to start immediately (2026-08-09), per the rollout plan's slice
definition (T-5 real-time routing) plus the explicitly-added scope: the service-channel tenant
claim (blocker 3), the two lineage-blocked outbox stamps, and ledger paydown. Prior art:
[`PHASE_7_T0_TENANCY_DECISIONS.md`](PHASE_7_T0_TENANCY_DECISIONS.md) (§10 rulings, R3 device
ownership), [`PHASE_7_T1_TENANT_BINDING_DESIGN.md`](PHASE_7_T1_TENANT_BINDING_DESIGN.md) (§4 Kind B
and its 2026-08-08 correction), [`PHASE_7_T3_AUTH_AND_CLAIMS.md`](PHASE_7_T3_AUTH_AND_CLAIMS.md)
(the claim-tolerance precedent), [`PHASE_7_T4_ENROLLMENT_SCOPING.md`](PHASE_7_T4_ENROLLMENT_SCOPING.md)
(the pure-gate pattern this reuses).

**`tenancy.mode` stays `'single'`. No schema change. No agent (C#) change — devices are
tenant-unaware by design; their bearer token is their identity. The realtime backend still has no
database.** Real-time remains purely additive: every path below degrades to HTTPS polling, and
polling is never removed.

---

## 1. The problem being solved

Five of the six `api/svc/*` endpoints take `agent_id` from the request. `require_service()` proves
possession of one **global** `service_secret` and carries **no tenant claim in the signed
material** — so a naive bind there would authenticate *existence*, not entitlement (T-1 §4,
corrected 2026-08-08). Meanwhile the realtime backend routes strictly per-agent (one socket per
agent id, no broadcast surface — verified in this sprint's survey), but its two `/internal/*`
routes answer **any** agent id to **any** holder of the one shared secret, and the snapshot batches
it posts to the portal carry bare agent ids with no tenant lineage.

The trust model that resolves it: **the service channel has exactly one principal — the RT
backend.** A tenant field in its requests is therefore an *assertion by trusted infrastructure*,
not proof. So:

> **The portal always derives the binding tenant from its own data (the agents row); the claim in
> the request is a cross-check that must match, never the source.** A mismatch refuses, audited.
> This is the same rule the bearer-token endpoints follow (`tenant_bind(tenant_of_agent($agent))`)
> — the tenant comes from the authenticated/verified identity, never from a request field.

What the claim adds over silent derivation: it catches stale-identity routing (a device reassigned
between tenants mid-connection), RT-backend bugs that mix agent ids across connections, and it
makes the tenant contract *visible on the wire* so pool mode can refuse claim-less traffic
fail-closed. What it deliberately does **not** claim to add: per-tenant cryptographic entitlement.
One shared secret = one principal; per-tenant channel credentials are future work recorded in §7,
not smuggled in here.

## 2. The service-channel tenant claim (blocker 3)

### 2.1 Where the backend learns the tenant

`api/svc/verify_agent.php`'s response gains `tenant_id`, derived portal-side via
`tenant_of_agent($row)` from the token-matched agents row. The backend already caches the identity
(`agent_id`, `client_id`, `site_id`) per connection (wsAuth cache, keyed by sha256(token));
`tenant_id` joins it. The claim is therefore always **an echo of what the portal itself asserted**
at hello time.

### 2.2 The claim on the wire

- `job_result`, `job_requeue`, `job_create`: top-level `tenant_id` in the JSON body.
- `metrics_snapshot`: per-item `tenant_id` (a batch spans many agents, in pool mode many tenants).
- `agent_policy` (GET): `tenant_id` query parameter — covered by the query-aware SIGNED_PATH rule.
- All carriers are inside already-signed material (body hash / signed path). **No new header** — a
  header would sit outside the HMAC base and be unauthenticated.

### 2.3 The portal-side gate — `mp_svc_tenant_gate()` (pure, truth-table-tested)

For each request (per item, for the batch): fetch the agents row by the request's `agent_id`, then:

| Audit reason | Fires when |
|---|---|
| `agent_unknown` | no matching agents row |
| `claim_invalid` | a tenant claim is present but not a positive integer |
| `tenant_mismatch` | the claim and the derived tenant disagree |
| `claim_missing` | **pool mode only** — the channel must carry the claim once tenants are real |

A claim-less request in `'single'` mode is tolerated and binds the derived tenant (today's RT
container sends no claim; the portal must deploy first and keep working — the exact tolerance T-3
applied to claim-less tokens). Refusals audit the real reason with the agent id; the outward
response stays generic. On `ok`, the endpoint binds the **derived** tenant
(`tenant_bind()` — or per-item `tenant_scope()` in `metrics_snapshot`, since one batch may span
tenants) before any scoped work, matching the six bearer-token endpoints' placement rules.

### 2.4 `tenant_of_agent()` completes (the T-2 IOU)

`tenant_of_agent()`'s pool branch — `throw … 'pool-mode device-to-tenant resolution is T-2 work'`
— becomes real: in pool mode it reads the row's `tenant_id` (the R3 authoritative, reassignable
device owner; **not** `clients` — `agents.client_id` is nullable `ON DELETE SET NULL`), refusing
(`TenantScopeMissing`) when the column is absent/invalid. Single mode is byte-identical
(`MP_SINGLE_TENANT_ID`, row contents ignored). This changes pool-mode behaviour for the six
bearer-token endpoints from "always throw" to "bind the device's owner" — which is the designed
end state, landing while the mode is still `'single'` so live behaviour does not change.

### 2.5 What refusal does, per endpoint (additive degradation held)

- `metrics_snapshot` item refused → item skipped (counted), the rest of the batch proceeds.
- `job_result` refused → no ack to the backend → the agent's on-disk outbox falls back to the REST
  path (`api/jobs.php`, bearer-token, binds correctly) after the 30 s grace. **The result still
  lands, through the correctly-scoped door.**
- `job_requeue` refused → the job stays `running` and is caught by the existing stale handling;
  the refusal is audited. A refused requeue must not silently strand work — verified in tests.
- `job_create` / `agent_policy` have **no caller in the repo** (measured; NEXT.md blocker-3 note).
  They get the same gate for uniformity. Retiring them outright is a founder question (§8).

## 3. Tenant-aware routing on the realtime backend (routing discipline only)

The backend gains no database and no policy. It learns each connection's tenant at hello
(§2.1) and enforces three disciplines:

1. **Dispatch guard.** `/internal/dispatch` accepts an optional `tenant_id`. If the request
   carries one AND the target connection's identity carries one AND they differ → not delivered
   (`delivered:false`, reason logged) — the portal's existing demote-to-poll path takes over, and
   the polling door re-authenticates the device by its own token. No claim on either side ⇒
   today's behaviour, unchanged.
2. **Presence guard.** `/internal/presence` accepts an optional `tenant_id`. When present, only
   agents whose connection identity matches are reported; unknown-tenant entries are omitted
   (fail closed — absence reads as offline, and polling data still renders).
3. **Snapshot lineage.** Snapshot items and requeue/result posts carry the connection's
   `tenant_id` (§2.2) so the portal's gate has a claim to check.

The portal supplies `tenant_id` to `/internal/*` from **agent lineage** (`agents.tenant_id`, via a
small helper), never from the session — cron callers (`isolation_watch`'s online probe) have no
session and must keep working. All parameters are optional end-to-end: any mix of old/new portal
and old/new backend interoperates, because every new field is inside already-hashed material and
every absent field means "behave as today" while the mode is `'single'`.

**Deployment note:** the production RT container is redeployed manually on its own host (see
[`deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md) §0.5,
including the M15 compose-network rule). The portal side ships first via the protected workflow
and tolerates the old container indefinitely in single mode. **Pool mode requires the new
container** — recorded as a pool-flip precondition (§8).

> ⚠️ **Order matters — never redeploy the container AHEAD of the portal.** A new backend verified
> by a still-old portal records tenant-less connection identities; once the new portal then
> deploys and starts sending the presence tenant filter, every such still-connected agent reads
> **offline** (fail closed — pure degradation to the polling floor, nothing lost) until it
> reconnects, which for a stable socket can be hours. Portal-first cannot produce this window: a
> container redeploy drops every socket, and agents re-verify against the already-new portal.
> If the order is ever reversed anyway, restart the container once after the portal deploy.
> (Found and confirmed by this sprint's adversarial review.)

## 4. The two lineage-blocked outbox stamps

Ruled lineage (T-2 migration line 613, write-guard header): **alert → `agents.tenant_id`** — the
device's owner. Never the process-bound tenant: under the future cron loop a bound tenant is
whoever the loop is visiting, and stamping with it would manufacture exactly the cross-tenant
write T-1's correction warned about. Lineage is caller-independent and correct from cron, svc
ingest, and agent-authed paths alike.

- **`svc_notify.php`** (`svc_outbox` INSERT): `svc_alert_join_row()` already joins
  `alerts → agents → clients` for the exact alert being enqueued. Its projection gains
  `ag.tenant_id`; the INSERT names `tenant_id` and routes through the seam with the explicit
  lineage tenant. Zero extra queries.
- **`alerts.php`** (`alert_enqueue()`'s `alert_deliveries` INSERT): the function holds only
  `$alertId`, so it derives inside itself with one indexed read
  (`SELECT ag.tenant_id FROM alerts a JOIN agents ag ON ag.id = a.agent_id WHERE a.id = ?`) —
  uniform across all 12 call sites (threshold engine, offline sweep, reminders, baseline sweep,
  isolation watch, isolation events, script signals), unfoolable by a wrong caller-supplied value,
  and it matches "set it from the alert's device" verbatim. The INSERT names `tenant_id` and goes
  through the seam with the explicit lineage tenant. No delivery for a missing lineage — the
  derivation failing loudly is the established re-throw carve-out both files already document.

Write ledger: **2 files / 2 INSERTs → 0 / 0** (the guard's stated end state). Seam ledger: the two
INSERTs now route through the seam, so `LEDGER_TOTAL_REFERENCES` shrinks by 2 (56 → 54); **no file
leaves the seam ledger this slice** — every remaining entry is cron-blocked (blocker 2, explicitly
out of T-5 scope), and pretending otherwise would repeat the batch-4 wrong-premise mistake.

## 5. Verification (executed)

- `php portal/tests/tenancy_test.php` — **149 pass** (20 new: the `mp_svc_tenant_gate()` truth
  table across both modes, `mp_agent_row_tenant()` shapes, and `tenant_of_agent()`'s now-real pool
  branch — valid, string-numeric, zero, junk each behave as designed; single mode byte-identical).
- RT backend `cd realtime/backend && node --test` — **62 pass** (5 new in
  `test/tenant_routing.test.js`: claim echo on snapshots/results, dispatch mismatch refusal +
  match delivery + absent-claim delivery, presence filter failing closed on mismatch AND on
  unknown identity, requeue carrying the claim, and the old-wire run proving no-tenant-anywhere is
  byte-identical to today).
- Repo guards: the write ledger **closed at 0 files / 0 INSERTs**; the seam ledger re-pinned
  **11 files / 54 calls** (the two INSERTs now route through the seam; no file leaves — every
  remaining raw call also runs under cron); the new
  [`tests/repo/tenancy_svc_claims.test.js`](../tests/repo/tenancy_svc_claims.test.js) pins the
  gate-then-bind shape on all five endpoints, the claim-source rule, the shared derivation, the
  lineage stamps, and the never-session rule on portal→RT tenants; the T-4 svc exclusions in the
  device-ownership guard were replaced with a cross-check that the T-5 guard covers them.
- **Non-vacuity drills:** bypassing the gate in `job_result.php` failed the svc-claim guard;
  un-stamping the `svc_outbox` INSERT failed BOTH the svc-claim guard and the write guard; each
  restored clean by reverse edit (never `git checkout`).
- `php -l` clean over every touched portal file; the `alert_state_machine_test` fixture gained the
  T-2 columns (`agents.tenant_id`, `alert_deliveries.tenant_id`) and its tenancy.php copy — the
  same "a dev database is schema.sql plus every migration" stance T-4 recorded.
- Live verification after the protected deploy is by execution: telemetry flowing through
  `metrics_snapshot` (claim-less, tolerated), presence on a device page, and zero tenancy refusals
  in the portal log. The new refusal paths cannot fire against the old RT container by design;
  hermetic tests carry them until the container redeploy.

## 6. Deliberate non-changes, recorded

- **No `tenancy.mode` flip; no schema change; no agent binary change; no installer change.**
- **The cron per-tenant loop (blocker 2) stays untouched** — its driving reads are still unscoped
  and its recipient/statics problems are unfixed; nothing in T-5 lands it by accident. The outbox
  stamps deliberately do not depend on it.
- **No per-tenant service secrets** and no change to the HMAC construction — the channel still has
  one principal. Recorded as future hardening (§7), not attempted here.
- **`rt_call()` keeps signing the legacy path-only base** for query-carrying GETs — the production
  container constraint is unchanged until the RT redeploy; the new presence parameter rides in the
  query and verifies under both bases. *(Update 2026-08-09, post-redeploy: the tail landed —
  `rt_call()` signs the query-aware base again and `serviceSign.js` dropped the path-only
  fallback; see §8 Q2.)*
- **No Mission Control involvement anywhere in this slice.**

## 7. `service_secret` — the standing rotation plan (planning only)

**Premise correction, from evidence:** the 2026-07 exposure's `service_secret` was **rotated on
2026-07-20** — founder-authorized, portal-first hard cutover, fingerprints verified on both sides,
no post-cutover 401s, live telemetry resumed
([`security/SERVICE_SECRET_ROTATION_RUNBOOK.md`](security/SERVICE_SECRET_ROTATION_RUNBOOK.md)
§6-outcome; [`security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`](security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md)
§6 "✅ ROTATED"; roadmap "Incident secrets — both RESOLVED"). The CLAUDE.md paragraph naming it
unresolved predates the rotation (written 2026-07-18) and is corrected in this PR with these
citations. **No compromised `service_secret` is currently outstanding.**

The standing plan for the next rotation (any cause — routine hygiene, a new exposure, or the §8
pool-flip hardening):

1. **The runbook remains the procedure** — portal-first hard cutover, §2 preconditions, §5
   evidence checklist. RT-side edit point: `/opt/milepost/realtime/backend/.env`
   (`MILEPOST_SERVICE_SECRET`), then force-recreate — observing the **M15 rule** (proxy network
   declared in compose, verify both networks + live telemetry after).
2. **T-5 changes nothing about rotation mechanics** — the claim rides inside the existing signed
   material; the secret, headers, and base string are untouched.
3. **Recommended before any second real tenant** (separately approved code slice): dual-secret
   validation (`current` + `previous`) in `svc_auth.php`/`serviceSign.js`, making rotation
   non-atomic — the runbook itself names this. With it, a routine rotation has zero
   telemetry gap.
4. **Executing any rotation requires Frank's separate go.** Nothing in this PR touches the live
   secret.

## 8. Open questions for the founder (none block this slice)

1. **Retire `job_create.php` / `agent_policy.php`?** Both are caller-less (measured). Keeping
   them costs little; removing them shrinks the machine-channel surface. Founder call.
   **→ DECIDED 2026-08-09 (Frankie): retire both.** Executed the same day — both endpoints
   deleted, every guard/spec that named them updated, and
   `tests/repo/tenancy_svc_claims.test.js` now pins their absence (resurrection guard). The four
   live endpoints kept their gates byte-identical.
2. **Pool-flip preconditions gain one entry:** the production RT container must be redeployed with
   the T-5 code before `tenancy.mode = 'pool'` (claim-less svc traffic is refused in pool mode).
   **And the redeploy has a two-step tail already promised by the query-signing transition:**
   re-enable query-aware signing in `rt_call()` and remove the legacy path-only fallback in
   `serviceSign.js` — until both land, the presence query (agent ids AND the tenant filter) rides
   outside the HMAC on the portal→backend leg, exactly as `agent_ids` always has. Unchanged
   posture, TLS-protected, fail-closed filter — but the "defense in depth" only gains integrity
   protection when that tail completes, so it is tracked in NEXT.md rather than left as a code
   comment.
   **→ TAIL COMPLETED 2026-08-09** (post-redeploy slice): `rt_call()` signs `path?query` again
   and `serviceSign.js` verifies ONLY the query-aware base, so `agent_ids` and `tenant_id` ride
   inside the HMAC end-to-end. (`svc_auth.php`'s mirror-image path-only tolerance on the portal
   side is retained but inert — with `agent_policy.php` retired there is no query-carrying
   backend→portal request at all; removing it is a separate one-line slice.)
3. **Per-tenant channel credentials** (per-tenant secrets or asymmetric signing) — the honest
   next step if the RT host's trust level ever needs to drop. Not needed while the backend is
   8 West-operated infrastructure.
