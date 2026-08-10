# Phase 7 / T-7 — explicit tenant predicates, verified at the seam

**Decided and implemented 2026-08-10 (branch `phase7/t7-predicate-injection`). This is the design
record `tests/repo/tenancy_predicates.test.js` cites.** Context: the T-SR pre-flight findings
([`PHASE_7_TSR_PREFLIGHT_FINDINGS.md`](PHASE_7_TSR_PREFLIGHT_FINDINGS.md)) measured that the
tenancy seam **routed but did not filter** — 144 of 180 seam-routed statements carried no tenant
predicate at all, every one a cross-tenant disclosure the moment a second tenant exists. T-7 is
the slice that closes that gap. The slice name keeps the roadmap's historical label ("predicate
injection"); the decision below is precisely that **nothing is injected**.

---

## 1. The decision: verify, don't rewrite

The T-1 sketch had `tenant_prepare()` rewrite each statement to add the tenant filter. That design
is **REJECTED**, for one reason that outweighs everything else:

> **A central rewriter that is subtly wrong FAILS OPEN.** Every call site looks protected while
> queries return other tenants' rows — silently, indefinitely, with a 200 OK.

Being right for arbitrary SQL is parser-grade work. The pre-flight §4 traps are the concrete
failure modes: OR precedence (`WHERE a OR b` + `AND tenant_id=?` — the OR swallows the scope),
alias qualification, multiple scoped tables per statement, UNION branches, subqueries re-opening a
table, clause placement (`GROUP BY`/`HAVING`/`ORDER BY`/`LIMIT`/`FOR UPDATE`), positional-parameter
renumbering, and the write shapes (`UPDATE…JOIN`, `DELETE…FROM`, `INSERT…SELECT`).

So the predicate is **EXPLICIT in every call site's SQL**, reviewed like any other code, and the
seam **VERIFIES rather than rewrites**: a scoped statement that does not carry a visible tenant
predicate for every scoped table it touches is refused before the driver is touched. A mistake in
the verifier produces a **refused correct statement — loud, noticed in minutes, fixed by
qualifying the predicate** — never a silent cross-tenant read. Wrongness fails CLOSED.

## 2. What the verifier proves — and what it deliberately does not

`tenant_sql_predicate_gaps()` (portal/lib/tenancy.php) is **textual, by design**. Per scoped-table
occurrence (the unit is the occurrence, not the table — `users u` outer and `users u2` in a
subquery are two scopes; a UNION opens a table once per branch):

- an **INSERT must NAME `tenant_id`** in its explicit column list or SET clause. The column is
  `NOT NULL DEFAULT 1`, so an unstamped INSERT lands in tenant 1 **with no error** — fail-open by
  construction; naming it is what makes the stamp reviewable;
- every other occurrence needs its **qualified `<alias-or-table>.tenant_id` token**, counted at
  least as many times as that name is opened;
- a **bare `tenant_id`** token satisfies only a single-occurrence statement;
- **comma joins are refused outright** — the table after the comma is invisible to this grammar.

It does **not** prove the predicate sits in the right clause or is parenthesised correctly against
an OR. That is owned by the executed two-tenant suite (§3) and code review. The verifier proves the
cheaper, load-bearing property: **ABSENCE IS IMPOSSIBLE.**

The same grammar runs three times, and the views cannot drift:

| Layer | Where | What it refuses |
|---|---|---|
| Runtime seam | `tenant_prepare()` → `TenantPredicateMissing` (extends `TenantNotScoped`, so the T-3 tolerant-catch re-throw filters pass it) | an unpredicated scoped statement, before the driver |
| Build-time guard | `tests/repo/tenancy_predicates.test.js` — a line-for-line port that parses the scoped-table list and alias vocabulary **out of the seam source**, scans every seam call in `portal/{lib,public,cron}`, and pins variable-SQL by exact two-directional ledgers | a tree containing one |
| Executed proof | `portal/tests/tenancy_db_test.php` — a REAL MySQL, TWO tenants, sentinel rows | wrong semantics the text scanners cannot see |

## 3. The executed two-tenant suite

