#!/bin/bash
# Milepost macOS agent uninstaller. Removes the Milepost daemon/binary/state, the two launchd
# definitions installed by M1, and the bundled Westy Companion app, login item and local socket
# directory (0.6.0). It preserves RustDesk.app and unrelated preferences, but removes the
# narrowly managed relay fields plus password/salt that could recreate Milepost's unattended path.
# Unsupported/unsafe configuration aborts before Milepost ownership evidence is deleted.
# Logs under /Library/Logs/8WestIT are left in place unless --purge-logs is given.
#
#   sudo ./uninstall.sh [--purge-logs]
set -euo pipefail

LABEL="com.8westit.agent"
WATCHDOG_LABEL="com.8westit.agent-update-watchdog"
RUNTIME_PARENT="/Library/Application Support/8WestIT"
RUNTIME_DIR="$RUNTIME_PARENT/AgentRuntime"
BIN_DEST="/Library/Application Support/8WestIT/AgentRuntime/milepost-agent"
WATCHDOG_BIN_DEST="/Library/Application Support/8WestIT/AgentRuntime/milepost-agent-watchdog"
LEGACY_BIN_DEST="/usr/local/bin/milepost-agent"
SUPPORT_DIR="/Library/Application Support/8WestIT/Agent"
LOG_DIR="/Library/Logs/8WestIT"
PLIST_DEST="/Library/LaunchDaemons/${LABEL}.plist"
WATCHDOG_PLIST_DEST="/Library/LaunchDaemons/${WATCHDOG_LABEL}.plist"
UPDATE_DIR="/Library/Application Support/Milepost"
STATE_PATH="$SUPPORT_DIR/state.json"
RD_DAEMON_LABEL="com.carriez.RustDesk_service"
RD_AGENT_LABEL="com.carriez.RustDesk_server"
RD_DAEMON_PLIST="/Library/LaunchDaemons/${RD_DAEMON_LABEL}.plist"
RD_AGENT_PLIST="$RUNTIME_DIR/${RD_AGENT_LABEL}.plist"
RD_VENDOR_GLOBAL_AGENT="/Library/LaunchAgents/${RD_AGENT_LABEL}.plist"
COMPANION_LABEL="com.8westit.westy-companion"
COMPANION_APP="/Applications/Westy Companion.app"
COMPANION_PLIST="/Library/LaunchAgents/${COMPANION_LABEL}.plist"
WESTY_SOCKET_DIR="/var/run/com.8westit.agent"

if [ "$(id -u)" != "0" ]; then
  echo "This uninstaller must run as root (use sudo)." >&2
  exit 1
fi

PURGE_LOGS=0
[ "${1:-}" = "--purge-logs" ] && PURGE_LOGS=1

echo "==> Removing Milepost macOS agent"

# Validate the protected helper before any root execution. It supplies the bounded JSON ledger parser
# and, after job retirement, the no-follow/lossless access-field scrub.
for PROTECTED_PATH in \
  "/Library" \
  "/Library/Application Support" \
  "$RUNTIME_PARENT" \
  "$RUNTIME_DIR" \
  "$BIN_DEST"; do
  if [ -L "$PROTECTED_PATH" ]; then
    echo "Protected cleanup helper path is linked: $PROTECTED_PATH" >&2
    exit 1
  fi
  PROTECTED_META="$(/usr/bin/stat -f '%u:%Lp' "$PROTECTED_PATH" 2>/dev/null || true)"
  if [ "$PROTECTED_META" != "0:755" ]; then
    echo "Protected cleanup helper path has unsafe ownership/mode: $PROTECTED_PATH" >&2
    exit 1
  fi
done
if [ ! -f "$BIN_DEST" ]; then
  echo "Protected cleanup helper is not a regular file: $BIN_DEST" >&2
  exit 1
fi
if [ -L "$STATE_PATH" ] || [ ! -f "$STATE_PATH" ]; then
  echo "Managed-session state is missing, linked, or non-regular; safe uninstall cannot be proven." >&2
  exit 1
fi
STATE_META="$(/usr/bin/stat -f '%u:%Lp' "$STATE_PATH" 2>/dev/null || true)"
if [ "$STATE_META" != "0:600" ]; then
  echo "Managed-session state has unsafe ownership/mode; safe uninstall cannot be proven." >&2
  exit 1
fi
# Milepost 0.2.x never installed or owned the generic vendor LaunchAgent. Its presence can represent
# unshipped development residue or a user's independent RustDesk deployment, so do not delete or
# claim it. Safe teardown requires a technician to validate/remove it and reboot first.
if [ -e "$RD_VENDOR_GLOBAL_AGENT" ] || [ -L "$RD_VENDOR_GLOBAL_AGENT" ]; then
  echo "Unowned global RustDesk LaunchAgent conflicts with safe teardown." >&2
  echo "Validate/remove it manually, reboot, then rerun uninstall.sh." >&2
  exit 1
