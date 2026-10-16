#!/usr/bin/env bash
# Milepost deploy — remote audit / adopt / apply (Phase 1E; EC2-retargeted in Phase 1E.2). Runs on the EC2
# production host (Ubuntu + Apache; invoked by the restricted receiver), and locally in the test harness
# against temporary directories.
#
#   remote_apply.sh <audit|adopt|deploy> <archive.tar.gz>
#
# Configuration comes ONLY from the environment (the receiver / harness sets these to APPROVED roots):
#   MP_PORTAL_ROOT        live EC2 application root (…/apps/milepost/current)     [required]
#   MP_DOCROOT            Apache DocumentRoot — must be exactly $MP_PORTAL_ROOT/public [required]
#   MP_BACKUP_ROOT        backup root OUTSIDE the application root                [required]
#   MP_STATE_FILE         current-commit state file OUTSIDE the application root  [required]
#   MP_BASE_URL           Milepost HTTPS base URL for acceptance                 [deploy]
#   MP_ACCEPT_PATH        defined portal route to probe (default /login.php)     [optional]
#   MP_RELOAD_CMD         PHP-runtime bounce, run after the tree switches live and BEFORE acceptance
#                         (default: sudo -n /usr/bin/systemctl reload apache2)   [optional; receiver.conf only]
#   MP_LOCK_FILE          deployment lock path      [default: $MP_BACKUP_ROOT/.mp-deploy.lock]
#   MP_PHP                php binary                 [default: php]
#   Resource caps (server-configurable, hard-ceilinged): MP_MAX_ARCHIVE_BYTES, MP_MAX_UNCOMPRESSED_BYTES,
#   MP_MAX_ARCHIVE_MEMBERS, MP_MAX_FILE_BYTES, MP_MAX_TOTAL_BYTES, MP_MAX_MANIFEST_BYTES.
#
#   MP_TEST_HTTP_CHECK    TEST-ONLY acceptance hook "<cmd>". The production receiver NEVER sets this; only
#                         the local harness may, to stub the HTTPS acceptance probe.
#
# MODES:
#   audit  — read-only. Compares the live deployable tree to the accepted baseline; changes nothing.
#   adopt  — first-EC2 bootstrap. Read-only w.r.t. the deployable tree + config; writes ONLY the external
#            state file, and only when NO state file exists AND the live tree matches the accepted baseline
#            EXACTLY (target must equal expected_current — a no-op release). A mismatch produces a
#            secret-free discrepancy report and writes nothing. It never reconciles, deletes, or deploys.
#   deploy — applies the delta; bootstraps state only when the live tree matches the baseline exactly.
#
# COLD PHASES (R2; only the root cold-window carrier, from its root-installed copy, inside its custody):
#   cold-prepare — the same archive/metadata/state/baseline/pilot gates under the carrier's token locks; writes
#                  the exact replace/create/delete plan. No mutation, no backup copy.
#   cold-apply   — after the carrier's cold closure: the exact changed leaves with the server-pinned target
#                  metadata contract; no runtime reload, acceptance probe, state write or lock release.
#   cold-commit  — after the carrier's acceptance: receipt and atomic state advance.
#   cold-inverse — the carrier's independent cold inverse: a leaf is restored (accepted current source, exact prior
#                  owner/group/mode) or removed only while it is still exactly the after-state this operation
#                  journaled (bytes, regular single-link file, target owner/group/mode, installed identity; a
#                  deleted leaf still absent); a leaf the apply never reached keeps its verified prior state; any
#                  other leaf is preserved (HOLD). Only the temp siblings this operation journaled before creating
#                  them are removed. A directory it created is removed only while it is still exactly the one
#                  journaled at its creation (identity, type, uid/gid/mode), unchanged and empty; any other
#                  directory, or one without that record, is preserved (HOLD). Before any leaf or directory is
#                  decided or acted on, its parent chain must be physical (no symlinked component, canonically
#                  inside the portal root); otherwise it is preserved (HOLD). The state is never rewritten.
#
# NEVER edits config.php, enables a flag, runs SQL/migrations, uploads installers, or touches endpoints.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

MODE="${1:-}"; ARCHIVE="${2:-}"
COLD=0
case "$MODE" in
  audit|adopt|deploy)
    # The ordinary path never inherits a cold-window contract, slot or test root.
    [[ -z "${MP_COLD_CURRENT_CONTRACT:-}${MP_COLD_TARGET_CONTRACT:-}${COLD_WINDOW_SLOT:-}${MP_COLD_TEST_ROOT:-}" ]] \
      || mp_die "cold-window values are refused on the ordinary path" ;;
  cold-prepare|cold-apply|cold-commit|cold-inverse) COLD=1 ;;
  *) mp_die "mode must be audit, adopt, deploy, or a carrier cold-* phase (got '$MODE')" ;;
esac
[[ -f "$ARCHIVE" ]] || mp_die "archive not found: $ARCHIVE"
if (( COLD )); then mp_cold_require_carrier "$HERE" "$ARCHIVE"; fi
: "${MP_PORTAL_ROOT:?MP_PORTAL_ROOT required}"
: "${MP_DOCROOT:?MP_DOCROOT required}"
: "${MP_BACKUP_ROOT:?MP_BACKUP_ROOT required}"
: "${MP_STATE_FILE:?MP_STATE_FILE required}"
MP_LOCK_FILE="${MP_LOCK_FILE:-$MP_BACKUP_ROOT/.mp-deploy.lock}"
MP_PHP="${MP_PHP:-php}"

# --- C6 / Phase 1E.2: fail-closed EC2 root validation --------------------------------------------
# The application root exists and is a real directory; the DocumentRoot is EXACTLY <app-root>/public;
# neither is a broad/critical/too-shallow path; and backups/state/lock/tooling all resolve OUTSIDE the
# application root (hence outside the served DocumentRoot, which is a child of the app root).
[[ -d "$MP_BACKUP_ROOT" ]] || mp_die "approved backup root does not exist: $MP_BACKUP_ROOT"
mp_validate_ec2_roots "$MP_PORTAL_ROOT" "$MP_DOCROOT" \
  "$MP_STATE_FILE" "$(dirname "$MP_STATE_FILE")" "$MP_BACKUP_ROOT" "$MP_LOCK_FILE" "$HERE"

CONFIG_PHP="$MP_PORTAL_ROOT/config/config.php"

# A deploy can replace the live SNMP pilot enforcement code. These fixed paths are derived from the
# approved production roots and intentionally cannot be overridden by receiver input.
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

# --- C1/C11: inspect + safely extract the archive (both modes) ------------------------------------
if (( COLD )); then STAGING="$(mktemp -d "$COLD_WINDOW_SLOT/staging.XXXXXX")"; else STAGING="$(mktemp -d)"; fi
CLEANUP_DIRS=("$STAGING")     # the LOCK is NOT in here (C16: only its owner may remove it)
LOCK_HELD=0
LOCK_TOKEN=""
PILOT_LOCK_HELD=0
PILOT_LOCK_TOKEN=""
DEPLOY_STARTED=0
POST_STATE=0
ABORTING=0
CUR_TMP=""

# EXIT trap: remove our private staging and release the lock ONLY if we still own it. Never changes the
# exit status (set +e, ignore rm failures, return 0).
# This function is invoked exclusively by the EXIT trap registered immediately below it.
# shellcheck disable=SC2329
cleanup() {
  set +e
  local d; for d in "${CLEANUP_DIRS[@]:-}"; do [[ -n "${d:-}" && -e "$d" ]] && rm -rf "$d" 2>/dev/null; done
  [[ "${PILOT_LOCK_HELD:-0}" == "1" ]] && mp_lock_release "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" "$PILOT_LOCK_TOKEN"
  [[ "${LOCK_HELD:-0}" == "1" ]] && mp_lock_release "$MP_LOCK_FILE" "$LOCK_TOKEN"
  return 0
}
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

