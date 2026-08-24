#!/bin/sh
set -eu
set +x
set -f
umask 077

SERVICE=milepost-agent
SERVICE_GROUP=milepost-agent
BINARY_DEST=/usr/lib/milepost-agent/milepost-agent
UNIT_DEST=/etc/systemd/system/milepost-agent.service
CONFIG_DIR=/etc/milepost-agent
CONFIG_DEST=/etc/milepost-agent/config.json
STATE_DIR=/var/lib/milepost-agent
STATE_DEST=/var/lib/milepost-agent/state.json

SCRIPT_DIR=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)
ROOT_DIR=$(CDPATH='' cd -- "$SCRIPT_DIR/.." && pwd -P)
UNIT_SOURCE="$ROOT_DIR/systemd/milepost-agent.service"
PORTAL=
KEY_FILE=
BINARY_SOURCE=
BINARY_SHA256=
START_NEW=1
REPLACE_CONFIG=0
ENROLLMENT_KEY=
CONFIG_TMP_FILE=
BINARY_TMP_FILE=
UNIT_TMP_FILE=
TERMINAL_ECHO_DISABLED=0

cleanup() {
  [ "$TERMINAL_ECHO_DISABLED" -eq 0 ] || stty echo 2>/dev/null || true
  [ -z "$CONFIG_TMP_FILE" ] || rm -f -- "$CONFIG_TMP_FILE"
  [ -z "$BINARY_TMP_FILE" ] || rm -f -- "$BINARY_TMP_FILE"
  [ -z "$UNIT_TMP_FILE" ] || rm -f -- "$UNIT_TMP_FILE"
  ENROLLMENT_KEY=
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

usage() {
  echo "first install: sudo $0 --portal https://host [--enrollment-key-file /root/key] [--binary path] --sha256 64hex [--no-start]" >&2
  echo "safe upgrade: sudo $0 [--binary path] --sha256 64hex" >&2
  echo "replace identity: sudo $0 --replace-config --portal https://host [--enrollment-key-file /root/key] [--binary path] --sha256 64hex" >&2
}

while [ "$#" -gt 0 ]; do
  case "$1" in
    --portal) [ "$#" -ge 2 ] || { usage; exit 2; }; PORTAL=$2; shift 2 ;;
    --enrollment-key-file) [ "$#" -ge 2 ] || { usage; exit 2; }; KEY_FILE=$2; shift 2 ;;
    --binary) [ "$#" -ge 2 ] || { usage; exit 2; }; BINARY_SOURCE=$2; shift 2 ;;
    --sha256) [ "$#" -ge 2 ] || { usage; exit 2; }; BINARY_SHA256=$2; shift 2 ;;
    --replace-config) REPLACE_CONFIG=1; shift ;;
    --no-start) START_NEW=0; shift ;;
    -h|--help) usage; exit 0 ;;
    *) usage; exit 2 ;;
  esac
done

[ "$(id -u)" -eq 0 ] || { echo "installer must run as root" >&2; exit 1; }
if command -v dpkg-query >/dev/null 2>&1 \
  && dpkg-query -W -f='${binary:Package}\n' milepost-agent >/dev/null 2>&1; then
  echo "the milepost-agent Debian package owns this installation; use apt/dpkg instead of the manual installer" >&2
  exit 1
fi
for REQUIRED_COMMAND in systemctl getent groupadd useradd id stat awk find grep tr install mktemp chown chmod mv uname runuser sha256sum; do
  command -v "$REQUIRED_COMMAND" >/dev/null 2>&1 || { echo "$REQUIRED_COMMAND is required" >&2; exit 1; }
done
[ -x /usr/bin/head ] && [ -x /usr/bin/timeout ] \
  || { echo "/usr/bin/head and /usr/bin/timeout are required" >&2; exit 1; }
case "$BINARY_SHA256" in
  *[!A-Fa-f0-9]*|'') echo "--sha256 must be exactly 64 hexadecimal characters" >&2; exit 2 ;;
esac
[ "${#BINARY_SHA256}" -eq 64 ] \
  || { echo "--sha256 must be exactly 64 hexadecimal characters" >&2; exit 2; }
BINARY_SHA256=$(printf '%s' "$BINARY_SHA256" | tr '[:upper:]' '[:lower:]')

