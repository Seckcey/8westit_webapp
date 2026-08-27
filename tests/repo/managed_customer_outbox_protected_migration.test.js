'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const sha = (text) => crypto.createHash('sha256').update(text).digest('hex');

const MIGRATION = read('portal/db/migrations/2026-08-26_managed_customer_outbox.sql');
const CATALOG = read('tools/deploy/migration_lib.sh');
const CONTRACT = read('tools/deploy/managed_customer_outbox_migration_contract.php');
const APPLIER = read('tools/deploy/apply_managed_customer_outbox_migration.php');
const REMOTE = read('tools/deploy/remote_migrate.sh');
const CONFIRM = read('tools/deploy/confirm_migration.sh');
const WORKFLOW = read('.github/workflows/deploy-production.yml');
const CI = read('.github/workflows/ci.yml');
const DOC = read('docs/deployment/MANAGED_CUSTOMER_OUTBOX_DB_FOUNDATION_2026_08_26.md');

const FULL = '0b8386d743e2f225d08246c299edfb4fc305d9d323b8b46e5c60682a34313f2f';
const EXEC = '725148ff77576f05524378c636fcb326b514f293a4c713284c7ad971144b320f';
const REL = 'portal/db/migrations/2026-08-26_managed_customer_outbox.sql';

test('managed-customer migration bytes and every catalog/applier pin agree', () => {
  assert.equal(Buffer.byteLength(MIGRATION), 2637, 'migration size drift');
  assert.equal(sha(MIGRATION), FULL, 'full SHA-256 drift');
  const at = MIGRATION.indexOf('SET NAMES utf8mb4;');
  assert.ok(at >= 0, 'executable marker missing');
  assert.equal(sha(MIGRATION.slice(at)), EXEC, 'executable SHA-256 drift');
  for (const pin of [
    'MPM_ID_MANAGED_CUSTOMER_OUTBOX="managed_customer_outbox"',
    `MPM_REPO_PATH_MANAGED_CUSTOMER_OUTBOX="${REL}"`,
    `MPM_FULL_SHA256_MANAGED_CUSTOMER_OUTBOX="${FULL}"`,
    `MPM_EXEC_SHA256_MANAGED_CUSTOMER_OUTBOX="${EXEC}"`,
    'MPM_MODE_MANAGED_CUSTOMER_OUTBOX="100644"',
    'MPM_SIZE_BYTES_MANAGED_CUSTOMER_OUTBOX="2637"',
    'MPM_TABLE_MANAGED_CUSTOMER_OUTBOX="managed_customer_outbox"',
  ]) assert.ok(CATALOG.includes(pin), `catalog pin missing: ${pin}`);
  for (const pin of [
    "const MP_MCO_MIGRATION_ID = 'managed_customer_outbox';",
    `const MP_MCO_MIGRATION_REPO_PATH = '${REL}';`,
    `const MP_MCO_MIGRATION_FULL_SHA256 = '${FULL}';`,
    `const MP_MCO_MIGRATION_EXEC_SHA256 = '${EXEC}';`,
    'const MP_MCO_MIGRATION_SIZE_BYTES = 2637;',
  ]) assert.ok(CONTRACT.includes(pin), `contract pin missing: ${pin}`);
  assert.match(CATALOG, /MPM_ID_MANAGED_CUSTOMER_OUTBOX[\s\S]*mpm_is_known_id\(\)/,
    'the fixed id must be declared before catalog selection');
  assert.match(CATALOG, /\$id" == "\$MPM_ID_MANAGED_CUSTOMER_OUTBOX"/,
    'mpm_field must have its own explicit branch');
  assert.match(CATALOG, /basename "\$MPM_REPO_PATH_MANAGED_CUSTOMER_OUTBOX"[\s\S]*MPM_ID_MANAGED_CUSTOMER_OUTBOX/,
    'archive basename must reverse-map only to the fixed id');
  assert.match(CATALOG, /MPM_SIZE_BYTES_MANAGED_CUSTOMER_OUTBOX[\s\S]*pinned \$\{MPM_SIZE_BYTES_MANAGED_CUSTOMER_OUTBOX\}-byte blob/,
    'the whole payload size must be pinned in addition to both hashes');
});

