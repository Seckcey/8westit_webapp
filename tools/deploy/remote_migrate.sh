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
# apply_script_catalog_provenance_migration.php + script_catalog_provenance_migration_contract.php); all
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
   && -f "$HERE/script_catalog_provenance_migration_contract.php" ]] \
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
# shellcheck disable=SC2329  # invoked indirectly via the EXIT/INT/TERM trap below
cleanup() {
  local rc=$?
  if [[ -n "$DEFAULTS_FILE" && -f "$DEFAULTS_FILE" ]]; then rm -f "$DEFAULTS_FILE" 2>/dev/null || true; fi
  if [[ -n "$INTENT_TMP" && -f "$INTENT_TMP" ]]; then rm -f "$INTENT_TMP" 2>/dev/null || true; fi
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
  *) mp_die "no applier for the pinned migration id: refused" ;;
esac

# Independent payload pin verification (full + executable-section SHA-256, size cap, regular file).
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
  if [[ "$MIG_ID" == "$MPM_ID_PHASE4A8" ]]; then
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
  elif [[ "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" ]]; then
    mp_log "  action       : would CREATE the additive $TABLE idempotency ledger (requires tenants; inserts no rows; runtime receiver remains DEFAULT-OFF) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" ]]; then
    mp_log "  action       : would CREATE the additive $TABLE per-user presentation-state table (requires tenants + users; inserts no rows; product progress remains fact-derived) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE3_PATCHING" ]]; then
    mp_log "  action       : would CREATE the disabled-by-default tenant schedule table and add rollout/post-restart verification linkage (requires existing patch rollout tables; inserts no rows) after a verified backup"
  elif [[ "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" ]]; then
    mp_log "  action       : would CREATE six additive tenant-owned SNMP control-plane tables, all empty/default-disabled, including the collector fencing lease (requires tenants, users, clients, sites and agents; installs no endpoint or agent poller) after a verified backup"
    mp_log "  scope        : all six tables, columns, indexes, composite foreign keys and check constraints are verified by the checksum-pinned applier; $TABLE is the pinned anchor only"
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
PRE_COLUMN="$(pre_field column_exists)"
PRE_COLUMN_OK="$(pre_field column_ok)"
PRE_PARTIAL_CREATE_OK="$(pre_field partial_create_ok)"
# Phase 7 T-2 only: the applier separates "not applied yet" from "present in a shape that is not the pin".
# The other four appliers do not emit this key; pre_field then yields "" and the guard below never fires.
PRE_DRIFT="$(pre_field drift)"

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

# Stronger receipt verifier for the new tutorial-state entry: exact kind/id/table/checksum/target,
# closed key set, identity-bound filename, and the preserved logical backup re-hashed byte-for-byte.
# This intentionally does not retroactively change the frozen retry rules of older catalog entries.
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