# C11: manifest sizes bounded; C14: baseline validated as strictly as changed/deletions.
mp_check_manifest_sizes "$STAGING/manifests"
mp_verify_changed_manifest "$CHANGED" "$FILES"
mp_verify_deletions_manifest "$DELETIONS"
mp_verify_baseline_manifest "$BASELINE"
mp_check_changed_deleted_disjoint "$CHANGED" "$DELETIONS"

# C11: no staged file under files/ may be absent from the changed manifest (no unexpected payload).
while IFS= read -r -d '' f; do
  rel="${f#"$FILES"/}"
  grep -qxF -- "$rel" <(cut -f1 "$CHANGED") || mp_die "unexpected staged file not in the changed manifest: $rel"
done < <(find "$FILES" -type f -print0 2>/dev/null)

# --- C5: strict metadata validation (kind/schema/keys/types/SHAs/counts) --------------------------
command -v "$MP_PHP" >/dev/null 2>&1 || mp_die "php is required: $MP_PHP"
CHANGED_N=$(wc -l < "$CHANGED" | tr -d ' ')
DELETED_N=$(wc -l < "$DELETIONS" | tr -d ' ')
BASELINE_N=$(wc -l < "$BASELINE" | tr -d ' ')
META_OUT="$("$MP_PHP" "$HERE/validate_release_metadata.php" "$META" "$CHANGED_N" "$DELETED_N" "$BASELINE_N")" \
  || mp_die "release metadata failed strict validation"
TGT_SHA="${META_OUT%% *}"; CUR_SHA="${META_OUT##* }"
mp_require_sha "$TGT_SHA"; mp_require_sha "$CUR_SHA"

# --- C13: compare the deployable live tree against the baseline manifest, enumerating symlinks/special --
# Sets MP_DISC (count) and returns 0 — the count is NEVER encoded in an exit status (>255 would wrap).
compare_baseline_to_live() {
  MP_DISC=0
  local path sha size mode live app d top entry
  while IFS=$'\t' read -r path sha size mode; do
    [[ -n "$path" ]] || continue
    live="$MP_PORTAL_ROOT/$path"
    if mp_live_has_symlinked_component "$MP_PORTAL_ROOT" "$path"; then mp_log "SPECIAL    $path (symlinked component)"; MP_DISC=$((MP_DISC+1)); continue; fi
    if [[ -L "$live" ]]; then mp_log "SPECIAL    $path (symlink)"; MP_DISC=$((MP_DISC+1));
    elif [[ ! -e "$live" ]]; then mp_log "MISSING    $path"; MP_DISC=$((MP_DISC+1));
    elif [[ ! -f "$live" ]]; then mp_log "SPECIAL    $path (not a regular file)"; MP_DISC=$((MP_DISC+1));
    elif mp_is_hardlinked "$live"; then mp_log "SPECIAL    $path (hard-linked, link count > 1)"; MP_DISC=$((MP_DISC+1));
    elif [[ "$(mp_sha256 "$live")" != "$sha" ]]; then mp_log "MISMATCH   $path"; MP_DISC=$((MP_DISC+1));
    elif ! mp_live_mode_matches "$live" "$mode"; then mp_log "MISMATCH   $path (mode $(mp_file_mode "$live") != $(mp_mode_perms "$mode"))"; MP_DISC=$((MP_DISC+1));
    fi
  done < "$BASELINE"
  for d in lib public resources cron; do
    top="$MP_PORTAL_ROOT/$d"
    [[ -e "$top" || -L "$top" ]] || continue
    if [[ -L "$top" ]]; then mp_log "SPECIAL    $d (symlinked directory)"; MP_DISC=$((MP_DISC+1)); continue; fi
    [[ -d "$top" ]] || { mp_log "SPECIAL    $d (not a directory)"; MP_DISC=$((MP_DISC+1)); continue; }
    while IFS= read -r -d '' entry; do
      app="${entry#"$MP_PORTAL_ROOT"/}"
      if [[ -L "$entry" ]]; then mp_log "SPECIAL    $app (symlink)"; MP_DISC=$((MP_DISC+1));
      elif [[ -d "$entry" ]]; then :
      elif [[ -f "$entry" ]]; then
        if mp_is_hardlinked "$entry"; then mp_log "SPECIAL    $app (hard-linked, link count > 1)"; MP_DISC=$((MP_DISC+1));
        else grep -qxF -- "$app" <(cut -f1 "$BASELINE") || { mp_log "UNEXPECTED $app"; MP_DISC=$((MP_DISC+1)); }; fi
      else mp_log "SPECIAL    $app (special file)"; MP_DISC=$((MP_DISC+1)); fi
    done < <(find "$top" -mindepth 1 -print0 2>/dev/null || true)
  done
  return 0
}

# --- C16: lock (ownership token) ------------------------------------------------------------------
acquire_lock() { LOCK_TOKEN="$(mp_lock_acquire "$MP_LOCK_FILE")"; LOCK_HELD=1; }
release_lock() { [[ "${LOCK_HELD:-0}" == "1" ]] && mp_lock_release "$MP_LOCK_FILE" "$LOCK_TOKEN"; LOCK_HELD=0; return 0; }

# Same mkdir+owner contract as the PHP pilot controller, but with modes fixed before any token bytes are
# written. A foreign/stale directory is never removed or adopted.
acquire_pilot_lock() {
  local token
  if ! (umask 077; mkdir "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" 2>/dev/null); then
    mp_die "SNMP health pilot operation lock is held; deploy refused"
  fi
  token="lock-$$-$(mp_nonce)"
  if ! (umask 077; printf '%s\n' "$token" > "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner") \
     || ! chmod 0700 "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" \
     || ! chmod 0600 "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner"; then
    rm -f "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner" 2>/dev/null || true
    rmdir "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" 2>/dev/null || true
    mp_die "SNMP health pilot operation lock could not be secured; deploy refused"
  fi
  PILOT_LOCK_TOKEN="$token"
  PILOT_LOCK_HELD=1
}
release_pilot_lock() {
  [[ "${PILOT_LOCK_HELD:-0}" == "1" ]] \
    && mp_lock_release "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" "$PILOT_LOCK_TOKEN"
  PILOT_LOCK_HELD=0
  return 0
}
refuse_active_pilot_under_lock() {
  [[ "${PILOT_LOCK_HELD:-0}" == "1" ]] \
    || mp_die "internal error: SNMP pilot guard requires the operation lock"
  if [[ -e "$MP_SNMP_HEALTH_PILOT_STOP_MARKER" || -L "$MP_SNMP_HEALTH_PILOT_STOP_MARKER" ]]; then
    mp_die "deploy refused: SNMP health pilot stop is in progress; complete verified cleanup first"
  fi
  if [[ -e "$MP_SNMP_HEALTH_PILOT_WINDOW" || -L "$MP_SNMP_HEALTH_PILOT_WINDOW" ]]; then
    mp_die "deploy refused: SNMP health pilot window is present; stop the pilot and verify cleanup first"
  fi
}

# config.php is never read or printed — only its sha256 is observed. The snapshot MUST happen while
# this process owns the same server-side lock used by every approved config release. Taking it before
# the lock leaves a race where a config flip can land between the snapshot and deploy, after which a
# failed code deploy can restore the tree but cannot restore config.php.
CONFIG_SHA_BEFORE=""
snapshot_config_under_lock() {
  [[ "${LOCK_HELD:-0}" == "1" ]] || mp_die "internal error: config snapshot requires the deployment lock"
  [[ -f "$CONFIG_PHP" ]] || mp_die "production config.php not found (expected at $CONFIG_PHP)"
  [[ -L "$CONFIG_PHP" ]] && mp_die "config.php is a symlink; refusing"
  CONFIG_SHA_BEFORE="$(mp_sha256 "$CONFIG_PHP")"
}

