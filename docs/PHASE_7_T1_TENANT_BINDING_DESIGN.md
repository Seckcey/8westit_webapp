# Phase 7 / T-1 — tenant binding for sessionless contexts (design)

**Status: DESIGN ONLY, 2026-08-08. No code authorised by this document.** It exists because Stage 2
of the T-1 migration reached a wall that a bigger batch cannot get through.

Prior art: [`PHASE_7_T0_TENANCY_DECISIONS.md`](PHASE_7_T0_TENANCY_DECISIONS.md) §5 (the seam),
[`PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md`](PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md) (the slices).

---

## 1. The wall

Stage 2 moved **26 session-authed pages** onto the seam in three batches. The ledger fell from 47
files / 156 raw scoped calls to **22 / 80**. Every remaining entry has the same problem:

> **It has no session, so `tenant_current()` returns null, and the seam correctly refuses.**

That refusal is the seam working exactly as designed. Migrating these files as-is would take
production down — cron would stop dispatching, agents could not enroll, nobody could reset a
password, and login itself would break.

They fall into four kinds, and each needs a different answer.

| Kind | Files | Who it acts for |
|---|---|---|
| **A. Cron** | `portal/cron/*.php` and the libraries they call (`alerts.php`, `automation.php`, `patch.php`, `scripts.php`, `svc_notify.php`, `automation_rollup.php`, …) | The system, on behalf of **every** tenant |
| **B. Service endpoints** | `api/svc/*`, `api/lan_report.php`, agent-facing paths | One **device**, therefore one tenant |
| **C. Unauthenticated user paths** | `download.php`, `mac-install.php`, `password_reset.php`, `setup.php` | Whoever holds a **credential** (enrollment key, reset token) — or nobody yet |
| **D. Login itself** | `lib/auth.php` | Nobody — it is how a user is **found** |

---

## 2. The mechanism: `tenant_bind()`

One addition to the seam:

```php
tenant_bind(int $tenantId): void     // establish an explicit tenant for this process/request
tenant_unbind(): void                // clear it
```

Resolution precedence inside `tenant_prepare()` becomes, in order:

1. the explicit `$tenantId` argument (already supported, used by tests),
2. the **bound** tenant, if one is set,
3. the **session** tenant.

Three rules make this a scope rather than a hole:

- **Binding is explicit and local.** A caller binds, does its work, and unbinds — ideally in a
  `finally`. There is no ambient default and no "if unset, assume tenant 1".
- **Binding never widens.** `tenant_bind()` sets exactly one tenant. There is deliberately no
  "bind all tenants" and no wildcard. Work that must span tenants **loops** and binds each in turn,
  which keeps every individual query scoped to one.
- **The seam is still the only door.** Binding changes *which* tenant the seam uses, never *whether*
  the seam runs. This is the §2.2 break-glass principle applied generally: a scope the seam accepts,
  never a bypass around it.

---

## 3. Kind A — cron

> ### ⛔ CORRECTED 2026-08-08 — THE LOOP BELOW IS WRONG, AND IS STRUCK FROM T-1
>
> A read-only recon pass measured what the loop would actually do, and it **creates** the disclosure
> it is meant to prevent. Three findings, all verified against the code:
>
> 1. **Binding narrows nothing in cron.** The reads that DRIVE every pass are against deliberately
>    unscoped tables — `alerts.php:520` selects the whole fleet (`FROM agents WHERE is_archived=0`),
>    and `automation_run.php`, `script_dispatch.php`, `isolation_watch.php` are the same shape. Under
>    `foreach (tenant_all_ids() …)` each pass still sees EVERY agent, while every scoped **write** —
>    `alert_deliveries` via `alert_enqueue()`, `svc_outbox` via `svc_notify_alert_event()` — gets
>    stamped with the *bound* tenant regardless of which tenant owns the device. That is a
>    cross-tenant write, manufactured by the fix.
> 2. **Alert recipients come from global config**, snapshotted at enqueue time (`alerts.php:344`,
>    `:353-366`). Every tenant's alert email would go to 8 West's `alerts.email_to` and 8 West's
>    webhooks. No bind can fix that; it is a config-shape problem and it independently blocks the loop.
> 3. **Statics would serve one tenant's answer to the next.** `alerts.php:109,380,751` and
>    `patch.php:194` cache values derived from scoped tables keyed by AGENT ID ONLY, so the answer
>    computed while bound to tenant A is returned for every later tenant in the same run.
>    `alerts.php:751` additionally ignores its `$nowTs`, freezing the maintenance answer for the run.
>
> Also mechanical, and enough on its own to break the loop as drafted: `isolation_watch.php:54` and
> `metrics_rollup.php:113` call `exit()` inside the proposed span (ending the run after tenant 1), and
> `alerts_dispatch.php:240` plus `patch_rollout.php:46,248,260,271` declare FUNCTIONS after the
> executing body — wrapping those in a `foreach` is a fatal redeclare on the second iteration.
>
> **Decision: the cron loop moves to T-2.** With one tenant it is a loop of length one, so it buys
> nothing today and would bake in a shape that is wrong the moment it matters. It may only land
> together with tenant-filtered driving selectors, per-tenant alert recipients, and the statics
> cleared or keyed by tenant.

