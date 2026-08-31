#!/bin/bash -p
set -euo pipefail

# Fixed, root-only entry point for the incident-bound 20260830 repair. It
# accepts one exact mode plus either the internal tool-SHA frame (readiness
# creation) or the operational tool-SHA/readiness-SHA frame; no config bytes.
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
readonly MILEPOST_ROOT='/srv/8west/apps/milepost'
readonly DEPLOY_ROOT='/srv/8west/apps/milepost/deploy'
readonly SELF="${TOOL_ROOT}/launcher.sh"
readonly ENTRY="${TOOL_ROOT}/Controller.php"
readonly PHP='/usr/bin/php8.3'
readonly CONFIG_SOURCE_EXEC="${TOOL_ROOT}/config_source_exec.py"
readonly APPS_ROOT='/srv/8west/apps'
readonly ID_APP_ROOT='/srv/8west/apps/ewid'
readonly ID_RELEASE_LOCK='/srv/8west/apps/.ewid-shared-host-operation.lock'
readonly ID_DEPLOY_LOCK='/srv/8west/apps/ewid/.deploy.lock'
readonly MILEPOST_DEPLOY_MARKER='/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock'
readonly MILEPOST_PILOT_MARKER='/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock'

[[ "${EUID:-$(/usr/bin/id -u)}" == 0 ]] || {
  printf '%s\n' '{"ok":false,"reason":"root_linux_required"}'
  exit 1
}
[[ $# -eq 1 ]] || {
  printf '%s\n' '{"ok":false,"reason":"mode_refused"}'
  exit 64
}
case "$1" in
  plan|apply|finalize|recover|rollback|install-readiness) mode="$1" ;;
  *)
    printf '%s\n' '{"ok":false,"reason":"mode_refused"}'
    exit 64
    ;;
esac

expected_tool_sha=''
expected_readiness_sha256=''
revision_frame=''
if [[ "$mode" == 'install-readiness' ]]; then
  supervisor_outer_fd="${EWID_SHARED_OUTER_LOCK_FD-}"
  supervisor_id_fd="${EWID_SHARED_ID_LOCK_FD-}"
  supervisor_milepost_fd="${EWID_SHARED_MILEPOST_LOCK_FD-}"
  supervisor_pilot_fd="${EWID_SHARED_PILOT_LOCK_FD-}"
  supervisor_milepost_token="${EWID_SHARED_MILEPOST_TOKEN-}"
  supervisor_milepost_parent_id="${EWID_SHARED_MILEPOST_PARENT_ID-}"
  supervisor_milepost_lock_id="${EWID_SHARED_MILEPOST_LOCK_ID-}"
  supervisor_milepost_owner_id="${EWID_SHARED_MILEPOST_OWNER_ID-}"
  supervisor_pilot_token="${EWID_SHARED_PILOT_TOKEN-}"
  supervisor_pilot_parent_id="${EWID_SHARED_PILOT_PARENT_ID-}"
  supervisor_pilot_lock_id="${EWID_SHARED_PILOT_LOCK_ID-}"
  supervisor_pilot_owner_id="${EWID_SHARED_PILOT_OWNER_ID-}"
  supervisor_install_flag="${EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED-}"
  supervisor_inherited_flag="${EWID_SHARED_LOCK_INHERITED-}"
  supervisor_run_id="${EWID_SHARED_LOCK_RUN_ID-}"
  supervisor_fds_ready_flag="${EWID_SHARED_LOCK_FDS_READY-}"
  supervisor_operation_flag="${EWID_SHARED_OPERATION_SUPERVISED-}"
  supervisor_app_root_id="${EWID_SHARED_APP_ROOT_ID-}"
  supervisor_outer_parent_id="${EWID_SHARED_OUTER_PARENT_ID-}"
  supervisor_outer_lock_id="${EWID_SHARED_OUTER_LOCK_ID-}"
  supervisor_id_lock_id="${EWID_SHARED_ID_LOCK_ID-}"
  if [[ "$supervisor_install_flag" != 1 || "$supervisor_inherited_flag" != 1
    || "$supervisor_fds_ready_flag" != 1 || "$supervisor_operation_flag" != 1
    || ! "$supervisor_run_id" =~ ^[0-9a-f]{32}$
    || ! "$supervisor_app_root_id" =~ ^(0|[1-9][0-9]*):(0|[1-9][0-9]*)$
    || ! "$supervisor_outer_parent_id" =~ ^(0|[1-9][0-9]*):(0|[1-9][0-9]*)$
    || ! "$supervisor_outer_lock_id" =~ ^(0|[1-9][0-9]*):(0|[1-9][0-9]*)$
    || ! "$supervisor_id_lock_id" =~ ^(0|[1-9][0-9]*):(0|[1-9][0-9]*)$
    || "$supervisor_outer_fd" != 7 || "$supervisor_id_fd" != 8
    || "$supervisor_milepost_fd" != 30 || "$supervisor_pilot_fd" != 31
    || ! "$supervisor_milepost_token" =~ ^lock-[1-9][0-9]{0,19}-[0-9a-f]{24}$
    || ! "$supervisor_pilot_token" =~ ^lock-[1-9][0-9]{0,19}-[0-9a-f]{24}$
    || ! "$supervisor_milepost_parent_id" =~ ^[1-9][0-9]*:[1-9][0-9]*$
    || ! "$supervisor_milepost_lock_id" =~ ^[1-9][0-9]*:[1-9][0-9]*$
    || ! "$supervisor_milepost_owner_id" =~ ^[1-9][0-9]*:[1-9][0-9]*$
    || ! "$supervisor_pilot_parent_id" =~ ^[1-9][0-9]*:[1-9][0-9]*$
    || ! "$supervisor_pilot_lock_id" =~ ^[1-9][0-9]*:[1-9][0-9]*$
    || ! "$supervisor_pilot_owner_id" =~ ^[1-9][0-9]*:[1-9][0-9]*$ ]]; then
    printf '%s\n' '{"ok":false,"reason":"supervisor_environment_refused"}'
    exit 64
  fi
  if ! expected_tool_sha="$(/usr/bin/python3 -I -c '
