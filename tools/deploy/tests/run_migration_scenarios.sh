#!/usr/bin/env bash
# Milepost deploy — HERMETIC migration-runner scenarios (Phase 4A.4). One scenario per invocation, against
# throwaway temp dirs. The DB-touching applier subcommands (introspect/apply) and mysqldump are STUBBED so
# no database is required; the real remote_migrate.sh orchestration, package verification, manifest
# validation, backup-defaults writer, receipt logic, and idempotency run for real. On success prints
# "MIGRATION SCENARIO <name>: PASS" and exits 0; any failure prints FAIL and exits non-zero.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
DEPLOY="$ROOT/tools/deploy"
SCEN="${1:?usage: run_migration_scenarios.sh <scenario>}"

FAILED=0
fail() { echo "  [FAIL] $*"; FAILED=1; }
pass() { echo "MIGRATION SCENARIO $SCEN: PASS"; }
finish() { if (( FAILED )); then echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; fi; pass; exit 0; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK" 2>/dev/null || true' EXIT INT TERM

# ── fixture (EC2, Phase 1E.2): an application root with config/ + public/ (DocumentRoot) + a backups dir
#    OUTSIDE the app root + a built package. ───────────────────────────────────────────────────────────────
PORTAL="$WORK/app/apps/milepost/current"; DOC="$PORTAL/public"; BK="$WORK/backups"
mkdir -p "$PORTAL/config" "$DOC" "$BK"
SENTINEL_PW='S3ntinel_Pw!x9'
cat > "$PORTAL/config/config.php" <<PHP
<?php return ['db'=>['host'=>'localhost','port'=>'','name'=>'acct_rmm','user'=>'acct_u','pass'=>'$SENTINEL_PW','charset'=>'utf8mb4']];
PHP

PKG="$WORK/pkg"; mkdir -p "$PKG"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase4a4_approval_table "$PKG" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE="$PKG/milepost-migration.tar.gz"

# Phase 4A.8 package (the ENUM widen) — used by the p4a8_* scenarios.
PKG8="$WORK/pkg8"; mkdir -p "$PKG8"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase4a8_assistant_enum "$PKG8" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the 4A.8 migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE8="$PKG8/milepost-migration.tar.gz"

# Phase 6.1c package (agents.isolated + disabled quick-action seed) — used by the p61c_* scenarios.
PKG61C="$WORK/pkg61c"; mkdir -p "$PKG61C"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase6_1c_isolation "$PKG61C" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the 6.1c migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVE61C="$PKG61C/milepost-migration.tar.gz"

# Automated tenant-provisioning receipt-table package — used to prove the proactive DDL/receipt recovery.
PKGPROV="$WORK/pkgprov"; mkdir -p "$PKGPROV"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" tenant_provision_requests "$PKGPROV" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the tenant-provisioning migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVEPROV="$PKGPROV/milepost-migration.tar.gz"

# SNMP client-secrets package — its audit scenario exercises the real packager manifest against the real
# applier validator. This is the release boundary used by production before any database connection.
PKGSNMPCLIENT="$WORK/pkgsnmpclient"; mkdir -p "$PKGSNMPCLIENT"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase7_3_snmp_client_secrets "$PKGSNMPCLIENT" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the SNMP client-secrets migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVESNMPCLIENT="$PKGSNMPCLIENT/milepost-migration.tar.gz"

# SNMP health-monitoring package — its audit scenario proves the fixed catalog entry and manifest pins
# against the real applier validator before any database connection.
PKGSNMPHEALTH="$WORK/pkgsnmphealth"; mkdir -p "$PKGSNMPHEALTH"
bash "$DEPLOY/build_migration.sh" "$(cd "$ROOT" && git rev-parse HEAD)" phase7_3_snmp_health_monitoring "$PKGSNMPHEALTH" >/dev/null 2>&1 \
  || { echo "  [FAIL] could not build the SNMP health-monitoring migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
ARCHIVESNMPHEALTH="$PKGSNMPHEALTH/milepost-migration.tar.gz"

# The network-alert migration is already tracked. Package the immutable Git blob from the real target commit so
# worktree EOL filters cannot alter the byte-pinned release artifact.
ARCHIVESNMPALERTS=""
if [[ "$SCEN" == snmp_network_alerts_* ]]; then
  SNMP_ALERTS_TARGET="$(cd "$ROOT" && git rev-parse HEAD)"
  PKGSNMPALERTS="$WORK/pkgsnmpalerts"; mkdir -p "$PKGSNMPALERTS"
  bash "$DEPLOY/build_migration.sh" "$SNMP_ALERTS_TARGET" \
    phase7_3_snmp_network_alerts "$PKGSNMPALERTS" >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the SNMP network-alert migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVESNMPALERTS="$PKGSNMPALERTS/milepost-migration.tar.gz"
fi

# The interface migration is also tracked; package its immutable Git blob directly.
ARCHIVESNMPINTERFACES=""
if [[ "$SCEN" == snmp_interfaces_* ]]; then
  SNMP_INTERFACES_TARGET="$(cd "$ROOT" && git rev-parse HEAD)"
  PKGSNMPINTERFACES="$WORK/pkgsnmpinterfaces"; mkdir -p "$PKGSNMPINTERFACES"
  bash "$DEPLOY/build_migration.sh" "$SNMP_INTERFACES_TARGET" \
    phase7_3_snmp_interfaces "$PKGSNMPINTERFACES" >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the SNMP interfaces migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVESNMPINTERFACES="$PKGSNMPINTERFACES/milepost-migration.tar.gz"
fi

# The LLDP migration is tracked; package its immutable Git blob directly.
ARCHIVESNMPLLDP=""
if [[ "$SCEN" == snmp_lldp_* ]]; then
  SNMP_LLDP_TARGET="$(cd "$ROOT" && git rev-parse HEAD)"
  PKGSNMPLLDP="$WORK/pkgsnmplldp"; mkdir -p "$PKGSNMPLLDP"
  bash "$DEPLOY/build_migration.sh" "$SNMP_LLDP_TARGET" \
    phase7_3_snmp_lldp_topology "$PKGSNMPLLDP" >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the SNMP LLDP migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVESNMPLLDP="$PKGSNMPLLDP/milepost-migration.tar.gz"
fi

# Build the in-review interface-history migration from a private git tree so the production packager is
# exercised without staging or committing developer work.
ARCHIVESNMPIFH=""
if [[ "$SCEN" == snmp_interface_history_* ]]; then
  SNMP_IFH_PACKAGING_ROOT="$WORK/snmp-interface-history-packaging"
  mkdir -p "$SNMP_IFH_PACKAGING_ROOT/tools/deploy" \
    "$SNMP_IFH_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$SNMP_IFH_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql" \
    "$SNMP_IFH_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$SNMP_IFH_PACKAGING_ROOT" init -q
  git -C "$SNMP_IFH_PACKAGING_ROOT" config core.autocrlf false
  git -C "$SNMP_IFH_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$SNMP_IFH_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  SNMP_IFH_TARGET="$(git -C "$SNMP_IFH_PACKAGING_ROOT" rev-parse HEAD)"
  PKGSNMPIFH="$WORK/pkgsnmpifh"; mkdir -p "$PKGSNMPIFH"
  ( cd "$SNMP_IFH_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$SNMP_IFH_TARGET" phase7_3_snmp_interface_history "$PKGSNMPIFH" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the SNMP interface-history migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVESNMPIFH="$PKGSNMPIFH/milepost-migration.tar.gz"
fi

# Build the in-review network-rule migration from a private git tree without staging developer work.
ARCHIVESNMPNRULES=""
if [[ "$SCEN" == snmp_network_rules_* ]]; then
  SNMP_NRULES_PACKAGING_ROOT="$WORK/snmp-network-rules-packaging"
  mkdir -p "$SNMP_NRULES_PACKAGING_ROOT/tools/deploy" \
    "$SNMP_NRULES_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$SNMP_NRULES_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql" \
    "$SNMP_NRULES_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$SNMP_NRULES_PACKAGING_ROOT" init -q
  git -C "$SNMP_NRULES_PACKAGING_ROOT" config core.autocrlf false
  git -C "$SNMP_NRULES_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$SNMP_NRULES_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  SNMP_NRULES_TARGET="$(git -C "$SNMP_NRULES_PACKAGING_ROOT" rev-parse HEAD)"
  PKGSNMPNRULES="$WORK/pkgsnmpnrules"; mkdir -p "$PKGSNMPNRULES"
  ( cd "$SNMP_NRULES_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$SNMP_NRULES_TARGET" phase7_3_snmp_network_rules "$PKGSNMPNRULES" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the SNMP network-rule migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVESNMPNRULES="$PKGSNMPNRULES/milepost-migration.tar.gz"
fi

# Self-Healing v2 is tracked at the target commit. Build only for its focused scenarios so the existing
# suite stays quick while still exercising the real immutable-blob packager and fixed catalog mapping.
ARCHIVESELFHEALINGV2=""
if [[ "$SCEN" == self_healing_v2_* ]]; then
  SELF_HEALING_V2_TARGET="$(cd "$ROOT" && git rev-parse HEAD)"
  PKGSELFHEALINGV2="$WORK/pkgselfhealingv2"; mkdir -p "$PKGSELFHEALINGV2"
  bash "$DEPLOY/build_migration.sh" "$SELF_HEALING_V2_TARGET" \
    self_healing_v2 "$PKGSELFHEALINGV2" >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the Self-Healing v2 migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVESELFHEALINGV2="$PKGSELFHEALINGV2/milepost-migration.tar.gz"
fi

# Script-catalog provenance is tracked at the target commit. Its scenarios exercise the same immutable
# package path while proving that the additive ALTER neither backfills nor exposes tenant script rows.
ARCHIVECATALOGPROVENANCE=""
if [[ "$SCEN" == script_catalog_provenance_* ]]; then
  CATALOG_PROVENANCE_TARGET="$(cd "$ROOT" && git rev-parse HEAD)"
  PKGCATALOGPROVENANCE="$WORK/pkgcatalogprovenance"; mkdir -p "$PKGCATALOGPROVENANCE"
  bash "$DEPLOY/build_migration.sh" "$CATALOG_PROVENANCE_TARGET" \
    script_catalog_provenance "$PKGCATALOGPROVENANCE" >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the script-catalog provenance migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVECATALOGPROVENANCE="$PKGCATALOGPROVENANCE/milepost-migration.tar.gz"
fi

# Script-community foundation is in-review in this worktree. Build its immutable payload from an isolated
# Git tree so the production packager sees the exact LF-normalized blob without staging developer work.
ARCHIVECOMMUNITY=""
if [[ "$SCEN" == script_community_foundation_* ]]; then
  COMMUNITY_PACKAGING_ROOT="$WORK/script-community-packaging"
  mkdir -p "$COMMUNITY_PACKAGING_ROOT/tools/deploy" \
    "$COMMUNITY_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$COMMUNITY_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-21_script_community_foundation.sql" \
    "$COMMUNITY_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$COMMUNITY_PACKAGING_ROOT" init -q
  # Normalize the copied Windows checkout to the same LF bytes that production packages from Git.
  git -C "$COMMUNITY_PACKAGING_ROOT" config core.autocrlf input
  git -C "$COMMUNITY_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$COMMUNITY_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  COMMUNITY_TARGET="$(git -C "$COMMUNITY_PACKAGING_ROOT" rev-parse HEAD)"
  PKGCOMMUNITY="$WORK/pkgcommunity"; mkdir -p "$PKGCOMMUNITY"
  ( cd "$COMMUNITY_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$COMMUNITY_TARGET" script_community_foundation "$PKGCOMMUNITY" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the script-community foundation migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVECOMMUNITY="$PKGCOMMUNITY/milepost-migration.tar.gz"
fi

# The Mine publisher-history index is in-review in this worktree. Package its exact LF-normalized blob from
# an isolated Git tree so its hermetic protected-runner scenarios never depend on developer staging state.
ARCHIVEMINEINDEX=""
if [[ "$SCEN" == script_community_mine_index_* ]]; then
  MINE_INDEX_PACKAGING_ROOT="$WORK/script-community-mine-index-packaging"
  mkdir -p "$MINE_INDEX_PACKAGING_ROOT/tools/deploy" \
    "$MINE_INDEX_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$MINE_INDEX_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-21_script_community_mine_index.sql" \
    "$MINE_INDEX_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$MINE_INDEX_PACKAGING_ROOT" init -q
  git -C "$MINE_INDEX_PACKAGING_ROOT" config core.autocrlf input
  git -C "$MINE_INDEX_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$MINE_INDEX_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  MINE_INDEX_TARGET="$(git -C "$MINE_INDEX_PACKAGING_ROOT" rev-parse HEAD)"
  PKGMINEINDEX="$WORK/pkgmineindex"; mkdir -p "$PKGMINEINDEX"
  ( cd "$MINE_INDEX_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$MINE_INDEX_TARGET" script_community_mine_index "$PKGMINEINDEX" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the script-community Mine-index migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVEMINEINDEX="$PKGMINEINDEX/milepost-migration.tar.gz"
fi

# The managed-customer outbox migration is in-review in this worktree. Package its exact LF-normalized
# blob from an isolated Git tree so the protected-runner scenarios exercise immutable target bytes without
# staging or committing the developer's other managed-customer work.
ARCHIVEMANAGEDCUSTOMER=""
if [[ "$SCEN" == managed_customer_outbox_* ]]; then
  MANAGED_CUSTOMER_PACKAGING_ROOT="$WORK/managed-customer-outbox-packaging"
  mkdir -p "$MANAGED_CUSTOMER_PACKAGING_ROOT/tools/deploy" \
    "$MANAGED_CUSTOMER_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$MANAGED_CUSTOMER_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-26_managed_customer_outbox.sql" \
    "$MANAGED_CUSTOMER_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$MANAGED_CUSTOMER_PACKAGING_ROOT" init -q
  git -C "$MANAGED_CUSTOMER_PACKAGING_ROOT" config core.autocrlf input
  git -C "$MANAGED_CUSTOMER_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$MANAGED_CUSTOMER_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  MANAGED_CUSTOMER_TARGET="$(git -C "$MANAGED_CUSTOMER_PACKAGING_ROOT" rev-parse HEAD)"
  PKGMANAGEDCUSTOMER="$WORK/pkgmanagedcustomer"; mkdir -p "$PKGMANAGEDCUSTOMER"
  ( cd "$MANAGED_CUSTOMER_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$MANAGED_CUSTOMER_TARGET" managed_customer_outbox "$PKGMANAGEDCUSTOMER" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the managed-customer outbox migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVEMANAGEDCUSTOMER="$PKGMANAGEDCUSTOMER/milepost-migration.tar.gz"
fi

# Package the Westy failure-only outbox's exact LF-normalized blob from an isolated Git tree so the
# production packager and runner see immutable target bytes without staging developer work.
ARCHIVEWESTYFAILURE=""
ARCHIVEMANAGEDCUSTOMERIDENTITY=""
if [[ "$SCEN" == managed_customer_identity_outbox_* ]]; then
  MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT="$WORK/managed-customer-identity-outbox-packaging"
  mkdir -p "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT/tools/deploy" \
    "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql" \
    "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" init -q
  git -C "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" config core.autocrlf input
  git -C "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  MANAGED_CUSTOMER_IDENTITY_TARGET="$(git -C "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" rev-parse HEAD)"
  PKGMANAGEDCUSTOMERIDENTITY="$WORK/pkgmanagedcustomeridentity"; mkdir -p "$PKGMANAGEDCUSTOMERIDENTITY"
  ( cd "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$MANAGED_CUSTOMER_IDENTITY_TARGET" managed_customer_identity_outbox "$PKGMANAGEDCUSTOMERIDENTITY" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the managed-customer identity outbox migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVEMANAGEDCUSTOMERIDENTITY="$PKGMANAGEDCUSTOMERIDENTITY/milepost-migration.tar.gz"
fi

if [[ "$SCEN" == westy_failure_outbox_* ]]; then
  WESTY_FAILURE_PACKAGING_ROOT="$WORK/westy-failure-outbox-packaging"
  mkdir -p "$WESTY_FAILURE_PACKAGING_ROOT/tools/deploy" \
    "$WESTY_FAILURE_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$WESTY_FAILURE_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-08-27_westy_failure_outbox.sql" \
    "$WESTY_FAILURE_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$WESTY_FAILURE_PACKAGING_ROOT" init -q
  git -C "$WESTY_FAILURE_PACKAGING_ROOT" config core.autocrlf input
  git -C "$WESTY_FAILURE_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$WESTY_FAILURE_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  WESTY_FAILURE_TARGET="$(git -C "$WESTY_FAILURE_PACKAGING_ROOT" rev-parse HEAD)"
  PKGWESTYFAILURE="$WORK/pkgwestyfailure"; mkdir -p "$PKGWESTYFAILURE"
  ( cd "$WESTY_FAILURE_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$WESTY_FAILURE_TARGET" westy_failure_outbox "$PKGWESTYFAILURE" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the Westy failure outbox migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVEWESTYFAILURE="$PKGWESTYFAILURE/milepost-migration.tar.gz"
fi

# Package the Westy diagnostics migration's exact LF-normalized blob from an isolated Git tree so the
# production packager and runner see immutable target bytes without staging developer work.
ARCHIVEWESTYDIAG=""
if [[ "$SCEN" == westy_diagnostics_* ]]; then
  WESTY_DIAG_PACKAGING_ROOT="$WORK/westy-diagnostics-packaging"
  mkdir -p "$WESTY_DIAG_PACKAGING_ROOT/tools/deploy" \
    "$WESTY_DIAG_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$WESTY_DIAG_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-09-02_westy_diagnostics.sql" \
    "$WESTY_DIAG_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$WESTY_DIAG_PACKAGING_ROOT" init -q
  git -C "$WESTY_DIAG_PACKAGING_ROOT" config core.autocrlf input
  git -C "$WESTY_DIAG_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$WESTY_DIAG_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  WESTY_DIAG_TARGET="$(git -C "$WESTY_DIAG_PACKAGING_ROOT" rev-parse HEAD)"
  PKGWESTYDIAG="$WORK/pkgwestydiag"; mkdir -p "$PKGWESTYDIAG"
  ( cd "$WESTY_DIAG_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$WESTY_DIAG_TARGET" westy_diagnostics "$PKGWESTYDIAG" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the Westy diagnostics migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVEWESTYDIAG="$PKGWESTYDIAG/milepost-migration.tar.gz"
fi

# Package the Westy diagnostics follow-ups migration's exact LF-normalized blob from an isolated Git tree so
# the production packager and runner see immutable target bytes without staging developer work.
ARCHIVEWESTYDIAGFOLLOWUPS=""
if [[ "$SCEN" == westy_diag_followups_* ]]; then
  WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT="$WORK/westy-diag-followups-packaging"
  mkdir -p "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT/tools/deploy" \
    "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT/portal/db/migrations"
  cp "$DEPLOY/build_migration.sh" "$DEPLOY/lib.sh" "$DEPLOY/migration_lib.sh" \
    "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT/tools/deploy/"
  cp "$ROOT/portal/db/migrations/2026-09-04_westy_diag_followups.sql" \
    "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT/portal/db/migrations/"
  git -C "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" init -q
  git -C "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" config core.autocrlf input
  git -C "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" add tools/deploy portal/db/migrations
  git -C "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" -c user.name='Milepost Migration Test' \
    -c user.email='migration-test@invalid.example' commit -qm 'fixture'
  WESTY_DIAG_FOLLOWUPS_TARGET="$(git -C "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" rev-parse HEAD)"
  PKGWESTYDIAGFOLLOWUPS="$WORK/pkgwestydiagfollowups"; mkdir -p "$PKGWESTYDIAGFOLLOWUPS"
  ( cd "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" && bash tools/deploy/build_migration.sh \
    "$WESTY_DIAG_FOLLOWUPS_TARGET" westy_diag_followups "$PKGWESTYDIAGFOLLOWUPS" ) >/dev/null 2>&1 \
    || { echo "  [FAIL] could not build the Westy diagnostics follow-ups migration package"; echo "MIGRATION SCENARIO $SCEN: FAIL"; exit 1; }
  ARCHIVEWESTYDIAGFOLLOWUPS="$PKGWESTYDIAGFOLLOWUPS/milepost-migration.tar.gz"
fi

# ── canned applier responses (introspect/apply). Overridden per scenario. ────────────────────────────────
INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":null,"mismatches":["table absent"]}'
INTRO_OK='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"mismatches":[]}'
INTRO_BAD='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"mismatches":["engine mismatch"]}'
APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"mismatches":[]}'
APPLY_BAD='{"action":"apply","ok":false,"table_exists":true,"schema_ok":false,"row_count":0,"mismatches":["engine mismatch"]}'

# The SNMP network-alert applier reports row_count as the number of non-empty resource tables, not the
# number of alert rows. Keep these fixtures structurally aligned with that branch's real snapshots.
SNMP_ALERTS_INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":[],"rows_by_table":[],"drift":false,"mismatches":[]}'
SNMP_ALERTS_INTRO_PREFIX='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":["network_alert_policies"],"rows_by_table":{"network_alert_policies":0},"drift":false,"mismatches":[]}'
SNMP_ALERTS_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_alert_policies","network_alerts","network_alert_deliveries"],"rows_by_table":{"network_alert_policies":0,"network_alerts":0,"network_alert_deliveries":0},"drift":false,"mismatches":[]}'
SNMP_ALERTS_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":2,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_alert_policies","network_alerts","network_alert_deliveries"],"rows_by_table":{"network_alert_policies":1,"network_alerts":1,"network_alert_deliveries":0},"drift":false,"mismatches":[]}'
SNMP_ALERTS_INTRO_DRIFT='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["network_alert_policies"],"rows_by_table":{"network_alert_policies":0},"drift":true,"mismatches":["network_alert_policies column set or order mismatch"]}'
SNMP_ALERTS_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_alert_policies","network_alerts","network_alert_deliveries"],"rows_by_table":{"network_alert_policies":0,"network_alerts":0,"network_alert_deliveries":0},"drift":false,"mismatches":[]}'

# The interface applier uses the same bounded non-empty-table count contract across exactly two tables.
SNMP_INTERFACES_INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":[],"rows_by_table":[],"drift":false,"mismatches":[]}'
SNMP_INTERFACES_INTRO_PREFIX='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":["network_interface_runs"],"rows_by_table":{"network_interface_runs":0},"drift":false,"mismatches":[]}'
SNMP_INTERFACES_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_interface_runs","network_interfaces"],"rows_by_table":{"network_interface_runs":0,"network_interfaces":0},"drift":false,"mismatches":[]}'
SNMP_INTERFACES_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":2,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_interface_runs","network_interfaces"],"rows_by_table":{"network_interface_runs":1,"network_interfaces":1},"drift":false,"mismatches":[]}'
SNMP_INTERFACES_INTRO_DRIFT='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["network_interface_runs"],"rows_by_table":{"network_interface_runs":0},"drift":true,"mismatches":["network_interface_runs column set or order mismatch"]}'
SNMP_INTERFACES_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_interface_runs","network_interfaces"],"rows_by_table":{"network_interface_runs":0,"network_interfaces":0},"drift":false,"mismatches":[]}'

# The LLDP applier uses the same bounded non-empty-table count contract across exactly two tables.
SNMP_LLDP_INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":[],"rows_by_table":[],"drift":false,"mismatches":[]}'
SNMP_LLDP_INTRO_PREFIX='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":["network_lldp_runs"],"rows_by_table":{"network_lldp_runs":0},"drift":false,"mismatches":[]}'
SNMP_LLDP_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_lldp_runs","network_lldp_neighbors"],"rows_by_table":{"network_lldp_runs":0,"network_lldp_neighbors":0},"drift":false,"mismatches":[]}'
SNMP_LLDP_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":2,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_lldp_runs","network_lldp_neighbors"],"rows_by_table":{"network_lldp_runs":1,"network_lldp_neighbors":1},"drift":false,"mismatches":[]}'
SNMP_LLDP_INTRO_DRIFT='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["network_lldp_runs"],"rows_by_table":{"network_lldp_runs":0},"drift":true,"mismatches":["network_lldp_runs column set or order mismatch"]}'
SNMP_LLDP_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_lldp_runs","network_lldp_neighbors"],"rows_by_table":{"network_lldp_runs":0,"network_lldp_neighbors":0},"drift":false,"mismatches":[]}'

# Interface history is another exact two-table additive family with the same resumable-prefix contract.
SNMP_IFH_INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":[],"rows_by_table":[],"drift":false,"mismatches":[]}'
SNMP_IFH_INTRO_PREFIX='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":["network_interface_metric_samples"],"rows_by_table":{"network_interface_metric_samples":0},"drift":false,"mismatches":[]}'
SNMP_IFH_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_interface_metric_samples","network_interface_metric_rollups"],"rows_by_table":{"network_interface_metric_samples":0,"network_interface_metric_rollups":0},"drift":false,"mismatches":[]}'
SNMP_IFH_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":2,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_interface_metric_samples","network_interface_metric_rollups"],"rows_by_table":{"network_interface_metric_samples":1,"network_interface_metric_rollups":1},"drift":false,"mismatches":[]}'
SNMP_IFH_INTRO_DRIFT='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["network_interface_metric_samples"],"rows_by_table":{"network_interface_metric_samples":0},"drift":true,"mismatches":["network_interface_metric_samples column set or order mismatch"]}'
SNMP_IFH_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_interface_metric_samples","network_interface_metric_rollups"],"rows_by_table":{"network_interface_metric_samples":0,"network_interface_metric_rollups":0},"drift":false,"mismatches":[]}'

# Network rules use the same contract across exactly four ordered tables.
SNMP_NRULES_INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":[],"rows_by_table":[],"drift":false,"mismatches":[]}'
SNMP_NRULES_INTRO_PREFIX='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":["network_rule_policies"],"rows_by_table":{"network_rule_policies":0},"drift":false,"mismatches":[]}'
SNMP_NRULES_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_rule_policies","network_rule_states","network_rule_alerts","network_rule_deliveries"],"rows_by_table":{"network_rule_policies":0,"network_rule_states":0,"network_rule_alerts":0,"network_rule_deliveries":0},"drift":false,"mismatches":[]}'
SNMP_NRULES_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":4,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_rule_policies","network_rule_states","network_rule_alerts","network_rule_deliveries"],"rows_by_table":{"network_rule_policies":1,"network_rule_states":1,"network_rule_alerts":1,"network_rule_deliveries":1},"drift":false,"mismatches":[]}'
SNMP_NRULES_INTRO_DRIFT='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["network_rule_policies"],"rows_by_table":{"network_rule_policies":0},"drift":true,"mismatches":["network_rule_policies column set or order mismatch"]}'
SNMP_NRULES_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["network_rule_policies","network_rule_states","network_rule_alerts","network_rule_deliveries"],"rows_by_table":{"network_rule_policies":0,"network_rule_states":0,"network_rule_alerts":0,"network_rule_deliveries":0},"drift":false,"mismatches":[]}'

