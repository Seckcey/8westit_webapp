#!/usr/bin/env bash
# Milepost deploy — fail-closed POST-approval revalidation (Phase 1E), run in the PROTECTED deploy job
# after a fresh checkout but BEFORE any SSH secret is written to disk or any connection is attempted.
#
# The validate job's main-tip and green-CI result can go stale while the deployment waits for a required
# reviewer. This re-runs the full gate against the CURRENT state of the world, requires the LATEST
# completed push-CI run for the target SHA to be success (not merely some historical success), and
# re-checks that the downloaded release artifact still describes exactly github.sha and the supplied
# expected-current SHA.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

: "${GITHUB_REF:?}"; : "${GITHUB_SHA:?}"; : "${GITHUB_REPOSITORY:?}"; : "${GH_TOKEN:?}"
: "${EXPECTED_SHA:?}"; : "${EXPECTED_CURRENT_SHA:?}"; : "${META_PATH:?}"
MODE="${MP_DEPLOY_MODE:-deploy}"   # unknown/unset mode falls back to the STRICT (github.sha-coupled) path

[[ "$GITHUB_REF" == "refs/heads/main" ]] || { echo "REFUSED: must run from refs/heads/main (got $GITHUB_REF)"; exit 1; }
[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_sha is not a 40-hex commit"; exit 1; }
[[ "$EXPECTED_CURRENT_SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: expected_current_sha is not a 40-hex commit"; exit 1; }

# Re-confirm github.sha is STILL the current tip of origin/main (nobody pushed while we waited). Resolved
# via the authenticated REST API — the checkout uses persist-credentials:false, so `git fetch` cannot
# authenticate to a private repo. No git remotes/credentials are touched.
TIP="$(mp_get_remote_main_tip "$GITHUB_REPOSITORY")" || { echo "REFUSED: could not resolve the current main tip via the GitHub API"; exit 1; }
[[ "$TIP" == "$GITHUB_SHA" ]] || { echo "REFUSED: github.sha ($GITHUB_SHA) is no longer the tip of origin/main ($TIP) — main moved during approval"; exit 1; }

# The downloaded artifact must still describe exactly this deployment.
[[ -f "$META_PATH" ]] || { echo "REFUSED: release metadata not found at $META_PATH"; exit 1; }
ART_TGT="$(grep -oE '"targetSha": *"[0-9a-f]{40}"' "$META_PATH" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
ART_CUR="$(grep -oE '"expectedCurrentSha": *"[0-9a-f]{40}"' "$META_PATH" | grep -oE '[0-9a-f]{40}' | head -1 || true)"

if [[ "$MODE" == "adopt" ]]; then
  # ADOPT is state-only: the gated SHA is the deployable baseline (target == expected_current), and it is
  # legitimately BEHIND the main tip. The artifact must describe exactly that no-op release.
  [[ "$EXPECTED_SHA" == "$EXPECTED_CURRENT_SHA" ]] || { echo "REFUSED: adopt requires expected_sha == expected_current_sha"; exit 1; }
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$EXPECTED_SHA"
  [[ "$ART_TGT" == "$EXPECTED_SHA" ]] || { echo "REFUSED: artifact targetSha ($ART_TGT) != adopted sha ($EXPECTED_SHA)"; exit 1; }
  [[ "$ART_CUR" == "$EXPECTED_CURRENT_SHA" ]] || { echo "REFUSED: artifact expectedCurrentSha ($ART_CUR) != supplied expected_current_sha"; exit 1; }
  echo "POST-APPROVAL GATE OK (adopt): $EXPECTED_SHA is green ancestor history and the no-op artifact matches"
else
  [[ "$EXPECTED_SHA" == "$GITHUB_SHA" ]] || { echo "REFUSED: expected_sha != github.sha"; exit 1; }
  # The LATEST completed push-CI run for this SHA must be success (a failure after an older success refuses).
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$GITHUB_SHA"
  [[ "$ART_TGT" == "$GITHUB_SHA" ]] || { echo "REFUSED: artifact targetSha ($ART_TGT) != github.sha ($GITHUB_SHA)"; exit 1; }
  [[ "$ART_CUR" == "$EXPECTED_CURRENT_SHA" ]] || { echo "REFUSED: artifact expectedCurrentSha ($ART_CUR) != supplied expected_current_sha"; exit 1; }
  echo "POST-APPROVAL GATE OK: $GITHUB_SHA is still the green main tip and the artifact matches"
fi
