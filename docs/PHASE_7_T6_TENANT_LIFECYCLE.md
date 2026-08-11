# Phase 7 / T-6 — tenant lifecycle (endgame Slice C)

**Implemented 2026-08-09/10 (endgame plan Slice C), with the founder-approved endpoint-reclaim
contract completed in the current lifecycle slice. Production now runs in `pool` mode. The
tenant-loop containment release is deployed at `2d6a5f7` (protected deployment run `31456249510`;
post-deploy audit `31456290491`). Status and release evidence live in
[`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md).**

> **Scope boundary:** automatic tenant provisioning and the customer-facing onboarding wizard are
> separate, later work and remain default-off. This lifecycle contract makes a manually admitted
> tenant safe to suspend, close, or reactivate; it does not turn tenant admission into an open
> signup pipeline.

Already in place before this slice (not rebuilt): the `tenants` registry with its
`active/suspended/closed` lifecycle (T-2), slug-claim login resolution refusing non-active
tenants (T-3), enrollment refusing non-active tenants (T-4), svc-channel derivation (T-5), and
the per-tenant cron loop whose fan-out list skips non-active tenants (Slice B).

## 1. What the current lifecycle contract adds

1. **`tenants.php`** (admin-only, follows `policies.php` patterns; in the Admin nav): list with
   per-tenant ownership counts; create (slug immutable, lowercase, validated by
   `mp_tenant_slug_valid()`, with the reserved `8west`/`internal` slugs refused); rename (display
   name only); suspend; reactivate; and terminal close. Close never deletes or recycles the tenant
   slug. Every action is audited. **The house tenant (id 1) can never be suspended or closed.**
   None of this is billing.
2. **Per-tenant alert recipients editor** on the same page — the write path for Slice B's
   `tenant_settings` storage (validated emails, capped at 20, stored as a JSON array through the
   seam with the explicit target tenant, audited). The house tenant's recipients remain
   config-sourced and are displayed read-only with that stated.
3. **The suspension enforcement sweep** — the closed list, pinned by
   `tests/repo/tenancy_suspension.test.js` (anything not on it is deliberately unaffected):
   login (T-3), enrollment (T-4), cron (Slice B), **svc write doors** (this slice), **agent
   heartbeat** (this slice). Those gates refuse rows that still resolve to a non-active tenant.
   A successfully reclaimed endpoint now resolves to the active house tenant and may keep reporting
   there — that visibility is the purpose of reclaim. Job-result uploads remain drainable so work
   already performed is not discarded.
4. **The `tenant_settings` migration** (`2026-08-10_phase7_t6_tenant_settings.sql`) — the SIXTH
   entry in the protected-migration catalog: one additive table (tenant_id PK + FK to `tenants`,
   `alert_email_to` first, later keys as later pinned columns), the house row seeded NULL.
   Catalog pins, a per-id applier (`apply_phase7_t6_tenant_settings_migration.php`, schema_ok
   including the seed row, refuses without the T-2 anchor), its own confirmation phrase
   (`APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION`), and hermetic fixture tests — all
   drift-checked by `tests/repo/deploy_migration.test.js`.

## 2. Atomic suspend and close

Suspend and close execute as one transaction. The operation:

1. locks the house and target tenant rows in a fixed order and verifies the requested state
   transition;
2. creates or reuses the exact reserved house client **`8 West Reclaimed Devices`**. Its fixed
   system note is a second marker; ordinary client creation/deletion and enrollment-key workflows
   may not commandeer it;
3. locks every non-archived endpoint and refuses the transition if any endpoint lacks valid client
   lineage;
4. disables all active enrollment keys owned through the departing tenant's clients;
5. expires queued/running jobs and pending/approved/dispatched tool invocations, fails unfinished
   patch targets, halts running/paused patch rollouts, marks pending `alert_deliveries` skipped, and
   dead-letters every undelivered `svc_outbox` row by setting `attempts=max_attempts`; both outbound
   queues receive a fixed bounded lifecycle reason;
6. preserves the first `origin_tenant_id`, `origin_client_id`, `origin_client_name`, and
   `reclaimed_at`, moves each non-archived endpoint to the house tenant and reserved client, and
   clears its old site/group placement;
7. changes the tenant status, writes a bounded aggregate audit record, and commits.

Any failure rolls the whole operation back. Enrollment and new job creation take the same tenant
row lock and require the tenant still be active, so a concurrent request either lands before the
transition and is reclaimed/cancelled by it, or runs after it and refuses. There is no ownership
gap between status change and reclaim.

Close is terminal and historical data remains. It is not deletion. Suspended/closed user rows also
remain for history, but the non-active tenant gate refuses their sessions.

## 3. Reactivation is deliberately status-only

Reactivation changes only `suspended` to `active`. It does **not** move reclaimed devices back,
rebuild sites/groups, re-enable enrollment keys, release skipped alert deliveries, or revive
dead-lettered service-outbox rows. An operator must deliberately restore each device and key after
confirming its destination; stale queued notifications and service messages stay retired. This
avoids guessing that an old customer, credential, topology, or outbound message is still valid after
a commercial or security suspension.

## 4. Live pool containment and verification record

Production is in `pool` mode, so identities, keys, cron work, service writes, and heartbeat rows that
still resolve to a non-active tenant refuse. The atomic transition moves every valid non-archived
endpoint to the active house tenant first; those reclaimed endpoints may therefore remain visible
and reporting under 8 West. In-flight job-result uploads remain drainable so work already performed
is not discarded.

The cron/metrics containment slice that keeps one tenant-local failure from starving later tenants
is live at commit `2d6a5f7`: protected deployment run `31456249510`, followed by successful
post-deploy audit `31456290491`. The automatic provisioning pipeline and onboarding wizard are not
part of that release and remain later/default-off.
