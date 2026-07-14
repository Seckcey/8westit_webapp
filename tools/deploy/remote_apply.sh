#!/usr/bin/env bash
# Milepost deploy — remote audit / apply (Phase 1E). Runs on the HostGator side (invoked by the restricted
# receiver), and locally in the test harness against temporary directories with stubbed commands.
#
#   remote_apply.sh <audit|deploy> <archive.tar.gz>
#
# Configuration comes ONLY from the environment (the receiver / harness sets these to APPROVED roots):
#   MP_PORTAL_ROOT        live portal application root (…/webapp/portal)        [required]
#   MP_PUBLIC_HTML_ROOT   canonical public_html root (backups/state live OUTSIDE it) [required]
#   MP_BACKUP_ROOT        backup root OUTSIDE public_html                        [required]
#   MP_STATE_FILE         current-commit state file OUTSIDE public_html          [required]
#   MP_BASE_URL           Milepost HTTPS base URL for acceptance                 [deploy]
#   MP_ACCEPT_PATH        defined portal route to probe (default /login.php)     [optional]
#   MP_LOCK_FILE          deployment lock path      [default: $MP_BACKUP_ROOT/.mp-deploy.lock]
#   MP_HTTP_CHECK         server-side acceptance override "<cmd>" (test config only)
#   MP_PHP                php binary                 [default: php]
#   MP_MAX_ARCHIVE_BYTES  compressed archive ceiling [default 25 MiB, hard cap 100 MiB]
#
# NEVER edits config.php, enables a flag, runs SQL/migrations, uploads installers, or touches endpoints.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

MODE="${1:-}"; ARCHIVE="${2:-}"
case "$MODE" in audit|deploy) : ;; *) mp_die "mode must be audit or deploy (got '$MODE')" ;; esac
[[ -f "$ARCHIVE" ]] || mp_die "archive not found: $ARCHIVE"
: "${MP_PORTAL_ROOT:?MP_PORTAL_ROOT required}"
: "${MP_PUBLIC_HTML_ROOT:?MP_PUBLIC_HTML_ROOT required}"
: "${MP_BACKUP_ROOT:?MP_BACKUP_ROOT required}"
: "${MP_STATE_FILE:?MP_STATE_FILE required}"
MP_LOCK_FILE="${MP_LOCK_FILE:-$MP_BACKUP_ROOT/.mp-deploy.lock}"
MP_PHP="${MP_PHP:-php}"

# --- C6: canonicalize every root and enforce containment ------------------------------------------
[[ -d "$MP_PORTAL_ROOT" ]]      || mp_die "approved portal root does not exist: $MP_PORTAL_ROOT"
[[ -d "$MP_BACKUP_ROOT" ]]      || mp_die "approved backup root does not exist: $MP_BACKUP_ROOT"
[[ -d "$MP_PUBLIC_HTML_ROOT" ]] || mp_die "approved public_html root does not exist: $MP_PUBLIC_HTML_ROOT"

PORTAL_C="$(mp_canon "$MP_PORTAL_ROOT")"
PUBLIC_C="$(mp_canon "$MP_PUBLIC_HTML_ROOT")"
BACKUP_C="$(mp_canon "$MP_BACKUP_ROOT")"
STATE_C="$(mp_canon "$MP_STATE_FILE")"
STATE_PARENT_C="$(mp_canon "$(dirname "$MP_STATE_FILE")")"
LOCK_C="$(mp_canon "$MP_LOCK_FILE")"

# The portal must live under public_html (the approved layout: public_html/8westit/webapp/portal).
mp_path_under "$PORTAL_C" "$PUBLIC_C" || mp_die "portal root is not under the public_html root"
# Backups, state, and the lock must live OUTSIDE public_html AND outside the portal tree, and their
# canonical (symlink-resolved) forms must not point back into either — this is what stops a symlink from
# redirecting a backup/state/lock write into the served web tree.
for pair in "backup:$BACKUP_C" "state:$STATE_C" "state-parent:$STATE_PARENT_C" "lock:$LOCK_C"; do
  name="${pair%%:*}"; p="${pair#*:}"
  mp_path_under "$p" "$PUBLIC_C" && mp_die "$name path resolves inside public_html: $p"
  mp_path_under "$p" "$PORTAL_C" && mp_die "$name path resolves inside the portal tree: $p"
