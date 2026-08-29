# 8 West ID → Suite Apps — Claims Contract v1 (DRAFT for ratification)

**Status:** **DRAFT 2026-07-31 (rev 2) — NOT LIVE.** Co-authored by the 8 West ID / Milepost side
and the Mission Control side. Nothing in §3+ is binding until both sides sign §8. Until then,
consumers must treat this document as a proposal and keep failing closed on anything not already
verified in production (§2). The Mission Control half of this contract lives as PR #43 in
`Seckcey/mission_control` — the two drafts are meant to converge into one ratified document.

Governing records: `docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md` (APPROVED Option C,
2026-07-07 — separate identities now, shared identity later through the neutral layer that now
exists as 8 West ID), `docs/MONETIZATION_STRATEGY.md` (multi-tenant = Stage B, deferred;
reconfirmed 2026-07-30), founder doctrine 2026-07-30 (MC 3.2 = 8 West's SaaS subscription
billing; Coastmark = the MSP's internal books).

---

## 1. Purpose

One page both sides build against when an 8 West IT 365 user's sign-in crosses from 8 West ID
into a suite app (Mission Control today; Safe Harbor, the accounting tile, and others later).
It pins the token's claims, the role vocabulary — including the **customer roles** this contract
proposes to add — and the producer/consumer rules that keep every app fail-closed.

## 2. What exists today (FACT — verified in production 2026-07-31)

**Transport.** HS256 JWT in the `ewid_token` HttpOnly cookie, domain `.8westit.com`, ~8 h TTL.

**Claims issued:** `iss`, `sub`, `email`, `name`, `8west:tenant`, `8west:products`,
`8west:role`, `8west:theme` (+ standard `iat`/`exp`).

**Authentication-event extension (2026-08-08):** `suite-mfa-v1` adds
`8west:auth_policy`, `auth_time`, `amr`, `8west:mfa_authenticated`, and
`8west:mfa_time`. The older `8west:mfa` value remains an enrollment flag and
must not be treated as proof of MFA for the current sign-in. Milepost evaluates
the event through `suite_sso.mfa_policy_mode` (`off | report | enforce`) and
accepts `otp`, `recovery`, `mfa_trusted_device`, or `passkey` as MFA evidence.
`passkey` may be the sole method for a passwordless sign-in. The live policy
mode is deployment state and must be verified rather than inferred from this
contract.

**Authorization-session extension (coordinated consumer-first release,
2026-08-29):** 8 West ID adds `8west:session_version` as the exact string
`<user generation>.<tenant generation>`. Both components are canonical
unsigned BIGINT values from `1` through `18446744073709551615`: no zero,
leading zero, sign, whitespace, extra component, or numeric coercion is
permitted. A suite app pins this exact value only when a complete SSO admission
creates its local session; a newer same-subject cookie never upgrades that
session in place because the full product, role, tenant, and MFA admission must
run again.

The HMAC-signed `https://id.8westit.com/suite-revocations.php` feed is the
request-time authority. Its legacy shape (`generated_at`, `count`, `revoked`)
remains accepted while consumers deploy first. Once either
`authorization_count` or `authorizations` appears, both must be present and
complete. Every authorization is the exact pair `sub` + `session_version`,
subjects are unique, and no subject may appear in both `revoked` and
`authorizations`. A versioned feed requires the local pinned subject and version
to match exactly on every authenticated request; an old session with no pin is
retired once this inventory appears. Partial, duplicate, overlapping, stale, or
otherwise malformed signed versioned inventories fail closed and must never be
treated as legacy absence. In consumer-first `compat` mode, observing either v2
field creates a one-way no-downgrade latch in the signed cache: a later signed
legacy response is refused rather than restoring compatibility. After issuer
acceptance, operators set `session_version_mode` to `strict`; strict mode
refuses every legacy feed even after cache deletion, restart, or host rebuild.

Consumers refresh the feed at most once per minute. Network, HTTP, or signature
failure may use a previously verified signed body only while that body's own
signed `generated_at` remains within 15 minutes; after that, suite access fails
closed until a trustworthy current snapshot is available. Local-only Milepost
break-glass sessions do not become suite sessions and are outside this feed.

**Current Milepost MSP-operator addendum (2026-08-10):** 8 West ID also issues the tenant-scoped
roles `msp_owner`, `msp_admin`, `msp_tech`, and `msp_viewer`. Milepost maps `msp_owner` and
`msp_admin` to its local `admin`, maps `msp_tech` to local `tech`, and denies `msp_viewer` because
Milepost has no read-only local role. Existing house `owner`/`admin`/`tech` behavior is unchanged;
`readonly` and every `client_*` role remain denied by the Milepost internal-operator surface. This
addendum supersedes the older role-vocabulary sentences below for Milepost only. See
`AUTOMATED_MSP_PROVISIONING.md` for the tenant receiver and login handoff.

- `sub` = `t{tenant_id}u{user_id}` (numeric ids from the 8 West ID database).
  **`sub` is the stable external identity key**: it is minted from AUTO_INCREMENT primary keys,
  which are never updated and never recycled. It does not change for the life of the user row.
- `email` is the per-tenant unique **login handle**. There is no email-edit path in the product
  today, but consumers MUST treat `email` as mutable-in-principle and **map users by `sub`**,
  never by email. (Mission Control flagged this first — they're right.)
- **One tenant per user row.** `users.tenant_id` is a single FK; a session always carries exactly
  one tenant. If one human belongs to two organizations, they hold two separate user rows (two
  `sub`s, two sign-ins). v1 never issues multi-tenant tokens.
- `8west:tenant` = the user's tenant **slug** (`tenants.slug`, unique at the DB level).
- `8west:role` ∈ `owner` | `admin` | `tech` | `readonly` — **all staff-side. No customer role
  exists today.**
- `8west:products` = per-user entitlements from `user_products (user_id, product)`; the 8 West
  ID product registry renders tiles from config filtered by these rows.

**Tables:** `tenants (id, name, slug)` · `users (tenant_id FK, email, role ENUM, …)` ·
`user_products (user_id, product)`.

## 3. The v1 extension (PROPOSAL — the reason this doc exists)

External **client** users (a customer org's owner and employees) sign in through 8 West ID and
land in suite apps as their control panel. For that, v1 proposes:

1. **Two new customer role strings — FINAL (pending §8 ratification):**
   - `client_owner` — the customer org's owner (Option C role matrix "Customer owner").
   - `client_staff` — the org's employees/viewers (Option C "Customer staff / viewer").
   These are the ONLY customer values. Anything else reaching a customer surface = deny.
2. **Tenant meaning for customers:** a client org gets its own `tenants` row; its users sign in
   under it, so `8west:tenant` = **the client org's slug** and `sub` namespaces them under that
   tenant exactly like staff. Reserved slugs: `8west`, `internal` (staff tenant) — consumers may
   rely on these never naming a customer org.
3. **Org-level entitlements (new table `tenant_products (tenant_id, product)`):** the base grant
   — the Business subscribes to suite apps. `8west:products` = org grant **plus** per-user
   overrides (`user_products`). Subscription STATE stays in Mission Control (MC 3.2); 8 West ID
   only mints the enforcement claim.
4. **Lapsed subscription behavior:** when an org's subscription lapses, the lapsed product is
   removed from its `tenant_products` grant; sessions lose the product claim on next token issue
   (~8 h TTL), and the suite app **must also deny entry app-side** the moment a presented token
   lacks its product in `8west:products`. Sign-in itself still works — identity is not
   entitlement: the user lands on the 8 West ID dashboard with no tile for the lapsed product.
5. **Claim stability:** v1 changes are **additive only**. No claim is renamed, removed, or has
   its meaning changed without a new contract version (§5).

## 4. Consumer rules (every suite app, incl. Mission Control)

1. **Verify the signature FIRST** with the configured secret; then `iss`, `exp`, and the required
   claims (`sub`, `email`). No claim is trusted before signature verification.
2. **Fail closed on every error shape**, with a generic "please sign in again" response — no
   detail leak: bad signature · expired · missing claim · unknown role · unknown tenant slug ·
   product absent from `8west:products` (denied app-side at request time, not just at login) ·
   any claim shape this document does not describe. Every deny is audit-logged app-side.
3. **Role gating by audience (the no-crossing rule), as TWO separate guards, not one role list:**
   - Customer-facing apps accept exactly `client_owner` / `client_staff` for customer surfaces
     and must **deny staff roles there** (staff reach staff tooling, not customer views).
   - Internal apps (Milepost) accept staff roles only and deny customer roles outright —
     Milepost stays internal/operator-facing by design (Option C hard rules).
4. **Map users by `sub`, never by `email`** (§2). Any consumer still mapping by email must
   switch BEFORE external sign-in goes live — an email change would otherwise silently strand
   the user from their own account.
5. **Authorization is app-side.** The token says WHO the user is and which PRODUCTS they may
   enter; WHAT they may see inside an app is enforced by that app. For Mission Control's
   Milepost reads specifically: the grant is SELECT-only and **not per-tenant**, so tenant
   isolation is enforced by Mission Control's application code — **all scoping centralized in
   the read adapter, unscoped adapter queries forbidden, and tests pinned for the
   cross-Business, empty-mapping, and unknown-slug cases** (the highest-risk area of the
   multi-tenant build, per the Mission Control side's own assessment — adopted here).
6. **Identity mapping, never reuse:** a consumer maps the tenant/user claims to its own records
   (Mission Control: Business ↔ tenant ↔ Milepost client folders, 1:many, via a separate stable
   reference key). A consumer never repurposes another product's rows as login accounts.
7. **Local-session authorization is version-bound.** A suite-created local session pins the
   exact `sub` and canonical `8west:session_version` admitted at entry. Every authenticated
   request compares both against the current signed authorization feed. A version change signs
   out only the stale local session and requires complete SSO admission again; it does not
   silently rewrite the pin or permanently disable a restorable local account.

## 5. Producer rules (8 West ID)

1. Additive-only changes within v1 (new role values, new products, new optional claims are OK;
   renaming/removing/redefining is NOT — that requires `CLAIMS_CONTRACT_V2`).
2. Role enum migrations are announced here BEFORE deploy, with the exact new strings.
3. Tenant slugs: unique, lowercase, stable; never recycled to a different organization.
4. The reserved slugs (`8west`, `internal`) never denote a customer org.
5. User ids are never recycled; `sub` stability is guaranteed for the life of a user row.

## 6. Vocabulary (fixed by Option C §4 — repeated so consumers need one doc)

- **Business / Account / Company** = the customer organization in **Mission Control** (system of
  record for customer identity).
- **Tenant** = the 8 West ID sign-in organization (system of record for identity claims).
- **Client folder** = a **Milepost device grouping** — no owner, no login, never an account.
- **"User"** in Milepost = internal staff only; in Mission Control = customer owner/staff.

## 7. Out of scope (explicit)

- Milepost multi-tenancy — **Stage B**, deferred, not authorized here (founder, 2026-07-30).
- The signed server-to-server read API — a separate, **NOT-authorized** Mission Control project;
  the current read-only DB connection stays operational and unchanged.
- The Microsoft 365 connector is **active** (unparked 2026-07-31: the original blocker was
  diagnosed as a continuation-validation bug, fixed and in production). Per the Mission Control
  side's own design decision — which this contract adopts — **mail is a pluggable module behind
  the tenant boundary, never load-bearing for it.**

## 8. Ratification

| Side | Name | Date | Signature |
|---|---|---|---|
| 8 West ID / Milepost | Kimi (8 West ID ops agent, on Frankie's relayed instruction) | 2026-08-01 | Signed with deployed evidence: `8_west_id` PRs #2 + #3 (master `dc9149c`, `b000930a`); migration `2026-08-01_suite_customer_roles.sql` applied to the `ewid` DB (backup sha256 `6010e4e5…` in `/srv/8west/apps/ewid/deploy-state/`); live `config.php` tile entry `missioncontrol → https://mc.8westit.com/auth/suite` (backup `config.php.20260801-pre-mc-tile.bak`); end-to-end proof — signed in as the `mc-pilot` `client_owner` test identity, minted token signature-verified against the live secret with claims `iss=https://id.8westit.com, sub=t2u5, 8west:tenant=mc-pilot, 8west:products=["missioncontrol"], 8west:role=client_owner`, TTL 28800, cookie `.8westit.com` Secure HttpOnly SameSite=Lax; tile renders for the entitled user. Founder countersignature welcome above this row. |
| Mission Control | | | |

*Change log:*
- *2026-07-31 rev 1 — v1 DRAFT created (8 West side) from the verified production token shape
  and the Option C record; offered to the Mission Control side for review.*
- *2026-07-31 rev 2 — answers to the Mission Control side's five open questions (their PR #43):
  customer role strings FINAL; one tenant per user row recorded as FACT; lapsed-subscription
  behavior added (§3.4); map-by-`sub` rule adopted as a consumer requirement (§4.4) with `sub`
  stability pinned as FACT (§2, §5.5); deny behavior consolidated (§4.2); the adapter-isolation
  obligations adopted (§4.5); staleness corrected — the suite-SSO guard is deployed inert on
  coastline (08f397ae, awaiting only `SUITE_SSO_SECRET` from the 8 West ID side) and the M365
  connector is unparked.*
- *2026-08-01 rev 2 (producer deployed) — the 8 West ID side ships the §3 extension: customer
  role strings live in the `users.role` ENUM; `tenant_products` live with `8west:products` =
  org grant ∪ per-user overrides (control panel + token claim read the same union, PR #3);
  Mission Control tile registered at `/auth/suite`; `mc-pilot` throwaway tenant + `client_owner`
  test identity minted for the cross-side walkthrough; §2 FACTs re-verified against the live
  issuer (sub immutability, always-present `8west:tenant`, slug stability — no rename path
  exists anywhere in the app). The 8 West ID side signs §8.*
- *2026-08-29 authorization-session addendum — records the coordinated consumer-first
  `8west:session_version` and signed authorization-inventory contract, immutable local-session
  pin, exact per-request comparison, one-way legacy-feed bridge, durable strict-mode rollout,
  malformed-v2 refusal, and the bounded 60-second refresh / 15-minute signed-cache availability
  rule.*
