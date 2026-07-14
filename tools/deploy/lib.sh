#!/usr/bin/env bash
# Milepost deploy — shared helpers (Phase 1E). Sourced by the release builder, the restricted receiver,
# the remote audit/apply logic, and the CI gates. Pure helpers only: no side effects at source time, no
# secret output.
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
# backslash, no drive letter, not empty, no '.'/'..' segments, no control characters, and confined to
# lib/ public/ resources/ cron/.
mp_approot_path_is_safe() { # <app-root-relative-path>
  local p="$1"
  [[ -n "$p" ]] || return 1
  [[ "$p" != /* ]] || return 1                      # no absolute
  [[ "$p" != *$'\n'* && "$p" != *$'\r'* ]] || return 1
  # reject ANY control character (0x01-0x1F) — belt-and-suspenders over the newline check above.
  [[ "$p" == *[$'\x01'-$'\x1f']* ]] && return 1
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
  [[ -z "$dups" ]] || mp_die "duplicate paths: $dups"
  collisions="$(tr '[:upper:]' '[:lower:]' < "$f" | sort | uniq -d || true)"
  [[ -z "$collisions" ]] || mp_die "case-colliding paths: $collisions"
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

# ===================================================================================================
# C6 — canonical paths + containment
# ===================================================================================================

# Canonicalize a path (resolving symlinks where the path exists). Works for not-yet-existing targets.
mp_canon() { # <path> -> canonical absolute path
  local p="$1"
  if command -v realpath >/dev/null 2>&1; then realpath -m -- "$p" 2>/dev/null && return 0; fi
  if command -v readlink  >/dev/null 2>&1 && readlink -f -- "$p" >/dev/null 2>&1; then readlink -f -- "$p"; return 0; fi
  # Pure-bash fallback: resolve the directory with `cd -P`, keep the basename.
  if [[ -d "$p" ]]; then ( cd "$p" 2>/dev/null && pwd -P ) && return 0; fi
  local d b; d="$(dirname -- "$p")"; b="$(basename -- "$p")"
  ( cd "$d" 2>/dev/null && printf '%s/%s\n' "$(pwd -P)" "$b" ) || printf '%s\n' "$p"
}

# True if <child> is the same as, or lives under, <parent> (both should be canonical).
mp_path_under() { # <child> <parent>
  local c="$1" p="$2"
  [[ "$c" == "$p" || "$c" == "$p"/* ]]
}

# ===================================================================================================
# C7/C1 — archive size limits + safe archive inspection & extraction
# ===================================================================================================

# Effective compressed-archive byte limit: MP_MAX_ARCHIVE_BYTES (default 25 MiB), never above the hard
# ceiling MP_ARCHIVE_HARD_CEILING (default 100 MiB).
mp_archive_size_limit() {
  local ceiling="${MP_ARCHIVE_HARD_CEILING:-104857600}"
  local want="${MP_MAX_ARCHIVE_BYTES:-26214400}"
  [[ "$ceiling" =~ ^[0-9]+$ ]] || ceiling=104857600
  [[ "$want" =~ ^[0-9]+$ ]] || mp_die "MP_MAX_ARCHIVE_BYTES must be a non-negative integer"
  (( want <= ceiling )) || want="$ceiling"
  (( want >= 1 )) || mp_die "archive size limit must be >= 1"
  printf '%s\n' "$want"
}

# Is a single archive member name allowed? Only directories/regular files under the four deployable
# areas plus the exact manifest files. Rejects absolute, traversal, backslash/escape (which also renders
# any control char), unexpected top-level, and unsafe app paths.
mp_archive_entry_ok() { # <member-name-as-listed>
  local n="$1" isdir=0
  [[ -n "$n" ]] || return 1
  [[ "$n" != /* ]] || return 1                 # no absolute
  [[ "$n" != *'\'* ]] || return 1              # backslash — also catches any escaped control char
  case "$n" in */) isdir=1; n="${n%/}" ;; esac
  [[ -n "$n" ]] || return 1
  case "/$n/" in */../*|*/./*) return 1 ;; esac # no traversal / dot segments
  # Directory entries: only the known scaffold directories (or deeper safe dirs under a deployable area).
  if (( isdir )); then
    case "$n" in
      files|manifests|files/lib|files/public|files/resources|files/cron) return 0 ;;
      files/lib/*|files/public/*|files/resources/*|files/cron/*)
        mp_approot_path_is_safe "${n#files/}" && return 0; return 1 ;;
      *) return 1 ;;
    esac
  fi
  # File entries.
  case "$n" in
    manifests/release-metadata.json|manifests/changed.tsv|manifests/deletions.tsv|manifests/baseline.tsv)
      return 0 ;;
    files/lib/*|files/public/*|files/resources/*|files/cron/*)
      local app="${n#files/}"
      mp_approot_path_is_safe "$app" && ! mp_ext_is_forbidden "$app" && return 0
      return 1 ;;
    *) return 1 ;;
  esac
}

# Inspect an archive fully BEFORE writing any member, then extract with ownership/permissions
# neutralized into <staging>. Fails closed on size, type (symlink/hardlink/device/fifo/socket), name
# (absolute/traversal/backslash/control/empty/unexpected), duplicates, and case collisions.
mp_inspect_and_extract_archive() { # <archive> <staging-dir>
  local archive="$1" staging="$2"
  [[ -f "$archive" ]] || mp_die "archive not found: $archive"
  [[ -d "$staging" ]] || mp_die "staging dir missing: $staging"
  local limit bytes
  limit="$(mp_archive_size_limit)"
  bytes="$(wc -c < "$archive" | tr -d ' ')"
  (( bytes > 0 ))       || mp_die "archive is empty"
  (( bytes <= limit ))  || mp_die "archive too large: $bytes bytes exceeds limit $limit"

  # 1) TYPE gate — read only column 0 of the verbose listing (unambiguous regardless of the file name).
  local line ch
  while IFS= read -r line; do
    [[ -n "$line" ]] || continue
    ch="${line:0:1}"
    case "$ch" in
      -|d) : ;;
      *) mp_die "archive member is not a regular file or directory (type '$ch')" ;;
    esac
    case "$line" in *' -> '*) mp_die "archive contains a link member" ;; esac
  done < <(LC_ALL=C tar -tvzf "$archive" 2>/dev/null)

  # 2) NAME gate + duplicate/case-collision check. escape-quoting renders every control char and
  #    backslash visibly, so mp_archive_entry_ok's backslash rejection catches them.
  local names n
  names="$(mktemp)"
  while IFS= read -r n; do
    [[ -n "$n" ]] || continue
    mp_archive_entry_ok "$n" || { rm -f "$names"; mp_die "archive contains a disallowed entry: '$n'"; }
    printf '%s\n' "${n%/}" >> "$names"
  done < <(LC_ALL=C tar --quoting-style=escape -tzf "$archive" 2>/dev/null)
  mp_check_no_dupes_or_case_collisions "$names" || { rm -f "$names"; return 1; }
  rm -f "$names"

  # 3) Safe extraction — names already validated; neutralize owner/permissions; confine to staging.
  ( umask 077; tar --no-same-owner --no-same-permissions -xzf "$archive" -C "$staging" ) \
    || mp_die "archive extraction failed"

  # 4) Belt-and-suspenders: nothing non-regular slipped through.
  mp_reject_nonregular_files "$staging"
}

# ===================================================================================================
# C3 — strict state-file reader
# ===================================================================================================

# Echo the single 40-hex state SHA, or die. The state file must be a regular file containing EXACTLY one
# lowercase 40-hex SHA and an optional single trailing newline — nothing else.
mp_read_state_file() { # <state-file>
  local f="$1"
  [[ -L "$f" ]] && mp_die "state file is a symlink: $f"
  [[ -f "$f" ]] || mp_die "state file is not a regular file: $f"
  local bytes; bytes="$(wc -c < "$f" | tr -d ' ')"
  # 40 hex chars, or 40 + a single trailing newline (41 bytes).
  (( bytes == 40 || bytes == 41 )) || mp_die "state file has unexpected length ($bytes bytes)"
  local content; content="$(cat "$f")"
  [[ "$content" =~ ^[0-9a-f]{40}$ ]] || mp_die "state file does not contain exactly one 40-hex SHA"
  printf '%s\n' "$content"
}

# ===================================================================================================
# C5 — git tree-mode validation
# ===================================================================================================

# Die unless <path> in <commitish> is a normal regular blob with an approved mode (100644/100755).
# Rejects symlink mode (120000), gitlink/submodule (160000), and trees where a file is expected.
mp_git_require_regular_blob() { # <commitish> <path>
  local c="$1" p="$2" line mode rest type
  line="$(git ls-tree "$c" -- "$p" 2>/dev/null || true)"
  [[ -n "$line" ]] || mp_die "path not found as a tree entry in $c: $p"
  mode="${line%% *}"; rest="${line#* }"; type="${rest%% *}"
  [[ "$type" == "blob" ]] || mp_die "not a regular blob (type=$type) in $c: $p"
  case "$mode" in
    100644|100755) : ;;
    120000) mp_die "symlink mode (120000) is not deployable: $p" ;;
    160000) mp_die "gitlink/submodule (160000) is not deployable: $p" ;;
    *) mp_die "disallowed git mode $mode for: $p" ;;
  esac
}

# ===================================================================================================
# C8 — acceptance URL validation
# ===================================================================================================

mp_validate_https_base_url() { # <url>
  local u="$1"
  [[ -n "$u" ]] || mp_die "acceptance base URL is empty"
  [[ "$u" == https://* ]] || mp_die "acceptance base URL must be https:// (got a non-HTTPS URL)"
  [[ "$u" != *[$' \t\n\r']* ]] || mp_die "acceptance base URL must not contain whitespace"
  [[ "$u" != *'@'* ]] || mp_die "acceptance base URL must not embed credentials (@)"
  [[ "$u" != *'?'* ]] || mp_die "acceptance base URL must not contain a query string"
  [[ "$u" != *'#'* ]] || mp_die "acceptance base URL must not contain a fragment"
}

# ===================================================================================================
# C2 — CI-status gate (latest completed push run must be success)
# ===================================================================================================

# Require the LATEST completed push-event ci.yml run for <sha> to have concluded success. A newer failed
# run after an older success REFUSES. Uses the read-only GH token via `gh` (GH_TOKEN in the environment).
mp_require_green_latest_push_ci() { # <owner/repo> <sha>
  local repo="$1" sha="$2" concl
  mp_is_sha "$sha" || mp_die "CI lookup: not a 40-hex SHA"
  command -v gh >/dev/null 2>&1 || mp_die "CI lookup: gh CLI is required"
  concl="$(gh api \
    "repos/$repo/actions/workflows/ci.yml/runs?head_sha=$sha&event=push&status=completed&per_page=100" \
    --jq "[.workflow_runs[] | select(.head_sha==\"$sha\" and .event==\"push\")] | sort_by(.run_started_at) | last | .conclusion // \"\"" \
    2>/dev/null || echo "")"
  [[ "$concl" == "success" ]] \
    || mp_die "REFUSED: latest completed push-event ci.yml run for $sha is '${concl:-none}' (need success)"
}
