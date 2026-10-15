#!/usr/bin/env bash
# Milepost deploy — MIGRATION confirmation-phrase gate (Phase 4A.4 / 4A.8 / 6.1c / 7 T-2). The migration apply mode
# requires an exact phrase that is DISTINCT from the code-deployment phrase AND distinct per pinned
# migration, so a deploy confirmation can never trigger a migration and one migration's phrase can never
# confirm another. Migration audit (plan-only) needs no phrase. The release mode is passed separately so a
# database-only migrate run can stage one protected migration without weakening release prerequisites.
# Values arrive via the environment and are never interpolated into a shell string. Unknown modes or
# selections fail closed.
set -euo pipefail
: "${MP_MIGRATION_MODE:?}"
: "${MP_RELEASE_MODE:?}"
[[ "$MP_MIGRATION_MODE" == "audit" || "$MP_MIGRATION_MODE" == "apply" ]] \
  || { echo "REFUSED: migration mode must be audit or apply"; exit 1; }
case "$MP_RELEASE_MODE" in
  audit|adopt)
    [[ "$MP_MIGRATION_MODE" == "audit" ]] \
      || { echo "REFUSED: audit/adopt release mode requires migration audit mode"; exit 1; }
    ;;
  deploy|migrate)
    [[ "$MP_MIGRATION_MODE" == "apply" ]] \
      || { echo "REFUSED: deploy/migrate release mode requires migration apply mode"; exit 1; }
    ;;
  *)
    echo "REFUSED: unknown release mode '$MP_RELEASE_MODE'" >&2
    exit 1
    ;;
esac

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$HERE/../.." && pwd)"
selection="${MP_MIGRATION_SELECTION:-}"

# The first completed release must prove the policy foundation through the protected runner.
policy_marker="portal/db/migrations/2026-10-04_westy_tenant_policies.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$policy_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: capability migration prerequisite requires exact target and current SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$policy_marker" 2>/dev/null; then
    [[ "$MP_RELEASE_MODE" != "adopt" ]] || { echo "REFUSED: first capability release cannot use source adoption as schema proof"; exit 1; }
    { [[ "$selection" == "westy_capability_policy" ]] || { { [[ "$selection" == "desktop_sessions" ]] || { [[ "$selection" == "endpoint_shell" ]] || [[ "$selection" == "endpoint_terminal_v2" ]]; }; } \
      && git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}:portal/db/migrations/desktop_interactive_sessions_v1.sql" 2>/dev/null; }; } \
      || { echo "REFUSED: westy_capability_policy must be verified before its first completed portal release"; exit 1; }
  fi
fi

# Desktop is the tail of the receipted policy-to-desktop first-release chain.
desktop_marker="portal/db/migrations/desktop_interactive_sessions_v1.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$desktop_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: desktop migration requires exact release identities"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$desktop_marker" 2>/dev/null; then
    [[ "$MP_RELEASE_MODE" != "adopt" ]] || { echo "REFUSED: first desktop release cannot use source adoption as schema proof"; exit 1; }
    { [[ "$selection" == "desktop_sessions" ]] || { [[ "$selection" == "endpoint_shell" ]] || [[ "$selection" == "endpoint_terminal_v2" ]]; }; } \
      || { echo "REFUSED: desktop_sessions must be verified before its first completed portal release"; exit 1; }
  fi
fi

# General execution is the tail of the receipted desktop first-release chain.
shell_marker="portal/db/migrations/endpoint_shell_v1.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$shell_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: endpoint shell migration requires exact release identities"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$shell_marker" 2>/dev/null; then
    [[ "$MP_RELEASE_MODE" != "adopt" ]] || { echo "REFUSED: first endpoint shell release cannot use source adoption as schema proof"; exit 1; }
    { [[ "$selection" == "endpoint_shell" ]] || [[ "$selection" == "endpoint_terminal_v2" ]]; } \
      || { echo "REFUSED: endpoint_shell must be verified before its first completed portal release"; exit 1; }
  fi
fi


# The v2 schema tail is required before the first runtime-v2 source release.
terminal_marker="portal/db/migrations/endpoint_terminal_v2.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$terminal_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: terminal v2 requires exact release identities"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$terminal_marker" 2>/dev/null; then
    if [[ "$MP_RELEASE_MODE" == "adopt" || "$selection" != "endpoint_terminal_v2" ]] \
      || ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}:$terminal_marker" 2>/dev/null; then
      echo "REFUSED: endpoint_terminal_v2 must be verified before its first completed portal release"; exit 1
    fi
  fi
