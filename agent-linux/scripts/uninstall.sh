#!/bin/sh
set -eu
set +x

SERVICE=milepost-agent
BINARY=/usr/lib/milepost-agent/milepost-agent
BINARY_DIR=/usr/lib/milepost-agent
UNIT=/etc/systemd/system/milepost-agent.service
CONFIG=/etc/milepost-agent/config.json
CONFIG_DIR=/etc/milepost-agent
STATE=/var/lib/milepost-agent/state.json
UPGRADE_MARKER=/var/lib/dpkg/milepost-agent.restart-after-upgrade
STATE_DIR=/var/lib/milepost-agent
LOCK=/run/milepost-agent/agent.lock
RUNTIME_DIR=/run/milepost-agent
PURGE=0

if [ "${1:-}" = "--purge-data" ] && [ "$#" -eq 1 ]; then
  PURGE=1
elif [ "$#" -ne 0 ]; then
  echo "usage: sudo $0 [--purge-data]" >&2
  exit 2
fi

[ "$(id -u)" -eq 0 ] || { echo "uninstaller must run as root" >&2; exit 1; }
if command -v dpkg-query >/dev/null 2>&1 \
  && dpkg-query -W -f='${binary:Package}\n' milepost-agent >/dev/null 2>&1; then
  echo "the milepost-agent Debian package owns this installation; use apt/dpkg remove or purge" >&2
  exit 1
fi
for REQUIRED_COMMAND in systemctl stat find; do
  command -v "$REQUIRED_COMMAND" >/dev/null 2>&1 || { echo "$REQUIRED_COMMAND is required" >&2; exit 1; }
done
for SAFE_DIR in "$BINARY_DIR" "$CONFIG_DIR" "$STATE_DIR" "$RUNTIME_DIR"; do
  [ ! -L "$SAFE_DIR" ] || { echo "unsafe managed directory: $SAFE_DIR" >&2; exit 1; }
done

systemctl disable --now "$SERVICE.service" >/dev/null 2>&1 || true
if systemctl is-active --quiet "$SERVICE.service"; then
  echo "service is still active; refusing to remove its executable" >&2
  exit 1
fi

CONFIG_GID=
if [ -d "$CONFIG_DIR" ]; then
  CONFIG_DIR_STAT=$(stat -c '%u %g %a' -- "$CONFIG_DIR")
  IFS=' ' read -r CONFIG_DIR_UID CONFIG_GID CONFIG_DIR_MODE <<EOF
$CONFIG_DIR_STAT
EOF
  [ "$CONFIG_DIR_UID" = 0 ] && [ "$CONFIG_GID" -gt 0 ] && [ "$CONFIG_DIR_MODE" = 750 ] \
    || { echo "unsafe config directory ownership or mode" >&2; exit 1; }
  UNSAFE_CONFIG_TEMP=$(find "$CONFIG_DIR" -mindepth 1 -maxdepth 1 -name '.config.*' \
    ! \( -type f -links 1 -uid 0 \( \( -gid 0 -perm 0600 \) -o \( -gid "$CONFIG_GID" -perm 0640 \) \) \) \
    -print -quit)
  [ -z "$UNSAFE_CONFIG_TEMP" ] || { echo "unsafe stale config temporary file" >&2; exit 1; }
  find "$CONFIG_DIR" -mindepth 1 -maxdepth 1 -name '.config.*' -type f -links 1 -uid 0 \
    \( \( -gid 0 -perm 0600 \) -o \( -gid "$CONFIG_GID" -perm 0640 \) \) -delete
fi

STATE_UID=
STATE_GID=
if [ -d "$STATE_DIR" ]; then
  STATE_DIR_STAT=$(stat -c '%u %g %a' -- "$STATE_DIR")
  IFS=' ' read -r STATE_UID STATE_GID STATE_DIR_MODE <<EOF
$STATE_DIR_STAT
EOF
  [ "$STATE_UID" -gt 0 ] && [ "$STATE_GID" -gt 0 ] && [ "$STATE_DIR_MODE" = 700 ] \
    || { echo "unsafe state directory ownership or mode" >&2; exit 1; }
  if [ -n "$CONFIG_GID" ]; then
    [ "$STATE_GID" = "$CONFIG_GID" ] || { echo "config/state group mismatch" >&2; exit 1; }
  fi
  UNSAFE_STATE_TEMP=$(find "$STATE_DIR" -mindepth 1 -maxdepth 1 -name '.milepost-state-*' \
    ! \( -type f -links 1 -uid "$STATE_UID" -gid "$STATE_GID" -perm 0600 \) -print -quit)
  [ -z "$UNSAFE_STATE_TEMP" ] || { echo "unsafe stale state temporary file" >&2; exit 1; }
  find "$STATE_DIR" -mindepth 1 -maxdepth 1 -name '.milepost-state-*' -type f -links 1 \
    -uid "$STATE_UID" -gid "$STATE_GID" -perm 0600 -delete
fi

if [ "$PURGE" -eq 1 ]; then
  if [ -e "$CONFIG" ] || [ -L "$CONFIG" ]; then
    [ -n "$CONFIG_GID" ] && [ -f "$CONFIG" ] && [ ! -L "$CONFIG" ] \
      || { echo "unsafe config path" >&2; exit 1; }
    [ "$(stat -c '%u %g %a %h' -- "$CONFIG")" = "0 $CONFIG_GID 640 1" ] \
      || { echo "unsafe config ownership or mode" >&2; exit 1; }
  fi
  if [ -e "$STATE" ] || [ -L "$STATE" ]; then
    [ -n "$STATE_UID" ] && [ -f "$STATE" ] && [ ! -L "$STATE" ] \
      || { echo "unsafe state path" >&2; exit 1; }
    [ "$(stat -c '%u %g %a %h' -- "$STATE")" = "$STATE_UID $STATE_GID 600 1" ] \
      || { echo "unsafe state ownership or mode" >&2; exit 1; }
  fi
fi

rm -f -- "$UNIT" "$BINARY" "$UPGRADE_MARKER"
systemctl daemon-reload
rmdir -- "$BINARY_DIR" 2>/dev/null || true

if [ "$PURGE" -eq 1 ]; then
  rm -f -- "$LOCK" "$STATE" "$UPGRADE_MARKER" "$CONFIG"
  rmdir -- "$RUNTIME_DIR" "$STATE_DIR" "$CONFIG_DIR" 2>/dev/null || true
  echo "Agent, enrollment configuration, bearer state, and runtime lock removed."
else
  echo "Agent removed; protected config and endpoint identity were preserved for a safe reinstall."
  echo "Use --purge-data only after revoking or archiving the endpoint in Milepost."
fi