### The original design (retained for T-2, not for T-1)


Today every cron job processes the whole fleet in one pass. Under tenancy the shape becomes:

```php
foreach (tenant_all_ids() as $tid) {
    tenant_bind($tid);
    try { /* the existing pass, unchanged */ }
    finally { tenant_unbind(); }
}
```

With one tenant this is a loop of length one and behaviour is identical, which is what makes it
safe to land before T-2.

**Two things to get right, or this is worse than not doing it:**

- **A failure in one tenant must not abort the others.** The loop catches per tenant, records, and
  continues. A single bad row currently fails one run; after this it must not silently stop every
  other tenant's alerting.
- **Per-tenant isolation of side effects.** Rollups, dispatch batches and outbox writes are already
  keyed by agent or client, but any counter or cache held in a PHP static across the loop would leak
  one tenant's state into the next pass. The migration must check each cron library for statics.

---

## 4. Kind B — service endpoints

> ### ⚠️ CORRECTED 2026-08-08 — this category is NOT uniformly safe
>
> The claim below that "the tenant comes from something already proven by cryptography" holds for the
> **bearer-token** endpoints (`heartbeat`, `jobs`, `inventory`, `patch_report`, `winget_report`,
> `lan_report`) and for `svc/verify_agent.php`. Those bound on 2026-08-08.
>
> It is **false for four of the six `api/svc/*` endpoints**: `agent_policy.php` takes
> `$_GET['agent_id']`, `metrics_snapshot.php` takes a per-item `agent_id` from the batch body,
> `job_create.php` and `job_result.php` likewise. `require_service()` proves possession of one GLOBAL
> `service_secret` and carries **no tenant claim in the signed material**, so a bind there would
> authenticate *existence*, not entitlement — the appearance of scoping without the substance. That
> `service_secret` is additionally a known-compromised, unrotated credential (CLAUDE.md).
>
> **Those four are deliberately NOT bound.** Papering over it would make the real problem harder to
> see later.



These already authenticate a **device** (bearer token or HMAC signature). The device knows its
client, and the client will know its tenant. So the binding is derived, not assumed:

```php
$agent = svc_authenticate_agent();      // existing, unchanged
tenant_bind(tenant_of_agent($agent));   // derived from the authenticated identity
```

**This is the safest category** — the tenant comes from something already proven by cryptography,
not from anything the request asserts. The rule to hold: the tenant must be derived from the
*authenticated* identity, never from a request field. A `tenant_id` parameter in a payload would be
an authorisation bypass wearing a helpful hat.

---

## 5. Kind C — unauthenticated paths, and the chicken-and-egg problem

`download.php` reads `enrollment_keys` to find out which client an installer belongs to.
`password_reset.php` reads `users` to find who is resetting. **Both must read a tenant-scoped table
in order to discover the tenant.** They cannot bind first, because binding is what they are trying
to work out.

This is the genuinely hard part of the whole design, and it must not be solved by leaving these
paths unscoped and hoping.

**Proposed: an explicit, enumerated set of RESOLVER reads.**

- A resolver is a **single, named, narrow read** whose only job is to turn a presented credential
  into a tenant: enrollment key → client → tenant; reset token → user → tenant.
- Resolvers run through a distinct seam function (`tenant_resolve_by(...)`, not `tenant_query()`),
  so they are visibly a different act.
- Every resolver is **listed in code**, and a repo guard pins that list exactly — a second ledger
  that starts small and **never grows** without a deliberate, reviewed diff.
- A resolver may return **at most one row**, and returning more than one is a hard error rather than
  a "take the first". That constraint is what stops a resolver from quietly becoming a general
  cross-tenant query.
- Every resolver read is **audited**, because it is the one place where data is touched before a
  tenant is known.

**Then the credential itself must be globally unique**, and that is a T-2 schema decision this
document flags rather than settles: enrollment keys already look unique; a reset token must be; and
**usernames are the open question** — see below.

`setup.php` is a special case: it runs when there are no users at all. It should be gated to
"schema is empty" and bind the bootstrap tenant explicitly.

---

