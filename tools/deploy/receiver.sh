#!/usr/bin/env bash
# Milepost deploy — RESTRICTED SSH RECEIVER (Phase 1E). This is the forced command referenced by the
# deployment key's authorized_keys entry on HostGator:
#
#   command="/home/<acct>/milepost-deploy/receiver.sh",no-pty,no-agent-forwarding,no-port-forwarding,
#   no-X11-forwarding,no-user-rc ssh-ed25519 AAAA... milepost-deploy
#
# It accepts ONLY the narrow Milepost deployment protocol and rejects every other SSH_ORIGINAL_COMMAND.
# Approved roots come from a SERVER-SIDE config the operator installs (receiver.conf) — NEVER from the
# client. The release archive arrives on stdin (no SCP, no unrestricted shell). No secrets are printed.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Server-side configuration (operator-installed in Prompt 2): sets the approved roots + base URL.
#   MP_PORTAL_ROOT  MP_BACKUP_ROOT  MP_STATE_FILE  MP_BASE_URL
CONF="${MILEPOST_RECEIVER_CONF:-$HERE/receiver.conf}"
[[ -f "$CONF" ]] || { echo "milepost receiver is not configured" >&2; exit 3; }
# shellcheck disable=SC1090
source "$CONF"
# Export the approved roots so the exec'd remote_apply.sh inherits them (the conf may set them unexported).
export MP_PORTAL_ROOT MP_BACKUP_ROOT MP_STATE_FILE MP_BASE_URL
export MP_LOCK_FILE="${MP_LOCK_FILE:-}" MP_HTTP_CHECK="${MP_HTTP_CHECK:-}" MP_PHP="${MP_PHP:-php}"

# ALLOWLIST: exactly two commands, nothing else. SSH_ORIGINAL_COMMAND is attacker-influenceable, so it is
# matched EXACTLY against the two literals and is never expanded, split, or passed to a shell.
cmd="${SSH_ORIGINAL_COMMAND:-}"
case "$cmd" in
  milepost-audit)  MODE=audit ;;
  milepost-deploy) MODE=deploy ;;
  *) echo "rejected: this key permits only 'milepost-audit' and 'milepost-deploy'" >&2; exit 2 ;;
esac

# Read the release archive from stdin into a private temp file (never a client-named path).
ARCHIVE="$(mktemp "${TMPDIR:-/tmp}/milepost-release.XXXXXX.tar.gz")"
trap 'rm -f "$ARCHIVE"' EXIT
cat > "$ARCHIVE"

# Hand off to the audit/apply logic with the SERVER's approved roots. All release parameters (target SHA,
# expected-current SHA) live inside the archive metadata and are verified there.
exec bash "$HERE/remote_apply.sh" "$MODE" "$ARCHIVE"
