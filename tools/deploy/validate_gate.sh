#!/usr/bin/env bash
# Milepost deploy — fail-closed PRE-approval gate (Phase 1E; adopt branch added in Phase 1E.2), run in the
# validation job (NO secrets). Passes ONLY when: the run is on refs/heads/main; both SHAs are 40-hex;
# github.sha is the current tip of origin/main; and the LATEST completed PUSH-event run of ci.yml for the
# gated SHA concluded success (a newer failed run after an older success refuses). Untrusted inputs arrive
# via the environment (validated as 40-hex) and are never interpolated into a shell string.
#
# audit/deploy/migrate: expected_sha must EQUAL github.sha. Migrate packages only one protected database
#                       migration, but it is held to the same current-main-tip + latest-green-CI gate.
# adopt       : a STATE-ONLY first-EC2 bootstrap that records the accepted production SHA — which is
#               legitimately BEHIND the main tip — so it requires expected_sha == expected_current_sha
#               (a no-op release, no code delta) instead. The receiver still writes state only if the live
#               tree byte-matches that SHA's baseline, and the adopt confirmation phrase is still required.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

: "${GITHUB_REF:?}"; : "${GITHUB_SHA:?}"; : "${GITHUB_REPOSITORY:?}"; : "${GH_TOKEN:?}"
: "${EXPECTED_SHA:?}"; : "${EXPECTED_CURRENT_SHA:?}"
MODE="${MP_DEPLOY_MODE:-deploy}"

[[ "$GITHUB_REF" == "refs/heads/main" ]] || { echo "REFUSED: must run from refs/heads/main (got $GITHUB_REF)"; exit 1; }
[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_sha is not a 40-hex commit"; exit 1; }
[[ "$EXPECTED_CURRENT_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_current_sha is not a 40-hex commit"; exit 1; }

# Resolve the current main tip via the authenticated REST API (the checkout uses persist-credentials:false,
# so `git fetch` cannot authenticate to a private repo). No git remotes/credentials are touched.
TIP="$(mp_get_remote_main_tip "$GITHUB_REPOSITORY")" || { echo "REFUSED: could not resolve the current main tip via the GitHub API"; exit 1; }
[[ "$TIP" == "$GITHUB_SHA" ]] || { echo "REFUSED: github.sha ($GITHUB_SHA) is not the current tip of origin/main ($TIP)"; exit 1; }

if [[ "$MODE" == "adopt" ]]; then
  # ADOPT is state-only: the gated SHA is the deployable baseline itself (target == expected_current).
  [[ "$EXPECTED_SHA" == "$EXPECTED_CURRENT_SHA" ]] \
    || { echo "REFUSED: adopt requires expected_sha == expected_current_sha (state-only bootstrap, no code delta)"; exit 1; }
  # The SHA being adopted must have had a green latest push-event CI run (proving it is real, built history).
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$EXPECTED_SHA"
  echo "GATE OK (adopt): $EXPECTED_SHA has a green latest push-CI run; recording state only (main tip $GITHUB_SHA)"
elif [[ "$MODE" == "audit" || "$MODE" == "deploy" || "$MODE" == "migrate" ]]; then
  # AUDIT / DEPLOY release github.sha; MIGRATE packages one protected migration from github.sha only.
  [[ "$EXPECTED_SHA" == "$GITHUB_SHA" ]] || { echo "REFUSED: expected_sha != github.sha (this workflow deploys github.sha only)"; exit 1; }
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$GITHUB_SHA"
  echo "GATE OK ($MODE): main tip $GITHUB_SHA has a green latest push-CI run; expected_current=$EXPECTED_CURRENT_SHA"
else
  echo "REFUSED: unknown deployment mode '$MODE'"
  exit 1
fi
