#!/bin/sh
set -eu
PATH=/usr/sbin:/usr/bin:/sbin:/bin
LC_ALL=C
export PATH LC_ALL
umask 077
[ "$(id -u)" = 0 ] || { echo 'Run through your normal root administrator session.' >&2; exit 1; }
[ "$(dpkg-query -W -f='${Version}' milepost-agent)" = '0.2.0-1' ] || { echo 'This repair requires installed package 0.2.0-1.' >&2; exit 1; }
DIR=/etc/systemd/system/milepost-agent-helper.service.d
FILE=$DIR/90-milepost-runtime-group.conf
LOCK=/var/lib/milepost-agent-updater/operations.lock
OLD=$(cat <<'UNIT'
[Service]
Group=root
ExecStartPre=
ExecStart=
ExecStart=/bin/sh -c '/bin/chown root:milepost-agent /run/milepost-agent-helper && exec /usr/lib/milepost-agent/milepost-helper'
UNIT
)
NEW=$(printf '%s\nAmbientCapabilities=CAP_SETUID' "$OLD")
[ -d "$DIR" ] && [ ! -L "$DIR" ] && [ "$(stat -c '%u:%g:%a' "$DIR")" = '0:0:755' ]
[ -f "$FILE" ] && [ ! -L "$FILE" ] && [ "$(stat -c '%u:%g:%a:%h' "$FILE")" = '0:0:644:1' ]
CURRENT=$(cat "$FILE")
[ "$CURRENT" = "$OLD" ] || [ "$CURRENT" = "$NEW" ] || { echo 'Override differs from the reviewed repair; no changes made.' >&2; exit 1; }
[ ! -L /var/lib/milepost-agent-updater ] && [ "$(stat -c '%u:%g:%a' /var/lib/milepost-agent-updater)" = '0:0:700' ]
[ -f "$LOCK" ] && [ ! -L "$LOCK" ] && [ "$(stat -c '%u:%g:%a:%h' "$LOCK")" = '0:0:600:1' ]
case " $(systemctl show milepost-agent-helper.service -p CapabilityBoundingSet --value) " in
  *' cap_setuid '*) ;;
  *) echo 'The installed service does not already permit CAP_SETUID; refusing.' >&2; exit 1 ;;
esac
exec 9>>"$LOCK"
flock -n 9 || { echo 'Another operation is active; no service changes made.' >&2; exit 1; }
STAGE=$(mktemp "$DIR/.capability-repair.XXXXXX")
trap 'rm -f -- "$STAGE"' EXIT HUP INT TERM
printf '%s\n' "$NEW" > "$STAGE"
chown root:root "$STAGE"
chmod 0644 "$STAGE"
systemctl stop milepost-agent.service milepost-agent-helper.service
mv -f -- "$STAGE" "$FILE"
systemctl daemon-reload
systemctl start milepost-agent-helper.service
timeout 5 sh -c 'until test -S /run/milepost-agent-helper/helper.sock; do sleep 0.1; done'
PID=$(systemctl show milepost-agent-helper.service -p MainPID --value)
CAP=$(awk '/^CapEff:/{print $2}' "/proc/$PID/status")
[ "$((0x$CAP & 128))" = 128 ] || { echo 'CAP_SETUID was not retained; do not queue operations.' >&2; exit 1; }
[ "$(systemctl show milepost-agent-helper.service -p NoNewPrivileges --value)" = yes ]
systemctl start milepost-agent.service
systemctl is-active milepost-agent-helper.service milepost-agent.service
echo 'Helper capability repair applied; isolated jobs and existing security limits are preserved.'
