#!/usr/bin/env bash
# Exact Westy 1.26.14 backend forward/inverse artifact, controlled by reviewed main.
# Import defines functions only. No source, target, counts or manifest pin can be
# supplied by the caller. Archive permissions are neutralized by the shared
# extractor; the pinned manifests carry the Git modes applied by the receiver.

mp_westy12614_refs() { # forward|rollback -> current target changed deleted baseline + 3 manifest hashes
  [[ "$#" == 1 ]] || { printf '%s\n' 'expected exactly one fixed direction' >&2; return 1; }
  case "$1" in
    forward)
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        f068406c6e6f07df85d89f073384eee8e31776ea 8e00fe3ea29b36de3e1d0b01f1ab9c532390f4b6 4 0 449 \
        13a26facdb4771437eb8637f79236be97816716ba951c1dbb639810e592de66f \
        d3c79e16873adb80dd25c5c64901e2b949c2d5ca141360678a425ad3e210069e \
        e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855 ;;
    rollback)
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        8e00fe3ea29b36de3e1d0b01f1ab9c532390f4b6 f068406c6e6f07df85d89f073384eee8e31776ea 4 0 449 \
        b8449f706b8e5e3938072657a26deb3f8695a1ad458ce75d8e49fbf8c932b21e \
        4ed06da65211764fbb5931f2c2079676f7bb2b459e4695f8324c4c309aa98f07 \
        e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855 ;;
    *) printf '%s\n' 'unknown fixed Westy 1.26.14 direction' >&2; return 1 ;;
  esac
}

mp_westy12614_verify_artifact() ( # direction archive; subshell confines options, variables and cleanup
  set -euo pipefail
  [[ "$#" == 2 ]] || { printf '%s\n' 'expected direction and archive' >&2; exit 1; }
  local here refs current target changed deleted baseline baseline_hash changed_hash deletions_hash
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  # shellcheck source=tools/deploy/lib.sh
  source "$here/lib.sh"
  refs="$(mp_westy12614_refs "$1")"
  read -r current target changed deleted baseline baseline_hash changed_hash deletions_hash <<<"$refs"
  local archive="$2"
  [[ -f "$archive" && ! -L "$archive" && -f "$archive.sha256" && ! -L "$archive.sha256" ]] \
    || mp_die 'archive and detached checksum must be regular, non-symlink files'
  bash "$here/verify_archive.sh" "$archive"

  local temp_base westy_verification_root staging
  temp_base="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
  westy_verification_root="$(mktemp -d "$temp_base/westy-12614.XXXXXXXX")"
  # Only this newly allocated private directory may be removed. All nested
  # extractor scratch files live inside it, including on a refusal.
  [[ "$westy_verification_root" == "$temp_base"/westy-12614.* && -d "$westy_verification_root" && ! -L "$westy_verification_root" ]] \
    || mp_die 'unexpected private verification directory'
  trap 'rm -rf -- "$westy_verification_root"' EXIT
  export TMPDIR="$westy_verification_root/scratch"
  staging="$westy_verification_root/staging"
  umask 077
  mkdir "$TMPDIR" "$staging"
  mp_inspect_and_extract_archive "$archive" "$staging"
  mp_check_manifest_sizes "$staging/manifests"

  local manifests="$staging/manifests" name expected
  for name in baseline changed deletions; do
    case "$name" in
      baseline) expected="$baseline_hash" ;;
      changed) expected="$changed_hash" ;;
      deletions) expected="$deletions_hash" ;;
    esac
    [[ -f "$manifests/$name.tsv" && "$(mp_sha256 "$manifests/$name.tsv")" == "$expected" ]] \
      || mp_die "fixed $name manifest differs from review"
  done
  [[ "$(wc -l < "$manifests/changed.tsv" | tr -d ' ')" == "$changed" \
     && "$(wc -l < "$manifests/deletions.tsv" | tr -d ' ')" == "$deleted" \
     && "$(wc -l < "$manifests/baseline.tsv" | tr -d ' ')" == "$baseline" ]] \
    || mp_die 'fixed manifest counts differ from review'
  local metadata
  metadata="$(php "$here/validate_release_metadata.php" "$manifests/release-metadata.json" \
    "$changed" "$deleted" "$baseline")"
  [[ "$metadata" == "$target $current" ]] || mp_die 'metadata is outside the fixed source tuple'
  mp_verify_changed_manifest "$manifests/changed.tsv" "$staging/files"
  mp_verify_baseline_manifest "$manifests/baseline.tsv"
  mp_verify_deletions_manifest "$manifests/deletions.tsv"
  mp_check_changed_deleted_disjoint "$manifests/changed.tsv" "$manifests/deletions.tsv"

  # Every regular payload file must be covered, including the four manifests.
  # No extra deployable file may ride alongside the reviewed changed paths.
  {
    printf '%s\n' manifests/baseline.tsv manifests/changed.tsv manifests/deletions.tsv manifests/release-metadata.json
    cut -f1 "$manifests/changed.tsv" | sed 's|^|files/|'
  } | LC_ALL=C sort > "$westy_verification_root/expected-files"
  ( cd "$staging"; find . -type f -print | sed 's|^\./||' | LC_ALL=C sort ) > "$westy_verification_root/actual-files"
  cmp -s "$westy_verification_root/expected-files" "$westy_verification_root/actual-files" || mp_die 'archive payload set differs from review'
  mp_log "fixed Westy 1.26.14 artifact verified: current=$current target=$target changed=$changed deleted=$deleted baseline=$baseline"
)

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  case "${1:-}" in
    refs) shift; mp_westy12614_refs "$@" ;;
    verify) shift; mp_westy12614_verify_artifact "$@" ;;
    *) printf '%s\n' 'usage: verify_westy_12614_backend.sh refs <direction> | verify <direction> <archive>' >&2; exit 1 ;;
  esac
fi