# Self-Healing v2 uses the same bounded non-empty-table count across the exact ordered two-table family.
SELF_HEALING_V2_INTRO_ABSENT='{"action":"introspect","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":[],"rows_by_table":[],"drift":false,"mismatches":[]}'
SELF_HEALING_V2_INTRO_PREFIX='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_tables":["automation_v2_policies"],"rows_by_table":{"automation_v2_policies":0},"drift":false,"mismatches":[]}'
SELF_HEALING_V2_INTRO_PREFIX_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":1,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["automation_v2_policies"],"rows_by_table":{"automation_v2_policies":1},"drift":true,"mismatches":["nonempty policies-only prefix is not resumable"]}'
SELF_HEALING_V2_INTRO_WRONG_ORDER='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_tables":["automation_run_outcomes"],"rows_by_table":{"automation_run_outcomes":0},"drift":true,"mismatches":["automation_run_outcomes exists without automation_v2_policies"]}'
SELF_HEALING_V2_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["automation_v2_policies","automation_run_outcomes"],"rows_by_table":{"automation_v2_policies":0,"automation_run_outcomes":0},"drift":false,"mismatches":[]}'
SELF_HEALING_V2_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":2,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["automation_v2_policies","automation_run_outcomes"],"rows_by_table":{"automation_v2_policies":1,"automation_run_outcomes":1},"drift":false,"mismatches":[]}'
SELF_HEALING_V2_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_nonempty_table_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_tables":["automation_v2_policies","automation_run_outcomes"],"rows_by_table":{"automation_v2_policies":0,"automation_run_outcomes":0},"drift":false,"mismatches":[]}'

# Provenance row_count is the number of existing scripts with any provenance value. Ordinary legacy
# rows do not count, so an exact final schema with row_count=0 is the only receipt-gap recovery state.
CATALOG_PROVENANCE_INTRO_PREREQ='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_provenance_row_count":true,"column_exists":false,"column_ok":false,"partial_create_ok":false,"drift":false,"mismatches":[]}'
CATALOG_PROVENANCE_INTRO_PARTIAL='{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_provenance_row_count":true,"column_exists":true,"column_ok":false,"partial_create_ok":false,"drift":true,"mismatches":["partial script-catalog provenance objects"]}'
CATALOG_PROVENANCE_INTRO_EXACT_EMPTY='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_provenance_row_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"drift":false,"mismatches":[]}'
CATALOG_PROVENANCE_INTRO_EXACT_POPULATED='{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":1,"row_count_is_provenance_row_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"drift":false,"mismatches":[]}'
CATALOG_PROVENANCE_APPLY_OK='{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_provenance_row_count":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"drift":false,"mismatches":[]}'

# Community recovery is a four-state hybrid: S0 is the exact prerequisite, S1/S2 are exact empty ordered
# CREATE prefixes, and S3 is the complete CREATE/CREATE/ALTER state. Any other ordering/shape is DRIFT.
COMMUNITY_INTRO_S0='{"action":"introspect","recovery_state":"S0","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_objects":[],"drift":false,"mismatches":["script community foundation absent"]}'
COMMUNITY_INTRO_S1='{"action":"introspect","recovery_state":"S1","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_objects":["table:script_community_publications"],"drift":false,"mismatches":["withdrawals table and scripts extension absent"]}'
COMMUNITY_INTRO_S2='{"action":"introspect","recovery_state":"S2","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":false,"column_ok":false,"partial_create_ok":true,"present_objects":["table:script_community_publications","table:script_community_withdrawals"],"drift":false,"mismatches":["scripts extension absent"]}'
COMMUNITY_INTRO_S3_EMPTY='{"action":"introspect","recovery_state":"S3","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_objects":["table:script_community_publications","table:script_community_withdrawals","column:community_publication_id","column:community_publisher_tenant_id","index:idx_scripts_community_publication","index:idx_scripts_community_publisher_tenant","foreign-key:fk_scripts_community_publication","foreign-key:fk_scripts_community_publisher_tenant"],"drift":false,"mismatches":[]}'
COMMUNITY_INTRO_S3_POPULATED='{"action":"introspect","recovery_state":"S3","table_exists":true,"schema_ok":true,"row_count":2,"row_count_is_bounded_surface_presence":true,"publication_row_count":1,"withdrawal_row_count":1,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_objects":["table:script_community_publications","table:script_community_withdrawals","column:community_publication_id","column:community_publisher_tenant_id","index:idx_scripts_community_publication","index:idx_scripts_community_publisher_tenant","foreign-key:fk_scripts_community_publication","foreign-key:fk_scripts_community_publisher_tenant"],"drift":false,"mismatches":[]}'
COMMUNITY_INTRO_DRIFT='{"action":"introspect","recovery_state":"DRIFT","table_exists":true,"schema_ok":false,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_objects":["table:script_community_withdrawals"],"drift":true,"mismatches":["withdrawals table exists before publications table"]}'
COMMUNITY_INTRO_NONEMPTY_PREFIX='{"action":"introspect","recovery_state":"DRIFT","table_exists":true,"schema_ok":false,"row_count":1,"row_count_is_bounded_surface_presence":true,"publication_row_count":1,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_objects":["table:script_community_publications"],"drift":true,"mismatches":["partial publications table is nonempty"]}'
COMMUNITY_INTRO_RESERVED_COLLISION='{"action":"introspect","recovery_state":"DRIFT","table_exists":false,"schema_ok":false,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":1,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_objects":[],"drift":true,"mismatches":["reserved community catalog-key prefix already present before scripts extension"]}'
COMMUNITY_APPLY_OK='{"action":"apply","ok":true,"recovery_state":"S3","table_exists":true,"schema_ok":true,"row_count":0,"row_count_is_bounded_surface_presence":true,"publication_row_count":0,"withdrawal_row_count":0,"community_script_row_count":0,"reserved_prefix_row_count":0,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_objects":["table:script_community_publications","table:script_community_withdrawals","column:community_publication_id","column:community_publisher_tenant_id","index:idx_scripts_community_publication","index:idx_scripts_community_publisher_tenant","foreign-key:fk_scripts_community_publication","foreign-key:fk_scripts_community_publisher_tenant"],"drift":false,"mismatches":[]}'

# Mine-index row_count is the exact publication count. Both I0 and I1 may be populated; only the exact
# foundation/index relationship changes. The selected contract owns the superseding I1 verdict.
MINE_INDEX_INTRO_I0_POPULATED='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"recovery_state":"I0","table_exists":true,"schema_ok":false,"foundation_schema_ok":true,"row_count":3,"row_count_is_publication_row_count":true,"index_exists":false,"index_ok":false,"column_exists":false,"column_ok":false,"partial_create_ok":false,"present_objects":[],"drift":false,"mismatches":["Mine publisher index absent"]}'
MINE_INDEX_INTRO_I1_POPULATED='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"recovery_state":"I1","table_exists":true,"schema_ok":true,"foundation_schema_ok":true,"row_count":3,"row_count_is_publication_row_count":true,"index_exists":true,"index_ok":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_objects":["index:idx_scriptcommunitypub_publisher_id"],"drift":false,"mismatches":[]}'
MINE_INDEX_INTRO_I1_INCONSISTENT='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"recovery_state":"I1","table_exists":true,"schema_ok":true,"foundation_schema_ok":true,"row_count":3,"row_count_is_publication_row_count":true,"index_exists":true,"index_ok":false,"column_exists":true,"column_ok":false,"partial_create_ok":false,"present_objects":["index:idx_scriptcommunitypub_publisher_id"],"drift":false,"mismatches":[]}'
MINE_INDEX_INTRO_DRIFT='{"action":"introspect","prerequisites_ok":false,"prerequisite_mismatches":["Mine publisher index definition mismatch"],"recovery_state":"DRIFT","table_exists":true,"schema_ok":false,"foundation_schema_ok":true,"row_count":3,"row_count_is_publication_row_count":true,"index_exists":true,"index_ok":false,"column_exists":true,"column_ok":false,"partial_create_ok":false,"present_objects":["index:idx_scriptcommunitypub_publisher_id"],"drift":true,"mismatches":["Mine publisher index definition mismatch"]}'
MINE_INDEX_APPLY_OK='{"action":"apply","ok":true,"resumed_from":"I0","recovery_state":"I1","table_exists":true,"schema_ok":true,"foundation_schema_ok":true,"row_count":3,"row_count_is_publication_row_count":true,"index_exists":true,"index_ok":true,"column_exists":true,"column_ok":true,"partial_create_ok":false,"present_objects":["index:idx_scriptcommunitypub_publisher_id"],"drift":false,"mismatches":[]}'

# Managed-customer recovery spans two MySQL auto-commits. row_count deliberately means adopted clients
# plus durable outbox rows; clients_row_count separately proves that the legacy client directory is never
# rewritten by the migration itself.
MANAGED_CUSTOMER_INTRO_S0='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"clients_row_count":7,"recovery_state":"S0","table_exists":false,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_managed_customer_object_count":true,"adopted_client_count":0,"outbox_row_count":0,"mismatches":[]}'
MANAGED_CUSTOMER_INTRO_S1='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"clients_row_count":7,"recovery_state":"S1","table_exists":false,"column_exists":true,"column_ok":true,"schema_ok":false,"partial_create_ok":true,"drift":false,"row_count":0,"row_count_is_managed_customer_object_count":true,"adopted_client_count":0,"outbox_row_count":0,"mismatches":[]}'
MANAGED_CUSTOMER_INTRO_S2_EMPTY='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"clients_row_count":7,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_managed_customer_object_count":true,"adopted_client_count":0,"outbox_row_count":0,"mismatches":[]}'
MANAGED_CUSTOMER_INTRO_S2_POPULATED='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"clients_row_count":7,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":5,"row_count_is_managed_customer_object_count":true,"adopted_client_count":2,"outbox_row_count":3,"mismatches":[]}'
MANAGED_CUSTOMER_INTRO_DRIFT='{"action":"introspect","prerequisites_ok":true,"prerequisite_mismatches":[],"clients_row_count":7,"recovery_state":"DRIFT","table_exists":true,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":true,"row_count":0,"row_count_is_managed_customer_object_count":true,"adopted_client_count":0,"outbox_row_count":0,"mismatches":["managed_customer_outbox exists before the clients suite identity extension"]}'
MANAGED_CUSTOMER_APPLY_OK='{"action":"apply","ok":true,"resumed_from":"S0","prerequisites_ok":true,"prerequisite_mismatches":[],"clients_row_count":7,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_managed_customer_object_count":true,"adopted_client_count":0,"outbox_row_count":0,"mismatches":[]}'

# Managed-customer identity recovery spans the empty immutable binding S1 and final outbox S2.
MANAGED_CUSTOMER_IDENTITY_INTRO_S0='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S0","table_exists":false,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_managed_customer_identity_object_count":true,"binding_row_count":0,"outbox_row_count":0,"mismatches":[]}'
MANAGED_CUSTOMER_IDENTITY_INTRO_S1='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S1","table_exists":false,"column_exists":true,"column_ok":true,"schema_ok":false,"partial_create_ok":true,"drift":false,"row_count":0,"row_count_is_managed_customer_identity_object_count":true,"binding_row_count":0,"outbox_row_count":0,"mismatches":[]}'
MANAGED_CUSTOMER_IDENTITY_INTRO_S2_POPULATED='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":5,"row_count_is_managed_customer_identity_object_count":true,"binding_row_count":2,"outbox_row_count":3,"mismatches":[]}'
MANAGED_CUSTOMER_IDENTITY_INTRO_DRIFT='{"action":"introspect","prerequisites_ok":true,"recovery_state":"DRIFT","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":false,"partial_create_ok":false,"drift":true,"row_count":0,"row_count_is_managed_customer_identity_object_count":true,"binding_row_count":0,"outbox_row_count":0,"mismatches":["outbox trigger names mismatch"]}'
MANAGED_CUSTOMER_IDENTITY_APPLY_OK='{"action":"apply","ok":true,"resumed_from":"S0","prerequisites_ok":true,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_managed_customer_identity_object_count":true,"binding_row_count":0,"outbox_row_count":0,"mismatches":[]}'