SYS_UID_MAX=$(awk '$1 == "SYS_UID_MAX" { value=$2 } END { print value }' /etc/login.defs 2>/dev/null || true)
SYS_GID_MAX=$(awk '$1 == "SYS_GID_MAX" { value=$2 } END { print value }' /etc/login.defs 2>/dev/null || true)
case "$SYS_UID_MAX" in ''|*[!0-9]*) SYS_UID_MAX=999 ;; esac
case "$SYS_GID_MAX" in ''|*[!0-9]*) SYS_GID_MAX=999 ;; esac

if GROUP_ENTRY=$(getent group "$SERVICE_GROUP" 2>/dev/null); then
  IFS=: read -r FOUND_GROUP _ FOUND_GID FOUND_MEMBERS <<EOF
$GROUP_ENTRY
EOF
  case "$FOUND_GID" in ''|*[!0-9]*) echo "existing service group has invalid GID" >&2; exit 1 ;; esac
  [ "$FOUND_GROUP" = "$SERVICE_GROUP" ] && [ "$FOUND_GID" -gt 0 ] && [ "$FOUND_GID" -le "$SYS_GID_MAX" ] \
    || { echo "existing service group is not a dedicated system group" >&2; exit 1; }
  [ -z "$FOUND_MEMBERS" ] || { echo "service group must not list supplementary members" >&2; exit 1; }
else
  groupadd --system "$SERVICE_GROUP"
fi

if ACCOUNT_ENTRY=$(getent passwd "$SERVICE" 2>/dev/null); then
  IFS=: read -r FOUND_USER _ FOUND_UID FOUND_PRIMARY_GID _ FOUND_HOME FOUND_SHELL <<EOF
$ACCOUNT_ENTRY
EOF
  case "$FOUND_UID:$FOUND_PRIMARY_GID" in *[!0-9:]*|:*|*:) echo "existing service account has invalid IDs" >&2; exit 1 ;; esac
  case "$FOUND_SHELL" in /usr/sbin/nologin|/sbin/nologin) ;; *) echo "existing service account must use nologin" >&2; exit 1 ;; esac
  [ "$FOUND_USER" = "$SERVICE" ] && [ "$FOUND_UID" -gt 0 ] && [ "$FOUND_UID" -le "$SYS_UID_MAX" ] \
    && [ "$FOUND_PRIMARY_GID" = "$(getent group "$SERVICE_GROUP" | awk -F: '{print $3}')" ] \
    && [ "$FOUND_HOME" = /nonexistent ] \
    || { echo "existing service account is not the expected static system identity" >&2; exit 1; }
else
  if [ -x /usr/sbin/nologin ]; then NOLOGIN_SHELL=/usr/sbin/nologin; else NOLOGIN_SHELL=/sbin/nologin; fi
  [ -x "$NOLOGIN_SHELL" ] || { echo "nologin shell is required" >&2; exit 1; }
  useradd --system --gid "$SERVICE_GROUP" --home-dir /nonexistent --no-create-home --shell "$NOLOGIN_SHELL" "$SERVICE"
fi
[ "$(id -gn "$SERVICE")" = "$SERVICE_GROUP" ] || { echo "service account primary group mismatch" >&2; exit 1; }
[ "$(id -Gn "$SERVICE")" = "$SERVICE_GROUP" ] || { echo "service account must not have supplementary groups" >&2; exit 1; }

# Re-validate the final NSS identity after either discovery or creation. A pre-existing or newly
# allocated account must land inside the configured system ranges with the exact non-login shape.
FINAL_GROUP_ENTRY=$(getent group "$SERVICE_GROUP") \
  || { echo "could not resolve final service group by name" >&2; exit 1; }
[ "$(printf '%s\n' "$FINAL_GROUP_ENTRY" | awk 'END { print NR }')" -eq 1 ] \
  || { echo "service group name must resolve to exactly one NSS row" >&2; exit 1; }
IFS=: read -r FINAL_GROUP _ FINAL_GID FINAL_MEMBERS <<EOF
$FINAL_GROUP_ENTRY
EOF
case "$FINAL_GID" in ''|*[!0-9]*) echo "final service group has invalid GID" >&2; exit 1 ;; esac
[ "$FINAL_GROUP" = "$SERVICE_GROUP" ] && [ "$FINAL_GID" -gt 0 ] && [ "$FINAL_GID" -le "$SYS_GID_MAX" ] \
  || { echo "final service group is not a dedicated system group" >&2; exit 1; }
