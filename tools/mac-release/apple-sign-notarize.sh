#!/bin/bash
# Run only on a controlled Mac signing host. Produces a signed bundle and private notarization receipt.
# The repository stores no Apple credentials; this optional path is unsupported unless the operator supplies
# a real Developer ID Application identity and an existing notarytool keychain profile on that host.
set -euo pipefail
umask 077
export LC_ALL=C

UNSIGNED="${1:-}"
SIGNED="${2:-}"
EVIDENCE="${3:-}"
IDENTITY="${4:-}"
KEYCHAIN_PROFILE="${5:-}"
[[ -n "$UNSIGNED" && -n "$SIGNED" && -n "$EVIDENCE" && -n "$IDENTITY" && -n "$KEYCHAIN_PROFILE" ]] || {
  echo 'usage: apple-sign-notarize.sh <unsigned-bundle> <new-signed-bundle> <new-private-receipt.json> <Developer-ID-Application-identity> <notarytool-keychain-profile>' >&2
  echo 'mac-release: Apple signing is unsupported without operator-supplied credentials; none are stored in this repository' >&2
  exit 2
}
[[ "$(uname -s)" == Darwin ]] || { echo 'mac-release: Apple signing requires macOS' >&2; exit 1; }
[[ -d "$UNSIGNED" && ! -L "$UNSIGNED" && ! -e "$SIGNED" && ! -e "$EVIDENCE" ]] \
  || { echo 'mac-release: unsafe input or output path' >&2; exit 1; }
for command in codesign ditto plutil shasum stat xcrun; do command -v "$command" >/dev/null || { echo "mac-release: $command is required" >&2; exit 1; }; done
case "$IDENTITY" in 'Developer ID Application:'*) ;; *) echo 'mac-release: a Developer ID Application identity is required' >&2; exit 1;; esac

source_commit="$(plutil -extract sourceCommit raw "$UNSIGNED/mac-agent-release.json")"
[[ "$source_commit" =~ ^[0-9a-f]{40}$ ]] || { echo 'mac-release: invalid source commit' >&2; exit 1; }
[[ "$(plutil -extract agentVersion raw "$UNSIGNED/mac-agent-release.json")" == 0.6.0 ]] \
  || { echo 'mac-release: expected agent 0.6.0 bundle' >&2; exit 1; }

mkdir -m 0700 "$SIGNED"
for arch in amd64 arm64; do
  install -m 0755 "$UNSIGNED/milepost-agent-$arch" "$SIGNED/milepost-agent-$arch"
  codesign --force --options runtime --timestamp --sign "$IDENTITY" "$SIGNED/milepost-agent-$arch"
  codesign --verify --strict --verbose=2 "$SIGNED/milepost-agent-$arch"
done

archive="$(mktemp -d)/milepost-agent-0.6.0.zip"
cleanup() { rm -rf "$(dirname "$archive")"; }
trap cleanup EXIT
ditto -c -k --sequesterRsrc "$SIGNED" "$archive"
xcrun notarytool submit "$archive" --keychain-profile "$KEYCHAIN_PROFILE" --wait --output-format json > "$EVIDENCE"
[[ "$(plutil -extract status raw "$EVIDENCE")" == Accepted ]] \
  || { echo 'mac-release: Apple notarization was not accepted; inspect the private receipt/log' >&2; exit 1; }

sha_amd64="$(shasum -a 256 "$SIGNED/milepost-agent-amd64" | awk '{print tolower($1)}')"
sha_arm64="$(shasum -a 256 "$SIGNED/milepost-agent-arm64" | awk '{print tolower($1)}')"
bytes_amd64="$(stat -f '%z' "$SIGNED/milepost-agent-amd64")"
bytes_arm64="$(stat -f '%z' "$SIGNED/milepost-agent-arm64")"
cat > "$SIGNED/mac-agent-release.json" <<JSON
{
  "kind": "milepost-mac-agent-release",
  "schemaVersion": "1.0.0",
  "sourceCommit": "$source_commit",
  "agentVersion": "0.6.0",
  "artifacts": [
    {"architecture":"amd64","file":"milepost-agent-amd64","format":"mach-o-64","cpu":"x86_64","sha256":"$sha_amd64","bytes":$bytes_amd64},
    {"architecture":"arm64","file":"milepost-agent-arm64","format":"mach-o-64","cpu":"arm64","sha256":"$sha_arm64","bytes":$bytes_arm64}
  ]
}
JSON
chmod 0644 "$SIGNED/mac-agent-release.json"
echo "mac-release: signed both binaries and received an Accepted notarization result"
echo "mac-release: this raw-binary workflow does not staple a ticket; keep the receipt private and verify Gatekeeper online on the pilot Mac"
