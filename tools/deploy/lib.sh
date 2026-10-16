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
mp_ext_is_forbidden() { # <path> [baseline]
  case "${1,,}" in
    *.msi|*.exe|*.dll|*.pfx|*.p12|*.snk|*.key|*.pem|*.cer|*.crt|*.zip|*.7z|*.gz|*.tar|*.so|*.bin) return 0 ;;
    # Retired operational namespace and service units must never be added to a
    # public tree again. Keep these valid as baseline/deletion paths so the
    # canonical release can remove old files and preserve rollback evidence.
    public/mc-tunnel-kit|public/mc-tunnel-kit/*|public/*.service) [[ "${2:-}" != baseline ]]; return ;;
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
  [[ "$p" != *\\* ]] || return 1                   # no backslash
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

# ===================================================================================================
# C15 — git file-mode helpers (only 100644/100755 are deployable)
# ===================================================================================================
mp_mode_is_valid() { case "${1:-}" in 100644|100755) return 0 ;; *) return 1 ;; esac; }
mp_mode_is_exec()  { [[ "${1:-}" == "100755" ]]; }
mp_mode_perms()    { case "${1:-}" in 100644) printf '644\n' ;; 100755) printf '755\n' ;; *) mp_die "bad git mode: ${1:-}" ;; esac; }

# C19 — read a regular file's EXACT permission mode, normalized to three octal digits (e.g. 644, 755, 666).
# Portable across GNU stat (-c '%a') and BSD stat (-f '%Lp'). Strips a single leading zero; leaves any
# special-bit prefix (e.g. setuid 4755) intact so it can never be mistaken for a plain 755.
mp_file_mode() { # <file>
  local f="$1" m=""
  m="$(stat -c '%a' "$f" 2>/dev/null)" || m="$(stat -f '%Lp' "$f" 2>/dev/null)" || return 1
  [[ -n "$m" ]] || return 1
  [[ "$m" == 0[0-7][0-7][0-7] ]] && m="${m#0}"
  printf '%s\n' "$m"
}
# True iff <file>'s exact mode equals the perms of the approved git <mode> (only 644 or 755 are approved).
mp_mode_matches() { # <file> <100644|100755>
  local perm expected
  perm="$(mp_file_mode "$1")" || return 1
  expected="$(mp_mode_perms "$2")"
  [[ "$perm" == "$expected" ]]
}

# C20 — a regular file's hard-link count (portable across GNU/BSD stat). A deployable file must have
# exactly one link; any higher count is treated as drift and refused.
mp_file_nlink() { # <file>
  local f="$1" n=""
  n="$(stat -c '%h' "$f" 2>/dev/null)" || n="$(stat -f '%l' "$f" 2>/dev/null)" || { printf '1\n'; return 0; }
  [[ "$n" =~ ^[0-9]+$ ]] || n=1
  printf '%s\n' "$n"
}
mp_is_hardlinked() { # <file> -> 0 (true) if link count > 1
  local n; n="$(mp_file_nlink "$1")"; (( n > 1 )); }

# Verify a staged tree against a changed-file manifest (TSV path\tsha256\tsize\tmode). Fails on any
# mismatch, missing file, unsafe path, forbidden extension, bad mode, or a stray field/control char.
mp_verify_changed_manifest() { # <manifest.tsv> <staged-files-root>
  local manifest="$1" root="$2" path sha size mode extra actual asize
  [[ -f "$manifest" ]] || mp_die "changed manifest missing: $manifest"
  # Path uniqueness / case collisions.
  cut -f1 "$manifest" > "$manifest.paths.$$"
  mp_check_no_dupes_or_case_collisions "$manifest.paths.$$"
  rm -f "$manifest.paths.$$"
  while IFS=$'\t' read -r path sha size mode extra; do
    [[ -n "$path" ]] || continue
    [[ -z "$extra" ]] || mp_die "changed manifest row has too many fields: '$path'"
    [[ "$path" != *[$'\x01'-$'\x1f']* ]] || mp_die "control char in changed path: '$path'"
    mp_approot_path_is_safe "$path" || mp_die "unsafe path in manifest: '$path'"
    ! mp_ext_is_forbidden "$path" || mp_die "forbidden artifact in manifest: '$path'"
    [[ "$sha" =~ ^[0-9a-f]{64}$ ]] || mp_die "bad sha256 for '$path'"
    [[ "$size" =~ ^[0-9]+$ ]] || mp_die "bad size for '$path'"
    mp_mode_is_valid "$mode" || mp_die "bad git mode '$mode' for '$path'"
    local staged="$root/$path"
    [[ -f "$staged" ]] || mp_die "staged file missing: '$path'"
    [[ -L "$staged" ]] && mp_die "staged path is a symlink: '$path'"
    actual="$(mp_sha256 "$staged")"
    [[ "$actual" == "$sha" ]] || mp_die "sha256 mismatch for '$path'"
    asize="$(wc -c < "$staged" | tr -d ' ')"
    [[ "$asize" == "$size" ]] || mp_die "size mismatch for '$path'"
  done < "$manifest"
}

# C14 — Verify a baseline manifest (TSV path\tsha256\tsize\tmode) as strictly as the changed manifest:
# exactly four fields, safe app path, 64-hex sha, non-negative size, approved mode, no dup/case-collision,
# no forbidden extension, no control chars. (The baseline is the FULL current tree, so it legitimately
# overlaps both changed and deleted paths; the incompatible-role check that a single path is never both
# CHANGED and DELETED lives in mp_check_changed_deleted_disjoint.)
mp_verify_baseline_manifest() { # <baseline.tsv>
  local manifest="$1" path sha size mode extra
  [[ -f "$manifest" ]] || mp_die "baseline manifest missing: $manifest"
  cut -f1 "$manifest" > "$manifest.paths.$$"
  mp_check_no_dupes_or_case_collisions "$manifest.paths.$$"
  rm -f "$manifest.paths.$$"
  while IFS=$'\t' read -r path sha size mode extra; do
    [[ -n "$path" ]] || continue
    [[ -z "$extra" ]] || mp_die "baseline row has too many fields: '$path'"
    [[ "$path" != *[$'\x01'-$'\x1f']* ]] || mp_die "control char in baseline path: '$path'"
    mp_approot_path_is_safe "$path" || mp_die "unsafe baseline path: '$path'"
    ! mp_ext_is_forbidden "$path" baseline || mp_die "forbidden artifact in baseline: '$path'"
    [[ "$sha" =~ ^[0-9a-f]{64}$ ]] || mp_die "bad baseline sha256 for '$path'"
    [[ "$size" =~ ^[0-9]+$ ]] || mp_die "bad baseline size for '$path'"
    mp_mode_is_valid "$mode" || mp_die "bad baseline git mode '$mode' for '$path'"
  done < "$manifest"
}

# A single app path must never be BOTH changed and deleted (the real incompatible-manifest-role check).
mp_check_changed_deleted_disjoint() { # <changed.tsv> <deletions.tsv>
  local changed="$1" deletions="$2" both
  [[ -s "$changed" && -s "$deletions" ]] || return 0
  both="$(comm -12 <(cut -f1 "$changed" | sort -u) <(sort -u "$deletions") || true)"
  [[ -z "$both" ]] || mp_die "path is both changed and deleted: $both"
}

# Verify a deletions manifest (one app-root-relative path per line) is well-formed + safe.
mp_verify_deletions_manifest() { # <deletions.tsv>
  local f="$1" path
  [[ -f "$f" ]] || return 0
  mp_check_no_dupes_or_case_collisions "$f"
  while IFS= read -r path; do
    [[ -n "$path" ]] || continue
    [[ "$path" != *[$'\x01'-$'\x1f']* ]] || mp_die "control char in deletion path: '$path'"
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
# EC2 deployment-root validation (Phase 1E.2). The Milepost portal runs on EC2 (Ubuntu + Apache) under
# an application root (MP_PORTAL_ROOT, e.g. /srv/8west/apps/milepost/current) whose `public/` child is the
# Apache DocumentRoot (MP_DOCROOT). These helpers fail closed on a misconfigured receiver.conf so the
# deploy tooling can never (a) target a broad/critical path, or (b) accept an app root whose DocumentRoot
# relationship is wrong. They replace the HostGator-era "portal is nested under public_html" model, where
# the served root was an ANCESTOR of the app root; on EC2 the served root is the app root's `public/` CHILD.
# ===================================================================================================

# True (0) if <canonical-abs-path> is a broad/critical root the tooling must never use as the application
# root or the DocumentRoot — even if receiver.conf is misconfigured or a value leaked from the environment.
# It refuses the explicit critical roots (/, /srv, /srv/8west, /home, …) AND anything shallower than four
# path segments (so /srv/8west/apps/milepost [4-listed] and /home/x [2] are refused, while the approved
# /srv/8west/apps/milepost/current [5] and deep throwaway test fixtures pass). Never resolves or writes.
mp_root_is_broad() { # <canonical-abs-path>
  local p="$1"
  [[ "$p" == /* ]] || return 0                        # a non-absolute/empty path is unusable → treat as broad
  case "$p" in
    /|/srv|/srv/8west|/srv/8west/apps|/srv/8west/apps/milepost \
    |/home|/root|/etc|/usr|/bin|/sbin|/lib|/lib64|/var|/opt|/tmp|/boot|/dev|/proc|/sys|/run|/mnt|/media)
      return 0 ;;
  esac
  local rest="${p#/}" ; local -a segs=()
  IFS=/ read -ra segs <<<"$rest"
  (( ${#segs[@]} >= 4 )) || return 0                   # too shallow to be a real Milepost application root
  return 1
}

# True (0) if <canonical-docroot> is exactly <canonical-approot>/public — the documented EC2 relationship
# (Apache DocumentRoot = application-root/public). Any other relationship is refused by the caller.
mp_docroot_matches_approot() { # <canonical-approot> <canonical-docroot>
  [[ -n "$1" && -n "$2" && "$2" == "$1/public" ]]
}

# Validate the EC2 application root + DocumentRoot pair and the external-state containment, all fail-closed.
# Echoes nothing; dies (mp_die) on any violation. Args are the RAW (pre-canonical) configured paths; every
# comparison is done on canonical forms so a symlinked component cannot smuggle a path past a check.
#   <app-root> <docroot> <state-or-empty> <state-parent-or-empty> <backup-or-empty> <lock-or-empty> <here-or-empty>
# Rules enforced:
#   * the app root and the DocumentRoot exist, are directories, and are NOT symlinks themselves;
#   * neither the app root nor the DocumentRoot is a broad/critical/too-shallow path;
#   * the DocumentRoot is exactly <app-root>/public (the documented relationship);
#   * every supplied state/backup/lock/tooling path resolves OUTSIDE the application root (hence outside the
#     served DocumentRoot, which is a child of the app root) — deploy state can never live in the deployable
#     or web-served tree, and a deployment payload can never rewrite the receiver, its backups, or its state.
mp_validate_ec2_roots() { # <approot> <docroot> [state] [state_parent] [backup] [lock] [here]
  local approot="$1" docroot="$2" state="${3:-}" stateparent="${4:-}" backup="${5:-}" lock="${6:-}" here="${7:-}"
  [[ -n "$approot" ]] || mp_die "application root is empty"
  [[ -n "$docroot" ]] || mp_die "DocumentRoot is empty"
  [[ -d "$approot" ]] || mp_die "application root does not exist: $approot"
  [[ -L "$approot" ]] && mp_die "application root is a symlink; refusing: $approot"
  [[ -d "$docroot" ]] || mp_die "DocumentRoot does not exist: $docroot"
  [[ -L "$docroot" ]] && mp_die "DocumentRoot is a symlink; refusing: $docroot"

  local approot_c docroot_c
  approot_c="$(mp_canon "$approot")"
  docroot_c="$(mp_canon "$docroot")"
  ! mp_root_is_broad "$approot_c" || mp_die "application root resolves to a broad/critical path; refusing: $approot_c"
  ! mp_root_is_broad "$docroot_c" || mp_die "DocumentRoot resolves to a broad/critical path; refusing: $docroot_c"
  mp_docroot_matches_approot "$approot_c" "$docroot_c" \
    || mp_die "DocumentRoot ($docroot_c) is not exactly <application-root>/public ($approot_c/public); refusing"

  local pair name p canon
  for pair in "state:$state" "state-parent:$stateparent" "backup:$backup" "lock:$lock" "tooling:$here"; do
    name="${pair%%:*}"; p="${pair#*:}"
    [[ -n "$p" ]] || continue
    canon="$(mp_canon "$p")"
    mp_path_under "$canon" "$approot_c" && mp_die "$name path resolves inside the application root (deployable/served tree): $canon"
  done
  return 0
}

# ===================================================================================================
# C7/C1 — archive size limits + safe archive inspection & extraction
# ===================================================================================================

# A server-configurable numeric limit with a conservative default and a hard ceiling it can never exceed.
mp_limit() { # <ENV_VAR_NAME> <default> <ceiling>
  local name="$1" def="$2" ceil="$3" val="${!1:-}"
  [[ "$ceil" =~ ^[0-9]+$ ]] || ceil="$def"
  [[ -z "$val" ]] && val="$def"
  [[ "$val" =~ ^[0-9]+$ ]] || mp_die "$name must be a non-negative integer"
  (( val <= ceil )) || val="$ceil"
  (( val >= 1 )) || mp_die "$name must be >= 1"
  printf '%s\n' "$val"
}

# Effective compressed-archive byte limit (default 25 MiB, hard ceiling 100 MiB).
mp_archive_size_limit()  { mp_limit MP_MAX_ARCHIVE_BYTES      26214400  104857600; }
# Cap on total decompressed tar bytes written to disk (bounds a decompression bomb). Default 60 MiB / 220 MiB.
mp_uncompressed_limit()  { mp_limit MP_MAX_UNCOMPRESSED_BYTES 62914560  230686720; }
# Max number of archive members. Default 5000 / hard 50000.
mp_members_limit()       { mp_limit MP_MAX_ARCHIVE_MEMBERS    5000      50000; }
# Max size of any single regular file. Default 5 MiB / hard 25 MiB.
mp_file_limit()          { mp_limit MP_MAX_FILE_BYTES         5242880   26214400; }
# Max total uncompressed regular-file bytes. Default 50 MiB / hard 200 MiB.
mp_total_limit()         { mp_limit MP_MAX_TOTAL_BYTES        52428800  209715200; }
# Max size of any single manifest file. Default 5 MiB / hard 25 MiB.
mp_manifest_limit()      { mp_limit MP_MAX_MANIFEST_BYTES     5242880   26214400; }

# Is a single archive member name allowed? Only directories/regular files under the four deployable
# areas plus the exact manifest files. Rejects absolute, traversal, backslash/escape (which also renders
# any control char), unexpected top-level, and unsafe app paths.
mp_archive_entry_ok() { # <member-name-as-listed>
  local n="$1" isdir=0
  [[ -n "$n" ]] || return 1
  [[ "$n" != /* ]] || return 1                 # no absolute
  [[ "$n" != *\\* ]] || return 1              # backslash — also catches any escaped control char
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
# neutralized into <staging>. Fails closed on: compressed size; a decompression bomb (bounded, capped
# decompression to a plain tar on disk); member count; per-file size; total uncompressed bytes; type
# (symlink/hardlink/device/fifo/socket/sparse rejected — only regular files and dirs); name
# (absolute/traversal/backslash/control/empty/unexpected); duplicates; case collisions; and a corrupt or
# truncated archive. `tar` listings are MATERIALIZED to private temp files and each tar exit is checked
# (never hidden inside a process substitution). After extraction it INDEPENDENTLY re-confirms member
# count, total bytes, and every file's size.
mp_inspect_and_extract_archive() { # <archive> <staging-dir> [entry-validator-fn]
  # The entry-validator defaults to the portal-release allow-list (mp_archive_entry_ok); a caller may pass
  # a different fail-closed validator (e.g. the Phase 4A.4 migration package's two-file allow-list). Every
  # other defense — size, decompression-bomb, type, count, duplicates, extraction, post-verify — is shared.
  local archive="$1" staging="$2" entry_ok="${3:-mp_archive_entry_ok}"
  [[ -f "$archive" ]] || mp_die "archive not found: $archive"
  [[ -d "$staging" ]] || mp_die "staging dir missing: $staging"

  local zbytes zlimit uncap maxmem maxfile maxtotal
  zlimit="$(mp_archive_size_limit)"; uncap="$(mp_uncompressed_limit)"
  maxmem="$(mp_members_limit)"; maxfile="$(mp_file_limit)"; maxtotal="$(mp_total_limit)"
  zbytes="$(wc -c < "$archive" | tr -d ' ')"
  (( zbytes > 0 ))       || mp_die "archive is empty"
  (( zbytes <= zlimit )) || mp_die "archive too large: $zbytes compressed bytes exceeds limit $zlimit"

  local work plain listing names
  work="$(mktemp -d)"; plain="$work/plain.tar"; listing="$work/listing.txt"; names="$work/names.txt"

  # 0) Decompress to a CAPPED plain tar on disk while CAPTURING every pipeline status (C18). `head -c`
  #    stops reading at cap+1 bytes so a gzip bomb cannot fill the disk. We then evaluate:
  #      - oversized output (> cap) is rejected as a bomb EVEN IF gzip took SIGPIPE from the bounded head;
  #      - otherwise gzip MUST have exited 0 — a truncated stream, bad CRC/trailer, malformed concatenated
  #        member, or any partial output from a failed decompression is rejected, even if the partial
  #        bytes happen to form a listable tar.
  #    The pipeline runs as an `if` condition so `set -e` does not fire before we read PIPESTATUS.
  local psz gzs heads; local -a ps=()
  if gzip -dc "$archive" 2>/dev/null | head -c "$(( uncap + 1 ))" > "$plain"; then ps=("${PIPESTATUS[@]}"); else ps=("${PIPESTATUS[@]}"); fi
  gzs="${ps[0]:-1}"; heads="${ps[1]:-1}"
  psz="$(wc -c < "$plain" | tr -d ' ')"
  (( psz <= uncap )) || { rm -rf "$work"; mp_die "decompressed size exceeds $uncap bytes (possible decompression bomb)"; }
  (( psz > 0 ))      || { rm -rf "$work"; mp_die "archive did not decompress (corrupt or not gzip)"; }
  (( gzs == 0 ))     || { rm -rf "$work"; mp_die "gzip did not decompress cleanly — truncated, bad CRC/trailer, or corrupt (status $gzs); refusing a partially-decompressed archive"; }
  (( heads == 0 ))   || { rm -rf "$work"; mp_die "bounded reader failed while capturing the decompressed stream (status $heads)"; }

  # 1) MATERIALIZE the verbose + name listings from the bounded plain tar; check each tar exit code.
  if ! LC_ALL=C tar --numeric-owner -tvf "$plain" > "$listing" 2>/dev/null; then rm -rf "$work"; mp_die "archive listing failed (corrupt or truncated archive)"; fi
  if ! LC_ALL=C tar --quoting-style=escape -tf "$plain" > "$names" 2>/dev/null; then rm -rf "$work"; mp_die "archive name listing failed (corrupt or truncated archive)"; fi

  # 2) TYPE + size + member-count gate over the materialized verbose listing.
  local line ch sz members=0 total=0
  local -a tar_fields=()
  while IFS= read -r line; do
    [[ -n "$line" ]] || continue
    members=$((members+1))
    (( members <= maxmem )) || { rm -rf "$work"; mp_die "archive has too many members (> $maxmem)"; }
    ch="${line:0:1}"
    case "$line" in *' -> '*|*' link to '*) rm -rf "$work"; mp_die "archive contains a link member" ;; esac
    case "$ch" in
      d) : ;;
      -) read -r -a tar_fields <<<"$line"
         sz="${tar_fields[2]:-}"
         [[ "$sz" =~ ^[0-9]+$ ]] || { rm -rf "$work"; mp_die "cannot account for a member's size (unexpected listing format)"; }
         (( sz <= maxfile )) || { rm -rf "$work"; mp_die "archive member exceeds max file size ($maxfile)"; }
         total=$((total+sz))
         (( total <= maxtotal )) || { rm -rf "$work"; mp_die "archive total uncompressed bytes exceed $maxtotal"; }
         ;;
      *) rm -rf "$work"; mp_die "archive member is not a regular file or directory (type '$ch')" ;;
    esac
  done < "$listing"

  # 3) NAME gate + duplicate/case-collision check (escape-quoting renders control chars/backslashes visibly).
  local n normalized="$work/normalized.txt"; : > "$normalized"
  while IFS= read -r n; do
    [[ -n "$n" ]] || continue
    "$entry_ok" "$n" || { rm -rf "$work"; mp_die "archive contains a disallowed entry: '$n'"; }
    printf '%s\n' "${n%/}" >> "$normalized"
  done < "$names"
  mp_check_no_dupes_or_case_collisions "$normalized" || { rm -rf "$work"; mp_die "duplicate/case-colliding archive entries"; }

  # 4) Safe extraction from the bounded PLAIN tar — names already validated; neutralize owner/permissions;
  #    confine to staging. (No gzip here: the plain tar is size-bounded.)
  ( umask 077; tar --no-same-owner --no-same-permissions -xf "$plain" -C "$staging" ) \
    || { rm -rf "$work"; mp_die "archive extraction failed"; }
  rm -rf "$work"

  # 5) Independent POST-EXTRACTION confirmation (do not trust the pre-extraction listing alone).
  mp_reject_nonregular_files "$staging"
  local acount atotal fsz f
  acount="$(find "$staging" -mindepth 1 | wc -l | tr -d ' ')"
  (( acount <= maxmem )) || mp_die "extracted tree has too many entries (> $maxmem)"
  atotal=0
  while IFS= read -r -d '' f; do
    fsz="$(wc -c < "$f" | tr -d ' ')"
    (( fsz <= maxfile )) || mp_die "extracted file exceeds max file size: ${f#"$staging"/}"
    atotal=$((atotal+fsz))
    (( atotal <= maxtotal )) || mp_die "extracted total bytes exceed $maxtotal"
  done < <(find "$staging" -type f -print0)
}

# C11 — every manifest file must be a regular file no larger than the manifest byte cap.
mp_check_manifest_sizes() { # <manifests-dir>
  local dir="$1" mlimit f sz; mlimit="$(mp_manifest_limit)"
  for f in "$dir"/release-metadata.json "$dir"/changed.tsv "$dir"/deletions.tsv "$dir"/baseline.tsv; do
    [[ -e "$f" ]] || continue
    [[ -f "$f" && ! -L "$f" ]] || mp_die "manifest is not a regular file: ${f##*/}"
    sz="$(wc -c < "$f" | tr -d ' ')"
    (( sz <= mlimit )) || mp_die "manifest ${f##*/} exceeds $mlimit bytes"
  done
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
# Echoes the approved 6-digit git mode on success.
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
  printf '%s\n' "$mode"
}

