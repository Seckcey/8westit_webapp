# 8 West ID → Suite Apps — Claims Contract v1 (DRAFT for ratification)

**Status:** **DRAFT 2026-07-31 — NOT LIVE.** Co-authored by the 8 West ID / Milepost side and the
Mission Control side. Nothing in §3+ is binding until both sides sign §8. Until then, consumers
must treat this document as a proposal and keep failing closed on anything not already verified
in production (§2).

Governing records: `docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md` (APPROVED Option C,
2026-07-07 — separate identities now, shared identity later through the neutral layer that now
exists as 8 West ID), `docs/MONETIZATION_STRATEGY.md` (multi-tenant = Stage B, deferred;
reconfirmed 2026-07-30), founder doctrine 2026-07-30 (MC 3.2 = 8 West's SaaS subscription
billing; Coastmark = the MSP's internal books; the Microsoft 365 connector is PARKED).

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

- `sub` = `t{tenant_id}u{user_id}` (numeric ids from the 8 West ID database).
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

1. **Two new customer role strings**, added to the `users.role` enum by migration:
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
4. **Claim stability:** v1 changes are **additive only**. No claim is renamed, removed, or has
   its meaning changed without a new contract version (§5).

## 4. Consumer rules (every suite app, incl. Mission Control)

1. **Verify the signature FIRST** with the configured secret; then `iss`, `exp`, and the required
   claims (`sub`, `email`). No claim is trusted before signature verification.
2. **Fail closed on every error shape** — bad signature, expired, missing claim, unknown role.
3. **Role gating by audience:**
   - Customer-facing apps accept exactly `client_owner` / `client_staff` for customer surfaces
     and must **deny staff roles there** (staff reach staff tooling, not customer views).
   - Internal apps (Milepost) accept staff roles only and deny customer roles outright —
     Milepost stays internal/operator-facing by design (Option C hard rules).
4. **Authorization is app-side.** The token says WHO the user is and which PRODUCTS they may
   enter; WHAT they may see inside an app is enforced by that app (e.g. Mission Control scopes
   every Milepost-read query by the viewer's mapped client folders — app-level, tested).
5. **Identity mapping, never reuse:** a consumer maps the tenant/user claims to its own records
   (Mission Control: Business ↔ tenant ↔ Milepost client folders, 1:many, via a separate stable
   reference key). A consumer never repurposes another product's rows as login accounts.

## 5. Producer rules (8 West ID)

1. Additive-only changes within v1 (new role values, new products, new optional claims are OK;
   renaming/removing/redefining is NOT — that requires `CLAIMS_CONTRACT_V2`).
2. Role enum migrations are announced here BEFORE deploy, with the exact new strings.
3. Tenant slugs: unique, lowercase, stable; never recycled to a different organization.
4. The reserved slugs (`8west`, `internal`) never denote a customer org.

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
- The Microsoft 365 connector — **PARKED** by the founder; design so mail is a pluggable module
  behind the tenant boundary, never load-bearing for it.

## 8. Ratification

| Side | Name | Date | Signature |
|---|---|---|---|
| 8 West ID / Milepost | | | |
| Mission Control | | | |

*Change log: 2026-07-31 — v1 DRAFT created (8 West side) from the verified production token
shape and the Option C record; offered to the Mission Control side for review.*
