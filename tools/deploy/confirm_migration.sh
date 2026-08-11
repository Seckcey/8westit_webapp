#!/usr/bin/env bash
# Milepost deploy — MIGRATION confirmation-phrase gate (Phase 4A.4 / 4A.8 / 6.1c / 7 T-2). The migration apply mode
# requires an exact phrase that is DISTINCT from the code-deployment phrase AND distinct per pinned
# migration, so a deploy confirmation can never trigger a migration and one migration's phrase can never
# confirm another. Migration audit (plan-only) needs no phrase. Both values arrive via the environment and
# are never interpolated into a shell string. An unknown selection fails closed.
set -euo pipefail
: "${MP_MIGRATION_MODE:?}"
if [[ "$MP_MIGRATION_MODE" == "apply" ]]; then
  case "${MP_MIGRATION_SELECTION:-}" in
    phase4a4_approval_table)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE4A4 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE4A4 MIGRATION'"; exit 1; }
      ;;
    phase4a8_assistant_enum)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE4A8 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE4A8 MIGRATION'"; exit 1; }
      ;;
    phase6_1c_isolation)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE6_1C MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE6_1C MIGRATION'"; exit 1; }
      ;;
    phase6_1c_jobs_enum)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE6_1C JOBS ENUM MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE6_1C JOBS ENUM MIGRATION'"; exit 1; }
      ;;
    phase7_t2_tenancy)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7 T2 TENANCY MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7 T2 TENANCY MIGRATION'"; exit 1; }
      ;;
    phase7_t6_tenant_settings)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION'"; exit 1; }
      ;;
    tenant_provision_requests)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST TENANT PROVISIONING MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST TENANT PROVISIONING MIGRATION'"; exit 1; }
      ;;
    *)
      echo "REFUSED: unknown migration selection" >&2; exit 1 ;;
  esac
  echo "migration confirmation accepted"
else
  echo "migration audit: no confirmation required"
fi
