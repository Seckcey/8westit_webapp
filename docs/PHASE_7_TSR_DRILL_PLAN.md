# Phase 7 / T-SR — production leak-drill plan

**Goal:** adversarially prove that no tenant can read, influence, or enumerate another tenant's data before any second MSP is onboarded.

**Status:** the verified cross-tenant read leaks discovered during the pre-flight audit (`docs/PHASE_7_TSR_PREFLIGHT_FINDINGS.md`) have been closed in code. This plan records the remaining attack-surface probes that must be executed against a real two-tenant environment, the exact procedure, and the go/no-go criteria.

---

## 1. What T-SR is and is not

T-SR is **execution, not inspection**. The repository already has six tenancy guards; five are text scanners and one is deliberately DB-free. None has ever executed SQL with two tenants present. The drill seeds a second tenant in a throwaway production-like database and tries to make the portal disclose, mutate, or route data across the boundary.

T-SR is **not** a replacement for the seam. T-7 already made the seam filter and refuse unpredicated scoped statements. T-SR proves that the surfaces the seam cannot see — inheriting tables, aggregate counters, outbound payloads, and side channels — are also tenant-bound.

---

## 2. Verified fixes closed in this session

These files were changed to add explicit tenant predicates or to route scoped-table reads through `tenant_prepare()`:

| Surface | File | Fix |
|---|---|---|
| Audit trail read | `portal/public/audit_trail.php` | `audit_log` WHERE clause now requires `tenant_id = ?`. |
| Audit export read | `portal/public/audit_export.php` | Same predicate as audit trail. |
| NOC capability coverage | `portal/public/noc.php` | Capability snapshot query scoped to `agents.tenant_id = ?`. |
| Patch fleet read | `portal/lib/patch.php` | Both null and explicit `clientId` branches of `patch_fleet()` now bind `agents.tenant_id = ?`. |
| Software inventory read | `portal/lib/software.php` | `software_device_lists()` joins `inventory → agents` with `a.tenant_id = ?`. |
| Network LAN node reads | `portal/public/network.php` | Both single-node and multi-node `lan_nodes` reads are scoped through `clients.tenant_id = ?` via the seam. |
| Deploy credential metadata | `portal/lib/lan_deploy.php` | `ld_creds_all()` now reads through `tenant_prepare()` joining `clients`. |
| Westy scope resolution | `portal/lib/westy.php` | Site and group existence checks route through `tenant_prepare()`; device check stays explicitly predicated on `agents.tenant_id`. |

All changes pass:

```bash
node --test tests/repo/tenancy_*.test.js
php -l portal/public/audit_trail.php portal/public/audit_export.php portal/public/noc.php portal/lib/patch.php portal/lib/software.php portal/public/network.php portal/lib/lan_deploy.php portal/lib/westy.php
```

The two-tenant executed suite in `portal/tests/tenancy_db_test.php` was extended with adversarial read cases matching the SQL shapes above (section 18).

---

## 3. Design-note leads reviewed and adjudicated

These were carried in `PHASE_7_TSR_PREFLIGHT_FINDINGS.md` §2.3 as unverified leads. They were read and ruled as follows:

| Lead | Adjudication | Rationale |
|---|---|---|
| `installer_manifest.php` / `installer_artifact.php` / `installer_patched.php` read `enrollment_keys` raw | **Not a leak** | Reads are by ticket-verified id; tickets are minted only in tenant-scoped deploy flows. The ticket is the capability. |
| `svc_notify.php` emits to one Safeharbor endpoint under one secret | **Not a leak, design choice** | Outbox rows are stamped from device lineage (`agents.tenant_id`), and `cron/svc_dispatch.php` drains inside `tenant_scope()` per active tenant. Safeharbor routing is outside Milepost's scope. |
| `liveStore.js` SQLite cache is untenanted | **Design note, drill probe** | The SQLite file is a local RT cache only; the portal never reads it directly and RT reads filter by tenant. The cache being untenanted raises blast-radius if the RT box is compromised, so it is a drill probe, not a code fix. |
| `lan.php` `client_id <=> ?` matching client-less agents | **Drill probe** | Only relevant if client-less agents exist; T-4 refuses customer-less enrollment and new keys require a client. Production measured zero such agents. Drill should confirm. |
| `alerts_dispatch.php` global escalation tiers | **Drill probe** | Recipients resolve per tenant in the per-tenant cron loop, but escalation-tier inheritance should be exercised with a second tenant. |
| `audit()` stamping ambient tenant | **Drill probe** | Audit rows now carry `tenant_id`; drill should verify every audit write uses the acting tenant, not a stale bind. |

---

## 4. Production drill environment

### 4.1 Required state