# ===================================================================================================
# C13 — live-tree path safety (reject symlink/special components; confine to the portal root)
# ===================================================================================================

# True if any EXISTING component of <root>/<app-rel> (including the target) is a symlink.
mp_live_has_symlinked_component() { # <root> <app-rel>
  local root="$1" rel="$2" comp cur
  cur="$root"
  local -a parts=()
  IFS=/ read -ra parts <<<"$rel"
  for comp in "${parts[@]:-}"; do
    [[ -n "$comp" ]] || continue
    cur="$cur/$comp"
    [[ -L "$cur" ]] && return 0
  done
  return 1
}

# Validate a manifested live target before ANY read/backup/write/rename/delete. Dies unless: the app path
# is safe; no existing component is a symlink (lstat semantics); the nearest existing parent canonicalizes
# to somewhere under the canonical portal root; and the target itself, if it exists, is a regular file
# (never a symlink or special object). Echoes the concrete live path on success.
mp_safe_live_target() { # <portal-root> <app-rel>
  local root="$1" rel="$2" live parent existing canon rootcanon
  mp_approot_path_is_safe "$rel" || mp_die "unsafe live path: '$rel'"
  live="$root/$rel"
  ! mp_live_has_symlinked_component "$root" "$rel" || mp_die "live path has a symlinked component: '$rel'"
  if [[ -e "$live" ]]; then
    [[ -L "$live" ]] && mp_die "live target is a symlink: '$rel'"
    [[ -f "$live" ]] || mp_die "live target exists and is not a regular file: '$rel'"
    mp_is_hardlinked "$live" && mp_die "live target is hard-linked (link count > 1): '$rel'"   # C20
  fi
  parent="$(dirname "$live")"; existing="$parent"
  while [[ ! -e "$existing" && "$existing" != "/" && "$existing" != "." ]]; do existing="$(dirname "$existing")"; done
  canon="$(mp_canon "$existing")"; rootcanon="$(mp_canon "$root")"
  mp_path_under "$canon" "$rootcanon" || mp_die "live path escapes the portal root: '$rel'"
  printf '%s\n' "$live"
}

