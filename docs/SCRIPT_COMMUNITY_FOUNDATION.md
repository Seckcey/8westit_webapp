# Community Script Library — Default-Off Import Slice

**Status: implemented in source only and merged on GitHub through
`f23ddb01aa60cf651915f733a223a970bc5c707d`, including an admin-only review surface and an import-only action
behind a literal-true release gate that is default off. Nothing in this slice is applied, deployed,
published, shared, imported, approved, enabled, scheduled, or executed in production.** See the canonical
[`2026-08-21 resume handoff`](SCRIPT_COMMUNITY_RESUME_HANDOFF_2026_08_21.md) for the merged PR chain and exact
restart point.

This slice builds the storage, pure decision contracts, and closed database-backed adapter needed for
tenant-to-tenant script sharing. `public/script_library.php` remains an admin-only, GET-only review page
that may call the four whitelisted Community/Mine read APIs and the pure Built-in catalog. On one complete,
visible other-tenant Community detail, and only while `script_community.import_enabled` is the literal boolean
`true`, it may issue a single-use reviewed import intent and render the import form after the escaped frozen
body. `public/script_library_import.php` is the only mutation entry point and may invoke only the private-copy
`mp_community_import()` operation. Import does not itself approve, schedule, automate, dispatch, or run the
copy. It has not been deployed. Every execution path continues to read only a tenant's own mutable scripts
plus product-built-in rows.

## Safety boundary

The shared library is a software-supply-chain surface because agent scripts run with high privilege.
The foundation therefore keeps three different objects separate:

1. A tenant's authored `scripts` row remains private and mutable.
2. An explicit publication is a frozen snapshot in `script_community_publications`. Later edits or
   deletion of the private source cannot change that snapshot.
3. An import creates a new private `scripts` row owned by the importing tenant. It does not
   execute the publication row or link execution to another tenant's mutable source.

Withdrawal is represented by a separate append-only record. It will stop future imports and let the UI
flag existing copies, but it will never silently delete or rewrite a copy another tenant already reviewed.
Publication immutability and withdrawal append-only behavior are application contracts. The closed
transactional adapter is their only supported application writer and exposes no update/delete action for
either shared table.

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

The foundation migration performs no data insert, update, delete, or backfill. Existing script rows and existing
built-in provenance remain unchanged.

`portal/db/migrations/2026-08-21_script_community_mine_index.sql` is a fourth, separate additive migration.
It adds the visible, nonunique BTREE `idx_scriptcommunitypub_publisher_id` on the full ascending columns
`(publisher_tenant_id, id)`, matching Mine's tenant-equality plus descending-ID keyset query. Its sole ALTER
pins `ALGORITHM=INPLACE` and `LOCK=NONE`, and its preceding exact
`SET SESSION lock_wait_timeout = 5` bounds metadata-lock acquisition. It creates no publication or withdrawal
and performs no data insert, update, delete, replace, truncate, load, or backfill.

Those online-DDL clauses refuse a table-copy or write-blocking fallback, but they do not make the operation
resource-free. MySQL still needs a metadata lock at the start and end; a blocker makes this ALTER refuse within
the pinned five-second session bound rather than wait indefinitely. Index construction also needs temporary space,
disk headroom, and I/O. A future operator must inspect metadata-lock blockers and available temporary space before
the separately authorized database-only apply.

## Pure sharing contract

`portal/lib/script_community.php` contains deterministic, database-free helpers for publication identity,
revision calculation, eligibility, validation, visibility, import planning, exact-copy matching, and
forward-only upgrade planning. The initial policy is intentionally narrow:

- only an exact tenant-owned, human-authored script with a current approval may be published;
- built-ins, AI-authored rows, prior imports, foreign rows, malformed rows, and stale/unapproved revisions
  are refused;
- a publication revision binds the exact source identity/version and all shared script material;
- import itself is non-executing, creates only private library content, and carries complete source
  attribution; administrators retain the existing confirmed per-device manual run afterward; and
- community content can never acquire a built-in Self-Healing v2 profile, even if its body resembles one.

Approval fingerprints keep their historical legacy and built-in bytes unchanged. A valid community copy
uses a distinct fingerprint contract that binds the importing tenant, publisher tenant, publication, stable
key, and exact revision. Partial or forged community provenance fails closed.

## Closed transactional adapter — import-only mutation surfaced behind a release gate

`portal/lib/script_community_store.php` is the sole application writer. `public/script_library.php` may call
only `mp_community_browse()`, `mp_community_detail()`, `mp_community_mine()`, and
`mp_community_mine_detail()`. The dedicated import action may call only `mp_community_import()` after its
review intent has been durably consumed. Publish, withdrawal, and upgrade mutations remain unreachable.
They do not accept tenant identity from a caller; they derive the bound tenant, require an
active tenant administrator, and re-run the pure contract while the participating rows are locked.
Mutations and tenant-attributed audit evidence use the same PDO and commit or roll back together.