# =========================== COLD (root carrier phases; R2) ========================================
# Fixed local phases inside the carrier's custody. No phase creates a backup copy, reloads a runtime, runs the
# acceptance probe, releases the carrier's token locks, or restores automatically on an error or signal: an
# unexpected failure leaves the exact partial state for the carrier to record as HOLD/UNKNOWN. The inverse source
# is the pinned accepted CURRENT source the carrier joined leaf-by-leaf to this live baseline.
cold_gates() { # the ordinary deploy gates, under the carrier's tokens instead of new locks
  mp_cold_verify_token "$MP_LOCK_FILE" "$MP_COLD_LOCK_TOKEN"
  mp_cold_verify_token "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" "$MP_COLD_PILOT_TOKEN"
  if [[ -e "$MP_SNMP_HEALTH_PILOT_STOP_MARKER" || -L "$MP_SNMP_HEALTH_PILOT_STOP_MARKER" ]]; then
    mp_die "cold refused: SNMP health pilot stop is in progress"
  fi
  if [[ -e "$MP_SNMP_HEALTH_PILOT_WINDOW" || -L "$MP_SNMP_HEALTH_PILOT_WINDOW" ]]; then
    mp_die "cold refused: SNMP health pilot window is present"
  fi
  [[ -f "$CONFIG_PHP" && ! -L "$CONFIG_PHP" ]] || mp_die "production config.php is missing or a symlink"
  [[ "$TGT_SHA" == "$MP_COLD_TARGET_SHA" && "$CUR_SHA" == "$MP_COLD_EXPECTED_CURRENT" ]] \
    || mp_die "cold refused: release metadata is not the permit-bound target/expected_current"
  if [[ -f "$MP_STATE_FILE" ]]; then
    [[ "$(mp_read_state_file "$MP_STATE_FILE")" == "$CUR_SHA" ]] || mp_die "cold refused: state != expected_current ($CUR_SHA)"
  fi
  compare_baseline_to_live
  [[ "$MP_DISC" -eq 0 ]] || mp_die "cold refused: the live tree drifted from the expected_current baseline ($MP_DISC discrepancies)"
}

# True when <file> is exactly one regular, single-link leaf with these bytes, owner:group (numeric ids or names) and
# permission bits and, when given, this physical dev:inode identity, unchanged while it was read.
cold_leaf_is() { # <file> <sha256> <owner:group> <perms> [dev:inode]
  local f="$1" seen id links ids names perms
  [[ -f "$f" && ! -L "$f" ]] || return 1
  seen="$(stat -c '%d:%i %h %u:%g %U:%G %a %s %Z' -- "$f")" || return 1
  read -r id links ids names perms _ <<<"$seen"
  [[ "$links" == 1 && ( "$ids" == "$3" || "$names" == "$3" ) && "$perms" == "$4" && ( -z "${5:-}" || "$id" == "$5" ) ]] \
    && [[ "$(mp_sha256 "$f")" == "$2" && "$(stat -c '%d:%i %h %u:%g %U:%G %a %s %Z' -- "$f")" == "$seen" ]]
}

