# Phase 7 / T-3 — auth + claims: the tenant reaches the front door

**Status: IMPLEMENTED 2026-08-09 (this PR).** Authorised by the founder ("Go ahead and start
coding", 2026-08-09) against the scope stated in that conversation: resolve the `8west:tenant`
token claim to a Milepost tenant by slug, carry the tenant through the session, stamp SSO
user-provisioning with the correct tenant, build the resolver seam (`tenant_resolve_by`) for login
and password reset, apply the blocker-1 re-throws, and start paying down the two ledgers.

Prior art: [`PHASE_7_T0_TENANCY_DECISIONS.md`](PHASE_7_T0_TENANCY_DECISIONS.md) (decisions + §10
rulings), [`PHASE_7_T1_TENANT_BINDING_DESIGN.md`](PHASE_7_T1_TENANT_BINDING_DESIGN.md) (the binding
and resolver design this implements), the applied T-2 schema
([`portal/db/migrations/2026-08-10_phase7_t2_tenancy.sql`](../portal/db/migrations/2026-08-10_phase7_t2_tenancy.sql)),
and the ratified claims contract
([`contracts/CLAIMS_CONTRACT_V1.md`](contracts/CLAIMS_CONTRACT_V1.md)).

**`tenancy.mode` stays `'single'`. Nothing here flips it, and nothing here authorises flipping it.**

---

## 1. What shipped

### 1.1 The token's tenant claim is resolved, verified, and enforced

`suite_sso_attempt()` (lib/auth.php) now resolves the `8west:tenant` claim — the tenant **slug**,
the ratified join key (contract §2) — against the `tenants` registry **before any user is looked
up**, and refuses fail-closed at every unresolvable shape. The deny vocabulary (each an audited
`sso_deny` reason, house rule: the reason names the check, never a claim value):

| Reason | Fires when |
|---|---|
| `tenant_claim_invalid` | the claim is present but not a plausible slug (shape-checked before the DB is asked) |
| `tenant_registry_missing` | pool mode on a database without the T-2 schema |
| `tenant_claim_missing` | pool mode and the token carries no tenant claim |
| `tenant_unknown` | the slug is not in Milepost's `tenants` registry — **never admitted to tenant 1** (the T-2 header's explicit T-3 obligation) |
| `tenant_not_active` | the tenant exists but is suspended/closed (lifecycle workflow itself is T-6; this is only the fail-closed door) |
| `tenant_mismatch` | the token's tenant and the matched user row's `tenant_id` disagree — refused **before** the subject backfill or email sync can write |
| `tenant_schema_missing` | a new user would need provisioning on a pre-T-2 database, where the row could not be stamped |

A token with **no** tenant claim resolves to tenant 1 while `tenancy.mode` is `'single'` (today's
behaviour, kept deliberately tolerant because the mode pins the world to one tenant anyway) and is
**refused** in pool mode. Ids are never matched — Milepost `tenants.id` and 8 West ID's tenant ids
are independent sequences; the slug is the contract.

The one-time account-claim lookups (email, then username-local-part, restricted to rows with no
subject) are now **scoped to the resolved tenant**, so a claim can never bind the suite subject to
another MSP's account. The provisioning INSERT **stamps the resolved tenant** and writes through
the seam; the username-collision probe is per-tenant (matching `uq_users_tenant_username`).

### 1.2 The session carries the tenant — via the user row, not a session copy

The session still stores only `uid`. Session rehydrate (`current_user()`) is now the registered
`user_id` **resolver**, and the row it returns carries `tenant_id`, which is where
`tenant_current()` has read the acting tenant since T-2 landed the column. A duplicate
`$_SESSION['tenant_id']` was considered and rejected: it would be a second source of truth that can
go stale, for no gain — the rehydrate read happens (and is cached per request) regardless.

### 1.3 The resolver seam — `tenant_resolve_by()` (lib/tenancy.php)

