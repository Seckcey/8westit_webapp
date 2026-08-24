#!/usr/bin/env bash
# Milepost deploy — confirmation-phrase gate. Deploy, adopt, and database-only migrate each require their
# own EXACT global phrase; audit mode needs none. The phrase arrives via the environment (never interpolated
# into a shell string). The migrate phrase is separate from the selected migration's DDL phrase.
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
  migrate)
    [[ "${CONFIRMATION:-}" == "MIGRATE MILEPOST DATABASE ONLY" ]] \
      || { echo "REFUSED: migrate mode requires the exact confirmation phrase 'MIGRATE MILEPOST DATABASE ONLY'"; exit 1; }
    echo "database-only migrate confirmation accepted" ;;
  audit)
    echo "audit mode: no confirmation required" ;;
  *)
    echo "REFUSED: unknown mode '$MODE'"; exit 1 ;;
esac