# Westy recovery also spans two MySQL auto-commits. row_count is the exact sum of local provider-health
# rows plus frozen failure-only outbox rows, and only the exact empty health-first S1 is resumable.
WESTY_FAILURE_INTRO_S0='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S0","table_exists":false,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_westy_object_count":true,"health_row_count":0,"outbox_row_count":0,"mismatches":[]}'
WESTY_FAILURE_INTRO_S1='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S1","table_exists":false,"column_exists":true,"column_ok":true,"schema_ok":false,"partial_create_ok":true,"drift":false,"row_count":0,"row_count_is_westy_object_count":true,"health_row_count":0,"outbox_row_count":0,"mismatches":[]}'
WESTY_FAILURE_INTRO_S2_POPULATED='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":5,"row_count_is_westy_object_count":true,"health_row_count":2,"outbox_row_count":3,"mismatches":[]}'
WESTY_FAILURE_INTRO_DRIFT='{"action":"introspect","prerequisites_ok":true,"recovery_state":"DRIFT","table_exists":true,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":true,"row_count":0,"row_count_is_westy_object_count":true,"health_row_count":0,"outbox_row_count":0,"mismatches":["health table absent while outbox exists"]}'
WESTY_FAILURE_APPLY_OK='{"action":"apply","ok":true,"resumed_from":"S0","prerequisites_ok":true,"recovery_state":"S2","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_westy_object_count":true,"health_row_count":0,"outbox_row_count":0,"mismatches":[]}'

# Westy diagnostics spans three MySQL auto-commits (users ALTER, sessions CREATE, probe-ledger
# CREATE). row_count is the exact sum of session plus probe rows, and only the exact empty S1/S2
# ordered prefixes are resumable.
WESTY_DIAG_INTRO_S0='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S0","table_exists":false,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_westy_diag_object_count":true,"sessions_row_count":0,"probes_row_count":0,"mismatches":[]}'
WESTY_DIAG_INTRO_S1='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S1","table_exists":false,"column_exists":true,"column_ok":true,"schema_ok":false,"partial_create_ok":true,"drift":false,"row_count":0,"row_count_is_westy_diag_object_count":true,"sessions_row_count":0,"probes_row_count":0,"mismatches":[]}'
WESTY_DIAG_INTRO_S2='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S2","table_exists":false,"column_exists":true,"column_ok":true,"schema_ok":false,"partial_create_ok":true,"drift":false,"row_count":0,"row_count_is_westy_diag_object_count":true,"sessions_row_count":0,"probes_row_count":0,"mismatches":[]}'
WESTY_DIAG_INTRO_S3_POPULATED='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S3","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":5,"row_count_is_westy_diag_object_count":true,"sessions_row_count":2,"probes_row_count":3,"mismatches":[]}'
WESTY_DIAG_INTRO_DRIFT='{"action":"introspect","prerequisites_ok":true,"recovery_state":"DRIFT","table_exists":true,"column_exists":false,"column_ok":false,"schema_ok":false,"partial_create_ok":false,"drift":true,"row_count":0,"row_count_is_westy_diag_object_count":true,"sessions_row_count":0,"probes_row_count":0,"mismatches":["diagnostics tables exist without users.westy_permission"]}'
WESTY_DIAG_APPLY_OK='{"action":"apply","ok":true,"resumed_from":"S0","prerequisites_ok":true,"recovery_state":"S3","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_westy_diag_object_count":true,"sessions_row_count":0,"probes_row_count":0,"mismatches":[]}'

# Westy diagnostics follow-ups lands in one MySQL auto-commit (the follow-up ledger CREATE). row_count is
# the exact follow-up row count, and the single CREATE is the final state — only pristine S0 is admissible
# without a receipt.
WESTY_DIAG_FOLLOWUPS_INTRO_S0='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S0","table_exists":false,"schema_ok":false,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_westy_diag_followups_object_count":true,"followups_row_count":0,"mismatches":[]}'
WESTY_DIAG_FOLLOWUPS_INTRO_S1_POPULATED='{"action":"introspect","prerequisites_ok":true,"recovery_state":"S1","table_exists":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":3,"row_count_is_westy_diag_followups_object_count":true,"followups_row_count":3,"mismatches":[]}'
WESTY_DIAG_FOLLOWUPS_INTRO_DRIFT='{"action":"introspect","prerequisites_ok":true,"recovery_state":"DRIFT","table_exists":true,"schema_ok":false,"partial_create_ok":false,"drift":true,"row_count":0,"row_count_is_westy_diag_followups_object_count":true,"followups_row_count":0,"mismatches":["followups columns mismatch"]}'
WESTY_DIAG_FOLLOWUPS_APPLY_OK='{"action":"apply","ok":true,"resumed_from":"S0","prerequisites_ok":true,"recovery_state":"S1","table_exists":true,"schema_ok":true,"partial_create_ok":false,"drift":false,"row_count":0,"row_count_is_westy_diag_followups_object_count":true,"followups_row_count":0,"mismatches":[]}'

STUB_INTROSPECT="$WORK/introspect.json"; printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
STUB_APPLY="$WORK/apply.json";           printf '%s' "$APPLY_OK"    > "$STUB_APPLY"
STUB_SELF_HEALING_PREREQ="$WORK/introspect-self-healing-prerequisite.json"
STUB_CATALOG_PREREQ="$WORK/introspect-catalog-prerequisite.json"
STUB_COMMUNITY_PREREQ="$WORK/introspect-community-prerequisite.json"
printf '%s' "$SELF_HEALING_V2_INTRO_EXACT_EMPTY" > "$STUB_SELF_HEALING_PREREQ"
printf '%s' "$CATALOG_PROVENANCE_INTRO_EXACT_EMPTY" > "$STUB_CATALOG_PREREQ"
printf '%s' "$COMMUNITY_INTRO_S3_POPULATED" > "$STUB_COMMUNITY_PREREQ"

# ── MP_PHP stub: pass -r snippets and the DB-free subcommands (validate-manifest / backup-defaults) to REAL
#    php; serve introspect/apply from the canned files. ───────────────────────────────────────────────────
PHP_STUB="$WORK/php_stub.sh"
cat > "$PHP_STUB" <<STUB
#!/usr/bin/env bash
if [[ "\${1:-}" == "-r" ]]; then exec php "\$@"; fi
case "\${2:-}" in
  introspect)
    base="\$(basename -- "\${1:-}")"
    if [[ "\$base" == "apply_self_healing_v2_migration.php" \
          && "\${MP_STUB_SELECTED_ID:-}" != "self_healing_v2" ]]; then
      cat "$STUB_SELF_HEALING_PREREQ"
    elif [[ "\$base" == "apply_script_catalog_provenance_migration.php" \
            && "\${MP_STUB_SELECTED_ID:-}" != "script_catalog_provenance" ]]; then
      cat "$STUB_CATALOG_PREREQ"
    elif [[ "\$base" == "apply_script_community_foundation_migration.php" \
            && "\${MP_STUB_SELECTED_ID:-}" != "script_community_foundation" ]]; then
      cat "$STUB_COMMUNITY_PREREQ"
    else
      cat "$STUB_INTROSPECT"
    fi
    ;;
  apply)      cat "$STUB_APPLY" ;;
  validate-manifest|backup-defaults) exec php "\$@" ;;
  *) echo "php-stub: unexpected subcommand \${2:-}" >&2; exit 1 ;;
esac
STUB
chmod +x "$PHP_STUB"

# ── mysqldump stub: writes a non-empty fake dump (default) unless MP_STUB_DUMP_FAIL=1. ───────────────────
DUMP_STUB="$WORK/mysqldump_stub.sh"
cat > "$DUMP_STUB" <<'STUB'
#!/usr/bin/env bash
# args include --defaults-extra-file=<file> ... --databases <name>; we only simulate a dump on stdout.
if [[ "${MP_STUB_DUMP_FAIL:-0}" == "1" ]]; then echo "mysqldump: simulated failure" >&2; exit 2; fi
if [[ -n "${MP_STUB_BACKUP_COLLISION_PATH:-}" ]]; then
  case "${MP_STUB_BACKUP_COLLISION_KIND:-directory}" in
    directory) mkdir -- "$MP_STUB_BACKUP_COLLISION_PATH" ;;
    symlink) ln -s -- "${MP_STUB_BACKUP_COLLISION_TARGET:?}" "$MP_STUB_BACKUP_COLLISION_PATH" ;;
    *) echo "unknown backup collision kind" >&2; exit 2 ;;
  esac
fi
if [[ -n "${MP_STUB_INTENT_COLLISION_PATH:-}" ]]; then
  mkdir -- "$MP_STUB_INTENT_COLLISION_PATH"
fi
echo "-- fake logical backup (hermetic stub)"
echo "CREATE DATABASE IF NOT EXISTS acct_rmm;"
STUB
chmod +x "$DUMP_STUB"

# Fixed UTC clock used only by same-second evidence-collision scenarios. The protected runner still does
# all timestamp allocation itself; this stub merely makes its preferred second deterministic.
FIXED_TIME_BIN="$WORK/fixed-time-bin"; mkdir -p "$FIXED_TIME_BIN"
cat > "$FIXED_TIME_BIN/date" <<'STUB'
#!/usr/bin/env bash
if [[ "${1:-}" == "-u" && "${2:-}" == "+%Y%m%dT%H%M%SZ" && -n "${MP_STUB_FIXED_TIME:-}" ]]; then
  printf '%s\n' "$MP_STUB_FIXED_TIME"
  exit 0
fi
echo "fixed-date stub received an unexpected invocation" >&2
exit 2
STUB
chmod +x "$FIXED_TIME_BIN/date"

run_migrate() { # <mode>  -> captures combined output in $OUT, status in $RC
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVE" 2>&1)"; RC=$?
}
run_migrate8() { # <mode> — same, for the 4A.8 package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVE8" 2>&1)"; RC=$?
}
run_migrate61c() { # <mode> — same, for the 6.1c package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVE61C" 2>&1)"; RC=$?
}
run_migrate_prov() { # <mode> — same, for the tenant-provisioning receipt table
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEPROV" 2>&1)"; RC=$?
}
run_migrate_snmp_alerts() { # <mode> — same, for the three-table SNMP network-alert package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVESNMPALERTS" 2>&1)"; RC=$?
}
run_migrate_snmp_interfaces() { # <mode> — same, for the two-table SNMP interface package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVESNMPINTERFACES" 2>&1)"; RC=$?
}

run_migrate_snmp_lldp() { # <mode> — same, for the two-table SNMP LLDP package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVESNMPLLDP" 2>&1)"; RC=$?
}

run_migrate_snmp_interface_history() { # <mode> — same, for the two-table SNMP interface-history package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVESNMPIFH" 2>&1)"; RC=$?
}

run_migrate_snmp_network_rules() { # <mode> — same, for the four-table SNMP network-rule package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVESNMPNRULES" 2>&1)"; RC=$?
}

run_migrate_self_healing_v2() { # <mode> — same, for the two-table Self-Healing v2 package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=self_healing_v2 \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVESELFHEALINGV2" 2>&1)"; RC=$?
}

run_migrate_script_catalog_provenance() { # <mode> — same, for the additive scripts provenance package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=script_catalog_provenance \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVECATALOGPROVENANCE" 2>&1)"; RC=$?
}

run_migrate_script_catalog_provenance_fixed_time() { # <mode> <YYYYmmddTHHMMSSZ>
  OUT="$(PATH="$FIXED_TIME_BIN:$PATH" MP_STUB_FIXED_TIME="$2" \
        MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=script_catalog_provenance \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVECATALOGPROVENANCE" 2>&1)"; RC=$?
}

run_migrate_script_community_foundation() { # <mode> — hybrid CREATE/CREATE/ALTER community package
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=script_community_foundation \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVECOMMUNITY" 2>&1)"; RC=$?
}

run_migrate_script_community_mine_index() { # <mode> — populated row-preserving Mine index ALTER
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=script_community_mine_index \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEMINEINDEX" 2>&1)"; RC=$?
}

run_migrate_managed_customer_outbox() { # <mode> — clients identity ALTER plus durable outbox CREATE
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=managed_customer_outbox \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEMANAGEDCUSTOMER" 2>&1)"; RC=$?
}

run_migrate_managed_customer_identity_outbox() { # <mode> — immutable binding plus dormant ID v2 outbox
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=managed_customer_identity_outbox \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEMANAGEDCUSTOMERIDENTITY" 2>&1)"; RC=$?
}

run_migrate_westy_failure_outbox() { # <mode> — local provider health plus dedicated failure-only outbox
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=westy_failure_outbox \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEWESTYFAILURE" 2>&1)"; RC=$?
}

run_migrate_westy_diagnostics() { # <mode> — users permission column plus session/probe ledger
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=westy_diagnostics \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEWESTYDIAG" 2>&1)"; RC=$?
}

run_migrate_westy_diag_followups() { # <mode> — session-owned append-only follow-up ledger
  OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
        MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=westy_diag_followups \
        bash "$DEPLOY/remote_migrate.sh" "$1" "$ARCHIVEWESTYDIAGFOLLOWUPS" 2>&1)"; RC=$?
}

seed_receipt() { # writes a matching receipt so the idempotent-retry path can find one. Args: <id> <exec_sha>
  local id="${1:-phase4a4_approval_table}" sha="${2:-}"
  [[ -n "$sha" ]] || sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a4_approval_table exec_sha256')"
  cat > "$BK/milepost-migration-receipt-20260716T000000Z-$(cd "$ROOT" && git rev-parse HEAD).json" <<JSON
{ "kind":"milepost-migration-receipt","migrationId":"$id","table":"automation_approval_decisions",
  "checksum":"$sha","targetSha":"$(cd "$ROOT" && git rev-parse HEAD)","appliedAtUtc":"20260716T000000Z",
  "backupFile":"milepost-dbbackup-prev.sql","backupSha256":"deadbeef","verification":"ok" }
JSON
}

