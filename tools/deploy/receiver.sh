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

# ALLOWLIST: exactly the fixed Milepost protocol commands below, nothing else. SSH_ORIGINAL_COMMAND is attacker-
# influenceable, so it is matched EXACTLY against the literals and is never expanded, split, or passed to a
# shell. The three deploy commands (audit/adopt/deploy) run remote_apply.sh; the two migration commands run
# remote_migrate.sh (the single pinned, checksum-verified Phase 4A.4 migration — never arbitrary SQL). The
# migration recovery is ONE-SHOT and incident-bound to failed run 29515119556. The five feed-config
# commands are likewise fixed to repair 20260830, take no caller values, and dispatch only the separately
# installed root-owned controller. They never execute payload bytes from stdin. `milepost-adopt` is the
# first-EC2 bootstrap: it is read-only w.r.t. the deployable tree + config and writes only the external
# state file. The incident recovery takes no arguments, runs no SQL, and every incident parameter is
# compiled into its script.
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

# The one-shot config controller is operator-installed outside the deployable portal tree and accepts only
# the fixed mode selected above. It consumes no archive and no client-controlled argument. The root-owned
# launcher clears its environment and independently re-proves every production path before any protected
# read or write. Keep the absolute path literal so the sudoers rules can bind each exact argv.
if [[ "$RUNNER" == "feed_config" ]]; then
  readonly FEED_CONFIG_LAUNCHER='/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh'
  rc=0
  /usr/bin/sudo -n "$FEED_CONFIG_LAUNCHER" "$MODE" </dev/null || rc=$?
  exit "$rc"
fi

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