done
# The deploy tooling install itself must not sit inside the portal tree (else a payload could rewrite it).
HERE_C="$(mp_canon "$HERE")"
mp_path_under "$HERE_C" "$PORTAL_C" && mp_die "deploy tooling must not live inside the portal tree"

CONFIG_PHP="$MP_PORTAL_ROOT/config/config.php"

# --- C1: inspect + safely extract the archive (both modes) ----------------------------------------
STAGING="$(mktemp -d)"
CLEANUP_DIRS=("$STAGING")
LOCK_HELD=0
DEPLOY_STARTED=0
ABORTING=0
CUR_TMP=""

# The EXIT trap must NEVER change the script's exit status: disable errexit, ignore rm failures, return 0.
cleanup() { set +e; local d; for d in "${CLEANUP_DIRS[@]:-}"; do [[ -n "${d:-}" && -e "$d" ]] && rm -rf "$d" 2>/dev/null; done; return 0; }
trap cleanup EXIT

mp_inspect_and_extract_archive "$ARCHIVE" "$STAGING"

META="$STAGING/manifests/release-metadata.json"
CHANGED="$STAGING/manifests/changed.tsv"
DELETIONS="$STAGING/manifests/deletions.tsv"
BASELINE="$STAGING/manifests/baseline.tsv"
FILES="$STAGING/files"
[[ -f "$META" && -f "$CHANGED" && -f "$BASELINE" ]] || mp_die "archive is missing required manifests"
[[ -f "$DELETIONS" ]] || : > "$DELETIONS"
[[ -d "$FILES" ]] || mkdir -p "$FILES"

# Manifest structural validation first (so counts below are trustworthy).
mp_verify_changed_manifest "$CHANGED" "$FILES"
mp_verify_deletions_manifest "$DELETIONS"

# --- C5: strict metadata validation (kind/schema/keys/types/SHAs/counts) --------------------------
command -v "$MP_PHP" >/dev/null 2>&1 || mp_die "php is required: $MP_PHP"
CHANGED_N=$(wc -l < "$CHANGED" | tr -d ' ')
DELETED_N=$(wc -l < "$DELETIONS" | tr -d ' ')
BASELINE_N=$(wc -l < "$BASELINE" | tr -d ' ')
META_OUT="$("$MP_PHP" "$HERE/validate_release_metadata.php" "$META" "$CHANGED_N" "$DELETED_N" "$BASELINE_N")" \
  || mp_die "release metadata failed strict validation"
TGT_SHA="${META_OUT%% *}"; CUR_SHA="${META_OUT##* }"
mp_require_sha "$TGT_SHA"; mp_require_sha "$CUR_SHA"

# config.php must exist but is never read/printed — only its sha256 is observed.
[[ -f "$CONFIG_PHP" ]] || mp_die "production config.php not found (expected at $CONFIG_PHP)"
[[ -L "$CONFIG_PHP" ]] && mp_die "config.php is a symlink; refusing"
CONFIG_SHA_BEFORE="$(mp_sha256 "$CONFIG_PHP")"

# Compare the deployable live tree against the baseline manifest. Sets MP_DISC (count) and returns 0 —
# the count is NEVER encoded in an exit status (a count > 255 would otherwise wrap to a false success).
compare_baseline_to_live() {
  MP_DISC=0
  local path sha size live app d
  while IFS=$'\t' read -r path sha size; do
    [[ -n "$path" ]] || continue
    live="$MP_PORTAL_ROOT/$path"
    if [[ ! -f "$live" ]]; then mp_log "MISSING    $path"; MP_DISC=$((MP_DISC+1));
    elif [[ "$(mp_sha256 "$live")" != "$sha" ]]; then mp_log "MISMATCH   $path"; MP_DISC=$((MP_DISC+1)); fi
  done < "$BASELINE"
  for d in lib public resources cron; do
    [[ -d "$MP_PORTAL_ROOT/$d" ]] || continue
    while IFS= read -r -d '' live; do
      app="${live#"$MP_PORTAL_ROOT"/}"
      grep -qxF -- "$app" <(cut -f1 "$BASELINE") || { mp_log "UNEXPECTED $app"; MP_DISC=$((MP_DISC+1)); }
    done < <(find "$MP_PORTAL_ROOT/$d" -type f -print0 2>/dev/null || true)
  done
  return 0
}

