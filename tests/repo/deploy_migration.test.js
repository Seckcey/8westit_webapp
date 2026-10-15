'use strict';

/**
 * PHASE 4A.4 — PROTECTED MIGRATION MECHANISM guard (test-only). Runs in CI via
 * `node --test "tests/repo/*.test.js"`. It proves, without a database, a network, production, or Mission
 * Control:
 *
 *   1. every hermetic migration scenario passes (package build/verify, extraction allow-list, manifest
 *      validation, backup-defaults, apply+verify, receipt, idempotent retry, failed-backup abort,
 *      checksum-mismatch refusal, unexpected-existing-table refusal, tenant-provisioning DDL/receipt
 *      crash recovery with a verified pre-DDL intent, no credential leak);
 *   2. there is NO DRIFT between the migration file, the shell catalog pins, and the PHP applier pins;
 *   3. the mechanism is a FIXED thirty-six-id selection (phase4a4_approval_table + phase4a8_assistant_enum +
 *      phase6_1c_isolation + phase6_1c_jobs_enum + phase7_t2_tenancy + phase7_t6_tenant_settings +
 *      tenant_provision_requests + onboarding_tutorial_state + phase3_recurring_patching +
 *      phase7_3_snmp_foundation + phase7_3_snmp_client_secrets + phase7_3_snmp_health_monitoring +
 *      phase7_3_snmp_network_alerts + phase7_3_snmp_interfaces + phase7_3_snmp_lldp_topology +
 *      phase7_3_snmp_interface_history + phase7_3_snmp_network_rules + self_healing_v2 +
 *      script_catalog_provenance + script_community_foundation + script_community_mine_index +
 *      smarter_alerts_v1 + managed_customer_outbox + managed_customer_identity_outbox + westy_failure_outbox +
 *      westy_diagnostics + westy_diag_followups + android_device_management) with a
 *      DISTINCT confirmation phrase per id and no arbitrary SQL / path / command / database input, and
 *      never prints credentials.
 */

const test = require('node:test');
const { selected } = require('../../tools/ci/plan');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }
function sha256(buf) { return crypto.createHash('sha256').update(buf).digest('hex'); }

const MIG_REL = 'portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql';
const PIN_FULL = '9508a1c2c2b818dca02e46443fbebdf5f407de25aa4dd6eb6c3adcecb4413f3c';
const PIN_EXEC = 'e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b';
const MIG8_REL = 'portal/db/migrations/2026-07-27_phase4a8_assistant_approval.sql';
const PIN8_FULL = '5116c5add39fe5c5e97ca855351ba0636f4c9339b40dddf36bb48fb6fdf4a0e5';
const PIN8_EXEC = 'fa771691e56782a312253644a43df6c385d4cb39067902559fddb0365ae3a119';
const MIG61C_REL = 'portal/db/migrations/2026-07-31_phase6_1c_isolation.sql';
const PIN61C_FULL = '9615add7ff0bc7484d8657a1bf07aeeadd46630c13fff114ed53c083445fb951';
const PIN61C_EXEC = 'd870b1d3735e330fe1710302accaedc133c84d1016a530987def736fb20072c1';
const MIGJE_REL = 'portal/db/migrations/2026-08-01_phase6_1c_jobs_enum.sql';
const PINJE_FULL = '728fa862e4fdceacb27dadaac55dd4c31ddd76d116e471d9483912b9084d69be';
const PINJE_EXEC = '0ee18e1d6d6c2f5ea12e392c73d3d7e0cc04f4f22a4aa6b38b279558c7ea692e';
const MIG7T2_REL = 'portal/db/migrations/2026-08-10_phase7_t2_tenancy.sql';
const PIN7T2_FULL = '6cefe8f8cf0583a04fd99b10a374de594235f90fde9c832adf6f753129f14272';
const PIN7T2_EXEC = 'b88998726a23bd4824f5e64415f8bc7b4b2325226d1663e12c6e9b4f4cd48e1c';
const MIG7T6_REL = 'portal/db/migrations/2026-08-10_phase7_t6_tenant_settings.sql';
const PIN7T6_FULL = 'd41e48c6c8eb98733fe672463d20bf3701cdf75e4aebcfbd90039e2f2b12112c';
const PIN7T6_EXEC = '519d7e9fa3e84dbfa52ee1df0f8bc0c0e311fa2ab7448a0560b8f89ca6ba61ba';
const MIGPROV_REL = 'portal/db/migrations/2026-08-10_tenant_provision_requests.sql';
const PINPROV_FULL = '3dc635ed4fa93db2d444677513733b7d31f8a53bb971ff8b59e6626d2aa2d566';
const PINPROV_EXEC = 'd7a594f691123ca86739611c3f3819afddab29d01f619a6dd3c6c193cf39e029';
const MIGPATCH_REL = 'portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql';
const PINPATCH_FULL = 'e152e81fec1898f6d1255939f63bf3a9c85faf902ab75cf0cb084db5bfa44837';
const PINPATCH_EXEC = '243d5d1fe69f5c3b4c31663ad14e062ffa5f69b32dcc8b6d116914d3283f2f82';
const MIGSNMP_REL = 'portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql';
const PINSNMP_FULL = 'fdab0bce7aa617b9b0363afcb3ab4cd5322d777b628b224298977c8300c6ebb6';
const PINSNMP_EXEC = 'f0509656b08e0bbc790b40c37a7a0b46eb53bdf5f414bcd66ecd2dade91344b3';
const MIGSNMPCLIENT_REL = 'portal/db/migrations/2026-08-13_phase7_3_snmp_client_secrets.sql';
const PINSNMPCLIENT_FULL = 'bf799d359ed5d634d4333bfc1705b286f54b386352149ef5b071f4063f24e1c8';
const PINSNMPCLIENT_EXEC = '7613c1bf6031cecae4ef81fd802be1519c317f36be2f6d16dde2a90763244dcd';
const MIGSNMPHEALTH_REL = 'portal/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql';
const PINSNMPHEALTH_FULL = '7447276990f6231fbd203fa3963745ce2a0c0cc59b46dd31b4e4927232822bea';
const PINSNMPHEALTH_EXEC = '210011bb52be491bdb58378cfa21f121cb1f22692517f09294b2a74334581556';
const MIGSNMPALERTS_REL = 'portal/db/migrations/2026-08-14_phase7_3_snmp_network_alerts.sql';
const PINSNMPALERTS_FULL = 'd648dda4bfb60b0bd1e83bb5aad3a5b06d64cb4ac7563bfb73236b293db6086d';
const PINSNMPALERTS_EXEC = '34441fd1e04813419377f44d14b2377018f8f002b9df3f48c182ff2045144135';
const MIGSNMPINTERFACES_REL = 'portal/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql';
const PINSNMPINTERFACES_FULL = 'dd0007a242e62e44599ecb233e324cf4daed1a1f8e0cebf1e12af975be1c91f0';
const PINSNMPINTERFACES_EXEC = 'c5409d4eb870940d9d1cd61f52de1246b8f022fd9c9c72c58e312f0aa6870d5d';
const MIGSNMPLLDP_REL = 'portal/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql';
const PINSNMPLLDP_FULL = 'd98e432be2e0135d2f92adf33e7a5f3353f3ee3f59917dfc547328b3b771e474';
const PINSNMPLLDP_EXEC = 'fe023df4dea0ecdaa61b9a2a112100ef23dc1758b050ee922bb18243ceecaf3e';
const MIGSNMPIFH_REL = 'portal/db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql';
const PINSNMPIFH_FULL = 'd05c35c4a7d474b832b81affad1a16f581f3a5ac15f491cebe7c6077d6c7a1da';
const PINSNMPIFH_EXEC = '8dff1f3c230dd2b0ff338407242f788bb242b2d40629e68dab0654b5131fa359';
const MIGSNMPNRULES_REL = 'portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql';
const PINSNMPNRULES_FULL = '312a59743b9f51dd4ae6fd29649f8cf5b50d8e5fb3a1809ff09b9abee83a457a';
const PINSNMPNRULES_EXEC = '8cebee6b62f552a2c7c78e9f788555aa0884bebe16691b9e711b923751b53b9e';
const MIGSELFHEALINGV2_REL = 'portal/db/migrations/2026-08-21_self_healing_v2.sql';
const PINSELFHEALINGV2_FULL = '95ff13edced5d729dbe1b6d8f2ee0c19a53472ff4f68c0e64cd56e92e4f80a6f';
const PINSELFHEALINGV2_EXEC = '59ed10ce30a28518e0293e05d114f0ead2808d384392225c8844005ef7775853';
const PINSELFHEALINGV2_SIZE = 7408;
const MIGCATALOGPROVENANCE_REL = 'portal/db/migrations/2026-08-21_script_catalog_provenance.sql';
const PINCATALOGPROVENANCE_FULL = '740135dfc58fd0d394a31e165c2d5e25b24ad4ea9a1ea12f6eeb1639e17794a0';
const PINCATALOGPROVENANCE_EXEC = 'c53b81f0f8edf4c8b3cc5ff3e285ac532140901f95aea26942f7b3e3d20273f4';
const PINCATALOGPROVENANCE_SIZE = 1653;
const MIGCOMMUNITYFOUNDATION_REL = 'portal/db/migrations/2026-08-21_script_community_foundation.sql';
const PINCOMMUNITYFOUNDATION_FULL = '5b7aa32a969394b3cd9657d3e7caaa8361a0b8aadaa3111008f0dd39fbcea548';
const PINCOMMUNITYFOUNDATION_EXEC = 'eed7f84f23e0f3b97bbff6042e65ecf28d4a8edfbf9a5457856b44117b909906';
const PINCOMMUNITYFOUNDATION_SIZE = 6952;
const MIGCOMMUNITYMINEINDEX_REL = 'portal/db/migrations/2026-08-21_script_community_mine_index.sql';
const PINCOMMUNITYMINEINDEX_FULL = '8c45b1db95e0fa71807f3cb084fe7edd9a6f0983c5fe3ee099f4082d37eb3b9f';
const PINCOMMUNITYMINEINDEX_EXEC = '6da35bf06b80b6ba51fba5b4376b88ce94851187b8f36c01016c7995389cb4e4';
const PINCOMMUNITYMINEINDEX_SIZE = 802;

const LIBM = readN('tools/deploy/migration_lib.sh');
const PHPA = readN('tools/deploy/apply_phase4a4_migration.php');
const PHPA8 = readN('tools/deploy/apply_phase4a8_migration.php');
const PHPA61C = readN('tools/deploy/apply_phase6_1c_migration.php');
const PHPAJE = readN('tools/deploy/apply_phase6_1c_jobs_enum_migration.php');
const PHPA7T2 = readN('tools/deploy/apply_phase7_t2_tenancy_migration.php');
const PHPA7T6 = readN('tools/deploy/apply_phase7_t6_tenant_settings_migration.php');
const PHPAPROV = readN('tools/deploy/apply_tenant_provision_requests_migration.php');
const PHPAPATCH = readN('tools/deploy/apply_phase3_recurring_patching_migration.php');
const PHPASNMP = readN('tools/deploy/apply_snmp_foundation_migration.php');
const PHPASNMPCLIENT = readN('tools/deploy/apply_snmp_client_secrets_migration.php');
const PHPASNMPHEALTH = readN('tools/deploy/apply_snmp_health_monitoring_migration.php');
const PHPASNMPALERTS = readN('tools/deploy/apply_snmp_network_alerts_migration.php');
const PHPASNMPINTERFACES = readN('tools/deploy/apply_snmp_interfaces_migration.php');
const PHPASNMPLLDP = readN('tools/deploy/apply_snmp_lldp_topology_migration.php');
const PHPASNMPIFH = readN('tools/deploy/apply_snmp_interface_history_migration.php');
const PHPASNMPNRULES = readN('tools/deploy/apply_snmp_network_rules_migration.php');
const PHPASELFHEALINGV2 = readN('tools/deploy/apply_self_healing_v2_migration.php');
const SELFHEALINGV2_CONTRACT = readN('tools/deploy/self_healing_v2_migration_contract.php');
const PHPACATALOGPROVENANCE = readN('tools/deploy/apply_script_catalog_provenance_migration.php');
const CATALOGPROVENANCE_CONTRACT = readN('tools/deploy/script_catalog_provenance_migration_contract.php');
const PHPACOMMUNITYFOUNDATION = readN('tools/deploy/apply_script_community_foundation_migration.php');
const COMMUNITYFOUNDATION_CONTRACT = readN('tools/deploy/script_community_foundation_migration_contract.php');
const PHPACOMMUNITYMINEINDEX = readN('tools/deploy/apply_script_community_mine_index_migration.php');
const COMMUNITYMINEINDEX_CONTRACT = readN('tools/deploy/script_community_mine_index_migration_contract.php');
const REMOTE = readN('tools/deploy/remote_migrate.sh');
const RECEIVER = readN('tools/deploy/receiver.sh');
const CONFIRM = readN('tools/deploy/confirm_migration.sh');
const RUNREMOTE = readN('tools/deploy/run_remote.sh');
const BUILDM = readN('tools/deploy/build_migration.sh');
const MIGRATION_SCENARIOS = readN('tools/deploy/tests/run_migration_scenarios.sh');
const CI = readN('.github/workflows/ci.yml');

/* ── 1. Hermetic scenarios (bash). ───────────────────────────────────────────────────────────────────── */

const SCENARIOS = [
  'snmp_client_audit',
  'snmp_health_audit',
  'snmp_network_alerts_audit',
  'snmp_network_alerts_apply_success',
  'snmp_network_alerts_prefix_resume',
  'snmp_network_alerts_receipt_gap_recovery',
  'snmp_network_alerts_already_applied_retry',
  'snmp_network_alerts_drift_refuses',
  'snmp_interfaces_audit',
  'snmp_interfaces_apply_success',
  'snmp_interfaces_prefix_resume',
  'snmp_interfaces_receipt_gap_recovery',
  'snmp_interfaces_already_applied_retry',
  'snmp_interfaces_drift_refuses',
  'snmp_lldp_audit',
  'snmp_lldp_apply_success',
  'snmp_lldp_prefix_resume',
  'snmp_lldp_receipt_gap_recovery',
  'snmp_lldp_already_applied_retry',
  'snmp_lldp_drift_refuses',
  'snmp_interface_history_audit',
  'snmp_interface_history_apply_success',
  'snmp_interface_history_prefix_resume',
  'snmp_interface_history_receipt_gap_recovery',
  'snmp_interface_history_already_applied_retry',
  'snmp_interface_history_drift_refuses',
  'snmp_network_rules_audit',
  'snmp_network_rules_apply_success',
  'snmp_network_rules_prefix_resume',
  'snmp_network_rules_receipt_gap_recovery',
  'snmp_network_rules_already_applied_retry',
  'snmp_network_rules_drift_refuses',
  'self_healing_v2_bad_archive_refuses',
  'self_healing_v2_hash_mismatch_refuses',
  'self_healing_v2_backup_refuses',
  'self_healing_v2_backup_target_type_collision_refuses',
  'self_healing_v2_apply_success',
  'self_healing_v2_prefix_resume',
  'self_healing_v2_nonempty_prefix_refuses',
  'self_healing_v2_wrong_order_refuses',
  'self_healing_v2_receipt_gap_recovery',
  'self_healing_v2_historical_intent_recovery',
  'self_healing_v2_populated_idempotent_retry',
  'self_healing_v2_historical_target_retry',
  'self_healing_v2_tampered_receipt_backup_refuses',
  'script_catalog_provenance_bad_archive_refuses',
  'script_catalog_provenance_hash_mismatch_refuses',
  'script_catalog_provenance_backup_refuses',
  'script_catalog_provenance_apply_success',
  'script_catalog_provenance_partial_refuses',
  'script_catalog_provenance_receipt_gap_recovery',
  'script_catalog_provenance_populated_without_receipt_refuses',
  'script_catalog_provenance_populated_idempotent_retry',
  'script_catalog_provenance_receipted_drift_refuses',
  'script_catalog_provenance_missing_self_healing_refuses',
  'script_catalog_provenance_drifted_self_healing_refuses',
  'script_catalog_provenance_historical_self_healing_receipt_accepts',
  'script_catalog_provenance_same_second_evidence_survives',
  'script_catalog_provenance_tampered_self_healing_backup_refuses',
  'script_community_foundation_bad_archive_refuses',
  'script_community_foundation_hash_mismatch_refuses',
  'script_community_foundation_backup_refuses',
  'script_community_foundation_audit',
  'script_community_foundation_apply_success',
  'script_community_foundation_s1_resume',
  'script_community_foundation_historical_s1_resume',
  'script_community_foundation_s2_resume',
  'script_community_foundation_wrong_order_refuses',
  'script_community_foundation_nonempty_prefix_refuses',
  'script_community_foundation_reserved_collision_refuses',
  'script_community_foundation_receipt_gap_recovery',
  'script_community_foundation_populated_without_receipt_refuses',
  'script_community_foundation_populated_idempotent_retry',
  'script_community_foundation_receipted_drift_refuses',
  'script_community_foundation_missing_catalog_refuses',
  'script_community_foundation_drifted_catalog_refuses',
  'script_community_mine_index_bad_archive_refuses',
  'script_community_mine_index_hash_mismatch_refuses',
  'script_community_mine_index_audit',
  'script_community_mine_index_missing_foundation_refuses',
  'script_community_mine_index_tampered_foundation_backup_refuses',
  'script_community_mine_index_drifted_foundation_refuses',
  'script_community_mine_index_backup_refuses',
  'script_community_mine_index_apply_success',
  'script_community_mine_index_inconsistent_i1_refuses',
  'script_community_mine_index_populated_without_intent_refuses',
  'script_community_mine_index_populated_receipt_gap_recovery',
  'script_community_mine_index_populated_idempotent_retry',
  'script_community_mine_index_receipted_drift_refuses',
  'managed_customer_outbox_audit',
  'managed_customer_outbox_apply_success',
  'managed_customer_outbox_s1_resume',
  'managed_customer_outbox_receipt_gap_recovery',
  'managed_customer_outbox_populated_without_receipt_refuses',
  'managed_customer_outbox_populated_idempotent_retry',
  'managed_customer_outbox_drift_refuses',
  'managed_customer_identity_outbox_audit',
  'managed_customer_identity_outbox_apply_success',
  'managed_customer_identity_outbox_s1_resume',
  'managed_customer_identity_outbox_populated_without_receipt_refuses',
  'managed_customer_identity_outbox_populated_idempotent_retry',
  'managed_customer_identity_outbox_drift_refuses',
  'westy_failure_outbox_audit',
  'westy_failure_outbox_apply_success',
  'westy_failure_outbox_s1_resume',
  'westy_failure_outbox_populated_without_receipt_refuses',
  'westy_failure_outbox_populated_idempotent_retry',
  'westy_failure_outbox_drift_refuses',
  'westy_diagnostics_audit',
  'westy_diagnostics_apply_success',
  'westy_diagnostics_s1_resume',
  'westy_diagnostics_s2_resume',
  'westy_diagnostics_populated_without_receipt_refuses',
  'westy_diagnostics_populated_idempotent_retry',
  'westy_diagnostics_drift_refuses',
  'westy_diag_followups_audit',
  'westy_diag_followups_apply_success',
  'westy_diag_followups_populated_without_receipt_refuses',
  'westy_diag_followups_populated_idempotent_retry',
  'westy_diag_followups_drift_refuses',
  'migrate_audit',
  'migrate_apply_success',
  'pilot_window_refuses_apply',
  'pilot_stop_marker_refuses_apply',
  'pilot_lock_contention_refuses_apply',
  'pilot_audit_ignores_control_state',
  'failed_backup',
  'checksum_mismatch',
  'unexpected_existing_table',
  'already_applied_retry',
  'apply_verify_fail',
  'no_credential_leak',
  'provision_apply_success',
  'provision_receipt_gap_recovery',
  'provision_missing_intent_refuses',
  'provision_tampered_backup_refuses',
  'provision_drift_refuses',
  'p4a8_audit',
  'p4a8_apply_success',
  'p4a8_requires_4a4_table',
  'p4a8_already_applied_retry',
  'p61c_audit',
  'p61c_apply_success',
  'p61c_partial_apply_recovery',
  'p61c_requires_agents_table',
  'p61c_unexpected_existing_column',
  'p61c_already_applied_retry',
];

