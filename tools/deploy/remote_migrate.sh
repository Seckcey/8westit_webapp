#!/usr/bin/env bash
# Milepost deploy — SERVER-SIDE protected migration runner (Phase 4A.4).
#
#   remote_migrate.sh <audit|apply> <migration-archive.tar.gz>
#
# Invoked ONLY by the restricted receiver (receiver.sh) for the `milepost-migrate-audit` / `milepost-migrate`
# commands. It applies EXACTLY ONE pinned, checksum-verified migration (the additive
# `automation_approval_decisions` table). There is no arbitrary path/SQL/command/database input: the payload
# is verified against compiled-in pins (migration_lib.sh) and the DDL is executed by the PHP applier, which
# re-verifies the pin and connects using the portal's own config.php (credentials never reach a command
# line, log, or receipt).
#
# audit : verify the package + print the plan. Does NOT connect to or touch the database.
# apply : lock; refuse if the table already exists in an unexpected shape; take a verified logical backup
#         OUTSIDE public_html; apply the pinned DDL; verify the resulting schema is exact and empty; write a
#         bounded receipt OUTSIDE public_html. Idempotent: an already-applied exact match with a matching
#         receipt reports "already applied" and succeeds.
#
# Config (roots + optional PHP/lock) comes only from the server's receiver.conf (exported by receiver.sh):
#   MP_PORTAL_ROOT MP_PUBLIC_HTML_ROOT MP_BACKUP_ROOT   (required)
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
: "${MP_PUBLIC_HTML_ROOT:?receiver.conf must set MP_PUBLIC_HTML_ROOT}"
: "${MP_BACKUP_ROOT:?receiver.conf must set MP_BACKUP_ROOT}"
MP_PHP="${MP_PHP:-php}"
MP_MYSQLDUMP="${MP_MYSQLDUMP:-mysqldump}"
MP_LOCK_FILE="${MP_LOCK_FILE:-$MP_BACKUP_ROOT/.mp-deploy.lock}"

# ── Root containment (mirror remote_apply.sh): backups/receipts + lock live OUTSIDE public_html and the
#    portal tree; the portal is under public_html; the tooling is not inside the portal tree. ──────────────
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
mp_path_under "$HERE_C" "$PORTAL_C" && mp_die "migration tooling must not live inside the portal tree"
[[ -d "$BACKUP_C" ]] || mp_die "backup root does not exist"

CONFIG_PORTAL="$MP_PORTAL_ROOT"
[[ -f "$CONFIG_PORTAL/config/config.php" ]] || mp_die "portal config.php not found under MP_PORTAL_ROOT"

APPLIER="$HERE/apply_phase4a4_migration.php"
[[ -f "$APPLIER" ]] || mp_die "migration applier is missing"

# ── Private staging + cleanup + lock ownership (never force-remove another owner's lock). ────────────────
umask 077
STAGING="$(mktemp -d)"
LOCK_HELD=0
LOCK_TOKEN=""
DEFAULTS_FILE=""
# shellcheck disable=SC2329  # invoked indirectly via the EXIT/INT/TERM trap below
cleanup() {
  local rc=$?
  if [[ -n "$DEFAULTS_FILE" && -f "$DEFAULTS_FILE" ]]; then rm -f "$DEFAULTS_FILE" 2>/dev/null || true; fi
  rm -rf "$STAGING" 2>/dev/null || true
  if [[ "$LOCK_HELD" == "1" ]]; then mp_lock_release "$MP_LOCK_FILE" "$LOCK_TOKEN"; fi
  return "$rc"
}
trap cleanup EXIT INT TERM

# ── Extract + validate the package: safe extraction, EXACTLY the two expected members, verified payload,
#    validated manifest. Any surprise (extra file, symlink, traversal, checksum mismatch) fails closed. ───
mp_inspect_and_extract_archive "$ARCHIVE" "$STAGING" mpm_migration_entry_ok

MIG_ID="$MPM_ID_PHASE4A4"
REPO_PATH="$(mpm_field "$MIG_ID" path)"
BASENAME="$(basename "$REPO_PATH")"
PAYLOAD="$STAGING/migration/$BASENAME"
MANIFEST="$STAGING/manifests/migration-metadata.json"

# The package must contain EXACTLY these two regular files and nothing else.
mapfile -t MEMBERS < <(cd "$STAGING" && find . -type f | LC_ALL=C sort)
[[ "${#MEMBERS[@]}" -eq 2 ]] || mp_die "migration package must contain exactly two files: refused"
[[ "${MEMBERS[0]}" == "./manifests/migration-metadata.json" ]] || mp_die "unexpected package member: refused"
[[ "${MEMBERS[1]}" == "./migration/$BASENAME" ]] || mp_die "unexpected package member: refused"
[[ -f "$PAYLOAD" && ! -L "$PAYLOAD" ]] || mp_die "migration payload missing or not a regular file: refused"
[[ -f "$MANIFEST" && ! -L "$MANIFEST" ]] || mp_die "migration manifest missing: refused"

