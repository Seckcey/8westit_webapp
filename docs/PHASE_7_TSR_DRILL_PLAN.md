# Phase 7 / T-SR — production leak-drill plan

**Goal:** adversarially prove that no tenant can read, influence, or enumerate another tenant's data before any second MSP is onboarded.

**Status:** the verified cross-tenant read leaks discovered during the pre-flight audit (`docs/PHASE_7_TSR_PREFLIGHT_FINDINGS.md`) have been closed in code. This plan records the remaining attack-surface probes that must be executed against a real two-tenant environment, the exact procedure, and the go/no-go criteria.

> **CURRENT VERDICT: GO (2026-08-10).** Read §10 as the history that found the first two leaks and
> **§11 as the current state**. The sequence was: drill run 1 → **NO-GO** (2 confirmed leaks) →
> remediation → drill re-run, clean on 54 probes → **an adversarial sweep then found SEVEN MORE**
> reachable cross-tenant defects outside the §5 checklist → all seven fixed → 70 live probes,
> 60 executed DB cases and 66 guards all green → **GO**. Two items remain for the founder before a
> second MSP: the §8 residual architectural risks, and the `enroll-keys.php` `require_login()`
> access question (§11.4). **§11.7 is the part worth reading** — both drill rounds passed their own
> checklist while real defects sat outside it.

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

#### 5.3.1 Permanent regression set — the nine defects T-SR actually found

The original checklist passed while real defects remained outside it. These nine named shapes are
therefore permanent probes, not historical prose. Each refusal must be paired with a same-tenant
feature-intact control; a 404/zero-row result without its positive control is vacuous and does not
pass.

The two `ROUND1`/`ROUND2` scripts are preserved as the exact historical evidence. Do not silently
rewrite them: the historical round-2 section labelled F5 actually probes credential deletion, not
the push-deploy posted-client defect. `PHASE_7_TSR_DRILL_PROBES_CURRENT.sh` is the living whole-portal
runner with the corrected nine IDs and controls. CI connects the production source seams to executed
two-tenant red/green evidence through `tests/repo/tsr_inheriting_regressions.test.js` and
`portal/tests/tenancy_db_test.php`; neither source text nor copied SQL is accepted alone as proof.

- [ ] **T-SR-R1-01 — alert lineage mutation:** tenant 2 cannot ack or resolve tenant 1's alert;
      tenant 2 can still ack and resolve its own alert.
- [ ] **T-SR-R1-02 — automation scope-picker disclosure:** tenant 2's site/group/device picker
      contains only tenant 2 rows while its own scope tree remains populated.
- [ ] **T-SR-R2-F1 — global policy fan-out:** assigning tenant 2's ordinary global policy cannot
      select or rewrite `policy_etag` on tenant 1 agents; tenant 2 agents still refresh.
- [ ] **T-SR-R2-F2 — foreign group deletion:** tenant 2 cannot read/refresh or delete tenant 1's
      device group; deleting a disposable tenant 2 group still succeeds.
- [ ] **T-SR-R2-F3 — alert-rule scope oracle:** tenant 1 client/site/group/device ids resolve as
      absent when tenant 2 authors an alert rule; each tenant 2 scope type still resolves.
- [ ] **T-SR-R2-F4 — deploy-credential foreign client:** `ld_cred_add()` cannot create a credential
      under tenant 1's client; creation under tenant 2's own client still succeeds.
- [ ] **T-SR-R2-F5 — push-deploy posted client:** a forged tenant 1 `client_id` stops at the root
      ownership gate before the LAN-node, enrollment-key, deploy-credential or sender reads; tenant
      2's own client advances to the next validation stage without queuing a malformed job.
- [ ] **T-SR-R2-F6 — device/client split ownership:** tenant 2 cannot reassign either tenant's
      device into tenant 1's client, and every surviving `agents.tenant_id` agrees with its client's
      tenant; an allowed same-tenant edit still succeeds.
