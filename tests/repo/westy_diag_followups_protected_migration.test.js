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

const MIGRATION = read('portal/db/migrations/2026-09-04_westy_diag_followups.sql');
const CATALOG = read('tools/deploy/migration_lib.sh');
const CONTRACT = read('tools/deploy/westy_diag_followups_migration_contract.php');
const APPLIER = read('tools/deploy/apply_westy_diag_followups_migration.php');
const REMOTE = read('tools/deploy/remote_migrate.sh');
const CONFIRM = read('tools/deploy/confirm_migration.sh');
const WORKFLOW = read('.github/workflows/deploy-production.yml');
const CI = read('.github/workflows/ci.yml');

const FULL = '8f0064e34934b2d867ee744a1d540f67165d718b84de791c85e7ba5007b584c4';
const EXEC = '7215fe7d538d171e3a55eaac71e4eb5c7238e000da147d6790ba07af7659e43c';
const REL = 'portal/db/migrations/2026-09-04_westy_diag_followups.sql';

test('Westy diagnostics follow-ups migration bytes and catalog/applier pins agree', () => {
  assert.equal(Buffer.byteLength(MIGRATION), 4812, 'migration size drift');
  assert.equal(sha(MIGRATION), FULL, 'full SHA-256 drift');
  const at = MIGRATION.indexOf('SET NAMES utf8mb4;');
  assert.ok(at >= 0, 'executable marker missing');
  assert.equal(sha(MIGRATION.slice(at)), EXEC, 'executable SHA-256 drift');
  for (const pin of [
    'MPM_ID_WESTY_DIAG_FOLLOWUPS="westy_diag_followups"',
    `MPM_REPO_PATH_WESTY_DIAG_FOLLOWUPS="${REL}"`,
    `MPM_FULL_SHA256_WESTY_DIAG_FOLLOWUPS="${FULL}"`,
    `MPM_EXEC_SHA256_WESTY_DIAG_FOLLOWUPS="${EXEC}"`,
    'MPM_MODE_WESTY_DIAG_FOLLOWUPS="100644"',
    'MPM_SIZE_BYTES_WESTY_DIAG_FOLLOWUPS="4812"',
    'MPM_TABLE_WESTY_DIAG_FOLLOWUPS="westy_diag_followups"',
  ]) assert.ok(CATALOG.includes(pin), `catalog pin missing: ${pin}`);
  for (const pin of [
    "const MP_WDF_MIGRATION_ID = 'westy_diag_followups';",
    `const MP_WDF_MIGRATION_REPO_PATH = '${REL}';`,
    `const MP_WDF_MIGRATION_FULL_SHA256 = '${FULL}';`,
    `const MP_WDF_MIGRATION_EXEC_SHA256 = '${EXEC}';`,
    'const MP_WDF_MIGRATION_SIZE_BYTES = 4812;',
  ]) assert.ok(CONTRACT.includes(pin), `contract pin missing: ${pin}`);
  assert.match(CATALOG, /\$id" == "\$MPM_ID_WESTY_DIAG_FOLLOWUPS"/,
    'catalog field lookup must have a dedicated branch');
  assert.match(CATALOG, /basename "\$MPM_REPO_PATH_WESTY_DIAG_FOLLOWUPS"[\s\S]*MPM_ID_WESTY_DIAG_FOLLOWUPS/,
    'archive basename must reverse-map only to the fixed id');
});