test('protected verifier closes payload, schema, and MySQL auto-commit states', () => {
  for (const needle of [
    'mco_payload_shape_ok',
    'mco_parse_check_clause',
    'mco_expected_outbox_columns',
    'mco_expected_outbox_indexes',
    'mco_expected_outbox_foreign_keys',
    'mco_expected_outbox_checks',
    'mco_expected_client_foreign_keys',
    'mco_grants_prove_schema_trigger',
    'mco_require_schema_trigger_privilege',
    'mco_trigger_names',
    'IS_VISIBLE',
    'mco_client_target_mismatches',
    'mco_prerequisite_mismatches',
    "'recovery_state' => $state",
    "'row_count_is_managed_customer_object_count' => true",
    'post-alter S1 checkpoint verification failed',
    'post-apply exact empty S2 verification failed',
    'GET_LOCK(?,0)',
  ]) assert.ok(CONTRACT.includes(needle), `strict contract seam missing: ${needle}`);
  assert.match(CONTRACT, /if \(\$pre\['recovery_state'\] === 'S0'\)[\s\S]*\$pdo->exec\(\$statements\[2\]\)[\s\S]*recovery_state.*S1[\s\S]*\$pdo->exec\(\$statements\[3\]\)/,
    'fresh apply must checkpoint exact S1 before the outbox CREATE');
  assert.match(CONTRACT, /clients_row_count[\s\S]*!== \$clientsBefore[\s\S]*row_count[\s\S]*!== 0/,
    'the applier must prove no client row/adoption/event changes at both checkpoints');
  assert.match(APPLIER, /mco_payload_errors\(\$sql, true\)/,
    'the applier must require exact raw bytes rather than normalized checkout text');
  assert.match(APPLIER, /mco_migration_lock\(\$pdo\)[\s\S]*mco_apply_statements/,
    'the database transition must be under the dedicated advisory lock');
  assert.doesNotMatch(APPLIER, /echo[^\n]*(?:pass|dsn)|fwrite[^\n]*(?:pass|dsn)/i,
    'applier errors must not print credentials or connection strings');
});