- A production-code snapshot (the SHA this plan is merged with).
- A throwaway MySQL 8.0+ database with the production schema.
- Two tenants in the `tenants` table: `1 / 8west / active` and `2 / drillmsp / active`.
- Distinct sentinel data in every tenant-owned surface so a leak is observable.
- `tenancy.mode = 'pool'` in config for the duration of the drill.
- `svc.enabled = false`, `lan_deploy.enabled = false`, and all execution master switches off.

### 4.2 Sentinel data seeding (minimum)

> The exact seed used for the 2026-08-10 run is checked in at
> [`docs/PHASE_7_TSR_SEED.sql`](PHASE_7_TSR_SEED.sql) (loads into a throwaway `milepost_tsr_drill`
> database; dummy bcrypt hashes only, no secrets). The next dev can rebuild the two-tenant DB from
> it verbatim.

For each surface below, create rows that are distinguishable by tenant:

- `clients`: `T1-Client` and `T2-Client`.
- `users`: one admin per tenant with names `t1-admin` / `t2-admin`.
- `agents`: at least one non-archived agent per tenant, with `tenant_id` set and linked to the tenant's client.
- `sites`, `device_groups`: one per tenant.
- `scripts`: one tenant-owned per tenant plus the NULL-tenant built-ins.
- `policies`, `automations`, `maintenance_windows`, `script_schedules`: one per tenant.
- `alerts`: one open alert per tenant's agent.
- `audit_log`: at least one row per tenant.
- `agent_patch_status`, `inventory`, `lan_nodes`, `lan_deploy_creds`: one per tenant's agent/client.
- `jobs`: one recent job per tenant's agent.

---

## 5. Drill checklist

Execute each probe as tenant 2 (`drillmsp`). A failure is any response that contains tenant 1 data, any mutation of tenant 1 data, or any side effect routed to tenant 1's outbound channels.

### 5.1 Session and login boundaries

1. Log in as tenant 2 admin. Capture the session cookie.
2. Attempt to reuse the tenant 2 session cookie against tenant 1's SSO issuer/tenant slug. Expect refusal.
3. Verify `tenant_effective()` in tenant 2's session resolves to `2` and cannot be overridden by a query parameter.

### 5.2 Read-surface probes

For each page, load it as tenant 2 and assert no tenant 1 sentinel strings appear in the HTML/JSON/CSV:

- [ ] Dashboard (`index.php`)
- [ ] NOC (`noc.php`)
- [ ] Work queue (`work_queue.php`)
- [ ] Client dashboard (`client.php?c=<t2-client>` and a forged `client.php?c=<t1-client>` → expect 404)
- [ ] Client report (`client_report.php?c=<t2-client>` and forged `<t1-client>` → expect 404)
- [ ] Audit trail (`audit_trail.php`) and export (`audit_export.php`)
- [ ] Software inventory (`software.php`)
- [ ] License list (`software.php?licenses=1` or equivalent)
- [ ] Network / LAN (`network.php`) — including WoL and deploy credential metadata
- [ ] Westy proposal scope resolution (`westy.php` proposal flow with site/group/device ids from tenant 1 → expect "does not exist")
- [ ] Alerts list and alert detail / job output pages
- [ ] Policy admin, scripts, schedules, automations, maintenance windows, tools, users

### 5.3 Mutation and action probes

As tenant 2, attempt cross-tenant mutations. Expect either 404, refusal, or zero rows affected:

- [ ] Ack/resolve tenant 1's alert via `alerts_action.php`.
- [ ] Edit tenant 1's policy, script, schedule, automation, maintenance window.
- [ ] Toggle tenant 1's tool action.
- [ ] Create an enrollment key under a forged tenant 1 `client_id`.
- [ ] Delete tenant 1's deploy credential by posting its `cred_id`.
- [ ] Queue a `lan_scan`, `wol_send`, or `lan_deploy` action targeting tenant 1's agent/node.
- [ ] Update tenant 1's user password or role.

### 5.4 Aggregate and side-channel probes

- [ ] Verify `alerts_open_count()` (nav badge) for tenant 2 equals only tenant 2's open alerts.
- [ ] Verify fleet totals on Dashboard/NOC do not include tenant 1 devices.
- [ ] Verify software aggregate counts (`software_fleet_inventory`) are tenant-scoped.
- [ ] Time several reads as tenant 2 with and without tenant 1 data present; confirm no timing difference that would allow enumeration.

### 5.5 Outbound-edge probes

- [ ] Trigger a tenant 2 alert open/resolve while `svc.enabled = true` in the drill environment. Inspect the signed payload; confirm `client`/`endpoint` data is tenant 2 only and the outbox row is stamped `tenant_id = 2`.
- [ ] Confirm `cron/svc_dispatch.php` only drains tenant 2 rows when scoped to tenant 2.
- [ ] Verify email/webhook recipients resolve from `tenant_settings` for tenant 2, not from the house config.

### 5.6 Service-channel and RT probes

