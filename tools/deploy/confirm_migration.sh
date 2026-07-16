#!/usr/bin/env bash
# Milepost deploy — MIGRATION confirmation-phrase gate (Phase 4A.4). The migration apply mode requires an
# exact phrase that is DISTINCT from the code-deployment phrase, so a deploy confirmation can never trigger
# a migration and vice-versa. Migration audit (plan-only) needs no phrase. The phrase arrives via the
# environment and is never interpolated into a shell string.
set -euo pipefail
: "${MP_MIGRATION_MODE:?}"
if [[ "$MP_MIGRATION_MODE" == "apply" ]]; then
  [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE4A4 MIGRATION" ]] \
    || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE4A4 MIGRATION'"; exit 1; }
  echo "migration confirmation accepted"
else
  echo "migration audit: no confirmation required"
fi
