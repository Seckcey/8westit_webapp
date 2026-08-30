#!/usr/bin/env bash
# Invoke the fixed 2026-08-30 Milepost identity-feed config controller through the restricted receiver.
# No archive, path, hash, key, or caller-built command is sent to production.
set -euo pipefail

: "${MODE:?MODE is required}"

case "$MODE" in
  plan)     readonly RCMD='milepost-feed-config-plan-20260830' ;;
  apply)    readonly RCMD='milepost-feed-config-apply-20260830' ;;
  finalize) readonly RCMD='milepost-feed-config-finalize-20260830' ;;
  recover)  readonly RCMD='milepost-feed-config-recover-20260830' ;;
  rollback) readonly RCMD='milepost-feed-config-rollback-20260830' ;;
  *) echo "refused: unknown fixed feed-config mode" >&2; exit 2 ;;
esac

ssh -F "$HOME/.ssh/milepost_config" milepost-production "$RCMD" </dev/null