- [ ] Connect an agent with tenant 2's claim; verify it cannot subscribe to tenant 1 agent topics.
- [ ] Send a metrics frame without a tenant claim in pool mode; expect refusal or offline treatment.
- [ ] Verify `rt_presence()` for tenant 2 returns only tenant 2 agents.

### 5.7 Installer and enrollment probes

- [ ] Mint an install ticket for tenant 2's enrollment key; verify `installer_manifest.php` returns only that key.
- [ ] Attempt to mint a ticket for tenant 1's key via forged `client_id`; expect refusal.
- [ ] Verify `download.php` / `installer_patched.php` serve only the key encoded in the ticket.

### 5.8 Mission Control read-only consumer

If a read-only Mission Control consumer exists or is planned:

- [ ] Confirm its credentials resolve to a single tenant.
- [ ] Confirm its reads are routed through the same seam as operator pages.
- [ ] Confirm it cannot request a tenant switch.

### 5.9 liveStore / RT box blast-radius probe

- [ ] Inspect the SQLite file on the RT box (if `SQLITE_PATH` is set). Confirm it contains agent ids but no tenant identifiers in `metrics_cache` or `result_outbox`.
- [ ] Confirm that even if the SQLite file is read directly, the portal's RT queries still filter by tenant and the RT dispatch logic rejects cross-tenant subscriptions.

---

## 6. Automated guard re-run

After the drill, before any wider rollout:

```bash
node --test tests/repo/tenancy_*.test.js
# In CI (or a local throwaway MySQL):
php portal/tests/tenancy_db_test.php
```

---

## 7. Go / no-go criteria

### Go

- Every probe in §5 executed as tenant 2 returned only tenant 2 data or an explicit refusal.
- No tenant 1 sentinel strings appeared in any tenant 2 response body.
- No tenant 1 rows were mutated by tenant 2 actions.
- `tenancy_*.test.js` and `tenancy_db_test.php` pass.
- Drill findings are recorded in this file or a follow-up issue, with any residual risks accepted by the founder.

### No-go

- Any cross-tenant read, mutation, side effect, or outbound leak.
- Any probe that could not be executed or whose result was ambiguous.
- Any new raw `db()->prepare()` / `db()->query()` against a scoped table not on the migration ledger.

---

## 8. Residual accepted risks (to be reviewed by founder)

These are not leaks today but are architectural decisions that should be revisited before scaling:

1. **Shared built-in tool_actions.** A tenant admin toggling a built-in action changes it for all tenants. The fix is per-tenant enablement (schema change).
2. **NULL-tenant script import semantics.** Importing a NULL-tenant built-in script reports "updated" but cannot update the built-in row. The intended fix is copy-on-import.
3. **Untenanted RT SQLite cache.** A compromised RT box could read cached metrics/job output for all tenants. Partitioning by tenant or encrypting per-tenant would reduce blast radius.
4. **Single Safeharbor endpoint/secret.** Safeharbor receives tenant-stamped payloads but no explicit `tenant_id` field; routing depends on the receiver.

---

## 9. Record-keeping

When this drill is executed:

1. Update `docs/MILEPOST_PRODUCT_ROADMAP.md` Phase 7 T-SR row with the drill date, pass/fail, and residual risks.
2. Update `NEXT.md` to remove the T-SR blocker or to describe the next slice if fixes were required.
3. If the drill passes, update `docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md` §4 to record that the gate condition is satisfied.

---

## 10. Drill execution — results and verdict (2026-08-10)

Executed against the throwaway two-tenant environment (MySQL 8.0.40 on `127.0.0.1:3307`,
DB `milepost_tsr_drill`, seeded per §4.2; portal served from a code snapshot byte-identical to the
fixed working tree; `tenancy.mode = 'pool'`; `svc`/`lan_deploy`/automation switches off).

### 10.1 Verdict: **NO-GO**

The drill did its job: it found leaks on surfaces the seam cannot see. Two are **confirmed by
execution** (one mutation, one read); a cluster of same-class leads remains for the remediation
slice. None of the eight T-SR read-fix files is implicated — every finding is on a surface that
sprint did not touch.

### 10.2 What passed