[ -z "$FINAL_MEMBERS" ] || { echo "service group must not list supplementary members" >&2; exit 1; }
FINAL_GROUP_BY_ID=$(getent group "$FINAL_GID") \
  || { echo "could not resolve final service group by numeric GID" >&2; exit 1; }
[ "$(printf '%s\n' "$FINAL_GROUP_BY_ID" | awk 'END { print NR }')" -eq 1 ] \
  && [ "$FINAL_GROUP_BY_ID" = "$FINAL_GROUP_ENTRY" ] \
  || { echo "service group GID must resolve uniquely to the service group name" >&2; exit 1; }
FINAL_ACCOUNT_ENTRY=$(getent passwd "$SERVICE") \
  || { echo "could not resolve final service account by name" >&2; exit 1; }
[ "$(printf '%s\n' "$FINAL_ACCOUNT_ENTRY" | awk 'END { print NR }')" -eq 1 ] \
  || { echo "service account name must resolve to exactly one NSS row" >&2; exit 1; }
IFS=: read -r FINAL_USER _ FINAL_UID FINAL_PRIMARY_GID _ FINAL_HOME FINAL_SHELL <<EOF
$FINAL_ACCOUNT_ENTRY
EOF
case "$FINAL_UID:$FINAL_PRIMARY_GID" in *[!0-9:]*|:*|*:) echo "final service account has invalid IDs" >&2; exit 1 ;; esac
case "$FINAL_SHELL" in /usr/sbin/nologin|/sbin/nologin) ;; *) echo "final service account must use nologin" >&2; exit 1 ;; esac
[ "$FINAL_USER" = "$SERVICE" ] && [ "$FINAL_UID" -gt 0 ] && [ "$FINAL_UID" -le "$SYS_UID_MAX" ] \
  && [ "$FINAL_PRIMARY_GID" = "$FINAL_GID" ] && [ "$FINAL_HOME" = /nonexistent ] \
  || { echo "final service account is not the expected static system identity" >&2; exit 1; }
FINAL_ACCOUNT_BY_ID=$(getent passwd "$FINAL_UID") \
  || { echo "could not resolve final service account by numeric UID" >&2; exit 1; }
[ "$(printf '%s\n' "$FINAL_ACCOUNT_BY_ID" | awk 'END { print NR }')" -eq 1 ] \
  && [ "$FINAL_ACCOUNT_BY_ID" = "$FINAL_ACCOUNT_ENTRY" ] \
  || { echo "service account UID must resolve uniquely to the service account name" >&2; exit 1; }
[ "$(id -u "$SERVICE")" = "$FINAL_UID" ] && [ "$(id -g "$SERVICE")" = "$FINAL_GID" ] \
  || { echo "service account id resolver mismatch" >&2; exit 1; }

FINAL_SHADOW_ENTRY=$(getent shadow "$SERVICE" 2>/dev/null) \
  || { echo "service account password state is unavailable" >&2; exit 1; }
[ "$(printf '%s\n' "$FINAL_SHADOW_ENTRY" | awk 'END { print NR }')" -eq 1 ] \
  || { echo "service account shadow name must resolve to exactly one NSS row" >&2; exit 1; }
IFS=: read -r FINAL_SHADOW_NAME FINAL_PASSWORD_HASH _ <<EOF
$FINAL_SHADOW_ENTRY
EOF
[ "$FINAL_SHADOW_NAME" = "$SERVICE" ] || { echo "service account shadow resolver mismatch" >&2; exit 1; }
case "$FINAL_PASSWORD_HASH" in
  '!'*|'*'*) ;;
  *) echo "service account password must remain locked" >&2; exit 1 ;;
esac

PASSWD_ROWS=$(getent passwd) || { echo "could not enumerate passwd identities" >&2; exit 1; }
PASSWD_ALIAS=$(printf '%s\n' "$PASSWD_ROWS" | awk -F: -v expected_name="$SERVICE" -v expected_uid="$FINAL_UID" \
  '$3 == expected_uid && $1 != expected_name { print $1; exit }')
PASSWD_SELF_COUNT=$(printf '%s\n' "$PASSWD_ROWS" | awk -F: -v expected_name="$SERVICE" -v expected_uid="$FINAL_UID" \
  '$3 == expected_uid && $1 == expected_name { count++ } END { print count + 0 }')
