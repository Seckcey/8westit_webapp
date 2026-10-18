#!/usr/bin/env bash
# Prepare a private combined-release stage with both binaries and an already-enabled config copy.
# A bundle that also carries the reviewed Westy Companion zip stages it and its manifest beside them.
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
[[ ! -e "$STAGE" && ! -L "$STAGE" ]] || { echo 'mac-release: stage path must not already exist' >&2; exit 1; }
[[ -f "$BASE_CONFIG" && ! -L "$BASE_CONFIG" ]] || { echo 'mac-release: base config is missing or unsafe' >&2; exit 1; }

"$HERE/validate-bundle.sh" "$BUNDLE" "$SOURCE_COMMIT"
mkdir -m 0700 -- "$STAGE"
mkdir -m 0700 -- "$STAGE/config" "$STAGE/installers"
mkdir -m 0750 -- "$STAGE/installers/mac"
install -m 0644 -- "$BUNDLE/milepost-agent-amd64" "$STAGE/installers/mac/milepost-agent-amd64"
install -m 0644 -- "$BUNDLE/milepost-agent-arm64" "$STAGE/installers/mac/milepost-agent-arm64"
install -m 0644 -- "$BUNDLE/mac-agent-release.json" "$STAGE/mac-agent-release.json"
companion_manifest_sha='none'
if [[ -f "$BUNDLE/westy-companion-release.json" ]]; then
  # validate-bundle.sh already proved both companion files against each other and the commit.
  install -m 0644 -- "$BUNDLE/westy-companion.zip" "$STAGE/installers/mac/westy-companion.zip"
  install -m 0644 -- "$BUNDLE/westy-companion-release.json" "$STAGE/westy-companion-release.json"
  companion_manifest_sha="$(sha256sum "$STAGE/westy-companion-release.json" | awk '{print tolower($1)}')"
fi
php "$HERE/release.php" render-config "$BUNDLE" "$SOURCE_COMMIT" "$BASE_CONFIG" "$STAGE/config/config.php"

config_report="$(php "$HERE/release.php" check-config "$STAGE" "$SOURCE_COMMIT" \
  "$BASE_CONFIG" "$STAGE/config/config.php" -)"
base_sha="$(awk -F '\t' '$1 == "baseConfigSha256" { print $2 }' <<<"$config_report")"
staged_sha="$(awk -F '\t' '$1 == "stagedConfigSha256" { print $2 }' <<<"$config_report")"
manifest_sha="$(sha256sum "$STAGE/mac-agent-release.json" | awk '{print tolower($1)}')"
cat > "$STAGE/stage-metadata" <<EOF
source_commit=$SOURCE_COMMIT
base_config_sha256=$base_sha
staged_config_sha256=$staged_sha
release_manifest_sha256=$manifest_sha
companion_manifest_sha256=$companion_manifest_sha
EOF
chmod 0600 "$STAGE/stage-metadata" "$STAGE/config/config.php"

"$HERE/validate-stage.sh" "$STAGE" "$BASE_CONFIG" "$SOURCE_COMMIT"
echo 'mac-release: private combined-release stage prepared; it contains production configuration'