test('protected migration closes the follow-up ledger and its single auto-commit state', () => {
  for (const seam of [
    'wdf_payload_shape_ok', 'wdf_strip_comments',
    'wdf_expected_followups_columns', 'wdf_expected_followups_indexes',
    'wdf_expected_followups_foreign_keys',
    'IS_VISIBLE', 'wdf_prerequisite_mismatches',
    "'recovery_state'=>$state", "'row_count_is_westy_diag_followups_object_count'=>true",
    'post-apply exact empty S1 verification failed', 'GET_LOCK(?,0)',
  ]) assert.ok(CONTRACT.includes(seam), `strict migration seam missing: ${seam}`);
  assert.match(CONTRACT,
    /if \(\$state==='S1'\) throw new UnexpectedValueException\('existing final schema'\)[\s\S]*if \(\$state==='DRIFT'\) throw new UnexpectedValueException\('existing object drift'\)[\s\S]*\$pdo->exec\(\$statements\[2\]\)[\s\S]*post-apply exact empty S1 verification failed/,
    'fresh apply must refuse the receipted final schema and drift before creating the follow-up ledger');
  assert.match(APPLIER, /wdf_payload_errors\(\$sql,true\)/,
    'applier must require exact raw bytes');
  assert.match(APPLIER, /wdf_migration_lock\(\$pdo\)[\s\S]*wdf_apply_statements/,
    'database transition must hold its dedicated advisory lock');
  assert.doesNotMatch(APPLIER, /echo[^\n]*(?:pass|dsn)|fwrite[^\n]*(?:pass|dsn)/i,
    'applier must not print credentials or connection strings');
});

test('remote runner admits only safe Westy diagnostics follow-ups S0 or receipted exact S1', () => {
  assert.match(REMOTE, /MPM_ID_WESTY_DIAG_FOLLOWUPS"\) APPLIER="\$HERE\/apply_westy_diag_followups_migration\.php"/,
    'selected id must map to its dedicated applier');
  assert.match(REMOTE, /apply_westy_diag_followups_migration\.php[\s\S]*westy_diag_followups_migration_contract\.php[\s\S]*migration applier is missing/,
    'server must refuse when the newly attested tools are absent');
  assert.match(REMOTE, /WESTY_DIAG_FOLLOWUPS_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated exact S1 idempotency must require a strong receipt');
  assert.match(REMOTE,
    /PRE_RECOVERY_STATE" == "S0"[\s\S]*not an admitted S0 state without a receipt/,
    'unreceipted apply must be limited to pristine S0');
  assert.match(REMOTE, /APPLY_FOLLOWUPS_ROWS" == "0"/,
    'first receipt must follow an exact empty S1 postflight');
  assert.match(REMOTE, /no follow-up, probe, session, report, or permission change created/,
    'success text must preserve the no-action boundary');
});

test('manual workflow, exact confirmations, first-release gate, and CI are wired', () => {
  assert.match(WORKFLOW, /^\s+- westy_diag_followups$/m, 'manual workflow selection missing');
  assert.match(WORKFLOW, /APPLY MILEPOST WESTY DIAG FOLLOWUPS MIGRATION/,
    'workflow must disclose the exact per-id phrase');
  assert.match(CONFIRM, /westy_diag_followups_marker="portal\/db\/migrations\/2026-09-04_westy_diag_followups\.sql"/,
    'first release must compare the accepted tree with the migration marker');
  assert.match(CONFIRM, /westy_diag_followups must be applied before the first portal release/,
    'portal streaming must refuse before the follow-ups schema exists');
  assert.match(CONFIRM, /SYNCED MILEPOST WESTY DIAG FOLLOWUPS TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'migration requires target-bound server-tool synchronization');
  assert.match(CONFIRM, /westy_diag_followups\)[\s\S]*APPLY MILEPOST WESTY DIAG FOLLOWUPS MIGRATION/,
    'apply requires its own phrase');
  assert.ok(CI.includes('php tools/deploy/tests/westy_diag_followups_verifier_test.php'),
    'CI invocation missing: php tools/deploy/tests/westy_diag_followups_verifier_test.php');
});

test('PHP syntax and pure verifier pass locally when PHP is available', (t) => {
  try {
    for (const file of [
      'tools/deploy/westy_diag_followups_migration_contract.php',
      'tools/deploy/apply_westy_diag_followups_migration.php',
      'tools/deploy/tests/westy_diag_followups_verifier_test.php',
    ]) execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['tools/deploy/tests/westy_diag_followups_verifier_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
  } catch (error) {
    if (error && error.code === 'ENOENT') { t.skip('PHP is unavailable locally'); return; }
    assert.fail(`protected verifier failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});