# ===================================================================================================
# C16 — race-safe lock with an ownership token
# ===================================================================================================

mp_nonce() {
  if [[ -r /dev/urandom ]]; then head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n';
  else printf '%s%s%s' "$$" "${RANDOM:-0}" "${RANDOM:-0}"; fi
}

# Acquire the lock atomically (mkdir) and stamp an ownership token INSIDE it. Echoes the token; dies on
# contention. A stale lock is left fail-closed for manual inspection (never force-removed here).
mp_lock_acquire() { # <lockdir>
  local lock="$1" token
  mkdir "$lock" 2>/dev/null || mp_die "deployment lock is held ($lock) — another deploy is in progress"
  token="lock-$$-$(mp_nonce)"
  printf '%s\n' "$token" > "$lock/owner"
  printf '%s\n' "$token"
}

# Release the lock ONLY if the stored token matches ours. A lock owned by another process is left intact.
mp_lock_release() { # <lockdir> <token>
  local lock="$1" token="$2" cur
  [[ -n "$token" && -d "$lock" ]] || return 0
  cur="$(cat "$lock/owner" 2>/dev/null || true)"
  [[ "$cur" == "$token" ]] || return 0
  rm -f "$lock/owner" 2>/dev/null || true
  rmdir "$lock" 2>/dev/null || true
  return 0
}

