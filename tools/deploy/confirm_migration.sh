#!/usr/bin/env bash
# Milepost deploy — MIGRATION confirmation-phrase gate (Phase 4A.4 / 4A.8 / 6.1c / 7 T-2). The migration apply mode
# requires an exact phrase that is DISTINCT from the code-deployment phrase AND distinct per pinned
# migration, so a deploy confirmation can never trigger a migration and one migration's phrase can never
# confirm another. Migration audit (plan-only) needs no phrase. Both values arrive via the environment and
# are never interpolated into a shell string. An unknown selection fails closed.
set -euo pipefail
: "${MP_MIGRATION_MODE:?}"
[[ "$MP_MIGRATION_MODE" == "audit" || "$MP_MIGRATION_MODE" == "apply" ]] \
  || { echo "REFUSED: migration mode must be audit or apply"; exit 1; }

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$HERE/../.." && pwd)"
selection="${MP_MIGRATION_SELECTION:-}"

# This script ships in the same target tree as the receipt-table migration. If the accepted production
# baseline does not yet contain that fixed migration path, this is the first application release that
# needs it: migration=none (or a different migration) must fail before any portal stream can begin. Once
# a successful guarded release makes that path part of the accepted baseline, ordinary later no-migration
# releases remain possible. Arguments are fixed/validated and never evaluated as shell source.
provision_marker="portal/db/migrations/2026-08-10_tenant_provision_requests.sql"
if [[ -f "$REPO_ROOT/$provision_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$provision_marker" 2>/dev/null; then
    [[ "$selection" == "tenant_provision_requests" ]] \
      || { echo "REFUSED: tenant_provision_requests must be applied before the first portal release that contains automated provisioning"; exit 1; }
  fi
fi

# The tutorial runtime reads its new table. On the first release that introduces the pinned migration,
# require that migration before any portal stream; later releases may select none once the accepted
# production commit already contains this marker path.
onboarding_marker="portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql"
if [[ -f "$REPO_ROOT/$onboarding_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$onboarding_marker" 2>/dev/null; then
    [[ "$selection" == "onboarding_tutorial_state" ]] \
      || { echo "REFUSED: onboarding_tutorial_state must be applied before the first portal release that contains the tutorial state runtime"; exit 1; }
  fi
fi

# The recurring-patching runtime queries its schedule table from the existing one-minute rollout cron.
# The first release containing that runtime must therefore apply the pinned additive migration first.
patching_marker="portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql"
if [[ -f "$REPO_ROOT/$patching_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$patching_marker" 2>/dev/null; then
    [[ "$selection" == "phase3_recurring_patching" ]] \
      || { echo "REFUSED: phase3_recurring_patching must be applied before the first portal release that contains recurring patching"; exit 1; }
  fi
fi

# Self-Healing v2 runtime code reads the two outcome-verification tables. A target tree that introduces
# the pinned migration must apply it before any portal bytes stream. Gate on the target commit itself (not
# merely this checkout's working tree), and allow ordinary migration=none deploys only after the accepted
# production commit already contains the same marker.
self_healing_v2_marker="portal/db/migrations/2026-08-21_self_healing_v2.sql"
if [[ -f "$REPO_ROOT/$self_healing_v2_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: target SHA is not a local commit"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}:$self_healing_v2_marker" 2>/dev/null \
      && ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$self_healing_v2_marker" 2>/dev/null; then
    [[ "$selection" == "self_healing_v2" ]] \
      || { echo "REFUSED: self_healing_v2 must be applied before the first portal release that contains Self-Healing v2"; exit 1; }
  fi
fi

# Built-in catalog provenance runtime reads the additive scripts metadata. On the first release whose
# target commit contains the pinned migration, require that migration before portal bytes stream. Once the
# accepted production commit contains the marker, ordinary later migration=none releases remain possible.
script_catalog_provenance_marker="portal/db/migrations/2026-08-21_script_catalog_provenance.sql"
if [[ -f "$REPO_ROOT/$script_catalog_provenance_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: target SHA is not a local commit"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}:$script_catalog_provenance_marker" 2>/dev/null \
      && ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$script_catalog_provenance_marker" 2>/dev/null; then
    [[ "$selection" == "script_catalog_provenance" ]] \
      || { echo "REFUSED: script_catalog_provenance must be applied before the first portal release that contains built-in catalog provenance runtime"; exit 1; }
  fi
fi

if [[ "$selection" == "none" ]]; then
  echo "no protected migration selected"
  exit 0
fi

# The three migration runner files are installed beside receiver.sh, outside the portal release tree. For
# this new catalog entry, both audit and apply require a target-SHA-bound operator attestation that those
# exact files were synced and hash-checked first. This is intentionally narrower than the DDL phrase below.
if [[ "$selection" == "tenant_provision_requests" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: tenant provisioning migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST TENANT PROVISIONING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the tenant provisioning server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "onboarding_tutorial_state" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: onboarding tutorial migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST ONBOARDING TUTORIAL TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the onboarding tutorial server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase3_recurring_patching" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: recurring patching migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST RECURRING PATCHING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the recurring patching server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_foundation" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP foundation migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP FOUNDATION TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP foundation server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_client_secrets" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP client-secrets migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP CLIENT SECRETS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP client-secrets server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_health_monitoring" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP health-monitoring migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP HEALTH MONITORING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP health-monitoring server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_network_alerts" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP network-alert migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP NETWORK ALERTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP network-alert server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_interfaces" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP interfaces migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP INTERFACES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP interfaces server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_lldp_topology" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP LLDP migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP LLDP TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP LLDP server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_interface_history" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP interface-history migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP INTERFACE HISTORY TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP interface-history server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_network_rules" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP network-rules migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP NETWORK RULES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP network-rules server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "self_healing_v2" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Self-Healing v2 migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SELF HEALING V2 TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Self-Healing v2 server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "script_catalog_provenance" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: script-catalog provenance migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the script-catalog provenance server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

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
    onboarding_tutorial_state)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ONBOARDING TUTORIAL STATE MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST ONBOARDING TUTORIAL STATE MIGRATION'"; exit 1; }
      ;;
    phase3_recurring_patching)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST RECURRING PATCHING MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST RECURRING PATCHING MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_foundation)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP FOUNDATION MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP FOUNDATION MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_client_secrets)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP CLIENT SECRETS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP CLIENT SECRETS MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_health_monitoring)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP HEALTH MONITORING MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP HEALTH MONITORING MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_network_alerts)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP NETWORK ALERTS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP NETWORK ALERTS MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_interfaces)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP INTERFACES MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP INTERFACES MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_lldp_topology)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP LLDP TOPOLOGY MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP LLDP TOPOLOGY MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_interface_history)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP INTERFACE HISTORY MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP INTERFACE HISTORY MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_network_rules)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP NETWORK RULES MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP NETWORK RULES MIGRATION'"; exit 1; }
      ;;
    self_healing_v2)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SELF HEALING V2 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SELF HEALING V2 MIGRATION'"; exit 1; }
      ;;
    script_catalog_provenance)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION'"; exit 1; }
      ;;
    *)
      echo "REFUSED: unknown migration selection" >&2; exit 1 ;;
  esac
  echo "migration confirmation accepted"
else
  echo "migration audit: no confirmation required"
fi