for (const scen of SCENARIOS) {
  test(`migration scenario: ${scen}`, { skip: !selected('deploy') && 'migration inputs unchanged' }, (t) => {
    let out;
    try {
      out = execFileSync('bash', ['tools/deploy/tests/run_migration_scenarios.sh', scen],
        { cwd: REPO_ROOT, encoding: 'utf8' });
    } catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('bash is unavailable in CI — migration scenarios must not skip');
        t.skip('bash not available locally');
        return;
      }
      assert.fail(`scenario ${scen} failed:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
    assert.match(out, new RegExp(`MIGRATION SCENARIO ${scen}: PASS`), out);
  });
}

test('managed-customer protected-runner scenarios close every S0/S1/S2/DRIFT evidence path', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == managed_customer_outbox_\* \]\]; then/,
    'every managed-customer scenario must package the in-review migration from a throwaway Git tree');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_managed_customer_outbox\(\)/,
    'managed-customer scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_managed_customer_outbox_intent\(\)/,
    'S1 and receipt-gap recovery must use an identity-bound intent');
  assert.match(MIGRATION_SCENARIOS, /seed_managed_customer_outbox_receipt\(\)/,
    'populated idempotency must use a strong receipt with preserved backup');
  for (const field of [
    'prerequisites_ok',
    'clients_row_count',
    'recovery_state',
    'row_count_is_managed_customer_object_count',
    'adopted_client_count',
    'outbox_row_count',
  ]) assert.ok(MIGRATION_SCENARIOS.includes(`"${field}"`),
    `managed-customer canned introspection must carry ${field}`);
  for (const scenario of [
    'managed_customer_outbox_apply_success',
    'managed_customer_outbox_s1_resume',
    'managed_customer_outbox_receipt_gap_recovery',
    'managed_customer_outbox_populated_without_receipt_refuses',
    'managed_customer_outbox_populated_idempotent_retry',
    'managed_customer_outbox_drift_refuses',
  ]) assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
    `missing protected-runner case for ${scenario}`);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "managed-customer outbox S1 resume created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "managed-customer outbox receipt-gap recovery created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "managed-customer outbox populated retry created a new backup"/);
  assert.match(MIGRATION_SCENARIOS, /managed-customer outbox protected postflight did not verify the strong receipt/,
    'fresh apply must be followed by the same protected no-DDL idempotent invocation');
  assert.match(MIGRATION_SCENARIOS, /managed-customer outbox protected postflight created or replaced evidence/,
    'the protected postflight must prove backup, intent, and receipt counts are unchanged');
});

test('managed-customer identity protected-runner scenarios close every S0/S1/S2/DRIFT evidence path', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == managed_customer_identity_outbox_\* \]\]; then/,
    'every managed-customer identity scenario must package immutable migration bytes in a throwaway Git tree');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_managed_customer_identity_outbox\(\)/,
    'managed-customer identity scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_managed_customer_identity_outbox_receipt\(\)/,
    'populated S2 idempotency must use a strong receipt with its preserved backup');
  for (const field of [
    'prerequisites_ok', 'recovery_state', 'row_count_is_managed_customer_identity_object_count',
    'binding_row_count', 'outbox_row_count',
  ]) assert.ok(MIGRATION_SCENARIOS.includes(`"${field}"`),
    `managed-customer identity canned introspection must carry ${field}`);
  for (const scenario of [
    'managed_customer_identity_outbox_audit',
    'managed_customer_identity_outbox_apply_success',
    'managed_customer_identity_outbox_s1_resume',
    'managed_customer_identity_outbox_populated_without_receipt_refuses',
    'managed_customer_identity_outbox_populated_idempotent_retry',
    'managed_customer_identity_outbox_drift_refuses',
  ]) assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
    `missing protected-runner case for ${scenario}`);
  assert.match(MIGRATION_SCENARIOS, /managed-customer identity outbox S1 resume did not preserve one backup/,
    'the exact empty binding-only S1 state must receive one fresh rollback artifact before resuming');
  assert.match(MIGRATION_SCENARIOS, /managed-customer identity populated retry created a new backup/,
    'receipted populated S2 retry must be strictly no-DDL and no-backup');
});

test('Westy failure protected-runner scenarios close every S0/S1/S2/DRIFT evidence path', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == westy_failure_outbox_\* \]\]; then/,
    'every Westy failure scenario must package immutable migration bytes in a throwaway Git tree');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_westy_failure_outbox\(\)/,
    'Westy failure scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_westy_failure_outbox_receipt\(\)/,
    'populated S2 idempotency must use a strong receipt with a preserved backup');
  for (const field of [
    'prerequisites_ok', 'recovery_state', 'row_count_is_westy_object_count',
    'health_row_count', 'outbox_row_count',
  ]) assert.ok(MIGRATION_SCENARIOS.includes(`"${field}"`),
    `Westy failure canned introspection must carry ${field}`);
  for (const scenario of [
    'westy_failure_outbox_audit',
    'westy_failure_outbox_apply_success',
    'westy_failure_outbox_s1_resume',
    'westy_failure_outbox_populated_without_receipt_refuses',
    'westy_failure_outbox_populated_idempotent_retry',
    'westy_failure_outbox_drift_refuses',
  ]) assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
    `missing protected-runner case for ${scenario}`);
  assert.match(MIGRATION_SCENARIOS, /Westy failure outbox S1 resume did not create one fresh verified backup/,
    'the only partial state must receive a new rollback artifact before the second auto-commit');
  assert.match(MIGRATION_SCENARIOS, /Westy failure outbox populated retry created a new backup/,
    'receipted populated S2 retry must be strictly no-DDL and no-backup');
});

test('Westy diagnostics protected-runner scenarios close every S0/S1/S2/S3/DRIFT evidence path', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == westy_diagnostics_\* \]\]; then/,
    'every Westy diagnostics scenario must package immutable migration bytes in a throwaway Git tree');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_westy_diagnostics\(\)/,
    'Westy diagnostics scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_westy_diagnostics_receipt\(\)/,
    'populated S3 idempotency must use a strong receipt with a preserved backup');
  for (const field of [
    'prerequisites_ok', 'recovery_state', 'row_count_is_westy_diag_object_count',
    'sessions_row_count', 'probes_row_count',
  ]) assert.ok(MIGRATION_SCENARIOS.includes(`"${field}"`),
    `Westy diagnostics canned introspection must carry ${field}`);
  for (const scenario of [
    'westy_diagnostics_audit',
    'westy_diagnostics_apply_success',
    'westy_diagnostics_s1_resume',
    'westy_diagnostics_s2_resume',
    'westy_diagnostics_populated_without_receipt_refuses',
    'westy_diagnostics_populated_idempotent_retry',
    'westy_diagnostics_drift_refuses',
  ]) assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
    `missing protected-runner case for ${scenario}`);
  assert.match(MIGRATION_SCENARIOS, /Westy diagnostics S1 resume did not create one fresh verified backup/,
    'the permission-column checkpoint must receive a new rollback artifact before the second auto-commit');
  assert.match(MIGRATION_SCENARIOS, /Westy diagnostics S2 resume did not create one fresh verified backup/,
    'the empty sessions checkpoint must receive a new rollback artifact before the third auto-commit');
  assert.match(MIGRATION_SCENARIOS, /Westy diagnostics populated retry created a new backup/,
    'receipted populated S3 retry must be strictly no-DDL and no-backup');
});

test('Westy diagnostics follow-ups protected-runner scenarios close every S0/S1/DRIFT evidence path', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == westy_diag_followups_\* \]\]; then/,
    'every Westy diagnostics follow-ups scenario must package immutable migration bytes in a throwaway Git tree');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_westy_diag_followups\(\)/,
    'Westy diagnostics follow-ups scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_westy_diag_followups_receipt\(\)/,
    'populated S1 idempotency must use a strong receipt with a preserved backup');
  for (const field of [
    'prerequisites_ok', 'recovery_state', 'row_count_is_westy_diag_followups_object_count',
    'followups_row_count',
  ]) assert.ok(MIGRATION_SCENARIOS.includes(`"${field}"`),
    `Westy diagnostics follow-ups canned introspection must carry ${field}`);
  for (const scenario of [
    'westy_diag_followups_audit',
    'westy_diag_followups_apply_success',
    'westy_diag_followups_populated_without_receipt_refuses',
    'westy_diag_followups_populated_idempotent_retry',
    'westy_diag_followups_drift_refuses',
  ]) assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
    `missing protected-runner case for ${scenario}`);
  assert.match(MIGRATION_SCENARIOS, /Westy diagnostics follow-ups fresh apply did not preserve exactly one backup/,
    'the single auto-commit must still preserve exactly one verified backup and one intent');
  assert.match(MIGRATION_SCENARIOS, /Westy diagnostics follow-ups populated retry created a new backup/,
    'receipted populated S1 retry must be strictly no-DDL and no-backup');
});

test('SNMP network-alert protected-runner scenarios pin all bounded recovery states', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == snmp_network_alerts_\* \]\]; then/,
    'every network-alert scenario must use the throwaway git-tree package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_snmp_alerts\(\)/,
    'network-alert scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_network_alerts_intent\(\)/,
    'recovery scenarios must use a migration-bound intent helper');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_network_alerts_receipt\(\)/,
    'retry must use a migration-bound strict receipt helper');
  for (const field of [
    'row_count_is_nonempty_table_count',
    'schema_ok',
    'partial_create_ok',
    'present_tables',
    'drift',
  ]) {
    assert.ok(MIGRATION_SCENARIOS.includes(`"${field}"`),
      `network-alert canned introspection must carry ${field}`);
  }
  for (const scenario of [
    'snmp_network_alerts_apply_success',
    'snmp_network_alerts_prefix_resume',
    'snmp_network_alerts_receipt_gap_recovery',
    'snmp_network_alerts_already_applied_retry',
    'snmp_network_alerts_drift_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP network-alert prefix resume created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP network-alert receipt-gap recovery created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP network-alert idempotent retry created a new backup"/);
});

test('SNMP interface protected-runner scenarios pin all bounded recovery states', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == snmp_interfaces_\* \]\]; then/,
    'every interface scenario must use the throwaway git-tree package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_snmp_interfaces\(\)/,
    'interface scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_interfaces_intent\(\)/,
    'interface recovery scenarios must use a migration-bound intent helper');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_interfaces_receipt\(\)/,
    'interface retry must use a migration-bound strict receipt helper');
  for (const scenario of [
    'snmp_interfaces_apply_success',
    'snmp_interfaces_prefix_resume',
    'snmp_interfaces_receipt_gap_recovery',
    'snmp_interfaces_already_applied_retry',
    'snmp_interfaces_drift_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP interfaces prefix resume created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP interfaces receipt-gap recovery created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP interfaces idempotent retry created a new backup"/);
});

test('SNMP LLDP protected-runner scenarios pin all bounded recovery states', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == snmp_lldp_\* \]\]; then/,
    'every LLDP scenario must use the throwaway git-tree package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_snmp_lldp\(\)/,
    'LLDP scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_lldp_intent\(\)/,
    'LLDP recovery scenarios must use a migration-bound intent helper');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_lldp_receipt\(\)/,
    'LLDP retry must use a migration-bound strict receipt helper');
  for (const scenario of [
    'snmp_lldp_apply_success',
    'snmp_lldp_prefix_resume',
    'snmp_lldp_receipt_gap_recovery',
    'snmp_lldp_already_applied_retry',
    'snmp_lldp_drift_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP LLDP prefix resume created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP LLDP receipt-gap recovery created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP LLDP idempotent retry created a new backup"/);
});

test('SNMP interface-history protected-runner scenarios pin all bounded recovery states', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == snmp_interface_history_\* \]\]; then/,
    'every interface-history scenario must use the throwaway git-tree package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_snmp_interface_history\(\)/,
    'interface-history scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_interface_history_intent\(\)/,
    'interface-history recovery scenarios must use a migration-bound intent helper');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_interface_history_receipt\(\)/,
    'interface-history retry must use a migration-bound strict receipt helper');
  for (const scenario of [
    'snmp_interface_history_apply_success',
    'snmp_interface_history_prefix_resume',
    'snmp_interface_history_receipt_gap_recovery',
    'snmp_interface_history_already_applied_retry',
    'snmp_interface_history_drift_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP interface-history prefix resume created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP interface-history receipt-gap recovery created a new backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP interface-history idempotent retry created a new backup"/);
});

test('SNMP network-rule protected-runner scenarios pin all bounded recovery states', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == snmp_network_rules_\* \]\]; then/,
    'every network-rule scenario must use the throwaway git-tree package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_snmp_network_rules\(\)/,
    'network-rule scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_network_rules_intent\(\)/,
    'network-rule recovery scenarios must use a migration-bound intent helper');
  assert.match(MIGRATION_SCENARIOS, /seed_snmp_network_rules_receipt\(\)/,
    'network-rule retry must use a migration-bound strict receipt helper');
  for (const scenario of [
    'snmp_network_rules_apply_success',
    'snmp_network_rules_prefix_resume',
    'snmp_network_rules_receipt_gap_recovery',
    'snmp_network_rules_already_applied_retry',
    'snmp_network_rules_drift_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP network-rule prefix created a backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP network-rule recovery created a backup"/);
  assert.match(MIGRATION_SCENARIOS,
    /"\$before" == "\$after" \]\] \|\| fail "SNMP network-rule retry created a backup"/);
});

/* ── 2. No drift: migration file ⇄ shell catalog ⇄ PHP applier. ──────────────────────────────────────── */

test('Self-Healing v2 protected-runner scenarios pin the full fail-closed two-table lifecycle', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == self_healing_v2_\* \]\]; then/,
    'every Self-Healing v2 scenario must use its immutable-blob package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_self_healing_v2\(\)/,
    'Self-Healing v2 scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_self_healing_v2_intent\(\)/,
    'Self-Healing v2 recovery must use an identity-bound pre-DDL intent');
  assert.match(MIGRATION_SCENARIOS, /seed_self_healing_v2_receipt\(\)/,
    'Self-Healing v2 idempotency must use an identity-bound strict receipt');
  for (const scenario of [
    'self_healing_v2_bad_archive_refuses',
    'self_healing_v2_hash_mismatch_refuses',
    'self_healing_v2_backup_refuses',
    'self_healing_v2_backup_target_type_collision_refuses',
    'self_healing_v2_apply_success',
    'self_healing_v2_prefix_resume',
    'self_healing_v2_nonempty_prefix_refuses',
    'self_healing_v2_wrong_order_refuses',
    'self_healing_v2_receipt_gap_recovery',
    'self_healing_v2_historical_intent_recovery',
    'self_healing_v2_populated_idempotent_retry',
    'self_healing_v2_historical_target_retry',
    'self_healing_v2_tampered_receipt_backup_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS, /Self-Healing v2 prefix resume created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /Self-Healing v2 receipt-gap recovery created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /Self-Healing v2 populated idempotent retry created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /SELF_HEALING_V2_INTRO_WRONG_ORDER=.*"drift":true/,
    'outcomes-first must be represented as non-resumable drift');
  assert.match(MIGRATION_SCENARIOS, /SELF_HEALING_V2_INTRO_PREFIX_POPULATED=.*"row_count":1/,
    'a nonempty pre-receipt prefix must have a bounded refusal fixture');
});

test('script-catalog provenance protected-runner scenarios pin additive no-backfill recovery', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == script_catalog_provenance_\* \]\]; then/,
    'every provenance scenario must use its immutable-blob package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_script_catalog_provenance\(\)/,
    'provenance scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_script_catalog_provenance_intent\(\)/,
    'provenance recovery must use an identity-bound pre-DDL intent');
  assert.match(MIGRATION_SCENARIOS, /seed_script_catalog_provenance_receipt\(\)/,
    'provenance idempotency must use an identity-bound strict receipt');
  for (const scenario of [
    'script_catalog_provenance_bad_archive_refuses',
    'script_catalog_provenance_hash_mismatch_refuses',
    'script_catalog_provenance_backup_refuses',
    'script_catalog_provenance_apply_success',
    'script_catalog_provenance_partial_refuses',
    'script_catalog_provenance_receipt_gap_recovery',
    'script_catalog_provenance_populated_without_receipt_refuses',
    'script_catalog_provenance_populated_idempotent_retry',
    'script_catalog_provenance_receipted_drift_refuses',
    'script_catalog_provenance_missing_self_healing_refuses',
    'script_catalog_provenance_drifted_self_healing_refuses',
    'script_catalog_provenance_historical_self_healing_receipt_accepts',
    'script_catalog_provenance_same_second_evidence_survives',
    'script_catalog_provenance_tampered_self_healing_backup_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS, /provenance receipt-gap recovery created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /provenance populated idempotent retry created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /CATALOG_PROVENANCE_INTRO_PARTIAL=.*"drift":true/,
    'a partial provenance object set must be represented as non-resumable drift');
  assert.match(MIGRATION_SCENARIOS, /CATALOG_PROVENANCE_INTRO_EXACT_POPULATED=.*"row_count":1/,
    'a populated final schema must have a bounded receipt-only fixture');
});

test('script-community foundation protected-runner scenarios pin S1/S2 and receipt-only recovery', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == script_community_foundation_\* \]\]; then/,
    'every community scenario must use its immutable-blob package builder');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_script_community_foundation\(\)/,
    'community scenarios must use their dedicated protected runner');
  assert.match(MIGRATION_SCENARIOS, /seed_script_community_foundation_intent\(\)/,
    'S1/S2 and receipt-gap recovery must use an identity-bound pre-DDL intent');
  assert.match(MIGRATION_SCENARIOS, /seed_script_community_foundation_receipt\(\)/,
    'populated idempotency must use an identity-bound strict receipt');
  for (const scenario of [
    'script_community_foundation_bad_archive_refuses',
    'script_community_foundation_hash_mismatch_refuses',
    'script_community_foundation_backup_refuses',
    'script_community_foundation_audit',
    'script_community_foundation_apply_success',
    'script_community_foundation_s1_resume',
    'script_community_foundation_historical_s1_resume',
    'script_community_foundation_s2_resume',
    'script_community_foundation_wrong_order_refuses',
    'script_community_foundation_nonempty_prefix_refuses',
    'script_community_foundation_reserved_collision_refuses',
    'script_community_foundation_receipt_gap_recovery',
    'script_community_foundation_populated_without_receipt_refuses',
    'script_community_foundation_populated_idempotent_retry',
    'script_community_foundation_receipted_drift_refuses',
    'script_community_foundation_missing_catalog_refuses',
    'script_community_foundation_drifted_catalog_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS, /COMMUNITY_INTRO_S1=.*"recovery_state":"S1".*"row_count":0.*"row_count_is_bounded_surface_presence":true/,
    'S1 must be modeled as the exact empty publications-only prefix');
  assert.match(MIGRATION_SCENARIOS, /COMMUNITY_INTRO_S2=.*"recovery_state":"S2".*"row_count":0.*"row_count_is_bounded_surface_presence":true/,
    'S2 must be modeled as the exact empty publications-plus-withdrawals prefix');
  assert.match(MIGRATION_SCENARIOS, /COMMUNITY_INTRO_DRIFT=.*"recovery_state":"DRIFT".*"drift":true/,
    'wrong-order objects must be represented as non-resumable drift');
  assert.match(MIGRATION_SCENARIOS, /COMMUNITY_INTRO_NONEMPTY_PREFIX=.*"row_count":1.*"drift":true/,
    'a nonempty prefix must have a bounded refusal fixture');
  assert.match(MIGRATION_SCENARIOS, /COMMUNITY_INTRO_RESERVED_COLLISION=.*"reserved_prefix_row_count":1.*"reserved community catalog-key prefix already present before scripts extension"/,
    'a preexisting reserved-key collision must fail before backup');
  const communityFixtureStart = MIGRATION_SCENARIOS.indexOf("COMMUNITY_INTRO_S0='");
  const communityFixtureEnd = MIGRATION_SCENARIOS.indexOf('\n\nSTUB_INTROSPECT=', communityFixtureStart);
  assert.ok(communityFixtureStart >= 0 && communityFixtureEnd > communityFixtureStart,
    'community canned introspection block must remain present');
  const communityFixtures = MIGRATION_SCENARIOS.slice(communityFixtureStart, communityFixtureEnd);
  assert.doesNotMatch(communityFixtures, /row_count_is_community_table_count|present_tables|rows_by_table/,
    'community canned JSON must use the same bounded presence keys as the protected contract');
  assert.match(MIGRATION_SCENARIOS, /script-community foundation S1 resume created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /script-community foundation S2 resume created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /script-community foundation S3 recovery created a new backup/);
  assert.match(MIGRATION_SCENARIOS, /script-community foundation populated retry created a new backup/);
});

test('script-community Mine-index protected-runner scenarios pin populated I0/I1 and no-DDL recovery', () => {
  assert.match(MIGRATION_SCENARIOS, /if \[\[ "\$SCEN" == script_community_mine_index_\* \]\]; then/,
    'every Mine-index scenario must build the exact in-review blob in an isolated Git tree');
  assert.match(MIGRATION_SCENARIOS, /run_migrate_script_community_mine_index\(\)/,
    'Mine-index scenarios must use their dedicated selected-id runner');
  assert.match(MIGRATION_SCENARIOS, /seed_script_community_mine_index_intent\(\)/,
    'populated I1 receipt-gap recovery must use an identity-bound pre-DDL intent');
  assert.match(MIGRATION_SCENARIOS, /seed_script_community_mine_index_receipt\(\)/,
    'populated I1 idempotency must use an identity-bound strict receipt');
  assert.match(MIGRATION_SCENARIOS,
    /seed_script_community_mine_index_prerequisites\(\)[\s\S]*seed_script_community_foundation_receipt "\$MINE_INDEX_TARGET"/,
    'every selected Mine-index apply must be able to seed its strong foundation receipt and backup');
  for (const scenario of [
    'script_community_mine_index_bad_archive_refuses',
    'script_community_mine_index_hash_mismatch_refuses',
    'script_community_mine_index_audit',
    'script_community_mine_index_missing_foundation_refuses',
    'script_community_mine_index_tampered_foundation_backup_refuses',
    'script_community_mine_index_drifted_foundation_refuses',
    'script_community_mine_index_backup_refuses',
    'script_community_mine_index_apply_success',
    'script_community_mine_index_inconsistent_i1_refuses',
    'script_community_mine_index_populated_without_intent_refuses',
    'script_community_mine_index_populated_receipt_gap_recovery',
    'script_community_mine_index_populated_idempotent_retry',
    'script_community_mine_index_receipted_drift_refuses',
  ]) {
    assert.match(MIGRATION_SCENARIOS, new RegExp(`\\n  ${scenario}\\)`),
      `missing protected-runner case for ${scenario}`);
  }
  assert.match(MIGRATION_SCENARIOS,
    /MINE_INDEX_INTRO_I0_POPULATED=.*"recovery_state":"I0".*"row_count":3.*"row_count_is_publication_row_count":true.*"index_exists":false/,
    'I0 must prove the exact populated foundation and absent target index');
  assert.match(MIGRATION_SCENARIOS,
    /MINE_INDEX_INTRO_I1_POPULATED=.*"recovery_state":"I1".*"row_count":3.*"index_exists":true.*"index_ok":true/,
    'I1 must prove the exact populated foundation plus exact target index');
  assert.match(MIGRATION_SCENARIOS,
    /MINE_INDEX_INTRO_I1_INCONSISTENT=.*"recovery_state":"I1".*"index_ok":false/,
    'an internally inconsistent claimed I1 must have a bounded refusal fixture');
  assert.match(MIGRATION_SCENARIOS,
    /script-community Mine-index recovery did not prove no ALTER replay/,
    'receipt-gap recovery must explicitly prove the online ALTER was not replayed');
  assert.match(MIGRATION_SCENARIOS,
    /script-community Mine index could not verify its recovered historical receipt/,
    'historical-target recovery must prove the written receipt on a second retry');
});

test('ordered feature migrations require strong historical receipts and exact live predecessors', () => {
  assert.match(REMOTE, /find_strong_migration_receipt\(\) \{ # <pinned-migration-id>/,
    'the runner must expose one generic pinned historical receipt verifier');
  assert.match(REMOTE, /verify_exact_receipted_prerequisite\(\) \{ # <pinned-id> <pinned-applier> <label>/,
    'ordered migrations must compose receipt and live-schema verification');
  assert.match(REMOTE,
    /"\$MIG_ID" == "\$MPM_ID_SCRIPT_CATALOG_PROVENANCE"[\s\S]*verify_exact_receipted_prerequisite "\$MPM_ID_SELF_HEALING_V2"/,
    'catalog provenance must require exact receipted Self-Healing v2');
  assert.match(REMOTE,
    /"\$MIG_ID" == "\$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION"[\s\S]*verify_exact_receipted_prerequisite "\$MPM_ID_SELF_HEALING_V2"[\s\S]*MPM_ID_SCRIPT_CATALOG_PROVENANCE/,
    'community foundation must require both ordered predecessors');
  assert.match(REMOTE,
    /PRE_RECOVERY_STATE" == "S0"[\s\S]*PRE_RECOVERY_STATE" == "S2"[\s\S]*apply_script_catalog_provenance_migration\.php/,
    'community S0/S1/S2 must live-verify the exact catalog predecessor');
  assert.match(REMOTE,
    /live schema superseded by selected community S3 contract/,
    'community S3 must use its exact successor contract instead of deadlocking on the pre-community catalog shape');
  assert.match(REMOTE,
    /"\$MIG_ID" == "\$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX"[\s\S]*"\$PRE_RECOVERY_STATE" == "I0"[\s\S]*verify_exact_receipted_prerequisite "\$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION"/,
    'Mine-index I0 must require both the strong foundation receipt and exact live foundation verifier');
  assert.match(REMOTE,
    /live schema superseded by selected Mine-index I1 contract/,
    'Mine-index I1 must retain the strong foundation receipt while using the selected successor contract');
  for (const idVar of [
    'SELF_HEALING_V2_RECEIPT',
    'SCRIPT_CATALOG_PROVENANCE_RECEIPT',
    'SCRIPT_COMMUNITY_FOUNDATION_RECEIPT',
    'SCRIPT_COMMUNITY_MINE_INDEX_RECEIPT',
  ]) {
    assert.match(REMOTE, new RegExp(`${idVar}="\\$\\(find_strong_migration_receipt "\\$MIG_ID"\\)"`),
      `${idVar} must accept a verified historical target for the same immutable migration`);
  }
  assert.match(REMOTE, /find_verified_historical_feature_intent\(\)/,
    'receipt-gap recovery must have a feature-only historical intent verifier');
  for (const helper of [
    'find_verified_self_healing_v2_intent',
    'find_verified_script_catalog_provenance_intent',
    'find_verified_script_community_foundation_intent',
    'find_verified_script_community_mine_index_intent',
  ]) {
    assert.match(REMOTE, new RegExp(`${helper}\\(\\) \\{\\n  find_verified_historical_feature_intent`),
      `${helper} must preserve a valid earlier-target pre-DDL rollback identity`);
  }
  assert.match(REMOTE,
    /write_migration_receipt\(\) \{ # <timestamp> <backup-basename> <backup-sha256> \[receipt-target-sha\]/,
    'receipt recovery must be able to retain its verified historical intent/backup target');
  assert.match(MIGRATION_SCENARIOS, /Self-Healing v2 second historical retry did not use the recovered receipt/,
    'the historical receipt-gap scenario must verify the recovered receipt on a second retry');
  assert.match(MIGRATION_SCENARIOS, /script-community second historical S1 retry did not use the recovered receipt/,
    'the historical partial-resume scenario must verify the shared final receipt writer on a second S3 retry');
  assert.match(MIGRATION_SCENARIOS, /script-community Mine-index second recovery retry did not use the recovered receipt/,
    'the populated Mine-index receipt-gap scenario must verify its historical receipt on a second retry');
  assert.match(REMOTE, /reserve_evidence_slot\(\) \{ # <preferred-utc> <target-sha> <all\|receipt>/,
    'same-target runs must reserve the next collision-free closed timestamp identity');
  assert.match(REMOTE,
    /BACKUP_TMP="\$\(mktemp[\s\S]*ln -T -- "\$BACKUP_TMP" "\$BACKUP_FILE"/,
    'logical backups must publish from a private temp file through an atomic no-clobber link');
  assert.match(REMOTE,
    /receipt_tmp="\$\(mktemp[\s\S]*ln -T -- "\$receipt_tmp" "\$receipt_file"/,
    'receipts must finalize without replacing an existing same-second receipt');
  assert.match(REMOTE,
    /INTENT_TMP="\$\(mktemp[\s\S]*ln -T -- "\$INTENT_TMP" "\$INTENT_FILE"/,
    'pre-DDL intents must finalize without replacing an existing same-second intent');
  assert.doesNotMatch(REMOTE, /mv -f -- "\$(?:receipt_tmp|INTENT_TMP)"/,
    'receipt and intent evidence must never use force-replace finalization');
  assert.match(MIGRATION_SCENARIOS, /same-second catalog apply changed the predecessor backup bytes/,
    'the fixed-clock collision scenario must prove predecessor backup bytes survive');
  assert.match(MIGRATION_SCENARIOS, /same-second catalog apply changed the predecessor receipt bytes/,
    'the fixed-clock collision scenario must prove predecessor receipt bytes survive');
  assert.match(MIGRATION_SCENARIOS, /backup finalizer followed or wrote inside the raced target directory/,
    'the backup race fixture must prove a directory target is never followed');
  assert.match(MIGRATION_SCENARIOS, /backup finalizer changed bytes through the raced symlink-to-directory/,
    'the backup race fixture must prove a symlink-to-directory target is never followed');
  assert.match(MIGRATION_SCENARIOS, /intent finalizer followed or wrote inside the raced target directory/,
    'the intent race fixture must prove a directory target is never followed before DDL');

  const legacyStart = REMOTE.indexOf('find_matching_onboarding_receipt()');
  const legacyEnd = REMOTE.indexOf('\n}\n\n# Ordered feature prerequisites', legacyStart);
  assert.ok(legacyStart >= 0 && legacyEnd > legacyStart, 'target-bound legacy receipt verifier must remain present');
  const legacyVerifier = REMOTE.slice(legacyStart, legacyEnd);
  assert.match(legacyVerifier, /\$j\["targetSha"\]!==\$argv\[5\]/,
    'unrelated tutorial/SNMP receipt callers must remain bound to the selected target');
  assert.match(legacyVerifier, /"\$TARGET_SHA"/,
    'the legacy strong verifier must continue receiving the current selected target');
});

test('the migration file matches the pinned full + executable-section SHA-256', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIG_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PIN_FULL, 'full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'the migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PIN_EXEC, 'executable-section SHA-256 drift');
});

test('the shell catalog and PHP applier pin the SAME migration values (no drift)', () => {
  // migration_lib.sh
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE4A4="${PIN_FULL}"`), 'migration_lib full SHA pin drift');
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE4A4="${PIN_EXEC}"`), 'migration_lib exec SHA pin drift');
  assert.ok(LIBM.includes('MPM_REPO_PATH_PHASE4A4="' + MIG_REL + '"'), 'migration_lib path pin drift');
  assert.ok(LIBM.includes('MPM_MODE_PHASE4A4="100644"'), 'migration_lib mode pin drift');
  assert.ok(LIBM.includes('MPM_TABLE_PHASE4A4="automation_approval_decisions"'), 'migration_lib table pin drift');
  // apply_phase4a4_migration.php
  assert.ok(PHPA.includes(`MP_MIG_FULL_SHA256      = '${PIN_FULL}'`), 'php full SHA pin drift');
  assert.ok(PHPA.includes(`MP_MIG_EXEC_SHA256      = '${PIN_EXEC}'`), 'php exec SHA pin drift');
  assert.ok(PHPA.includes("MP_MIG_MODE             = '100644'"), 'php mode pin drift');
  assert.ok(PHPA.includes("MP_MIG_TABLE            = 'automation_approval_decisions'"), 'php table pin drift');
  assert.ok(PHPA.includes("MP_MIG_ID               = 'phase4a4_approval_table'"), 'php id pin drift');
});

test('the 4A.8 migration file matches its pinned full + executable-section SHA-256', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIG8_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PIN8_FULL, '4A.8 full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'the 4A.8 migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PIN8_EXEC, '4A.8 executable-section SHA-256 drift');
});

test('the shell catalog and PHP applier pin the SAME 4A.8 migration values (no drift)', () => {
  // migration_lib.sh
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE4A8="${PIN8_FULL}"`), 'migration_lib 4A.8 full SHA pin drift');
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE4A8="${PIN8_EXEC}"`), 'migration_lib 4A.8 exec SHA pin drift');
  assert.ok(LIBM.includes('MPM_REPO_PATH_PHASE4A8="' + MIG8_REL + '"'), 'migration_lib 4A.8 path pin drift');
  assert.ok(LIBM.includes('MPM_MODE_PHASE4A8="100644"'), 'migration_lib 4A.8 mode pin drift');
  assert.ok(LIBM.includes('MPM_TABLE_PHASE4A8="automation_approval_decisions"'), 'migration_lib 4A.8 table pin drift');
  // apply_phase4a8_migration.php
  assert.ok(PHPA8.includes(`MP_MIG_FULL_SHA256      = '${PIN8_FULL}'`), 'php 4A.8 full SHA pin drift');
  assert.ok(PHPA8.includes(`MP_MIG_EXEC_SHA256      = '${PIN8_EXEC}'`), 'php 4A.8 exec SHA pin drift');
  assert.ok(PHPA8.includes("MP_MIG_MODE             = '100644'"), 'php 4A.8 mode pin drift');
  assert.ok(PHPA8.includes("MP_MIG_TABLE            = 'automation_approval_decisions'"), 'php 4A.8 table pin drift');
  assert.ok(PHPA8.includes("MP_MIG_ID               = 'phase4a8_assistant_enum'"), 'php 4A.8 id pin drift');
});

test('php -l passes on the 4A.8 applier', (t) => {
  let ok = false;
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase4a8_migration.php'], { cwd: REPO_ROOT }); ok = true; }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.ok(ok);
});

test('the 6.1c migration file matches its pinned full + executable-section SHA-256', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIG61C_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PIN61C_FULL, '6.1c full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'the 6.1c migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PIN61C_EXEC, '6.1c executable-section SHA-256 drift');
});

test('the shell catalog and PHP applier pin the SAME 6.1c migration values (no drift)', () => {
  // migration_lib.sh
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE6_1C="${PIN61C_FULL}"`), 'migration_lib 6.1c full SHA pin drift');
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE6_1C="${PIN61C_EXEC}"`), 'migration_lib 6.1c exec SHA pin drift');
  assert.ok(LIBM.includes('MPM_REPO_PATH_PHASE6_1C="' + MIG61C_REL + '"'), 'migration_lib 6.1c path pin drift');
  assert.ok(LIBM.includes('MPM_MODE_PHASE6_1C="100644"'), 'migration_lib 6.1c mode pin drift');
  assert.ok(LIBM.includes('MPM_TABLE_PHASE6_1C="agents"'), 'migration_lib 6.1c table pin drift');
  // apply_phase6_1c_migration.php
  assert.ok(PHPA61C.includes(`MP_MIG_FULL_SHA256      = '${PIN61C_FULL}'`), 'php 6.1c full SHA pin drift');
  assert.ok(PHPA61C.includes(`MP_MIG_EXEC_SHA256      = '${PIN61C_EXEC}'`), 'php 6.1c exec SHA pin drift');
  assert.ok(PHPA61C.includes("MP_MIG_MODE             = '100644'"), 'php 6.1c mode pin drift');
  assert.ok(PHPA61C.includes("MP_MIG_TABLE            = 'agents'"), 'php 6.1c table pin drift');
  assert.ok(PHPA61C.includes("MP_MIG_SEED_TABLE       = 'tool_actions'"), 'php 6.1c seed-table pin drift');
  assert.ok(PHPA61C.includes("MP_MIG_ID               = 'phase6_1c_isolation'"), 'php 6.1c id pin drift');
});

test('php -l passes on the 6.1c applier', (t) => {
  let ok = false;
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase6_1c_migration.php'], { cwd: REPO_ROOT }); ok = true; }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.ok(ok);
});

test('the 6.1c jobs-enum migration file matches its pinned full + executable-section SHA-256', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIGJE_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PINJE_FULL, '6.1c jobs-enum full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'the 6.1c jobs-enum migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PINJE_EXEC, '6.1c jobs-enum executable-section SHA-256 drift');
});

test('the shell catalog and PHP applier pin the SAME 6.1c jobs-enum migration values (no drift)', () => {
  // migration_lib.sh
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE6_1C_JE="${PINJE_FULL}"`), 'migration_lib 6.1c-JE full SHA pin drift');
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE6_1C_JE="${PINJE_EXEC}"`), 'migration_lib 6.1c-JE exec SHA pin drift');
  assert.ok(LIBM.includes('MPM_REPO_PATH_PHASE6_1C_JE="' + MIGJE_REL + '"'), 'migration_lib 6.1c-JE path pin drift');
  assert.ok(LIBM.includes('MPM_MODE_PHASE6_1C_JE="100644"'), 'migration_lib 6.1c-JE mode pin drift');
  assert.ok(LIBM.includes('MPM_TABLE_PHASE6_1C_JE="jobs"'), 'migration_lib 6.1c-JE table pin drift');
  // apply_phase6_1c_jobs_enum_migration.php
  assert.ok(PHPAJE.includes(`MP_MIG_FULL_SHA256      = '${PINJE_FULL}'`), 'php 6.1c-JE full SHA pin drift');
  assert.ok(PHPAJE.includes(`MP_MIG_EXEC_SHA256      = '${PINJE_EXEC}'`), 'php 6.1c-JE exec SHA pin drift');
  assert.ok(PHPAJE.includes("MP_MIG_MODE             = '100644'"), 'php 6.1c-JE mode pin drift');
  assert.ok(PHPAJE.includes("MP_MIG_TABLE            = 'jobs'"), 'php 6.1c-JE table pin drift');
  assert.ok(PHPAJE.includes("MP_MIG_ID               = 'phase6_1c_jobs_enum'"), 'php 6.1c-JE id pin drift');
});

test('php -l passes on the 6.1c jobs-enum applier', (t) => {
  let ok = false;
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase6_1c_jobs_enum_migration.php'], { cwd: REPO_ROOT }); ok = true; }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.ok(ok);
});

test('the T-2 tenancy migration file matches its pinned full + executable-section SHA-256', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIG7T2_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PIN7T2_FULL, 'T-2 full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'the T-2 migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PIN7T2_EXEC, 'T-2 executable-section SHA-256 drift');
});

test('the shell catalog and PHP applier pin the SAME T-2 migration values (no drift)', () => {
  // migration_lib.sh
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_T2="${PIN7T2_FULL}"`), 'migration_lib T-2 full SHA pin drift');
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_T2="${PIN7T2_EXEC}"`), 'migration_lib T-2 exec SHA pin drift');
  assert.ok(LIBM.includes('MPM_REPO_PATH_PHASE7_T2="' + MIG7T2_REL + '"'), 'migration_lib T-2 path pin drift');
  assert.ok(LIBM.includes('MPM_MODE_PHASE7_T2="100644"'), 'migration_lib T-2 mode pin drift');
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_T2="tenants"'), 'migration_lib T-2 anchor-table pin drift');
  // apply_phase7_t2_tenancy_migration.php
  assert.ok(PHPA7T2.includes(`MP_MIG_FULL_SHA256      = '${PIN7T2_FULL}'`), 'php T-2 full SHA pin drift');
  assert.ok(PHPA7T2.includes(`MP_MIG_EXEC_SHA256      = '${PIN7T2_EXEC}'`), 'php T-2 exec SHA pin drift');
  assert.ok(PHPA7T2.includes("MP_MIG_MODE             = '100644'"), 'php T-2 mode pin drift');
  assert.ok(PHPA7T2.includes("MP_MIG_TABLE            = 'tenants'"), 'php T-2 anchor-table pin drift');
  assert.ok(PHPA7T2.includes("MP_MIG_ID               = 'phase7_t2_tenancy'"), 'php T-2 id pin drift');
  // The anchor table is NOT the scope. The applier must carry the FULL scoped-table list as a compiled-in
  // pin, and the runner must be able to tell "not applied yet" from "present in a non-pinned shape".
  assert.ok(/MP_MIG_SCOPED_TABLES/.test(PHPA7T2), 'the T-2 applier must pin the full scoped-table list');
  assert.ok(/'drift'\s*=>/.test(PHPA7T2), "the T-2 applier must report a 'drift' verdict separate from schema_ok");
  assert.match(REMOTE, /PRE_DRIFT="\$\(pre_field drift\)"/, 'the runner must read the T-2 drift verdict');
  assert.match(REMOTE, /REFUSED: an existing tenancy object does not match the pinned shape/,
    'the runner must refuse drifted tenancy objects rather than guess');
});

test('php -l passes on the T-2 tenancy applier', (t) => {
  let ok = false;
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase7_t2_tenancy_migration.php'], { cwd: REPO_ROOT }); ok = true; }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.ok(ok);
});

test('the T-6 tenant_settings migration file matches its pinned full + executable-section SHA-256', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIG7T6_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PIN7T6_FULL, 'T-6 full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'the T-6 migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PIN7T6_EXEC, 'T-6 executable-section SHA-256 drift');
});

test('the shell catalog and PHP applier pin the SAME T-6 migration values (no drift)', () => {
  // migration_lib.sh
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_T6="${PIN7T6_FULL}"`), 'migration_lib T-6 full SHA pin drift');
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_T6="${PIN7T6_EXEC}"`), 'migration_lib T-6 exec SHA pin drift');
  assert.ok(LIBM.includes('MPM_REPO_PATH_PHASE7_T6="' + MIG7T6_REL + '"'), 'migration_lib T-6 path pin drift');
  assert.ok(LIBM.includes('MPM_MODE_PHASE7_T6="100644"'), 'migration_lib T-6 mode pin drift');
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_T6="tenant_settings"'), 'migration_lib T-6 table pin drift');
  // apply_phase7_t6_tenant_settings_migration.php
  assert.ok(PHPA7T6.includes(`MP_MIG_FULL_SHA256      = '${PIN7T6_FULL}'`), 'php T-6 full SHA pin drift');
  assert.ok(PHPA7T6.includes(`MP_MIG_EXEC_SHA256      = '${PIN7T6_EXEC}'`), 'php T-6 exec SHA pin drift');
  assert.ok(PHPA7T6.includes("MP_MIG_MODE             = '100644'"), 'php T-6 mode pin drift');
  assert.ok(PHPA7T6.includes("MP_MIG_TABLE            = 'tenant_settings'"), 'php T-6 table pin drift');
  assert.ok(PHPA7T6.includes("MP_MIG_ID               = 'phase7_t6_tenant_settings'"), 'php T-6 id pin drift');
  // The T-6 table hangs off the T-2 anchor; the applier must refuse cleanly when the parent is absent,
  // and the acceptance verdict must include the house tenant's seed row, not schema shape alone.
  assert.ok(PHPA7T6.includes("MP_MIG_PARENT_TABLE     = 'tenants'"), 'php T-6 parent-table pin drift');
  assert.match(PHPA7T6, /apply phase7_t2_tenancy first/, 'the T-6 applier must refuse without the T-2 anchor');
  assert.match(PHPA7T6, /house tenant seed row absent/, 'schema_ok must include the seed-row check');
  // The remote runner selects the T-6 applier for the T-6 id and gates on its presence.
  assert.match(REMOTE, /"\$MPM_ID_PHASE7_T6"\) APPLIER="\$HERE\/apply_phase7_t6_tenant_settings_migration\.php"/,
    'remote_migrate must dispatch the T-6 id to its applier');
  assert.match(REMOTE, /apply_phase7_t6_tenant_settings_migration\.php/,
    'remote_migrate must gate on the T-6 applier being installed');
});

test('php -l passes on the T-6 tenant_settings applier', (t) => {
  let ok = false;
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase7_t6_tenant_settings_migration.php'], { cwd: REPO_ROOT }); ok = true; }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.ok(ok);
});

test('the T-6 tenant_settings fixture tests pass (no canned truth)', (t) => {
  // Drives the T-6 applier's REAL pure functions (exec-section checksum, statement splitter, the
  // signature comparator with the seed-row rule) against the REAL committed migration file and
  // information_schema-shaped fixtures — same rationale as the T-2 and 6.1c blocks beside this.
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/t6_tenant_settings_migration_fixture_tests.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`T-6 fixture tests failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL \d+ CHECKS PASSED/, out);
});