fi

# Expanded customer recipes require their protected constraint proof before first source release.
workspace_marker="portal/db/migrations/2026-10-04_customer_workspace_recipes.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$workspace_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: workspace migration requires exact release identities"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$workspace_marker" 2>/dev/null; then
    [[ "$selection" == "customer_workspace_recipes" ]] \
      || { echo "REFUSED: customer_workspace_recipes must be applied before the first workspace portal release"; exit 1; }
  fi
fi

# The signup-aware dispatchers require provenance before their first code release.
signup_marker="portal/db/migrations/2026-10-02_business_customer_signups.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$signup_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: signup migration requires exact release identities"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$signup_marker" 2>/dev/null; then
    [[ "$selection" == "business_customer_signups" ]] \
      || { echo "REFUSED: business signup provenance must migrate before the first signup release"; exit 1; }
  fi
fi

# A first provider-aware portal release must carry its reviewed forward migration.
provider_marker="portal/db/migrations/2026-09-23_managed_providers.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$provider_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: provider migration requires exact release identities"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$provider_marker" 2>/dev/null; then
    [[ "$selection" == "managed_providers" ]] \
      || { echo "REFUSED: managed providers must migrate before the first portal release"; exit 1; }
  fi
fi

# Central's tenant registry requires its account table on the first code release.
central_marker="portal/db/migrations/2026-09-22_central_device_accounts.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$central_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Central prerequisite requires exact target and accepted production SHAs"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$central_marker" 2>/dev/null; then
    [[ "$selection" == "central_devices" ]] \
      || { echo "REFUSED: apply Central account bindings before the first Central portal release"; exit 1; }
  fi
fi

# Android enrollment/runtime code requires both additive device-management tables on its first release.
android_marker="portal/db/migrations/2026-09-23_android_device_management.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$android_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Android prerequisite requires exact target and accepted production SHAs"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$android_marker" 2>/dev/null; then
    [[ "$selection" == "android_device_management" ]] \
      || { echo "REFUSED: apply Android device management schema before the first Android portal release"; exit 1; }
  fi
fi

# Native job readers require the receipt tables on the first application release. The separately
# prepared Android operations migration may run first in migrate-only mode; this final selection
# re-verifies native S2 (or creates pristine S0) in the same protected workflow as the portal deploy.
native_marker="portal/db/migrations/2026-09-24_native_agent_operations.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$native_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: native operations prerequisite requires exact target and production SHAs"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$native_marker" 2>/dev/null; then
    [[ "$selection" == "native_agent_operations" ]] \
      || { echo "REFUSED: native operations schema must be verified before the first native portal release"; exit 1; }
  fi
fi

# Branding needs its typed storage before the first source release; no source adoption is schema proof.
branding_marker="portal/db/migrations/2026-10-11_tenant_branding.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$branding_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: tenant branding prerequisite requires exact target and production SHAs"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$branding_marker" 2>/dev/null; then
    [[ "$MP_RELEASE_MODE" != "adopt" && "$selection" == "tenant_branding" ]] \
      || { echo "REFUSED: tenant branding schema must be verified before its first release"; exit 1; }
  fi
fi

# Automatic updates require durable holds and native admission receipts before their first release.
update_policy_marker="portal/db/migrations/2026-10-07_agent_update_policy.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$update_policy_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ && "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: agent update policy prerequisite requires exact target and production SHAs"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production commit is unavailable"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$update_policy_marker" 2>/dev/null; then
    [[ "$MP_RELEASE_MODE" != "adopt" ]] || { echo "REFUSED: first update policy release cannot use source adoption as schema proof"; exit 1; }
    [[ "$selection" == "agent_update_policy" ]] \
      || { echo "REFUSED: agent update policy schema must be verified before the first automatic update release"; exit 1; }
  fi
fi

