#!/usr/bin/env bash
# Hermetic protected-runner scenarios for onboarding_tutorial_state. No real DB, network, or secrets.
set -uo pipefail
SCEN="${1:-}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
DEPLOY="$ROOT/tools/deploy"
WORK="$(mktemp -d)"
cleanup() { rm -rf "$WORK"; }
trap cleanup EXIT
fail() { echo "  [FAIL] $*"; echo "ONBOARDING MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
finish() { echo "ONBOARDING MIGRATION SCENARIO $SCEN: PASS"; exit 0; }

TARGET="$(git -C "$ROOT" rev-parse HEAD)"
PORTAL="$WORK/app/apps/milepost/current"; DOC="$PORTAL/public"; BK="$WORK/backups"
mkdir -p "$PORTAL/config" "$DOC" "$BK"
SENTINEL_PW='OnboardingFixtureOnly!9'
cat > "$PORTAL/config/config.php" <<PHP
<?php return ['db'=>['host'=>'localhost','port'=>'','name'=>'milepost_fixture','user'=>'fixture','pass'=>'$SENTINEL_PW','charset'=>'utf8mb4']];
PHP

# Build the exact two-member archive directly from the frozen working-tree bytes. Production packaging
# still goes only through build_migration.sh; this local harness isolates remote runner state decisions
# before the branch has a commit containing the new migration.
PKG="$WORK/pkg"; mkdir -p "$PKG/migration" "$PKG/manifests"
MIG='2026-08-12_onboarding_tutorial_state.sql'
cp "$ROOT/portal/db/migrations/$MIG" "$PKG/migration/$MIG"
SIZE="$(wc -c < "$PKG/migration/$MIG" | tr -d ' ')"
cat > "$PKG/manifests/migration-metadata.json" <<JSON
{
  "kind": "milepost-migration-package",
  "schemaVersion": "1.0.0",
  "migrationId": "onboarding_tutorial_state",
  "targetSha": "$TARGET",
  "repoPath": "portal/db/migrations/$MIG",
  "fileName": "$MIG",
  "fullSha256": "bb8c1a2d2c3a7107977cda074ca371b1b94ad5f2921d5d7d15f6b066a23a326b",
  "execSha256": "17c54177642a024989c0df8e781c9e8a6f958dbb949579a143bff12d395f0e2c",
  "mode": "100644",
  "sizeBytes": $SIZE
}
JSON
( cd "$PKG" && tar --sort=name --owner=0 --group=0 --numeric-owner --mtime='UTC 2020-01-01' \
    -czf "$WORK/onboarding-migration.tar.gz" manifests migration ) || fail 'could not build fixture archive'
ARCHIVE="$WORK/onboarding-migration.tar.gz"

INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"partial_create_ok":false,"row_count":null,"mismatches":["table absent"]}'
INTRO_FINAL='{"action":"introspect","table_exists":true,"schema_ok":true,"partial_create_ok":false,"row_count":0,"mismatches":[]}'
INTRO_FINAL_ROWS='{"action":"introspect","table_exists":true,"schema_ok":true,"partial_create_ok":false,"row_count":3,"mismatches":[]}'
INTRO_PARTIAL='{"action":"introspect","table_exists":true,"schema_ok":false,"partial_create_ok":true,"row_count":0,"mismatches":["missing foreign key"]}'
INTRO_DRIFT='{"action":"introspect","table_exists":true,"schema_ok":false,"partial_create_ok":false,"row_count":0,"mismatches":["column status type mismatch"]}'
APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"partial_create_ok":false,"row_count":0,"mismatches":[]}'

STUB_INTROSPECT="$WORK/introspect.json"; STUB_APPLY="$WORK/apply.json"; APPLY_MARK="$WORK/apply-called"
printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
PHP_STUB="$WORK/php_stub.sh"
cat > "$PHP_STUB" <<STUB
#!/usr/bin/env bash
if [[ "\${1:-}" == "-r" ]]; then exec php "\$@"; fi
case "\${2:-}" in
  introspect) cat "$STUB_INTROSPECT" ;;
  apply) touch "$APPLY_MARK"; cat "$STUB_APPLY" ;;
  validate-manifest|backup-defaults) exec php "\$@" ;;
  *) echo "php-stub: unexpected subcommand \${2:-}" >&2; exit 1 ;;
esac
STUB
chmod +x "$PHP_STUB"
DUMP_STUB="$WORK/mysqldump_stub.sh"
cat > "$DUMP_STUB" <<'STUB'
#!/usr/bin/env bash
echo '-- hermetic onboarding migration backup'
echo 'CREATE DATABASE IF NOT EXISTS milepost_fixture;'
STUB
chmod +x "$DUMP_STUB"

run_migrate() {
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVE" 2>&1)"; RC=$?
}
seed_intent() {
  local ts='20260812T120000Z' backup sha size
  backup="$BK/milepost-dbbackup-$ts-$TARGET.sql"
  printf '%s\n' '-- original verified pre-DDL backup' 'CREATE DATABASE IF NOT EXISTS milepost_fixture;' > "$backup"
  sha="$(sha256sum "$backup" | awk '{print $1}')"; size="$(wc -c < "$backup" | tr -d ' ')"
  cat > "$BK/milepost-migration-intent-$ts-$TARGET.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "onboarding_tutorial_state",
  "table": "onboarding_tutorial_state",
  "checksum": "17c54177642a024989c0df8e781c9e8a6f958dbb949579a143bff12d395f0e2c",
  "targetSha": "$TARGET",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}