The T-1 §5 design, implemented: an **enumerated registry** of the pre-tenant reads, each a single
pinned statement with exactly one credential placeholder, single-row-or-hard-error
(`mp_resolve_login_row()` — two matches refuses, never "take the first"):

| Resolver | Credential | Used by |
|---|---|---|
| `login_email` | the typed login email | password login; password-reset request |
| `user_id` | the session uid / the uid inside a signed reset token | session rehydrate; reset-token validation |
| `suite_subject` | the immutable 8 West ID `sub` | SSO account mapping |

`tenant_registry_lookup()` (slug → tenants row) and `mp_tenant_slug_valid()` accompany it;
`mp_tenant_registry_exists()` is the T-2 schema probe (single mode keeps working on a pre-T-2 dev
database; pool mode refuses).

**The guard:** [`tests/repo/tenancy_resolvers.test.js`](../tests/repo/tenancy_resolvers.test.js)
pins the registry **verbatim** (names and SQL), requires exactly one placeholder and no `LIMIT`,
pins the call sites to an exact file allowlist (`lib/auth.php`, `public/password_reset.php`) with
literal resolver names only, pins slug-not-id matching, and pins the SSO deny vocabulary and the
mismatch-before-backfill ordering. **Proven non-vacuous on introduction** (T-0 §5.2): three
deliberate mutations — a `LIMIT 1` widening a resolver, an unauthorised call-site file, a deleted
refusal reason — each failed the build (2/1/1 failing assertions) and passed again on restore.

**One deliberate deviation from the T-1 §5 proposal, recorded rather than hidden:** the proposal
said "every resolver read is audited". Implemented instead: every resolver **call site sits in a
flow whose outcome is already audited** (login success/failure, `sso_deny`, `pw_reset_request`,
`pw_reset_complete`). A per-read audit row is not written, for two concrete reasons: the rehydrate
resolver runs on every authenticated request, so a per-read row would write to `audit_log` on every
page load and bury the log (the 7,933-row `sso_deny` pile is the standing cautionary tale); and
`audit()` resolves its tenant stamp through `current_user()` — the rehydrate path — so a per-read
audit inside it would recurse. The registry pin plus the call-site allowlist is the enforcement.

### 1.4 Login, password reset, and setup are off the seam ledger

- `login_attempt()`: the raw email lookup became the `login_email` resolver; `last_login_at` writes
  through the seam with the tenant off the resolved row.
- `password_reset.php`: both raw reads became resolvers (`login_email` for the request path —
  losing its old `LIMIT 1`, so an ambiguous email now converges on the same generic notice instead
  of resetting whichever row sorts first — and `user_id` for token validation).
  `set_password()` gained an optional explicit-tenant parameter; the reset path passes the tenant
  read off the token-validated row.
- `setup.php`: binds the **bootstrap tenant** explicitly (`MP_SINGLE_TENANT_ID`, per the T-1 §5
  special case): the global user-count gate and the first-admin INSERT (now stamped) both run
  through the seam with that explicit tenant.

### 1.5 Blocker-1 cleared: 18 catch blocks re-throw tenancy refusals

Every `catch (Throwable)` in the five named libraries now re-throws
`TenantScopeMissing|TenantNotScoped` first (the established batch-4 pattern), so a seam refusal can
never again be swallowed into a wrong-but-plausible default: **policy.php** (3 — including the
policy-assignments loader whose swallow would have served DEFAULT POLICY FOR EVERY DEVICE),
**patch.php** (7), **alerts.php** (5), **svc_notify.php** (1), **script_signal.php** (2). Two of
those carried explicit never-throw / fail-toward-delivery contracts; both now document the tenancy
refusal as their one deliberate exception, because "deliver anyway" under a mis-scoped caller means
delivering under the wrong tenant, and a swallowed refusal in the outbox path is precisely how
alert delivery would silently stop. (`alerts.php:668`'s `catch (PDOException)` needed no edit — a
tenancy exception is not a PDOException.) Save-path catches that would newly swallow a
`tenant_require()` refusal (`automation_save`, `schedule_save`) got the same re-throw.

