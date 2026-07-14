#!/usr/bin/env bash
# Milepost deploy — shared helpers (Phase 1E). Sourced by the release builder, the restricted receiver,
# and the remote audit/apply logic. Pure helpers only: no side effects at source time, no secret output.
#
# All functions are fail-closed. Nothing here reads or prints config.php secret values, an SSH key, or a
# token. Do not add `set -x` anywhere in the deploy tooling.
set -euo pipefail

# --- logging (never prints secrets) ---------------------------------------------------------------
mp_log()  { printf '%s %s\n' "[milepost-deploy]" "$*"; }
mp_err()  { printf '%s %s\n' "[milepost-deploy][error]" "$*" >&2; }
mp_die()  { mp_err "$*"; exit 1; }

# --- validation -----------------------------------------------------------------------------------
mp_is_sha() { [[ "${1:-}" =~ ^[0-9a-f]{40}$ ]]; }
mp_require_sha() { mp_is_sha "${1:-}" || mp_die "not a 40-hex commit SHA: '${1:-}'"; }

mp_sha256() { # <file> -> lowercase hex
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | awk '{print $1}';
  else shasum -a 256 "$1" | awk '{print $1}'; fi
}

# Deployable portal areas (repo-relative), and the app-root-relative prefix they map to.
MP_DEPLOY_AREAS=(portal/lib portal/public portal/resources portal/cron)

# A path is deployable only if it lives under one of the deployable areas.
mp_path_is_deployable() { # <repo-relative-path>
  local p="$1" a
  for a in "${MP_DEPLOY_AREAS[@]}"; do [[ "$p" == "$a/"* ]] && return 0; done
  return 1
}

# Map a repo path (portal/lib/x) to its app-root-relative path (lib/x).
mp_to_approot() { printf '%s\n' "${1#portal/}"; }

# Forbidden extensions / kinds that must never be packaged.
mp_ext_is_forbidden() { # <path>
  case "${1,,}" in
    *.msi|*.exe|*.dll|*.pfx|*.p12|*.snk|*.key|*.pem|*.cer|*.crt|*.zip|*.7z|*.gz|*.tar|*.so|*.bin) return 0 ;;
    *) return 1 ;;
  esac
}

# An app-root-relative path is SAFE only if: relative, no traversal, no leading slash, no NUL, no
# backslash, no drive letter, not empty, no '.'/'..' segments, and confined to lib/ public/ resources/ cron/.
mp_approot_path_is_safe() { # <app-root-relative-path>
  local p="$1"
  [[ -n "$p" ]] || return 1
  [[ "$p" != /* ]] || return 1                      # no absolute
  [[ "$p" != *$'\n'* && "$p" != *$'\r'* ]] || return 1
  [[ "$p" != *'\'* ]] || return 1                   # no backslash
  [[ "$p" != *:* ]] || return 1                     # no drive/colon
  case "$p" in
    ../*|*/../*|*/..|..) return 1 ;;                 # no traversal
    ./*|*/./*|*/.|.)     return 1 ;;                 # no '.' segments
  esac
  case "$p" in
    lib/*|public/*|resources/*|cron/*) : ;;
    *) return 1 ;;
  esac
  return 0
}

# Reject a manifest (TSV: <path>\t<sha256>\t<size>) that contains duplicate or case-colliding paths.
mp_check_no_dupes_or_case_collisions() { # <path-column-file>
  local f="$1" dups collisions
  dups="$(sort "$f" | uniq -d || true)"
  [[ -z "$dups" ]] || mp_die "duplicate paths in manifest: $dups"
  collisions="$(tr '[:upper:]' '[:lower:]' < "$f" | sort | uniq -d || true)"
  [[ -z "$collisions" ]] || mp_die "case-colliding paths in manifest: $collisions"
}

# Verify a staged tree against a changed-file manifest (TSV path\tsha256\tsize). Fails on any mismatch,
# missing file, unsafe path, or forbidden extension.
mp_verify_changed_manifest() { # <manifest.tsv> <staged-files-root>
  local manifest="$1" root="$2" path sha size actual asize
  [[ -f "$manifest" ]] || mp_die "changed manifest missing: $manifest"
  # Path uniqueness / case collisions.
  cut -f1 "$manifest" > "$manifest.paths.$$"
  mp_check_no_dupes_or_case_collisions "$manifest.paths.$$"
  rm -f "$manifest.paths.$$"
  while IFS=$'\t' read -r path sha size; do
    [[ -n "$path" ]] || continue
    mp_approot_path_is_safe "$path" || mp_die "unsafe path in manifest: '$path'"
    ! mp_ext_is_forbidden "$path" || mp_die "forbidden artifact in manifest: '$path'"
    [[ "$sha" =~ ^[0-9a-f]{64}$ ]] || mp_die "bad sha256 for '$path'"
    [[ "$size" =~ ^[0-9]+$ ]] || mp_die "bad size for '$path'"
    local staged="$root/$path"
    [[ -f "$staged" ]] || mp_die "staged file missing: '$path'"
    [[ -L "$staged" ]] && mp_die "staged path is a symlink: '$path'"
    actual="$(mp_sha256 "$staged")"
    [[ "$actual" == "$sha" ]] || mp_die "sha256 mismatch for '$path'"
    asize="$(wc -c < "$staged" | tr -d ' ')"
    [[ "$asize" == "$size" ]] || mp_die "size mismatch for '$path'"
  done < "$manifest"
}

# Verify a deletions manifest (one app-root-relative path per line) is well-formed + safe.
mp_verify_deletions_manifest() { # <deletions.tsv>
  local f="$1" path
  [[ -f "$f" ]] || return 0
  mp_check_no_dupes_or_case_collisions "$f"
  while IFS= read -r path; do
    [[ -n "$path" ]] || continue
    mp_approot_path_is_safe "$path" || mp_die "unsafe deletion path: '$path'"
  done < "$f"
}

# Reject a staged tree that contains any symlink, hard link (>1 link), or special file.
mp_reject_nonregular_files() { # <root>
  local root="$1" bad
  bad="$(find "$root" -type l -print -quit 2>/dev/null || true)"
  [[ -z "$bad" ]] || mp_die "symlink present in staged tree: $bad"
  # Anything that is not a regular file or directory is rejected.
  bad="$(find "$root" ! -type f ! -type d -print -quit 2>/dev/null || true)"
  [[ -z "$bad" ]] || mp_die "special/non-regular file in staged tree: $bad"
  # Hard links (link count > 1) are rejected.
  bad="$(find "$root" -type f -links +1 -print -quit 2>/dev/null || true)"
  [[ -z "$bad" ]] || mp_die "hard-linked file in staged tree: $bad"
}
