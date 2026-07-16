#!/usr/bin/env bash
# Milepost deploy — ONE-SHOT, INCIDENT-BOUND recovery for the failed Phase 4A.4 verification in workflow
# run 29515119556 (Phase 4A.4).
#
#   recover_phase4a4_failed_verification_29515119556.sh <migration-archive.tar.gz>
#
# THIS IS NOT A GENERIC MIGRATION-RECOVERY CONSOLE. It exists to resolve exactly one recorded incident and
# every parameter of that incident is compiled in below. It accepts NO client-supplied table, SQL, path,
# database, backup name, checksum, run id, or target SHA — the only runtime input is the archive on stdin,
# which the receiver hands over and which is verified against the same compiled-in pins the normal runner
# uses.
#
# THE INCIDENT. Run 29515119556 applied the pinned additive migration correctly: the table
# `automation_approval_decisions` was created and is empty. Post-apply verification then failed because
# mp_expected_signature() omitted the index InnoDB creates automatically to back the declared foreign key
# `fk_aad_decided_by`. The DDL was right; the verifier was wrong. Because the runner died before writing a
# receipt, remote_migrate.sh's existing-table guard (exact schema + zero rows + MATCHING RECEIPT) can never
# be satisfied, so an otherwise-correct retry refuses forever.
#
# WHAT THIS DOES. With the verifier corrected, it RE-VERIFIES the live table read-only through the corrected
# applier, RE-VERIFIES the preserved logical backup byte-for-byte, and — only if everything is exact — writes
# the single bounded recovery receipt that the unchanged guard is already looking for. It runs NO SQL and NO
# DDL and mutates NO database object. It adopts a table that is provably already correct; it never makes one
# correct.
#
# WHY THIS IS NOT A WEAKENED GUARD. remote_migrate.sh is untouched: it still demands exact schema, zero rows,
# and a matching receipt. This script does not lower that bar — it supplies the missing receipt only after
# proving, independently, the exact facts the receipt asserts. A generic "adopt any exact empty table"
# path would be a standing hazard; this is bound to one run id, one target, one backup hash, one table.
#
# Config comes only from the server's receiver.conf (exported by receiver.sh):
#   MP_PORTAL_ROOT MP_PUBLIC_HTML_ROOT MP_BACKUP_ROOT   (required)
#   MP_PHP [php]   MP_LOCK_FILE [$MP_BACKUP_ROOT/.mp-deploy.lock]
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"
# shellcheck source=tools/deploy/migration_lib.sh
source "$HERE/migration_lib.sh"

# ── COMPILED-IN INCIDENT BINDING. Every one of these is a constant. None is reachable from the client. ────
readonly MPR_FAILED_RUN_ID="29515119556"
readonly MPR_ORIGINAL_TARGET_SHA="d57d1514e35148790e81c389cdbf9fba99042023"
readonly MPR_MIGRATION_ID="phase4a4_approval_table"
readonly MPR_TABLE="automation_approval_decisions"
readonly MPR_EXEC_SHA256="e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b"
readonly MPR_BACKUP_BASENAME="milepost-dbbackup-20260716T162020Z-d57d1514e35148790e81c389cdbf9fba99042023.sql"
readonly MPR_BACKUP_BYTES="13800656"
readonly MPR_BACKUP_SHA256="697f037d4a76d20fdcdf192ddaaccf5ea7ff4bc2f1f5b9da60fc486601171398"
readonly MPR_RECOVERY_REASON="post_apply_verifier_correction"
readonly MPR_RECEIPT_KIND="milepost-migration-recovery-receipt"

ARCHIVE="${1:?usage: recover_phase4a4_failed_verification_29515119556.sh <archive.tar.gz>}"
# No second argument is meaningful; refuse rather than silently ignore a caller that thinks otherwise.
[[ "$#" -eq 1 ]] || mp_die "this recovery accepts exactly one argument: refused"
[[ -f "$ARCHIVE" ]] || mp_die "archive not found"

# ── Self-consistency of the compiled-in binding. A future edit that changes one constant but not the others
#    fails closed here rather than writing a receipt that misdescribes the incident. ───────────────────────
[[ "$MPR_MIGRATION_ID" == "$MPM_ID_PHASE4A4" ]] \
  || mp_die "compiled-in migration id disagrees with migration_lib: refused"
[[ "$MPR_EXEC_SHA256" == "$(mpm_field "$MPR_MIGRATION_ID" exec_sha256)" ]] \
  || mp_die "compiled-in executable checksum disagrees with migration_lib: refused"
[[ "$MPR_TABLE" == "$(mpm_field "$MPR_MIGRATION_ID" table)" ]] \
  || mp_die "compiled-in table disagrees with migration_lib: refused"