# --- LOCK -----------------------------------------------------------------------------------------
acquire_lock() {
  if mkdir "$MP_LOCK_FILE" 2>/dev/null; then LOCK_HELD=1; CLEANUP_DIRS+=("$MP_LOCK_FILE"); return 0; fi
  mp_die "deployment lock is held ($MP_LOCK_FILE) — another deploy is in progress"
}
release_lock() { [[ "${LOCK_HELD:-0}" == "1" ]] && rmdir "$MP_LOCK_FILE" 2>/dev/null; LOCK_HELD=0; return 0; }

# =========================== AUDIT (read-only) ====================================================
if [[ "$MODE" == "audit" ]]; then
  mp_log "AUDIT target=$TGT_SHA expected_current=$CUR_SHA portal=$MP_PORTAL_ROOT"
  for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done
  acquire_lock
  compare_baseline_to_live
  DISC=$MP_DISC
  mp_log "config.php present; sha256=$CONFIG_SHA_BEFORE; untouched=true"
  if [[ ! -f "$MP_STATE_FILE" ]]; then
    mp_log "state file absent: baseline initialization AVAILABLE (not performed in audit mode)"
  else
    STATE_SHA="$(mp_read_state_file "$MP_STATE_FILE")"
    if [[ "$STATE_SHA" == "$CUR_SHA" ]]; then mp_log "state matches expected_current ($CUR_SHA)";
    else mp_log "state MISMATCH: state=$STATE_SHA expected_current=$CUR_SHA"; DISC=$((DISC+1)); fi
  fi
  release_lock
  if [[ "$DISC" -eq 0 ]]; then mp_log "AUDIT OK: live deployable tree matches expected_current baseline"; exit 0;
  else mp_die "AUDIT found $DISC discrepancy/discrepancies (see log)"; fi
fi