fi
CLEANUP_OK=1
verify_target_absent() {
  TARGET="$1"
  launchctl bootout "$TARGET" 2>/dev/null || true
  VERIFY_OUTPUT="$(launchctl print "$TARGET" 2>&1)" && {
    echo "Managed job remains loaded: $TARGET" >&2
    CLEANUP_OK=0
    return
  }
  case "$VERIFY_OUTPUT" in
    *"Could not find service"*|*"could not find service"*|*"No such process"*|*"no such process"*|*"not loaded"*) ;;
    *)
      echo "Could not verify managed job absence: $TARGET" >&2
      CLEANUP_OK=0
      ;;
  esac
}

# Stop the Milepost reconciler before retiring RustDesk jobs; otherwise a heartbeat tick could
# add/start another UID between the ownership snapshot and absence verification.
verify_target_absent "system/$WATCHDOG_LABEL"
verify_target_absent "system/$LABEL"
if [ "$CLEANUP_OK" -ne 1 ]; then
  echo "==> Uninstall incomplete: the Milepost reconciler could not be proven stopped." >&2
  echo "    State and the protected cleanup helper were preserved." >&2
  exit 1
fi

# Read the durable ownership ledger only after the sole writer has been stopped and proved absent.
if ! MANAGED_UIDS="$("$BIN_DEST" --internal-rustdesk-managed-uids)"; then
  echo "Managed-session state is malformed or exceeds its cleanup bound." >&2
  exit 1
fi

SEEN_UIDS=" "
SCRUB_UIDS=()
UID_COUNT=0
for MANAGED_UID in $MANAGED_UIDS; do
  case "$MANAGED_UID" in
    ''|0|*[!0-9]*) continue ;;
  esac
  case "$SEEN_UIDS" in
    *" $MANAGED_UID "*) continue ;;
  esac
  UID_COUNT=$((UID_COUNT + 1))
  if [ "$UID_COUNT" -gt 16 ]; then
    echo "Managed RustDesk UID ledger exceeds its uninstall bound." >&2
    CLEANUP_OK=0
    break
  fi
  SEEN_UIDS="$SEEN_UIDS$MANAGED_UID "
  SCRUB_UIDS+=("$MANAGED_UID")
  verify_target_absent "gui/$MANAGED_UID/$RD_AGENT_LABEL"
  verify_target_absent "user/$MANAGED_UID/$RD_AGENT_LABEL"
done
verify_target_absent "system/$RD_DAEMON_LABEL"

if [ "$CLEANUP_OK" -ne 1 ]; then
  echo "==> Uninstall incomplete: launchd ownership evidence and definitions were preserved." >&2
  echo "    Log out or reboot, then rerun uninstall.sh." >&2
  exit 1
fi

# The protected helper now performs bounded, no-follow, lossless cleanup only for UIDs in the
# durable Milepost ownership ledger and re-reads every file. The current console is never inferred
# to be cleanup-owned. Any ambiguity preserves definitions, state, and binary.
if ! "$BIN_DEST" --internal-rustdesk-scrub-access "${SCRUB_UIDS[@]}"; then
  echo "==> Uninstall incomplete: latent RustDesk access could not be safely removed." >&2
  echo "    Milepost definitions, state, and cleanup helper were preserved." >&2
  exit 1
fi

# Westy Companion: stop it in every login session, then remove only this product's own app bundle.
CONSOLE_UID="$(/usr/bin/stat -f '%u' /dev/console 2>/dev/null || true)"
case "$CONSOLE_UID" in
  ''|*[!0-9]*) ;;
  *) launchctl bootout "gui/$CONSOLE_UID/$COMPANION_LABEL" 2>/dev/null || true ;;
esac
/usr/bin/pkill -x WestyCompanion 2>/dev/null || true
rm -f "$COMPANION_PLIST"
if [ -d "$COMPANION_APP" ] && [ ! -L "$COMPANION_APP" ] \
  && [ "$(/usr/bin/plutil -extract CFBundleIdentifier raw "$COMPANION_APP/Contents/Info.plist" 2>/dev/null)" = "$COMPANION_LABEL" ]; then
  rm -rf "$COMPANION_APP"
fi
rm -rf "$WESTY_SOCKET_DIR"

rm -f "$RD_AGENT_PLIST"
rm -f "$RD_DAEMON_PLIST"
rm -f "$PLIST_DEST"
rm -f "$WATCHDOG_PLIST_DEST"
rm -f "$BIN_DEST"
rm -f "$WATCHDOG_BIN_DEST"
rm -f "$LEGACY_BIN_DEST"
rmdir "$RUNTIME_DIR" 2>/dev/null || true
rm -rf "$SUPPORT_DIR"
rm -rf "$UPDATE_DIR"
if [ "$PURGE_LOGS" = "1" ]; then
  rm -rf "$LOG_DIR"
fi
echo "==> Removed Milepost, Westy Companion, and Milepost's RustDesk launchd jobs/access fields."
echo "    RustDesk.app and unrelated RustDesk preferences were preserved."
echo "    The device row remains on the portal; archive it there if desired."
