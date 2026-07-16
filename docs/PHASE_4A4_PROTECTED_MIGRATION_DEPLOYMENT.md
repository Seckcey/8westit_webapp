# Phase 4A.4 — Protected migration + deploy mechanism (operator runbook)

**Status: mechanism implemented in the repository; nothing is applied or deployed by merging it.** This
adds a narrowly-scoped, fail-closed way to apply the **one** Phase 4A.4 migration
(`automation_approval_decisions`) to production and then deploy the Phase 4A.4 portal runtime, using the
existing Phase 1E protected-deployment machinery. It is **not** a generic SQL console. Applying the
migration and deploying remain a separate, explicitly-confirmed operator action. Accepted production remains
`28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` until a deploy is run.

Design builds on [`PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`](PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md)
and the runtime in [`PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`](PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md).

---

## 1. What it is (and is not)

The migration action is a **fixed single selection** (`phase4a4_approval_table`) driven through the same
restricted-SSH, forced-command, stdin-streamed model as the portal deploy. There is **no arbitrary path,
SQL string, command, URL, or database-name input** anywhere. The migration file is pinned by:

- repository path (`portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql`);
- git blob mode (`100644`, a regular non-executable file);
- full-file SHA-256 (`9508a1c2…`) and executable-section SHA-256 (`e59d3236…`, the same value the runtime
  guard freezes);
- a size cap and an exactly-one-file package.

The pins live in `tools/deploy/migration_lib.sh` and are re-asserted (no drift) by
`tests/repo/deploy_migration.test.js` against the migration file and the PHP applier.

**It never becomes an arbitrary-SQL console.** The server verifies the payload against the compiled-in pins
before doing anything, and the DDL is executed by a PHP applier that re-verifies the pin. The executed
migration is a single additive `CREATE TABLE IF NOT EXISTS` that **inserts no rows and alters nothing else**.

## 2. Safety properties

- **Fixed selection + distinct phrase.** The workflow migration input is a `choice` limited to
  `none` / `phase4a4_approval_table`. Applying requires the phrase **`APPLY MILEPOST PHASE4A4 MIGRATION`**,
  which is different from the deploy phrase **`DEPLOY MILEPOST PRODUCTION`** — one can never trigger the other.
- **Receiver allow-list.** The server receiver accepts exactly four commands: `milepost-audit`,
  `milepost-deploy` (→ `remote_apply.sh`) and `milepost-migrate-audit`, `milepost-migrate`
  (→ `remote_migrate.sh`). Everything else is rejected.
- **Refuses tampering.** Unknown migration ids, extra files, path traversal, symlinks, checksum mismatch,
  altered SQL, more than one migration, and arbitrary command input are all refused before any DB action.
- **Credentials stay server-side.** DB credentials are read in-process from the server's `config.php`
  (the same source the portal uses). They never appear on a command line, in an environment variable
  visible to other users, in a log, in an artifact, or in a receipt. `mysqldump` receives them only via a
  transient mode-`0600` `--defaults-extra-file`, which is deleted immediately after the backup.
- **Verified backup first.** Before the first apply, a logical `mysqldump` backup is written **outside
  `public_html`** (under the server-configured backup root), permissioned `0600`, checksummed (SHA-256),
  and stamped with the timestamp + target commit. If the backup cannot be created and verified, the
  migration **aborts before touching the schema**.
- **Exact post-verification.** After apply, the applier confirms the table exists with the exact columns,
  types, enum values, indexes, foreign key, engine, and charset from the migration, and that it holds
  **zero rows**. Any deviation fails closed; the verified backup is preserved.
- **Bounded receipt.** A receipt is written outside `public_html` (`0600`) containing only the migration
  id, checksum, target commit, applied timestamp, backup file name + SHA-256, and the verification result.
  It contains no credentials, connection string, SQL body, or configuration.
- **Idempotent retry.** If the table already exists with the exact empty schema **and** a matching receipt
  is present, the run reports *already applied* and succeeds without a new backup. If the table exists
  without the expected receipt or with a different schema, it **stops** for manual review.
