#!/usr/bin/env bash
# Exact manual admin backend forward/inverse artifact, controlled by reviewed main.
# Import defines functions only. No source, target, counts or manifest pin can be
# supplied by the caller. Archive permissions are neutralized by the shared
# extractor; the pinned manifests carry the Git modes applied by the receiver.

mp_manual_admin_refs() { # forward|rollback -> current target changed deleted baseline + 3 manifest hashes
  [[ "$#" == 1 ]] || { printf '%s\n' 'expected exactly one fixed direction' >&2; return 1; }
  case "$1" in
    forward)
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        d749cd03674e7a13982296f28c5155f323fd67e4 f7522b44a2d4380238400b6f8cff63af64a6c168 5 0 449 \
        b8449f706b8e5e3938072657a26deb3f8695a1ad458ce75d8e49fbf8c932b21e \
        633fbc690c455744891d490d5578837299d4ca5a8a2a5f0da635b589359599d0 \
        e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855 ;;
    rollback)
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        f7522b44a2d4380238400b6f8cff63af64a6c168 d749cd03674e7a13982296f28c5155f323fd67e4 4 1 450 \
        868d35cdb17f5d4022c36edb2c8149d8d907aaeef0d12849dece0f6c07ba622b \
        c6767961bfe70f3d63a0adc2cd0b5ac97ec32fcab95449c4baa8c06593f6fb73 \
        ee02b5767f731646b94f806a9e604206b35aa38937b43f80b69189efa5d0abb8 ;;
    *) printf '%s\n' 'unknown fixed manual admin direction' >&2; return 1 ;;
  esac
}

mp_manual_admin_verify_artifact() ( # direction archive; subshell confines options, variables and cleanup
  set -euo pipefail
  [[ "$#" == 2 ]] || { printf '%s\n' 'expected direction and archive' >&2; exit 1; }
  local here refs current target changed deleted baseline baseline_hash changed_hash deletions_hash
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  # shellcheck source=tools/deploy/lib.sh
  source "$here/lib.sh"
  refs="$(mp_manual_admin_refs "$1")"
  read -r current target changed deleted baseline baseline_hash changed_hash deletions_hash <<<"$refs"
  local archive="$2"
  [[ -f "$archive" && ! -L "$archive" && -f "$archive.sha256" && ! -L "$archive.sha256" ]] \
    || mp_die 'archive and detached checksum must be regular, non-symlink files'
  bash "$here/verify_archive.sh" "$archive"

  local temp_base manual_admin_verification_root staging
  temp_base="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
  manual_admin_verification_root="$(mktemp -d "$temp_base/manual-admin.XXXXXXXX")"
  # Only this newly allocated private directory may be removed. All nested
  # extractor scratch files live inside it, including on a refusal.
  [[ "$manual_admin_verification_root" == "$temp_base"/manual-admin.* && -d "$manual_admin_verification_root" && ! -L "$manual_admin_verification_root" ]] \
    || mp_die 'unexpected private verification directory'
  trap 'rm -rf -- "$manual_admin_verification_root"' EXIT
  export TMPDIR="$manual_admin_verification_root/scratch"
  staging="$manual_admin_verification_root/staging"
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
  } | LC_ALL=C sort > "$manual_admin_verification_root/expected-files"
  ( cd "$staging"; find . -type f -print | sed 's|^\./||' | LC_ALL=C sort ) > "$manual_admin_verification_root/actual-files"
  cmp -s "$manual_admin_verification_root/expected-files" "$manual_admin_verification_root/actual-files" || mp_die 'archive payload set differs from review'
  mp_log "fixed manual admin artifact verified: current=$current target=$target changed=$changed deleted=$deleted baseline=$baseline"
)


# No signing policy is read: this is an independently reviewed backend-only source tuple.
mp_manual_admin_verify_source() (
  set -euo pipefail
  [[ "$#" == 1 ]] || { printf '%s\n' 'expected candidate checkout' >&2; exit 1; }
  local candidate="$1" expected actual
  [[ "$(git -C "$candidate" rev-parse HEAD)" == f7522b44a2d4380238400b6f8cff63af64a6c168 \
     && -z "$(git -C "$candidate" status --porcelain --untracked-files=all)" ]] \
    || { printf '%s\n' 'fixed candidate checkout changed' >&2; exit 1; }
  [[ "$(git -C "$candidate" rev-list --parents -1 HEAD)" == 'f7522b44a2d4380238400b6f8cff63af64a6c168 d749cd03674e7a13982296f28c5155f323fd67e4' ]] \
    || { printf '%s\n' 'candidate is not the single reviewed change on the live base' >&2; exit 1; }
  expected="$(printf '%s\n' portal/lib/endpoint_execution_preferences.php portal/lib/jobs.php \
    portal/lib/manual_admin_commands.php portal/lib/repair_execution.php portal/public/agent.php | LC_ALL=C sort)"
  actual="$(git -C "$candidate" diff --name-only d749cd03674e7a13982296f28c5155f323fd67e4 f7522b44a2d4380238400b6f8cff63af64a6c168 | LC_ALL=C sort)"
  [[ "$actual" == "$expected" ]] || { printf '%s\n' 'backend correction scope changed' >&2; exit 1; }
  printf '%s\n' 'fixed five-file manual admin backend source verified'
)

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  case "${1:-}" in
    source) shift; mp_manual_admin_verify_source "$@" ;;
    refs) shift; mp_manual_admin_refs "$@" ;;
    verify) shift; mp_manual_admin_verify_artifact "$@" ;;
    *) printf '%s\n' 'usage: verify_manual_admin_backend.sh source <checkout> | refs <direction> | verify <direction> <archive>' >&2; exit 1 ;;
  esac
fi
