# Historical SQL backup compression

`tools/ops/milepost_backup_compress.py` is an operator-installed helper for
`milepost-ec2`. It is dry-run by default. It only considers direct children of
`/srv/8west/apps/milepost/deploy-state/backups` whose names exactly match the
deployment protocol's `milepost-dbbackup-<UTC timestamp>-<40-character SHA>.sql`.
It never removes backup history, opens a database, or handles live binlogs,
application archives, container images, or another application's backups.

## What remains untouched

- The current release SHA's backups and the three newest distinct backup identities.
- Every SQL path referenced by any existing migration receipt or recovery intent.
  The protected migration verifier still requires that uncompressed path. A
  compressible file is not automatically safe to compress.
- Files less than seven days old by either name timestamp or modification time,
  files smaller than 50 MiB, and files larger than 2 GiB.
- Already-compressed files. Existing output collisions, links, invalid release
  state, or unrecognized recovery evidence cause refusal for manual review.

At most ten files are handled per invocation. The helper requires enough free
space for the entire original size plus a 1 GiB reserve before starting each
compression. It preserves the source until gzip CRC, decompressed SHA-256 and
byte count, a second source hash, source identity, and current release identity
all pass. Ownership, mode, and modification time are preserved on the gzip file.
A durable adjacent `.sql.gz.manifest.json` records both hashes, sizes, and original
metadata before the original is removed. Interrupted publication retains both
copies and refuses an automatic retry that would overwrite either.

The production host name and data-volume UUID are fixed in the script. It takes
the existing customer-orders release flock without replacing that file, then
the deployment receiver's `.mp-deploy.lock` directory with a unique owner token.
Expected contention on the verified release file or a well-formed deployment
owner token logs a clean skip without stealing or clearing a lock. Unexpected
lock identity, malformed owner state, or orphan `.compress-*` files fail for manual
review. Dry-run also takes these
short-lived locks so it reports a consistent plan. Only its own unchanged token
can release the deployment lock.

## Installation and operation

Installation is a separately reviewed host operation. The repository change does
not install a timer or activate compression. The release owner should verify the
merged helper's hash and install it root-owned at
`/usr/local/sbin/milepost-backup-compress` with mode `0755`. Run without arguments
first and review the candidate list against the current release and backups.
Apply with `--apply` only after the plan and release ownership are verified.

If integrating with the existing `8west-storage-retention.service`, use a reviewed
systemd drop-in containing:

```ini
[Service]
ExecStartPost=/usr/local/sbin/milepost-backup-compress --apply
```

Keep the existing daily timer, image-retention command, execution identity, and
scheduling limits. Validate the unit and record the installed file hash, dry-run
result, service exit status, and capacity. Expected lock contention is a logged
skip; other refusals remain visible as a failed service step. Do not prefix the
command with `-` to hide failures.
An empty candidate list is a successful, truthful no-op. Receipt-bound SQL is
expected to dominate the current inventory, so this helper is not a promise of
large additional reclamation.

Apply plans and completion receipts are written under
`/srv/8west/ops/milepost-backup-compression` in unique files. An absent completion
receipt means the run did not finish; inspect per-file manifests and retained
originals before any recovery. Do not infer success from a partial plan.

## Restore and rollback

To restore an unreferenced historical backup, create a new protected staging file
with restrictive permissions, stream `gzip -dc` into it, and verify its byte count
and SHA-256 against `original_bytes` and `original_sha256` in the adjacent manifest.
Restore the recorded UID, GID, mode, and modification time. Verify the gzip itself
against `compressed_sha256` as well. Never overwrite an existing SQL file. Use the
project's established database restore procedure only after its separate approval
and safety checks; decompression alone does not authorize importing a database.

To stop future compression, remove only this service drop-in and reload systemd;
leave the existing retention timer and image policy intact. Compressed artifacts
remain valid and restorable. Never delete someone else's deployment lock after a
crash; inspect the owner and interrupted audit records first.

## Tests

Run `python3 tools/ops/tests/test_milepost_backup_compress.py` on Linux. The tests
use temporary synthetic files and mocked host identity checks. They cover exact
selection, latest/current/reference protection, no-write dry-run, lossless metadata
preservation, host/volume mismatch, symlinks/hardlinks, lock contention/ownership,
space refusal, output collision, corruption, source mutation, release drift, and
interrupted manifest publication. The repository guard invokes this suite in Linux CI.
