#!/bin/bash
# Milepost macOS agent uninstaller. Removes the daemon, binary, and config/state.
# Logs under /Library/Logs/8WestIT are left in place unless --purge-logs is given.
#
#   sudo ./uninstall.sh [--purge-logs]
set -euo pipefail

LABEL="com.8westit.agent"
BIN_DEST="/usr/local/bin/milepost-agent"
SUPPORT_DIR="/Library/Application Support/8WestIT/Agent"
LOG_DIR="/Library/Logs/8WestIT"
PLIST_DEST="/Library/LaunchDaemons/${LABEL}.plist"

if [ "$(id -u)" != "0" ]; then
  echo "This uninstaller must run as root (use sudo)." >&2
  exit 1
fi

PURGE_LOGS=0
[ "${1:-}" = "--purge-logs" ] && PURGE_LOGS=1

echo "==> Removing Milepost macOS agent"
launchctl bootout system "$PLIST_DEST" 2>/dev/null || true
rm -f "$PLIST_DEST"
rm -f "$BIN_DEST"
rm -rf "$SUPPORT_DIR"
if [ "$PURGE_LOGS" = "1" ]; then
  rm -rf "$LOG_DIR"
fi
echo "==> Removed. (The device row remains on the portal; archive it there if desired.)"
