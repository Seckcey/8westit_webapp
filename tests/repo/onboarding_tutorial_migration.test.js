'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const migrationRel = 'portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql';
const fullPin = 'bb8c1a2d2c3a7107977cda074ca371b1b94ad5f2921d5d7d15f6b066a23a326b';
const execPin = '17c54177642a024989c0df8e781c9e8a6f958dbb949579a143bff12d395f0e2c';

test('onboarding tutorial migration bytes and both pin authorities are exact', () => {
  const sql = readN(migrationRel);
  const marker = sql.indexOf('SET NAMES utf8mb4;');
  assert.ok(marker >= 0);
  assert.equal(crypto.createHash('sha256').update(sql).digest('hex'), fullPin);
  assert.equal(crypto.createHash('sha256').update(sql.slice(marker)).digest('hex'), execPin);

  const catalog = readN('tools/deploy/migration_lib.sh');
  const applier = readN('tools/deploy/apply_onboarding_tutorial_state_migration.php');
  for (const value of ['onboarding_tutorial_state', migrationRel, fullPin, execPin]) {
    assert.ok(catalog.includes(value), `catalog missing ${value}`);
    assert.ok(applier.includes(value), `applier missing ${value}`);
  }

  const baseSchema = readN('portal/db/schema.sql');
  assert.doesNotMatch(baseSchema, /CREATE TABLE(?: IF NOT EXISTS)? onboarding_tutorial_state\b/i,
    'the dated protected migration must remain the sole creator; a partial base-schema copy is unrecoverable without intent');

  const tenancyDbFixture = readN('portal/tests/tenancy_db_test.php');
  assert.match(tenancyDbFixture, /CREATE TABLE onboarding_tutorial_state\s*\(/,
    'the two-tenant scratch schema must include every table queried by the global preflight');
});

test('applier pins exact schema, prerequisites, and the narrow empty partial-FK recovery', (t) => {
  const applier = readN('tools/deploy/apply_onboarding_tutorial_state_migration.php');
  for (const marker of [
    "enum('active','paused','skipped','completed')",
    "enum('welcome','add_client','create_deployment','connect_computer','complete')",
    "'PRIMARY' => [['tenant_id', 'user_id', 'tutorial_key'], true, 'BTREE'",
    'idx_onboarding_tutorial_user',
    'fk_onboarding_tutorial_tenant',
    'fk_onboarding_tutorial_user',
    "mp_table_exists($pdo, $schema, 'tenants')",
    "mp_table_exists($pdo, $schema, 'users')",
    'partial_create_ok',
    'MP_MIG_RECOVERY_ALTER',
    'GET_LOCK(?, 0)',
    'RELEASE_LOCK(?)',
    'SUB_PART, INDEX_TYPE, IS_VISIBLE',
  ]) assert.ok(applier.includes(marker), `missing applier invariant: ${marker}`);
  assert.match(applier, /partial_create_ok'\] && \(int\)\$before\['row_count'\] === 0/,
    'partial recovery must require an empty table');

  try {
    execFileSync('php', ['-l', 'tools/deploy/apply_onboarding_tutorial_state_migration.php'], { cwd: REPO_ROOT });
    const out = execFileSync('php', ['tools/deploy/tests/onboarding_tutorial_state_migration_fixture_tests.php'],
      { cwd: REPO_ROOT, encoding: 'utf8' });
    assert.match(out, /FAIL=0/);
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (process.env.CI) assert.fail('php unavailable in CI'); t.skip('php unavailable'); return; }
    assert.fail(`onboarding migration fixture failed:\n${(e.stdout || '')}${(e.stderr || '')}`);
  }
});

test('protected runner and workflow expose only the pinned id and exact confirmation', () => {
  const remote = readN('tools/deploy/remote_migrate.sh');
  const confirm = readN('tools/deploy/confirm_migration.sh');
  const workflow = readN('.github/workflows/deploy-production.yml');
  assert.match(remote, /"\$MPM_ID_ONBOARDING_TUTORIAL"\) APPLIER="\$HERE\/apply_onboarding_tutorial_state_migration\.php"/);
  assert.match(remote, /find_verified_onboarding_tutorial_intent/);
  assert.match(remote, /find_matching_onboarding_receipt/);
  assert.match(remote, /hash_file\("sha256",\$backup\)/,
    'onboarding receipt retry must re-hash the preserved backup');
  assert.match(remote, /PRE_PARTIAL_CREATE_OK/);
  assert.match(remote, /ONBOARDING_PARTIAL_RECOVERY/);
  assert.match(confirm, /onboarding_tutorial_state\)/);
  assert.match(confirm, /APPLY MILEPOST ONBOARDING TUTORIAL STATE MIGRATION/);
  assert.match(confirm, /SYNCED MILEPOST ONBOARDING TUTORIAL TOOLS FOR/);
  assert.match(workflow, /^\s+- onboarding_tutorial_state$/m);
  const ci = readN('.github/workflows/ci.yml');
  assert.match(ci, /php tools\/deploy\/tests\/onboarding_tutorial_state_migration_db_test\.php/,
    'the MySQL 8 job must execute the real information_schema/advisory-lock proof');
});

for (const scenario of [
  'fresh_apply',
  'receipt_gap_recovery',
  'partial_fk_recovery',
  'partial_without_intent_refuses',
  'drift_refuses',
  'receipted_rows_are_preserved',
  'forged_receipt_wrong_target_refuses',
  'tampered_receipt_backup_refuses',
  'receipted_partial_drift_refuses_stale_intent',
]) {
  test(`onboarding protected migration scenario: ${scenario}`, (t) => {
    try {
      const out = execFileSync('bash', ['tools/deploy/tests/onboarding_tutorial_migration_scenarios.sh', scenario],
        { cwd: REPO_ROOT, encoding: 'utf8' });
      assert.match(out, new RegExp(`ONBOARDING MIGRATION SCENARIO ${scenario}: PASS`));
    } catch (e) {
      if (e && e.code === 'ENOENT') { if (process.env.CI) assert.fail('bash unavailable in CI'); t.skip('bash unavailable'); return; }
      assert.fail(`scenario ${scenario} failed:\n${(e.stdout || '')}${(e.stderr || '')}`);
    }
  });
}
