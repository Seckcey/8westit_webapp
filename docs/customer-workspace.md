# Customer workspace operations

October 4 candidate; deployment, activation and genuine customer-device acceptance
are separate release-owner gates. The companion Safeharbor workspace uses the
existing signed `safeharbor-customer-devices-v1` boundary and immutable customer
authority. It does not borrow staff identity or bypass execution ownership.

## Reviewed recipes

The existing health and print-service recipes remain. `temp_start` creates a
`temp_preview` read-only job. A successful bounded preview creates exactly one
`temp_cleanup` proposal; it queues no deletion. The approval fingerprint includes
the exact script hash, which includes the preview's cutoff and SHA-256 inventory
manifest. The original subject, current session generation and role must press
the separate exact approval. The preview must be less than five minutes old at
approval and delivery. Cleanup is limited to one approval per six hours and two
per rolling day per computer, plus the existing 20-per-hour customer request cap.

`portal/resources/customer_system_temp.ps1` fixes the root to `C:\Windows\Temp`.
It permits only ordinary top-level files unchanged for seven days, at most 16 MB
each, 200 files and 256 MB total. It examines at most 5,000 entries, stops scanning
after 20 seconds and stops deletion after 25 seconds. These are cooperative bounds;
a blocked OS call or runtime startup can exceed wall time, and no forced kill or
retry claims success. It never recursively scans, visits profiles/subfolders,
follows links/junctions or deletes by pathname.

The recipe holds verified ordinary parent directory handles without delete
sharing. It opens each eligible file with GENERIC_READ (necessary to enforce
Windows sharing conflicts), no sharing, OPEN_REPARSE_POINT, and DELETE access only
for cleanup. It rejects reparse points, hard links, active/locked files, large and
recent files, and verifies the final path and file identity. The manifest binds
the sorted path/file-ID/size/write-time set and cutoff. Any mismatch refuses before
deletion. FileDispositionInfo marks deletion through the held handle; user-facing
receipts contain only counts, bytes and times, never local filenames or raw logs.
Permanent deletion has no automatic rollback. Partial/zero removal counts are
reported accurately, not described as a solved disk problem.

Actual cleanup completion starts one delayed `temp_verify` health probe. A valid
health observation produces `cleanup_verified`, retaining both actual removal
counts and the separate observation. Print service verification still uses two
separated observations. Failure, changed authority or an unknown delivered result
goes to support review; it never repeats repair automatically.

`operation_cancel` operates under the tenant/operation/job/receipt locks. It marks
only a confirmed undelivered queued command refused/expired. A delivered command
keeps its execution fence and reports `cancel_requested`; no further verification
is dispatched. Result or timeout ends that UI flow as `needs_help`, without
inventing successful cancellation or releasing an ambiguous execution fence.

## Compatibility and activation

The shared `health`, `spooler_verify` and `temp_verify` recipe suppresses PowerShell
progress before its first CIM lookup. The existing Windows agent merges stdout
and stderr, and first-use module progress otherwise adds CLIXML to the JSON result
even when the script exits successfully. This server-owned recipe change requires
no new agent or signed MSI. Errors remain visible; the result parser still requires
one complete JSON document within 2,048 bytes, exact versioned fields, successful
job completion and a fresh observation tied to delivery. Mixed CLIXML, extra text,
multiple documents and stale output remain invalid.

The recipe hash changes for all three health variants. Before release, inventory
pending diagnostics and repair verification children. Existing pending approvals
or jobs retain their original hash and receipts; the normal delivery checks refuse
an old-hash recipe instead of silently replacing or replaying it. Preserve failed
or completed operations as historical evidence. Validate deployment with a new,
separately authorized health request; never rewrite an old result as success.

`customer_health_wire_test.ps1` runs the actual recipe through the unchanged
Windows PowerShell 5.1 `JobRunner` with synthetic first-use progress, checks the
old-recipe failure as a negative control, and preserves genuine error output.
`customer_health_result_test.php` exercises the unchanged parser against the
captured progress wire, ambiguous/error output and freshness boundaries.

These are existing Windows `powershell_jobs` polling commands; no agent binary or
protocol change is introduced. The existing capability catalog records no numeric
minimum agent version for this capability. The integration fixture uses agent
1.25.2. The recipe requires ordinary full-language Windows PowerShell 5.1 and its
Win32 handle APIs; constrained language, unsupported platforms, missing rights or
unavailable fixed root fail closed. There is no fallback to arbitrary shell deletion.
Customers already reporting the required supported capability need no new agent
update solely for this feature; verify each real target before acceptance.

The default-off `customer_portal.workspace_enabled` and `temp_cleanup_enabled`
flags protect installations without the new constraints. The requested final
reviewed activation is both true, with existing diagnostics/repair gates and
Safeharbor `portal_westy.tools_enabled=true`, for current eligible customer
owners/admins. Keep all current provider allowlists and binding/lifecycle checks.
Deployment alone must not be reported as active or accepted.

## Exact migration and release procedure

`2026-10-04_customer_workspace_recipes.sql` atomically expands only four CHECK
constraints. It preserves the existing table, columns, keys, foreign keys, expiry,
roles and every receipt. Do not edit/reapply the already deployed October 3
migration. SQL SHA-256 is
`02911b1601305aaeb1459f8bf67031e5551695ce2b12aac2e25b6d4653062a02`.

