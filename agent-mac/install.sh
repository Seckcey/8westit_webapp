#!/bin/bash
# Milepost macOS agent 0.6.0 source-tree installer.
#
# Usage (as root):
#   sudo ./install.sh --portal https://support.8westit.com --key-stdin [--bin ./dist/milepost-agent]
#   sudo ./install.sh --portal https://support.8westit.com --key-file /var/root/milepost-enrollment.key
#
# It installs the binary, writes root-only config, runs one bounded heartbeat-first verification, then
# loads the recovery LaunchDaemon. Idempotent: re-running updates binary/config and reloads the daemon.
set -euo pipefail
PATH='/usr/bin:/bin:/usr/sbin:/sbin'; export PATH

LABEL="com.8westit.agent"
WATCHDOG_LABEL="com.8westit.agent-update-watchdog"
RUNTIME_PARENT="/Library/Application Support/8WestIT"
RUNTIME_DIR="$RUNTIME_PARENT/AgentRuntime"
BIN_DEST="/Library/Application Support/8WestIT/AgentRuntime/milepost-agent"
WATCHDOG_BIN="/Library/Application Support/8WestIT/AgentRuntime/milepost-agent-watchdog"
LEGACY_BIN_DEST="/usr/local/bin/milepost-agent"
SUPPORT_DIR="/Library/Application Support/8WestIT/Agent"
LOG_DIR="/Library/Logs/8WestIT"
PLIST_DEST="/Library/LaunchDaemons/${LABEL}.plist"
WATCHDOG_PLIST_DEST="/Library/LaunchDaemons/${WATCHDOG_LABEL}.plist"
UPDATE_ROOT="/Library/Application Support/Milepost/updates"
HERE="$(cd "$(dirname "$0")" && pwd)"

PORTAL=""
KEY=""
KEY_FILE=""
KEY_STDIN=0
BIN_SRC=""

while [ $# -gt 0 ]; do
  case "$1" in
    --portal) PORTAL="${2:-}"; shift 2 ;;
    --key-file) KEY_FILE="${2:-}"; shift 2 ;;
    --key-stdin) KEY_STDIN=1; shift ;;
    --bin)    BIN_SRC="${2:-}"; shift 2 ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
done

if [ "$(id -u)" != "0" ]; then
  echo "This installer must run as root (use sudo)." >&2
  exit 1
fi
if [ -z "$PORTAL" ] || { [ -z "$KEY_FILE" ] && [ "$KEY_STDIN" -ne 1 ]; }; then
  echo "Usage: sudo ./install.sh --portal https://<host> (--key-stdin | --key-file /absolute/root-only/path) [--bin <path>]" >&2
	exit 2
fi
if [ -n "$KEY_FILE" ] && [ "$KEY_STDIN" -eq 1 ]; then
  echo "Choose exactly one enrollment-key input." >&2
  exit 2
fi
case "$PORTAL" in
  https://*) ;;
  *) echo "--portal must be an https:// URL" >&2; exit 2 ;;
esac

