#!/usr/bin/env bash
# Milepost deploy — detached archive checksum verification (Phase 1E).
#
#   verify_archive.sh <archive.tar.gz>
#
# The build job writes a detached "<archive>.sha256" sidecar in standard sha256sum format:
#   "<64-hex>  milepost-release.tar.gz"
# Before the deploy job streams the archive to production, it re-verifies the downloaded artifact against
# that sidecar. Fail closed on a missing/malformed sidecar, extra fields, the wrong filename, more than
# one line, or a checksum mismatch.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

ARCHIVE="${1:?usage: verify_archive.sh <archive.tar.gz>}"
[[ -f "$ARCHIVE" ]] || mp_die "archive not found: $ARCHIVE"
SUM="$ARCHIVE.sha256"
[[ -f "$SUM" ]] || mp_die "detached checksum file missing: $SUM"

# Exactly one line.
LINES="$(wc -l < "$SUM" | tr -d ' ')"
(( LINES == 1 )) || mp_die "checksum file must contain exactly one line (found $LINES)"

# Parse strictly: "<64-hex><two spaces><filename>" with NO extra fields.
IFS= read -r LINE < "$SUM"
[[ "$LINE" =~ ^([0-9a-f]{64})\ \ ([^[:space:]]+)$ ]] || mp_die "malformed checksum line (expected '<64-hex>  <filename>')"
EXPECT_HEX="${BASH_REMATCH[1]}"
NAME="${BASH_REMATCH[2]}"

# The filename field must be exactly the archive's basename — no path, no wrong name.
BASE="$(basename "$ARCHIVE")"
[[ "$NAME" == "$BASE" ]] || mp_die "checksum names '$NAME' but the archive is '$BASE'"

ACTUAL="$(mp_sha256 "$ARCHIVE")"
[[ "$ACTUAL" == "$EXPECT_HEX" ]] || mp_die "archive checksum mismatch (expected $EXPECT_HEX, got $ACTUAL)"

mp_log "archive checksum verified: $BASE ($ACTUAL)"