test('the tenant provisioning migration and both pin authorities match exactly', () => {
  const buf = fs.readFileSync(path.join(REPO_ROOT, MIGPROV_REL));
  const lf = Buffer.from(buf.toString('binary').replace(/\r\n/g, '\n'), 'binary');
  assert.equal(sha256(lf), PINPROV_FULL, 'provisioning full-file SHA-256 drift');
  const marker = 'SET NAMES utf8mb4;';
  const idx = lf.indexOf(marker);
  assert.ok(idx >= 0, 'provisioning migration must retain its executable section');
  assert.equal(sha256(lf.subarray(idx)), PINPROV_EXEC, 'provisioning executable-section SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_TENANT_PROVISION="${PINPROV_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_TENANT_PROVISION="${PINPROV_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_TENANT_PROVISION="${MIGPROV_REL}"`));
  assert.ok(PHPAPROV.includes(`const MP_MIG_FULL_SHA256 = '${PINPROV_FULL}'`));
  assert.ok(PHPAPROV.includes(`const MP_MIG_EXEC_SHA256 = '${PINPROV_EXEC}'`));
  assert.match(REMOTE, /"\$MPM_ID_TENANT_PROVISION"\) APPLIER="\$HERE\/apply_tenant_provision_requests_migration\.php"/);
  assert.match(REMOTE, /apply_tenant_provision_requests_migration\.php/);
});

