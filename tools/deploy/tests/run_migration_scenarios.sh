#!/usr/bin/env bash
# Milepost deploy — HERMETIC migration-runner scenarios (Phase 4A.4). One scenario per invocation, against
# throwaway temp dirs. The DB-touching applier subcommands (introspect/apply) and mysqldump are STUBBED so
# no database is required; the real remote_migrate.sh orchestration, package verification, manifest
# validation, backup-defaults writer, receipt logic, and idempotency run for real. On success prints
# "MIGRATION SCENARIO <name>: PASS" and exits 0; any failure prints FAIL and exits non-zero.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
DEPLOY="$ROOT/tools/deploy"
SCEN="${1:?usage: run_migration_scenarios.sh <scenario>}"

FAILED=0
fail() { echo "  [FAIL] $*"; FAILED=1; }
pass() { echo "MIGRATION SCENARIO $SCEN: PASS"; }
finish() { if (( FAILED )); then echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; fi; pass; exit 0; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK" 2>/dev/null || true' EXIT INT TERM

# ── fixture (EC2, Phase 1E.2): an application root with config/ + public/ (DocumentRoot) + a backups dir
#    OUTSIDE the app root + a built package. ───────────────────────────────────────────────────────────────
PORTAL="$WORK/app/apps/milepost/current"; DOC="$PORTAL/public"; BK="$WORK/backups"
mkdir -p "$PORTAL/config" "$DOC" "$BK"
SENTINEL_PW='S3ntinel_Pw!x9'
cat > "$PORTAL/config/config.php" <<PHP
<?php return ['db'=>['host'=>'localhost','port'=>'','name'=>'acct_rmm','user'=>'acct_u','pass'=>'$SENTINEL_PW','charset'=>'utf8mb4']];
PHP

PKG="$WORK/pkg"; mkdir -p "$PKG"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase4a4_approval_table "$PKG" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE="$PKG/milepost-migration.tar.gz"

# Phase 4A.8 package (the ENUM widen) — used by the p4a8_* scenarios.
PKG8="$WORK/pkg8"; mkdir -p "$PKG8"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase4a8_assistant_enum "$PKG8" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the 4A.8 migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE8="$PKG8/milepost-migration.tar.gz"

# Phase 6.1c package (agents.isolated + disabled quick-action seed) — used by the p61c_* scenarios.
PKG61C="$WORK/pkg61c"; mkdir -p "$PKG61C"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase6_1c_isolation "$PKG61C" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the 6.1c migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE61C="$PKG61C/milepost-migration.tar.gz"

# Automated tenant-provisioning receipt-table package — used to prove the proactive DDL/receipt recovery.
PKGPROV="$WORK/pkgprov"; mkdir -p "$PKGPROV"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" tenant_provision_requests "$PKGPROV" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the tenant-provisioning migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVEPROV="$PKGPROV/milepost-migration.tar.gz"

# SNMP client-secrets package — its audit scenario exercises the real packager manifest against the real
# applier validator. This is the release boundary used by production before any database connection.
PKGSNMPCLIENT="$WORK/pkgsnmpclient"; mkdir -p "$PKGSNMPCLIENT"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase7_3_snmp_client_secrets "$PKGSNMPCLIENT" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the SNMP client-secrets migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVESNMPCLIENT="$PKGSNMPCLIENT/milepost-migration.tar.gz"

# SNMP health-monitoring package — its audit scenario proves the fixed catalog entry and manifest pins
# against the real applier validator before any database connection.
PKGSNMPHEALTH="$WORK/pkgsnmphealth"; mkdir -p "$PKGSNMPHEALTH"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase7_3_snmp_health_monitoring "$PKGSNMPHEALTH" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the SNMP health-monitoring migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVESNMPHEALTH="$PKGSNMPHEALTH/milepost-migration.tar.gz"

# ── canned applier responses (introspect/apply). Overridden per scenario. ────────────────────────────────
INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":null,"mismatches":["table absent"]}'
INTRO_OK='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"mismatches":[]}'
INTRO_BAD='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"mismatches":["engine mismatch"]}'
APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"mismatches":[]}'
APPLY_BAD='{"action":"apply","ok":false,"table_exists":true,"schema_ok":false,"row_count":0,"mismatches":["engine mismatch"]}'

STUB_INTROSPECT="$WORK/introspect.json"; printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
STUB_APPLY="$WORK/apply.json";           printf '%s' "$APPLY_OK"    > "$STUB_APPLY"

