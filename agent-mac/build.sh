#!/bin/bash
# Build a universal (arm64 + x86_64) macOS binary into ./dist/milepost-agent.
# Requires the Go toolchain. `lipo` (Xcode command line tools) is used to fuse the two slices; if it's
# unavailable, the arm64 binary is used as-is (fine for Apple-silicon Macs).
set -euo pipefail
cd "$(dirname "$0")"

OUT_DIR="dist"
OUT="$OUT_DIR/milepost-agent"
mkdir -p "$OUT_DIR"

echo "==> Building arm64"
GOOS=darwin GOARCH=arm64 CGO_ENABLED=0 go build -trimpath -ldflags "-s -w" -o "$OUT_DIR/milepost-agent-arm64" .
echo "==> Building amd64"
GOOS=darwin GOARCH=amd64 CGO_ENABLED=0 go build -trimpath -ldflags "-s -w" -o "$OUT_DIR/milepost-agent-amd64" .

if command -v lipo >/dev/null 2>&1; then
  echo "==> Fusing universal binary"
  lipo -create -output "$OUT" "$OUT_DIR/milepost-agent-arm64" "$OUT_DIR/milepost-agent-amd64"
  rm -f "$OUT_DIR/milepost-agent-arm64" "$OUT_DIR/milepost-agent-amd64"
else
  echo "==> lipo not found; using the arm64 binary as $OUT"
  mv "$OUT_DIR/milepost-agent-arm64" "$OUT"
fi

chmod 0755 "$OUT"
echo "==> Built $OUT"
file "$OUT" 2>/dev/null || true
echo "Next (dogfood, as root):  sudo ./install.sh --portal https://<host> --key <64-hex>"
