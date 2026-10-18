#!/bin/bash
# Build an unsigned, universal (arm64 + x86_64) "Westy Companion.app" from this source tree.
# Requires macOS with the Xcode command line tools (swift, lipo, sips, iconutil, plutil).
# Signing and notarization happen separately on the controlled Mac (tools/mac-release/build-companion.sh).
#
#   ./build-app.sh <new-output-dir>
set -euo pipefail
umask 022
export LC_ALL=C

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
OUT="${1:-}"
[[ -n "$OUT" ]] || { echo 'usage: build-app.sh <new-output-dir>' >&2; exit 2; }
[[ ! -e "$OUT" && ! -L "$OUT" ]] || { echo 'build-app: output path must not already exist' >&2; exit 1; }
[[ "$(uname -s)" == Darwin ]] || { echo 'build-app: building the app requires macOS' >&2; exit 1; }
for command in swift lipo sips iconutil plutil; do
  command -v "$command" >/dev/null 2>&1 || { echo "build-app: $command is required" >&2; exit 1; }
done
ART="$HERE/../../agent/WestyDesktop/Branding/westy-1.png"
[[ -f "$ART" ]] || { echo 'build-app: Westy artwork is missing' >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
slices=()
for triple in arm64-apple-macosx12.0 x86_64-apple-macosx12.0; do
  scratch="$WORK/build-$triple"
  (cd "$HERE" && swift build -c release --triple "$triple" --scratch-path "$scratch")
  bin_path="$(cd "$HERE" && swift build -c release --triple "$triple" --scratch-path "$scratch" --show-bin-path)"
  slices+=("$bin_path/WestyCompanion")
done

APP="$OUT/Westy Companion.app"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
lipo -create -output "$APP/Contents/MacOS/WestyCompanion" "${slices[@]}"
chmod 0755 "$APP/Contents/MacOS/WestyCompanion"
lipo "$APP/Contents/MacOS/WestyCompanion" -verify_arch arm64 x86_64
install -m 0644 "$HERE/Resources/Info.plist" "$APP/Contents/Info.plist"
plutil -lint "$APP/Contents/Info.plist" >/dev/null
printf 'APPL????' > "$APP/Contents/PkgInfo"

# The app icon is generated from the tracked Westy artwork; no binary icon is committed.
ICONSET="$WORK/AppIcon.iconset"
mkdir "$ICONSET"
for size in 16 32 128 256 512; do
  sips -z "$size" "$size" "$ART" --out "$ICONSET/icon_${size}x${size}.png" >/dev/null
  double=$((size * 2))
  sips -z "$double" "$double" "$ART" --out "$ICONSET/icon_${size}x${size}@2x.png" >/dev/null
done
iconutil -c icns "$ICONSET" -o "$APP/Contents/Resources/AppIcon.icns"

version="$(plutil -extract CFBundleShortVersionString raw "$APP/Contents/Info.plist")"
identifier="$(plutil -extract CFBundleIdentifier raw "$APP/Contents/Info.plist")"
[[ "$version" == 0.1.0 && "$identifier" == com.8westit.westy-companion ]] \
  || { echo 'build-app: unexpected bundle identity' >&2; exit 1; }
echo "build-app: built unsigned universal $APP ($identifier $version)"
