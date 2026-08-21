#!/usr/bin/env bash
# Milepost deploy — fail-closed POST-approval revalidation (Phase 1E), run in the PROTECTED deploy job
# after a fresh checkout but BEFORE any SSH secret is written to disk or any connection is attempted.
#
# The validate job's main-tip and green-CI result can go stale while the deployment waits for a required
# reviewer. This re-runs the full gate against the CURRENT state of the world, requires the LATEST
# completed push-CI run for the target SHA to be success (not merely some historical success), and
# re-checks that a downloaded portal release artifact still describes exactly github.sha and the supplied
# expected-current SHA. Database-only migrate mode deliberately has no portal release metadata; it still
# re-runs the current-main-tip and latest-green-CI checks before SSH setup.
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

# Re-confirm github.sha is STILL the current tip of origin/main (nobody pushed while we waited). Resolved
# via the authenticated REST API — the checkout uses persist-credentials:false, so `git fetch` cannot
# authenticate to a private repo. No git remotes/credentials are touched.
TIP="$(mp_get_remote_main_tip "$GITHUB_REPOSITORY")" || { echo "REFUSED: could not resolve the current main tip via the GitHub API"; exit 1; }
[[ "$TIP" == "$GITHUB_SHA" ]] || { echo "REFUSED: github.sha ($GITHUB_SHA) is no longer the tip of origin/main ($TIP) — main moved during approval"; exit 1; }

if [[ "$MODE" == "adopt" ]]; then
  : "${META_PATH:?}"
  [[ -f "$META_PATH" ]] || { echo "REFUSED: release metadata not found at $META_PATH"; exit 1; }
  ART_TGT="$(grep -oE '"targetSha": *"[0-9a-f]{40}"' "$META_PATH" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
  ART_CUR="$(grep -oE '"expectedCurrentSha": *"[0-9a-f]{40}"' "$META_PATH" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
  # ADOPT is state-only: the gated SHA is the deployable baseline (target == expected_current), and it is
  # legitimately BEHIND the main tip. The artifact must describe exactly that no-op release.
  [[ "$EXPECTED_SHA" == "$EXPECTED_CURRENT_SHA" ]] || { echo "REFUSED: adopt requires expected_sha == expected_current_sha"; exit 1; }
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$EXPECTED_SHA"
  [[ "$ART_TGT" == "$EXPECTED_SHA" ]] || { echo "REFUSED: artifact targetSha ($ART_TGT) != adopted sha ($EXPECTED_SHA)"; exit 1; }
  [[ "$ART_CUR" == "$EXPECTED_CURRENT_SHA" ]] || { echo "REFUSED: artifact expectedCurrentSha ($ART_CUR) != supplied expected_current_sha"; exit 1; }
  echo "POST-APPROVAL GATE OK (adopt): $EXPECTED_SHA is green ancestor history and the no-op artifact matches"
elif [[ "$MODE" == "migrate" ]]; then
  [[ "$EXPECTED_SHA" == "$GITHUB_SHA" ]] || { echo "REFUSED: expected_sha != github.sha"; exit 1; }
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$GITHUB_SHA"
  echo "POST-APPROVAL GATE OK (migrate): $GITHUB_SHA is still the green main tip; no portal release metadata exists by design"
elif [[ "$MODE" == "audit" || "$MODE" == "deploy" ]]; then
  : "${META_PATH:?}"
  [[ -f "$META_PATH" ]] || { echo "REFUSED: release metadata not found at $META_PATH"; exit 1; }
  ART_TGT="$(grep -oE '"targetSha": *"[0-9a-f]{40}"' "$META_PATH" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
  ART_CUR="$(grep -oE '"expectedCurrentSha": *"[0-9a-f]{40}"' "$META_PATH" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
  [[ "$EXPECTED_SHA" == "$GITHUB_SHA" ]] || { echo "REFUSED: expected_sha != github.sha"; exit 1; }
  # The LATEST completed push-CI run for this SHA must be success (a failure after an older success refuses).
  mp_require_green_latest_push_ci "$GITHUB_REPOSITORY" "$GITHUB_SHA"
  [[ "$ART_TGT" == "$GITHUB_SHA" ]] || { echo "REFUSED: artifact targetSha ($ART_TGT) != github.sha ($GITHUB_SHA)"; exit 1; }
  [[ "$ART_CUR" == "$EXPECTED_CURRENT_SHA" ]] || { echo "REFUSED: artifact expectedCurrentSha ($ART_CUR) != supplied expected_current_sha"; exit 1; }
  echo "POST-APPROVAL GATE OK: $GITHUB_SHA is still the green main tip and the artifact matches"
else
  echo "REFUSED: unknown deployment mode '$MODE'"
  exit 1
fi