PASSWD_NAME_COUNT=$(printf '%s\n' "$PASSWD_ROWS" | awk -F: -v expected_name="$SERVICE" \
  '$1 == expected_name { count++ } END { print count + 0 }')
PRIMARY_GID_ALIAS=$(printf '%s\n' "$PASSWD_ROWS" | awk -F: -v expected_name="$SERVICE" -v expected_gid="$FINAL_GID" \
  '$4 == expected_gid && $1 != expected_name { print $1; exit }')
[ -z "$PASSWD_ALIAS" ] && [ "$PASSWD_SELF_COUNT" -eq 1 ] && [ "$PASSWD_NAME_COUNT" -eq 1 ] \
  || { echo "service account numeric UID must be unique" >&2; exit 1; }
[ -z "$PRIMARY_GID_ALIAS" ] || { echo "service group must not be another account's primary group" >&2; exit 1; }
GROUP_ROWS=$(getent group) || { echo "could not enumerate group identities" >&2; exit 1; }
GROUP_ALIAS=$(printf '%s\n' "$GROUP_ROWS" | awk -F: -v expected_name="$SERVICE_GROUP" -v expected_gid="$FINAL_GID" \
  '$3 == expected_gid && $1 != expected_name { print $1; exit }')
GROUP_SELF_COUNT=$(printf '%s\n' "$GROUP_ROWS" | awk -F: -v expected_name="$SERVICE_GROUP" -v expected_gid="$FINAL_GID" \
  '$3 == expected_gid && $1 == expected_name { count++ } END { print count + 0 }')
GROUP_NAME_COUNT=$(printf '%s\n' "$GROUP_ROWS" | awk -F: -v expected_name="$SERVICE_GROUP" \
  '$1 == expected_name { count++ } END { print count + 0 }')
[ -z "$GROUP_ALIAS" ] && [ "$GROUP_SELF_COUNT" -eq 1 ] && [ "$GROUP_NAME_COUNT" -eq 1 ] \
  || { echo "service group numeric GID must be unique" >&2; exit 1; }
PASSWD_ROWS=
GROUP_ROWS=
PASSWD_ALIAS=
GROUP_ALIAS=
PRIMARY_GID_ALIAS=
PASSWD_SELF_COUNT=
GROUP_SELF_COUNT=
PASSWD_NAME_COUNT=
GROUP_NAME_COUNT=

remove_stale_config_temps() {
  [ ! -d "$CONFIG_DIR" ] && return 0
  UNSAFE_CONFIG_TEMP=$(find "$CONFIG_DIR" -mindepth 1 -maxdepth 1 -name '.config.*' \
    ! \( -type f -links 1 -uid 0 \( \( -gid 0 -perm 0600 \) -o \( -gid "$FINAL_GID" -perm 0640 \) \) \) \
    -print -quit)
  [ -z "$UNSAFE_CONFIG_TEMP" ] || { echo "unsafe stale config temporary file" >&2; exit 1; }
  find "$CONFIG_DIR" -mindepth 1 -maxdepth 1 -name '.config.*' -type f -links 1 -uid 0 \
    \( \( -gid 0 -perm 0600 \) -o \( -gid "$FINAL_GID" -perm 0640 \) \) -delete
  UNSAFE_CONFIG_TEMP=
}

remove_stale_state_temps() {
  [ ! -d "$STATE_DIR" ] && return 0
  UNSAFE_STATE_TEMP=$(find "$STATE_DIR" -mindepth 1 -maxdepth 1 -name '.milepost-state-*' \
    ! \( -type f -links 1 -uid "$FINAL_UID" -gid "$FINAL_GID" -perm 0600 \) -print -quit)
  [ -z "$UNSAFE_STATE_TEMP" ] || { echo "unsafe stale state temporary file" >&2; exit 1; }
  find "$STATE_DIR" -mindepth 1 -maxdepth 1 -name '.milepost-state-*' -type f -links 1 \
    -uid "$FINAL_UID" -gid "$FINAL_GID" -perm 0600 -delete
  UNSAFE_STATE_TEMP=
}

