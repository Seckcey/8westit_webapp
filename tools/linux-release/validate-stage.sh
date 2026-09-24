#!/usr/bin/env bash
# Validate a prepared private stage and prove only linux_agent settings changed in its config copy.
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
  || { echo 'linux-release: private stage is missing or unsafe' >&2; exit 1; }

declare source_commit='' base_config_sha256='' staged_config_sha256='' release_manifest_sha256=''
metadata_lines=0
while IFS='=' read -r key value; do
  metadata_lines=$((metadata_lines + 1))
  case "$key" in
    source_commit|base_config_sha256|staged_config_sha256|release_manifest_sha256) printf -v "$key" '%s' "$value" ;;
    *) echo 'linux-release: stage metadata contains an unexpected field' >&2; exit 1 ;;
  esac
done < "$STAGE/stage-metadata"
(( metadata_lines == 4 )) || { echo 'linux-release: stage metadata is incomplete or duplicated' >&2; exit 1; }
[[ "$source_commit" == "$SOURCE_COMMIT" ]] || { echo 'linux-release: stage source commit mismatch' >&2; exit 1; }
for digest in "$base_config_sha256" "$staged_config_sha256" "$release_manifest_sha256"; do
  [[ "$digest" =~ ^[0-9a-f]{64}$ ]] || { echo 'linux-release: malformed stage digest' >&2; exit 1; }
done
[[ "$(sha256sum "$STAGE/linux-agent-release.json" | awk '{print tolower($1)}')" == "$release_manifest_sha256" ]] \
  || { echo 'linux-release: staged release manifest changed' >&2; exit 1; }

bundle_tmp="$(mktemp -d)"
cleanup() { rm -rf -- "$bundle_tmp"; }
trap cleanup EXIT
install -m 0644 -- "$STAGE/linux-agent-release.json" "$bundle_tmp/linux-agent-release.json"
install -m 0644 -- "$STAGE/installers/linux/milepost-agent-amd64.deb" "$bundle_tmp/milepost-agent-amd64.deb"
install -m 0644 -- "$STAGE/installers/linux/milepost-agent-arm64.deb" "$bundle_tmp/milepost-agent-arm64.deb"
"$HERE/validate-bundle.sh" "$bundle_tmp" "$SOURCE_COMMIT" >/dev/null

config_report="$(php "$HERE/release.php" check-config "$STAGE" "$SOURCE_COMMIT" \
  "$BASE_CONFIG" "$STAGE/config/config.php" "$base_config_sha256")"
[[ "$(awk -F '\t' '$1 == "stagedConfigSha256" { print $2 }' <<<"$config_report")" == "$staged_config_sha256" ]] \
  || { echo 'linux-release: staged config changed' >&2; exit 1; }
echo "linux-release: stage valid for $SOURCE_COMMIT"
