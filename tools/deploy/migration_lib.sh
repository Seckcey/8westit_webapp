#!/usr/bin/env bash
# Milepost deploy — PROTECTED MIGRATION CATALOG + verifiers (Phase 4A.4).
#
# This is the SOLE authority for which migration may ever be applied by the protected mechanism. It is a
# FIXED, hardcoded allow-list (currently thirty-six entries: the 4A.4 approval table, the 4A.8 ENUM widen that
# adds the 'assistant' subject kind to it, the 6.1c governed-host-isolation column + action seed, the
# 6.1c jobs.job_type ENUM widen that lets the dispatch table store the two isolation job types, the
# Phase 7 T-2 tenancy schema — the tenants anchor table plus the additive tenant_id columns, foreign keys
# and composite uniques across the scoped tables, the Phase 7 T-6 per-tenant settings table, and the
# automated MSP provisioning receipt table, the per-user onboarding tutorial state table, and recurring
# patch schedules plus their rollout/restart-verification linkage, the ordered Self-Healing/script-library
# foundation chain, its dark Mine publisher-history index tail, Smarter Alerts workflow state, and the
# managed-customer clients identity plus durable lifecycle outbox, the dormant destination-specific 8 West
# ID binding/outbox foundation, Westy's provider-health plus failure-only outbox pair, the Phase 6.3
# Westy diagnostics per-user permission column plus tenant-owned session and append-only probe-ledger
# tables, and the Phase 6.3b session-owned append-only Westy diagnostics follow-up ledger).
# There is NO arbitrary-path, arbitrary-SQL, arbitrary-command,
# database-name, or URL input anywhere: a caller may only name a pinned identifier, and every pinned value
# (repository path, full-file SHA-256, executable-section SHA-256, git file mode, size cap, target table)
# is baked in here. Any file that does not match the pinned SHA-256/size/mode is refused.
#
# Sourced by build_migration.sh (CI/client packaging), remote_migrate.sh (server apply), and the hermetic
# migration tests. It depends on lib.sh being sourced first (mp_die/mp_err/mp_sha256). No side effects at
# source time, no secret output.
#
# shellcheck shell=bash

# ── The fixed catalog. The ONLY selectable identifiers are the thirty-six pinned below. ───────────────
# Fields are pinned to the exact migration committed at repository path REPO_PATH. FULL_SHA256 pins the
# whole file (LF-normalized, as git stores it); EXEC_SHA256 pins the executable section (from the first
# `SET NAMES utf8mb4;` through EOF) — the same value the runtime guard freezes. TABLE is the migration's
# ANCHOR table: the one object whose existence the runner's generic pre-state guard tests, whose name the
# audit plan and the receipt carry. It is NOT a claim that the migration touches only that table — 6.1c
# already ALTERs agents while also widening tool_actions and seeding two rows, and Phase 7 T-2 ALTERs
# sixteen. The FULL acceptance verdict for every entry is the per-id PHP applier's `schema_ok`, which the
# runner treats as the sole pass/fail criterion after apply. Widening the catalog contract to a table LIST
# would create a second, weaker source of truth about what a migration touches; the applier's compiled-in
# pins (drift-tested in tests/repo/deploy_migration.test.js) remain the authority.
MPM_ID_PHASE4A4="phase4a4_approval_table"
MPM_REPO_PATH_PHASE4A4="portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql"
MPM_FULL_SHA256_PHASE4A4="9508a1c2c2b818dca02e46443fbebdf5f407de25aa4dd6eb6c3adcecb4413f3c"
MPM_EXEC_SHA256_PHASE4A4="e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b"
MPM_MODE_PHASE4A4="100644"
MPM_MAX_BYTES_PHASE4A4="65536"
MPM_TABLE_PHASE4A4="automation_approval_decisions"

# Phase 4A.8: widen the SAME table's subject_type ENUM to admit the 'assistant' subject kind (the AI
# Automation Assistant's approval subject). Requires the 4A.4 table to already exist; inserts no rows.
MPM_ID_PHASE4A8="phase4a8_assistant_enum"
MPM_REPO_PATH_PHASE4A8="portal/db/migrations/2026-07-27_phase4a8_assistant_approval.sql"
MPM_FULL_SHA256_PHASE4A8="5116c5add39fe5c5e97ca855351ba0636f4c9339b40dddf36bb48fb6fdf4a0e5"
MPM_EXEC_SHA256_PHASE4A8="fa771691e56782a312253644a43df6c385d4cb39067902559fddb0365ae3a119"
MPM_MODE_PHASE4A8="100644"
MPM_MAX_BYTES_PHASE4A8="65536"
MPM_TABLE_PHASE4A8="automation_approval_decisions"

# Phase 6.1c: governed host isolation (portal chain). ALTERs the EXISTING agents table with the additive
# `isolated` column (TINYINT NOT NULL DEFAULT 0), widens tool_actions.job_type to admit the two dedicated
# job types, and seeds the two governed quick-action registry rows in tool_actions DISABLED (is_enabled=0).
# Requires the agents + tool_actions tables to already exist; preserves all rows, and re-applying the seed
# can never flip a founder's enable/disable decision. Revision 2 (partial-state aware): matches the LIVE
# tool_actions shape (no description column; narrow job_type ENUM) and the applier skips the agents ADD
# COLUMN when the column is already exact (the state protected run 30668426490 left behind). TABLE pins
# the ALTERed table the acceptance check verifies (the enum + seed rows are verified by the applier as
# part of schema_ok).
MPM_ID_PHASE6_1C="phase6_1c_isolation"
MPM_REPO_PATH_PHASE6_1C="portal/db/migrations/2026-07-31_phase6_1c_isolation.sql"
MPM_FULL_SHA256_PHASE6_1C="9615add7ff0bc7484d8657a1bf07aeeadd46630c13fff114ed53c083445fb951"
MPM_EXEC_SHA256_PHASE6_1C="d870b1d3735e330fe1710302accaedc133c84d1016a530987def736fb20072c1"
MPM_MODE_PHASE6_1C="100644"
MPM_MAX_BYTES_PHASE6_1C="65536"
MPM_TABLE_PHASE6_1C="agents"

# Phase 6.1c jobs-enum (i3 drill repair): widens the EXISTING jobs dispatch table's job_type ENUM to
# admit the two dedicated isolation job types the 6.1c i1 migration added to the tool_actions REGISTRY
# but not to dispatch — the gap that fatally refused the first drill-2 dispatch (SQLSTATE 1265 data
# truncation at job mint). Requires the jobs table to already exist; inserts no rows and preserves all
# job history (an ENUM widen rewrites nothing). TABLE pins the ALTERed table the acceptance check
# verifies (the applier compares the live ENUM to the expected post-migration value exactly).
MPM_ID_PHASE6_1C_JE="phase6_1c_jobs_enum"
MPM_REPO_PATH_PHASE6_1C_JE="portal/db/migrations/2026-08-01_phase6_1c_jobs_enum.sql"
MPM_FULL_SHA256_PHASE6_1C_JE="728fa862e4fdceacb27dadaac55dd4c31ddd76d116e471d9483912b9084d69be"
MPM_EXEC_SHA256_PHASE6_1C_JE="0ee18e1d6d6c2f5ea12e392c73d3d7e0cc04f4f22a4aa6b38b279558c7ea692e"
MPM_MODE_PHASE6_1C_JE="100644"
MPM_MAX_BYTES_PHASE6_1C_JE="65536"
MPM_TABLE_PHASE6_1C_JE="jobs"

# Phase 7 T-2: the multi-tenancy SCHEMA program (founder rulings R1-R6, 2026-08-09). CREATEs the `tenants`
# anchor table with the reserved 8 West house tenant (id 1) and lifecycle states, then ALTERs the scoped
# tables additively: tenant_id INT UNSIGNED NOT NULL DEFAULT 1 (R2 — the DEFAULT makes every ALTER instant
# and keeps every existing session resolving to tenant 1, so portal/lib/tenancy.php tenant_resolve() cannot
# start throwing TenantScopeMissing the moment users.tenant_id appears), one NULLABLE tenant_id beside
# tool_actions' untouched VARCHAR(64) slug PK (R4 — NULL = ships with the product), audit_log's own
# write-time-stamped tenant_id (R6 — 8,048 of 9,904 production rows carry neither user_id nor agent_id, so
# tenancy cannot be inherited through a join), and the conversion of exactly three single-column uniques
# (uq_clients_name, uq_users_username, uq_scripts_name) to composite — production is duplicate-free on all
# three, so no data reconciliation is required. uniq_users_email, uq_users_suite_subject and uq_agents_uid
# stay GLOBALLY unique and are not touched. Requires the portal base schema to exist; CREATEs one table,
# preserves every row in every altered table, and inserts exactly one row (the house tenant). TABLE pins
# the anchor table; the full sixteen-table verdict is the applier's schema_ok.
MPM_ID_PHASE7_T2="phase7_t2_tenancy"
MPM_REPO_PATH_PHASE7_T2="portal/db/migrations/2026-08-10_phase7_t2_tenancy.sql"
MPM_FULL_SHA256_PHASE7_T2="6cefe8f8cf0583a04fd99b10a374de594235f90fde9c832adf6f753129f14272"
MPM_EXEC_SHA256_PHASE7_T2="b88998726a23bd4824f5e64415f8bc7b4b2325226d1663e12c6e9b4f4cd48e1c"
MPM_MODE_PHASE7_T2="100644"
MPM_MAX_BYTES_PHASE7_T2="65536"
MPM_TABLE_PHASE7_T2="tenants"

# Phase 7 T-6 (endgame Slice C): the per-tenant settings storage. CREATEs the one additive
# tenant_settings table (tenant_id PK + FK to the T-2 tenants anchor, alert recipients first,
# later keys as later pinned columns) and seeds the house tenant's row with NULL recipients (=
# fall back to config; INSERT IGNORE keeps a re-run from touching a later edit). Requires the
# T-2 tenants table to already exist; preserves every row everywhere; the Slice B reader
# (mp_alert_recipients) is already live and treats an absent table, absent row, and NULL all as
# "in-app only" for non-house tenants, so applying this changes no behaviour until the T-6 UI
# stores addresses. TABLE pins the created table; acceptance is the applier's schema_ok.
MPM_ID_PHASE7_T6="phase7_t6_tenant_settings"
MPM_REPO_PATH_PHASE7_T6="portal/db/migrations/2026-08-10_phase7_t6_tenant_settings.sql"
MPM_FULL_SHA256_PHASE7_T6="d41e48c6c8eb98733fe672463d20bf3701cdf75e4aebcfbd90039e2f2b12112c"
MPM_EXEC_SHA256_PHASE7_T6="519d7e9fa3e84dbfa52ee1df0f8bc0c0e311fa2ab7448a0560b8f89ca6ba61ba"
MPM_MODE_PHASE7_T6="100644"
MPM_MAX_BYTES_PHASE7_T6="65536"
MPM_TABLE_PHASE7_T6="tenant_settings"

# Automated MSP provisioning: one additive global idempotency receipt table. The migration inserts
# no rows and the runtime channel remains DEFAULT-OFF until separately configured.
MPM_ID_TENANT_PROVISION="tenant_provision_requests"
MPM_REPO_PATH_TENANT_PROVISION="portal/db/migrations/2026-08-10_tenant_provision_requests.sql"
MPM_FULL_SHA256_TENANT_PROVISION="3dc635ed4fa93db2d444677513733b7d31f8a53bb971ff8b59e6626d2aa2d566"
MPM_EXEC_SHA256_TENANT_PROVISION="d7a594f691123ca86739611c3f3819afddab29d01f619a6dd3c6c193cf39e029"
MPM_MODE_TENANT_PROVISION="100644"
MPM_MAX_BYTES_TENANT_PROVISION="65536"
MPM_TABLE_TENANT_PROVISION="tenant_provision_requests"

# Per-user, versioned first-endpoint tutorial presentation state. One additive tenant-scoped table;
# product setup progress remains fact-derived. Requires the Phase 7 tenants anchor and base users table.
MPM_ID_ONBOARDING_TUTORIAL="onboarding_tutorial_state"
MPM_REPO_PATH_ONBOARDING_TUTORIAL="portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql"
MPM_FULL_SHA256_ONBOARDING_TUTORIAL="bb8c1a2d2c3a7107977cda074ca371b1b94ad5f2921d5d7d15f6b066a23a326b"
MPM_EXEC_SHA256_ONBOARDING_TUTORIAL="17c54177642a024989c0df8e781c9e8a6f958dbb949579a143bff12d395f0e2c"
MPM_MODE_ONBOARDING_TUTORIAL="100644"
MPM_MAX_BYTES_ONBOARDING_TUTORIAL="65536"
MPM_TABLE_ONBOARDING_TUTORIAL="onboarding_tutorial_state"

# Phase 3 recurring patching: one tenant-owned recurring-schedule table plus additive linkage on the
# existing rollout and rollout-target tables. New schedules are inert (is_enabled=0), no rows are inserted,
# and interrupted DDL can resume only when every already-present object matches the exact pinned shape.
MPM_ID_PHASE3_PATCHING="phase3_recurring_patching"
MPM_REPO_PATH_PHASE3_PATCHING="portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql"
MPM_FULL_SHA256_PHASE3_PATCHING="e152e81fec1898f6d1255939f63bf3a9c85faf902ab75cf0cb084db5bfa44837"
MPM_EXEC_SHA256_PHASE3_PATCHING="243d5d1fe69f5c3b4c31663ad14e062ffa5f69b32dcc8b6d116914d3283f2f82"
MPM_MODE_PHASE3_PATCHING="100644"
MPM_MAX_BYTES_PHASE3_PATCHING="65536"
MPM_TABLE_PHASE3_PATCHING="patch_rollout_schedules"

# Phase 7.3 SNMP foundation: six additive, tenant-owned control-plane tables. The migration inserts
# no rows and all persisted credentials/profiles/collectors default disabled. It also defines the
# server-side collector lease fencing columns; it installs no agent poller and creates no endpoint.
MPM_ID_PHASE7_3_SNMP="phase7_3_snmp_foundation"
MPM_REPO_PATH_PHASE7_3_SNMP="portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP="fdab0bce7aa617b9b0363afcb3ab4cd5322d777b628b224298977c8300c6ebb6"
MPM_EXEC_SHA256_PHASE7_3_SNMP="f0509656b08e0bbc790b40c37a7a0b46eb53bdf5f414bcd66ecd2dade91344b3"
MPM_MODE_PHASE7_3_SNMP="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP="65536"
MPM_TABLE_PHASE7_3_SNMP="network_credentials"

