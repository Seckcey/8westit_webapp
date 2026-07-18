#!/usr/bin/env bash
# Milepost deploy — HERMETIC scenarios for the INCIDENT-BOUND Phase 4A.4 recovery (failed run 29515119556).
# One scenario per invocation, against throwaway temp dirs. No database, no network, no production paths.
#
# TESTING THE SUCCESS PATH. The real script compiles in the preserved backup's basename, byte size, and
# SHA-256 from the actual incident — a 13,800,656-byte production dump. A hermetic test cannot fabricate a
# file with that exact SHA-256, so scenarios that must reach the receipt build a REBOUND COPY of the script:
# byte-identical except the three backup constants, which are rewritten to point at the fixture. That
# exercises the real orchestration, ordering, gates, and receipt writer. The production constants themselves
# are pinned separately by tests/repo/deploy_recovery.test.js, so both halves are covered:
#   * this file  -> does the logic behave correctly for a given binding?
#   * repo test  -> is the compiled-in binding the exact incident?
# The rebound copy is ONLY ever used here; nothing ships it, and the receiver can only run the real script.
#
# Prints "RECOVERY SCENARIO <name>: PASS" and exits 0; any failure prints FAIL and exits non-zero.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
DEPLOY="$ROOT/tools/deploy"
REAL_SCRIPT="$DEPLOY/recover_phase4a4_failed_verification_29515119556.sh"
SCEN="${1:?usage: run_recovery_scenarios.sh <scenario>}"

