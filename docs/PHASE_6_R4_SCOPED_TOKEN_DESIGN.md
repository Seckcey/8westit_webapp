# Phase 6 readiness R4 — Scoped-token design for `/api/v1` (DESIGN ONLY)

Status: **DRAFT — awaiting founder security review (Frankie + Mary).**
Sprint: R4 of the Phase 6 readiness gate (`docs/PHASE_6_KICKOFF.md` §2 R4).

> **Nothing in this document is implemented, and this document authorizes no implementation.**
> Per the kickoff, R4 is "DESIGN + security review; approval-gated; no implementation". The
> implementation path is §10: this doc approved by a second founder pass, then one bounded PR that
> ships DEFAULT-OFF.

---

## 1. Why this exists

`docs/contracts/CONTROL_PLANE_API_V1.md` (the machine-guarded inventory of all 54 endpoints) records
the gap verbatim in *Known gaps*: **no scoped API tokens** (the only non-human credentials are the
per-device agent key and the single backend `service_secret`), **no external-integration surface**
(no versioned `/api/v1`). Phase 8's Mission Control direction — and any future external consumer —
needs exactly that surface, designed *before* anyone builds against it.

This is the design. It is consumer-general: Mission Control is the motivating future consumer, but
nothing here is Mission-Control-specific, and **nothing here touches the live Mission Control
read-only database integration** — that connection is frozen and remains the integration until a
separate, separately-approved Mission Control project migrates off it
(`docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md` §1, §8).

## 2. Hard boundaries (inherited, restated)