# Phase 7.3 client Network Integrations & Secrets: one additive credential status column plus two
# direct-owned tables for explicit one-target tests and secret-free lifecycle receipts. No row,
# profile, collector, discovery gate, polling gate, or v2c exception is enabled by the migration.
MPM_ID_PHASE7_3_SNMP_CLIENT="phase7_3_snmp_client_secrets"
MPM_REPO_PATH_PHASE7_3_SNMP_CLIENT="portal/db/migrations/2026-08-13_phase7_3_snmp_client_secrets.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_CLIENT="bf799d359ed5d634d4333bfc1705b286f54b386352149ef5b071f4063f24e1c8"
MPM_EXEC_SHA256_PHASE7_3_SNMP_CLIENT="7613c1bf6031cecae4ef81fd802be1519c317f36be2f6d16dde2a90763244dcd"
MPM_MODE_PHASE7_3_SNMP_CLIENT="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_CLIENT="65536"
MPM_TABLE_PHASE7_3_SNMP_CLIENT="network_credential_tests"

# Phase 7.3 recurring SNMP health monitoring: five additive, tenant-owned evidence tables for exact
# saved-device assignments, fenced poll runs, latest state, raw metrics and bounded rollups. The migration
# inserts no rows and enables no profile, collector, global polling gate, discovery gate, v1 or v2c path.
MPM_ID_PHASE7_3_SNMP_HEALTH="phase7_3_snmp_health_monitoring"
MPM_REPO_PATH_PHASE7_3_SNMP_HEALTH="portal/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_HEALTH="7447276990f6231fbd203fa3963745ce2a0c0cc59b46dd31b4e4927232822bea"
MPM_EXEC_SHA256_PHASE7_3_SNMP_HEALTH="210011bb52be491bdb58378cfa21f121cb1f22692517f09294b2a74334581556"
MPM_MODE_PHASE7_3_SNMP_HEALTH="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_HEALTH="65536"
MPM_TABLE_PHASE7_3_SNMP_HEALTH="network_poll_runs"

# Phase 7.3 SNMP network-device availability alerts: three additive, directly tenant-owned tables for
# exact-device default-off policies, independently owned incidents, and idempotent delivery evidence.
# The migration inserts no rows; both persisted activation switches default off; endpoint agents do not
# own any object in this resource family. Requires the SNMP foundation and health-monitoring schema.
MPM_ID_PHASE7_3_SNMP_ALERTS="phase7_3_snmp_network_alerts"
MPM_REPO_PATH_PHASE7_3_SNMP_ALERTS="portal/db/migrations/2026-08-14_phase7_3_snmp_network_alerts.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_ALERTS="d648dda4bfb60b0bd1e83bb5aad3a5b06d64cb4ac7563bfb73236b293db6086d"
MPM_EXEC_SHA256_PHASE7_3_SNMP_ALERTS="34441fd1e04813419377f44d14b2377018f8f002b9df3f48c182ff2045144135"
MPM_MODE_PHASE7_3_SNMP_ALERTS="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_ALERTS="65536"
MPM_TABLE_PHASE7_3_SNMP_ALERTS="network_alert_policies"

# Phase 7.3 SNMP interface snapshots: two additive, directly tenant-owned tables for generation-fenced
# exact-device interface walks and the latest bounded interface/counter/rate snapshot. The migration
# inserts no rows, creates no target or schedule, and enables no profile, collector, polling, or discovery
# gate. Requires the SNMP foundation and health-monitoring schema.
MPM_ID_PHASE7_3_SNMP_INTERFACES="phase7_3_snmp_interfaces"
MPM_REPO_PATH_PHASE7_3_SNMP_INTERFACES="portal/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_INTERFACES="dd0007a242e62e44599ecb233e324cf4daed1a1f8e0cebf1e12af975be1c91f0"
MPM_EXEC_SHA256_PHASE7_3_SNMP_INTERFACES="c5409d4eb870940d9d1cd61f52de1246b8f022fd9c9c72c58e312f0aa6870d5d"
MPM_MODE_PHASE7_3_SNMP_INTERFACES="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_INTERFACES="65536"
MPM_TABLE_PHASE7_3_SNMP_INTERFACES="network_interface_runs"

# Phase 7.3 SNMP LLDP topology: two additive, directly tenant-owned tables for generation-fenced
# exact-device LLDP walks and a bounded latest-neighbor snapshot. The migration inserts no rows,
# creates no target or schedule, and enables no profile, collector, polling, discovery, or topology
# gate. Requires the SNMP foundation and health-monitoring schema.
MPM_ID_PHASE7_3_SNMP_LLDP="phase7_3_snmp_lldp_topology"
MPM_REPO_PATH_PHASE7_3_SNMP_LLDP="portal/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_LLDP="d98e432be2e0135d2f92adf33e7a5f3353f3ee3f59917dfc547328b3b771e474"
MPM_EXEC_SHA256_PHASE7_3_SNMP_LLDP="fe023df4dea0ecdaa61b9a2a112100ef23dc1758b050ee922bb18243ceecaf3e"
MPM_MODE_PHASE7_3_SNMP_LLDP="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_LLDP="65536"
MPM_TABLE_PHASE7_3_SNMP_LLDP="network_lldp_runs"

# Phase 7.3 SNMP per-interface history: two additive, directly tenant-owned tables for immutable
# exact-interface samples and hour/day aggregates. The migration inserts no rows, creates no target
# or schedule, and enables no runtime gate. Requires the SNMP foundation and interface schemas.
MPM_ID_PHASE7_3_SNMP_IFH="phase7_3_snmp_interface_history"
MPM_REPO_PATH_PHASE7_3_SNMP_IFH="portal/db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_IFH="d05c35c4a7d474b832b81affad1a16f581f3a5ac15f491cebe7c6077d6c7a1da"
MPM_EXEC_SHA256_PHASE7_3_SNMP_IFH="8dff1f3c230dd2b0ff338407242f788bb242b2d40629e68dab0654b5131fa359"
MPM_MODE_PHASE7_3_SNMP_IFH="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_IFH="65536"
MPM_TABLE_PHASE7_3_SNMP_IFH="network_interface_metric_samples"

# Phase 7.3 typed SNMP interface rules: four additive, directly tenant-owned tables for exact
# interface policies, streak state, incidents, and idempotent deliveries. The migration inserts no
# rows and every persisted activation flag defaults off. Requires the SNMP interface schema.
MPM_ID_PHASE7_3_SNMP_NRULES="phase7_3_snmp_network_rules"
MPM_REPO_PATH_PHASE7_3_SNMP_NRULES="portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql"
MPM_FULL_SHA256_PHASE7_3_SNMP_NRULES="312a59743b9f51dd4ae6fd29649f8cf5b50d8e5fb3a1809ff09b9abee83a457a"
MPM_EXEC_SHA256_PHASE7_3_SNMP_NRULES="8cebee6b62f552a2c7c78e9f788555aa0884bebe16691b9e711b923751b53b9e"
MPM_MODE_PHASE7_3_SNMP_NRULES="100644"
MPM_MAX_BYTES_PHASE7_3_SNMP_NRULES="65536"
MPM_TABLE_PHASE7_3_SNMP_NRULES="network_rule_policies"

# Self-Healing v2 outcome verification: two additive tables owned through the existing automations and
# automation_runs tenant lineage. The migration inserts no policy/outcome rows and enables no automation,
# approval, dispatch, or repair. Its two CREATEs can auto-commit independently, so the protected runner
# admits only the exact empty policies-first prefix when recovering an interrupted first application.
MPM_ID_SELF_HEALING_V2="self_healing_v2"
MPM_REPO_PATH_SELF_HEALING_V2="portal/db/migrations/2026-08-21_self_healing_v2.sql"
MPM_FULL_SHA256_SELF_HEALING_V2="95ff13edced5d729dbe1b6d8f2ee0c19a53472ff4f68c0e64cd56e92e4f80a6f"
MPM_EXEC_SHA256_SELF_HEALING_V2="59ed10ce30a28518e0293e05d114f0ead2808d384392225c8844005ef7775853"
MPM_MODE_SELF_HEALING_V2="100644"
MPM_SIZE_BYTES_SELF_HEALING_V2="7408"
MPM_MAX_BYTES_SELF_HEALING_V2="65536"
MPM_TABLE_SELF_HEALING_V2="automation_v2_policies"

# Script-catalog provenance foundation: one additive atomic ALTER of the existing tenant-scoped scripts
# table. It adds only inert catalog source metadata, one tenant/key unique, and the exact all-null/all-present
# CHECK; it backfills no row and creates no script, approval, schedule, automation, job, or activation.
MPM_ID_SCRIPT_CATALOG_PROVENANCE="script_catalog_provenance"
MPM_REPO_PATH_SCRIPT_CATALOG_PROVENANCE="portal/db/migrations/2026-08-21_script_catalog_provenance.sql"
MPM_FULL_SHA256_SCRIPT_CATALOG_PROVENANCE="740135dfc58fd0d394a31e165c2d5e25b24ad4ea9a1ea12f6eeb1639e17794a0"
MPM_EXEC_SHA256_SCRIPT_CATALOG_PROVENANCE="c53b81f0f8edf4c8b3cc5ff3e285ac532140901f95aea26942f7b3e3d20273f4"
MPM_MODE_SCRIPT_CATALOG_PROVENANCE="100644"
MPM_SIZE_BYTES_SCRIPT_CATALOG_PROVENANCE="1653"
MPM_MAX_BYTES_SCRIPT_CATALOG_PROVENANCE="65536"
MPM_TABLE_SCRIPT_CATALOG_PROVENANCE="scripts"

# Script-community foundation: two immutable publication/withdrawal tables followed by one additive ALTER
# of the existing tenant-scoped scripts table. The migration inserts/backfills no rows and creates no
# executable script, approval, automation, job, dispatch, or activation. MySQL can auto-commit each DDL
# boundary, so protected recovery admits only the exact empty S1/S2 ordered prefixes with original intent.
MPM_ID_SCRIPT_COMMUNITY_FOUNDATION="script_community_foundation"
MPM_REPO_PATH_SCRIPT_COMMUNITY_FOUNDATION="portal/db/migrations/2026-08-21_script_community_foundation.sql"
MPM_FULL_SHA256_SCRIPT_COMMUNITY_FOUNDATION="5b7aa32a969394b3cd9657d3e7caaa8361a0b8aadaa3111008f0dd39fbcea548"
MPM_EXEC_SHA256_SCRIPT_COMMUNITY_FOUNDATION="eed7f84f23e0f3b97bbff6042e65ecf28d4a8edfbf9a5457856b44117b909906"
MPM_MODE_SCRIPT_COMMUNITY_FOUNDATION="100644"
MPM_SIZE_BYTES_SCRIPT_COMMUNITY_FOUNDATION="6952"
MPM_MAX_BYTES_SCRIPT_COMMUNITY_FOUNDATION="65536"
MPM_TABLE_SCRIPT_COMMUNITY_FOUNDATION="script_community_publications"

# Script-community Mine publisher-history index: one online additive ALTER of the exact foundation's
# immutable publications table. It preserves every publication and withdrawal row and creates no script,
# approval, schedule, automation, job, dispatch, or activation. The protected runner admits only I0 (exact
# foundation, index absent) and I1 (exact foundation, exact index present); every other shape is drift.
MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX="script_community_mine_index"
MPM_REPO_PATH_SCRIPT_COMMUNITY_MINE_INDEX="portal/db/migrations/2026-08-21_script_community_mine_index.sql"
MPM_FULL_SHA256_SCRIPT_COMMUNITY_MINE_INDEX="8c45b1db95e0fa71807f3cb084fe7edd9a6f0983c5fe3ee099f4082d37eb3b9f"
MPM_EXEC_SHA256_SCRIPT_COMMUNITY_MINE_INDEX="6da35bf06b80b6ba51fba5b4376b88ce94851187b8f36c01016c7995389cb4e4"
MPM_MODE_SCRIPT_COMMUNITY_MINE_INDEX="100644"
MPM_SIZE_BYTES_SCRIPT_COMMUNITY_MINE_INDEX="802"
MPM_MAX_BYTES_SCRIPT_COMMUNITY_MINE_INDEX="65536"
MPM_TABLE_SCRIPT_COMMUNITY_MINE_INDEX="script_community_publications"

# Smarter Alerts v1: one additive tenant-owned workflow table shared by endpoint, network-device,
# and interface alerts. The migration inserts no rows and never changes alert lifecycle state.
MPM_ID_SMARTER_ALERTS="smarter_alerts_v1"
MPM_REPO_PATH_SMARTER_ALERTS="portal/db/migrations/2026-08-22_smarter_alerts_v1.sql"
MPM_FULL_SHA256_SMARTER_ALERTS="12d734acbf2f21ff89d2bbd6e90076c07b35ea435207ff56167b46e2142f0e44"
MPM_EXEC_SHA256_SMARTER_ALERTS="942d8c30ab3086ff895130ec0b4d07f1fb8b99f75c59391ee5082e741eb6e9f4"
MPM_MODE_SMARTER_ALERTS="100644"
MPM_MAX_BYTES_SMARTER_ALERTS="65536"
MPM_TABLE_SMARTER_ALERTS="alert_workflows"

# Suite managed-customer directory producer: one atomic clients ALTER followed by one durable tenant-owned
# outbox CREATE. Existing clients remain unadopted NULL/version 0; no row, network request, identity grant,
# ticket, endpoint action, or financial record is created, and the dispatcher remains default off.
MPM_ID_MANAGED_CUSTOMER_OUTBOX="managed_customer_outbox"
MPM_REPO_PATH_MANAGED_CUSTOMER_OUTBOX="portal/db/migrations/2026-08-26_managed_customer_outbox.sql"
MPM_FULL_SHA256_MANAGED_CUSTOMER_OUTBOX="0b8386d743e2f225d08246c299edfb4fc305d9d323b8b46e5c60682a34313f2f"
MPM_EXEC_SHA256_MANAGED_CUSTOMER_OUTBOX="725148ff77576f05524378c636fcb326b514f293a4c713284c7ad971144b320f"
MPM_MODE_MANAGED_CUSTOMER_OUTBOX="100644"
MPM_SIZE_BYTES_MANAGED_CUSTOMER_OUTBOX="2637"
MPM_MAX_BYTES_MANAGED_CUSTOMER_OUTBOX="65536"
MPM_TABLE_MANAGED_CUSTOMER_OUTBOX="managed_customer_outbox"

# Destination-specific 8 West ID projection foundation: one immutable binding table followed by
# one immutable-business-event outbox. The migration is empty and adds no sender or runtime caller.
MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX="managed_customer_identity_outbox"
MPM_REPO_PATH_MANAGED_CUSTOMER_IDENTITY_OUTBOX="portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql"
MPM_FULL_SHA256_MANAGED_CUSTOMER_IDENTITY_OUTBOX="4de96d087aa460e240603e37a9bdbafc3f1629586b092eb20420bd1ff089235c"
MPM_EXEC_SHA256_MANAGED_CUSTOMER_IDENTITY_OUTBOX="3f750d26729aeed6711da1cc17cb7e74c80877e175adefd751f10b2d6c36726c"
MPM_MODE_MANAGED_CUSTOMER_IDENTITY_OUTBOX="100644"
MPM_SIZE_BYTES_MANAGED_CUSTOMER_IDENTITY_OUTBOX="12610"
MPM_MAX_BYTES_MANAGED_CUSTOMER_IDENTITY_OUTBOX="65536"
MPM_TABLE_MANAGED_CUSTOMER_IDENTITY_OUTBOX="managed_customer_identity_outbox"