cold_phase() {
  local plan="$COLD_WINDOW_SLOT/plan.tsv" inverse="$COLD_WINDOW_SLOT/inverse.tsv" prepared="$COLD_WINDOW_SLOT/prepare.env"
  local applied="$COLD_WINDOW_SLOT/apply.done" dirs="$COLD_WINDOW_SLOT/created-dirs.list"
  # Every temp sibling a cold phase creates is journaled here (portal-relative) BEFORE it exists, so the inverse
  # removes exactly those and never a foreign or unknown *.mp-tmp.* leaf. Each leaf effect is journaled here too,
  # BEFORE the rename or removal that makes it live: "leaf<TAB>path<TAB>dev:inode|deleted" from the apply and
  # "inverse<TAB>path<TAB>dev:inode|removed" from the inverse. A leaf without a record was never reached.
  # created-dirs.list holds each directory path the apply creates (before it exists), its creation record
  # "dir<TAB>path<TAB>dev:inode<TAB>type<TAB>uid:gid<TAB>mode" and the inverse's own "removed<TAB>path" (before rmdir).
  local temps="$COLD_WINDOW_SLOT/op-temps.list"
  local path sha size mode live op uid gid perms dperms cfg src rc=0 d t ident last kind recorded state target seen
  local rootcanon
  local -a created=()
  case "$MODE" in
    cold-prepare)
      [[ ! -e "$plan" ]] || mp_die "cold prepare already ran for this operation; it is never replayed"
      cold_gates
      while IFS=$'\t' read -r path _sha _size _mode; do
        [[ "$path" == *.php ]] || continue
        "$MP_PHP" -l "$FILES/$path" >/dev/null 2>&1 || mp_die "php -l failed for changed file: $path"
      done < "$CHANGED"
      : > "$plan.tmp"
      while IFS=$'\t' read -r path sha _size _mode; do
        [[ -n "$path" ]] || continue
        live="$(mp_safe_live_target "$MP_PORTAL_ROOT" "$path")"
        if [[ -f "$live" ]]; then
          printf 'replace\t%s\t%s\n' "$path" "$(mp_sha256 "$live")" >> "$plan.tmp"
        else
          printf 'create\t%s\t%s\n' "$path" "$sha" >> "$plan.tmp"
        fi
      done < "$CHANGED"
      while IFS= read -r path; do
        [[ -n "$path" ]] || continue
        live="$(mp_safe_live_target "$MP_PORTAL_ROOT" "$path")"
        if [[ -f "$live" ]]; then
          printf 'delete\t%s\t%s\n' "$path" "$(mp_sha256 "$live")" >> "$plan.tmp"
        fi
      done < "$DELETIONS"
      chmod 0600 -- "$plan.tmp" || mp_die "cold plan could not be protected"
      mv -f -- "$plan.tmp" "$plan" || mp_die "cold plan could not be committed"
      printf 'config_sha256=%s\nstate_existed=%s\ntarget=%s\nexpected_current=%s\n' "$(mp_sha256 "$CONFIG_PHP")" \
        "$([[ -f "$MP_STATE_FILE" ]] && echo 1 || echo 0)" "$TGT_SHA" "$CUR_SHA" > "$prepared"
      mp_log "COLD PREPARE OK: $(wc -l < "$plan" | tr -d ' ') planned leaves; no mutation, no backup copy"
      ;;
    cold-apply)
      [[ -f "$prepared" && -f "$plan" ]] || mp_die "cold apply without a prepared plan"
      [[ ! -e "$applied" ]] || mp_die "cold apply already ran for this operation; it is never replayed"
      cold_gates
      mp_cold_validate_inverse_map "$inverse" "$plan"
      cfg="$(sed -n 's/^config_sha256=//p' "$prepared")"
      [[ "$(mp_sha256 "$CONFIG_PHP")" == "$cfg" ]] || mp_die "config.php changed since cold prepare"
      while IFS=$'\t' read -r op path sha; do
        live="$MP_PORTAL_ROOT/$path"
        case "$op" in
          replace|delete) [[ -f "$live" && ! -L "$live" && "$(mp_sha256 "$live")" == "$sha" ]] || mp_die "cold apply: $path changed since prepare" ;;
          create) [[ ! -e "$live" && ! -L "$live" ]] || mp_die "cold apply: $path appeared since prepare" ;;
        esac
      done < "$plan"
      : > "$dirs"
      dperms="$(mp_contract_dir_perms "$MP_COLD_TARGET_CONTRACT")"
      while IFS=$'\t' read -r path sha size mode; do
        [[ -n "$path" ]] || continue
        live="$(mp_safe_live_target "$MP_PORTAL_ROOT" "$path")"
        mp_cold_make_parents "$MP_PORTAL_ROOT" "$path" "$dirs" "$MP_COLD_CODE_OWNER" "$MP_COLD_CODE_GROUP" "$dperms"
        perms="$(mp_contract_file_perms "$MP_COLD_TARGET_CONTRACT" "$mode")"
        CUR_TMP="$live.mp-tmp.$$"
        printf '%s\n' "$path.mp-tmp.$$" >> "$temps" || mp_die "cold temp journal could not be written for $path"
        install -o "$MP_COLD_CODE_OWNER" -g "$MP_COLD_CODE_GROUP" -m "0$perms" -- "$FILES/$path" "$CUR_TMP" \
          || mp_die "cold install failed for $path"
        ident="$(stat -c '%d:%i' -- "$CUR_TMP")" || mp_die "cold install identity unreadable for $path"
        printf 'leaf\t%s\t%s\n' "$path" "$ident" >> "$temps" || mp_die "cold leaf journal could not be written for $path"
        mv -f -- "$CUR_TMP" "$live" || mp_die "cold rename-into-place failed for $path"
        CUR_TMP=""
        [[ "$(mp_sha256 "$live")" == "$sha" ]] || mp_die "cold post-write sha mismatch for $path"
        [[ "$(mp_file_mode "$live")" == "$perms" ]] || mp_die "cold post-write mode mismatch for $path"
        ! mp_is_hardlinked "$live" || mp_die "cold written file is unexpectedly hard-linked: $path"
      done < "$CHANGED"
      while IFS= read -r path; do
        [[ -n "$path" ]] || continue
        printf 'leaf\t%s\tdeleted\n' "$path" >> "$temps" || mp_die "cold leaf journal could not be written for $path"
        rm -f -- "$MP_PORTAL_ROOT/$path" || mp_die "cold deletion failed for $path"
      done < "$DELETIONS"
      [[ "$(mp_sha256 "$CONFIG_PHP")" == "$cfg" ]] || mp_die "config.php changed during cold apply"
      printf 'applied_utc=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$applied"
      mp_log "COLD APPLY OK: target $TGT_SHA leaves in place; no reload, acceptance or state change"
      ;;
    cold-commit)
      [[ -f "$applied" ]] || mp_die "cold commit without a completed apply"
      mp_cold_verify_token "$MP_LOCK_FILE" "$MP_COLD_LOCK_TOKEN"
      mp_cold_verify_token "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" "$MP_COLD_PILOT_TOKEN"
      [[ "$TGT_SHA" == "$MP_COLD_TARGET_SHA" ]] || mp_die "cold commit: target differs from the permit"
      cfg="$(sed -n 's/^config_sha256=//p' "$prepared")"
      [[ "$(mp_sha256 "$CONFIG_PHP")" == "$cfg" ]] || mp_die "config.php changed before cold commit"
      while IFS=$'\t' read -r path sha size mode; do
        [[ -n "$path" ]] || continue
        live="$MP_PORTAL_ROOT/$path"
        [[ -f "$live" && ! -L "$live" && "$(mp_sha256 "$live")" == "$sha" ]] || mp_die "cold commit: $path is not the target leaf"
      done < "$CHANGED"
      while IFS= read -r path; do
        [[ -n "$path" ]] || continue
        [[ ! -e "$MP_PORTAL_ROOT/$path" && ! -L "$MP_PORTAL_ROOT/$path" ]] || mp_die "cold commit: deleted $path is present"
      done < "$DELETIONS"
      if [[ -f "$MP_STATE_FILE" ]]; then
        [[ "$(mp_read_state_file "$MP_STATE_FILE")" == "$CUR_SHA" ]] || mp_die "cold commit: state changed since prepare"
      fi
      RECEIPT="$MP_BACKUP_ROOT/milepost-cold-receipt-$(date -u +%Y%m%dT%H%M%SZ)-$COLD_WINDOW_OPERATION-$TGT_SHA.json"
      [[ ! -e "$RECEIPT" ]] || mp_die "cold receipt already exists"
      printf '{ "kind": "milepost-cold-deploy-receipt", "operationId": "%s", "targetSha": "%s", "expectedCurrentSha": "%s", "committedAtUtc": "%s", "changed": %s, "deleted": %s, "configSha256": "%s" }\n' \
        "$COLD_WINDOW_OPERATION" "$TGT_SHA" "$CUR_SHA" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$CHANGED_N" "$DELETED_N" "$cfg" > "$RECEIPT.mp-tmp.$$"
      mv -f -- "$RECEIPT.mp-tmp.$$" "$RECEIPT"
      STATE_TMP="$MP_STATE_FILE.mp-tmp.$$"
      printf '%s\n' "$TGT_SHA" > "$STATE_TMP"
      chown --reference="$(dirname -- "$MP_STATE_FILE")" -- "$STATE_TMP" 2>/dev/null || true
      chmod 0644 -- "$STATE_TMP"
      mv -f -- "$STATE_TMP" "$MP_STATE_FILE"
      [[ "$(mp_read_state_file "$MP_STATE_FILE")" == "$TGT_SHA" ]] || mp_die "cold commit: state did not verify as $TGT_SHA"
      mp_log "COLD COMMIT OK: state=$TGT_SHA receipt=$RECEIPT (token locks stay with the carrier)"
      ;;
    cold-inverse)
      mp_cold_verify_token "$MP_LOCK_FILE" "$MP_COLD_LOCK_TOKEN"
      mp_cold_verify_token "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" "$MP_COLD_PILOT_TOKEN"
      [[ -f "$prepared" && -f "$plan" ]] || mp_die "cold inverse without a prepared plan"
      mp_cold_validate_inverse_map "$inverse" "$plan"
      if [[ -f "$MP_STATE_FILE" ]]; then
        [[ "$(mp_read_state_file "$MP_STATE_FILE")" == "$MP_COLD_EXPECTED_CURRENT" ]] \
          || mp_die "the state already advanced; the cold inverse never rewrites a committed state"
      fi
      rootcanon="$(mp_canon "$MP_PORTAL_ROOT")"
      while IFS=$'\t' read -r op path sha uid gid mode; do
        live="$MP_PORTAL_ROOT/$path"
        # First its physical ancestor chain: a parent moved and replaced by a symlink (or one resolving outside the
        # portal root) can still show the same leaf, so nothing is decided or done through it. It is preserved (HOLD).
        if mp_live_has_symlinked_component "$MP_PORTAL_ROOT" "$(dirname -- "$path")" \
           || ! mp_path_under "$(mp_canon "$(dirname -- "$live")")" "$rootcanon"; then
          mp_err "leaf $path has a symlinked or escaping ancestor; it is preserved for the owner, with that ancestor"
          rc=2; continue
        fi
        # The leaf's last record decides: none (never reached: only its exact prior state is accepted, and it is left
        # as it is), the apply's after-state (exactly the installed target, or a deleted leaf still absent) or this
        # inverse's own earlier effect. Anything else is a later or foreign change and is preserved (HOLD).
        last="$(LEAF="$path" awk -F'\t' '($1 == "leaf" || $1 == "inverse") && $2 == ENVIRON["LEAF"] { r = $1 "\t" $3 }
          END { print r }' "$temps" 2>/dev/null || true)"
        kind="${last%%$'\t'*}"; recorded="${last#*$'\t'}"
        state=held
        case "$op:$kind" in
          restore:)
            if cold_leaf_is "$live" "$sha" "$uid:$gid" "${mode#0}"; then state='done'; fi ;;
          remove:)
            if [[ ! -e "$live" && ! -L "$live" ]]; then state='done'; fi ;;
          restore:inverse)
            if cold_leaf_is "$live" "$sha" "$uid:$gid" "${mode#0}" "$recorded"; then state='done'; fi ;;
          remove:inverse)
            if [[ "$recorded" == removed && ! -e "$live" && ! -L "$live" ]]; then state='done'; fi ;;
          restore:leaf|remove:leaf)
            if [[ "$recorded" == deleted ]]; then
              if [[ "$op" == restore && ! -e "$live" && ! -L "$live" ]]; then state=applied; fi
            else
              target="$(LEAF="$path" awk -F'\t' '$1 == ENVIRON["LEAF"] { print $2 " " $4; exit }' "$CHANGED")"
              if [[ "$recorded" =~ ^[0-9]+:[0-9]+$ && -n "$target" ]] \
                 && cold_leaf_is "$live" "${target% *}" "$MP_COLD_CODE_OWNER:$MP_COLD_CODE_GROUP" \
                      "$(mp_contract_file_perms "$MP_COLD_TARGET_CONTRACT" "${target#* }")" "$recorded"; then
                state=applied
              fi
            fi ;;
        esac
        case "$state" in
          done) continue ;;
          held)
            mp_err "leaf $path is not this operation's applied after-state or its untouched prior state; it is preserved for the owner"
            rc=2; continue ;;
        esac
        if [[ "$op" == restore ]]; then
          src="$COLD_WINDOW_SLOT/recovery/$path"
          [[ -f "$src" && ! -L "$src" && "$(mp_sha256 "$src")" == "$sha" ]] || mp_die "accepted-source leaf $path is missing or changed"
          live="$(mp_safe_live_target "$MP_PORTAL_ROOT" "$path")"
          CUR_TMP="$live.mp-tmp.$$"
          printf '%s\n' "$path.mp-tmp.$$" >> "$temps" || mp_die "cold temp journal could not be written for $path"
          install -o "$uid" -g "$gid" -m "$mode" -- "$src" "$CUR_TMP" || mp_die "cold inverse install failed for $path"
          ident="$(stat -c '%d:%i' -- "$CUR_TMP")" || mp_die "cold inverse identity unreadable for $path"
          printf 'inverse\t%s\t%s\n' "$path" "$ident" >> "$temps" || mp_die "cold leaf journal could not be written for $path"
          mv -f -- "$CUR_TMP" "$live" || mp_die "cold inverse rename failed for $path"
          CUR_TMP=""
          [[ "$(mp_sha256 "$live")" == "$sha" && "$(stat -c '%u:%g' -- "$live")" == "$uid:$gid" \
             && "$(mp_file_mode "$live")" == "${mode#0}" ]] || mp_die "cold inverse did not restore $path exactly"
        else
          printf 'inverse\t%s\tremoved\n' "$path" >> "$temps" || mp_die "cold leaf journal could not be written for $path"
          rm -f -- "$live" || mp_die "cold inverse could not remove created $path"
        fi
      done < "$inverse"
      # Only the temp siblings this operation journaled, and only as safe regular files inside the portal root
      # (before the created directories, so an own leftover temp never keeps one of them alive).
      if [[ -e "$temps" || -L "$temps" ]]; then
        [[ -f "$temps" && ! -L "$temps" ]] || mp_die "the cold temp journal is not a regular file"
        while IFS= read -r t; do
          [[ -n "$t" && "$t" != *$'\t'* ]] || continue   # a leaf record, never a temp path
          [[ -e "$MP_PORTAL_ROOT/$t" || -L "$MP_PORTAL_ROOT/$t" ]] || continue
          if live="$(mp_safe_live_target "$MP_PORTAL_ROOT" "$t" 2>/dev/null)" && [[ -f "$live" && ! -L "$live" ]]; then
            rm -f -- "$live" || mp_die "cold inverse could not remove its own temp $t"
          else
            mp_err "journaled temp $t is not a safe regular file inside the portal root; preserved for the owner"
            rc=2
          fi
        done < "$temps"
      fi
      # A created directory (deepest first): its last record decides. None and absent (never created) or this
      # inverse's own earlier removal and absent: nothing to do. Its creation record: removed only while it is still
      # exactly that directory (identity, type, uid:gid, mode), empty and unchanged across a re-stat. Anything else
      # (replaced, drifted, holding data, a creation without its record, recorded but gone) is preserved (HOLD), and so
      # is one whose parent chain is not physical (checked first, as for a leaf).
      if [[ -f "$dirs" ]]; then
        mapfile -t created < <(tac -- "$dirs")   # read first: the inverse appends its own records to this file
        for d in "${created[@]}"; do
          [[ -n "$d" && "$d" != *$'\t'* ]] || continue   # a record, never a directory path
          live="$MP_PORTAL_ROOT/$d"
          last="$(DIR="$d" awk -F'\t' '($1 == "dir" || $1 == "removed") && $2 == ENVIRON["DIR"] { r = $1 "\t" $3 "\t" $4 "\t" $5 "\t" $6 }
            END { print r }' "$dirs")"
          kind="${last%%$'\t'*}"; recorded="${last#*$'\t'}"
          state=held
          if mp_live_has_symlinked_component "$MP_PORTAL_ROOT" "$(dirname -- "$d")" \
             || ! mp_path_under "$(mp_canon "$(dirname -- "$live")")" "$rootcanon"; then
            state=ancestor
          elif [[ ! -e "$live" && ! -L "$live" ]]; then
            [[ "$kind" == dir ]] || state='done'
          elif [[ "$kind" == dir && -d "$live" && ! -L "$live" ]]; then
            seen="$(stat -c $'%d:%i\t%F\t%u:%g\t%a\t%h %s %Y %Z' -- "$live")" || seen=""
            if [[ -n "$seen" && "${seen%$'\t'*}" == "$recorded" && -z "$(find "$live" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" \
                  && "$(stat -c $'%d:%i\t%F\t%u:%g\t%a\t%h %s %Y %Z' -- "$live" 2>/dev/null)" == "$seen" ]]; then
              printf 'removed\t%s\n' "$d" >> "$dirs" || mp_die "cold directory journal could not be written for $d"
              if rmdir -- "$live" 2>/dev/null; then state='done'; fi
            fi
          fi
          if [[ "$state" == ancestor ]]; then
            mp_err "created directory $d has a symlinked or escaping ancestor; it is preserved for the owner, with that ancestor"
            rc=2
          elif [[ "$state" == held ]]; then
            mp_err "created directory $d is not exactly the empty directory this operation created and journaled; it is preserved for the owner"
            rc=2
          fi
        done
      fi
      while IFS= read -r -d '' d; do
        t="${d#"$MP_PORTAL_ROOT"/}"
        grep -qxF -- "$t" "$temps" 2>/dev/null && continue
        mp_log "temp $t was not created by this operation (foreign or unknown); preserved"
      done < <(find "$MP_PORTAL_ROOT" -name '*.mp-tmp.*' -print0 2>/dev/null || true)
      cfg="$(sed -n 's/^config_sha256=//p' "$prepared")"
      [[ "$(mp_sha256 "$CONFIG_PHP")" == "$cfg" ]] || mp_die "config.php changed during the cold window"
      mp_log "COLD INVERSE $([[ $rc == 0 ]] && echo OK || echo HOLD): previous source leaves and metadata restored; state untouched"
      ;;
  esac
  return "$rc"
}