- **Read-only, always.** v1 has **no write scope, structurally** (§4) — no job creation, no command
  path, no remote action, no remediation. This mirrors the Mission Control rule ("no Milepost write
  permission, ever") at the API layer.
- **Milepost never gains customer logins.** Tokens are issued to *integrations operated by 8 West
  staff*, never to customers. Customer identity never lands in Milepost (identity record, Option C).
- **Customers never see raw internals.** Every v1 route renders summary/aggregate shapes built from
  field whitelists; the never-expose list (§6) is enforced by the endpoint code, not by consumer
  discipline.
- **The existing control plane is untouched.** Sessions, agent tokens, the service secret, and the
  closed public-special list are unchanged. The token surface is additive and DEFAULT-OFF.

## 3. Token design (at rest and in motion)

Copies the reviewed agent-token primitive (`portal/lib/auth.php`: bearer header → `hash('sha256',
$token)` → indexed lookup), with the issuance discipline of enrollment keys:

| Property | Design |
|---|---|
| **Entropy** | 32 bytes from `random_bytes()` (CSPRNG), base64url-encoded. |
| **Presentation** | `Authorization: Bearer mpk_v1_<token>`. The `mpk_v1_` prefix makes tokens greppable in logs, detectable by secret-scanning, and routable by any future gateway. |
| **At rest** | Only `hash('sha256', token)` is stored (indexed, unique). The database never sees raw tokens after the one-time issuance display — a database leak yields no usable tokens, exactly like `agents.auth_token_hash`. Unsalted SHA-256 is correct here (as with agent tokens) because the token is a 256-bit random string, not a human password. |
| **Shown once** | The raw token is displayed exactly once at issuance (the enrollment-key pattern) and is never recoverable afterward. Loss = revoke + reissue. |
| **Expiry** | **Mandatory.** `expires_at` is required at issuance, max lifetime 397 days. No permanent tokens can exist. |
| **Rotation** | Issue-new-then-revoke-old with an operator-chosen overlap window (both active); the old row's `revoked_at` ends it. Rotation is a procedure, not a special token type. |
| **Revocation** | `revoked_at` (NULL = active) + `revoked_by` + `revoke_reason`. Lookup filters revoked/expired rows, so revocation is immediate at the next request. |
| **Usage signal** | `last_used_at`, updated at most once per 60 s per token (the `metrics_snapshot` throttle pattern) — enough to answer "is this token still in use?" without a write per request. |

Proposed storage (additive migration at implementation time; nullable/Default-free, no changes to
existing tables):

```
api_tokens:  id, label, token_hash (UNIQUE), scopes_json, created_by, created_at,
             expires_at, last_used_at, revoked_at, revoked_by, revoke_reason
```

## 4. Scope taxonomy (closed set; never a write scope in v1)

Scopes come from a **closed registry** — a server-side map the issuance UI and the request
validator both read (the Phase 2.1 allowlist discipline). Unknown scopes are rejected at issuance;
a token simply cannot be minted outside the registry.

v1 registry (four read-only scopes, each naming exactly one read model):

| Scope | Read model | Backed by (existing, reviewed) |
|---|---|---|
| `fleet:read` | Fleet/device listing + liveness + agent versions/capability summary | the `agents` read predicates every page shares (`is_archived = 0`, summary fields only) |
| `noc:read` | Fleet NOC snapshot (KPIs, per-client health rollup) | pure `noc_snapshot()` / `noc_capability_snapshot()` folds (`lib/noc.php`, `lib/capabilities.php`) |
| `readiness:read` | Phase 4A production-readiness state + reasons | pure `phase4_computed_readiness()` |
| `report:read` | Per-client executive period summary (aggregate counts) | the `client_report` read model (`lib/client_report.php`) |

Rules:

- A token carries 1..N scopes; every route declares its required scope; mismatch → `403`
  (route-unknown → `404`, matching the session-JSON discipline).
- **No wildcards, no admin scope, no `*:read`.** Least privilege is the default because broad
  grants are *unrepresentable*, not merely discouraged.
- **No write scope exists in the v1 registry at all** — adding one is a new design cycle and a new
  security review, not a config change.
- Scope checks happen at request time from the stored `scopes_json` (revoke-tightening a token's
  scopes takes effect on its next request).

## 5. The v1 route list (explicit and closed)

Exactly four routes, all `GET` (any other method → `405`), all behind `/api/v1/`:

| Route | Scope | Response shape |
|---|---|---|
| `GET /api/v1/fleet` | `fleet:read` | Device summaries (id, client/site ids, names, OS, agent_version, presence, last_seen_at, capability set). Keyset-paginated. |
| `GET /api/v1/noc/snapshot` | `noc:read` | The NOC fold: fleet KPIs + per-client worst-wins rollup. |
| `GET /api/v1/readiness` | `readiness:read` | `production_ready` + `readiness_reasons` (the 4A.9 computed shape). |
| `GET /api/v1/clients/{id}/report` | `report:read` | The client_report period summary (aggregate counts only — no device names beyond what the printed report already shows, no KB lists, no payloads). |

**Pagination and completeness are defined here, not improvised by consumers** (the Mission Control
contract §6 requires this of any future API): keyset pagination (the `agent_timeline.php` pattern),
a documented page cap, and an explicit truncated marker in every list response — an incomplete page
is *stated*, never silent.

## 6. Field policy (structural never-expose)

Every route renders from a **per-route field whitelist**. The following can never appear in any
v1 response, restated from the Mission Control contract §3: agent/install token material of any
kind, RustDesk credentials, script bodies, job payloads and raw output, quick-action templates, raw
KB/update lists, the `users` table, policy internals and thresholds, any config secret. Whitelists
(rather than row-passthrough) make this list enforceable in code review and by a repo guard,
instead of relying on every future consumer to behave.

## 7. Authentication class and guard integration

Implementation adds one auth class to the control-plane contract:

| Class | Mechanism | Rules |
|---|---|---|
| `api-token` | `require_api_token(scope)` — bearer `mpk_v1_` token, hash lookup, scope check | Only under `api/v1/`. GET-only JSON read models. 401 unknown/expired/revoked token; 403 scope mismatch; 404 unknown route/id. Never a session, never CSRF (no state to change), always `enforce_https()`. |

The contract guard (`tests/repo/control_plane_contract.test.js`) then pins the class two-ways, the
same way it contains `require_agent()` to `api/` and `require_service()` to `api/svc/` today: an
`/api/v1` file that does not call `require_api_token()` — or a token check appearing anywhere else —
fails CI. The route list in §5 is pinned against the registry so an undocumented route or scope
cannot slip in.

## 8. Issuance and revocation UX

- **Admin-only page** (`session-page-admin`), CSRF on every mutation, full audit lines — same
  posture as enrollment-key management.
- **Create:** label + scope checkboxes (from the closed registry) + expiry (required, ≤ 397 days) →
  raw token shown once with a copy warning.
- **List:** label, scopes, created/expiry/last-used, active/revoked state. Never the hash, never
  the token.
- **Revoke:** one click + confirm; effect is immediate (§3). Rotation uses create-then-revoke.
- No self-service mint, no public mint, no token-to-token derivation.

## 9. Threat model

| Threat | Mitigation (and its existing precedent) |
|---|---|
| **Token theft via database leak** | Hash-at-rest; DB leak yields no usable tokens (`agents.auth_token_hash` precedent). |
| **Token theft via logs/shoulder/repo** | Shown once, never re-displayed; `mpk_v1_` prefix is secret-scannable; bounded audit records metadata only (the `assistant_chat` lengths-only precedent — token material is never logged). |
| **Replay** | HTTPS-only (`enforce_https()` on every route). Bearer tokens are replayable by nature; exposure is bounded by mandatory expiry, immediate revocation, and the `last_used_at` tripwire (an integration whose token is used from somewhere unexpected is visible). *Deferred option, recorded not decided:* an optional per-token CIDR allowlist, mirroring the host-pinned DB grant Mission Control holds today. |
| **Scope creep** | Closed scope registry validated at issuance *and* request time; no wildcards; new scope = code change + guard pin + review (§7). |
| **Privilege escalation / confused deputy** | A token never yields a session, a staff identity, or any CSRF-protected surface; `api-token` routes render only their declared read model against summary whitelists. The class is physically contained under `api/v1/`. |
| **DoS / scraping** | Coarse per-token and global rate caps using the audit-log counting pattern (`password_reset` precedent); read models are pure folds over indexed reads; the report route is aggregate-only. |
| **Orphaned tokens** | Mandatory expiry; `last_used_at` makes unused tokens visible for cleanup; issuance audit names the creating admin. |
| **Fail-open on storage/error** | Any DB error, malformed scope set, or unknown registry state fails **closed** (401/403), matching the platform's fail-closed doctrine; the whole surface sits behind a DEFAULT-OFF config flag (`api_v1.enabled`, absent = off, 404). |

## 10. Acceptance path (how this becomes real)

1. **Founder security review of this document** — Frankie + Mary, the kickoff's required second
   founder pass. Amendments land in-doc.
2. Approval flips the R4 row in `docs/PHASE_6_KICKOFF.md` §5 — with R1 done, R2 shipped, and R3
   shipped, that completes the readiness gate and lets 6.1a schedule itself.
3. Implementation is **one bounded PR** in the usual slice shape: additive `api_tokens` migration;
   `require_api_token()` + the §7 guard renegotiation; the four routes behind DEFAULT-OFF
   `api_v1.enabled`; hermetic suites (scope registry, token verify, route scope matrix, whitelist
   field policy); contract + docs updates. Ships OFF; founder acceptance to enable.
4. Mission Control migration to this API remains a **separate Mission Control project** — not
   authorized here, and the read-only DB integration stays untouched until it is approved.

## Non-goals (explicit)

- No write/command/remediation scope — v1 is read-only by construction.
- No customer identity, customer-issued tokens, or customer login of any kind.
- No OAuth flows, no public developer program, no staff personal-access-tokens (a different design
  if ever wanted).
- No changes to the existing 54-endpoint control plane, the agent credential, or the service
  secret.
- No OpenAPI artifact (an implementation-time by-product, not a design input).
