#!/usr/bin/env bash
# Milepost deploy — RESTRICTED SSH RECEIVER (Phase 1E; EC2-retargeted in Phase 1E.2). This is the forced
# command referenced by the deployment key's authorized_keys entry on the EC2 production host:
#
#   command="/srv/8west/apps/milepost/deploy/receiver.sh",no-pty,no-agent-forwarding,no-port-forwarding,
#   no-X11-forwarding,no-user-rc ssh-ed25519 AAAA... milepost-deploy
#
# It accepts ONLY the narrow Milepost deployment protocol and rejects every other SSH_ORIGINAL_COMMAND.
# Approved roots come from a SCRIPT-LOCAL config the operator installs (receiver.conf beside this script).
# A client-provided environment variable can NEVER redirect the config path. The release archive arrives
# on stdin (no SCP, no unrestricted shell), size-capped before it is fully accepted. No secrets printed.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Select the forced-command literal before loading the normal deploy library or receiver configuration.
# The five incident-bound feed-config operations must remain usable for finalize/recover/rollback even if
# an unrelated later portal deploy changes or removes those normal deployment dependencies.
cmd="${SSH_ORIGINAL_COMMAND:-}"
case "$cmd" in
  milepost-audit)         RUNNER=apply;   MODE=audit ;;
  milepost-adopt)         RUNNER=apply;   MODE=adopt ;;
  milepost-deploy)        RUNNER=apply;   MODE=deploy ;;
  milepost-migrate-audit) RUNNER=migrate; MODE=audit ;;
  milepost-migrate)       RUNNER=migrate; MODE=apply ;;
  milepost-migrate-recover-29515119556) RUNNER=recover; MODE=recover ;;
  milepost-feed-config-plan-20260830)     RUNNER=feed_config; MODE=plan ;;
  milepost-feed-config-apply-20260830)    RUNNER=feed_config; MODE=apply ;;
  milepost-feed-config-finalize-20260830) RUNNER=feed_config; MODE=finalize ;;
  milepost-feed-config-recover-20260830)  RUNNER=feed_config; MODE=recover ;;
  milepost-feed-config-rollback-20260830) RUNNER=feed_config; MODE=rollback ;;
  *) echo "rejected: SSH command is not in the fixed Milepost receiver allowlist" >&2; exit 2 ;;
esac
readonly RUNNER MODE

# The incident controller is installed outside the deployable portal tree. Its branch deliberately comes
# before lib.sh and receiver.conf: terminal recovery depends only on this fixed launcher, Python, and sudo.
# Stdin is exactly the bounded immutable-tool/readiness frame and never contains configuration bytes.
if [[ "$RUNNER" == "feed_config" ]]; then
  readonly FEED_CONFIG_LAUNCHER='/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh'
  expected_tool_sha=''
  expected_readiness_sha256=''
  revision_frame=''
  if ! revision_frame="$(/usr/bin/python3 -I -c '
import re,sys
raw=sys.stdin.buffer.read(107)
match=re.fullmatch(b"([0-9a-f]{40})\\n([0-9a-f]{64})\\n",raw)
if match is None:
    raise SystemExit(1)
sys.stdout.write(match.group(1).decode("ascii")+"|"+match.group(2).decode("ascii"))
')"; then
    echo 'rejected: exact tool and readiness revision frame required' >&2
    exit 2
  fi
  IFS='|' read -r expected_tool_sha expected_readiness_sha256 <<<"$revision_frame"
  [[ "$expected_tool_sha" =~ ^[0-9a-f]{40}$ \
    && "$expected_readiness_sha256" =~ ^[0-9a-f]{64}$ ]] \
    || { echo 'rejected: parsed revision frame is invalid' >&2; exit 2; }
  rc=0
  printf '%s\n%s\n' "$expected_tool_sha" "$expected_readiness_sha256" \
    | /usr/bin/sudo -n "$FEED_CONFIG_LAUNCHER" "$MODE" || rc=$?
  unset expected_tool_sha expected_readiness_sha256 revision_frame
  exit "$rc"
fi

