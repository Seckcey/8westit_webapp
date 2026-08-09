#!/usr/bin/env bash
# Milepost deploy — build the PROTECTED MIGRATION PACKAGE (Phase 4A.4 / 4A.8 / 6.1c / 7 T-2).
#
#   build_migration.sh <target_sha> <migration_id> <outdir>
#
# Packages EXACTLY ONE migration — the pinned migration named by <migration_id> — taken verbatim from the
# git tree at <target_sha> (never the working tree). The only selectable ids are the fixed catalog entries in
# migration_lib.sh; there is no arbitrary path/SQL/command input. The packaged file is verified against its
# pinned full-file and executable-section SHA-256 and its git blob mode before it is archived. Produces a
# deterministic tar.gz (migration/ + manifests/) plus a detached .sha256 sidecar. No secrets are touched.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"
# shellcheck source=tools/deploy/migration_lib.sh
source "$HERE/migration_lib.sh"

TARGET_SHA="${1:?usage: build_migration.sh <target_sha> <migration_id> <outdir>}"
MIG_ID="${2:?migration id required}"
OUTDIR="${3:?outdir required}"

mp_require_sha "$TARGET_SHA"
mpm_is_known_id "$MIG_ID" || mp_die "unknown migration id: refused"

REPO_PATH="$(mpm_field "$MIG_ID" path)"
BASENAME="$(basename "$REPO_PATH")"

# The migration must be a REGULAR, non-executable git blob (mode 100644) at the target commit.
MODE_AT="$(git ls-tree "$TARGET_SHA" -- "$REPO_PATH" | awk '{print $1}')"
[[ -n "$MODE_AT" ]] || mp_die "migration not found in the target tree: refused"
[[ "$MODE_AT" == "$(mpm_field "$MIG_ID" mode)" ]] || mp_die "migration git mode is not the pinned regular-file mode: refused"

mkdir -p "$OUTDIR/pkg/migration" "$OUTDIR/pkg/manifests"
PAYLOAD="$OUTDIR/pkg/migration/$BASENAME"

# Extract the exact tracked blob from the target commit (not the working tree). `git cat-file -p` emits the
# RAW blob bytes with no smudge/EOL filters, so the packaged file is byte-identical to what git stores.
git cat-file -p "$TARGET_SHA:$REPO_PATH" > "$PAYLOAD" || mp_die "could not extract the migration blob"

# Verify the extracted payload against every pin BEFORE it is packaged.
mpm_verify_file "$MIG_ID" "$PAYLOAD"

FULL_SHA="$(mpm_field "$MIG_ID" full_sha256)"
EXEC_SHA="$(mpm_field "$MIG_ID" exec_sha256)"
SIZE="$(wc -c < "$PAYLOAD" | tr -d ' ')"

# Strict migration manifest.
cat > "$OUTDIR/pkg/manifests/migration-metadata.json" <<JSON
{
  "kind": "milepost-migration-package",
  "schemaVersion": "1.0.0",
  "migrationId": "$MIG_ID",
  "targetSha": "$TARGET_SHA",
  "repoPath": "$REPO_PATH",
  "fileName": "$BASENAME",
  "fullSha256": "$FULL_SHA",
  "execSha256": "$EXEC_SHA",
  "mode": "$MODE_AT",
  "sizeBytes": $SIZE
}
JSON

# Deterministic archive (identical inputs -> identical bytes), mirroring build_release.sh. The archive is
# written via a RELATIVE path from inside pkg/ so tar never mistakes an absolute path's drive/colon for a
# remote host, and so migration/ + manifests/ sit at the archive root.
TAR="$OUTDIR/milepost-migration.tar.gz"
( cd "$OUTDIR/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner --mtime="UTC 2020-01-01" \
    -czf ../milepost-migration.tar.gz migration manifests )

printf '%s  %s\n' "$(mp_sha256 "$TAR")" "milepost-migration.tar.gz" > "$TAR.sha256"

mp_log "built migration package: id=$MIG_ID target=$TARGET_SHA file=$BASENAME size=${SIZE}B"
mp_log "  archive: $TAR"
mp_log "  sha256 : $(cut -d' ' -f1 < "$TAR.sha256")"