seed_receipt() {
  local ts='20260812T120001Z' backup sha
  backup="$BK/milepost-dbbackup-$ts-$TARGET.sql"
  printf '%s\n' '-- preserved successful-migration backup' 'CREATE DATABASE IF NOT EXISTS milepost_fixture;' > "$backup"
  sha="$(sha256sum "$backup" | awk '{print $1}')"
  cat > "$BK/milepost-migration-receipt-$ts-$TARGET.json" <<JSON
{
  "kind":"milepost-migration-receipt",
  "migrationId":"onboarding_tutorial_state",
  "table":"onboarding_tutorial_state",
  "checksum":"17c54177642a024989c0df8e781c9e8a6f958dbb949579a143bff12d395f0e2c",
  "targetSha":"$TARGET",
  "appliedAtUtc":"$ts",
  "backupFile":"$(basename "$backup")",
  "backupSha256":"$sha",
  "verification":"ok"
}
JSON
}

case "$SCEN" in
  fresh_apply)
    run_migrate
    (( RC == 0 )) || fail "fresh apply failed: $OUT"
    [[ -f "$APPLY_MARK" ]] || fail 'applier was not called'
    find "$BK" -name 'milepost-migration-intent-*.json' | grep -q . || fail 'intent absent'
    find "$BK" -name 'milepost-migration-receipt-*.json' | grep -q . || fail 'receipt absent'
    finish ;;
  receipt_gap_recovery)
    printf '%s' "$INTRO_FINAL" > "$STUB_INTROSPECT"; seed_intent; run_migrate
    (( RC == 0 )) || fail "receipt-gap recovery failed: $OUT"
    grep -q 'MIGRATION RECOVERED' <<<"$OUT" || fail 'recovery not reported'
    [[ ! -e "$APPLY_MARK" ]] || fail 'receipt-only recovery called apply'
    finish ;;
  partial_fk_recovery)
    printf '%s' "$INTRO_PARTIAL" > "$STUB_INTROSPECT"; seed_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"; run_migrate
    (( RC == 0 )) || fail "partial recovery failed: $OUT"
    [[ -f "$APPLY_MARK" ]] || fail 'partial recovery did not call apply'
    grep -q 'CREATE-before-FK state' <<<"$OUT" || fail 'partial recovery not reported'
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail 'partial recovery replaced the original backup'
    finish ;;
  partial_without_intent_refuses)
    printf '%s' "$INTRO_PARTIAL" > "$STUB_INTROSPECT"; run_migrate
    (( RC != 0 )) || fail 'partial table without intent succeeded'
    [[ ! -e "$APPLY_MARK" ]] || fail 'refusal called apply'
    find "$BK" -name 'milepost-dbbackup-*.sql' | grep -q . && fail 'refusal took a backup'
    finish ;;
  drift_refuses)
    printf '%s' "$INTRO_DRIFT" > "$STUB_INTROSPECT"; seed_intent; run_migrate
    (( RC != 0 )) || fail 'drifted table succeeded'
    [[ ! -e "$APPLY_MARK" ]] || fail 'drift refusal called apply'
    finish ;;
  receipted_rows_are_preserved)
    printf '%s' "$INTRO_FINAL_ROWS" > "$STUB_INTROSPECT"; seed_receipt; run_migrate
    (( RC == 0 )) || fail "receipted rerun failed: $OUT"
    grep -q '3 rows preserved' <<<"$OUT" || fail 'preserved rows not reported'
    [[ ! -e "$APPLY_MARK" ]] || fail 'receipted rerun called apply'
    finish ;;
  forged_receipt_wrong_target_refuses)
    printf '%s' "$INTRO_FINAL_ROWS" > "$STUB_INTROSPECT"; seed_receipt
    php -r '$p=$argv[1];$j=json_decode(file_get_contents($p),true);$j["targetSha"]=str_repeat("0",40);file_put_contents($p,json_encode($j));' \
      "$BK"/milepost-migration-receipt-*.json
    run_migrate
    (( RC != 0 )) || fail 'wrong-target forged receipt succeeded'
    [[ ! -e "$APPLY_MARK" ]] || fail 'wrong-target refusal called apply'
    finish ;;
  tampered_receipt_backup_refuses)
    printf '%s' "$INTRO_FINAL_ROWS" > "$STUB_INTROSPECT"; seed_receipt
    printf '%s\n' 'tampered after receipt' >> "$BK"/milepost-dbbackup-*.sql
    run_migrate
    (( RC != 0 )) || fail 'receipt with tampered backup succeeded'
    [[ ! -e "$APPLY_MARK" ]] || fail 'tampered-backup refusal called apply'
    finish ;;
  receipted_partial_drift_refuses_stale_intent)
    printf '%s' "$INTRO_PARTIAL" > "$STUB_INTROSPECT"; seed_intent; seed_receipt
    run_migrate
    (( RC != 0 )) || fail 'receipted partial drift reused a stale intent'
    grep -q 'receipted onboarding_tutorial_state schema no longer matches' <<<"$OUT" \
      || fail "receipted drift refusal was not explicit: $OUT"
    [[ ! -e "$APPLY_MARK" ]] || fail 'receipted drift refusal called apply'
    finish ;;
  *) fail "unknown scenario: $SCEN" ;;
esac
