#!/usr/bin/env bash
# Publish a validated stage after the matching protected portal release. Packages move first; config last.
set -euo pipefail
umask 077
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
STAGE="${1:-}"
PORTAL_ROOT="${2:-}"
BACKUP_ROOT="${3:-}"
DEPLOYED_SHA_FILE="${4:-}"
SOURCE_COMMIT="${5:-}"
OPERATION_LOCK="${6:-}"
[[ -n "$STAGE" && -n "$PORTAL_ROOT" && -n "$BACKUP_ROOT" && -n "$DEPLOYED_SHA_FILE" \
    && -n "$SOURCE_COMMIT" && -n "$OPERATION_LOCK" ]] || {
  echo 'usage: publish-stage.sh <stage-dir> <portal-root> <backup-root> <deployed-sha-file> <source-commit> <shared-operation-lock>' >&2
  exit 2
}
for command in chown flock install mv php readlink sha256sum stat; do
  command -v "$command" >/dev/null 2>&1 || { echo "linux-release: $command is required" >&2; exit 1; }
done
[[ "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'linux-release: invalid source commit' >&2; exit 1; }
[[ "$PORTAL_ROOT" == /* && "$BACKUP_ROOT" == /* && "$STAGE" == /* && "$OPERATION_LOCK" == /* ]] \
  || { echo 'linux-release: stage, portal, backup, and lock paths must be absolute' >&2; exit 1; }
[[ "$PORTAL_ROOT" != / && "$BACKUP_ROOT" != / && "$STAGE" != / && "$OPERATION_LOCK" != / ]] \
  || { echo 'linux-release: broad release path refused' >&2; exit 1; }
[[ -d "$PORTAL_ROOT" && ! -L "$PORTAL_ROOT" && -d "$BACKUP_ROOT" && ! -L "$BACKUP_ROOT" ]] \
  || { echo 'linux-release: portal or backup root is missing or unsafe' >&2; exit 1; }
portal_c="$(readlink -f -- "$PORTAL_ROOT")"
backup_c="$(readlink -f -- "$BACKUP_ROOT")"
stage_c="$(readlink -f -- "$STAGE")"
[[ "$portal_c" == "$PORTAL_ROOT" && "$backup_c" == "$BACKUP_ROOT" && "$stage_c" == "$STAGE" ]] \
  || { echo 'linux-release: release paths must be canonical and contain no linked components' >&2; exit 1; }
case "$backup_c/" in "$portal_c/"*) echo 'linux-release: backup root must be outside the portal root' >&2; exit 1 ;; esac
case "$stage_c/" in "$portal_c/"*) echo 'linux-release: stage must be outside the portal root' >&2; exit 1 ;; esac
[[ -f "$DEPLOYED_SHA_FILE" && ! -L "$DEPLOYED_SHA_FILE" ]] \
  || { echo 'linux-release: deployed SHA file is missing or unsafe' >&2; exit 1; }
[[ "$(readlink -f -- "$DEPLOYED_SHA_FILE")" == "$DEPLOYED_SHA_FILE" ]] \
  || { echo 'linux-release: deployed SHA file path contains a linked component' >&2; exit 1; }

require_deployed_sha() {
  [[ "$(tr -d '\n' < "$DEPLOYED_SHA_FILE")" == "$SOURCE_COMMIT" \
      && "$(wc -l < "$DEPLOYED_SHA_FILE" | tr -d ' ')" -le 1 ]] \
    || { echo 'linux-release: protected portal release does not match the package source commit' >&2; exit 1; }
}
require_deployed_sha

live_config="$PORTAL_ROOT/config/config.php"
[[ -f "$live_config" && ! -L "$live_config" ]] || { echo 'linux-release: live config is missing or unsafe' >&2; exit 1; }
[[ -d "$PORTAL_ROOT/config" && ! -L "$PORTAL_ROOT/config" ]] \
  || { echo 'linux-release: config directory is missing or linked' >&2; exit 1; }
"$HERE/validate-stage.sh" "$STAGE" "$live_config" "$SOURCE_COMMIT" >/dev/null

lock="$OPERATION_LOCK"
lock_parent="$(dirname -- "$lock")"
[[ -d "$lock_parent" && ! -L "$lock_parent" && "$(readlink -f -- "$lock_parent")" == "$lock_parent" ]] \
  || { echo 'linux-release: shared operation-lock parent is missing or linked' >&2; exit 1; }
[[ -f "$lock" && ! -L "$lock" && "$(readlink -f -- "$lock")" == "$lock" ]] \
  || { echo 'linux-release: existing shared operation-lock file is missing or linked' >&2; exit 1; }
lock_identity="$(stat -Lc '%d:%i:%u:%g:%a:%h' -- "$lock")"
# Open the existing canonical object without creating, truncating, replacing or unlinking it.
exec 8< "$lock"
[[ "$(stat -Lc '%d:%i:%u:%g:%a:%h' -- /proc/$$/fd/8)" == "$lock_identity" ]] \
  || { echo 'linux-release: shared operation-lock object changed while opening' >&2; exit 1; }
flock -n 8 || { echo 'linux-release: another production operation is active' >&2; exit 1; }
[[ ! -L "$lock" && "$(stat -Lc '%d:%i:%u:%g:%a:%h' -- "$lock")" == "$lock_identity" ]] \
  || { echo 'linux-release: shared operation-lock object changed while acquiring' >&2; exit 1; }
tmp_amd64="$PORTAL_ROOT/installers/linux/.milepost-agent-amd64.deb.$$"
tmp_arm64="$PORTAL_ROOT/installers/linux/.milepost-agent-arm64.deb.$$"
tmp_config="$PORTAL_ROOT/config/.config.php.linux-release.$$"
cleanup() {
  rm -f -- "$tmp_amd64" "$tmp_arm64" "$tmp_config" 2>/dev/null || true
  flock -u 8
  exec 8<&-
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# Re-read both optimistic locks after acquiring the same production-operation lock used by deploys.
require_deployed_sha
"$HERE/validate-stage.sh" "$STAGE" "$live_config" "$SOURCE_COMMIT" >/dev/null

[[ ! -L "$PORTAL_ROOT/installers" ]] || { echo 'linux-release: installers directory is linked' >&2; exit 1; }
install -d -m 0755 -- "$PORTAL_ROOT/installers"
[[ ! -L "$PORTAL_ROOT/installers/linux" ]] || { echo 'linux-release: Linux installer directory is linked' >&2; exit 1; }
install -d -m 0755 -- "$PORTAL_ROOT/installers/linux"
[[ "$(stat -c '%a' -- "$PORTAL_ROOT/installers")" == 755 \
    && "$(stat -c '%a' -- "$PORTAL_ROOT/installers/linux")" == 755 ]] \
  || { echo 'linux-release: installer directories are not service-traversable' >&2; exit 1; }
for target in \
  "$PORTAL_ROOT/installers/linux/milepost-agent-amd64.deb" \
  "$PORTAL_ROOT/installers/linux/milepost-agent-arm64.deb"; do
  [[ ! -L "$target" && ( ! -e "$target" || -f "$target" ) ]] \
    || { echo "linux-release: unsafe live package target: $target" >&2; exit 1; }
done

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
backup="$BACKUP_ROOT/linux-agent-$stamp-$SOURCE_COMMIT"
mkdir -m 0700 -- "$backup"
install -m 0600 -- "$live_config" "$backup/config.php"
for arch in amd64 arm64; do
  target="$PORTAL_ROOT/installers/linux/milepost-agent-$arch.deb"
  [[ ! -f "$target" ]] || install -m 0644 -- "$target" "$backup/milepost-agent-$arch.deb"
done
install -m 0600 -- "$STAGE/stage-metadata" "$backup/stage-metadata"

install -m 0644 -- "$STAGE/installers/linux/milepost-agent-amd64.deb" "$tmp_amd64"
install -m 0644 -- "$STAGE/installers/linux/milepost-agent-arm64.deb" "$tmp_arm64"
install -m "$(stat -c '%a' -- "$live_config")" -- "$STAGE/config/config.php" "$tmp_config"
chown --reference="$live_config" -- "$tmp_amd64" "$tmp_arm64" "$tmp_config"

# A coordinated config/deploy change after preparation must fail before any live rename.
require_deployed_sha
"$HERE/validate-stage.sh" "$STAGE" "$live_config" "$SOURCE_COMMIT" >/dev/null
mv -fT -- "$tmp_amd64" "$PORTAL_ROOT/installers/linux/milepost-agent-amd64.deb"
mv -fT -- "$tmp_arm64" "$PORTAL_ROOT/installers/linux/milepost-agent-arm64.deb"
# Atomic config rename is deliberately last: the endpoint cannot serve either package before both pins exist.
mv -fT -- "$tmp_config" "$live_config"

php "$HERE/release.php" check-config "$STAGE" "$SOURCE_COMMIT" "$backup/config.php" "$live_config" - >/dev/null
cat > "$backup/publish-receipt" <<EOF
source_commit=$SOURCE_COMMIT
published_at_utc=$stamp
config_sha256=$(sha256sum "$live_config" | awk '{print tolower($1)}')
amd64_sha256=$(sha256sum "$PORTAL_ROOT/installers/linux/milepost-agent-amd64.deb" | awk '{print tolower($1)}')
arm64_sha256=$(sha256sum "$PORTAL_ROOT/installers/linux/milepost-agent-arm64.deb" | awk '{print tolower($1)}')
EOF
chmod 0600 "$backup/publish-receipt"
echo "linux-release: published both packages and enabled Linux native agent for $SOURCE_COMMIT"
echo "linux-release: rollback material: $backup"
