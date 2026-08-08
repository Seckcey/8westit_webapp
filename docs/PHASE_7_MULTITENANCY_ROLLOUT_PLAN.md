# Milepost multi-tenancy — rollout plan (8 West IT 365 conformance)

**Status: RATIFIED (Frankie, 2026-08-08) — T2's trigger is overridden and T-0 + T-1 are AUTHORISED.
Every later slice remains its own approval, and nothing below T-1 is started by this ratification.**
Nothing here is
built. The measurements in §2 were taken from live production on the date shown.

**Founder direction (2026-08-07, verbatim):** *"I know we decided on keeping milepost separate for
clients onboarding but now it has changed. We need to get milepost multitenant to fit the 8 West IT
365 package… this app is the last app to conform to that environment."*

---

## 1. This overrides a recorded ruling — deliberately, and for a different reason

[`STAGE_B_TENANCY_DECISION_BRIEF.md`](STAGE_B_TENANCY_DECISION_BRIEF.md) §6 ruled (T2) that the
Model 3 pool build starts at **signed tenant #6, or when instance-ops crowd product work**. Neither
has happened.

**The driver changed instead.** T2 assumed the trigger would be *sales volume*. The actual trigger is
**product conformance**: every other 8 West IT 365 app already lives in the suite's tenancy model, and
Milepost is the last one outside it. That is a legitimate and different reason, and it is the
founder's to call — but it must be recorded as an override, not quietly absorbed.

**What this changes in the brief:** T2's trigger is superseded. **T1 (row-level pool is the
destination), T3 (readiness rule), T5 (security review before any second real tenant on a shared
model) all stand unchanged.** T4 (the instance-per-tenant selling runbook) becomes moot if the pool
lands first — it should be marked superseded rather than left as a live deliverable.

**Two permanent rules in `CLAUDE.md` must be rewritten by this work, not violated by it:**

> *"Single-tenant portal: every logged-in user is 8 West staff (`admin` or `tech`) and may view any
> non-archived agent. There is intentionally no per-client scoping on agent views — don't add it."*

That rule is the current security model. It cannot survive multi-tenancy, and the first slice must
replace it explicitly in the same PR that makes it false. **A rule silently contradicted by code is
worse than no rule.**

---

## 2. What we are actually starting from (measured 2026-08-07)

**The good news: Milepost is not inventing tenancy — it is adopting the suite's.**

8 West ID is already the tenant authority. Every token it issues carries **`8west:tenant`** (the
tenant slug, unique at the DB level), the claims contract is **ratified at rev 2 by both sides**, and
Milepost **already verifies that token on every request and already ignores that claim**. The identity
half of multi-tenancy is done and proven; what is missing is enforcement in the data plane.

| Measurement | Value |
|---|---|
| Tables in the production schema | **35** |
| …keyed by `agent_id` (inherit tenancy through the device) | **15** |
| …keyed by `client_id` (inherit through the client) | **5** |
| …keyed by **neither** — today's global singletons | **15** |
| SQL statements in `portal/lib` + `portal/public` | **~410** across **79 files** |
| Tenant identity source | **already exists** (`8west:tenant`, ratified) |

The 15 unkeyed tables are the real design work, because each needs a ruling rather than a mechanical
change: `clients`, `users`, `policies`, `policy_assignments`, `scripts`, `script_schedules`,
`automations`, `automation_approval_decisions`, `tool_actions`, `maintenance_windows`,
`patch_rollouts`, `software_licenses`, `alert_deliveries`, `svc_outbox`, `service_nonces`.

Some are obviously per-tenant (`clients`, `policies`, `scripts`). Some are obviously global
(`service_nonces` — replay protection for the service channel). Some are genuinely contested
(`users`: does a technician belong to one tenant, or can 8 West staff span all of them? That question
decides the shape of the admin experience).

---

## 3. The one risk that matters more than all the others

**~410 queries. One missing `WHERE tenant_id = ?` is a cross-tenant data leak.**

Every other risk here is recoverable. That one is not: it discloses one MSP's endpoint data to
another, and it fails silently — the page renders, the numbers just include rows they should not.

**Therefore: do not hand-scope 410 queries.** Hand-scoping is exactly the approach that produces a
leak, because correctness then depends on 79 files each being right forever, including every file
written after this project ends.

**Recommended enforcement (this is the S0 "unforgettable query scoper", made concrete):**

1. **One seam.** Every read/write against a tenant-scoped table goes through a helper that injects the
   scope. No page composes raw SQL against those tables.
2. **A repo guard that fails the build** when a tenant-scoped table name appears in SQL outside the
   seam — the same closed-world technique already protecting the ransomware sensor and host isolation,
   which has caught real violations twice in this codebase.
3. **Fail closed on absence.** No resolved tenant ⇒ **no rows**, never "all rows". The default must be
   the safe direction, so a forgotten scope yields an empty screen (loud, obvious) rather than
   everyone's data (silent, catastrophic).
4. **An adversarial drill before any second real tenant** — seed a second tenant with recognisable
   data and attempt to reach it from the first through every surface: pages, JSON endpoints, exports,
   the CSV paths, Westy, the assistant, and the RT channel.

---

## 4. Constraints that bound this work

- **Mission Control's read-only contract is frozen.** `CLAUDE.md` forbids changing its DB user,
  grants, connection method, integration path, **or the meanings of the fields it consumes**. Adding
  `tenant_id` is additive and safe; *changing what its queries return* is a contract breach. MC must
  be re-consented before any change to the rows it sees.
  ([`contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`](contracts/MISSION_CONTROL_READ_CONTRACT_V1.md))