## 6. Kind D — login, and the username question

`lib/auth.php` holds **12 scoped reads**, and they are the sharpest edge in the whole migration:

```
SELECT * FROM users WHERE username = ? AND is_active = 1     -- password login
SELECT * FROM users WHERE suite_subject = ?                   -- 8 West ID SSO
SELECT * FROM users WHERE id = ? AND is_active = 1            -- session rehydrate
```

The SSO path is fine: `suite_subject` is a globally unique immutable identity minted by 8 West ID,
so it resolves a user without knowing the tenant, and the tenant comes from the user row.

**Password login is the open decision, and it is a product question, not a technical one:**

> When two MSPs both have a technician called `admin`, what does `admin` + password mean?

Three answers, with consequences:

| Option | How it works | Cost |
|---|---|---|
| **Usernames globally unique** | One namespace across all tenants | Simple; but the second MSP is told "that username is taken", which is a poor first impression |
| **Tenant chosen before login** | A subdomain (`msp.support.8westit.com`) or a tenant field on the form | Standard, well understood; needs routing or an extra field |
| **Email as the identity** | Emails are globally unique anyway | Cleanest, but changes the login UX and every existing account |

### RULED 2026-08-08 (Frankie): EMAIL IS THE LOGIN IDENTITY

> *"I think we move to email usernames since I'm the only current user and I use my email to login
> to id.8westit.com. That's how all the other RMM platforms I've used have done it too."*

This overrides the subdomain recommendation above, and it is the better answer for three reasons the
recommendation undervalued: emails are **already globally unique**, so the resolver constraint in §5
is satisfied without inventing a namespace rule; it **matches 8 West ID**, which already
authenticates by email, so the suite stops having two notions of who someone is; and it is what
technicians moving from other RMMs expect.

**The cost is real and must not be glossed:** the login form changes for every existing account.
Production has **6 user rows**, of which several are historical (`frankie.archived`, a `Milepost`
service row, an `owner` row). So the migration cost is small **today** and only grows — another
reason to do it during T-2 rather than later.

**What this obliges T-2/T-3 to do:**

1. `users.email` becomes **required and UNIQUE** (it is currently nullable — `lib/auth.php` still
   probes for the column's existence at line 110, a leftover from when it did not exist).
2. Every user row needs a real email before the constraint can be added. Rows without one must be
   resolved — filled in, or archived — as an explicit, listed decision, never a generated
   placeholder.
3. The password-login read becomes `SELECT … FROM users WHERE email = ?`, which is a **resolver**
   under §5: one row maximum, two is a hard error, audited.
4. The SSO path is unaffected — it already matches on the immutable `suite_subject`.
5. Usernames may remain as display names. They stop being an identity and must stop being treated as
   unique.

**Until those land, `lib/auth.php` must not be migrated.** Its reads stay on the ledger, and the
ledger is honest about why.

---

## 7. Ordering

1. **`tenant_bind()` + the guard update** — small, testable, no call-site changes.
2. **Kind B (service endpoints)** — safest, tenant derived from a cryptographically authenticated
   identity.
3. **Kind A (cron)** — mechanical once binding exists; the care is in per-tenant failure isolation
   and PHP statics.
4. **Kind C (resolvers)** — needs the resolver list, its guard, and the uniqueness decisions.
5. **Kind D (login)** — blocked on the founder's answer to §6.

Steps 1–3 can land while exactly one tenant exists and change no behaviour. Steps 4–5 are where the
real decisions are, and they belong with T-2/T-3 rather than being smuggled into a migration batch.

---

## 8. What would make this go wrong

- **An ambient default tenant.** If "no tenant bound" ever falls back to tenant 1 outside single
  mode, every one of these paths silently serves 8 West's data. The existing guard already pins that
  the fallback is conditional on single mode; it must stay pinned.
- **A `tenant_id` accepted from a request.** In Kind B especially, the tenant must come from the
  authenticated identity only.
- **A resolver that grows.** The resolver list is the one legitimate hole in the closed world. If it
  is allowed to expand casually it becomes the bypass everyone uses.
- **A bind that is never unbound.** In a long-running CLI pass, a leaked binding means the next
  tenant's work runs under the previous tenant's scope. `finally` is not optional here.

## 9. Open decisions for the founder

1. ~~**§6 — how a technician identifies themselves at login.**~~ **RULED 2026-08-08 (Frankie):
   email is the login identity.** See §6 for what that obliges T-2/T-3 to do.
2. Whether cron should process tenants **sequentially in one run** (simple, current shape) or as
   **separate scheduled runs per tenant** (better isolation, more moving parts). Recommendation:
   sequential until there is a reason not to.
