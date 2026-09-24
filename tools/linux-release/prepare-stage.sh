#!/usr/bin/env bash
# Prepare a private combined-release stage with both packages and an enabled config copy.
set -euo pipefail
umask 077
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
BUNDLE="${1:-}"
BASE_CONFIG="${2:-}"
SOURCE_COMMIT="${3:-}"
STAGE="${4:-}"
[[ -n "$BUNDLE" && -n "$BASE_CONFIG" && -n "$SOURCE_COMMIT" && -n "$STAGE" ]] || {
  echo 'usage: prepare-stage.sh <bundle-dir> <current-config.php> <source-commit> <new-stage-dir>' >&2
  exit 2
}
[[ ! -e "$STAGE" && ! -L "$STAGE" ]] || { echo 'linux-release: stage path must not already exist' >&2; exit 1; }
[[ -f "$BASE_CONFIG" && ! -L "$BASE_CONFIG" ]] || { echo 'linux-release: base config is missing or unsafe' >&2; exit 1; }

"$HERE/validate-bundle.sh" "$BUNDLE" "$SOURCE_COMMIT"
mkdir -m 0700 -- "$STAGE"
mkdir -m 0700 -- "$STAGE/config" "$STAGE/installers"
mkdir -m 0750 -- "$STAGE/installers/linux"
install -m 0644 -- "$BUNDLE/milepost-agent-amd64.deb" "$STAGE/installers/linux/milepost-agent-amd64.deb"
install -m 0644 -- "$BUNDLE/milepost-agent-arm64.deb" "$STAGE/installers/linux/milepost-agent-arm64.deb"
install -m 0644 -- "$BUNDLE/linux-agent-release.json" "$STAGE/linux-agent-release.json"
php "$HERE/release.php" render-config "$BUNDLE" "$SOURCE_COMMIT" "$BASE_CONFIG" "$STAGE/config/config.php"

config_report="$(php "$HERE/release.php" check-config "$STAGE" "$SOURCE_COMMIT" \
  "$BASE_CONFIG" "$STAGE/config/config.php" -)"
base_sha="$(awk -F '\t' '$1 == "baseConfigSha256" { print $2 }' <<<"$config_report")"
staged_sha="$(awk -F '\t' '$1 == "stagedConfigSha256" { print $2 }' <<<"$config_report")"
manifest_sha="$(sha256sum "$STAGE/linux-agent-release.json" | awk '{print tolower($1)}')"
cat > "$STAGE/stage-metadata" <<EOF
source_commit=$SOURCE_COMMIT
base_config_sha256=$base_sha
staged_config_sha256=$staged_sha
release_manifest_sha256=$manifest_sha
EOF
chmod 0600 "$STAGE/stage-metadata" "$STAGE/config/config.php"

"$HERE/validate-stage.sh" "$STAGE" "$BASE_CONFIG" "$SOURCE_COMMIT"
echo 'linux-release: private combined-release stage prepared; it contains production configuration'