- [ ] **T-SR-R2-F7 — orphan enrollment-key disclosure:** a non-house tenant sees neither the
      client-less key row nor its `key_value`; the house tenant can still see and deactivate the
      orphan for containment.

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

## 8. Residual accepted risks — **ACKNOWLEDGED by the founder (Frankie, 2026-08-10)**

> **Status: acknowledged and accepted as known risks.** The founder read these on 2026-08-10 and
> accepted them, which satisfies the last open condition on the §11 **GO**. They are **accepted, not
> fixed** — each remains a live design debt to revisit before scaling, and the fixes named below are
> still the intended fixes. Nothing here was closed by the acknowledgement.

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

---

## 11. Remediation slice + drill RE-RUN — results and verdict (2026-08-10)

The §10.6 remediation was executed, and this drill was then re-run end-to-end against a **freshly
built** two-tenant environment. **Verdict: GO.**

### 11.1 What was fixed

| # | Surface | File | Fix |
|---|---|---|---|
| Leak 1 | Cross-tenant alert **mutation** | `portal/lib/alerts.php` | `alert_ack()` and `alert_manual_resolve()` now carry an **agent-lineage predicate** — `AND EXISTS (SELECT 1 FROM agents g WHERE g.id = alerts.agent_id AND g.tenant_id = ?)` — so a cross-tenant `id` transitions ZERO rows and reads outward as "not found". |
| Leak 2 | Cross-tenant **read** (scope picker) | `portal/public/automation.php` | The `sites` / `device_groups` reads route through `clients` (`JOIN clients c … c.tenant_id = ?`) via the seam; the `agents` read carries an explicit `tenant_id = ?` (R3 inheriting table). |
| Lead | mw_save scope-target **existence oracle** | `portal/public/alerts_action.php` | The interpolated `SELECT id FROM $tbl WHERE id=?` is replaced by four static per-type **ownership** checks. A foreign id now answers the same 404 as a nonexistent one. |
| Lead | Group-membership existence oracle | `portal/public/policies.php` | The `member_set` `device_groups` read is scoped through `clients`. |
| Lead | Scope-name disclosure | `portal/public/policy_preview.php` | The `sites` / `device_groups` name reads are scoped through `clients`, and the tolerant catch now re-throws seam refusals. |

**Why an `EXISTS` correlated subquery rather than `UPDATE…JOIN`:** it is portable to the
state-machine suite's SQLite (matching the precedent already set by the `alert_state` reset in the
same function), and MySQL forbids a subquery only on the table being updated — `agents` is not
that table.

**Why this is byte-identical on today's single-tenant production**, structurally rather than by
measurement: `fk_alerts_agent` is `FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE`,
so **an alert cannot outlive its agent row** and the `EXISTS` can never fail for a missing parent;
`agents.tenant_id` is `NOT NULL DEFAULT 1` (T-2), so every agent resolves a tenant; and in single
mode `tenant_require()` resolves the session user to tenant 1. The predicate is therefore always
satisfied in production. This is a **schema invariant**, not a point-in-time data check — it cannot
drift the way a row count can.

### 11.2 Drill environment (rebuilt, not reused)

A fresh portal snapshot was copied from the working tree being merged (so the code under test is the
code that ships), with a throwaway `config.php`: `tenancy.mode = 'pool'`, and `svc`, `lan_deploy`,
`alerts`, `patch`, `winget`, `automation`, `automation.scheduled`, `ai`, `tools`, `terminal`,
`agent_update`, `realtime` **all off** (§4.1). Database: the disposable `milepost_tsr_drill` on
MySQL 8.0.40 at `127.0.0.1:3307`, seeded per [`PHASE_7_TSR_SEED.sql`](PHASE_7_TSR_SEED.sql). All
probes ran authenticated as the **tenant 2** admin (`t2-admin@example.com`).

### 11.3 Results — round 1

- **Both confirmed leaks are CLOSED, proven by execution.** Tenant 2's `ack` and `resolve` of tenant
  1's alert 1 both returned `{"ok":false}` and left the row `open` with `acked_by` NULL. The
  scope-picker page body contains no tenant-1 site, group or device.