# ===================================================================================================
# R2 cold window — the root carrier's Milepost adapter contract (remote_apply.sh cold-* phases only)
# ===================================================================================================
# The root carrier (ID deploy/cold_window.py, installed by root at /usr/local/libexec/8west/cold-window) runs
# the root-installed copies of remote_apply.sh/lib.sh from MP_COLD_ADAPTER_DIR with fixed, server-pinned values
# from its root-owned profile. A deploy-owned receiver.conf or the SSH environment can never select a cold
# phase, path, metadata contract or recovery input: the receiver clears every cold name and only execs the fixed
# sudo entry, and the ordinary audit/adopt/deploy modes refuse any inherited cold value.
MP_COLD_ADAPTER_DIR="/usr/local/libexec/8west/cold-window.d/milepost"
MP_COLD_STATE_ROOT="/var/lib/8west-cold-window"

# Server-pinned file and directory metadata contracts. legacy: the exact Git permission bits (644/755) with
# 755 directories. fpm: the dedicated-runtime contract mpdeploy:eightwest-milepost, 0640 files (0750 for Git
# 100755) and 0750 directories. Both refuse group/other write. Owner/group come from the carrier profile.
mp_contract_file_perms() { # <legacy|fpm> <git-mode>
  case "${1:-}:${2:-}" in
    legacy:100644) printf '644\n' ;;
    legacy:100755) printf '755\n' ;;
    fpm:100644)    printf '640\n' ;;
    fpm:100755)    printf '750\n' ;;
    *) mp_die "unsupported metadata contract '${1:-}' for git mode '${2:-}'" ;;
  esac
}
mp_contract_dir_perms() { # <legacy|fpm>
  case "${1:-}" in
    legacy) printf '755\n' ;;
    fpm)    printf '750\n' ;;
    *) mp_die "unsupported metadata contract '${1:-}'" ;;
  esac
}

