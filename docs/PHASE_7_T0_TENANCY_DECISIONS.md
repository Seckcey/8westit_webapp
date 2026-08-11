# Phase 7 / T-0 — Multi-tenancy decisions and threat model

**Status: DECISIONS RECORDED (2026-08-08).** This is the T-0 deliverable authorised by
[`PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md`](PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md) §7. It answers the four
questions T-0 exists to answer and defines what T-1 must build.

**This document authorises no code beyond T-1**, and T-1 itself changes no schema. The `tenants` table
and the `tenant_id` columns are T-2, which is deliberately not approved — Phases 2–5 still have
unfinished scope that will add tables, and tables that do not exist yet cannot be ruled on.

> **Current implementation record (2026-08-10):** the paragraph above is the historical T-0
> authorization boundary, not the current rollout status. Production now runs in `pool` mode. The
> tenant-loop containment release is deployed at `2d6a5f7` (protected deployment run
> `31456249510`; post-deploy audit `31456290491`). The current lifecycle implementation fulfils the
> §10.3 ruling below: suspend/close atomically reclaim endpoints to the exact reserved house client
> **`8 West Reclaimed Devices`**, preserve origin, disable enrollment, stop pending work, skip
> pending alert deliveries, and dead-letter undelivered service-outbox rows with a fixed bounded
> lifecycle reason.
> Reactivation changes tenant status only; devices and keys are restored deliberately by an
> operator, never automatically. Automatic tenant provisioning and the customer onboarding wizard
> remain later, default-off work.

---

## 1. What a tenant is

**Founder ruling (Frankie, 2026-08-08), verbatim:** *"A tenant is another MSP with its own clients and
endpoints."*

So the hierarchy is three levels deep:

```
tenant   = an MSP that buys Milepost          (8 West IT; later, other MSPs)
  client = that MSP's customer                 (RPM, Thornton Mortgage, Nexgen …)
    endpoint = a managed machine               (RPM-DC1, RPM-001 …)
```

**The trap to avoid:** Milepost's existing `clients` table is the **middle** layer, not the tenant
layer. With exactly one tenant today, `clients` looks like the top of the tree, and every instinct
says "clients are the tenants." They are not. Adding `tenant_id` to `clients` is what makes the third
level real, and any design that conflates the two produces a system where MSP B's customer list
merges into MSP A's.

---

## 2. Who logs in

**Founder ruling (Frankie, 2026-08-08), verbatim:** *"Technicians belong to 1 MSP. 8 West staff
shouldn't have access to other tenants except to maintain the application itself."*

That is two rules, and the second is the load-bearing one.

### 2.1 A technician belongs to exactly one tenant

`users.tenant_id` is required. There is no cross-tenant technician, no "shared" account, and no user
row that belongs to every tenant. A technician's entire view of Milepost is their own MSP.

This preserves the existing single-tenant rule *within* a tenant: every logged-in user of tenant T is
staff of T and may view any non-archived agent belonging to T. What changes is only that "any
non-archived agent" now means "any agent of my tenant." The permanent rule in `CLAUDE.md` must be
rewritten to say exactly that, **in the same PR that makes the old wording false** — a rule silently
contradicted by code is worse than no rule.

### 2.2 8 West maintenance access is break-glass, never standing

The tempting design is a `superadmin` role that can read every tenant. **Rejected.** A role check that
bypasses the scoping seam makes the seam decorative, and it turns the exception into the everyday
path: if 8 West staff carry cross-tenant vision permanently, the honest answer to "who can see my
client data?" is "everyone at 8 West, all the time."

Instead, an 8 West maintenance account **cannot see another tenant's data at all** under normal
operation — not restricted by a checkbox, genuinely unscoped-to-nothing by the same fail-closed
default that protects everyone else. Reaching another tenant requires deliberately breaking glass:

