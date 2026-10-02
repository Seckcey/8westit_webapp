#!/usr/bin/env bash
# Executes the production packager, catalog manifest validator and confirmation boundary.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$ROOT"
# shellcheck source=tools/deploy/lib.sh
source tools/deploy/lib.sh
# shellcheck source=tools/deploy/migration_lib.sh
source tools/deploy/migration_lib.sh
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
refused() { if "$@" >"$WORK/refusal.log" 2>&1; then echo 'Expected refusal' >&2; exit 1; fi; }
sha="$(git rev-parse HEAD)"
bash tools/deploy/build_migration.sh "$sha" business_customer_signups "$WORK/package"
manifest="$WORK/package/pkg/manifests/migration-metadata.json"
payload="$WORK/package/pkg/migration/$(basename "$MPM_REPO_PATH_BUSINESS_SIGNUPS")"
[[ "$(php tools/deploy/business_customer_signup_migration.php validate-manifest --manifest "$manifest")" == "$sha" ]]
mpm_migration_entry_ok "migration/$(basename "$payload")"
[[ "$(mpm_id_for_basename "$(basename "$payload")")" == business_customer_signups ]]
refused mpm_migration_entry_ok 'migration/../../config.php'
refused mpm_is_known_id 'business_customer_signups;id'
refused bash tools/deploy/build_migration.sh "$sha" business_customer_signups_typo "$WORK/rejected"
cp "$payload" "$WORK/tampered.sql"
printf '\n-- changed\n' >> "$WORK/tampered.sql"
# shellcheck disable=SC2016 # the child shell expands its positional parameter
refused bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_verify_file business_customer_signups "$1"' _ "$WORK/tampered.sql"
# shellcheck disable=SC2016 # PHP variables are literal shell arguments
php -r '$p=$argv[1];$m=json_decode(file_get_contents($p),true);$m["migrationId"]="managed_providers";file_put_contents($argv[2],json_encode($m));' "$manifest" "$WORK/wrong.json"
refused php tools/deploy/business_customer_signup_migration.php validate-manifest --manifest "$WORK/wrong.json"
export MP_RELEASE_MODE=migrate MP_MIGRATION_MODE=apply MP_MIGRATION_SELECTION=business_customer_signups
export MP_MIGRATION_TARGET_SHA="$sha" MP_MIGRATION_EXPECTED_CURRENT_SHA="$sha"
export MP_MIGRATION_SERVER_TOOLING_CONFIRMATION="SYNCED MILEPOST BUSINESS CUSTOMER SIGNUPS TOOLS FOR $sha"
export MP_MIGRATION_CONFIRMATION='APPLY MILEPOST BUSINESS CUSTOMER SIGNUPS MIGRATION'
bash tools/deploy/confirm_migration.sh
refused env MP_MIGRATION_CONFIRMATION='APPLY MILEPOST MANAGED PROVIDERS MIGRATION' bash tools/deploy/confirm_migration.sh
refused env MP_MIGRATION_SERVER_TOOLING_CONFIRMATION="SYNCED MILEPOST MANAGED PROVIDERS TOOLS FOR $sha" bash tools/deploy/confirm_migration.sh
refused env MP_MIGRATION_TARGET_SHA=bad bash tools/deploy/confirm_migration.sh
refused env MP_RELEASE_MODE=audit bash tools/deploy/confirm_migration.sh
echo 'Business signup protected package, manifest, tamper and confirmation checks passed'
