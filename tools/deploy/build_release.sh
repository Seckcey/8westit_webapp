#!/usr/bin/env bash
# Milepost deploy — release construction (Phase 1E).
#
#   build_release.sh <expected_current_sha> <target_sha> <outdir>
#
# Builds, from GIT-TRACKED FILES ONLY, a release tarball that carries the deployable delta from
# <expected_current_sha> to <target_sha>, plus manifests. The delta is restricted to the deployable
# portal areas (lib/ public/ resources/ cron/); config, installers, db/migrations, tests, binaries, and
# everything else are excluded by construction. A no-op delta (nothing changed) is valid.
#
# Rename/copy handling (C5): rename detection is explicitly enabled. A rename within the deployable
# areas adds the new path and deletes the old; a rename OUT of scope deletes the old; a rename INTO scope
# adds the new; a copy adds the destination without deleting the source. Every changed and baseline
# entry's git tree mode is validated — only normal regular blobs (100644/100755) are permitted; symlink
# and gitlink modes fail the build closed.
#
# Output (in <outdir>):
#   milepost-release.tar.gz            # files/ + manifests/
#   milepost-release.tar.gz.sha256     # detached checksum: "<sha256>  milepost-release.tar.gz"
#   manifests/release-metadata.json    # target + expected-current SHA, counts, generatedAtUtc
#   manifests/changed.tsv              # sorted: <app-path>\t<sha256>\t<size>  (added/modified)
#   manifests/deletions.tsv            # sorted: <app-path>                    (deleted)
#   manifests/baseline.tsv             # sorted deployable tree AT expected_current_sha (for audit)
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tools/deploy/lib.sh
source "$HERE/lib.sh"

CUR_SHA="${1:-}"; TGT_SHA="${2:-}"; OUT="${3:-}"
mp_require_sha "$CUR_SHA"
mp_require_sha "$TGT_SHA"
[[ -n "$OUT" ]] || mp_die "usage: build_release.sh <expected_current_sha> <target_sha> <outdir>"

git cat-file -e "${CUR_SHA}^{commit}" 2>/dev/null || mp_die "expected_current_sha is not a commit in this repo"
git cat-file -e "${TGT_SHA}^{commit}" 2>/dev/null || mp_die "target_sha is not a commit in this repo"

rm -rf "$OUT"; mkdir -p "$OUT/files" "$OUT/manifests"
CHANGED="$OUT/manifests/changed.tsv"
DELETIONS="$OUT/manifests/deletions.tsv"
BASELINE="$OUT/manifests/baseline.tsv"
: > "$CHANGED"; : > "$DELETIONS"; : > "$BASELINE"

# Add a deployable path to the release (validate mode at target, extract, record path\tsha\tsize\tmode).
emit_add() { # <repo-path>
  local path="$1" app dest mode
  app="$(mp_to_approot "$path")"
  mp_approot_path_is_safe "$app" || mp_die "refusing unsafe deployable path: '$path'"
  ! mp_ext_is_forbidden "$app" || mp_die "refusing forbidden artifact in deployable areas: '$path'"
  mode="$(mp_git_require_regular_blob "$TGT_SHA" "$path")"
  dest="$OUT/files/$app"; mkdir -p "$(dirname "$dest")"
  git show "$TGT_SHA:$path" > "$dest" || mp_die "could not extract '$path' from target"
  printf '%s\t%s\t%s\t%s\n' "$app" "$(mp_sha256 "$dest")" "$(wc -c < "$dest" | tr -d ' ')" "$mode" >> "$CHANGED"
}
emit_del() { # <repo-path>
  local path="$1" app
  app="$(mp_to_approot "$path")"
  mp_approot_path_is_safe "$app" || mp_die "refusing unsafe deletion path: '$path'"
  printf '%s\n' "$app" >> "$DELETIONS"
}

# --- 1. Deployable delta (name-status) with rename + copy detection over the WHOLE tree ------------
# We diff the whole tree (no pathspec) so a rename that crosses the deployable boundary is seen on both
# sides; each side is then classified by deployability. -z gives NUL-delimited records:
#   <status>\0<path>\0                       for A/M/T/D
#   <status>\0<old>\0<new>\0                 for R###/C###
while IFS= read -r -d '' status; do
  case "$status" in
    R*|C*) IFS= read -r -d '' oldp; IFS= read -r -d '' newp ;;
    *)     IFS= read -r -d '' path ;;
  esac
  case "$status" in
    A|M|T) mp_path_is_deployable "$path" && emit_add "$path" ;;
    D)     mp_path_is_deployable "$path" && emit_del "$path" ;;
    R*)    # rename: add the new if deployable, delete the old if deployable
           mp_path_is_deployable "$newp" && emit_add "$newp"
           mp_path_is_deployable "$oldp" && emit_del "$oldp" ;;
    C*)    # copy: add the destination if deployable; NEVER delete the source
           mp_path_is_deployable "$newp" && emit_add "$newp" ;;
    *)     mp_die "unhandled git status '$status'" ;;
  esac