The adapter implements these source-only operations:

- publish one exact current, human-authored, tenant-owned script version only while its exact approval
  fingerprint remains approved, producing a detached frozen snapshot;
- withdraw only a publication owned by the acting tenant, by appending one terminal withdrawal record;
- browse and inspect active, unwithdrawn publications from other tenants with bounded keyset pagination;
- list the acting publisher tenant's own immutable publication history, including withdrawn publications,
  and inspect one owned historical snapshot through a separate Mine detail read;
- import an exact frozen revision as a new private tenant-owned copy without creating an approval, schedule,
  automation, job, or dispatch, and without running it; the existing confirmed manual admin run remains
  available; and
- explicitly upgrade an unchanged private copy only to a newer publication from the same publisher and
  source lineage, using compare-and-swap evidence and a version increment so any prior approval becomes
  stale without deleting decision history.

Browse and Mine summaries do not include the script body. Their separate detail reads return the frozen
body only to the sensitive, no-store Script Library response, which escapes all cross-tenant text. Mine is
publisher history, so it includes the acting tenant's withdrawn publications without making them visible to
other tenants or importable again. Withdrawal stops future imports but never silently deletes or rewrites an
existing tenant copy.

## Import-only review-token boundary — source-built and default off

`portal/lib/script_community_review_token.php` supplies the database-free handoff between the full-body
Community review and one later import request. The helper itself still opens no session, reads no request
global, accepts no PDO, writes no audit record, and cannot publish, withdraw, import, upgrade, approve,
schedule, dispatch, or run a script. The GET page may call only its issue primitive and the dedicated action
may call only its consume primitive.

An issued opaque token is single-purpose and session-scoped. Its server-held record binds the exact tenant,
authenticated user, action, canonical evidence for that reviewed action, and expiry. That evidence carries
the exact source/local/publication identities and fingerprint or revision needed by the selected operation;
the opaque value itself is not authority to substitute any of them. The raw token is returned once while the
session retains only its SHA-256 digest and bound record. Consumption is single-use and returns the previously
bound evidence only when tenant, user, action, expiry, and token all still match.

The source-built controller derives tenant and user identity from the authenticated server-side context and
the GET page issues a token only for the same complete frozen body and review evidence it renders. The
mutation boundary is POST-only and accepts exactly the CSRF token, literal `import` action, and opaque review
token. Tenant, actor, source/local/publication IDs, fingerprint, body, and revision are not accepted again as
POST authority. Token consumption is only a reviewed-intent handoff; the closed store still rechecks live
administrator authority and every locked database invariant before writing.

The action consumes while holding PHP's native persistent-session lock, then requires a successful
`session_write_close()` and an inactive session before it may open its post-auth import database handle or
invoke the store. The
session-lock/concurrency proof starts two real processes with one file session and the same opaque token,
pauses the winning store call, and proves exactly one store invocation while the replay sees the durable burn.
It also proves a forced session-write failure prevents every post-auth import database and store call, and
unrelated session state survives. The store may reopen the already-burned session during its live-auth recheck; that cannot
restore the consumed record.

## Validation

- `portal/tests/script_community_test.php` proves the pure identity, revision, eligibility, visibility,
  import-plan, exact-match, forward-upgrade, provenance, and non-executing import-plan contracts.
- `portal/tests/script_community_review_token_test.php` proves exact tenant/user/action/evidence binding,
  bounded expiry and retention, opaque single-use consumption, tamper refusal, and return-value whitelisting.
- `portal/tests/script_library_surface_test.php` proves strict GET query parsing, full-width unsigned IDs,
  body-free Built-in summaries, exact detail lookup, and the pure surface's no-I/O boundary.
- `portal/tests/script_library_controller_test.php` executes the real page against hermetic read fixtures and
  proves gate order, one selected Community/Mine adapter call per eligible request, no library/global-count
  gather for invalid or Built-in views, neutral 404s, full-width IDs, escaped hostile detail, body-free
  summaries, sensitive response mode, and the absence of library or operational writes.
- `portal/tests/script_library_import_controller_test.php` executes the real import action against hermetic
  authority/token/store fixtures and proves strict parsed-plus-raw POST grammar, gate ordering, fixed outcomes,
  and the absence of caller-supplied mutation authority.
- `portal/tests/script_community_import_session_test.php` supplies the real two-process native file-session
  replay, durable-burn, preserved-unrelated-state, and session-write-failure proof.
- `portal/tests/audit_write_test.php` proves explicit-PDO audit writes share the caller's transaction,
  remain compatible with the legacy wrapper, and refuse tenant-sensitive evidence without attribution.
- `portal/tests/phase4a4_automation_approval_test.php` proves fingerprint compatibility and community
  provenance binding.
- `portal/tests/self_healing_integration_test.php` proves community imports are not v2-eligible.
- `tools/deploy/tests/script_community_foundation_migration_db_test.php` executes the migration against a
  throwaway MySQL 8.0.46 database and proves preservation, constraints, attribution, and withdrawal behavior.
