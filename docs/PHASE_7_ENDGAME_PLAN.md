# Phase 7 endgame — the plan to a tenancy-complete deployment

**Written 2026-08-09 (medium-effort prep session), founder-directed: "get the whole multi-tenant
deployed in the next 12 hours."** This document is the work breakdown the implementation session
executes. It contains measurements taken tonight, the design decisions already settled, and the
open decisions each slice must make. Status lives in the roadmap, not here.

**Honest scope statement.** "Deployed" here means: every remaining tenancy code slice live in
production, the seam ledger at zero, T-6 lifecycle shipped, and the T-SR drill executed. It does
NOT mean a second real MSP can onboard — that is separately blocked by the Authenticode
wider-rollout gate (client-by-client founder approval after T-SR passes, gate doc §4) and by the
`tenancy.mode = 'pool'` flip, which is a founder release decision taken only after T-SR results
are reviewed. Two doors, not one (T-0 §8). Nothing in this plan flips `tenancy.mode`.

---

## Slice A — the two queued small fixes (start here, one PR)

1. **`svc_auth.php` path-only tolerance removal** — precondition SATISFIED (M18 verified
   2026-08-09 ~23:51Z). Remove the `if (!$ok && $query !== '')` fallback branch and update the
   header comment. Portal verifier becomes as strict as the backend's.
2. **The two deferred LAN fixes** (queued since 2026-08-07): MAC-based node matching in the LAN
   discovery merge, and the honest wake verdict (the portal currently implies success when the
   machine's BIOS never had WoL enabled — say "packet sent, wake unconfirmed" unless presence
   actually returns).

Small, independent of everything below, deployable in the same PR.

## Slice B — the cron per-tenant loop (blocker 2; pays off the ENTIRE remaining ledger)

The 11 ledger files (4 cron drivers + 7 shared libraries, 54 raw calls) are all blocked on this
one design. Measurements from tonight:

- **Driving reads to scope** (must become per-tenant): `alerts_dispatch.php` (evaluation sweep,
  rollup/sample aggregation at lines ~64/116/127/139, delivery queue read ~177),
  `automation_run.php` (`SELECT * FROM automations WHERE is_enabled=1` line 41 + alert matching),
  `script_dispatch.php` (`SELECT * FROM script_schedules WHERE is_enabled=1` line 51),
  `patch_rollout.php` (24 statements, the largest driver).
- **The five per-request caches** (`static $cache`) are ALL keyed by agent id:
  `alerts.php` `alert_thresholds_for_agent`/`alert_dependency_suppression`/
  `maintenance_active_for_agent`, `automation.php` scope matcher, `patch.php`
  `patch_settings_for_agent`. An agent belongs to one tenant, so the keys never collide across
  tenants — the REAL hazard is computing a value for tenant B's agent while tenant A is bound
  (seam-filtered reads return empty → a wrong default gets cached). Harden anyway: prefix every
  cache key with the effective tenant (`tenant_effective() . ':' . $agentId`), which makes a
  wrong-bind bug produce a wrong-tenant MISS instead of a poisoned HIT.
- **The `global`-scope automation hazard** (worse-than-recorded note in NEXT.md): under the loop,
  `scope_type='global'` must mean "all of THIS tenant's agents", never "any agent". This falls
  out structurally if matching runs inside the per-tenant scope (the alerts join is then
  tenant-filtered and `automations` rows are tenant-scoped), but the drill must prove it: a
  tenant-2 global automation must never touch a tenant-1 device.
- **Recipients:** `alert_enqueue()` snapshots recipients from `cfg('alerts')` (global config,
  lines ~352). Per-tenant design, DECIDED tonight to keep the schema additive and today's
  behaviour byte-identical: recipients resolve through a new seam helper —
  **tenant 1 (the house tenant) falls back to `cfg('alerts')` exactly as today; any other tenant
  reads its own stored recipients and gets in-app-only (empty list) until T-6's UI sets them.**
  Storage lands in the T-6 migration (below), so Slice B can ship the helper with the fallback
  first and stay migration-free.

