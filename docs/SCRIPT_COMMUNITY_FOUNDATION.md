# Community Script Library — Dark Foundation

**Status: implemented in source only. Nothing in this slice is applied, deployed, published, shared,
imported, approved, enabled, scheduled, or executed in production.**

This slice builds the storage and pure decision contracts needed for tenant-to-tenant script sharing.
It deliberately adds no page, API route, cross-tenant browse query, publish action, import action, or
withdrawal action. The existing Script Library and every execution path continue to read only a tenant's
own mutable scripts plus product-built-in rows.

## Safety boundary

The shared library is a software-supply-chain surface because agent scripts run with high privilege.
The foundation therefore keeps three different objects separate:

1. A tenant's authored `scripts` row remains private and mutable.
2. An explicit publication is a frozen snapshot in `script_community_publications`. Later edits or
   deletion of the private source cannot change that snapshot.
3. A future import will create a new private `scripts` row owned by the importing tenant. It will not
   execute the publication row or link execution to another tenant's mutable source.

Withdrawal is represented by a separate append-only record. It will stop future imports and let the UI
flag existing copies, but it will never silently delete or rewrite a copy another tenant already reviewed.
Publication immutability and withdrawal append-only behavior are application contracts in this slice; the
future transactional adapter must be the only supported writer and must not expose update/delete actions.

## Schema foundation

`portal/db/migrations/2026-08-21_script_community_foundation.sql` is additive apart from replacing the
existing catalog-provenance CHECK with the stricter combined contract. It:

- creates immutable-by-application-contract publication snapshots with source-tenant attribution,
  source script/version history, exact copied fields, stable community key, exact revision, actor, and time;
- creates one withdrawal record per exact publication;
- adds the publication and publisher identifiers needed on an imported tenant-owned copy;
- ties a community copy's key, revision, publication, and publisher to one exact frozen publication with
  a composite foreign key; and
- permits only three provenance shapes on `scripts`: wholly absent, a complete built-in tuple, or a
  complete community tuple. Partial claims and use of the reserved `community_` namespace without a
  matching publication are rejected by the database.

The migration performs no data insert, update, delete, or backfill. Existing script rows and existing
built-in provenance remain unchanged.

## Pure sharing contract

`portal/lib/script_community.php` contains deterministic, database-free helpers for publication identity,
revision calculation, eligibility, validation, visibility, and future import planning. The initial policy is
intentionally narrow:

- only an exact tenant-owned, human-authored script with a current approval may be published;
- built-ins, AI-authored rows, prior imports, foreign rows, malformed rows, and stale/unapproved revisions
  are refused;
- a publication revision binds the exact source identity/version and all shared script material;
- a future import is inert library content only and carries complete source attribution; and
- community content can never acquire a built-in Self-Healing v2 profile, even if its body resembles one.

Approval fingerprints keep their historical legacy and built-in bytes unchanged. A valid community copy
uses a distinct fingerprint contract that binds the importing tenant, publisher tenant, publication, stable
key, and exact revision. Partial or forged community provenance fails closed.

## Validation

- `portal/tests/script_community_test.php` proves the pure identity, revision, eligibility, visibility,
  import-plan, provenance, and inertness contracts.
- `portal/tests/phase4a4_automation_approval_test.php` proves fingerprint compatibility and community
  provenance binding.
- `portal/tests/self_healing_integration_test.php` proves community imports are not v2-eligible.
- `tools/deploy/tests/script_community_foundation_migration_db_test.php` executes the migration against a
  throwaway MySQL 8.0.46 database and proves preservation, constraints, attribution, and withdrawal behavior.
- `tools/deploy/tests/script_community_foundation_protected_migration_db_test.php` executes the production
  contract/applier through exact S0, S1, S2, and S3 states against the same disposable MySQL service.
- `tools/deploy/tests/script_community_foundation_verifier_test.php` proves the protected migration's pinned
  payload, prerequisite, exact-schema, empty-prefix, and fail-closed recovery classifications without a live DB.
- `tests/repo/script_community.test.js` pins the dark boundary and ensures execution surfaces never read the
  shared publication tables.

## Protected migration path — source-built, not applied

The migration is now the twentieth fixed protected selection, `script_community_foundation`. Its migration,
contract, applier, archive metadata, and recovery behavior are checksum-pinned; it still has no production
receipt and has not been applied or deployed. It accepts no caller-provided SQL, path, database, or command.

An authorized migration run uses two separate, exact confirmations plus a target-bound synchronization attestation:

- database-only workflow confirmation: `MIGRATE MILEPOST DATABASE ONLY`
- migration confirmation: `APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION`
- server-tool synchronization: `SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR <target-sha>`

Before plan or apply, the applier must prove that the connected database principal has effective,
schema-wide `TRIGGER` privilege. Without that proof MySQL can hide trigger definitions from metadata, so
the migration refuses instead of treating an incomplete view as trigger-free. Preflight and final
verification reject every trigger on the three participating tables, every extra `scripts` CHECK, and any
non-allowlisted `scripts` unique key or foreign key that could change tenant-copy behavior.

MySQL DDL may stop after the exact empty publications-only prefix (S1), or after the exact empty publications
plus withdrawals prefix while `scripts` is still pre-community (S2). Only those two ordered, empty states are
resumable, and only when the original intent and backup verify. The protected runner marks either path with
`SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY`; a populated prefix, wrong order, altered object, missing intent,
or mismatched backup is drift and is refused before further DDL.

## Remaining slices and production gates

The next application slice is an admin-only Mine / Community / Built-in experience with explicit publish,
withdraw, and copy-on-import actions, server-side authorization, CSRF protection, transaction locking,
escaped cross-tenant content, and real two-tenant race tests. No publication may be executed directly.

Before those routes can ship, that slice must also:

- lock the source and prove the exact current approval decision while recording durable publication audit
  evidence;
- run the existing 4A.5 risk-signal classifier on the copied body instead of trusting only the publisher's
  declared risk; and
- define an explicit, confirmed replacement flow for importing a newer revision under the same stable key,
  including invalidation of any approval on the older private copy.

Database CHECKs provide coarse shape protection; the locked adapter must re-run the stricter pure validation
before every publication, withdrawal, or import write.

The checksum-pinned protected path is implemented in source, but server-tool synchronization, operator
confirmation, backup verification, protected apply, receipt verification, and any portal release remain
separate human-authorized gates. The future production sequence is strict: three separate database-only
`migrate` runs apply Self-Healing v2 storage first, built-in catalog provenance second, and this community
foundation third. Those runs package and apply one fixed migration each; they build or stream no portal bytes
and do not change accepted deployment state. One later portal deploy must select the community tail again so
the protected runner idempotently re-verifies the complete receipted chain before any portal bytes stream.
Applying this schema does not authorize a portal release, shared publishing, a gate change, an automatic fix,
or a canary.
