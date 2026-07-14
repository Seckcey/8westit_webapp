#!/usr/bin/env bash
# Milepost deploy — confirmation-phrase gate (Phase 1E). Deploy mode requires the exact phrase; audit mode
# needs none. The phrase arrives via the environment (never interpolated into a shell string).
set -euo pipefail
: "${MODE:?}"
if [[ "$MODE" == "deploy" ]]; then
  [[ "${CONFIRMATION:-}" == "DEPLOY MILEPOST PRODUCTION" ]] \
    || { echo "REFUSED: deploy mode requires the exact confirmation phrase 'DEPLOY MILEPOST PRODUCTION'"; exit 1; }
  echo "deploy confirmation accepted"
else
  echo "audit mode: no confirmation required"
fi
