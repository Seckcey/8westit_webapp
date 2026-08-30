#!/bin/bash -p
set -euo pipefail

# Fixed, root-only entry point for the incident-bound 20260830 repair. No
# caller value other than one exact mode is accepted or forwarded.
unset \
  LD_PRELOAD LD_LIBRARY_PATH LD_AUDIT LD_DEBUG LD_DEBUG_OUTPUT GLIBC_TUNABLES \
  GCONV_PATH LOCPATH NLSPATH BASH_ENV ENV CDPATH GLOBIGNORE PROMPT_COMMAND PS4 \
  BASH_XTRACEFD PHPRC PHP_INI_SCAN_DIR PYTHONHOME PYTHONPATH PYTHONSTARTUP \
  PYTHONINSPECT PYTHONWARNINGS PYTHONUSERBASE PYTHONBREAKPOINT PYTHONPYCACHEPREFIX \
  PYTHONHASHSEED PERL5OPT PERL5LIB RUBYOPT RUBYLIB GEM_HOME GEM_PATH NODE_OPTIONS \
  NODE_PATH TMPDIR TMP TEMP CURL_HOME WGETRC GIT_CONFIG_SYSTEM GIT_CONFIG_GLOBAL \
  GIT_CONFIG_NOSYSTEM GIT_CONFIG_COUNT SSH_ORIGINAL_COMMAND 2>/dev/null || true
unset BASHOPTS SHELLOPTS 2>/dev/null || true
IFS=$' \t\n'
PATH='/usr/sbin:/usr/bin:/sbin:/bin'
LANG=C
LC_ALL=C
export PATH LANG LC_ALL
umask 077
hash -r
cd /

readonly TOOL_ROOT='/srv/8west/apps/milepost/deploy/feed-config-repair-20260830'
readonly ENTRY="${TOOL_ROOT}/Controller.php"
readonly PHP='/usr/bin/php8.3'
readonly APPS_ROOT='/srv/8west/apps'
readonly ID_RELEASE_LOCK='/srv/8west/apps/.ewid-shared-host-operation.lock'
readonly ID_DEPLOY_LOCK='/srv/8west/apps/ewid/.deploy.lock'

[[ "${EUID:-$(/usr/bin/id -u)}" == 0 ]] || {
  printf '%s\n' '{"ok":false,"reason":"root_linux_required"}'
  exit 1
}
[[ $# -eq 1 ]] || {
  printf '%s\n' '{"ok":false,"reason":"mode_refused"}'
  exit 64
}
case "$1" in
  plan|apply|finalize|recover|rollback) mode="$1" ;;
  *)
    printf '%s\n' '{"ok":false,"reason":"mode_refused"}'
    exit 64
    ;;
esac

[[ -x "$PHP" && -f "$ENTRY" && ! -L "$ENTRY" ]] || {
  printf '%s\n' '{"ok":false,"reason":"fixed_entry_unavailable"}'
  exit 1
}

