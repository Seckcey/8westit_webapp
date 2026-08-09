# Phase 7 / T-4 — enrollment + installer scoping: the fleet door learns tenants

**Status: IMPLEMENTED 2026-08-09 (this PR).** Authorised by the founder setting max effort and
"You are free to code the Max tasks" against the announced T-4 scope (2026-08-09), per the rollout
plan's slice definition: *"Enrollment keys and install tickets bound to a tenant; signed templates
stay shared."* Prior art: [`PHASE_7_T0_TENANCY_DECISIONS.md`](PHASE_7_T0_TENANCY_DECISIONS.md)
(§10.3 — a device is never tenant-less),
[`PHASE_7_T1_TENANT_BINDING_DESIGN.md`](PHASE_7_T1_TENANT_BINDING_DESIGN.md) (§5 Kind C —
credential resolvers), [`PHASE_7_T3_AUTH_AND_CLAIMS.md`](PHASE_7_T3_AUTH_AND_CLAIMS.md) (the
resolver registry this extends), and the Phase 1D immutable-delivery rules (unchanged).

**`tenancy.mode` stays `'single'`. No schema change. Signed templates stay shared** — an MSI is
immutable, so per-tenant installers do not exist; the *key inside the delivery flow* carries all
tenancy.

---

## 1. What shipped

### 1.1 The tenant of an enrolling device derives from the key's customer — nothing else

Two new registered resolvers (the registry is pinned by
[`tests/repo/tenancy_resolvers.test.js`](../tests/repo/tenancy_resolvers.test.js), now with a
per-resolver table world):

| Resolver | Credential | One statement resolving |
|---|---|---|
| `enrollment_key` | the presented 64-hex key (active keys only) | key → client → tenant (`enrollment_keys ⟕ clients ⟕ tenants`) |
| `enrollment_key_id` | the key row id recovered from a Phase 1D **verified** share token / install ticket | same join, by primary key; `is_active`/expiry stay checked by `id_row_is_valid()` after the fetch, exactly as before |

`api/enroll.php` resolves the key through `enrollment_key`, then a **pure tenant gate**
(`mp_enroll_tenant_gate()`, truth-table-tested hermetically) decides admission:

| Audit reason | Fires when |
|---|---|
| `bad_key` | no active key row matched |
| `key_without_client` | the key has no customer — **the founder-ruled durable fix**: a client-less key can no longer mint a machine that the fail-closed device pages cannot display |
| `tenant_unresolved` | the client row carries no readable tenant |
| `tenant_not_active` | the tenant is suspended/closed — a suspended MSP keeps its data, not its ability to grow its fleet (T-3's login door, applied to the fleet door) |

The outward response for every gate refusal is the same generic `Enrollment key not accepted`
(403) — an unauthenticated installer never learns tenant state; the audit row carries the real
reason and the key id.

### 1.2 Enrollment writes are stamped and scoped

The new-device INSERT names `tenant_id` explicitly (never the column DEFAULT) beside the key's
`client_id`, and **every** enrollment write runs inside `tenant_scope($tenantId, …)`, so the
enroll/reattach audit rows are tenant-stamped from today.

### 1.3 A re-enroll can never move a device between tenants

Re-attaching an existing `agent_uid` with a key from a **different** tenant refuses
(`tenant_mismatch`, audited with the agent id) **before** the token-overwriting UPDATE — a key
proves membership of its own tenant only, and re-enroll must not become cross-tenant device
capture. Under one tenant both sides are always 1, so today this refuses nothing. Reassignment
remains a deliberate future operator action (the R3 reclaim design), never an enrollment side
effect.

### 1.4 Client-less keys can no longer be minted

`enroll-keys.php` now requires a client at creation (server-side check through the seam plus the
form's `required`), the "Any / unassigned" option is gone, and a legacy key without a client
renders as **"no client — enrollment refused"** in the key list. Production holds exactly one such
key (measured in T-0 §10.8); after this deploys it is refused at enrollment until assigned or
retired.

### 1.5 The installer pages join the closed world

`download.php` (both modes) and `mac-install.php` (all three modes) now reach `clients` only
through the registered resolvers — their behaviour is byte-equivalent (same matches, same
post-fetch validity checks, same generic failures; the Phase 1D token/ticket cryptography and the
byte-patch legacy branch are untouched, and the delivery guards prove it). The seam ledger drops
both files: **13 files / 60 raw calls → 11 / 56**.

## 2. Deliberate non-changes, recorded

- **No refusals added to the installer pages.** A client-less key can still download an installer;
  the *enrollment* it attempts is what refuses. Enrollment is the enforcement point — one door,
  one audit trail — and download behaviour stays identical for operability.
- **No tenant bind on the installer pages.** They only read; binding there would add semantics to
  the signed-delivery path for no isolation gain this slice.
- **Signed templates stay shared** per the slice definition; nothing touches signing, evidence
  records, or `installer_delivery.php` token logic.
- **Pre-T-2 development databases:** the enrollment resolvers join `tenants`, so a dev DB without
  the T-2 migration fails loudly at the lookup. Same stance as T-3 provisioning: a dev install is
  schema.sql **plus every migration**; production has carried the schema since 2026-08-09.

## 3. Verification

- `php portal/tests/tenancy_test.php` — **129 pass** (11 new: the gate truth table — admit,
  string-numeric ids, `bad_key`, `key_without_client`, `tenant_unresolved`, suspended, closed,
  missing status — plus the enrollment resolver through the stub PDO).
- The three tenancy guards — **36 pass**: registry re-pinned at five resolvers with per-resolver
  table worlds; caller allowlist extended to exactly the three enrollment surfaces; the four new
  T-4 pins (gate-before-write ordering, mismatch-before-write ordering, stamped INSERT,
  no-client-less-keys) in place.
- **Non-vacuity drills:** bypassing the gate in enroll.php and re-offering the "Any / unassigned"
  option each failed the build; restores clean (reverse-edit restores — never `git checkout`).
- The Phase 1D delivery, mac-install, control-plane, and guided-setup guards: **49 pass**,
  unchanged behaviour proven.
- `php -l` clean over every touched file.

## 4. What T-4 leaves open (already tracked)

- The five `api/svc/*` endpoints still take `agent_id` from the request (blocker 3 — service-channel
  tenant claim; ties to the `service_secret` rotation).
- The cron per-tenant loop (blocker 2) and the two lineage-blocked outbox INSERTs.
- T-5 real-time routing, T-6 lifecycle/billing, T-SR drills (which gate any second real tenant AND
  the wider-rollout door, per the 2026-08-09 ruling).
- The one production client-less key needs a client assigned (or retirement) — operator action in
  the Enrollment Keys page.
