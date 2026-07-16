#!/usr/bin/env bash
# Milepost deploy — PROTECTED MIGRATION CATALOG + verifiers (Phase 4A.4).
#
# This is the SOLE authority for which migration may ever be applied by the protected mechanism. It is a
# FIXED, hardcoded allow-list of exactly one entry. There is NO arbitrary-path, arbitrary-SQL, arbitrary-
# command, database-name, or URL input anywhere: a caller may only name a pinned identifier, and every
# pinned value (repository path, full-file SHA-256, executable-section SHA-256, git file mode, size cap,
# target table) is baked in here. Any file that does not match the pinned SHA-256/size/mode is refused.
#
# Sourced by build_migration.sh (CI/client packaging), remote_migrate.sh (server apply), and the hermetic
# migration tests. It depends on lib.sh being sourced first (mp_die/mp_err/mp_sha256). No side effects at
# source time, no secret output.
#
# shellcheck shell=bash

# ── The fixed catalog. The ONLY selectable identifier is 'phase4a4_approval_table'. ──────────────────────
# Fields are pinned to the exact migration committed at repository path REPO_PATH. FULL_SHA256 pins the
# whole file (LF-normalized, as git stores it); EXEC_SHA256 pins the executable section (from the first
# `SET NAMES utf8mb4;` through EOF) — the same value the runtime guard freezes. TABLE is the single table
# the migration creates and the acceptance check verifies.
MPM_ID_PHASE4A4="phase4a4_approval_table"
MPM_REPO_PATH_PHASE4A4="portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql"
MPM_FULL_SHA256_PHASE4A4="9508a1c2c2b818dca02e46443fbebdf5f407de25aa4dd6eb6c3adcecb4413f3c"
MPM_EXEC_SHA256_PHASE4A4="e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b"
MPM_MODE_PHASE4A4="100644"
MPM_MAX_BYTES_PHASE4A4="65536"
MPM_TABLE_PHASE4A4="automation_approval_decisions"

# mpm_is_known_id <id> — succeed ONLY for the single allow-listed identifier. Never expands or evals input.
mpm_is_known_id() {
  [[ "${1:-}" == "$MPM_ID_PHASE4A4" ]]
}

# mpm_field <id> <field> — echo a pinned value for a KNOWN id. field ∈ {path,full_sha256,exec_sha256,mode,
# max_bytes,table}. Fail-closed (mp_die) for an unknown id or field, so a typo can never resolve to nothing.
mpm_field() {
  local id="${1:?migration id required}" field="${2:?field required}"
  mpm_is_known_id "$id" || mp_die "unknown migration id: refused"
  case "$field" in
    path)         printf '%s\n' "$MPM_REPO_PATH_PHASE4A4" ;;
    full_sha256)  printf '%s\n' "$MPM_FULL_SHA256_PHASE4A4" ;;
    exec_sha256)  printf '%s\n' "$MPM_EXEC_SHA256_PHASE4A4" ;;
    mode)         printf '%s\n' "$MPM_MODE_PHASE4A4" ;;
    max_bytes)    printf '%s\n' "$MPM_MAX_BYTES_PHASE4A4" ;;
    table)        printf '%s\n' "$MPM_TABLE_PHASE4A4" ;;
    *)            mp_die "unknown migration field: refused" ;;
  esac
}

# mpm_migration_entry_ok <member-name> — archive-entry allow-list for the migration PACKAGE. Only the two
# scaffold directories (migration/, manifests/) and the two expected files (the pinned migration basename
# under migration/, and manifests/migration-metadata.json). Rejects absolute/traversal/backslash/unexpected
# names — a fail-closed drop-in for mp_inspect_and_extract_archive's entry validator.
mpm_migration_entry_ok() {
  local n="$1" isdir=0 base
  base="$(basename "$MPM_REPO_PATH_PHASE4A4")"
  [[ -n "$n" ]] || return 1
  [[ "$n" != /* ]] || return 1          # no absolute
  [[ "$n" != *\\* ]] || return 1        # no backslash / escaped control char
  case "$n" in */) isdir=1; n="${n%/}" ;; esac
  [[ -n "$n" ]] || return 1
  case "/$n/" in */../*|*/./*) return 1 ;; esac   # no traversal / dot segments
  if (( isdir )); then
    case "$n" in migration|manifests) return 0 ;; *) return 1 ;; esac
  fi
  case "$n" in
    manifests/migration-metadata.json) return 0 ;;
    migration/*) [[ "$n" == "migration/$base" ]] && return 0; return 1 ;;
    *) return 1 ;;
  esac
}

# mpm_exec_section <file> — print the file's executable section (from the first `SET NAMES utf8mb4;` to EOF).
# Prints nothing (and the caller's sha compare fails closed) if the marker is absent.
mpm_exec_section() {
  local file="${1:?file required}"
  awk 'f{print} /^SET NAMES utf8mb4;/{if(!f){f=1;print}}' "$file"
}

# mpm_verify_file <id> <file> — verify <file> is EXACTLY the pinned migration for <id>:
#   * a regular file (not a symlink/dir/device);
#   * within the pinned size cap;
#   * full-file SHA-256 == pinned FULL_SHA256;
#   * executable-section SHA-256 == pinned EXEC_SHA256.
# Fail-closed via mp_die on any mismatch. Never prints file contents or a diff.
mpm_verify_file() {
  local id="${1:?migration id required}" file="${2:?file required}"
  mpm_is_known_id "$id" || mp_die "unknown migration id: refused"
  [[ -f "$file" && ! -L "$file" ]] || mp_die "migration payload is not a regular file: refused"

  local cap size
  cap="$(mpm_field "$id" max_bytes)"
  size="$(wc -c < "$file" | tr -d ' ')"
  [[ "$size" =~ ^[0-9]+$ ]] || mp_die "migration payload size is unreadable: refused"
  (( size > 0 ))        || mp_die "migration payload is empty: refused"
  (( size <= cap ))     || mp_die "migration payload exceeds the ${cap}-byte cap: refused"

  local want_full got_full want_exec got_exec
  want_full="$(mpm_field "$id" full_sha256)"
  got_full="$(mp_sha256 "$file")"
  [[ "$got_full" == "$want_full" ]] || mp_die "migration payload full checksum mismatch: refused"

  want_exec="$(mpm_field "$id" exec_sha256)"
  got_exec="$(mpm_exec_section "$file" | mp_sha256 /dev/stdin)"
  [[ "$got_exec" == "$want_exec" ]] || mp_die "migration payload executable-section checksum mismatch: refused"

  return 0
}