# Cross-application lock order is fixed: shared-host ID operation, existing ID deploy,
# then the PHP controller causes atomic to acquire Milepost deploy then pilot.
# This descriptor remains open across exec and for the full controller run.
# After apply exits, the canonical Milepost deploy lock—not this descriptor—
# remains held across the separate browser-acceptance interval. The path already
# exists; even plan mode creates nothing.
prove_root_ancestry() {
  local path metadata kind uid gid mode dev ino resolved
  for path in /srv /srv/8west "$APPS_ROOT"; do
    [[ -d "$path" && ! -L "$path" ]] || return 1
    resolved="$(/usr/bin/readlink -e -- "$path" 2>/dev/null)" || return 1
    [[ "$resolved" == "$path" ]] || return 1
    metadata="$(/usr/bin/stat -c '%F|%u|%g|%a|%d|%i' -- "$path" 2>/dev/null)" || return 1
    IFS='|' read -r kind uid gid mode dev ino <<<"$metadata"
    [[ "$kind" == directory && "$uid" == 0 && "$gid" == 0
      && "$mode" =~ ^[0-7]{3,4}$ && "$dev" =~ ^[0-9]+$ && "$ino" =~ ^[0-9]+$ ]] || return 1
    (( (8#$mode & 0022) == 0 )) || return 1
  done
}

lock_named_metadata() {
  local path="$1" resolved
  [[ -f "$path" && ! -L "$path" ]] || return 1
  resolved="$(/usr/bin/readlink -e -- "$path" 2>/dev/null)" || return 1
  [[ "$resolved" == "$path" ]] || return 1
  /usr/bin/stat -c '%F|%u|%g|%a|%h|%s|%d|%i' -- "$path" 2>/dev/null
}

prove_open_lock() {
  local path="$1" fd="$2" expected="$3" named opened target
  named="$(lock_named_metadata "$path")" || return 1
  [[ "$named" == "$expected" ]] || return 1
  target="$(/usr/bin/readlink -- "/proc/self/fd/${fd}" 2>/dev/null)" || return 1
  [[ "$target" == "$path" ]] || return 1
  opened="$(/usr/bin/stat -Lc '%F|%u|%g|%a|%h|%s|%d|%i' -- "/proc/self/fd/${fd}" 2>/dev/null)" || return 1
  [[ "$opened" == "$expected" ]] || return 1
}

prove_root_ancestry || {
  printf '%s\n' '{"ok":false,"reason":"shared_host_parent_invalid"}'
  exit 1
}
apps_identity="$(/usr/bin/stat -c '%d|%i' -- "$APPS_ROOT" 2>/dev/null)" || {
  printf '%s\n' '{"ok":false,"reason":"shared_host_parent_invalid"}'
  exit 1
}
id_release_metadata="$(lock_named_metadata "$ID_RELEASE_LOCK")" || {
  printf '%s\n' '{"ok":false,"reason":"id_release_lock_invalid"}'
  exit 1
}
[[ "$id_release_metadata" =~ ^regular\ file\|0\|0\|600\|1\|0\|[0-9]+\|[0-9]+$ ]] || {
  printf '%s\n' '{"ok":false,"reason":"id_release_lock_invalid"}'
  exit 1
}
exec 9<"$ID_RELEASE_LOCK"
prove_open_lock "$ID_RELEASE_LOCK" 9 "$id_release_metadata" || {
  printf '%s\n' '{"ok":false,"reason":"id_release_lock_invalid"}'
  exit 1
}
/usr/bin/flock -n 9 || {
  printf '%s\n' '{"ok":false,"reason":"id_release_busy"}'
  exit 1
}
if ! prove_root_ancestry \
  || [[ "$(/usr/bin/stat -c '%d|%i' -- "$APPS_ROOT" 2>/dev/null)" != "$apps_identity" ]] \
  || ! prove_open_lock "$ID_RELEASE_LOCK" 9 "$id_release_metadata"; then
    printf '%s\n' '{"ok":false,"reason":"id_release_lock_reproof_failed"}'
    exit 1
fi

# Existing ID deploy/provisioning writers already serialize on this lock. It is
# second in the global order so they cannot switch the feed-signing source during
# any controller run. Finalize separately re-proves the exact pending ID identity.
id_deploy_metadata="$(lock_named_metadata "$ID_DEPLOY_LOCK")" || {
  printf '%s\n' '{"ok":false,"reason":"id_deploy_lock_invalid"}'
  exit 1
}
[[ "$id_deploy_metadata" =~ ^regular\ file\|0\|0\|600\|1\|0\|[0-9]+\|[0-9]+$ ]] || {
  printf '%s\n' '{"ok":false,"reason":"id_deploy_lock_invalid"}'
  exit 1
}
exec 8<"$ID_DEPLOY_LOCK"
prove_open_lock "$ID_DEPLOY_LOCK" 8 "$id_deploy_metadata" || {
  printf '%s\n' '{"ok":false,"reason":"id_deploy_lock_invalid"}'
  exit 1
}
/usr/bin/flock -n 8 || {
  printf '%s\n' '{"ok":false,"reason":"id_deploy_busy"}'
  exit 1
}
if ! prove_root_ancestry \
  || [[ "$(/usr/bin/stat -c '%d|%i' -- "$APPS_ROOT" 2>/dev/null)" != "$apps_identity" ]] \
  || ! prove_open_lock "$ID_RELEASE_LOCK" 9 "$id_release_metadata" \
  || ! prove_open_lock "$ID_DEPLOY_LOCK" 8 "$id_deploy_metadata"; then
    printf '%s\n' '{"ok":false,"reason":"id_lock_reproof_failed"}'
    exit 1
fi
unset apps_identity id_release_metadata id_deploy_metadata

exec /usr/bin/env -i \
  PATH='/usr/sbin:/usr/bin:/sbin:/bin' LANG=C LC_ALL=C \
  "$PHP" -n \
  -d extension=posix \
  -d extension=curl \
  -d auto_prepend_file= \
  -d auto_append_file= \
  "$ENTRY" "$mode"