test('remote runner admits only S0, identity-bound empty S1, exact S2, or refusal', () => {
  assert.match(REMOTE, /MPM_ID_MANAGED_CUSTOMER_OUTBOX"\) APPLIER="\$HERE\/apply_managed_customer_outbox_migration\.php"/,
    'selected id must map to its dedicated applier');
  assert.match(REMOTE, /apply_managed_customer_outbox_migration\.php[\s\S]*managed_customer_outbox_migration_contract\.php[\s\S]*migration applier is missing/,
    'server must refuse every migration if newly attested tools are absent');
  assert.match(REMOTE, /find_verified_managed_customer_outbox_intent\(\) \{\n  find_verified_historical_feature_intent/,
    'S1/S2 crash recovery must retain the original historical target and backup');
  assert.match(REMOTE, /MPM_ID_MANAGED_CUSTOMER_OUTBOX[\s\S]*PRE_RECOVERY_STATE" == "S0"[\s\S]*PRE_RECOVERY_STATE" == "S1"[\s\S]*PRE_RECOVERY_STATE" == "S2"[\s\S]*PRE_RECOVERY_STATE" == "DRIFT"/,
    'runner must validate the complete closed state vocabulary');
  assert.match(REMOTE, /MANAGED_CUSTOMER_OUTBOX_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated S2 idempotency must require a strong receipt plus preserved backup');
  assert.match(REMOTE, /populated managed-customer S2 exists without a matching receipt/,
    'unreceipted live data must refuse recovery');
  assert.match(REMOTE, /exact empty managed-customer S2 verified[\s\S]*No DDL was replayed/,
    'receipt-gap recovery must be no-DDL');
  assert.match(REMOTE, /MANAGED_CUSTOMER_OUTBOX_PARTIAL_RECOVERY="true"[\s\S]*resuming only the outbox CREATE/,
    'only exact empty S1 may resume the second auto-commit');
  assert.match(REMOTE, /MANAGED_CUSTOMER_OUTBOX_PARTIAL_RECOVERY[\s\S]*BACKUP_FILE="\$MP_BACKUP_ROOT\/\$RECOVERY_BACKUP_BASE"/,
    'S1 resume must reuse the original rollback point');
  assert.match(REMOTE, /MPM_ID_MANAGED_CUSTOMER_OUTBOX[\s\S]*milepost-migration-intent/,
    'fresh S0 must write intent after backup and before DDL');
  assert.match(REMOTE, /APPLY_CLIENTS_ROWS[\s\S]*== "\$PRE_CLIENTS_ROWS"[\s\S]*APPLY_ADOPTED_CLIENTS" == "0"[\s\S]*APPLY_OUTBOX_ROWS" == "0"/,
    'runner postflight must prove unchanged legacy client count and empty first S2');
  assert.match(REMOTE, /dispatcher remains default off; no delivery, identity grant, ticket, endpoint action, or financial record created/,
    'success text must preserve ownership and inertness boundaries');
});

test('manual workflow, confirmation gate, first-release gate, and CI are wired', () => {
  assert.match(WORKFLOW, /^\s+- managed_customer_outbox$/m, 'manual workflow selection missing');
  assert.match(WORKFLOW, /APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION/,
    'workflow must disclose the exact per-id phrase');
  assert.match(CONFIRM, /managed_customer_outbox_marker="portal\/db\/migrations\/2026-08-26_managed_customer_outbox\.sql"/,
    'first portal release must compare the accepted tree with the migration marker');
  assert.match(CONFIRM, /managed_customer_outbox must be applied before the first portal release/,
    'portal streaming must refuse before the new database foundation');
  assert.match(CONFIRM, /SYNCED MILEPOST MANAGED CUSTOMER OUTBOX TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'audit/apply must require target-bound server-tool synchronization');
  assert.match(CONFIRM, /managed_customer_outbox\)[\s\S]*APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION/,
    'apply must require its own phrase');
  assert.match(CI, /php tools\/deploy\/tests\/managed_customer_outbox_verifier_test\.php/,
    'DB-free protected verifier must run in CI');
  assert.match(CI, /php tools\/deploy\/tests\/managed_customer_migration_db_test\.php/,
    'MySQL S0/S1/S2 proof must run in CI');
});

test('production record requires preserved evidence, dark delivery, and an isolated restore rehearsal', () => {
  for (const phrase of [
    'The verified logical backup is the database rollback artifact',
    'restore it into an isolated database',
    'obtain explicit incident authorization before replacing production',
    'Do not improvise a `DROP`',
    'MIGRATION ALREADY APPLIED',
    'protected postflight',
    'dispatcher off',
  ]) assert.ok(DOC.includes(phrase), `rollback/runbook boundary missing: ${phrase}`);
  assert.match(DOC,
    /State \(2026-08-27\): production database foundation and portal deployed at[\s\S]*8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8[\s\S]*DEFAULT OFF/,
    'runbook must pin the accepted production foundation and its dark state');
  assert.match(DOC,
    /does not prove a worker schedule, secret installation, canary, or customer delivery;[\s\S]*all four remain absent/,
    'production foundation must not be presented as delivery evidence');
});

test('PHP syntax and pure verifier pass locally when PHP is available', (t) => {
  try {
    for (const file of [
      'tools/deploy/managed_customer_outbox_migration_contract.php',
      'tools/deploy/apply_managed_customer_outbox_migration.php',
      'tools/deploy/tests/managed_customer_outbox_verifier_test.php',
    ]) execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['tools/deploy/tests/managed_customer_outbox_verifier_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
  } catch (error) {
    if (error && error.code === 'ENOENT') { t.skip('PHP is unavailable locally'); return; }
    assert.fail(`protected verifier failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});
