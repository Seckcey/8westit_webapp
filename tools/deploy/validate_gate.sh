#!/usr/bin/env bash
# Milepost deploy — fail-closed PRE-approval gate (Phase 1E), run in the validation job (NO secrets).
# Passes ONLY when: the run is on refs/heads/main; expected_sha is 40-hex and equals github.sha; github.sha
# is the current tip of origin/main; and the LATEST completed PUSH-event run of .github/workflows/ci.yml
# for that SHA concluded success (a newer failed run after an older success refuses). Untrusted inputs
# arrive via the environment (validated as 40-hex) and are never interpolated into a shell string.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

: "${GITHUB_REF:?}"; : "${GITHUB_SHA:?}"; : "${GITHUB_REPOSITORY:?}"; : "${GH_TOKEN:?}"
: "${EXPECTED_SHA:?}"; : "${EXPECTED_CURRENT_SHA:?}"

[[ "$GITHUB_REF" == "refs/heads/main" ]] || { echo "REFUSED: must run from refs/heads/main (got $GITHUB_REF)"; exit 1; }
[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_sha is not a 40-hex commit"; exit 1; }
[[ "$EXPECTED_CURRENT_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_current_sha is not a 40-hex commit"; exit 1; }
[[ "$EXPECTED_SHA" == "$GITHUB_SHA" ]] || { echo "REFUSED: expected_sha != github.sha (this workflow deploys github.sha only)"; exit 1; }

# Resolve the current main tip via the authenticated REST API (the checkout uses persist-credentials:false,
# so `git fetch` cannot authenticate to a private repo). No git remotes/credentials are touched.
TIP="$(mp_get_remote_main_tip "$GITHUB_REPOSITORY")" || { echo "REFUSED: could not resolve the current main tip via the GitHub API"; exit 1; }
[[ "$TIP" == "$GITHUB_SHA" ]] || { echo "REFUSED: github.sha ($GITHUB_SHA) is not the current tip of origin/main ($TIP)"; exit 1; }

# The LATEST completed push-event ci.yml run for this SHA must be success.
mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$GITHUB_SHA"

echo "GATE OK: main tip $GITHUB_SHA has a green latest push-CI run; expected_current=$EXPECTED_CURRENT_SHA"
