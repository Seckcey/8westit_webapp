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
# R2 cold-window values belong only to the root carrier's own environment. The deploy account can never set them.
MP_COLD_VARS=(
  MP_COLD_CURRENT_CONTRACT MP_COLD_TARGET_CONTRACT MP_COLD_CODE_OWNER MP_COLD_CODE_GROUP
  MP_COLD_LOCK_TOKEN MP_COLD_PILOT_TOKEN MP_COLD_TARGET_SHA MP_COLD_EXPECTED_CURRENT MP_COLD_TEST_ROOT
  COLD_WINDOW_SLOT COLD_WINDOW_OPERATION
)
for _v in "${MP_CONFIG_VARS[@]}"; do unset "$_v" 2>/dev/null || true; done
for _v in "${MP_COLD_VARS[@]}"; do unset "$_v" 2>/dev/null || true; done

# R2 cold branch: the one fixed root entry, an exact literal that is root-installed and sudo-pinned. It runs
# BEFORE lib.sh or the deploy-owned receiver.conf is read and before any receiver temp directory, cleanup trap or
# stdin read: the release archive on stdin goes unread to the carrier, which binds it to the root permit
# (caller, digest, size, revision), stages it under its own custody and reports the terminal receipt. Nothing in
# receiver.conf or the SSH environment can name another program, selector or argument.
readonly MP_COLD_ENTRY="/usr/local/libexec/8west/cold-window"
case "${SSH_ORIGINAL_COMMAND:-}" in
  milepost-cold-deploy) exec /usr/bin/sudo -n "$MP_COLD_ENTRY" enter milepost ;;
  milepost-cold-status) exec /usr/bin/sudo -n "$MP_COLD_ENTRY" status milepost ;;
esac

# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

# SCRIPT-LOCAL configuration ONLY (operator-installed in Prompt 2). Never honor a client-supplied path.
CONF="$HERE/receiver.conf"
[[ -f "$CONF" ]] || { echo "milepost receiver is not configured" >&2; exit 3; }
# shellcheck disable=SC1090
source "$CONF"

# Re-prohibit the test-only acceptance override even if the conf tried to set it: production acceptance is
# the built-in HTTPS probe only. A deploy-owned conf is never root authority, so every cold name is cleared again.
unset MP_TEST_HTTP_CHECK MP_HTTP_CHECK 2>/dev/null || true
for _v in "${MP_COLD_VARS[@]}"; do unset "$_v" 2>/dev/null || true; done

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

# ALLOWLIST: exactly the six Milepost protocol commands, nothing else. SSH_ORIGINAL_COMMAND is attacker-
# influenceable, so it is matched EXACTLY against the literals and is never expanded, split, or passed to a
# shell. The three deploy commands (audit/adopt/deploy) run remote_apply.sh; the two migration commands run
# remote_migrate.sh (the single pinned, checksum-verified Phase 4A.4 migration — never arbitrary SQL). The
# last is a ONE-SHOT, INCIDENT-BOUND recovery for failed run 29515119556 — it takes no arguments, runs no
# SQL, and every parameter of the incident is compiled into its script. `milepost-adopt` is the first-EC2
# bootstrap: it is read-only w.r.t. the deployable tree + config and writes only the external state file.
cmd="${SSH_ORIGINAL_COMMAND:-}"
case "$cmd" in
  milepost-audit)         RUNNER=apply;   MODE=audit ;;
  milepost-adopt)         RUNNER=apply;   MODE=adopt ;;
  milepost-deploy)        RUNNER=apply;   MODE=deploy ;;
  milepost-migrate-audit) RUNNER=migrate; MODE=audit ;;
  milepost-migrate)       RUNNER=migrate; MODE=apply ;;
  milepost-migrate-recover-29515119556) RUNNER=recover; MODE=recover ;;
  *) echo "rejected: this key permits only 'milepost-audit', 'milepost-adopt', 'milepost-deploy', 'milepost-migrate-audit', 'milepost-migrate', 'milepost-migrate-recover-29515119556', 'milepost-cold-deploy' and 'milepost-cold-status'" >&2; exit 2 ;;
esac

# The ordinary (hot, mod_php) path never mutates a host that has a dedicated Milepost FPM runtime or an
# unfinished cold-window operation: such a host is changed only inside the cold carrier's custody.
if [[ "$MODE" == deploy || "$MODE" == adopt || "$RUNNER" == migrate || "$RUNNER" == recover ]]; then
  for _p in /etc/systemd/system/8west-php-milepost.service /etc/8west/php/milepost.conf /run/8west-php-milepost \
            /var/lib/8west-cold-window/milepost.active /var/lib/8west-cold-window/suite.active; do
    if [[ -e "$_p" || -L "$_p" ]]; then
      echo "rejected: $_p exists; this host is deployed only through 'milepost-cold-deploy'" >&2
      exit 2
    fi
  done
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
