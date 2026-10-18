#!/bin/bash
# Run only on a controlled Mac signing host. Builds Westy Companion for Mac 0.1 from the reviewed source
# commit, signs it with Developer ID (hardened runtime), notarizes and staples it, then writes the
# westy-companion.zip that installers/mac expects plus a public manifest and a private receipt.
# The repository stores no Apple credentials; this path is unsupported unless the operator supplies a
# real Developer ID Application identity and an existing notarytool keychain profile on that host.
set -euo pipefail
umask 022
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
ROOT="$(cd "$HERE/../.." && pwd -P)"
SOURCE_COMMIT="${1:-}"
OUT="${2:-}"
IDENTITY="${3:-}"
KEYCHAIN_PROFILE="${4:-}"
[[ -n "$SOURCE_COMMIT" && -n "$OUT" && -n "$IDENTITY" && -n "$KEYCHAIN_PROFILE" ]] || {
  echo 'usage: build-companion.sh <source-commit> <new-output-dir> <Developer-ID-Application-identity> <notarytool-keychain-profile>' >&2
  echo 'mac-release: Apple signing is unsupported without operator-supplied credentials; none are stored in this repository' >&2
  exit 2
}
[[ "$(uname -s)" == Darwin ]] || { echo 'mac-release: building Westy Companion requires macOS' >&2; exit 1; }
[[ "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'mac-release: invalid source commit' >&2; exit 1; }
[[ ! -e "$OUT" && ! -L "$OUT" ]] || { echo 'mac-release: output path must not already exist' >&2; exit 1; }
case "$IDENTITY" in 'Developer ID Application:'*) ;; *) echo 'mac-release: a Developer ID Application identity is required' >&2; exit 1;; esac
for command in codesign ditto git plutil shasum spctl stat xcrun; do
  command -v "$command" >/dev/null 2>&1 || { echo "mac-release: $command is required" >&2; exit 1; }
done

cd "$ROOT"
[[ "$(git rev-parse HEAD)" == "$SOURCE_COMMIT" ]] \
  || { echo 'mac-release: checkout HEAD is not the reviewed release commit' >&2; exit 1; }
RELEASE_PATHS=(agent-mac/companion agent/WestyDesktop/Branding tools/mac-release)
[[ -z "$(git status --porcelain=v1 --untracked-files=all -- "${RELEASE_PATHS[@]}")" ]] \
  || { echo 'mac-release: companion or release tooling has tracked or untracked source changes' >&2; exit 1; }

mkdir -m 0755 -- "$OUT"
"$ROOT/agent-mac/companion/build-app.sh" "$OUT/unsigned"
APP="$OUT/Westy Companion.app"
ditto "$OUT/unsigned/Westy Companion.app" "$APP"
codesign --force --options runtime --timestamp --sign "$IDENTITY" "$APP"
codesign --verify --strict --deep --verbose=2 "$APP"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
ditto -c -k --keepParent "$APP" "$WORK/notarize.zip"
RECEIPT="$OUT/notarization-receipt.private.json"
xcrun notarytool submit "$WORK/notarize.zip" --keychain-profile "$KEYCHAIN_PROFILE" --wait --output-format json > "$RECEIPT"
chmod 0600 "$RECEIPT"
[[ "$(plutil -extract status raw "$RECEIPT")" == Accepted ]] \
  || { echo 'mac-release: Apple notarization was not accepted; inspect the private receipt/log' >&2; exit 1; }
xcrun stapler staple "$APP"
xcrun stapler validate "$APP"
spctl --assess --type execute --verbose=2 "$APP"
team_id="$(codesign -dvv "$APP" 2>&1 | awk -F= '$1 == "TeamIdentifier" {print $2}')"
[[ "$team_id" =~ ^[A-Z0-9]{10}$ ]] || { echo 'mac-release: signed app has no Team ID' >&2; exit 1; }

ditto -c -k --sequesterRsrc --keepParent "$APP" "$OUT/westy-companion.zip"
sha="$(shasum -a 256 "$OUT/westy-companion.zip" | awk '{print tolower($1)}')"
bytes="$(stat -f '%z' "$OUT/westy-companion.zip")"
cat > "$OUT/westy-companion-release.json" <<JSON
{
  "kind": "westy-companion-mac-release",
  "schemaVersion": "1.0.0",
  "sourceCommit": "$SOURCE_COMMIT",
  "companionVersion": "0.1.0",
  "bundleIdentifier": "com.8westit.westy-companion",
  "teamIdentifier": "$team_id",
  "file": "westy-companion.zip",
  "sha256": "$sha",
  "bytes": $bytes
}
JSON
echo "mac-release: Westy Companion signed, notarized and stapled (Team ID $team_id)"
echo "mac-release: copy westy-companion.zip and westy-companion-release.json into the signed agent bundle before prepare-stage.sh (digest $sha)"
echo "mac-release: keep notarization-receipt.private.json private; it is not part of the release"
