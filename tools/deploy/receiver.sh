#!/usr/bin/env bash
# Milepost deploy — RESTRICTED SSH RECEIVER (Phase 1E). This is the forced command referenced by the
# deployment key's authorized_keys entry on HostGator:
#
#   command="/home/<acct>/milepost-deploy/receiver.sh",no-pty,no-agent-forwarding,no-port-forwarding,
#   no-X11-forwarding,no-user-rc ssh-ed25519 AAAA... milepost-deploy
#
# It accepts ONLY the narrow Milepost deployment protocol and rejects every other SSH_ORIGINAL_COMMAND.
# Approved roots come from a SCRIPT-LOCAL config the operator installs (receiver.conf beside this script).
# A client-provided environment variable can NEVER redirect the config path. The release archive arrives
# on stdin (no SCP, no unrestricted shell), size-capped before it is fully accepted. No secrets printed.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

# SCRIPT-LOCAL configuration ONLY (operator-installed in Prompt 2). Never honor a client-supplied path.
CONF="$HERE/receiver.conf"
[[ -f "$CONF" ]] || { echo "milepost receiver is not configured" >&2; exit 3; }
# shellcheck disable=SC1090
source "$CONF"
# Export the approved roots so the exec'd remote_apply.sh inherits them (the conf may set them unexported).
export MP_PORTAL_ROOT MP_PUBLIC_HTML_ROOT MP_BACKUP_ROOT MP_STATE_FILE MP_BASE_URL
export MP_LOCK_FILE="${MP_LOCK_FILE:-}" MP_HTTP_CHECK="${MP_HTTP_CHECK:-}" MP_PHP="${MP_PHP:-php}"
export MP_ACCEPT_PATH="${MP_ACCEPT_PATH:-}" MP_MAX_ARCHIVE_BYTES="${MP_MAX_ARCHIVE_BYTES:-}"

# ALLOWLIST: exactly two commands, nothing else. SSH_ORIGINAL_COMMAND is attacker-influenceable, so it is
# matched EXACTLY against the two literals and is never expanded, split, or passed to a shell.
cmd="${SSH_ORIGINAL_COMMAND:-}"
case "$cmd" in
  milepost-audit)  MODE=audit ;;
  milepost-deploy) MODE=deploy ;;
  *) echo "rejected: this key permits only 'milepost-audit' and 'milepost-deploy'" >&2; exit 2 ;;
esac

# Read the release archive from stdin into a PRIVATE, permission-restricted temp dir (never a client name).
umask 077
TMPD="$(mktemp -d "${TMPDIR:-/tmp}/milepost-recv.XXXXXX")"
trap 'rm -rf "$TMPD" 2>/dev/null || true' EXIT INT TERM
ARCHIVE="$TMPD/release.tar.gz"

# Enforce the compressed size BEFORE fully accepting stdin: read at most limit+1 bytes, then reject empty
# or over-limit streams. (head stops reading once the cap is hit, so an oversized stream is not buffered.)
LIMIT="$(mp_archive_size_limit)"
head -c "$(( LIMIT + 1 ))" > "$ARCHIVE"
SZ="$(wc -c < "$ARCHIVE" | tr -d ' ')"
(( SZ > 0 ))      || { echo "rejected: empty archive stream" >&2; exit 4; }
(( SZ <= LIMIT )) || { echo "rejected: archive stream exceeds the $LIMIT-byte limit" >&2; exit 4; }

# Hand off to the audit/apply logic with the SERVER's approved roots. All release parameters (target SHA,
# expected-current SHA) live inside the archive metadata and are strictly validated there.
exec bash "$HERE/remote_apply.sh" "$MODE" "$ARCHIVE"