### 1.6 The write-guard ledger: 16 files / 24 unstamped INSERTs → 3 / 3

21 of the 24 ledgered debts are cleared: **19 INSERT sites now name `tenant_id`**, and **2 were
dead tolerance-fork variants that no longer exist** (auth.php's pre-`suite_subject` provisioning
INSERT, collapsed with that fork's removal, and users.php's pre-email add-user INSERT, which now
refuses with the migration-needed message instead of writing an unstampable row).

The 19 stamped sites:

- **17 session-derivable sites** stamp the acting operator's tenant via `tenant_require()`:
  ai.php (1), alerts.php (`alert_rule_save` ×2), automation.php (1), automation_approval.php (1),
  policy_admin.php (×2), scripts.php (`schedule_save`, 1), script_catalog.php (1),
  alerts_action.php (1), clients.php (1), deploy.php (1), patches_action.php (×3), software.php
  (1), users.php (1). `mp_catalog_import()` takes the tenant as an explicit parameter (the page
  passes `tenant_require()`), preserving that file's no-require hermetic design; an imported
  catalog script is stamped as the importing tenant's own row — the same copy-on-import rule the
  community library will use.
- **setup.php** (1) stamps the explicit bootstrap constant.
- **SSO provisioning** (1) stamps the claim-resolved tenant (§1.1).

The three that remain are honestly blocked, not forgotten:

- `alerts.php` (`alert_enqueue`'s `alert_deliveries` INSERT) and `svc_notify.php` (the
  `svc_outbox` INSERT) are reached from cron and the svc ingest channel with no session and no
  bound tenant — their value must be **derived from data lineage** (alert → agent → client →
  tenant), which belongs with the cron per-tenant loop (blocker 2) / the service-channel tenant
  claim (blocker 3).