# Forward upgrade of provider ownership; the historical identity foundation stays frozen.
MPM_ID_MANAGED_PROVIDERS="managed_providers"
MPM_REPO_PATH_MANAGED_PROVIDERS="portal/db/migrations/2026-09-23_managed_providers.sql"
MPM_FULL_SHA256_MANAGED_PROVIDERS="d4c348713e84ed84b5f3977f440f255cae0a4e3aace03836fbd313496ba7cbfe"
MPM_EXEC_SHA256_MANAGED_PROVIDERS="d4c348713e84ed84b5f3977f440f255cae0a4e3aace03836fbd313496ba7cbfe"
MPM_MODE_MANAGED_PROVIDERS="100644"
MPM_SIZE_BYTES_MANAGED_PROVIDERS="9610"
MPM_MAX_BYTES_MANAGED_PROVIDERS="65536"
MPM_TABLE_MANAGED_PROVIDERS="suite_managed_providers"

# Verified business signup provenance; independent fixed selection.
MPM_ID_BUSINESS_SIGNUPS="business_customer_signups"
MPM_REPO_PATH_BUSINESS_SIGNUPS="portal/db/migrations/2026-10-02_business_customer_signups.sql"
MPM_FULL_SHA256_BUSINESS_SIGNUPS="407cf0378621694ae85abfb5786fcd8dad01f0c1d4913ff839ce758a95cf73cc"
MPM_EXEC_SHA256_BUSINESS_SIGNUPS="80182396b622d47fa12402db3d253ceb2cfae8217d5db7bc533cca949078d7e1"
MPM_MODE_BUSINESS_SIGNUPS="100644"
MPM_SIZE_BYTES_BUSINESS_SIGNUPS="2579"
MPM_MAX_BYTES_BUSINESS_SIGNUPS="65536"
MPM_TABLE_BUSINESS_SIGNUPS="business_customer_signups"

# Westy provider observability: two additive tenant-owned tables, one for local health and one for
# failure-only delivery. No row is inserted and no transport, ticket close, endpoint action, or AI
# action is enabled by the migration.
MPM_ID_WESTY_FAILURE_OUTBOX="westy_failure_outbox"
MPM_REPO_PATH_WESTY_FAILURE_OUTBOX="portal/db/migrations/2026-08-27_westy_failure_outbox.sql"
MPM_FULL_SHA256_WESTY_FAILURE_OUTBOX="56009d2ccb902be89544bbe390d9b5773dc851f3a97865b481b0935043e78831"
MPM_EXEC_SHA256_WESTY_FAILURE_OUTBOX="dfe6111e0d74b8b30a565b2ba3cf572940a9c1bba46dfd760e2d78b35349cf61"
MPM_MODE_WESTY_FAILURE_OUTBOX="100644"
MPM_SIZE_BYTES_WESTY_FAILURE_OUTBOX="3458"
MPM_MAX_BYTES_WESTY_FAILURE_OUTBOX="65536"
MPM_TABLE_WESTY_FAILURE_OUTBOX="westy_failure_outbox"

# Phase 6.3 Westy remote diagnostics: one additive users.westy_permission level column followed by
# the tenant-owned diagnostics session table and the append-only probe ledger. The migration inserts
# no rows, changes no existing account's level (every account keeps the fail-closed 'ask' default),
# and generates, approves, dispatches, or executes no probe by itself.
MPM_ID_WESTY_DIAGNOSTICS="westy_diagnostics"
MPM_REPO_PATH_WESTY_DIAGNOSTICS="portal/db/migrations/2026-09-02_westy_diagnostics.sql"
MPM_FULL_SHA256_WESTY_DIAGNOSTICS="c3e0d3de282e5a45b48ce1bd692a09665185a762dd72bcf7bd35e3ee7c48daa5"
MPM_EXEC_SHA256_WESTY_DIAGNOSTICS="15205e4db9710c9a4ce8c2355a23505538c7e485bbb3810a2b45768bced5fccf"
MPM_MODE_WESTY_DIAGNOSTICS="100644"
MPM_SIZE_BYTES_WESTY_DIAGNOSTICS="9837"
MPM_MAX_BYTES_WESTY_DIAGNOSTICS="65536"
MPM_TABLE_WESTY_DIAGNOSTICS="westy_diag_probes"

# Phase 6.3b Westy diagnostics follow-ups: the session-owned append-only follow-up ledger extending
# westy_diag_sessions. The migration inserts no rows, reopens no closed session, and generates,
# approves, dispatches, or executes no probe by itself.
MPM_ID_WESTY_DIAG_FOLLOWUPS="westy_diag_followups"
MPM_REPO_PATH_WESTY_DIAG_FOLLOWUPS="portal/db/migrations/2026-09-04_westy_diag_followups.sql"
MPM_FULL_SHA256_WESTY_DIAG_FOLLOWUPS="8f0064e34934b2d867ee744a1d540f67165d718b84de791c85e7ba5007b584c4"
MPM_EXEC_SHA256_WESTY_DIAG_FOLLOWUPS="7215fe7d538d171e3a55eaac71e4eb5c7238e000da147d6790ba07af7659e43c"
MPM_MODE_WESTY_DIAG_FOLLOWUPS="100644"
MPM_SIZE_BYTES_WESTY_DIAG_FOLLOWUPS="4812"
MPM_MAX_BYTES_WESTY_DIAG_FOLLOWUPS="65536"
MPM_TABLE_WESTY_DIAG_FOLLOWUPS="westy_diag_followups"

# Default-off alert workflow marker and ledger. No work or customer messages created.
MPM_ID_WESTY_ALERT_WORKFLOWS="westy_alert_workflows"
MPM_REPO_PATH_WESTY_ALERT_WORKFLOWS="portal/db/migrations/2026-09-07_westy_alert_workflows.sql"
MPM_FULL_SHA256_WESTY_ALERT_WORKFLOWS="1dda6b355e9d1ab46fa629e55f9298f50f9916b467999535c7f4d331de8f8f5d"
MPM_EXEC_SHA256_WESTY_ALERT_WORKFLOWS="faa08c39637631c49ffe8cf42ef7233b5d60a74fa8be55c39228cd3a83ebeec5"
MPM_MODE_WESTY_ALERT_WORKFLOWS="100644"
MPM_SIZE_BYTES_WESTY_ALERT_WORKFLOWS="1477"
MPM_MAX_BYTES_WESTY_ALERT_WORKFLOWS="65536"
MPM_TABLE_WESTY_ALERT_WORKFLOWS="westy_alert_workflows"

# Bitdefender Phase 2D deployment ledger. Two additive tables PLUS a jobs.job_type ENUM widen —
# the first protected migration here that touches a live production table, so its applier pins the
# ALTER statement's entire text and refuses any job_type it did not expect to find.
MPM_ID_BITDEFENDER_DEPLOYMENTS="bitdefender_deployments"
MPM_REPO_PATH_BITDEFENDER_DEPLOYMENTS="portal/db/migrations/2026-09-11_bitdefender_deployments.sql"
MPM_FULL_SHA256_BITDEFENDER_DEPLOYMENTS="6d4242db8daf110f9c6d95c459570591f183862f6bd0f5fcbec7868a3b081ccb"
MPM_EXEC_SHA256_BITDEFENDER_DEPLOYMENTS="c2fc7a415403ae22e92ca418b440e71c0867f0ddb3f8c642c2647161b77adcc0"
MPM_MODE_BITDEFENDER_DEPLOYMENTS="100644"
MPM_SIZE_BYTES_BITDEFENDER_DEPLOYMENTS="6185"
MPM_MAX_BYTES_BITDEFENDER_DEPLOYMENTS="65536"
MPM_TABLE_BITDEFENDER_DEPLOYMENTS="bitdefender_deployments"
MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS="bitdefender_customer_deployments"
MPM_REPO_PATH_BITDEFENDER_CUSTOMER_DEPLOYMENTS="portal/db/migrations/2026-09-14_bitdefender_customer_deployments.sql"
MPM_FULL_SHA256_BITDEFENDER_CUSTOMER_DEPLOYMENTS="e871c6fabc05a4e89a17042b9cd9d49f9f6745ede1243ae1fe70826d6cfe43b0"
MPM_EXEC_SHA256_BITDEFENDER_CUSTOMER_DEPLOYMENTS="4053881a871cfc3d39ad3ced45417b44fdc7cde27e6940970b245f1de3216794"
MPM_MODE_BITDEFENDER_CUSTOMER_DEPLOYMENTS="100644"
MPM_SIZE_BYTES_BITDEFENDER_CUSTOMER_DEPLOYMENTS="1410"
MPM_MAX_BYTES_BITDEFENDER_CUSTOMER_DEPLOYMENTS="65536"
MPM_TABLE_BITDEFENDER_CUSTOMER_DEPLOYMENTS="bitdefender_customer_deployments"

MPM_ID_REPAIR_EXECUTION="repair_execution"
MPM_REPO_PATH_REPAIR_EXECUTION="portal/db/migrations/2026-09-17_repair_execution.sql"
MPM_FULL_SHA256_REPAIR_EXECUTION="b457a7ff83b16b1f309bc3f284daa87501f02c328e5a4d16dddc7375e028b47e"
MPM_EXEC_SHA256_REPAIR_EXECUTION="3cd9ee64d1638bd61b749667e4fb6e114a2f445f21956e3ab89db10c6732aa7d"
MPM_MODE_REPAIR_EXECUTION="100644"
MPM_SIZE_BYTES_REPAIR_EXECUTION="2513"
MPM_MAX_BYTES_REPAIR_EXECUTION="65536"
MPM_TABLE_REPAIR_EXECUTION="repair_executions"

MPM_ID_WESTY_ALERT_QUEUE="westy_alert_queue"
MPM_REPO_PATH_WESTY_ALERT_QUEUE="portal/db/migrations/2026-10-02_westy_alert_queue.sql"
MPM_FULL_SHA256_WESTY_ALERT_QUEUE="3bc76814ec6204e2918e5b42465ccf517596c07ba3fa6f77f17f32c3abc429ac"
MPM_EXEC_SHA256_WESTY_ALERT_QUEUE="9b0688d7fe0f19f1219cf8853ad9dea1007e731737da635073b3402bb6b17715"
MPM_MODE_WESTY_ALERT_QUEUE="100644"
MPM_SIZE_BYTES_WESTY_ALERT_QUEUE="4036"
MPM_MAX_BYTES_WESTY_ALERT_QUEUE="65536"
MPM_TABLE_WESTY_ALERT_QUEUE="westy_alert_queues"
MPM_ID_WESTY_CAPABILITY_POLICY="westy_capability_policy"
MPM_REPO_PATH_WESTY_CAPABILITY_POLICY="portal/db/migrations/2026-10-04_westy_tenant_policies.sql"
MPM_FULL_SHA256_WESTY_CAPABILITY_POLICY="bf9855a7c76344c68e49be35086d4ff6ec91227bedeaa5956791a347bc560a71"
MPM_EXEC_SHA256_WESTY_CAPABILITY_POLICY="38b699989fce9dc91a1b107d41dffcb2828765d05a28e3775e3f11cdde8a30d1"
MPM_MODE_WESTY_CAPABILITY_POLICY="100644"
MPM_SIZE_BYTES_WESTY_CAPABILITY_POLICY="2365"
MPM_MAX_BYTES_WESTY_CAPABILITY_POLICY="65536"
MPM_TABLE_WESTY_CAPABILITY_POLICY="westy_tenant_policies"

MPM_ID_DESKTOP_SESSIONS="desktop_sessions"
MPM_REPO_PATH_DESKTOP_SESSIONS="portal/db/migrations/desktop_interactive_sessions_v1.sql"
MPM_FULL_SHA256_DESKTOP_SESSIONS="1f166ffe599aa5d10c1f5d28b34f1b001e8c6eb5c8494e016b535cfcf6bd0579"
MPM_EXEC_SHA256_DESKTOP_SESSIONS="9c78ad5f8123e5f84a7eda3b46e5a5fb3df0618e7e4a99cbe6212d16ed8aac27"
MPM_MODE_DESKTOP_SESSIONS="100644"
MPM_SIZE_BYTES_DESKTOP_SESSIONS="5046"
MPM_MAX_BYTES_DESKTOP_SESSIONS="65536"
MPM_TABLE_DESKTOP_SESSIONS="desktop_interactive_sessions"
MPM_ID_ENDPOINT_TERMINAL="endpoint_terminal_v2"
MPM_REPO_PATH_ENDPOINT_TERMINAL="portal/db/migrations/endpoint_terminal_v2.sql"
MPM_FULL_SHA256_ENDPOINT_TERMINAL="1f6cb07e00ab44cf4e7e8f1e33a1a2c4b3e93c5df4533d3428ad0fe3d55819ab"
MPM_EXEC_SHA256_ENDPOINT_TERMINAL="ad44082af75c27bb7f3429e12d15a0dee548a38c44f2db913884da47c12a278e"
MPM_MODE_ENDPOINT_TERMINAL="100644"
MPM_SIZE_BYTES_ENDPOINT_TERMINAL="1363"
MPM_MAX_BYTES_ENDPOINT_TERMINAL="65536"
MPM_TABLE_ENDPOINT_TERMINAL="endpoint_shell_actions"
MPM_ID_ENDPOINT_SHELL="endpoint_shell"
MPM_REPO_PATH_ENDPOINT_SHELL="portal/db/migrations/endpoint_shell_v1.sql"
MPM_FULL_SHA256_ENDPOINT_SHELL="83f77c10a793a91b9985cf4b8a4d0a7ab33a6bbceddd1602f9a7f6f5e2a4c66e"
MPM_EXEC_SHA256_ENDPOINT_SHELL="3265c1c5956fa1affee1318dfade2ac2e02a2c1d98bb654d3309069003a35eac"
MPM_MODE_ENDPOINT_SHELL="100644"
MPM_SIZE_BYTES_ENDPOINT_SHELL="3641"
MPM_MAX_BYTES_ENDPOINT_SHELL="65536"
MPM_TABLE_ENDPOINT_SHELL="endpoint_shell_presence"
MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS="customer_portal_enrollments"
MPM_REPO_PATH_CUSTOMER_PORTAL_ENROLLMENTS="portal/db/migrations/2026-10-03_customer_portal_enrollments.sql"
MPM_FULL_SHA256_CUSTOMER_PORTAL_ENROLLMENTS="5d9d806302aa1686fc939c378986e1ae5b90943170890c87d281dbbdcc74ad26"
MPM_EXEC_SHA256_CUSTOMER_PORTAL_ENROLLMENTS="c15a91893e0d2110c923c10ba4c5be1050f1b425cb1feb95330f74bc38fd122a"
MPM_MODE_CUSTOMER_PORTAL_ENROLLMENTS="100644"
MPM_SIZE_BYTES_CUSTOMER_PORTAL_ENROLLMENTS="1771"
MPM_MAX_BYTES_CUSTOMER_PORTAL_ENROLLMENTS="65536"
MPM_TABLE_CUSTOMER_PORTAL_ENROLLMENTS="customer_portal_enrollments"
MPM_ID_CUSTOMER_DEVICE_OPERATIONS="customer_device_operations"
MPM_REPO_PATH_CUSTOMER_DEVICE_OPERATIONS="portal/db/migrations/2026-10-03_customer_device_operations.sql"
MPM_FULL_SHA256_CUSTOMER_DEVICE_OPERATIONS="febe63b9ad1b183fcf56b7c6cacb7b4133454e4d6ba935f7d5af06aa3ef8a77f"
MPM_EXEC_SHA256_CUSTOMER_DEVICE_OPERATIONS="58259f5237b75929a28639a2686140a1b22af7bfd5c12bd313d1d01fa0b6778b"
MPM_MODE_CUSTOMER_DEVICE_OPERATIONS="100644"
MPM_SIZE_BYTES_CUSTOMER_DEVICE_OPERATIONS="2969"
MPM_MAX_BYTES_CUSTOMER_DEVICE_OPERATIONS="65536"
MPM_TABLE_CUSTOMER_DEVICE_OPERATIONS="customer_device_operations"
MPM_ID_CUSTOMER_WORKSPACE="customer_workspace_recipes"
MPM_REPO_PATH_CUSTOMER_WORKSPACE="portal/db/migrations/2026-10-04_customer_workspace_recipes.sql"
MPM_FULL_SHA256_CUSTOMER_WORKSPACE="02911b1601305aaeb1459f8bf67031e5551695ce2b12aac2e25b6d4653062a02"
MPM_EXEC_SHA256_CUSTOMER_WORKSPACE="92165cb04ebb071d2f0319505ee2bf4c74ad31962a82ab7fa5aa555ff03670b9"
MPM_MODE_CUSTOMER_WORKSPACE="100644"
MPM_SIZE_BYTES_CUSTOMER_WORKSPACE="1297"
MPM_MAX_BYTES_CUSTOMER_WORKSPACE="65536"
MPM_TABLE_CUSTOMER_WORKSPACE="customer_device_operations"