The release owner must refresh ownership and source/CI, retain the verified prior
runtime, take the existing release lock and a reviewed customer-operation writer
freeze, verify a current backup and scratch restore, and check current work.
Normal agent polling and result delivery must remain available: a broad HTTP 403
can make older Windows agents discard a result. Freeze only the signed customer
operation route and its dedicated reconciler, then verify natural drain and the
exact operation ledger. Do not cancel jobs or release delivered fences.

Production uses only `.github/workflows/deploy-production.yml`. There is no manual
DDL or standalone-applier exception. Sync and hash-check the exact merged target's
`migration_lib.sh`, `remote_migrate.sh`, new workspace applier/contract/catalog and
their existing customer-operation/Westy diagnostic dependencies in the protected
server tooling directory. Preserve the restricted receiver and its fixed commands.
Dispatch the normal workflow with these migration-only inputs:

```
expected_sha: <exact green main SHA>
expected_current_sha: <verified live SHA>
mode: migrate
confirmation: MIGRATE MILEPOST DATABASE ONLY
migration: customer_workspace_recipes
migration_confirmation: APPLY MILEPOST CUSTOMER WORKSPACE RECIPES MIGRATION
migration_server_tooling_confirmation: SYNCED MILEPOST CUSTOMER WORKSPACE RECIPES TOOLS FOR <exact green main SHA>
```

The package is built from the exact Git blob and admitted by a fixed archive
allowlist, full/executable SHA-256, 1,297-byte size and regular-file mode. The SQL
remains the reviewed one-ALTER blob; other migrations keep their original markers.
The restricted receiver runs the existing deployment/pilot locks, requires the
exact predecessor and its preserved protected receipt/backup, takes a new private
logical backup, and retains a pre-DDL intent. The workspace applier acquires the
existing customer-operation advisory lock, rechecks the pre-backup row count and
content digest, reserves an exclusive detailed receipt, performs one atomic ALTER,
and verifies exact schema and unchanged data before final protected receipt.

A fully verified protected receipt allows a later exact-schema no-op, preserving
legitimate new rows. An expanded schema without that receipt refuses automatic
replay even if a pre-DDL intent exists. Drift or an unverified receipt requires
inspection. These locks/phrases do not establish the external writer freeze or
production scratch-restore proof. Keep those controls until verification finishes.

Release Safeharbor's reader first: it accepts old and expanded projections. Then
apply reviewed constraints, then use normal protected `mode: deploy` with the same
`customer_workspace_recipes` selection, exact confirmations and target. This
verifies the already-applied receipt before installing matching source. The first
workspace source release refuses `migration: none`. Preserve the reconciliation
schedule, verify, and activate the three workspace/tool flags.
Do not run migration, live repair or live deletion from the implementation worker.
The cron remains `cron/customer_device_operations.php`; it additionally reconciles
cancel-requested roots. Preserve its verified release-independent scheduler target.

Rollback/containment: disable new tools and workspace/temp authority, preserve
schema/receipts/jobs/fences, and restore the verified prior runtime under the same
release lock. Old dispatchers refuse unknown customer recipes/script hashes.
An already delivered command cannot be recalled by rolling back. Do not downgrade
CHECK constraints once expanded rows exist or restore a database over live jobs.
Restore the old Milepost projection producer before an old Safeharbor reader.

## Validation

`portal/tests/customer_workspace_mysql_test.php` includes the full existing
customer-operation signed HTTP/poll/result/cron/revocation/prior-runtime suite,
then tests exact migration/data preservation/drift/replay, preview-only dispatch,
subject/fingerprint rejection, manifest-bound approval, idempotent delivery,
actual result plus separate verification, and undelivered/delivered cancellation.
It also rejects stale previews, changed cleanup activation and revoked identity
at actual delivery, and keeps unknown delivered work fenced. Optional
`MILEPOST_WORKSPACE_RECEIPTS_FILE` exports only its synthetic public operation
projections for companion UI contract fixtures; it contains no credentials.
`portal/tests/customer_workspace_restore_test.php` uses real `mysqldump`/`mysql`
clients to restore the predecessor fixture into a separate scratch database,
then exercises the actual Git packager, restricted receiver, protected backup,
populated CHECK migration and final receipt. It restores the runner-produced
backup into another scratch database, verifies the exact catalog/content digest,
and rejects missing prerequisite evidence, failed backup, tampered manifest and
unreceipted post-DDL replay. The predecessor receipt is a clearly synthetic test
fixture. These tests do not replace a current production backup and restore proof.
`tests/repo/customer_workspace_protected_migration.test.js` executes fixed archive
selection, closed manifest validation and first-release/target-bound confirmation
gates. Existing migration tests continue to cover the unchanged catalog entries.
`portal/tests/customer_system_temp_test.ps1` runs the real recipe in a substituted
disposable Windows fixture using Windows PowerShell 5.1. It verifies active/fresh,
nested, hard-linked, large-file exclusion, manifest mismatch refusal, exact deletion
by handle, parent path-swap prevention, root-junction refusal and the 200-file cap.
It never points deletion at Windows Temp or customer files. Synthetic execution
and CI are not evidence of a genuine repaired customer endpoint.
