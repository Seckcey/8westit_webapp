# Managed Customer Outbox — Protected Database Foundation

**State:** implementation candidate only. Nothing in this record proves a commit, push, production migration,
portal deployment, worker schedule, secret installation, or customer delivery.

## What this migration does

The fixed migration `managed_customer_outbox` performs two additive MySQL DDL steps:

1. It adds nullable `suite_customer_id`, version, one unique key, and one consistency check to `clients`.
   Existing clients remain unadopted with a null ID and version 0.
2. It creates the tenant-owned durable `managed_customer_outbox` with exact retry, dead-letter, uniqueness,
   tenant foreign-key, and check-constraint contracts.

It inserts no row, sends no request, creates no identity or role, opens or closes no ticket, controls no
endpoint, and creates no financial record. The dispatcher remains disabled unless the separate server-only
`managed_customer_dispatch.enabled` switch is explicitly set to literal true.

## Fixed protected selection

- selection: `managed_customer_outbox`
- apply phrase: `APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION`
- server-tool attestation: `SYNCED MILEPOST MANAGED CUSTOMER OUTBOX TOOLS FOR <exact-target-sha>`
- migration bytes: 2,637
- full SHA-256: `0b8386d743e2f225d08246c299edfb4fc305d9d323b8b46e5c60682a34313f2f`
- executable SHA-256: `725148ff77576f05524378c636fcb326b514f293a4c713284c7ad971144b320f`

There is no path, SQL body, database name, command, or URL input. The protected package contains only the
pinned migration and closed manifest. A normal portal release excludes `db/` and cannot apply this migration.

## Server-tool synchronization allowlist

Before the first audit or apply at the merged target, install and hash-check only these changed server-side
migration tools beside the existing receiver:

- `tools/deploy/migration_lib.sh`
- `tools/deploy/remote_migrate.sh`
- `tools/deploy/apply_managed_customer_outbox_migration.php`
- `tools/deploy/managed_customer_outbox_migration_contract.php`

Preserve the prior tool directory as the tool rollback point. Bash syntax-check the two shell files, PHP-lint
the two PHP files, and compare every installed hash with the exact merged target before entering the tooling
attestation. Do not copy application configuration or credentials.

## Apply preflight and recovery states

The applier checks the `clients` and `tenants` InnoDB ownership prerequisites, the exact existing client ID,
tenant, notes, primary-key, full tenant-foreign-key shape, absence of client triggers, and every
managed-customer object. The final signature also pins index type/visibility and refuses any trigger or
unexpected foreign key; a same-name but composite tenant foreign key is not accepted.

Because MySQL hides trigger metadata from accounts without the relevant privilege, the protected database
account must expose trustworthy `SHOW GRANTS` output proving global or exact-schema `TRIGGER` privilege. The
runner refuses introspection and apply when that proof is absent; operators must not treat an unprivileged
empty trigger list as evidence.

| State | Exact live meaning | Protected action |
| --- | --- | --- |
| S0 | Both managed-customer client columns/key/check and the outbox are absent. | Make and verify a full logical backup, write the bounded intent, run the clients ALTER, verify S1, then create the outbox. |
| S1 | The clients extension is exact, no client has been adopted, and the outbox is absent. | Resume only the outbox CREATE, but only with the original identity-bound intent and byte-exact backup. Never make a replacement rollback point. |
| S2 | The clients extension and full outbox schema are exact. | With a strong receipt, succeed idempotently and preserve later customer/event rows. Without a receipt, only an empty S2 plus the original verified intent may recover the receipt; no DDL is replayed. |
| DRIFT | Wrong order, partial/malformed object, incompatible prerequisite, or a populated S1. | Refuse before backup or DDL and require manual review. |

The S0-to-S1 checkpoint proves the existing client row count is unchanged and that no client was adopted.
The final S2 postflight repeats that row-preservation check and requires zero outbox rows before the first
receipt. A receipted later S2 may legitimately contain both adopted clients and frozen lifecycle events.

## Normal release sequence

1. Merge the reviewed source and wait for required CI at the exact `main` target.
2. Synchronize only the allowlisted server tools above and retain their previous versions.
3. Run the manual production workflow in `audit` mode with migration `managed_customer_outbox`. This verifies
   package identity and prints the plan without connecting to the database.
4. Run the manual workflow in database-only `migrate` mode with the exact target/current SHA, tooling
   attestation, and apply phrase. The runner makes a mode-0600 logical backup outside the application root,
   hashes it, writes the pre-DDL intent, applies only the admitted state transition, verifies S2, and writes a
   bounded receipt outside the application root.
5. Run the same protected database-only `managed_customer_outbox` apply invocation a second time with the
   same target/current SHA and exact confirmations. It must take the normal locks, introspect exact S2, verify
   the strong receipt plus its preserved backup, print `MIGRATION ALREADY APPLIED`, preserve the reported row
   counts, and create no new backup, intent, receipt, or DDL. This is the protected postflight; do not replace
   it with an improvised direct database session.
6. Only then run a separate protected portal audit/deploy. Keep the dispatcher off through deployment.
7. Secret installation, worker scheduling, 8 West IT canary delivery, and any wider enablement are separate
   controlled operations with their own evidence.

## Rollback and recovery

The verified logical backup is the database rollback artifact; the prior server-tool directory and accepted
portal SHA are the code/tool rollback artifacts. The runner never drops objects or performs an automatic
database restore.

If DDL or postflight fails, preserve the backup and intent, keep the dispatcher off, stop managed-customer
writes by returning the portal to the previously accepted SHA if necessary, and review the live state. Exact
empty S1 is resumable through the protected path. Any other partial or populated state is not.

A production database restore is a separate destructive incident action: first verify the backup filename,
size, and SHA from the intent; restore it into an isolated database and run schema/data checks; calculate all
writes that occurred after the backup; then obtain explicit incident authorization before replacing production.
Do not improvise a `DROP`, hand-edit the migration, or replay the raw SQL. Because a full backup restore can
discard later writes, application rollback alone is preferred when the database remains at exact S2.

## Test gates

- DB-free verifier fixtures pin payload bytes, DDL order, expression parsing, exact
  column/index-type/index-visibility/FK/check/trigger signatures, S0/S1/S2/DRIFT classification, and
  advisory-lock/applier wiring.
- The MySQL 8.0.46 throwaway suite executes the actual locked apply helper from S0 and S1, proves lock
  contention/release, injects trigger/index/FK drift, and then proves a receipted-style populated S2 remains
  valid.
- Repository guards pin catalog count/reverse mapping, workflow selection, confirmation/tooling phrases,
  first-release gating, backup/intent recovery, second-run postflight, unchanged-client evidence, and
  default-off boundaries.
