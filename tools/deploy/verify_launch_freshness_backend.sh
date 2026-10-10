#!/usr/bin/env bash
# Exact launch freshness backend forward/inverse artifact, controlled by reviewed main.
# Import defines functions only. No source, target, counts or manifest pin can be
# supplied by the caller. Archive permissions are neutralized by the shared
# extractor; the pinned manifests carry the Git modes applied by the receiver.

mp_launch_freshness_refs() { # forward|rollback -> current target changed deleted baseline + 3 manifest hashes
  [[ "$#" == 1 ]] || { printf '%s\n' 'expected exactly one fixed direction' >&2; return 1; }
  case "$1" in
    forward)
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        f7522b44a2d4380238400b6f8cff63af64a6c168 4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537 1 0 450 \
        868d35cdb17f5d4022c36edb2c8149d8d907aaeef0d12849dece0f6c07ba622b \
        e77c9542baaeab8061f3eaaddf4aa99cc5852b65bd666bea2895a85f5455328a \
        e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855 ;;
    rollback)
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537 f7522b44a2d4380238400b6f8cff63af64a6c168 1 0 450 \
        40b2353003025d1080f057d87b62a191284406daa96d27b92078fc0e67913f9f \
        9b0673a438b13ddb51c679283bbf3543f525fc09870005a2af7950992cd68366 \
        e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855 ;;
    *) printf '%s\n' 'unknown fixed launch freshness direction' >&2; return 1 ;;
  esac
}

mp_launch_freshness_verify_artifact() ( # direction archive; subshell confines options, variables and cleanup
  set -euo pipefail
  [[ "$#" == 2 ]] || { printf '%s\n' 'expected direction and archive' >&2; exit 1; }
  local here refs current target changed deleted baseline baseline_hash changed_hash deletions_hash
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  # shellcheck source=tools/deploy/lib.sh
  source "$here/lib.sh"
  refs="$(mp_launch_freshness_refs "$1")"
  read -r current target changed deleted baseline baseline_hash changed_hash deletions_hash <<<"$refs"
  local archive="$2"
  [[ -f "$archive" && ! -L "$archive" && -f "$archive.sha256" && ! -L "$archive.sha256" ]] \
    || mp_die 'archive and detached checksum must be regular, non-symlink files'
  bash "$here/verify_archive.sh" "$archive"

  local temp_base launch_freshness_verification_root staging
  temp_base="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
  launch_freshness_verification_root="$(mktemp -d "$temp_base/launch-freshness.XXXXXXXX")"
  # Only this newly allocated private directory may be removed. All nested
  # extractor scratch files live inside it, including on a refusal.
  [[ "$launch_freshness_verification_root" == "$temp_base"/launch-freshness.* && -d "$launch_freshness_verification_root" && ! -L "$launch_freshness_verification_root" ]] \
    || mp_die 'unexpected private verification directory'
  trap 'rm -rf -- "$launch_freshness_verification_root"' EXIT
  export TMPDIR="$launch_freshness_verification_root/scratch"
  staging="$launch_freshness_verification_root/staging"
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
  } | LC_ALL=C sort > "$launch_freshness_verification_root/expected-files"
  ( cd "$staging"; find . -type f -print | sed 's|^\./||' | LC_ALL=C sort ) > "$launch_freshness_verification_root/actual-files"
  cmp -s "$launch_freshness_verification_root/expected-files" "$launch_freshness_verification_root/actual-files" || mp_die 'archive payload set differs from review'
  mp_log "fixed launch freshness artifact verified: current=$current target=$target changed=$changed deleted=$deleted baseline=$baseline"
)

# Called only with fixed workflow names from the product gate below. Include
# unfinished runs so a pending rerun cannot hide behind an older green result.
mp_launch_freshness_require_push_ci() { # sha workflow
  local sha="$1" workflow="$2" result run_id head branch event status conclusion attempt extra
  mp_is_sha "$sha" || mp_die 'invalid product CI SHA'
  case "$workflow" in ci.yml|companion-launch.yml) ;; *) mp_die 'unexpected product CI workflow' ;; esac
  result="$(gh api \
    "repos/Seckcey/8westit_webapp/actions/workflows/$workflow/runs?head_sha=$sha&event=push&per_page=100" \
    --jq "[.workflow_runs[] | select(.head_sha==\"$sha\" and .event==\"push\")] | sort_by((.run_started_at // .created_at), .id) | last | [.id, .head_sha, .head_branch, .event, .status, .conclusion, .run_attempt] | @tsv")" \
    || mp_die "could not read latest product CI for $sha ($workflow)"
  IFS=$'\t' read -r run_id head branch event status conclusion attempt extra <<<"$result"
  [[ "$run_id" =~ ^[1-9][0-9]*$ && "$head" == "$sha" && "$branch" == main && "$event" == push \
     && "$status" == completed && "$conclusion" == success && "$attempt" =~ ^[1-9][0-9]*$ && -z "$extra" ]] \
    || mp_die "latest push CI is not completed success for $sha ($workflow)"
  mp_log "product CI verified: workflow=$workflow sha=$sha run=$run_id attempt=$attempt"
}

