#!/usr/bin/env bash
# Validate both raw Mach-O binaries and their source-bound manifest without executing either binary.
# An optional Westy Companion zip + manifest (same source commit) is checked by size, digest and zip
# signature only; its Apple signature and notarization were verified on the signing Mac.
set -euo pipefail
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
BUNDLE="${1:-}"
EXPECTED_COMMIT="${2:-}"
[[ -n "$BUNDLE" && -n "$EXPECTED_COMMIT" ]] || {
  echo 'usage: validate-bundle.sh <bundle-dir> <expected-source-commit>' >&2
  exit 2
}
for command in od php sha256sum stat; do
  command -v "$command" >/dev/null 2>&1 || { echo "mac-release: $command is required" >&2; exit 1; }
done
[[ "$EXPECTED_COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'mac-release: invalid source commit' >&2; exit 1; }
[[ -d "$BUNDLE" && ! -L "$BUNDLE" ]] || { echo 'mac-release: bundle directory is missing or unsafe' >&2; exit 1; }

manifest="$BUNDLE/mac-agent-release.json"
[[ -f "$manifest" && ! -L "$manifest" ]] || { echo 'mac-release: release manifest is missing or unsafe' >&2; exit 1; }
mapfile -t records < <(php "$HERE/release.php" inspect-manifest "$BUNDLE" "$EXPECTED_COMMIT")
(( ${#records[@]} == 4 || ${#records[@]} == 5 )) || { echo 'mac-release: manifest inspection was incomplete' >&2; exit 1; }

declare -A seen=()
companion_seen=0
for record in "${records[@]}"; do
  if [[ "$record" == companion$'\t'* ]]; then
    IFS=$'\t' read -r _ companion_file companion_sha companion_bytes companion_team companion_extra <<<"$record"
    [[ "$companion_seen" == 0 && "$companion_file" == westy-companion.zip && -z "${companion_extra:-}" \
        && "$companion_sha" =~ ^[0-9a-f]{64}$ && "$companion_team" =~ ^([A-Z0-9]{10}|ad-hoc)$ ]] \
      || { echo 'mac-release: invalid companion record' >&2; exit 1; }
    companion_seen=1
    zip="$BUNDLE/westy-companion.zip"
    [[ -f "$zip" && ! -L "$zip" ]] || { echo 'mac-release: companion zip is missing or unsafe' >&2; exit 1; }
    [[ "$(stat -c '%s' -- "$zip")" == "$companion_bytes" ]] \
      || { echo 'mac-release: companion zip size mismatch' >&2; exit 1; }
    [[ "$(sha256sum "$zip" | awk '{print tolower($1)}')" == "$companion_sha" ]] \
      || { echo 'mac-release: companion zip SHA-256 mismatch' >&2; exit 1; }
    [[ "$(od -An -tx1 -N4 -- "$zip" | tr -d ' \n')" == 504b0304 ]] \
      || { echo 'mac-release: companion file is not a zip archive' >&2; exit 1; }
    continue
  fi
  IFS=$'\t' read -r kind arch file expected_sha expected_bytes format cpu extra <<<"$record"
  [[ "$kind" == artifact ]] || continue
  [[ -z "${extra:-}" && ( "$arch" == amd64 || "$arch" == arm64 ) ]] \
    || { echo 'mac-release: invalid artifact record' >&2; exit 1; }
  [[ -z "${seen[$arch]:-}" ]] || { echo "mac-release: duplicate $arch artifact" >&2; exit 1; }
  seen[$arch]=1
  binary="$BUNDLE/$file"
  [[ -f "$binary" && ! -L "$binary" ]] \
    || { echo "mac-release: binary is missing or unsafe: $file" >&2; exit 1; }
  actual_bytes="$(stat -c '%s' -- "$binary")"
  actual_sha="$(sha256sum "$binary" | awk '{print tolower($1)}')"
  [[ "$actual_bytes" == "$expected_bytes" ]] \
    || { echo "mac-release: binary size mismatch: $file" >&2; exit 1; }
  [[ "$actual_sha" == "$expected_sha" ]] \
    || { echo "mac-release: binary SHA-256 mismatch: $file" >&2; exit 1; }
  [[ "$format" == mach-o-64 ]] || { echo "mac-release: binary format claim mismatch: $file" >&2; exit 1; }

  header="$(od -An -tx1 -N8 -- "$binary" | tr -d ' \n')"
  case "$arch:$cpu:$header" in
    amd64:x86_64:cffaedfe07000001) ;;
    arm64:arm64:cffaedfe0c000001) ;;
    *) echo "mac-release: binary is not the expected 64-bit Mach-O architecture: $file" >&2; exit 1 ;;
  esac
done
[[ "${seen[amd64]:-}" == 1 && "${seen[arm64]:-}" == 1 ]] \
  || { echo 'mac-release: both amd64 and arm64 binaries are required' >&2; exit 1; }

(( ${#records[@]} == 4 + companion_seen )) || { echo 'mac-release: manifest inspection was incomplete' >&2; exit 1; }
allowed=(! -name mac-agent-release.json ! -name milepost-agent-amd64 ! -name milepost-agent-arm64)
if [[ "$companion_seen" == 1 ]]; then allowed+=(! -name westy-companion.zip ! -name westy-companion-release.json); fi
mapfile -t unexpected < <(find "$BUNDLE" -mindepth 1 -maxdepth 1 "${allowed[@]}" -print)
(( ${#unexpected[@]} == 0 )) || { echo 'mac-release: bundle contains unexpected top-level entries' >&2; exit 1; }
echo "mac-release: bundle valid for $EXPECTED_COMMIT"