# Independent payload pin verification (full + executable-section SHA-256, size cap, regular file).
mpm_verify_file "$MIG_ID" "$PAYLOAD"

# Strict manifest validation (JSON, allow-listed id, 40-hex target, pins match). Prints the target SHA.
TARGET_SHA="$("$MP_PHP" "$APPLIER" validate-manifest --manifest "$MANIFEST")" \
  || mp_die "migration manifest failed validation: refused"
mp_require_sha "$TARGET_SHA"

TABLE="$(mpm_field "$MIG_ID" table)"

# ── AUDIT: verify + print the plan; never connect to the database. ───────────────────────────────────────
if [[ "$MODE" == "audit" ]]; then
  mp_log "MIGRATION AUDIT (plan only — no database connection, no changes)"
  mp_log "  migration id : $MIG_ID"
  mp_log "  target commit: $TARGET_SHA"
  mp_log "  table        : $TABLE"
  mp_log "  payload      : $BASENAME (verified against pinned full + executable checksums)"
  mp_log "  action       : would CREATE TABLE IF NOT EXISTS $TABLE (additive; inserts no rows) after a verified backup"
  exit 0
fi

# ── APPLY ────────────────────────────────────────────────────────────────────────────────────────────────
LOCK_TOKEN="$(mp_lock_acquire "$MP_LOCK_FILE")"; LOCK_HELD=1

# Pre-state introspection (read-only). Used for idempotency and the unexpected-existing-table guard.
PRE_JSON="$("$MP_PHP" "$APPLIER" introspect --portal-root "$CONFIG_PORTAL")" \
  || mp_die "database introspection failed"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
pre_field() { printf '%s' "$PRE_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);$k=$argv[1];echo is_bool($j[$k]??null)?($j[$k]?"true":"false"):(string)($j[$k]??"");' "$1"; }
PRE_EXISTS="$(pre_field table_exists)"
PRE_SCHEMA_OK="$(pre_field schema_ok)"
PRE_ROWS="$(pre_field row_count)"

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

if [[ "$PRE_EXISTS" == "true" ]]; then
  # Idempotent retry ONLY when the schema is exact, the table is empty, AND a matching receipt exists.
  if [[ "$PRE_SCHEMA_OK" == "true" && "$PRE_ROWS" == "0" ]] && RECEIPT="$(find_matching_receipt)"; then
    mp_log "MIGRATION ALREADY APPLIED: $TABLE exists with the exact schema, is empty, and has a matching receipt."
    mp_log "  receipt: $(basename "$RECEIPT")"
    exit 0
  fi
  mp_die "REFUSED: table $TABLE already exists but does not match the expected empty pinned schema with a matching receipt — manual review required"
fi

# ── Verified logical backup BEFORE the first apply (fail-closed if it cannot be created + verified). ──────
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

# ── Apply the pinned additive DDL, then verify the resulting schema is exact + empty. ────────────────────
APPLY_JSON="$("$MP_PHP" "$APPLIER" apply --portal-root "$CONFIG_PORTAL" --migration-file "$PAYLOAD")" \
  || mp_die "migration apply failed — the verified backup is preserved at $(basename "$BACKUP_FILE")"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
apply_ok="$(printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo ($j["ok"]??false)?"true":"false";')"
# shellcheck disable=SC2016  # single-quoted PHP code (PHP variables, not shell) passed to php -r
apply_rows="$(printf '%s' "$APPLY_JSON" | "$MP_PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo (string)($j["row_count"]??"");')"
if [[ "$apply_ok" != "true" || "$apply_rows" != "0" ]]; then
  mp_die "migration verification failed after apply — the verified backup is preserved at $(basename "$BACKUP_FILE"); manual review required"
fi

# ── Bounded receipt OUTSIDE public_html. No credentials, connection string, SQL body, or config. ─────────
RECEIPT_FILE="$MP_BACKUP_ROOT/milepost-migration-receipt-$TS-$TARGET_SHA.json"
umask 077
cat > "$RECEIPT_FILE" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "$MIG_ID",
  "table": "$TABLE",
  "checksum": "$(mpm_field "$MIG_ID" exec_sha256)",
  "targetSha": "$TARGET_SHA",
  "appliedAtUtc": "$TS",
  "backupFile": "$(basename "$BACKUP_FILE")",
  "backupSha256": "$BACKUP_SHA",
  "verification": "ok"
}
JSON
chmod 0600 "$RECEIPT_FILE" 2>/dev/null || true

mp_log "MIGRATION APPLIED: $TABLE created (additive; zero rows), schema verified exact."
mp_log "  receipt: $(basename "$RECEIPT_FILE")"
exit 0
