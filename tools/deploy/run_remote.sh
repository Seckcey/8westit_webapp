#!/usr/bin/env bash
# Milepost deploy — stream the release archive to the restricted receiver over SSH stdin (Phase 1E).
# No SCP, no shell on the far side: the receiver's forced command runs and reads the archive from stdin.
# The remote command is a fixed literal (milepost-audit / milepost-deploy) — never a client-built string.
# The downloaded artifact is re-verified against its detached SHA-256 sidecar BEFORE it is streamed.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ARCHIVE="${1:?usage: run_remote.sh <archive.tar.gz>}"
: "${MODE:?}"
[[ -f "$ARCHIVE" ]] || { echo "archive not found: $ARCHIVE"; exit 1; }

case "$MODE" in
  audit)            RCMD=milepost-audit ;;
  adopt)            RCMD=milepost-adopt ;;
  deploy)           RCMD=milepost-deploy ;;
  migrate-audit)    RCMD=milepost-migrate-audit ;;
  migrate-apply)    RCMD=milepost-migrate ;;
  # One-shot, incident-bound recovery for failed run 29515119556. Fixed literal, no arguments.
  migrate-recover)  RCMD=milepost-migrate-recover-29515119556 ;;
  *) echo "bad mode: $MODE"; exit 1 ;;
esac

# C7: verify the artifact against its detached checksum before streaming a single byte.
bash "$HERE/verify_archive.sh" "$ARCHIVE"

# The ssh config alias 'milepost-production' carries all the strict options (ssh_setup.sh).
ssh -F "$HOME/.ssh/milepost_config" milepost-production "$RCMD" < "$ARCHIVE"