Every §4 trap is executed, not inspected: OR precedence (including an **executed demonstration
that the naive unparenthesised append leaks another tenant's rows with a clean result** — the
measured reason rewriting was rejected), aliases, multi-table joins, UNION per-branch predicates,
subqueries, clause placement, positional sentinels, `UPDATE…JOIN`, `DELETE…FROM`, `INSERT…SELECT`,
INSERT stamp read-back, the DEFAULT-1 trap, cross-tenant write refusal, the runtime backstop on a
real connection, and the DB-backed tenancy helpers. CI runs it in its own job against a
**digest-pinned `mysql:8.0.46`** service (production's version) — deliberately the only CI job
with a database, secret-free, pinned by `tests/repo/ci_workflow.test.js`, and orphan-pinned by the
predicate guard (a suite CI never invokes protects nothing — the lesson this repository has now
paid for three times).

## 4. The pre-flight findings, closed in this slice

| # | Finding | Fix |
|---|---|---|
| 1 | The seam does not filter | §1–§3 above: explicit predicates at every seam call site (the ~144 unpredicated statements), verified at runtime + build + execution |
| 2 | `tenants.php` open to any admin | house-tenant-only gate (audited 403) on top of `require_admin()` |
| 3 | `deploy.php` poisoned-root key minting; unscoped toggle | ownership check before minting against a POSTed `client_id`; ownership-scoped `UPDATE…JOIN` toggle (deactivation still covers client-less keys — containment is never blocked); tenant-filtered listing |
| 4 | `assistant_chat.php` grounds the model fleet-wide | all four inventory reads tenant-bounded; seam refusals re-thrown, never degraded |
| 5 | `alerts_list()` invisible to every guard | SQL inlined into the seam call; `users` join predicated; variable-SQL now pinned by exact ledgers in the predicate guard |
| 6 | `job_status.php` device output by id | same seam-routed ownership check as `agent_jobs.php` (404, not data) |
| 7 | RT dispatch/presence checks skippable by omission | one-sided pairs now refuse exactly like mismatches (`server.js`, `liveStore.js`); the only tolerated pair is both-absent (the pre-T-5 wire). Undelivered jobs fall to the polling floor — nothing is lost |
| 8 | Fleet-wide aggregates (`alerts_open_count()` nav badge) | tenant-bounded via the device join; likewise `noc_data.php`'s fleet averages and `status.php`'s grid poller (found in this slice's sweep) |

Verified fine as-is in the sweep: per-device/per-automation counters (`heartbeat.php`,
`automation_run.php`), per-agent rollup maintenance (`metrics_rollup.php`), anti-abuse counters
that render nothing (`enroll.php` throttle, `password_reset.php` cap), and the client-entry pages
(`client_report.php`, `compliance_pack.php`) which gate through the seam-scoped
`client_dashboard_find_client()`.

## 5. What T-7 deliberately does not do

- **The inheriting-table re-baseline is PR 2 of this program, not this slice.** `agents`,
  `audit_log`, `jobs`, `alerts`, `inventory` and the metric tables stay OUT of the closed world;
  they reach their tenant through a parent (or their own R3/R6 column) and are scoped by explicit
  joins/predicates at their read sites. Listing them in `tenant_scoped_tables()` extends the guard
  to every raw read in the tree — that re-baselining is its own reviewed slice (it also deletes
  the two remaining variable-SQL ledger entries: `lib/jobs.php`, `lib/lan.php`).
- **No mode flip.** `tenancy.mode` stays `'single'`; no schema change; no billing; nothing touches
  the rollout gate, signing, or `config.php`.
- **Single-tenant behaviour is byte-identical.** Every fix is an ownership check the one existing
  tenant passes (production measured 2026-08-10: every row in every scoped table carries
  `tenant_id = 1`) or a refusal today's data cannot trigger. The RT hardening reaches production
  only when the Linode container is next updated (a separately-scheduled manual copy — the portal
  deploys first, so both sides of every live pair carry the tenant by then).

## 6. What comes next

**T-SR (Slice D)** — the adversarial two-tenant drill — now runs against a system whose central
control exists, so its budget goes to what nobody has thought of: summarised/aggregate leaks, the
outbound edges (email, webhook, Safeharbor), identity doors, enumeration side channels, and the
Mission Control read-only consumer. The pre-flight's "reported but not independently verified"
leads are the drill's opening checklist. The wider-rollout gate stays CLOSED throughout.