# Write the bounded success receipt atomically. The same function closes both the normal apply path and
# the tenant-provisioning DDL/receipt recovery path, so their evidence cannot drift.
write_migration_receipt() { # <timestamp> <backup-basename> <backup-sha256>
  local receipt_ts="${1:?receipt timestamp required}" backup_base="${2:?backup basename required}"
  local backup_sha="${3:?backup sha required}" receipt_file receipt_tmp
  [[ "$receipt_ts" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || mp_die "receipt timestamp is invalid: refused"
  [[ "$backup_base" =~ ^milepost-dbbackup-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{40}\.sql$ ]] \
    || mp_die "receipt backup identity is invalid: refused"
  [[ "$backup_sha" =~ ^[0-9a-f]{64}$ ]] || mp_die "receipt backup checksum is invalid: refused"

  receipt_file="$MP_BACKUP_ROOT/milepost-migration-receipt-$receipt_ts-$TARGET_SHA.json"
  receipt_tmp="$receipt_file.tmp.$$"
  umask 077
  cat > "$receipt_tmp" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "$MIG_ID",
  "table": "$TABLE",
  "checksum": "$(mpm_field "$MIG_ID" exec_sha256)",
  "targetSha": "$TARGET_SHA",
  "appliedAtUtc": "$receipt_ts",
  "backupFile": "$backup_base",
  "backupSha256": "$backup_sha",
  "verification": "ok"
}
JSON
  chmod 0600 "$receipt_tmp" 2>/dev/null || true
  mv -f -- "$receipt_tmp" "$receipt_file" || mp_die "could not finalize the migration receipt"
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

# Separate name keeps the onboarding branch explicit while reusing the same closed evidence verifier.
find_verified_onboarding_tutorial_intent() {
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
  find_verified_tenant_provision_intent
}

find_verified_script_catalog_provenance_intent() {
  find_verified_tenant_provision_intent
}

if [[ "$MIG_ID" == "$MPM_ID_PHASE4A8" ]]; then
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
  if SELF_HEALING_V2_RECEIPT="$(find_matching_onboarding_receipt)"; then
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
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      if [[ "$PRE_SCHEMA_OK" == "true" ]]; then
        RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
        RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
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
  if SCRIPT_CATALOG_PROVENANCE_RECEIPT="$(find_matching_onboarding_receipt)"; then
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
      IFS=$'\t' read -r RECOVERY_BACKUP_BASE RECOVERY_BACKUP_SHA RECOVERY_PREPARED_AT <<< "$INTENT_FIELDS"
      RECOVERY_TS="$(date -u +%Y%m%dT%H%M%SZ)"
      RECEIPT_FILE="$(write_migration_receipt "$RECOVERY_TS" "$RECOVERY_BACKUP_BASE" "$RECOVERY_BACKUP_SHA")" \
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
      || "${SELF_HEALING_V2_PARTIAL_RECOVERY:-false}" == "true" ]]; then
  # Keep the original pre-DDL rollback point. The intent verifier immediately above already re-hashed
  # this exact backup before authorizing the partial foreign-key resume.
  TS="$(date -u +%Y%m%dT%H%M%SZ)"
  BACKUP_FILE="$MP_BACKUP_ROOT/$RECOVERY_BACKUP_BASE"
  BACKUP_SHA="$RECOVERY_BACKUP_SHA"
else
  command -v "$MP_MYSQLDUMP" >/dev/null 2>&1 || mp_die "backup tool ($MP_MYSQLDUMP) is unavailable — refusing to migrate without a backup"
  TS="$(date -u +%Y%m%dT%H%M%SZ)"
  DEFAULTS_FILE="$MP_BACKUP_ROOT/.mp-migrate-defaults-$$.cnf"
  DB_NAME="$("$MP_PHP" "$APPLIER" backup-defaults --portal-root "$CONFIG_PORTAL" --out "$DEFAULTS_FILE")" \
    || mp_die "could not prepare the backup credentials file"
  [[ -n "$DB_NAME" ]] || mp_die "database name unavailable for backup"

  BACKUP_FILE="$MP_BACKUP_ROOT/milepost-dbbackup-$TS-$TARGET_SHA.sql"
  umask 077
  # Credentials come ONLY from the mode-0600 defaults file; the password never appears on the command line.
  if ! "$MP_MYSQLDUMP" --defaults-extra-file="$DEFAULTS_FILE" --single-transaction --routines --triggers \
        --skip-comments --databases "$DB_NAME" > "$BACKUP_FILE" 2>/dev/null; then
    rm -f "$DEFAULTS_FILE" 2>/dev/null || true; DEFAULTS_FILE=""
    rm -f "$BACKUP_FILE" 2>/dev/null || true
    mp_die "database backup failed — refusing to migrate"
  fi
  rm -f "$DEFAULTS_FILE" 2>/dev/null || true; DEFAULTS_FILE=""
  chmod 0600 "$BACKUP_FILE" 2>/dev/null || true

  BACKUP_SIZE="$(wc -c < "$BACKUP_FILE" | tr -d ' ')"
  [[ "$BACKUP_SIZE" =~ ^[0-9]+$ ]] || mp_die "database backup size is unreadable — refusing to migrate"
  (( BACKUP_SIZE > 0 )) || mp_die "database backup is empty — refusing to migrate"
  BACKUP_SHA="$(mp_sha256 "$BACKUP_FILE")"
  mp_log "verified logical backup: $(basename "$BACKUP_FILE") (${BACKUP_SIZE}B, sha256 ${BACKUP_SHA})"