**Loop shape:** each cron driver iterates active tenants (`SELECT id FROM tenants WHERE
status='active'` — suspended/closed tenants get NO cron work: no alert evaluation, no automation,
no patch rollout, no script dispatch; document this as the suspension semantics) and runs its
existing body inside `tenant_scope($tid, …)`. The T-5 outbox stamps deliberately do NOT depend on
the bound tenant (lineage-derived) and stay untouched. Every file leaving the ledger comes off
`tests/repo/tenancy_seam.test.js`'s LEDGER in the same PR (guard: ledger only shrinks; total
54 → 0).

**Order within B:** libraries first (route reads through the seam under whatever tenant is
effective — behaviour identical in single mode), drivers last (add the loop). Single-tenant
production semantics must be byte-equivalent: with exactly one active tenant the loop visits
tenant 1 once and every seam predicate resolves to today's rows.

## Slice C — T-6 tenant lifecycle (admin UI + enforcement + the recipients storage)

Already in place (do not rebuild): the `tenants` registry with
`status ENUM('active','suspended','closed')`, slug-claim resolution refusing non-active tenants
at login (T-3, seven-reason deny), enrollment refusing non-active tenants (T-4), svc-channel
derivation (T-5). What T-6 adds:

1. **Admin page `tenants.php`** (admin-only, follows `policies.php` patterns): list tenants,
   create (slug + name; slug immutable, lowercase, validated against the T-3 producer rules),
   rename (display name only), suspend / reactivate / close. **Closing is refused while the
   tenant owns non-archived agents or active users** (RESTRICT semantics matching the FKs — no
   cascade delete, ever). Every action audited. Creating/suspending is NOT billing — billing is
   deliberately deferred (meaningless before a second real MSP; record as such).
2. **Suspension enforcement sweep:** login already refuses; verify and pin what suspension means
   for the OTHER doors — svc channel (T-5 gate derives from the agents row: add the tenant-status
   check to `mp_svc_tenant_gate` or accept that a suspended tenant's telemetry still lands —
   DECIDE in-session, lean refuse-in-pool/tolerate-in-single), agent polling, cron (Slice B
   already skips non-active). One guard test pins the closed list of suspension effects.
3. **The recipients storage migration** (`2026-08-10_phase7_t6_tenant_settings.sql`): a
   `tenant_settings` table (tenant_id FK, `alert_email_to` JSON or TEXT, room for later keys) —
   additive, FK'd, house tenant seeded empty (= fallback to config). Applying it to production
   uses the pinned protected-migration mechanism (sixth catalog entry) — same path T-2 proved.
4. NEXT.md + roadmap records per the usual routine.

## Slice D — T-SR: the adversarial leak drill (ULTRACODE session; blocks any second real MSP)

Runs AFTER A–C are deployed. Seed a drill tenant (tenant 2, recognisable marker data: client,
device row, user, script, alert) IN PRODUCTION via the T-6 UI (founder-authorized), then attempt
to reach tenant-2 data from tenant-1 sessions (and vice versa) through EVERY surface, exactly as
T-0 §6 prescribes: pages, JSON endpoints, CSV/exports, Westy/assistant, the RT channel
(dispatch/presence with forged tenant params), svc endpoints with forged claims, enrollment
cross-tenant re-enroll, URL id probing (foreign ids must 404 like archived ids), aggregates and
dashboards, the installer pages. Also drill the ten threat-model rows by name. Every finding gets
verified adversarially before it is reported; fixes are their own approved slices. The drill
tenant is suspended (not deleted) afterward and kept for future drills. **The wider-rollout gate
and the `tenancy.mode` flip both stay closed until Frank reviews the drill report.**

## Sequencing for the 12 hours

1. Max session: A → B → C, each slice PR → green CI → merge → protected deploy → verify by
   execution → record (the two-prompt routine collapses to one continuous approved run; T-6's
   migration ships through the pinned mechanism).
2. Ultracode session: D, producing a findings report for the founder.
3. Founder decisions after D: `tenancy.mode` flip timing, wider-rollout per-client approvals,
   billing design trigger.