- `scripts.php` (`script_save`'s `scripts` INSERT) is session-derivable and **was stamped during
  this sprint, then deliberately reverted**: `script_save` sits inside the Phase 4A.2
  `ENGINE_FROZEN` hash pin, and the Phase 4A.4 meta-guard
  (`phase4a4_automation_approval.test.js` §10) pins `ENGINE_FROZEN` itself **byte-identical to
  origin/main** — so any re-pin, however reviewed, structurally fails PR CI. Two founder-approved
  rules collide there (R2's stamp-every-INSERT vs the 4A.4 freeze-of-the-freeze), and resolving a
  guard collision is a founder decision, not something a tenancy batch may settle by editing a
  safety meta-guard. Recorded in NEXT.md's founder-decision list.

Two small user-facing corrections rode along, both named as T-3 debt by the T-2 migration header:
users.php's duplicate-key message now says "That username or email is already in use" (it blamed
the username even when the email was the duplicate), and its add-user action on a pre-email
database now refuses with the migration-needed message instead of writing a row that could not be
stamped. The dead `suite_sso_has_subject_column()` tolerance fork (its migration has been applied
in production since 2026-08-02) was removed outright rather than left as a second INSERT shape that
could never carry the stamp.

### 1.7 The seam ledger: 16 files / 76 raw calls → 13 / 60

auth.php (12 raw calls), password_reset.php (2) and setup.php (2) are paid off. What remains is
cron (blocked on the per-tenant loop), the `api/svc/*` endpoints (blocked on a service-channel
tenant claim), and download.php / mac-install.php (enrollment credential resolution — T-4).

---

## 2. Verification

- `php portal/tests/tenancy_test.php` — **118 pass** (23 new: registry shape, resolver behaviour
  through stub PDOs — single row, none, two-is-error, unknown-name refusal before the driver —
  slug validation, registry lookup).
- `node --test tests/repo/tenancy_seam.test.js tenancy_write_scoping.test.js
  tenancy_resolvers.test.js` — **32 pass**, ledgers re-pinned at 13/60 and 3/3.
- The resolver guard's non-vacuity drill: three mutations, three failures, restored green (§1.3).
- Every CI-listed hermetic PHP suite run locally: all pass (script_signal_test's local
  "Configuration missing" exit reproduces identically on unmodified `main` — a local-environment
  artifact, green in CI).
- `php -l` clean over every tracked portal PHP file.
- `portal/tests/script_catalog_test.php` updated with the new import signature and a new assertion
  pinning the tenant stamp on imported rows (52 pass).

## 3. Deliberately not done here

- **No `tenancy.mode` flip**, no schema change, no deploy decision.
- **Blocker 2 (cron)** and **blocker 3 (five `api/svc/*` endpoints)** are untouched, per scope.
- **T-4** (enrollment/installer scoping — including the customer-less enrollment key), **T-5**
  (real-time routing), **T-6** (lifecycle/billing), **T-SR** (leak drills) remain open.
- CLAUDE.md's single-tenant rule is **still true** (mode is single; every user is 8 West staff), so
  its rewrite waits for the slice that makes it false, per T-0 §2.1.
- setup.php still has no CSRF token (pre-existing; its gate is the empty users table) — noted for a
  hardening pass, not smuggled in here.

## 4. What the 8 West ID side still owes T-3 (confirmation, not code)

The claims contract records `8west:tenant` as a **production FACT** (§2, verified 2026-07-31;
re-verified "always-present" 2026-08-01), and the T-2 migration verified the `'8west'` staff slug
against the ewid source on 2026-08-10. The remaining operational eyeball of the live issuer was
**CONFIRMED 2026-08-09 by the id.8westit.com side (no changes made)**: a fresh production-signed
JWT decodes with `8west:tenant` present as the string `8west` (signature verified, TTL 28800,
token fingerprint prefix `211eed8b58443af5`); the live issuer has one JWT issuance path and always
supplies the claim; Milepost's registry row is `slug=8west, name=8 West IT, status=active` — an
exact match, no whitespace or case difference; and the producer rules hold on the live producer
(zero slug-format violations, DB-enforced uniqueness, customer creation lowercases slugs and
rejects `8west`/`internal`, no deployed path renames or recycles slugs). If a future token ever
carries a different staff slug, T-3 fails closed (`tenant_unknown`) and the repair is a one-row
UPDATE to Milepost's `tenants.slug`, exactly as the migration header planned.

**Deployed 2026-08-09** as production SHA `a87a8384b248201c5ff36ec1b037762b9ec4193c` (merge of PR
#285): audit `31329626163` `AUDIT OK`, protected deploy `31329849825` `DEPLOY OK`, verified by
execution (login + reset pages 200; a deliberate failed login exercised the `login_email` resolver
against the production database with a clean refusal and zero fatals). Evidence detail lives in
the roadmap's Phase 1E row.

## 5. Follow-up (2026-08-09, founder-ruled): the guard collision is resolved

The founder ruled on the §1.6 `script_save` collision the same day ("do what you think is best…
It sounds like we can remove one of the guards"). What was removed is **one assertion, not a
guard**: the Phase 4A.4 meta-check that byte-pinned the entire `ENGINE_FROZEN` table against
origin/main — a one-time fact about the 4A.4 sprint stated as a permanent rule, which made every
future *reviewed* re-pin structurally impossible through a PR (the same sprint-relative-fact
pathology that test had already corrected in itself once before, per its own comments). Everything
with teeth survives: the 4A.2 per-function hash freeze still fails the build on any engine-code
change until it is deliberately re-pinned with a written justification in the same diff — which is
the review process, working. With the path unblocked, `script_save`'s INSERT was re-stamped
(`tenant_id` via `tenant_require()`; the function's activation/dispatch semantics byte-identical),
its hash re-pinned with the justification recorded at the pin, and the write ledger closed to its
true floor: **2 files / 2 INSERTs**, both lineage-blocked (alerts.php / svc_notify.php).