if [ -z "$BINARY_SOURCE" ]; then
  case "$(uname -m)" in
    x86_64|amd64) PACKAGE_ARCH=amd64 ;;
    aarch64|arm64) PACKAGE_ARCH=arm64 ;;
    *) echo "unsupported architecture" >&2; exit 1 ;;
  esac
  BINARY_SOURCE="$ROOT_DIR/dist/milepost-agent-linux-$PACKAGE_ARCH"
fi
[ -f "$BINARY_SOURCE" ] && [ ! -L "$BINARY_SOURCE" ] && [ -x "$BINARY_SOURCE" ] \
  || { echo "binary must be a regular executable file" >&2; exit 1; }
[ -f "$UNIT_SOURCE" ] && [ ! -L "$UNIT_SOURCE" ] \
  || { echo "systemd unit source is missing or unsafe" >&2; exit 1; }

for SAFE_DIR in /usr/lib/milepost-agent "$CONFIG_DIR" "$STATE_DIR"; do
  if [ -e "$SAFE_DIR" ] || [ -L "$SAFE_DIR" ]; then
    [ -d "$SAFE_DIR" ] && [ ! -L "$SAFE_DIR" ] || { echo "unsafe managed directory: $SAFE_DIR" >&2; exit 1; }
  fi
done
for SAFE_FILE in "$BINARY_DEST" "$UNIT_DEST"; do
  if [ -e "$SAFE_FILE" ] || [ -L "$SAFE_FILE" ]; then
    [ -f "$SAFE_FILE" ] && [ ! -L "$SAFE_FILE" ] || { echo "unsafe managed file: $SAFE_FILE" >&2; exit 1; }
  fi
done

# Never read or execute a caller-selected --binary path as root. The dedicated, unprivileged service
# identity streams at most 128 MiB + 1 byte, under a hard time limit, into an already-opened root staging
# file. The operator-supplied SHA-256 binds the accepted staged bytes across any source-path race. Root
# keeps the staging file private until its type, link count, size, and digest all pass; the binary is first
# executed later by the hardened non-root systemd unit.
install -d -o root -g root -m 0755 /usr/lib/milepost-agent
BINARY_TMP_FILE=$(mktemp /usr/lib/milepost-agent/.binary.XXXXXX)
if ! runuser -u "$SERVICE" -- /usr/bin/timeout --signal=KILL 30s \
  /usr/bin/head -c 134217729 -- "$BINARY_SOURCE" > "$BINARY_TMP_FILE"; then
  echo "the service identity could not read the selected binary within the safety limits" >&2
  exit 1
fi
[ -f "$BINARY_TMP_FILE" ] && [ ! -L "$BINARY_TMP_FILE" ] \
  && [ "$(stat -c '%u %g %a %h' -- "$BINARY_TMP_FILE")" = "0 0 600 1" ] \
  || { echo "staged binary ownership or mode is unsafe" >&2; exit 1; }
BINARY_SIZE=$(stat -c '%s' -- "$BINARY_TMP_FILE")
case "$BINARY_SIZE" in ''|*[!0-9]*) echo "staged binary size is invalid" >&2; exit 1 ;; esac
[ "$BINARY_SIZE" -gt 0 ] && [ "$BINARY_SIZE" -le 134217728 ] \
  || { echo "staged binary size is outside the supported bound" >&2; exit 1; }
STAGED_SHA256=$(sha256sum -- "$BINARY_TMP_FILE" | awk '{ print $1 }')
[ "$STAGED_SHA256" = "$BINARY_SHA256" ] \
  || { echo "staged binary SHA-256 does not match --sha256" >&2; exit 1; }
chmod 0755 "$BINARY_TMP_FILE"
[ "$(stat -c '%u %g %a %h' -- "$BINARY_TMP_FILE")" = "0 0 755 1" ] \
  || { echo "executable binary ownership or mode is unsafe" >&2; exit 1; }

CONFIG_EXISTS=0
if [ -e "$CONFIG_DEST" ] || [ -L "$CONFIG_DEST" ]; then
  CONFIG_EXISTS=1
  [ -f "$CONFIG_DEST" ] && [ ! -L "$CONFIG_DEST" ] || { echo "existing config path is unsafe" >&2; exit 1; }
  CONFIG_STAT=$(stat -c '%u %g %a %h' -- "$CONFIG_DEST")
  IFS=' ' read -r CONFIG_OWNER CONFIG_GROUP CONFIG_MODE CONFIG_LINKS <<EOF
