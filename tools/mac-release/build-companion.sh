#!/bin/bash
# Run on a controlled Mac with the Xcode command-line tools. Builds Westy Companion for Mac 0.1 from the
# reviewed source commit and writes the westy-companion.zip that installers/mac expects plus a public
# manifest. With no identity it is ad-hoc signed, like the agent binaries; installers trust it through
# the release pin. With a Developer ID Application identity and a notarytool keychain profile it is
# also signed with the hardened runtime, notarized and stapled, and a private receipt is written.
# The repository stores no Apple credentials.
set -euo pipefail
umask 022
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
ROOT="$(cd "$HERE/../.." && pwd -P)"
SOURCE_COMMIT="${1:-}"
OUT="${2:-}"
IDENTITY="${3:-}"
KEYCHAIN_PROFILE="${4:-}"
[[ -n "$SOURCE_COMMIT" && -n "$OUT" && ( -z "$IDENTITY" || -n "$KEYCHAIN_PROFILE" ) ]] || {
  echo 'usage: build-companion.sh <source-commit> <new-output-dir> [<Developer-ID-Application-identity> <notarytool-keychain-profile>]' >&2
  exit 2
}
[[ "$(uname -s)" == Darwin ]] || { echo 'mac-release: building Westy Companion requires macOS' >&2; exit 1; }
[[ "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'mac-release: invalid source commit' >&2; exit 1; }
[[ ! -e "$OUT" && ! -L "$OUT" ]] || { echo 'mac-release: output path must not already exist' >&2; exit 1; }
if [[ -n "$IDENTITY" ]]; then
  case "$IDENTITY" in 'Developer ID Application:'*) ;; *) echo 'mac-release: the identity must be a Developer ID Application identity' >&2; exit 1;; esac
fi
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
if [[ -z "$IDENTITY" ]]; then
  codesign --force --deep --sign - "$APP"
  codesign --verify --strict --deep --verbose=2 "$APP"
  team_id=ad-hoc
else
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
fi

ditto -c -k --sequesterRsrc --keepParent "$APP" "$OUT/westy-companion.zip"
# The manifest names the version actually built; release.php decides which version may be published.
version="$(plutil -extract CFBundleShortVersionString raw "$APP/Contents/Info.plist")"
sha="$(shasum -a 256 "$OUT/westy-companion.zip" | awk '{print tolower($1)}')"
bytes="$(stat -f '%z' "$OUT/westy-companion.zip")"
cat > "$OUT/westy-companion-release.json" <<JSON
{
  "kind": "westy-companion-mac-release",
  "schemaVersion": "1.0.0",
  "sourceCommit": "$SOURCE_COMMIT",
  "companionVersion": "$version",
  "bundleIdentifier": "com.8westit.westy-companion",
  "teamIdentifier": "$team_id",
  "file": "westy-companion.zip",
  "sha256": "$sha",
  "bytes": $bytes
}
JSON
if [[ "$team_id" == ad-hoc ]]; then
  echo "mac-release: Westy Companion built and ad-hoc signed (not notarized)"
else
  echo "mac-release: Westy Companion signed, notarized and stapled (Team ID $team_id)"
  echo "mac-release: keep notarization-receipt.private.json private; it is not part of the release"
fi
echo "mac-release: copy westy-companion.zip and westy-companion-release.json into the agent bundle before prepare-stage.sh (digest $sha)"