# C21: the SCRIPT-LOCAL receiver.conf is the SOLE source for every deployment value (roots + optional
# caps). Before sourcing it, CLEAR every deployment configuration variable that could have been inherited
# from the SSH environment (SetEnv/AcceptEnv) or the account profile, so a hostile inherited value can
# never leak through. MP_TEST_HTTP_CHECK / MP_HTTP_CHECK (the test-only acceptance override) are always
# prohibited in the production receiver.
MP_CONFIG_VARS=(
  MP_PORTAL_ROOT MP_DOCROOT MP_BACKUP_ROOT MP_STATE_FILE MP_BASE_URL
  MP_LOCK_FILE MP_PHP MP_ACCEPT_PATH MP_MYSQLDUMP MP_RELOAD_CMD
  MP_MAX_ARCHIVE_BYTES MP_MAX_UNCOMPRESSED_BYTES MP_MAX_ARCHIVE_MEMBERS
  MP_MAX_FILE_BYTES MP_MAX_TOTAL_BYTES MP_MAX_MANIFEST_BYTES
  MP_ARCHIVE_HARD_CEILING MP_TEST_HTTP_CHECK MP_HTTP_CHECK
)
for _v in "${MP_CONFIG_VARS[@]}"; do unset "$_v" 2>/dev/null || true; done

# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

# SCRIPT-LOCAL configuration ONLY (operator-installed in Prompt 2). Never honor a client-supplied path.
CONF="$HERE/receiver.conf"
[[ -f "$CONF" ]] || { echo "milepost receiver is not configured" >&2; exit 3; }
# shellcheck disable=SC1090
source "$CONF"

# Re-prohibit the test-only acceptance override even if the conf tried to set it: production acceptance is
# the built-in HTTPS probe only.
unset MP_TEST_HTTP_CHECK MP_HTTP_CHECK 2>/dev/null || true

# Explicitly EXPORT the approved values so remote_apply.sh inherits them. The five roots are required; the
# optional caps + MP_LOCK_FILE/MP_PHP/MP_ACCEPT_PATH are exported only when the conf set them (an omitted
# value falls back to the documented default inside remote_apply / lib.sh — the hard ceilings still apply).
export MP_PORTAL_ROOT MP_DOCROOT MP_BACKUP_ROOT MP_STATE_FILE MP_BASE_URL
for _v in MP_LOCK_FILE MP_PHP MP_ACCEPT_PATH MP_MYSQLDUMP MP_RELOAD_CMD \
          MP_MAX_ARCHIVE_BYTES MP_MAX_UNCOMPRESSED_BYTES MP_MAX_ARCHIVE_MEMBERS \
          MP_MAX_FILE_BYTES MP_MAX_TOTAL_BYTES MP_MAX_MANIFEST_BYTES; do
  if [[ -n "${!_v:-}" ]]; then
    export "${_v:?approved receiver configuration variable name required}"
  fi
done

# Read the release archive from stdin into a PRIVATE, permission-restricted temp dir (never a client name).
# The EXIT trap removes ALL of it. We must NOT `exec` away — that would replace the process and skip this
# cleanup — so remote_apply.sh runs as a CHILD and its exact exit status is preserved and re-raised.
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

# Restore a normal umask before remote_apply. The private temp dir is already 0700 (mktemp) and the
# archive 0600, so nothing sensitive is loosened; remote_apply sets its own umask 077 inside the
# extraction subshell and applies exact file modes explicitly. (A lingering restrictive umask would also
# skew mode inspection on filesystems that derive a file's reported mode from the current umask.)
umask 022

# Hand off to the audit/apply logic with the SERVER's approved roots. All release parameters (target SHA,
# expected-current SHA) live inside the archive metadata and are strictly validated there. Run as a CHILD
# (not exec) so the EXIT trap above removes the private temp dir + archive on every path.
case "$RUNNER" in
  apply)   RUNNER_SCRIPT="remote_apply.sh" ;;
  migrate) RUNNER_SCRIPT="remote_migrate.sh" ;;
  recover) RUNNER_SCRIPT="recover_phase4a4_failed_verification_29515119556.sh" ;;
  *)       echo "rejected: internal dispatch error" >&2; exit 2 ;;
esac
rc=0
if [[ "$RUNNER" == "recover" ]]; then
  # The incident-bound recovery takes ONLY the archive: it has no modes, and every incident parameter is
  # compiled into it. Passing $MODE would imply a choice that deliberately does not exist.
  bash "$HERE/$RUNNER_SCRIPT" "$ARCHIVE" || rc=$?
else
  bash "$HERE/$RUNNER_SCRIPT" "$MODE" "$ARCHIVE" || rc=$?
fi
exit "$rc"
