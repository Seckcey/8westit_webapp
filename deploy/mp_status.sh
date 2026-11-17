#!/usr/bin/env bash
# Local host status entry point. No mp_status.sh existed in this repository before heartbeats.
# Uses the same application identity as the independent timer when invoked as root.
set -euo pipefail
app_root="${MILEPOST_APP_ROOT:-/srv/8west/apps/milepost/current}"
php_bin="${PHP_BIN:-/usr/bin/php}"
if (( EUID == 0 )); then
  exec runuser -u eightwest-milepost -- timeout 30s "$php_bin" "$app_root/cron/cron_heartbeat_check.php"
fi
exec timeout 30s "$php_bin" "$app_root/cron/cron_heartbeat_check.php"