FAILED=0
fail() { echo "  [FAIL] $*"; FAILED=1; }
finish() { if (( FAILED )); then echo "RECOVERY SCENARIO $SCEN: FAIL"; exit 1; fi; echo "RECOVERY SCENARIO $SCEN: PASS"; exit 0; }
# A capability the filesystem cannot express is SKIPPED LOUDLY, never silently passed. CI runs on Linux, so
# these always execute there; only a developer's Windows/Git Bash checkout (chmod is a no-op, ln -s copies)
# can trip them. A silent pass here would be a lie about coverage.
skip() { echo "RECOVERY SCENARIO $SCEN: SKIP ($*)"; exit 0; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK" 2>/dev/null || true' EXIT INT TERM

# ── filesystem capability probes ─────────────────────────────────────────────────────────────────────────
fs_supports_modes() {
  local t="$WORK/.modeprobe"; : > "$t"
  chmod 600 "$t" 2>/dev/null || return 1
  [[ "$(stat -c '%a' "$t" 2>/dev/null)" == "600" ]] || return 1
  chmod 644 "$t" 2>/dev/null || return 1
  [[ "$(stat -c '%a' "$t" 2>/dev/null)" == "644" ]] || return 1
  return 0
}
fs_supports_symlinks() {
  local t="$WORK/.lnprobe" l="$WORK/.lnprobe.link"; : > "$t"
  ln -s "$t" "$l" 2>/dev/null || return 1
  [[ -L "$l" ]] || return 1
  return 0
}

# ── fixture tree (EC2, Phase 1E.2): an application root with config/ + public/ (DocumentRoot) + backups
#    OUTSIDE the app root + a real built package. ──────────────────────────────────────────────────────────
PORTAL="$WORK/app/apps/milepost/current"; DOC="$PORTAL/public"; BK="$WORK/backups"
mkdir -p "$PORTAL/config" "$DOC" "$BK"
SENTINEL_PW='S3ntinel_Pw!x9'
cat > "$PORTAL/config/config.php" <<PHP
<?php return ['db'=>['host'=>'localhost','port'=>'','name'=>'acct_rmm','user'=>'acct_u','pass'=>'$SENTINEL_PW','charset'=>'utf8mb4']];
PHP

PKG="$WORK/pkg"; mkdir -p "$PKG"
HEAD_SHA="$(cd "$ROOT" && git rev-parse HEAD)"
bash "$DEPLOY/build_migration.sh" "$HEAD_SHA" phase4a4_approval_table "$PKG" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the migration package"; echo "RECOVERY SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE="$PKG/milepost-migration.tar.gz"

# ── fixture backup + the rebound script that points at it. ───────────────────────────────────────────────
FIX_BASENAME="milepost-dbbackup-20260716T162020Z-d57d1514e35148790e81c389cdbf9fba99042023.sql"
FIX_BACKUP="$BK/$FIX_BASENAME"
printf -- '-- fake logical backup (hermetic fixture)\nCREATE DATABASE IF NOT EXISTS acct_rmm;\n' > "$FIX_BACKUP"
chmod 600 "$FIX_BACKUP"
FIX_BYTES="$(wc -c < "$FIX_BACKUP" | tr -d ' ')"
FIX_SHA="$(sha256sum "$FIX_BACKUP" | awk '{print $1}')"

# The rebound copy must live beside the real lib.sh/migration_lib.sh/applier it sources, so stage a private
# copy of the tooling dir (outside the application root, exactly like the real receiver root).
STAGE="$WORK/deploy"; mkdir -p "$STAGE"
cp "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" "$DEPLOY/apply_phase4a4_migration.php" "$STAGE/"
REBOUND="$STAGE/rebound_recover.sh"
sed -e "s|^readonly MPR_BACKUP_BYTES=.*|readonly MPR_BACKUP_BYTES=\"$FIX_BYTES\"|" \
    -e "s|^readonly MPR_BACKUP_SHA256=.*|readonly MPR_BACKUP_SHA256=\"$FIX_SHA\"|" \
    "$REAL_SCRIPT" > "$REBOUND"
chmod +x "$REBOUND"
# The rebound copy must differ from the real script ONLY in those two constant lines (2 removed + 2 added).
DIFFLINES="$(diff "$REAL_SCRIPT" "$REBOUND" | grep -c '^[<>]' || true)"
[[ "$DIFFLINES" -eq 4 ]] || { echo "  [FAIL] rebound copy differs beyond the two backup constants ($DIFFLINES)"; exit 1; }
# Sanity: the rebound copy must be syntactically valid. A scenario that "passes" because the script died on
# a missing library or a syntax error is a FALSE PASS — run_recover() below also guards against that.
bash -n "$REBOUND" || { echo "  [FAIL] rebound copy is not syntactically valid"; exit 1; }

# ── canned applier introspection (the recovery only ever calls `introspect`). ────────────────────────────
INTRO_OK='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"mismatches":[]}'
INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":null,"mismatches":["table absent"]}'
INTRO_BADSCHEMA='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"mismatches":["unexpected index fk_aad_decided_by"]}'
INTRO_ROWS='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":3,"mismatches":[]}'
INTRO_MIS='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"mismatches":["engine mismatch"]}'
STUB_INTROSPECT="$WORK/introspect.json"; printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"

# MP_PHP stub: -r snippets + validate-manifest go to REAL php; introspect is canned; `apply` is FORBIDDEN —
# if the recovery ever tried to mutate, the stub fails the scenario loudly.
PHP_STUB="$WORK/php_stub.sh"
cat > "$PHP_STUB" <<STUB
#!/usr/bin/env bash
if [[ "\${1:-}" == "-r" ]]; then exec php "\$@"; fi
case "\${2:-}" in
  introspect)       cat "$STUB_INTROSPECT" ;;
  validate-manifest) exec php "\$@" ;;
  apply)            echo "php-stub: RECOVERY ATTEMPTED APPLY (forbidden)" >&2; exit 97 ;;
  backup-defaults)  echo "php-stub: RECOVERY ATTEMPTED backup-defaults (forbidden)" >&2; exit 97 ;;
  *) echo "php-stub: unexpected subcommand \${2:-}" >&2; exit 1 ;;
esac
STUB
chmod +x "$PHP_STUB"

run_recover() { # <script> [extra args] -> $OUT / $RC
  local script="$1"; shift
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" \
        bash "$script" "$@" 2>&1)"; RC=$?
  # FALSE-PASS GUARD. A refusal scenario asserts a non-zero exit; a script that died because it could not
  # load lib.sh / migration_lib.sh, or blew up in the harness, would satisfy that for entirely the wrong
  # reason. Treat any such crash as a hard scenario failure wherever it appears.
  if grep -qE "No such file or directory|command not found|unbound variable|syntax error" <<<"$OUT"; then
    fail "the recovery script crashed rather than reaching its own checks: $OUT"
  fi
}
receipts() { find "$BK" -maxdepth 1 -name 'milepost-migration-receipt-*.json' 2>/dev/null; }
receipt_count() { receipts | wc -l | tr -d ' '; }