test('the tenant provisioning applier and its real-schema fixture suite pass', (t) => {
  try {
    execFileSync('php', ['-l', 'tools/deploy/apply_tenant_provision_requests_migration.php'], { cwd: REPO_ROOT });
    const out = execFileSync('php', ['tools/deploy/tests/tenant_provision_requests_migration_fixture_tests.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
    assert.match(out, /FAIL=0/);
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`provisioning migration fixture failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
});

test('tenant provisioning DDL receipt-gap recovery is narrow and evidence-bound', () => {
  assert.match(REMOTE, /MIG_ID\" == \"\$MPM_ID_TENANT_PROVISION\"[\s\S]*PRE_SCHEMA_OK\" == \"true\"[\s\S]*PRE_ROWS\" == \"0\"/,
    'only an exact empty tenant-provisioning table may enter recovery');
  assert.match(REMOTE, /\"kind\":\"milepost-migration-intent\"|\"kind\": \"milepost-migration-intent\"/,
    'a fresh protected apply must leave a bounded pre-DDL recovery intent');
  assert.match(REMOTE, /\"verification\": \"backup_verified\"/,
    'the recovery intent must record that its logical backup was verified');
  assert.match(REMOTE, /find_verified_tenant_provision_intent/,
    'recovery must use the dedicated verifier, not generic existing-table adoption');
  assert.match(REMOTE, /hash_file\(\"sha256\",\$path\)[\s\S]*hash_equals\(\$sha,\$actual\)/,
    'the preserved backup must be re-hashed before recovery');
  assert.match(REMOTE, /basename\(\$intent\)[\s\S]*milepost-migration-intent-[\s\S]*\$ts[\s\S]*\$argv\[5\][\s\S]*milepost-dbbackup-[\s\S]*\$ts[\s\S]*\$argv\[5\]/,
    'intent and backup filenames must bind to their recorded timestamp and exact target commit');
  assert.match(REMOTE, /MIGRATION RECOVERED:[\s\S]*pre-DDL intent[\s\S]*original logical backup verified/,
    'the bounded recovery outcome must be explicit');
  assert.doesNotMatch(REMOTE, /MPM_ID_PHASE4A4[\s\S]{0,180}find_verified_tenant_provision_intent/,
    'the new proactive recovery must not loosen the frozen 4A.4 adoption rule');
});

test('the T-2 tenancy fixture tests pass (no canned truth)', (t) => {
  // Same rationale as the 6.1c block below: the scenario runner's canned JSON can never exercise the
  // REAL pure functions — the splitter, the clause classifier, the skip/run/mixed decision, and the
  // audit_log resume shape — so a dedicated hermetic PHP suite drives them against the REAL committed
  // migration file. A canned truth value cannot satisfy it.
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/t2_tenancy_migration_fixture_tests.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`T-2 fixture tests failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL \d+ CHECKS PASSED/, out);
});

test('the 6.1c column + seed fixture tests pass (no canned truth)', (t) => {
  // Drives the applier's REAL comparison functions against information_schema-shaped fixtures — the
  // scenario runner's canned introspect/apply JSON can never substitute for this (run 29515119556).
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/isolation_migration_fixture_tests.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`6.1c fixture tests failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ISOLATION MIGRATION FIXTURE TESTS: PASS/, out);
});

test('php -l passes on the applier', (t) => {
  let ok = false;
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase4a4_migration.php'], { cwd: REPO_ROOT }); ok = true; }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.ok(ok);
});

/* ── 3. Fixed selection, distinct phrase, no arbitrary SQL, no credential output. ─────────────────────── */

test('the recurring-patching migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGPATCH_REL), 'utf8');
  assert.equal(sha256(bytes), PINPATCH_FULL, 'recurring-patching full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'recurring-patching migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINPATCH_EXEC, 'recurring-patching executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE3_PATCHING="${PINPATCH_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE3_PATCHING="${PINPATCH_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE3_PATCHING="${MIGPATCH_REL}"`));
  assert.ok(PHPAPATCH.includes(`const MP_MIG_FULL_SHA256 = '${PINPATCH_FULL}'`));
  assert.ok(PHPAPATCH.includes(`const MP_MIG_EXEC_SHA256 = '${PINPATCH_EXEC}'`));
  assert.match(REMOTE, /"\$MPM_ID_PHASE3_PATCHING"\) APPLIER="\$HERE\/apply_phase3_recurring_patching_migration\.php"/);
});

test('php -l passes on the recurring-patching applier', (t) => {
  try { execFileSync('php', ['-l', 'tools/deploy/apply_phase3_recurring_patching_migration.php'], { cwd: REPO_ROOT }); }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
});

test('the SNMP foundation migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMP_REL), 'utf8');
  assert.equal(sha256(bytes), PINSNMP_FULL, 'SNMP foundation full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP foundation migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMP_EXEC, 'SNMP foundation executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_3_SNMP="${PINSNMP_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_3_SNMP="${PINSNMP_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE7_3_SNMP="${MIGSNMP_REL}"`));
  assert.ok(PHPASNMP.includes(`const MP_MIG_FULL_SHA256 = '${PINSNMP_FULL}'`));
  assert.ok(PHPASNMP.includes(`const MP_MIG_EXEC_SHA256 = '${PINSNMP_EXEC}'`));
  assert.match(REMOTE, /"\$MPM_ID_PHASE7_3_SNMP"\) APPLIER="\$HERE\/apply_snmp_foundation_migration\.php"/);
  assert.match(PHPASNMP, /function mp_snmp_expected_fks/);
  assert.match(PHPASNMP, /function mp_snmp_expected_checks/);
  assert.match(PHPASNMP, /partial_create_ok/);
});

test('php -l passes on the SNMP foundation applier', (t) => {
  try { execFileSync('php', ['-l', 'tools/deploy/apply_snmp_foundation_migration.php'], { cwd: REPO_ROOT }); }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
});

test('the SNMP client-secrets migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPCLIENT_REL), 'utf8');
  assert.equal(sha256(bytes), PINSNMPCLIENT_FULL, 'SNMP client-secrets full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP client-secrets migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPCLIENT_EXEC, 'SNMP client-secrets executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_3_SNMP_CLIENT="${PINSNMPCLIENT_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_3_SNMP_CLIENT="${PINSNMPCLIENT_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE7_3_SNMP_CLIENT="${MIGSNMPCLIENT_REL}"`));
  assert.ok(PHPASNMPCLIENT.includes(`const MP_SNMP_CLIENT_MIG_FULL_SHA256='${PINSNMPCLIENT_FULL}'`));
  assert.ok(PHPASNMPCLIENT.includes(`const MP_SNMP_CLIENT_MIG_EXEC_SHA256='${PINSNMPCLIENT_EXEC}'`));
  assert.match(REMOTE, /"\$MPM_ID_PHASE7_3_SNMP_CLIENT"\) APPLIER="\$HERE\/apply_snmp_client_secrets_migration\.php"/);
  assert.match(PHPASNMPCLIENT, /function mp_snmp_client_fks/);
  assert.match(PHPASNMPCLIENT, /function mp_snmp_client_checks/);
  assert.match(PHPASNMPCLIENT, /partial_create_ok/);
});

test('php -l passes on the SNMP client-secrets applier', (t) => {
  try { execFileSync('php', ['-l', 'tools/deploy/apply_snmp_client_secrets_migration.php'], { cwd: REPO_ROOT }); }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
});

test('the SNMP health-monitoring migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPHEALTH_REL), 'utf8');
  assert.equal(sha256(bytes), PINSNMPHEALTH_FULL, 'SNMP health-monitoring full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP health-monitoring migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPHEALTH_EXEC, 'SNMP health-monitoring executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_3_SNMP_HEALTH="${PINSNMPHEALTH_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_3_SNMP_HEALTH="${PINSNMPHEALTH_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE7_3_SNMP_HEALTH="${MIGSNMPHEALTH_REL}"`));
  assert.ok(PHPASNMPHEALTH.includes(`const MP_MIG_FULL_SHA256 = '${PINSNMPHEALTH_FULL}'`));
  assert.ok(PHPASNMPHEALTH.includes(`const MP_MIG_EXEC_SHA256 = '${PINSNMPHEALTH_EXEC}'`));
  assert.match(REMOTE, /"\$MPM_ID_PHASE7_3_SNMP_HEALTH"\) APPLIER="\$HERE\/apply_snmp_health_monitoring_migration\.php"/);
  assert.match(PHPASNMPHEALTH, /function mp_snmp_health_expected_fks/);
  assert.match(PHPASNMPHEALTH, /function mp_snmp_health_expected_checks/);
  assert.match(PHPASNMPHEALTH, /partial_create_ok/);
  assert.match(CI, /php tools\/deploy\/tests\/snmp_health_monitoring_migration_db_test\.php/,
    'CI must execute the SNMP health migration against MySQL');
});

test('php -l passes on the SNMP health-monitoring applier', (t) => {
  try { execFileSync('php', ['-l', 'tools/deploy/apply_snmp_health_monitoring_migration.php'], { cwd: REPO_ROOT }); }
  catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`php -l failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
});

test('the SNMP network-alert migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPALERTS_REL), 'utf8');
  assert.equal(sha256(bytes), PINSNMPALERTS_FULL, 'SNMP network-alert full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP network-alert migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPALERTS_EXEC,
    'SNMP network-alert executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_3_SNMP_ALERTS="${PINSNMPALERTS_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_3_SNMP_ALERTS="${PINSNMPALERTS_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE7_3_SNMP_ALERTS="${MIGSNMPALERTS_REL}"`));
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_3_SNMP_ALERTS="network_alert_policies"'));
  assert.ok(PHPASNMPALERTS.includes(
    `const MP_SNMP_ALERT_MIG_FULL_SHA256 = '${PINSNMPALERTS_FULL}'`));
  assert.ok(PHPASNMPALERTS.includes(
    `const MP_SNMP_ALERT_MIG_EXEC_SHA256 = '${PINSNMPALERTS_EXEC}'`));
  assert.ok(PHPASNMPALERTS.includes(
    "const MP_SNMP_ALERT_MIG_ID = 'phase7_3_snmp_network_alerts'"));
  assert.match(REMOTE,
    /"\$MPM_ID_PHASE7_3_SNMP_ALERTS"\) APPLIER="\$HERE\/apply_snmp_network_alerts_migration\.php"/);
  assert.match(PHPASNMPALERTS, /function mp_snmp_alert_mig_expected_fks/);
  assert.match(PHPASNMPALERTS, /function mp_snmp_alert_mig_expected_checks/);
  assert.match(PHPASNMPALERTS, /partial_create_ok/);
  assert.match(CI, /php tools\/deploy\/tests\/snmp_network_alerts_verifier_test\.php/,
    'CI must execute the pure SNMP network-alert verifier regression suite');
  assert.match(CI, /php tools\/deploy\/tests\/snmp_network_alerts_migration_db_test\.php/,
    'CI must execute the SNMP network-alert migration against MySQL');
});

