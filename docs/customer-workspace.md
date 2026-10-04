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
runtime, take the existing application write freeze/release lock, verify a current
backup and scratch restore, and check that no customer/staff work conflicts. Use:

```
php tools/deploy/apply_customer_workspace_migration.php plan --portal-root <verified-current-root>
php tools/deploy/apply_customer_workspace_migration.php apply --portal-root <verified-current-root> --migration-file <exact-SQL> --receipt <new-protected-receipt-path> --confirm 'APPLY REVIEWED WORKSPACE CONSTRAINTS UNDER WRITE FREEZE'
```

The helper takes the existing customer-operation migration advisory lock, verifies
the exact predecessor schema/catalog and payload, reserves an exclusive receipt
before DDL, performs one atomic ALTER, and verifies the final schema and identical
row count/content digest. Drift and replay refuse. A started but unverified receipt
requires inspection; do not rerun automatically. The confirmation is an operator
attestation of the external write freeze/backup gates, not a substitute for them.

Release Safeharbor's reader first: it accepts old and expanded projections. Then
apply reviewed constraints, install this exact Milepost source and preserved
reconciliation schedule, verify, and activate the three workspace/tool flags.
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
verifies its exact catalog and receipt digest, then rehearses the exact migration
without changing the source. This does not replace a current production backup.
`portal/tests/customer_system_temp_test.ps1` runs the real recipe in a substituted
disposable Windows fixture using Windows PowerShell 5.1. It verifies active/fresh,
nested, hard-linked, large-file exclusion, manifest mismatch refusal, exact deletion
by handle, parent path-swap prevention, root-junction refusal and the 200-file cap.
It never points deletion at Windows Temp or customer files. Synthetic execution
and CI are not evidence of a genuine repaired customer endpoint.
