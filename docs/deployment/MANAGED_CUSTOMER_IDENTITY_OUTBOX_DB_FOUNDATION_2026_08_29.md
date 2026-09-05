# Managed Customer Identity Outbox — Protected Database Foundation

**State (2026-08-29): built and tested in source only; not merged, migrated, deployed, configured, scheduled,
or active.** This is the future protected runbook, not production evidence. Do not mark any step complete until
the corresponding protected run exists at an exact reviewed default-branch SHA.

In simple terms, the source now contains plans for two empty locked shelves: one remembers which customer owns
which permanent 8 West ID name, and one can later hold sealed delivery letters. This slice does not install the
shelves or create a delivery truck.

## Fixed boundary

The migration is additive and empty:

1. `managed_customer_identity_bindings` permanently binds one non-master suite customer UUID to one identity
   tenant slug, weekly report address, optional separately approved owner-invite address, and fixed
   `client_owner` role.
2. `managed_customer_identity_outbox` retains strictly ordered v2 active/inactive business events. Business
   fields are immutable; only bounded delivery bookkeeping may change.

The database blocks the 8 West IT master customer UUID. Bindings cannot be updated or deleted. Events cannot
be deleted, and their primary id/tenant/customer/event/version/status/payload/creation fields cannot be updated. An
inactive event preserves history and does not change Safeharbor.

The migration inserts no row and has no backfill, runtime caller, sender, configuration, cron, 8 West ID
receiver, invitation, report delivery, billing mutation, endpoint action, or Safeharbor change. It does not
alter the established live Safeharbor v1 managed-customer table, payload, worker, or behavior.

## Fixed protected selection

- selection: `managed_customer_identity_outbox`
- apply phrase: `APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION`
- server-tool attestation: `SYNCED MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX TOOLS FOR <exact-target-sha>`
- migration path: `portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql`
- migration bytes: 12,610
- full SHA-256: `4de96d087aa460e240603e37a9bdbafc3f1629586b092eb20420bd1ff089235c`
- executable SHA-256: `3f750d26729aeed6711da1cc17cb7e74c80877e175adefd751f10b2d6c36726c`

There is no operator-supplied path, SQL body, database name, command, table, or URL. A normal portal release
excludes `db/` and cannot apply the migration.

## Server-tool synchronization allowlist

Before a future first audit/apply, preserve the existing server tool directory and install/hash-check only
these changed migration tools from the exact merged target:

- `tools/deploy/migration_lib.sh`
- `tools/deploy/confirm_migration.sh`
- `tools/deploy/remote_migrate.sh`
- `tools/deploy/apply_managed_customer_identity_outbox_migration.php`
- `tools/deploy/managed_customer_identity_outbox_migration_contract.php`

The new contract reuses the already deployed read-only MySQL catalog/check canonicalizer in
`westy_failure_outbox_migration_contract.php`; verify that dependency is present and byte-identical to the
same accepted target, but do not replace it unless a separately reviewed change requires that. Bash
syntax-check the shell files and PHP-lint both new PHP files before entering the target-SHA-bound attestation.
Never copy or print application configuration or credentials.

## Exact recovery states

The applier verifies the `tenants` prerequisite, schema-wide ownership of all five reserved trigger names, both
complete table signatures, all columns, visible indexes, foreign keys, checks, and exact normalized executable
trigger bodies while holding its dedicated advisory lock.

| State | Exact live meaning | Protected action |
| --- | --- | --- |
| S0 | Neither identity table exists. | Make and verify one full logical backup, write the bounded intent, create the binding table and its two guards, verify S1, then create the outbox and its three guards. |
| S1 | The binding table and both binding guards are exact and the table is empty; no outbox exists. | Make a fresh verified backup, then resume only the pinned outbox/guard creation. |
| S2 | Both tables and all five guards are exact. | With a strong receipt, succeed idempotently and preserve later binding/event history. Without a receipt, refuse; do not guess whether the objects are trusted. |
| DRIFT | A prerequisite, column, index, foreign key, check, trigger, object order, or partial state is wrong; or partial S1 contains data. | Refuse before backup or DDL and require manual review. |

The first S2 receipt may be written only after both row counts are exactly zero. A later receipted S2 may
legitimately contain immutable bindings/events and must remain a no-DDL, no-backup retry.

## Future protected release sequence

1. Merge only reviewed green source and identify the exact default-branch target and accepted production SHA.
2. Preserve the existing server migration-tool directory; sync and hash-check only the allowlisted tools.
3. Run the manual production workflow in `audit` mode with selection
   `managed_customer_identity_outbox`. Audit must not connect to the database or write evidence.
4. Run database-only `migrate` with exact target/current SHAs, the target-bound tooling attestation, and exact
   apply phrase. The runner must create a mode-0600 full logical backup outside the application root, verify
   and hash it, write the bounded pre-DDL intent, apply only S0 or exact empty S1, prove empty S2, then write
   the bounded receipt.
5. Repeat the same protected apply. It must report `MIGRATION ALREADY APPLIED`, verify the strong receipt and
   preserved backup, and create no new backup, intent, receipt, or DDL.
6. Only after those database gates may a separate protected portal audit/deploy carry the caller-less library.
   Verify the migration remains empty and that no route/cron/config includes it.
7. Stop. An 8 West ID receiver, authentication contract, sender, test-customer binding, invitation decision,
   report schedule, canary, and recurring delivery are later separately reviewed slices.

## Rollback and incident handling

The verified logical backup is the database rollback artifact; the preserved server-tool directory and prior
accepted portal SHA are the code/tool rollback points. The runner never drops either table and never performs
an automatic restore.

If apply or verification fails, preserve the backup and intent, keep the dormant library caller-less, do not
deploy a sender, and inspect the exact live state. Only pristine S0 or exact empty S1 is admitted. Do not hand-
edit, drop, truncate, or replay raw SQL. A production restore can erase unrelated later writes, so it is a
separate destructive incident action requiring isolated restore testing, write reconciliation, and explicit
authorization.

## Required evidence gates

- DB-free pure tests prove canonical payload bytes, exact replay/conflict behavior, frozen onboarding facts,
  master UUID refusal, report/invite separation, inactive history, and the absence of any runtime caller.
- DB-free migration verifier fixtures pin payload bytes, statement order, exact schema/check/index/FK/trigger
  signatures, S0/S1/S2/DRIFT classification, advisory lock, and manifest/applier behavior.
- MySQL CI must execute the real migration and triggers from S0 and S1, apply twice, prove tenant isolation,
  version ordering, binding/event immutability, permitted delivery bookkeeping, drift refusal, and no change to
  established Safeharbor v1 tables/rows.
- Repository guards pin the fixed migration catalog, workflow selection, confirmations, first-release gate,
  recovery scenarios, tenancy registration, exact empty first receipt, and dormant no-caller boundary.

No production claim is valid from source tests alone.