- `tools/deploy/tests/script_community_foundation_protected_migration_db_test.php` executes the production
  contract/applier through exact S0, S1, S2, and S3 states against the same disposable MySQL service.
- `tools/deploy/tests/script_community_foundation_verifier_test.php` proves the protected migration's pinned
  payload, prerequisite, exact-schema, empty-prefix, and fail-closed recovery classifications without a live DB.
- `tools/deploy/tests/script_community_mine_index_verifier_test.php` proves the fourth migration's exact
  payload, I0/I1 classifier, populated-foundation allowance, drift refusals, and protected applier behavior.
- `tools/deploy/tests/script_community_mine_index_migration_db_test.php` applies the real prerequisite and
  Mine-index payloads to disposable MySQL 8.0.46, proves a held metadata lock refuses within the pinned bound
  with I0 unchanged, then proves byte-identical publication/withdrawal rows and `AUTO_INCREMENT`, exact index
  metadata, unsigned keyset order, and `FORCE INDEX` service without filesort after the blocker is released.
- `portal/tests/script_community_runtime_db_test.php` exercises the closed adapter against disposable MySQL
  with multiple tenants, immutable/readback proofs, idempotency, rollback, and competing-operation checks.
- `tests/repo/script_community.test.js` pins the exact GET issuance and import-only consumption/store
  entrypoints, keeps publish/withdraw/upgrade unreachable, proves escaped detail plus body-free summaries,
  and ensures execution surfaces never read the shared publication tables.

## Protected migration paths — source-built, not applied

The foundation remains the twentieth fixed protected selection, `script_community_foundation`. The separate
publisher-history index is the twenty-first (21st) fixed protected selection,
`script_community_mine_index`. Each migration, contract, applier, archive record, and recovery behavior is
checksum-pinned. Neither has a production receipt; neither has been applied to production or deployed with
portal code. They accept no caller-provided SQL, path, database, or command.

An authorized foundation run uses two separate, exact confirmations plus a target-bound synchronization attestation:

- database-only workflow confirmation: `MIGRATE MILEPOST DATABASE ONLY`
- migration confirmation: `APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION`
- server-tool synchronization: `SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR <target-sha>`

The later Mine-index run is separately authorized with these exact values:

- database-only workflow confirmation: `MIGRATE MILEPOST DATABASE ONLY`
- migration confirmation: `APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION`
- server-tool synchronization: `SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR <target-sha>`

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

The Mine-index contract starts only from the exact complete community foundation with its candidate index
absent (I0); populated active and withdrawn history is allowed. Its only successful transition adds the one
exact index and reaches I1. An extra, hidden, prefixed, reordered, unique, malformed, or otherwise drifted index
is refused rather than resumed or rewritten.

## Remaining slices and production gates

The source-only adapter includes the tenant-bound Mine publisher-history read model, including owned
withdrawn publications. The admin-only Mine / Community / Built-in review experience and copy-on-import
action are merged on `main` through `f23ddb01aa60cf651915f733a223a970bc5c707d`; the page remains GET-only
and import remains behind its separate default-off gate. The next bounded application slice is explicit
publish and withdrawal together, followed by confirmed upgrade. Publication must not ship without its
immediate recall path, and no publication may be executed directly.

Before those mutation routes can ship, that slice must also:

- present risk signals and declared risk as review evidence without silently granting approval;
- require a separate explicit confirmation before replacing an older private copy; and
- keep every resulting copy inside the tenant's existing execution boundaries: confirmed manual admin run
  remains available, while scheduled or automatic use retains its approval and release gates.

Database CHECKs provide coarse shape protection; the locked adapter re-runs the stricter pure validation
before every publication, withdrawal, import, or upgrade write.

Only the admin-only, GET-only `script_library.php` page invokes the four Community/Mine read APIs or review
token issuance. Only `script_library_import.php` consumes that token and invokes the import mutation. Publish,
withdrawal, and upgrade mutations remain unreachable, and no API, cron, approval, schedule, dispatch, job, or
execution path reads a publication. The import slice itself adds no schema;
the Mine index is a separate protected migration. No schema has been applied to production, and neither
community migration has a live receipt. No portal bytes have been deployed for this slice. The
checksum-pinned protected path is implemented in source, but server-tool synchronization, operator
confirmation, backup verification, protected apply, receipt verification, and any portal release remain
separate human-authorized gates. The future production sequence is strict: four separate database-only
`migrate` runs apply Self-Healing v2 storage first, built-in catalog provenance second, and this community
foundation third, then the Mine publisher-history index fourth. Those runs package and apply one fixed migration
each; they build or stream no portal bytes and do not change accepted deployment state. One later portal deploy
must select the Mine-index tail again so
the protected runner idempotently re-verifies the complete receipted chain before any portal bytes stream.
Applying either community schema does not authorize a portal release, shared publishing, a gate change, an automatic fix,
or a canary.
