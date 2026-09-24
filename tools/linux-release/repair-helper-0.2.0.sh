#!/bin/sh
# Owner-run recovery for the published 0.2.0 helper startup defect.
set -eu
PATH=/usr/sbin:/usr/bin:/sbin:/bin
LC_ALL=C
export PATH LC_ALL
umask 077
[ "$(id -u)" = 0 ] || { echo 'Run this repair using normal administrator authorization.' >&2; exit 1; }
[ "$(dpkg-query -W -f='${Version}' milepost-agent)" = '0.2.0-1' ] || { echo 'This repair is only for installed package 0.2.0-1.' >&2; exit 1; }
DIR=/etc/systemd/system/milepost-agent-helper.service.d
FILE=$DIR/90-milepost-runtime-group.conf
LOCK=/var/lib/milepost-agent-updater/operations.lock
AGENT_GID=$(id -g milepost-agent)
REPAIR="$(cat <<'UNIT'
[Service]
Group=root
ExecStartPre=
ExecStart=
ExecStart=/bin/sh -c '/bin/chown root:milepost-agent /run/milepost-agent-helper && exec /usr/lib/milepost-agent/milepost-helper'
UNIT
)"
if [ -e "$DIR" ] || [ -L "$DIR" ]; then
  [ -d "$DIR" ] && [ ! -L "$DIR" ] && [ "$(stat -c '%u:%g:%a' "$DIR")" = '0:0:755' ] || { echo 'Unsafe service override directory.' >&2; exit 1; }
fi
if [ -e "$FILE" ] || [ -L "$FILE" ]; then
  [ -f "$FILE" ] && [ ! -L "$FILE" ] && [ "$(stat -c '%u:%g:%a:%h' "$FILE")" = '0:0:644:1' ] || { echo 'Unsafe existing override.' >&2; exit 1; }
  OLD=$(cat "$FILE")
  [ "$OLD" = "$(printf '[Service]\nGroup=milepost-agent')" ] || [ "$OLD" = "$REPAIR" ] || { echo 'Existing override differs; refusing to replace it.' >&2; exit 1; }
fi
[ "$(stat -c '%u:%g:%a' /var/lib/milepost-agent-updater)" = '0:0:700' ] && [ ! -L /var/lib/milepost-agent-updater ] || { echo 'Unsafe recovery directory.' >&2; exit 1; }
if [ -e "$LOCK" ] || [ -L "$LOCK" ]; then
  [ -f "$LOCK" ] && [ ! -L "$LOCK" ] || { echo 'Unsafe operation lock.' >&2; exit 1; }
  META=$(stat -c '%u:%g:%a:%h' "$LOCK")
  [ "$META" = '0:0:600:1' ] || [ "$META" = "0:$AGENT_GID:600:1" ] || { echo 'Unexpected operation lock ownership or mode.' >&2; exit 1; }
fi
exec 9>>"$LOCK"
flock -n 9 || { echo 'Another operation holds the lock; services were not changed.' >&2; exit 1; }
systemctl stop milepost-agent.service milepost-agent-helper.service
install -d -o root -g root -m 0755 "$DIR"
STAGE=$(mktemp "$DIR/.runtime-repair.XXXXXX")
trap 'rm -f -- "$STAGE"' EXIT HUP INT TERM
printf '%s\n' "$REPAIR" > "$STAGE"
chown root:root "$STAGE"
chmod 0644 "$STAGE"
mv -f -- "$STAGE" "$FILE"
# Keep the same inode locked through service readiness.
chown root:root "$LOCK"
systemctl daemon-reload
systemctl start milepost-agent-helper.service
timeout 5 sh -c 'until test -S /run/milepost-agent-helper/helper.sock; do sleep 0.1; done'
[ "$(systemctl show milepost-agent-helper.service -p Group --value)" = root ]
systemctl start milepost-agent.service
systemctl is-active milepost-agent-helper.service milepost-agent.service
echo 'Helper repair applied; enrollment, trust key and operation policy were preserved.'
