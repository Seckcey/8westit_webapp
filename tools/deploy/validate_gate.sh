#!/usr/bin/env bash
# Milepost deploy — fail-closed pre-deploy gate (Phase 1E), run in the validation job (NO secrets).
# Passes ONLY when: the run is on refs/heads/main; expected_sha is 40-hex and equals github.sha; github.sha
# is the current tip of origin/main; and an exact PUSH-event run of .github/workflows/ci.yml for that SHA
# concluded success. Untrusted inputs arrive via the environment (validated as 40-hex) and are never
# interpolated into a shell string.
set -euo pipefail
: "${GITHUB_REF:?}"; : "${GITHUB_SHA:?}"; : "${GITHUB_REPOSITORY:?}"; : "${GH_TOKEN:?}"
: "${EXPECTED_SHA:?}"; : "${EXPECTED_CURRENT_SHA:?}"

[[ "$GITHUB_REF" == "refs/heads/main" ]] || { echo "REFUSED: must run from refs/heads/main (got $GITHUB_REF)"; exit 1; }
[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_sha is not a 40-hex commit"; exit 1; }
[[ "$EXPECTED_CURRENT_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_current_sha is not a 40-hex commit"; exit 1; }
[[ "$EXPECTED_SHA" == "$GITHUB_SHA" ]] || { echo "REFUSED: expected_sha != github.sha (this workflow deploys github.sha only)"; exit 1; }

git fetch --quiet origin main
TIP="$(git rev-parse FETCH_HEAD)"
[[ "$TIP" == "$GITHUB_SHA" ]] || { echo "REFUSED: github.sha ($GITHUB_SHA) is not the current tip of origin/main ($TIP)"; exit 1; }

# Read-only GitHub token, used ONLY for this CI-status lookup. GITHUB_SHA is a GitHub-provided 40-hex value.
GREEN="$(gh api "repos/$GITHUB_REPOSITORY/actions/workflows/ci.yml/runs?head_sha=$GITHUB_SHA&event=push&status=completed&per_page=50" \
  --jq "[.workflow_runs[] | select(.head_sha==\"$GITHUB_SHA\" and .event==\"push\" and .conclusion==\"success\")] | length" 2>/dev/null || echo 0)"
[[ "${GREEN:-0}" =~ ^[0-9]+$ && "${GREEN:-0}" -ge 1 ]] || { echo "REFUSED: no green push-event ci.yml run for $GITHUB_SHA"; exit 1; }

echo "GATE OK: main tip $GITHUB_SHA has a green push-CI run; expected_current=$EXPECTED_CURRENT_SHA"
