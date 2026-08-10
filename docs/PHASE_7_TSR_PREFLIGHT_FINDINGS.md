# Phase 7 / T-SR pre-flight findings — the seam routes, but it does not filter

**Produced 2026-08-10, immediately after the endgame Slices A–C were deployed and recorded, by a
six-agent inventory of the tenancy attack surface run to author the T-SR drill prompt. Every
finding below was then VERIFIED by reading the code directly; one agent claim was FALSIFIED and is
recorded as such.**

> **THIS IS NOT A LIVE INCIDENT, AND NOTHING HERE NEEDS AN EMERGENCY FIX.** Production has exactly
> one tenant (`1 / 8west / active`, measured 2026-08-10), `tenancy.mode` is `single`, and every row
> in every scoped table carries `tenant_id = 1` (10 agents, 5 clients, 6 users, 24 scripts). Every
> logged-in operator is 8 West staff who may view any non-archived agent **by documented design**
> (CLAUDE.md, the single-tenant rule). There is no second tenant's data in the system to disclose.
>
> **What this is:** the reason the wider-rollout gate must stay CLOSED, stated precisely. These are
> the conditions that turn into real cross-tenant disclosure the instant a second MSP has data.

---

## 1. The headline: `tenant_prepare()` injects no predicate

`portal/lib/tenancy.php`, verbatim, at the end of the seam's one gate:

```php
    // T-2 INSERTS THE PREDICATE HERE. Today there is no `tenant_id` column to filter on, and the
    // single tenant owns every row, so preparing the statement unmodified is correct AND identical
    // to current behaviour. …
    return $pdo->prepare($sql);
```

That comment was written during **T-1**, when it was true — there was no column yet. **T-2 shipped
the columns on 2026-08-09 and nobody came back to implement the injection.** The comment is now a
description of work that was scheduled and never done, sitting in the exact place a reader looks to
confirm the filtering exists.

**What the seam actually enforces today:** that a scoped statement cannot run *without a resolved
tenant* (fail-closed on absence, T-0 §5.3) and that every scoped statement is *routed through one
chokepoint*. Both are real and both are valuable. **What it does not do is scope the query to that
tenant.**

**Measured, not assumed** — across `portal/{lib,public,cron}`:

| seam call sites | count |
|---|---:|
| carrying their own `tenant_id` predicate in the SQL | **36** |
| carrying no tenant predicate at all | **144** |

So 80% of seam-routed statements filter nothing. Representative examples, all live:
`SELECT doc_json FROM policies WHERE id=?`, `UPDATE policies SET name=?, doc_json=? WHERE id=?`,
`DELETE FROM automations WHERE id=?`, `UPDATE users SET password_hash = ? WHERE id = ?`.
Each of those operates on **any** tenant's row given its id.

### What this means for the records written this week

Nothing already recorded is false, but the natural inference from it is:

- "The seam ledger is CLOSED at 0/0" is **true and remains true** — it measures that no raw scoped
  SQL bypasses the chokepoint. It was never a claim that queries are filtered, and it should not be
  read as one.
- The T-1 design (T-0 §5.1) says the seam is "a single helper that injects the scope." **That
  helper does not inject the scope.** The design is sound; the last step of it is unbuilt.
- Practical consequence: **A–C did not make Milepost tenant-safe. They made it tenant-*ready*** —
  one door, closed-world enforcement, correct derivation at every boundary, per-tenant cron. The
  filter itself is the remaining work, and it is now the single largest item between here and a
  second MSP.

---

## 2. Verified findings, most severe first

Each was confirmed by reading the named file. Severity is stated **as of tenant 2 existing** —
all are inert today.

| # | Finding | Verified where | Why it bites at tenant 2 |
|---|---|---|---|
| 1 | **The seam does not filter** (above) | `portal/lib/tenancy.php` | Every one of the 144 unfiltered seam call sites returns/mutates both tenants' rows. |
| 2 | **`tenants.php` has no house-tenant restriction** — shipped by me tonight in Slice C | `portal/public/tenants.php`: `require_admin()` only; listing is `SELECT … FROM tenants ORDER BY id` | Any tenant's admin enumerates every MSP on the platform and can rename, suspend, close, or redirect the alert email of any of them. **Control-plane takeover, not a read leak.** The house protections I wrote stop tenant 1 being suspended; they do not stop a tenant-2 admin operating the page. |
| 3 | **`deploy.php` mints enrollment keys against a POSTed `client_id`** with no ownership check (raw `INSERT INTO enrollment_keys`); `UPDATE enrollment_keys SET is_active=? WHERE id=?` is an unscoped IDOR | `portal/public/deploy.php:42,68,83` | A tenant-1 admin mints a machine credential against a tenant-2 client. Every downstream T-4 gate then **correctly** enrolls devices into tenant 2 — the chain faithfully executes a poisoned root. `enrollment_keys` is not a scoped table, so no guard flags it. |
| 4 | **`assistant_chat.php` grounds the LLM in the whole database** — `sites`, `device_groups`, and `agents` read with no tenant predicate and not through the seam (only `scripts` uses `tenant_query`) | `portal/public/api/assistant_chat.php:91-93` | The model narrates another MSP's device, site and group names in prose **that no page in the product ever renders**. A leak of a different kind than row-level. |
| 5 | **`alerts_list()` is invisible to the closed-world guard** — it builds `$sql` in a variable and calls `db()->query($sql)`, and the query JOINs the scoped `users` table | `portal/lib/alerts.php` | The guard's scanner requires the SQL to be the call's first *quoted* argument, so it cannot see this. Its docblock names variable-built SQL as the known gap and says "the seam ALSO refuses at runtime" — but this call never enters the seam, so **there is no runtime refusal either**. The stated compensating control does not compensate. Fleet-wide alert text + device names + customer names. |
| 6 | **`job_status.php` takes `?agent=` from GET with no ownership check** and returns the full stored output of that device's last 20 jobs | `portal/public/job_status.php:6-9` | Full command output for any device by id. It was missed by the ten-page device-ownership hardening pass, and `jobs` sits outside the closed world, so nothing flags it. |
| 7 | **RT dispatch/presence enforce tenancy only when both sides volunteer it** — `if (reqTenant !== null && conn.tenantId != null && conn.tenantId !== reqTenant)` | `realtime/backend/src/server.js:169` | The mismatch refusal is bypassable **by omission**. This is the deliberate T-5 optional-field compatibility tolerance (recorded at the time), but it means the check is not load-bearing until the claim is mandatory. |
| 8 | **Fleet-wide aggregates** — `alerts_open_count()` (the nav badge on every page) counts all tenants' open alerts | `portal/lib/alerts.php` | A count that includes another tenant's rows is a real disclosure even though no row is rendered. |

