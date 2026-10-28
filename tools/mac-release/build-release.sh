#!/usr/bin/env bash
# Build both reviewed macOS 0.6.0 binaries and a source-commit-bound release manifest.
set -euo pipefail
umask 077
export LC_ALL=C
export GOTOOLCHAIN=local

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
ROOT="$(cd "$HERE/../.." && pwd -P)"
SOURCE_COMMIT="${1:-}"
OUT="${2:-}"
[[ -n "$SOURCE_COMMIT" && -n "$OUT" ]] || {
  echo 'usage: build-release.sh <source-commit> <new-output-dir>' >&2
  exit 2
}
[[ "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'mac-release: invalid source commit' >&2; exit 1; }
[[ ! -e "$OUT" && ! -L "$OUT" ]] || { echo 'mac-release: output path must not already exist' >&2; exit 1; }

cd "$ROOT"
# Go stamps vcs.revision (checked below) only from a real .git folder, not a worktree's .git file.
[[ -d "$ROOT/.git" ]] \
  || { echo 'mac-release: build from an ordinary clone, not a git worktree (Go cannot stamp the source commit there)' >&2; exit 1; }
[[ "$(git rev-parse HEAD)" == "$SOURCE_COMMIT" ]] \
  || { echo 'mac-release: checkout HEAD is not the reviewed combined release commit' >&2; exit 1; }
RELEASE_PATHS=(agent-mac tools/mac-release tools/native-release portal/lib/native_update.php)
[[ -z "$(git status --porcelain=v1 --untracked-files=all -- "${RELEASE_PATHS[@]}")" ]] \
  || { echo 'mac-release: agent or release tooling has tracked or untracked source changes' >&2; exit 1; }
git cat-file -e "${SOURCE_COMMIT}:agent-mac/go.mod" 2>/dev/null \
  || { echo 'mac-release: source commit does not contain the Mac agent' >&2; exit 1; }
grep -Eq '^const agentVersion = "0\.6\.0"$' agent-mac/main.go \
  || { echo 'mac-release: source does not declare agent version 0.6.0' >&2; exit 1; }
for command in go php sha256sum stat; do
  command -v "$command" >/dev/null 2>&1 || { echo "mac-release: $command is required" >&2; exit 1; }
done
[[ "$(go env GOVERSION)" == go1.26.10 ]] \
  || { echo 'mac-release: Go 1.26.10 is required for the native security rebuild' >&2; exit 1; }

mkdir -m 0700 -- "$OUT"
for arch in amd64 arm64; do
  target="$OUT/milepost-agent-$arch"
  (
    cd "$ROOT/agent-mac"
    CGO_ENABLED=0 GOOS=darwin GOARCH="$arch" go build -buildvcs=true -trimpath \
      -ldflags '-s -w -buildid=' -o "$target" .
  )
  chmod 0755 "$target"
  metadata="$(go version -m "$target")" \
    || { echo "mac-release: cannot read $arch Go build metadata" >&2; exit 1; }
  [[ "$(awk 'NR == 1 {print $NF}' <<<"$metadata")" == go1.26.10 ]] \
    || { echo "mac-release: $arch binary does not embed Go 1.26.10" >&2; exit 1; }
  grep -Fq $'\tpath\tgithub.com/8westventures/milepost-agent-mac' <<<"$metadata" \
    || { echo "mac-release: $arch module path mismatch" >&2; exit 1; }
  grep -Fq $'\tbuild\tGOOS=darwin' <<<"$metadata" \
    || { echo "mac-release: $arch target OS metadata mismatch" >&2; exit 1; }
  grep -Fq $'\tbuild\tGOARCH='"$arch" <<<"$metadata" \
    || { echo "mac-release: $arch target architecture metadata mismatch" >&2; exit 1; }
  grep -Fq $'\tbuild\tvcs.revision='"$SOURCE_COMMIT" <<<"$metadata" \
    || { echo "mac-release: $arch binary is not bound to the reviewed source commit" >&2; exit 1; }
  grep -Fq $'\tbuild\tvcs.modified=false' <<<"$metadata" \
    || { echo "mac-release: $arch binary reports modified source" >&2; exit 1; }
done

sha_amd64="$(sha256sum "$OUT/milepost-agent-amd64" | awk '{print tolower($1)}')"
sha_arm64="$(sha256sum "$OUT/milepost-agent-arm64" | awk '{print tolower($1)}')"
bytes_amd64="$(stat -c '%s' -- "$OUT/milepost-agent-amd64")"
bytes_arm64="$(stat -c '%s' -- "$OUT/milepost-agent-arm64")"
cat > "$OUT/mac-agent-release.json" <<JSON
{
  "kind": "milepost-mac-agent-release",
  "schemaVersion": "1.0.0",
  "sourceCommit": "$SOURCE_COMMIT",
  "agentVersion": "0.6.0",
  "artifacts": [
    {"architecture":"amd64","file":"milepost-agent-amd64","format":"mach-o-64","cpu":"x86_64","sha256":"$sha_amd64","bytes":$bytes_amd64},
    {"architecture":"arm64","file":"milepost-agent-arm64","format":"mach-o-64","cpu":"arm64","sha256":"$sha_arm64","bytes":$bytes_arm64}
  ]
}
JSON
chmod 0644 "$OUT/mac-agent-release.json"
"$HERE/validate-bundle.sh" "$OUT" "$SOURCE_COMMIT"
echo "mac-release: built reviewed amd64+arm64 bundle at $OUT"
