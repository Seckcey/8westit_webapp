#!/usr/bin/env bash
# Invoke the fixed 2026-08-30 Milepost identity-feed config controller through the restricted receiver.
# No archive, config, path, key, or caller-built command is sent to production.
# Stdin is exactly tool-SHA + newline + readiness-SHA-256 + newline.
set -euo pipefail

: "${MODE:?MODE is required}"
: "${INSTALLED_TOOL_SHA:?INSTALLED_TOOL_SHA is required}"
: "${EXPECTED_READINESS_SHA256:?EXPECTED_READINESS_SHA256 is required}"

[[ "$INSTALLED_TOOL_SHA" =~ ^[0-9a-f]{40}$ ]] \
  || { echo "refused: installed tool SHA must be exactly 40 lowercase hexadecimal characters" >&2; exit 2; }
[[ "$EXPECTED_READINESS_SHA256" =~ ^[0-9a-f]{64}$ ]] \
  || { echo "refused: readiness SHA-256 must be exactly 64 lowercase hexadecimal characters" >&2; exit 2; }

case "$MODE" in
  plan)     readonly RCMD='milepost-feed-config-plan-20260830' ;;
  apply)    readonly RCMD='milepost-feed-config-apply-20260830' ;;
  finalize) readonly RCMD='milepost-feed-config-finalize-20260830' ;;
  recover)  readonly RCMD='milepost-feed-config-recover-20260830' ;;
  rollback) readonly RCMD='milepost-feed-config-rollback-20260830' ;;
  *) echo "refused: unknown fixed feed-config mode" >&2; exit 2 ;;
esac

printf '%s\n%s\n' "$INSTALLED_TOOL_SHA" "$EXPECTED_READINESS_SHA256" \
  | ssh -F "$HOME/.ssh/milepost_config" milepost-production "$RCMD"
