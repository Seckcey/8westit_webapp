#!/usr/bin/env bash
# Publish a validated stage after the matching protected portal release. Binaries (and a staged Westy
# Companion zip) move first; config last.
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
  command -v "$command" >/dev/null 2>&1 || { echo "mac-release: $command is required" >&2; exit 1; }
done
[[ "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'mac-release: invalid source commit' >&2; exit 1; }
[[ "$PORTAL_ROOT" == /* && "$BACKUP_ROOT" == /* && "$STAGE" == /* && "$OPERATION_LOCK" == /* ]] \
  || { echo 'mac-release: stage, portal, backup, and lock paths must be absolute' >&2; exit 1; }
[[ "$PORTAL_ROOT" != / && "$BACKUP_ROOT" != / && "$STAGE" != / && "$OPERATION_LOCK" != / ]] \
  || { echo 'mac-release: broad release path refused' >&2; exit 1; }
[[ -d "$PORTAL_ROOT" && ! -L "$PORTAL_ROOT" && -d "$BACKUP_ROOT" && ! -L "$BACKUP_ROOT" ]] \
  || { echo 'mac-release: portal or backup root is missing or unsafe' >&2; exit 1; }
portal_c="$(readlink -f -- "$PORTAL_ROOT")"
backup_c="$(readlink -f -- "$BACKUP_ROOT")"
stage_c="$(readlink -f -- "$STAGE")"
[[ "$portal_c" == "$PORTAL_ROOT" && "$backup_c" == "$BACKUP_ROOT" && "$stage_c" == "$STAGE" ]] \
  || { echo 'mac-release: release paths must be canonical and contain no linked components' >&2; exit 1; }
case "$backup_c/" in "$portal_c/"*) echo 'mac-release: backup root must be outside the portal root' >&2; exit 1 ;; esac
case "$stage_c/" in "$portal_c/"*) echo 'mac-release: stage must be outside the portal root' >&2; exit 1 ;; esac
[[ -f "$DEPLOYED_SHA_FILE" && ! -L "$DEPLOYED_SHA_FILE" ]] \
  || { echo 'mac-release: deployed SHA file is missing or unsafe' >&2; exit 1; }
[[ "$(readlink -f -- "$DEPLOYED_SHA_FILE")" == "$DEPLOYED_SHA_FILE" ]] \
  || { echo 'mac-release: deployed SHA file path contains a linked component' >&2; exit 1; }

require_deployed_sha() {
  [[ "$(tr -d '\n' < "$DEPLOYED_SHA_FILE")" == "$SOURCE_COMMIT" \
      && "$(wc -l < "$DEPLOYED_SHA_FILE" | tr -d ' ')" -le 1 ]] \
    || { echo 'mac-release: protected portal release does not match the binary source commit' >&2; exit 1; }
}
require_deployed_sha

live_config="$PORTAL_ROOT/config/config.php"
[[ -f "$live_config" && ! -L "$live_config" ]] || { echo 'mac-release: live config is missing or unsafe' >&2; exit 1; }
[[ -d "$PORTAL_ROOT/config" && ! -L "$PORTAL_ROOT/config" ]] \
  || { echo 'mac-release: config directory is missing or linked' >&2; exit 1; }
"$HERE/validate-stage.sh" "$STAGE" "$live_config" "$SOURCE_COMMIT" >/dev/null

lock="$OPERATION_LOCK"
lock_parent="$(dirname -- "$lock")"
[[ -d "$lock_parent" && ! -L "$lock_parent" && "$(readlink -f -- "$lock_parent")" == "$lock_parent" ]] \
  || { echo 'mac-release: shared operation-lock parent is missing or linked' >&2; exit 1; }
[[ -f "$lock" && ! -L "$lock" && "$(readlink -f -- "$lock")" == "$lock" ]] \
  || { echo 'mac-release: existing shared operation-lock file is missing or linked' >&2; exit 1; }
lock_identity="$(stat -Lc '%d:%i:%u:%g:%a:%h' -- "$lock")"
# Open the existing canonical object without creating, truncating, replacing or unlinking it.
exec 8< "$lock"
[[ "$(stat -Lc '%d:%i:%u:%g:%a:%h' -- /proc/$$/fd/8)" == "$lock_identity" ]] \
  || { echo 'mac-release: shared operation-lock object changed while opening' >&2; exit 1; }
flock -n 8 || { echo 'mac-release: another production operation is active' >&2; exit 1; }
[[ ! -L "$lock" && "$(stat -Lc '%d:%i:%u:%g:%a:%h' -- "$lock")" == "$lock_identity" ]] \
  || { echo 'mac-release: shared operation-lock object changed while acquiring' >&2; exit 1; }
tmp_amd64="$PORTAL_ROOT/installers/mac/.milepost-agent-amd64.$$"
tmp_arm64="$PORTAL_ROOT/installers/mac/.milepost-agent-arm64.$$"
tmp_config="$PORTAL_ROOT/config/.config.php.mac-release.$$"
tmp_companion="$PORTAL_ROOT/installers/mac/.westy-companion.zip.$$"
companion_staged=0
[[ ! -f "$STAGE/westy-companion-release.json" ]] || companion_staged=1
cleanup() {
  rm -f -- "$tmp_amd64" "$tmp_arm64" "$tmp_config" "$tmp_companion" 2>/dev/null || true
  flock -u 8
  exec 8<&-
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# Re-read both optimistic locks after acquiring the production-operation lock shared with deploys.
require_deployed_sha
"$HERE/validate-stage.sh" "$STAGE" "$live_config" "$SOURCE_COMMIT" >/dev/null

[[ ! -L "$PORTAL_ROOT/installers" ]] || { echo 'mac-release: installers directory is linked' >&2; exit 1; }
install -d -m 0755 -- "$PORTAL_ROOT/installers"
[[ ! -L "$PORTAL_ROOT/installers/mac" ]] || { echo 'mac-release: Mac installer directory is linked' >&2; exit 1; }
install -d -m 0755 -- "$PORTAL_ROOT/installers/mac"
[[ "$(stat -c '%a' -- "$PORTAL_ROOT/installers")" == 755 \
    && "$(stat -c '%a' -- "$PORTAL_ROOT/installers/mac")" == 755 ]] \
  || { echo 'mac-release: installer directories are not service-traversable' >&2; exit 1; }
for target in \
  "$PORTAL_ROOT/installers/mac/milepost-agent-amd64" \
  "$PORTAL_ROOT/installers/mac/milepost-agent-arm64" \
  "$PORTAL_ROOT/installers/mac/westy-companion.zip"; do
  [[ ! -L "$target" && ( ! -e "$target" || -f "$target" ) ]] \
    || { echo "mac-release: unsafe live binary target: $target" >&2; exit 1; }
done

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
backup="$BACKUP_ROOT/mac-agent-$stamp-$SOURCE_COMMIT"
mkdir -m 0700 -- "$backup"
install -m 0600 -- "$live_config" "$backup/config.php"
for arch in amd64 arm64; do
  target="$PORTAL_ROOT/installers/mac/milepost-agent-$arch"
  [[ ! -f "$target" ]] || install -m 0644 -- "$target" "$backup/milepost-agent-$arch"
done
install -m 0600 -- "$STAGE/stage-metadata" "$backup/stage-metadata"
install -m 0600 -- "$STAGE/mac-agent-release.json" "$backup/mac-agent-release.json"
live_companion="$PORTAL_ROOT/installers/mac/westy-companion.zip"
if [[ "$companion_staged" == 1 ]]; then
  [[ ! -f "$live_companion" ]] || install -m 0644 -- "$live_companion" "$backup/westy-companion.zip"
  install -m 0600 -- "$STAGE/westy-companion-release.json" "$backup/westy-companion-release.json"
fi

install -m 0644 -- "$STAGE/installers/mac/milepost-agent-amd64" "$tmp_amd64"
install -m 0644 -- "$STAGE/installers/mac/milepost-agent-arm64" "$tmp_arm64"
install -m "$(stat -c '%a' -- "$live_config")" -- "$STAGE/config/config.php" "$tmp_config"
chown --reference="$live_config" -- "$tmp_amd64" "$tmp_arm64" "$tmp_config"
if [[ "$companion_staged" == 1 ]]; then
  install -m 0644 -- "$STAGE/installers/mac/westy-companion.zip" "$tmp_companion"
  chown --reference="$live_config" -- "$tmp_companion"
fi

# A coordinated config/deploy change after preparation must fail before any live rename.
require_deployed_sha
"$HERE/validate-stage.sh" "$STAGE" "$live_config" "$SOURCE_COMMIT" >/dev/null
mv -fT -- "$tmp_amd64" "$PORTAL_ROOT/installers/mac/milepost-agent-amd64"
mv -fT -- "$tmp_arm64" "$PORTAL_ROOT/installers/mac/milepost-agent-arm64"
[[ "$companion_staged" != 1 ]] || mv -fT -- "$tmp_companion" "$live_companion"
# Atomic config rename is deliberately last: the endpoint cannot advertise new pins before both binaries exist.
mv -fT -- "$tmp_config" "$live_config"

php "$HERE/release.php" check-config "$STAGE" "$SOURCE_COMMIT" "$backup/config.php" "$live_config" - >/dev/null
cat > "$backup/publish-receipt" <<EOF
source_commit=$SOURCE_COMMIT
agent_version=0.6.0
published_at_utc=$stamp
config_sha256=$(sha256sum "$live_config" | awk '{print tolower($1)}')
amd64_sha256=$(sha256sum "$PORTAL_ROOT/installers/mac/milepost-agent-amd64" | awk '{print tolower($1)}')
arm64_sha256=$(sha256sum "$PORTAL_ROOT/installers/mac/milepost-agent-arm64" | awk '{print tolower($1)}')
companion_sha256=$(if [[ "$companion_staged" == 1 ]]; then sha256sum "$live_companion" | awk '{print tolower($1)}'; else echo none; fi)
EOF
chmod 0600 "$backup/publish-receipt"
echo "mac-release: published both macOS 0.6.0 binaries for $SOURCE_COMMIT"
echo "mac-release: rollback material: $backup"