| Property | Requirement |
|---|---|
| **Explicit** | The operator names the target tenant and types a reason. No implicit elevation. |
| **Time-limited** | The grant expires by itself — a short window (recommend 60 minutes). Expiry is not a cleanup task anyone can forget. |
| **Audited** | Every grant, and every access made under it, lands in `audit_log` with the reason and the operator. |
| **Visible** | The record is durable and disclosable — a tenant can be shown when 8 West entered their data and why. |
| **Narrow** | It grants *read* for support diagnosis. It does not confer the ability to dispatch jobs, run scripts, or take remote action in another tenant. |

**Design constraint that follows:** break-glass must be implemented as a *scope the seam accepts*, not
as a *bypass around the seam*. The seam still runs; it is simply handed a different tenant for a
bounded period. That way there is exactly one code path to reason about, and the closed-world guard
still holds.

---

## 3. Every table, classified

Measured from production 2026-08-08: **35 tables. 20 already carry a scoping key** (15 by `agent_id`,
5 by `client_id`) and inherit tenancy through it. **15 carry neither** and need a ruling.

The test applied to each: *if another MSP could read this row, would that be a problem?*

### 3.1 The 20 that inherit tenancy (no ruling needed)

They reach a tenant through their parent, so they need no `tenant_id` of their own — the seam scopes
them via the join. Adding a redundant column would create two sources of truth that can disagree.

| Via `agent_id` | Via `client_id` |
|---|---|
| `agent_app_updates`, `agent_metric_rollup`, `agent_metric_samples`, `agent_metrics_latest`, `agent_patch_status`, `alert_state`, `alerts`, `audit_log`, `automation_runs`, `inventory`, `jobs`, `lan_nodes`, `patch_rollout_targets`, `script_dispatch_links`, `tool_invocations` | `agents`, `device_groups`, `enrollment_keys`, `lan_deploy_creds`, `sites` |

> **One caveat.** `agent_metric_samples` holds 410,415 rows and `agent_metric_rollup` 17,321. Scoping
> these through a join on every read is the one place where the seam could cost measurable
> performance. T-1 must measure it rather than assume; if the join hurts, a denormalised `tenant_id`
> on those two tables is the recognised remedy — but it is then a *cache* of the parent's value and
> needs a guard proving the two never diverge.

### 3.2 Per-tenant — twelve tables (FOUNDER-APPROVED 2026-08-08)

Each gets `tenant_id`. Every one fails the test above: they hold customer names, staff logins,
machine rules, or alert history that another MSP must never see.

`clients`, `users`, `policies`, `policy_assignments`, `script_schedules`, `automations`,
`automation_approval_decisions`, `maintenance_windows`, `patch_rollouts`, `software_licenses`,
`alert_deliveries`, `svc_outbox`

### 3.3 Global — one table (FOUNDER-APPROVED 2026-08-08)

`service_nonces` — anti-replay tokens for the service channel. Random values with no customer
meaning; a nonce cannot identify or describe anyone. Partitioning it per tenant would add a failure
mode (a replay slipping through a tenant boundary) for no confidentiality benefit.

### 3.4 Shared catalogue with tenant-owned rows — two tables (FOUNDER-APPROVED 2026-08-08)

`scripts` and `tool_actions` are both product-provided catalogues that tenants can extend. Rows
shipped with Milepost belong to everyone; rows a tenant authors belong to that tenant alone. The
mechanism is a **nullable `tenant_id`**: `NULL` means "ships with the product," a value means "owned
by that tenant." Reads return `tenant_id IS NULL OR tenant_id = :current`.

`tool_actions` today holds exactly the two product actions (Isolate host, Lift isolation), so it is
effectively all-`NULL` at the start. `scripts` is more interesting, and gets its own section.

---

## 4. The script library — three states, not two

**Founder request (Frankie, 2026-08-08):** an Atera-style community library. A tenant's script stays
private unless its author publishes it, and published scripts are visible to every tenant to import
into their own environment.

That makes `scripts` a **three-state** table, and the states must be distinguished in the schema
rather than inferred:

| State | `tenant_id` | Meaning |
|---|---|---|
| **Built-in** | `NULL` | Ships with Milepost. Every tenant sees it. Only 8 West can change it. |
| **Private** | the owning tenant | Written by that tenant, visible only to them. **The default for anything authored.** |
| **Published** | the owning tenant, plus a published marker | Written by that tenant and deliberately shared. Every tenant can see and import it. |

### 4.1 Rules that make this safe rather than dangerous

A community library is a **supply-chain surface**: these are PowerShell scripts that run with SYSTEM
privilege on managed endpoints. Sharing them between companies is exactly the shape of a supply-chain
attack, so the design has to earn the feature.

1. **Publishing is an explicit, separate action, and never a side effect of saving.** This is the
   [Phase 4A.2](PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md) containment rule applied to a new
   surface: a new script saves PRIVATE whatever the form or a crafted POST submits, and an edit must
   never write the published flag. Unpublishing is always permitted, regardless of any master switch.
2. **Importing COPIES; it never links.** An imported script becomes an ordinary private row in the
   importing tenant, frozen at the bytes imported. The publisher cannot later edit a script that is
   already running inside someone else's fleet — that is the precise mechanism by which a shared
   library becomes a fleet-wide compromise.
3. **A published version is immutable.** Editing your script creates a new version to publish; it
   does not mutate what others already fetched.
4. **The existing approval gate already protects the importer, and must keep applying.** An imported
   script is inert on arrival: it is a library row, it activates nothing, and both autonomous
   dispatchers refuse it until an operator approves that exact revision fingerprint
   ([Phase 4A.4](PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md)). **This is why the feature is
   affordable** — the hard safety work already exists and is proven in production.
5. **The 4A.5 risk classification runs on import** and is shown before the operator approves, so
   "destructive / elevation / remote-exec" signals are visible at the moment of decision.
6. **Provenance is recorded and displayed**: which tenant published it, when, and which version was
   imported. An unattributable script in a shared library is not acceptable.
7. **8 West can withdraw a published script.** Withdrawal stops further imports and flags existing
   copies; it does not silently reach into other tenants' libraries and delete things.

### 4.2 How hard is it, honestly

**Moderate — comparable to one Phase 6 slice, not to the tenancy work itself.** The expensive part
(deciding whether a script is safe to run, and gating it behind a version-bound approval) is already
built and running. What this adds is:

- one migration: `tenant_id` (nullable) plus publication columns — published flag, published-at,
  published-version, source attribution;
- library UI: a Mine / Community / Built-in filter, a publish and unpublish action, an import action;
- the containment guards above, each proven non-vacuous the way the existing ones are.

**Sequencing:** it belongs **after T-2** (the schema program). A community library is meaningless with
one tenant — there is nobody to share with — and building it first would bake in single-tenant
assumptions the readiness rule exists to prevent. Recorded in the queue, not started.

---

## 5. Enforcement — the design T-1 must implement

**The risk that dominates every other risk here:** roughly **410 SQL statements across 79 files**.
One missing tenant predicate is a cross-tenant disclosure that **fails silently** — the page renders,
the query succeeds, the numbers simply include rows they should not. No error, no alert, no crash.
And it is not recoverable by rollback: once data has been shown to the wrong tenant, it has been
shown.

Therefore the queries are **not** hand-scoped. Correctness must not depend on 79 files each being
right forever, including every file written after this project ends.

### 5.1 One seam

Every read and write against a tenant-scoped table goes through a single helper that injects the
scope. No page composes raw SQL against those tables. The helper is the only thing that knows how
scoping works, so there is exactly one place to review, one place to test, and one place to fix.

### 5.2 A closed-world guard that fails the build

A repository guard scans for any tenant-scoped table name appearing in SQL outside the seam and
**fails CI**. Not a warning — a hard stop, so the offending code cannot merge.

This is the same technique already protecting the ransomware sensor and governed host isolation in
this codebase, and it has caught real violations twice. It is also the technique that catches the
case nobody plans for: a new page written months from now by someone who never read this document.