MPM_ID_CUSTOMER_SECURITY_ORDERS="customer_security_orders"
MPM_REPO_PATH_CUSTOMER_SECURITY_ORDERS="portal/db/migrations/2026-10-03_customer_security_orders.sql"
MPM_FULL_SHA256_CUSTOMER_SECURITY_ORDERS="d0a3776f5757f4f4533bdbe1ddf9efe056ce1af04439e0d5bd036df2710cff2d"
MPM_EXEC_SHA256_CUSTOMER_SECURITY_ORDERS="cf0d51890747b20d1e239fa6a393ee396bdf0d86a45c82aaed1e74981b471d27"
MPM_MODE_CUSTOMER_SECURITY_ORDERS="100644"
MPM_SIZE_BYTES_CUSTOMER_SECURITY_ORDERS="15071"
MPM_MAX_BYTES_CUSTOMER_SECURITY_ORDERS="65536"
MPM_TABLE_CUSTOMER_SECURITY_ORDERS="customer_security_orders"

# T04 P6 benefit protection: six additive tenant-owned tables (owner requests, permanent physical
# bindings, enrollment aliases, untrusted observations, retained intents, append-only history) and their
# retention guards. Inserts no rows; creates no job, request, key or activation. The payload starts at its
# marker, so its executable-section pin equals its full-file pin.
MPM_ID_CUSTOMER_BENEFIT_PROTECTION="customer_benefit_protection"
MPM_REPO_PATH_CUSTOMER_BENEFIT_PROTECTION="portal/db/migrations/2026-10-15_customer_benefit_protection.sql"
MPM_FULL_SHA256_CUSTOMER_BENEFIT_PROTECTION="f9c55cacbfaa7ace82e0b6fed36e2f52945db3faa4526c7da9423704a25ca830"
MPM_EXEC_SHA256_CUSTOMER_BENEFIT_PROTECTION="f9c55cacbfaa7ace82e0b6fed36e2f52945db3faa4526c7da9423704a25ca830"
MPM_MODE_CUSTOMER_BENEFIT_PROTECTION="100644"
MPM_SIZE_BYTES_CUSTOMER_BENEFIT_PROTECTION="17909"
MPM_MAX_BYTES_CUSTOMER_BENEFIT_PROTECTION="65536"
MPM_TABLE_CUSTOMER_BENEFIT_PROTECTION="customer_benefit_owner_requests"

# T04 P6 commercial association: one key per original order plus its append-only retained assertions.
# Requires the exact order ledger; inserts no rows and sends nothing.
MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="customer_security_order_associations"
MPM_REPO_PATH_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="portal/db/migrations/2026-10-18_customer_security_order_associations.sql"
MPM_FULL_SHA256_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="ec0f67858f582e26e2e519815707210eaff0ea5401f6a22ba840591cffbb36db"
MPM_EXEC_SHA256_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="ec0f67858f582e26e2e519815707210eaff0ea5401f6a22ba840591cffbb36db"
MPM_MODE_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="100644"
MPM_SIZE_BYTES_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="2900"
MPM_MAX_BYTES_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="65536"
MPM_TABLE_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="customer_security_order_associations"

# T04 P6 original-unit replacement: immutable relationships of an ORIGINAL benefit intent to the selected
# NEW intent of the same unit, plus their append-only history. Requires the exact benefit ledger; inserts
# no rows, creates no job and sends nothing.
MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS="customer_protection_replacements"
MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENTS="portal/db/migrations/2026-10-19_customer_protection_replacements.sql"
MPM_FULL_SHA256_CUSTOMER_PROTECTION_REPLACEMENTS="78e40e147f82fcc3a1e230af265c9e7af22e1e0b35f501d734b218094a0c5e5a"
MPM_EXEC_SHA256_CUSTOMER_PROTECTION_REPLACEMENTS="78e40e147f82fcc3a1e230af265c9e7af22e1e0b35f501d734b218094a0c5e5a"
MPM_MODE_CUSTOMER_PROTECTION_REPLACEMENTS="100644"
MPM_SIZE_BYTES_CUSTOMER_PROTECTION_REPLACEMENTS="7398"
MPM_MAX_BYTES_CUSTOMER_PROTECTION_REPLACEMENTS="65536"
MPM_TABLE_CUSTOMER_PROTECTION_REPLACEMENTS="customer_protection_replacements"

# Joint v2 SBE employee attribution: one immutable row beside an existing owner request, keeping the
# requesting owner/admin and the ID-verified selected employee apart. Requires the exact benefit ledger;
# inserts no rows, creates no job and sends nothing.
MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="customer_benefit_employee_attributions"
MPM_REPO_PATH_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="portal/db/migrations/2026-10-20_customer_benefit_employee_attributions.sql"
MPM_FULL_SHA256_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="010786bc93048bbc29719f919efc05e687da1ce1b9590a3fb69e88f2c0850a4b"
MPM_EXEC_SHA256_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="010786bc93048bbc29719f919efc05e687da1ce1b9590a3fb69e88f2c0850a4b"
MPM_MODE_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="100644"
MPM_SIZE_BYTES_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="5501"
MPM_MAX_BYTES_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="65536"
MPM_TABLE_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="customer_benefit_employee_attributions"

# T04 A127 conserved-unit replacement preparation: immutable steps, immutable head revisions and the
# append-only step history. Requires the exact benefit ledger and the deployment ledger; inserts no rows,
# creates no job and sends nothing.
MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="customer_protection_replacement_prepares"
MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="portal/db/migrations/2026-10-21_customer_protection_replacement_prepares.sql"
MPM_FULL_SHA256_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="02a7fed05fbf527007ed6f597ecda3cbf49a8a0c802774c44e61ab540da53369"
MPM_EXEC_SHA256_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="02a7fed05fbf527007ed6f597ecda3cbf49a8a0c802774c44e61ab540da53369"
MPM_MODE_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="100644"
MPM_SIZE_BYTES_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="10840"
MPM_MAX_BYTES_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="65536"
MPM_TABLE_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="customer_protection_replacement_steps"

MPM_ID_REPAIR_RECONCILIATION="repair_reconciliation"
MPM_REPO_PATH_REPAIR_RECONCILIATION="portal/db/migrations/2026-09-17_repair_reconciliation.sql"
MPM_FULL_SHA256_REPAIR_RECONCILIATION="51f434427989a12b8ce58a9102dfb0e76f9f6a9a8e19c5029da2aaa5215dcc0a"
MPM_EXEC_SHA256_REPAIR_RECONCILIATION="02eea8d33ec9eeb8ab6733b0bd6eb7ac8ed5f0efdf4bca9e927f86b1b035ae76"
MPM_MODE_REPAIR_RECONCILIATION="100644"
MPM_SIZE_BYTES_REPAIR_RECONCILIATION="1389"
MPM_MAX_BYTES_REPAIR_RECONCILIATION="65536"
MPM_TABLE_REPAIR_RECONCILIATION="repair_reconciliations"

MPM_ID_ALERT_IGNORES="alert_ignores"
MPM_REPO_PATH_ALERT_IGNORES="portal/db/migrations/2026-09-22_alert_ignores.sql"
MPM_FULL_SHA256_ALERT_IGNORES="8e6c83c6ff512c79c51de5daa913fd5a8695bd2d8203668f374cb4f4043e41d8"
MPM_EXEC_SHA256_ALERT_IGNORES="424ee65df80373c011bfa0c4cfafa7708e958bd782fdf89343f084905a8db27f"
MPM_MODE_ALERT_IGNORES="100644"
MPM_SIZE_BYTES_ALERT_IGNORES="1132"
MPM_MAX_BYTES_ALERT_IGNORES="65536"
MPM_TABLE_ALERT_IGNORES="alert_ignores"

MPM_ID_CENTRAL_DEVICES="central_devices"
MPM_REPO_PATH_CENTRAL_DEVICES="portal/db/migrations/2026-09-22_central_device_accounts.sql"
MPM_FULL_SHA256_CENTRAL_DEVICES="cf883ab275af02bf2b03889eb87aac9ff54e11df939c26dd323761b8eca11677"
MPM_EXEC_SHA256_CENTRAL_DEVICES="a9b20fd5a5ba801b82044b13d19912784cef8c5375b77e21326c0a062f34a4a4"
MPM_MODE_CENTRAL_DEVICES="100644"
MPM_SIZE_BYTES_CENTRAL_DEVICES="965"
MPM_MAX_BYTES_CENTRAL_DEVICES="65536"
MPM_TABLE_CENTRAL_DEVICES="central_device_accounts"

MPM_ID_ANDROID_DEVICE_MANAGEMENT="android_device_management"
MPM_REPO_PATH_ANDROID_DEVICE_MANAGEMENT="portal/db/migrations/2026-09-23_android_device_management.sql"
MPM_FULL_SHA256_ANDROID_DEVICE_MANAGEMENT="384f41016ca0cf6678a3824139628bfb0c4bfbe0bb2dbc6d068a61f232884d8e"
MPM_EXEC_SHA256_ANDROID_DEVICE_MANAGEMENT="4c67c3c81f850b020d3f94542bb13b3eb4ac7a38806329bb573ca0afb6ba70be"
MPM_MODE_ANDROID_DEVICE_MANAGEMENT="100644"
MPM_SIZE_BYTES_ANDROID_DEVICE_MANAGEMENT="6050"
MPM_MAX_BYTES_ANDROID_DEVICE_MANAGEMENT="65536"
MPM_TABLE_ANDROID_DEVICE_MANAGEMENT="android_enterprise_mappings"

MPM_ID_NATIVE_AGENT_OPERATIONS="native_agent_operations"
MPM_REPO_PATH_NATIVE_AGENT_OPERATIONS="portal/db/migrations/2026-09-24_native_agent_operations.sql"
MPM_FULL_SHA256_NATIVE_AGENT_OPERATIONS="42e3bbce570f5aa33d719f253330b4421f294d83d07bbd65d871c34780f84c96"
MPM_EXEC_SHA256_NATIVE_AGENT_OPERATIONS="fc493a600bdd0e35fcb993231436af2e2faf716246738c3bc3a553e5ee54323c"
MPM_MODE_NATIVE_AGENT_OPERATIONS="100644"
MPM_SIZE_BYTES_NATIVE_AGENT_OPERATIONS="2642"
MPM_MAX_BYTES_NATIVE_AGENT_OPERATIONS="65536"
MPM_TABLE_NATIVE_AGENT_OPERATIONS="native_job_requests"

MPM_ID_TENANT_BRANDING="tenant_branding"
MPM_REPO_PATH_TENANT_BRANDING="portal/db/migrations/2026-10-11_tenant_branding.sql"
MPM_FULL_SHA256_TENANT_BRANDING="d1500199cb7b66e5fcff5f23efb64a5bfacf89eb3391fae22c456e8a53ed5d1a"
MPM_EXEC_SHA256_TENANT_BRANDING="02b5fed4c62121dc8b851ca52b2e61a361ac3833fdf828d450afb8fef556d6bb"
MPM_MODE_TENANT_BRANDING="100644"
MPM_SIZE_BYTES_TENANT_BRANDING="642"
MPM_MAX_BYTES_TENANT_BRANDING="65536"
MPM_TABLE_TENANT_BRANDING="tenant_settings"

MPM_ID_AGENT_UPDATE_POLICY="agent_update_policy"
MPM_REPO_PATH_AGENT_UPDATE_POLICY="portal/db/migrations/2026-10-07_agent_update_policy.sql"
MPM_FULL_SHA256_AGENT_UPDATE_POLICY="f16e021a34c74e8b8f405ebb6d7a76daa0c504775177f433aa1e89110c98c6b7"
MPM_EXEC_SHA256_AGENT_UPDATE_POLICY="0d2aff1bbfce922a50ebb8cf39deaf7244dfd814b3e4a36c2d31a8bc16338c8b"
MPM_MODE_AGENT_UPDATE_POLICY="100644"
MPM_SIZE_BYTES_AGENT_UPDATE_POLICY="1957"
MPM_MAX_BYTES_AGENT_UPDATE_POLICY="65536"
MPM_TABLE_AGENT_UPDATE_POLICY="agent_auto_updates"