seed_receipt() { # a pre-existing MATCHING successful receipt
  local sha; sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a4_approval_table exec_sha256')"
  cat > "$BK/milepost-migration-receipt-20260101T000000Z-$HEAD_SHA.json" <<JSON
{ "kind":"milepost-migration-receipt","migrationId":"phase4a4_approval_table","table":"automation_approval_decisions",
  "checksum":"$sha","targetSha":"$HEAD_SHA","appliedAtUtc":"20260101T000000Z",
  "backupFile":"prev.sql","backupSha256":"deadbeef","verification":"ok" }
JSON
}

case "$SCEN" in

  # ── 1. HAPPY PATH: exact schema, zero rows, verified backup -> exactly one bounded receipt, no SQL. ────
  recovery_success)
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC == 0 )) || fail "recovery exited $RC: $OUT"
    grep -q "RECOVERY RECEIPT WRITTEN" <<<"$OUT" || fail "did not report the receipt"
    grep -q "no data changed" <<<"$OUT" || fail "did not state that no data changed"
    [[ "$(receipt_count)" == "1" ]] || fail "expected exactly 1 receipt, got $(receipt_count)"
    R="$(receipts)"
    if fs_supports_modes; then
      [[ "$(stat -c '%a' "$R")" == "600" ]] || fail "receipt mode is not 600 (got $(stat -c '%a' "$R"))"
    else
      echo "  [note] receipt-mode assertion skipped: this filesystem cannot express POSIX modes"
    fi
    # Receipt must be discoverable by the UNCHANGED guard predicate in remote_migrate.sh.
    # shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
    php -r '$j=json_decode(file_get_contents($argv[1]),true);
            exit(($j && $j["migrationId"]==="phase4a4_approval_table"
                  && $j["verification"]==="ok" && strlen($j["checksum"])===64) ? 0 : 1);' "$R" \
      || fail "receipt is not discoverable by the existing guard predicate"
    # Bounded fields, exact incident binding, and NO invented appliedAtUtc.
    # shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
    php -r '$j=json_decode(file_get_contents($argv[1]),true);
            $need=["kind","migrationId","table","checksum","targetSha","recoveryBySha","failedRunId",
                   "recoveryReason","recoveredAtUtc","backupFile","backupSha256","schemaVerification",
                   "rowCount","verification"];
            foreach($need as $k){ if(!array_key_exists($k,$j)){ fwrite(STDERR,"missing $k\n"); exit(1);} }
            foreach(array_keys($j) as $k){ if(!in_array($k,$need,true)){ fwrite(STDERR,"unexpected field $k\n"); exit(1);} }
            if(array_key_exists("appliedAtUtc",$j)){ fwrite(STDERR,"invented appliedAtUtc\n"); exit(1); }
            exit(($j["kind"]==="milepost-migration-recovery-receipt"
              && $j["failedRunId"]==="29515119556"
              && $j["targetSha"]==="d57d1514e35148790e81c389cdbf9fba99042023"
              && $j["recoveryReason"]==="post_apply_verifier_correction"
              && $j["schemaVerification"]==="exact"
              && $j["rowCount"]===0
              && $j["verification"]==="ok") ? 0 : 1);' "$R" \
      || fail "receipt fields are wrong, unbounded, or invent appliedAtUtc"
    # No secret / SQL / config / row data anywhere in the output or the receipt.
    grep -q "$SENTINEL_PW" <<<"$OUT" && fail "the db password leaked into recovery output"
    grep -qi "CREATE TABLE\|INSERT\|SELECT \|mysql://\|acct_u" <<<"$OUT" && fail "SQL/credentials leaked into output"
    grep -q "$SENTINEL_PW" "$R" && fail "the db password leaked into the receipt"
    grep -qi "CREATE TABLE\|acct_rmm\|acct_u" "$R" && fail "SQL/db identity leaked into the receipt"
    finish ;;

  # ── 2. NO DDL: the stub fails loudly if apply/backup-defaults is ever invoked. ─────────────────────────
  recovery_performs_no_ddl)
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC == 0 )) || fail "recovery exited $RC: $OUT"
    grep -q "RECOVERY ATTEMPTED APPLY" <<<"$OUT" && fail "recovery invoked the applier's apply subcommand"
    grep -q "RECOVERY ATTEMPTED backup-defaults" <<<"$OUT" && fail "recovery invoked backup-defaults (dump path)"
    # No new backup may be produced by a recovery.
    [[ "$(find "$BK" -maxdepth 1 -name 'milepost-dbbackup-*' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "recovery created or removed a database backup"
    finish ;;

  # ── 3-6. Introspection gates. ─────────────────────────────────────────────────────────────────────────
  recovery_refuses_table_absent)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with the table absent"
    grep -q "is absent" <<<"$OUT" || fail "did not name the absent table as the reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt despite an absent table"
    finish ;;

  recovery_refuses_schema_mismatch)
    printf '%s' "$INTRO_BADSCHEMA" > "$STUB_INTROSPECT"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with a mismatched schema"
    grep -q "does not match the exact pinned schema" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt despite a schema mismatch"
    finish ;;

  recovery_refuses_nonzero_rows)
    printf '%s' "$INTRO_ROWS" > "$STUB_INTROSPECT"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with rows present"
    grep -q "is not empty" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt despite rows"
    finish ;;

  recovery_refuses_nonempty_mismatches)
    printf '%s' "$INTRO_MIS" > "$STUB_INTROSPECT"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with a non-empty mismatch array"
    grep -q "reports schema mismatches" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt despite mismatches"
    finish ;;

  # ── 7. An existing matching receipt must block a second one. ──────────────────────────────────────────
  recovery_refuses_existing_receipt)
    seed_receipt
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded despite an existing matching receipt"
    grep -q "already exists" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "1" ]] || fail "receipt count changed (expected the seeded one only)"
    finish ;;

  # ── 8-12. Preserved-backup verification. ──────────────────────────────────────────────────────────────
  recovery_refuses_missing_backup)
    rm -f "$FIX_BACKUP"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with the backup missing"
    grep -q "preserved backup is missing" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt without a backup"
    finish ;;

  recovery_refuses_wrong_backup_hash)
    printf -- '-- tampered\n' >> "$FIX_BACKUP"       # same name, different bytes
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with a tampered backup"
    grep -qE "checksum mismatch|size mismatch" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt for a tampered backup"
    finish ;;

  recovery_refuses_wrong_backup_size)
    # Keep the SHA constant correct for the ORIGINAL content but change the size expectation only.
    # NOTE: this variant must live in $STAGE beside lib.sh, or it dies before reaching its own checks.
    REB2="$STAGE/rebound_size.sh"
    sed -e "s|^readonly MPR_BACKUP_BYTES=.*|readonly MPR_BACKUP_BYTES=\"999999\"|" \
        -e "s|^readonly MPR_BACKUP_SHA256=.*|readonly MPR_BACKUP_SHA256=\"$FIX_SHA\"|" \
        "$REAL_SCRIPT" > "$REB2"; chmod +x "$REB2"
    run_recover "$REB2" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery succeeded with a wrong backup size"
    grep -q "size mismatch" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt for a wrong-size backup"
    finish ;;

  recovery_refuses_backup_symlink)
    fs_supports_symlinks || skip "this filesystem cannot create real symlinks (ln -s copies)"
    rm -f "$FIX_BACKUP"
    printf -- '-- elsewhere\n' > "$WORK/elsewhere.sql"; chmod 600 "$WORK/elsewhere.sql"
    ln -s "$WORK/elsewhere.sql" "$FIX_BACKUP"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery accepted a symlinked backup"
    grep -q "symlink" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt for a symlinked backup"
    finish ;;

  recovery_refuses_backup_mode)
    fs_supports_modes || skip "this filesystem cannot express POSIX modes (chmod is a no-op)"
    chmod 644 "$FIX_BACKUP"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery accepted a world-readable backup"
    grep -q "mode is not 600" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt for a 644 backup"
    finish ;;

  # ── 13. Backup root inside the application root must be refused outright (containment, Phase 1E.2). ─────
  recovery_refuses_unsafe_backup_root)
    UNSAFE="$PORTAL/public/backups"; mkdir -p "$UNSAFE"
    cp -p "$FIX_BACKUP" "$UNSAFE/$FIX_BASENAME" 2>/dev/null || true
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$UNSAFE" \
          MP_PHP="$PHP_STUB" bash "$REBOUND" "$ARCHIVE" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "recovery accepted a backup root inside the application root"
    grep -q "inside the application root" <<<"$OUT" || fail "wrong reason: $OUT"
    finish ;;

  # ── 14-16. Archive / pin binding. ─────────────────────────────────────────────────────────────────────
  recovery_refuses_wrong_archive)
    BAD="$WORK/bad.tar.gz"; mkdir -p "$WORK/bad/migration" "$WORK/bad/manifests"
    echo "DROP TABLE users;" > "$WORK/bad/migration/2026-07-15_phase4a4_automation_approval_decisions.sql"
    echo '{"kind":"milepost-migration-package"}' > "$WORK/bad/manifests/migration-metadata.json"
    (cd "$WORK/bad" && tar czf "$BAD" migration manifests) 2>/dev/null
    run_recover "$REBOUND" "$BAD"
    (( RC != 0 )) || fail "recovery accepted a forged migration archive"
    grep -qi "refused" <<<"$OUT" || fail "did not refuse for a stated reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt for a forged archive"
    finish ;;

  recovery_refuses_tampered_payload)
    T="$WORK/tam"; mkdir -p "$T"; tar xzf "$ARCHIVE" -C "$T"
    printf -- '\n-- sneak\n' >> "$T/migration/2026-07-15_phase4a4_automation_approval_decisions.sql"
    BAD="$WORK/tampered.tar.gz"; (cd "$T" && tar czf "$BAD" migration manifests)
    run_recover "$REBOUND" "$BAD"
    (( RC != 0 )) || fail "recovery accepted a tampered payload"
    grep -qi "checksum mismatch\|refused" <<<"$OUT" || fail "wrong reason: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt for a tampered payload"
    finish ;;

  recovery_refuses_extra_arg)
    run_recover "$REBOUND" "$ARCHIVE" "extra-argument"
    (( RC != 0 )) || fail "recovery accepted a second argument"
    grep -q "exactly one argument" <<<"$OUT" || fail "wrong reason: $OUT"
    finish ;;

  # ── 17. Lock contention must fail closed and write nothing. ───────────────────────────────────────────
  recovery_refuses_when_locked)
    mkdir -p "$BK/.mp-deploy.lock"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "recovery ran while the deploy lock was held"
    grep -qi "lock" <<<"$OUT" || fail "did not refuse because of the lock: $OUT"
    [[ "$(receipt_count)" == "0" ]] || fail "wrote a receipt while locked"
    finish ;;

  # ── 18. No-clobber: an existing destination is never overwritten. ─────────────────────────────────────
  recovery_never_overwrites_receipt)
    # Run once to produce a receipt, then run again: the second run must refuse (matching receipt exists)
    # and must not modify the first receipt.
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC == 0 )) || fail "first recovery failed: $OUT"
    R="$(receipts)"; BEFORE="$(sha256sum "$R" | awk '{print $1}')"
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "second recovery succeeded (should refuse: receipt exists)"
    [[ "$(receipt_count)" == "1" ]] || fail "second run created another receipt"
    AFTER="$(sha256sum "$R" | awk '{print $1}')"
    [[ "$BEFORE" == "$AFTER" ]] || fail "second run modified the existing receipt"
    finish ;;

  # ── 19. No temp residue on either path. ───────────────────────────────────────────────────────────────
  recovery_leaves_no_temp_residue)
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC == 0 )) || fail "recovery failed: $OUT"
    [[ -z "$(find "$BK" -maxdepth 1 -name '.mp-recovery-receipt-*' 2>/dev/null)" ]] \
      || fail "left a receipt temp file behind"
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    rm -f "$BK"/milepost-migration-receipt-*.json
    run_recover "$REBOUND" "$ARCHIVE"
    (( RC != 0 )) || fail "expected refusal"
    [[ -z "$(find "$BK" -maxdepth 1 -name '.mp-recovery-receipt-*' 2>/dev/null)" ]] \
      || fail "left a receipt temp file behind on the refusal path"
    finish ;;

  *) echo "unknown recovery scenario: $SCEN" >&2; exit 2 ;;
esac
