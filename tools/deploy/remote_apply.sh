#!/usr/bin/env bash
# Milepost deploy — remote audit / apply (Phase 1E). Runs on the HostGator side (invoked by the restricted
# receiver), and locally in the test harness against temporary directories with stubbed commands.
#
#   remote_apply.sh <audit|deploy> <archive.tar.gz>
#
# Configuration comes ONLY from the environment (the receiver / harness sets these to APPROVED roots):
#   MP_PORTAL_ROOT   live portal application root (…/webapp/portal)   [required]
#   MP_BACKUP_ROOT   backup root OUTSIDE public_html                   [required]
#   MP_STATE_FILE    current-commit state file OUTSIDE public_html     [required]
#   MP_BASE_URL      Milepost base URL for HTTP acceptance             [deploy]
#   MP_LOCK_FILE     deployment lock path                              [default: $MP_BACKUP_ROOT/.mp-deploy.lock]
#   MP_HTTP_CHECK    acceptance command: "<cmd> <url>" exit 0 = healthy [default: curl-based]
#   MP_PHP           php binary                                        [default: php]
#
# NEVER edits config.php, enables a flag, runs SQL/migrations, uploads installers, or touches endpoints.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

MODE="${1:-}"; ARCHIVE="${2:-}"
case "$MODE" in audit|deploy) : ;; *) mp_die "mode must be audit or deploy (got '$MODE')" ;; esac
[[ -f "$ARCHIVE" ]] || mp_die "archive not found: $ARCHIVE"
: "${MP_PORTAL_ROOT:?MP_PORTAL_ROOT required}"
: "${MP_BACKUP_ROOT:?MP_BACKUP_ROOT required}"
: "${MP_STATE_FILE:?MP_STATE_FILE required}"
MP_LOCK_FILE="${MP_LOCK_FILE:-$MP_BACKUP_ROOT/.mp-deploy.lock}"
MP_PHP="${MP_PHP:-php}"