- **The feature still works** (the control that stops a fix from being "deny everything"): tenant 2's
  `ack` and `resolve` of its **own** alert 2 both returned `{"ok":true}` and transitioned the row.
  The picker still lists tenant 2's own scopes.
- **Every §10.4 lead is closed.** All four `mw_save` scope types (`site`/`group`/`device`/`client`)
  answer `scope target not found` for a tenant-1 id, and no cross-tenant window row was created.
  `member_set` could move neither tenant 2's device into tenant 1's group nor tenant 1's device at all.
- **Full read-surface sweep: 49 of 49 GET-able public pages clean.** Rather than the hand-picked
  list of §5.2, *every* page in `portal/public/*.php` (excluding login/logout/setup/reset and the
  POST-only action endpoints) was fetched as tenant 2 and scanned for **32** tenant-1 sentinel
  strings. Zero leaks.
- **Cross-tenant deep links: 8 of 8 correct, and NON-VACUOUSLY so.** `client`, `client_report`,
  `agent`, `agent_timeline`, `agent_live`, `agent_jobs`, `metrics_history`, `policy_preview` each
  return **404 for the tenant-1 id and 200 for tenant 2's own id**. The paired own-id control is the
  point: a 404 on both would prove only that the probe was malformed.
- **Other cross-tenant mutations refused:** tenant 1's user role, enrollment key, and alert-rule
  policy were all unchanged after tenant 2 attacked them.
- **Aggregates are bounded:** the nav open-alert badge read 1 (tenant 2's own open alert) with 2 open
  fleet-wide.
- **Outbound edge (§5.5) verified by direct execution:** `mp_alert_recipients()` resolves tenant 1 to
  the house config address and tenant 2 to its own `tenant_settings` address, with **no
  intersection** — tenant 2's alerts can never route to 8 West's inbox. `mp_agent_tenant_lineage()`
  resolves agent 101→1 and 201→2, and both `svc_outbox` rows are correctly stamped.
- **Guards:** `node --test tests/repo/tenancy_*.test.js` → **66/66**. `php -l` clean on all five
  changed production files.
- **Executed two-tenant DB suite** (`portal/tests/tenancy_db_test.php`) → **49/49, exit 0**, up from
  41 — eight new §19 cases pin the remediation. Two of them are **red-green non-vacuity proofs**: the
  pre-fix ack shape is executed and *does* transition the foreign alert (rowCount 1), and the pre-fix
  picker read is executed and *does* return both tenants' sites. If either predicate is ever dropped,
  the suite fails.

Round 1 therefore passed **its own §5 checklist** completely. That turned out not to be the same
thing as being clean.

---

### 11.4 The post-remediation adversarial sweep — and why round 1's pass was not the answer

Before accepting the round-1 GO, a **five-lens adversarial sweep** was run over the whole portal
(15 agents; ~2.3M tokens): five independent finders, each with a distinct lens — cross-tenant
mutations, reads disclosed to the page, aggregate/counter side channels, existence-versus-ownership
entitlement checks, and cron/service surfaces — followed by an independent verifier **per candidate,
instructed to refute it and to default to refuted when uncertain**. 25 raw candidates were produced;
9 were verified in depth.

**It found seven MORE reachable cross-tenant defects, every one of them outside the §5 checklist and
untouched by either the read-fix sprint or the round-1 remediation.** Each was then re-read and
confirmed by hand before being fixed — the verifier's verdict was treated as a lead, not a finding.

| # | Surface | File | Defect | Severity |
|---|---|---|---|---|
| F1 | Policy etag fan-out | `portal/lib/policy_admin.php` + `portal/lib/policy.php` | **The worst of the seven.** `policy_agents_for_scope('global')` ran `SELECT id FROM agents WHERE is_archived = 0` with **no tenant predicate**, and fed `refresh_agent_policy_etag()`, whose `UPDATE agents SET policy_etag = …` was equally unpredicated. So one tenant assigning an ordinary **"Everyone (global)"** policy rewrote `agents.policy_etag` on **every other tenant's entire fleet** — the RT "policy changed, refetch" signal. A routine UI action, no id guessing, and it could mask another tenant's real policy change. The client/site/group/device branches had the same gap. | high |
| F2 | Group delete | `portal/public/policies.php` | `policy_agents_for_scope('group', $_POST['id'])` ran before any ownership check — a foreign group's device count reached the audit line and its members were etag-refreshed. (Closed by F1's fix.) | high |
| F3 | Alert-rule scope | `portal/lib/alerts.php` | The **sibling** of the `mw_save` oracle fixed in round 1, carrying the identical `SELECT id FROM $tbl WHERE id=?` — existence, not ownership. Round 1 fixed one twin and missed the other. | medium |
| F4 | Deploy credential create | `portal/lib/lan_deploy.php` | `ld_cred_add()` INSERTed with the **posted** `client_id`, never proven owned — a tenant could plant a credential under another tenant's client, where the owner would see it as their own. Not even gated on `lan_deploy.enabled`. | high |
| F5 | Push-deploy client | `portal/public/network.php` | The posted `client_id` fed three separate unscoped reads (node sweep, enrollment-key lookup, credential match). Fixed once at the root rather than three times. | high |
| F6 | Device reassignment | `portal/public/agent.php` | The device was ownership-checked; the **posted client was not**. An admin could move their own device into another tenant's client, leaving `agents.tenant_id` and `agents.client_id` disagreeing — the two-sources-of-truth split `tenancy.php` explicitly warns about. | high |
| F7 | Orphan enrollment key | `portal/public/enroll-keys.php`, `portal/public/deploy.php` | The client-less-key disjunct showed **every** tenant every orphan, and the row set is `SELECT k.*` — which carries `key_value`, the enrollment secret. Now house-tenant-only. | medium |