test('the SNMP network-alert migration is additive, direct-tenant, default-off, and endpoint-independent', () => {
  const sql = readN(MIGSNMPALERTS_REL);
  const executable = sql.slice(sql.indexOf('SET NAMES utf8mb4;'));
  assert.equal((executable.match(/CREATE TABLE IF NOT EXISTS /g) || []).length, 3,
    'network-alert migration must create exactly its three resource tables');
  assert.doesNotMatch(executable, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im,
    'network-alert migration must create no rows and mutate no pre-existing object');
  for (const table of ['network_alert_policies', 'network_alerts', 'network_alert_deliveries']) {
    const create = executable.slice(executable.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`));
    assert.match(create.slice(0, create.indexOf('ENGINE=InnoDB')), /\btenant_id\s+INT UNSIGNED NOT NULL/,
      `${table} must carry required direct tenant ownership`);
  }
  assert.match(sql, /is_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/);
  assert.match(sql, /notifications_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/);
  assert.match(sql,
    /FOREIGN KEY \(tenant_id, device_id, policy_id\)[\s\S]*REFERENCES network_alert_policies\(tenant_id, device_id, id\)/,
    'incident policy lineage must bind tenant + exact device + policy');
  assert.match(sql, /active_rule_key[\s\S]*GENERATED ALWAYS AS[\s\S]*status IN \('open','acked'\)/,
    'active incident uniqueness must be derived from lifecycle state');
  assert.doesNotMatch(sql, /REFERENCES\s+agents\s*\(/i,
    'network-device alerts must not inherit endpoint-agent ownership');
});

test('php lint and the pure SNMP network-alert verifier pass', (t) => {
  for (const rel of [
    'tools/deploy/apply_snmp_network_alerts_migration.php',
    'tools/deploy/tests/snmp_network_alerts_verifier_test.php',
    'tools/deploy/tests/snmp_network_alerts_migration_db_test.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/snmp_network_alerts_verifier_test.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php unavailable in CI');
      t.skip('php not available');
      return;
    }
    assert.fail(`pure SNMP network-alert verifier failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL 12 CHECKS PASSED; FAIL=0/,
    'pure verifier must complete all twelve exact-metadata checks');
});

test('the SNMP interfaces migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPINTERFACES_REL), 'utf8');
  assert.equal(bytes.length, 8337, 'SNMP interfaces migration byte-size drift');
  assert.equal(sha256(bytes), PINSNMPINTERFACES_FULL, 'SNMP interfaces full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP interfaces migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPINTERFACES_EXEC,
    'SNMP interfaces executable SHA-256 drift');
  assert.ok(LIBM.includes(
    `MPM_FULL_SHA256_PHASE7_3_SNMP_INTERFACES="${PINSNMPINTERFACES_FULL}"`));
  assert.ok(LIBM.includes(
    `MPM_EXEC_SHA256_PHASE7_3_SNMP_INTERFACES="${PINSNMPINTERFACES_EXEC}"`));
  assert.ok(LIBM.includes(
    `MPM_REPO_PATH_PHASE7_3_SNMP_INTERFACES="${MIGSNMPINTERFACES_REL}"`));
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_3_SNMP_INTERFACES="network_interface_runs"'));
  assert.ok(PHPASNMPINTERFACES.includes(
    `const MP_SNMP_IF_MIG_FULL_SHA256 = '${PINSNMPINTERFACES_FULL}'`));
  assert.ok(PHPASNMPINTERFACES.includes(
    `const MP_SNMP_IF_MIG_EXEC_SHA256 = '${PINSNMPINTERFACES_EXEC}'`));
  assert.ok(PHPASNMPINTERFACES.includes(
    "const MP_SNMP_IF_MIG_ID = 'phase7_3_snmp_interfaces'"));
  assert.match(REMOTE,
    /"\$MPM_ID_PHASE7_3_SNMP_INTERFACES"\) APPLIER="\$HERE\/apply_snmp_interfaces_migration\.php"/);
  assert.match(PHPASNMPINTERFACES, /function mp_snmp_if_mig_expected_columns/);
  assert.match(PHPASNMPINTERFACES, /function mp_snmp_if_mig_expected_indexes/);
  assert.match(PHPASNMPINTERFACES, /function mp_snmp_if_mig_expected_fks/);
  assert.match(PHPASNMPINTERFACES, /function mp_snmp_if_mig_expected_checks/);
  assert.match(PHPASNMPINTERFACES, /partial_create_ok/);
  for (const metadata of [
    'GENERATION_EXPRESSION', 'SUB_PART', 'INDEX_TYPE', 'IS_VISIBLE', 'INDEX_COMMENT',
    'UNIQUE_CONSTRAINT_SCHEMA', 'UNIQUE_CONSTRAINT_NAME', 'UPDATE_RULE', 'DELETE_RULE',
    'MATCH_OPTION', 'ENFORCED',
  ]) {
    assert.ok(PHPASNMPINTERFACES.includes(metadata),
      `protected verifier must pin ${metadata}`);
  }
  assert.match(CI, /php tools\/deploy\/tests\/snmp_interfaces_verifier_test\.php/,
    'CI must execute the pure SNMP interfaces verifier regression suite');
  assert.match(CI, /php tools\/deploy\/tests\/snmp_interfaces_migration_db_test\.php/,
    'CI must execute the SNMP interfaces migration against MySQL');
});

test('the SNMP interfaces artifact is exactly two additive direct-tenant CREATEs with no activation', () => {
  const sql = readN(MIGSNMPINTERFACES_REL);
  const executable = sql.slice(sql.indexOf('SET NAMES utf8mb4;'));
  assert.equal((executable.match(/CREATE TABLE IF NOT EXISTS /g) || []).length, 2,
    'interfaces migration must create exactly two resource tables');
  assert.doesNotMatch(executable, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im,
    'interfaces migration must contain no DML or mutation of pre-existing objects');
  for (const table of ['network_interface_runs', 'network_interfaces']) {
    const create = executable.slice(executable.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`));
    assert.match(create.slice(0, create.indexOf('ENGINE=InnoDB')), /\btenant_id\s+INT UNSIGNED NOT NULL/,
      `${table} must carry required direct tenant ownership`);
  }
  assert.match(sql, /UNIQUE KEY uq_netifrun_generation \(tenant_id, profile_id, lease_generation\)/,
    'interface walks must be fenced by the tenant/profile lease generation');
  assert.match(sql,
    /FOREIGN KEY \(tenant_id, device_id, last_interface_run_id\)[\s\S]*REFERENCES network_interface_runs\(tenant_id, device_id, id\)/,
    'current interfaces must bind their exact tenant/device interface run');
  assert.match(sql,
    /out_octets\s+DECIMAL\(20,0\) UNSIGNED NULL,\s+counter_discontinuity_ticks\s+BIGINT UNSIGNED NULL,\s+sys_uptime_ticks\s+BIGINT UNSIGNED NOT NULL/,
    'counter discontinuity evidence must be nullable uint32-compatible metadata in exact counter order');
  assert.match(sql,
    /ck_netif_counters[\s\S]*counter_discontinuity_ticks IS NULL OR counter_discontinuity_ticks <= 4294967295/,
    'counter discontinuity evidence must retain its independent TimeTicks bound');
  assert.doesNotMatch(sql, /counter_discontinuity_ticks\s*<=\s*sys_uptime_ticks/,
    'independent wrapping TimeTicks domains must not be ordered against each other');
  assert.match(sql,
    /rate_state = 'current'[\s\S]*in_octets IS NOT NULL AND out_octets IS NOT NULL[\s\S]*counter_discontinuity_ticks IS NOT NULL[\s\S]*rate_state IN \('learning','reset'\)[\s\S]*in_octets IS NOT NULL AND out_octets IS NOT NULL[\s\S]*counter_discontinuity_ticks IS NOT NULL/,
    'current and learning/reset rates must require trustworthy counter discontinuity evidence');
  assert.doesNotMatch(executable, /\b(?:is_enabled|notifications_enabled|polling_enabled)\b/i,
    'interfaces schema must not create an activation switch or enable runtime behavior');
});

test('php lint and the pure SNMP interfaces verifier pass', (t) => {
  for (const rel of [
    'tools/deploy/apply_snmp_interfaces_migration.php',
    'tools/deploy/tests/snmp_interfaces_verifier_test.php',
    'tools/deploy/tests/snmp_interfaces_migration_db_test.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/snmp_interfaces_verifier_test.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php unavailable in CI');
      t.skip('php not available');
      return;
    }
    assert.fail(`pure SNMP interfaces verifier failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL 21 CHECKS PASSED; FAIL=0/,
    'pure verifier must complete all twenty-one exact-metadata checks');
});

test('the SNMP LLDP migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPLLDP_REL), 'utf8');
  assert.equal(bytes.length, 9358, 'SNMP LLDP migration byte-size drift');
  assert.equal(sha256(bytes), PINSNMPLLDP_FULL, 'SNMP LLDP full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP LLDP migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPLLDP_EXEC,
    'SNMP LLDP executable SHA-256 drift');
  assert.ok(LIBM.includes(
    `MPM_FULL_SHA256_PHASE7_3_SNMP_LLDP="${PINSNMPLLDP_FULL}"`));
  assert.ok(LIBM.includes(
    `MPM_EXEC_SHA256_PHASE7_3_SNMP_LLDP="${PINSNMPLLDP_EXEC}"`));
  assert.ok(LIBM.includes(
    `MPM_REPO_PATH_PHASE7_3_SNMP_LLDP="${MIGSNMPLLDP_REL}"`));
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_3_SNMP_LLDP="network_lldp_runs"'));
  assert.ok(PHPASNMPLLDP.includes(
    `const MP_SNMP_LLDP_MIG_FULL_SHA256 = '${PINSNMPLLDP_FULL}'`));
  assert.ok(PHPASNMPLLDP.includes(
    `const MP_SNMP_LLDP_MIG_EXEC_SHA256 = '${PINSNMPLLDP_EXEC}'`));
  assert.ok(PHPASNMPLLDP.includes(
    "const MP_SNMP_LLDP_MIG_ID = 'phase7_3_snmp_lldp_topology'"));
  assert.match(REMOTE,
    /"\$MPM_ID_PHASE7_3_SNMP_LLDP"\) APPLIER="\$HERE\/apply_snmp_lldp_topology_migration\.php"/);
  assert.match(PHPASNMPLLDP, /function mp_snmp_lldp_mig_expected_columns/);
  assert.match(PHPASNMPLLDP, /function mp_snmp_lldp_mig_expected_indexes/);
  assert.match(PHPASNMPLLDP, /function mp_snmp_lldp_mig_expected_fks/);
  assert.match(PHPASNMPLLDP, /function mp_snmp_lldp_mig_expected_checks/);
  assert.match(PHPASNMPLLDP, /partial_create_ok/);
  for (const metadata of [
    'GENERATION_EXPRESSION', 'SUB_PART', 'INDEX_TYPE', 'IS_VISIBLE', 'INDEX_COMMENT',
    'UNIQUE_CONSTRAINT_SCHEMA', 'UNIQUE_CONSTRAINT_NAME', 'UPDATE_RULE', 'DELETE_RULE',
    'MATCH_OPTION', 'ENFORCED',
  ]) {
    assert.ok(PHPASNMPLLDP.includes(metadata),
      `protected LLDP verifier must pin ${metadata}`);
  }
  assert.match(CI, /php tools\/deploy\/tests\/snmp_lldp_topology_verifier_test\.php/,
    'CI must execute the pure SNMP LLDP verifier regression suite');
  assert.match(CI, /php tools\/deploy\/tests\/snmp_lldp_topology_migration_db_test\.php/,
    'CI must execute the SNMP LLDP migration against MySQL');
});

test('the SNMP LLDP artifact is exactly two additive direct-tenant CREATEs with no activation', () => {
  const sql = readN(MIGSNMPLLDP_REL);
  const executable = sql.slice(sql.indexOf('SET NAMES utf8mb4;'));
  assert.equal((executable.match(/CREATE TABLE IF NOT EXISTS /g) || []).length, 2,
    'LLDP migration must create exactly two resource tables');
  assert.doesNotMatch(executable, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im,
    'LLDP migration must contain no DML or mutation of pre-existing objects');
  for (const table of ['network_lldp_runs', 'network_lldp_neighbors']) {
    const create = executable.slice(executable.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`));
    assert.match(create.slice(0, create.indexOf('ENGINE=InnoDB')), /\btenant_id\s+INT UNSIGNED NOT NULL/,
      `${table} must carry required direct tenant ownership`);
  }
  assert.match(sql, /UNIQUE KEY uq_netlldprun_generation \(tenant_id, profile_id, lease_generation\)/,
    'LLDP walks must be fenced by the tenant/profile lease generation');
  assert.match(sql,
    /FOREIGN KEY \(tenant_id, device_id, last_lldp_run_id\)[\s\S]*REFERENCES network_lldp_runs\(tenant_id, device_id, id\)/,
    'current neighbors must bind their exact tenant/device successful LLDP run');
  assert.match(sql, /neighbor_key\s+CHAR\(64\) CHARACTER SET ascii COLLATE ascii_bin NOT NULL/,
    'neighbor identity must be a fixed server-computed key');
  assert.match(sql, /neighbor_count BETWEEN 0 AND 256/,
    'completed zero-neighbor snapshots and the hard neighbor cap must both be schema-valid');
  assert.doesNotMatch(executable, /\b(?:is_enabled|notifications_enabled|polling_enabled)\b/i,
    'LLDP schema must not create an activation switch or enable runtime behavior');
});

test('php lint and the pure SNMP LLDP verifier pass', (t) => {
  for (const rel of [
    'tools/deploy/apply_snmp_lldp_topology_migration.php',
    'tools/deploy/tests/snmp_lldp_topology_verifier_test.php',
    'tools/deploy/tests/snmp_lldp_topology_migration_db_test.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/snmp_lldp_topology_verifier_test.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php unavailable in CI');
      t.skip('php not available');
      return;
    }
    assert.fail(`pure SNMP LLDP verifier failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL 18 CHECKS PASSED; FAIL=0/,
    'pure verifier must complete all eighteen exact-metadata checks');
});

test('the SNMP interface-history migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPIFH_REL), 'utf8');
  assert.equal(bytes.length, 7695, 'SNMP interface-history migration byte-size drift');
  assert.equal(sha256(bytes), PINSNMPIFH_FULL, 'SNMP interface-history full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP interface-history migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPIFH_EXEC,
    'SNMP interface-history executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_3_SNMP_IFH="${PINSNMPIFH_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_3_SNMP_IFH="${PINSNMPIFH_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE7_3_SNMP_IFH="${MIGSNMPIFH_REL}"`));
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_3_SNMP_IFH="network_interface_metric_samples"'));
  assert.ok(PHPASNMPIFH.includes(`const MP_SNMP_IFH_MIG_FULL_SHA256 = '${PINSNMPIFH_FULL}'`));
  assert.ok(PHPASNMPIFH.includes(`const MP_SNMP_IFH_MIG_EXEC_SHA256 = '${PINSNMPIFH_EXEC}'`));
  assert.ok(PHPASNMPIFH.includes("const MP_SNMP_IFH_MIG_ID = 'phase7_3_snmp_interface_history'"));
  assert.match(REMOTE,
    /"\$MPM_ID_PHASE7_3_SNMP_IFH"\) APPLIER="\$HERE\/apply_snmp_interface_history_migration\.php"/);
  assert.match(PHPASNMPIFH, /function mp_snmp_ifh_mig_expected_columns/);
  assert.match(PHPASNMPIFH, /function mp_snmp_ifh_mig_expected_indexes/);
  assert.match(PHPASNMPIFH, /function mp_snmp_ifh_mig_expected_fks/);
  assert.match(PHPASNMPIFH, /function mp_snmp_ifh_mig_expected_checks/);
  assert.match(PHPASNMPIFH, /partial_create_ok/);
  for (const metadata of [
    'GENERATION_EXPRESSION', 'SUB_PART', 'INDEX_TYPE', 'IS_VISIBLE', 'INDEX_COMMENT',
    'UNIQUE_CONSTRAINT_SCHEMA', 'UNIQUE_CONSTRAINT_NAME', 'UPDATE_RULE', 'DELETE_RULE',
    'MATCH_OPTION', 'ENFORCED',
  ]) {
    assert.ok(PHPASNMPIFH.includes(metadata),
      `protected interface-history verifier must pin ${metadata}`);
  }
  assert.match(CI, /php tools\/deploy\/tests\/snmp_interface_history_verifier_test\.php/,
    'CI must execute the pure SNMP interface-history verifier regression suite');
  assert.match(CI, /php tools\/deploy\/tests\/snmp_interface_history_migration_db_test\.php/,
    'CI must execute the SNMP interface-history migration against MySQL');
});

test('the SNMP interface-history artifact is exactly two additive direct-tenant CREATEs with no activation', () => {
  const sql = readN(MIGSNMPIFH_REL);
  const executable = sql.slice(sql.indexOf('SET NAMES utf8mb4;'));
  assert.equal((executable.match(/CREATE TABLE IF NOT EXISTS /g) || []).length, 2,
    'interface-history migration must create exactly two resource tables');
  assert.doesNotMatch(executable, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im,
    'interface-history migration must contain no DML or mutation of pre-existing objects');
  for (const table of ['network_interface_metric_samples', 'network_interface_metric_rollups']) {
    const create = executable.slice(executable.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`));
    assert.match(create.slice(0, create.indexOf('ENGINE=InnoDB')), /\btenant_id\s+INT UNSIGNED NOT NULL/,
      `${table} must carry required direct tenant ownership`);
  }
  assert.match(sql,
    /UNIQUE KEY uq_netifmetricsample_run_interface\s*\(tenant_id, device_id, interface_run_id, if_index\)/,
    'one immutable sample is allowed per exact run and interface');
  assert.match(sql, /in_discards\s+BIGINT UNSIGNED NULL[\s\S]*out_errors\s+BIGINT UNSIGNED NULL/,
    'all four bounded IF-MIB reliability counters must be represented');
  assert.match(sql, /metric_key\s+ENUM\('in_bps','out_bps','in_discards_per_sec',[\s\S]*'out_errors_per_sec'\)/,
    'rollups must be limited to the six exact per-interface metrics');
  assert.doesNotMatch(executable, /\b(?:is_enabled|notifications_enabled|polling_enabled)\b/i,
    'interface-history schema must not create an activation switch or enable runtime behavior');
});

test('php lint and the pure SNMP interface-history verifier pass', (t) => {
  for (const rel of [
    'tools/deploy/apply_snmp_interface_history_migration.php',
    'tools/deploy/tests/snmp_interface_history_verifier_test.php',
    'tools/deploy/tests/snmp_interface_history_migration_db_test.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/snmp_interface_history_verifier_test.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php unavailable in CI');
      t.skip('php not available');
      return;
    }
    assert.fail(`pure SNMP interface-history verifier failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL 13 CHECKS PASSED; FAIL=0/,
    'pure verifier must complete all thirteen exact-metadata checks');
});

test('the SNMP network-rule migration and both pin authorities match exactly', () => {
  const bytes = Buffer.from(readN(MIGSNMPNRULES_REL), 'utf8');
  assert.equal(bytes.length, 11586, 'SNMP network-rule migration byte-size drift');
  assert.equal(sha256(bytes), PINSNMPNRULES_FULL, 'SNMP network-rule full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'SNMP network-rule migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSNMPNRULES_EXEC,
    'SNMP network-rule executable SHA-256 drift');
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_PHASE7_3_SNMP_NRULES="${PINSNMPNRULES_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_PHASE7_3_SNMP_NRULES="${PINSNMPNRULES_EXEC}"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_PHASE7_3_SNMP_NRULES="${MIGSNMPNRULES_REL}"`));
  assert.ok(LIBM.includes('MPM_TABLE_PHASE7_3_SNMP_NRULES="network_rule_policies"'));
  assert.ok(PHPASNMPNRULES.includes(`const MP_SNMP_NRULE_MIG_FULL_SHA256='${PINSNMPNRULES_FULL}'`));
  assert.ok(PHPASNMPNRULES.includes(`const MP_SNMP_NRULE_MIG_EXEC_SHA256='${PINSNMPNRULES_EXEC}'`));
  assert.ok(PHPASNMPNRULES.includes("const MP_SNMP_NRULE_MIG_ID='phase7_3_snmp_network_rules'"));
  assert.match(REMOTE,
    /"\$MPM_ID_PHASE7_3_SNMP_NRULES"\) APPLIER="\$HERE\/apply_snmp_network_rules_migration\.php"/);
  for (const fn of ['expected_columns', 'expected_indexes', 'expected_fks', 'expected_checks']) {
    assert.match(PHPASNMPNRULES, new RegExp(`function mp_snmp_nrule_mig_${fn}`));
  }
  assert.match(PHPASNMPNRULES, /partial_create_ok/);
  for (const metadata of [
    'GENERATION_EXPRESSION', 'SUB_PART', 'INDEX_TYPE', 'IS_VISIBLE', 'INDEX_COMMENT',
    'UNIQUE_CONSTRAINT_SCHEMA', 'UNIQUE_CONSTRAINT_NAME', 'UPDATE_RULE', 'DELETE_RULE',
    'MATCH_OPTION', 'ENFORCED',
  ]) {
    assert.ok(PHPASNMPIFH.includes(metadata),
      `the hardened shared metadata verifier must pin ${metadata}`);
  }
  assert.match(PHPASNMPNRULES, /require_once __DIR__\.'\/apply_snmp_interface_history_migration\.php'/,
    'the network-rule applier must reuse the hardened exact metadata parser');
  assert.match(PHPASNMPNRULES, /mp_snmp_ifh_mig_columns[\s\S]*mp_snmp_ifh_mig_indexes[\s\S]*mp_snmp_ifh_mig_checks/,
    'the network-rule snapshot must actually call the shared exact column, index, and CHECK readers');
  assert.match(CI, /php tools\/deploy\/tests\/snmp_network_rules_verifier_test\.php/,
    'CI must execute the pure SNMP network-rule verifier regression suite');
  assert.match(CI, /php tools\/deploy\/tests\/snmp_network_rules_migration_db_test\.php/,
    'CI must execute the SNMP network-rule migration against MySQL');
});