mp_require_sha "$MPR_ORIGINAL_TARGET_SHA"
# The preserved backup basename is minted by remote_migrate.sh as
# milepost-dbbackup-<utc>-<target>.sql, so it MUST carry the original target SHA. This ties the backup we
# adopt to the run that produced it.
[[ "$MPR_BACKUP_BASENAME" == *"-$MPR_ORIGINAL_TARGET_SHA.sql" ]] \
  || mp_die "compiled-in backup basename does not carry the original target SHA: refused"
[[ "$MPR_BACKUP_BASENAME" != */* ]] || mp_die "compiled-in backup basename must not contain a path: refused"
[[ "$MPR_FAILED_RUN_ID" =~ ^[0-9]{1,20}$ ]] || mp_die "compiled-in failed run id is malformed: refused"
[[ "$MPR_BACKUP_BYTES" =~ ^[0-9]+$ ]] || mp_die "compiled-in backup size is malformed: refused"
[[ "$MPR_BACKUP_SHA256" =~ ^[0-9a-f]{64}$ ]] || mp_die "compiled-in backup checksum is malformed: refused"

: "${MP_PORTAL_ROOT:?receiver.conf must set MP_PORTAL_ROOT}"
: "${MP_PUBLIC_HTML_ROOT:?receiver.conf must set MP_PUBLIC_HTML_ROOT}"
: "${MP_BACKUP_ROOT:?receiver.conf must set MP_BACKUP_ROOT}"
MP_PHP="${MP_PHP:-php}"
MP_LOCK_FILE="${MP_LOCK_FILE:-$MP_BACKUP_ROOT/.mp-deploy.lock}"

# ── Root containment (identical model to remote_migrate.sh). ─────────────────────────────────────────────
PORTAL_C="$(mp_canon "$MP_PORTAL_ROOT")"
PUBLIC_C="$(mp_canon "$MP_PUBLIC_HTML_ROOT")"
BACKUP_C="$(mp_canon "$MP_BACKUP_ROOT")"
LOCK_C="$(mp_canon "$MP_LOCK_FILE")"
HERE_C="$(mp_canon "$HERE")"
mp_path_under "$PORTAL_C" "$PUBLIC_C" || mp_die "portal root is not under the public_html root"
for pair in "backup:$BACKUP_C" "lock:$LOCK_C"; do
  name="${pair%%:*}"; p="${pair#*:}"
  mp_path_under "$p" "$PUBLIC_C" && mp_die "$name path resolves inside public_html: refused"
  mp_path_under "$p" "$PORTAL_C" && mp_die "$name path resolves inside the portal tree: refused"
done
mp_path_under "$HERE_C" "$PORTAL_C" && mp_die "recovery tooling must not live inside the portal tree"
[[ -d "$BACKUP_C" ]] || mp_die "backup root does not exist"

CONFIG_PORTAL="$MP_PORTAL_ROOT"
[[ -f "$CONFIG_PORTAL/config/config.php" ]] || mp_die "portal config.php not found under MP_PORTAL_ROOT"
APPLIER="$HERE/apply_phase4a4_migration.php"
[[ -f "$APPLIER" ]] || mp_die "migration applier is missing"

umask 077
STAGING="$(mktemp -d)"
LOCK_HELD=0
LOCK_TOKEN=""
RECEIPT_TMP=""
# shellcheck disable=SC2329  # invoked indirectly via the EXIT/INT/TERM trap below
cleanup() {
  local rc=$?
  if [[ -n "$RECEIPT_TMP" && -f "$RECEIPT_TMP" ]]; then rm -f "$RECEIPT_TMP" 2>/dev/null || true; fi
  rm -rf "$STAGING" 2>/dev/null || true
  if [[ "$LOCK_HELD" == "1" ]]; then mp_lock_release "$MP_LOCK_FILE" "$LOCK_TOKEN"; fi
  return "$rc"
}
trap cleanup EXIT INT TERM

# ── Same archive handling as the normal runner: safe extraction, exactly two members, verified payload,
#    validated manifest. A wrong/edited/extra-member archive fails closed. ────────────────────────────────
mp_inspect_and_extract_archive "$ARCHIVE" "$STAGING" mpm_migration_entry_ok

REPO_PATH="$(mpm_field "$MPR_MIGRATION_ID" path)"
BASENAME="$(basename "$REPO_PATH")"
PAYLOAD="$STAGING/migration/$BASENAME"
MANIFEST="$STAGING/manifests/migration-metadata.json"

mapfile -t MEMBERS < <(cd "$STAGING" && find . -type f | LC_ALL=C sort)
[[ "${#MEMBERS[@]}" -eq 2 ]] || mp_die "migration package must contain exactly two files: refused"
[[ "${MEMBERS[0]}" == "./manifests/migration-metadata.json" ]] || mp_die "unexpected package member: refused"
[[ "${MEMBERS[1]}" == "./migration/$BASENAME" ]] || mp_die "unexpected package member: refused"
[[ -f "$PAYLOAD" && ! -L "$PAYLOAD" ]] || mp_die "migration payload missing or not a regular file: refused"
[[ -f "$MANIFEST" && ! -L "$MANIFEST" ]] || mp_die "migration manifest missing: refused"

# Independent pin verification of the payload (full + exec SHA-256, size cap, regular file).
mpm_verify_file "$MPR_MIGRATION_ID" "$PAYLOAD"

# The archive is carried only to prove the pins still match. It is never executed here.
RECOVERY_BY_SHA="$("$MP_PHP" "$APPLIER" validate-manifest --manifest "$MANIFEST")" \
  || mp_die "migration manifest failed validation: refused"
mp_require_sha "$RECOVERY_BY_SHA"

mp_log "PHASE 4A.4 INCIDENT RECOVERY (read-only verification + receipt; no SQL, no DDL, no data change)"
mp_log "  failed run   : $MPR_FAILED_RUN_ID"
mp_log "  migration id : $MPR_MIGRATION_ID"
mp_log "  table        : $MPR_TABLE"
mp_log "  original tgt : $MPR_ORIGINAL_TARGET_SHA"
mp_log "  recovery by  : $RECOVERY_BY_SHA"

# ── Serialize against every other deploy/migration action. ───────────────────────────────────────────────
LOCK_TOKEN="$(mp_lock_acquire "$MP_LOCK_FILE")"; LOCK_HELD=1

# ── A matching successful receipt must NOT already exist (never write a second one). Mirrors the discovery
#    predicate remote_migrate.sh uses, so "already recovered" is detected the same way it will be read. ───
shopt -s nullglob
for f in "$MP_BACKUP_ROOT"/milepost-migration-receipt-*.json; do
  # shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
  if "$MP_PHP" -r '
      $j=json_decode(file_get_contents($argv[1]),true);
      exit(($j && ($j["migrationId"]??"")===$argv[2] && ($j["checksum"]??"")===$argv[3] && ($j["verification"]??"")==="ok") ? 0 : 1);
    ' "$f" "$MPR_MIGRATION_ID" "$MPR_EXEC_SHA256" 2>/dev/null; then
    mp_die "a matching successful migration receipt already exists ($(basename "$f")): refused"
  fi
done
shopt -u nullglob

# ── Verify the live table read-only through the CORRECTED applier. No mutation of any kind. ──────────────
INTRO_JSON="$("$MP_PHP" "$APPLIER" introspect --portal-root "$CONFIG_PORTAL")" \
  || mp_die "database introspection failed: refused"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
intro_field() {
  printf '%s' "$INTRO_JSON" | "$MP_PHP" -r '
    $j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];
    $v=$j[$k]??null;
    echo is_bool($v)?($v?"true":"false"):(is_array($v)?(string)count($v):(string)$v);' "$1"
}
I_EXISTS="$(intro_field table_exists)"
I_SCHEMA="$(intro_field schema_ok)"
I_ROWS="$(intro_field row_count)"
I_NMIS="$(intro_field mismatches)"

mp_log "  introspection: table_exists=$I_EXISTS schema_ok=$I_SCHEMA row_count=$I_ROWS mismatches=$I_NMIS"

[[ "$I_EXISTS" == "true" ]] || mp_die "table $MPR_TABLE is absent — nothing to adopt: refused"
[[ "$I_SCHEMA" == "true" ]] || mp_die "table $MPR_TABLE does not match the exact pinned schema: refused"
[[ "$I_ROWS"   == "0"    ]] || mp_die "table $MPR_TABLE is not empty: refused"
[[ "$I_NMIS"   == "0"    ]] || mp_die "table $MPR_TABLE reports schema mismatches: refused"

# ── Verify the preserved logical backup EXACTLY. This is the evidence the receipt will vouch for. ────────
BACKUP_FILE="$MP_BACKUP_ROOT/$MPR_BACKUP_BASENAME"
BACKUP_FC="$(mp_canon "$BACKUP_FILE")"
mp_path_under "$BACKUP_FC" "$BACKUP_C" || mp_die "preserved backup does not resolve beneath the backup root: refused"
mp_path_under "$BACKUP_FC" "$PUBLIC_C" && mp_die "preserved backup resolves inside public_html: refused"
mp_path_under "$BACKUP_FC" "$PORTAL_C" && mp_die "preserved backup resolves inside the portal tree: refused"
[[ -e "$BACKUP_FILE" ]] || mp_die "preserved backup is missing: refused"
[[ ! -L "$BACKUP_FILE" ]] || mp_die "preserved backup is a symlink: refused"
[[ -f "$BACKUP_FILE" ]] || mp_die "preserved backup is not a regular file: refused"
[[ "$(basename "$BACKUP_FILE")" == "$MPR_BACKUP_BASENAME" ]] || mp_die "preserved backup basename mismatch: refused"

B_OWNER="$(stat -c '%U' "$BACKUP_FILE" 2>/dev/null || echo '')"
[[ -n "$B_OWNER" && "$B_OWNER" == "$(id -un)" ]] || mp_die "preserved backup is not owned by the deploy account: refused"
B_MODE="$(stat -c '%a' "$BACKUP_FILE" 2>/dev/null || echo '')"
[[ "$B_MODE" == "600" ]] || mp_die "preserved backup mode is not 600: refused"
B_SIZE="$(wc -c < "$BACKUP_FILE" | tr -d ' ')"
[[ "$B_SIZE" == "$MPR_BACKUP_BYTES" ]] || mp_die "preserved backup size mismatch: refused"
B_SHA="$(mp_sha256 "$BACKUP_FILE")"
[[ "$B_SHA" == "$MPR_BACKUP_SHA256" ]] || mp_die "preserved backup checksum mismatch: refused"
mp_log "  preserved backup verified: $MPR_BACKUP_BASENAME (${B_SIZE}B, sha256 ${B_SHA})"

# ── Everything verified. Write ONE bounded receipt: private temp -> mode 600 -> no-clobber -> atomic
#    rename -> re-hash. The name matches the existing discovery glob so the UNCHANGED guard in
#    remote_migrate.sh finds it. No credential, DSN, SQL, config value, or row data is included. ──────────
RECOVERED_AT="$(date -u +%Y%m%dT%H%M%SZ)"
RECEIPT_FILE="$MP_BACKUP_ROOT/milepost-migration-receipt-$RECOVERED_AT-$MPR_ORIGINAL_TARGET_SHA.json"
[[ -e "$RECEIPT_FILE" ]] && mp_die "receipt destination already exists: refused"

RECEIPT_TMP="$MP_BACKUP_ROOT/.mp-recovery-receipt-$$.tmp"
[[ -e "$RECEIPT_TMP" ]] && mp_die "receipt temp already exists: refused"
umask 077
# NOTE: appliedAtUtc is deliberately ABSENT — the original apply time was never captured, and inventing one
# would make the receipt lie. recoveredAtUtc records when this adoption was verified, which is all we know.
cat > "$RECEIPT_TMP" <<JSON
{
  "kind": "$MPR_RECEIPT_KIND",
  "migrationId": "$MPR_MIGRATION_ID",
  "table": "$MPR_TABLE",
  "checksum": "$MPR_EXEC_SHA256",
  "targetSha": "$MPR_ORIGINAL_TARGET_SHA",
  "recoveryBySha": "$RECOVERY_BY_SHA",
  "failedRunId": "$MPR_FAILED_RUN_ID",
  "recoveryReason": "$MPR_RECOVERY_REASON",
  "recoveredAtUtc": "$RECOVERED_AT",
  "backupFile": "$MPR_BACKUP_BASENAME",
  "backupSha256": "$MPR_BACKUP_SHA256",
  "schemaVerification": "exact",
  "rowCount": 0,
  "verification": "ok"
}
JSON
chmod 0600 "$RECEIPT_TMP" || mp_die "could not set receipt mode: refused"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
"$MP_PHP" -r 'exit(json_decode(file_get_contents($argv[1]),true)===null?1:0);' "$RECEIPT_TMP" \
  || mp_die "receipt is not valid JSON: refused"

# Atomic, no-clobber publish. `mv -n` will not overwrite; re-check after the move.
mv -n "$RECEIPT_TMP" "$RECEIPT_FILE" || mp_die "atomic receipt rename failed: refused"
[[ -f "$RECEIPT_FILE" ]] || mp_die "receipt did not materialize: refused"
RECEIPT_TMP=""
chmod 0600 "$RECEIPT_FILE" 2>/dev/null || true

R_MODE="$(stat -c '%a' "$RECEIPT_FILE" 2>/dev/null || echo '')"
[[ "$R_MODE" == "600" ]] || mp_die "published receipt mode is not 600: refused"
R_SHA="$(mp_sha256 "$RECEIPT_FILE")"

mp_log "RECOVERY RECEIPT WRITTEN: $MPR_TABLE adopted (exact schema, zero rows). No SQL ran; no data changed."
mp_log "  receipt : $(basename "$RECEIPT_FILE")"
mp_log "  sha256  : $R_SHA"
mp_log "  mode    : $R_MODE"
exit 0
