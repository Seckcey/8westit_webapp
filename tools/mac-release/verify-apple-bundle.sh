#!/bin/bash
# Verify Developer ID signatures and Gatekeeper policy on the controlled Mac before publication.
set -euo pipefail
export LC_ALL=C
BUNDLE="${1:-}"; EXPECTED_TEAM_ID="${2:-}"
[[ -n "$BUNDLE" && "$EXPECTED_TEAM_ID" =~ ^[A-Z0-9]{10}$ ]] || { echo 'usage: verify-apple-bundle.sh <signed-bundle> <expected-team-id>' >&2; exit 2; }
[[ "$(uname -s)" == Darwin ]] || { echo 'mac-release: Apple verification requires macOS' >&2; exit 1; }
for arch in amd64 arm64; do
  binary="$BUNDLE/milepost-agent-$arch"
  codesign --verify --strict --verbose=2 "$binary"
  team_id="$(codesign -dvv "$binary" 2>&1 | awk -F= '$1 == "TeamIdentifier" {print $2}')"
  [[ "$team_id" == "$EXPECTED_TEAM_ID" ]] || { echo "mac-release: $arch TeamIdentifier mismatch" >&2; exit 1; }
  spctl --assess --type execute --verbose=2 "$binary"
done
echo 'mac-release: Developer ID signatures, team identity, and current Gatekeeper policy accepted both binaries'
