#!/usr/bin/env bash
# Milepost deploy — confirmation-phrase gate (Phase 1E; adopt phrase added in Phase 1E.2). deploy and adopt
# each require their own EXACT phrase; audit mode needs none. The phrase arrives via the environment (never
# interpolated into a shell string).
set -euo pipefail
: "${MODE:?}"
case "$MODE" in
  deploy)
    [[ "${CONFIRMATION:-}" == "DEPLOY MILEPOST PRODUCTION" ]] \
      || { echo "REFUSED: deploy mode requires the exact confirmation phrase 'DEPLOY MILEPOST PRODUCTION'"; exit 1; }
    echo "deploy confirmation accepted" ;;
  adopt)
    [[ "${CONFIRMATION:-}" == "ADOPT MILEPOST EC2 BASELINE" ]] \
      || { echo "REFUSED: adopt mode requires the exact confirmation phrase 'ADOPT MILEPOST EC2 BASELINE'"; exit 1; }
    echo "adopt confirmation accepted" ;;
  audit)
    echo "audit mode: no confirmation required" ;;
  *)
    echo "REFUSED: unknown mode '$MODE'"; exit 1 ;;
esac