MPM_ID_ANDROID_DEVICE_OPERATIONS="android_device_operations"
MPM_REPO_PATH_ANDROID_DEVICE_OPERATIONS="portal/db/migrations/2026-09-24_android_device_operations.sql"
MPM_FULL_SHA256_ANDROID_DEVICE_OPERATIONS="8ef56836d07ab888666579677695845d1023ad86a347d395881bd18586080cb4"
MPM_EXEC_SHA256_ANDROID_DEVICE_OPERATIONS="62c70457bedc81cad86a500d5f04efbddcfef66f2d0be1d0f4581c0a37b7eafc"
MPM_MODE_ANDROID_DEVICE_OPERATIONS="100644"
MPM_SIZE_BYTES_ANDROID_DEVICE_OPERATIONS="12929"
MPM_MAX_BYTES_ANDROID_DEVICE_OPERATIONS="65536"
MPM_TABLE_ANDROID_DEVICE_OPERATIONS="android_enterprise_signups"

MPM_ID_UNIFI_NETWORK="unifi_network"
MPM_REPO_PATH_UNIFI_NETWORK="portal/db/migrations/2026-09-25_unifi_network.sql"
MPM_FULL_SHA256_UNIFI_NETWORK="ec615ff882f78fac0b6106d1e16628357dc760f6f3942e08caf9fabacf1395c3"
MPM_EXEC_SHA256_UNIFI_NETWORK="04d5ca009db0768b4357283f2cc801e68c5f9997a4d2e10761b7edaa877e57a4"
MPM_MODE_UNIFI_NETWORK="100644"
MPM_SIZE_BYTES_UNIFI_NETWORK="1881"
MPM_MAX_BYTES_UNIFI_NETWORK="65536"
MPM_TABLE_UNIFI_NETWORK="unifi_connections"

MPM_ID_UNIFI_ACCOUNT_SITES="unifi_account_sites"
MPM_REPO_PATH_UNIFI_ACCOUNT_SITES="portal/db/migrations/2026-09-25_unifi_account_sites.sql"
MPM_FULL_SHA256_UNIFI_ACCOUNT_SITES="22c3e7fe2f065c7774bef1e3ec3746c4e9596dc2aba0b02d585a69f3ff56d24e"
MPM_EXEC_SHA256_UNIFI_ACCOUNT_SITES="f0c5034f2e41207f60ac1a88db8f44720ecad1715e008a26d93383e1b5ac2761"
MPM_MODE_UNIFI_ACCOUNT_SITES="100644"
MPM_SIZE_BYTES_UNIFI_ACCOUNT_SITES="1825"
MPM_MAX_BYTES_UNIFI_ACCOUNT_SITES="65536"
MPM_TABLE_UNIFI_ACCOUNT_SITES="unifi_accounts"


# mpm_is_known_id <id> — succeed ONLY for an allow-listed identifier. Never expands or evals input.
mpm_is_known_id() {
  [[ "${1:-}" == "$MPM_ID_PHASE4A4" || "${1:-}" == "$MPM_ID_PHASE4A8" || "${1:-}" == "$MPM_ID_PHASE6_1C" || "${1:-}" == "$MPM_ID_PHASE6_1C_JE" || "${1:-}" == "$MPM_ID_PHASE7_T2" || "${1:-}" == "$MPM_ID_PHASE7_T6" || "${1:-}" == "$MPM_ID_TENANT_PROVISION" || "${1:-}" == "$MPM_ID_ONBOARDING_TUTORIAL" || "${1:-}" == "$MPM_ID_PHASE3_PATCHING" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_LLDP" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_IFH" || "${1:-}" == "$MPM_ID_PHASE7_3_SNMP_NRULES" || "${1:-}" == "$MPM_ID_SELF_HEALING_V2" || "${1:-}" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" || "${1:-}" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" || "${1:-}" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" || "${1:-}" == "$MPM_ID_SMARTER_ALERTS" || "${1:-}" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" || "${1:-}" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" || "${1:-}" == "$MPM_ID_MANAGED_PROVIDERS" || "${1:-}" == "$MPM_ID_BUSINESS_SIGNUPS" || "${1:-}" == "$MPM_ID_WESTY_FAILURE_OUTBOX" || "${1:-}" == "$MPM_ID_WESTY_DIAGNOSTICS" || "${1:-}" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" || "${1:-}" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" || "${1:-}" == "$MPM_ID_BITDEFENDER_DEPLOYMENTS" || "${1:-}" == "$MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS" || "${1:-}" == "$MPM_ID_REPAIR_EXECUTION" || "${1:-}" == "$MPM_ID_WESTY_ALERT_QUEUE" || "${1:-}" == "$MPM_ID_WESTY_CAPABILITY_POLICY" || "${1:-}" == "$MPM_ID_ENDPOINT_TERMINAL" || "${1:-}" == "$MPM_ID_ENDPOINT_SHELL" || "${1:-}" == "$MPM_ID_DESKTOP_SESSIONS" || "${1:-}" == "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS" || "${1:-}" == "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS" || "${1:-}" == "$MPM_ID_CUSTOMER_WORKSPACE" || "${1:-}" == "$MPM_ID_CUSTOMER_SECURITY_ORDERS" || "${1:-}" == "$MPM_ID_REPAIR_RECONCILIATION" || "${1:-}" == "$MPM_ID_CENTRAL_DEVICES" || "${1:-}" == "$MPM_ID_ALERT_IGNORES" || "${1:-}" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" || "${1:-}" == "$MPM_ID_NATIVE_AGENT_OPERATIONS" || "${1:-}" == "$MPM_ID_AGENT_UPDATE_POLICY" || "${1:-}" == "$MPM_ID_ANDROID_DEVICE_OPERATIONS" || "${1:-}" == "$MPM_ID_UNIFI_NETWORK" || "${1:-}" == "$MPM_ID_UNIFI_ACCOUNT_SITES" || "${1:-}" == "$MPM_ID_TENANT_BRANDING" || "${1:-}" == "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION" || "${1:-}" == "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS" || "${1:-}" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS" || "${1:-}" == "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS" || "${1:-}" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES" ]]
}

