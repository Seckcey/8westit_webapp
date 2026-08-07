# Stage B — Multi-Tenancy Decision Brief

**Status: RULED (Frankie, 2026-08-05) — the §4 staged recommendation is ACCEPTED: "Lets do 4 and
just prepare for the change later."** T1–T5 are adopted as recommended (§6). What that authorizes
now: the **T3 tenancy-readiness standing rule** (recorded in `CLAUDE.md`) is in force for all new
work. What it does NOT start: the Model 3 pool build (waits for the T2 trigger), the Model 1
provisioning runbook (T4 — built when the first external MSP prospect is real), and any wider
agent rollout (that gate is independent and stays CLOSED). This brief was requested by Frankie on
2026-08-05 ("definitely want multi-tenancy") — the paper that
turns that intent into a ruled, recorded tenancy-model choice before any design or code begins.
Companion to [`MONETIZATION_STRATEGY.md`](MONETIZATION_STRATEGY.md) §5 (which sketched the three
models) and to the founder ruling of 2026-07-30 (Milepost multi-tenancy = Stage B, deferred —
recorded in [`contracts/CLAIMS_CONTRACT_V1.md`](contracts/CLAIMS_CONTRACT_V1.md)). Accepting a
ruling here **supersedes the "deferred" status with a scheduled one** — it does not, by itself,
start the build.

> **Vocabulary.** In this document a **tenant is an MSP** — a business that buys Milepost to run
> *its own* customers' endpoints. The existing `Client → Site → Group → Device` hierarchy is one
> MSP's *customers* and stays exactly what it is **inside** each tenant. Do not conflate the two:
> today's "clients" (8 West Ventures, RPM, Nexgen, Thornton Mortgage) are rows inside the single
> 8 West tenant.

---

## 1. Why this is a one-way door

The tenancy model determines where the isolation boundary lives — physical (separate deployments),
database (separate schemas), or row (`tenant_id` on every query). AWS's multi-tenant guidance calls
this choice a **one-way door**: retrofitting a different boundary later means rewriting the data
layer under live customers. Milepost adds a sharper edge: the agent runs as SYSTEM on every
endpoint, so a tenancy leak is not "wrong rows on a page" — it is *one MSP able to observe or touch
another MSP's machines* (the 2021 Kaseya VSA lesson). Whatever is ruled here gets the same
treatment as the Mission Control boundary: a hard rule in `CLAUDE.md`, guards in CI, and a formal
security review before a second real tenant exists.

## 2. What single-tenancy actually touches today (measured, not guessed)

An honest size-of-gap inventory — each row is a place the shared-platform models must cut:

| Surface | Today (verified in-repo) | Multi-tenant implication |
|---|---|---|
| **Database** | ~30 tables across 32 migrations; **no table carries a tenant column**; `jobs.id` is the global end-to-end idempotency key | Row-level model: `tenant_id` on effectively every table + every query; db-per-tenant model: a tenant→DSN router in `bootstrap.php` |
| **Auth** | Single `users` table, roles `admin`/`tech`, "every logged-in user may view any non-archived agent" is a **documented invariant** (`CLAUDE.md`) with no per-client scoping | The invariant becomes *per-tenant*; every session, page, JSON endpoint, and CSV export gains a tenant boundary |
| **Suite SSO** | CLAIMS_CONTRACT_V1 rev 2: **"v1 never issues multi-tenant tokens"** (one `sub`, one tenant per token); Milepost maps staff by immutable `sub` | A ratified **CLAIMS v2** with both sides (8 West ID is its own product with its own repo/owner) |
| **Secrets & switches** | One `config.php`: one `app_secret`, one `service_secret`, one enrollment keyspace (per-link keys, single trust root), ~10 global kill-switches | Per-tenant secrets and per-tenant kill-switches (a tenant must be able to be contained *individually*); the §9 thumbprint re-pin rule multiplies per tenant only if signing ever becomes per-tenant (it should not) |
| **Agents / enrollment** | Deployment links + install tickets mint identities in one namespace; installer templates are one signed pair for the whole platform | Enrollment must bind device → tenant at mint time and be unforgeable across tenants; templates stay shared (signed by 8 West), tenancy lives in the key, never the MSI bytes |
| **Real-time backend** | One `milepost-rt`, no DB, persists via one HMAC-signed svc channel | Tenant tag on every socket + svc write, or per-tenant RT processes |
| **Mission Control** | Read-only frozen DB contract onto Milepost source data (`contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`) | The contract is single-tenant; any tenancy change under it needs coordinated versioning — it may **not** be silently altered |
| **Hosting** | One EC2 host, one Apache vhost, one MySQL 8.0.46, protected deploy to one application root | Silo model: this whole stack × N; pool model: unchanged count, heavier box |
| **Ops surface** | Cron (5 canonical scripts), backups, deploy-state, log paths — all singular | Silo: × N with per-instance drift risk; pool: shared, but every cron job must iterate tenants safely |