$CONFIG_STAT
EOF
	[ "$CONFIG_OWNER" = 0 ] && [ "$CONFIG_GROUP" = "$FINAL_GID" ] && [ "$CONFIG_MODE" = 640 ] && [ "$CONFIG_LINKS" = 1 ] \
    || { echo "existing config ownership or mode is unsafe" >&2; exit 1; }
fi
STATE_EXISTS=0
if [ -e "$STATE_DEST" ] || [ -L "$STATE_DEST" ]; then
  STATE_EXISTS=1
  [ -f "$STATE_DEST" ] && [ ! -L "$STATE_DEST" ] || { echo "existing state path is unsafe" >&2; exit 1; }
  STATE_STAT=$(stat -c '%u %g %a %h' -- "$STATE_DEST")
  IFS=' ' read -r STATE_OWNER STATE_GROUP STATE_MODE STATE_LINKS <<EOF
$STATE_STAT
EOF
  [ "$STATE_OWNER" = "$FINAL_UID" ] && [ "$STATE_GROUP" = "$FINAL_GID" ] && [ "$STATE_MODE" = 600 ] && [ "$STATE_LINKS" = 1 ] \
    || { echo "existing state ownership or mode is unsafe" >&2; exit 1; }
fi
if [ "$CONFIG_EXISTS" -eq 0 ] && [ "$STATE_EXISTS" -eq 1 ] && [ "$REPLACE_CONFIG" -eq 0 ]; then
  echo "orphaned endpoint state exists without configuration; use --replace-config to acknowledge a new enrollment" >&2
  exit 2
fi

WRITE_CONFIG=0
if [ "$CONFIG_EXISTS" -eq 0 ]; then
  WRITE_CONFIG=1
elif [ "$REPLACE_CONFIG" -eq 1 ]; then
  WRITE_CONFIG=1
elif [ -n "$PORTAL" ] || [ -n "$KEY_FILE" ]; then
  echo "existing configuration is preserved by default; use --replace-config for an explicit identity change" >&2
  exit 2
fi

if [ "$WRITE_CONFIG" -eq 1 ]; then
  [ -n "$PORTAL" ] || { echo "--portal is required for first install or --replace-config" >&2; exit 2; }
  printf '%s\n' "$PORTAL" | grep -Eq '^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~!$&()*+,;=:@%/-]*)?$' \
    || { echo "portal must be a credential-free HTTPS URL" >&2; exit 2; }
  LOWER_PORTAL=$(printf '%s' "$PORTAL" | tr '[:upper:]' '[:lower:]')
  case "$LOWER_PORTAL" in *'/../'*|*'/..'|*'%2e'*) echo "portal URL traversal is not allowed" >&2; exit 2 ;; esac
  PORTAL=${PORTAL%/}

  if [ -n "$KEY_FILE" ]; then
    [ -f "$KEY_FILE" ] && [ ! -L "$KEY_FILE" ] || { echo "enrollment key file must be regular and not a symlink" >&2; exit 1; }
    KEY_STAT=$(stat -c '%u %a %s' -- "$KEY_FILE")
    IFS=' ' read -r KEY_UID KEY_MODE KEY_SIZE <<EOF
$KEY_STAT
EOF
    [ "$KEY_UID" = 0 ] && [ $((KEY_MODE % 100)) -eq 0 ] && [ "$KEY_SIZE" -le 66 ] \
      || { echo "enrollment key file must be root-only and at most 66 bytes" >&2; exit 1; }
    IFS= read -r ENROLLMENT_KEY < "$KEY_FILE" || [ -n "$ENROLLMENT_KEY" ]
  else
    if [ -t 0 ]; then
      printf 'Enrollment key (input hidden): ' >&2
      stty -echo
      TERMINAL_ECHO_DISABLED=1
    fi
    IFS= read -r ENROLLMENT_KEY
    if [ "$TERMINAL_ECHO_DISABLED" -eq 1 ]; then
      stty echo
      TERMINAL_ECHO_DISABLED=0
      printf '\n' >&2
    fi
  fi
  [ "${#ENROLLMENT_KEY}" -eq 64 ] || { echo "enrollment key must be exactly 64 hexadecimal characters" >&2; exit 2; }
  case "$ENROLLMENT_KEY" in *[!A-Fa-f0-9]*) echo "enrollment key must be exactly 64 hexadecimal characters" >&2; exit 2 ;; esac