# Live baseline mode check: in a cold phase against the CURRENT server-pinned contract (a tree already moved to
# the fpm contract carries 0640, not Git 644); on the ordinary path the exact Git mode, unchanged.
mp_live_mode_matches() { # <file> <git-mode>
  if [[ -n "${MP_COLD_CURRENT_CONTRACT:-}" ]]; then
    [[ "$(mp_file_mode "$1")" == "$(mp_contract_file_perms "$MP_COLD_CURRENT_CONTRACT" "$2")" ]]
  else
    mp_mode_matches "$1" "$2"
  fi
}

# True when <path> is a physical directory owned by <uid> without group/other write.
mp_cold_private_dir() { # <path> <uid> [exact-mode]
  local p="$1" uid="$2" want="${3:-}" m
  [[ -d "$p" && ! -L "$p" ]] || return 1
  [[ "$(stat -c '%u' -- "$p" 2>/dev/null)" == "$uid" ]] || return 1
  m="$(stat -c '%a' -- "$p" 2>/dev/null)" || return 1
  (( (8#$m & 8#022) == 0 )) || return 1
  [[ -z "$want" || "$m" == "$want" ]]
}

# Refuse unless this process is the carrier's child: real root, the root-installed adapter directory, the
# root-only operation slot under the carrier state root and that slot's artifact. The harness-only test root
# (MP_COLD_TEST_ROOT) is honored only for a non-root caller and maps the same checks onto its own uid.
mp_cold_require_carrier() { # <script-dir> <archive>
  local here="$1" archive="$2" root="$MP_COLD_STATE_ROOT" adapter="$MP_COLD_ADAPTER_DIR" uid=0
  if [[ -n "${MP_COLD_TEST_ROOT:-}" ]]; then
    (( EUID != 0 )) || mp_die "the cold test root is never honored for real root"
    [[ "$MP_COLD_TEST_ROOT" == /* && "${MP_COLD_TEST_ROOT##*/}" == mp-cold-test.* ]] || mp_die "invalid cold test root"
    uid="$(id -u)"
    mp_cold_private_dir "$MP_COLD_TEST_ROOT" "$uid" 700 || mp_die "the cold test root is not this user's private directory"
    root="$MP_COLD_TEST_ROOT/var/lib/8west-cold-window"; adapter="$here"
  else
    (( EUID == 0 )) || mp_die "cold phases run only as the root carrier's child"
    [[ "$here" == "$adapter" ]] || mp_die "cold phases run only from the root-installed adapter directory"
  fi
  mp_cold_private_dir "$adapter" "$uid" || mp_die "the cold adapter directory is not protected"
  [[ "${COLD_WINDOW_OPERATION:-}" =~ ^[0-9a-f]{32}$ ]] || mp_die "missing cold operation id"
  [[ "${COLD_WINDOW_SLOT:-}" == "$root/$COLD_WINDOW_OPERATION/milepost" ]] || mp_die "the cold slot is not the carrier slot"
  mp_cold_private_dir "$COLD_WINDOW_SLOT" "$uid" 700 || mp_die "the cold slot is not root-only"
  [[ "$archive" == "$COLD_WINDOW_SLOT/artifact" && -f "$archive" && ! -L "$archive" ]] || mp_die "the cold artifact is not the slot artifact"
  if mp_is_sha "${MP_COLD_TARGET_SHA:-}" && mp_is_sha "${MP_COLD_EXPECTED_CURRENT:-}"; then :; else
    mp_die "missing permit-bound target/expected_current"
  fi
  [[ -n "${MP_COLD_LOCK_TOKEN:-}" && -n "${MP_COLD_PILOT_TOKEN:-}" ]] || mp_die "missing carrier lock tokens"
  mp_contract_dir_perms "${MP_COLD_CURRENT_CONTRACT:-}" >/dev/null
  mp_contract_dir_perms "${MP_COLD_TARGET_CONTRACT:-}" >/dev/null
  [[ "${MP_COLD_CODE_OWNER:-}" =~ ^[a-z_][a-z0-9_-]*$ && "${MP_COLD_CODE_GROUP:-}" =~ ^[a-z_][a-z0-9_-]*$ ]] \
    || mp_die "missing server-pinned code owner/group"
}

# The carrier took the existing mkdir+owner token lock; a cold phase only verifies it and never releases it.
mp_cold_verify_token() { # <lockdir> <token>
  local lock="$1" token="$2"
  [[ -n "$token" && -d "$lock" && ! -L "$lock" && -f "$lock/owner" && ! -L "$lock/owner" ]] \
    || mp_die "cold token lock is not held: $lock"
  [[ "$(cat -- "$lock/owner" 2>/dev/null)" == "$token" ]] || mp_die "cold token lock is held by another owner: $lock"
}

# The carrier's inverse map must cover EXACTLY the planned leaves: every replaced/deleted leaf has an accepted-source
# restore row with its live baseline digest and exact prior uid/gid/mode; every created leaf has a remove row.
mp_cold_validate_inverse_map() { # <inverse.tsv> <plan.tsv>
  local inv="$1" plan="$2" op path sha uid gid mode extra want got
  [[ -f "$inv" && ! -L "$inv" && -f "$plan" && ! -L "$plan" ]] || mp_die "the cold inverse map or plan is missing"
  while IFS=$'\t' read -r op path sha uid gid mode extra; do
    [[ -z "$extra" ]] || mp_die "inverse row has too many fields"
    mp_approot_path_is_safe "$path" || mp_die "unsafe inverse path: '$path'"
    [[ "$sha" =~ ^[0-9a-f]{64}$ ]] || mp_die "bad inverse sha for '$path'"
    case "$op" in
      restore) [[ "$uid" =~ ^[0-9]+$ && "$gid" =~ ^[0-9]+$ && "$mode" =~ ^0[0-7]{3}$ ]] || mp_die "bad prior metadata for '$path'" ;;
      remove)  [[ "$uid:$gid:$mode" == "-:-:-" ]] || mp_die "a remove row carries metadata: '$path'" ;;
      *) mp_die "unknown inverse operation '$op'" ;;
    esac
  done < "$inv"
  want="$(awk -F'\t' '$1=="replace"||$1=="delete"{print "restore\t"$2"\t"$3} $1=="create"{print "remove\t"$2"\t"$3}' "$plan" | LC_ALL=C sort)"
  got="$(cut -f1-3 "$inv" | LC_ALL=C sort)"
  [[ "$want" == "$got" ]] || mp_die "the cold inverse map does not cover exactly the planned leaves"
  [[ -z "$(cut -f2 "$inv" | LC_ALL=C sort | uniq -d)" ]] || mp_die "the cold inverse map repeats a path"
}

# Create each missing parent directory of <rel> with the target contract, recording it for the inverse: its path
# BEFORE it exists, then "dir<TAB>path<TAB>dev:inode<TAB>type<TAB>uid:gid<TAB>mode" as observed right after its
# creation, before anything is placed in it. The inverse removes only that exact directory.
mp_cold_make_parents() { # <root> <rel> <created-list> <owner> <group> <dir-perms>
  local root="$1" rel="$2" list="$3" owner="$4" group="$5" perms="$6" cur="$1" comp created
  local -a parts=()
  IFS=/ read -ra parts <<<"$(dirname -- "$rel")"
  for comp in "${parts[@]}"; do
    [[ -n "$comp" && "$comp" != "." ]] || continue
    cur="$cur/$comp"
    if [[ -L "$cur" ]]; then mp_die "live parent is a symlink: $cur"; fi
    if [[ ! -e "$cur" ]]; then
      printf '%s\n' "${cur#"$root"/}" >> "$list" || mp_die "cold directory journal could not be written for $cur"
      install -d -o "$owner" -g "$group" -m "0$perms" -- "$cur" || mp_die "cannot create $cur"
      [[ -d "$cur" && ! -L "$cur" ]] || mp_die "live parent is not a directory: $cur"
      created="$(stat -c $'%d:%i\t%F\t%u:%g\t%a' -- "$cur")" || mp_die "created directory identity unreadable: $cur"
      printf 'dir\t%s\t%s\n' "${cur#"$root"/}" "$created" >> "$list" || mp_die "cold directory journal could not be written for $cur"
    fi
    [[ -d "$cur" ]] || mp_die "live parent is not a directory: $cur"
  done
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
# Private-repo main-tip lookup (hotfix). The workflow checks out with persist-credentials:false, so
# `git fetch origin main` cannot authenticate to a PRIVATE repository. Resolve refs/heads/main through
# the authenticated GitHub REST API instead, using the already-present read-only GH_TOKEN. This never
# touches git remotes or credential config, and never prints the token.
# ===================================================================================================

# Echo the current tip commit SHA of refs/heads/main via `gh api`, or die. Fails closed on an invalid
# repository name, a missing gh CLI, an API error, and empty/malformed/multi-value/non-SHA output.
mp_get_remote_main_tip() { # <owner/repo>
  local repo="$1" sha
  [[ "$repo" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]] || mp_die "main-tip lookup: invalid repository name '$repo'"
  command -v gh >/dev/null 2>&1 || mp_die "main-tip lookup: gh CLI is required"
  # Exact single-ref endpoint (GET /repos/{owner}/{repo}/git/ref/heads/main); .object.sha is the tip commit.
  sha="$(gh api "repos/$repo/git/ref/heads/main" --jq '.object.sha' 2>/dev/null || true)"
  # Require EXACTLY one lowercase 40-hex SHA and nothing else (a multi-line/garbage value fails this).
  [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || mp_die "main-tip lookup: could not resolve refs/heads/main via the GitHub API (empty, malformed, or API error)"
  printf '%s\n' "$sha"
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