test('the SNMP network-rule artifact is four additive direct-tenant default-off tables', () => {
  const sql = readN(MIGSNMPNRULES_REL);
  const executable = sql.slice(sql.indexOf('SET NAMES utf8mb4;'));
  assert.equal((executable.match(/CREATE TABLE IF NOT EXISTS /g) || []).length, 4,
    'network-rule migration must create exactly policy, state, alert, and delivery tables');
  assert.doesNotMatch(executable, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im,
    'network-rule migration must contain no DML or mutation of pre-existing objects');
  for (const table of [
    'network_rule_policies', 'network_rule_states', 'network_rule_alerts', 'network_rule_deliveries',
  ]) {
    const create = executable.slice(executable.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`));
    assert.match(create.slice(0, create.indexOf('ENGINE=InnoDB')), /\btenant_id\s+INT UNSIGNED NOT NULL/,
      `${table} must carry required direct tenant ownership`);
  }
  assert.match(sql, /is_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/,
    'network-rule policies must default disabled');
  assert.match(sql, /notifications_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/,
    'network-rule notifications must default disabled');
  assert.match(sql, /UNIQUE KEY uq_netrulealert_active \(tenant_id, active_policy_id\)/,
    'only one active incident is allowed per exact policy');
  assert.match(sql,
    /UNIQUE KEY uq_netruledelivery_event_target[\s\S]*\(tenant_id, network_rule_alert_id, event, channel, target\)/,
    'network-rule delivery enqueue must be event/target idempotent');
  assert.match(sql, /rule_kind\s+ENUM\('link_down','utilization','error_rate','discard_rate'\)/,
    'the migration must expose only the four reviewed typed rules');
});

test('php lint and the pure SNMP network-rule verifier pass', (t) => {
  for (const rel of [
    'tools/deploy/apply_snmp_network_rules_migration.php',
    'tools/deploy/tests/snmp_network_rules_verifier_test.php',
    'tools/deploy/tests/snmp_network_rules_migration_db_test.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
  let out;
  try {
    out = execFileSync('php', ['tools/deploy/tests/snmp_network_rules_verifier_test.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php unavailable in CI');
      t.skip('php not available');
      return;
    }
    assert.fail(`pure SNMP network-rule verifier failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL 13 CHECKS PASSED; FAIL=0/,
    'pure verifier must complete all thirteen exact-metadata checks');
});

test('the Self-Healing v2 migration, shell catalog, and sole PHP contract authority match exactly', () => {
  const bytes = Buffer.from(readN(MIGSELFHEALINGV2_REL), 'utf8');
  assert.equal(bytes.length, PINSELFHEALINGV2_SIZE, 'Self-Healing v2 tracked blob byte-size drift');
  assert.equal(sha256(bytes), PINSELFHEALINGV2_FULL, 'Self-Healing v2 full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'Self-Healing v2 migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINSELFHEALINGV2_EXEC,
    'Self-Healing v2 executable SHA-256 drift');

  assert.ok(LIBM.includes(`MPM_ID_SELF_HEALING_V2="self_healing_v2"`));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_SELF_HEALING_V2="${MIGSELFHEALINGV2_REL}"`));
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_SELF_HEALING_V2="${PINSELFHEALINGV2_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_SELF_HEALING_V2="${PINSELFHEALINGV2_EXEC}"`));
  assert.ok(LIBM.includes('MPM_MODE_SELF_HEALING_V2="100644"'));
  assert.ok(LIBM.includes(`MPM_SIZE_BYTES_SELF_HEALING_V2="${PINSELFHEALINGV2_SIZE}"`));
  assert.ok(LIBM.includes('MPM_TABLE_SELF_HEALING_V2="automation_v2_policies"'));
  assert.match(LIBM, /id" == "\$MPM_ID_SELF_HEALING_V2"/,
    'mpm_field must give Self-Healing v2 its own explicit catalog branch');
  assert.match(LIBM, /migration\/\$baseselfhealing/,
    'the migration archive allow-list must admit only the pinned Self-Healing v2 basename');
  assert.match(LIBM, /MPM_REPO_PATH_SELF_HEALING_V2[\s\S]*MPM_ID_SELF_HEALING_V2/,
    'the reverse basename mapping must resolve the Self-Healing v2 id');
  assert.match(LIBM, /size" != "\$MPM_SIZE_BYTES_SELF_HEALING_V2"/,
    'the runner must enforce the exact tracked Self-Healing v2 blob size');

  for (const [name, value] of [
    ['MP_SHV2_MIGRATION_ID', 'self_healing_v2'],
    ['MP_SHV2_MIGRATION_REPO_PATH', MIGSELFHEALINGV2_REL],
    ['MP_SHV2_MIGRATION_FULL_SHA256', PINSELFHEALINGV2_FULL],
    ['MP_SHV2_MIGRATION_EXEC_SHA256', PINSELFHEALINGV2_EXEC],
    ['MP_SHV2_MIGRATION_MODE', '100644'],
    ['MP_SHV2_MIGRATION_SIZE_BYTES', String(PINSELFHEALINGV2_SIZE)],
  ]) {
    assert.match(SELFHEALINGV2_CONTRACT,
      new RegExp(`const\\s+${name}\\s*=\\s*['"]?${value.replace(/[.*+?^${}()|[\\]\\]/g, '\\$&')}['"]?\\s*;`),
      `sole Self-Healing v2 PHP contract authority must pin ${name}`);
  }
  assert.match(PHPASELFHEALINGV2,
    /require_once __DIR__\s*\.\s*['"]\/self_healing_v2_migration_contract\.php['"]/,
    'the applier must consume the sole PHP migration contract authority');
  assert.match(REMOTE,
    /-f "\$HERE\/apply_self_healing_v2_migration\.php"/,
    'the all-applier preflight must require the Self-Healing v2 applier');
  assert.match(REMOTE,
    /-f "\$HERE\/self_healing_v2_migration_contract\.php"/,
    'the all-applier preflight must require the Self-Healing v2 contract beside its applier');
  assert.match(REMOTE,
    /"\$MPM_ID_SELF_HEALING_V2"\) APPLIER="\$HERE\/apply_self_healing_v2_migration\.php"/,
    'the pinned Self-Healing v2 id must dispatch only to its dedicated applier');
});

