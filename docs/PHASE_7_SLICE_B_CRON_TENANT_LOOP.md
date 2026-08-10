# Phase 7 / Slice B — the cron per-tenant loop, and the seam ledger's close (0/0)

**Implemented 2026-08-09 (endgame plan Slice B, founder-approved continuous run). Status and the
deploy record live in [`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md); this document
records what shipped, the semantics it pins, and why single-tenant behaviour is byte-equivalent.**

Design inputs: [`PHASE_7_ENDGAME_PLAN.md`](PHASE_7_ENDGAME_PLAN.md) (Slice B — the measurements
taken the night before), [`PHASE_7_T0_TENANCY_DECISIONS.md`](PHASE_7_T0_TENANCY_DECISIONS.md) §5
(one seam, closed world, fail closed).

---

## 1. What shipped

**The seam ledger is CLOSED: 0 files / 0 raw scoped calls** (54 → 0; eleven files left the ledger
in this one PR, which is how the guard requires it — `tests/repo/tenancy_seam.test.js`). Every SQL
statement in `portal/{lib,public,cron}` that touches a tenant-scoped table now runs through
`tenant_query()` / `tenant_prepare()`, and a new raw one is a build failure with no ledger left to
hide behind.

1. **The per-tenant cron loop.** Six drivers — `alerts_dispatch`, `automation_run`,
   `script_dispatch`, `patch_rollout`, `svc_dispatch`, `isolation_watch` — iterate
   `mp_active_tenants()` and run their existing bodies inside `tenant_scope($tid, …)`.
   (`isolation_watch` and `svc_dispatch` were not on the ledger themselves but call ledger
   libraries, so they loop too; `metrics_rollup` and `installer_drift_check` touch no scoped table
   and are deliberately untouched.)
2. **Tenant-bounded driving reads.** The drivers' selection queries carry explicit tenant
   predicates bound to the loop tenant: `automations`/`script_schedules`/`patch_rollouts`/
   `svc_outbox` by their own `tenant_id`; alert candidates, sweeps, and probe lists by the device
   owner (`agents.tenant_id`, ruling R3). The scope resolvers follow: `patch_ring_agents()` is
   tenant-bounded directly; the byte-frozen `schedule_scope_agents()` is composed with the new
   `mp_tenant_scope_agents()` at the dispatcher call site (the same composition pattern as the
   Mac-eligibility filter). `automation_run`'s under-lock re-read re-asserts the owner, so a
   device reassigned between list and fire cannot be targeted.
3. **The five per-request caches are keyed by (effective tenant, agent)** —
   `alert_thresholds_for_agent`, `alert_dependency_suppression`, `maintenance_active_for_agent`
   (alerts.php), the `automation_matches` chain memo (automation.php), and
   `patch_settings_for_agent` (patch.php). An agent belongs to one tenant so the keys never
   collided; the prefix makes a wrong-bind bug a wrong-tenant MISS (recomputed, correct) instead
   of a poisoned HIT.
4. **Per-tenant alert recipients** (`mp_alert_recipients()` in the seam): the house tenant
   (tenant 1) resolves from `cfg('alerts')` exactly as before — same extraction, byte-identical —
   and any other tenant resolves from its own `tenant_settings` row, IN-APP-ONLY (empty) until
   T-6's UI stores addresses. Config webhooks are house-only. The helper takes the alert's
   LINEAGE tenant (alert → `agents.tenant_id`), never the bound tenant, for the same reason the
   T-5 outbox stamps do. `tenant_settings` joined the scoped-table vocabulary ahead of its T-6
   migration, so no raw read of it can ever ship; until the table exists the helper answers
   in-app-only for non-house tenants.
5. **The libraries route through the seam** with the standing re-throw carve-out
   (`TenantScopeMissing`/`TenantNotScoped` never read as an empty list, a default, or a silent
   no-op): alerts.php, policy.php, patch.php, scripts.php, automation.php,
   automation_approval.php, svc_notify.php.

## 2. Semantics pinned here

- **Suspension = no cron work** (pinned on `mp_active_tenants()`, tested in
  `portal/tests/tenancy_test.php`): a tenant whose status is not `active` gets no offline sweep,
  no evaluation, no reminders, no baseline sweep, no delivery drain (its pending outbox rows WAIT,
  unread — nothing is marked failed or skipped by suspension itself), no event automation, no
  scheduled dispatch, no patch-rollout progress, no svc emission, no isolation probe.
  Reactivation resumes everything on the next tick.
- **`global` scope means "all of THIS tenant's agents", never "any agent"** — structurally, because
  matching runs inside the per-tenant scope over tenant-bounded reads. The T-SR drill must still
  prove it adversarially (a tenant-2 global automation must never touch a tenant-1 device).
- **Per-tenant limits.** The outbox drains (alert deliveries LIMIT 100, svc LIMIT 10) and the
  reminder sweep (LIMIT 200) are now per tenant per tick. With one active tenant these are
  exactly today's global caps.
- **Engine tuning stays global.** `alerts.max_attempts`, reminder/baseline config, patch gate
  config remain `config.php` reads — recipients are the only per-tenant surface in this slice
  (per-tenant tuning is future T-6+ work, deliberately not smuggled in here).
- **T-5's lineage stamps are untouched** — `alert_enqueue()` and `svc_notify_alert_event()` still
  derive the row tenant from the alert's device, never from the bound tenant.

## 3. Why single-tenant behaviour is byte-equivalent

With exactly one ACTIVE tenant (production today: the house tenant, id 1):
`mp_active_tenants()` returns `[1]`, so each driver runs its body once, bound to tenant 1 —
the seam resolves and prepares statements unmodified (no injected predicate; T-2 backfilled every
row to tenant 1, so every `tenant_id = 1` predicate matches every row a query matched before).
Cache keys gain a constant `1:` prefix (same hits); recipients resolve through the house branch
(same cfg extraction); ORDER BY clauses and limits are unchanged. The drivers' stdout shape is
unchanged for one tenant (the loop prints each section once).

## 4. Guard and test changes

- `tests/repo/tenancy_seam.test.js`: LEDGER `[]`, total `0` — the closed world now admits no raw
  scoped SQL anywhere in the scan roots.
- `tests/repo/phase4a2_containment.test.js`: eight ENGINE_FROZEN functions re-pinned after
  one-by-one review (mechanical seam routing, refusal re-throw carve-outs, the tenant-prefixed
  memo key). `schedule_is_due` and `schedule_scope_agents` remain byte-identical to the
  pre-sprint base. The reviewed-re-pin note lives beside the hashes.
- `tests/repo/phase2_3_dependency_suppression.test.js`: the fail-toward-delivery pin tracks the
  tenant-prefixed memo key (property unchanged).
- `portal/tests/tenancy_test.php`: +9 checks (the fan-out list selects active tenants only; the
  recipients matrix: house byte-equivalence, other-tenant isolation, webhooks never leak,
  missing-storage tolerance).
- `portal/tests/svc_notify_test.php`: **found ORPHANED and already broken by T-5** (never named in
  ci.yml; the tenant-stamped enqueue failed its pre-tenancy fixtures and nothing noticed — the
  exact LAN-suites lesson). Fixtures repaired to the live shape (tenant columns, tenant-1 bind)
  and the suite is **wired into CI**.

## 5. Verification (execution, not DEPLOY OK) — and the require-chain incident it caught

All six drivers were executed manually on the production host BEFORE the deploy (baselines) and
AFTER it. The first post-deploy run caught a real regression within one cron tick:
`automation_run` and `script_dispatch` reported `internal_error=1` — their require chains
(`automation.php`/`scripts.php` → `bootstrap.php`) never load `tenancy.php`, so
`mp_active_tenants()` was undefined on exactly those two drivers (the other four load the seam
transitively via `alerts.php`/`svc_notify.php`). The hermetic containment fixture had masked it:
its unreachable-DB config stops execution at the connect, before the loop's first tenancy call.

**Failure mode: closed.** For ≈11 minutes (deploy `31347216260` at 01:29:47Z → hotfix deploy
`31347713629` at 01:40:58Z, PR #301) event automation and scheduled dispatch did nothing at all —
no dispatch, never wrong-tenant work. The hotfix is two tolerant `require_once` lines.

**Post-hotfix evidence (2026-08-10 ~01:41Z, production):**
- `deploy-state/current.sha` = `76eaaac5…`; all six drivers ran clean with outputs
  byte-shape-identical to the pre-B baselines for tenant 1.
- `script_dispatch` immediately fired the delayed catch-up tick THROUGH the per-tenant loop:
  `fired=1`, traced end-to-end — job 1164 ← schedule 2 → agent 4, `device_tenant=1`, claimed and
  completed (`done`) by the agent within the minute. The strongest execution proof available: the
  loop dispatched real production work, to the right tenant's device, under the approval-guarded
  transaction.
- Zero `MP_TENANCY_REFUSED`, zero PHP fatals in the application log; `/login.php` HTTP 200 in
  0.067s.
