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
# Output (in <outdir>):
#   milepost-release.tar.gz         # files/ + manifests/
#   manifests/release-metadata.json # target + expected-current SHA, counts, generatedAtUtc
#   manifests/changed.tsv           # sorted: <app-path>\t<sha256>\t<size>  (added/modified)
#   manifests/deletions.tsv         # sorted: <app-path>                    (deleted)
#   manifests/baseline.tsv          # sorted deployable tree AT expected_current_sha (for audit)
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

# --- 1. Deployable delta (name-status), restricted to the deployable areas ------------------------
# -z gives NUL-delimited records: <status>\0<path>\0 (rename: <status>\0<old>\0<new>\0). We treat only the
# four deployable areas; anything else (config/db/installers/tests/…) never enters the release.
while IFS= read -r -d '' status; do
  IFS= read -r -d '' path
  case "$status" in
    R*) IFS= read -r -d '' newpath; path="$newpath"; status="A" ;;   # treat rename target as an add
  esac
  mp_path_is_deployable "$path" || continue
  app="$(mp_to_approot "$path")"
  mp_approot_path_is_safe "$app" || mp_die "refusing unsafe deployable path: '$path'"
  ! mp_ext_is_forbidden "$app" || mp_die "refusing forbidden artifact in deployable areas: '$path'"
  case "$status" in
    A|M|C|T)
      dest="$OUT/files/$app"; mkdir -p "$(dirname "$dest")"
      git show "$TGT_SHA:$path" > "$dest" || mp_die "could not extract '$path' from target"
      printf '%s\t%s\t%s\n' "$app" "$(mp_sha256 "$dest")" "$(wc -c < "$dest" | tr -d ' ')" >> "$CHANGED"
      ;;
    D)
      printf '%s\n' "$app" >> "$DELETIONS"
      ;;
    *) mp_die "unhandled git status '$status' for '$path'" ;;
  esac
done < <(git diff --name-status -z "$CUR_SHA" "$TGT_SHA" -- "${MP_DEPLOY_AREAS[@]}")

# --- 2. Baseline of the whole deployable tree at expected_current_sha ------------------------------
# Lets the first production audit prove the live portal matches the expected starting commit.
while IFS= read -r -d '' path; do
  mp_path_is_deployable "$path" || continue
  app="$(mp_to_approot "$path")"
  mp_approot_path_is_safe "$app" || continue
  blob="$(git rev-parse "$CUR_SHA:$path")"
  # git blob sha != content sha256; compute the real sha256 of the file content at that commit.
  tmp="$(mktemp)"; git show "$CUR_SHA:$path" > "$tmp"
  printf '%s\t%s\t%s\n' "$app" "$(mp_sha256 "$tmp")" "$(wc -c < "$tmp" | tr -d ' ')" >> "$BASELINE"
  rm -f "$tmp"
done < <(git ls-tree -r -z --name-only "$CUR_SHA" -- "${MP_DEPLOY_AREAS[@]}")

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
printf '%s\t%s\n' "$(mp_sha256 "$TAR")" "$(wc -c < "$TAR" | tr -d ' ')" > "$OUT/milepost-release.tar.gz.sha256"

mp_log "release built: target=$TGT_SHA current=$CUR_SHA changed=$CHANGED_N deleted=$DELETED_N baseline=$BASELINE_N"
mp_log "archive: $TAR ($(wc -c < "$TAR" | tr -d ' ') bytes, sha256 $(mp_sha256 "$TAR"))"