seed_provision_intent() {
  local target ts backup sha size exec_sha
  target="$(cd "$ROOT" && git rev-parse HEAD)"
  ts="20260811T060000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified provisioning backup' 'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field tenant_provision_requests exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "tenant_provision_requests",
  "table": "tenant_provision_requests",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

# Strictly bounded fixtures for the network-alert branch's closed evidence verifiers. Both bind the exact
# migration id/table/checksum/throwaway target and a regular non-empty backup verified byte-for-byte.
seed_snmp_network_alerts_intent() {
  local target ts backup sha size exec_sha
  target="$SNMP_ALERTS_TARGET"
  ts="20260814T060000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified SNMP network-alert backup' 'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_network_alerts exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "phase7_3_snmp_network_alerts",
  "table": "network_alert_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_snmp_network_alerts_receipt() {
  local target ts backup sha exec_sha
  target="$SNMP_ALERTS_TARGET"
  ts="20260814T070000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified SNMP network-alert receipt backup' 'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_network_alerts exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "phase7_3_snmp_network_alerts",
  "table": "network_alert_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_snmp_interfaces_intent() {
  local target ts backup sha size exec_sha
  target="$SNMP_INTERFACES_TARGET"
  ts="20260814T080000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified SNMP interfaces backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_interfaces exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "phase7_3_snmp_interfaces",
  "table": "network_interface_runs",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_snmp_interfaces_receipt() {
  local target ts backup sha exec_sha
  target="$SNMP_INTERFACES_TARGET"
  ts="20260814T090000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified SNMP interfaces receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_interfaces exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "phase7_3_snmp_interfaces",
  "table": "network_interface_runs",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_snmp_lldp_intent() {
  local target ts backup sha size exec_sha
  target="$SNMP_LLDP_TARGET"
  ts="20260814T080000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified SNMP LLDP backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_lldp_topology exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "phase7_3_snmp_lldp_topology",
  "table": "network_lldp_runs",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_snmp_lldp_receipt() {
  local target ts backup sha exec_sha
  target="$SNMP_LLDP_TARGET"
  ts="20260814T090000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified SNMP LLDP receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_lldp_topology exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "phase7_3_snmp_lldp_topology",
  "table": "network_lldp_runs",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_snmp_interface_history_intent() {
  local target ts backup sha size exec_sha
  target="$SNMP_IFH_TARGET"
  ts="20260816T080000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified SNMP interface-history backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$SNMP_IFH_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_interface_history exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "phase7_3_snmp_interface_history",
  "table": "network_interface_metric_samples",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_snmp_interface_history_receipt() {
  local target ts backup sha exec_sha
  target="$SNMP_IFH_TARGET"
  ts="20260816T090000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified SNMP interface-history receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$SNMP_IFH_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_interface_history exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "phase7_3_snmp_interface_history",
  "table": "network_interface_metric_samples",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_snmp_network_rules_intent() {
  local target ts backup sha size exec_sha
  target="$SNMP_NRULES_TARGET"; ts="20260816T100000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified SNMP network-rule backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$SNMP_NRULES_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_network_rules exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "phase7_3_snmp_network_rules",
  "table": "network_rule_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_snmp_network_rules_receipt() {
  local target ts backup sha exec_sha
  target="$SNMP_NRULES_TARGET"; ts="20260816T110000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified SNMP network-rule receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$SNMP_NRULES_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase7_3_snmp_network_rules exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "phase7_3_snmp_network_rules",
  "table": "network_rule_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_self_healing_v2_intent() {
  local target ts backup sha size exec_sha
  target="${1:-$SELF_HEALING_V2_TARGET}"; ts="${2:-20260821T100000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified Self-Healing v2 backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field self_healing_v2 exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "self_healing_v2",
  "table": "automation_v2_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_self_healing_v2_receipt() {
  local target ts backup sha exec_sha
  target="${1:-${SELF_HEALING_V2_TARGET:-$(cd "$ROOT" && git rev-parse HEAD)}}"
  ts="${2:-20260821T110000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified Self-Healing v2 receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field self_healing_v2 exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "self_healing_v2",
  "table": "automation_v2_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_self_healing_v2_intent_for_existing_backup() { # <target> <timestamp>
  local target="${1:?target required}" ts="${2:?timestamp required}" backup sha size exec_sha
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  [[ -f "$backup" ]] || { echo "missing seeded predecessor backup" >&2; return 1; }
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field self_healing_v2 exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "self_healing_v2",
  "table": "automation_v2_policies",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_script_catalog_provenance_intent() {
  local target ts backup sha size exec_sha
  target="$CATALOG_PROVENANCE_TARGET"; ts="20260821T120000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified script-catalog provenance backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field script_catalog_provenance exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "script_catalog_provenance",
  "table": "scripts",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_script_catalog_provenance_receipt() {
  local target ts backup sha exec_sha
  target="${CATALOG_PROVENANCE_TARGET:-$(cd "$ROOT" && git rev-parse HEAD)}"; ts="20260821T130000Z"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified script-catalog provenance receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field script_catalog_provenance exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "script_catalog_provenance",
  "table": "scripts",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_script_community_foundation_intent() {
  local target ts backup sha size exec_sha
  target="${1:-$COMMUNITY_TARGET}"; ts="${2:-20260821T140000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified script-community foundation backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$COMMUNITY_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field script_community_foundation exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "script_community_foundation",
  "table": "script_community_publications",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_script_community_foundation_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$COMMUNITY_TARGET}"; ts="${2:-20260821T150000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified script-community foundation receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field script_community_foundation exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "script_community_foundation",
  "table": "script_community_publications",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_script_community_mine_index_intent() {
  local target ts backup sha size exec_sha
  target="${1:-$MINE_INDEX_TARGET}"; ts="${2:-20260821T160000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified script-community Mine-index backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$MINE_INDEX_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field script_community_mine_index exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "script_community_mine_index",
  "table": "script_community_publications",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_script_community_mine_index_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$MINE_INDEX_TARGET}"; ts="${2:-20260821T170000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified script-community Mine-index receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$MINE_INDEX_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field script_community_mine_index exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "script_community_mine_index",
  "table": "script_community_publications",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_managed_customer_outbox_intent() {
  local target ts backup sha size exec_sha
  target="${1:-$MANAGED_CUSTOMER_TARGET}"; ts="${2:-20260826T180000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- pre-DDL verified managed-customer outbox backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  size="$(wc -c < "$backup" | tr -d ' ')"
  exec_sha="$(cd "$MANAGED_CUSTOMER_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field managed_customer_outbox exec_sha256')"
  cat > "$BK/milepost-migration-intent-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-intent",
  "schemaVersion": "1.0.0",
  "migrationId": "managed_customer_outbox",
  "table": "managed_customer_outbox",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "preparedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "backupSizeBytes": $size,
  "verification": "backup_verified"
}
JSON
}

seed_managed_customer_outbox_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$MANAGED_CUSTOMER_TARGET}"; ts="${2:-20260826T190000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified managed-customer outbox receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$MANAGED_CUSTOMER_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field managed_customer_outbox exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "managed_customer_outbox",
  "table": "managed_customer_outbox",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_managed_customer_identity_outbox_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$MANAGED_CUSTOMER_IDENTITY_TARGET}"; ts="${2:-20260829T200000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified managed customer identity outbox receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$MANAGED_CUSTOMER_IDENTITY_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field managed_customer_identity_outbox exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "managed_customer_identity_outbox",
  "table": "managed_customer_identity_outbox",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_westy_failure_outbox_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$WESTY_FAILURE_TARGET}"; ts="${2:-20260827T200000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified Westy failure outbox receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$WESTY_FAILURE_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field westy_failure_outbox exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "westy_failure_outbox",
  "table": "westy_failure_outbox",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_westy_diagnostics_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$WESTY_DIAG_TARGET}"; ts="${2:-20260902T200000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified Westy diagnostics receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$WESTY_DIAG_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field westy_diagnostics exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "westy_diagnostics",
  "table": "westy_diag_probes",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_westy_diag_followups_receipt() {
  local target ts backup sha exec_sha
  target="${1:-$WESTY_DIAG_FOLLOWUPS_TARGET}"; ts="${2:-20260904T200000Z}"
  backup="$BK/milepost-dbbackup-$ts-$target.sql"
  printf '%s\n' '-- verified Westy diagnostics follow-ups receipt backup' \
    'CREATE DATABASE IF NOT EXISTS acct_rmm;' > "$backup"
  sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$backup")"
  exec_sha="$(cd "$WESTY_DIAG_FOLLOWUPS_PACKAGING_ROOT" && bash -c \
    'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field westy_diag_followups exec_sha256')"
  cat > "$BK/milepost-migration-receipt-$ts-$target.json" <<JSON
{
  "kind": "milepost-migration-receipt",
  "migrationId": "westy_diag_followups",
  "table": "westy_diag_followups",
  "checksum": "$exec_sha",
  "targetSha": "$target",
  "appliedAtUtc": "$ts",
  "backupFile": "$(basename "$backup")",
  "backupSha256": "$sha",
  "verification": "ok"
}
JSON
}

seed_script_catalog_provenance_prerequisites() {
  seed_self_healing_v2_receipt
}

seed_script_community_foundation_prerequisites() {
  seed_self_healing_v2_receipt
  seed_script_catalog_provenance_receipt
}

seed_script_community_mine_index_prerequisites() {
  seed_script_community_foundation_receipt "$MINE_INDEX_TARGET" 20260821T150000Z
}

migration_receipt_count() { # <migration-id>
  local wanted="${1:?migration id required}" f count=0
  for f in "$BK"/milepost-migration-receipt-*.json; do
    [[ -f "$f" ]] || continue
    if grep -Eq '"migrationId"[[:space:]]*:[[:space:]]*"'"$wanted"'"' "$f"; then
      count=$((count + 1))
    fi
  done
  printf '%s\n' "$count"
}

case "$SCEN" in

  snmp_client_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPCLIENT" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP client-secrets audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP client-secrets audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "SNMP client-secrets audit did not state it does not connect"
    grep -qi "network_credential_tests" <<<"$OUT" || fail "SNMP client-secrets audit did not name the target table"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "SNMP client-secrets audit wrote under the backup root"
    finish ;;

  snmp_health_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPHEALTH" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP health-monitoring audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP health-monitoring audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "SNMP health-monitoring audit did not state it does not connect"
    grep -qi "network_poll_runs" <<<"$OUT" || fail "SNMP health-monitoring audit did not name the target table"
    grep -qi "polling.*off" <<<"$OUT" || fail "SNMP health-monitoring audit did not state polling remains off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "SNMP health-monitoring audit wrote under the backup root"
    finish ;;

  snmp_network_alerts_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPALERTS" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP network-alert audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP network-alert audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "SNMP network-alert audit did not state it does not connect"
    grep -qi "network_alert_policies" <<<"$OUT" || fail "SNMP network-alert audit did not name the target table"
    grep -qi "activation switches remain off" <<<"$OUT" || fail "SNMP network-alert audit did not state activation remains off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "SNMP network-alert audit wrote under the backup root"
    finish ;;

  snmp_network_alerts_apply_success)
    printf '%s' "$SNMP_ALERTS_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_ALERTS_APPLY_OK" > "$STUB_APPLY"
    run_migrate_snmp_alerts apply
    (( RC == 0 )) || fail "SNMP network-alert fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "SNMP network-alert fresh apply did not report success: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert fresh apply did not write exactly one bounded intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert fresh apply did not write exactly one bounded receipt"
    grep -q '"migrationId": "phase7_3_snmp_network_alerts"' "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP network-alert fresh intent names the wrong migration"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP network-alert fresh intent does not bind a verified backup"
    grep -q '"verification": "ok"' "$BK"/milepost-migration-receipt-*.json \
      || fail "SNMP network-alert fresh receipt is not verified"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "SNMP network-alert fresh apply left the backup credentials file behind"
    finish ;;

  snmp_network_alerts_prefix_resume)
    printf '%s' "$SNMP_ALERTS_INTRO_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_ALERTS_APPLY_OK" > "$STUB_APPLY"
    seed_snmp_network_alerts_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_alerts apply
    (( RC == 0 )) || fail "SNMP network-alert exact-prefix resume exited $RC: $OUT"
    grep -q "exact empty prefix" <<<"$OUT" || fail "SNMP network-alert exact-prefix resume was not reported: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "SNMP network-alert exact-prefix resume did not finish: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP network-alert prefix resume created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert prefix resume replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert prefix resume did not write exactly one receipt"
    finish ;;

  snmp_network_alerts_receipt_gap_recovery)
    printf '%s' "$SNMP_ALERTS_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_network_alerts_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_alerts apply
    (( RC == 0 )) || fail "SNMP network-alert receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" || fail "SNMP network-alert receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP network-alert receipt-gap recovery created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert receipt-gap recovery replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert receipt-gap recovery did not write exactly one receipt"
    finish ;;

  snmp_network_alerts_already_applied_retry)
    printf '%s' "$SNMP_ALERTS_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_network_alerts_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_alerts apply
    (( RC == 0 )) || fail "SNMP network-alert idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" || fail "SNMP network-alert idempotent retry was not reported: $OUT"
    grep -q "2 non-empty tables preserved" <<<"$OUT" \
      || fail "SNMP network-alert idempotent retry did not preserve the non-empty-table count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP network-alert idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "SNMP network-alert idempotent retry created a new intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert idempotent retry replaced or duplicated its matching receipt"
    finish ;;

  snmp_network_alerts_drift_refuses)
    printf '%s' "$SNMP_ALERTS_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_network_alerts_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_alerts apply
    (( RC != 0 )) || fail "SNMP network-alert drift should refuse even with a valid recovery intent"
    grep -q "does not match the pinned resumable empty prefix" <<<"$OUT" \
      || fail "SNMP network-alert drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP network-alert drift refusal created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP network-alert drift refusal changed the original intent"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "SNMP network-alert drift refusal wrote a receipt"
    finish ;;

  snmp_interfaces_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPINTERFACES" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP interfaces audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP interfaces audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" \
      || fail "SNMP interfaces audit did not state it does not connect"
    grep -qi "network_interface_runs" <<<"$OUT" \
      || fail "SNMP interfaces audit did not name the anchor table"
    grep -qi "every activation gate remains off" <<<"$OUT" \
      || fail "SNMP interfaces audit did not state activation remains off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "SNMP interfaces audit wrote under the backup root"
    finish ;;

  snmp_interfaces_apply_success)
    printf '%s' "$SNMP_INTERFACES_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_INTERFACES_APPLY_OK" > "$STUB_APPLY"
    run_migrate_snmp_interfaces apply
    (( RC == 0 )) || fail "SNMP interfaces fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "SNMP interfaces fresh apply did not report success: $OUT"
    grep -qi "no target or schedule created" <<<"$OUT" \
      || fail "SNMP interfaces fresh apply did not preserve the inert boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces fresh apply did not write exactly one bounded intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces fresh apply did not write exactly one bounded receipt"
    grep -q '"migrationId": "phase7_3_snmp_interfaces"' \
      "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP interfaces fresh intent names the wrong migration"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP interfaces fresh intent does not bind a verified backup"
    grep -q '"verification": "ok"' "$BK"/milepost-migration-receipt-*.json \
      || fail "SNMP interfaces fresh receipt is not verified"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "SNMP interfaces fresh apply left the backup credentials file behind"
    finish ;;

  snmp_interfaces_prefix_resume)
    printf '%s' "$SNMP_INTERFACES_INTRO_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_INTERFACES_APPLY_OK" > "$STUB_APPLY"
    seed_snmp_interfaces_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interfaces apply
    (( RC == 0 )) || fail "SNMP interfaces exact-prefix resume exited $RC: $OUT"
    grep -q "exact empty prefix" <<<"$OUT" \
      || fail "SNMP interfaces exact-prefix resume was not reported: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "SNMP interfaces exact-prefix resume did not finish: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interfaces prefix resume created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces prefix resume replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces prefix resume did not write exactly one receipt"
    finish ;;

  snmp_interfaces_receipt_gap_recovery)
    printf '%s' "$SNMP_INTERFACES_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_interfaces_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interfaces apply
    (( RC == 0 )) || fail "SNMP interfaces receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "SNMP interfaces receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interfaces receipt-gap recovery created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces receipt-gap recovery replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces receipt-gap recovery did not write exactly one receipt"
    finish ;;

  snmp_interfaces_already_applied_retry)
    printf '%s' "$SNMP_INTERFACES_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_interfaces_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interfaces apply
    (( RC == 0 )) || fail "SNMP interfaces idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "SNMP interfaces idempotent retry was not reported: $OUT"
    grep -q "2 non-empty tables preserved" <<<"$OUT" \
      || fail "SNMP interfaces idempotent retry did not preserve the non-empty-table count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interfaces idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "SNMP interfaces idempotent retry created a new intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces idempotent retry replaced or duplicated its matching receipt"
    finish ;;

  snmp_interfaces_drift_refuses)
    printf '%s' "$SNMP_INTERFACES_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_interfaces_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interfaces apply
    (( RC != 0 )) || fail "SNMP interfaces drift should refuse even with a valid recovery intent"
    grep -q "does not match the pinned resumable empty prefix" <<<"$OUT" \
      || fail "SNMP interfaces drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interfaces drift refusal created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interfaces drift refusal changed the original intent"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "SNMP interfaces drift refusal wrote a receipt"
    finish ;;

  snmp_lldp_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPLLDP" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP LLDP audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP LLDP audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" \
      || fail "SNMP LLDP audit did not state it does not connect"
    grep -qi "network_lldp_runs" <<<"$OUT" \
      || fail "SNMP LLDP audit did not name the anchor table"
    grep -qi "every activation gate remains off" <<<"$OUT" \
      || fail "SNMP LLDP audit did not state activation remains off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "SNMP LLDP audit wrote under the backup root"
    finish ;;

  snmp_lldp_apply_success)
    printf '%s' "$SNMP_LLDP_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_LLDP_APPLY_OK" > "$STUB_APPLY"
    run_migrate_snmp_lldp apply
    (( RC == 0 )) || fail "SNMP LLDP fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "SNMP LLDP fresh apply did not report success: $OUT"
    grep -qi "no target or schedule created" <<<"$OUT" \
      || fail "SNMP LLDP fresh apply did not preserve the inert boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP fresh apply did not write exactly one bounded intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP fresh apply did not write exactly one bounded receipt"
    grep -q '"migrationId": "phase7_3_snmp_lldp_topology"' \
      "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP LLDP fresh intent names the wrong migration"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP LLDP fresh intent does not bind a verified backup"
    grep -q '"verification": "ok"' "$BK"/milepost-migration-receipt-*.json \
      || fail "SNMP LLDP fresh receipt is not verified"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "SNMP LLDP fresh apply left the backup credentials file behind"
    finish ;;

  snmp_lldp_prefix_resume)
    printf '%s' "$SNMP_LLDP_INTRO_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_LLDP_APPLY_OK" > "$STUB_APPLY"
    seed_snmp_lldp_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_lldp apply
    (( RC == 0 )) || fail "SNMP LLDP exact-prefix resume exited $RC: $OUT"
    grep -q "exact empty prefix" <<<"$OUT" \
      || fail "SNMP LLDP exact-prefix resume was not reported: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "SNMP LLDP exact-prefix resume did not finish: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP LLDP prefix resume created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP prefix resume replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP prefix resume did not write exactly one receipt"
    finish ;;

  snmp_lldp_receipt_gap_recovery)
    printf '%s' "$SNMP_LLDP_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_lldp_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_lldp apply
    (( RC == 0 )) || fail "SNMP LLDP receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "SNMP LLDP receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP LLDP receipt-gap recovery created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP receipt-gap recovery replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP receipt-gap recovery did not write exactly one receipt"
    finish ;;

  snmp_lldp_already_applied_retry)
    printf '%s' "$SNMP_LLDP_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_lldp_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_lldp apply
    (( RC == 0 )) || fail "SNMP LLDP idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "SNMP LLDP idempotent retry was not reported: $OUT"
    grep -q "2 non-empty tables preserved" <<<"$OUT" \
      || fail "SNMP LLDP idempotent retry did not preserve the non-empty-table count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP LLDP idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "SNMP LLDP idempotent retry created a new intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP idempotent retry replaced or duplicated its matching receipt"
    finish ;;

  snmp_lldp_drift_refuses)
    printf '%s' "$SNMP_LLDP_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_lldp_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_lldp apply
    (( RC != 0 )) || fail "SNMP LLDP drift should refuse even with a valid recovery intent"
    grep -q "does not match the pinned resumable empty prefix" <<<"$OUT" \
      || fail "SNMP LLDP drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP LLDP drift refusal created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP LLDP drift refusal changed the original intent"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "SNMP LLDP drift refusal wrote a receipt"
    finish ;;

  snmp_interface_history_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPIFH" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP interface-history audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP interface-history audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" \
      || fail "SNMP interface-history audit did not state it does not connect"
    grep -qi "network_interface_metric_samples" <<<"$OUT" \
      || fail "SNMP interface-history audit did not name the anchor table"
    grep -qi "every activation gate remains off" <<<"$OUT" \
      || fail "SNMP interface-history audit did not state activation remains off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "SNMP interface-history audit wrote under the backup root"
    finish ;;

  snmp_interface_history_apply_success)
    printf '%s' "$SNMP_IFH_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_IFH_APPLY_OK" > "$STUB_APPLY"
    run_migrate_snmp_interface_history apply
    (( RC == 0 )) || fail "SNMP interface-history fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "SNMP interface-history fresh apply did not report success: $OUT"
    grep -qi "no target or schedule created" <<<"$OUT" \
      || fail "SNMP interface-history fresh apply did not preserve the inert boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history fresh apply did not write exactly one bounded intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history fresh apply did not write exactly one bounded receipt"
    grep -q '"migrationId": "phase7_3_snmp_interface_history"' \
      "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP interface-history fresh intent names the wrong migration"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "SNMP interface-history fresh intent does not bind a verified backup"
    grep -q '"verification": "ok"' "$BK"/milepost-migration-receipt-*.json \
      || fail "SNMP interface-history fresh receipt is not verified"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "SNMP interface-history fresh apply left the backup credentials file behind"
    finish ;;

  snmp_interface_history_prefix_resume)
    printf '%s' "$SNMP_IFH_INTRO_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_IFH_APPLY_OK" > "$STUB_APPLY"
    seed_snmp_interface_history_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interface_history apply
    (( RC == 0 )) || fail "SNMP interface-history exact-prefix resume exited $RC: $OUT"
    grep -q "exact empty prefix" <<<"$OUT" \
      || fail "SNMP interface-history exact-prefix resume was not reported: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "SNMP interface-history exact-prefix resume did not finish: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interface-history prefix resume created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history prefix resume replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history prefix resume did not write exactly one receipt"
    finish ;;

  snmp_interface_history_receipt_gap_recovery)
    printf '%s' "$SNMP_IFH_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_interface_history_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interface_history apply
    (( RC == 0 )) || fail "SNMP interface-history receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "SNMP interface-history receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interface-history receipt-gap recovery created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history receipt-gap recovery replaced or duplicated the original intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history receipt-gap recovery did not write exactly one receipt"
    finish ;;

  snmp_interface_history_already_applied_retry)
    printf '%s' "$SNMP_IFH_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_interface_history_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interface_history apply
    (( RC == 0 )) || fail "SNMP interface-history idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "SNMP interface-history idempotent retry was not reported: $OUT"
    grep -q "2 non-empty tables preserved" <<<"$OUT" \
      || fail "SNMP interface-history idempotent retry did not preserve the non-empty-table count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interface-history idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "SNMP interface-history idempotent retry created a new intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history idempotent retry replaced or duplicated its matching receipt"
    finish ;;

  snmp_interface_history_drift_refuses)
    printf '%s' "$SNMP_IFH_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_interface_history_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_interface_history apply
    (( RC != 0 )) || fail "SNMP interface-history drift should refuse even with a valid recovery intent"
    grep -q "does not match the pinned resumable empty prefix" <<<"$OUT" \
      || fail "SNMP interface-history drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "SNMP interface-history drift refusal created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "SNMP interface-history drift refusal changed the original intent"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "SNMP interface-history drift refusal wrote a receipt"
    finish ;;

  snmp_network_rules_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVESNMPNRULES" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "SNMP network-rule audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "SNMP network-rule audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "SNMP network-rule audit did not stay DB-free"
    grep -qi "network_rule_policies" <<<"$OUT" || fail "SNMP network-rule audit did not name the anchor table"
    grep -qi "every activation gate remains off" <<<"$OUT" || fail "SNMP network-rule audit did not preserve default-off"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "SNMP network-rule audit wrote under backup root"
    finish ;;

  snmp_network_rules_apply_success)
    printf '%s' "$SNMP_NRULES_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_NRULES_APPLY_OK" > "$STUB_APPLY"
    run_migrate_snmp_network_rules apply
    (( RC == 0 )) || fail "SNMP network-rule fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "SNMP network-rule fresh apply did not report success: $OUT"
    grep -qi "every activation gate remains off" <<<"$OUT" || fail "SNMP network-rule fresh apply widened activation"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] || fail "SNMP network-rule apply lacks one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] || fail "SNMP network-rule apply lacks one intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] || fail "SNMP network-rule apply lacks one receipt"
    grep -q '"migrationId": "phase7_3_snmp_network_rules"' "$BK"/milepost-migration-intent-*.json || fail "SNMP network-rule intent has wrong id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "SNMP network-rule apply leaked backup options"
    finish ;;

  snmp_network_rules_prefix_resume)
    printf '%s' "$SNMP_NRULES_INTRO_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$SNMP_NRULES_APPLY_OK" > "$STUB_APPLY"
    seed_snmp_network_rules_intent; before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_network_rules apply
    (( RC == 0 )) || fail "SNMP network-rule prefix resume exited $RC: $OUT"
    grep -q "exact empty prefix" <<<"$OUT" || fail "SNMP network-rule prefix resume was not reported: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "SNMP network-rule prefix resume did not finish"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"; [[ "$before" == "$after" ]] || fail "SNMP network-rule prefix created a backup"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] || fail "SNMP network-rule prefix lacks one receipt"
    finish ;;

  snmp_network_rules_receipt_gap_recovery)
    printf '%s' "$SNMP_NRULES_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_network_rules_intent; before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_network_rules apply
    (( RC == 0 )) || fail "SNMP network-rule receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" || fail "SNMP network-rule receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"; [[ "$before" == "$after" ]] || fail "SNMP network-rule recovery created a backup"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] || fail "SNMP network-rule recovery lacks one receipt"
    finish ;;

  snmp_network_rules_already_applied_retry)
    printf '%s' "$SNMP_NRULES_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_network_rules_receipt; before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_network_rules apply
    (( RC == 0 )) || fail "SNMP network-rule retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" || fail "SNMP network-rule retry was not reported: $OUT"
    grep -q "4 non-empty tables preserved" <<<"$OUT" || fail "SNMP network-rule retry lost populated count"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"; [[ "$before" == "$after" ]] || fail "SNMP network-rule retry created a backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] || fail "SNMP network-rule retry created an intent"
    finish ;;

  snmp_network_rules_drift_refuses)
    printf '%s' "$SNMP_NRULES_INTRO_DRIFT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_snmp_network_rules_intent; before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_snmp_network_rules apply
    (( RC != 0 )) || fail "SNMP network-rule drift should refuse"
    grep -q "does not match the pinned resumable empty prefix" <<<"$OUT" || fail "SNMP network-rule drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"; [[ "$before" == "$after" ]] || fail "SNMP network-rule drift created a backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "SNMP network-rule drift wrote a receipt"
    finish ;;

  self_healing_v2_bad_archive_refuses)
    BAD="$WORK/self-healing-v2-bad-archive"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVESELFHEALINGV2" -C "$BAD/pkg"
    printf '%s\n' '-- unapproved extra payload' > "$BAD/pkg/migration/unapproved.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "Self-Healing v2 should refuse an archive with an extra payload"
    grep -Eqi "archive|entry|member|refused" <<<"$OUT" \
      || fail "Self-Healing v2 bad archive refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "Self-Healing v2 bad archive touched the backup root"
    finish ;;

  self_healing_v2_hash_mismatch_refuses)
    BAD="$WORK/self-healing-v2-bad-hash"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVESELFHEALINGV2" -C "$BAD/pkg"
    sed -i '0,/automation_v2_policies/s//automation_v2_policiex/' \
      "$BAD/pkg/migration/2026-08-21_self_healing_v2.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "Self-Healing v2 should refuse a checksum-mismatched payload"
    grep -qi "checksum mismatch" <<<"$OUT" \
      || fail "Self-Healing v2 hash refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "Self-Healing v2 bad hash touched the backup root"
    finish ;;

  self_healing_v2_backup_refuses)
    printf '%s' "$SELF_HEALING_V2_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_APPLY_OK" > "$STUB_APPLY"
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_DUMP_FAIL=1 \
          MP_STUB_SELECTED_ID=self_healing_v2 \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVESELFHEALINGV2" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "Self-Healing v2 should refuse when its backup fails"
    grep -qi "backup failed" <<<"$OUT" || fail "Self-Healing v2 backup refusal was not explicit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "Self-Healing v2 applied after backup failure"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "Self-Healing v2 wrote a receipt after backup failure"
    finish ;;

  self_healing_v2_backup_target_type_collision_refuses)
    fixed_ts=20260821T180000Z
    target="$SELF_HEALING_V2_TARGET"
    printf '%s' "$SELF_HEALING_V2_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_APPLY_OK" > "$STUB_APPLY"

    directory_collision="$BK/milepost-dbbackup-$fixed_ts-$target.sql"
    OUT="$(PATH="$FIXED_TIME_BIN:$PATH" MP_STUB_FIXED_TIME="$fixed_ts" \
          MP_STUB_BACKUP_COLLISION_PATH="$directory_collision" MP_STUB_BACKUP_COLLISION_KIND=directory \
          MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=self_healing_v2 \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVESELFHEALINGV2" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "Self-Healing v2 accepted a directory raced into its reserved backup target"
    grep -qi "without clobbering existing evidence" <<<"$OUT" \
      || fail "backup directory-collision refusal was not explicit: $OUT"
    [[ -d "$directory_collision" && -z "$(find "$directory_collision" -mindepth 1 -print 2>/dev/null)" ]] \
      || fail "backup finalizer followed or wrote inside the raced target directory"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "backup directory collision reached selected DDL"

    symlink_target="$WORK/backup-symlink-target"; mkdir -p "$symlink_target"
    printf '%s\n' 'predecessor directory sentinel' > "$symlink_target/sentinel"
    sentinel_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$symlink_target/sentinel")"
    symlink_collision="$BK/milepost-dbbackup-20260821T180001Z-$target.sql"
    OUT="$(PATH="$FIXED_TIME_BIN:$PATH" MP_STUB_FIXED_TIME="$fixed_ts" \
          MP_STUB_BACKUP_COLLISION_PATH="$symlink_collision" MP_STUB_BACKUP_COLLISION_KIND=symlink \
          MP_STUB_BACKUP_COLLISION_TARGET="$symlink_target" \
          MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=self_healing_v2 \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVESELFHEALINGV2" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "Self-Healing v2 accepted a symlink-to-directory raced into its reserved backup target"
    grep -qi "without clobbering existing evidence" <<<"$OUT" \
      || fail "backup symlink-directory collision refusal was not explicit: $OUT"
    [[ -L "$symlink_collision" || -d "$symlink_collision" ]] \
      || fail "backup finalizer replaced the raced symlink target path"
    [[ "$sentinel_sha" == "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$symlink_target/sentinel")" ]] \
      || fail "backup finalizer changed bytes through the raced symlink-to-directory"
    [[ "$(find "$symlink_target" -mindepth 1 -maxdepth 1 -print | wc -l | tr -d ' ')" == "1" ]] \
      || fail "backup finalizer wrote a new file through the raced symlink-to-directory"
    [[ "$(find -L "$symlink_collision" -mindepth 1 -maxdepth 1 -print | wc -l | tr -d ' ')" == "1" ]] \
      || fail "backup finalizer wrote inside the raced symlink target path"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "backup symlink-directory collision reached selected DDL"

    intent_collision="$BK/milepost-migration-intent-20260821T180002Z-$target.json"
    OUT="$(PATH="$FIXED_TIME_BIN:$PATH" MP_STUB_FIXED_TIME="$fixed_ts" \
          MP_STUB_INTENT_COLLISION_PATH="$intent_collision" \
          MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_SELECTED_ID=self_healing_v2 \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVESELFHEALINGV2" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "Self-Healing v2 accepted a directory raced into its reserved intent target"
    grep -qi "intent without clobbering existing evidence" <<<"$OUT" \
      || fail "intent directory-collision refusal was not explicit: $OUT"
    [[ -d "$intent_collision" && -z "$(find "$intent_collision" -mindepth 1 -print 2>/dev/null)" ]] \
      || fail "intent finalizer followed or wrote inside the raced target directory"
    [[ -s "$BK/milepost-dbbackup-20260821T180002Z-$target.sql" ]] \
      || fail "intent collision did not preserve the already-finalized selected backup"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "intent directory collision reached selected DDL"
    [[ "$(migration_receipt_count self_healing_v2)" == "0" \
       && -z "$(find "$BK" -type f -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "backup target-type collision wrote intent or receipt evidence"
    finish ;;

  self_healing_v2_apply_success)
    printf '%s' "$SELF_HEALING_V2_INTRO_ABSENT" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_APPLY_OK" > "$STUB_APPLY"
    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Self-Healing v2 fresh apply did not report success: $OUT"
    grep -q "no policies, outcomes, approvals, jobs, automations, or activation created" <<<"$OUT" \
      || fail "Self-Healing v2 fresh apply did not preserve the inert rollout boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Self-Healing v2 fresh apply lacks exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Self-Healing v2 fresh apply lacks exactly one intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Self-Healing v2 fresh apply lacks exactly one receipt"
    grep -q '"migrationId": "self_healing_v2"' "$BK"/milepost-migration-intent-*.json \
      || fail "Self-Healing v2 intent has the wrong migration id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "Self-Healing v2 fresh apply leaked backup options"
    finish ;;

  self_healing_v2_prefix_resume)
    printf '%s' "$SELF_HEALING_V2_INTRO_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_APPLY_OK" > "$STUB_APPLY"
    seed_self_healing_v2_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 prefix resume exited $RC: $OUT"
    grep -q "exact empty Self-Healing v2 policies-first prefix" <<<"$OUT" \
      || fail "Self-Healing v2 prefix resume was not reported: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Self-Healing v2 prefix resume did not finish"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 prefix resume created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Self-Healing v2 prefix resume lacks exactly one receipt"
    finish ;;

  self_healing_v2_nonempty_prefix_refuses)
    printf '%s' "$SELF_HEALING_V2_INTRO_PREFIX_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_APPLY_OK" > "$STUB_APPLY"
    seed_self_healing_v2_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC != 0 )) || fail "Self-Healing v2 should refuse a populated pre-receipt prefix"
    grep -qi "does not match the pinned resumable empty policies-first prefix" <<<"$OUT" \
      || fail "Self-Healing v2 populated-prefix refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 populated-prefix refusal created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "Self-Healing v2 populated-prefix refusal wrote a receipt"
    finish ;;

  self_healing_v2_wrong_order_refuses)
    printf '%s' "$SELF_HEALING_V2_INTRO_WRONG_ORDER" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_APPLY_OK" > "$STUB_APPLY"
    seed_self_healing_v2_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC != 0 )) || fail "Self-Healing v2 should refuse outcomes-first state"
    grep -q "does not match the pinned resumable empty policies-first prefix" <<<"$OUT" \
      || fail "Self-Healing v2 wrong-order refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 wrong-order refusal created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] \
      || fail "Self-Healing v2 wrong-order refusal wrote a receipt"
    finish ;;

  self_healing_v2_receipt_gap_recovery)
    printf '%s' "$SELF_HEALING_V2_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_self_healing_v2_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" || fail "Self-Healing v2 receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 receipt-gap recovery created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Self-Healing v2 receipt-gap recovery lacks exactly one receipt"
    finish ;;

  self_healing_v2_historical_intent_recovery)
    printf '%s' "$SELF_HEALING_V2_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    historical_target=3333333333333333333333333333333333333333
    seed_self_healing_v2_intent "$historical_target" 20260820T100000Z
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 rejected a valid historical pre-DDL intent: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "Self-Healing v2 historical receipt-gap recovery was not reported: $OUT"
    [[ -n "$(find "$BK" -name "milepost-migration-receipt-*-$historical_target.json" 2>/dev/null)" ]] \
      || fail "Self-Healing v2 recovery did not preserve the historical intent/backup target identity"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 historical receipt-gap recovery created a new backup"

    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 could not verify its recovered historical receipt: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "Self-Healing v2 second historical retry did not use the recovered receipt: $OUT"
    [[ "$(migration_receipt_count self_healing_v2)" == "1" ]] \
      || fail "Self-Healing v2 historical recovery duplicated its receipt"
    finish ;;

  self_healing_v2_populated_idempotent_retry)
    printf '%s' "$SELF_HEALING_V2_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_self_healing_v2_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 populated idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "Self-Healing v2 populated idempotent retry was not reported: $OUT"
    grep -q "2 non-empty tables preserved" <<<"$OUT" \
      || fail "Self-Healing v2 populated idempotent retry lost its bounded count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 populated idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "Self-Healing v2 populated idempotent retry created an intent"
    [[ "$(find "$BK" -name 'milepost-migration-receipt-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Self-Healing v2 populated idempotent retry replaced or duplicated its receipt"
    finish ;;

  self_healing_v2_historical_target_retry)
    printf '%s' "$SELF_HEALING_V2_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_self_healing_v2_receipt 2222222222222222222222222222222222222222 20260820T120000Z
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC == 0 )) || fail "Self-Healing v2 rejected its valid historical-target receipt: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "Self-Healing v2 historical-target retry was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 historical-target retry created a new backup"
    finish ;;

  self_healing_v2_tampered_receipt_backup_refuses)
    printf '%s' "$SELF_HEALING_V2_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_self_healing_v2_receipt
    printf '%s\n' 'tampered after current receipt' >> "$BK"/milepost-dbbackup-20260821T110000Z-*.sql
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_self_healing_v2 apply
    (( RC != 0 )) || fail "Self-Healing v2 accepted a receipt whose referenced backup changed"
    grep -Eqi "receipt|verified.*backup|manual review" <<<"$OUT" \
      || fail "Self-Healing v2 tampered-receipt-backup refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Self-Healing v2 tampered-receipt-backup refusal created a new backup"
    finish ;;

  script_catalog_provenance_bad_archive_refuses)
    BAD="$WORK/script-catalog-provenance-bad-archive"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVECATALOGPROVENANCE" -C "$BAD/pkg"
    printf '%s\n' '-- unapproved extra payload' > "$BAD/pkg/migration/unapproved.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-catalog provenance should refuse an archive with an extra payload"
    grep -Eqi "archive|entry|member|refused" <<<"$OUT" \
      || fail "script-catalog provenance bad archive refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "script-catalog provenance bad archive touched the backup root"
    finish ;;

  script_catalog_provenance_hash_mismatch_refuses)
    BAD="$WORK/script-catalog-provenance-bad-hash"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVECATALOGPROVENANCE" -C "$BAD/pkg"
    sed -i '0,/catalog_imported_at/s//catalog_imported_ax/' \
      "$BAD/pkg/migration/2026-08-21_script_catalog_provenance.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-catalog provenance should refuse a checksum-mismatched payload"
    grep -qi "checksum mismatch" <<<"$OUT" \
      || fail "script-catalog provenance hash refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "script-catalog provenance bad hash touched the backup root"
    finish ;;

  script_catalog_provenance_missing_self_healing_refuses)
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    run_migrate_script_catalog_provenance apply
    (( RC != 0 )) || fail "script-catalog provenance should require a receipted Self-Healing v2 predecessor"
    grep -Eqi "Self-Healing v2.*prerequisite.*receipt|prerequisite lacks" <<<"$OUT" \
      || fail "script-catalog provenance missing-predecessor refusal was not explicit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "script-catalog provenance applied without Self-Healing v2"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "script-catalog provenance missing-predecessor refusal created a selected backup"
    finish ;;

  script_catalog_provenance_drifted_self_healing_refuses)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$SELF_HEALING_V2_INTRO_WRONG_ORDER" > "$STUB_SELF_HEALING_PREREQ"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC != 0 )) || fail "script-catalog provenance should refuse a drifted Self-Healing v2 predecessor"
    grep -Eqi "Self-Healing v2.*live schema.*drift" <<<"$OUT" \
      || fail "script-catalog provenance predecessor-drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-catalog provenance predecessor-drift refusal created a selected backup"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "0" ]] \
      || fail "script-catalog provenance predecessor-drift refusal wrote its receipt"
    finish ;;

  script_catalog_provenance_historical_self_healing_receipt_accepts)
    seed_self_healing_v2_receipt 1111111111111111111111111111111111111111 20260820T110000Z
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    run_migrate_script_catalog_provenance apply
    (( RC == 0 )) || fail "script-catalog provenance rejected a valid historical-target Self-Healing v2 receipt: $OUT"
    grep -q "verified migration prerequisite: Self-Healing v2" <<<"$OUT" \
      || fail "script-catalog provenance did not verify the historical predecessor receipt: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "script-catalog provenance did not apply after its historical predecessor verified: $OUT"
    finish ;;

  script_catalog_provenance_same_second_evidence_survives)
    fixed_ts=20260821T170000Z
    target="$CATALOG_PROVENANCE_TARGET"
    seed_self_healing_v2_receipt "$target" "$fixed_ts"
    seed_self_healing_v2_intent_for_existing_backup "$target" "$fixed_ts"
    predecessor_backup="$BK/milepost-dbbackup-$fixed_ts-$target.sql"
    predecessor_receipt="$BK/milepost-migration-receipt-$fixed_ts-$target.json"
    predecessor_intent="$BK/milepost-migration-intent-$fixed_ts-$target.json"
    predecessor_backup_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$predecessor_backup")"
    predecessor_receipt_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$predecessor_receipt")"
    predecessor_intent_sha="$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$predecessor_intent")"
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"

    run_migrate_script_catalog_provenance_fixed_time apply "$fixed_ts"
    (( RC == 0 )) || fail "same-second catalog apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" \
      || fail "same-second catalog apply did not report success: $OUT"
    [[ "$predecessor_backup_sha" == "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$predecessor_backup")" ]] \
      || fail "same-second catalog apply changed the predecessor backup bytes"
    [[ "$predecessor_receipt_sha" == "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$predecessor_receipt")" ]] \
      || fail "same-second catalog apply changed the predecessor receipt bytes"
    [[ "$predecessor_intent_sha" == "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; mp_sha256 "$1"' _ "$predecessor_intent")" ]] \
      || fail "same-second catalog apply changed the predecessor intent bytes"
    [[ -f "$BK/milepost-dbbackup-20260821T170001Z-$target.sql" \
       && -f "$BK/milepost-migration-intent-20260821T170001Z-$target.json" \
       && -f "$BK/milepost-migration-receipt-20260821T170001Z-$target.json" ]] \
      || fail "same-second catalog apply did not allocate the next closed timestamp identity"
    [[ "$(migration_receipt_count self_healing_v2)" == "1" \
       && "$(migration_receipt_count script_catalog_provenance)" == "1" ]] \
      || fail "same-second catalog apply lost or duplicated predecessor/selected receipts"
    [[ -z "$(find "$BK" \( -name '.mp-migration-evidence-*' -o -name '.mp-*.tmp.*' \) -print 2>/dev/null)" ]] \
      || fail "same-second catalog apply left a temporary evidence reservation or file"
    finish ;;

  script_catalog_provenance_tampered_self_healing_backup_refuses)
    seed_script_catalog_provenance_prerequisites
    printf '%s\n' 'tampered after predecessor receipt' >> "$BK"/milepost-dbbackup-20260821T110000Z-*.sql
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC != 0 )) || fail "script-catalog provenance should refuse a predecessor receipt whose backup changed"
    grep -Eqi "Self-Healing v2.*prerequisite.*receipt|prerequisite lacks" <<<"$OUT" \
      || fail "script-catalog provenance tampered-predecessor refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-catalog provenance tampered-predecessor refusal created a selected backup"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "0" ]] \
      || fail "script-catalog provenance tampered-predecessor refusal wrote its receipt"
    finish ;;

  script_catalog_provenance_backup_refuses)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_DUMP_FAIL=1 \
          MP_STUB_SELECTED_ID=script_catalog_provenance \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVECATALOGPROVENANCE" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-catalog provenance should refuse when its backup fails"
    grep -qi "backup failed" <<<"$OUT" || fail "script-catalog provenance backup refusal was not explicit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "script-catalog provenance applied after backup failure"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "0" ]] \
      || fail "script-catalog provenance wrote its receipt after backup failure"
    finish ;;

  script_catalog_provenance_apply_success)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PREREQ" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    run_migrate_script_catalog_provenance apply
    (( RC == 0 )) || fail "script-catalog provenance fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "script-catalog provenance fresh apply did not report success: $OUT"
    grep -qi "no backfill\|zero provenance" <<<"$OUT" \
      || fail "script-catalog provenance fresh apply did not state its inert no-backfill boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "2" ]] \
      || fail "script-catalog provenance fresh apply lacks its selected backup plus prerequisite backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "script-catalog provenance fresh apply lacks exactly one intent"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "1" ]] \
      || fail "script-catalog provenance fresh apply lacks exactly one selected receipt"
    grep -q '"migrationId": "script_catalog_provenance"' "$BK"/milepost-migration-intent-*.json \
      || fail "script-catalog provenance intent has the wrong migration id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "script-catalog provenance fresh apply leaked backup options"
    finish ;;

  script_catalog_provenance_partial_refuses)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PARTIAL" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_APPLY_OK" > "$STUB_APPLY"
    seed_script_catalog_provenance_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC != 0 )) || fail "script-catalog provenance should refuse a partial object set"
    grep -Eqi "drift|partial|manual review|pinned" <<<"$OUT" \
      || fail "script-catalog provenance partial-state refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-catalog provenance partial refusal created a new backup"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "0" ]] \
      || fail "script-catalog provenance partial refusal wrote its receipt"
    finish ;;

  script_catalog_provenance_receipt_gap_recovery)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_EXACT_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_catalog_provenance_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC == 0 )) || fail "script-catalog provenance receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" || fail "script-catalog provenance receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-catalog provenance receipt-gap recovery created a new backup"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "1" ]] \
      || fail "script-catalog provenance receipt-gap recovery lacks exactly one selected receipt"
    finish ;;

  script_catalog_provenance_populated_without_receipt_refuses)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC != 0 )) || fail "script-catalog provenance should refuse populated schema without a receipt"
    grep -Eqi "receipt|populated|manual review" <<<"$OUT" \
      || fail "script-catalog provenance populated-without-receipt refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] \
      || fail "script-catalog provenance populated-without-receipt created a selected backup"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "0" ]] \
      || fail "script-catalog provenance populated-without-receipt wrote its receipt"
    finish ;;

  script_catalog_provenance_populated_idempotent_retry)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_EXACT_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_catalog_provenance_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC == 0 )) || fail "script-catalog provenance populated idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "script-catalog provenance populated idempotent retry was not reported: $OUT"
    grep -qi "1 provenance" <<<"$OUT" \
      || fail "script-catalog provenance populated idempotent retry lost its bounded count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-catalog provenance populated idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "script-catalog provenance populated idempotent retry created an intent"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "1" ]] \
      || fail "script-catalog provenance populated idempotent retry replaced or duplicated its selected receipt"
    finish ;;

  script_catalog_provenance_receipted_drift_refuses)
    seed_script_catalog_provenance_prerequisites
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PARTIAL" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_catalog_provenance_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_catalog_provenance apply
    (( RC != 0 )) || fail "script-catalog provenance should refuse drift after a receipt"
    grep -Eqi "receipted|schema no longer matches|manual review|drift" <<<"$OUT" \
      || fail "script-catalog provenance receipted-drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-catalog provenance receipted drift created a new backup"
    [[ "$(migration_receipt_count script_catalog_provenance)" == "1" ]] \
      || fail "script-catalog provenance receipted drift replaced or duplicated its selected receipt"
    finish ;;

  script_community_foundation_bad_archive_refuses)
    BAD="$WORK/script-community-bad-archive"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVECOMMUNITY" -C "$BAD/pkg"
    printf '%s\n' '-- unapproved extra payload' > "$BAD/pkg/migration/unapproved.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-community foundation should refuse an archive with an extra payload"
    grep -Eqi "archive|entry|member|refused" <<<"$OUT" \
      || fail "script-community foundation bad archive refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "script-community foundation bad archive touched the backup root"
    finish ;;

  script_community_foundation_hash_mismatch_refuses)
    BAD="$WORK/script-community-bad-hash"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVECOMMUNITY" -C "$BAD/pkg"
    sed -i '0,/script_community_publications/s//script_community_publicationx/' \
      "$BAD/pkg/migration/2026-08-21_script_community_foundation.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-community foundation should refuse a checksum-mismatched payload"
    grep -qi "checksum mismatch" <<<"$OUT" \
      || fail "script-community foundation hash refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "script-community foundation bad hash touched the backup root"
    finish ;;

  script_community_foundation_missing_catalog_refuses)
    seed_self_healing_v2_receipt
    printf '%s' "$COMMUNITY_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should require the receipted catalog predecessor"
    grep -Eqi "script-catalog provenance.*prerequisite.*receipt|prerequisite lacks" <<<"$OUT" \
      || fail "script-community foundation missing-catalog refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation missing-catalog refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation missing-catalog refusal wrote its receipt"
    finish ;;

  script_community_foundation_drifted_catalog_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PARTIAL" > "$STUB_CATALOG_PREREQ"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should refuse a drifted catalog predecessor"
    grep -Eqi "script-catalog provenance.*live schema.*drift" <<<"$OUT" \
      || fail "script-community foundation catalog-drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation catalog-drift refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation catalog-drift refusal wrote its receipt"
    finish ;;

  script_community_foundation_backup_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_DUMP_FAIL=1 \
          MP_STUB_SELECTED_ID=script_community_foundation \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVECOMMUNITY" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-community foundation should refuse when its backup fails"
    grep -qi "backup failed" <<<"$OUT" \
      || fail "script-community foundation backup refusal was not explicit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "script-community foundation applied after backup failure"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation wrote its receipt after backup failure"
    finish ;;

  script_community_foundation_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVECOMMUNITY" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "script-community foundation audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "script-community foundation audit did not print the plan"
    grep -qi "immutable.*publication\|copy-on-import" <<<"$OUT" \
      || fail "script-community foundation audit lost its immutable copy-on-import boundary: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "script-community foundation audit wrote under the backup root"
    finish ;;

  script_community_foundation_apply_success)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community foundation S0 apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "script-community foundation S0 apply did not report success: $OUT"
    grep -qi "no backfill\|no.*executable script" <<<"$OUT" \
      || fail "script-community foundation S0 apply lost its inert boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "3" ]] \
      || fail "script-community foundation S0 apply lacks its selected backup plus two prerequisite backups"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "script-community foundation S0 apply lacks exactly one intent"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community foundation S0 apply lacks exactly one selected receipt"
    grep -q '"migrationId": "script_community_foundation"' "$BK"/milepost-migration-intent-*.json \
      || fail "script-community foundation S0 intent has the wrong migration id"
    finish ;;

  script_community_foundation_s1_resume)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S1" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    seed_script_community_foundation_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community foundation S1 resume exited $RC: $OUT"
    grep -q "exact empty script-community S1" <<<"$OUT" \
      || fail "script-community foundation S1 resume was not explicit: $OUT"
    grep -q "withdrawals CREATE and the scripts ALTER" <<<"$OUT" \
      || fail "script-community foundation S1 resume did not bound the remaining DDL: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation S1 resume created a new backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community foundation S1 resume lacks exactly one selected receipt"
    finish ;;

  script_community_foundation_historical_s1_resume)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S1" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    historical_target=4444444444444444444444444444444444444444
    seed_script_community_foundation_intent "$historical_target" 20260820T140000Z
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community historical S1 resume exited $RC: $OUT"
    grep -q "exact empty script-community S1" <<<"$OUT" \
      || fail "script-community historical S1 resume was not explicit: $OUT"
    [[ -n "$(find "$BK" -name "milepost-migration-receipt-*-$historical_target.json" 2>/dev/null)" ]] \
      || fail "script-community S1 resume did not preserve the historical intent/backup target identity"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community historical S1 resume created a new backup"

    printf '%s' "$COMMUNITY_INTRO_S3_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community could not verify its recovered historical S1 receipt: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "script-community second historical S1 retry did not use the recovered receipt: $OUT"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community historical S1 recovery duplicated its selected receipt"
    finish ;;

  script_community_foundation_s2_resume)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S2" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    seed_script_community_foundation_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community foundation S2 resume exited $RC: $OUT"
    grep -q "exact empty script-community S2" <<<"$OUT" \
      || fail "script-community foundation S2 resume was not explicit: $OUT"
    grep -q "only the scripts ALTER" <<<"$OUT" \
      || fail "script-community foundation S2 resume did not bound the remaining DDL: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation S2 resume created a new backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community foundation S2 resume lacks exactly one selected receipt"
    finish ;;

  script_community_foundation_wrong_order_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    seed_script_community_foundation_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should refuse wrong-order state"
    grep -Eqi "wrong-order|drift|manual review" <<<"$OUT" \
      || fail "script-community foundation wrong-order refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation wrong-order refusal created a new backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation wrong-order refusal wrote its receipt"
    finish ;;

  script_community_foundation_nonempty_prefix_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_NONEMPTY_PREFIX" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    seed_script_community_foundation_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should refuse a nonempty prefix"
    grep -Eqi "nonempty-prefix|drift|manual review" <<<"$OUT" \
      || fail "script-community foundation nonempty-prefix refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation nonempty-prefix refusal created a new backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation nonempty-prefix refusal wrote its receipt"
    finish ;;

  script_community_foundation_reserved_collision_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_RESERVED_COLLISION" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should refuse a reserved community_ collision"
    grep -Eqi "reserved-prefix|collision|drift|manual review" <<<"$OUT" \
      || fail "script-community foundation reserved-prefix refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] \
      || fail "script-community foundation reserved-prefix refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation reserved-prefix refusal wrote its receipt"
    finish ;;

  script_community_foundation_receipt_gap_recovery)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S3_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_community_foundation_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community foundation S3 receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "script-community foundation S3 receipt-gap recovery was not reported: $OUT"
    grep -q "ALTER was not rerun" <<<"$OUT" \
      || fail "script-community foundation S3 recovery did not prove no ALTER replay: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation S3 recovery created a new backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community foundation S3 recovery lacks exactly one selected receipt"
    finish ;;

  script_community_foundation_populated_without_receipt_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S3_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should refuse populated S3 without a receipt"
    grep -Eqi "populated|receipt|manual review" <<<"$OUT" \
      || fail "script-community foundation populated-without-receipt refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] \
      || fail "script-community foundation populated-without-receipt created a selected backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "0" ]] \
      || fail "script-community foundation populated-without-receipt wrote its receipt"
    finish ;;

  script_community_foundation_populated_idempotent_retry)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_S3_POPULATED" > "$STUB_INTROSPECT"
    # The selected S3 contract supersedes the catalog applier's frozen pre-community scripts shape.
    # If the runner incorrectly introspects that older shape here, this deliberate drift fixture fails.
    printf '%s' "$CATALOG_PROVENANCE_INTRO_PARTIAL" > "$STUB_CATALOG_PREREQ"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_community_foundation_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC == 0 )) || fail "script-community foundation populated retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "script-community foundation populated retry was not reported: $OUT"
    grep -q "2 non-empty community data surfaces preserved" <<<"$OUT" \
      || fail "script-community foundation populated retry lost its bounded surface count: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation populated retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "script-community foundation populated retry created an intent"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community foundation populated retry replaced or duplicated its selected receipt"
    finish ;;

  script_community_foundation_receipted_drift_refuses)
    seed_script_community_foundation_prerequisites
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_community_foundation_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_foundation apply
    (( RC != 0 )) || fail "script-community foundation should refuse drift after receipt"
    grep -Eqi "receipted|no longer matches|manual review" <<<"$OUT" \
      || fail "script-community foundation receipted-drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community foundation receipted drift created a new backup"
    [[ "$(migration_receipt_count script_community_foundation)" == "1" ]] \
      || fail "script-community foundation receipted drift replaced or duplicated its selected receipt"
    finish ;;

  script_community_mine_index_bad_archive_refuses)
    BAD="$WORK/script-community-mine-index-bad-archive"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVEMINEINDEX" -C "$BAD/pkg"
    printf '%s\n' '-- unapproved extra payload' > "$BAD/pkg/migration/unapproved.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-community Mine index should refuse an archive with an extra payload"
    grep -Eqi "archive|entry|member|refused" <<<"$OUT" \
      || fail "script-community Mine-index bad archive refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "script-community Mine-index bad archive touched the backup root"
    finish ;;

  script_community_mine_index_hash_mismatch_refuses)
    BAD="$WORK/script-community-mine-index-bad-hash"; mkdir -p "$BAD/pkg"
    tar -xzf "$ARCHIVEMINEINDEX" -C "$BAD/pkg"
    sed -i '0,/script_community_publications/s//script_community_publicationx/' \
      "$BAD/pkg/migration/2026-08-21_script_community_mine_index.sql"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner \
      --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-community Mine index should refuse a checksum-mismatched payload"
    grep -qi "checksum mismatch" <<<"$OUT" \
      || fail "script-community Mine-index hash refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "script-community Mine-index bad hash touched the backup root"
    finish ;;

  script_community_mine_index_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVEMINEINDEX" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "script-community Mine-index audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "script-community Mine-index audit did not print the plan"
    grep -Eqi "publisher_tenant_id.*id|online.*index|row-preserving" <<<"$OUT" \
      || fail "script-community Mine-index audit lost its exact row-preserving index boundary: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] \
      || fail "script-community Mine-index audit wrote under the backup root"
    finish ;;

  script_community_mine_index_missing_foundation_refuses)
    printf '%s' "$MINE_INDEX_INTRO_I0_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$MINE_INDEX_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC != 0 )) || fail "script-community Mine index should require the receipted foundation predecessor"
    grep -Eqi "script-community foundation.*prerequisite.*receipt|prerequisite lacks" <<<"$OUT" \
      || fail "script-community Mine-index missing-foundation refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index missing-foundation refusal created a backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "0" ]] \
      || fail "script-community Mine-index missing-foundation refusal wrote its receipt"
    finish ;;

  script_community_mine_index_tampered_foundation_backup_refuses)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I0_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$MINE_INDEX_APPLY_OK" > "$STUB_APPLY"
    printf '%s\n' 'tampered after foundation receipt' >> "$BK"/milepost-dbbackup-*.sql
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC != 0 )) || fail "script-community Mine index should refuse a foundation receipt with changed backup evidence"
    grep -Eqi "script-community foundation.*prerequisite.*receipt|prerequisite lacks" <<<"$OUT" \
      || fail "script-community Mine-index tampered-foundation refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index tampered-foundation refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "0" ]] \
      || fail "script-community Mine-index tampered-foundation refusal wrote its receipt"
    finish ;;

  script_community_mine_index_drifted_foundation_refuses)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I0_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_COMMUNITY_PREREQ"
    printf '%s' "$MINE_INDEX_APPLY_OK" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC != 0 )) || fail "script-community Mine index should refuse a drifted foundation predecessor at I0"
    grep -Eqi "script-community foundation.*live schema.*drift" <<<"$OUT" \
      || fail "script-community Mine-index foundation-drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index foundation-drift refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "0" ]] \
      || fail "script-community Mine-index foundation-drift refusal wrote its receipt"
    finish ;;

  script_community_mine_index_backup_refuses)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I0_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$MINE_INDEX_APPLY_OK" > "$STUB_APPLY"
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_DUMP_FAIL=1 \
          MP_STUB_SELECTED_ID=script_community_mine_index \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVEMINEINDEX" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "script-community Mine index should refuse when its backup fails"
    grep -qi "backup failed" <<<"$OUT" \
      || fail "script-community Mine-index backup refusal was not explicit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "script-community Mine index applied after backup failure"
    [[ "$(migration_receipt_count script_community_mine_index)" == "0" ]] \
      || fail "script-community Mine index wrote its receipt after backup failure"
    finish ;;

  script_community_mine_index_apply_success)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I0_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$MINE_INDEX_APPLY_OK" > "$STUB_APPLY"
    run_migrate_script_community_mine_index apply
    (( RC == 0 )) || fail "script-community Mine-index I0 apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "script-community Mine-index I0 apply did not report success: $OUT"
    grep -q "3 publication rows preserved" <<<"$OUT" \
      || fail "script-community Mine-index I0 apply lost its populated row-preservation evidence: $OUT"
    grep -Eqi "no publication.*activation created" <<<"$OUT" \
      || fail "script-community Mine-index I0 apply lost its inert boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "2" ]] \
      || fail "script-community Mine-index I0 apply lacks its selected plus prerequisite backups"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "script-community Mine-index I0 apply lacks exactly one intent"
    [[ "$(migration_receipt_count script_community_mine_index)" == "1" ]] \
      || fail "script-community Mine-index I0 apply lacks exactly one selected receipt"
    grep -q '"migrationId": "script_community_mine_index"' "$BK"/milepost-migration-intent-*.json \
      || fail "script-community Mine-index I0 intent has the wrong migration id"
    finish ;;

  script_community_mine_index_inconsistent_i1_refuses)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I1_INCONSISTENT" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_COMMUNITY_PREREQ"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC != 0 )) || fail "script-community Mine index should refuse inconsistent I1 fields"
    grep -Eqi "I1 fields are inconsistent|introspection contract is invalid" <<<"$OUT" \
      || fail "script-community Mine-index inconsistent-I1 refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index inconsistent-I1 refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "0" ]] \
      || fail "script-community Mine-index inconsistent-I1 refusal wrote its receipt"
    finish ;;

  script_community_mine_index_populated_without_intent_refuses)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I1_POPULATED" > "$STUB_INTROSPECT"
    # At exact I1 the selected contract must supersede the older foundation verifier. This deliberate
    # foundation drift fixture proves the runner does not consult that frozen live shape on retry.
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_COMMUNITY_PREREQ"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC != 0 )) || fail "script-community Mine index should refuse populated I1 without receipt or intent"
    grep -Eqi "I1.*without.*receipt|verified pre-DDL recovery intent|manual review" <<<"$OUT" \
      || fail "script-community Mine-index populated-without-intent refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index populated-without-intent refusal created a selected backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "0" ]] \
      || fail "script-community Mine-index populated-without-intent refusal wrote its receipt"
    finish ;;

  script_community_mine_index_populated_receipt_gap_recovery)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I1_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_COMMUNITY_PREREQ"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    historical_target=5555555555555555555555555555555555555555
    seed_script_community_mine_index_intent "$historical_target" 20260820T160000Z
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC == 0 )) || fail "script-community Mine-index populated receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "script-community Mine-index populated receipt-gap recovery was not reported: $OUT"
    grep -q "3 publication rows preserved" <<<"$OUT" \
      || fail "script-community Mine-index recovery lost its populated row evidence: $OUT"
    grep -q "ALTER was not rerun" <<<"$OUT" \
      || fail "script-community Mine-index recovery did not prove no ALTER replay: $OUT"
    [[ -n "$(find "$BK" -name "milepost-migration-receipt-*-$historical_target.json" 2>/dev/null)" ]] \
      || fail "script-community Mine-index recovery did not preserve the historical intent target identity"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index recovery created a new backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "1" ]] \
      || fail "script-community Mine-index recovery lacks exactly one selected receipt"

    run_migrate_script_community_mine_index apply
    (( RC == 0 )) || fail "script-community Mine index could not verify its recovered historical receipt: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "script-community Mine-index second recovery retry did not use the recovered receipt: $OUT"
    [[ "$(migration_receipt_count script_community_mine_index)" == "1" ]] \
      || fail "script-community Mine-index historical recovery duplicated its selected receipt"
    finish ;;

  script_community_mine_index_populated_idempotent_retry)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_I1_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_COMMUNITY_PREREQ"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_community_mine_index_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC == 0 )) || fail "script-community Mine-index populated idempotent retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "script-community Mine-index populated idempotent retry was not reported: $OUT"
    grep -q "3 publication rows preserved" <<<"$OUT" \
      || fail "script-community Mine-index populated idempotent retry lost its row evidence: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index populated idempotent retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "script-community Mine-index populated idempotent retry created an intent"
    [[ "$(migration_receipt_count script_community_mine_index)" == "1" ]] \
      || fail "script-community Mine-index populated idempotent retry replaced or duplicated its selected receipt"
    finish ;;

  script_community_mine_index_receipted_drift_refuses)
    seed_script_community_mine_index_prerequisites
    printf '%s' "$MINE_INDEX_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$COMMUNITY_INTRO_DRIFT" > "$STUB_COMMUNITY_PREREQ"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_script_community_mine_index_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_script_community_mine_index apply
    (( RC != 0 )) || fail "script-community Mine index should refuse drift after a receipt"
    grep -Eqi "receipted.*no longer matches|drift|manual review" <<<"$OUT" \
      || fail "script-community Mine-index receipted-drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "script-community Mine-index receipted drift created a new backup"
    [[ "$(migration_receipt_count script_community_mine_index)" == "1" ]] \
      || fail "script-community Mine-index receipted drift replaced or duplicated its selected receipt"
    finish ;;

  managed_customer_outbox_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVEMANAGEDCUSTOMER" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "managed-customer outbox audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "managed-customer outbox audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "managed-customer outbox audit did not stay DB-free"
    grep -Eqi "clients.*suite identity.*managed_customer_outbox" <<<"$OUT" \
      || fail "managed-customer outbox audit lost its exact bounded action: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "managed-customer outbox audit wrote evidence"
    finish ;;

  managed_customer_outbox_apply_success)
    printf '%s' "$MANAGED_CUSTOMER_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$MANAGED_CUSTOMER_APPLY_OK" > "$STUB_APPLY"
    run_migrate_managed_customer_outbox apply
    (( RC == 0 )) || fail "managed-customer outbox fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "managed-customer outbox fresh apply did not report success: $OUT"
    grep -q "7 legacy client rows preserved" <<<"$OUT" \
      || fail "managed-customer outbox fresh apply lost its legacy-row preservation evidence: $OUT"
    grep -qi "dispatcher remains default off" <<<"$OUT" \
      || fail "managed-customer outbox fresh apply lost its default-off boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "managed-customer outbox fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "managed-customer outbox fresh apply did not write exactly one intent"
    [[ "$(migration_receipt_count managed_customer_outbox)" == "1" ]] \
      || fail "managed-customer outbox fresh apply did not write exactly one receipt"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "managed-customer outbox fresh intent does not bind its verified backup"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "managed-customer outbox fresh apply left the backup credentials file behind"
    before_backup="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    before_intent="$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')"
    before_receipt="$(migration_receipt_count managed_customer_outbox)"
    printf '%s' "$MANAGED_CUSTOMER_INTRO_S2_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_managed_customer_outbox apply
    (( RC == 0 )) || fail "managed-customer outbox protected postflight retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "managed-customer outbox protected postflight did not verify the strong receipt: $OUT"
    [[ "$before_backup" == "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" \
       && "$before_intent" == "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" \
       && "$before_receipt" == "$(migration_receipt_count managed_customer_outbox)" ]] \
      || fail "managed-customer outbox protected postflight created or replaced evidence"
    finish ;;

  managed_customer_outbox_s1_resume)
    printf '%s' "$MANAGED_CUSTOMER_INTRO_S1" > "$STUB_INTROSPECT"
    printf '%s' "$MANAGED_CUSTOMER_APPLY_OK" > "$STUB_APPLY"
    seed_managed_customer_outbox_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_managed_customer_outbox apply
    (( RC == 0 )) || fail "managed-customer outbox S1 resume exited $RC: $OUT"
    grep -q "resuming only the outbox CREATE" <<<"$OUT" \
      || fail "managed-customer outbox S1 resume did not name the bounded second auto-commit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "managed-customer outbox S1 resume did not finish: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "managed-customer outbox S1 resume created a new backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "managed-customer outbox S1 resume replaced or duplicated the original intent"
    [[ "$(migration_receipt_count managed_customer_outbox)" == "1" ]] \
      || fail "managed-customer outbox S1 resume lacks exactly one receipt"
    finish ;;

  managed_customer_outbox_receipt_gap_recovery)
    printf '%s' "$MANAGED_CUSTOMER_INTRO_S2_EMPTY" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_managed_customer_outbox_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_managed_customer_outbox apply
    (( RC == 0 )) || fail "managed-customer outbox receipt-gap recovery exited $RC: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" \
      || fail "managed-customer outbox receipt-gap recovery was not reported: $OUT"
    grep -q "No DDL was replayed" <<<"$OUT" \
      || fail "managed-customer outbox receipt-gap recovery did not prove no-DDL behavior: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "managed-customer outbox receipt-gap recovery created a new backup"
    [[ "$(migration_receipt_count managed_customer_outbox)" == "1" ]] \
      || fail "managed-customer outbox receipt-gap recovery lacks exactly one receipt"
    finish ;;

  managed_customer_outbox_populated_without_receipt_refuses)
    printf '%s' "$MANAGED_CUSTOMER_INTRO_S2_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_managed_customer_outbox apply
    (( RC != 0 )) || fail "managed-customer outbox should refuse populated S2 without a receipt"
    grep -qi "populated managed-customer S2 exists without a matching receipt" <<<"$OUT" \
      || fail "managed-customer outbox unreceipted-populated refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "managed-customer outbox unreceipted-populated refusal created a backup"
    [[ "$(migration_receipt_count managed_customer_outbox)" == "0" ]] \
      || fail "managed-customer outbox unreceipted-populated refusal wrote a receipt"
    finish ;;

  managed_customer_outbox_populated_idempotent_retry)
    printf '%s' "$MANAGED_CUSTOMER_INTRO_S2_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_managed_customer_outbox_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_managed_customer_outbox apply
    (( RC == 0 )) || fail "managed-customer outbox populated retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "managed-customer outbox populated retry was not reported: $OUT"
    grep -q "2 adopted clients and 3 durable events preserved" <<<"$OUT" \
      || fail "managed-customer outbox populated retry lost its row evidence: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "managed-customer outbox populated retry created a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] \
      || fail "managed-customer outbox populated retry created an intent"
    [[ "$(migration_receipt_count managed_customer_outbox)" == "1" ]] \
      || fail "managed-customer outbox populated retry replaced or duplicated its receipt"
    finish ;;

  managed_customer_outbox_drift_refuses)
    printf '%s' "$MANAGED_CUSTOMER_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_managed_customer_outbox apply
    (( RC != 0 )) || fail "managed-customer outbox should refuse drift"
    grep -Eqi "managed-customer prerequisites or objects are malformed|manual review" <<<"$OUT" \
      || fail "managed-customer outbox drift refusal was not explicit: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "managed-customer outbox drift refusal created a backup"
    [[ "$(migration_receipt_count managed_customer_outbox)" == "0" ]] \
      || fail "managed-customer outbox drift refusal wrote a receipt"
    finish ;;

  managed_customer_identity_outbox_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVEMANAGEDCUSTOMERIDENTITY" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "managed-customer identity outbox audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "managed-customer identity outbox audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "managed-customer identity outbox audit did not stay DB-free"
    grep -Eqi "immutable.*identity binding.*destination-specific v2 outbox" <<<"$OUT" \
      || fail "managed-customer identity outbox audit lost its bounded action: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "managed-customer identity outbox audit wrote evidence"
    finish ;;

  managed_customer_identity_outbox_apply_success)
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_APPLY_OK" > "$STUB_APPLY"
    run_migrate_managed_customer_identity_outbox apply
    (( RC == 0 )) || fail "managed-customer identity outbox fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "managed-customer identity outbox fresh apply did not report success: $OUT"
    grep -qi "no backfill, sender, schedule" <<<"$OUT" \
      || fail "managed-customer identity outbox fresh apply lost its dormant boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "managed-customer identity outbox fresh apply did not preserve one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "managed-customer identity outbox fresh apply did not write one intent"
    [[ "$(migration_receipt_count managed_customer_identity_outbox)" == "1" ]] \
      || fail "managed-customer identity outbox fresh apply did not write one receipt"
    finish ;;

  managed_customer_identity_outbox_s1_resume)
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_INTRO_S1" > "$STUB_INTROSPECT"
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_APPLY_OK" > "$STUB_APPLY"
    run_migrate_managed_customer_identity_outbox apply
    (( RC == 0 )) || fail "managed-customer identity outbox S1 resume exited $RC: $OUT"
    grep -Eqi "resume.*pinned outbox|resum.*outbox and guard" <<<"$OUT" \
      || fail "managed-customer identity S1 resume did not name the bounded second step: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "managed-customer identity S1 resume did not finish: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "managed-customer identity outbox S1 resume did not preserve one backup"
    [[ "$(migration_receipt_count managed_customer_identity_outbox)" == "1" ]] \
      || fail "managed-customer identity S1 resume lacks one receipt"
    finish ;;

  managed_customer_identity_outbox_populated_without_receipt_refuses)
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_INTRO_S2_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_managed_customer_identity_outbox apply
    (( RC != 0 )) || fail "managed-customer identity outbox should refuse populated S2 without a receipt"
    grep -Eqi "not an admitted S0/S1 state without a receipt|manual review" <<<"$OUT" \
      || fail "managed-customer identity unreceipted populated refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "managed-customer identity unreceipted populated refusal created a backup"
    [[ "$(migration_receipt_count managed_customer_identity_outbox)" == "0" ]] \
      || fail "managed-customer identity unreceipted populated refusal wrote a receipt"
    finish ;;

  managed_customer_identity_outbox_populated_idempotent_retry)
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_INTRO_S2_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_managed_customer_identity_outbox_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_managed_customer_identity_outbox apply
    (( RC == 0 )) || fail "managed-customer identity populated retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "managed-customer identity populated retry was not reported: $OUT"
    grep -q "2 bindings and 3 immutable events preserved" <<<"$OUT" \
      || fail "managed-customer identity populated retry lost its row evidence: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "managed-customer identity populated retry created a new backup"
    [[ "$(migration_receipt_count managed_customer_identity_outbox)" == "1" ]] \
      || fail "managed-customer identity populated retry duplicated its receipt"
    finish ;;

  managed_customer_identity_outbox_drift_refuses)
    printf '%s' "$MANAGED_CUSTOMER_IDENTITY_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_managed_customer_identity_outbox apply
    (( RC != 0 )) || fail "managed-customer identity outbox should refuse drift"
    grep -Eqi "objects are drifted|manual review" <<<"$OUT" \
      || fail "managed-customer identity drift refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "managed-customer identity drift refusal created a backup"
    [[ "$(migration_receipt_count managed_customer_identity_outbox)" == "0" ]] \
      || fail "managed-customer identity drift refusal wrote a receipt"
    finish ;;

  westy_failure_outbox_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVEWESTYFAILURE" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "Westy failure outbox audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "Westy failure outbox audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "Westy failure outbox audit did not stay DB-free"
    grep -Eqi "provider-health.*failure-only outbox" <<<"$OUT" \
      || fail "Westy failure outbox audit lost its exact bounded action: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "Westy failure outbox audit wrote evidence"
    finish ;;

  westy_failure_outbox_apply_success)
    printf '%s' "$WESTY_FAILURE_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$WESTY_FAILURE_APPLY_OK" > "$STUB_APPLY"
    run_migrate_westy_failure_outbox apply
    (( RC == 0 )) || fail "Westy failure outbox fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Westy failure outbox fresh apply did not report success: $OUT"
    grep -qi "delivery remains default off" <<<"$OUT" \
      || fail "Westy failure outbox fresh apply lost its default-off boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy failure outbox fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy failure outbox fresh apply did not write exactly one intent"
    [[ "$(migration_receipt_count westy_failure_outbox)" == "1" ]] \
      || fail "Westy failure outbox fresh apply did not write exactly one receipt"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "Westy failure outbox fresh apply left the backup credentials file behind"
    finish ;;

  westy_failure_outbox_s1_resume)
    printf '%s' "$WESTY_FAILURE_INTRO_S1" > "$STUB_INTROSPECT"
    printf '%s' "$WESTY_FAILURE_APPLY_OK" > "$STUB_APPLY"
    run_migrate_westy_failure_outbox apply
    (( RC == 0 )) || fail "Westy failure outbox S1 resume exited $RC: $OUT"
    grep -q "resum.*pinned outbox CREATE\|resume only the pinned outbox CREATE" <<<"$OUT" \
      || fail "Westy failure outbox S1 resume did not name the bounded second auto-commit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Westy failure outbox S1 resume did not finish: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy failure outbox S1 resume did not create one fresh verified backup"
    [[ "$(migration_receipt_count westy_failure_outbox)" == "1" ]] \
      || fail "Westy failure outbox S1 resume lacks exactly one receipt"
    finish ;;

  westy_failure_outbox_populated_without_receipt_refuses)
    printf '%s' "$WESTY_FAILURE_INTRO_S2_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_westy_failure_outbox apply
    (( RC != 0 )) || fail "Westy failure outbox should refuse populated S2 without a receipt"
    grep -Eqi "not an admitted S0/S1 state without a receipt|manual review" <<<"$OUT" \
      || fail "Westy failure outbox unreceipted-populated refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "Westy failure outbox unreceipted-populated refusal created a backup"
    [[ "$(migration_receipt_count westy_failure_outbox)" == "0" ]] \
      || fail "Westy failure outbox unreceipted-populated refusal wrote a receipt"
    finish ;;

  westy_failure_outbox_populated_idempotent_retry)
    printf '%s' "$WESTY_FAILURE_INTRO_S2_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_westy_failure_outbox_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_westy_failure_outbox apply
    (( RC == 0 )) || fail "Westy failure outbox populated retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "Westy failure outbox populated retry was not reported: $OUT"
    grep -q "2 health and 3 failure rows preserved" <<<"$OUT" \
      || fail "Westy failure outbox populated retry lost its row evidence: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Westy failure outbox populated retry created a new backup"
    [[ "$(migration_receipt_count westy_failure_outbox)" == "1" ]] \
      || fail "Westy failure outbox populated retry replaced or duplicated its receipt"
    finish ;;

  westy_failure_outbox_drift_refuses)
    printf '%s' "$WESTY_FAILURE_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_westy_failure_outbox apply
    (( RC != 0 )) || fail "Westy failure outbox should refuse drift"
    grep -Eqi "not an admitted S0/S1 state without a receipt|manual review" <<<"$OUT" \
      || fail "Westy failure outbox drift refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "Westy failure outbox drift refusal created a backup"
    [[ "$(migration_receipt_count westy_failure_outbox)" == "0" ]] \
      || fail "Westy failure outbox drift refusal wrote a receipt"
    finish ;;

  westy_diagnostics_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVEWESTYDIAG" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "Westy diagnostics audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "Westy diagnostics audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "Westy diagnostics audit did not stay DB-free"
    grep -Eqi "westy_permission.*append-only probe ledger" <<<"$OUT" \
      || fail "Westy diagnostics audit lost its exact bounded action: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "Westy diagnostics audit wrote evidence"
    finish ;;

  westy_diagnostics_apply_success)
    printf '%s' "$WESTY_DIAG_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$WESTY_DIAG_APPLY_OK" > "$STUB_APPLY"
    run_migrate_westy_diagnostics apply
    (( RC == 0 )) || fail "Westy diagnostics fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Westy diagnostics fresh apply did not report success: $OUT"
    grep -qi "no probe generated, approved, dispatched, or executed" <<<"$OUT" \
      || fail "Westy diagnostics fresh apply lost its no-action boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy diagnostics fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy diagnostics fresh apply did not write exactly one intent"
    [[ "$(migration_receipt_count westy_diagnostics)" == "1" ]] \
      || fail "Westy diagnostics fresh apply did not write exactly one receipt"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "Westy diagnostics fresh apply left the backup credentials file behind"
    finish ;;

  westy_diagnostics_s1_resume)
    printf '%s' "$WESTY_DIAG_INTRO_S1" > "$STUB_INTROSPECT"
    printf '%s' "$WESTY_DIAG_APPLY_OK" > "$STUB_APPLY"
    run_migrate_westy_diagnostics apply
    (( RC == 0 )) || fail "Westy diagnostics S1 resume exited $RC: $OUT"
    grep -q "resume only the pinned session/probe CREATEs" <<<"$OUT" \
      || fail "Westy diagnostics S1 resume did not name the bounded resume steps: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Westy diagnostics S1 resume did not finish: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy diagnostics S1 resume did not create one fresh verified backup"
    [[ "$(migration_receipt_count westy_diagnostics)" == "1" ]] \
      || fail "Westy diagnostics S1 resume lacks exactly one receipt"
    finish ;;

  westy_diagnostics_s2_resume)
    printf '%s' "$WESTY_DIAG_INTRO_S2" > "$STUB_INTROSPECT"
    printf '%s' "$WESTY_DIAG_APPLY_OK" > "$STUB_APPLY"
    run_migrate_westy_diagnostics apply
    (( RC == 0 )) || fail "Westy diagnostics S2 resume exited $RC: $OUT"
    grep -q "resume only the pinned probe-ledger CREATE" <<<"$OUT" \
      || fail "Westy diagnostics S2 resume did not name the bounded third auto-commit: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Westy diagnostics S2 resume did not finish: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy diagnostics S2 resume did not create one fresh verified backup"
    [[ "$(migration_receipt_count westy_diagnostics)" == "1" ]] \
      || fail "Westy diagnostics S2 resume lacks exactly one receipt"
    finish ;;

  westy_diagnostics_populated_without_receipt_refuses)
    printf '%s' "$WESTY_DIAG_INTRO_S3_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_westy_diagnostics apply
    (( RC != 0 )) || fail "Westy diagnostics should refuse populated S3 without a receipt"
    grep -Eqi "not an admitted S0/S1/S2 state without a receipt|manual review" <<<"$OUT" \
      || fail "Westy diagnostics unreceipted-populated refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "Westy diagnostics unreceipted-populated refusal created a backup"
    [[ "$(migration_receipt_count westy_diagnostics)" == "0" ]] \
      || fail "Westy diagnostics unreceipted-populated refusal wrote a receipt"
    finish ;;

  westy_diagnostics_populated_idempotent_retry)
    printf '%s' "$WESTY_DIAG_INTRO_S3_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_westy_diagnostics_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_westy_diagnostics apply
    (( RC == 0 )) || fail "Westy diagnostics populated retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "Westy diagnostics populated retry was not reported: $OUT"
    grep -q "2 sessions and 3 probe rows preserved" <<<"$OUT" \
      || fail "Westy diagnostics populated retry lost its row evidence: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Westy diagnostics populated retry created a new backup"
    [[ "$(migration_receipt_count westy_diagnostics)" == "1" ]] \
      || fail "Westy diagnostics populated retry replaced or duplicated its receipt"
    finish ;;

  westy_diagnostics_drift_refuses)
    printf '%s' "$WESTY_DIAG_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_westy_diagnostics apply
    (( RC != 0 )) || fail "Westy diagnostics should refuse drift"
    grep -Eqi "not an admitted S0/S1/S2 state without a receipt|manual review" <<<"$OUT" \
      || fail "Westy diagnostics drift refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "Westy diagnostics drift refusal created a backup"
    [[ "$(migration_receipt_count westy_diagnostics)" == "0" ]] \
      || fail "Westy diagnostics drift refusal wrote a receipt"
    finish ;;

  westy_diag_followups_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVEWESTYDIAGFOLLOWUPS" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "Westy diagnostics follow-ups audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "Westy diagnostics follow-ups audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "Westy diagnostics follow-ups audit did not stay DB-free"
    grep -Eqi "append-only follow-up ledger" <<<"$OUT" \
      || fail "Westy diagnostics follow-ups audit lost its exact bounded action: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "Westy diagnostics follow-ups audit wrote evidence"
    finish ;;

  westy_diag_followups_apply_success)
    printf '%s' "$WESTY_DIAG_FOLLOWUPS_INTRO_S0" > "$STUB_INTROSPECT"
    printf '%s' "$WESTY_DIAG_FOLLOWUPS_APPLY_OK" > "$STUB_APPLY"
    run_migrate_westy_diag_followups apply
    (( RC == 0 )) || fail "Westy diagnostics follow-ups fresh apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "Westy diagnostics follow-ups fresh apply did not report success: $OUT"
    grep -qi "no follow-up, probe, session, report, or permission change created" <<<"$OUT" \
      || fail "Westy diagnostics follow-ups fresh apply lost its no-action boundary: $OUT"
    [[ "$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy diagnostics follow-ups fresh apply did not preserve exactly one backup"
    [[ "$(find "$BK" -name 'milepost-migration-intent-*.json' | wc -l | tr -d ' ')" == "1" ]] \
      || fail "Westy diagnostics follow-ups fresh apply did not write exactly one intent"
    [[ "$(migration_receipt_count westy_diag_followups)" == "1" ]] \
      || fail "Westy diagnostics follow-ups fresh apply did not write exactly one receipt"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] \
      || fail "Westy diagnostics follow-ups fresh apply left the backup credentials file behind"
    finish ;;

  westy_diag_followups_populated_without_receipt_refuses)
    printf '%s' "$WESTY_DIAG_FOLLOWUPS_INTRO_S1_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_westy_diag_followups apply
    (( RC != 0 )) || fail "Westy diagnostics follow-ups should refuse populated S1 without a receipt"
    grep -Eqi "not an admitted S0 state without a receipt|manual review" <<<"$OUT" \
      || fail "Westy diagnostics follow-ups unreceipted-populated refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "Westy diagnostics follow-ups unreceipted-populated refusal created a backup"
    [[ "$(migration_receipt_count westy_diag_followups)" == "0" ]] \
      || fail "Westy diagnostics follow-ups unreceipted-populated refusal wrote a receipt"
    finish ;;

  westy_diag_followups_populated_idempotent_retry)
    printf '%s' "$WESTY_DIAG_FOLLOWUPS_INTRO_S1_POPULATED" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_westy_diag_followups_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_westy_diag_followups apply
    (( RC == 0 )) || fail "Westy diagnostics follow-ups populated retry exited $RC: $OUT"
    grep -q "MIGRATION ALREADY APPLIED" <<<"$OUT" \
      || fail "Westy diagnostics follow-ups populated retry was not reported: $OUT"
    grep -q "3 follow-up rows preserved" <<<"$OUT" \
      || fail "Westy diagnostics follow-ups populated retry lost its row evidence: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "Westy diagnostics follow-ups populated retry created a new backup"
    [[ "$(migration_receipt_count westy_diag_followups)" == "1" ]] \
      || fail "Westy diagnostics follow-ups populated retry replaced or duplicated its receipt"
    finish ;;

  westy_diag_followups_drift_refuses)
    printf '%s' "$WESTY_DIAG_FOLLOWUPS_INTRO_DRIFT" > "$STUB_INTROSPECT"
    printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate_westy_diag_followups apply
    (( RC != 0 )) || fail "Westy diagnostics follow-ups should refuse drift"
    grep -Eqi "not an admitted S0 state without a receipt|manual review" <<<"$OUT" \
      || fail "Westy diagnostics follow-ups drift refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] \
      || fail "Westy diagnostics follow-ups drift refusal created a backup"
    [[ "$(migration_receipt_count westy_diag_followups)" == "0" ]] \
      || fail "Westy diagnostics follow-ups drift refusal wrote a receipt"
    finish ;;

  migrate_audit)
    # audit uses REAL php (DB-free) — override MP_PHP to real php for this read-only plan.
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVE" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "audit did not print the plan"
    grep -q "no database connection" <<<"$OUT" || fail "audit did not state it does not connect"
    grep -qi "automation_approval_decisions" <<<"$OUT" || fail "audit did not name the table"
    # audit must not create any backup/receipt.
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "audit wrote a file under the backup root"
    finish ;;

  migrate_apply_success)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
    run_migrate apply
    (( RC == 0 )) || fail "apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "apply did not report success"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "no receipt written"
    # the transient defaults file must be gone.
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "the backup credentials file was left behind"
    [[ ! -e "$(dirname "$BK")/.snmp-health-pilot-operation.lock" ]] || fail "migration stranded the pilot-operation lock"
    finish ;;

  pilot_window_refuses_apply)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    pilot_root="$(dirname "$PORTAL")"; pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-active-window"}' > "$pilot_root/snmp-health-pilot-window.json"
    run_migrate apply
    (( RC != 0 )) || fail "migration apply should refuse an active pilot window"
    grep -qi "pilot window is present" <<<"$OUT" || fail "active pilot refusal was not reported: $OUT"
    [[ -f "$pilot_root/snmp-health-pilot-window.json" ]] || fail "migration removed the pilot window"
    [[ ! -e "$pilot_lock" ]] || fail "migration stranded its pilot-operation lock after refusal"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "migration backed up after pilot refusal"
    finish ;;

  pilot_stop_marker_refuses_apply)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    pilot_root="$(dirname "$PORTAL")"; pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-stop"}' > "$pilot_root/snmp-health-pilot-stop-requested"
    run_migrate apply
    (( RC != 0 )) || fail "migration apply should refuse the pilot stop marker"
    grep -qi "pilot stop is in progress" <<<"$OUT" || fail "pilot stop refusal was not reported: $OUT"
    [[ -f "$pilot_root/snmp-health-pilot-stop-requested" ]] || fail "migration removed the pilot stop marker"
    [[ ! -e "$pilot_lock" ]] || fail "migration stranded its pilot-operation lock after stop refusal"
    finish ;;

  pilot_lock_contention_refuses_apply)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"; foreign='lock-999-0123456789abcdef01234567'
    (umask 077; mkdir "$pilot_lock"; printf '%s\n' "$foreign" > "$pilot_lock/owner")
    run_migrate apply
    (( RC != 0 )) || fail "migration apply should refuse pilot lock contention"
    grep -qi "pilot operation lock is held" <<<"$OUT" || fail "pilot lock contention was not reported: $OUT"
    [[ "$(cat "$pilot_lock/owner")" == "$foreign" ]] || fail "migration changed a foreign pilot lock owner"
    finish ;;

  pilot_audit_ignores_control_state)
    pilot_root="$(dirname "$PORTAL")"; pilot_lock="$(dirname "$BK")/.snmp-health-pilot-operation.lock"
    printf '%s\n' '{"kind":"test-active-window"}' > "$pilot_root/snmp-health-pilot-window.json"
    printf '%s\n' '{"kind":"test-stop"}' > "$pilot_root/snmp-health-pilot-stop-requested"
    run_migrate audit
    (( RC == 0 )) || fail "read-only migration audit was blocked by pilot control state: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "migration audit did not report its plan"
    [[ -f "$pilot_root/snmp-health-pilot-window.json" && -f "$pilot_root/snmp-health-pilot-stop-requested" ]] \
      || fail "migration audit changed pilot control state"
    [[ ! -e "$pilot_lock" ]] || fail "migration audit created the pilot-operation lock"
    finish ;;

  failed_backup)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" MP_STUB_DUMP_FAIL=1 \
          bash "$DEPLOY/remote_migrate.sh" apply "$ARCHIVE" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "apply should have failed when the backup failed"
    grep -qi "backup failed" <<<"$OUT" || fail "did not report a backup failure"
    grep -q "MIGRATION APPLIED" <<<"$OUT" && fail "must not apply after a failed backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "wrote a receipt despite a failed backup"
    finish ;;

  checksum_mismatch)
    # Craft a package whose migration payload has been altered — extraction succeeds but the pinned full/exec
    # SHA verification must refuse it before any DB or backup action.
    BAD="$WORK/badpkg"; mkdir -p "$BAD/pkg/migration" "$BAD/pkg/manifests"
    base="$(basename "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a4_approval_table path')")"
    tar -xzf "$ARCHIVE" -C "$BAD/pkg"
    printf '\n-- tampered\n' >> "$BAD/pkg/migration/$base"
    ( cd "$BAD/pkg" && tar --sort=name --owner=0 --group=0 --numeric-owner --mtime="UTC 2020-01-01" -czf ../bad.tar.gz migration manifests )
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          MP_PHP="$PHP_STUB" MP_MYSQLDUMP="$DUMP_STUB" \
          bash "$DEPLOY/remote_migrate.sh" apply "$BAD/bad.tar.gz" 2>&1)"; RC=$?
    (( RC != 0 )) || fail "apply should refuse a tampered payload"
    grep -qi "checksum mismatch" <<<"$OUT" || fail "did not report a checksum mismatch: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "a tampered payload wrote a file under the backup root"
    finish ;;

  unexpected_existing_table)
    # Table exists but the schema does not match (and no receipt) -> refuse, no backup, no apply.
    printf '%s' "$INTRO_BAD" > "$STUB_INTROSPECT"
    run_migrate apply
    (( RC != 0 )) || fail "apply should refuse an unexpected existing table"
    grep -qi "already exists" <<<"$OUT" || fail "did not report the unexpected existing table: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "took a backup despite refusing"
    finish ;;

  already_applied_retry)
    # Table exists with the exact schema, empty, AND a matching receipt exists -> report already applied,
    # exit 0, and take NO new backup.
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"
    seed_receipt
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    run_migrate apply
    (( RC == 0 )) || fail "already-applied retry should succeed: $OUT"
    grep -qi "ALREADY APPLIED" <<<"$OUT" || fail "did not report already-applied: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "already-applied retry created a new backup"
    finish ;;

  apply_verify_fail)
    # Backup succeeds, apply runs, but the post-apply schema verification fails -> abort, preserve backup,
    # write NO receipt.
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    run_migrate apply
    (( RC != 0 )) || fail "apply should fail when post-apply verification fails"
    grep -qi "verification failed" <<<"$OUT" || fail "did not report a verification failure: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "backup must be preserved after a verify failure"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "receipt written despite a verify failure"
    finish ;;

  no_credential_leak)
    # A full apply must never surface the DB password on stdout/stderr, in the receipt, or in the backup.
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
    run_migrate apply
    (( RC == 0 )) || fail "apply exited $RC: $OUT"
    grep -qF "$SENTINEL_PW" <<<"$OUT" && fail "the DB password leaked to stdout/stderr"
    if grep -rqF "$SENTINEL_PW" "$BK" 2>/dev/null; then fail "the DB password leaked into a backup-root artifact"; fi
    finish ;;

  provision_apply_success)
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_OK" > "$STUB_APPLY"
    run_migrate_prov apply
    (( RC == 0 )) || fail "tenant-provisioning apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "tenant-provisioning apply did not report success"
    [[ -n "$(find "$BK" -name 'milepost-migration-intent-*.json' 2>/dev/null)" ]] || fail "pre-DDL recovery intent was not written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "final receipt was not written"
    grep -q '"verification": "backup_verified"' "$BK"/milepost-migration-intent-*.json \
      || fail "intent does not carry the verified-backup state"
    finish ;;

  provision_receipt_gap_recovery)
    # Simulate MySQL having auto-committed the exact empty table while the protected process died before
    # its final receipt. The original marker + backup permit only a no-SQL receipt recovery.
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"; printf '%s' "$APPLY_BAD" > "$STUB_APPLY"
    seed_provision_intent
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    run_migrate_prov apply
    (( RC == 0 )) || fail "receipt-gap recovery should succeed: $OUT"
    grep -q "MIGRATION RECOVERED" <<<"$OUT" || fail "receipt-gap recovery was not reported: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "recovery took a new backup instead of verifying the original"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "recovery did not write the bounded final receipt"
    finish ;;

  provision_missing_intent_refuses)
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"
    run_migrate_prov apply
    (( RC != 0 )) || fail "an exact table without receipt or intent must refuse"
    grep -qi "verified pre-DDL recovery intent" <<<"$OUT" || fail "missing-intent refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "missing-intent refusal took a new backup"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "missing-intent refusal wrote a receipt"
    finish ;;

  provision_tampered_backup_refuses)
    printf '%s' "$INTRO_OK" > "$STUB_INTROSPECT"
    seed_provision_intent
    printf '%s\n' 'tampered after intent' >> "$BK"/milepost-dbbackup-*.sql
    run_migrate_prov apply
    (( RC != 0 )) || fail "a recovery intent with a changed backup must refuse"
    grep -qi "verified pre-DDL recovery intent" <<<"$OUT" || fail "tampered-backup refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "tampered-backup recovery wrote a receipt"
    finish ;;

  provision_drift_refuses)
    printf '%s' "$INTRO_BAD" > "$STUB_INTROSPECT"
    seed_provision_intent
    run_migrate_prov apply
    (( RC != 0 )) || fail "a drifted table must refuse even with a valid recovery intent"
    grep -qi "exact empty schema" <<<"$OUT" || fail "drift refusal was not explicit: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "drifted recovery wrote a receipt"
    finish ;;

  p4a8_apply_success)
    # 4A.8: the 4A.4 table EXISTS in its pre-4A.8 shape (schema_ok=false vs the post-4A.8 signature) and
    # legitimately holds rows — the widen applies, preserves them, and succeeds with backup + receipt.
    printf '%s' '{"action":"introspect","table_exists":true,"schema_ok":false,"row_count":3,"mismatches":["column subject_type type mismatch"]}' > "$STUB_INTROSPECT"
    printf '%s' '{"action":"apply","ok":true,"table_exists":true,"schema_ok":true,"row_count":3,"mismatches":[]}' > "$STUB_APPLY"
    run_migrate8 apply
    (( RC == 0 )) || fail "4A.8 apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "4A.8 apply did not report success: $OUT"
    grep -q "rows preserved" <<<"$OUT" || fail "4A.8 apply did not report preserved rows: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "4A.8: no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "4A.8: no receipt written"
    grep -q '"migrationId": "phase4a8_assistant_enum"' "$BK"/milepost-migration-receipt-*.json || fail "4A.8: receipt names the wrong migration id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "4A.8: the backup credentials file was left behind"
    finish ;;

  p4a8_requires_4a4_table)
    # 4A.8 with NO 4A.4 table -> refuse before any backup/apply.
    printf '%s' "$INTRO_ABSENT" > "$STUB_INTROSPECT"
    run_migrate8 apply
    (( RC != 0 )) || fail "4A.8 should refuse when the 4A.4 table is absent"
    grep -qi "absent" <<<"$OUT" || fail "4A.8 did not report the missing 4A.4 table: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "4A.8 wrote a file under the backup root despite refusing"
    finish ;;

  p4a8_already_applied_retry)
    # 4A.8 post-state schema + a matching receipt -> report already applied, no new backup. Rows are fine.
    printf '%s' '{"action":"introspect","table_exists":true,"schema_ok":true,"row_count":5,"mismatches":[]}' > "$STUB_INTROSPECT"
    seed_receipt phase4a8_assistant_enum "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase4a8_assistant_enum exec_sha256')"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    run_migrate8 apply
    (( RC == 0 )) || fail "4A.8 already-applied retry should succeed: $OUT"
    grep -qi "ALREADY APPLIED" <<<"$OUT" || fail "4A.8 did not report already-applied: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "4A.8 already-applied retry created a new backup"
    finish ;;

  p4a8_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVE8" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "4A.8 audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "4A.8 audit did not print the plan"
    grep -q "assistant" <<<"$OUT" || fail "4A.8 audit did not describe the ENUM widen"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "4A.8 audit wrote a file under the backup root"
    finish ;;

  p61c_audit)
    OUT="$(MP_PORTAL_ROOT="$PORTAL" MP_DOCROOT="$DOC" MP_BACKUP_ROOT="$BK" \
          bash "$DEPLOY/remote_migrate.sh" audit "$ARCHIVE61C" 2>&1)"; RC=$?
    (( RC == 0 )) || fail "6.1c audit exited $RC: $OUT"
    grep -q "MIGRATION AUDIT" <<<"$OUT" || fail "6.1c audit did not print the plan"
    grep -q "agents" <<<"$OUT" || fail "6.1c audit did not name the ALTERed table"
    grep -q "DISABLED" <<<"$OUT" || fail "6.1c audit did not state the seed is disabled"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "6.1c audit wrote a file under the backup root"
    finish ;;

  p61c_apply_success)
    # 6.1c: agents exists, isolated column absent, seed rows absent (the expected pre-apply state) — the
    # additive ALTER + enum widen + disabled seed applies and succeeds with backup + receipt.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":false,"column_ok":false,"schema_ok":false,"row_count":0,"mismatches":["column isolated absent","tool_actions.job_type enum mismatch","seed row host_isolate absent","seed row host_isolate_lift absent"]}' > "$STUB_INTROSPECT"
    printf '%s' '{"action":"apply","ok":true,"table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"row_count":2,"mismatches":[]}' > "$STUB_APPLY"
    run_migrate61c apply
    (( RC == 0 )) || fail "6.1c apply exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "6.1c apply did not report success: $OUT"
    grep -q "seeded disabled" <<<"$OUT" || fail "6.1c apply did not report the disabled seed: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "6.1c: no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "6.1c: no receipt written"
    grep -q '"migrationId": "phase6_1c_isolation"' "$BK"/milepost-migration-receipt-*.json || fail "6.1c: receipt names the wrong migration id"
    [[ -z "$(find "$BK" -name '.mp-migrate-defaults-*.cnf' 2>/dev/null)" ]] || fail "6.1c: the backup credentials file was left behind"
    finish ;;

  p61c_partial_apply_recovery)
    # The known partial-apply state (protected run 30668426490): agents.isolated landed EXACT, the enum
    # widen + seed did not. column_ok=true means this is NOT drift — the apply proceeds (the applier skips
    # the agents ADD COLUMN and runs only the remaining pinned statements) and receipts.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":false,"row_count":0,"mismatches":["tool_actions.job_type enum mismatch","seed row host_isolate absent","seed row host_isolate_lift absent"]}' > "$STUB_INTROSPECT"
    printf '%s' '{"action":"apply","ok":true,"table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"row_count":2,"mismatches":[]}' > "$STUB_APPLY"
    run_migrate61c apply
    (( RC == 0 )) || fail "6.1c partial-apply recovery exited $RC: $OUT"
    grep -q "MIGRATION APPLIED" <<<"$OUT" || fail "6.1c partial-apply recovery did not report success: $OUT"
    [[ -n "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "6.1c recovery: no backup file written"
    [[ -n "$(find "$BK" -name 'milepost-migration-receipt-*.json' 2>/dev/null)" ]] || fail "6.1c recovery: no receipt written"
    finish ;;

  p61c_requires_agents_table)
    # 6.1c with NO agents table -> refuse before any backup/apply.
    printf '%s' '{"action":"introspect","table_exists":false,"column_exists":false,"column_ok":false,"schema_ok":false,"row_count":null,"mismatches":["agents table absent"]}' > "$STUB_INTROSPECT"
    run_migrate61c apply
    (( RC != 0 )) || fail "6.1c should refuse when the agents table is absent"
    grep -qi "absent" <<<"$OUT" || fail "6.1c did not report the missing agents table: $OUT"
    [[ -z "$(find "$BK" -type f 2>/dev/null)" ]] || fail "6.1c wrote a file under the backup root despite refusing"
    finish ;;

  p61c_unexpected_existing_column)
    # agents.isolated present in a NON-pinned shape (column_ok=false) -> drift: refuse, no backup, no apply.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":true,"column_ok":false,"schema_ok":false,"row_count":0,"mismatches":["column isolated type mismatch"]}' > "$STUB_INTROSPECT"
    run_migrate61c apply
    (( RC != 0 )) || fail "6.1c should refuse a drifted isolated column"
    grep -qi "not the pinned shape" <<<"$OUT" || fail "6.1c did not report the drifted column: $OUT"
    [[ -z "$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null)" ]] || fail "6.1c took a backup despite refusing"
    finish ;;

  p61c_already_applied_retry)
    # 6.1c post-state exact + a matching receipt -> report already applied, no new backup.
    printf '%s' '{"action":"introspect","table_exists":true,"column_exists":true,"column_ok":true,"schema_ok":true,"row_count":2,"mismatches":[]}' > "$STUB_INTROSPECT"
    seed_receipt phase6_1c_isolation "$(cd "$ROOT" && bash -c 'source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mpm_field phase6_1c_isolation exec_sha256')"
    before="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    run_migrate61c apply
    (( RC == 0 )) || fail "6.1c already-applied retry should succeed: $OUT"
    grep -qi "ALREADY APPLIED" <<<"$OUT" || fail "6.1c did not report already-applied: $OUT"
    after="$(find "$BK" -name 'milepost-dbbackup-*.sql' 2>/dev/null | wc -l | tr -d ' ')"
    [[ "$before" == "$after" ]] || fail "6.1c already-applied retry created a new backup"
    finish ;;

  *)
    echo "unknown migration scenario: $SCEN" >&2; exit 2 ;;
esac