The guard must be **proven non-vacuous** on introduction — add a deliberate violation, watch the
guard fail, remove it. A guard nobody has seen fail is a guard nobody knows works.

### 5.3 Fail closed on absence

**No resolved tenant ⇒ no rows. Never "all rows."**

This is the single most important line in the document. It decides what a *mistake* looks like:

- Fail closed → a forgotten scope yields an **empty screen**. Loud, obvious, reported within minutes,
  embarrassing, harmless.
- Fail open → a forgotten scope yields **everyone's data**. Silent, invisible, indefinite, and a
  disclosure you must notify people about.

The default must be the safe direction even though the safe direction is the more annoying one.

### 5.4 T-1 acceptance

T-1 is done when all of the following hold, **with exactly one tenant still in existence**:

1. the seam exists and every tenant-scoped read/write in `portal/` goes through it;
2. the closed-world guard is in CI, proven non-vacuous;
3. absence of a tenant yields zero rows, proven by test;
4. the full existing test suite passes unchanged — behaviour for the single tenant is identical;
5. no schema change has been made;
6. the cost of scoping the two large metric tables has been **measured**, not assumed.

---

## 6. Threat model

What "a leak" concretely means here, in the order I judge these most likely to bite.

| # | Failure | Why it happens | What stops it |
|---|---|---|---|
| 1 | **A forgotten predicate on a new query** | Someone adds a feature in 2027 and writes SQL directly | The closed-world guard fails their build |
| 2 | **A forgotten predicate on an existing query** | 410 statements, migrated by hand | The seam — they are not migrated by hand |
| 3 | **Fail-open default** | "No tenant resolved" treated as "no filter" | §5.3, enforced by test |
| 4 | **A privileged role bypassing the seam** | A `superadmin` shortcut added for convenience | §2.2 — break-glass is a scope, not a bypass |
| 5 | **Cross-tenant identifiers in a URL** | `agent.php?id=7` from another tenant | The seam scopes the lookup; a foreign id must 404, exactly as an archived one does today |
| 6 | **A shared script carrying an attack** | Community library | §4.1 — copy-on-import, immutable versions, unchanged approval gate |
| 7 | **Aggregates leaking across tenants** | A dashboard counting all rows | Aggregates go through the seam like everything else; the tenancy-readiness rule already forbids new cross-client aggregation without a scoping seam |
| 8 | **Exports and JSON endpoints** | CSV/report paths that build their own queries | Covered by the same guard; the 6.3b compliance-pack defect (page and export disagreeing because the export built its own query) is the precedent — that pattern is now a known failure mode here |
| 9 | **The real-time channel** | RT has no database, but routes messages | T-5 (separate slice); routing discipline, not storage |
| 10 | **Mission Control's read-only connection** | It reads Milepost source data directly | Adding `tenant_id` is additive and safe; **changing what its queries return is a contract breach**. MC must be re-consented before any change to the rows it sees. See [`contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`](contracts/MISSION_CONTROL_READ_CONTRACT_V1.md) |

**The adversarial drill (T-SR)** exercises these deliberately: seed a second tenant with recognisable
data and attempt to reach it from the first through every surface — pages, JSON endpoints, exports,
CSV paths, Westy, the assistant, and the real-time channel. That drill blocks any second real tenant,
per ruling T5 of the [Stage B brief](STAGE_B_TENANCY_DECISION_BRIEF.md).

---

## 7. Deliberately not decided here

- **T-2 (schema)** — the `tenants` table, the `tenant_id` columns, the backfill to tenant 1. Not
  approved; re-decide after T-1 gives a real measurement of effort.
- **Tenant lifecycle and billing** — creating, suspending and deleting a tenant (T-6).
- **The community script library** — designed in §4, sequenced after T-2.
- **Whether `agent_metric_samples` / `agent_metric_rollup` need a denormalised `tenant_id`** — a
  measurement, taken during T-1.
- **CLAIMS contract changes** — rev 2 may already suffice; T-3 decides.