- **No customer logins in Milepost.** Multi-tenant means *multiple MSPs*, not end customers. Customer
  identity stays in Mission Control. Milepost's SSO already refuses customer roles with
  `role_not_admitted`; that must survive.
- **The Authenticode wider-rollout gate is still CLOSED** and independently blocks agents on
  non-8-West endpoints regardless of tenancy. A second tenant's devices cannot be enrolled until that
  gate opens — so **tenancy can ship before it is usable by a real second MSP**, and that is fine.
- **Every schema change goes through the protected migration path.** Manual SQL is not authorised.
  FK-child ordering and MySQL 8.0.46 compatibility rules apply.
- **Nothing ships on by default.** The pool runs with exactly one tenant (8 West) until a founder
  decision says otherwise.

---

## 5. The rollout, in slices

Each slice follows the proven 6.1b/6.1c shape: **design → portal chain → drills → PR'd, guarded,
DEFAULT-OFF**, with a founder-witnessed drill before anything is believed.

| # | Slice | Delivers | Gate to start |
|---|---|---|---|
| **T-0** | **Decisions + threat model** | Rulings on the 15 unkeyed tables (per-tenant / global / contested); the `users` question; the enforcement design in §3; what "tenant" means when 8 West staff support another MSP | This plan ratified |
| **T-1** | **The scoping seam, with one tenant** | The helper, the closed-world guard, fail-closed-on-absence — proven against the CURRENT single tenant. **No schema change yet.** | T-0 |
| **T-2** | **Schema program** | `tenants` table; `tenant_id` added additively to the ruled tables; existing rows backfilled to tenant 1 (8 West); protected migrations, each reversible | T-1 green |
| **T-3** | **Auth + claims** | Resolve `8west:tenant` → Milepost tenant; session carries it; every request scoped. CLAIMS v2 only if the contract genuinely needs it — rev 2 may already suffice | T-2 |
| **T-4** | **Enrollment + installer scoping** | Enrollment keys and install tickets bound to a tenant; signed templates stay shared (a signed MSI is immutable — Phase 1D §9 applies) | T-3 |
| **T-5** | **Real-time backend** | Tenant-aware routing on the RT channel; the signed `/api/svc/*` path scoped. RT has no DB, so this is routing discipline, not storage | T-3 |
| **T-6** | **Tenant lifecycle + billing hooks** | Create/suspend/delete a tenant; per-technician pricing hooks per the monetisation strategy | T-4, T-5 |
| **T-SR** | **Formal security review + adversarial drills** | The §3 item 4 drill, plus review. **Blocks any second real tenant** (T5 ruling, unchanged) | All above |

**Sequencing note:** T-1 before T-2 is deliberate and is the single most important ordering decision
here. Building the enforcement seam *while there is still only one tenant* means a mistake is
harmless — there is no second tenant's data to leak. Doing it after the schema change inverts that.

---

## 6. Honest assessment of scale

This is **the largest single change Milepost has undergone**. For calibration, tonight's Phase 6
slices touched 5–30 files each; this touches 79 files' worth of SQL plus the schema plus enrollment
plus real-time.

The brief's own estimate — *"months of solo-developer work"* — was made when the trigger was expected
to be sales. That estimate does not get shorter because the reason changed.

**What genuinely reduces it:** the identity layer already exists and is ratified; the readiness rule
(T3) has been in force since 2026-08-05, so recent work is already shaped for an additive `tenant_id`;
and the protected migration path, the guard technique, and the drill discipline are all proven.

**What does not:** the 410 queries, the 15 undecided tables, and the fact that a leak here is not
recoverable by a rollback — once data has been shown to the wrong tenant, it has been shown.

**Recommendation:** ratify this plan, then do **T-0 and T-1 only**, and re-decide after T-1. That
sequence produces the enforcement seam and the guard while the blast radius is still zero, and it
gives a real measurement of the effort before committing to the schema program.

---

## 7. Founder ratification

| Role | Name | Date | Decision |
|---|---|---|---|
| Founder | Frankie | 2026-08-08 | **RATIFIED** — plan accepted; T2's trigger overridden; **T-0 and T-1 authorised** |

Ratifying this plan overrides trigger **T2** of the Stage B brief and authorises **T-0 and T-1 only**.
Each later slice is its own approval. No `CLAUDE.md` rule changes until the slice that makes it false
ships in the same PR.

**What the founder actually directed (2026-08-08), recorded so the reason survives the decision:**
multi-tenancy is required *before Milepost is marketed as an MSP-ready solution*, because every other
8 West IT 365 app is already multi-tenant ready and Milepost is the last one outside that model. The
founder explicitly delegated **timing** to the implementer, with the expectation that this is a large
job.

**Timing call made under that delegation:** start **T-0 and T-1 now**, then stop and re-decide before
the schema program. The reasoning is that risk and cost move in opposite directions — the enforcement
seam is safest to build **today**, while exactly one tenant exists and a mistake has *zero* blast
radius (a condition that will never be true again), while the cost of building it only grows as more
queries are written against unscoped tables. T-2 (schema) is deliberately NOT started: Phases 2–5 still
have unfinished scope that will add tables, and tables that do not exist yet cannot be ruled on.

**Two dependencies the founder should not be surprised by:** ratifying this approves a **roadmap
reordering** (the authoritative priority order runs Phases 1–9 in sequence and 2–5 are still PARTIAL —
this pulls Phase 7 forward, which that order permits only with founder approval), and **tenancy alone
does not unlock MSP marketing** — the Authenticode wider-rollout gate is independently CLOSED and
blocks agents on non-8-West endpoints regardless of tenancy. Both doors must open. That is not a
blocker for this work: it means tenancy can ship and be hardened before any real second MSP can reach
it, which is the safe order.
