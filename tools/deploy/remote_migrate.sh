#!/usr/bin/env bash
# Milepost deploy — SERVER-SIDE protected migration runner (Phase 4A.4 / 4A.8 / 6.1c / 7 T-2).
#
#   remote_migrate.sh <audit|apply> <migration-archive.tar.gz>
#
# Invoked ONLY by the restricted receiver (receiver.sh) for the `milepost-migrate-audit` / `milepost-migrate`
# commands. It applies EXACTLY ONE pinned, checksum-verified migration per package — the additive 4A.4
# `automation_approval_decisions` table, the 4A.8 ENUM widen adding the 'assistant' subject kind to it,
# the 6.1c governed-host-isolation ALTER (agents.isolated) + disabled quick-action seed, the 6.1c
# jobs.job_type ENUM widen admitting the two isolation job types to the dispatch table, or the Phase 7 T-2
# tenancy schema (the tenants anchor table + the additive tenant_id columns, foreign keys and composite
# uniques across the scoped tables) — the package's payload basename selects the pinned id via the fixed
# reverse mapping in migration_lib.sh.
# There is no arbitrary path/SQL/command/database input: the payload is verified against compiled-in pins
# (migration_lib.sh) and the DDL is executed by the per-id PHP applier, which re-verifies the pin and
# connects using the portal's own config.php (credentials never reach a command line, log, or receipt).
#
# audit : verify the package + print the plan. Does NOT connect to or touch the database.
# apply : lock; refuse if the table already exists in an unexpected shape; take a verified logical backup
#         OUTSIDE the application root; apply the pinned DDL; verify the resulting schema is exact and empty;
#         write a bounded receipt OUTSIDE the application root. Idempotent: an already-applied exact match
#         with a matching receipt reports "already applied" and succeeds.
#
# Config (roots + optional PHP/lock) comes only from the server's receiver.conf (exported by receiver.sh):
#   MP_PORTAL_ROOT MP_DOCROOT MP_BACKUP_ROOT   (required)
#   MP_PHP [php]   MP_LOCK_FILE [$MP_BACKUP_ROOT/.mp-deploy.lock]   MP_MYSQLDUMP [mysqldump]
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"
# shellcheck source=tools/deploy/migration_lib.sh
source "$HERE/migration_lib.sh"

MODE="${1:?usage: remote_migrate.sh <audit|apply> <archive.tar.gz>}"
ARCHIVE="${2:?archive required}"
[[ "$MODE" == "audit" || "$MODE" == "apply" ]] || mp_die "mode must be audit or apply"
[[ -f "$ARCHIVE" ]] || mp_die "archive not found"

: "${MP_PORTAL_ROOT:?receiver.conf must set MP_PORTAL_ROOT}"
: "${MP_DOCROOT:?receiver.conf must set MP_DOCROOT}"
: "${MP_BACKUP_ROOT:?receiver.conf must set MP_BACKUP_ROOT}"
MP_PHP="${MP_PHP:-php}"
MP_MYSQLDUMP="${MP_MYSQLDUMP:-mysqldump}"
MP_LOCK_FILE="${MP_LOCK_FILE:-$MP_BACKUP_ROOT/.mp-deploy.lock}"

# ── Root containment (Phase 1E.2, mirror remote_apply.sh): the DocumentRoot is exactly <app-root>/public;
#    neither the app root nor the DocumentRoot is a broad/critical path; backups/receipts + lock + tooling
#    live OUTSIDE the application root (hence outside the served DocumentRoot). ──────────────────────────
[[ -d "$MP_BACKUP_ROOT" ]] || mp_die "backup root does not exist"
mp_validate_ec2_roots "$MP_PORTAL_ROOT" "$MP_DOCROOT" "" "" "$MP_BACKUP_ROOT" "$MP_LOCK_FILE" "$HERE"

CONFIG_PORTAL="$MP_PORTAL_ROOT"
[[ -f "$CONFIG_PORTAL/config/config.php" ]] || mp_die "portal config.php not found under MP_PORTAL_ROOT"

# A migration can change the exact schema required by the bounded SNMP health pilot. Coordinate with the
# owner-only controller through fixed paths derived from the approved production roots; receiver input
# cannot redirect them.
MP_SNMP_HEALTH_PILOT_ROOT="$(mp_canon "$(dirname -- "$MP_PORTAL_ROOT")")"
MP_SNMP_HEALTH_PILOT_WINDOW="$MP_SNMP_HEALTH_PILOT_ROOT/snmp-health-pilot-window.json"
MP_SNMP_HEALTH_PILOT_STOP_MARKER="$MP_SNMP_HEALTH_PILOT_ROOT/snmp-health-pilot-stop-requested"
MP_SNMP_HEALTH_PILOT_OPERATION_LOCK="$(mp_canon "$(dirname -- "$MP_BACKUP_ROOT")")/.snmp-health-pilot-operation.lock"
mp_path_under "$(mp_canon "$MP_SNMP_HEALTH_PILOT_WINDOW")" "$(mp_canon "$MP_PORTAL_ROOT")" \
  && mp_die "SNMP pilot window path resolves inside the application root; refusing"
mp_path_under "$(mp_canon "$MP_SNMP_HEALTH_PILOT_STOP_MARKER")" "$(mp_canon "$MP_PORTAL_ROOT")" \
  && mp_die "SNMP pilot stop-marker path resolves inside the application root; refusing"
mp_path_under "$(mp_canon "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK")" "$(mp_canon "$MP_PORTAL_ROOT")" \
  && mp_die "SNMP pilot operation lock resolves inside the application root; refusing"

# The applier is selected per pinned migration id AFTER the package's payload basename identifies it
# (apply_phase4a4_migration.php / apply_phase4a8_migration.php / apply_phase6_1c_migration.php /
# apply_phase6_1c_jobs_enum_migration.php / apply_phase7_t2_tenancy_migration.php /
# apply_phase7_t6_tenant_settings_migration.php / apply_tenant_provision_requests_migration.php /
# apply_onboarding_tutorial_state_migration.php / apply_phase3_recurring_patching_migration.php /
# apply_snmp_foundation_migration.php / apply_snmp_client_secrets_migration.php /
# apply_snmp_health_monitoring_migration.php / apply_snmp_network_alerts_migration.php /
# apply_snmp_interfaces_migration.php / apply_snmp_lldp_topology_migration.php /
# apply_snmp_interface_history_migration.php / apply_snmp_network_rules_migration.php /
# apply_self_healing_v2_migration.php + self_healing_v2_migration_contract.php, and
# apply_script_catalog_provenance_migration.php + script_catalog_provenance_migration_contract.php, and
# apply_script_community_foundation_migration.php + script_community_foundation_migration_contract.php, and
# apply_script_community_mine_index_migration.php + script_community_mine_index_migration_contract.php,
# apply_managed_customer_outbox_migration.php + managed_customer_outbox_migration_contract.php, and
# apply_managed_customer_identity_outbox_migration.php + managed_customer_identity_outbox_migration_contract.php, and
# apply_westy_failure_outbox_migration.php + westy_failure_outbox_migration_contract.php, and
# apply_westy_diagnostics_migration.php + westy_diagnostics_migration_contract.php, and
# apply_westy_diag_followups_migration.php + westy_diag_followups_migration_contract.php); all
# live beside
# this script. NOTE for the first
# run after a catalog addition: the new applier must be installed beside this script on the server
# BEFORE any migration runs, or this existence gate hard-fails every id, including the existing ones.
[[ -f "$HERE/apply_phase4a4_migration.php" && -f "$HERE/apply_phase4a8_migration.php" \
   && -f "$HERE/apply_phase6_1c_migration.php" && -f "$HERE/apply_phase6_1c_jobs_enum_migration.php" \
   && -f "$HERE/apply_phase7_t2_tenancy_migration.php" \
   && -f "$HERE/apply_phase7_t6_tenant_settings_migration.php" \
   && -f "$HERE/apply_tenant_provision_requests_migration.php" \
   && -f "$HERE/apply_onboarding_tutorial_state_migration.php" \
   && -f "$HERE/apply_phase3_recurring_patching_migration.php" \
   && -f "$HERE/apply_snmp_foundation_migration.php" \
   && -f "$HERE/apply_snmp_client_secrets_migration.php" \
   && -f "$HERE/apply_snmp_health_monitoring_migration.php" \
   && -f "$HERE/apply_snmp_network_alerts_migration.php" \
   && -f "$HERE/apply_snmp_interfaces_migration.php" \
   && -f "$HERE/apply_snmp_lldp_topology_migration.php" \
   && -f "$HERE/apply_snmp_interface_history_migration.php" \
   && -f "$HERE/apply_snmp_network_rules_migration.php" \
   && -f "$HERE/apply_self_healing_v2_migration.php" \
   && -f "$HERE/self_healing_v2_migration_contract.php" \
   && -f "$HERE/apply_script_catalog_provenance_migration.php" \
   && -f "$HERE/script_catalog_provenance_migration_contract.php" \
   && -f "$HERE/apply_script_community_foundation_migration.php" \
   && -f "$HERE/script_community_foundation_migration_contract.php" \
   && -f "$HERE/apply_script_community_mine_index_migration.php" \
   && -f "$HERE/script_community_mine_index_migration_contract.php" \
   && -f "$HERE/apply_smarter_alerts_v1_migration.php" \
   && -f "$HERE/apply_managed_customer_outbox_migration.php" \
   && -f "$HERE/managed_customer_outbox_migration_contract.php" \
   && -f "$HERE/apply_managed_customer_identity_outbox_migration.php" \
   && -f "$HERE/managed_customer_identity_outbox_migration_contract.php" \
   && -f "$HERE/apply_westy_failure_outbox_migration.php" \
   && -f "$HERE/westy_failure_outbox_migration_contract.php" \
   && -f "$HERE/apply_westy_diagnostics_migration.php" \
   && -f "$HERE/westy_diagnostics_migration_contract.php" \
   && -f "$HERE/apply_westy_diag_followups_migration.php" \
   && -f "$HERE/westy_diag_followups_migration_contract.php" \
   && -f "$HERE/apply_westy_alert_workflows_migration.php" \
   && -f "$HERE/westy_alert_workflows_migration_contract.php" ]] \
  || mp_die "a migration applier is missing"

# ── Private staging + cleanup + lock ownership (never force-remove another owner's lock). ────────────────
umask 077
STAGING="$(mktemp -d)"
LOCK_HELD=0
LOCK_TOKEN=""
PILOT_LOCK_HELD=0
PILOT_LOCK_TOKEN=""
DEFAULTS_FILE=""
INTENT_TMP=""
BACKUP_TMP=""
EVIDENCE_RESERVATION=""
# shellcheck disable=SC2329  # invoked indirectly via the EXIT/INT/TERM trap below
cleanup() {
  local rc=$?
  if [[ -n "$DEFAULTS_FILE" && -f "$DEFAULTS_FILE" ]]; then rm -f "$DEFAULTS_FILE" 2>/dev/null || true; fi
  if [[ -n "$INTENT_TMP" && -f "$INTENT_TMP" ]]; then rm -f "$INTENT_TMP" 2>/dev/null || true; fi
  if [[ -n "$BACKUP_TMP" && -f "$BACKUP_TMP" ]]; then rm -f "$BACKUP_TMP" 2>/dev/null || true; fi
  if [[ -n "$EVIDENCE_RESERVATION" && -d "$EVIDENCE_RESERVATION" ]]; then
    rmdir "$EVIDENCE_RESERVATION" 2>/dev/null || true
  fi
  rm -rf "$STAGING" 2>/dev/null || true
  if [[ "$PILOT_LOCK_HELD" == "1" ]]; then
    mp_lock_release "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" "$PILOT_LOCK_TOKEN"
  fi
  if [[ "$LOCK_HELD" == "1" ]]; then mp_lock_release "$MP_LOCK_FILE" "$LOCK_TOKEN"; fi
  return "$rc"
}
trap cleanup EXIT INT TERM

# ── Extract + validate the package: safe extraction, EXACTLY the two expected members, verified payload,
#    validated manifest. Any surprise (extra file, symlink, traversal, checksum mismatch) fails closed. ───
mp_inspect_and_extract_archive "$ARCHIVE" "$STAGING" mpm_migration_entry_ok