import re,sys
raw=sys.stdin.buffer.read(42)
if re.fullmatch(b"[0-9a-f]{40}\\n",raw) is None:
    raise SystemExit(1)
sys.stdout.write(raw[:-1].decode("ascii"))
')"; then
    printf '%s\n' '{"ok":false,"reason":"tool_revision_frame_refused"}'
    exit 64
  fi
else
  if ! revision_frame="$(/usr/bin/python3 -I -c '
import re,sys
raw=sys.stdin.buffer.read(107)
match=re.fullmatch(b"([0-9a-f]{40})\\n([0-9a-f]{64})\\n",raw)
if match is None:
    raise SystemExit(1)
sys.stdout.write(match.group(1).decode("ascii")+"|"+match.group(2).decode("ascii"))
')"; then
    printf '%s\n' '{"ok":false,"reason":"revision_frame_refused"}'
    exit 64
  fi
  IFS='|' read -r expected_tool_sha expected_readiness_sha256 <<<"$revision_frame"
fi

prove_root_directory() {
  [[ $# -eq 1 ]] || return 1
  local path="$1" metadata kind uid gid mode dev ino resolved
  [[ -d "$path" && ! -L "$path" ]] || return 1
  resolved="$(/usr/bin/readlink -e -- "$path" 2>/dev/null)" || return 1
  [[ "$resolved" == "$path" ]] || return 1
  metadata="$(/usr/bin/stat -c '%F|%u|%g|%a|%d|%i' -- "$path" 2>/dev/null)" || return 1
  IFS='|' read -r kind uid gid mode dev ino <<<"$metadata"
  [[ "$kind" == directory && "$uid" == 0 && "$gid" == 0
    && "$mode" =~ ^[0-7]{3,4}$ && "$dev" =~ ^[0-9]+$ && "$ino" =~ ^[0-9]+$ ]] || return 1
  (( (8#$mode & 0022) == 0 )) || return 1
}

prove_root_ancestry() {
  local path
  for path in / /srv /srv/8west "$APPS_ROOT"; do
    prove_root_directory "$path" || return 1
  done
}

prove_tool_boundary() {
  [[ $# -eq 7 ]] || return 1
  local milepost_root="$1" deploy_root="$2" tool_root="$3"
  local self_path="$4" entry_path="$5" config_source_path="$6" expected_deploy_gid="$7"
  local path metadata kind uid gid mode nlink size resolved
  [[ "$deploy_root" == "$milepost_root/deploy"
    && "$tool_root" == "$deploy_root/feed-config-repair-20260830"
    && "$self_path" == "$tool_root/launcher.sh"
    && "$entry_path" == "$tool_root/Controller.php"
    && "$config_source_path" == "$tool_root/config_source_exec.py"
    && "$expected_deploy_gid" =~ ^(0|[1-9][0-9]*)$ ]] || return 1
  for path in "$milepost_root" "$deploy_root" "$tool_root"; do
    [[ -d "$path" && ! -L "$path" ]] || return 1
    resolved="$(/usr/bin/readlink -e -- "$path" 2>/dev/null)" || return 1
    [[ "$resolved" == "$path" ]] || return 1
  done
  metadata="$(/usr/bin/stat -c '%F|%u|%g|%a' -- "$milepost_root" 2>/dev/null)" || return 1
  IFS='|' read -r kind uid gid mode <<<"$metadata"
  [[ "$kind" == directory && "$uid" == 0 && "$mode" =~ ^[0-7]{3,4}$ ]] || return 1
  (( (8#$mode & 0022) == 0 )) || return 1
  metadata="$(/usr/bin/stat -c '%F|%u|%g|%a' -- "$deploy_root" 2>/dev/null)" || return 1
  IFS='|' read -r kind uid gid mode <<<"$metadata"
  [[ "$kind" == directory && "$uid" == 0 && "$gid" == "$expected_deploy_gid"
    && "$mode" == 750 ]] || return 1
  metadata="$(/usr/bin/stat -c '%F|%u|%g|%a' -- "$tool_root" 2>/dev/null)" || return 1
  IFS='|' read -r kind uid gid mode <<<"$metadata"
  [[ "$kind" == directory && "$uid" == 0 && "$gid" == 0 && "$mode" == 700 ]] || return 1
  for path in "$self_path" "$entry_path" "$config_source_path"; do
    [[ -f "$path" && ! -L "$path" ]] || return 1
    resolved="$(/usr/bin/readlink -e -- "$path" 2>/dev/null)" || return 1
    [[ "$resolved" == "$path" ]] || return 1
    metadata="$(/usr/bin/stat -c '%F|%u|%g|%a|%h|%s' -- "$path" 2>/dev/null)" || return 1
    IFS='|' read -r kind uid gid mode nlink size <<<"$metadata"
    [[ "$kind" == 'regular file' && "$uid" == 0 && "$gid" == 0
      && "$nlink" == 1 && "$size" =~ ^[1-9][0-9]*$ ]] || return 1
    if [[ "$path" == "$self_path" ]]; then
      [[ "$mode" == 700 ]] || return 1
    else
      [[ "$mode" == 600 ]] || return 1
    fi
  done
}

mpdeploy_gid="$(/usr/bin/id -g mpdeploy 2>/dev/null)" || {
  printf '%s\n' '{"ok":false,"reason":"tool_boundary_refused"}'
  exit 1
}
if ! prove_root_ancestry \
  || ! prove_tool_boundary \
    "$MILEPOST_ROOT" "$DEPLOY_ROOT" "$TOOL_ROOT" \
    "$SELF" "$ENTRY" "$CONFIG_SOURCE_EXEC" "$mpdeploy_gid" \
  || [[ ! -x "$PHP" ]]; then
  printf '%s\n' '{"ok":false,"reason":"tool_boundary_refused"}'
  exit 1
fi

# Cross-application lock order is fixed: shared-host ID operation, existing ID deploy,
# then the PHP controller causes atomic to acquire Milepost deploy then pilot.
# This descriptor remains open across exec and for the full controller run.
# After apply exits, the canonical Milepost deploy lock—not this descriptor—
# remains held across the separate browser-acceptance interval. The path already
# exists; even plan mode creates nothing.
lock_named_metadata() {
  local path="$1" resolved
  [[ -f "$path" && ! -L "$path" ]] || return 1
  resolved="$(/usr/bin/readlink -e -- "$path" 2>/dev/null)" || return 1
  [[ "$resolved" == "$path" ]] || return 1
  /usr/bin/stat -c '%F|%u|%g|%a|%h|%s|%d|%i' -- "$path" 2>/dev/null
}

prove_named_empty_lock() {
  local path="$1" metadata
  metadata="$(lock_named_metadata "$path")" || return 1
  [[ "$metadata" =~ ^regular\ empty\ file\|0\|0\|600\|1\|0\|[0-9]+\|[0-9]+$ ]] || return 1
  printf '%s\n' "$metadata"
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

prove_inherited_lock_held() {
  local fd="$1"
  /usr/bin/env -i PATH='/usr/sbin:/usr/bin:/sbin:/bin' LANG=C LC_ALL=C \
    /usr/bin/python3 -I -c '
import os,re,sys
if len(sys.argv) != 2 or re.fullmatch(r"(?:7|8|30|31)",sys.argv[1]) is None:
    raise SystemExit(1)
fd=int(sys.argv[1])
try:
    opened=os.fstat(fd)
    with open(f"/proc/self/fdinfo/{fd}","r",encoding="ascii") as handle:
        lines=[line.rstrip("\n") for line in handle if line.startswith("lock:")]
except (OSError,UnicodeError):
    raise SystemExit(1)
if len(lines) != 1:
    raise SystemExit(1)
match=re.fullmatch(
    r"lock:\s+[0-9]+:\s+FLOCK\s+ADVISORY\s+WRITE\s+[0-9]+\s+"
    r"([0-9a-fA-F]+):([0-9a-fA-F]+):([0-9]+)\s+0\s+EOF",
    lines[0],
)
if (match is None
        or int(match.group(1),16) != os.major(opened.st_dev)
        or int(match.group(2),16) != os.minor(opened.st_dev)
        or int(match.group(3)) != opened.st_ino
        or not os.get_inheritable(fd)):
    raise SystemExit(1)
' "$fd"
}

prove_physical_directory_identity() {
  local path="$1" expected="$2"
  /usr/bin/env -i PATH='/usr/sbin:/usr/bin:/sbin:/bin' LANG=C LC_ALL=C \
    /usr/bin/python3 -I -c '
import os,re,stat,sys
if (len(sys.argv) != 3
        or not os.path.isabs(sys.argv[1])
        or os.path.normpath(sys.argv[1]) != sys.argv[1]
        or re.fullmatch(r"(?:0|[1-9][0-9]*):(?:0|[1-9][0-9]*)",sys.argv[2]) is None):
    raise SystemExit(1)
path,expected=sys.argv[1:]
try:
    named=os.lstat(path)
    fd=os.open(path,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW|os.O_CLOEXEC)
    try:
        opened=os.fstat(fd)
        target=os.readlink(f"/proc/self/fd/{fd}")
    finally:
        os.close(fd)
except OSError:
    raise SystemExit(1)
identity=f"{opened.st_dev}:{opened.st_ino}"
stable=lambda value:(value.st_dev,value.st_ino,value.st_uid,value.st_gid,
                     value.st_mode,value.st_nlink)
if (not stat.S_ISDIR(named.st_mode) or not stat.S_ISDIR(opened.st_mode)
        or named.st_uid != 0 or opened.st_uid != 0
        or stat.S_IMODE(named.st_mode) & 0o022
        or stable(named) != stable(opened) or identity != expected
        or target != path or os.path.realpath(path) != path):
    raise SystemExit(1)
' "$path" "$expected"
}

prove_root_ancestry || {
  printf '%s\n' '{"ok":false,"reason":"shared_host_parent_invalid"}'
  exit 1
}
apps_identity="$(/usr/bin/stat -c '%d|%i' -- "$APPS_ROOT" 2>/dev/null)" || {
  printf '%s\n' '{"ok":false,"reason":"shared_host_parent_invalid"}'
  exit 1
}
id_release_metadata="$(prove_named_empty_lock "$ID_RELEASE_LOCK")" || {
  printf '%s\n' '{"ok":false,"reason":"id_release_lock_invalid"}'
  exit 1
}
id_deploy_metadata="$(prove_named_empty_lock "$ID_DEPLOY_LOCK")" || {
  printf '%s\n' '{"ok":false,"reason":"id_deploy_lock_invalid"}'
  exit 1
}

if [[ "$mode" == 'install-readiness' ]]; then
  # The reviewed ID supervisor is the sole install-time lock owner. It passes
  # its already-held open descriptions as fd 7/fd 8/fd 30/fd 31. fd 7 is used
  # for the shared-host lock only in this readiness path; no PHP config fd is
  # installed. Never reopen or flock them here: doing so can self-deadlock and
  # would create an acquire gap. The fixed helper independently binds marker
  # parent/directory/owner identities and tokens without reopening a marker.
  if ! prove_open_lock "$ID_RELEASE_LOCK" 7 "$id_release_metadata" \
    || ! prove_open_lock "$ID_DEPLOY_LOCK" 8 "$id_deploy_metadata" \
    || ! prove_inherited_lock_held 7 \
    || ! prove_inherited_lock_held 8 \
    || ! prove_inherited_lock_held 30 \
    || ! prove_inherited_lock_held 31 \
    || ! prove_physical_directory_identity "$ID_APP_ROOT" "$supervisor_app_root_id" \
    || ! prove_physical_directory_identity "$APPS_ROOT" "$supervisor_outer_parent_id" \
    || [[ "$supervisor_outer_parent_id" == "$supervisor_app_root_id" ]] \
    || [[ "$(/usr/bin/stat -c '%d:%i' -- "$ID_RELEASE_LOCK" 2>/dev/null)" != "$supervisor_outer_lock_id" ]] \
    || [[ "$(/usr/bin/stat -c '%d:%i' -- "$ID_DEPLOY_LOCK" 2>/dev/null)" != "$supervisor_id_lock_id" ]] \
    || [[ "$(/usr/bin/readlink -- /proc/self/fd/30 2>/dev/null)" != "$MILEPOST_DEPLOY_MARKER" ]] \
    || [[ "$(/usr/bin/readlink -- /proc/self/fd/31 2>/dev/null)" != "$MILEPOST_PILOT_MARKER" ]] \
    || ! prove_root_ancestry \
    || [[ "$(/usr/bin/stat -c '%d|%i' -- "$APPS_ROOT" 2>/dev/null)" != "$apps_identity" ]]; then
      printf '%s\n' '{"ok":false,"reason":"supervisor_lock_proof_invalid"}'
      exit 1
  fi
  supervisor_environment=(
    'PATH=/usr/sbin:/usr/bin:/sbin:/bin'
    'LANG=C'
    'LC_ALL=C'
    "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED=${supervisor_install_flag}"
    "EWID_SHARED_LOCK_INHERITED=${supervisor_inherited_flag}"
    "EWID_SHARED_LOCK_RUN_ID=${supervisor_run_id}"
    "EWID_SHARED_LOCK_FDS_READY=${supervisor_fds_ready_flag}"
    "EWID_SHARED_OPERATION_SUPERVISED=${supervisor_operation_flag}"
    "EWID_SHARED_APP_ROOT_ID=${supervisor_app_root_id}"
    "EWID_SHARED_OUTER_PARENT_ID=${supervisor_outer_parent_id}"
    "EWID_SHARED_OUTER_LOCK_ID=${supervisor_outer_lock_id}"
    "EWID_SHARED_ID_LOCK_ID=${supervisor_id_lock_id}"
    "EWID_SHARED_OUTER_LOCK_FD=${supervisor_outer_fd}"
    "EWID_SHARED_ID_LOCK_FD=${supervisor_id_fd}"
    "EWID_SHARED_MILEPOST_LOCK_FD=${supervisor_milepost_fd}"
    "EWID_SHARED_PILOT_LOCK_FD=${supervisor_pilot_fd}"
    "EWID_SHARED_MILEPOST_TOKEN=${supervisor_milepost_token}"
    "EWID_SHARED_MILEPOST_PARENT_ID=${supervisor_milepost_parent_id}"
    "EWID_SHARED_MILEPOST_LOCK_ID=${supervisor_milepost_lock_id}"
    "EWID_SHARED_MILEPOST_OWNER_ID=${supervisor_milepost_owner_id}"
    "EWID_SHARED_PILOT_TOKEN=${supervisor_pilot_token}"
    "EWID_SHARED_PILOT_PARENT_ID=${supervisor_pilot_parent_id}"
    "EWID_SHARED_PILOT_LOCK_ID=${supervisor_pilot_lock_id}"
    "EWID_SHARED_PILOT_OWNER_ID=${supervisor_pilot_owner_id}"
  )
  readonly -a supervisor_environment
  if ! /usr/bin/env -i "${supervisor_environment[@]}" \
    /usr/bin/python3 -I "$CONFIG_SOURCE_EXEC" supervisor-preflight; then
      printf '%s\n' '{"ok":false,"reason":"supervisor_marker_proof_invalid"}'
      exit 1
  fi
else
  # Operational repair calls acquire the two ID locks themselves in the global
  # order; their Milepost markers are then owned by atomic_ops.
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
fi
unset apps_identity id_release_metadata id_deploy_metadata

if [[ "$mode" == 'install-readiness' ]]; then
  exec /usr/bin/env -i "${supervisor_environment[@]}" \
    /usr/bin/python3 -I "$CONFIG_SOURCE_EXEC" "$mode" "$expected_tool_sha"
fi
exec /usr/bin/env -i \
  PATH='/usr/sbin:/usr/bin:/sbin:/bin' LANG=C LC_ALL=C \
  /usr/bin/python3 -I "$CONFIG_SOURCE_EXEC" "$mode" "$expected_tool_sha" "$expected_readiness_sha256"