# Called directly (never inside || or if) so errexit stays active for every step; a non-zero return (2 = a
# preserved changed leaf during the inverse) ends the process with that status.
if (( COLD )); then
  cold_phase
  exit 0
fi

# =========================== AUDIT (read-only) ====================================================
if [[ "$MODE" == "audit" ]]; then
  mp_log "AUDIT target=$TGT_SHA expected_current=$CUR_SHA portal=$MP_PORTAL_ROOT"
  for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done
  acquire_lock
  snapshot_config_under_lock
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
  else mp_die "AUDIT found $DISC discrepancy/discrepancies (see log). If production is a historical hybrid rather than an exact Git commit, do NOT bypass the baseline gate — escalate for an approved reconciliation plan."; fi
fi

# =========================== ADOPT (first-EC2 bootstrap: state-only) ===============================
# Adopt records the accepted production SHA as the deployment state for a freshly migrated host WITHOUT
# deploying any code. It is read-only w.r.t. the deployable tree and config.php: it writes ONLY the
# external state file, and only when (a) NO state file exists yet, (b) target == expected_current (a no-op
# release carrying just the baseline), and (c) the live deployable tree matches that baseline EXACTLY. Any
# mismatch prints a secret-free discrepancy report and writes NOTHING — it never reconciles, deletes,
# overwrites, or deploys, and it never invents or overwrites an already-recorded accepted SHA.
if [[ "$MODE" == "adopt" ]]; then
  mp_log "ADOPT target=$TGT_SHA expected_current=$CUR_SHA approot=$MP_PORTAL_ROOT"
  for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done
  [[ "$TGT_SHA" == "$CUR_SHA" ]] \
    || mp_die "adopt refused: target ($TGT_SHA) != expected_current ($CUR_SHA). Adoption is state-only — build a no-op release where target == expected_current."
  acquire_lock
  snapshot_config_under_lock
  if [[ -e "$MP_STATE_FILE" || -L "$MP_STATE_FILE" ]]; then
    EXISTING_STATE="$(mp_read_state_file "$MP_STATE_FILE" 2>/dev/null || echo '<unreadable>')"
    release_lock
    mp_die "adopt refused: deployment state already exists ($EXISTING_STATE). Adoption is a one-time bootstrap and never overwrites an accepted SHA — use audit/deploy instead."
  fi
  compare_baseline_to_live
  if [[ "$MP_DISC" -ne 0 ]]; then
    release_lock
    mp_die "adopt refused: the live deployable tree does NOT match the accepted baseline ($MP_DISC discrepancy/discrepancies; see the path-only report above). The live tree differs from the expected accepted source — do NOT reconcile, delete, overwrite, or deploy automatically. Escalate for an approved reconciliation plan."
  fi
  # Write ONLY the external state file, atomically (temp sibling + rename). No deployable file is touched.
  STATE_TMP="$MP_STATE_FILE.mp-tmp.$$"
  printf '%s\n' "$CUR_SHA" > "$STATE_TMP" || { rm -f "$STATE_TMP" 2>/dev/null || true; release_lock; mp_die "adopt: state write failed"; }
  mv -f "$STATE_TMP" "$MP_STATE_FILE" || { rm -f "$STATE_TMP" 2>/dev/null || true; release_lock; mp_die "adopt: state rename failed"; }
  [[ "$(mp_read_state_file "$MP_STATE_FILE")" == "$CUR_SHA" ]] || { release_lock; mp_die "adopt: state file did not verify as $CUR_SHA after write"; }
  # config.php must be byte-identical: adoption never reads its contents or writes into the tree.
  [[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || { release_lock; mp_die "adopt: config.php changed during adoption (must be byte-identical)"; }
  # Bounded, secret-free adoption receipt OUTSIDE the application root.
  ADOPT_TS="$(date -u +%Y%m%dT%H%M%SZ)"
  ADOPT_RECEIPT="$MP_BACKUP_ROOT/milepost-adopt-receipt-$ADOPT_TS-$CUR_SHA.json"
  ADOPT_RECEIPT_TMP="$ADOPT_RECEIPT.mp-tmp.$$"
  ( umask 077; cat > "$ADOPT_RECEIPT_TMP" <<JSON
{ "kind": "milepost-adopt-receipt", "adoptedSha": "$CUR_SHA",
  "adoptedAtUtc": "$(date -u +%Y-%m-%dT%H:%M:%SZ)", "configSha256": "$CONFIG_SHA_BEFORE",
  "baselineCount": $BASELINE_N, "applicationRoot": "$MP_PORTAL_ROOT" }
JSON
  ) || { rm -f "$ADOPT_RECEIPT_TMP" 2>/dev/null || true; release_lock; mp_die "adopt: receipt write failed"; }
  mv -f "$ADOPT_RECEIPT_TMP" "$ADOPT_RECEIPT" || { rm -f "$ADOPT_RECEIPT_TMP" 2>/dev/null || true; release_lock; mp_die "adopt: receipt rename failed"; }
  release_lock
  mp_log "ADOPT OK: deployment state initialized at $CUR_SHA (no code deployed). receipt=$ADOPT_RECEIPT"
  exit 0
fi

# =========================== DEPLOY ================================================================
: "${MP_BASE_URL:?MP_BASE_URL required for deploy}"
mp_validate_https_base_url "$MP_BASE_URL"
ACCEPT_PATH="${MP_ACCEPT_PATH:-/login.php}"
[[ "$ACCEPT_PATH" == /* ]] || mp_die "MP_ACCEPT_PATH must be an absolute path beginning with /"
[[ "$ACCEPT_PATH" != *[$' \t\n\r']* ]] || mp_die "MP_ACCEPT_PATH must not contain whitespace"
ACCEPT_URL="${MP_BASE_URL%/}$ACCEPT_PATH"

# The PHP-runtime bounce runs BEFORE the acceptance probe so the probe tests the code Apache actually
# serves. Production runs mod_php, whose per-process realpath/bytecode caches can keep serving the
# pre-deploy release after in-place replacement until Apache reloads — proven twice on 2026-07-30. The
# command string comes from receiver.conf ONLY (the receiver clears any inherited value, C21); the
# default is the pinned, sudoers-gated Apache reload (see receiver.conf.example). It is word-split at
# use like MP_TEST_HTTP_CHECK — an approved-config command string, never client input.
RELOAD_CMD="${MP_RELOAD_CMD:-sudo -n /usr/bin/systemctl reload apache2}"

mp_log "DEPLOY target=$TGT_SHA expected_current=$CUR_SHA portal=$MP_PORTAL_ROOT"
for t in tar "$MP_PHP"; do command -v "$t" >/dev/null 2>&1 || mp_die "required tool missing: $t"; done

# C3 step 1: validate changed PHP locally in staging BEFORE taking the lock or touching anything live.
while IFS=$'\t' read -r path _sha _size _mode; do
  [[ "$path" == *.php ]] || continue
  "$MP_PHP" -l "$FILES/$path" >/dev/null 2>&1 || mp_die "php -l failed for changed file: $path"
done < "$CHANGED"

# C3 step 2: acquire the deploy lock, then the shared pilot-operation lock, BEFORE the state/baseline
# gate. Both stay held through finalization so pilot start/stop and code replacement cannot overlap.
acquire_lock
acquire_pilot_lock
refuse_active_pilot_under_lock
snapshot_config_under_lock

# rollback / abort machinery (defined before the trap; used only once DEPLOY_STARTED=1) --------------
BACKUP_DIR=""; CREATED_LIST=""; STATE_EXISTED=0

restore_state() {
  if [[ "$STATE_EXISTED" == "1" && -f "$BACKUP_DIR/state.prev" ]]; then
    local t="$MP_STATE_FILE.mp-tmp.$$"; cp -p "$BACKUP_DIR/state.prev" "$t" 2>/dev/null && mv -f "$t" "$MP_STATE_FILE" 2>/dev/null || true
  elif [[ "$STATE_EXISTED" == "0" ]]; then
    rm -f "$MP_STATE_FILE" 2>/dev/null || true
  fi
}

rollback() {
  mp_err "ROLLBACK: restoring live portal from $BACKUP_DIR"
  local p src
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
  # also sweep any leftover temp siblings created during apply
  while IFS= read -r -d '' p; do rm -f "$p" 2>/dev/null || true; done < <(find "$MP_PORTAL_ROOT" -name '*.mp-tmp.*' -print0 2>/dev/null || true)
  restore_state
}

# C17/C19/C20: verify the rollback restored everything — exact content hash, exact mode, link count 1,
# and the previous state file byte-for-byte with its previous mode. Returns 0 iff complete.
verify_rollback() {
  local ok=0 src p
  while IFS= read -r -d '' src; do
    p="${src#"$BACKUP_DIR"/replaced/}"
    [[ -f "$MP_PORTAL_ROOT/$p" && ! -L "$MP_PORTAL_ROOT/$p" ]] || { mp_err "rollback: '$p' not restored"; ok=1; continue; }
    [[ "$(mp_sha256 "$MP_PORTAL_ROOT/$p")" == "$(mp_sha256 "$src")" ]] || { mp_err "rollback: '$p' content mismatch"; ok=1; }
    [[ "$(mp_file_mode "$MP_PORTAL_ROOT/$p")" == "$(mp_file_mode "$src")" ]] || { mp_err "rollback: '$p' exact mode not restored"; ok=1; }
    ! mp_is_hardlinked "$MP_PORTAL_ROOT/$p" || { mp_err "rollback: '$p' restored with link count > 1"; ok=1; }
  done < <(find "$BACKUP_DIR/replaced" -type f -print0 2>/dev/null || true)
  while IFS= read -r -d '' src; do
    p="${src#"$BACKUP_DIR"/deleted/}"
    [[ -f "$MP_PORTAL_ROOT/$p" && ! -L "$MP_PORTAL_ROOT/$p" ]] || { mp_err "rollback: deleted '$p' not restored"; ok=1; continue; }
    [[ "$(mp_sha256 "$MP_PORTAL_ROOT/$p")" == "$(mp_sha256 "$src")" ]] || { mp_err "rollback: deleted '$p' content mismatch"; ok=1; }
    [[ "$(mp_file_mode "$MP_PORTAL_ROOT/$p")" == "$(mp_file_mode "$src")" ]] || { mp_err "rollback: deleted '$p' exact mode not restored"; ok=1; }
    ! mp_is_hardlinked "$MP_PORTAL_ROOT/$p" || { mp_err "rollback: deleted '$p' restored with link count > 1"; ok=1; }
  done < <(find "$BACKUP_DIR/deleted" -type f -print0 2>/dev/null || true)
  if [[ -f "$CREATED_LIST" ]]; then
    while IFS= read -r p; do [[ -n "$p" ]] || continue; [[ -e "$MP_PORTAL_ROOT/$p" ]] && { mp_err "rollback: created '$p' still present"; ok=1; }; done < "$CREATED_LIST"
  fi
  [[ -n "$(find "$MP_PORTAL_ROOT" -name '*.mp-tmp.*' -print -quit 2>/dev/null || true)" ]] && { mp_err "rollback: a temp sibling remains"; ok=1; }
  # State restoration: byte-for-byte (hash) AND exact previous mode, or absent if it never existed.
  if [[ "$STATE_EXISTED" == "1" ]]; then
    if [[ -f "$MP_STATE_FILE" && ! -L "$MP_STATE_FILE" ]]; then
      [[ "$(mp_sha256 "$MP_STATE_FILE")" == "$(mp_sha256 "$BACKUP_DIR/state.prev")" ]] || { mp_err "rollback: prior state not restored byte-for-byte"; ok=1; }
      [[ "$(mp_file_mode "$MP_STATE_FILE")" == "$(mp_file_mode "$BACKUP_DIR/state.prev")" ]] || { mp_err "rollback: prior state mode not restored"; ok=1; }
    else
      mp_err "rollback: prior state file not restored"; ok=1
    fi
  else
    [[ -e "$MP_STATE_FILE" ]] && { mp_err "rollback: newly-created state not removed"; ok=1; }
  fi
  [[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || { mp_err "rollback: config.php changed"; ok=1; }
  return "$ok"
}

# C4/C17: single universal failure handler, kept active through finalization. Recursion-guarded.
abort() { # [message]
  local rc=$?
  [[ "$ABORTING" == "1" ]] && return
  ABORTING=1
  set +e
  trap - ERR INT TERM
  [[ -n "${1:-}" ]] && mp_err "$1"
  if [[ "$POST_STATE" == "1" ]]; then
    # The state was already advanced atomically; do NOT roll back into a mixed state.
    mp_err "Failure AFTER the state was advanced. The deploy likely applied; finalization checks did not complete."
    mp_err "MANUAL VERIFICATION REQUIRED. Backup preserved at: ${BACKUP_DIR:-<none>}"
    release_pilot_lock
    release_lock
    (( rc == 0 )) && rc=1
    exit "$rc"
  fi
  if [[ "$DEPLOY_STARTED" == "1" ]]; then
    rollback
    if ! verify_rollback; then
      mp_err "ROLLBACK INCOMPLETE — the live portal may be in a mixed state."
      mp_err "Backup preserved at: ${BACKUP_DIR:-<none>}"
      mp_err "MANUAL RECOVERY: copy files from \$BACKUP_DIR/replaced and \$BACKUP_DIR/deleted back into $MP_PORTAL_ROOT, remove every path listed in \$BACKUP_DIR/created.list, delete any *.mp-tmp.* siblings, ensure the state file reads $CUR_SHA (or is absent if it never existed), and DO NOT advance the state. Investigate the cause before retrying."
      release_pilot_lock
      release_lock
      exit 3
    fi
  fi
  release_pilot_lock
  release_lock
  (( rc == 0 )) && rc=1
  exit "$rc"
}
fail_deploy() { abort "$1"; }
trap 'abort "unexpected error during deploy"' ERR
trap 'abort "interrupted (INT)"'  INT
trap 'abort "terminated (TERM)"'  TERM

# C3 steps 3-6: while holding the lock, strictly validate the state file AND compare the whole live tree
# to the baseline. When state exists, BOTH must agree. When no state exists, bootstrap only if the live
# baseline is exact (a historical hybrid must be reconciled by Mary + Frankie, not bypassed).
if [[ -f "$MP_STATE_FILE" ]]; then
  STATE_SHA="$(mp_read_state_file "$MP_STATE_FILE")"
  [[ "$STATE_SHA" == "$CUR_SHA" ]] || fail_deploy "deploy refused: state ($STATE_SHA) != expected_current ($CUR_SHA)"
  compare_baseline_to_live
  [[ "$MP_DISC" -eq 0 ]] || fail_deploy "deploy refused: state matches but the live tree drifted from the expected_current baseline ($MP_DISC discrepancies)"
else
  compare_baseline_to_live
  [[ "$MP_DISC" -eq 0 ]] || fail_deploy "deploy refused: no state file and the live tree does not match the expected_current baseline ($MP_DISC discrepancies). Production may be a historical hybrid — escalate for an approved reconciliation plan instead of bypassing this gate."
  mp_log "no state file; live matches baseline -> bootstrap accepted"
fi

# C13: validate every manifested live target (symlink/special/escape) BEFORE any mutation.
while IFS=$'\t' read -r path _s _z _m; do [[ -n "$path" ]] && mp_safe_live_target "$MP_PORTAL_ROOT" "$path" >/dev/null; done < "$CHANGED"
while IFS= read -r path; do [[ -n "$path" ]] && mp_safe_live_target "$MP_PORTAL_ROOT" "$path" >/dev/null; done < "$DELETIONS"

# C4: collision-resistant backup directory (mktemp refuses to reuse an existing path).
TS="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_DIR="$(mktemp -d "$MP_BACKUP_ROOT/milepost-backup-$TS-$TGT_SHA.XXXXXX")" \
  || fail_deploy "could not create a unique backup directory under $MP_BACKUP_ROOT"
mkdir -p "$BACKUP_DIR/replaced" "$BACKUP_DIR/deleted"
CREATED_LIST="$BACKUP_DIR/created.list"; : > "$CREATED_LIST"

# C4: preserve the prior state so rollback can restore it (or remove a newly-created one).
if [[ -f "$MP_STATE_FILE" ]]; then cp -p "$MP_STATE_FILE" "$BACKUP_DIR/state.prev"; STATE_EXISTED=1; fi

# 1. Back up files that will be replaced or deleted; record newly created ones.
while IFS=$'\t' read -r path _sha _size _mode; do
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

DEPLOY_STARTED=1   # from here, any failure rolls back

# 2. Apply changed files via temp sibling + atomic rename, applying the EXACT target git mode (C15).
while IFS=$'\t' read -r path _sha _size mode; do
  [[ -n "$path" ]] || continue
  live="$(mp_safe_live_target "$MP_PORTAL_ROOT" "$path")" || fail_deploy "live target became unsafe: $path"
  src="$FILES/$path"; d="$(dirname "$live")"; perms="$(mp_mode_perms "$mode")"
  mkdir -p "$d" || fail_deploy "cannot create dir $d"
  CUR_TMP="$live.mp-tmp.$$"
  cp "$src" "$CUR_TMP" || fail_deploy "copy failed for $path"
  chmod "0$perms" "$CUR_TMP" || fail_deploy "chmod failed for $path"
  mv -f "$CUR_TMP" "$live" || fail_deploy "rename-into-place failed for $path"
  CUR_TMP=""
  [[ "$(mp_sha256 "$live")" == "$_sha" ]] || fail_deploy "post-write sha mismatch for $path"
  mp_mode_matches "$live" "$mode" || fail_deploy "post-write mode $(mp_file_mode "$live") != expected $(mp_mode_perms "$mode") for $path"
  ! mp_is_hardlinked "$live" || fail_deploy "written file is unexpectedly hard-linked: $path"
done < "$CHANGED"

# 3. Explicitly manifested deletions only.
while IFS= read -r path; do
  [[ -n "$path" ]] || continue
  rm -f "$MP_PORTAL_ROOT/$path" || fail_deploy "deletion failed for $path"
done < "$DELETIONS"

# 4. config.php must be byte-identical to before.
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed during deploy (must be byte-identical)"

# 4b. Bounce the PHP runtime so the acceptance probe (step 5) tests freshly-loaded code, not a stale
#     pre-deploy image. Failure rolls the tree back (traps still active): a loud refusal always beats
#     silently serving the old release. On production this is `sudo -n /usr/bin/systemctl reload
#     apache2`, which requires the operator-installed, exactly-pinned sudoers rule documented in
#     receiver.conf.example; sudo -n never prompts, so a missing rule fails here instead of hanging.
# shellcheck disable=SC2086
$RELOAD_CMD || fail_deploy "PHP-runtime bounce failed ($RELOAD_CMD) — on production, is the pinned sudoers rule for 'systemctl reload apache2' installed?"
mp_log "PHP-runtime bounce OK ($RELOAD_CMD)"

# 5. HTTP acceptance against a DEFINED portal route (C8): HTTPS only, no redirects, no body/secrets logged.
#    MP_TEST_HTTP_CHECK is a TEST-ONLY hook; the production receiver never sets it.
if [[ -n "${MP_TEST_HTTP_CHECK:-}" ]]; then
  # shellcheck disable=SC2086
  $MP_TEST_HTTP_CHECK "$ACCEPT_URL" || fail_deploy "HTTP acceptance failed for $ACCEPT_URL"
else
  code="$(curl -sS -o /dev/null -w '%{http_code}' --proto '=https' --max-redirs 0 --max-time 20 "$ACCEPT_URL" || echo 000)"
  [[ "$code" == "200" ]] || fail_deploy "HTTP acceptance got $code from $ACCEPT_URL (expected 200, no redirects)"
fi

# 5b. config.php must STILL be byte-identical after acceptance.
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed during deploy/acceptance (must be byte-identical)"

# 6. Receipt (atomic write) — still BEFORE the state commit point, so a failure here rolls back cleanly.
RECEIPT="$BACKUP_DIR/deploy-receipt.json"
RECEIPT_TMP="$RECEIPT.mp-tmp.$$"
cat > "$RECEIPT_TMP" <<JSON || fail_deploy "receipt write failed"
{ "kind": "milepost-deploy-receipt", "targetSha": "$TGT_SHA", "expectedCurrentSha": "$CUR_SHA",
  "appliedAtUtc": "$(date -u +%Y-%m-%dT%H:%M:%SZ)", "changed": $CHANGED_N,
  "deleted": $DELETED_N, "configSha256": "$CONFIG_SHA_BEFORE",
  "backupDir": "$BACKUP_DIR" }
JSON
mv -f "$RECEIPT_TMP" "$RECEIPT" || fail_deploy "receipt rename failed"

# 6b. Pre-state finalization checks (clean rollback still possible here).
[[ "$(mp_sha256 "$CONFIG_PHP")" == "$CONFIG_SHA_BEFORE" ]] || fail_deploy "config.php changed before state commit"
[[ -z "$(find "$MP_PORTAL_ROOT" -name '*.mp-tmp.*' -print -quit 2>/dev/null || true)" ]] || fail_deploy "a temp sibling remained before state commit"
grep -q '"targetSha": "'"$TGT_SHA"'"' "$RECEIPT" || fail_deploy "receipt is not readable/correct"

# 7. STATE COMMIT POINT — atomic sibling + rename. This is the point of no return.
STATE_TMP="$MP_STATE_FILE.mp-tmp.$$"
printf '%s\n' "$TGT_SHA" > "$STATE_TMP" || fail_deploy "state write failed"
mv -f "$STATE_TMP" "$MP_STATE_FILE" || fail_deploy "state rename failed"
POST_STATE=1

# 8. Post-state verification (traps still active; abort() will NOT roll back once POST_STATE=1).
[[ "$(mp_read_state_file "$MP_STATE_FILE")" == "$TGT_SHA" ]] || fail_deploy "state file did not verify as $TGT_SHA after write"
grep -q '"targetSha": "'"$TGT_SHA"'"' "$RECEIPT" || fail_deploy "receipt did not verify after state write"

# 9. Release the lock by its owner, then confirm release + no temp remains — all still under the trap.
release_pilot_lock
release_lock
{ [[ ! -d "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" ]] \
  || [[ "$(cat "$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK/owner" 2>/dev/null || true)" != "$PILOT_LOCK_TOKEN" ]]; } \
  || fail_deploy "SNMP pilot operation lock not released by owner"
{ [[ ! -d "$MP_LOCK_FILE" ]] || [[ "$(cat "$MP_LOCK_FILE/owner" 2>/dev/null || true)" != "$LOCK_TOKEN" ]]; } || fail_deploy "lock not released by owner"
[[ -z "$(find "$MP_PORTAL_ROOT" -name '*.mp-tmp.*' -print -quit 2>/dev/null || true)" ]] || fail_deploy "a deployment temporary remained after finalization"

# 10. Only now, with state+receipt correct, the lock released, and no temp remaining, disable the traps.
trap - ERR INT TERM
mp_log "DEPLOY OK: now at $TGT_SHA. backup=$BACKUP_DIR receipt=$RECEIPT"
exit 0
