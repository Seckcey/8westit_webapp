# Phase 7 / T-6 — tenant lifecycle (endgame Slice C)

**Implemented 2026-08-09/10 (endgame plan Slice C, founder-approved continuous run). Status and
the deploy/migration record live in [`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md).**

> **Scope correction recorded 2026-08-10:** this slice implemented the bounded lifecycle UI below,
> but it did **not** implement the founder-approved T-0 §10.3 endpoint-reclaim outcome. T-0 says a
> suspended/closed tenant's endpoints move to a reserved 8 West house client while preserving
> origin. T-2 created the `origin_*`/`reclaimed_at` columns for that future path; no house client or
> reclaim workflow exists, and this slice instead closes with RESTRICT while live devices/users
> remain. First-client pool onboarding is therefore NO-GO until Frankie either approves building
> reclaim or explicitly supersedes that ruling with RESTRICT. See
> [`PHASE_7_POOL_ACTIVATION_READINESS.md`](PHASE_7_POOL_ACTIVATION_READINESS.md) §2.

Already in place before this slice (not rebuilt): the `tenants` registry with its
`active/suspended/closed` lifecycle (T-2), slug-claim login resolution refusing non-active
tenants (T-3), enrollment refusing non-active tenants (T-4), svc-channel derivation (T-5), and
the per-tenant cron loop whose fan-out list skips non-active tenants (Slice B).

## 1. What the implemented T-6 slice adds

1. **`tenants.php`** (admin-only, follows `policies.php` patterns; in the Admin nav): list with
   per-tenant ownership counts; create (slug immutable, lowercase, validated by
   `mp_tenant_slug_valid()`, the reserved `8west`/`internal` slugs refused); rename (display name
   only); suspend / reactivate; close with **RESTRICT semantics** — refused while the tenant owns
   non-archived devices or active users, and never a delete (the fifteen T-2 FKs forbid it
   anyway). Every action audited. **The house tenant (id 1) can never be suspended or closed** —
   suspending 8 West would stop every cron sweep and refuse every operator sign-in, including the
   admin trying to undo it. **None of this is billing** — deliberately deferred until a second
   real MSP exists.
2. **Per-tenant alert recipients editor** on the same page — the write path for Slice B's
   `tenant_settings` storage (validated emails, capped at 20, stored as a JSON array through the
   seam with the explicit target tenant, audited). The house tenant's recipients remain
   config-sourced and are displayed read-only with that stated.
3. **The suspension enforcement sweep** — the closed list, pinned by
   `tests/repo/tenancy_suspension.test.js` (anything not on it is deliberately unaffected):
   login (T-3), enrollment (T-4), cron (Slice B), **svc write doors** (this slice), **agent
   heartbeat** (this slice). Job-RESULT uploads are deliberately tolerated either way
   (drain-in-flight: refusing a result would lose work a device already performed; starving the
   heartbeat starves all new work anyway).
4. **The `tenant_settings` migration** (`2026-08-10_phase7_t6_tenant_settings.sql`) — the SIXTH
   entry in the protected-migration catalog: one additive table (tenant_id PK + FK to `tenants`,
   `alert_email_to` first, later keys as later pinned columns), the house row seeded NULL.
   Catalog pins, a per-id applier (`apply_phase7_t6_tenant_settings_migration.php`, schema_ok
   including the seed row, refuses without the T-2 anchor), its own confirmation phrase
   (`APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION`), and hermetic fixture tests — all
   drift-checked by `tests/repo/deploy_migration.test.js`.

## 2. The in-session decision (the plan's flagged founder question), decided lean

> *"svc channel: add the tenant-status check to `mp_svc_tenant_gate` or accept that a suspended
> tenant's telemetry still lands — DECIDE in-session, lean refuse-in-pool/tolerate-in-single."*

**Decided: refuse-in-pool / tolerate-in-single**, for both the svc write doors and the agent
heartbeat — implemented now, dormant until the mode flips:

- **Pool mode:** `mp_svc_tenant_gate()` takes the device tenant's lifecycle status (joined from
  `tenants` in each gated endpoint's own row fetch) and refuses non-active — or ABSENT — status
  with the new `tenant_not_active` audit reason. The heartbeat looks the status up (one indexed
  read, pool mode only) and refuses 403 before binding. A suspended MSP's fleet therefore stops
  landing telemetry and stops receiving work the moment the mode is pool.
- **Single mode:** the status is ignored entirely — zero extra reads on the heartbeat, the gate's
  truth table unchanged — so today's production behaviour is byte-identical, and the house tenant
  can never cut off its own channel by a stray status edit.
- `verify_agent` stays identity-only (its pool-mode owner refusal via `tenant_of_agent()` is
  unchanged); the WRITE doors are where suspension bites.

**For Frank to review** (recorded, not blocking): this lean call means that while `tenancy.mode`
stays `'single'`, a suspended tenant's already-enrolled devices keep landing telemetry — only
login, enrollment, and cron stop. That is invisible today (one tenant, never suspended) and
closes automatically at the pool flip. If you want suspension to silence telemetry even in single
mode, that is a one-line widening of the gate's condition — say the word.

## 3. Byte-equivalence in single mode

The gate ignores the status parameter in single mode; the heartbeat adds no query in single mode;
the new page is additive; the migration creates one table nothing reads for the house tenant
(`mp_alert_recipients()`'s tenant-1 branch never touches it) and seeds one NULL row. No switch
flipped, no existing behaviour changed.

## 4. Verification (execution) — see the roadmap entry

Planned for the deploy: migration receipt `verification: ok` with the applier's `schema_ok`
(including the house seed row) after a verified DB backup; `tenants.php` rendered live by an
admin path probe; the drivers' cron outputs unchanged; zero tenancy refusals or fatals.