**Two candidates were refuted and deliberately NOT changed**, and the reasoning is worth keeping:
deactivating a client-less key is **containment**, which CLAUDE.md requires to always be permitted,
and an orphan key belongs to no tenant — so the *deactivate* path keeps its disjunct while the
*read* path does not.

**One finding was deliberately scoped OUT, and has since been RULED ON.** `enroll-keys.php` gates on
`require_login()`, not `require_admin()`, so a *tech* can view the page. That is a **within-tenant**
hardening question, not a cross-tenant leak, and changing it would remove access 8 West techs have in
production today.

> **FOUNDER RULING (Frankie, 2026-08-10): `enroll-keys.php` KEEPS `require_login()`.** No change. A
> technician retaining access to the enrollment-key page is the intended behaviour, not an oversight
> — record it as a reviewed decision so a future sweep does not "fix" it. The cross-tenant half of
> this finding (orphan keys exposing `key_value` to every tenant) **was** fixed and is deployed; only
> the within-tenant access level was in question, and it stands.

### 11.5 Results — round 2

- **All seven fixed**, and probed live: **16/16**, each with a **feature-intact control**. The
  headline number: after a tenant-2 admin assigns a global policy, **tenant-1 agents restamped = 0,
  tenant-2 agents restamped = 2** — bounded *and* still working.
- **The controls earned their keep.** The first round-2 run reported "no leak" on every probe — but
  its CSRF token had come back empty, so every POST was refused before reaching the code under test.
  The feature-intact controls failed and exposed it. The script now **aborts** unless it can first
  prove the token works by completing a legitimate same-tenant mutation. A refusal that happens for
  the wrong reason is indistinguishable from a boundary holding, and this is the second time in this
  drill that a probe passed vacuously (the first was `policy_preview.php`, probed with `id` when the
  page reads `agent_id`).
- **Round 1 re-run after the round-2 changes: 54/54**, no regression, with the deep-link probes now
  carrying paired own-id controls.