# The package must contain EXACTLY these two regular files and nothing else: the manifest, and ONE payload
# under migration/. The payload's basename identifies the pinned migration id via the fixed reverse mapping
# in migration_lib.sh — anything unpinned was already rejected by the entry validator above.
mapfile -t MEMBERS < <(cd "$STAGING" && find . -type f | LC_ALL=C sort)
[[ "${#MEMBERS[@]}" -eq 2 ]] || mp_die "migration package must contain exactly two files: refused"
[[ "${MEMBERS[0]}" == "./manifests/migration-metadata.json" ]] || mp_die "unexpected package member: refused"
[[ "${MEMBERS[1]}" == ./migration/* ]] || mp_die "unexpected package member: refused"
BASENAME="$(basename "${MEMBERS[1]}")"
MIG_ID="$(mpm_id_for_basename "$BASENAME")" || mp_die "migration payload is not a pinned migration: refused"
REPO_PATH="$(mpm_field "$MIG_ID" path)"
[[ "$BASENAME" == "$(basename "$REPO_PATH")" ]] || mp_die "migration payload/id mismatch: refused"
PAYLOAD="$STAGING/migration/$BASENAME"
MANIFEST="$STAGING/manifests/migration-metadata.json"
[[ -f "$PAYLOAD" && ! -L "$PAYLOAD" ]] || mp_die "migration payload missing or not a regular file: refused"
[[ -f "$MANIFEST" && ! -L "$MANIFEST" ]] || mp_die "migration manifest missing: refused"

# The per-id applier (its compiled-in pins re-verify the manifest + payload's executable section).
case "$MIG_ID" in
  "$MPM_ID_PHASE4A4") APPLIER="$HERE/apply_phase4a4_migration.php" ;;
  "$MPM_ID_PHASE4A8") APPLIER="$HERE/apply_phase4a8_migration.php" ;;
  "$MPM_ID_PHASE6_1C") APPLIER="$HERE/apply_phase6_1c_migration.php" ;;
  "$MPM_ID_PHASE6_1C_JE") APPLIER="$HERE/apply_phase6_1c_jobs_enum_migration.php" ;;
  "$MPM_ID_PHASE7_T2") APPLIER="$HERE/apply_phase7_t2_tenancy_migration.php" ;;
  "$MPM_ID_PHASE7_T6") APPLIER="$HERE/apply_phase7_t6_tenant_settings_migration.php" ;;
  "$MPM_ID_TENANT_PROVISION") APPLIER="$HERE/apply_tenant_provision_requests_migration.php" ;;
  "$MPM_ID_ONBOARDING_TUTORIAL") APPLIER="$HERE/apply_onboarding_tutorial_state_migration.php" ;;
  "$MPM_ID_PHASE3_PATCHING") APPLIER="$HERE/apply_phase3_recurring_patching_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP") APPLIER="$HERE/apply_snmp_foundation_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_CLIENT") APPLIER="$HERE/apply_snmp_client_secrets_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_HEALTH") APPLIER="$HERE/apply_snmp_health_monitoring_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_ALERTS") APPLIER="$HERE/apply_snmp_network_alerts_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_INTERFACES") APPLIER="$HERE/apply_snmp_interfaces_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_LLDP") APPLIER="$HERE/apply_snmp_lldp_topology_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_IFH") APPLIER="$HERE/apply_snmp_interface_history_migration.php" ;;
  "$MPM_ID_PHASE7_3_SNMP_NRULES") APPLIER="$HERE/apply_snmp_network_rules_migration.php" ;;
  "$MPM_ID_SELF_HEALING_V2") APPLIER="$HERE/apply_self_healing_v2_migration.php" ;;
  "$MPM_ID_SCRIPT_CATALOG_PROVENANCE") APPLIER="$HERE/apply_script_catalog_provenance_migration.php" ;;
  "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION") APPLIER="$HERE/apply_script_community_foundation_migration.php" ;;
  "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX") APPLIER="$HERE/apply_script_community_mine_index_migration.php" ;;
  "$MPM_ID_SMARTER_ALERTS") APPLIER="$HERE/apply_smarter_alerts_v1_migration.php" ;;
  "$MPM_ID_MANAGED_CUSTOMER_OUTBOX") APPLIER="$HERE/apply_managed_customer_outbox_migration.php" ;;
  "$MPM_ID_MANAGED_PROVIDERS") APPLIER="$HERE/managed_provider_migration.php" ;;
  "$MPM_ID_BUSINESS_SIGNUPS") APPLIER="$HERE/business_customer_signup_migration.php" ;;
  "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX") APPLIER="$HERE/apply_managed_customer_identity_outbox_migration.php" ;;
  "$MPM_ID_WESTY_FAILURE_OUTBOX") APPLIER="$HERE/apply_westy_failure_outbox_migration.php" ;;
  "$MPM_ID_WESTY_DIAGNOSTICS") APPLIER="$HERE/apply_westy_diagnostics_migration.php" ;;
  "$MPM_ID_WESTY_DIAG_FOLLOWUPS") APPLIER="$HERE/apply_westy_diag_followups_migration.php" ;;
  "$MPM_ID_WESTY_ALERT_WORKFLOWS") APPLIER="$HERE/apply_westy_alert_workflows_migration.php" ;;
  "$MPM_ID_BITDEFENDER_DEPLOYMENTS") APPLIER="$HERE/apply_bitdefender_deployments_migration.php" ;;
  "$MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS") APPLIER="$HERE/apply_bitdefender_customer_deployments_migration.php" ;;
  "$MPM_ID_REPAIR_EXECUTION") APPLIER="$HERE/apply_repair_execution_migration.php" ;;
  "$MPM_ID_WESTY_ALERT_QUEUE") APPLIER="$HERE/apply_westy_alert_queue_migration.php" ;;
  "$MPM_ID_WESTY_CAPABILITY_POLICY") APPLIER="$HERE/apply_westy_capability_policy_migration.php" ;;
  "$MPM_ID_DESKTOP_SESSIONS") APPLIER="$HERE/apply_desktop_sessions_migration.php" ;;
  "$MPM_ID_ENDPOINT_TERMINAL") APPLIER="$HERE/apply_endpoint_terminal_migration.php" ;;
  "$MPM_ID_ENDPOINT_SHELL") APPLIER="$HERE/apply_endpoint_shell_migration.php" ;;
  "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS") APPLIER="$HERE/apply_customer_portal_enrollments_migration.php" ;;
  "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS") APPLIER="$HERE/apply_customer_device_operations_migration.php" ;;
  "$MPM_ID_CUSTOMER_WORKSPACE") APPLIER="$HERE/apply_customer_workspace_migration.php" ;;
  "$MPM_ID_CUSTOMER_SECURITY_ORDERS") APPLIER="$HERE/apply_customer_security_orders_migration.php" ;;
  "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION") APPLIER="$HERE/apply_customer_benefit_protection_migration.php" ;;
  "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS") APPLIER="$HERE/apply_customer_security_order_associations_migration.php" ;;
  "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS") APPLIER="$HERE/apply_customer_protection_replacements_migration.php" ;;
  "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS") APPLIER="$HERE/apply_customer_benefit_employee_attributions_migration.php" ;;
  "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES") APPLIER="$HERE/apply_customer_protection_replacement_prepares_migration.php" ;;
  "$MPM_ID_REPAIR_RECONCILIATION") APPLIER="$HERE/apply_repair_reconciliation_migration.php" ;;
  "$MPM_ID_ALERT_IGNORES") APPLIER="$HERE/apply_alert_ignores_migration.php" ;;
  "$MPM_ID_CENTRAL_DEVICES") APPLIER="$HERE/apply_central_devices_migration.php" ;;
  "$MPM_ID_ANDROID_DEVICE_MANAGEMENT") APPLIER="$HERE/apply_android_device_management_migration.php" ;;
  "$MPM_ID_NATIVE_AGENT_OPERATIONS") APPLIER="$HERE/apply_native_agent_operations_migration.php" ;;
  "$MPM_ID_AGENT_UPDATE_POLICY") APPLIER="$HERE/apply_agent_update_policy_migration.php" ;;
  "$MPM_ID_TENANT_BRANDING") APPLIER="$HERE/apply_tenant_branding_migration.php" ;;
  "$MPM_ID_ANDROID_DEVICE_OPERATIONS") APPLIER="$HERE/apply_android_device_operations_migration.php" ;;
  "$MPM_ID_UNIFI_NETWORK") APPLIER="$HERE/apply_unifi_network_migration.php" ;;
  "$MPM_ID_UNIFI_ACCOUNT_SITES") APPLIER="$HERE/apply_unifi_account_sites_migration.php" ;;
  *) mp_die "no applier for the pinned migration id: refused" ;;
esac

if [[ "$MIG_ID" == "$MPM_ID_DESKTOP_SESSIONS" ]]; then
  for dependency in apply_desktop_sessions_migration.php desktop_sessions_migration_contract.php desktop_sessions_migration_catalog.json apply_westy_capability_policy_migration.php westy_capability_policy_migration_contract.php westy_capability_policy_migration_catalog.json apply_westy_alert_queue_migration.php westy_alert_queue_migration_contract.php westy_alert_queue_migration_catalog.json westy_diagnostics_migration_contract.php westy_failure_outbox_migration_contract.php; do
    [[ -f "$HERE/$dependency" ]] || mp_die "desktop migration dependency missing: $dependency"
  done
fi
if [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_SHELL" ]]; then
  for dependency in apply_endpoint_shell_migration.php endpoint_shell_migration_contract.php endpoint_shell_migration_catalog.json apply_desktop_sessions_migration.php desktop_sessions_migration_contract.php desktop_sessions_migration_catalog.json apply_westy_capability_policy_migration.php westy_capability_policy_migration_contract.php westy_capability_policy_migration_catalog.json apply_westy_alert_queue_migration.php westy_alert_queue_migration_contract.php westy_alert_queue_migration_catalog.json westy_diagnostics_migration_contract.php westy_failure_outbox_migration_contract.php; do
    [[ -f "$HERE/$dependency" ]] || mp_die "desktop migration dependency missing: $dependency"
  done
fi
if [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_TERMINAL" ]]; then
  for dependency in apply_endpoint_terminal_migration.php endpoint_terminal_migration_contract.php endpoint_terminal_migration_catalog.json endpoint_shell_migration_contract.php endpoint_shell_migration_catalog.json desktop_sessions_migration_contract.php desktop_sessions_migration_catalog.json apply_westy_alert_queue_migration.php westy_alert_queue_migration_contract.php westy_alert_queue_migration_catalog.json westy_capability_policy_migration_contract.php westy_capability_policy_migration_catalog.json westy_diagnostics_migration_contract.php westy_failure_outbox_migration_contract.php; do
    [[ -f "$HERE/$dependency" && ! -L "$HERE/$dependency" ]] || mp_die "terminal v2 migration dependency missing: $dependency"
  done
fi
if [[ "$MIG_ID" == "$MPM_ID_WESTY_CAPABILITY_POLICY" ]]; then
  for dependency in apply_westy_capability_policy_migration.php westy_capability_policy_migration_contract.php westy_capability_policy_migration_catalog.json apply_westy_alert_queue_migration.php westy_alert_queue_migration_contract.php westy_alert_queue_migration_catalog.json westy_diagnostics_migration_contract.php westy_failure_outbox_migration_contract.php; do
    [[ -f "$HERE/$dependency" && ! -L "$HERE/$dependency" ]] || mp_die "capability migration tooling absent: refused"
  done
fi

if [[ "$MIG_ID" == "$MPM_ID_REPAIR_EXECUTION" ]]; then
  [[ -f "$APPLIER" && -f "$HERE/repair_execution_migration_contract.php" ]] \
    || mp_die "repair migration tools are absent: refused"
fi

if [[ "$MIG_ID" == "$MPM_ID_REPAIR_RECONCILIATION" ]]; then
  [[ -f "$APPLIER" && -f "$HERE/repair_reconciliation_migration_contract.php" ]] \
    || mp_die "repair migration tools are absent: refused"
fi

if [[ "$MIG_ID" == "$MPM_ID_CENTRAL_DEVICES" ]]; then
  [[ -f "$APPLIER" && -f "$HERE/central_devices_migration_contract.php" ]] \
    || mp_die "Central migration tools are absent: refused"
fi

if [[ "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ]]; then
  [[ -f "$APPLIER" ]] || mp_die "Android device management migration tool is absent: refused"
fi

# Independent payload pin verification (full + executable-section SHA-256, size cap, regular file).
if [[ "$MIG_ID" == "$MPM_ID_ALERT_IGNORES" ]]; then
  [[ -f "$APPLIER" && -f "$HERE/alert_ignores_migration_contract.php" ]] \
    || mp_die "alert ignore migration tools are absent: refused"
fi

if [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
  for dependency in apply_customer_workspace_migration.php customer_workspace_migration_contract.php customer_workspace_checks.json \
      apply_customer_device_operations_migration.php customer_device_operations_migration_contract.php customer_device_operations_migration_catalog.json \
      westy_diagnostics_migration_contract.php; do
    [[ -f "$HERE/$dependency" && ! -L "$HERE/$dependency" ]] || mp_die "workspace migration tools are absent: refused"
  done
fi

mpm_verify_file "$MIG_ID" "$PAYLOAD"

# Strict manifest validation (JSON, allow-listed id, 40-hex target, pins match). Prints the target SHA.
TARGET_SHA="$("$MP_PHP" "$APPLIER" validate-manifest --manifest "$MANIFEST")" \
  || mp_die "migration manifest failed validation: refused"
mp_require_sha "$TARGET_SHA"

TABLE="$(mpm_field "$MIG_ID" table)"

# ── AUDIT: verify + print the plan; never connect to the database. ───────────────────────────────────────
acquire_pilot_lock() {
  local token
  if ! (umask 077; mkdir "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" 2>/dev/null); then
    mp_die "SNMP health pilot operation lock is held; migration apply refused"
  fi
  token="lock-$$-$(mp_nonce)"
  if ! (umask 077; printf '%s\n' "$token" > "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner") \
     || ! chmod 0700 "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" \
     || ! chmod 0600 "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner"; then
    rm -f "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner" 2>/dev/null || true
    rmdir "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" 2>/dev/null || true
    mp_die "SNMP health pilot operation lock could not be secured; migration apply refused"
  fi
  PILOT_LOCK_TOKEN="$token"
  PILOT_LOCK_HELD=1
}

refuse_active_pilot_under_lock() {
  [[ "$PILOT_LOCK_HELD" == "1" ]] \
    || mp_die "internal error: SNMP pilot guard requires the operation lock"
  if [[ -e "$MP_SNMP_HEALTH_PILOT_STOP_MARKER" || -L "$MP_SNMP_HEALTH_PILOT_STOP_MARKER" ]]; then
    mp_die "migration apply refused: SNMP health pilot stop is in progress; complete verified cleanup first"
  fi
  if [[ -e "$MP_SNMP_HEALTH_PILOT_WINDOW" || -L "$MP_SNMP_HEALTH_PILOT_WINDOW" ]]; then
    mp_die "migration apply refused: SNMP health pilot window is present; stop the pilot and verify cleanup first"
  fi
}

if [[ "$MODE" == "audit" ]]; then
  mp_log "MIGRATION AUDIT (plan only — no database connection, no changes)"
  mp_log "  migration id : $MIG_ID"
  mp_log "  target commit: $TARGET_SHA"
  mp_log "  table        : $TABLE"
  mp_log "  payload      : $BASENAME (verified against pinned full + executable checksums)"
  if [[ "$MIG_ID" == "$MPM_ID_TENANT_BRANDING" ]]; then
    mp_log "  action       : would add six branding columns to exact T-6 tenant_settings after verified backup and pre-DDL intent"
    mp_log "  scope        : existing rows and alert settings preserved; no logo, enrollment or consumer key is activated"
  elif [[ "$MIG_ID" == "$MPM_ID_AGENT_UPDATE_POLICY" ]]; then
    mp_log "  action       : would add four durable device-policy columns and the empty automatic native update receipt table after verified backup and pre-DDL intent"
    mp_log "  scope        : no target, hold, job or global setting is changed; intentional exceptions must be seeded before rollout activation"
  elif [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_SHELL" ]]; then
    mp_log "  action       : would create three exact endpoint execution/receipt tables after verified backup and pre-DDL intent"
    mp_log "  scope        : exact receipted desktop schema required; no rows, consent, backfill or endpoint action created"
  elif [[ "$MIG_ID" == "$MPM_ID_DESKTOP_SESSIONS" ]]; then
    mp_log "  action       : would create three exact desktop authority/receipt tables after verified backup and pre-DDL intent"
    mp_log "  scope        : exact receipted capability policy required; no rows, consent, backfill or endpoint action created"
  elif [[ "$MIG_ID" == "$MPM_ID_WESTY_CAPABILITY_POLICY" ]]; then
    mp_log "  action       : would create the three exact tenant capability, intake Stop/cursor and queue-origin tables after a verified backup and pre-DDL intent"
    mp_log "  scope        : requires exact receipted alert queues; no rows or commands; runtime enabled defaults require separate release sequencing and writer freeze"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE4A8" ]]; then
    mp_log "  action       : would ALTER $TABLE to widen subject_type with 'assistant' (requires the 4A.4 table; inserts no rows) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE6_1C" ]]; then
    mp_log "  action       : would ALTER $TABLE to add the additive isolated column (skipped when the column is already exact), widen tool_actions.job_type to admit the dedicated job types, and seed tool_actions rows host_isolate/host_isolate_lift DISABLED (requires the existing agents + tool_actions tables; preserves all rows and any founder enable/disable toggle) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE6_1C_JE" ]]; then
    mp_log "  action       : would ALTER $TABLE to widen job_type with 'host_isolate' + 'host_isolate_lift' (requires the existing jobs table; inserts no rows and preserves all job history) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_T2" ]]; then
    mp_log "  action       : would CREATE the $TABLE anchor table and insert exactly one row (the reserved 8 West house tenant, id 1); then additively ALTER the scoped tables to add tenant_id NOT NULL DEFAULT 1 (nullable beside the tool_actions slug PK and on audit_log), add the fk_<table>_tenant foreign keys, and convert uq_clients_name / uq_users_username / uq_scripts_name to composite (tenant_id, ...). uniq_users_email, uq_users_suite_subject and uq_agents_uid stay globally unique and are NOT touched. Requires the portal base schema; preserves every existing row in every altered table. Runs after a verified backup"
    mp_log "  scope        : the full multi-table post-state is verified by the applier (schema_ok); $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" ]]; then
    mp_log "  action       : would add the fixed last-test category to network_credentials and create the tenant/client-owned one-target request plus secret-free receipt tables (requires the SNMP foundation; inserts no rows; enables no credential, profile, collector, discovery, polling, v1, or v2c) after a verified backup"
    mp_log "  scope        : the ALTER plus both tables, indexes, composite owner foreign keys, generated active-agent fence, and check constraints are verified by the checksum-pinned applier"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" ]]; then
    mp_log "  action       : would create five additive tenant-owned tables for exact saved-device poll assignments, fenced runs, latest health, raw metrics and bounded rollups (requires the SNMP foundation; inserts no rows; enables no profile or collector; polling, discovery, v1, and v2c remain off) after a verified backup"
    mp_log "  scope        : all five tables, columns, indexes, composite owner foreign keys and check constraints are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" ]]; then
    mp_log "  action       : would create three additive directly tenant-owned tables for exact-device default-off availability policies, incidents, and idempotent delivery evidence (requires SNMP foundation + health monitoring; inserts no rows; both persisted activation switches remain off) after a verified backup"
    mp_log "  scope        : all three tables, columns, generated active-incident key, indexes, composite owner foreign keys, lifecycle checks, and delivery idempotency are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" ]]; then
    mp_log "  action       : would create two additive directly tenant-owned tables for generation-fenced exact-device interface walks and bounded latest interface/counter/rate snapshots (requires SNMP foundation + health monitoring; inserts no rows; creates no target or schedule; every activation gate remains off) after a verified backup"
    mp_log "  scope        : both tables, every ordered column/default/collation/extra, CHECK expression, full index part, and full owner foreign-key contract are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" ]]; then
    mp_log "  action       : would create two additive directly tenant-owned tables for generation-fenced exact-device LLDP walks and bounded latest-neighbor snapshots (requires SNMP foundation + health monitoring; inserts no rows; creates no target or schedule; every activation gate remains off) after a verified backup"
    mp_log "  scope        : both tables, every ordered column/default/collation/extra, CHECK expression, full index part, and full owner foreign-key contract are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" ]]; then
    mp_log "  action       : would create two additive directly tenant-owned tables for immutable exact-interface traffic/reliability samples and hour/day aggregates (requires SNMP foundation + interface schema; inserts no rows; creates no target or schedule; every activation gate remains off) after a verified backup"
    mp_log "  scope        : both tables, every ordered column/default/collation/extra, CHECK expression, full index part, and full owner foreign-key contract are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" ]]; then
    mp_log "  action       : would create four additive directly tenant-owned tables for exact-interface typed policies, state, incidents, and idempotent delivery evidence (requires SNMP foundation + interface schema; inserts no rows; both persisted policy switches remain off; every activation gate remains off) after a verified backup"
    mp_log "  scope        : all four tables, every ordered column/default/collation/extra, generated active-incident key, CHECK expression, full index part, and full owner foreign-key contract are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" ]]; then
    mp_log "  action       : would create the additive automation_v2_policies and automation_run_outcomes tables (schema prerequisites: automations and automation_runs; the later runtime also relies on alerts and jobs; inserts no rows; creates no policies or outcomes; enables no approval, automation, dispatch, or repair) after a verified backup"
    mp_log "  scope        : both tables, every ordered column/default/collation/extra, state checks, indexes, and automation/run ownership foreign keys are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ]]; then
    mp_log "  action       : would atomically ALTER the existing $TABLE table to add inert built-in catalog provenance columns, the tenant/catalog-key unique, and the exact all-null/all-present CHECK (inserts and backfills no rows; creates no script, approval, schedule, automation, job, dispatch, or activation) after a verified backup"
    mp_log "  scope        : the prerequisite scripts shape and every added column, collation, unique part, and normalized CHECK expression are verified by the checksum-pinned applier"
  elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" ]]; then
    mp_log "  action       : would create the immutable $TABLE and script_community_withdrawals evidence tables, then atomically ALTER scripts with copy-on-import community provenance (inserts and backfills no rows; creates no executable script, approval, schedule, automation, job, dispatch, or activation) after a verified backup"
    mp_log "  scope        : exact empty S1/S2 ordered prefixes are the only resumable partial states; every table, index, foreign key, CHECK, and scripts provenance object is verified by the checksum-pinned applier"
  elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
    mp_log "  action       : would SET SESSION lock_wait_timeout=5, then atomically ALTER the exact $TABLE foundation to add the nonunique (publisher_tenant_id,id) Mine history index with ALGORITHM=INPLACE and LOCK=NONE (preserves every publication and withdrawal; creates no script, approval, schedule, automation, job, dispatch, or activation) after a verified backup"
    mp_log "  scope        : the checksum-pinned applier admits only I0 (exact foundation, index absent) and I1 (exact foundation plus exact index); populated I1 receipt gaps recover evidence only and never rerun the ALTER"
  elif [[ "$MIG_ID" == "$MPM_ID_SMARTER_ALERTS" ]]; then
    mp_log "  action       : would CREATE the additive tenant-owned $TABLE workflow table (requires tenants + users; inserts no rows; never resolves or hides alerts) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" ]]; then
    mp_log "  action       : would atomically ALTER clients with nullable stable suite identity/version fields, checkpoint exact empty S1, then CREATE the durable tenant-owned $TABLE (existing clients remain NULL/version 0; inserts no rows; performs no delivery) after a verified backup"
    mp_log "  scope        : exact clients columns/order/unique/CHECK plus every outbox column/index/tenant FK/CHECK are verified; only pristine S0 and an identity-bound empty S1 are apply states"
  elif [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" ]]; then
    mp_log "  action       : would CREATE the immutable tenant-owned managed-customer identity binding, checkpoint exact empty S1, then CREATE the destination-specific v2 outbox and five database guards (inserts no rows; sends no request; creates no tenant, user, invitation, report, billing record, or endpoint action) after a verified backup"
    mp_log "  scope        : every column/index/FK/CHECK/trigger plus S0/S1/S2 ordering is checksum-pinned; no runtime caller, sender, config, or cron exists"
  elif [[ "$MIG_ID" == "$MPM_ID_WESTY_FAILURE_OUTBOX" ]]; then
    mp_log "  action       : would CREATE tenant-owned Westy provider-health state, checkpoint exact empty S1, then CREATE the dedicated failure-only outbox (inserts no rows; sends no request; enables no worker, ticket close, endpoint action, or AI action) after a verified backup"
    mp_log "  scope        : every column/index/tenant FK/CHECK and both ordered S0/S1/S2 states are checksum-pinned; delivery remains default off"
  elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAGNOSTICS" ]]; then
    mp_log "  action       : would ALTER users with the additive westy_permission level column (every account keeps the fail-closed 'ask' default), checkpoint exact S1, CREATE the tenant-owned diagnostics session table, checkpoint exact empty S2, then CREATE the append-only probe ledger $TABLE (inserts no rows; generates, approves, dispatches, or executes no probe) after a verified backup"
    mp_log "  scope        : the exact permission column, every session/probe column/index/FK, and the ordered S0/S1/S2/S3 states are checksum-pinned; the live level is re-read from users at every probe"
  elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" ]]; then
    mp_log "  action       : would CREATE the session-owned append-only follow-up ledger $TABLE (requires westy_diag_sessions; inserts no rows; reopens no closed session; generates, approves, dispatches, or executes no probe) after a verified backup"
    mp_log "  scope        : every follow-up column/index/session FK and both S0/S1 states are checksum-pinned; UNIQUE(session_id, seq) turns a double-submit race into a loud refusal"
  elif [[ "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" ]]; then
    mp_log "  action       : would CREATE the additive $TABLE idempotency ledger (requires tenants; inserts no rows; runtime receiver remains DEFAULT-OFF) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" ]]; then
    mp_log "  action       : would CREATE the additive $TABLE per-user presentation-state table (requires tenants + users; inserts no rows; product progress remains fact-derived) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE3_PATCHING" ]]; then
    mp_log "  action       : would CREATE the disabled-by-default tenant schedule table and add rollout/post-restart verification linkage (requires existing patch rollout tables; inserts no rows) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" ]]; then
    mp_log "  action       : would CREATE six additive tenant-owned SNMP control-plane tables, all empty/default-disabled, including the collector fencing lease (requires tenants, users, clients, sites and agents; installs no endpoint or agent poller) after a verified backup"
    mp_log "  scope        : all six tables, columns, indexes, composite foreign keys and check constraints are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
  elif [[ "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" ]]; then
    mp_log "  action       : would add the nullable diagnostic workflow marker and exact workflow ledger after verified backup; no work, approval, ticket, or invoice created"
  elif [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
    mp_log "  action       : would atomically expand four customer-operation CHECKs, preserving every row; requires exact receipted predecessor, external write freeze/restore proof, verified backup and pre-DDL intent"
    mp_log "  scope        : no command, cleanup, activation or application deployment; unreceipted post-DDL state refuses automatic replay"
  elif [[ "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ]]; then
    mp_log "  action       : would CREATE the two additive tenant-owned Android enterprise mapping and device tables after a verified backup"
    mp_log "  scope        : both tables, every column/index/foreign key, and the empty S0/S2 transition are checksum-pinned; no enterprise, device, enrollment token, command, job, or activation is created"
  else
    mp_log "  action       : would CREATE TABLE IF NOT EXISTS $TABLE (additive; inserts no rows) after a verified backup"
  fi
  exit 0
fi

# ── APPLY ────────────────────────────────────────────────────────────────────────────────────────────────
LOCK_TOKEN="$(mp_lock_acquire "$MP_LOCK_FILE")"; LOCK_HELD=1
acquire_pilot_lock
refuse_active_pilot_under_lock

# Pre-state introspection (read-only). Used for idempotency and the unexpected-existing-table guard.
PRE_JSON="$("$MP_PHP" "$APPLIER" introspect --portal-root "$CONFIG_PORTAL")" \
  || mp_die "database introspection failed"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
pre_field() { printf '%s' "$PRE_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
PRE_EXISTS="$(pre_field table_exists)"
PRE_SCHEMA_OK="$(pre_field schema_ok)"
PRE_ROWS="$(pre_field row_count)"
PRE_DATA_SHA256="$(pre_field data_sha256)"
PRE_COLUMN="$(pre_field column_exists)"
PRE_COLUMN_OK="$(pre_field column_ok)"
PRE_PARTIAL_CREATE_OK="$(pre_field partial_create_ok)"
# Appliers with resumable or multi-object states separate "not applied yet" from drift. Legacy appliers that
# do not emit this key yield "" here, so only their existing migration-specific guards consume it below.
PRE_DRIFT="$(pre_field drift)"
PRE_RECOVERY_STATE="$(pre_field recovery_state)"
PRE_FOUNDATION_SCHEMA_OK="$(pre_field foundation_schema_ok)"
PRE_ROWS_ARE_PUBLICATION_ROWS="$(pre_field row_count_is_publication_row_count)"
PRE_INDEX_EXISTS="$(pre_field index_exists)"
PRE_INDEX_OK="$(pre_field index_ok)"
PRE_PREREQUISITES_OK="$(pre_field prerequisites_ok)"
PRE_CLIENTS_ROWS="$(pre_field clients_row_count)"
PRE_ADOPTED_CLIENTS="$(pre_field adopted_client_count)"
PRE_OUTBOX_ROWS="$(pre_field outbox_row_count)"
PRE_ROWS_ARE_MANAGED_OBJECTS="$(pre_field row_count_is_managed_customer_object_count)"
PRE_BINDING_ROWS="$(pre_field binding_row_count)"
PRE_ROWS_ARE_IDENTITY_OBJECTS="$(pre_field row_count_is_managed_customer_identity_object_count)"
PRE_HEALTH_ROWS="$(pre_field health_row_count)"
PRE_WESTY_OUTBOX_ROWS="$(pre_field outbox_row_count)"
PRE_ROWS_ARE_WESTY_OBJECTS="$(pre_field row_count_is_westy_object_count)"
PRE_SESSIONS_ROWS="$(pre_field sessions_row_count)"
PRE_PROBES_ROWS="$(pre_field probes_row_count)"
PRE_ROWS_ARE_WESTY_DIAG_OBJECTS="$(pre_field row_count_is_westy_diag_object_count)"
PRE_FOLLOWUPS_ROWS="$(pre_field followups_row_count)"
PRE_ROWS_ARE_WESTY_DIAG_FOLLOWUPS_OBJECTS="$(pre_field row_count_is_westy_diag_followups_object_count)"
PRE_MARKED_SESSIONS="$(pre_field marked_sessions)"
PRE_WORKFLOWS_ROWS="$(pre_field workflows_row_count)"
PRE_ROWS_ARE_WESTY_WORKFLOW_OBJECTS="$(pre_field row_count_is_westy_workflow_object_count)"
PRE_ANDROID_MAPPINGS_ROWS="$(pre_field mappings_row_count)"
PRE_ANDROID_DEVICES_ROWS="$(pre_field devices_row_count)"
PRE_ROWS_ARE_ANDROID_OBJECTS="$(pre_field row_count_is_android_object_count)"

# Find a prior receipt for THIS migration + pinned checksum whose verification passed. Values are passed as
# arguments to PHP (never interpolated into the code string).
find_matching_receipt() {
  local f id sha
  id="$MIG_ID"; sha="$(mpm_field "$MIG_ID" exec_sha256)"
  for f in "$MP_BACKUP_ROOT"/milepost-migration-receipt-*.json; do
    [[ -e "$f" ]] || continue
    # shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
    if "$MP_PHP" -r '
        $j=json_decode(file_get_contents($argv[1]),true);
        exit(($j && ($j["migrationId"]??"")===$argv[2] && ($j["checksum"]??"")===$argv[3] && ($j["verification"]??"")==="ok") ? 0 : 1);
      ' "$f" "$id" "$sha" 2>/dev/null; then
      printf '%s\n' "$f"; return 0
    fi
  done
  return 1
}

# Strong historical receipt verifier. A receipt is authority only when its JSON shape is closed, every
# migration identity field is pinned by migration_lib.sh, its own historical target/filename identities
# agree, and its referenced logical backup is still a regular non-symlinked non-empty SHA-exact file.
# The receipt target intentionally need not equal TARGET_SHA: immutable migrations remain satisfied when
# the protected runner is invoked later from a newer release commit.
find_strong_migration_receipt() { # <pinned-migration-id>
  local requested_id="${1:?migration id required}" f fields id table sha
  id="$requested_id"
  table="$(mpm_field "$id" table)"
  sha="$(mpm_field "$id" exec_sha256)"
  for f in "$MP_BACKUP_ROOT"/milepost-migration-receipt-*.json; do
    [[ -f "$f" && ! -L "$f" ]] || continue
    # shellcheck disable=SC2016
    if fields="$("$MP_PHP" -r '
        $receipt=$argv[1]; $size=filesize($receipt);
        if (!is_int($size) || $size<2 || $size>4096) exit(1);
        $raw=file_get_contents($receipt); if (!is_string($raw) || strlen($raw)!==$size) exit(1);
        $j=json_decode($raw,true);
        $keys=["kind","migrationId","table","checksum","targetSha","appliedAtUtc","backupFile","backupSha256","verification"];
        if (!is_array($j)) exit(1); $got=array_keys($j); sort($got); sort($keys); if ($got!==$keys) exit(1);
        if ($j["kind"]!=="milepost-migration-receipt" || $j["migrationId"]!==$argv[2]
            || $j["table"]!==$argv[3] || $j["checksum"]!==$argv[4]
            || $j["verification"]!=="ok") exit(1);
        $target=$j["targetSha"]; $ts=$j["appliedAtUtc"];
        $base=$j["backupFile"]; $backupSha=$j["backupSha256"];
        if (!is_string($ts) || preg_match("/^[0-9]{8}T[0-9]{6}Z$/D",$ts)!==1
            || !is_string($target) || preg_match("/^[0-9a-f]{40}$/D",$target)!==1
            || basename($receipt)!=="milepost-migration-receipt-".$ts."-".$target.".json"
            || !is_string($base)
            || preg_match("/^milepost-dbbackup-[0-9]{8}T[0-9]{6}Z-".preg_quote($target,"/")."\\.sql$/D",$base)!==1
            || !is_string($backupSha) || preg_match("/^[0-9a-f]{64}$/D",$backupSha)!==1) exit(1);
        $backup=rtrim($argv[5],"/\\").DIRECTORY_SEPARATOR.$base;
        if (!is_file($backup) || is_link($backup) || filesize($backup)<=0) exit(1);
        $actual=hash_file("sha256",$backup);
        if (!is_string($actual) || !hash_equals($backupSha,$actual)) exit(1);
        echo $receipt;
      ' "$f" "$id" "$table" "$sha" "$MP_BACKUP_ROOT" 2>/dev/null)"; then
      printf '%s\n' "$fields"
      return 0
    fi
  done
  return 1
}

# Established target-bound receipt verifier for tutorial/SNMP entries. Keep this frozen: historical-target
# acceptance is deliberately limited to the four ordered feature migrations and their prerequisites.
find_matching_onboarding_receipt() {
  local f fields id sha
  id="$MIG_ID"; sha="$(mpm_field "$MIG_ID" exec_sha256)"
  for f in "$MP_BACKUP_ROOT"/milepost-migration-receipt-*.json; do
    [[ -f "$f" && ! -L "$f" ]] || continue
    # shellcheck disable=SC2016
    if fields="$("$MP_PHP" -r '
        $receipt=$argv[1]; $size=filesize($receipt);
        if (!is_int($size) || $size<2 || $size>4096) exit(1);
        $raw=file_get_contents($receipt); if (!is_string($raw) || strlen($raw)!==$size) exit(1);
        $j=json_decode($raw,true);
        $keys=["kind","migrationId","table","checksum","targetSha","appliedAtUtc","backupFile","backupSha256","verification"];
        if (!is_array($j)) exit(1); $got=array_keys($j); sort($got); sort($keys); if ($got!==$keys) exit(1);
        if ($j["kind"]!=="milepost-migration-receipt" || $j["migrationId"]!==$argv[2]
            || $j["table"]!==$argv[3] || $j["checksum"]!==$argv[4]
            || $j["targetSha"]!==$argv[5] || $j["verification"]!=="ok") exit(1);
        $ts=$j["appliedAtUtc"]; $base=$j["backupFile"]; $backupSha=$j["backupSha256"];
        if (!is_string($ts) || preg_match("/^[0-9]{8}T[0-9]{6}Z$/D",$ts)!==1
            || basename($receipt)!=="milepost-migration-receipt-".$ts."-".$argv[5].".json"
            || !is_string($base) || preg_match("/^milepost-dbbackup-[0-9]{8}T[0-9]{6}Z-".$argv[5]."\\.sql$/D",$base)!==1
            || !is_string($backupSha) || preg_match("/^[0-9a-f]{64}$/D",$backupSha)!==1) exit(1);
        $backup=rtrim($argv[6],"/\\").DIRECTORY_SEPARATOR.$base;
        if (!is_file($backup) || is_link($backup) || filesize($backup)<=0) exit(1);
        $actual=hash_file("sha256",$backup);
        if (!is_string($actual) || !hash_equals($backupSha,$actual)) exit(1);
        echo $receipt;
      ' "$f" "$id" "$TABLE" "$sha" "$TARGET_SHA" "$MP_BACKUP_ROOT" 2>/dev/null)"; then
      printf '%s\n' "$fields"
      return 0
    fi
  done
  return 1
}

# Ordered feature prerequisites are checked server-side on every apply/idempotent/recovery invocation.
# A valid historical receipt is necessary but not sufficient: the prerequisite's own pinned applier must
# also report the exact live post-state and explicitly report no drift. This is read-only and happens
# before any selected-migration backup, intent, or DDL.
verify_receipted_prerequisite() { # <pinned-id> <label>
  local prerequisite_id="${1:?prerequisite migration id required}"
  local prerequisite_label="${2:?prerequisite label required}"
  local receipt
  receipt="$(find_strong_migration_receipt "$prerequisite_id")" \
    || mp_die "REFUSED: $prerequisite_label prerequisite lacks an exact verified migration receipt and preserved backup"
  printf '%s\n' "$receipt"
}

verify_exact_receipted_prerequisite() { # <pinned-id> <pinned-applier> <label>
  local prerequisite_id="${1:?prerequisite migration id required}"
  local prerequisite_applier="${2:?prerequisite applier required}"
  local prerequisite_label="${3:?prerequisite label required}"
  local receipt live_json

  receipt="$(verify_receipted_prerequisite "$prerequisite_id" "$prerequisite_label")"
  live_json="$("$MP_PHP" "$prerequisite_applier" introspect --portal-root "$CONFIG_PORTAL")" \
    || mp_die "REFUSED: $prerequisite_label prerequisite live-schema introspection failed"
  # shellcheck disable=SC2016
  printf '%s' "$live_json" | "$MP_PHP" -r '
      $j=json_decode(stream_get_contents(STDIN),true);
      exit(is_array($j) && ($j["schema_ok"]??null)===true
        && array_key_exists("drift",$j) && $j["drift"]===false ? 0 : 1);
    ' || mp_die "REFUSED: $prerequisite_label prerequisite live schema is absent or drifted from its pinned post-state"
  mp_log "verified migration prerequisite: $prerequisite_label (exact live schema; receipt $(basename "$receipt"))"
}

# Reserve a collision-free evidence timestamp while retaining the closed timestamp+target filename grammar.
# The global migration lock serializes normal runners; the atomic reservation directory coordinates any
# cooperating recovery/finalization path, and every final file is still published no-clobber below so an
# unexpected external writer can only make this run fail closed, never overwrite predecessor evidence.
reserve_evidence_slot() { # <preferred-utc> <target-sha> <all|receipt>
  local preferred="${1:?preferred evidence timestamp required}"
  local target="${2:?evidence target required}"
  local scope="${3:?evidence scope required}"
  local candidate reservation offset collision evidence_path
  [[ "$preferred" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || return 1
  [[ "$target" =~ ^[0-9a-f]{40}$ ]] || return 1
  [[ "$scope" == "all" || "$scope" == "receipt" ]] || return 1

  for (( offset=0; offset<3600; offset++ )); do
    # shellcheck disable=SC2016
    candidate="$("$MP_PHP" -r '
        if (preg_match("/^([0-9]{4})([0-9]{2})([0-9]{2})T([0-9]{2})([0-9]{2})([0-9]{2})Z$/D",$argv[1],$m)!==1) exit(1);
        $epoch=gmmktime((int)$m[4],(int)$m[5],(int)$m[6],(int)$m[2],(int)$m[3],(int)$m[1]);
        if (gmdate("Ymd\\THis\\Z",$epoch)!==$argv[1]) exit(1);
        echo gmdate("Ymd\\THis\\Z",$epoch+(int)$argv[2]);
      ' "$preferred" "$offset")" || return 1
    [[ "$candidate" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || return 1

    collision=0
    if [[ "$scope" == "all" ]]; then
      for evidence_path in \
        "$MP_BACKUP_ROOT/milepost-dbbackup-$candidate-$target.sql" \
        "$MP_BACKUP_ROOT/milepost-migration-intent-$candidate-$target.json" \
        "$MP_BACKUP_ROOT/milepost-migration-receipt-$candidate-$target.json"; do
        if [[ -e "$evidence_path" || -L "$evidence_path" ]]; then collision=1; break; fi
      done
    else
      evidence_path="$MP_BACKUP_ROOT/milepost-migration-receipt-$candidate-$target.json"
      [[ -e "$evidence_path" || -L "$evidence_path" ]] && collision=1
    fi
    (( collision == 0 )) || continue

    reservation="$MP_BACKUP_ROOT/.mp-migration-evidence-$scope-$candidate-$target.reserve"
    if ! (umask 077; mkdir "$reservation" 2>/dev/null); then continue; fi
    chmod 0700 "$reservation" 2>/dev/null || { rmdir "$reservation" 2>/dev/null || true; return 1; }

    # Close the check/reserve race against a non-cooperating writer. Final hard links remain the authority.
    collision=0
    if [[ "$scope" == "all" ]]; then
      for evidence_path in \
        "$MP_BACKUP_ROOT/milepost-dbbackup-$candidate-$target.sql" \
        "$MP_BACKUP_ROOT/milepost-migration-intent-$candidate-$target.json" \
        "$MP_BACKUP_ROOT/milepost-migration-receipt-$candidate-$target.json"; do
        if [[ -e "$evidence_path" || -L "$evidence_path" ]]; then collision=1; break; fi
      done
    else
      evidence_path="$MP_BACKUP_ROOT/milepost-migration-receipt-$candidate-$target.json"
      [[ -e "$evidence_path" || -L "$evidence_path" ]] && collision=1
    fi
    if (( collision != 0 )); then
      rmdir "$reservation" 2>/dev/null || true
      continue
    fi
    printf '%s\t%s\n' "$candidate" "$reservation"
    return 0
  done
  return 1
}

# Write the bounded success receipt atomically. The same function closes both the normal apply path and
# the tenant-provisioning DDL/receipt recovery path, so their evidence cannot drift.
write_migration_receipt() { # <timestamp> <backup-basename> <backup-sha256> [receipt-target-sha]
  local receipt_ts="${1:?receipt timestamp required}" backup_base="${2:?backup basename required}"
  local backup_sha="${3:?backup sha required}" receipt_target="${4:-$TARGET_SHA}"
  local receipt_file receipt_tmp receipt_slot receipt_reservation
  [[ "$receipt_ts" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || mp_die "receipt timestamp is invalid: refused"
  [[ "$receipt_target" =~ ^[0-9a-f]{40}$ ]] || mp_die "receipt target identity is invalid: refused"
  [[ "$backup_base" =~ ^milepost-dbbackup-[0-9]{8}T[0-9]{6}Z-${receipt_target}\.sql$ ]] \
    || mp_die "receipt backup identity is invalid: refused"
  [[ "$backup_sha" =~ ^[0-9a-f]{64}$ ]] || mp_die "receipt backup checksum is invalid: refused"

  receipt_slot="$(reserve_evidence_slot "$receipt_ts" "$receipt_target" receipt)" \
    || mp_die "could not reserve a collision-free migration receipt identity"
  IFS=$'\t' read -r receipt_ts receipt_reservation <<< "$receipt_slot"
  [[ -n "$receipt_reservation" && -d "$receipt_reservation" ]] \
    || mp_die "migration receipt reservation is invalid"

  receipt_file="$MP_BACKUP_ROOT/milepost-migration-receipt-$receipt_ts-$receipt_target.json"
  receipt_tmp="$(mktemp "$MP_BACKUP_ROOT/.mp-migration-receipt-$receipt_ts-$receipt_target.tmp.XXXXXX")" \
    || { rmdir "$receipt_reservation" 2>/dev/null || true; mp_die "could not create the migration receipt temporary file"; }
  umask 077
  if ! cat > "$receipt_tmp" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "$MIG_ID",
  "table": "$TABLE",
  "checksum": "$(mpm_field "$MIG_ID" exec_sha256)",
  "targetSha": "$receipt_target",
  "appliedAtUtc": "$receipt_ts",
  "backupFile": "$backup_base",
  "backupSha256": "$backup_sha",
  "verification": "ok"
}
JSON
  then
    rm -f "$receipt_tmp" 2>/dev/null || true
    rmdir "$receipt_reservation" 2>/dev/null || true
    mp_die "could not write the migration receipt temporary file"
  fi
  if ! chmod 0600 "$receipt_tmp" \
      || ! ln -T -- "$receipt_tmp" "$receipt_file" 2>/dev/null; then
    rm -f "$receipt_tmp" 2>/dev/null || true
    rmdir "$receipt_reservation" 2>/dev/null || true
    mp_die "could not finalize the migration receipt without clobbering existing evidence"
  fi
  rm -f "$receipt_tmp" 2>/dev/null || true
  rmdir "$receipt_reservation" 2>/dev/null || true
  printf '%s\n' "$receipt_file"
}

# A CREATE TABLE auto-commits in MySQL. The two explicitly admitted catalog entries write one recovery
# intent only AFTER the logical backup verifies and BEFORE DDL. The verifier below is identity-bound to
# the current migration id/table/checksum/target and the original backup's exact bytes. Each caller also
# imposes its own exact empty live-schema predicate before it may recover.
find_verified_tenant_provision_intent() {
  local f fields id sha i
  local intents=("$MP_BACKUP_ROOT"/milepost-migration-intent-*.json)
  id="$MIG_ID"; sha="$(mpm_field "$MIG_ID" exec_sha256)"
  # A retry that died before DDL can leave an older valid intent. Walk newest-first so a later attempt's
  # backup is the one bound into the receipt if that later attempt is what created the table.
  for (( i=${#intents[@]}-1; i>=0; i-- )); do
    f="${intents[$i]}"
    [[ -f "$f" && ! -L "$f" ]] || continue
    # Values are arguments, not PHP source. The JSON key set is closed; the backup basename is constrained
    # before it is joined to the already-validated backup root; the file must be regular, non-symlinked,
    # non-empty, size-identical, and SHA-256-identical to the pre-DDL evidence.
    # shellcheck disable=SC2016
    if fields="$("$MP_PHP" -r '
        $intent=$argv[1]; $intentSize=filesize($intent);
        if (!is_int($intentSize) || $intentSize<2 || $intentSize>4096) exit(1);
        $raw=file_get_contents($intent); if (!is_string($raw) || strlen($raw)!==$intentSize) exit(1);
        $j=json_decode($raw,true);
        $keys=["kind","schemaVersion","migrationId","table","checksum","targetSha","preparedAtUtc","backupFile","backupSha256","backupSizeBytes","verification"];
        if (!is_array($j)) exit(1); $got=array_keys($j); sort($got); sort($keys); if ($got!==$keys) exit(1);
        if ($j["kind"]!=="milepost-migration-intent" || $j["schemaVersion"]!=="1.0.0"
            || $j["migrationId"]!==$argv[2] || $j["table"]!==$argv[3]
            || $j["checksum"]!==$argv[4] || $j["targetSha"]!==$argv[5]
            || $j["verification"]!=="backup_verified") exit(1);
        $ts=$j["preparedAtUtc"]; $base=$j["backupFile"]; $sha=$j["backupSha256"]; $size=$j["backupSizeBytes"];
        if (!is_string($ts) || preg_match("/^[0-9]{8}T[0-9]{6}Z$/D",$ts)!==1
            || !is_string($base) || preg_match("/^milepost-dbbackup-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{40}\.sql$/D",$base)!==1
            || !is_string($sha) || preg_match("/^[0-9a-f]{64}$/D",$sha)!==1
            || !is_int($size) || $size<=0) exit(1);
        if (basename($intent)!=="milepost-migration-intent-".$ts."-".$argv[5].".json"
            || $base!=="milepost-dbbackup-".$ts."-".$argv[5].".sql") exit(1);
        $path=rtrim($argv[6],"/\\").DIRECTORY_SEPARATOR.$base;
        if (!is_file($path) || is_link($path) || filesize($path)!==$size) exit(1);
        $actual=hash_file("sha256",$path); if (!is_string($actual) || !hash_equals($sha,$actual)) exit(1);
        echo $base,"\t",$sha,"\t",$ts;
      ' "$f" "$id" "$TABLE" "$sha" "$TARGET_SHA" "$MP_BACKUP_ROOT" 2>/dev/null)"; then
      printf '%s\n' "$fields"
      return 0
    fi
  done
  return 1
}

# Immutable migrations that opt into historical recovery (the four ordered feature migrations plus the
# independent managed-customer outbox) may be resumed after the release tip advances. Their
# original pre-DDL intent remains valid only when every identity field, filename, size, and backup byte is
# still exact; return the historical target as a fourth field so any recovered receipt remains bound to
# that same backup target. Older migration families keep the current-target verifier above unchanged.
find_verified_historical_feature_intent() {
  local f fields id sha i
  local intents=("$MP_BACKUP_ROOT"/milepost-migration-intent-*.json)
  id="$MIG_ID"; sha="$(mpm_field "$MIG_ID" exec_sha256)"
  for (( i=${#intents[@]}-1; i>=0; i-- )); do
    f="${intents[$i]}"
    [[ -f "$f" && ! -L "$f" ]] || continue
    # shellcheck disable=SC2016
    if fields="$("$MP_PHP" -r '
        $intent=$argv[1]; $intentSize=filesize($intent);
        if (!is_int($intentSize) || $intentSize<2 || $intentSize>4096) exit(1);
        $raw=file_get_contents($intent); if (!is_string($raw) || strlen($raw)!==$intentSize) exit(1);
        $j=json_decode($raw,true);
        $keys=["kind","schemaVersion","migrationId","table","checksum","targetSha","preparedAtUtc","backupFile","backupSha256","backupSizeBytes","verification"];
        if (!is_array($j)) exit(1); $got=array_keys($j); sort($got); sort($keys); if ($got!==$keys) exit(1);
        if ($j["kind"]!=="milepost-migration-intent" || $j["schemaVersion"]!=="1.0.0"
            || $j["migrationId"]!==$argv[2] || $j["table"]!==$argv[3]
            || $j["checksum"]!==$argv[4] || $j["verification"]!=="backup_verified") exit(1);
        $target=$j["targetSha"]; $ts=$j["preparedAtUtc"]; $base=$j["backupFile"];
        $sha=$j["backupSha256"]; $size=$j["backupSizeBytes"];
        if (!is_string($target) || preg_match("/^[0-9a-f]{40}$/D",$target)!==1
            || !is_string($ts) || preg_match("/^[0-9]{8}T[0-9]{6}Z$/D",$ts)!==1
            || !is_string($base) || $base!=="milepost-dbbackup-".$ts."-".$target.".sql"
            || !is_string($sha) || preg_match("/^[0-9a-f]{64}$/D",$sha)!==1
            || !is_int($size) || $size<=0
            || basename($intent)!=="milepost-migration-intent-".$ts."-".$target.".json") exit(1);
        $path=rtrim($argv[5],"/\\").DIRECTORY_SEPARATOR.$base;
        if (!is_file($path) || is_link($path) || filesize($path)!==$size) exit(1);
        $actual=hash_file("sha256",$path); if (!is_string($actual) || !hash_equals($sha,$actual)) exit(1);
        echo $base,"\t",$sha,"\t",$ts,"\t",$target;
      ' "$f" "$id" "$TABLE" "$sha" "$MP_BACKUP_ROOT" 2>/dev/null)"; then
      printf '%s\n' "$fields"
      return 0
    fi
  done
  return 1
}

# Separate name keeps the onboarding branch explicit while reusing the same closed evidence verifier.
find_verified_onboarding_tutorial_intent() {
  find_verified_tenant_provision_intent
}

find_verified_smarter_alerts_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_foundation_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_client_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_health_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_network_alerts_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_interfaces_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_lldp_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_interface_history_intent() {
  find_verified_tenant_provision_intent
}

find_verified_snmp_network_rules_intent() {
  find_verified_tenant_provision_intent
}

find_verified_self_healing_v2_intent() {
  find_verified_historical_feature_intent
}

find_verified_script_catalog_provenance_intent() {
  find_verified_historical_feature_intent
}

find_verified_script_community_foundation_intent() {
  find_verified_historical_feature_intent
}

find_verified_script_community_mine_index_intent() {
  find_verified_historical_feature_intent
}

find_verified_managed_customer_outbox_intent() {
  find_verified_historical_feature_intent
}

# Enforce the only admitted order for the four feature migrations. Audit returned above and therefore
# remains package-only/DB-free; every apply path below (fresh, idempotent, or recovery) crosses this gate.
if [[ "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ]]; then
  verify_exact_receipted_prerequisite "$MPM_ID_SELF_HEALING_V2" \
    "$HERE/apply_self_healing_v2_migration.php" "Self-Healing v2"
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" ]]; then
  verify_exact_receipted_prerequisite "$MPM_ID_SELF_HEALING_V2" \
    "$HERE/apply_self_healing_v2_migration.php" "Self-Healing v2"
  if [[ "$PRE_RECOVERY_STATE" == "S0" || "$PRE_RECOVERY_STATE" == "S1" \
        || "$PRE_RECOVERY_STATE" == "S2" ]]; then
    verify_exact_receipted_prerequisite "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" \
      "$HERE/apply_script_catalog_provenance_migration.php" "script-catalog provenance"
  else
    # At exact S3, the community migration's pinned scripts shape is the legitimate successor to the
    # catalog applier's frozen pre-community shape. Requiring that older live introspector to say exact
    # would deadlock every later idempotent/recovery run. Keep the strong historical catalog receipt and
    # let the selected community S3 contract below prove the exact superseding live schema. DRIFT is still
    # refused by that selected contract before backup/DDL.
    SCRIPT_CATALOG_PREREQUISITE_RECEIPT="$(verify_receipted_prerequisite \
      "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" "script-catalog provenance")"
    mp_log "verified migration prerequisite: script-catalog provenance (strong receipt $(basename "$SCRIPT_CATALOG_PREREQUISITE_RECEIPT"); live schema superseded by selected community S3 contract)"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
  if [[ "$PRE_RECOVERY_STATE" == "I0" ]]; then
    # I0 is still the exact frozen foundation, so both its strong historical receipt and its own pinned live
    # verifier must agree before this selected migration may create any evidence or run DDL.
    verify_exact_receipted_prerequisite "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" \
      "$HERE/apply_script_community_foundation_migration.php" "script-community foundation"
  else
    # At I1 the exact Mine index is a legitimate successor that the frozen foundation verifier sees as an
    # extra publication index. Keep the strong receipt/backup requirement, then let the selected I1 contract
    # below prove the exact superseding live schema. DRIFT and malformed contracts still fail before backup.
    SCRIPT_COMMUNITY_FOUNDATION_PREREQUISITE_RECEIPT="$(verify_receipted_prerequisite \
      "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" "script-community foundation")"
    mp_log "verified migration prerequisite: script-community foundation (strong receipt $(basename "$SCRIPT_COMMUNITY_FOUNDATION_PREREQUISITE_RECEIPT"); live schema superseded by selected Mine-index I1 contract)"
  fi
fi

if [[ "$MIG_ID" == "$MPM_ID_MANAGED_PROVIDERS" || "$MIG_ID" == "$MPM_ID_BUSINESS_SIGNUPS" ]]; then
  verify_receipted_prerequisite "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" "managed customer identity foundation" >/dev/null
  [[ "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" ]] \
    || mp_die "REFUSED: provider migration catalog drift"
  if RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    [[ "$PRE_SCHEMA_OK" == "true" ]] || mp_die "REFUSED: receipted provider schema drift"
    mp_log "MIGRATION ALREADY APPLIED: exact managed provider successor and historical backup verified."
    exit 0
  fi
  MANAGED_PROVIDERS_PARTIAL_RECOVERY=false
  if [[ "$PRE_EXISTS" == "true" ]]; then
    [[ "$PRE_ROWS" == "0" ]] || mp_die "REFUSED: unreceipted provider registry contains rows"
    INTENT_FIELDS="$(find_verified_historical_feature_intent)" \
      || mp_die "REFUSED: interrupted provider migration requires its verified original backup"
    IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      RECEIPT_FILE="$(write_migration_receipt "$(date -u +%Y%m%dT%H%M%SZ)" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")"
      mp_log "MIGRATION RECOVERED: exact provider successor and original backup verified."
      exit 0
    fi
    # An interrupted release must be resumed from the same exact reviewed commit.
    [[ "$RECOVERY_INTENT_TARGET" == "$TARGET_SHA" ]] || mp_die "REFUSED: resume provider migration from its original release SHA"
    MANAGED_PROVIDERS_PARTIAL_RECOVERY=true
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE4A8" ]]; then
  # 4A.8 widens the EXISTING 4A.4 table's ENUM. The table must exist; rows are legitimate and preserved.
  if [[ "$PRE_EXISTS" != "true" ]]; then
    mp_die "REFUSED: table $TABLE is absent — apply $MPM_ID_PHASE4A4 first"
  fi
  # Idempotent retry ONLY when the post-4A.8 schema is exact AND a matching receipt exists. Rows are fine.
  if [[ "$PRE_SCHEMA_OK" == "true" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE already has the exact post-4A.8 schema and a matching receipt."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE6_1C" ]]; then
  # 6.1c ALTERs the EXISTING agents table, widens tool_actions.job_type, and seeds tool_actions. The agents
  # table must be present; the expected pre-apply state is "agents present, isolated column absent".
  if [[ "$PRE_EXISTS" != "true" ]]; then
    mp_die "REFUSED: table $TABLE is absent — the portal base schema must exist first"
  fi
  # Idempotent retry ONLY when the post-6.1c state is exact AND a matching receipt exists.
  if [[ "$PRE_SCHEMA_OK" == "true" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE.isolated is exact and both seed rows match; a matching receipt exists."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
  # The column present in a NON-pinned shape is drift — never guess; a human reviews. The column ABSENT
  # (fresh apply) or present and EXACT (the known partial-apply state: the agents ALTER landed, the enum
  # widen/seed did not) proceeds — the applier skips the agents ADD COLUMN when the column is already
  # exact and applies only the remaining pinned statements.
  if [[ "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" != "true" ]]; then
    mp_die "REFUSED: $TABLE.isolated already exists but is not the pinned shape — manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE6_1C_JE" ]]; then
  # 6.1c jobs-enum widens the EXISTING jobs table's job_type ENUM. The table must exist; job history is
  # legitimate and preserved. Any current ENUM is a valid starting point (the applier verifies the
  # post-state EXACTLY); a narrow pre-apply ENUM is the expected state, not drift.
  if [[ "$PRE_EXISTS" != "true" ]]; then
    mp_die "REFUSED: table $TABLE is absent — the portal base schema must exist first"
  fi
  # Idempotent retry ONLY when the post-widen ENUM is exact AND a matching receipt exists.
  if [[ "$PRE_SCHEMA_OK" == "true" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE.job_type already has the exact post-widen ENUM and a matching receipt exists."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_T2" ]]; then
  # T-2 CREATEs the tenants anchor table and additively ALTERs sixteen EXISTING tables. A fresh apply
  # legitimately starts with tenants ABSENT, so absence is the EXPECTED pre-state, never a refusal. Every
  # altered table keeps its rows and tenants gains exactly one (the house tenant), so row counts are NOT an
  # acceptance criterion here — the applier's schema_ok is.
  #
  # Idempotent retry ONLY when the FULL post-state is exact AND a matching receipt exists.
  if [[ "$PRE_SCHEMA_OK" == "true" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE, the house tenant row, every pinned tenant_id column, foreign key and composite unique are exact; a matching receipt exists."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
  # DDL auto-commits, so a fifty-statement migration can be interrupted midway. The applier reports the
  # difference between "this object is not there yet" (resumable) and "this object is there in a shape that
  # is NOT the pin" (drift). Drift is never guessed at: a human reviews it. Anything else resumes, and the
  # applier skips each statement whose live effect is already exact.
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing tenancy object does not match the pinned shape — manual review required"
  fi
  if [[ "$PRE_EXISTS" == "true" ]]; then
    mp_log "NOTE: $TABLE already exists but the full post-migration state is not yet exact — resuming the pinned migration (already-exact statements are skipped)."
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE3_PATCHING" ]]; then
  # The three MySQL DDL statements may auto-commit independently. Exact already-present objects are
  # resumable; any present-but-different table, column, index, or foreign key is drift and stops here.
  if [[ "$PRE_SCHEMA_OK" == "true" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: recurring patch schedules and rollout verification linkage are exact; a matching receipt exists (${PRE_ROWS:-0} schedules preserved)."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing recurring-patching object does not match the pinned shape - manual review required"
  fi
  if [[ "$PRE_EXISTS" == "true" ]]; then
    mp_log "NOTE: $TABLE exists exactly but rollout linkage is incomplete - resuming only the missing pinned DDL."
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" ]]; then
  # Six CREATEs auto-commit independently. A matching receipt permits legitimate later runtime rows;
  # before the first receipt only an exact empty final state or exact empty contiguous prefix may recover,
  # and only when the original pre-DDL intent + logical backup still verify byte-for-byte.
  if SNMP_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: all six SNMP foundation tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} runtime rows preserved)."
      mp_log "  receipt: $(basename "$SNMP_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP foundation schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP foundation object does not match the pinned empty-prefix shape - manual review required"
  fi
  SNMP_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_foundation_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: all six SNMP foundation tables are exact and empty; the pre-DDL intent and original logical backup verified byte-for-byte."
        mp_log "  prepared: $RECOVERY_PREPARED_AT"
        mp_log "  backup  : $RECOVERY_BACKUP_BASE"
        mp_log "  receipt : $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP foundation exists; resuming only the missing pinned CREATEs using the verified original backup."
    else
      mp_die "REFUSED: SNMP foundation exists without an exact empty final/prefix schema plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" ]]; then
  if CLIENT_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: SNMP client-secrets extension has the exact pinned schema and a matching receipt (${PRE_ROWS:-0} runtime rows preserved)."
      mp_log "  receipt: $(basename "$CLIENT_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP client-secrets schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP client-secrets object does not match the pinned resumable prefix - manual review required"
  fi
  SNMP_CLIENT_PARTIAL_RECOVERY="false"
  if [[ "$PRE_COLUMN" == "true" || "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_client_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: SNMP client-secrets schema is exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_CLIENT_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP client-secrets extension exists; resuming only missing pinned DDL."
    else
      mp_die "REFUSED: SNMP client-secrets extension exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" ]]; then
  # Five CREATEs auto-commit independently. After the first receipt, exact schema may contain legitimate
  # monitoring rows. Before it, only an exact empty final state or exact empty contiguous prefix can resume,
  # and only when the original pre-DDL intent and logical backup still verify byte-for-byte.
  if HEALTH_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: all five SNMP health-monitoring tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$HEALTH_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP health-monitoring schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP health-monitoring object does not match the pinned resumable empty prefix - manual review required"
  fi
  SNMP_HEALTH_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_health_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: all five SNMP health-monitoring tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_HEALTH_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP health-monitoring schema exists; resuming only missing pinned DDL."
    else
      mp_die "REFUSED: SNMP health-monitoring schema exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" ]]; then
  # Three CREATEs auto-commit independently. After the first receipt, exact schema may contain legitimate
  # incident history. Before it, only an exact empty final state or exact empty contiguous prefix can
  # resume, and only when the original pre-DDL intent and logical backup still verify byte-for-byte.
  if SNMP_ALERTS_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: all three SNMP network-alert tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$SNMP_ALERTS_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP network-alert schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP network-alert object does not match the pinned resumable empty prefix - manual review required"
  fi
  SNMP_NETWORK_ALERTS_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_network_alerts_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: all three SNMP network-alert tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_NETWORK_ALERTS_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP network-alert schema exists; resuming only missing pinned CREATEs."
    else
      mp_die "REFUSED: SNMP network-alert schema exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" ]]; then
  # Two CREATEs auto-commit independently. A matching receipt admits legitimate later interface rows.
  # Before the first receipt, only an exact empty final state or contiguous prefix can recover, and only
  # when its identity-bound pre-DDL intent and original logical backup still verify byte-for-byte.
  if SNMP_INTERFACES_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: both SNMP interface tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$SNMP_INTERFACES_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP interface schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP interface object does not match the pinned resumable empty prefix - manual review required"
  fi
  SNMP_INTERFACES_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_interfaces_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: both SNMP interface tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_INTERFACES_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP interface schema exists; resuming only the missing pinned CREATE."
    else
      mp_die "REFUSED: SNMP interface schema exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" ]]; then
  # Two CREATEs auto-commit independently. A matching receipt admits legitimate later neighbor rows.
  # Before the first receipt, only an exact empty final state or contiguous prefix can recover, and only
  # when its identity-bound pre-DDL intent and original logical backup still verify byte-for-byte.
  if SNMP_LLDP_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: both SNMP LLDP tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$SNMP_LLDP_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP LLDP schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP LLDP object does not match the pinned resumable empty prefix - manual review required"
  fi
  SNMP_LLDP_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_lldp_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: both SNMP LLDP tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_LLDP_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP LLDP schema exists; resuming only the missing pinned CREATE."
    else
      mp_die "REFUSED: SNMP LLDP schema exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" ]]; then
  # Two CREATEs auto-commit independently. A matching receipt admits legitimate later metric rows.
  # Before the first receipt, recovery requires an exact empty final state or contiguous prefix plus
  # the identity-bound pre-DDL intent and original verified logical backup.
  if SNMP_IFH_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: both SNMP interface-history tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$SNMP_IFH_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP interface-history schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP interface-history object does not match the pinned resumable empty prefix - manual review required"
  fi
  SNMP_IFH_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_interface_history_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: both SNMP interface-history tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_IFH_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP interface-history schema exists; resuming only the missing pinned CREATE."
    else
      mp_die "REFUSED: SNMP interface-history schema exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" ]]; then
  # Four CREATEs auto-commit independently. A matching receipt admits legitimate later policy,
  # state, incident, and delivery rows. Before the first receipt, only an exact empty final state or
  # contiguous prefix plus the identity-bound pre-DDL intent and original verified backup may resume.
  if SNMP_NRULES_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: all four SNMP network-rule tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$SNMP_NRULES_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted SNMP network-rule schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing SNMP network-rule object does not match the pinned resumable empty prefix - manual review required"
  fi
  SNMP_NRULES_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_snmp_network_rules_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: all four SNMP network-rule tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SNMP_NRULES_PARTIAL_RECOVERY="true"
      mp_log "NOTE: an exact empty prefix of the SNMP network-rule schema exists; resuming only the missing pinned CREATEs."
    else
      mp_die "REFUSED: SNMP network-rule schema exists without an exact empty final/prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" ]]; then
  # The two CREATEs auto-commit independently. After a matching receipt, exact schema may contain
  # legitimate tenant-owned policy and run-outcome rows. Before the first receipt, only the exact empty
  # final state or the exact empty policies-first prefix can recover, and only with the identity-bound
  # pre-DDL intent plus its original verified logical backup. Outcomes-first is always drift.
  if SELF_HEALING_V2_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: both Self-Healing v2 tables have the exact pinned schema and a matching receipt (${PRE_ROWS:-0} non-empty tables preserved)."
      mp_log "  receipt: $(basename "$SELF_HEALING_V2_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted Self-Healing v2 schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" ]]; then
    mp_die "REFUSED: an existing Self-Healing v2 object does not match the pinned resumable empty policies-first prefix - manual review required"
  fi
  SELF_HEALING_V2_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_self_healing_v2_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: both Self-Healing v2 tables are exact and empty; original backup verified byte-for-byte."
        mp_log "  receipt: $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      SELF_HEALING_V2_PARTIAL_RECOVERY="true"
      mp_log "NOTE: the exact empty Self-Healing v2 policies-first prefix exists; resuming only the missing pinned outcome-table CREATE."
    else
      mp_die "REFUSED: Self-Healing v2 schema exists without an exact empty final/policies-first prefix plus matching receipt or verified pre-DDL recovery intent - manual review required"
    fi
  fi
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ]]; then
  # One atomic ALTER changes the existing scripts table. The applier reports the exact pristine
  # prerequisite as schema_ok=false/drift=false and the exact final shape as schema_ok=true/drift=false;
  # every partial or malformed provenance object is drift. row_count counts rows carrying any provenance.
  [[ "$PRE_EXISTS" == "true" || "$PRE_EXISTS" == "false" ]] \
    && [[ "$PRE_SCHEMA_OK" == "true" || "$PRE_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_PARTIAL_CREATE_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
    && [[ "$PRE_DRIFT" == "true" || "$PRE_DRIFT" == "false" ]] \
    && [[ "$PRE_ROWS" =~ ^[0-9]+$ ]] \
    || mp_die "REFUSED: script-catalog provenance introspection contract is invalid"
  if [[ "$PRE_EXISTS" != "true" ]]; then
    mp_die "REFUSED: table $TABLE is absent - the portal tenancy schema must exist first"
  fi
  if SCRIPT_CATALOG_PROVENANCE_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_DRIFT" == "false" && "$PRE_PARTIAL_CREATE_OK" == "false" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: $TABLE catalog-provenance schema is exact and a matching receipt exists (${PRE_ROWS} provenanced rows preserved)."
      mp_log "  receipt: $(basename "$SCRIPT_CATALOG_PROVENANCE_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted $TABLE catalog-provenance schema no longer matches the pinned post-state - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ]]; then
    mp_die "REFUSED: $TABLE catalog-provenance schema is partial or does not match the pinned prerequisite/final state - manual review required"
  fi
  if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
    if [[ "$PRE_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_script_catalog_provenance_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
        || mp_die "could not write the recovered migration receipt"
      mp_log "MIGRATION RECOVERED: $TABLE catalog-provenance schema is exact and has zero provenanced rows; original backup verified byte-for-byte."
      mp_log "  prepared: $RECOVERY_PREPARED_AT"
      mp_log "  receipt : $(basename "$RECEIPT_FILE")"
      exit 0
    fi
    if [[ "$PRE_ROWS" != "0" ]]; then
      mp_die "REFUSED: populated $TABLE catalog-provenance schema exists without a matching receipt - manual review required"
    fi
    mp_die "REFUSED: exact empty $TABLE catalog-provenance schema exists without a matching receipt or verified pre-DDL recovery intent - manual review required"
  fi
  [[ "$PRE_ROWS" == "0" ]] \
    || mp_die "REFUSED: pristine $TABLE catalog-provenance prerequisite reported populated rows - manual review required"
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" ]]; then
  # Hybrid CREATE/CREATE/ALTER recovery contract. S0 is the exact pristine prerequisite, including zero
  # scripts using the reserved community_ namespace. S1/S2 are the only resumable auto-commit prefixes,
  # and must be exact + empty + backed by the original identity-bound intent. S3 never reruns the ALTER:
  # a matching receipt permits idempotent success; an exact empty S3 plus intent repairs only the receipt.
  [[ "$PRE_EXISTS" == "true" || "$PRE_EXISTS" == "false" ]] \
    && [[ "$PRE_SCHEMA_OK" == "true" || "$PRE_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_PARTIAL_CREATE_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
    && [[ "$PRE_DRIFT" == "true" || "$PRE_DRIFT" == "false" ]] \
    && [[ "$PRE_ROWS" =~ ^[0-9]+$ ]] \
    && [[ "$PRE_RECOVERY_STATE" == "S0" || "$PRE_RECOVERY_STATE" == "S1" \
          || "$PRE_RECOVERY_STATE" == "S2" || "$PRE_RECOVERY_STATE" == "S3" \
          || "$PRE_RECOVERY_STATE" == "DRIFT" ]] \
    || mp_die "REFUSED: script-community foundation introspection contract is invalid"

  if SCRIPT_COMMUNITY_FOUNDATION_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S3" && "$PRE_SCHEMA_OK" == "true" \
          && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: script-community foundation is exact with a matching receipt (${PRE_ROWS} non-empty community data surfaces preserved)."
      mp_log "  receipt: $(basename "$SCRIPT_COMMUNITY_FOUNDATION_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted script-community foundation no longer matches the pinned S3 post-state - manual review required"
  fi

  if [[ "$PRE_DRIFT" == "true" || "$PRE_RECOVERY_STATE" == "DRIFT" ]]; then
    mp_die "REFUSED: script-community foundation is wrong-order, malformed, nonempty-prefix, reserved-prefix-colliding, or partial scripts drift - manual review required"
  fi

  SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY="false"
  if [[ "$PRE_RECOVERY_STATE" == "S3" ]]; then
    if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_script_community_foundation_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
        || mp_die "could not write the recovered migration receipt"
      mp_log "MIGRATION RECOVERED: exact empty script-community S3 verified; original backup verified byte-for-byte. The scripts ALTER was not rerun."
      mp_log "  prepared: $RECOVERY_PREPARED_AT"
      mp_log "  receipt : $(basename "$RECEIPT_FILE")"
      exit 0
    fi
    if [[ "$PRE_ROWS" != "0" ]]; then
      mp_die "REFUSED: populated script-community S3 exists without a matching receipt - manual review required"
    fi
    mp_die "REFUSED: exact empty script-community S3 exists without a matching receipt or verified pre-DDL recovery intent - manual review required"
  fi

  if [[ "$PRE_RECOVERY_STATE" == "S1" || "$PRE_RECOVERY_STATE" == "S2" ]]; then
    if [[ "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "false" \
          && "$PRE_PARTIAL_CREATE_OK" == "true" && "$PRE_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_script_community_foundation_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY="true"
      if [[ "$PRE_RECOVERY_STATE" == "S1" ]]; then
        mp_log "NOTE: exact empty script-community S1 exists; resuming only withdrawals CREATE and the scripts ALTER with the original verified backup."
      else
        mp_log "NOTE: exact empty script-community S2 exists; resuming only the scripts ALTER with the original verified backup."
      fi
    else
      mp_die "REFUSED: script-community ${PRE_RECOVERY_STATE} requires exact empty ordered schema plus matching verified pre-DDL intent and original backup - manual review required"
    fi
  elif [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_SCHEMA_OK" == "false" \
       && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_ROWS" == "0" ]] \
      || mp_die "REFUSED: script-community S0 prerequisite is not exact or has a reserved community_ collision - manual review required"
  else
    mp_die "REFUSED: script-community recovery state is not an admitted S0/S1/S2/S3 state - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
  # One atomic online ALTER has only two admitted live states. I0 is the exact, possibly populated,
  # foundation with the index absent. I1 is that same exact foundation plus the one pinned Mine index.
  # A crash after MySQL commits the ALTER may leave populated I1 without a receipt; the original verified
  # intent closes that gap without replaying DDL. Every inconsistent field combination is refused.
  [[ "$PRE_EXISTS" == "true" || "$PRE_EXISTS" == "false" ]] \
    && [[ "$PRE_SCHEMA_OK" == "true" || "$PRE_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_FOUNDATION_SCHEMA_OK" == "true" || "$PRE_FOUNDATION_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_ROWS_ARE_PUBLICATION_ROWS" == "true" ]] \
    && [[ "$PRE_INDEX_EXISTS" == "true" || "$PRE_INDEX_EXISTS" == "false" ]] \
    && [[ "$PRE_INDEX_OK" == "true" || "$PRE_INDEX_OK" == "false" ]] \
    && [[ "$PRE_COLUMN" == "true" || "$PRE_COLUMN" == "false" ]] \
    && [[ "$PRE_COLUMN_OK" == "true" || "$PRE_COLUMN_OK" == "false" ]] \
    && [[ "$PRE_PARTIAL_CREATE_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
    && [[ "$PRE_DRIFT" == "true" || "$PRE_DRIFT" == "false" ]] \
    && [[ "$PRE_ROWS" =~ ^[0-9]+$ ]] \
    && [[ "$PRE_RECOVERY_STATE" == "I0" || "$PRE_RECOVERY_STATE" == "I1" \
          || "$PRE_RECOVERY_STATE" == "DRIFT" ]] \
    || mp_die "REFUSED: script-community Mine-index introspection contract is invalid"

  if SCRIPT_COMMUNITY_MINE_INDEX_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "I1" && "$PRE_EXISTS" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_FOUNDATION_SCHEMA_OK" == "true" \
          && "$PRE_INDEX_EXISTS" == "true" && "$PRE_INDEX_OK" == "true" \
          && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: script-community Mine publisher-history index is exact with a matching receipt (${PRE_ROWS} publication rows preserved)."
      mp_log "  receipt: $(basename "$SCRIPT_COMMUNITY_MINE_INDEX_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted script-community Mine-index schema no longer matches the pinned I1 post-state - manual review required"
  fi

  if [[ "$PRE_DRIFT" == "true" || "$PRE_RECOVERY_STATE" == "DRIFT" ]]; then
    mp_die "REFUSED: script-community foundation or Mine publisher-history index is drifted from I0/I1 - manual review required"
  fi

  if [[ "$PRE_RECOVERY_STATE" == "I1" ]]; then
    [[ "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_FOUNDATION_SCHEMA_OK" == "true" && "$PRE_INDEX_EXISTS" == "true" \
       && "$PRE_INDEX_OK" == "true" && "$PRE_COLUMN" == "true" \
       && "$PRE_COLUMN_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_DRIFT" == "false" ]] \
      || mp_die "REFUSED: script-community Mine-index I1 fields are inconsistent - manual review required"
    if INTENT_FIELDS="$(find_verified_script_community_mine_index_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
        || mp_die "could not write the recovered migration receipt"
      mp_log "MIGRATION RECOVERED: exact script-community Mine-index I1 verified with ${PRE_ROWS} publication rows preserved; original backup verified byte-for-byte. The ALTER was not rerun."
      mp_log "  prepared: $RECOVERY_PREPARED_AT"
      mp_log "  receipt : $(basename "$RECEIPT_FILE")"
      exit 0
    fi
    mp_die "REFUSED: populated or empty script-community Mine-index I1 exists without a matching receipt or verified pre-DDL recovery intent - manual review required"
  fi

  [[ "$PRE_RECOVERY_STATE" == "I0" && "$PRE_EXISTS" == "true" \
     && "$PRE_SCHEMA_OK" == "false" && "$PRE_FOUNDATION_SCHEMA_OK" == "true" \
     && "$PRE_INDEX_EXISTS" == "false" && "$PRE_INDEX_OK" == "false" \
     && "$PRE_COLUMN" == "false" && "$PRE_COLUMN_OK" == "false" \
     && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" ]] \
    || mp_die "REFUSED: script-community Mine-index I0 predecessor is not the exact foundation - manual review required"
elif [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" ]]; then
  # The clients ALTER and outbox CREATE are separate MySQL auto-commits. S0 is the exact pristine base;
  # S1 is only the exact empty clients extension; S2 is the exact final schema. Before the first receipt,
  # S1/S2 recovery requires the original identity-bound intent and byte-exact backup. After a receipt,
  # S2 may legitimately contain adopted customers and frozen lifecycle events.
  [[ "$PRE_EXISTS" == "true" || "$PRE_EXISTS" == "false" ]] \
    && [[ "$PRE_COLUMN" == "true" || "$PRE_COLUMN" == "false" ]] \
    && [[ "$PRE_COLUMN_OK" == "true" || "$PRE_COLUMN_OK" == "false" ]] \
    && [[ "$PRE_SCHEMA_OK" == "true" || "$PRE_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_PARTIAL_CREATE_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
    && [[ "$PRE_DRIFT" == "true" || "$PRE_DRIFT" == "false" ]] \
    && [[ "$PRE_PREREQUISITES_OK" == "true" || "$PRE_PREREQUISITES_OK" == "false" ]] \
    && [[ "$PRE_ROWS_ARE_MANAGED_OBJECTS" == "true" ]] \
    && [[ "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_CLIENTS_ROWS" =~ ^[0-9]+$ \
          && "$PRE_ADOPTED_CLIENTS" =~ ^[0-9]+$ && "$PRE_OUTBOX_ROWS" =~ ^[0-9]+$ ]] \
    && (( PRE_ROWS == PRE_ADOPTED_CLIENTS + PRE_OUTBOX_ROWS )) \
    && [[ "$PRE_RECOVERY_STATE" == "S0" || "$PRE_RECOVERY_STATE" == "S1" \
          || "$PRE_RECOVERY_STATE" == "S2" || "$PRE_RECOVERY_STATE" == "DRIFT" ]] \
    || mp_die "REFUSED: managed-customer outbox introspection contract is invalid"

  if MANAGED_CUSTOMER_OUTBOX_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" \
          && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
          && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: managed-customer S2 is exact with a matching receipt (${PRE_ADOPTED_CLIENTS} adopted clients and ${PRE_OUTBOX_ROWS} durable events preserved)."
      mp_log "  receipt: $(basename "$MANAGED_CUSTOMER_OUTBOX_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted managed-customer schema no longer matches the pinned S2 post-state - manual review required"
  fi

  if [[ "$PRE_DRIFT" == "true" || "$PRE_RECOVERY_STATE" == "DRIFT" \
        || "$PRE_PREREQUISITES_OK" != "true" ]]; then
    mp_die "REFUSED: managed-customer prerequisites or objects are malformed, populated at S1, or in a non-resumable order - manual review required"
  fi

  MANAGED_CUSTOMER_OUTBOX_PARTIAL_RECOVERY="false"
  if [[ "$PRE_RECOVERY_STATE" == "S2" ]]; then
    if [[ "$PRE_EXISTS" == "true" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
          && "$PRE_ROWS" == "0" && "$PRE_ADOPTED_CLIENTS" == "0" && "$PRE_OUTBOX_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_managed_customer_outbox_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
        || mp_die "could not write the recovered migration receipt"
      mp_log "MIGRATION RECOVERED: exact empty managed-customer S2 verified; original backup verified byte-for-byte. No DDL was replayed."
      mp_log "  prepared: $RECOVERY_PREPARED_AT"
      mp_log "  receipt : $(basename "$RECEIPT_FILE")"
      exit 0
    fi
    if [[ "$PRE_ROWS" != "0" ]]; then
      mp_die "REFUSED: populated managed-customer S2 exists without a matching receipt - manual review required"
    fi
    mp_die "REFUSED: exact empty managed-customer S2 exists without a matching receipt or verified pre-DDL intent - manual review required"
  elif [[ "$PRE_RECOVERY_STATE" == "S1" ]]; then
    if [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "true" \
          && "$PRE_ROWS" == "0" && "$PRE_ADOPTED_CLIENTS" == "0" && "$PRE_OUTBOX_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_managed_customer_outbox_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      MANAGED_CUSTOMER_OUTBOX_PARTIAL_RECOVERY="true"
      mp_log "NOTE: exact empty managed-customer S1 exists; resuming only the outbox CREATE with the original verified backup."
    else
      mp_die "REFUSED: managed-customer S1 requires the exact empty clients extension plus matching verified pre-DDL intent and original backup - manual review required"
    fi
  elif [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "false" && "$PRE_COLUMN_OK" == "false" \
       && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" \
       && "$PRE_ADOPTED_CLIENTS" == "0" && "$PRE_OUTBOX_ROWS" == "0" ]] \
      || mp_die "REFUSED: managed-customer S0 prerequisite is not exact - manual review required"
  else
    mp_die "REFUSED: managed-customer recovery state is not an admitted S0/S1/S2 state - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" ]]; then
  # A receipted final schema may later contain immutable identity history. Without a receipt, admit
  # only pristine S0 or the exact empty binding-first S1; never replay over a final or populated state.
  [[ "$PRE_EXISTS" == "true" || "$PRE_EXISTS" == "false" ]] \
    && [[ "$PRE_COLUMN" == "true" || "$PRE_COLUMN" == "false" ]] \
    && [[ "$PRE_COLUMN_OK" == "true" || "$PRE_COLUMN_OK" == "false" ]] \
    && [[ "$PRE_SCHEMA_OK" == "true" || "$PRE_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_PARTIAL_CREATE_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
    && [[ "$PRE_DRIFT" == "true" || "$PRE_DRIFT" == "false" ]] \
    && [[ "$PRE_PREREQUISITES_OK" == "true" || "$PRE_PREREQUISITES_OK" == "false" ]] \
    && [[ "$PRE_ROWS_ARE_IDENTITY_OBJECTS" == "true" ]] \
    && [[ "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_BINDING_ROWS" =~ ^[0-9]+$ \
          && "$PRE_OUTBOX_ROWS" =~ ^[0-9]+$ ]] \
    && (( PRE_ROWS == PRE_BINDING_ROWS + PRE_OUTBOX_ROWS )) \
    && [[ "$PRE_RECOVERY_STATE" == "S0" || "$PRE_RECOVERY_STATE" == "S1" \
          || "$PRE_RECOVERY_STATE" == "S2" || "$PRE_RECOVERY_STATE" == "DRIFT" ]] \
    || mp_die "REFUSED: managed-customer identity outbox introspection contract is invalid"

  if MANAGED_CUSTOMER_IDENTITY_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" \
          && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
          && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: managed-customer identity S2 is exact with a matching receipt (${PRE_BINDING_ROWS} bindings and ${PRE_OUTBOX_ROWS} immutable events preserved)."
      mp_log "  receipt: $(basename "$MANAGED_CUSTOMER_IDENTITY_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted managed-customer identity schema no longer matches pinned S2 - manual review required"
  fi
  if [[ "$PRE_DRIFT" == "true" || "$PRE_RECOVERY_STATE" == "DRIFT" \
        || "$PRE_PREREQUISITES_OK" != "true" ]]; then
    mp_die "REFUSED: managed-customer identity prerequisites or objects are drifted - manual review required"
  fi
  if [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "false" && "$PRE_SCHEMA_OK" == "false" \
       && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" \
       && "$PRE_BINDING_ROWS" == "0" && "$PRE_OUTBOX_ROWS" == "0" ]] \
      || mp_die "REFUSED: managed-customer identity S0 prerequisite is not exact - manual review required"
  elif [[ "$PRE_RECOVERY_STATE" == "S1" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
       && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" && "$PRE_BINDING_ROWS" == "0" \
       && "$PRE_OUTBOX_ROWS" == "0" ]] \
      || mp_die "REFUSED: managed-customer identity S1 is not the exact empty binding-first checkpoint - manual review required"
    mp_log "NOTE: exact empty managed-customer identity S1 found; the applier will resume only the pinned outbox and guard creation after a fresh verified backup."
  else
    mp_die "REFUSED: managed-customer identity recovery state is not an admitted S0/S1 state without a receipt - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_FAILURE_OUTBOX" ]]; then
  # A receipted final schema may legitimately contain health/failure history. Without a receipt,
  # admit only pristine S0 or the exact empty health-first S1; never replay over populated data.
  if WESTY_FAILURE_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_SCHEMA_OK" == "true" \
          && "$PRE_DRIFT" == "false" && "$PRE_ROWS_ARE_WESTY_OBJECTS" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: Westy failure-only S2 is exact with a matching receipt (${PRE_HEALTH_ROWS:-0} health and ${PRE_WESTY_OUTBOX_ROWS:-0} failure rows preserved)."
      mp_log "  receipt: $(basename "$WESTY_FAILURE_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted Westy failure-only schema no longer matches pinned S2 - manual review required"
  fi
  if [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "false" && "$PRE_SCHEMA_OK" == "false" \
       && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" \
       && "$PRE_HEALTH_ROWS" == "0" && "$PRE_WESTY_OUTBOX_ROWS" == "0" \
       && "$PRE_ROWS_ARE_WESTY_OBJECTS" == "true" ]] \
      || mp_die "REFUSED: Westy failure S0 prerequisite is not exact - manual review required"
  elif [[ "$PRE_RECOVERY_STATE" == "S1" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
       && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" && "$PRE_HEALTH_ROWS" == "0" \
       && "$PRE_WESTY_OUTBOX_ROWS" == "0" && "$PRE_ROWS_ARE_WESTY_OBJECTS" == "true" ]] \
      || mp_die "REFUSED: Westy failure S1 is not the exact empty health-first checkpoint - manual review required"
    mp_log "NOTE: exact empty Westy failure S1 found; the applier will resume only the pinned outbox CREATE after a fresh verified backup."
  else
    mp_die "REFUSED: Westy failure recovery state is not an admitted S0/S1 state without a receipt - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAGNOSTICS" ]]; then
  # A receipted final schema may legitimately contain session/probe evidence. Without a receipt,
  # admit only pristine S0 or the exact empty S1/S2 ordered prefixes; never replay over evidence.
  if WESTY_DIAG_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S3" && "$PRE_SCHEMA_OK" == "true" \
          && "$PRE_DRIFT" == "false" && "$PRE_ROWS_ARE_WESTY_DIAG_OBJECTS" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: Westy diagnostics S3 is exact with a matching receipt (${PRE_SESSIONS_ROWS:-0} sessions and ${PRE_PROBES_ROWS:-0} probe rows preserved)."
      mp_log "  receipt: $(basename "$WESTY_DIAG_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted Westy diagnostics schema no longer matches pinned S3 - manual review required"
  fi
  if [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "false" && "$PRE_SCHEMA_OK" == "false" \
       && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" \
       && "$PRE_SESSIONS_ROWS" == "0" && "$PRE_PROBES_ROWS" == "0" \
       && "$PRE_ROWS_ARE_WESTY_DIAG_OBJECTS" == "true" ]] \
      || mp_die "REFUSED: Westy diagnostics S0 prerequisite is not exact - manual review required"
  elif [[ "$PRE_RECOVERY_STATE" == "S1" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
       && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" && "$PRE_SESSIONS_ROWS" == "0" \
       && "$PRE_PROBES_ROWS" == "0" && "$PRE_ROWS_ARE_WESTY_DIAG_OBJECTS" == "true" ]] \
      || mp_die "REFUSED: Westy diagnostics S1 is not the exact permission-column checkpoint - manual review required"
    mp_log "NOTE: exact Westy diagnostics S1 found; the applier will resume only the pinned session/probe CREATEs after a fresh verified backup."
  elif [[ "$PRE_RECOVERY_STATE" == "S2" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
       && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" && "$PRE_SESSIONS_ROWS" == "0" \
       && "$PRE_PROBES_ROWS" == "0" && "$PRE_ROWS_ARE_WESTY_DIAG_OBJECTS" == "true" ]] \
      || mp_die "REFUSED: Westy diagnostics S2 is not the exact empty sessions checkpoint - manual review required"
    mp_log "NOTE: exact empty Westy diagnostics S2 found; the applier will resume only the pinned probe-ledger CREATE after a fresh verified backup."
  else
    mp_die "REFUSED: Westy diagnostics recovery state is not an admitted S0/S1/S2 state without a receipt - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" ]]; then
  verify_receipted_prerequisite "$MPM_ID_WESTY_DIAGNOSTICS" "Westy diagnostics" >/dev/null
  # The exact successor snapshot below admits only the pinned sessions schema plus our nullable marker.
  # The sessions ALTER and workflow CREATE are separate MySQL auto-commits. S0 is the exact pristine base;
  # S1 is only the exact empty session marker; S2 is the exact final schema. Before the first receipt,
  # S1/S2 recovery requires the original identity-bound intent and byte-exact backup. After a receipt,
  # S2 may legitimately contain marked sessions and durable workflow records.
  [[ "$PRE_EXISTS" == "true" || "$PRE_EXISTS" == "false" ]] \
    && [[ "$PRE_COLUMN" == "true" || "$PRE_COLUMN" == "false" ]] \
    && [[ "$PRE_COLUMN_OK" == "true" || "$PRE_COLUMN_OK" == "false" ]] \
    && [[ "$PRE_SCHEMA_OK" == "true" || "$PRE_SCHEMA_OK" == "false" ]] \
    && [[ "$PRE_PARTIAL_CREATE_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
    && [[ "$PRE_DRIFT" == "true" || "$PRE_DRIFT" == "false" ]] \
    && [[ "$PRE_PREREQUISITES_OK" == "true" || "$PRE_PREREQUISITES_OK" == "false" ]] \
    && [[ "$PRE_ROWS_ARE_WESTY_WORKFLOW_OBJECTS" == "true" ]] \
    && [[ "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_SESSIONS_ROWS" =~ ^[0-9]+$ \
          && "$PRE_MARKED_SESSIONS" =~ ^[0-9]+$ && "$PRE_WORKFLOWS_ROWS" =~ ^[0-9]+$ ]] \
    && (( PRE_ROWS == PRE_MARKED_SESSIONS + PRE_WORKFLOWS_ROWS )) \
    && [[ "$PRE_RECOVERY_STATE" == "S0" || "$PRE_RECOVERY_STATE" == "S1" \
          || "$PRE_RECOVERY_STATE" == "S2" || "$PRE_RECOVERY_STATE" == "DRIFT" ]] \
    || mp_die "REFUSED: Westy alert workflow outbox introspection contract is invalid"

  if WESTY_ALERT_WORKFLOWS_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" \
          && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
          && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: Westy alert workflow S2 is exact with a matching receipt (${PRE_MARKED_SESSIONS} marked sessions and ${PRE_WORKFLOWS_ROWS} workflow records preserved)."
      mp_log "  receipt: $(basename "$WESTY_ALERT_WORKFLOWS_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted Westy alert workflow schema no longer matches the pinned S2 post-state - manual review required"
  fi

  if [[ "$PRE_DRIFT" == "true" || "$PRE_RECOVERY_STATE" == "DRIFT" \
        || "$PRE_PREREQUISITES_OK" != "true" ]]; then
    mp_die "REFUSED: Westy alert workflow prerequisites or objects are malformed, populated at S1, or in a non-resumable order - manual review required"
  fi

  WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY="false"
  if [[ "$PRE_RECOVERY_STATE" == "S2" ]]; then
    if [[ "$PRE_EXISTS" == "true" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
          && "$PRE_ROWS" == "0" && "$PRE_MARKED_SESSIONS" == "0" && "$PRE_WORKFLOWS_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_historical_feature_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
        || mp_die "could not write the recovered migration receipt"
      mp_log "MIGRATION RECOVERED: exact empty Westy alert workflow S2 verified; original backup verified byte-for-byte. No DDL was replayed."
      mp_log "  prepared: $RECOVERY_PREPARED_AT"
      mp_log "  receipt : $(basename "$RECEIPT_FILE")"
      exit 0
    fi
    if [[ "$PRE_ROWS" != "0" ]]; then
      mp_die "REFUSED: populated Westy alert workflow S2 exists without a matching receipt - manual review required"
    fi
    mp_die "REFUSED: exact empty Westy alert workflow S2 exists without a matching receipt or verified pre-DDL intent - manual review required"
  elif [[ "$PRE_RECOVERY_STATE" == "S1" ]]; then
    if [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "true" && "$PRE_COLUMN_OK" == "true" \
          && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "true" \
          && "$PRE_ROWS" == "0" && "$PRE_MARKED_SESSIONS" == "0" && "$PRE_WORKFLOWS_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_historical_feature_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY="true"
      mp_log "NOTE: exact empty Westy alert workflow S1 exists; resuming only the workflow CREATE with the original verified backup."
    else
      mp_die "REFUSED: Westy alert workflow S1 requires the exact empty session marker plus matching verified pre-DDL intent and original backup - manual review required"
    fi
  elif [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_COLUMN" == "false" && "$PRE_COLUMN_OK" == "false" \
       && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" \
       && "$PRE_MARKED_SESSIONS" == "0" && "$PRE_WORKFLOWS_ROWS" == "0" ]] \
      || mp_die "REFUSED: Westy alert workflow S0 prerequisite is not exact - manual review required"
  else
    mp_die "REFUSED: Westy alert workflow recovery state is not an admitted S0/S1/S2 state - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" ]]; then
  # A receipted final schema may legitimately contain follow-up evidence. Without a receipt, admit only
  # pristine S0 — the single CREATE is the final state, so there is no empty resumable prefix and the
  # runner never replays over evidence.
  if WESTY_DIAG_FOLLOWUPS_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S1" && "$PRE_SCHEMA_OK" == "true" \
          && "$PRE_DRIFT" == "false" && "$PRE_ROWS_ARE_WESTY_DIAG_FOLLOWUPS_OBJECTS" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: Westy diagnostics follow-ups S1 is exact with a matching receipt (${PRE_FOLLOWUPS_ROWS:-0} follow-up rows preserved)."
      mp_log "  receipt: $(basename "$WESTY_DIAG_FOLLOWUPS_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted Westy diagnostics follow-ups schema no longer matches pinned S1 - manual review required"
  fi
  if [[ "$PRE_RECOVERY_STATE" == "S0" ]]; then
    [[ "$PRE_EXISTS" == "false" && "$PRE_SCHEMA_OK" == "false" \
       && "$PRE_PARTIAL_CREATE_OK" == "false" && "$PRE_DRIFT" == "false" && "$PRE_ROWS" == "0" \
       && "$PRE_FOLLOWUPS_ROWS" == "0" \
       && "$PRE_ROWS_ARE_WESTY_DIAG_FOLLOWUPS_OBJECTS" == "true" ]] \
      || mp_die "REFUSED: Westy diagnostics follow-ups S0 prerequisite is not exact - manual review required"
  else
    mp_die "REFUSED: Westy diagnostics follow-ups recovery state is not an admitted S0 state without a receipt - manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_TERMINAL" ]]; then
  # The v2 catalog pins both the predecessor and final desktop/shell definitions.
  # Their original receipts remain mandatory; the v1 appliers deliberately reject the v2 columns.
  verify_receipted_prerequisite "$MPM_ID_ENDPOINT_SHELL" "Endpoint shell" >/dev/null
  verify_receipted_prerequisite "$MPM_ID_DESKTOP_SESSIONS" "Desktop sessions" >/dev/null
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_ALERT_QUEUE" "$HERE/apply_westy_alert_queue_migration.php" "Westy alert queue"
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_CAPABILITY_POLICY" "$HERE/apply_westy_capability_policy_migration.php" "Westy capability policy"
  if TERMINAL_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    [[ "$PRE_RECOVERY_STATE" == "T6" && "$PRE_SCHEMA_OK" == "true" && "$PRE_DRIFT" == "false" \
       && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_EXISTS" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" ]] \
      || mp_die "REFUSED: receipted terminal v2 schema drift; retain original evidence"
    TERMINAL_INTENT="$(find_verified_historical_feature_intent)" \
      || mp_die "REFUSED: terminal v2 original intent or backup missing"
    IFS=$'\t' read -r TERMINAL_BACKUP TERMINAL_BACKUP_SHA _TERMINAL_AT TERMINAL_TARGET <<< "$TERMINAL_INTENT"
    # shellcheck disable=SC2016
    "$MP_PHP" -r '$r=json_decode(file_get_contents($argv[1]),true);exit(($r["backupFile"]??null)===$argv[2]&&($r["backupSha256"]??null)===$argv[3]&&($r["targetSha"]??null)===$argv[4]?0:1);' \
      "$TERMINAL_RECEIPT" "$TERMINAL_BACKUP" "$TERMINAL_BACKUP_SHA" "$TERMINAL_TARGET" \
      || mp_die "REFUSED: terminal receipt and original intent do not match"
    mp_log "MIGRATION ALREADY APPLIED: exact terminal v2 schema, original receipt, intent and backup verified; history preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "T0" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_DATA_SHA256" =~ ^[0-9a-f]{64}$ ]] \
    || mp_die "REFUSED: terminal v2 requires exact predecessor; partial or unreceipted final DDL needs operator recovery, never replay"
  if (find_verified_historical_feature_intent >/dev/null); then
    mp_die "REFUSED: original terminal intent exists; preserve original evidence for operator recovery"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
  if (find_strong_migration_receipt "$MIG_ID" >/dev/null); then
    [[ "$PRE_RECOVERY_STATE" == "W1" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_DATA_SHA256" =~ ^[0-9a-f]{64}$ ]] \
      || mp_die "REFUSED: receipted workspace schema drift; retain receipts and backup"
    mp_log "MIGRATION ALREADY APPLIED: exact workspace schema and matching protected receipt; customer history preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "W0" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_DATA_SHA256" =~ ^[0-9a-f]{64}$ ]] \
    || mp_die "REFUSED: workspace migration requires exact predecessor; unreceipted post-DDL state needs manual review, never replay"
  verify_receipted_prerequisite "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS" "Customer device operations" >/dev/null
elif [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_SHELL" ]]; then
  verify_exact_receipted_prerequisite "$MPM_ID_DESKTOP_SESSIONS" "$HERE/apply_desktop_sessions_migration.php" "Desktop sessions"
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_ALERT_QUEUE" "$HERE/apply_westy_alert_queue_migration.php" "Westy alert queue"
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_CAPABILITY_POLICY" "$HERE/apply_westy_capability_policy_migration.php" "Westy capability policy"
  if (find_strong_migration_receipt "$MIG_ID" >/dev/null); then
    [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_ROWS" =~ ^[0-9]+$ ]] || mp_die "REFUSED: receipted endpoint shell schema drift; retain original evidence"
    mp_log "MIGRATION ALREADY APPLIED: exact endpoint shell schema and original verified receipt; private history preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "S0" && "$PRE_EXISTS" == "false" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" == "0" ]] || mp_die "REFUSED: endpoint shell migration requires pristine S0; partial or unreceipted DDL requires operator recovery, never replay"
elif [[ "$MIG_ID" == "$MPM_ID_DESKTOP_SESSIONS" ]]; then
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_ALERT_QUEUE" "$HERE/apply_westy_alert_queue_migration.php" "Westy alert queue"
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_CAPABILITY_POLICY" "$HERE/apply_westy_capability_policy_migration.php" "Westy capability policy"
  if (find_strong_migration_receipt "$MIG_ID" >/dev/null); then
    [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_ROWS" =~ ^[0-9]+$ ]] || mp_die "REFUSED: receipted desktop schema drift; retain original evidence"
    mp_log "MIGRATION ALREADY APPLIED: exact desktop schema and original verified receipt; private history preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "S0" && "$PRE_EXISTS" == "false" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" == "0" ]] || mp_die "REFUSED: desktop migration requires pristine S0; partial or unreceipted DDL requires operator recovery, never replay"
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_CAPABILITY_POLICY" ]]; then
  verify_exact_receipted_prerequisite "$MPM_ID_WESTY_ALERT_QUEUE" "$HERE/apply_westy_alert_queue_migration.php" "Westy alert queue"
  if (find_strong_migration_receipt "$MIG_ID" >/dev/null); then
    [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_ROWS" =~ ^[0-9]+$ ]] || mp_die "REFUSED: receipted capability schema drift; retain original evidence"
    mp_log "MIGRATION ALREADY APPLIED: exact capability schema and verified receipt; policy and Stop history preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "S0" && "$PRE_EXISTS" == "false" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" == "0" ]] || mp_die "REFUSED: capability migration requires pristine S0; partial or unreceipted DDL requires operator recovery, never replay"
elif [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_SECURITY_ORDERS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION" || "$MIG_ID" == "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES" ||"$MIG_ID" == "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS" || "$MIG_ID" == "$MPM_ID_WESTY_ALERT_QUEUE" || "$MIG_ID" == "$MPM_ID_NATIVE_AGENT_OPERATIONS" || "$MIG_ID" == "$MPM_ID_AGENT_UPDATE_POLICY" || "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_OPERATIONS" || "$MIG_ID" == "$MPM_ID_UNIFI_NETWORK" || "$MIG_ID" == "$MPM_ID_UNIFI_ACCOUNT_SITES" ]]; then
  if (find_strong_migration_receipt "$MIG_ID" >/dev/null); then
    [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_ROWS" =~ ^[0-9]+$ ]] || mp_die "REFUSED: receipted operations schema drift; manual review required"
    mp_log "MIGRATION ALREADY APPLIED: exact operations schema and matching receipt; rows preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "S0" && "$PRE_EXISTS" == "false" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" == "0" ]] || mp_die "REFUSED: operations migration requires pristine S0; partial or unreceipted state needs review"
elif [[ "$MIG_ID" == "$MPM_ID_TENANT_BRANDING" ]]; then
  if (find_strong_migration_receipt "$MIG_ID" >/dev/null); then
    [[ "$PRE_RECOVERY_STATE" == "S1" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "true" \
       && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
       && "$PRE_ROWS" =~ ^[0-9]+$ ]] || mp_die "REFUSED: receipted branding schema drift; manual review required"
    mp_log "MIGRATION ALREADY APPLIED: exact branding schema and matching receipt; tenant settings preserved."
    exit 0
  fi
  [[ "$PRE_RECOVERY_STATE" == "S0" && "$PRE_EXISTS" == "true" && "$PRE_SCHEMA_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_ROWS" =~ ^[0-9]+$ ]] || mp_die "REFUSED: branding requires exact T-6 and pristine branding S0; unreceipted or partial state needs review"
elif [[ "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ]]; then
  # A receipted exact S2 may legitimately contain enrolled enterprises/devices later. Before the first
  # receipt, only pristine S0 is admitted; any one-table prefix or schema mismatch requires manual review.
  if ANDROID_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_RECOVERY_STATE" == "S2" && "$PRE_EXISTS" == "true" \
          && "$PRE_SCHEMA_OK" == "true" && "$PRE_PARTIAL_CREATE_OK" == "false" \
          && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" \
          && "$PRE_ROWS" =~ ^[0-9]+$ && "$PRE_ANDROID_MAPPINGS_ROWS" =~ ^[0-9]+$ \
          && "$PRE_ANDROID_DEVICES_ROWS" =~ ^[0-9]+$ && "$PRE_ROWS_ARE_ANDROID_OBJECTS" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: Android device management S2 is exact with a matching receipt (${PRE_ANDROID_MAPPINGS_ROWS} enterprise mappings and ${PRE_ANDROID_DEVICES_ROWS} devices preserved)."
      mp_log "  receipt: $(basename "$ANDROID_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted Android device management schema no longer matches pinned S2 - manual review required"
  fi
  [[ "$PRE_RECOVERY_STATE" == "S0" && "$PRE_EXISTS" == "false" \
     && "$PRE_SCHEMA_OK" == "false" && "$PRE_PARTIAL_CREATE_OK" == "false" \
     && "$PRE_DRIFT" == "false" && "$PRE_PREREQUISITES_OK" == "true" \
     && "$PRE_ROWS" == "0" && "$PRE_ANDROID_MAPPINGS_ROWS" == "0" \
     && "$PRE_ANDROID_DEVICES_ROWS" == "0" && "$PRE_ROWS_ARE_ANDROID_OBJECTS" == "true" ]] \
    || mp_die "REFUSED: Android device management requires pristine S0 before first apply; partial, populated, or drifted state needs manual review"
elif [[ "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" && "$PRE_EXISTS" == "true" ]]; then
  if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_ROWS" == "0" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE exists with the exact empty schema and a matching receipt."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
  if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_ROWS" == "0" ]] \
      && INTENT_FIELDS="$(find_verified_tenant_provision_intent)"; then
    IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
    RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
    RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
      || mp_die "could not write the recovered migration receipt"
    mp_log "MIGRATION RECOVERED: $TABLE is exact and empty; the pre-DDL intent and original logical backup verified byte-for-byte."
    mp_log "  prepared: $RECOVERY_PREPARED_AT"
    mp_log "  backup  : $RECOVERY_BACKUP_BASE"
    mp_log "  receipt : $(basename "$RECEIPT_FILE")"
    exit 0
  fi
  mp_die "REFUSED: table $TABLE already exists without an exact empty schema plus matching receipt or verified pre-DDL recovery intent — manual review required"
elif [[ "$MIG_ID" == "$MPM_ID_SMARTER_ALERTS" ]]; then
  # After its first receipt the workflow table may legitimately contain tenant-owned assignments and
  # mute state. Before that receipt, only an exact empty table plus its verified pre-DDL intent may close
  # a CREATE/receipt crash gap; any data or schema drift requires manual review.
  if SMARTER_ALERTS_RECEIPT="$(find_strong_migration_receipt "$MIG_ID")"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: $TABLE has the exact schema and a matching receipt (${PRE_ROWS:-0} workflow rows preserved)."
      mp_log "  receipt: $(basename "$SMARTER_ALERTS_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted $TABLE schema no longer matches the pinned post-state — manual review required"
  fi
  if [[ "$PRE_EXISTS" == "true" ]]; then
    if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_ROWS" == "0" ]] \
        && INTENT_FIELDS="$(find_verified_smarter_alerts_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT RECOVERY_INTENT_TARGET <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA" "$RECOVERY_INTENT_TARGET")" \
        || mp_die "could not write the recovered migration receipt"
      mp_log "MIGRATION RECOVERED: $TABLE is exact and empty; the pre-DDL intent and original logical backup verified byte-for-byte."
      mp_log "  receipt: $(basename "$RECEIPT_FILE")"
      exit 0
    fi
    mp_die "REFUSED: table $TABLE exists without an exact empty schema plus matching receipt or verified pre-DDL recovery intent — manual review required"
  fi
elif [[ "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" ]]; then
  # An exact, receipted table may legitimately contain per-user presentation rows after release. If a
  # matching receipt exists but the live schema is no longer exact, that is post-apply drift — never let
  # the older pre-DDL intent masquerade it as an interrupted first apply.
  if ONBOARDING_RECEIPT="$(find_matching_onboarding_receipt)"; then
    if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
      mp_log "MIGRATION ALREADY APPLIED: $TABLE has the exact schema and a matching receipt (${PRE_ROWS:-0} rows preserved)."
      mp_log "  receipt: $(basename "$ONBOARDING_RECEIPT")"
      exit 0
    fi
    mp_die "REFUSED: receipted $TABLE schema no longer matches the pinned post-state — manual review required"
  fi

  ONBOARDING_PARTIAL_RECOVERY="false"
  if [[ "$PRE_EXISTS" == "true" ]]; then
    # Before the first receipt, only an EMPTY exact final table or the EMPTY exact CREATE-without-FKs
    # recovery shape may proceed, and only with the verified pre-DDL intent + original backup.
    if [[ "$PRE_ROWS" == "0" && ( "$PRE_SCHEMA_OK" == "true" || "$PRE_PARTIAL_CREATE_OK" == "true" ) ]] \
        && INTENT_FIELDS="$(find_verified_onboarding_tutorial_intent)"; then
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
          || mp_die "could not write the recovered migration receipt"
        mp_log "MIGRATION RECOVERED: $TABLE is exact and empty; the pre-DDL intent and original logical backup verified byte-for-byte."
        mp_log "  prepared: $RECOVERY_PREPARED_AT"
        mp_log "  backup  : $RECOVERY_BACKUP_BASE"
        mp_log "  receipt : $(basename "$RECEIPT_FILE")"
        exit 0
      fi
      ONBOARDING_PARTIAL_RECOVERY="true"
      mp_log "NOTE: $TABLE is the exact empty CREATE-before-FK state; resuming only the pinned foreign keys using the verified original backup."
    else
      mp_die "REFUSED: table $TABLE already exists without an exact empty final/partial schema plus matching receipt or verified pre-DDL recovery intent — manual review required"
    fi
  fi
elif [[ "$PRE_EXISTS" == "true" ]]; then
  # 4A.4: idempotent retry ONLY when the schema is exact, the table is empty, AND a matching receipt exists.
  if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_ROWS" == "0" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE exists with the exact schema, is empty, and has a matching receipt."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
  mp_die "REFUSED: table $TABLE already exists but does not match the expected empty pinned schema with a matching receipt — manual review required"
fi

# ── Verified logical backup BEFORE the first apply (fail-closed if it cannot be created + verified). ──────
if [[ "${ONBOARDING_PARTIAL_RECOVERY:-false}" == "true" || "${SNMP_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_CLIENT_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_HEALTH_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_NETWORK_ALERTS_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_INTERFACES_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_LLDP_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_IFH_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SNMP_NRULES_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SELF_HEALING_V2_PARTIAL_RECOVERY:-false}" == "true" \
      || "${SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY:-false}" == "true" \
      || "${MANAGED_CUSTOMER_OUTBOX_PARTIAL_RECOVERY:-false}" == "true" \
      || "${WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY:-false}" == "true" \
      || "${MANAGED_PROVIDERS_PARTIAL_RECOVERY:-false}" == "true" ]]; then
  # Keep the original pre-DDL rollback point. The intent verifier immediately above already re-hashed
  # this exact backup before authorizing the partial foreign-key resume.
  TS="$(date -u +%Y%m%dT%H%M%SZ)"
  BACKUP_FILE="$MP_BACKUP_ROOT/$RECOVERY_BACKUP_BASE"
  BACKUP_SHA="$RECOVERY_BACKUP_SHA"
else
  command -v "$MP_MYSQLDUMP" >/dev/null 2>&1 || mp_die "backup tool ($MP_MYSQLDUMP) is unavailable — refusing to migrate without a backup"
  EVIDENCE_PREFERRED_TS="$(date -u +%Y%m%dT%H%M%SZ)"
  EVIDENCE_SLOT="$(reserve_evidence_slot "$EVIDENCE_PREFERRED_TS" "$TARGET_SHA" all)" \
    || mp_die "could not reserve a collision-free backup/intent/receipt evidence identity"
  IFS=$'\t' read -r TS EVIDENCE_RESERVATION <<< "$EVIDENCE_SLOT"
  [[ -n "$EVIDENCE_RESERVATION" && -d "$EVIDENCE_RESERVATION" ]] \
    || mp_die "migration evidence reservation is invalid"
  DEFAULTS_FILE="$MP_BACKUP_ROOT/.mp-migrate-defaults-$$.cnf"
  DB_NAME="$("$MP_PHP" "$APPLIER" backup-defaults --portal-root "$CONFIG_PORTAL" --out "$DEFAULTS_FILE")" \
    || mp_die "could not prepare the backup credentials file"
  [[ -n "$DB_NAME" ]] || mp_die "database name unavailable for backup"

  BACKUP_FILE="$MP_BACKUP_ROOT/milepost-dbbackup-$TS-$TARGET_SHA.sql"
  BACKUP_TMP="$(mktemp "$MP_BACKUP_ROOT/.mp-dbbackup-$TS-$TARGET_SHA.tmp.XXXXXX")" \
    || mp_die "could not create the logical-backup temporary file"
  umask 077
  # Credentials come ONLY from the mode-0600 defaults file; the password never appears on the command line.
  if ! "$MP_MYSQLDUMP" --defaults-extra-file="$DEFAULTS_FILE" --single-transaction --routines --triggers \
        --skip-comments --databases "$DB_NAME" > "$BACKUP_TMP" 2>/dev/null; then
    rm -f "$DEFAULTS_FILE" 2>/dev/null || true; DEFAULTS_FILE=""
    rm -f "$BACKUP_TMP" 2>/dev/null || true; BACKUP_TMP=""
    mp_die "database backup failed — refusing to migrate"
  fi
  rm -f "$DEFAULTS_FILE" 2>/dev/null || true; DEFAULTS_FILE=""

  BACKUP_SIZE="$(wc -c < "$BACKUP_TMP" | tr -d ' ')"
  [[ "$BACKUP_SIZE" =~ ^[0-9]+$ ]] || mp_die "database backup size is unreadable — refusing to migrate"
  (( BACKUP_SIZE > 0 )) || mp_die "database backup is empty — refusing to migrate"
  BACKUP_SHA="$(mp_sha256 "$BACKUP_TMP")"
  if ! chmod 0600 "$BACKUP_TMP" \
      || ! ln -T -- "$BACKUP_TMP" "$BACKUP_FILE" 2>/dev/null; then
    rm -f "$BACKUP_TMP" 2>/dev/null || true; BACKUP_TMP=""
    mp_die "could not finalize the logical backup without clobbering existing evidence"
  fi
  rm -f "$BACKUP_TMP" 2>/dev/null || true; BACKUP_TMP=""
  mp_log "verified logical backup: $(basename "$BACKUP_FILE") (${BACKUP_SIZE}B, sha256 ${BACKUP_SHA})"
fi

# Only these named auto-committing migrations get proactive recovery markers. Existing catalog entries
# retain their frozen rules. The marker is evidence, not authority: recovery also requires the migration's
# exact safe live state (the Mine-index I1 path may be populated because its ALTER preserves rows). A partial
# resumable migration reuses its already-verified original marker/backup.
if [[ ( "$MIG_ID" == "$MPM_ID_ENDPOINT_TERMINAL" || "$MIG_ID" == "$MPM_ID_ENDPOINT_SHELL" || "$MIG_ID" == "$MPM_ID_DESKTOP_SESSIONS" || "$MIG_ID" == "$MPM_ID_WESTY_CAPABILITY_POLICY" || "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" || "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" || "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" || "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" \
        || "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" \
        || "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" \
        || "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" || "$MIG_ID" == "$MPM_ID_SMARTER_ALERTS" \
        || "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" \
        || "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" \
        || "$MIG_ID" == "$MPM_ID_MANAGED_PROVIDERS" \
        || "$MIG_ID" == "$MPM_ID_BUSINESS_SIGNUPS" \
        || "$MIG_ID" == "$MPM_ID_WESTY_FAILURE_OUTBOX" \
        || "$MIG_ID" == "$MPM_ID_WESTY_DIAGNOSTICS" \
        || "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" \
        || "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" \
        || "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ) \
      && "${ONBOARDING_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_CLIENT_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_HEALTH_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_NETWORK_ALERTS_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_INTERFACES_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_LLDP_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_IFH_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_NRULES_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SELF_HEALING_V2_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY:-false}" != "true" \
      && "${MANAGED_CUSTOMER_OUTBOX_PARTIAL_RECOVERY:-false}" != "true" \
      && "${WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY:-false}" != "true" \
      && "${MANAGED_PROVIDERS_PARTIAL_RECOVERY:-false}" != "true" ]]; then
  INTENT_FILE="$MP_BACKUP_ROOT/milepost-migration-intent-$TS-$TARGET_SHA.json"
  INTENT_TMP="$(mktemp "$MP_BACKUP_ROOT/.mp-migration-intent-$TS-$TARGET_SHA.tmp.XXXXXX")" \
    || mp_die "could not create the pre-DDL recovery-intent temporary file"
  umask 077
  if ! cat > "$INTENT_TMP" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "$MIG_ID",
  "table": "$TABLE",
  "checksum": "$(mpm_field "$MIG_ID" exec_sha256)",
  "targetSha": "$TARGET_SHA",
  "preparedAtUtc": "$TS",
  "backupFile": "$(basename "$BACKUP_FILE")",
  "backupSha256": "$BACKUP_SHA",
  "backupSizeBytes": $BACKUP_SIZE,
  "verification": "backup_verified"
}
JSON
  then
    rm -f "$INTENT_TMP" 2>/dev/null || true; INTENT_TMP=""
    mp_die "could not write the pre-DDL recovery-intent temporary file"
  fi
  if ! chmod 0600 "$INTENT_TMP" \
      || ! ln -T -- "$INTENT_TMP" "$INTENT_FILE" 2>/dev/null; then
    rm -f "$INTENT_TMP" 2>/dev/null || true; INTENT_TMP=""
    mp_die "could not finalize the pre-DDL recovery intent without clobbering existing evidence"
  fi
  rm -f "$INTENT_TMP" 2>/dev/null || true
  INTENT_TMP=""
  mp_log "prepared bounded pre-DDL recovery intent: $(basename "$INTENT_FILE")"
fi

# ── Apply the pinned additive DDL, then verify its exact migration-specific post-state. ─────────────────
APPLIER_EXTRA_ARGS=()
if [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_TERMINAL" ]]; then
  APPLIER_EXTRA_ARGS=(--receipt "$MP_BACKUP_ROOT/milepost-terminal-apply-$TS-$TARGET_SHA.jsonl"
    --expect-rows "$PRE_ROWS" --expect-data-sha256 "$PRE_DATA_SHA256"
    --confirm 'APPLY REVIEWED TERMINAL V2 UNDER WRITE FREEZE')
fi
if [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
  # Recheck the pre-backup content under the advisory lock; external writer freeze remains required.
  APPLIER_EXTRA_ARGS=(--receipt "$MP_BACKUP_ROOT/milepost-workspace-apply-$TS-$TARGET_SHA.jsonl"
    --expect-rows "$PRE_ROWS" --expect-data-sha256 "$PRE_DATA_SHA256"
    --confirm 'APPLY REVIEWED WORKSPACE CONSTRAINTS UNDER WRITE FREEZE')
fi
APPLY_JSON="$("$MP_PHP" "$APPLIER" apply --portal-root "$CONFIG_PORTAL" --migration-file "$PAYLOAD" "${APPLIER_EXTRA_ARGS[@]}")" \
  || mp_die "migration apply failed — the verified backup is preserved at $(basename "$BACKUP_FILE")"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
apply_ok="$(printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo ($j["ok"]??false)?"true":"false";')"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
apply_rows="$(printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo (string)($j["row_count"]??"");')"
if [[ "$apply_ok" != "true" ]]; then
  mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_TERMINAL" ]]; then
  # shellcheck disable=SC2016
  printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '
    $j=json_decode(stream_get_contents(STDIN),true);
    exit(($j["recovery_state"]??"")==="T6" && ($j["schema_ok"]??false)===true
      && ($j["drift"]??true)===false && ($j["prerequisites_ok"]??false)===true
      && ($j["table_exists"]??false)===true && ($j["partial_create_ok"]??true)===false
      && (string)($j["row_count"]??-1)===$argv[1] && ($j["data_sha256"]??"")===$argv[2] ? 0 : 1);
  ' "$PRE_ROWS" "$PRE_DATA_SHA256" \
    || mp_die "terminal v2 migration postflight failed; retain write freeze, intent and verified backup"
fi
if [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
  # shellcheck disable=SC2016
  printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '
    $j=json_decode(stream_get_contents(STDIN),true);
    exit(($j["recovery_state"]??"")==="W1" && ($j["schema_ok"]??false)===true
      && ($j["drift"]??true)===false && ($j["prerequisites_ok"]??false)===true
      && ($j["table_exists"]??false)===true && ($j["partial_create_ok"]??true)===false
      && (string)($j["row_count"]??-1)===$argv[1] && ($j["data_sha256"]??"")===$argv[2] ? 0 : 1);
  ' "$PRE_ROWS" "$PRE_DATA_SHA256" \
    || mp_die "workspace migration postflight failed; retain write freeze, intent and verified backup"
fi
if [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
  # Do not reduce this populated, row-preserving ALTER to the legacy zero-row check below. Require the full
  # selected I1 contract and the same publication count observed at I0 before recording success.
  # shellcheck disable=SC2016
  apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(apply_field recovery_state)"
  APPLY_SCHEMA_OK="$(apply_field schema_ok)"
  APPLY_FOUNDATION_SCHEMA_OK="$(apply_field foundation_schema_ok)"
  APPLY_ROWS_ARE_PUBLICATION_ROWS="$(apply_field row_count_is_publication_row_count)"
  APPLY_INDEX_EXISTS="$(apply_field index_exists)"
  APPLY_INDEX_OK="$(apply_field index_ok)"
  APPLY_COLUMN="$(apply_field column_exists)"
  APPLY_COLUMN_OK="$(apply_field column_ok)"
  APPLY_PARTIAL_CREATE_OK="$(apply_field partial_create_ok)"
  APPLY_DRIFT="$(apply_field drift)"
  [[ "$apply_rows" =~ ^[0-9]+$ && "$apply_rows" == "$PRE_ROWS" \
     && "$APPLY_RECOVERY_STATE" == "I1" && "$APPLY_SCHEMA_OK" == "true" \
     && "$APPLY_FOUNDATION_SCHEMA_OK" == "true" && "$APPLY_ROWS_ARE_PUBLICATION_ROWS" == "true" \
     && "$APPLY_INDEX_EXISTS" == "true" && "$APPLY_INDEX_OK" == "true" \
     && "$APPLY_COLUMN" == "true" && "$APPLY_COLUMN_OK" == "true" \
     && "$APPLY_PARTIAL_CREATE_OK" == "false" && "$APPLY_DRIFT" == "false" ]] \
    || mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" ]]; then
  # The protected applier checkpoints S1 internally. Close the runner side by requiring exact empty S2,
  # unchanged legacy client count, and the full managed-object count contract before writing a receipt.
  # shellcheck disable=SC2016
  managed_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(managed_apply_field recovery_state)"
  APPLY_EXISTS="$(managed_apply_field table_exists)"
  APPLY_COLUMN="$(managed_apply_field column_exists)"
  APPLY_COLUMN_OK="$(managed_apply_field column_ok)"
  APPLY_SCHEMA_OK="$(managed_apply_field schema_ok)"
  APPLY_PARTIAL_CREATE_OK="$(managed_apply_field partial_create_ok)"
  APPLY_DRIFT="$(managed_apply_field drift)"
  APPLY_PREREQUISITES_OK="$(managed_apply_field prerequisites_ok)"
  APPLY_CLIENTS_ROWS="$(managed_apply_field clients_row_count)"
  APPLY_ADOPTED_CLIENTS="$(managed_apply_field adopted_client_count)"
  APPLY_OUTBOX_ROWS="$(managed_apply_field outbox_row_count)"
  APPLY_ROWS_ARE_MANAGED_OBJECTS="$(managed_apply_field row_count_is_managed_customer_object_count)"
  [[ "$apply_rows" == "0" && "$APPLY_RECOVERY_STATE" == "S2" \
     && "$APPLY_EXISTS" == "true" && "$APPLY_COLUMN" == "true" && "$APPLY_COLUMN_OK" == "true" \
     && "$APPLY_SCHEMA_OK" == "true" && "$APPLY_PARTIAL_CREATE_OK" == "false" \
     && "$APPLY_DRIFT" == "false" && "$APPLY_PREREQUISITES_OK" == "true" \
     && "$APPLY_CLIENTS_ROWS" =~ ^[0-9]+$ && "$APPLY_CLIENTS_ROWS" == "$PRE_CLIENTS_ROWS" \
     && "$APPLY_ADOPTED_CLIENTS" == "0" && "$APPLY_OUTBOX_ROWS" == "0" \
     && "$APPLY_ROWS_ARE_MANAGED_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" ]]; then
  # The applier checkpoints the immutable binding S1 internally. The first protected apply must end
  # at exact empty S2 before any receipt is written; no binding or event is created by migration.
  # shellcheck disable=SC2016
  identity_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(identity_apply_field recovery_state)"
  APPLY_EXISTS="$(identity_apply_field table_exists)"
  APPLY_COLUMN="$(identity_apply_field column_exists)"
  APPLY_COLUMN_OK="$(identity_apply_field column_ok)"
  APPLY_SCHEMA_OK="$(identity_apply_field schema_ok)"
  APPLY_PARTIAL_CREATE_OK="$(identity_apply_field partial_create_ok)"
  APPLY_DRIFT="$(identity_apply_field drift)"
  APPLY_PREREQUISITES_OK="$(identity_apply_field prerequisites_ok)"
  APPLY_BINDING_ROWS="$(identity_apply_field binding_row_count)"
  APPLY_IDENTITY_OUTBOX_ROWS="$(identity_apply_field outbox_row_count)"
  APPLY_ROWS_ARE_IDENTITY_OBJECTS="$(identity_apply_field row_count_is_managed_customer_identity_object_count)"
  [[ "$apply_rows" == "0" && "$APPLY_RECOVERY_STATE" == "S2" \
     && "$APPLY_EXISTS" == "true" && "$APPLY_COLUMN" == "true" && "$APPLY_COLUMN_OK" == "true" \
     && "$APPLY_SCHEMA_OK" == "true" && "$APPLY_PARTIAL_CREATE_OK" == "false" \
     && "$APPLY_DRIFT" == "false" && "$APPLY_PREREQUISITES_OK" == "true" \
     && "$APPLY_BINDING_ROWS" == "0" && "$APPLY_IDENTITY_OUTBOX_ROWS" == "0" \
     && "$APPLY_ROWS_ARE_IDENTITY_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after apply - the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_WESTY_FAILURE_OUTBOX" ]]; then
  # Require the exact empty S2 and full two-table count contract before writing the first receipt.
  # shellcheck disable=SC2016
  westy_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(westy_apply_field recovery_state)"
  APPLY_EXISTS="$(westy_apply_field table_exists)"
  APPLY_COLUMN="$(westy_apply_field column_exists)"
  APPLY_COLUMN_OK="$(westy_apply_field column_ok)"
  APPLY_SCHEMA_OK="$(westy_apply_field schema_ok)"
  APPLY_PARTIAL_CREATE_OK="$(westy_apply_field partial_create_ok)"
  APPLY_DRIFT="$(westy_apply_field drift)"
  APPLY_PREREQUISITES_OK="$(westy_apply_field prerequisites_ok)"
  APPLY_HEALTH_ROWS="$(westy_apply_field health_row_count)"
  APPLY_WESTY_OUTBOX_ROWS="$(westy_apply_field outbox_row_count)"
  APPLY_ROWS_ARE_WESTY_OBJECTS="$(westy_apply_field row_count_is_westy_object_count)"
  [[ "$apply_rows" == "0" && "$APPLY_RECOVERY_STATE" == "S2" \
     && "$APPLY_EXISTS" == "true" && "$APPLY_COLUMN" == "true" && "$APPLY_COLUMN_OK" == "true" \
     && "$APPLY_SCHEMA_OK" == "true" && "$APPLY_PARTIAL_CREATE_OK" == "false" \
     && "$APPLY_DRIFT" == "false" && "$APPLY_PREREQUISITES_OK" == "true" \
     && "$APPLY_HEALTH_ROWS" == "0" && "$APPLY_WESTY_OUTBOX_ROWS" == "0" \
     && "$APPLY_ROWS_ARE_WESTY_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after apply - the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAGNOSTICS" ]]; then
  # Require the exact empty S3 and the full permission/session/probe count contract before the first receipt.
  # shellcheck disable=SC2016
  westy_diag_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(westy_diag_apply_field recovery_state)"
  APPLY_EXISTS="$(westy_diag_apply_field table_exists)"
  APPLY_COLUMN="$(westy_diag_apply_field column_exists)"
  APPLY_COLUMN_OK="$(westy_diag_apply_field column_ok)"
  APPLY_SCHEMA_OK="$(westy_diag_apply_field schema_ok)"
  APPLY_PARTIAL_CREATE_OK="$(westy_diag_apply_field partial_create_ok)"
  APPLY_DRIFT="$(westy_diag_apply_field drift)"
  APPLY_PREREQUISITES_OK="$(westy_diag_apply_field prerequisites_ok)"
  APPLY_SESSIONS_ROWS="$(westy_diag_apply_field sessions_row_count)"
  APPLY_PROBES_ROWS="$(westy_diag_apply_field probes_row_count)"
  APPLY_ROWS_ARE_WESTY_DIAG_OBJECTS="$(westy_diag_apply_field row_count_is_westy_diag_object_count)"
  [[ "$apply_rows" == "0" && "$APPLY_RECOVERY_STATE" == "S3" \
     && "$APPLY_EXISTS" == "true" && "$APPLY_COLUMN" == "true" && "$APPLY_COLUMN_OK" == "true" \
     && "$APPLY_SCHEMA_OK" == "true" && "$APPLY_PARTIAL_CREATE_OK" == "false" \
     && "$APPLY_DRIFT" == "false" && "$APPLY_PREREQUISITES_OK" == "true" \
     && "$APPLY_SESSIONS_ROWS" == "0" && "$APPLY_PROBES_ROWS" == "0" \
     && "$APPLY_ROWS_ARE_WESTY_DIAG_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after apply - the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" ]]; then
  # Require the exact empty S1 and the full follow-up count contract before the first receipt.
  # shellcheck disable=SC2016
  westy_diag_followups_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(westy_diag_followups_apply_field recovery_state)"
  APPLY_EXISTS="$(westy_diag_followups_apply_field table_exists)"
  APPLY_SCHEMA_OK="$(westy_diag_followups_apply_field schema_ok)"
  APPLY_PARTIAL_CREATE_OK="$(westy_diag_followups_apply_field partial_create_ok)"
  APPLY_DRIFT="$(westy_diag_followups_apply_field drift)"
  APPLY_PREREQUISITES_OK="$(westy_diag_followups_apply_field prerequisites_ok)"
  APPLY_FOLLOWUPS_ROWS="$(westy_diag_followups_apply_field followups_row_count)"
  APPLY_ROWS_ARE_WESTY_DIAG_FOLLOWUPS_OBJECTS="$(westy_diag_followups_apply_field row_count_is_westy_diag_followups_object_count)"
  [[ "$apply_rows" == "0" && "$APPLY_RECOVERY_STATE" == "S1" \
     && "$APPLY_EXISTS" == "true" \
     && "$APPLY_SCHEMA_OK" == "true" && "$APPLY_PARTIAL_CREATE_OK" == "false" \
     && "$APPLY_DRIFT" == "false" && "$APPLY_PREREQUISITES_OK" == "true" \
     && "$APPLY_FOLLOWUPS_ROWS" == "0" \
     && "$APPLY_ROWS_ARE_WESTY_DIAG_FOLLOWUPS_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after apply - the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" ]]; then
  # Require the exact empty S2 and the full workflow count contract before the first receipt.
  # shellcheck disable=SC2016
  westy_alert_workflows_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_RECOVERY_STATE="$(westy_alert_workflows_apply_field recovery_state)"
  APPLY_EXISTS="$(westy_alert_workflows_apply_field table_exists)"
  APPLY_COLUMN="$(westy_alert_workflows_apply_field column_exists)"
  APPLY_COLUMN_OK="$(westy_alert_workflows_apply_field column_ok)"
  APPLY_SCHEMA_OK="$(westy_alert_workflows_apply_field schema_ok)"
  APPLY_PARTIAL_CREATE_OK="$(westy_alert_workflows_apply_field partial_create_ok)"
  APPLY_DRIFT="$(westy_alert_workflows_apply_field drift)"
  APPLY_PREREQUISITES_OK="$(westy_alert_workflows_apply_field prerequisites_ok)"
  APPLY_WORKFLOWS_ROWS="$(westy_alert_workflows_apply_field workflows_row_count)"
  APPLY_ROWS_ARE_WESTY_ALERT_WORKFLOWS_OBJECTS="$(westy_alert_workflows_apply_field row_count_is_westy_workflow_object_count)"
  APPLY_MARKED_SESSIONS="$(westy_alert_workflows_apply_field marked_sessions)"
  APPLY_SESSIONS_ROWS="$(westy_alert_workflows_apply_field sessions_row_count)"
  [[ "$APPLY_MARKED_SESSIONS" == "0" && "$APPLY_SESSIONS_ROWS" == "$PRE_SESSIONS_ROWS" && "$apply_rows" == "0" && "$APPLY_RECOVERY_STATE" == "S2" \
     && "$APPLY_EXISTS" == "true" && "$APPLY_COLUMN" == "true" && "$APPLY_COLUMN_OK" == "true" \
     && "$APPLY_SCHEMA_OK" == "true" && "$APPLY_PARTIAL_CREATE_OK" == "false" \
     && "$APPLY_DRIFT" == "false" && "$APPLY_PREREQUISITES_OK" == "true" \
     && "$APPLY_WORKFLOWS_ROWS" == "0" \
     && "$APPLY_ROWS_ARE_WESTY_ALERT_WORKFLOWS_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after apply - the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_SHELL" || "$MIG_ID" == "$MPM_ID_DESKTOP_SESSIONS" || "$MIG_ID" == "$MPM_ID_WESTY_CAPABILITY_POLICY" || "$MIG_ID" == "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_SECURITY_ORDERS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION" || "$MIG_ID" == "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS" || "$MIG_ID" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES" ||"$MIG_ID" == "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS" || "$MIG_ID" == "$MPM_ID_WESTY_ALERT_QUEUE" || "$MIG_ID" == "$MPM_ID_NATIVE_AGENT_OPERATIONS" || "$MIG_ID" == "$MPM_ID_AGENT_UPDATE_POLICY" || "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_OPERATIONS" || "$MIG_ID" == "$MPM_ID_UNIFI_NETWORK" || "$MIG_ID" == "$MPM_ID_UNIFI_ACCOUNT_SITES" ]]; then
  # shellcheck disable=SC2016
  printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '
    $j=json_decode(stream_get_contents(STDIN),true);
    exit(($j["schema_ok"]??false)===true && ($j["drift"]??true)===false
      && ($j["recovery_state"]??"")==="S2" && ($j["prerequisites_ok"]??false)===true
      && ($j["table_exists"]??false)===true && ($j["partial_create_ok"]??true)===false
      && ($j["row_count"]??-1)===0 ? 0 : 1);' \
    || mp_die "operations migration exact empty postflight failed; retain verified backup"
fi
if [[ "$MIG_ID" == "$MPM_ID_TENANT_BRANDING" ]]; then
  # This ALTER preserves an existing settings table; it must never require or erase an empty table.
  # shellcheck disable=SC2016
  printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '
    $j=json_decode(stream_get_contents(STDIN),true);
    exit(($j["schema_ok"]??false)===true && ($j["drift"]??true)===false
      && ($j["recovery_state"]??"")==="S1" && ($j["prerequisites_ok"]??false)===true
      && ($j["table_exists"]??false)===true && ($j["partial_create_ok"]??true)===false
      && ($j["row_count"]??-1)===(int)$argv[1] ? 0 : 1);' "$PRE_ROWS" \
    || mp_die "branding migration exact row-preserving postflight failed; retain verified backup"
fi
if [[ "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ]]; then
  # The first protected apply must finish at exact empty S2 before its receipt becomes authority.
  # shellcheck disable=SC2016
  android_apply_field() { printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
  APPLY_ANDROID_RECOVERY_STATE="$(android_apply_field recovery_state)"
  APPLY_ANDROID_EXISTS="$(android_apply_field table_exists)"
  APPLY_ANDROID_SCHEMA_OK="$(android_apply_field schema_ok)"
  APPLY_ANDROID_PARTIAL_CREATE_OK="$(android_apply_field partial_create_ok)"
  APPLY_ANDROID_DRIFT="$(android_apply_field drift)"
  APPLY_ANDROID_PREREQUISITES_OK="$(android_apply_field prerequisites_ok)"
  APPLY_ANDROID_MAPPINGS_ROWS="$(android_apply_field mappings_row_count)"
  APPLY_ANDROID_DEVICES_ROWS="$(android_apply_field devices_row_count)"
  APPLY_ROWS_ARE_ANDROID_OBJECTS="$(android_apply_field row_count_is_android_object_count)"
  [[ "$apply_rows" == "0" && "$APPLY_ANDROID_RECOVERY_STATE" == "S2" \
     && "$APPLY_ANDROID_EXISTS" == "true" && "$APPLY_ANDROID_SCHEMA_OK" == "true" \
     && "$APPLY_ANDROID_PARTIAL_CREATE_OK" == "false" && "$APPLY_ANDROID_DRIFT" == "false" \
     && "$APPLY_ANDROID_PREREQUISITES_OK" == "true" && "$APPLY_ANDROID_MAPPINGS_ROWS" == "0" \
     && "$APPLY_ANDROID_DEVICES_ROWS" == "0" && "$APPLY_ROWS_ARE_ANDROID_OBJECTS" == "true" ]] \
    || mp_die "migration verification failed after Android device management apply - the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
if [[ "$MIG_ID" == "$MPM_ID_MANAGED_PROVIDERS" || "$MIG_ID" == "$MPM_ID_BUSINESS_SIGNUPS" ]]; then
  # The app's pre-existing identities/events are retained by the pinned applier.
  # shellcheck disable=SC2016  # single-quoted PHP variables are intentional
  printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '
    $j=json_decode(stream_get_contents(STDIN),true);
    exit(($j["schema_ok"]??false)===true && ($j["drift"]??true)===false
      && ($j["row_count"]??-1)===0 ? 0 : 1);' \
    || mp_die "provider migration exact empty postflight failed; retain write freeze and backup"
fi
# 4A.4 additionally requires the new table to be EMPTY; 4A.8 legitimately preserves rows recorded since 4A.4.
if [[ ( "$MIG_ID" == "$MPM_ID_PHASE4A4" || "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" \
       || "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" || "$MIG_ID" == "$MPM_ID_PHASE3_PATCHING" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" \
       || "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" || "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" \
       || "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" || "$MIG_ID" == "$MPM_ID_SMARTER_ALERTS" \
       || "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" \
       || "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" \
       || "$MIG_ID" == "$MPM_ID_WESTY_FAILURE_OUTBOX" \
       || "$MIG_ID" == "$MPM_ID_WESTY_DIAGNOSTICS" \
       || "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" \
        || "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" \
        || "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ) \
       && "$apply_rows" != "0" ]]; then
  mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi

# ── Bounded receipt OUTSIDE the application root. No credentials, connection string, SQL body, or config. ─
RECEIPT_FILE="$(write_migration_receipt "$TS" "$(basename "$BACKUP_FILE")" "$BACKUP_SHA" "${RECOVERY_INTENT_TARGET:-$TARGET_SHA}")" \
  || mp_die "could not write the migration receipt"

if [[ "$MIG_ID" == "$MPM_ID_ENDPOINT_TERMINAL" ]]; then
  mp_log "MIGRATION APPLIED: exact terminal v2 schema; $apply_rows history rows and original content digest preserved; private install and acceptance remain separate."
elif [[ "$MIG_ID" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
  mp_log "MIGRATION APPLIED: exact workspace CHECKs verified; $apply_rows customer-operation rows and content digest preserved; activation remains separate."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE4A8" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE subject_type widened with 'assistant' (schema verified exact; ${apply_rows:-0} existing rows preserved)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE6_1C" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE.isolated added and tool_actions seeded disabled (schema verified exact; all existing rows preserved)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE6_1C_JE" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE.job_type widened with 'host_isolate' + 'host_isolate_lift' (ENUM verified exact; ${apply_rows:-0} existing jobs preserved)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_T2" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE created with the reserved house tenant, and every pinned tenant_id column, foreign key and composite unique verified exact across the scoped tables (all existing rows preserved)."
elif [[ "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE created with its tenant/user foreign keys (additive; zero rows; fact-derived product progress unchanged)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE3_PATCHING" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE created disabled-by-default and rollout/post-restart verification linkage verified exact (zero schedule rows)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" ]]; then
  mp_log "MIGRATION APPLIED: all six tenant-owned SNMP foundation tables and the collector fencing lease verified exact (zero rows; all activation gates remain off; no agent poller installed)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" ]]; then
  mp_log "MIGRATION APPLIED: client-owned SNMPv3 status, one-target request, and secret-free receipt contract verified exact (zero rows; discovery, polling, v1, and v2c remain off)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" ]]; then
  mp_log "MIGRATION APPLIED: all five tenant-owned SNMP health-monitoring tables verified exact (zero rows; profiles, collectors, polling, discovery, v1, and v2c remain off)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" ]]; then
  mp_log "MIGRATION APPLIED: all three directly tenant-owned SNMP network-alert tables verified exact (zero rows; policies and notifications remain off; no endpoint-agent ownership path)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" ]]; then
  mp_log "MIGRATION APPLIED: both directly tenant-owned SNMP interface tables verified exact (zero rows; no target or schedule created; profiles, collectors, polling, discovery, v1, and v2c remain off)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" ]]; then
  mp_log "MIGRATION APPLIED: both directly tenant-owned SNMP LLDP tables verified exact (zero rows; no target or schedule created; profiles, collectors, polling, discovery, LLDP topology, v1, and v2c remain off)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" ]]; then
  mp_log "MIGRATION APPLIED: both directly tenant-owned SNMP interface-history tables verified exact (zero rows; no target or schedule created; profiles, collectors, polling, discovery, interfaces, v1, and v2c remain off)."
elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" ]]; then
  mp_log "MIGRATION APPLIED: all four directly tenant-owned SNMP network-rule tables verified exact (zero rows; policies and notifications remain off; every activation gate remains off; no SNMP work created)."
elif [[ "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" ]]; then
  mp_log "MIGRATION APPLIED: both Self-Healing v2 policy and outcome tables verified exact and empty (no policies, outcomes, approvals, jobs, automations, or activation created)."
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE catalog-provenance columns, tenant/key unique, and CHECK verified exact with zero provenanced rows (no backfill, script, approval, schedule, automation, job, dispatch, or activation created)."
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" ]]; then
  mp_log "MIGRATION APPLIED: immutable script-community publication/withdrawal evidence and copy-on-import scripts provenance verified exact at S3 and empty (no backfill, executable script, approval, schedule, automation, job, dispatch, or activation created)."
elif [[ "$MIG_ID" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
  mp_log "MIGRATION APPLIED: script-community Mine publisher-history index verified exact at I1 (${apply_rows} publication rows preserved; no publication, withdrawal, import, executable script, approval, schedule, automation, job, dispatch, or activation created)."
elif [[ "$MIG_ID" == "$MPM_ID_SMARTER_ALERTS" ]]; then
  mp_log "MIGRATION APPLIED: $TABLE created with exact tenant/user ownership and workflow indexes (zero rows; no alert hidden, acknowledged, resolved, assigned, or muted)."
elif [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" ]]; then
  mp_log "MIGRATION APPLIED: clients stable suite identity/version and $TABLE verified exact at empty S2 (${PRE_CLIENTS_ROWS} legacy client rows preserved; dispatcher remains default off; no delivery, identity grant, ticket, endpoint action, or financial record created)."
elif [[ "$MIG_ID" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" ]]; then
  mp_log "MIGRATION APPLIED: managed-customer identity binding and destination-specific v2 outbox verified exact at empty S2 (no backfill, sender, schedule, tenant, user, invitation, report, billing record, endpoint action, or Safeharbor change created)."
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_FAILURE_OUTBOX" ]]; then
  mp_log "MIGRATION APPLIED: Westy provider health and dedicated failure-only outbox verified exact at empty S2 (delivery remains default off; no ticket, close, endpoint action, AI action, credential, or customer content created)."
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAGNOSTICS" ]]; then
  mp_log "MIGRATION APPLIED: users.westy_permission (every account at the fail-closed 'ask' level), diagnostics sessions, and the append-only probe ledger verified exact at empty S3 (no probe generated, approved, dispatched, or executed; no session, report, or permission change created)."
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" ]]; then
  mp_log "MIGRATION APPLIED: session-owned append-only follow-up ledger verified exact at empty S1 (no follow-up, probe, session, report, or permission change created)."
elif [[ "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" ]]; then
  mp_log "MIGRATION APPLIED: nullable session marker and workflow ledger verified exact at empty S2; existing sessions preserved; no workflow, approval, command, ticket, invoice, or message created."
elif [[ "$MIG_ID" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ]]; then
  mp_log "MIGRATION APPLIED: Android enterprise mapping and device tables verified exact at empty S2 (no enterprise, device, enrollment token, command, job, or activation created)."
else
  mp_log "MIGRATION APPLIED: $TABLE created (additive; zero rows), schema verified exact."
fi
mp_log "  receipt: $(basename "$RECEIPT_FILE")"
exit 0