- **Audit mode touches nothing.** `mode = audit` plans the migration (verifies the package, prints the
  target + table) and **does not connect to the database**.

## 3. Release order

Apply the migration **before** deploying the new Phase 4A.4 runtime. The old production code does not depend
on the new additive table, so a code-deploy failure after a successful migration is still recoverable via
the existing portal-file rollback (the additive empty table may safely remain — it activates nothing and
the runtime fails closed while approval storage is empty). **Do not** automatically restore the whole
database after a code-deploy failure; preserve the backup and report.

1. Read-only production audit (`mode = audit`, `migration = phase4a4_approval_table`).
2. Verify all master gates and individual automation items remain **Off**.
3. Migrate + deploy (`mode = deploy`, both phrases). The workflow applies the verified-backup + migration
   first, then streams the portal delta.
4. Machine acceptance (the deploy's built-in HTTPS probe) — automation stays disabled.

## 4. Operator dispatch (once the server side is installed — see §5)

All values are exact. `expected_current_sha` is the currently-accepted production SHA; `expected_sha` is the
new green `main` tip being released.

```
# Read-only audit (no DB connection, no changes):
gh workflow run deploy-production.yml -f mode=audit \
  -f expected_sha=<NEW_MAIN_SHA> \
  -f expected_current_sha=28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3 \
  -f migration=phase4a4_approval_table

# Migrate (verified backup + apply) THEN deploy the runtime:
gh workflow run deploy-production.yml -f mode=deploy \
  -f expected_sha=<NEW_MAIN_SHA> \
  -f expected_current_sha=28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3 \
  -f migration=phase4a4_approval_table \
  -f migration_confirmation="APPLY MILEPOST PHASE4A4 MIGRATION" \
  -f confirmation="DEPLOY MILEPOST PRODUCTION"
```

## 5. One-time server-side install (Frankie) — REQUIRED before the first migration dispatch

The receiver runs a **pre-installed** script under `~/milepost-deploy/` on HostGator (the forced command in
`authorized_keys`). The GitHub workflow streams only the portal/migration **archive**; it does **not** ship
the receiver/apply scripts. So the new migration capability must be installed on the server first, exactly
as the original Phase 1E receiver was:

1. From the merged `main`, copy the updated deploy tooling into `~/milepost-deploy/` (outside `public_html`),
   preserving the existing `receiver.conf`:
   `receiver.sh`, `lib.sh`, `migration_lib.sh`, `remote_apply.sh`, `remote_migrate.sh`,
   `apply_phase4a4_migration.php`.
2. Ensure `mysqldump` is available to the deploy account (it is standard on HostGator). Optionally set
   `MP_MYSQLDUMP` in `receiver.conf` if a full path is needed.
3. The `authorized_keys` forced command is unchanged (still `receiver.sh`) — no key change is required; the
   new commands are handled inside the updated `receiver.sh`.
4. Confirm `receiver.conf` still points `MP_PORTAL_ROOT` at the approved portal path and keeps the backup
   root **outside** `public_html`.

Until this install is done, a `milepost-migrate*` dispatch is safely **rejected** by the current server
receiver (it only knows `milepost-audit` / `milepost-deploy`).

## 6. Browser acceptance checklist (Frankie, after a deploy)

1. Sign in as admin.
2. Open **Automatic Fixes**.
3. Open **Automation Approvals**.
4. Confirm scripts, scheduled tasks, and automatic fixes are visible.
5. Confirm each item remains **Off** or **blocked by approval**.
6. Confirm decision histories are **empty**.
7. **Do not** approve, reject, or enable anything.

## 7. What this does NOT do

It does not approve or reject any automation, enable any schedule or automation, flip any master gate, run
any job/script/AI request/endpoint action, or change `production_ready` (which stays `false`). Phase 4A
remains incomplete. Applying the migration only makes approval **storage** available; the version-bound
approval gate still fails closed for every unreviewed revision.