# This script ships in the same target tree as the receipt-table migration. If the accepted production
# baseline does not yet contain that fixed migration path, this is the first application release that
# needs it: migration=none (or a different migration) must fail before any portal stream can begin. Once
# a successful guarded release makes that path part of the accepted baseline, ordinary later no-migration
# releases remain possible. Arguments are fixed/validated and never evaluated as shell source.
provision_marker="portal/db/migrations/2026-08-10_tenant_provision_requests.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$provision_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$provision_marker" 2>/dev/null; then
    [[ "$selection" == "tenant_provision_requests" ]] \
      || { echo "REFUSED: tenant_provision_requests must be applied before the first portal release that contains automated provisioning"; exit 1; }
  fi
fi

# The tutorial runtime reads its new table. On the first release that introduces the pinned migration,
# require that migration before any portal stream; later releases may select none once the accepted
# production commit already contains this marker path.
onboarding_marker="portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$onboarding_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$onboarding_marker" 2>/dev/null; then
    [[ "$selection" == "onboarding_tutorial_state" ]] \
      || { echo "REFUSED: onboarding_tutorial_state must be applied before the first portal release that contains the tutorial state runtime"; exit 1; }
  fi
fi

# The recurring-patching runtime queries its schedule table from the existing one-minute rollout cron.
# The first release containing that runtime must therefore apply the pinned additive migration first.
patching_marker="portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$patching_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$patching_marker" 2>/dev/null; then
    [[ "$selection" == "phase3_recurring_patching" ]] \
      || { echo "REFUSED: phase3_recurring_patching must be applied before the first portal release that contains recurring patching"; exit 1; }
  fi
fi

# Smarter Alerts v1 needs its workflow table for assignment and muting. The runtime tolerates an absent
# table during a rolling deploy, but the first completed release must apply the pinned foundation.
smarter_alerts_marker="portal/db/migrations/2026-08-22_smarter_alerts_v1.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$smarter_alerts_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$smarter_alerts_marker" 2>/dev/null; then
    [[ "$selection" == "smarter_alerts_v1" ]] \
      || { echo "REFUSED: smarter_alerts_v1 must be applied before the first portal release that contains Smarter Alerts v1"; exit 1; }
  fi
fi

# Ordinary client creation and deletion freeze managed-customer lifecycle events in the same transaction.
# The first completed portal release containing that runtime must therefore install the clients extension
# and outbox first. A database-only migrate run may stage it independently.
managed_customer_outbox_marker="portal/db/migrations/2026-08-26_managed_customer_outbox.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$managed_customer_outbox_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$managed_customer_outbox_marker" 2>/dev/null; then
    [[ "$selection" == "managed_customer_outbox" ]] \
      || { echo "REFUSED: managed_customer_outbox must be applied before the first portal release that contains managed-customer lifecycle writes"; exit 1; }
  fi
fi

# The managed-customer identity v2 library remains caller-less, but any first release that carries
# its dormant storage code must stage the two exact empty tables through the protected DB path.
managed_customer_identity_outbox_marker="portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$managed_customer_identity_outbox_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$managed_customer_identity_outbox_marker" 2>/dev/null; then
    [[ "$selection" == "managed_customer_identity_outbox" ]] \
      || { echo "REFUSED: managed_customer_identity_outbox must be applied before its first dormant portal release"; exit 1; }
  fi
fi

# Westy's provider-failure reporter writes its local health row and durable failure-only outbox in the
# request transaction. The first completed portal release containing that runtime must therefore install
# both dedicated tables first. A database-only migrate run may stage them independently.
westy_failure_outbox_marker="portal/db/migrations/2026-08-27_westy_failure_outbox.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$westy_failure_outbox_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$westy_failure_outbox_marker" 2>/dev/null; then
    [[ "$selection" == "westy_failure_outbox" ]] \
      || { echo "REFUSED: westy_failure_outbox must be applied before the first portal release that contains Westy failure reporting"; exit 1; }
  fi
fi

# Westy's Phase 6.3 diagnostics runtime reads users.westy_permission and writes its session/probe
# ledger in the request transaction; while the schema is absent the surface fails closed. The first
# completed portal release carrying that runtime must install the exact three-object schema first.
# A database-only migrate run may stage it independently.
westy_diagnostics_marker="portal/db/migrations/2026-09-02_westy_diagnostics.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$westy_diagnostics_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$westy_diagnostics_marker" 2>/dev/null; then
    [[ "$selection" == "westy_diagnostics" ]] \
      || { echo "REFUSED: westy_diagnostics must be applied before the first portal release that contains Westy diagnostics"; exit 1; }
  fi