Two structural advantages worth naming (they lower the cost of the pool model *later*):
`lib/policy.php` resolution, the capability registry, and the kill-switch discipline are already
hierarchical and deny-by-default; and the RT backend's no-DB design means tenancy there is a
tagging problem, not a data-migration problem.

## 3. The three models, priced for 8 West's actual situation

Current scale (2026-08-05): one tenant (8 West), 6 devices, 4 customer-clients, one EC2 host,
solo developer, zero external MSP commitments signed.

### Model 1 — Instance-per-tenant ("silo")
One EC2 deployment + database per MSP, subdomain per tenant (`<msp>.milepost.…`).
- **Build cost: ~zero.** Today's code as-is. The work is ops automation: a provisioning runbook
  (clone app root, fresh DB + *fresh* credentials, fresh secrets, own cron, own deploy target) and
  a per-instance patch/deploy fan-out in the protected workflow.
- **Isolation: strongest** (physical). A tenancy bug in code cannot leak across tenants. The
  security review shrinks to "is the provisioning runbook safe."
- **Scales to:** roughly 3–10 tenants before ops drag (N× deploys, N× backups, N× monitoring)
  dominates. Cost per tenant is a real EC2/MySQL footprint — fine at MSP price points.
- **Sales story:** "your own isolated instance" — the posture MSPs *ask for* from platforms with a
  single-organization origin (the strategy doc's own warning).

### Model 2 — Database-per-tenant
One shared app, one MySQL schema per MSP, tenant router in `bootstrap.php` (host/header → DSN).
- **Build cost: moderate.** Router + per-tenant config/secrets vault + cron iteration + migration
  fan-out (every migration now runs N times, and a half-applied fleet is a new failure mode the
  protected-migration mechanism must learn).
- **Isolation: good** (schema-level; one DB credential per tenant). App-layer bugs can still cross
  tenants (shared process, shared cache, shared RT) — a security review is still required.
- **Scales to:** dozens. The awkward middle: most of the pool model's app-layer discipline *plus*
  most of the silo model's migration fan-out.

### Model 3 — Row-level pool (`tenant_id` everywhere) — "true SaaS"
One app, one database, every row tagged, every query scoped.
- **Build cost: the big one.** `tenant_id` through ~30 tables (a staged, protected migration
  program), a query-layer enforcement mechanism that *cannot be forgotten* (scoped wrapper around
  `db()` that refuses unscoped statements on tenant tables — not 500 hand-edited `WHERE` clauses),
  per-tenant secrets/kill-switches, tenant-scoped enrollment + RT, CLAIMS v2, admin tooling for
  tenant lifecycle (create/suspend/export/delete), and the formal security review. Realistically a
  **multi-month program of 6.1c-style slices** displacing phases 7–9 work while it runs.
- **Isolation: entirely code-discipline.** One missed scope = cross-MSP fleet exposure. This is
  the model the Kaseya lesson is about.
- **Scales to:** hundreds; cheapest to run per tenant. It is the *right* model at a scale 8 West
  has not reached and the wrong first move at N≤10.

## 4. Recommendation (staged — commit to the destination, stage the risk)

1. **Sell on Model 1 now.** The first 1–5 external MSPs go on dedicated instances. Zero tenancy
   code, strongest honest isolation story, revenue and real-world feedback start without waiting
   on the pool build. The engineering deliverable is a **provisioning + fleet-deploy runbook**, not
   an application change.
2. **Rule Model 3 as the destination, gated on demand.** Trigger (recommend): a signed 6th tenant
   or ops load that measurably crowds product work — whichever comes first. Ruling the destination
   now is what makes step 3 legitimate.
3. **Adopt a tenancy-readiness rule immediately** (the cheap part of the one-way door, paid
   forward): from acceptance of this brief, every **new** table/feature is designed so a later
   `tenant_id` is additive, never restructuring; nothing new may bake in "exactly one tenant"
   (new global singletons, cross-client aggregation without a scoping seam). Cost per sprint: ~a
   design-review question. This is a `CLAUDE.md`-level standing rule.
4. **Do not choose Model 2** as the target. At 8 West's scale it buys the costs of both neighbors.
   (It remains a legitimate *fallback* if a specific large tenant demands schema isolation from
   the pool.)

Why not jump straight to Model 3, given "definitely want multi-tenancy": the pool build is
months of solo-developer work with zero revenue until it ships, while Model 1 monetizes the same
codebase immediately; and a pool built *before* the first external tenant exists is designed
against imagined requirements. The staged path reaches the same destination with revenue arriving
first and the security review informed by real tenants.

## 5. If/when the Model 3 build starts — slice shape (sketch, not a spec)

The 6.1b/6.1c template applies: each slice = design → portal chain → infra/agent → witnessed
drills, PR'd, guarded, DEFAULT-OFF.

- **S0** Threat model + enforcement design (the unforgettable query scoper; per-tenant secrets;
  tenant kill-switch semantics) — the security-review scope is fixed here.
- **S1** Schema program: `tenants` table + staged `tenant_id` rollout via the protected migration
  mechanism (FK-child ordering rules apply; every migration reversible).
- **S2** Auth + CLAIMS v2 (with the 8 West ID side; ratified like rev 2 was).
- **S3** Enrollment/installer scoping (deployment links, tickets, §9 pins — tenant-bound keys,
  shared signed templates).
- **S4** RT backend tenancy (tag or partition; svc channel scoping).
- **S5** Tenant lifecycle admin + billing integration (per-technician pricing per the strategy
  doc's read of the market).
- **SR** Formal security review + adversarial drills **before any second real tenant** on the pool.

> **⚠️ T2's TRIGGER IS SUPERSEDED (2026-08-07).** The founder directed the Model 3 pool build to
> start for a DIFFERENT reason than T2 anticipated: not sales volume, but **product conformance** —
> every other 8 West IT 365 app already lives in the suite's tenancy model and Milepost is the last
> one outside it. T1, T3 and T5 stand unchanged; T4 (the instance-per-tenant selling runbook) is moot
> if the pool lands first. The rollout plan is
> [`PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md`](PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md).

## 6. Founder decision asks — RULED 2026-08-05

**Founder ruling (Frankie, 2026-08-05, verbatim): "Lets do 4 and just prepare for the change
later."** — the §4 staged recommendation is accepted in full; T1–T5 adopt the recorded
recommendations. The founder's emphasis is *preparation now, build later*: the immediate effect is
the T3 readiness rule, not construction.

| # | Ask | Ruling (2026-08-05) |
|---|---|---|
| **T1** | Target tenancy model (the one-way door) | **RULED as recommended** — Model 3 (row-level pool) is the destination; Model 1 (instance-per-tenant) is the selling vehicle until the trigger fires |
| **T2** | Trigger to start the Model 3 build | **RULED as recommended** — signed tenant #6, or instance-ops measurably crowding product work, whichever first |
| **T3** | Tenancy-readiness standing rule for all new work | **RULED as recommended — in force now**; recorded as a permanent rule in `CLAUDE.md` |
| **T4** | First engineering deliverable | **RULED as recommended** — the Model 1 provisioning + fleet-deploy runbook; built when the first external MSP prospect is real, not speculatively |
| **T5** | Security-review gate | **RULED as recommended** — no second real tenant on any *shared* model without a completed formal review; silo instances exempt (physical isolation), their runbook reviewed instead |

Mirrored to `MONETIZATION_STRATEGY.md` §5 and — for T3 — `CLAUDE.md`. The wider-rollout gate
([`security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md))
continues to independently block any agent on a non-8-West endpoint regardless of tenancy model.

## 7. What this brief deliberately leaves out

Pricing/packaging specifics, customer terms of service, the migration-path tooling from incumbent
RMMs, and Mission Control's own multi-tenant ambitions (its identity model is already multi-tenant
by design — Option C; its READ contract, however, is single-tenant and versioned separately).
Each is its own paper when its moment comes.