test('php lint passes on the Self-Healing v2 protected migration tooling', (t) => {
  for (const rel of [
    'tools/deploy/self_healing_v2_migration_contract.php',
    'tools/deploy/apply_self_healing_v2_migration.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
});

test('the script-catalog provenance migration, shell catalog, and sole PHP contract authority match exactly', () => {
  const bytes = Buffer.from(readN(MIGCATALOGPROVENANCE_REL), 'utf8');
  assert.equal(bytes.length, PINCATALOGPROVENANCE_SIZE, 'provenance tracked blob byte-size drift');
  assert.equal(sha256(bytes), PINCATALOGPROVENANCE_FULL, 'provenance full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'provenance migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINCATALOGPROVENANCE_EXEC,
    'provenance executable SHA-256 drift');

  assert.ok(LIBM.includes('MPM_ID_SCRIPT_CATALOG_PROVENANCE="script_catalog_provenance"'));
  assert.ok(LIBM.includes(`MPM_REPO_PATH_SCRIPT_CATALOG_PROVENANCE="${MIGCATALOGPROVENANCE_REL}"`));
  assert.ok(LIBM.includes(`MPM_FULL_SHA256_SCRIPT_CATALOG_PROVENANCE="${PINCATALOGPROVENANCE_FULL}"`));
  assert.ok(LIBM.includes(`MPM_EXEC_SHA256_SCRIPT_CATALOG_PROVENANCE="${PINCATALOGPROVENANCE_EXEC}"`));
  assert.ok(LIBM.includes('MPM_MODE_SCRIPT_CATALOG_PROVENANCE="100644"'));
  assert.ok(LIBM.includes(`MPM_SIZE_BYTES_SCRIPT_CATALOG_PROVENANCE="${PINCATALOGPROVENANCE_SIZE}"`));
  assert.ok(LIBM.includes('MPM_TABLE_SCRIPT_CATALOG_PROVENANCE="scripts"'));
  assert.match(LIBM, /id" == "\$MPM_ID_SCRIPT_CATALOG_PROVENANCE"/,
    'mpm_field must give provenance its own explicit catalog branch');
  assert.match(LIBM, /migration\/\$basecatalogprovenance/,
    'the archive allow-list must admit only the pinned provenance basename');
  assert.match(LIBM, /MPM_REPO_PATH_SCRIPT_CATALOG_PROVENANCE[\s\S]*MPM_ID_SCRIPT_CATALOG_PROVENANCE/,
    'the reverse basename mapping must resolve the provenance id');
  assert.match(LIBM, /size" != "\$MPM_SIZE_BYTES_SCRIPT_CATALOG_PROVENANCE"/,
    'the runner must enforce the exact tracked provenance blob size');

  for (const [name, value] of [
    ['MP_SCP_MIGRATION_ID', 'script_catalog_provenance'],
    ['MP_SCP_MIGRATION_REPO_PATH', MIGCATALOGPROVENANCE_REL],
    ['MP_SCP_MIGRATION_TABLE', 'scripts'],
    ['MP_SCP_MIGRATION_START_MARKER', 'SET NAMES utf8mb4;'],
    ['MP_SCP_MIGRATION_FULL_SHA256', PINCATALOGPROVENANCE_FULL],
    ['MP_SCP_MIGRATION_EXEC_SHA256', PINCATALOGPROVENANCE_EXEC],
    ['MP_SCP_MIGRATION_MODE', '100644'],
    ['MP_SCP_MIGRATION_SIZE_BYTES', String(PINCATALOGPROVENANCE_SIZE)],
    ['MP_SCP_MIGRATION_MAX_BYTES', '65536'],
    ['MP_SCP_MIGRATION_LOCK', 'milepost:migration:script_catalog_provenance'],
  ]) {
    assert.match(CATALOGPROVENANCE_CONTRACT,
      new RegExp(`const\\s+${name}\\s*=\\s*['"]?${value.replace(/[.*+?^${}()|[\\]\\]/g, '\\$&')}['"]?\\s*;`),
      `sole provenance PHP contract authority must pin ${name}`);
  }
  assert.match(PHPACATALOGPROVENANCE,
    /require_once __DIR__\s*\.\s*['"]\/script_catalog_provenance_migration_contract\.php['"]/,
    'the provenance applier must consume the sole PHP contract authority');
  assert.match(REMOTE, /-f "\$HERE\/apply_script_catalog_provenance_migration\.php"/,
    'the all-applier preflight must require the provenance applier');
  assert.match(REMOTE, /-f "\$HERE\/script_catalog_provenance_migration_contract\.php"/,
    'the all-applier preflight must require the provenance contract');
  assert.match(REMOTE,
    /"\$MPM_ID_SCRIPT_CATALOG_PROVENANCE"\) APPLIER="\$HERE\/apply_script_catalog_provenance_migration\.php"/,
    'the pinned provenance id must dispatch only to its dedicated applier');
});

test('php lint passes on the script-catalog provenance protected migration tooling', (t) => {
  for (const rel of [
    'tools/deploy/script_catalog_provenance_migration_contract.php',
    'tools/deploy/apply_script_catalog_provenance_migration.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail(`php -l failed for ${rel}:\n${(e.stdout || '') + (e.stderr || '')}`);
    }
  }
});

test('the script-community foundation migration, shell catalog, and sole PHP contract authority match exactly', () => {
  const bytes = Buffer.from(readN(MIGCOMMUNITYFOUNDATION_REL), 'utf8');
  assert.equal(bytes.length, PINCOMMUNITYFOUNDATION_SIZE, 'community tracked blob byte-size drift');
  assert.equal(sha256(bytes), PINCOMMUNITYFOUNDATION_FULL, 'community full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'community migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINCOMMUNITYFOUNDATION_EXEC,
    'community executable SHA-256 drift');

  assert.ok(LIBM.includes('MPM_ID_SCRIPT_COMMUNITY_FOUNDATION="script_community_foundation"'));
  assert.ok(LIBM.includes('MPM_REPO_PATH_SCRIPT_COMMUNITY_FOUNDATION="' + MIGCOMMUNITYFOUNDATION_REL + '"'));
  assert.ok(LIBM.includes('MPM_FULL_SHA256_SCRIPT_COMMUNITY_FOUNDATION="' + PINCOMMUNITYFOUNDATION_FULL + '"'));
  assert.ok(LIBM.includes('MPM_EXEC_SHA256_SCRIPT_COMMUNITY_FOUNDATION="' + PINCOMMUNITYFOUNDATION_EXEC + '"'));
  assert.ok(LIBM.includes('MPM_MODE_SCRIPT_COMMUNITY_FOUNDATION="100644"'));
  assert.ok(LIBM.includes('MPM_SIZE_BYTES_SCRIPT_COMMUNITY_FOUNDATION="' + PINCOMMUNITYFOUNDATION_SIZE + '"'));
  assert.ok(LIBM.includes('MPM_MAX_BYTES_SCRIPT_COMMUNITY_FOUNDATION="65536"'));
  assert.ok(LIBM.includes('MPM_TABLE_SCRIPT_COMMUNITY_FOUNDATION="script_community_publications"'));
  assert.match(LIBM, /id" == "\$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION"/,
    'mpm_field must give community foundation its own explicit catalog branch');
  assert.match(LIBM, /migration\/\$basecommunity/,
    'the archive allow-list must admit only the pinned community basename');
  assert.match(LIBM,
    /MPM_REPO_PATH_SCRIPT_COMMUNITY_FOUNDATION[\s\S]*MPM_ID_SCRIPT_COMMUNITY_FOUNDATION/,
    'the reverse basename mapping must resolve the community id');
  assert.match(LIBM, /size" != "\$MPM_SIZE_BYTES_SCRIPT_COMMUNITY_FOUNDATION"/,
    'the runner must enforce the exact tracked community blob size');

  for (const [name, value] of [
    ['MP_SCFM_MIGRATION_ID', 'script_community_foundation'],
    ['MP_SCFM_MIGRATION_REPO_PATH', MIGCOMMUNITYFOUNDATION_REL],
    ['MP_SCFM_MIGRATION_START_MARKER', 'SET NAMES utf8mb4;'],
    ['MP_SCFM_MIGRATION_FULL_SHA256', PINCOMMUNITYFOUNDATION_FULL],
    ['MP_SCFM_MIGRATION_EXEC_SHA256', PINCOMMUNITYFOUNDATION_EXEC],
    ['MP_SCFM_MIGRATION_MODE', '100644'],
    ['MP_SCFM_MIGRATION_SIZE_BYTES', String(PINCOMMUNITYFOUNDATION_SIZE)],
    ['MP_SCFM_MIGRATION_MAX_BYTES', '65536'],
    ['MP_SCFM_MIGRATION_LOCK', 'milepost:migration:script_community_foundation'],
    ['MP_SCFM_APPLY_CONFIRMATION', 'APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION'],
    ['MP_SCFM_TOOL_SYNC_CONFIRMATION_PREFIX', 'SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR '],
    ['MP_SCFM_PUBLICATIONS_TABLE', 'script_community_publications'],
    ['MP_SCFM_WITHDRAWALS_TABLE', 'script_community_withdrawals'],
  ]) {
    const escaped = value.replace(/[.*+?^$()|[\]{}\\]/g, '\\$&');
    assert.match(COMMUNITYFOUNDATION_CONTRACT,
      new RegExp('const\\s+' + name + '\\s*=\\s*[\\\'"]?' + escaped + '[\\\'"]?\\s*;'),
      'sole community PHP contract authority must pin ' + name);
  }
  assert.match(PHPACOMMUNITYFOUNDATION,
    /require_once __DIR__\s*\.\s*['"]\/script_community_foundation_migration_contract\.php['"]/,
    'the community applier must consume the sole PHP migration contract authority');
  assert.match(REMOTE, /-f "\$HERE\/apply_script_community_foundation_migration\.php"/,
    'the all-applier preflight must require the community applier');
  assert.match(REMOTE, /-f "\$HERE\/script_community_foundation_migration_contract\.php"/,
    'the all-applier preflight must require the community contract');
  assert.match(REMOTE,
    /"\$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION"\) APPLIER="\$HERE\/apply_script_community_foundation_migration\.php"/,
    'the pinned community id must dispatch only to its dedicated applier');
});

test('php lint passes on the script-community foundation protected migration tooling', (t) => {
  for (const rel of [
    'tools/deploy/script_community_foundation_migration_contract.php',
    'tools/deploy/apply_script_community_foundation_migration.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail('php -l failed for ' + rel + ':\n' + (e.stdout || '') + (e.stderr || ''));
    }
  }
});

test('the script-community Mine-index migration, shell catalog, and sole PHP contract authority match exactly', () => {
  const bytes = Buffer.from(readN(MIGCOMMUNITYMINEINDEX_REL), 'utf8');
  assert.equal(bytes.length, PINCOMMUNITYMINEINDEX_SIZE, 'Mine-index tracked blob byte-size drift');
  assert.equal(sha256(bytes), PINCOMMUNITYMINEINDEX_FULL, 'Mine-index full SHA-256 drift');
  const marker = Buffer.from('SET NAMES utf8mb4;');
  const idx = bytes.indexOf(marker);
  assert.ok(idx >= 0, 'Mine-index migration must retain its executable section');
  assert.equal(sha256(bytes.subarray(idx)), PINCOMMUNITYMINEINDEX_EXEC,
    'Mine-index executable SHA-256 drift');

  assert.ok(LIBM.includes('MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX="script_community_mine_index"'));
  assert.ok(LIBM.includes('MPM_REPO_PATH_SCRIPT_COMMUNITY_MINE_INDEX="' + MIGCOMMUNITYMINEINDEX_REL + '"'));
  assert.ok(LIBM.includes('MPM_FULL_SHA256_SCRIPT_COMMUNITY_MINE_INDEX="' + PINCOMMUNITYMINEINDEX_FULL + '"'));
  assert.ok(LIBM.includes('MPM_EXEC_SHA256_SCRIPT_COMMUNITY_MINE_INDEX="' + PINCOMMUNITYMINEINDEX_EXEC + '"'));
  assert.ok(LIBM.includes('MPM_MODE_SCRIPT_COMMUNITY_MINE_INDEX="100644"'));
  assert.ok(LIBM.includes('MPM_SIZE_BYTES_SCRIPT_COMMUNITY_MINE_INDEX="' + PINCOMMUNITYMINEINDEX_SIZE + '"'));
  assert.ok(LIBM.includes('MPM_MAX_BYTES_SCRIPT_COMMUNITY_MINE_INDEX="65536"'));
  assert.ok(LIBM.includes('MPM_TABLE_SCRIPT_COMMUNITY_MINE_INDEX="script_community_publications"'));
  assert.match(LIBM, /id" == "\$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX"/,
    'mpm_field must give the Mine index its own explicit catalog branch');
  assert.match(LIBM, /migration\/\$basemineindex/,
    'the archive allow-list must admit only the pinned Mine-index basename');
  assert.match(LIBM,
    /MPM_REPO_PATH_SCRIPT_COMMUNITY_MINE_INDEX[\s\S]*MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX/,
    'the reverse basename mapping must resolve the Mine-index id');
  assert.match(LIBM, /size" != "\$MPM_SIZE_BYTES_SCRIPT_COMMUNITY_MINE_INDEX"/,
    'the runner must enforce the exact tracked Mine-index blob size');

  for (const [name, value] of [
    ['MP_SCMI_MIGRATION_ID', 'script_community_mine_index'],
    ['MP_SCMI_MIGRATION_REPO_PATH', MIGCOMMUNITYMINEINDEX_REL],
    ['MP_SCMI_MIGRATION_START_MARKER', 'SET NAMES utf8mb4;'],
    ['MP_SCMI_MIGRATION_FULL_SHA256', PINCOMMUNITYMINEINDEX_FULL],
    ['MP_SCMI_MIGRATION_EXEC_SHA256', PINCOMMUNITYMINEINDEX_EXEC],
    ['MP_SCMI_MIGRATION_MODE', '100644'],
    ['MP_SCMI_MIGRATION_SIZE_BYTES', String(PINCOMMUNITYMINEINDEX_SIZE)],
    ['MP_SCMI_MIGRATION_MAX_BYTES', '65536'],
    ['MP_SCMI_LOCK_WAIT_SECONDS', '5'],
    ['MP_SCMI_MIGRATION_LOCK', 'milepost:migration:script_community_mine_index'],
    ['MP_SCMI_APPLY_CONFIRMATION', 'APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION'],
    ['MP_SCMI_TOOL_SYNC_CONFIRMATION_PREFIX', 'SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR '],
    ['MP_SCMI_PUBLICATIONS_TABLE', 'script_community_publications'],
    ['MP_SCMI_INDEX', 'idx_scriptcommunitypub_publisher_id'],
  ]) {
    const escaped = value.replace(/[.*+?^$()|[\]{}\\]/g, '\\$&');
    assert.match(COMMUNITYMINEINDEX_CONTRACT,
      new RegExp('const\\s+' + name + '\\s*=\\s*[\\\'"]?' + escaped + '[\\\'"]?\\s*;'),
      'sole Mine-index PHP contract authority must pin ' + name);
  }
  assert.match(PHPACOMMUNITYMINEINDEX,
    /require_once __DIR__\s*\.\s*['"]\/script_community_mine_index_migration_contract\.php['"]/,
    'the Mine-index applier must consume the sole PHP migration contract authority');
  assert.match(REMOTE, /-f "\$HERE\/apply_script_community_mine_index_migration\.php"/,
    'the all-applier preflight must require the Mine-index applier');
  assert.match(REMOTE, /-f "\$HERE\/script_community_mine_index_migration_contract\.php"/,
    'the all-applier preflight must require the Mine-index contract');
  assert.match(REMOTE,
    /"\$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX"\) APPLIER="\$HERE\/apply_script_community_mine_index_migration\.php"/,
    'the pinned Mine-index id must dispatch only to its dedicated applier');
});

test('php lint passes on the script-community Mine-index protected migration tooling', (t) => {
  for (const rel of [
    'tools/deploy/script_community_mine_index_migration_contract.php',
    'tools/deploy/apply_script_community_mine_index_migration.php',
  ]) {
    try { execFileSync('php', ['-l', rel], { cwd: REPO_ROOT }); }
    catch (e) {
      if (e && e.code === 'ENOENT') {
        if (IN_CI) assert.fail('php unavailable in CI');
        t.skip('php not available');
        return;
      }
      assert.fail('php -l failed for ' + rel + ':\n' + (e.stdout || '') + (e.stderr || ''));
    }
  }
});

test('script-catalog provenance recovery is atomic, empty-before-receipt, and receipt-aware', () => {
  assert.match(REMOTE, /elif \[\[ "\$MIG_ID" == "\$MPM_ID_SCRIPT_CATALOG_PROVENANCE" \]\]; then/,
    'provenance needs an explicit pre-state branch');
  assert.match(REMOTE, /SCRIPT_CATALOG_PROVENANCE_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated retries must require the strict identity-bound receipt verifier');
  assert.match(REMOTE, /"\$PRE_DRIFT" == "true" \|\| "\$PRE_PARTIAL_CREATE_OK" == "true"/,
    'partial or malformed provenance objects must fail before backup or apply');
  assert.match(REMOTE, /"\$PRE_SCHEMA_OK" == "true"[\s\S]*"\$PRE_ROWS" == "0"[\s\S]*find_verified_script_catalog_provenance_intent/,
    'receipt-gap recovery must require an exact empty final state and verified intent');
  assert.match(REMOTE, /populated \$TABLE catalog-provenance schema exists without a matching receipt/,
    'a populated final schema without its receipt must fail closed');
  assert.match(REMOTE, /MIGRATION APPLIED:[^\n]*(?:no backfill|zero provenance)/i,
    'fresh apply must explicitly close the no-backfill postcondition');
});

test('script-community foundation recovery admits only exact empty S1/S2 and receipt-bound S3', () => {
  assert.match(REMOTE, /elif \[\[ "\$MIG_ID" == "\$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION" \]\]; then/,
    'community foundation needs an explicit hybrid pre-state branch');
  assert.match(REMOTE,
    /SCRIPT_COMMUNITY_FOUNDATION_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated retries must require the strict identity-bound receipt verifier');
  assert.match(REMOTE,
    /"\$PRE_DRIFT" == "true" \|\| "\$PRE_RECOVERY_STATE" == "DRIFT"[\s\S]*wrong-order, malformed, nonempty-prefix, reserved-prefix-colliding/,
    'wrong-order, nonempty, reserved-prefix, and malformed states must fail before backup');
  assert.match(REMOTE,
    /"\$PRE_RECOVERY_STATE" == "S1" \|\| "\$PRE_RECOVERY_STATE" == "S2"[\s\S]*"\$PRE_PARTIAL_CREATE_OK" == "true" && "\$PRE_ROWS" == "0"[\s\S]*find_verified_script_community_foundation_intent/,
    'only exact empty S1/S2 plus the original verified intent may resume');
  assert.match(REMOTE, /SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY="true"/,
    'S1/S2 recovery must set its dedicated original-backup reuse marker');
  assert.match(REMOTE,
    /\$\{SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY:-false\}" == "true"[\s\S]*BACKUP_FILE="\$MP_BACKUP_ROOT\/\$RECOVERY_BACKUP_BASE"/,
    'the community recovery marker must reuse the original verified backup');
  assert.match(REMOTE,
    /\$\{SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY:-false\}" != "true"[\s\S]*INTENT_FILE="\$MP_BACKUP_ROOT\/milepost-migration-intent-/,
    'S1/S2 recovery must suppress creation of a replacement intent');
  assert.match(REMOTE,
    /"\$PRE_RECOVERY_STATE" == "S3"[\s\S]*"\$PRE_ROWS" == "0"[\s\S]*find_verified_script_community_foundation_intent/,
    'receipt-gap recovery must require exact empty S3 plus the original verified intent');
  assert.match(REMOTE, /populated script-community S3 exists without a matching receipt/,
    'populated S3 without its strict receipt must fail closed');
  assert.match(REMOTE,
    /MIGRATION APPLIED: immutable script-community publication\/withdrawal evidence[\s\S]*no backfill, executable script, approval, schedule, automation, job, dispatch, or activation created/,
    'fresh/resumed apply must explicitly close the empty and inert postcondition');
});

test('script-community Mine-index recovery is populated, intent-bound, and row-preserving', () => {
  assert.match(REMOTE, /elif \[\[ "\$MIG_ID" == "\$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX" \]\]; then/,
    'Mine index needs an explicit I0/I1 pre-state branch');
  assert.match(REMOTE,
    /PRE_FOUNDATION_SCHEMA_OK="\$\(pre_field foundation_schema_ok\)"[\s\S]*PRE_ROWS_ARE_PUBLICATION_ROWS="\$\(pre_field row_count_is_publication_row_count\)"[\s\S]*PRE_INDEX_EXISTS="\$\(pre_field index_exists\)"[\s\S]*PRE_INDEX_OK="\$\(pre_field index_ok\)"/,
    'the runner must consume the full Mine-index state contract');
  assert.match(REMOTE,
    /SCRIPT_COMMUNITY_MINE_INDEX_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'I1 idempotency must require the strict identity-bound receipt verifier');
  assert.match(REMOTE,
    /"\$PRE_RECOVERY_STATE" == "I1"[\s\S]*"\$PRE_FOUNDATION_SCHEMA_OK" == "true"[\s\S]*"\$PRE_INDEX_OK" == "true"[\s\S]*find_verified_script_community_mine_index_intent/,
    'receipt-gap recovery must require exact I1 plus the original verified intent and backup');
  assert.match(REMOTE,
    /MIGRATION RECOVERED: exact script-community Mine-index I1 verified with \$\{PRE_ROWS\} publication rows preserved;[\s\S]*ALTER was not rerun/,
    'populated recovery must be no-DDL and disclose the preserved bounded row count');
  assert.match(REMOTE,
    /"\$PRE_RECOVERY_STATE" == "I0"[\s\S]*"\$PRE_FOUNDATION_SCHEMA_OK" == "true"[\s\S]*"\$PRE_INDEX_EXISTS" == "false"[\s\S]*"\$PRE_DRIFT" == "false"/,
    'fresh apply must begin only at the exact foundation I0 state');
  assert.match(REMOTE,
    /"\$MIG_ID" == "\$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX"[\s\S]*apply_rows" =~ \^\[0-9\]\+\$ && "\$apply_rows" == "\$PRE_ROWS"[\s\S]*"\$APPLY_RECOVERY_STATE" == "I1"[\s\S]*"\$APPLY_INDEX_OK" == "true"/,
    'post-apply verification must require exact I1 and the unchanged publication row count');
  const zeroRowGuard = REMOTE.slice(
    REMOTE.indexOf('# 4A.4 additionally requires the new table to be EMPTY'),
    REMOTE.indexOf('# ── Bounded receipt OUTSIDE the application root')
  );
  assert.ok(zeroRowGuard.length > 0, 'the legacy zero-row guard must remain identifiable');
  assert.doesNotMatch(zeroRowGuard, /MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX/,
    'the populated Mine-index migration must never be reduced to the legacy zero-row guard');
  assert.match(REMOTE,
    /MIGRATION APPLIED: script-community Mine publisher-history index verified exact at I1 \(\$\{apply_rows\} publication rows preserved; no publication, withdrawal, import, executable script, approval, schedule, automation, job, dispatch, or activation created\)/,
    'success must close both row preservation and the dark inert boundary');
});

test('Self-Healing v2 protected recovery is policies-first, empty-before-receipt, and receipt-aware', () => {
  assert.match(REMOTE, /elif \[\[ "\$MIG_ID" == "\$MPM_ID_SELF_HEALING_V2" \]\]; then/,
    'Self-Healing v2 needs an explicit pre-state branch');
  assert.match(REMOTE, /SELF_HEALING_V2_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated retries must require the strict identity-bound receipt verifier');
  assert.match(REMOTE, /"\$PRE_DRIFT" == "true"[\s\S]*pinned resumable empty policies-first prefix/,
    'malformed and outcomes-first states must fail before backup or apply');
  assert.match(REMOTE,
    /"\$PRE_ROWS" == "0" && \( "\$PRE_SCHEMA_OK" == "true" \|\| "\$PRE_PARTIAL_CREATE_OK" == "true" \)/,
    'pre-receipt recovery must require every present Self-Healing v2 table to be empty');
  assert.match(REMOTE, /find_verified_self_healing_v2_intent/,
    'prefix and receipt-gap recovery must verify the original intent and backup');
  assert.match(REMOTE, /SELF_HEALING_V2_PARTIAL_RECOVERY/,
    'the exact policies-first prefix must reuse its original backup');
  assert.match(REMOTE, /MIGRATION APPLIED: both Self-Healing v2 policy and outcome tables verified exact and empty/,
    'fresh/resumed apply must explicitly close the two-table empty postcondition');
});

test('the catalog is a fixed fifty-two-id selection with no arbitrary path/SQL/command input', () => {
  // The catalog legitimately pins EXACTLY fifty-two migrations (4A.4 table + 4A.8 ENUM widen + 6.1c isolation
  // column/seed + 6.1c jobs.job_type ENUM widen + the Phase 7 T-2 tenancy schema + the Phase 7 T-6
  // tenant_settings table — the fifth was added deliberately under founder ruling R1, which requires
  // tenancy migrations to ship through the PROTECTED mechanism rather than an ad-hoc SSH session, and
  // the sixth follows the same ruling in endgame Slice C, the seventh is the automated provisioning
  // receipt table, the eighth is per-user onboarding presentation state, the ninth is recurring
  // patch scheduling, the tenth is the empty/default-off SNMP foundation, the eleventh is its
  // client-owned secrets/status/test extension, the twelfth is its inert health evidence schema, and the
  // thirteenth is the separate default-off network-device availability-alert resource family, and the
  // fourteenth is the inert bounded interface snapshot/rate resource family, the fifteenth is the
  // inert exact-device LLDP topology snapshot family, the sixteenth is bounded per-interface
  // metric history and rollups, the seventeenth is the default-off typed network-rule family, and the
  // eighteenth is the inert two-table Self-Healing v2 policy/outcome verification family, and the
  // nineteenth is additive script-catalog provenance for tenant-owned copy-on-import identity, and the
  // twentieth is the dark script-community publication/withdrawal/private-copy foundation, and the
  // twenty-first is its row-preserving Mine publisher-history index tail, the twenty-second is the
  // additive tenant-owned Smarter Alerts workflow table, the twenty-third is the clients suite identity
  // plus durable managed-customer outbox, the twenty-fourth is the dormant destination-specific 8 West ID
  // binding/outbox foundation, the twenty-fifth is Westy's dedicated provider-health and failure-only
  // outbox pair, the twenty-sixth is the Phase 6.3 Westy diagnostics per-user permission column
  // plus the tenant-owned session and append-only probe-ledger tables, and the twenty-eightth is the
  // Phase 6.3b session-owned append-only Westy diagnostics follow-up ledger, and the
  // twenty-ninth is the Bitdefender Phase 2D deployment ledger — the FIRST protected
  // migration that also touches a live production table, widening the jobs.job_type ENUM,
  // which is why its contract pins that statement's entire text). The thirtieth adds the
  // immutable customer-specific deployment sidecar without modifying those existing tables. The guard
  // pins that exact set: still fixed-selection-only, still no arbitrary path/SQL/command input.
  const knownBlock = (LIBM.match(/mpm_is_known_id\(\)\s*\{([\s\S]*?)\n\}/) || [])[1] || '';
  const knownIds = knownBlock.match(/\$MPM_ID_[A-Z0-9_]+/g) || [];
  assert.deepEqual(knownIds, [
    '$MPM_ID_PHASE4A4', '$MPM_ID_PHASE4A8', '$MPM_ID_PHASE6_1C', '$MPM_ID_PHASE6_1C_JE',
    '$MPM_ID_PHASE7_T2', '$MPM_ID_PHASE7_T6', '$MPM_ID_TENANT_PROVISION',
    '$MPM_ID_ONBOARDING_TUTORIAL', '$MPM_ID_PHASE3_PATCHING', '$MPM_ID_PHASE7_3_SNMP',
    '$MPM_ID_PHASE7_3_SNMP_CLIENT', '$MPM_ID_PHASE7_3_SNMP_HEALTH', '$MPM_ID_PHASE7_3_SNMP_ALERTS',
    '$MPM_ID_PHASE7_3_SNMP_INTERFACES', '$MPM_ID_PHASE7_3_SNMP_LLDP', '$MPM_ID_PHASE7_3_SNMP_IFH',
    '$MPM_ID_PHASE7_3_SNMP_NRULES', '$MPM_ID_SELF_HEALING_V2', '$MPM_ID_SCRIPT_CATALOG_PROVENANCE',
    '$MPM_ID_SCRIPT_COMMUNITY_FOUNDATION', '$MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX', '$MPM_ID_SMARTER_ALERTS',
    '$MPM_ID_MANAGED_CUSTOMER_OUTBOX', '$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX', '$MPM_ID_MANAGED_PROVIDERS', '$MPM_ID_BUSINESS_SIGNUPS',
    '$MPM_ID_WESTY_FAILURE_OUTBOX', '$MPM_ID_WESTY_DIAGNOSTICS', '$MPM_ID_WESTY_DIAG_FOLLOWUPS', '$MPM_ID_WESTY_ALERT_WORKFLOWS',
    '$MPM_ID_BITDEFENDER_DEPLOYMENTS', '$MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS', '$MPM_ID_REPAIR_EXECUTION', '$MPM_ID_WESTY_ALERT_QUEUE', '$MPM_ID_WESTY_CAPABILITY_POLICY', '$MPM_ID_ENDPOINT_TERMINAL', '$MPM_ID_ENDPOINT_SHELL', '$MPM_ID_DESKTOP_SESSIONS', '$MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS', '$MPM_ID_CUSTOMER_DEVICE_OPERATIONS', '$MPM_ID_CUSTOMER_WORKSPACE', '$MPM_ID_CUSTOMER_SECURITY_ORDERS', '$MPM_ID_REPAIR_RECONCILIATION', '$MPM_ID_CENTRAL_DEVICES', '$MPM_ID_ALERT_IGNORES', '$MPM_ID_ANDROID_DEVICE_MANAGEMENT',
    '$MPM_ID_NATIVE_AGENT_OPERATIONS', '$MPM_ID_AGENT_UPDATE_POLICY', '$MPM_ID_ANDROID_DEVICE_OPERATIONS', '$MPM_ID_UNIFI_NETWORK', '$MPM_ID_UNIFI_ACCOUNT_SITES', '$MPM_ID_TENANT_BRANDING',
    '$MPM_ID_CUSTOMER_BENEFIT_PROTECTION', '$MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS', '$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS',
    '$MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS', '$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES',
  ], 'mpm_is_known_id must accept exactly the fifty-seven pinned identifiers (and nothing else)');
  assert.ok(LIBM.includes('MPM_ID_PHASE4A4="phase4a4_approval_table"'), 'the 4A.4 migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_BITDEFENDER_DEPLOYMENTS="bitdefender_deployments"'), 'the Bitdefender 2D migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE4A8="phase4a8_assistant_enum"'), 'the 4A.8 migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE6_1C="phase6_1c_isolation"'), 'the 6.1c migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE6_1C_JE="phase6_1c_jobs_enum"'), 'the 6.1c jobs-enum migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_T2="phase7_t2_tenancy"'), 'the Phase 7 T-2 migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_T6="phase7_t6_tenant_settings"'), 'the Phase 7 T-6 migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_TENANT_PROVISION="tenant_provision_requests"'), 'the provisioning migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_ONBOARDING_TUTORIAL="onboarding_tutorial_state"'), 'the onboarding tutorial migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE3_PATCHING="phase3_recurring_patching"'), 'the recurring-patching migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP="phase7_3_snmp_foundation"'), 'the SNMP foundation migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_CLIENT="phase7_3_snmp_client_secrets"'), 'the SNMP client-secrets migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_HEALTH="phase7_3_snmp_health_monitoring"'), 'the SNMP health-monitoring migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_ALERTS="phase7_3_snmp_network_alerts"'), 'the SNMP network-alert migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_INTERFACES="phase7_3_snmp_interfaces"'), 'the SNMP interfaces migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_LLDP="phase7_3_snmp_lldp_topology"'), 'the SNMP LLDP migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_IFH="phase7_3_snmp_interface_history"'), 'the SNMP interface-history migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_PHASE7_3_SNMP_NRULES="phase7_3_snmp_network_rules"'), 'the SNMP network-rule migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_SELF_HEALING_V2="self_healing_v2"'), 'the Self-Healing v2 migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_SCRIPT_CATALOG_PROVENANCE="script_catalog_provenance"'), 'the script-catalog provenance migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_SCRIPT_COMMUNITY_FOUNDATION="script_community_foundation"'), 'the script-community foundation migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX="script_community_mine_index"'), 'the script-community Mine-index migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_SMARTER_ALERTS="smarter_alerts_v1"'), 'the Smarter Alerts migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_MANAGED_CUSTOMER_OUTBOX="managed_customer_outbox"'), 'the managed-customer outbox migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX="managed_customer_identity_outbox"'), 'the managed-customer identity outbox migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_WESTY_FAILURE_OUTBOX="westy_failure_outbox"'), 'the Westy failure outbox migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_WESTY_DIAGNOSTICS="westy_diagnostics"'), 'the Westy diagnostics migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_WESTY_DIAG_FOLLOWUPS="westy_diag_followups"'), 'the Westy diagnostics follow-ups migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_ANDROID_DEVICE_MANAGEMENT="android_device_management"'), 'the Android device-management migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_NATIVE_AGENT_OPERATIONS="native_agent_operations"'), 'the native operations migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_ANDROID_DEVICE_OPERATIONS="android_device_operations"'), 'the Android operations migration id must be pinned');
  assert.ok(LIBM.includes('MPM_ID_WESTY_CAPABILITY_POLICY="westy_capability_policy"'), 'the tenant capability policy migration id must be pinned');
  // Exactly fifty-seven catalog ids exist; growth requires this guard to change intentionally.
  const idDefs = LIBM.match(/MPM_ID_[A-Z0-9_]+="/g) || [];
  assert.deepEqual([...new Set(idDefs)].sort(),
    ['MPM_ID_AGENT_UPDATE_POLICY="', 'MPM_ID_ALERT_IGNORES="', 'MPM_ID_ANDROID_DEVICE_MANAGEMENT="', 'MPM_ID_ANDROID_DEVICE_OPERATIONS="', 'MPM_ID_BITDEFENDER_CUSTOMER_DEPLOYMENTS="', 'MPM_ID_BITDEFENDER_DEPLOYMENTS="', 'MPM_ID_BUSINESS_SIGNUPS="', 'MPM_ID_CENTRAL_DEVICES="', 'MPM_ID_CUSTOMER_BENEFIT_EMPLOYEE_ATTRIBUTIONS="', 'MPM_ID_CUSTOMER_BENEFIT_PROTECTION="', 'MPM_ID_CUSTOMER_DEVICE_OPERATIONS="', 'MPM_ID_CUSTOMER_PORTAL_ENROLLMENTS="', 'MPM_ID_CUSTOMER_PROTECTION_REPLACEMENTS="', 'MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="', 'MPM_ID_CUSTOMER_SECURITY_ORDERS="', 'MPM_ID_CUSTOMER_SECURITY_ORDER_ASSOCIATIONS="', 'MPM_ID_CUSTOMER_WORKSPACE="', 'MPM_ID_DESKTOP_SESSIONS="', 'MPM_ID_ENDPOINT_SHELL="', 'MPM_ID_ENDPOINT_TERMINAL="', 'MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX="', 'MPM_ID_MANAGED_CUSTOMER_OUTBOX="', 'MPM_ID_MANAGED_PROVIDERS="', 'MPM_ID_NATIVE_AGENT_OPERATIONS="', 'MPM_ID_ONBOARDING_TUTORIAL="', 'MPM_ID_PHASE3_PATCHING="', 'MPM_ID_PHASE4A4="', 'MPM_ID_PHASE4A8="', 'MPM_ID_PHASE6_1C="', 'MPM_ID_PHASE6_1C_JE="', 'MPM_ID_PHASE7_3_SNMP="', 'MPM_ID_PHASE7_3_SNMP_ALERTS="', 'MPM_ID_PHASE7_3_SNMP_CLIENT="', 'MPM_ID_PHASE7_3_SNMP_HEALTH="', 'MPM_ID_PHASE7_3_SNMP_IFH="', 'MPM_ID_PHASE7_3_SNMP_INTERFACES="', 'MPM_ID_PHASE7_3_SNMP_LLDP="', 'MPM_ID_PHASE7_3_SNMP_NRULES="', 'MPM_ID_PHASE7_T2="', 'MPM_ID_PHASE7_T6="', 'MPM_ID_REPAIR_EXECUTION="', 'MPM_ID_REPAIR_RECONCILIATION="', 'MPM_ID_SCRIPT_CATALOG_PROVENANCE="', 'MPM_ID_SCRIPT_COMMUNITY_FOUNDATION="', 'MPM_ID_SCRIPT_COMMUNITY_MINE_INDEX="', 'MPM_ID_SELF_HEALING_V2="', 'MPM_ID_SMARTER_ALERTS="', 'MPM_ID_TENANT_BRANDING="', 'MPM_ID_TENANT_PROVISION="', 'MPM_ID_UNIFI_ACCOUNT_SITES="', 'MPM_ID_UNIFI_NETWORK="', 'MPM_ID_WESTY_ALERT_QUEUE="', 'MPM_ID_WESTY_ALERT_WORKFLOWS="', 'MPM_ID_WESTY_CAPABILITY_POLICY="', 'MPM_ID_WESTY_DIAGNOSTICS="', 'MPM_ID_WESTY_DIAG_FOLLOWUPS="', 'MPM_ID_WESTY_FAILURE_OUTBOX="'],
    'the catalog must contain EXACTLY the fifty-seven pinned migration ids');
  // EVERY id resolves through its OWN explicit mpm_field branch. A trailing catch-all branch used to hand
  // back the LAST entry's path + checksums, so an id added to mpm_is_known_id but forgotten in mpm_field
  // would have silently built and verified a DIFFERENT migration under the new label.
  const fieldIds = LIBM.match(/\$id" == "\$MPM_ID_[A-Z0-9_]+"/g) || [];
  assert.equal([...new Set(fieldIds)].length, 57, 'mpm_field must branch explicitly on all fifty-seven ids');
  assert.match(LIBM, /mp_die "migration id has no pinned fields: refused"/,
    'mpm_field must fail closed instead of falling through to another entry’s pins');
  // build + remote refuse an unknown id up front.
  assert.match(BUILDM, /mpm_is_known_id "\$MIG_ID" \|\| mp_die/, 'build_migration must refuse an unknown id');
});