- **Executed DB suite → 60/60**, up from 49: eleven new §20 cases, including **three more red-green
  proofs** (the pre-fix global fan-out reaching both tenants' devices; the pre-fix orphan disjunct
  exposing the key to a non-house tenant; the pre-fix ack shape from round 1).
- Guards **66/66**; `php -l` clean on all thirteen changed production files.

### 11.6 Verdict against the §7 criteria

| Go criterion | Result |
|---|---|
| Every §5 probe as tenant 2 returned only tenant 2 data or an explicit refusal | **met** (54 round-1 + 16 round-2 = **70 live probes**, 0 failures) |
| No tenant 1 sentinel in any tenant 2 response body | **met** (49/49 pages, 32 sentinels) |
| No tenant 1 rows mutated by tenant 2 actions | **met** (verified in the DB after every probe) |
| `tenancy_*.test.js` and `tenancy_db_test.php` pass | **met** (66/66 and **60/60**) |
| Findings recorded with residual risks accepted by the founder | recorded here and in §8; **accepted by Frankie on 2026-08-10 as four known design debts, not fixed** |

**GO — and as of 2026-08-10 the two outstanding conditions are both CLOSED:**

1. ~~The §8 residual architectural risks want an explicit acknowledgement.~~ **ACKNOWLEDGED** by
   Frankie, 2026-08-10 (§8). Accepted as known risks, not fixed.
2. ~~The `enroll-keys.php` `require_login()` question (§11.4) is open.~~ **RULED**: it keeps
   `require_login()`. No change (§11.4).

**The GO is therefore unconditional**, and on the same date the founder **opened the wider-rollout
gate** on the strength of it — client-by-client, each client separately approved
([`security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md) §4).
What the GO means is bounded by §11.8 below: it says no tenant could read, mutate or enumerate
another's data across 70 executed probes — it does not say the surfaces §11.8 lists were exercised.

### 11.7 The honest lesson from this drill

**Both drill rounds passed their own §5 checklist while real defects sat outside it.** Round 1 was
clean on 54 probes; a sweep then found seven more reachable cross-tenant defects, one of which
(F1) let any tenant's routine action write to every other tenant's device rows. The checklist was
not wrong — it was **incomplete**, and a checklist cannot tell you what it is missing.

Three things generalise:

- **A checklist proves what it enumerates.** What actually found F1–F7 was an open-ended sweep
  organised by *failure mode* (mutation / read / aggregate / entitlement / side channel) rather than
  by *page*. §5 should be extended with the F1–F7 shapes before the next run, and that is a
  standing recommendation, not a one-off.
- **The seam's carve-outs are exactly where the bugs are.** Every one of the nine defects found
  across both rounds was on an **inheriting table** (`agents`, `alerts`, `sites`, `device_groups`,
  `lan_deploy_creds`, `enrollment_keys`) — outside `tenant_scoped_tables()`, invisible to the seam
  and to every build guard. That is a strong argument for the **PR-2 inheriting-table re-baseline**
  already on the queue: until those tables are inside the closed world, this class of defect is
  found by review and drills alone, and review missed it twice.
- **Fixing one twin does not fix the other.** Round 1 fixed the `mw_save` existence oracle and left
  its identical sibling in `alert_rule_save()` untouched. When a defect is a *shape*, grep the shape.

### 11.8 What this drill still cannot see

Stated plainly so the GO is not read as more than it is:

- `svc`, `realtime` and `lan_deploy` were **off** per §4.1, so §5.6's live RT probes and §5.5's signed
  outbound payload were exercised at the **function** level (recipients, lineage, outbox stamps), not
  over a live socket. The T-5 record covers the wire behaviour; this drill does not re-prove it.
- §5.8 (Mission Control) and §5.9 (the RT box's SQLite cache) are unchanged from §3/§8 — the cache
  remains untenanted, which is a recorded blast-radius risk, not a portal leak.
- The sentinel sweep proves no **seeded** tenant-1 string appeared. A leak of a surface with no
  seeded sentinel would not be caught by it — which is why the executed DB suite and the guards,
  which reason about SQL shape rather than page text, carry equal weight.