# =========================== DEPLOY ================================================================
: "${MP_BASE_URL:?MP_BASE_URL required for deploy}"
mp_validate_https_base_url "$MP_BASE_URL"                 # C8: HTTPS, no creds/query/fragment
ACCEPT_PATH="${MP_ACCEPT_PATH:-/login.php}"
[[ "$ACCEPT_PATH" == /* ]] || mp_die "MP_ACCEPT_PATH must be an absolute path beginning with /"
[[ "$ACCEPT_PATH" != *[$' \t\n\r']* ]] || mp_die "MP_ACCEPT_PATH must not contain whitespace"
ACCEPT_URL="${MP_BASE_URL%/}$ACCEPT_PATH"

mp_log "DEPLOY target=$TGT_SHA expected_current=$CUR_SHA portal=$MP_PORTAL_ROOT"
for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done

# C3 step 1: validate changed PHP locally in staging BEFORE taking the lock or touching anything live.
while IFS=$'\t' read -r path _sha _size; do
  [[ "$path" == *.php ]] || continue
  "$MP_PHP" -l "$FILES/$path" >/dev/null 2>&1 || mp_die "php -l failed for changed file: $path"
done < "$CHANGED"

# C3 step 2: acquire the exclusive lock BEFORE the state/baseline gate (race-free).
acquire_lock

# C3 steps 3-6: while holding the lock, strictly validate the state file AND compare the whole live tree
# to the baseline. When state exists, BOTH must agree. When no state exists, bootstrap only if the live
# baseline is exact.
if [[ -f "$MP_STATE_FILE" ]]; then
  STATE_SHA="$(mp_read_state_file "$MP_STATE_FILE")"
  [[ "$STATE_SHA" == "$CUR_SHA" ]] || { release_lock; mp_die "deploy refused: state ($STATE_SHA) != expected_current ($CUR_SHA)"; }
  compare_baseline_to_live
  [[ "$MP_DISC" -eq 0 ]] || { release_lock; mp_die "deploy refused: state matches but the live tree drifted from the expected_current baseline ($MP_DISC discrepancies)"; }
else
  compare_baseline_to_live
  [[ "$MP_DISC" -eq 0 ]] || { release_lock; mp_die "deploy refused: no state file and the live tree does not match the expected_current baseline ($MP_DISC discrepancies)"; }
  mp_log "no state file; live matches baseline -> bootstrap accepted"
fi

# C4: collision-resistant backup directory (mktemp refuses to reuse an existing path).
TS="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_DIR="$(mktemp -d "$MP_BACKUP_ROOT/milepost-backup-$TS-$TGT_SHA.XXXXXX")" \
  || { release_lock; mp_die "could not create a unique backup directory under $MP_BACKUP_ROOT"; }
mkdir -p "$BACKUP_DIR/replaced" "$BACKUP_DIR/deleted"
CREATED_LIST="$BACKUP_DIR/created.list"; : > "$CREATED_LIST"

# C4: preserve the prior state so rollback can restore it (or remove a newly-created one).
STATE_EXISTED=0
if [[ -f "$MP_STATE_FILE" ]]; then cp -p "$MP_STATE_FILE" "$BACKUP_DIR/state.prev"; STATE_EXISTED=1; fi

restore_state() {
  if [[ "$STATE_EXISTED" == "1" && -f "$BACKUP_DIR/state.prev" ]]; then
    local t="$MP_STATE_FILE.mp-tmp.$$"; cp -p "$BACKUP_DIR/state.prev" "$t" 2>/dev/null && mv -f "$t" "$MP_STATE_FILE" 2>/dev/null || true
  elif [[ "$STATE_EXISTED" == "0" ]]; then
    rm -f "$MP_STATE_FILE" 2>/dev/null || true          # it was created by this deploy; remove it
  fi
}

rollback() {
  mp_err "ROLLBACK: restoring live portal from $BACKUP_DIR"
  local p src
  # remove any half-written temp sibling from the interrupted write
  [[ -n "${CUR_TMP:-}" && -e "${CUR_TMP:-/nonexistent}" ]] && rm -f "$CUR_TMP" 2>/dev/null || true
  if [[ -d "$BACKUP_DIR/replaced" ]]; then
    while IFS= read -r -d '' src; do
      p="${src#"$BACKUP_DIR"/replaced/}"; mkdir -p "$(dirname "$MP_PORTAL_ROOT/$p")"; cp -p "$src" "$MP_PORTAL_ROOT/$p" 2>/dev/null || true
    done < <(find "$BACKUP_DIR/replaced" -type f -print0 2>/dev/null || true)
  fi
  if [[ -d "$BACKUP_DIR/deleted" ]]; then
    while IFS= read -r -d '' src; do
      p="${src#"$BACKUP_DIR"/deleted/}"; mkdir -p "$(dirname "$MP_PORTAL_ROOT/$p")"; cp -p "$src" "$MP_PORTAL_ROOT/$p" 2>/dev/null || true
    done < <(find "$BACKUP_DIR/deleted" -type f -print0 2>/dev/null || true)
  fi
  if [[ -f "$CREATED_LIST" ]]; then
    while IFS= read -r p; do [[ -n "$p" ]] && rm -f "$MP_PORTAL_ROOT/$p"; done < "$CREATED_LIST"
  fi
  restore_state
}

# C4: single universal failure handler. Any unhandled ERR/INT/TERM after the lock is acquired rolls back
# (if mutation started), restores state, releases the lock, and preserves the failure status. Guarded
# against recursion; the handler removes itself first.
abort() { # [message]
  local rc=$?
  [[ "$ABORTING" == "1" ]] && return
  ABORTING=1
  set +e
  trap - ERR INT TERM
  [[ -n "${1:-}" ]] && mp_err "$1"
  [[ "$DEPLOY_STARTED" == "1" ]] && rollback
  release_lock
  (( rc == 0 )) && rc=1
  exit "$rc"
}
fail_deploy() { abort "$1"; }
trap 'abort "unexpected error during deploy"' ERR
trap 'abort "interrupted (INT)"'  INT
trap 'abort "terminated (TERM)"'  TERM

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

DEPLOY_STARTED=1   # from here, any failure triggers rollback

# 2. Apply changed files via temp sibling + atomic rename (preserving mode of an existing file).
while IFS=$'\t' read -r path _sha _size; do
  [[ -n "$path" ]] || continue
  live="$MP_PORTAL_ROOT/$path"; src="$FILES/$path"; d="$(dirname "$live")"
  mkdir -p "$d" || fail_deploy "cannot create dir $d"
  CUR_TMP="$live.mp-tmp.$$"
  cp "$src" "$CUR_TMP" || fail_deploy "copy failed for $path"
  if [[ -f "$live" ]]; then chmod --reference="$live" "$CUR_TMP" 2>/dev/null || true; fi
  mv -f "$CUR_TMP" "$live" || fail_deploy "rename-into-place failed for $path"
  CUR_TMP=""
  [[ "$(mp_sha256 "$live")" == "$_sha" ]] || fail_deploy "post-write sha mismatch for $path"
done < "$CHANGED"

# 3. Explicitly manifested deletions only.
while IFS= read -r path; do
  [[ -n "$path" ]] || continue
  rm -f "$MP_PORTAL_ROOT/$path" || fail_deploy "deletion failed for $path"
done < "$DELETIONS"

# 4. config.php must be byte-identical to before.
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed during deploy (must be byte-identical)"

# 5. HTTP acceptance against a DEFINED portal route (C8): HTTPS only, no redirects, no body/secrets logged.
if [[ -n "${MP_HTTP_CHECK:-}" ]]; then
  # shellcheck disable=SC2086
  $MP_HTTP_CHECK "$ACCEPT_URL" || fail_deploy "HTTP acceptance failed for $ACCEPT_URL"
else
  code="$(curl -sS -o /dev/null -w '%{http_code}' --proto '=https' --max-redirs 0 --max-time 20 "$ACCEPT_URL" || echo 000)"
  [[ "$code" == "200" ]] || fail_deploy "HTTP acceptance got $code from $ACCEPT_URL (expected 200, no redirects)"
fi

# 5b. config.php must STILL be byte-identical after acceptance (nothing in the deploy may ever touch it).
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed during deploy/acceptance (must be byte-identical)"

# 6. Receipt (atomic write) + new state (atomic sibling+rename). Backup + receipt RETAINED on success.
RECEIPT="$BACKUP_DIR/deploy-receipt.json"
RECEIPT_TMP="$RECEIPT.mp-tmp.$$"
cat > "$RECEIPT_TMP" <<JSON || fail_deploy "receipt write failed"
{ "kind": "milepost-deploy-receipt", "targetSha": "$TGT_SHA", "expectedCurrentSha": "$CUR_SHA",
  "appliedAtUtc": "$(date -u +%Y-%m-%dT%H:%M:%SZ)", "changed": $CHANGED_N,
  "deleted": $DELETED_N, "configSha256": "$CONFIG_SHA_BEFORE",
  "backupDir": "$BACKUP_DIR" }
JSON
mv -f "$RECEIPT_TMP" "$RECEIPT" || fail_deploy "receipt rename failed"

STATE_TMP="$MP_STATE_FILE.mp-tmp.$$"
printf '%s\n' "$TGT_SHA" > "$STATE_TMP" || fail_deploy "state write failed"
mv -f "$STATE_TMP" "$MP_STATE_FILE" || fail_deploy "state rename failed"

trap - ERR INT TERM
release_lock
mp_log "DEPLOY OK: now at $TGT_SHA. backup=$BACKUP_DIR receipt=$RECEIPT"
exit 0