## 8. Two doors, not one

Recorded so it is not a surprise later: **tenancy alone does not make Milepost sellable to another
MSP.** The Authenticode wider-rollout gate is independently CLOSED and blocks agents on
non-8-West endpoints regardless of tenancy
([`security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md) §4).
Both doors must open.

That is not a blocker for this work — it means tenancy can ship and be hardened before any real
second MSP can reach it, which is the safe order.

---

## 9. Founder ratification

| Role | Name | Date | Decision |
|---|---|---|---|
| Founder | Frankie | 2026-08-08 | Tenant definition (§1), the `users` ruling (§2), the table classification (§3), the community-library concept (§4), break-glass (§2.2) — **all approved** |
| Founder | Frankie | 2026-08-09 | The six T-2 shape rulings in §10 below — **approved**, with one item (isolation) still open |

T-1 is authorised by the rollout plan and unblocked by this document. Every later slice remains its
own approval.

---

## 10. T-2 shape rulings (Frankie, 2026-08-09)

Six questions were put to the founder before the schema program was written. These are the answers.

### 10.1 How the migration is applied — BUILD IT PROPERLY

> *"I agree, lets take the time to do it right."*

The protected migration mechanism (`tools/deploy/migration_lib.sh`) is a **hardcoded four-entry
allow-list**, not a runner: each entry pins a SHA-256 and ships its own applier. The last five
migrations that actually reached production were applied by ad-hoc SSH sessions instead — which
`CLAUDE.md` does not authorise. **T-2 registers itself in that mechanism** rather than continuing the
ad-hoc precedent. Generalising it into a real runner with a migration-tracking table is recorded as
worth doing later; it is deliberately not smuggled into T-2.

### 10.2 The write side — SAFE DEFAULT PLUS AN AUTOMATIC CHECK

> *"I think I agree but lets still make sure we do it right the first time. Even if it takes us longer."*

`tenant_id` lands `NOT NULL DEFAULT 1` so the change is instant and cannot take the portal down. That
default is **fail-open on writes** — the mirror of §5.3's fail-closed read rule — because none of the
24 INSERT sites names `tenant_id`, and the seam **cannot stamp one** (`tenant_prepare()` returns
`$pdo->prepare($sql)` unmodified and never receives the parameter array). The compensating control is
a **repository guard that fails the build when an INSERT against one of the scoped tables omits
`tenant_id`** — the same closed-world technique as §5.2, turning a silent cross-tenant write into a
build failure. The DEFAULT is dropped in a follow-up migration once every site names the column.

### 10.3 Devices with no customer — THE 8 WEST HOUSE CLIENT (new product ruling)

> *"I had atera for many years and when I closed my account, every computer in my MSP on Atera still
> had the atera agent on all the computers even though it didnt report to any account… if a tenant
> closes their account or we have to suspend for lack of payment, the computers should be placed into
> an 8 West IT Milepost Client so we can notify the clients of that tenant that our agent is still on
> their machines and help them remove it or become a client of 8 West IT."*

This answers "what tenant owns a client-less device" better than the question was asked. **A device
is never tenant-less.** On tenant suspension or closure its endpoints are **reassigned to a reserved
8 West house client**, so they stay visible, stay reachable, and can be cleaned up or converted.

Three consequences the schema must carry from the start:

1. **A device's owner must be re-assignable**, so the device→tenant link cannot be a fact derived
   only from a customer row that may itself be going away.
2. **The original owner must be remembered.** Notifying those end customers requires knowing *who
   they were* — the reassignment must preserve the originating tenant and customer name, not
   overwrite them. A reassignment that forgets is a reassignment that cannot be acted on.
3. **Tenant lifecycle states** (active / suspended / closed) become part of the `tenants` table, even
   though the workflow that uses them is T-6.

The Atera behaviour this rejects — agents left installed, reporting to nothing, invisible to
everyone — is the outcome to design against.

> **Implementation status update (2026-08-10): this ruling is now implemented by the current
> lifecycle slice.** Suspend and close use one transaction to lock the tenant, create or reuse the
> exact reserved house client **`8 West Reclaimed Devices`**, preserve the first external
> tenant/client provenance, disable the departing tenant's enrollment keys, expire or halt pending
> jobs/tool work/patch work, mark pending `alert_deliveries` skipped, dead-letter undelivered
> `svc_outbox` rows by setting `attempts=max_attempts` with a fixed bounded lifecycle reason, move
> every non-archived endpoint to the house tenant/client, update the lifecycle status, and write the
> bounded audit summary. Any failure rolls the whole transition back. Reactivation is deliberately
> status-only: it does not guess which devices or keys should be returned, and it cannot release
> notifications or service messages retired by the transition. Restoration is an explicit operator
> decision. The pool/containment deployment
> record and the later/default-off onboarding boundary live in
> [`PHASE_7_POOL_ACTIVATION_READINESS.md`](PHASE_7_POOL_ACTIVATION_READINESS.md).

### 10.4 Governed host isolation — OPEN, pending cost

> *"I love the isolate feature… I REALLY want that to be a part of the multi-tenant platform. Tell me
> what it will take to do so and I'll make a decision based on that."*

**Not yet decided.** Recorded here so the question is not lost. See §10.7 for the correction that the
original framing of this question rested on.

**COST ANSWER (appended 2026-08-09, with T-5 — measured from the code, not estimated):**

The dangerous part is already paid for. The 2026-08-09 device-ownership hardening made the
isolate/lift action resolve *"is this device mine"* through the tenancy seam (lib/tools.php), so
T-2's tenant predicate lands there with no further edit; enrollment now refuses ownerless devices
(T-4); the audit trail is tenant-stamped (§10.6); auto-isolation does not exist by construction
(the sensing-only canary + the no-autonomy guard); and T-5 closed the service-channel hole beside
it. What remains falls in two buckets:

1. **Isolation-specific — SMALL (one short slice, days).** (a) A per-tenant enable for the two
   isolation actions: today `tool_actions.is_enabled` is one global row, so one MSP's admin
   switching isolation off would switch it off for every MSP — this is the R4 per-tenant enable
   table, designed in T-2's header and deliberately not yet built. (b) The break-glass carve-out:
   §2.2 rules 8 West's cross-tenant access read-only, but mechanically a break-glass bind would
   pass the isolate path's ownership gate today — `tool_invoke` needs an explicit "acting under
   break-glass ⇒ destructive actions refuse" check when the break-glass mechanism is built (T-6).
2. **Shared infrastructure isolation merely rides on — the real cost, and every feature splits
   it.** Per-tenant alert recipients (isolation's self-lift/silent-device alerts currently deliver
   to 8 West's global email/webhooks — the config-shape problem that independently blocks the cron
   loop), the per-tenant cron loop itself (`isolation_watch` is one of the affected crons), and
   the read-path re-baseline that brings `agents`/`tool_invocations`/`alerts` reads into the
   scoped world. None of this is isolation-specific; isolation adds no unique burden to it.

One named constraint, not a cost: an isolated host's management-plane allowlist is 8 West's
platform infrastructure (portal, RT, relay hostnames), shared by all tenants under the ruled
row-level pool — that stays correct unless white-label hostnames are ever sold, which would be its
own project.

### 10.5 Clear the already-unblocked ledger files first — YES

> *"I trust you on this one and will do as you recommend."*

Done 2026-08-09 (T-1 stage 2 batch 4): ten libraries, 20 raw calls, ledger 26/96 → 16/76, no schema.

### 10.6 The activity log gets a tenant stamp — YES

> *"This is an obvious YES, I agree. Stamp the audit events with the tenant tag."*

`audit_log` gains its own `tenant_id`, stamped at write time in `audit()`. This is **not** a
redundant copy of a parent's value — see §10.7.

---

### 10.7 Corrections to this document, found by audit on 2026-08-09

Three claims above are wrong and are corrected here rather than quietly edited, because other work
was planned on top of them.

- **§3.1 lists `audit_log` as inheriting tenancy via `agent_id`. It does not.** Both `user_id` and
  `agent_id` are nullable with no foreign key on either, and 14 of 111 `audit()` call sites pass
  **both as null** — failed logins, SSO denials, enrollment rejections, installer downloads. Those
  rows have no path to a tenant at all. This is load-bearing: §2.2 makes `audit_log` the store for
  every break-glass grant and every access made under one, so the approved safety mechanism rested on
  a table that could not be scoped. Hence the §10.6 ruling.
- **The same nullable-parent problem generalises.** `agents.client_id` is nullable with
  `ON DELETE SET NULL`, and `agents` gets no `tenant_id` under §3.1 — so a client-less device
  de-scopes **all fifteen** "via `agent_id`" tables, not just the audit log. `tenant_of_agent()`
  already refuses in pool mode and names this a T-2 decision. The §10.3 ruling resolves it.
- **"Four of the six `api/svc/*` endpoints" undercounts — it is five.** `job_requeue.php` also takes
  `agent_id` from the request. Separately, `PHASE_7_T1_TENANT_BINDING_DESIGN.md` §4 records
  `verify_agent.php` as having bound on 2026-08-08; it did not.

---

### 10.8 Measured from production, 2026-08-09 (read-only)

Taken so T-2 is sized on facts rather than estimates. Nothing was modified.

| Fact | Value | Why it matters |
|---|---|---|
| `tenants` table / any `tenant_id` column | **absent / zero** | T-2 starts from a clean slate; nothing half-applied |
| Agents with **no client** | **0** of 10 (7 live) | The §10.3 orphan problem is real but **not yet present** — the house-client design is prevention, and an INNER join to `clients` on a device lookup changes no behaviour today |
| Enrollment keys with no client | 1 | Small, but the one place the orphan case already exists |
| `users` rows | 6 total, **1 active** | Email-as-identity migration cost is essentially nil |
| `users.email` NULL | 2 — **both inactive** | **No active account is locked out.** Both are dead rows (`jeremy`, `frankie.archived`), so §6's "fill in or archive" decision is already effectively made |
| `uniq_users_email` unique index | **live** | The 2026-08-09 migration IS applied; `email` is nullable as designed |
| Duplicate `clients.name` / `users.username` / `scripts.name` | **0 / 0 / 0** | Converting those three single-column uniques to composite is safe today — no data to reconcile |
| Largest of the 14 scoped tables | `alert_deliveries` **466 rows**; `svc_outbox` 109; `users` 6; `maintenance_windows` and `software_licenses` **0** | Locking is a non-issue. The instant-ALTER argument was defending a cost that does not exist |
| `audit_log` | 9,904 rows — **8,048 carry neither a user nor a machine** (7,933 are `sso_deny`) | **81% of the audit trail is unattributable.** §10.7's correction is not marginal; it is most of the table. Confirms §10.6 |
| Dangling `audit_log` references | 0 agent, 0 user | The rows that DO carry a key are sound, so a backfill has something to work with |
| `agent_metric_samples` / `agent_metric_rollup` | 445,327 rows / 54.2 MB; 18,798 / 4.0 MB | **Closes T-1 acceptance item 6**, which had never been measured. Both are deliberately outside the 14, so T-2 does not touch them; a denormalised `tenant_id` there stays unnecessary at this size |
| Isolation | both actions `is_enabled=1`; **0 devices currently isolated**; 20 tool invocations | The ownership fix on the isolate path can land with no live containment in flight |
| MySQL | 8.0.46-0ubuntu0.24.04.3 | Matches the compatibility rules in `CLAUDE.md` |

**One thing worth a separate look, unrelated to tenancy:** 7,933 `sso_deny` audit events is 80% of the
entire log. That is either a noisy-but-correct denial path or something retrying in a loop, and it is
worth understanding on its own terms.
