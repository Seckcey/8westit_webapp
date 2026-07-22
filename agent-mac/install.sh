#!/bin/bash
# Milepost macOS agent installer (Slice 7.1 — presence + inventory).
#
# Usage (as root):
#   sudo ./install.sh --portal https://support.8westit.com --key <64-hex-enrollment-key> [--bin ./dist/milepost-agent]
#
# It installs the binary, writes a root-only config, installs + loads the LaunchDaemon, and the daemon
# enrolls on first run. Idempotent: re-running updates the binary/config and reloads the daemon.
set -euo pipefail

LABEL="com.8westit.agent"
BIN_DEST="/usr/local/bin/milepost-agent"
SUPPORT_DIR="/Library/Application Support/8WestIT/Agent"
LOG_DIR="/Library/Logs/8WestIT"
PLIST_DEST="/Library/LaunchDaemons/${LABEL}.plist"
HERE="$(cd "$(dirname "$0")" && pwd)"

PORTAL=""
KEY=""
BIN_SRC=""

while [ $# -gt 0 ]; do
  case "$1" in
    --portal) PORTAL="${2:-}"; shift 2 ;;
    --key)    KEY="${2:-}"; shift 2 ;;
    --bin)    BIN_SRC="${2:-}"; shift 2 ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
done

if [ "$(id -u)" != "0" ]; then
  echo "This installer must run as root (use sudo)." >&2
  exit 1
fi
if [ -z "$PORTAL" ] || [ -z "$KEY" ]; then
  echo "Usage: sudo ./install.sh --portal https://<host> --key <64-hex> [--bin <path>]" >&2
  exit 2
fi
case "$PORTAL" in
  https://*) ;;
  *) echo "--portal must be an https:// URL" >&2; exit 2 ;;
esac
if ! printf '%s' "$KEY" | grep -Eq '^[a-fA-F0-9]{64}$'; then
  echo "--key must be a 64-character hex enrollment key" >&2; exit 2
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

echo "==> Installing Milepost macOS agent"
install -d -m 0755 "$(dirname "$BIN_DEST")"
install -d -m 0700 "$SUPPORT_DIR"
install -d -m 0755 "$LOG_DIR"

install -m 0755 "$BIN_SRC" "$BIN_DEST"

# Root-only config carrying the portal URL + enrollment key (used to (re)enroll if the token is lost).
umask 077
cat > "$SUPPORT_DIR/config.json" <<JSON
{
  "portal_url": "$PORTAL",
  "enrollment_key": "$KEY"
}
JSON
chmod 600 "$SUPPORT_DIR/config.json"

install -m 0644 "$HERE/com.8westit.agent.plist" "$PLIST_DEST"

# (Re)load the daemon. bootout is best-effort (fails harmlessly if not loaded).
launchctl bootout system "$PLIST_DEST" 2>/dev/null || true

# Enroll BEFORE starting the daemon: -once persists the agent identity (UUID + token) so the daemon
# reuses it. Starting the daemon first races a fresh identity against any manual -once run and
# double-enrolls the machine (duplicate dashboard row). Failure is fine — the daemon will retry.
"$BIN_DEST" -once || true

launchctl bootstrap system "$PLIST_DEST"
launchctl enable "system/${LABEL}" 2>/dev/null || true

echo "==> Installed. The agent will enroll and appear on the Milepost dashboard within ~1 minute."
echo "    Logs: $LOG_DIR/agent.log"
echo "    Verify now:  sudo $BIN_DEST -once"
