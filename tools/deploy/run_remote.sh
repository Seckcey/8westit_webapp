#!/usr/bin/env bash
# Milepost deploy — stream the release archive to the restricted receiver over SSH stdin (Phase 1E).
# No SCP, no shell on the far side: the receiver's forced command runs and reads the archive from stdin.
# The remote command is a fixed literal (milepost-audit / milepost-deploy) — never a client-built string.
set -euo pipefail
ARCHIVE="${1:?usage: run_remote.sh <archive.tar.gz>}"
: "${MODE:?}"
[[ -f "$ARCHIVE" ]] || { echo "archive not found: $ARCHIVE"; exit 1; }

case "$MODE" in
  audit)  RCMD=milepost-audit ;;
  deploy) RCMD=milepost-deploy ;;
  *) echo "bad mode: $MODE"; exit 1 ;;
esac

# The ssh config alias 'milepost-production' carries all the strict options (ssh_setup.sh).
ssh -F "$HOME/.ssh/milepost_config" milepost-production "$RCMD" < "$ARCHIVE"