fi

# The Phase 6.3b follow-up runtime reads and appends the session-owned follow-up ledger in the request
# transaction; while the schema is absent the composer stays hidden and the endpoint fails closed. The
# first completed portal release carrying that runtime must install the exact single-table schema first.
# A database-only migrate run may stage it independently.
westy_diag_followups_marker="portal/db/migrations/2026-09-04_westy_diag_followups.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$westy_diag_followups_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$westy_diag_followups_marker" 2>/dev/null; then
    [[ "$selection" == "westy_diag_followups" ]] \
      || { echo "REFUSED: westy_diag_followups must be applied before the first portal release that contains Westy diagnostics follow-ups"; exit 1; }
  fi
fi

westy_alert_workflows_marker="portal/db/migrations/2026-09-07_westy_alert_workflows.sql"
if [[ "$MP_RELEASE_MODE" != "migrate" && -f "$REPO_ROOT/$westy_alert_workflows_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  if ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$westy_alert_workflows_marker" 2>/dev/null; then
    [[ "$selection" == "westy_alert_workflows" ]] \
      || { echo "REFUSED: westy_alert_workflows must be applied before the first portal release that contains Westy alert workflows"; exit 1; }
  fi
fi

# Self-Healing v2, catalog provenance, community sharing, and its Mine index land as one ordered migration
# chain. A
# database-only migrate run may stage exactly one newly introduced member at a time; the remote verifier
# enforces schema/receipt prerequisites between members. A release-capable audit/deploy must select the
# newest introduced member so the final idempotent pass proves the chain tail before portal bytes stream.
self_healing_v2_marker="portal/db/migrations/2026-08-21_self_healing_v2.sql"
script_catalog_provenance_marker="portal/db/migrations/2026-08-21_script_catalog_provenance.sql"
script_community_foundation_marker="portal/db/migrations/2026-08-21_script_community_foundation.sql"
script_community_mine_index_marker="portal/db/migrations/2026-08-21_script_community_mine_index.sql"
pending_chain=()
if [[ -f "$REPO_ROOT/$self_healing_v2_marker" \
      || -f "$REPO_ROOT/$script_catalog_provenance_marker" \
      || -f "$REPO_ROOT/$script_community_foundation_marker" \
      || -f "$REPO_ROOT/$script_community_mine_index_marker" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact target SHA"; exit 1; }
  [[ "${MP_MIGRATION_EXPECTED_CURRENT_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: migration prerequisite check requires the exact accepted production SHA"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: target SHA is not a local commit"; exit 1; }
  git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}^{commit}" 2>/dev/null \
    || { echo "REFUSED: accepted production SHA is not a local commit"; exit 1; }
  for chain_entry in \
    "self_healing_v2:$self_healing_v2_marker" \
    "script_catalog_provenance:$script_catalog_provenance_marker" \
    "script_community_foundation:$script_community_foundation_marker" \
    "script_community_mine_index:$script_community_mine_index_marker"; do
    chain_selection="${chain_entry%%:*}"
    chain_marker="${chain_entry#*:}"
    if git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_TARGET_SHA}:$chain_marker" 2>/dev/null \
        && ! git -C "$REPO_ROOT" cat-file -e "${MP_MIGRATION_EXPECTED_CURRENT_SHA}:$chain_marker" 2>/dev/null; then
      pending_chain+=("$chain_selection")
    fi
  done
fi

if (( ${#pending_chain[@]} > 0 )); then
  if [[ "$MP_RELEASE_MODE" == "migrate" ]]; then
    selected_pending=0
    for pending_selection in "${pending_chain[@]}"; do
      [[ "$selection" == "$pending_selection" ]] && selected_pending=1
    done
    (( selected_pending == 1 )) \
      || { echo "REFUSED: migrate mode must stage exactly one newly introduced member of the pending Self-Healing/script-library chain"; exit 1; }
  elif [[ "$MP_RELEASE_MODE" == "audit" || "$MP_RELEASE_MODE" == "deploy" ]]; then
    pending_tail_index=$(( ${#pending_chain[@]} - 1 ))
    required_release_selection="${pending_chain[$pending_tail_index]}"
    [[ "$selection" == "$required_release_selection" ]] \
      || { echo "REFUSED: release requires migration=$required_release_selection, the latest newly introduced Self-Healing/script-library chain member"; exit 1; }
  fi
fi

if [[ "$selection" == "none" ]]; then
  [[ "$MP_RELEASE_MODE" != "migrate" ]] \
    || { echo "REFUSED: migrate mode requires exactly one protected migration"; exit 1; }
  echo "no protected migration selected"
  exit 0
fi

# The three migration runner files are installed beside receiver.sh, outside the portal release tree. For
# this new catalog entry, both audit and apply require a target-SHA-bound operator attestation that those
# exact files were synced and hash-checked first. This is intentionally narrower than the DDL phrase below.
if [[ "$selection" == "tenant_provision_requests" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: tenant provisioning migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST TENANT PROVISIONING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the tenant provisioning server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "onboarding_tutorial_state" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: onboarding tutorial migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST ONBOARDING TUTORIAL TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the onboarding tutorial server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase3_recurring_patching" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: recurring patching migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST RECURRING PATCHING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the recurring patching server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_foundation" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP foundation migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP FOUNDATION TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP foundation server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_client_secrets" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP client-secrets migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP CLIENT SECRETS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP client-secrets server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_health_monitoring" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP health-monitoring migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP HEALTH MONITORING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP health-monitoring server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_network_alerts" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP network-alert migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP NETWORK ALERTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP network-alert server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_interfaces" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP interfaces migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP INTERFACES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP interfaces server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_lldp_topology" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP LLDP migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP LLDP TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP LLDP server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_interface_history" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP interface-history migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP INTERFACE HISTORY TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP interface-history server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "phase7_3_snmp_network_rules" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: SNMP network-rules migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SNMP NETWORK RULES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the SNMP network-rules server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "self_healing_v2" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Self-Healing v2 migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SELF HEALING V2 TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Self-Healing v2 server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "script_catalog_provenance" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: script-catalog provenance migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the script-catalog provenance server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "script_community_foundation" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: script-community foundation migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the script-community foundation server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "script_community_mine_index" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: script-community Mine-index migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the script-community Mine-index server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "smarter_alerts_v1" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Smarter Alerts migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST SMARTER ALERTS V1 TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Smarter Alerts v1 server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "managed_customer_outbox" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: managed-customer outbox migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST MANAGED CUSTOMER OUTBOX TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the managed-customer outbox server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "managed_providers" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ \
     && "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "SYNCED MILEPOST MANAGED PROVIDERS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}" ]] \
    || { echo "REFUSED: sync and hash-check managed provider tools for the exact target SHA"; exit 1; }
fi
if [[ "$selection" == "business_customer_signups" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ \
     && "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "SYNCED MILEPOST BUSINESS CUSTOMER SIGNUPS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}" ]] \
    || { echo "REFUSED: sync and hash-check business signup tools for the exact target SHA"; exit 1; }
fi
if [[ "$selection" == "managed_customer_identity_outbox" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: managed-customer identity outbox migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the managed-customer identity outbox server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "westy_failure_outbox" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Westy failure outbox migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST WESTY FAILURE OUTBOX TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Westy failure outbox server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "westy_diagnostics" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Westy diagnostics migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST WESTY DIAGNOSTICS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Westy diagnostics server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "westy_diag_followups" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Westy diagnostics follow-ups migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST WESTY DIAG FOLLOWUPS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Westy diagnostics follow-ups server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "westy_alert_workflows" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Westy alert workflows migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST WESTY ALERT WORKFLOWS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Westy alert workflows server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "bitdefender_deployments" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Bitdefender deployments migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST BITDEFENDER DEPLOYMENTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Bitdefender deployments server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "bitdefender_customer_deployments" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Bitdefender customer deployments migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST BITDEFENDER CUSTOMER DEPLOYMENTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Bitdefender customer deployments server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "repair_execution" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Repair execution migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST REPAIR EXECUTION TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Repair execution server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "westy_alert_queue" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Westy alert queue migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST WESTY ALERT QUEUE TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Westy alert queue server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "desktop_sessions" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: desktop migration requires exact target SHA"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST DESKTOP SESSIONS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] || { echo "REFUSED: sync and hash-check the desktop server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "endpoint_shell" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: endpoint shell migration requires exact target SHA"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST ENDPOINT SHELL TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] || { echo "REFUSED: sync and hash-check the endpoint shell server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "endpoint_terminal_v2" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSED: terminal v2 migration requires exact target SHA"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST ENDPOINT TERMINAL V2 TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] || { echo "REFUSED: sync and hash-check the terminal v2 server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "westy_capability_policy" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Westy capability policy migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST WESTY CAPABILITY POLICY TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Westy capability policy server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_portal_enrollments" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer portal enrollments migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER PORTAL ENROLLMENTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer portal enrollments server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_device_operations" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer device operations migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER DEVICE OPERATIONS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer device operations server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_workspace_recipes" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: workspace migration requires exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER WORKSPACE RECIPES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check customer workspace server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_security_orders" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer security orders migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER SECURITY ORDERS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer security orders server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_benefit_protection" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer benefit protection migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER BENEFIT PROTECTION TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer benefit protection server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_security_order_associations" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer security order associations migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer security order associations server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_protection_replacements" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer protection replacements migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER PROTECTION REPLACEMENTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer protection replacements server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_benefit_employee_attributions" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer benefit employee attributions migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer benefit employee attributions server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi
if [[ "$selection" == "customer_protection_replacement_prepares" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Customer protection replacement prepares migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Customer protection replacement prepares server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "repair_reconciliation" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Repair reconciliation migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST REPAIR RECONCILIATION TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Repair reconciliation server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "alert_ignores" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Alert ignores migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST ALERT IGNORES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Alert ignores server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "central_devices" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]]     || { echo "REFUSED: Central devices migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST CENTRAL DEVICES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]]     || { echo "REFUSED: sync and hash-check the Central devices server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "android_device_management" ]]; then
  [[ "${MP_MIGRATION_TARGET_SHA:-}" =~ ^[0-9a-f]{40}$ ]] \
    || { echo "REFUSED: Android device management migration requires the exact target SHA for server-tool verification"; exit 1; }
  expected_tooling_phrase="SYNCED MILEPOST ANDROID DEVICE MANAGEMENT TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the Android device management server migration tools for the exact target SHA first"; exit 1; }
  echo "server migration tooling sync attestation accepted"
fi

if [[ "$selection" == "native_agent_operations" ]]; then
  expected_tooling_phrase="SYNCED MILEPOST NATIVE AGENT OPERATIONS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the native_agent_operations server migration tools for the exact target SHA first"; exit 1; }
fi

if [[ "$selection" == "tenant_branding" ]]; then
  expected_tooling_phrase="SYNCED MILEPOST TENANT BRANDING TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the tenant_branding server migration tools for the exact target SHA first"; exit 1; }
fi

if [[ "$selection" == "agent_update_policy" ]]; then
  expected_tooling_phrase="SYNCED MILEPOST AGENT UPDATE POLICY TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the agent_update_policy server migration tools for the exact target SHA first"; exit 1; }
fi

if [[ "$selection" == "android_device_operations" ]]; then
  expected_tooling_phrase="SYNCED MILEPOST ANDROID DEVICE OPERATIONS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the android_device_operations server migration tools for the exact target SHA first"; exit 1; }
fi

if [[ "$selection" == "unifi_network" ]]; then
  expected_tooling_phrase="SYNCED MILEPOST UNIFI NETWORK TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the unifi_network server migration tools for the exact target SHA first"; exit 1; }
fi

if [[ "$selection" == "unifi_account_sites" ]]; then
  expected_tooling_phrase="SYNCED MILEPOST UNIFI ACCOUNT SITES TOOLS FOR ${MP_MIGRATION_TARGET_SHA}"
  [[ "${MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:-}" == "$expected_tooling_phrase" ]] \
    || { echo "REFUSED: sync and hash-check the unifi_account_sites server migration tools for the exact target SHA first"; exit 1; }
fi

if [[ "$MP_MIGRATION_MODE" == "apply" ]]; then
  case "${MP_MIGRATION_SELECTION:-}" in
    phase4a4_approval_table)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE4A4 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE4A4 MIGRATION'"; exit 1; }
      ;;
    phase4a8_assistant_enum)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE4A8 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE4A8 MIGRATION'"; exit 1; }
      ;;
    phase6_1c_isolation)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE6_1C MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE6_1C MIGRATION'"; exit 1; }
      ;;
    phase6_1c_jobs_enum)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE6_1C JOBS ENUM MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE6_1C JOBS ENUM MIGRATION'"; exit 1; }
      ;;
    phase7_t2_tenancy)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7 T2 TENANCY MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7 T2 TENANCY MIGRATION'"; exit 1; }
      ;;
    phase7_t6_tenant_settings)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION'"; exit 1; }
      ;;
    tenant_provision_requests)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST TENANT PROVISIONING MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST TENANT PROVISIONING MIGRATION'"; exit 1; }
      ;;
    onboarding_tutorial_state)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ONBOARDING TUTORIAL STATE MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST ONBOARDING TUTORIAL STATE MIGRATION'"; exit 1; }
      ;;
    phase3_recurring_patching)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST RECURRING PATCHING MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST RECURRING PATCHING MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_foundation)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP FOUNDATION MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP FOUNDATION MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_client_secrets)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP CLIENT SECRETS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP CLIENT SECRETS MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_health_monitoring)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP HEALTH MONITORING MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP HEALTH MONITORING MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_network_alerts)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP NETWORK ALERTS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP NETWORK ALERTS MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_interfaces)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP INTERFACES MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP INTERFACES MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_lldp_topology)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP LLDP TOPOLOGY MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP LLDP TOPOLOGY MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_interface_history)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP INTERFACE HISTORY MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP INTERFACE HISTORY MIGRATION'"; exit 1; }
      ;;
    phase7_3_snmp_network_rules)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST PHASE7_3 SNMP NETWORK RULES MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST PHASE7_3 SNMP NETWORK RULES MIGRATION'"; exit 1; }
      ;;
    self_healing_v2)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SELF HEALING V2 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SELF HEALING V2 MIGRATION'"; exit 1; }
      ;;
    script_catalog_provenance)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION'"; exit 1; }
      ;;
    script_community_foundation)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION'"; exit 1; }
      ;;
    script_community_mine_index)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION'"; exit 1; }
      ;;
    smarter_alerts_v1)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST SMARTER ALERTS V1 MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST SMARTER ALERTS V1 MIGRATION'"; exit 1; }
      ;;
    managed_customer_outbox)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION'"; exit 1; }
      ;;
    managed_providers)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST MANAGED PROVIDERS MIGRATION" ]] \
        || { echo "REFUSED: managed provider migration confirmation mismatch"; exit 1; }
      ;;
    business_customer_signups)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST BUSINESS CUSTOMER SIGNUPS MIGRATION" ]] \
        || { echo "REFUSED: business signup migration confirmation mismatch"; exit 1; }
      ;;
    managed_customer_identity_outbox)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION'"; exit 1; }
      ;;
    westy_failure_outbox)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST WESTY FAILURE OUTBOX MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST WESTY FAILURE OUTBOX MIGRATION'"; exit 1; }
      ;;
    westy_diagnostics)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST WESTY DIAGNOSTICS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST WESTY DIAGNOSTICS MIGRATION'"; exit 1; }
      ;;
    westy_diag_followups)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST WESTY DIAG FOLLOWUPS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST WESTY DIAG FOLLOWUPS MIGRATION'"; exit 1; }
      ;;
    westy_alert_workflows)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST WESTY ALERT WORKFLOWS MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST WESTY ALERT WORKFLOWS MIGRATION'"; exit 1; }
      ;;
    bitdefender_deployments)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST BITDEFENDER DEPLOYMENTS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST BITDEFENDER DEPLOYMENTS MIGRATION'"; exit 1; }
      ;;
    bitdefender_customer_deployments)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST BITDEFENDER CUSTOMER DEPLOYMENTS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST BITDEFENDER CUSTOMER DEPLOYMENTS MIGRATION'"; exit 1; }
      ;;
    repair_execution)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST REPAIR EXECUTION MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST REPAIR EXECUTION MIGRATION'"; exit 1; }
      ;;
    westy_alert_queue)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST WESTY ALERT QUEUE MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST WESTY ALERT QUEUE MIGRATION'"; exit 1; }
      ;;
    westy_capability_policy)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST WESTY CAPABILITY POLICY MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST WESTY CAPABILITY POLICY MIGRATION'"; exit 1; }
      ;;
    desktop_sessions)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST DESKTOP SESSIONS MIGRATION" ]] || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST DESKTOP SESSIONS MIGRATION'"; exit 1; }
      ;;
    endpoint_shell)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ENDPOINT SHELL MIGRATION" ]] || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST ENDPOINT SHELL MIGRATION'"; exit 1; }
      ;;
    endpoint_terminal_v2)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ENDPOINT TERMINAL V2 MIGRATION" ]] || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST ENDPOINT TERMINAL V2 MIGRATION'"; exit 1; }
      ;;
    customer_portal_enrollments)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER PORTAL ENROLLMENTS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER PORTAL ENROLLMENTS MIGRATION'"; exit 1; }
      ;;
    customer_device_operations)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER DEVICE OPERATIONS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER DEVICE OPERATIONS MIGRATION'"; exit 1; }
      ;;
    customer_workspace_recipes)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER WORKSPACE RECIPES MIGRATION" ]] \
        || { echo "REFUSED: exact customer workspace migration confirmation required"; exit 1; }
      ;;
    customer_security_orders)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER SECURITY ORDERS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER SECURITY ORDERS MIGRATION'"; exit 1; }
      ;;
    customer_benefit_protection)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER BENEFIT PROTECTION MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER BENEFIT PROTECTION MIGRATION'"; exit 1; }
      ;;
    customer_security_order_associations)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS MIGRATION'"; exit 1; }
      ;;
    customer_protection_replacements)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENTS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENTS MIGRATION'"; exit 1; }
      ;;
    customer_benefit_employee_attributions)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS MIGRATION'"; exit 1; }
      ;;
    customer_protection_replacement_prepares)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES MIGRATION'"; exit 1; }
      ;;
    repair_reconciliation)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST REPAIR RECONCILIATION MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST REPAIR RECONCILIATION MIGRATION'"; exit 1; }
      ;;
    alert_ignores)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ALERT IGNORES MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST ALERT IGNORES MIGRATION'"; exit 1; }
      ;;
    central_devices)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST CENTRAL DEVICES MIGRATION" ]]         || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST CENTRAL DEVICES MIGRATION'"; exit 1; }
      ;;
    android_device_management)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ANDROID DEVICE MANAGEMENT MIGRATION" ]] \
        || { echo "REFUSED: migration apply requires the exact phrase 'APPLY MILEPOST ANDROID DEVICE MANAGEMENT MIGRATION'"; exit 1; }
      ;;
    native_agent_operations)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST NATIVE AGENT OPERATIONS MIGRATION" ]] \
        || { echo "REFUSED: exact native_agent_operations migration confirmation required"; exit 1; }
      ;;
    agent_update_policy)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST AGENT UPDATE POLICY MIGRATION" ]] \
        || { echo "REFUSED: exact agent_update_policy migration confirmation required"; exit 1; }
      ;;
    tenant_branding)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST TENANT BRANDING MIGRATION" ]] \
        || { echo "REFUSED: exact tenant_branding migration confirmation required"; exit 1; }
      ;;
    android_device_operations)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST ANDROID DEVICE OPERATIONS MIGRATION" ]] \
        || { echo "REFUSED: exact android_device_operations migration confirmation required"; exit 1; }
      ;;
    unifi_network)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST UNIFI NETWORK MIGRATION" ]] \
        || { echo "REFUSED: exact unifi_network migration confirmation required"; exit 1; }
      ;;
    unifi_account_sites)
      [[ "${MP_MIGRATION_CONFIRMATION:-}" == "APPLY MILEPOST UNIFI ACCOUNT SITES MIGRATION" ]] \
        || { echo "REFUSED: exact unifi_account_sites migration confirmation required"; exit 1; }
      ;;
    *)
      echo "REFUSED: unknown migration selection" >&2; exit 1 ;;
  esac
  echo "migration confirmation accepted"
else
  echo "migration audit: no confirmation required"
fi