# ── MP_PHP stub: pass -r snippets and the DB-free subcommands (validate-manifest / backup-defaults) to REAL
#    php; serve introspect/apply from the canned files. ───────────────────────────────────────────────────
PHP_STUB="$WORK/php_stub.sh"
cat > "$PHP_STUB" <<STUB
#!/usr/bin/env bash
if [[ "\${1:-}" == "-r" ]]; then exec php "\$@"; fi
case "\${2:-}" in
  introspect) cat "$STUB_INTROSPECT" ;;
  apply)      cat "$STUB_APPLY" ;;
  validate-manifest|backup-defaults) exec php "\$@" ;;
  *) echo "php-stub: unexpected subcommand \${2:-}" >&2; exit 1 ;;
esac
STUB
chmod +x "$PHP_STUB"

# ── mysqldump stub: writes a non-empty fake dump (default) unless MP_STUB_DUMP_FAIL=1. ───────────────────
DUMP_STUB="$WORK/mysqldump_stub.sh"
cat > "$DUMP_STUB" <<'STUB'
#!/usr/bin/env bash
# args include --defaults-extra-file=<file> ... --databases <name>; we only simulate a dump on stdout.
if [[ "${MP_STUB_DUMP_FAIL:-0}" == "1" ]]; then echo "mysqldump: simulated failure" >&2; exit 2; fi
echo "-- fake logical backup (hermetic stub)"
echo "CREATE DATABASE IF NOT EXISTS acct_rmm;"
STUB
chmod +x "$DUMP_STUB"

run_migrate() { # <mode>  -> captures combined output in $OUT, status in $RC
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVE" 2>&1)"; RC=$?
}
run_migrate8() { # <mode> — same, for the 4A.8 package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVE8" 2>&1)"; RC=$?
}
run_migrate61c() { # <mode> — same, for the 6.1c package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVE61C" 2>&1)"; RC=$?
}
run_migrate_prov() { # <mode> — same, for the tenant-provisioning receipt table
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEPROV" 2>&1)"; RC=$?
}

seed_receipt() { # writes a matching receipt so the idempotent-retry path can find one. Args: <id> <exec_sha>
  local id="${1:-phase4a4_approval_table}" sha="${2:-}"
  [[ -n "$sha" ]] || sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a4_approval_table exec_sha256')"
  cat > "$BK/milepost-migration-receipt-20260716T000000Z-$(cd "$ROOT" && git rev-parse HEAD).json" <<JSON
{ "kind":"milepost-migration-receipt","migrationId":"$id","table":"automation_approval_decisions",
  "checksum":"$sha","targetSha":"$(cd "$ROOT" && git rev-parse HEAD)","appliedAtUtc":"20260716T000000Z",
  "backupFile":"milepost-dbbackup-prev.sql","backupSha256":"deadbeef","verification":"ok" }
JSON
}