fi

install -d -o root -g "$SERVICE_GROUP" -m 0750 "$CONFIG_DIR"
install -d -o "$SERVICE" -g "$SERVICE_GROUP" -m 0700 "$STATE_DIR"
remove_stale_config_temps

if [ "$WRITE_CONFIG" -eq 1 ]; then
  CONFIG_TMP_FILE=$(mktemp "$CONFIG_DIR/.config.XXXXXX")
  printf '{\n  "portal_url": "%s",\n  "enrollment_key": "%s"\n}\n' "$PORTAL" "$ENROLLMENT_KEY" > "$CONFIG_TMP_FILE"
  ENROLLMENT_KEY=
fi
UNIT_TMP_FILE=$(mktemp /etc/systemd/system/.milepost-agent.XXXXXX)
install -o root -g root -m 0644 "$UNIT_SOURCE" "$UNIT_TMP_FILE"

HAD_INSTALL=0
[ ! -e "$BINARY_DEST" ] && [ ! -e "$UNIT_DEST" ] || HAD_INSTALL=1
WAS_ACTIVE=0
if systemctl is-active --quiet "$SERVICE.service"; then
  WAS_ACTIVE=1
  systemctl stop "$SERVICE.service"
  systemctl is-active --quiet "$SERVICE.service" && { echo "service did not stop; install aborted" >&2; exit 1; }
fi

remove_stale_state_temps
if [ "$REPLACE_CONFIG" -eq 1 ]; then
  if [ -e "$STATE_DEST" ] || [ -L "$STATE_DEST" ]; then
    [ -f "$STATE_DEST" ] && [ ! -L "$STATE_DEST" ] || { echo "state path became unsafe while stopping" >&2; exit 1; }
    FINAL_STATE_STAT=$(stat -c '%u %g %a %h' -- "$STATE_DEST")
    [ "$FINAL_STATE_STAT" = "$FINAL_UID $FINAL_GID 600 1" ] \
      || { echo "state ownership or mode changed while stopping" >&2; exit 1; }
    rm -f -- "$STATE_DEST"
  fi
fi
if [ "$WRITE_CONFIG" -eq 1 ]; then
  # Do not make a replacement enrollment key group-readable until the old service cgroup is stopped.
  chown root:"$SERVICE_GROUP" "$CONFIG_TMP_FILE"
  chmod 0640 "$CONFIG_TMP_FILE"
  mv -f -- "$CONFIG_TMP_FILE" "$CONFIG_DEST"; CONFIG_TMP_FILE=
fi
mv -f -- "$BINARY_TMP_FILE" "$BINARY_DEST"; BINARY_TMP_FILE=
mv -f -- "$UNIT_TMP_FILE" "$UNIT_DEST"; UNIT_TMP_FILE=
systemctl daemon-reload

SHOULD_START=0
SHOULD_ENABLE=0
if [ "$WAS_ACTIVE" -eq 1 ] && { [ "$REPLACE_CONFIG" -eq 0 ] || [ "$START_NEW" -eq 1 ]; }; then
  SHOULD_START=1
elif [ "$START_NEW" -eq 1 ] && { [ "$HAD_INSTALL" -eq 0 ] || [ "$REPLACE_CONFIG" -eq 1 ]; }; then
  SHOULD_START=1
  SHOULD_ENABLE=1
fi
if [ "$SHOULD_START" -eq 1 ]; then
  if systemctl is-failed --quiet "$SERVICE.service"; then
    systemctl reset-failed "$SERVICE.service"
  fi
  if [ "$SHOULD_ENABLE" -eq 1 ]; then
    systemctl enable "$SERVICE.service"
  fi
  systemctl start "$SERVICE.service"
fi

if [ "$REPLACE_CONFIG" -eq 1 ] && { [ "$CONFIG_EXISTS" -eq 1 ] || [ "$STATE_EXISTS" -eq 1 ]; }; then
  if [ "$SHOULD_START" -eq 1 ]; then
    echo "Configuration replaced explicitly; prior local token/UUID were removed and this host will enroll as a new endpoint."
  else
    echo "Configuration replaced explicitly; prior local token/UUID were removed. Start the service to enroll as a new endpoint."
  fi
else
  echo "Milepost Linux agent installed; existing configuration and endpoint identity were preserved when present."
fi