fi

# Only these named auto-committing migrations get proactive recovery markers. Existing catalog entries
# retain their frozen rules. The marker is evidence, not authority: recovery also requires exact live schema
# and zero rows. A partial resumable migration reuses its already-verified original marker/backup.
if [[ ( "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" || "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" \
        || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" || "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" \
        || "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ) \
      && "${ONBOARDING_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_CLIENT_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_HEALTH_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_NETWORK_ALERTS_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_INTERFACES_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_LLDP_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_IFH_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SNMP_NRULES_PARTIAL_RECOVERY:-false}" != "true" \
      && "${SELF_HEALING_V2_PARTIAL_RECOVERY:-false}" != "true" ]]; then
  INTENT_FILE="$MP_BACKUP_ROOT/milepost-migration-intent-$TS-$TARGET_SHA.json"
  INTENT_TMP="$INTENT_FILE.tmp.$$"
  umask 077
  cat > "$INTENT_TMP" <<JSON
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
  chmod 0600 "$INTENT_TMP" 2>/dev/null || true
  mv -f -- "$INTENT_TMP" "$INTENT_FILE" || mp_die "could not finalize the pre-DDL recovery intent"
  INTENT_TMP=""
  mp_log "prepared bounded pre-DDL recovery intent: $(basename "$INTENT_FILE")"
fi

# ── Apply the pinned additive DDL, then verify the resulting schema is exact + empty. ────────────────────
APPLY_JSON="$("$MP_PHP" "$APPLIER" apply --portal-root "$CONFIG_PORTAL" --migration-file "$PAYLOAD")" \
  || mp_die "migration apply failed — the verified backup is preserved at $(basename "$BACKUP_FILE")"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
apply_ok="$(printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo ($j["ok"]??false)?"true":"false";')"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
apply_rows="$(printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo (string)($j["row_count"]??"");')"
if [[ "$apply_ok" != "true" ]]; then
  mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi
# 4A.4 additionally requires the new table to be EMPTY; 4A.8 legitimately preserves rows recorded since 4A.4.
if [[ ( "$MIG_ID" == "$MPM_ID_PHASE4A4" || "$MIG_ID" == "$MPM_ID_TENANT_PROVISION" \
       || "$MIG_ID" == "$MPM_ID_ONBOARDING_TUTORIAL" || "$MIG_ID" == "$MPM_ID_PHASE3_PATCHING" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_LLDP" \
       || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_IFH" || "$MIG_ID" == "$MPM_ID_PHASE7_3_SNMP_NRULES" \
       || "$MIG_ID" == "$MPM_ID_SELF_HEALING_V2" || "$MIG_ID" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ) \
       && "$apply_rows" != "0" ]]; then
  mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi

# ── Bounded receipt OUTSIDE the application root. No credentials, connection string, SQL body, or config. ─
RECEIPT_FILE="$(write_migration_receipt "$TS" "$(basename "$BACKUP_FILE")" "$BACKUP_SHA")" \
  || mp_die "could not write the migration receipt"

if [[ "$MIG_ID" == "$MPM_ID_PHASE4A8" ]]; then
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
else
  mp_log "MIGRATION APPLIED: $TABLE created (additive; zero rows), schema verified exact."
fi
mp_log "  receipt: $(basename "$RECEIPT_FILE")"
exit 0