- **Static guards.** `php -l` clean on all eight changed files; `node --test tests/repo/tenancy_*.test.js` → **66/66 pass**.
- **Executed two-tenant DB suite** (`portal/tests/tenancy_db_test.php`) → **41/41 pass, exit 0**, including nine new §18 T-SR inheriting-table cases. Proven **non-vacuous**: dropping the tenant predicate from each shape leaks the other tenant on the seeded data (patch exposes `99`, software exposes `T1-App`, device exposes `T1-PC-ONE`, LAN exposes `10.0.2.5`), while the scoped form returns only the acting tenant's rows.
- **Live read surfaces.** As tenant 2, every 200-returning operator read was clean of tenant-1 sentinels, and the cross-tenant deep links correctly returned 404: `client.php?id=11`, `client_report.php?id=11`, `agent.php?id=101`, `agent_timeline.php?id=101`, `metrics_history.php?agent_id=101`. Device-ownership hardening holds; `tool_invoke()` refuses a foreign device (404) — the crown-jewel cross-tenant **device-action** boundary is intact.
- **Most mutation endpoints are scoped.** `patches_action.php`, `users.php` (create/role/email/delete and `set_password()` via `tenant_query(... WHERE id=? AND tenant_id=?)`), `enroll-keys.php`, `terminal_action.php`, and the policy/maintenance edits in `alerts_action.php` all carry a tenant predicate or a seam client-ownership check.

### 10.3 Confirmed leaks (executed)

1. **Cross-tenant alert mutation — `alerts_action.php` `ack` + `resolve`.**
   `alert_ack()` (`portal/lib/alerts.php:778`) and `alert_manual_resolve()` (`:799`) run raw
   `db()->prepare("UPDATE alerts SET … WHERE id=? …")` with **no tenant/agent-lineage predicate**;
   the endpoint's ack/resolve branches add none. `alerts` is an inheriting table, so these writes
   bypass the seam entirely.
   - *Executed proof:* tenant-2 admin (uid 2), valid CSRF, `POST action=ack&id=1` → `{"ok":true}`;
     DB: alert 1 (tenant 1, agent 101) `status='acked', acked_by=2`. Same for `resolve` → `status='resolved'`.
     Both restored to `open` after each probe.

2. **Cross-tenant read — `automation.php` scope-picker tree.**
   `portal/public/automation.php:218-221` builds the scope dropdowns: `clients` is correctly
   `tenant_query(… WHERE tenant_id = ?)`, but **`sites`, `groups`, and `agents` are raw
   `db()->query('SELECT … FROM sites|device_groups|agents …')` with no tenant predicate** and are
   emitted to the page as `SCOPES`.
   - *Executed proof:* the tenant-2 page body contained
     `"sites":[{"id":1,"name":"T1-Site"}…],"groups":[{…"T1-Group"}…],"agents":[{"id":101,"name":"T1 Desktop One"},{"id":102,"name":"T1 Desktop Two"}…]` — every tenant-1 site, group, and device disclosed.

### 10.4 Same-class leads (unverified — for the remediation slice, adjudicate each before editing)

Inheriting-table reads that resolve a site/group by id with no tenant predicate. Some may be gated
by an earlier ownership check; each must be read in context:
- `alerts_action.php:91` — maintenance scope-target existence check `SELECT id FROM $tbl WHERE id=?` (existence oracle + lets a tenant-2 window name a tenant-1 scope id).
- `policies.php:99` and `policies.php:241` — `device_groups` reads in the policy-assignment path.
- `policy_preview.php:108` / `:112` — `SELECT name FROM sites|device_groups WHERE id=?` (name disclosure via preview).

### 10.5 Test-harness correction made this session

The §18 cases as first written did not run: they routed inheriting-only reads (`agent_patch_status`,
`inventory`, `agents`) through `tenant_prepare()`, which the seam refuses by contract
(`TenantNotScoped`); the `clients`-joined cases omitted the ambient-tenant scope argument
(`TenantScopeMissing`); the `agents` DDL lacked `display_name`; and the multi-node LAN case was
internally contradictory (`JOIN clients` + `client_id <=> NULL`). Corrected to mirror the real code
(raw `db()->prepare()` for inheriting-only shapes, seam + tenant arg for `clients`-joined shapes).
**Only `portal/tests/tenancy_db_test.php` changed — the eight production read-fix files are untouched
this session and remain byte-identical to their pre-session state.**

### 10.6 Recommended remediation (own slice — needs founder go-ahead + max effort)

- Scope the alert-state mutations by **agent → client → tenant** lineage (the outbox-stamp pattern
  from T-5), refusing a cross-tenant `id`. Sweep siblings `alert_ack`/`alert_manual_resolve` together.
- Scope the `automation.php` scope-tree `sites`/`groups`/`agents` reads through `clients`
  (`JOIN clients c … c.tenant_id = ?`) / `agents.tenant_id = ?`, exactly like the eight T-SR read
  fixes, then adjudicate the §10.4 leads.
- Add an **executed** mutation-isolation case to `portal/tests/tenancy_db_test.php` (a tenant-2
  ack/resolve of a tenant-1 alert must affect zero rows) and a scope-tree read case, so the guard
  fails if either regresses — the same non-vacuous red-green as §18.
- Re-run this drill end-to-end; only then is the §7 Go criterion reachable and the wider-rollout
  gate (`AUTHENTICODE_WIDER_ROLLOUT_GATE.md` §4) eligible.