if [ -n "$KEY_FILE" ]; then
  case "$KEY_FILE" in
    /*) ;;
    *) echo "--key-file must be an absolute path." >&2; exit 2 ;;
  esac
  if [ -L "$KEY_FILE" ] || [ ! -f "$KEY_FILE" ]; then
    echo "--key-file must be a non-linked regular file." >&2
    exit 2
  fi
  KEY_META="$(/usr/bin/stat -f '%d:%i:%u:%Lp:%z' "$KEY_FILE")"
  IFS=: read -r KEY_DEVICE KEY_INODE KEY_UID KEY_MODE KEY_SIZE <<< "$KEY_META"
  case "$KEY_DEVICE:$KEY_INODE" in
    *[!0-9:]*|:*|*:)
      echo "--key-file has invalid filesystem identity metadata." >&2
      exit 2
      ;;
  esac
  if [ "$KEY_UID" != "0" ] || [ "$KEY_MODE" != "600" ]; then
    echo "--key-file must be owned by root with mode 0600." >&2
    exit 2
  fi
  case "$KEY_SIZE" in
    64|65) ;;
    *) echo "--key-file has an invalid bounded size." >&2; exit 2 ;;
  esac

  # Open once, then compare the descriptor's identity and metadata with the no-link path check.
  # This closes the check/open replacement window without ever placing the key in argv.
  exec 3<"$KEY_FILE"
  OPEN_META="$(/usr/bin/stat -L -f '%d:%i:%u:%Lp:%z' /dev/fd/3)"
  if [ "$OPEN_META" != "$KEY_META" ]; then
    exec 3<&-
    echo "--key-file changed while it was being opened." >&2
    exit 2
  fi
  KEY="$(/usr/bin/head -c 65 <&3)"
  exec 3<&-
else
  if [ -t 0 ]; then
    printf 'Enrollment key (input hidden): ' >&2
    IFS= read -r -s -n 65 KEY || true
    printf '\n' >&2
  else
    IFS= read -r -n 65 KEY || true
  fi
fi
if ! printf '%s' "$KEY" | grep -Eq '^[a-fA-F0-9]{64}$'; then
  echo "Enrollment key must be exactly 64 hexadecimal characters." >&2; exit 2
fi

# Locate the binary: explicit --bin, else ./dist/milepost-agent, else a sibling milepost-agent.
if [ -z "$BIN_SRC" ]; then
  if [ -x "$HERE/dist/milepost-agent" ]; then BIN_SRC="$HERE/dist/milepost-agent"
  elif [ -x "$HERE/milepost-agent" ]; then BIN_SRC="$HERE/milepost-agent"
  fi
fi
if [ -z "$BIN_SRC" ] || [ ! -f "$BIN_SRC" ]; then
  echo "Agent binary not found. Build it first (see build.sh) or pass --bin <path>." >&2
  exit 1
fi
if [ "$("$BIN_SRC" -version)" != "milepost-agent (macOS) 0.6.0" ]; then
  echo "Agent binary is not the reviewed macOS 0.6.0 build." >&2
  exit 1
fi

# Match the hosted installer: a hidden, non-login account is the only identity allowed to run
# arbitrary command jobs. Existing records are reused after their numeric binding is validated.
if ! /usr/bin/dscl . -read /Groups/_milepostjobs >/dev/null 2>&1; then
  JOB_ID=499
  while [ "$JOB_ID" -ge 401 ]; do
    if ! /usr/bin/dscl . -search /Users UniqueID "$JOB_ID" 2>/dev/null | /usr/bin/grep -q . \
       && ! /usr/bin/dscl . -search /Groups PrimaryGroupID "$JOB_ID" 2>/dev/null | /usr/bin/grep -q .; then break; fi
    JOB_ID=$((JOB_ID - 1))
  done
  [ "$JOB_ID" -ge 401 ] || { echo "No safe local ID is available for _milepostjobs." >&2; exit 1; }
  /usr/bin/dscl . -create /Groups/_milepostjobs
  /usr/bin/dscl . -create /Groups/_milepostjobs PrimaryGroupID "$JOB_ID"
fi
JOB_GID="$(/usr/bin/dscl . -read /Groups/_milepostjobs PrimaryGroupID | /usr/bin/awk '{print $2}')"
if ! /usr/bin/dscl . -read /Users/_milepostjobs >/dev/null 2>&1; then
  /usr/bin/dscl . -create /Users/_milepostjobs
  /usr/bin/dscl . -create /Users/_milepostjobs UniqueID "$JOB_GID"
  /usr/bin/dscl . -create /Users/_milepostjobs PrimaryGroupID "$JOB_GID"
  /usr/bin/dscl . -create /Users/_milepostjobs UserShell /usr/bin/false
  /usr/bin/dscl . -create /Users/_milepostjobs NFSHomeDirectory /var/empty
  /usr/bin/dscl . -create /Users/_milepostjobs IsHidden 1
  /usr/bin/dscl . -create /Users/_milepostjobs Password '*'
fi

echo "==> Installing Milepost macOS agent"
for PROTECTED_PATH in "$RUNTIME_PARENT" "$RUNTIME_DIR" "$BIN_DEST" "$WATCHDOG_BIN" "$SUPPORT_DIR" "$PLIST_DEST" "$WATCHDOG_PLIST_DEST" "$UPDATE_ROOT"; do
  [ ! -L "$PROTECTED_PATH" ] || { echo "Protected runtime path is linked: $PROTECTED_PATH" >&2; exit 1; }
done
install -d -o root -g wheel -m 0755 "$RUNTIME_PARENT"
install -d -o root -g wheel -m 0755 "$RUNTIME_DIR"
install -d -o root -g wheel -m 0700 "$SUPPORT_DIR"
install -d -o root -g wheel -m 0755 "$LOG_DIR"
install -d -o root -g wheel -m 0700 "$UPDATE_ROOT" "$UPDATE_ROOT/backups"
[ ! -L /var/tmp/milepost-jobs ] || { echo "Protected job workspace path is linked." >&2; exit 1; }
install -d -o root -g wheel -m 0711 /var/tmp/milepost-jobs

install -o root -g wheel -m 0755 "$BIN_SRC" "$BIN_DEST"
install -o root -g wheel -m 0755 "$BIN_SRC" "$WATCHDOG_BIN"

# The daemon and its dropped-user helper both execute this path. Every Milepost-owned component is
# root-owned, non-writable, and user-traversable; the separate secret directory remains 0700.
for PROTECTED_PATH in "/Library" "/Library/Application Support" "$RUNTIME_PARENT" "$RUNTIME_DIR" "$BIN_DEST" "$WATCHDOG_BIN"; do
  if [ -L "$PROTECTED_PATH" ]; then
    echo "Protected runtime path is linked: $PROTECTED_PATH" >&2
    exit 1
  fi
  PROTECTED_META="$(/usr/bin/stat -f '%u:%Lp' "$PROTECTED_PATH")"
  if [ "$PROTECTED_META" != "0:755" ]; then
    echo "Protected runtime path has unsafe ownership/mode: $PROTECTED_PATH" >&2
    exit 1
  fi
done

# Existing config/state carry the live enrollment. An upgrade preserves both exactly; only a fresh
# install consumes the supplied key into a new root-only config.
STATE_SHA=""
[ ! -f "$SUPPORT_DIR/state.json" ] || STATE_SHA="$(/usr/bin/shasum -a 256 "$SUPPORT_DIR/state.json" | /usr/bin/awk '{print $1}')"
if [ ! -f "$SUPPORT_DIR/config.json" ]; then
  umask 077
  cat > "$SUPPORT_DIR/config.json" <<JSON
{
  "portal_url": "$PORTAL",
  "enrollment_key": "$KEY"
}
JSON
  chmod 600 "$SUPPORT_DIR/config.json"
fi
if [ ! -f "$SUPPORT_DIR/operations-policy.json" ]; then
  printf '%s\n' '{"schema":"milepost.macos_operations_policy.v1","service_labels":[],"allow_reboot":true}' > "$SUPPORT_DIR/operations-policy.json"
  chmod 600 "$SUPPORT_DIR/operations-policy.json"
fi
unset KEY

install -m 0644 "$HERE/com.8westit.agent.plist" "$PLIST_DEST"
install -m 0644 "$HERE/com.8westit.agent-update-watchdog.plist" "$WATCHDOG_PLIST_DEST"

# (Re)load the daemon. bootout is best-effort (fails harmlessly if not loaded).
launchctl bootout system "$PLIST_DEST" 2>/dev/null || true
launchctl bootout system "$WATCHDOG_PLIST_DEST" 2>/dev/null || true

# Run one bounded, heartbeat-first verification before the daemon starts. This persists a single
# identity and avoids racing two enrollments. Failure remains visible below while the installed
# resident daemon provides the retry path.
INITIAL_VERIFICATION_OK=1
if [ -z "$STATE_SHA" ] && ! "$BIN_DEST" -once; then
  INITIAL_VERIFICATION_OK=0
  echo "==> Agent installed; initial enrollment/Remote In verification is incomplete." >&2
  echo "    The resident daemon will retry. Review $LOG_DIR/agent.log and Milepost readiness." >&2
fi
if [ -n "$STATE_SHA" ] && [ "$(/usr/bin/shasum -a 256 "$SUPPORT_DIR/state.json" | /usr/bin/awk '{print $1}')" != "$STATE_SHA" ]; then
  echo "Existing agent identity changed during upgrade; refusing to start the replacement." >&2
  exit 1
fi

launchctl bootstrap system "$PLIST_DEST"
launchctl enable "system/${LABEL}" 2>/dev/null || true
launchctl bootstrap system "$WATCHDOG_PLIST_DEST"
launchctl enable "system/${WATCHDOG_LABEL}" 2>/dev/null || true
# The protected daemon is now loaded successfully; only now remove the retired admin-writable path.
rm -f "$LEGACY_BIN_DEST"

if [ "$INITIAL_VERIFICATION_OK" -eq 1 ]; then
  echo "==> Installed and initial agent verification completed."
else
  echo "==> Installed with verification pending; the resident daemon will retry."
fi
echo "    Logs: $LOG_DIR/agent.log"
echo "    Daemon status:  sudo launchctl print system/${LABEL}"