done < <(git diff --find-renames --find-copies --name-status -z "$CUR_SHA" "$TGT_SHA")

# --- 2. Baseline of the whole deployable tree at expected_current_sha ------------------------------
# ls-tree WITHOUT --name-only gives "<mode> <type> <sha>\t<name>": validate every entry's mode/type and
# FAIL CLOSED on anything unsafe (no silent skip). Then record the content sha256 + size.
while IFS= read -r -d '' rec; do
  [[ -n "$rec" ]] || continue
  meta="${rec%%$'\t'*}"; name="${rec#*$'\t'}"
  mode="${meta%% *}"; rest="${meta#* }"; type="${rest%% *}"
  mp_path_is_deployable "$name" || mp_die "baseline listing returned a non-deployable path: '$name'"
  app="$(mp_to_approot "$name")"
  mp_approot_path_is_safe "$app" || mp_die "unsafe baseline path: '$name'"
  [[ "$type" == "blob" ]] || mp_die "baseline entry is not a regular blob (type=$type): '$name'"
  case "$mode" in
    100644|100755) : ;;
    120000) mp_die "baseline entry has symlink mode (120000): '$name'" ;;
    160000) mp_die "baseline entry is a gitlink/submodule (160000): '$name'" ;;
    *) mp_die "baseline entry has a disallowed git mode $mode: '$name'" ;;
  esac
  tmp="$(mktemp)"; git show "$CUR_SHA:$name" > "$tmp"
  printf '%s\t%s\t%s\t%s\n' "$app" "$(mp_sha256 "$tmp")" "$(wc -c < "$tmp" | tr -d ' ')" "$mode" >> "$BASELINE"
  rm -f "$tmp"
done < <(git ls-tree -r -z "$CUR_SHA" -- "${MP_DEPLOY_AREAS[@]}")

# --- 3. Sort manifests + integrity checks ---------------------------------------------------------
sort -o "$CHANGED" "$CHANGED"
sort -o "$DELETIONS" "$DELETIONS"
sort -o "$BASELINE" "$BASELINE"
cut -f1 "$CHANGED" > "$OUT/manifests/.cpaths"; mp_check_no_dupes_or_case_collisions "$OUT/manifests/.cpaths"; rm -f "$OUT/manifests/.cpaths"
mp_verify_deletions_manifest "$DELETIONS"
mp_reject_nonregular_files "$OUT/files"
# A file cannot be both changed and deleted.
if [[ -s "$CHANGED" && -s "$DELETIONS" ]]; then
  both="$(comm -12 <(cut -f1 "$CHANGED" | sort -u) <(sort -u "$DELETIONS") || true)"
  [[ -z "$both" ]] || mp_die "path is both changed and deleted: $both"
fi

CHANGED_N=$(wc -l < "$CHANGED" | tr -d ' ')
DELETED_N=$(wc -l < "$DELETIONS" | tr -d ' ')
BASELINE_N=$(wc -l < "$BASELINE" | tr -d ' ')

# --- 4. Release metadata --------------------------------------------------------------------------
TS="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
cat > "$OUT/manifests/release-metadata.json" <<JSON
{
  "kind": "milepost-portal-release",
  "schemaVersion": "1.0.0",
  "targetSha": "$TGT_SHA",
  "expectedCurrentSha": "$CUR_SHA",
  "generatedAtUtc": "$TS",
  "changedCount": $CHANGED_N,
  "deletedCount": $DELETED_N,
  "baselineCount": $BASELINE_N,
  "deployRootAppRelativeAreas": ["lib", "public", "resources", "cron"]
}
JSON

# --- 5. Package -----------------------------------------------------------------------------------
# Deterministic, no absolute paths, regular files only. GNU tar owner/mtime normalization for reproducibility.
TAR="$OUT/milepost-release.tar.gz"
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime="UTC 2020-01-01" \
    -C "$OUT" -czf "$TAR" files manifests 2>/dev/null \
  || tar -C "$OUT" -czf "$TAR" files manifests   # BSD tar fallback (local dev)
# Detached checksum in standard `sha256sum` format so the deploy job can verify the artifact end-to-end.
printf '%s  %s\n' "$(mp_sha256 "$TAR")" "milepost-release.tar.gz" > "$TAR.sha256"

mp_log "release built: target=$TGT_SHA current=$CUR_SHA changed=$CHANGED_N deleted=$DELETED_N baseline=$BASELINE_N"
mp_log "archive: $TAR ($(wc -c < "$TAR" | tr -d ' ') bytes, sha256 $(mp_sha256 "$TAR"))"
