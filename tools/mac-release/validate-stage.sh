#!/usr/bin/env bash
# Validate a private stage and prove only the reviewed mac_agent pins (both binaries and, when the stage
# carries Westy Companion, its zip) changed in its config copy.
set -euo pipefail
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
STAGE="${1:-}"
BASE_CONFIG="${2:-}"
SOURCE_COMMIT="${3:-}"
[[ -n "$STAGE" && -n "$BASE_CONFIG" && -n "$SOURCE_COMMIT" ]] || {
  echo 'usage: validate-stage.sh <stage-dir> <current-config.php> <source-commit>' >&2
  exit 2
}
[[ -d "$STAGE" && ! -L "$STAGE" && -f "$STAGE/stage-metadata" && ! -L "$STAGE/stage-metadata" ]] \
  || { echo 'mac-release: private stage is missing or unsafe' >&2; exit 1; }
[[ "$(stat -c '%a' -- "$STAGE")" == 700 \
    && "$(stat -c '%a' -- "$STAGE/stage-metadata")" == 600 \
    && "$(stat -c '%a' -- "$STAGE/config/config.php")" == 600 ]] \
  || { echo 'mac-release: stage or staged configuration is not private' >&2; exit 1; }

declare source_commit='' base_config_sha256='' staged_config_sha256='' release_manifest_sha256=''
declare companion_manifest_sha256=''
metadata_lines=0
while IFS='=' read -r key value; do
  metadata_lines=$((metadata_lines + 1))
  case "$key" in
    source_commit|base_config_sha256|staged_config_sha256|release_manifest_sha256|companion_manifest_sha256)
      printf -v "$key" '%s' "$value" ;;
    *) echo 'mac-release: stage metadata contains an unexpected field' >&2; exit 1 ;;
  esac
done < "$STAGE/stage-metadata"
(( metadata_lines == 5 )) || { echo 'mac-release: stage metadata is incomplete or duplicated' >&2; exit 1; }
[[ "$source_commit" == "$SOURCE_COMMIT" ]] || { echo 'mac-release: stage source commit mismatch' >&2; exit 1; }
for digest in "$base_config_sha256" "$staged_config_sha256" "$release_manifest_sha256"; do
  [[ "$digest" =~ ^[0-9a-f]{64}$ ]] || { echo 'mac-release: malformed stage digest' >&2; exit 1; }
done
[[ "$(sha256sum "$STAGE/mac-agent-release.json" | awk '{print tolower($1)}')" == "$release_manifest_sha256" ]] \
  || { echo 'mac-release: staged release manifest changed' >&2; exit 1; }
if [[ "$companion_manifest_sha256" == none ]]; then
  [[ ! -e "$STAGE/westy-companion-release.json" && ! -L "$STAGE/westy-companion-release.json" \
      && ! -e "$STAGE/installers/mac/westy-companion.zip" && ! -L "$STAGE/installers/mac/westy-companion.zip" ]] \
    || { echo 'mac-release: stage carries an unrecorded companion' >&2; exit 1; }
else
  [[ "$companion_manifest_sha256" =~ ^[0-9a-f]{64}$ && -f "$STAGE/westy-companion-release.json" \
      && ! -L "$STAGE/westy-companion-release.json" \
      && "$(sha256sum "$STAGE/westy-companion-release.json" | awk '{print tolower($1)}')" == "$companion_manifest_sha256" ]] \
    || { echo 'mac-release: staged companion manifest changed' >&2; exit 1; }
fi

bundle_tmp="$(mktemp -d)"
cleanup() { rm -rf -- "$bundle_tmp"; }
trap cleanup EXIT
install -m 0644 -- "$STAGE/mac-agent-release.json" "$bundle_tmp/mac-agent-release.json"
install -m 0644 -- "$STAGE/installers/mac/milepost-agent-amd64" "$bundle_tmp/milepost-agent-amd64"
install -m 0644 -- "$STAGE/installers/mac/milepost-agent-arm64" "$bundle_tmp/milepost-agent-arm64"
if [[ "$companion_manifest_sha256" != none ]]; then
  install -m 0644 -- "$STAGE/westy-companion-release.json" "$bundle_tmp/westy-companion-release.json"
  install -m 0644 -- "$STAGE/installers/mac/westy-companion.zip" "$bundle_tmp/westy-companion.zip"
fi
"$HERE/validate-bundle.sh" "$bundle_tmp" "$SOURCE_COMMIT" >/dev/null

config_report="$(php "$HERE/release.php" check-config "$STAGE" "$SOURCE_COMMIT" \
  "$BASE_CONFIG" "$STAGE/config/config.php" "$base_config_sha256")"
[[ "$(awk -F '\t' '$1 == "stagedConfigSha256" { print $2 }' <<<"$config_report")" == "$staged_config_sha256" ]] \
  || { echo 'mac-release: staged config changed' >&2; exit 1; }
echo "mac-release: stage valid for $SOURCE_COMMIT"