[[ -d "$MP_PORTAL_ROOT" ]] || mp_die "approved portal root does not exist: $MP_PORTAL_ROOT"
[[ -d "$MP_BACKUP_ROOT" ]] || mp_die "approved backup root does not exist: $MP_BACKUP_ROOT"
# The backup root must NOT be inside the portal root (backups live outside public_html).
case "$MP_BACKUP_ROOT/" in "$MP_PORTAL_ROOT"/*) mp_die "backup root must be OUTSIDE the portal root" ;; esac

CONFIG_PHP="$MP_PORTAL_ROOT/config/config.php"

# --- extract + verify the archive (both modes) ----------------------------------------------------
STAGING="$(mktemp -d)"
CLEANUP_DIRS=("$STAGING")
# The EXIT trap must NEVER change the script's exit status: disable errexit inside it, ignore rm failures,
# and always return 0 (a failing rm in an EXIT trap under `set -e` would otherwise clobber a clean exit 0).
cleanup() { set +e; local d; for d in "${CLEANUP_DIRS[@]:-}"; do [[ -n "${d:-}" && -e "$d" ]] && rm -rf "$d" 2>/dev/null; done; return 0; }
trap cleanup EXIT

tar -xzf "$ARCHIVE" -C "$STAGING" || mp_die "archive extraction failed"
META="$STAGING/manifests/release-metadata.json"
CHANGED="$STAGING/manifests/changed.tsv"
DELETIONS="$STAGING/manifests/deletions.tsv"
BASELINE="$STAGING/manifests/baseline.tsv"
FILES="$STAGING/files"
[[ -f "$META" && -f "$CHANGED" && -f "$BASELINE" ]] || mp_die "archive is missing required manifests"
[[ -f "$DELETIONS" ]] || : > "$DELETIONS"
[[ -d "$FILES" ]] || mkdir -p "$FILES"

TGT_SHA="$(grep -oE '"targetSha": *"[0-9a-f]{40}"' "$META" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
CUR_SHA="$(grep -oE '"expectedCurrentSha": *"[0-9a-f]{40}"' "$META" | grep -oE '[0-9a-f]{40}' | head -1 || true)"
mp_require_sha "$TGT_SHA"; mp_require_sha "$CUR_SHA"

mp_reject_nonregular_files "$STAGING"
mp_verify_changed_manifest "$CHANGED" "$FILES"
mp_verify_deletions_manifest "$DELETIONS"

# config.php must exist but is never read/printed — only its sha256 is observed.
[[ -f "$CONFIG_PHP" ]] || mp_die "production config.php not found (expected at $CONFIG_PHP)"
CONFIG_SHA_BEFORE="$(mp_sha256 "$CONFIG_PHP")"

# Compare the deployable live tree against the baseline manifest.
# Emits: MISSING <path> | MISMATCH <path> | UNEXPECTED <path>. Returns count of discrepancies.
compare_baseline_to_live() {
  local disc=0 path sha size live app
  # missing / mismatched
  while IFS=$'\t' read -r path sha size; do
    [[ -n "$path" ]] || continue
    live="$MP_PORTAL_ROOT/$path"
    if [[ ! -f "$live" ]]; then mp_log "MISSING    $path"; disc=$((disc+1));
    elif [[ "$(mp_sha256 "$live")" != "$sha" ]]; then mp_log "MISMATCH   $path"; disc=$((disc+1)); fi
  done < "$BASELINE"
  # unexpected deployable files present live but not in the baseline
  local d
  for d in lib public resources cron; do
    [[ -d "$MP_PORTAL_ROOT/$d" ]] || continue
    while IFS= read -r -d '' live; do
      app="${live#"$MP_PORTAL_ROOT"/}"
      grep -qxF -- "$app" <(cut -f1 "$BASELINE") || { mp_log "UNEXPECTED $app"; disc=$((disc+1)); }
    done < <(find "$MP_PORTAL_ROOT/$d" -type f -print0 2>/dev/null || true)
  done
  return "$disc"
}

# --- LOCK ------------------------------------------------------------------------------------------
acquire_lock() {
  if mkdir "$MP_LOCK_FILE" 2>/dev/null; then LOCK_HELD=1; CLEANUP_DIRS+=("$MP_LOCK_FILE"); return 0; fi
  mp_die "deployment lock is held ($MP_LOCK_FILE) — another deploy is in progress"
}
release_lock() { [[ "${LOCK_HELD:-0}" == "1" ]] && rmdir "$MP_LOCK_FILE" 2>/dev/null || true; LOCK_HELD=0; }

# =========================== AUDIT (read-only) ====================================================
if [[ "$MODE" == "audit" ]]; then
  mp_log "AUDIT target=$TGT_SHA expected_current=$CUR_SHA portal=$MP_PORTAL_ROOT"
  for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done
  acquire_lock
  set +e; compare_baseline_to_live; DISC=$?; set -e
  mp_log "config.php present; sha256=$CONFIG_SHA_BEFORE; untouched=true"
  if [[ ! -f "$MP_STATE_FILE" ]]; then
    mp_log "state file absent: baseline initialization AVAILABLE (not performed in audit mode)"
  else
    STATE_SHA="$(grep -oE '[0-9a-f]{40}' "$MP_STATE_FILE" | head -1 || true)"
    if [[ "$STATE_SHA" == "$CUR_SHA" ]]; then mp_log "state matches expected_current ($CUR_SHA)";
    else mp_log "state MISMATCH: state=$STATE_SHA expected_current=$CUR_SHA"; DISC=$((DISC+1)); fi
  fi
  release_lock
  if [[ "$DISC" -eq 0 ]]; then mp_log "AUDIT OK: live deployable tree matches expected_current baseline"; exit 0;
  else mp_die "AUDIT found $DISC discrepancy/discrepancies (see log)"; fi
fi

# =========================== DEPLOY ================================================================
: "${MP_BASE_URL:?MP_BASE_URL required for deploy}"
mp_log "DEPLOY target=$TGT_SHA expected_current=$CUR_SHA portal=$MP_PORTAL_ROOT"
for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done

# Baseline/state gate: state must equal expected_current, OR (no state) live must match baseline exactly.
if [[ -f "$MP_STATE_FILE" ]]; then
  STATE_SHA="$(grep -oE '[0-9a-f]{40}' "$MP_STATE_FILE" | head -1 || true)"
  [[ "$STATE_SHA" == "$CUR_SHA" ]] || mp_die "deploy refused: state ($STATE_SHA) != expected_current ($CUR_SHA)"
else
  set +e; compare_baseline_to_live; DISC=$?; set -e
  [[ "$DISC" -eq 0 ]] || mp_die "deploy refused: no state file and live tree does not match the expected_current baseline ($DISC discrepancies)"
  mp_log "no state file; live matches baseline -> bootstrap accepted"
fi

# php -l every changed PHP file BEFORE touching anything live.
while IFS=$'\t' read -r path _sha _size; do
  [[ "$path" == *.php ]] || continue
  "$MP_PHP" -l "$FILES/$path" >/dev/null 2>&1 || mp_die "php -l failed for changed file: $path"
done < "$CHANGED"

acquire_lock

TS="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_DIR="$MP_BACKUP_ROOT/milepost-backup-$TS-$TGT_SHA"
mkdir -p "$BACKUP_DIR/replaced" "$BACKUP_DIR/deleted"
CREATED_LIST="$BACKUP_DIR/created.list"; : > "$CREATED_LIST"
DEPLOY_APPLIED=0

rollback() {
  mp_err "ROLLBACK: restoring live portal from $BACKUP_DIR"
  local p src
  # restore replaced files
  if [[ -d "$BACKUP_DIR/replaced" ]]; then
    while IFS= read -r -d '' src; do
      p="${src#"$BACKUP_DIR"/replaced/}"; cp -f "$src" "$MP_PORTAL_ROOT/$p" 2>/dev/null || true
    done < <(find "$BACKUP_DIR/replaced" -type f -print0 2>/dev/null || true)
  fi
  # restore deleted files
  if [[ -d "$BACKUP_DIR/deleted" ]]; then
    while IFS= read -r -d '' src; do
      p="${src#"$BACKUP_DIR"/deleted/}"; mkdir -p "$(dirname "$MP_PORTAL_ROOT/$p")"; cp -f "$src" "$MP_PORTAL_ROOT/$p" 2>/dev/null || true
    done < <(find "$BACKUP_DIR/deleted" -type f -print0 2>/dev/null || true)
  fi
  # remove newly created files
  if [[ -f "$CREATED_LIST" ]]; then
    while IFS= read -r p; do [[ -n "$p" ]] && rm -f "$MP_PORTAL_ROOT/$p"; done < "$CREATED_LIST"
  fi
}
fail_deploy() { local msg="$1"; [[ "$DEPLOY_APPLIED" == "1" ]] && rollback; release_lock; mp_die "$msg"; }

# 1. Back up files that will be replaced or deleted; record newly created ones.
while IFS=$'\t' read -r path _sha _size; do
  [[ -n "$path" ]] || continue
  live="$MP_PORTAL_ROOT/$path"
  if [[ -f "$live" ]]; then
    mkdir -p "$(dirname "$BACKUP_DIR/replaced/$path")"; cp -p "$live" "$BACKUP_DIR/replaced/$path"
  else
    printf '%s\n' "$path" >> "$CREATED_LIST"
  fi
done < "$CHANGED"
while IFS= read -r path; do
  [[ -n "$path" ]] || continue
  live="$MP_PORTAL_ROOT/$path"
  [[ -f "$live" ]] && { mkdir -p "$(dirname "$BACKUP_DIR/deleted/$path")"; cp -p "$live" "$BACKUP_DIR/deleted/$path"; }
done < "$DELETIONS"

DEPLOY_APPLIED=1   # from here, any failure triggers rollback

# 2. Apply changed files via temp sibling + atomic rename (preserving mode of an existing file).
while IFS=$'\t' read -r path _sha _size; do
  [[ -n "$path" ]] || continue
  live="$MP_PORTAL_ROOT/$path"; src="$FILES/$path"; d="$(dirname "$live")"
  mkdir -p "$d" || fail_deploy "cannot create dir $d"
  tmp="$live.mp-tmp.$$"
  cp "$src" "$tmp" || fail_deploy "copy failed for $path"
  if [[ -f "$live" ]]; then chmod --reference="$live" "$tmp" 2>/dev/null || true; fi
  mv -f "$tmp" "$live" || fail_deploy "rename-into-place failed for $path"
  [[ "$(mp_sha256 "$live")" == "$_sha" ]] || fail_deploy "post-write sha mismatch for $path"
done < "$CHANGED"

# 3. Explicitly manifested deletions only.
while IFS= read -r path; do
  [[ -n "$path" ]] || continue
  rm -f "$MP_PORTAL_ROOT/$path" || fail_deploy "deletion failed for $path"
done < "$DELETIONS"

# 4. config.php must be byte-identical to before.
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed during deploy (must be byte-identical)"

# 5. HTTP acceptance.
if [[ -n "${MP_HTTP_CHECK:-}" ]]; then
  # shellcheck disable=SC2086
  $MP_HTTP_CHECK "$MP_BASE_URL" || fail_deploy "HTTP acceptance failed for $MP_BASE_URL"
else
  code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 30 "$MP_BASE_URL" || echo 000)"
  [[ "$code" == "200" || "$code" == "302" || "$code" == "301" ]] || fail_deploy "HTTP acceptance got $code from $MP_BASE_URL"
fi

# 5b. config.php must STILL be byte-identical after acceptance (nothing in the deploy may ever touch it).
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed during deploy/acceptance (must be byte-identical)"

# 6. Receipt + new state (outside public_html). Backup + receipt are RETAINED on success.
RECEIPT="$BACKUP_DIR/deploy-receipt.json"
cat > "$RECEIPT" <<JSON
{ "kind": "milepost-deploy-receipt", "targetSha": "$TGT_SHA", "expectedCurrentSha": "$CUR_SHA",
  "appliedAtUtc": "$(date -u +%Y-%m-%dT%H:%M:%SZ)", "changed": $(wc -l < "$CHANGED" | tr -d ' '),
  "deleted": $(wc -l < "$DELETIONS" | tr -d ' '), "configSha256": "$CONFIG_SHA_BEFORE",
  "backupDir": "$BACKUP_DIR" }
JSON
printf '%s\n' "$TGT_SHA" > "$MP_STATE_FILE"

release_lock
mp_log "DEPLOY OK: now at $TGT_SHA. backup=$BACKUP_DIR receipt=$RECEIPT"
exit 0
