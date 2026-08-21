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
- `tests/repo/script_community.test.js` pins the dark boundary and ensures execution surfaces never read the
  shared publication tables.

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

This migration also needs its own checksum-pinned protected deployment path before any production apply.
Production ordering is strict: Self-Healing v2 storage first, built-in catalog provenance
second, and this community foundation third, one protected migration per release. Applying a schema does not
authorize a portal release, shared publishing, a gate change, an automatic fix, or a canary.