test('each migration confirmation phrase is distinct from the deploy phrase and per-id', () => {
  assert.match(CONFIRM, /APPLY MILEPOST PHASE4A4 MIGRATION/, '4A.4 must require its distinct phrase');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE4A8 MIGRATION/, '4A.8 must require its distinct phrase');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE6_1C MIGRATION/, '6.1c must require its distinct phrase');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE6_1C JOBS ENUM MIGRATION/, '6.1c jobs-enum must require its distinct phrase');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7 T2 TENANCY MIGRATION/, 'T-2 must require its distinct phrase');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION/, 'T-6 must require its distinct phrase');
  assert.match(CONFIRM, /phase7_t6_tenant_settings\)/, 'the gate must branch on the T-6 selection');
  assert.match(CONFIRM, /APPLY MILEPOST TENANT PROVISIONING MIGRATION/, 'provisioning must require its distinct phrase');
  assert.match(CONFIRM, /tenant_provision_requests\)/, 'the gate must branch on the provisioning selection');
  assert.match(CONFIRM, /APPLY MILEPOST ONBOARDING TUTORIAL STATE MIGRATION/, 'onboarding tutorial must require its distinct phrase');
  assert.match(CONFIRM, /onboarding_tutorial_state\)/, 'the gate must branch on the onboarding tutorial selection');
  assert.match(CONFIRM, /APPLY MILEPOST RECURRING PATCHING MIGRATION/, 'recurring patching must require its distinct phrase');
  assert.match(CONFIRM, /phase3_recurring_patching\)/, 'the gate must branch on recurring patching');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP FOUNDATION MIGRATION/, 'SNMP foundation must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_foundation\)/, 'the gate must branch on the SNMP foundation selection');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP CLIENT SECRETS MIGRATION/, 'SNMP client secrets must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_client_secrets\)/, 'the gate must branch on the SNMP client-secrets selection');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP HEALTH MONITORING MIGRATION/, 'SNMP health monitoring must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_health_monitoring\)/, 'the gate must branch on the SNMP health-monitoring selection');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP NETWORK ALERTS MIGRATION/, 'SNMP network alerts must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_network_alerts\)/, 'the gate must branch on the SNMP network-alert selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SNMP NETWORK ALERTS TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP network alerts must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP INTERFACES MIGRATION/,
    'SNMP interfaces must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_interfaces\)/,
    'the gate must branch on the SNMP interfaces selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SNMP INTERFACES TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP interfaces must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP LLDP TOPOLOGY MIGRATION/,
    'SNMP LLDP topology must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_lldp_topology\)/,
    'the gate must branch on the SNMP LLDP topology selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SNMP LLDP TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP LLDP topology must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP INTERFACE HISTORY MIGRATION/,
    'SNMP interface history must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_interface_history\)/,
    'the gate must branch on the SNMP interface-history selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SNMP INTERFACE HISTORY TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP interface history must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST PHASE7_3 SNMP NETWORK RULES MIGRATION/,
    'SNMP network rules must require its distinct phrase');
  assert.match(CONFIRM, /phase7_3_snmp_network_rules\)/,
    'the gate must branch on the SNMP network-rule selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SNMP NETWORK RULES TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP network rules must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST SELF HEALING V2 MIGRATION/,
    'Self-Healing v2 must require its distinct phrase');
  assert.match(CONFIRM, /self_healing_v2\)/,
    'the gate must branch on the Self-Healing v2 selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SELF HEALING V2 TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'Self-Healing v2 must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION/,
    'script-catalog provenance must require its distinct phrase');
  assert.match(CONFIRM, /script_catalog_provenance\)/,
    'the gate must branch on the script-catalog provenance selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'script-catalog provenance must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION/,
    'script-community foundation must require its distinct phrase');
  assert.match(CONFIRM, /script_community_foundation\)/,
    'the gate must branch on the script-community foundation selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'script-community foundation must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION/,
    'script-community Mine index must require its distinct phrase');
  assert.match(CONFIRM, /script_community_mine_index\)/,
    'the gate must branch on the script-community Mine-index selection');
  assert.match(CONFIRM,
    /SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'script-community Mine index must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /managed_customer_identity_outbox\)/,
    'the gate must branch on the managed-customer identity outbox selection');
  assert.match(CONFIRM, /APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION/,
    'managed-customer identity outbox must require its distinct phrase');
  assert.match(CONFIRM,
    /SYNCED MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'managed-customer identity outbox must require a target-SHA-bound server-tool sync attestation');
  assert.match(CONFIRM, /self_healing_v2_marker="portal\/db\/migrations\/2026-08-21_self_healing_v2\.sql"/,
    'the mandatory first-release gate must pin the Self-Healing v2 migration marker');
  assert.match(CONFIRM,
    /script_catalog_provenance_marker="portal\/db\/migrations\/2026-08-21_script_catalog_provenance\.sql"/,
    'the mandatory first-release gate must pin the script-catalog provenance marker');
  assert.match(CONFIRM,
    /script_community_foundation_marker="portal\/db\/migrations\/2026-08-21_script_community_foundation\.sql"/,
    'the mandatory first-release gate must pin the script-community foundation marker');
  assert.match(CONFIRM,
    /script_community_mine_index_marker="portal\/db\/migrations\/2026-08-21_script_community_mine_index\.sql"/,
    'the mandatory first-release gate must pin the script-community Mine-index marker');
  assert.match(CONFIRM,
    /managed_customer_identity_outbox_marker="portal\/db\/migrations\/2026-08-29_managed_customer_identity_outbox\.sql"/,
    'the mandatory first-release gate must pin the managed-customer identity outbox marker');
  assert.match(CONFIRM,
    /"self_healing_v2:\$self_healing_v2_marker"[\s\S]*"script_catalog_provenance:\$script_catalog_provenance_marker"[\s\S]*"script_community_foundation:\$script_community_foundation_marker"[\s\S]*"script_community_mine_index:\$script_community_mine_index_marker"/,
    'the first-release gate must enumerate the ordered feature chain without skipping a predecessor');
  assert.match(CONFIRM,
    /\$\{MP_MIGRATION_TARGET_SHA\}:\$chain_marker[\s\S]*! git -C "\$REPO_ROOT" cat-file -e "\$\{MP_MIGRATION_EXPECTED_CURRENT_SHA\}:\$chain_marker"[\s\S]*pending_chain\+=\("\$chain_selection"\)/,
    'each ordered marker must be pending only when target has it and the accepted production commit does not');
  assert.match(CONFIRM,
    /selected_pending=0[\s\S]*for pending_selection in "\$\{pending_chain\[@\]\}"[\s\S]*selected_pending == 1/,
    'database-only migrate mode must select exactly one member of the pending chain');
  assert.match(CONFIRM,
    /pending_tail_index=\$\(\( \$\{#pending_chain\[@\]\} - 1 \)\)[\s\S]*required_release_selection="\$\{pending_chain\[\$pending_tail_index\]\}"[\s\S]*latest newly introduced Self-Healing\/script-library chain member/,
    'release-capable modes must prove the latest pending chain tail before streaming portal bytes');
  // The phrases are per-id: the gate must select the phrase BY the pinned selection, and refuse an unknown one.
  assert.match(CONFIRM, /phase4a4_approval_table\)/, 'the gate must branch on the 4A.4 selection');
  assert.match(CONFIRM, /phase4a8_assistant_enum\)/, 'the gate must branch on the 4A.8 selection');
  assert.match(CONFIRM, /phase6_1c_isolation\)/, 'the gate must branch on the 6.1c selection');
  assert.match(CONFIRM, /phase6_1c_jobs_enum\)/, 'the gate must branch on the 6.1c jobs-enum selection');
  assert.match(CONFIRM, /phase7_t2_tenancy\)/, 'the gate must branch on the T-2 selection');
  assert.match(CONFIRM, /REFUSED: unknown migration selection/, 'an unknown selection must fail closed');
  assert.ok(!CONFIRM.includes('DEPLOY MILEPOST PRODUCTION'), 'the migration gate must not reuse the deploy phrase');
  const deployConfirm = readN('tools/deploy/confirm_deploy.sh');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST PHASE4A4 MIGRATION'), 'the deploy gate must not accept the 4A.4 migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST PHASE4A8 MIGRATION'), 'the deploy gate must not accept the 4A.8 migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST PHASE6_1C MIGRATION'), 'the deploy gate must not accept the 6.1c migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST PHASE6_1C JOBS ENUM MIGRATION'), 'the deploy gate must not accept the 6.1c jobs-enum migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST PHASE7 T2 TENANCY MIGRATION'), 'the deploy gate must not accept the T-2 migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST PHASE7 T6 TENANT SETTINGS MIGRATION'), 'the deploy gate must not accept the T-6 migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION'),
    'the portal deploy gate must not accept the script-community migration phrase');
  assert.ok(!deployConfirm.includes('APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION'),
    'the portal deploy gate must not accept the script-community Mine-index migration phrase');
});

test('the receiver allow-lists the deploy + migration commands and dispatches migration to remote_migrate.sh', () => {
  assert.match(RECEIVER, /milepost-audit\)\s*RUNNER=apply;\s*MODE=audit/, 'milepost-audit');
  assert.match(RECEIVER, /milepost-adopt\)\s*RUNNER=apply;\s*MODE=adopt/, 'milepost-adopt');
  assert.match(RECEIVER, /milepost-deploy\)\s*RUNNER=apply;\s*MODE=deploy/, 'milepost-deploy');
  assert.match(RECEIVER, /milepost-migrate-audit\)\s*RUNNER=migrate;\s*MODE=audit/, 'milepost-migrate-audit');
  assert.match(RECEIVER, /milepost-migrate\)\s*RUNNER=migrate;\s*MODE=apply/, 'milepost-migrate');
  assert.match(RECEIVER, /\*\)\s*echo "rejected/, 'receiver must reject every other command');
  assert.match(RECEIVER, /migrate\)\s*RUNNER_SCRIPT="remote_migrate\.sh"/, 'migration dispatches to remote_migrate.sh');
  assert.match(RUNREMOTE, /migrate-apply\)\s*RCMD=milepost-migrate\b/, 'run_remote maps migrate-apply to milepost-migrate');
});

test('migration apply is serialized with the bounded SNMP pilot while audit stays read-only', () => {
  assert.match(REMOTE, /snmp-health-pilot-window\.json/, 'migration apply must check the fixed pilot window');
  assert.match(REMOTE, /snmp-health-pilot-stop-requested/, 'migration apply must check the fixed stop marker');
  assert.match(REMOTE, /\.snmp-health-pilot-operation\.lock/, 'migration apply must use the shared operation lock');
  assert.match(REMOTE, /umask 077; mkdir "\$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" 2>\/dev\/null/,
    'pilot lock directory must be private when it becomes visible');
  assert.match(REMOTE, /chmod 0600 "\$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK\/owner"/,
    'pilot lock owner token must remain private');

  const pilotLockAssignment = ['LOCK_', 'TOKEN=', '"$(mp_lock_acquire'].join('');
  const audit = REMOTE.slice(REMOTE.indexOf('if [[ "$MODE" == "audit" ]]'), REMOTE.indexOf(pilotLockAssignment));
  assert.doesNotMatch(audit, /acquire_pilot_lock|refuse_active_pilot_under_lock/,
    'read-only migration audit must not acquire or mutate pilot control state');
  const apply = REMOTE.slice(REMOTE.indexOf(pilotLockAssignment));
  const acquire = apply.indexOf('acquire_pilot_lock');
  const refuse = apply.indexOf('refuse_active_pilot_under_lock');
  const introspect = apply.indexOf('introspect --portal-root');
  assert.ok(acquire >= 0 && refuse > acquire && introspect > refuse,
    'migration apply must acquire the pilot lock and refuse control state before database introspection or writes');
  assert.match(REMOTE, /PILOT_LOCK_HELD[\s\S]*mp_lock_release "\$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK"/,
    'migration cleanup must release only the owned pilot-operation lock');
});

test('the migration runner executes no arbitrary SQL and never prints credentials', () => {
  // No shelling out to a mysql client for statements; DDL runs only through the pinned PHP applier.
  assert.ok(!/\bmysql\b\s+-/.test(REMOTE), 'remote_migrate must not invoke a mysql client for statements');
  assert.ok(!/mp_die[^\n]*\$\{?MP_MIGRATION_CONFIRMATION/.test(REMOTE), 'never echo the confirmation into an error');
  // The password reaches mysqldump ONLY via the mode-0600 --defaults-extra-file (never on the command line).
  assert.match(REMOTE, /--defaults-extra-file=/, 'mysqldump must read credentials from a defaults file');
  assert.ok(!/-p\$|--password=/.test(REMOTE), 'the password must never appear on the mysqldump command line');
  // The applier builds its PDO from config.php in-process and never echoes the password variable.
  assert.ok(!/(?:echo|print|printf|fwrite|var_dump)[^;\n]*\$d\s*\[\s*['"]pass/i.test(PHPA),
    'the applier must never output the password variable');
  assert.match(PHPA, /mp_fail\('database connection failed'\)/, 'connection errors must not surface the driver message');
});

test('the applier writes receipts/backups OUTSIDE the application root via MP_BACKUP_ROOT only', () => {
  // Phase 1E.2: containment is enforced by the shared EC2 root validator (backups/lock resolve OUTSIDE the
  // application root, which contains the served DocumentRoot). The DocumentRoot must be <app-root>/public.
  assert.match(REMOTE, /mp_validate_ec2_roots "\$MP_PORTAL_ROOT" "\$MP_DOCROOT"[^\n]*"\$MP_BACKUP_ROOT" "\$MP_LOCK_FILE"/,
    'remote_migrate must enforce EC2 containment via mp_validate_ec2_roots (backups/lock outside the app root)');
  assert.match(REMOTE, /receipt_file="\$MP_BACKUP_ROOT\/milepost-migration-receipt-/,
    'receipt lives under MP_BACKUP_ROOT');
  assert.match(REMOTE, /BACKUP_FILE="\$MP_BACKUP_ROOT\/milepost-dbbackup-/, 'backup lives under MP_BACKUP_ROOT');
  assert.match(REMOTE, /INTENT_FILE="\$MP_BACKUP_ROOT\/milepost-migration-intent-/,
    'the bounded pre-DDL recovery intent lives under MP_BACKUP_ROOT');
  // The receipt carries no secret/SQL/connection fields.
  const receiptBlock = REMOTE.slice(REMOTE.indexOf('"kind": "milepost-migration-receipt"'));
  for (const bad of [/pass/i, /connection/i, /dsn/i, /host=/i, /\bsql\b/i]) {
    assert.ok(!bad.test(receiptBlock.slice(0, 400)), `receipt must not contain ${bad}`);
  }
});