# mpm_field <id> <field> — echo a pinned value for a KNOWN id. field ∈ {path,full_sha256,exec_sha256,mode,
# max_bytes,table}. Fail-closed (mp_die) for an unknown id or field, so a typo can never resolve to nothing.
mpm_field() {
  local id="${1:?migration id required}" field="${2:?field required}"
  mpm_is_known_id "$id" || mp_die "unknown migration id: refused"
  local path full esha mode cap table
  if [[ "$id" == "$MPM_ID_PHASE4A4" ]]; then
    path="$MPM_REPO_PATH_PHASE4A4"; full="$MPM_FULL_SHA256_PHASE4A4"; esha="$MPM_EXEC_SHA256_PHASE4A4"
    mode="$MPM_MODE_PHASE4A4"; cap="$MPM_MAX_BYTES_PHASE4A4"; table="$MPM_TABLE_PHASE4A4"
  elif [[ "$id" == "$MPM_ID_PHASE4A8" ]]; then
    path="$MPM_REPO_PATH_PHASE4A8"; full="$MPM_FULL_SHA256_PHASE4A8"; esha="$MPM_EXEC_SHA256_PHASE4A8"
    mode="$MPM_MODE_PHASE4A8"; cap="$MPM_MAX_BYTES_PHASE4A8"; table="$MPM_TABLE_PHASE4A8"
  elif [[ "$id" == "$MPM_ID_PHASE6_1C" ]]; then
    path="$MPM_REPO_PATH_PHASE6_1C"; full="$MPM_FULL_SHA256_PHASE6_1C"; esha="$MPM_EXEC_SHA256_PHASE6_1C"
    mode="$MPM_MODE_PHASE6_1C"; cap="$MPM_MAX_BYTES_PHASE6_1C"; table="$MPM_TABLE_PHASE6_1C"
  elif [[ "$id" == "$MPM_ID_PHASE6_1C_JE" ]]; then
    path="$MPM_REPO_PATH_PHASE6_1C_JE"; full="$MPM_FULL_SHA256_PHASE6_1C_JE"; esha="$MPM_EXEC_SHA256_PHASE6_1C_JE"
    mode="$MPM_MODE_PHASE6_1C_JE"; cap="$MPM_MAX_BYTES_PHASE6_1C_JE"; table="$MPM_TABLE_PHASE6_1C_JE"
  elif [[ "$id" == "$MPM_ID_PHASE7_T2" ]]; then
    path="$MPM_REPO_PATH_PHASE7_T2"; full="$MPM_FULL_SHA256_PHASE7_T2"; esha="$MPM_EXEC_SHA256_PHASE7_T2"
    mode="$MPM_MODE_PHASE7_T2"; cap="$MPM_MAX_BYTES_PHASE7_T2"; table="$MPM_TABLE_PHASE7_T2"
  elif [[ "$id" == "$MPM_ID_PHASE7_T6" ]]; then
    path="$MPM_REPO_PATH_PHASE7_T6"; full="$MPM_FULL_SHA256_PHASE7_T6"; esha="$MPM_EXEC_SHA256_PHASE7_T6"
    mode="$MPM_MODE_PHASE7_T6"; cap="$MPM_MAX_BYTES_PHASE7_T6"; table="$MPM_TABLE_PHASE7_T6"
  elif [[ "$id" == "$MPM_ID_TENANT_PROVISION" ]]; then
    path="$MPM_REPO_PATH_TENANT_PROVISION"; full="$MPM_FULL_SHA256_TENANT_PROVISION"; esha="$MPM_EXEC_SHA256_TENANT_PROVISION"
    mode="$MPM_MODE_TENANT_PROVISION"; cap="$MPM_MAX_BYTES_TENANT_PROVISION"; table="$MPM_TABLE_TENANT_PROVISION"
  elif [[ "$id" == "$MPM_ID_ONBOARDING_TUTORIAL" ]]; then
    path="$MPM_REPO_PATH_ONBOARDING_TUTORIAL"; full="$MPM_FULL_SHA256_ONBOARDING_TUTORIAL"; esha="$MPM_EXEC_SHA256_ONBOARDING_TUTORIAL"
    mode="$MPM_MODE_ONBOARDING_TUTORIAL"; cap="$MPM_MAX_BYTES_ONBOARDING_TUTORIAL"; table="$MPM_TABLE_ONBOARDING_TUTORIAL"
  elif [[ "$id" == "$MPM_ID_PHASE3_PATCHING" ]]; then
    path="$MPM_REPO_PATH_PHASE3_PATCHING"; full="$MPM_FULL_SHA256_PHASE3_PATCHING"; esha="$MPM_EXEC_SHA256_PHASE3_PATCHING"
    mode="$MPM_MODE_PHASE3_PATCHING"; cap="$MPM_MAX_BYTES_PHASE3_PATCHING"; table="$MPM_TABLE_PHASE3_PATCHING"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP"
    mode="$MPM_MODE_PHASE7_3_SNMP"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP"; table="$MPM_TABLE_PHASE7_3_SNMP"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_CLIENT" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_CLIENT"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_CLIENT"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_CLIENT"
    mode="$MPM_MODE_PHASE7_3_SNMP_CLIENT"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_CLIENT"; table="$MPM_TABLE_PHASE7_3_SNMP_CLIENT"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_HEALTH" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_HEALTH"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_HEALTH"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_HEALTH"
    mode="$MPM_MODE_PHASE7_3_SNMP_HEALTH"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_HEALTH"; table="$MPM_TABLE_PHASE7_3_SNMP_HEALTH"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_ALERTS" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_ALERTS"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_ALERTS"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_ALERTS"
    mode="$MPM_MODE_PHASE7_3_SNMP_ALERTS"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_ALERTS"; table="$MPM_TABLE_PHASE7_3_SNMP_ALERTS"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_INTERFACES" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_INTERFACES"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_INTERFACES"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_INTERFACES"
    mode="$MPM_MODE_PHASE7_3_SNMP_INTERFACES"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_INTERFACES"; table="$MPM_TABLE_PHASE7_3_SNMP_INTERFACES"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_LLDP" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_LLDP"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_LLDP"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_LLDP"
    mode="$MPM_MODE_PHASE7_3_SNMP_LLDP"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_LLDP"; table="$MPM_TABLE_PHASE7_3_SNMP_LLDP"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_IFH" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_IFH"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_IFH"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_IFH"
    mode="$MPM_MODE_PHASE7_3_SNMP_IFH"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_IFH"; table="$MPM_TABLE_PHASE7_3_SNMP_IFH"
  elif [[ "$id" == "$MPM_ID_PHASE7_3_SNMP_NRULES" ]]; then
    path="$MPM_REPO_PATH_PHASE7_3_SNMP_NRULES"; full="$MPM_FULL_SHA256_PHASE7_3_SNMP_NRULES"; esha="$MPM_EXEC_SHA256_PHASE7_3_SNMP_NRULES"
    mode="$MPM_MODE_PHASE7_3_SNMP_NRULES"; cap="$MPM_MAX_BYTES_PHASE7_3_SNMP_NRULES"; table="$MPM_TABLE_PHASE7_3_SNMP_NRULES"
  elif [[ "$id" == "$MPM_ID_SELF_HEALING_V2" ]]; then
    path="$MPM_REPO_PATH_SELF_HEALING_V2"; full="$MPM_FULL_SHA256_SELF_HEALING_V2"; esha="$MPM_EXEC_SHA256_SELF_HEALING_V2"
    mode="$MPM_MODE_SELF_HEALING_V2"; cap="$MPM_MAX_BYTES_SELF_HEALING_V2"; table="$MPM_TABLE_SELF_HEALING_V2"
  elif [[ "$id" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" ]]; then
    path="$MPM_REPO_PATH_SCRIPT_CATALOG_PROVENANCE"; full="$MPM_FULL_SHA256_SCRIPT_CATALOG_PROVENANCE"; esha="$MPM_EXEC_SHA256_SCRIPT_CATALOG_PROVENANCE"
    mode="$MPM_MODE_SCRIPT_CATALOG_PROVENANCE"; cap="$MPM_MAX_BYTES_SCRIPT_CATALOG_PROVENANCE"; table="$MPM_TABLE_SCRIPT_CATALOG_PROVENANCE"
  elif [[ "$id" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" ]]; then
    path="$MPM_REPO_PATH_SCRIPT_COMMUNITY_FOUNDATION"; full="$MPM_FULL_SHA256_SCRIPT_COMMUNITY_FOUNDATION"; esha="$MPM_EXEC_SHA256_SCRIPT_COMMUNITY_FOUNDATION"
    mode="$MPM_MODE_SCRIPT_COMMUNITY_FOUNDATION"; cap="$MPM_MAX_BYTES_SCRIPT_COMMUNITY_FOUNDATION"; table="$MPM_TABLE_SCRIPT_COMMUNITY_FOUNDATION"
  elif [[ "$id" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
    path="$MPM_REPO_PATH_SCRIPT_COMMUNITY_MINE_INDEX"; full="$MPM_FULL_SHA256_SCRIPT_COMMUNITY_MINE_INDEX"; esha="$MPM_EXEC_SHA256_SCRIPT_COMMUNITY_MINE_INDEX"
    mode="$MPM_MODE_SCRIPT_COMMUNITY_MINE_INDEX"; cap="$MPM_MAX_BYTES_SCRIPT_COMMUNITY_MINE_INDEX"; table="$MPM_TABLE_SCRIPT_COMMUNITY_MINE_INDEX"
  elif [[ "$id" == "$MPM_ID_SMARTER_ALERTS" ]]; then
    path="$MPM_REPO_PATH_SMARTER_ALERTS"; full="$MPM_FULL_SHA256_SMARTER_ALERTS"; esha="$MPM_EXEC_SHA256_SMARTER_ALERTS"
    mode="$MPM_MODE_SMARTER_ALERTS"; cap="$MPM_MAX_BYTES_SMARTER_ALERTS"; table="$MPM_TABLE_SMARTER_ALERTS"
  elif [[ "$id" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" ]]; then
    path="$MPM_REPO_PATH_MANAGED_CUSTOMER_OUTBOX"; full="$MPM_FULL_SHA256_MANAGED_CUSTOMER_OUTBOX"; esha="$MPM_EXEC_SHA256_MANAGED_CUSTOMER_OUTBOX"
    mode="$MPM_MODE_MANAGED_CUSTOMER_OUTBOX"; cap="$MPM_MAX_BYTES_MANAGED_CUSTOMER_OUTBOX"; table="$MPM_TABLE_MANAGED_CUSTOMER_OUTBOX"
  elif [[ "$id" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" ]]; then
    path="$MPM_REPO_PATH_MANAGED_CUSTOMER_IDENTITY_OUTBOX"; full="$MPM_FULL_SHA256_MANAGED_CUSTOMER_IDENTITY_OUTBOX"; esha="$MPM_EXEC_SHA256_MANAGED_CUSTOMER_IDENTITY_OUTBOX"
    mode="$MPM_MODE_MANAGED_CUSTOMER_IDENTITY_OUTBOX"; cap="$MPM_MAX_BYTES_MANAGED_CUSTOMER_IDENTITY_OUTBOX"; table="$MPM_TABLE_MANAGED_CUSTOMER_IDENTITY_OUTBOX"
  elif [[ "$id" == "$MPM_ID_MANAGED_PROVIDERS" ]]; then
    path="$MPM_REPO_PATH_MANAGED_PROVIDERS"; full="$MPM_FULL_SHA256_MANAGED_PROVIDERS"; esha="$MPM_EXEC_SHA256_MANAGED_PROVIDERS"
    mode="$MPM_MODE_MANAGED_PROVIDERS"; cap="$MPM_MAX_BYTES_MANAGED_PROVIDERS"; table="$MPM_TABLE_MANAGED_PROVIDERS"
  elif [[ "$id" == "$MPM_ID_BUSINESS_SIGNUPS" ]]; then
    path="$MPM_REPO_PATH_BUSINESS_SIGNUPS"; full="$MPM_FULL_SHA256_BUSINESS_SIGNUPS"; esha="$MPM_EXEC_SHA256_BUSINESS_SIGNUPS"
    mode="$MPM_MODE_BUSINESS_SIGNUPS"; cap="$MPM_MAX_BYTES_BUSINESS_SIGNUPS"; table="$MPM_TABLE_BUSINESS_SIGNUPS"
  elif [[ "$id" == "$MPM_ID_WESTY_FAILURE_OUTBOX" ]]; then
    path="$MPM_REPO_PATH_WESTY_FAILURE_OUTBOX"; full="$MPM_FULL_SHA256_WESTY_FAILURE_OUTBOX"; esha="$MPM_EXEC_SHA256_WESTY_FAILURE_OUTBOX"
    mode="$MPM_MODE_WESTY_FAILURE_OUTBOX"; cap="$MPM_MAX_BYTES_WESTY_FAILURE_OUTBOX"; table="$MPM_TABLE_WESTY_FAILURE_OUTBOX"
  elif [[ "$id" == "$MPM_ID_WESTY_DIAGNOSTICS" ]]; then
    path="$MPM_REPO_PATH_WESTY_DIAGNOSTICS"; full="$MPM_FULL_SHA256_WESTY_DIAGNOSTICS"; esha="$MPM_EXEC_SHA256_WESTY_DIAGNOSTICS"
    mode="$MPM_MODE_WESTY_DIAGNOSTICS"; cap="$MPM_MAX_BYTES_WESTY_DIAGNOSTICS"; table="$MPM_TABLE_WESTY_DIAGNOSTICS"
  elif [[ "$id" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" ]]; then
    path="$MPM_REPO_PATH_WESTY_DIAG_FOLLOWUPS"; full="$MPM_FULL_SHA256_WESTY_DIAG_FOLLOWUPS"; esha="$MPM_EXEC_SHA256_WESTY_DIAG_FOLLOWUPS"
    mode="$MPM_MODE_WESTY_DIAG_FOLLOWUPS"; cap="$MPM_MAX_BYTES_WESTY_DIAG_FOLLOWUPS"; table="$MPM_TABLE_WESTY_DIAG_FOLLOWUPS"
  elif [[ "$id" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" ]]; then
    path="$MPM_REPO_PATH_WESTY_ALERT_WORKFLOWS"; full="$MPM_FULL_SHA256_WESTY_ALERT_WORKFLOWS"; esha="$MPM_EXEC_SHA256_WESTY_ALERT_WORKFLOWS"
    mode="$MPM_MODE_WESTY_ALERT_WORKFLOWS"; cap="$MPM_MAX_BYTES_WESTY_ALERT_WORKFLOWS"; table="$MPM_TABLE_WESTY_ALERT_WORKFLOWS"
  elif [[ "$id" == "$MPM_ID_BITDEFENDER_DEPLOYMENTS" ]]; then
    path="$MPM_REPO_PATH_BITDEFENDER_DEPLOYMENTS"; full="$MPM_FULL_SHA256_BITDEFENDER_DEPLOYMENTS"; esha="$MPM_EXEC_SHA256_BITDEFENDER_DEPLOYMENTS"
    mode="$MPM_MODE_BITDEFENDER_DEPLOYMENTS"; cap="$MPM_MAX_BYTES_BITDEFENDER_DEPLOYMENTS"; table="$MPM_TABLE_BITDEFENDER_DEPLOYMENTS"
  elif [[ "$id" == "$MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS" ]]; then
    path="$MPM_REPO_PATH_BITDEFENDER_CUSTOMER_DEPLOYMENTS"; full="$MPM_FULL_SHA256_BITDEFENDER_CUSTOMER_DEPLOYMENTS"; esha="$MPM_EXEC_SHA256_BITDEFENDER_CUSTOMER_DEPLOYMENTS"
    mode="$MPM_MODE_BITDEFENDER_CUSTOMER_DEPLOYMENTS"; cap="$MPM_MAX_BYTES_BITDEFENDER_CUSTOMER_DEPLOYMENTS"; table="$MPM_TABLE_BITDEFENDER_CUSTOMER_DEPLOYMENTS"
  elif [[ "$id" == "$MPM_ID_REPAIR_EXECUTION" ]]; then
    path="$MPM_REPO_PATH_REPAIR_EXECUTION"; full="$MPM_FULL_SHA256_REPAIR_EXECUTION"; esha="$MPM_EXEC_SHA256_REPAIR_EXECUTION"
    mode="$MPM_MODE_REPAIR_EXECUTION"; cap="$MPM_MAX_BYTES_REPAIR_EXECUTION"; table="$MPM_TABLE_REPAIR_EXECUTION"
  elif [[ "$id" == "$MPM_ID_WESTY_ALERT_QUEUE" ]]; then
    path="$MPM_REPO_PATH_WESTY_ALERT_QUEUE"; full="$MPM_FULL_SHA256_WESTY_ALERT_QUEUE"; esha="$MPM_EXEC_SHA256_WESTY_ALERT_QUEUE"
    mode="$MPM_MODE_WESTY_ALERT_QUEUE"; cap="$MPM_MAX_BYTES_WESTY_ALERT_QUEUE"; table="$MPM_TABLE_WESTY_ALERT_QUEUE"
  elif [[ "$id" == "$MPM_ID_DESKTOP_SESSIONS" ]]; then
    path="$MPM_REPO_PATH_DESKTOP_SESSIONS"; full="$MPM_FULL_SHA256_DESKTOP_SESSIONS"; esha="$MPM_EXEC_SHA256_DESKTOP_SESSIONS"
    mode="$MPM_MODE_DESKTOP_SESSIONS"; cap="$MPM_MAX_BYTES_DESKTOP_SESSIONS"; table="$MPM_TABLE_DESKTOP_SESSIONS"
  elif [[ "$id" == "$MPM_ID_ENDPOINT_TERMINAL" ]]; then
    path="$MPM_REPO_PATH_ENDPOINT_TERMINAL"; full="$MPM_FULL_SHA256_ENDPOINT_TERMINAL"; esha="$MPM_EXEC_SHA256_ENDPOINT_TERMINAL"
    mode="$MPM_MODE_ENDPOINT_TERMINAL"; cap="$MPM_MAX_BYTES_ENDPOINT_TERMINAL"; table="$MPM_TABLE_ENDPOINT_TERMINAL"
  elif [[ "$id" == "$MPM_ID_ENDPOINT_SHELL" ]]; then
    path="$MPM_REPO_PATH_ENDPOINT_SHELL"; full="$MPM_FULL_SHA256_ENDPOINT_SHELL"; esha="$MPM_EXEC_SHA256_ENDPOINT_SHELL"
    mode="$MPM_MODE_ENDPOINT_SHELL"; cap="$MPM_MAX_BYTES_ENDPOINT_SHELL"; table="$MPM_TABLE_ENDPOINT_SHELL"
  elif [[ "$id" == "$MPM_ID_WESTY_CAPABILITY_POLICY" ]]; then
    path="$MPM_REPO_PATH_WESTY_CAPABILITY_POLICY"; full="$MPM_FULL_SHA256_WESTY_CAPABILITY_POLICY"; esha="$MPM_EXEC_SHA256_WESTY_CAPABILITY_POLICY"
    mode="$MPM_MODE_WESTY_CAPABILITY_POLICY"; cap="$MPM_MAX_BYTES_WESTY_CAPABILITY_POLICY"; table="$MPM_TABLE_WESTY_CAPABILITY_POLICY"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_PORTAL_ENROLLMENTS"; full="$MPM_FULL_SHA256_CUSTOMER_PORTAL_ENROLLMENTS"; esha="$MPM_EXEC_SHA256_CUSTOMER_PORTAL_ENROLLMENTS"
    mode="$MPM_MODE_CUSTOMER_PORTAL_ENROLLMENTS"; cap="$MPM_MAX_BYTES_CUSTOMER_PORTAL_ENROLLMENTS"; table="$MPM_TABLE_CUSTOMER_PORTAL_ENROLLMENTS"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_DEVICE_OPERATIONS"; full="$MPM_FULL_SHA256_CUSTOMER_DEVICE_OPERATIONS"; esha="$MPM_EXEC_SHA256_CUSTOMER_DEVICE_OPERATIONS"
    mode="$MPM_MODE_CUSTOMER_DEVICE_OPERATIONS"; cap="$MPM_MAX_BYTES_CUSTOMER_DEVICE_OPERATIONS"; table="$MPM_TABLE_CUSTOMER_DEVICE_OPERATIONS"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_WORKSPACE"; full="$MPM_FULL_SHA256_CUSTOMER_WORKSPACE"; esha="$MPM_EXEC_SHA256_CUSTOMER_WORKSPACE"
    mode="$MPM_MODE_CUSTOMER_WORKSPACE"; cap="$MPM_MAX_BYTES_CUSTOMER_WORKSPACE"; table="$MPM_TABLE_CUSTOMER_WORKSPACE"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_SECURITY_ORDERS" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_SECURITY_ORDERS"; full="$MPM_FULL_SHA256_CUSTOMER_SECURITY_ORDERS"; esha="$MPM_EXEC_SHA256_CUSTOMER_SECURITY_ORDERS"
    mode="$MPM_MODE_CUSTOMER_SECURITY_ORDERS"; cap="$MPM_MAX_BYTES_CUSTOMER_SECURITY_ORDERS"; table="$MPM_TABLE_CUSTOMER_SECURITY_ORDERS"
  elif [[ "$id" == "$MPM_ID_REPAIR_RECONCILIATION" ]]; then
    path="$MPM_REPO_PATH_REPAIR_RECONCILIATION"; full="$MPM_FULL_SHA256_REPAIR_RECONCILIATION"; esha="$MPM_EXEC_SHA256_REPAIR_RECONCILIATION"
    mode="$MPM_MODE_REPAIR_RECONCILIATION"; cap="$MPM_MAX_BYTES_REPAIR_RECONCILIATION"; table="$MPM_TABLE_REPAIR_RECONCILIATION"
  elif [[ "$id" == "$MPM_ID_ALERT_IGNORES" ]]; then
    path="$MPM_REPO_PATH_ALERT_IGNORES"; full="$MPM_FULL_SHA256_ALERT_IGNORES"; esha="$MPM_EXEC_SHA256_ALERT_IGNORES"
    mode="$MPM_MODE_ALERT_IGNORES"; cap="$MPM_MAX_BYTES_ALERT_IGNORES"; table="$MPM_TABLE_ALERT_IGNORES"
  elif [[ "$id" == "$MPM_ID_CENTRAL_DEVICES" ]]; then
    path="$MPM_REPO_PATH_CENTRAL_DEVICES"; full="$MPM_FULL_SHA256_CENTRAL_DEVICES"; esha="$MPM_EXEC_SHA256_CENTRAL_DEVICES"
    mode="$MPM_MODE_CENTRAL_DEVICES"; cap="$MPM_MAX_BYTES_CENTRAL_DEVICES"; table="$MPM_TABLE_CENTRAL_DEVICES"
  elif [[ "$id" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" ]]; then
    path="$MPM_REPO_PATH_ANDROID_DEVICE_MANAGEMENT"; full="$MPM_FULL_SHA256_ANDROID_DEVICE_MANAGEMENT"; esha="$MPM_EXEC_SHA256_ANDROID_DEVICE_MANAGEMENT"
    mode="$MPM_MODE_ANDROID_DEVICE_MANAGEMENT"; cap="$MPM_MAX_BYTES_ANDROID_DEVICE_MANAGEMENT"; table="$MPM_TABLE_ANDROID_DEVICE_MANAGEMENT"
  elif [[ "$id" == "$MPM_ID_NATIVE_AGENT_OPERATIONS" ]]; then
    path="$MPM_REPO_PATH_NATIVE_AGENT_OPERATIONS"; full="$MPM_FULL_SHA256_NATIVE_AGENT_OPERATIONS"; esha="$MPM_EXEC_SHA256_NATIVE_AGENT_OPERATIONS"
    mode="$MPM_MODE_NATIVE_AGENT_OPERATIONS"; cap="$MPM_MAX_BYTES_NATIVE_AGENT_OPERATIONS"; table="$MPM_TABLE_NATIVE_AGENT_OPERATIONS"
  elif [[ "$id" == "$MPM_ID_TENANT_BRANDING" ]]; then
    path="$MPM_REPO_PATH_TENANT_BRANDING"; full="$MPM_FULL_SHA256_TENANT_BRANDING"; esha="$MPM_EXEC_SHA256_TENANT_BRANDING"
    mode="$MPM_MODE_TENANT_BRANDING"; cap="$MPM_MAX_BYTES_TENANT_BRANDING"; table="$MPM_TABLE_TENANT_BRANDING"
  elif [[ "$id" == "$MPM_ID_AGENT_UPDATE_POLICY" ]]; then
    path="$MPM_REPO_PATH_AGENT_UPDATE_POLICY"; full="$MPM_FULL_SHA256_AGENT_UPDATE_POLICY"; esha="$MPM_EXEC_SHA256_AGENT_UPDATE_POLICY"
    mode="$MPM_MODE_AGENT_UPDATE_POLICY"; cap="$MPM_MAX_BYTES_AGENT_UPDATE_POLICY"; table="$MPM_TABLE_AGENT_UPDATE_POLICY"
  elif [[ "$id" == "$MPM_ID_ANDROID_DEVICE_OPERATIONS" ]]; then
    path="$MPM_REPO_PATH_ANDROID_DEVICE_OPERATIONS"; full="$MPM_FULL_SHA256_ANDROID_DEVICE_OPERATIONS"; esha="$MPM_EXEC_SHA256_ANDROID_DEVICE_OPERATIONS"
    mode="$MPM_MODE_ANDROID_DEVICE_OPERATIONS"; cap="$MPM_MAX_BYTES_ANDROID_DEVICE_OPERATIONS"; table="$MPM_TABLE_ANDROID_DEVICE_OPERATIONS"
  elif [[ "$id" == "$MPM_ID_UNIFI_NETWORK" ]]; then
    path="$MPM_REPO_PATH_UNIFI_NETWORK"; full="$MPM_FULL_SHA256_UNIFI_NETWORK"; esha="$MPM_EXEC_SHA256_UNIFI_NETWORK"
    mode="$MPM_MODE_UNIFI_NETWORK"; cap="$MPM_MAX_BYTES_UNIFI_NETWORK"; table="$MPM_TABLE_UNIFI_NETWORK"
  elif [[ "$id" == "$MPM_ID_UNIFI_ACCOUNT_SITES" ]]; then
    path="$MPM_REPO_PATH_UNIFI_ACCOUNT_SITES"; full="$MPM_FULL_SHA256_UNIFI_ACCOUNT_SITES"; esha="$MPM_EXEC_SHA256_UNIFI_ACCOUNT_SITES"
    mode="$MPM_MODE_UNIFI_ACCOUNT_SITES"; cap="$MPM_MAX_BYTES_UNIFI_ACCOUNT_SITES"; table="$MPM_TABLE_UNIFI_ACCOUNT_SITES"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_BENEFIT_PROTECTION"; full="$MPM_FULL_SHA256_CUSTOMER_BENEFIT_PROTECTION"; esha="$MPM_EXEC_SHA256_CUSTOMER_BENEFIT_PROTECTION"
    mode="$MPM_MODE_CUSTOMER_BENEFIT_PROTECTION"; cap="$MPM_MAX_BYTES_CUSTOMER_BENEFIT_PROTECTION"; table="$MPM_TABLE_CUSTOMER_BENEFIT_PROTECTION"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"; full="$MPM_FULL_SHA256_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"; esha="$MPM_EXEC_SHA256_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"
    mode="$MPM_MODE_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"; cap="$MPM_MAX_BYTES_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"; table="$MPM_TABLE_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENTS"; full="$MPM_FULL_SHA256_CUSTOMER_PROTECTION_REPLACEMENTS"; esha="$MPM_EXEC_SHA256_CUSTOMER_PROTECTION_REPLACEMENTS"
    mode="$MPM_MODE_CUSTOMER_PROTECTION_REPLACEMENTS"; cap="$MPM_MAX_BYTES_CUSTOMER_PROTECTION_REPLACEMENTS"; table="$MPM_TABLE_CUSTOMER_PROTECTION_REPLACEMENTS"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"; full="$MPM_FULL_SHA256_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"; esha="$MPM_EXEC_SHA256_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"
    mode="$MPM_MODE_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"; cap="$MPM_MAX_BYTES_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"; table="$MPM_TABLE_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"
  elif [[ "$id" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES" ]]; then
    path="$MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"; full="$MPM_FULL_SHA256_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"; esha="$MPM_EXEC_SHA256_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"
    mode="$MPM_MODE_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"; cap="$MPM_MAX_BYTES_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"; table="$MPM_TABLE_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"
  else
    # Every allow-listed id has an EXPLICIT branch above. A trailing catch-all branch used to resolve to
    # the last entry's pins, so adding an id to mpm_is_known_id while forgetting it here would have
    # silently returned a DIFFERENT migration's path + checksums — a package built and verified under the
    # wrong label. Fail closed instead.
    mp_die "migration id has no pinned fields: refused"
  fi
  case "$field" in
    path)         printf '%s\n' "$path" ;;
    full_sha256)  printf '%s\n' "$full" ;;
    exec_sha256)  printf '%s\n' "$esha" ;;
    mode)         printf '%s\n' "$mode" ;;
    max_bytes)    printf '%s\n' "$cap" ;;
    table)        printf '%s\n' "$table" ;;
    *)            mp_die "unknown migration field: refused" ;;
  esac
}

# mpm_migration_entry_ok <member-name> — archive-entry allow-list for the migration PACKAGE. Only the two
# scaffold directories (migration/, manifests/) and the expected files (ONE pinned migration basename under
# migration/, and manifests/migration-metadata.json). The allow-list contains exactly the pinned basenames
# of the catalog entries; which one a package actually carries is pinned down per-id afterwards (the runner
# maps the extracted basename back to its catalog id and verifies that id's pins). Rejects
# absolute/traversal/backslash/unexpected names — a fail-closed drop-in for mp_inspect_and_extract_archive's
# entry validator.
mpm_migration_entry_ok() {
  local n="$1" isdir=0 basemanagedproviders base4 base8 base61c base61cje base7t2 base7t6 baseprov baseonboard basepatch basesnmp basesnmpclient basesnmphealth basesnmpalerts basesnmpinterfaces basesnmplldp basesnmpifh basesnmpnrules baseselfhealing basecatalogprovenance basecommunity basemineindex basesmarteralerts basemanagedcustomer basewestyfailure basewestydiag basewestydiagfollowups basewestyworkflows basebitdefenderdeploy
  local basebusinesssignups
  basebusinesssignups="$(basename "$MPM_REPO_PATH_BUSINESS_SIGNUPS")"
  basemanagedproviders="$(basename "$MPM_REPO_PATH_MANAGED_PROVIDERS")"
  base4="$(basename "$MPM_REPO_PATH_PHASE4A4")"
  base8="$(basename "$MPM_REPO_PATH_PHASE4A8")"
  base61c="$(basename "$MPM_REPO_PATH_PHASE6_1C")"
  base61cje="$(basename "$MPM_REPO_PATH_PHASE6_1C_JE")"
  base7t2="$(basename "$MPM_REPO_PATH_PHASE7_T2")"
  base7t6="$(basename "$MPM_REPO_PATH_PHASE7_T6")"
  baseprov="$(basename "$MPM_REPO_PATH_TENANT_PROVISION")"
  baseonboard="$(basename "$MPM_REPO_PATH_ONBOARDING_TUTORIAL")"
  basepatch="$(basename "$MPM_REPO_PATH_PHASE3_PATCHING")"
  basesnmp="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP")"
  basesnmpclient="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_CLIENT")"
  basesnmphealth="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_HEALTH")"
  basesnmpalerts="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_ALERTS")"
  basesnmpinterfaces="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_INTERFACES")"
  basesnmplldp="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_LLDP")"
  basesnmpifh="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_IFH")"
  basesnmpnrules="$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_NRULES")"
  baseselfhealing="$(basename "$MPM_REPO_PATH_SELF_HEALING_V2")"
  basecatalogprovenance="$(basename "$MPM_REPO_PATH_SCRIPT_CATALOG_PROVENANCE")"
  basecommunity="$(basename "$MPM_REPO_PATH_SCRIPT_COMMUNITY_FOUNDATION")"
  basemineindex="$(basename "$MPM_REPO_PATH_SCRIPT_COMMUNITY_MINE_INDEX")"
  basesmarteralerts="$(basename "$MPM_REPO_PATH_SMARTER_ALERTS")"
  basemanagedcustomer="$(basename "$MPM_REPO_PATH_MANAGED_CUSTOMER_OUTBOX")"
  basemanagedcustomeridentity="$(basename "$MPM_REPO_PATH_MANAGED_CUSTOMER_IDENTITY_OUTBOX")"
  basewestyfailure="$(basename "$MPM_REPO_PATH_WESTY_FAILURE_OUTBOX")"
  basewestydiag="$(basename "$MPM_REPO_PATH_WESTY_DIAGNOSTICS")"
  basewestydiagfollowups="$(basename "$MPM_REPO_PATH_WESTY_DIAG_FOLLOWUPS")"
  basewestyworkflows="$(basename "$MPM_REPO_PATH_WESTY_ALERT_WORKFLOWS")"
  basebitdefenderdeploy="$(basename "$MPM_REPO_PATH_BITDEFENDER_DEPLOYMENTS")"
  local basebitdefendercustomer
  basebitdefendercustomer="$(basename "$MPM_REPO_PATH_BITDEFENDER_CUSTOMER_DEPLOYMENTS")"
  local baserepair basereconciliation basecentral baseandroid basenativeops baseandroidops
  local basewestyqueue basecustomerenrollments basecustomeroperations basecustomersecurity
  basewestyqueue="$(basename "$MPM_REPO_PATH_WESTY_ALERT_QUEUE")"
  local basewestypolicy
  basewestypolicy="$(basename "$MPM_REPO_PATH_WESTY_CAPABILITY_POLICY")"
  local baseterminal
  baseterminal="$(basename "$MPM_REPO_PATH_ENDPOINT_TERMINAL")"
  local baseshell
  baseshell="$(basename "$MPM_REPO_PATH_ENDPOINT_SHELL")"
  local basedesktop
  basedesktop="$(basename "$MPM_REPO_PATH_DESKTOP_SESSIONS")"
  basecustomerenrollments="$(basename "$MPM_REPO_PATH_CUSTOMER_PORTAL_ENROLLMENTS")"
  basecustomeroperations="$(basename "$MPM_REPO_PATH_CUSTOMER_DEVICE_OPERATIONS")"
  local basecustomerworkspace
  basecustomerworkspace="$(basename "$MPM_REPO_PATH_CUSTOMER_WORKSPACE")"
  basecustomersecurity="$(basename "$MPM_REPO_PATH_CUSTOMER_SECURITY_ORDERS")"
  baserepair="$(basename "$MPM_REPO_PATH_REPAIR_EXECUTION")"
  basereconciliation="$(basename "$MPM_REPO_PATH_REPAIR_RECONCILIATION")"
  local baseignores
  baseignores="$(basename "$MPM_REPO_PATH_ALERT_IGNORES")"
  basecentral="$(basename "$MPM_REPO_PATH_CENTRAL_DEVICES")"
  baseandroid="$(basename "$MPM_REPO_PATH_ANDROID_DEVICE_MANAGEMENT")"
  local basebranding
  basebranding="$(basename "$MPM_REPO_PATH_TENANT_BRANDING")"
  local baseupdatepolicy
  baseupdatepolicy="$(basename "$MPM_REPO_PATH_AGENT_UPDATE_POLICY")"
  basenativeops="$(basename "$MPM_REPO_PATH_NATIVE_AGENT_OPERATIONS")"
  baseandroidops="$(basename "$MPM_REPO_PATH_ANDROID_DEVICE_OPERATIONS")"
  local baseunifi baseunifiaccount
  baseunifi="$(basename "$MPM_REPO_PATH_UNIFI_NETWORK")"
  baseunifiaccount="$(basename "$MPM_REPO_PATH_UNIFI_ACCOUNT_SITES")"
  local basebenefitprotection baseorderassociations
  basebenefitprotection="$(basename "$MPM_REPO_PATH_CUSTOMER_BENEFIT_PROTECTION")"
  baseorderassociations="$(basename "$MPM_REPO_PATH_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS")"
  local baseprotectionreplacements
  baseprotectionreplacements="$(basename "$MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENTS")"
  local baseemployeeattributions
  baseemployeeattributions="$(basename "$MPM_REPO_PATH_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS")"
  local basereplacementprepares
  basereplacementprepares="$(basename "$MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES")"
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
    migration/*) [[ "$n" == "migration/$basebusinesssignups" || "$n" == "migration/$basemanagedproviders" || "$n" == "migration/$base4" || "$n" == "migration/$base8" || "$n" == "migration/$base61c" || "$n" == "migration/$base61cje" || "$n" == "migration/$base7t2" || "$n" == "migration/$base7t6" || "$n" == "migration/$baseprov" || "$n" == "migration/$baseonboard" || "$n" == "migration/$basepatch" || "$n" == "migration/$basesnmp" || "$n" == "migration/$basesnmpclient" || "$n" == "migration/$basesnmphealth" || "$n" == "migration/$basesnmpalerts" || "$n" == "migration/$basesnmpinterfaces" || "$n" == "migration/$basesnmplldp" || "$n" == "migration/$basesnmpifh" || "$n" == "migration/$basesnmpnrules" || "$n" == "migration/$baseselfhealing" || "$n" == "migration/$basecatalogprovenance" || "$n" == "migration/$basecommunity" || "$n" == "migration/$basemineindex" || "$n" == "migration/$basesmarteralerts" || "$n" == "migration/$basemanagedcustomer" || "$n" == "migration/$basemanagedcustomeridentity" || "$n" == "migration/$basewestyfailure" || "$n" == "migration/$basewestydiag" || "$n" == "migration/$basewestydiagfollowups" || "$n" == "migration/$basewestyworkflows" || "$n" == "migration/$basebitdefenderdeploy" || "$n" == "migration/$basebitdefendercustomer" || "$n" == "migration/$baserepair" || "$n" == "migration/$basewestyqueue" || "$n" == "migration/$basewestypolicy" || "$n" == "migration/$baseterminal" || "$n" == "migration/$baseshell" || "$n" == "migration/$basedesktop" || "$n" == "migration/$basecustomerenrollments" || "$n" == "migration/$basecustomeroperations" || "$n" == "migration/$basecustomerworkspace" || "$n" == "migration/$basecustomersecurity" || "$n" == "migration/$basereconciliation" || "$n" == "migration/$baseignores" || "$n" == "migration/$basecentral" || "$n" == "migration/$baseandroid" || "$n" == "migration/$basenativeops" || "$n" == "migration/$baseupdatepolicy" || "$n" == "migration/$baseandroidops" || "$n" == "migration/$baseunifi" || "$n" == "migration/$baseunifiaccount" || "$n" == "migration/$basebranding" || "$n" == "migration/$basebenefitprotection" || "$n" == "migration/$baseorderassociations" || "$n" == "migration/$baseprotectionreplacements" || "$n" == "migration/$baseemployeeattributions" || "$n" == "migration/$basereplacementprepares" ]] && return 0; return 1 ;;
    *) return 1 ;;
  esac
}

# mpm_id_for_basename <basename> — resolve a pinned migration basename back to its catalog id (the fixed
# reverse mapping; prints nothing and fails for anything else).
mpm_id_for_basename() {
  local b="${1:?basename required}"
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_MANAGED_PROVIDERS")" ]]; then printf '%s\n' "$MPM_ID_MANAGED_PROVIDERS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_BUSINESS_SIGNUPS")" ]]; then printf '%s\n' "$MPM_ID_BUSINESS_SIGNUPS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE4A4")" ]]; then printf '%s\n' "$MPM_ID_PHASE4A4"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE4A8")" ]]; then printf '%s\n' "$MPM_ID_PHASE4A8"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE6_1C")" ]]; then printf '%s\n' "$MPM_ID_PHASE6_1C"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE6_1C_JE")" ]]; then printf '%s\n' "$MPM_ID_PHASE6_1C_JE"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_T2")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_T2"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_T6")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_T6"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_TENANT_PROVISION")" ]]; then printf '%s\n' "$MPM_ID_TENANT_PROVISION"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_ONBOARDING_TUTORIAL")" ]]; then printf '%s\n' "$MPM_ID_ONBOARDING_TUTORIAL"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE3_PATCHING")" ]]; then printf '%s\n' "$MPM_ID_PHASE3_PATCHING"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_CLIENT")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_CLIENT"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_HEALTH")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_HEALTH"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_ALERTS")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_ALERTS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_INTERFACES")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_INTERFACES"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_LLDP")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_LLDP"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_IFH")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_IFH"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_PHASE7_3_SNMP_NRULES")" ]]; then printf '%s\n' "$MPM_ID_PHASE7_3_SNMP_NRULES"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_SELF_HEALING_V2")" ]]; then printf '%s\n' "$MPM_ID_SELF_HEALING_V2"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_SCRIPT_CATALOG_PROVENANCE")" ]]; then printf '%s\n' "$MPM_ID_SCRIPT_CATALOG_PROVENANCE"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_SCRIPT_COMMUNITY_FOUNDATION")" ]]; then printf '%s\n' "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_SCRIPT_COMMUNITY_MINE_INDEX")" ]]; then printf '%s\n' "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_SMARTER_ALERTS")" ]]; then printf '%s\n' "$MPM_ID_SMARTER_ALERTS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_MANAGED_CUSTOMER_OUTBOX")" ]]; then printf '%s\n' "$MPM_ID_MANAGED_CUSTOMER_OUTBOX"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_MANAGED_CUSTOMER_IDENTITY_OUTBOX")" ]]; then printf '%s\n' "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_WESTY_FAILURE_OUTBOX")" ]]; then printf '%s\n' "$MPM_ID_WESTY_FAILURE_OUTBOX"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_WESTY_DIAGNOSTICS")" ]]; then printf '%s\n' "$MPM_ID_WESTY_DIAGNOSTICS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_WESTY_DIAG_FOLLOWUPS")" ]]; then printf '%s\n' "$MPM_ID_WESTY_DIAG_FOLLOWUPS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_WESTY_ALERT_WORKFLOWS")" ]]; then printf '%s\n' "$MPM_ID_WESTY_ALERT_WORKFLOWS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_BITDEFENDER_DEPLOYMENTS")" ]]; then printf '%s\n' "$MPM_ID_BITDEFENDER_DEPLOYMENTS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_BITDEFENDER_CUSTOMER_DEPLOYMENTS")" ]]; then printf '%s\n' "$MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_REPAIR_EXECUTION")" ]]; then printf '%s\n' "$MPM_ID_REPAIR_EXECUTION"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_WESTY_ALERT_QUEUE")" ]]; then printf '%s\n' "$MPM_ID_WESTY_ALERT_QUEUE"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_WESTY_CAPABILITY_POLICY")" ]]; then printf '%s\n' "$MPM_ID_WESTY_CAPABILITY_POLICY"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_DESKTOP_SESSIONS")" ]]; then printf '%s\n' "$MPM_ID_DESKTOP_SESSIONS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_ENDPOINT_TERMINAL")" ]]; then printf '%s\n' "$MPM_ID_ENDPOINT_TERMINAL"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_ENDPOINT_SHELL")" ]]; then printf '%s\n' "$MPM_ID_ENDPOINT_SHELL"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_PORTAL_ENROLLMENTS")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_DEVICE_OPERATIONS")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_WORKSPACE")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_WORKSPACE"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_SECURITY_ORDERS")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_SECURITY_ORDERS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_REPAIR_RECONCILIATION")" ]]; then printf '%s\n' "$MPM_ID_REPAIR_RECONCILIATION"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_ALERT_IGNORES")" ]]; then printf '%s\n' "$MPM_ID_ALERT_IGNORES"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CENTRAL_DEVICES")" ]]; then printf '%s\n' "$MPM_ID_CENTRAL_DEVICES"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_ANDROID_DEVICE_MANAGEMENT")" ]]; then printf '%s\n' "$MPM_ID_ANDROID_DEVICE_MANAGEMENT"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_NATIVE_AGENT_OPERATIONS")" ]]; then printf '%s\n' "$MPM_ID_NATIVE_AGENT_OPERATIONS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_TENANT_BRANDING")" ]]; then printf '%s\n' "$MPM_ID_TENANT_BRANDING"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_AGENT_UPDATE_POLICY")" ]]; then printf '%s\n' "$MPM_ID_AGENT_UPDATE_POLICY"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_ANDROID_DEVICE_OPERATIONS")" ]]; then printf '%s\n' "$MPM_ID_ANDROID_DEVICE_OPERATIONS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_UNIFI_NETWORK")" ]]; then printf '%s\n' "$MPM_ID_UNIFI_NETWORK"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_UNIFI_ACCOUNT_SITES")" ]]; then printf '%s\n' "$MPM_ID_UNIFI_ACCOUNT_SITES"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_BENEFIT_PROTECTION")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENTS")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS"; return 0; fi
  if [[ "$b" == "$(basename "$MPM_REPO_PATH_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES")" ]]; then printf '%s\n' "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"; return 0; fi

  return 1
}

# mpm_exec_section <file> — print the file's executable section (from the first `SET NAMES utf8mb4;` to EOF).
# Prints nothing (and the caller's sha compare fails closed) if the marker is absent.
mpm_exec_section() {
  local file="${1:?file required}"
  # Keep the reviewed one-ALTER workspace blob byte-identical; other catalog markers stay frozen.
  if [[ "${2:-}" == "$MPM_ID_CUSTOMER_WORKSPACE" ]]; then
    awk 'f{print} /^ALTER TABLE customer_device_operations$/{if(!f){f=1;print}}' "$file"
  else
  awk 'f{print} /^SET NAMES utf8mb4;/{if(!f){f=1;print}}' "$file"
  fi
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
  if [[ "$id" == "$MPM_ID_SELF_HEALING_V2" && "$size" != "$MPM_SIZE_BYTES_SELF_HEALING_V2" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_SELF_HEALING_V2}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_SCRIPT_CATALOG_PROVENANCE" && "$size" != "$MPM_SIZE_BYTES_SCRIPT_CATALOG_PROVENANCE" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_SCRIPT_CATALOG_PROVENANCE}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" && "$size" != "$MPM_SIZE_BYTES_SCRIPT_COMMUNITY_FOUNDATION" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_SCRIPT_COMMUNITY_FOUNDATION}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" && "$size" != "$MPM_SIZE_BYTES_SCRIPT_COMMUNITY_MINE_INDEX" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_SCRIPT_COMMUNITY_MINE_INDEX}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_MANAGED_CUSTOMER_OUTBOX" && "$size" != "$MPM_SIZE_BYTES_MANAGED_CUSTOMER_OUTBOX" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_MANAGED_CUSTOMER_OUTBOX}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX" && "$size" != "$MPM_SIZE_BYTES_MANAGED_CUSTOMER_IDENTITY_OUTBOX" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_MANAGED_CUSTOMER_IDENTITY_OUTBOX}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_WESTY_FAILURE_OUTBOX" && "$size" != "$MPM_SIZE_BYTES_WESTY_FAILURE_OUTBOX" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_WESTY_FAILURE_OUTBOX}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_WESTY_DIAGNOSTICS" && "$size" != "$MPM_SIZE_BYTES_WESTY_DIAGNOSTICS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_WESTY_DIAGNOSTICS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" && "$size" != "$MPM_SIZE_BYTES_WESTY_DIAG_FOLLOWUPS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_WESTY_DIAG_FOLLOWUPS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" && "$size" != "$MPM_SIZE_BYTES_WESTY_ALERT_WORKFLOWS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_WESTY_ALERT_WORKFLOWS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_BITDEFENDER_DEPLOYMENTS" && "$size" != "$MPM_SIZE_BYTES_BITDEFENDER_DEPLOYMENTS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_BITDEFENDER_DEPLOYMENTS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS" && "$size" != "$MPM_SIZE_BYTES_BITDEFENDER_CUSTOMER_DEPLOYMENTS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_BITDEFENDER_CUSTOMER_DEPLOYMENTS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_REPAIR_EXECUTION" && "$size" != "$MPM_SIZE_BYTES_REPAIR_EXECUTION" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_REPAIR_EXECUTION}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_WESTY_ALERT_QUEUE" && "$size" != "$MPM_SIZE_BYTES_WESTY_ALERT_QUEUE" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_WESTY_ALERT_QUEUE}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_WESTY_CAPABILITY_POLICY" && "$size" != "$MPM_SIZE_BYTES_WESTY_CAPABILITY_POLICY" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_WESTY_CAPABILITY_POLICY}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_DESKTOP_SESSIONS" && "$size" != "$MPM_SIZE_BYTES_DESKTOP_SESSIONS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_DESKTOP_SESSIONS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_ENDPOINT_TERMINAL" && "$size" != "$MPM_SIZE_BYTES_ENDPOINT_TERMINAL" ]]; then
    mp_die "terminal v2 payload size mismatch: refused"
  fi
  if [[ "$id" == "$MPM_ID_ENDPOINT_SHELL" && "$size" != "$MPM_SIZE_BYTES_ENDPOINT_SHELL" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_ENDPOINT_SHELL}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_PORTAL_ENROLLMENTS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_PORTAL_ENROLLMENTS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_DEVICE_OPERATIONS" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_DEVICE_OPERATIONS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_DEVICE_OPERATIONS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_SECURITY_ORDERS" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_SECURITY_ORDERS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_SECURITY_ORDERS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_BENEFIT_PROTECTION" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_BENEFIT_PROTECTION" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_BENEFIT_PROTECTION}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_PROTECTION_REPLACEMENTS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_PROTECTION_REPLACEMENTS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_REPAIR_RECONCILIATION" && "$size" != "$MPM_SIZE_BYTES_REPAIR_RECONCILIATION" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_REPAIR_RECONCILIATION}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_ALERT_IGNORES" && "$size" != "$MPM_SIZE_BYTES_ALERT_IGNORES" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_ALERT_IGNORES}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_CENTRAL_DEVICES" && "$size" != "$MPM_SIZE_BYTES_CENTRAL_DEVICES" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_CENTRAL_DEVICES}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_ANDROID_DEVICE_MANAGEMENT" && "$size" != "$MPM_SIZE_BYTES_ANDROID_DEVICE_MANAGEMENT" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_ANDROID_DEVICE_MANAGEMENT}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_NATIVE_AGENT_OPERATIONS" && "$size" != "$MPM_SIZE_BYTES_NATIVE_AGENT_OPERATIONS" ]]; then
    mp_die "native operations migration payload size mismatch: refused"
  fi
  if [[ "$id" == "$MPM_ID_TENANT_BRANDING" && "$size" != "$MPM_SIZE_BYTES_TENANT_BRANDING" ]]; then
    mp_die "tenant branding payload size mismatch: refused"
  fi
  if [[ "$id" == "$MPM_ID_AGENT_UPDATE_POLICY" && "$size" != "$MPM_SIZE_BYTES_AGENT_UPDATE_POLICY" ]]; then
    mp_die "native operations migration payload size mismatch: refused"
  fi
  if [[ "$id" == "$MPM_ID_ANDROID_DEVICE_OPERATIONS" && "$size" != "$MPM_SIZE_BYTES_ANDROID_DEVICE_OPERATIONS" ]]; then
    mp_die "Android operations migration payload size mismatch: refused"
  fi
  if [[ "$id" == "$MPM_ID_UNIFI_NETWORK" && "$size" != "$MPM_SIZE_BYTES_UNIFI_NETWORK" ]]; then
    mp_die "UniFi Network migration payload size mismatch: refused"
  fi
  if [[ "$id" == "$MPM_ID_UNIFI_ACCOUNT_SITES" && "$size" != "$MPM_SIZE_BYTES_UNIFI_ACCOUNT_SITES" ]]; then
    mp_die "UniFi account sites migration payload size mismatch: refused"
  fi

  if [[ "$id" == "$MPM_ID_MANAGED_PROVIDERS" && "$size" != "$MPM_SIZE_BYTES_MANAGED_PROVIDERS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_MANAGED_PROVIDERS}-byte blob: refused"
  fi
  if [[ "$id" == "$MPM_ID_BUSINESS_SIGNUPS" && "$size" != "$MPM_SIZE_BYTES_BUSINESS_SIGNUPS" ]]; then
    mp_die "migration payload size does not match the pinned ${MPM_SIZE_BYTES_BUSINESS_SIGNUPS}-byte blob: refused"
  fi

  if [[ "$id" == "$MPM_ID_CUSTOMER_WORKSPACE" && "$size" != "$MPM_SIZE_BYTES_CUSTOMER_WORKSPACE" ]]; then
    mp_die "workspace migration payload size mismatch: refused"
  fi

  local want_full got_full want_exec got_exec
  want_full="$(mpm_field "$id" full_sha256)"
  got_full="$(mp_sha256 "$file")"
  [[ "$got_full" == "$want_full" ]] || mp_die "migration payload full checksum mismatch: refused"

  want_exec="$(mpm_field "$id" exec_sha256)"
  got_exec="$(mpm_exec_section "$file" "$id" | mp_sha256 /dev/stdin)"
  [[ "$got_exec" == "$want_exec" ]] || mp_die "migration payload executable-section checksum mismatch: refused"

  return 0
}