seed_provision_intent() {
  local target ts backup sha size exec_sha
  target="$(cd "$ROOT" && git rev-parse HEAD)"
  ts="20260811T060000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified provisioning backup' 'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field tenant_provision_requests exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "tenant_provision_requests",
  "table": "tenant_provision_requests",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

case "$SCEN" in

  snmp_client_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPCLIENT" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP client-secrets audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP client-secrets audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "SNMP client-secrets audit did not state it does not connect"
    grep -qi "network_credential_tests" <<<"$OUT" || fail "SNMP client-secrets audit did not name the target table"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "SNMP client-secrets audit wrote under the backup root"
    finish ;;

  snmp_health_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPHEALTH" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP health-monitoring audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP health-monitoring audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "SNMP health-monitoring audit did not state it does not connect"
    grep -qi "network_poll_runs" <<<"$OUT" || fail "SNMP health-monitoring audit did not name the target table"
    grep -qi "polling.*off" <<<"$OUT" || fail "SNMP health-monitoring audit did not state polling remains off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "SNMP health-monitoring audit wrote under the backup root"
    finish ;;

  migrate_audit)
    # audit uses REAL php (DB-free) — override MP_PHP to real php for this read-only plan.
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVE" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "audit did not state it does not connect"
    grep -qi "automation_approval_decisions" <<<"$OUT" || fail "audit did not name the table"
    # audit must not create any backup/receipt.
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "audit wrote a file under the backup root"
    finish ;;

  migrate_apply_success)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
    run_migrate apply
    (( RC == 0 )) || fail "apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "apply did not report success"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "no receipt written"
    # the transient defaults file must be gone.
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "the backup credentials file was left behind"
    [[ ! -e "$(dirname "$BK")/.snmp-health-pilot-operation.lock" ]] || fail "migration stranded the pilot-operation lock"
    finish ;;

  pilot_window_refuses_apply)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    pilot_root="$(dirname "$PORTAL")"; pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-active-window"}' > "$pilot_root/snmp-health-pilot-window.json"
    run_migrate apply
    (( RC != 0 )) || fail "migration apply should refuse an active pilot window"
    grep -qi "pilot window is present" <<<"$OUT" || fail "active pilot refusal was not reported: $OUT"
    [[ -f "$pilot_root/snmp-health-pilot-window.json" ]] || fail "migration removed the pilot window"
    [[ ! -e "$pilot_lock" ]] || fail "migration stranded its pilot-operation lock after refusal"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "migration backed up after pilot refusal"
    finish ;;

  pilot_stop_marker_refuses_apply)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    pilot_root="$(dirname "$PORTAL")"; pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-stop"}' > "$pilot_root/snmp-health-pilot-stop-requested"
    run_migrate apply
    (( RC != 0 )) || fail "migration apply should refuse the pilot stop marker"
    grep -qi "pilot stop is in progress" <<<"$OUT" || fail "pilot stop refusal was not reported: $OUT"
    [[ -f "$pilot_root/snmp-health-pilot-stop-requested" ]] || fail "migration removed the pilot stop marker"
    [[ ! -e "$pilot_lock" ]] || fail "migration stranded its pilot-operation lock after stop refusal"
    finish ;;

  pilot_lock_contention_refuses_apply)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"; foreign='lock-999-0123456789abcdef01234567'
    (umask 077; mkdir "$pilot_lock"; printf '%s\n' "$foreign" > "$pilot_lock/owner")
    run_migrate apply
    (( RC != 0 )) || fail "migration apply should refuse pilot lock contention"
    grep -qi "pilot operation lock is held" <<<"$OUT" || fail "pilot lock contention was not reported: $OUT"
    [[ "$(cat "$pilot_lock/owner")" == "$foreign" ]] || fail "migration changed a foreign pilot lock owner"
    finish ;;

  pilot_audit_ignores_control_state)
    pilot_root="$(dirname "$PORTAL")"; pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-active-window"}' > "$pilot_root/snmp-health-pilot-window.json"
    printf '%s\n' '{"kind":"test-stop"}' > "$pilot_root/snmp-health-pilot-stop-requested"
    run_migrate audit
    (( RC == 0 )) || fail "read-only migration audit was blocked by pilot control state: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "migration audit did not report its plan"
    [[ -f "$pilot_root/snmp-health-pilot-window.json" && -f "$pilot_root/snmp-health-pilot-stop-requested" ]] \
      || fail "migration audit changed pilot control state"
    [[ ! -e "$pilot_lock" ]] || fail "migration audit created the pilot-operation lock"
    finish ;;

  failed_backup)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_DUMP_FAIL=1 \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVE" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "apply should have failed when the backup failed"
    grep -qi "backup failed" <<<"$OUT" || fail "did not report a backup failure"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "must not apply after a failed backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "wrote a receipt despite a failed backup"
    finish ;;

  checksum_mismatch)
    # Craft a package whose migration payload has been altered — extraction succeeds but the pinned full/exec
    # SHA verification must refuse it before any DB or backup action.
    BAD="$WORK/badpkg"; mkdir -p "$BAD/pkg/migration" "$BAD/pkg/manifests"
    base="$(basename "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a4_approval_table path')")"
    tar -xzf "$ARCHIVE" -C "$BAD/pkg"
    printf '\n-- tampered\n' >> "$BAD/pkg/migration/$base"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "apply should refuse a tampered payload"
    grep -qi "checksum mismatch" <<<"$OUT" || fail "did not report a checksum mismatch: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "a tampered payload wrote a file under the backup root"
    finish ;;

  unexpected_existing_table)
    # Table exists but the schema does not match (and no receipt) -> refuse, no backup, no apply.
    printf '%s' "$INTRO_BAD" > "$STUB_INTROSPECT"
    run_migrate apply
    (( RC != 0 )) || fail "apply should refuse an unexpected existing table"
    grep -qi "already exists" <<<"$OUT" || fail "did not report the unexpected existing table: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "took a backup despite refusing"
    finish ;;

  already_applied_retry)
    # Table exists with the exact schema, empty, AND a matching receipt exists -> report already applied,
    # exit 0, and take NO new backup.
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"
    seed_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    run_migrate apply
    (( RC == 0 )) || fail "already-applied retry should succeed: $OUT"
    grep -qi "ALREADY APPLIED" <<<"$OUT" || fail "did not report already-applied: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "already-applied retry created a new backup"
    finish ;;

  apply_verify_fail)
    # Backup succeeds, apply runs, but the post-apply schema verification fails -> abort, preserve backup,
    # write NO receipt.
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate apply
    (( RC != 0 )) || fail "apply should fail when post-apply verification fails"
    grep -qi "verification failed" <<<"$OUT" || fail "did not report a verification failure: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "backup must be preserved after a verify failure"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "receipt written despite a verify failure"
    finish ;;

  no_credential_leak)
    # A full apply must never surface the DB password on stdout/stderr, in the receipt, or in the backup.
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
    run_migrate apply
    (( RC == 0 )) || fail "apply exited $RC: $OUT"
    grep -qF "$SENTINEL_PW" <<<"$OUT" && fail "the DB password leaked to stdout/stderr"
    if grep -rqF "$SENTINEL_PW" "$BK" 2>/dev/null; then fail "the DB password leaked into a backup-root artifact"; fi
    finish ;;

  provision_apply_success)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
    run_migrate_prov apply
    (( RC == 0 )) || fail "tenant-provisioning apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "tenant-provisioning apply did not report success"
    [[ -n "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] || fail "pre-DDL recovery intent was not written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "final receipt was not written"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "intent does not carry the verified-backup state"
    finish ;;

  provision_receipt_gap_recovery)
    # Simulate MySQL having auto-committed the exact empty table while the protected process died before
    # its final receipt. The original marker + backup permit only a no-SQL receipt recovery.
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_provision_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_prov apply
    (( RC == 0 )) || fail "receipt-gap recovery should succeed: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" || fail "receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "recovery took a new backup instead of verifying the original"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "recovery did not write the bounded final receipt"
    finish ;;

  provision_missing_intent_refuses)
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"
    run_migrate_prov apply
    (( RC != 0 )) || fail "an exact table without receipt or intent must refuse"
    grep -qi "verified pre-DDL recovery intent" <<<"$OUT" || fail "missing-intent refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "missing-intent refusal took a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "missing-intent refusal wrote a receipt"
    finish ;;

  provision_tampered_backup_refuses)
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"
    seed_provision_intent
    printf '%s\n' 'tampered after intent' >> "$BK"/milepost-dbbackup-*.sql
    run_migrate_prov apply
    (( RC != 0 )) || fail "a recovery intent with a changed backup must refuse"
    grep -qi "verified pre-DDL recovery intent" <<<"$OUT" || fail "tampered-backup refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "tampered-backup recovery wrote a receipt"
    finish ;;

  provision_drift_refuses)
    printf '%s' "$INTRO_BAD" > "$STUB_INTROSPECT"
    seed_provision_intent
    run_migrate_prov apply
    (( RC != 0 )) || fail "a drifted table must refuse even with a valid recovery intent"
    grep -qi "exact empty schema" <<<"$OUT" || fail "drift refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "drifted recovery wrote a receipt"
    finish ;;

  p4a8_apply_success)
    # 4A.8: the 4A.4 table EXISTS in its pre-4A.8 shape (schema_ok=false vs the post-4A.8 signature) and
    # legitimately holds rows — the widen applies, preserves them, and succeeds with backup + receipt.
    printf '%s' '{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":3,"mismatches":["column subject_type type mismatch"]}' > "$STUB_INTROSPECT"
    printf '%s' '{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":3,"mismatches":[]}' > "$STUB_APPLY"
    run_migrate8 apply
    (( RC == 0 )) || fail "4A.8 apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "4A.8 apply did not report success: $OUT"
    grep -q "rows preserved" <<<"$OUT" || fail "4A.8 apply did not report preserved rows: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "4A.8: no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "4A.8: no receipt written"
    grep -q '"migrationId": "phase4a8_assistant_enum"' "$BK"/milepost-migration-receipt-*.json || fail "4A.8: receipt names the wrong migration id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "4A.8: the backup credentials file was left behind"
    finish ;;

  p4a8_requires_4a4_table)
    # 4A.8 with NO 4A.4 table -> refuse before any backup/apply.
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    run_migrate8 apply
    (( RC != 0 )) || fail "4A.8 should refuse when the 4A.4 table is absent"
    grep -qi "absent" <<<"$OUT" || fail "4A.8 did not report the missing 4A.4 table: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "4A.8 wrote a file under the backup root despite refusing"
    finish ;;

  p4a8_already_applied_retry)
    # 4A.8 post-state schema + a matching receipt -> report already applied, no new backup. Rows are fine.
    printf '%s' '{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":5,"mismatches":[]}' > "$STUB_INTROSPECT"
    seed_receipt phase4a8_assistant_enum "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a8_assistant_enum exec_sha256')"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    run_migrate8 apply
    (( RC == 0 )) || fail "4A.8 already-applied retry should succeed: $OUT"
    grep -qi "ALREADY APPLIED" <<<"$OUT" || fail "4A.8 did not report already-applied: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "4A.8 already-applied retry created a new backup"
    finish ;;

  p4a8_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVE8" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "4A.8 audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "4A.8 audit did not print the plan"
    grep -q "assistant" <<<"$OUT" || fail "4A.8 audit did not describe the ENUM widen"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "4A.8 audit wrote a file under the backup root"
    finish ;;

  p61c_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVE61C" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "6.1c audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "6.1c audit did not print the plan"
    grep -q "agents" <<<"$OUT" || fail "6.1c audit did not name the ALTERed table"
    grep -q "DISABLED" <<<"$OUT" || fail "6.1c audit did not state the seed is disabled"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "6.1c audit wrote a file under the backup root"
    finish ;;

  p61c_apply_success)
    # 6.1c: agents exists, isolated column absent, seed rows absent (the expected pre-apply state) — the
    # additive ALTER + enum widen + disabled seed applies and succeeds with backup + receipt.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":false,"column_ok":false,"schema_ok":false,"row_count":0,"mismatches":["column isolated absent","tool_actions.job_type enum mismatch","seed row host_isolate absent","seed row host_isolate_lift absent"]}' > "$STUB_INTROSPECT"
    printf '%s' '{"action":"apply","ok":true,"table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"row_count":2,"mismatches":[]}' > "$STUB_APPLY"
    run_migrate61c apply
    (( RC == 0 )) || fail "6.1c apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "6.1c apply did not report success: $OUT"
    grep -q "seeded disabled" <<<"$OUT" || fail "6.1c apply did not report the disabled seed: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "6.1c: no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "6.1c: no receipt written"
    grep -q '"migrationId": "phase6_1c_isolation"' "$BK"/milepost-migration-receipt-*.json || fail "6.1c: receipt names the wrong migration id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "6.1c: the backup credentials file was left behind"
    finish ;;

  p61c_partial_apply_recovery)
    # The known partial-apply state (protected run 30668426490): agents.isolated landed EXACT, the enum
    # widen + seed did not. column_ok=true means this is NOT drift — the apply proceeds (the applier skips
    # the agents ADD COLUMN and runs only the remaining pinned statements) and receipts.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":false,"row_count":0,"mismatches":["tool_actions.job_type enum mismatch","seed row host_isolate absent","seed row host_isolate_lift absent"]}' > "$STUB_INTROSPECT"
    printf '%s' '{"action":"apply","ok":true,"table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"row_count":2,"mismatches":[]}' > "$STUB_APPLY"
    run_migrate61c apply
    (( RC == 0 )) || fail "6.1c partial-apply recovery exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "6.1c partial-apply recovery did not report success: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "6.1c recovery: no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "6.1c recovery: no receipt written"
    finish ;;

  p61c_requires_agents_table)
    # 6.1c with NO agents table -> refuse before any backup/apply.
    printf '%s' '{"action":"introspect","table_exists":false,"column_exists":false,"column_ok":false,"schema_ok":false,"row_count":null,"mismatches":["agents table absent"]}' > "$STUB_INTROSPECT"
    run_migrate61c apply
    (( RC != 0 )) || fail "6.1c should refuse when the agents table is absent"
    grep -qi "absent" <<<"$OUT" || fail "6.1c did not report the missing agents table: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "6.1c wrote a file under the backup root despite refusing"
    finish ;;

  p61c_unexpected_existing_column)
    # agents.isolated present in a NON-pinned shape (column_ok=false) -> drift: refuse, no backup, no apply.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":true,"column_ok":false,"schema_ok":false,"row_count":0,"mismatches":["column isolated type mismatch"]}' > "$STUB_INTROSPECT"
    run_migrate61c apply
    (( RC != 0 )) || fail "6.1c should refuse a drifted isolated column"
    grep -qi "not the pinned shape" <<<"$OUT" || fail "6.1c did not report the drifted column: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "6.1c took a backup despite refusing"
    finish ;;

  p61c_already_applied_retry)
    # 6.1c post-state exact + a matching receipt -> report already applied, no new backup.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"row_count":2,"mismatches":[]}' > "$STUB_INTROSPECT"
    seed_receipt phase6_1c_isolation "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase6_1c_isolation exec_sha256')"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    run_migrate61c apply
    (( RC == 0 )) || fail "6.1c already-applied retry should succeed: $OUT"
    grep -qi "ALREADY APPLIED" <<<"$OUT" || fail "6.1c did not report already-applied: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "6.1c already-applied retry created a new backup"
    finish ;;

  *)
    echo "unknown migration scenario: $SCEN" >&2; exit 2 ;;
esac