### Falsified — recorded so it is not re-reported

An agent reported `status.php` as "one unauthenticated-by-id call returns the entire non-archived
fleet." **That is wrong.** `portal/public/status.php:6-7` runs `enforce_https()` then
`if (!current_user()) json_err('Unauthorized', 401);`. It is session-authed. It *is* fleet-wide
with no tenant predicate, which makes it finding #1's class — but it is not an unauthenticated
endpoint, and calling it one would have sent the next session chasing a phantom.

### Reported but NOT independently verified

Carried here so the drill checks them; treat as leads, not facts:
`installer_manifest.php` / `installer_artifact.php` / `installer_patched.php` reading
`enrollment_keys` raw outside the resolver registry (and the manifest printing the raw key);
`audit_trail.php` + `audit_export.php` unscoped; `network.php` `wol_send` / `lan_deploy_queue()` /
`ld_cred_delete()` request-id write paths; `noc.php` KPI counters; `software.php` `seats_used`;
`westy_proposal_resolve_scopes()` tenant-blind existence checks before an apply-write;
`lan.php` `client_id <=> ?` matching client-less agents to each other; `alerts_dispatch.php`
merging global escalation tiers into every tenant's recipients; `svc_notify.php` emitting every
tenant's data to one Safeharbor endpoint under one secret with no tenant field; `liveStore.js`
holding every tenant's metrics and job output in one untenanted SQLite file on the RT box;
`audit()` stamping the ambient tenant rather than lineage.

---

## 3. What this changes about T-SR (Slice D)

The endgame plan has T-SR seeding a drill tenant and probing every surface. **Run it — but not
first.** An adversarial drill against a system whose central control is known-unimplemented will
spend its whole budget rediscovering finding #1 through 144 different doors, and the report will
be one sentence repeated 144 times.

The sequence that gets value from the drill:

1. **T-7 (new, blocking): implement the predicate injection** in `tenant_prepare()`, plus fixes for
   findings 2–8. This is a real, approved-scope code slice — and the hard part is not the idea, it
   is that a naive `AND tenant_id = ?` append is itself dangerous (see §4).
2. **Then T-SR**, whose budget now goes to what nobody has thought of: the assistant's summarised
   leaks, the aggregate counters, the outbound edges (email, webhook, Safeharbor), the identity
   doors, enumeration side channels, and the Mission Control read-only consumer.

## 4. The trap in the obvious fix

Whoever implements the injection must not simply append `AND tenant_id = ?`. The inventory
identified the failure modes, and they are the difference between a filter and a false sense of
one:

- **Precedence.** `SELECT * FROM clients WHERE archived=0 OR name LIKE 'a%'` + `AND tenant_id=?`
  → the `OR` swallows the scope and the query returns everyone, with a 200 OK. The original
  predicate must be parenthesised. **This is the single highest-yield thing to test.**
- **Aliases.** `FROM clients c` needs `c.tenant_id`, not `clients.tenant_id`.
- **Multiple scoped tables in one JOIN** — is every one scoped, or only the first match?
- **`UNION`** — is only the first branch scoped?
- **Subqueries and CTEs** — a scoped table inside `WHERE … IN (SELECT …)`.
- **Clause placement** — `GROUP BY` / `HAVING` / `ORDER BY` / `LIMIT` / `FOR UPDATE` must not be
  split by the injected text.
- **Positional parameter shift** — injecting a bound value must not renumber the existing `?`
  placeholders. Bind distinguishable sentinels and assert each landed where intended.
- **The write side** — `INSERT … SELECT`, `UPDATE … JOIN`, `DELETE t FROM …`. Note separately that
  `tenant_id` is `NOT NULL DEFAULT 1`, so an unstamped INSERT is **fail-open by construction**: it
  lands under 8 West with no error and is indistinguishable afterwards.

The safest shape may not be SQL rewriting at all — it may be that the 144 sites gain explicit
predicates the way the 36 already have, with the guard upgraded to *require* one rather than merely
require routing. That is a design decision for the implementing slice, and it should be made
deliberately rather than by whoever types fastest.

---

## 5. Method note

Six agents, ~897k tokens: threat-model extraction from T-0 §6, operator surfaces (58 files),
machine channels (30), assistant + aggregates (45), existing-guard classification (19), and a
completeness critic (12). The guard-classification agent's conclusion is worth preserving verbatim
in spirit: **five of the six tenancy guards are pure text scanners that prove the code *says* the
right thing and never execute a query, and the sixth is explicitly DB-free and hermetic.** No
tenancy invariant in this repository has ever been executed against MySQL with two tenants present.
That is precisely the gap T-SR exists to close — and precisely why its findings must come from
execution, not from reading.