# The one-file delivery commit is not the integrated product commit. Require
# PR679's exact reviewed head and merge, its backend bytes, and its own push CI.
# Controller-only green CI cannot substitute for the product's Windows/DB proof.
mp_launch_freshness_verify_product() (
  set -euo pipefail
  [[ "$#" == 0 ]] || { printf '%s\n' 'product proof takes no caller-selected identity' >&2; exit 1; }
  local here record number merged base_repo base_ref head_repo head merge extra
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  # shellcheck source=tools/deploy/lib.sh
  source "$here/lib.sh"
  [[ "${GITHUB_REPOSITORY:-}" == Seckcey/8westit_webapp && "${GITHUB_REF:-}" == refs/heads/main \
     && "${GITHUB_EVENT_NAME:-}" == workflow_dispatch && -n "${GH_TOKEN:-}" ]] \
    || mp_die 'product proof requires the authenticated manual main controller'
  mp_is_sha "${GITHUB_SHA:-}" || mp_die 'invalid controller SHA'
  [[ "$(git rev-parse HEAD)" == "$GITHUB_SHA" && -z "$(git status --porcelain --untracked-files=all)" ]] \
    || mp_die 'trusted main checkout changed'
  record="$(gh api repos/Seckcey/8westit_webapp/pulls/679 \
    --jq '[.number, .merged, .base.repo.full_name, .base.ref, .head.repo.full_name, .head.sha, .merge_commit_sha] | @tsv')" \
    || mp_die 'could not read reviewed PR679 merge evidence'
  IFS=$'\t' read -r number merged base_repo base_ref head_repo head merge extra <<<"$record"
  [[ "$number" == 679 && "$merged" == true && "$base_repo" == Seckcey/8westit_webapp \
     && "$base_ref" == main && "$head_repo" == Seckcey/8westit_webapp \
     && "$head" == ef0d48abad33bfa0e50bcbaafc95630468ed0347 \
     && "$merge" == 7409b31f517e4576fc87ad18003851ce4a36135a && -z "$extra" ]] \
    || mp_die 'PR679 is not the exact reviewed, merged product'
  git merge-base --is-ancestor "$merge" "$GITHUB_SHA" \
    || mp_die 'reviewed product merge is not in the controller main history'
  local backend_hash
  backend_hash="$(git show "$merge:portal/lib/desktop_control_v2.php" | sha256sum | awk '{print $1}')" \
    || mp_die 'could not hash the merged product backend'
  [[ "$backend_hash" == f4f7557543ce04a7c588d1bc9f71efb821295f4d820a003ff0f1eaa8347a79ad ]] \
    || mp_die 'merged product backend differs from the one-file delivery'
  mp_launch_freshness_require_push_ci "$merge" ci.yml
  mp_launch_freshness_require_push_ci "$merge" companion-launch.yml
  if [[ "$GITHUB_SHA" != "$merge" ]]; then
    mp_launch_freshness_require_push_ci "$GITHUB_SHA" ci.yml
  fi
  mp_log "reviewed product verified: PR=679 head=$head merge=$merge controller=$GITHUB_SHA"
)


# No signing policy is read: this is an independently reviewed backend-only source tuple.
mp_launch_freshness_verify_source() (
  set -euo pipefail
  [[ "$#" == 1 ]] || { printf '%s\n' 'expected candidate checkout' >&2; exit 1; }
  local candidate="$1" expected actual
  [[ "$(git -C "$candidate" rev-parse HEAD)" == 4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537 \
     && -z "$(git -C "$candidate" status --porcelain --untracked-files=all)" ]] \
    || { printf '%s\n' 'fixed candidate checkout changed' >&2; exit 1; }
  [[ "$(git -C "$candidate" rev-list --parents -1 HEAD)" == '4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537 f7522b44a2d4380238400b6f8cff63af64a6c168' ]] \
    || { printf '%s\n' 'candidate is not the single reviewed change on the live base' >&2; exit 1; }
  expected='portal/lib/desktop_control_v2.php'
  actual="$(git -C "$candidate" diff --name-only f7522b44a2d4380238400b6f8cff63af64a6c168 4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537 | LC_ALL=C sort)"
  [[ "$actual" == "$expected" ]] || { printf '%s\n' 'backend correction scope changed' >&2; exit 1; }
  printf '%s\n' 'fixed one-file launch freshness backend source verified'
)

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  case "${1:-}" in
    product) shift; mp_launch_freshness_verify_product "$@" ;;
    source) shift; mp_launch_freshness_verify_source "$@" ;;
    refs) shift; mp_launch_freshness_refs "$@" ;;
    verify) shift; mp_launch_freshness_verify_artifact "$@" ;;
    *) printf '%s\n' 'usage: verify_launch_freshness_backend.sh product | source <checkout> | refs <direction> | verify <direction> <archive>' >&2; exit 1 ;;
  esac
fi
