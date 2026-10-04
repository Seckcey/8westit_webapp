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

const MIGRATION = read('portal/db/migrations/2026-09-02_westy_diagnostics.sql');
const CATALOG = read('tools/deploy/migration_lib.sh');
const CONTRACT = read('tools/deploy/westy_diagnostics_migration_contract.php');
const APPLIER = read('tools/deploy/apply_westy_diagnostics_migration.php');
const REMOTE = read('tools/deploy/remote_migrate.sh');
const CONFIRM = read('tools/deploy/confirm_migration.sh');
const WORKFLOW = read('.github/workflows/deploy-production.yml');
const CI = read('.github/workflows/ci.yml');
const RUNTIME = read('portal/lib/westy_diag.php');
const PERM = read('portal/lib/westy_perm.php');

const FULL = 'c3e0d3de282e5a45b48ce1bd692a09665185a762dd72bcf7bd35e3ee7c48daa5';
const EXEC = '15205e4db9710c9a4ce8c2355a23505538c7e485bbb3810a2b45768bced5fccf';
const REL = 'portal/db/migrations/2026-09-02_westy_diagnostics.sql';

test('Westy diagnostics migration bytes and catalog/applier pins agree', () => {
  assert.equal(Buffer.byteLength(MIGRATION), 9837, 'migration size drift');
  assert.equal(sha(MIGRATION), FULL, 'full SHA-256 drift');
  const at = MIGRATION.indexOf('SET NAMES utf8mb4;');
  assert.ok(at >= 0, 'executable marker missing');
  assert.equal(sha(MIGRATION.slice(at)), EXEC, 'executable SHA-256 drift');
  for (const pin of [
    'MPM_ID_WESTY_DIAGNOSTICS="westy_diagnostics"',
    `MPM_REPO_PATH_WESTY_DIAGNOSTICS="${REL}"`,
    `MPM_FULL_SHA256_WESTY_DIAGNOSTICS="${FULL}"`,
    `MPM_EXEC_SHA256_WESTY_DIAGNOSTICS="${EXEC}"`,
    'MPM_MODE_WESTY_DIAGNOSTICS="100644"',
    'MPM_SIZE_BYTES_WESTY_DIAGNOSTICS="9837"',
    'MPM_TABLE_WESTY_DIAGNOSTICS="westy_diag_probes"',
  ]) assert.ok(CATALOG.includes(pin), `catalog pin missing: ${pin}`);
  for (const pin of [
    "const MP_WD_MIGRATION_ID = 'westy_diagnostics';",
    `const MP_WD_MIGRATION_REPO_PATH = '${REL}';`,
    `const MP_WD_MIGRATION_FULL_SHA256 = '${FULL}';`,
    `const MP_WD_MIGRATION_EXEC_SHA256 = '${EXEC}';`,
    'const MP_WD_MIGRATION_SIZE_BYTES = 9837;',
  ]) assert.ok(CONTRACT.includes(pin), `contract pin missing: ${pin}`);
  assert.match(CATALOG, /\$id" == "\$MPM_ID_WESTY_DIAGNOSTICS"/,
    'catalog field lookup must have a dedicated branch');
  assert.match(CATALOG, /basename "\$MPM_REPO_PATH_WESTY_DIAGNOSTICS"[\s\S]*MPM_ID_WESTY_DIAGNOSTICS/,
    'archive basename must reverse-map only to the fixed id');
});

test('protected migration closes the permission column, both tables, and ordered auto-commit states', () => {
  for (const seam of [
    'wd_payload_shape_ok', 'wd_strip_comments', 'wd_expected_permission_column',
    'wd_expected_sessions_columns', 'wd_expected_probes_columns', 'wd_expected_sessions_indexes',
    'wd_expected_probes_indexes', 'wd_expected_sessions_foreign_keys', 'wd_expected_probes_foreign_keys',
    'IS_VISIBLE', 'wd_prerequisite_mismatches', 'wd_permission_signature',
    "'recovery_state'=>$state", "'row_count_is_westy_diag_object_count'=>true",
    'post-permission S1 checkpoint verification failed', 'post-sessions S2 checkpoint verification failed',
    'post-apply exact empty S3 verification failed', 'GET_LOCK(?,0)',
  ]) assert.ok(CONTRACT.includes(seam), `strict migration seam missing: ${seam}`);
  assert.match(CONTRACT,
    /if \(\$state==='S0'\)[\s\S]*\$pdo->exec\(\$statements\[2\]\)[\s\S]*S1[\s\S]*\$pdo->exec\(\$statements\[3\]\)[\s\S]*S2[\s\S]*\$pdo->exec\(\$statements\[4\]\)/,
    'fresh apply must checkpoint the permission S1 and empty sessions S2 before creating the probe ledger');
  assert.match(APPLIER, /wd_payload_errors\(\$sql,true\)/,
    'applier must require exact raw bytes');
  assert.match(APPLIER, /wd_migration_lock\(\$pdo\)[\s\S]*wd_apply_statements/,
    'database transition must hold its dedicated advisory lock');
  assert.doesNotMatch(APPLIER, /echo[^\n]*(?:pass|dsn)|fwrite[^\n]*(?:pass|dsn)/i,
    'applier must not print credentials or connection strings');
});

test('remote runner admits only safe Westy diagnostics S0, empty S1/S2, or receipted exact S3', () => {
  assert.match(REMOTE, /MPM_ID_WESTY_DIAGNOSTICS"\) APPLIER="\$HERE\/apply_westy_diagnostics_migration\.php"/,
    'selected id must map to its dedicated applier');
  assert.match(REMOTE, /apply_westy_diagnostics_migration\.php[\s\S]*westy_diagnostics_migration_contract\.php[\s\S]*migration applier is missing/,
    'server must refuse when the newly attested tools are absent');
  assert.match(REMOTE, /WESTY_DIAG_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated exact S3 idempotency must require a strong receipt');
  assert.match(REMOTE,
    /PRE_RECOVERY_STATE" == "S1"[\s\S]*resume only the pinned session\/probe CREATEs[\s\S]*PRE_RECOVERY_STATE" == "S2"[\s\S]*resume only the pinned probe-ledger CREATE[\s\S]*not an admitted S0\/S1\/S2 state without a receipt/,
    'unreceipted apply must be limited to pristine S0 or the exact empty S1/S2 checkpoints');
  assert.match(REMOTE, /APPLY_SESSIONS_ROWS" == "0"[\s\S]*APPLY_PROBES_ROWS" == "0"/,
    'first receipt must follow an exact empty S3 postflight');
  assert.match(REMOTE, /no probe generated, approved, dispatched, or executed/,
    'success text must preserve the no-action boundary');
});

test('manual workflow, exact confirmations, first-release gate, and CI are wired', () => {
  assert.match(WORKFLOW, /^\s+- westy_diagnostics$/m, 'manual workflow selection missing');
  assert.match(WORKFLOW, /APPLY MILEPOST WESTY DIAGNOSTICS MIGRATION/,
    'workflow must disclose the exact per-id phrase');
  assert.match(CONFIRM, /westy_diagnostics_marker="portal\/db\/migrations\/2026-09-02_westy_diagnostics\.sql"/,
    'first release must compare the accepted tree with the migration marker');
  assert.match(CONFIRM, /westy_diagnostics must be applied before the first portal release/,
    'portal streaming must refuse before the diagnostics schema exists');
  assert.match(CONFIRM, /SYNCED MILEPOST WESTY DIAGNOSTICS TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'migration requires target-bound server-tool synchronization');
  assert.match(CONFIRM, /westy_diagnostics\)[\s\S]*APPLY MILEPOST WESTY DIAGNOSTICS MIGRATION/,
    'apply requires its own phrase');
  for (const invocation of [
    'php portal/tests/westy_diag_test.php',
    'php tools/deploy/tests/westy_diagnostics_verifier_test.php',
    'php portal/tests/westy_diagnostics_mysql_test.php',
  ]) assert.ok(CI.includes(invocation), `CI invocation missing: ${invocation}`);
});

test('runtime re-reads the live level per probe, caps the loop, and binds approval to the script hash', () => {
  assert.match(PERM, /SELECT westy_permission FROM users WHERE id=\? AND tenant_id=\?/,
    'the level read must be fresh and tenant-scoped');
  assert.match(PERM, /return westy_policy_user_level\(\$pdo,\$userId,\$raw\)/,
    'fresh permission is resolved through the current capability policy');
  assert.match(read('portal/lib/westy_capability_policy.php'), /if\(!in_array\(\$raw,\['ask','auto','yolo'\],true\)\)return 'ask'/,
    'an unrecognized stored level must fail closed to ask');
  assert.match(RUNTIME, /const WESTY_DIAG_MAX_PROBES = 8;/, 'the bounded probe cap must stay at eight');
  assert.match(RUNTIME, /if \(!function_exists\('westy_permission_level'\)\) return 'ask';/,
    'a missing permission store must fail closed before any probe');
  assert.match(RUNTIME, /WHERE id = \? AND session_id = \? AND decision = 'pending' AND script_sha256 = \?/,
    'approval must match the exact pending probe and its frozen script hash');
});

test('PHP syntax and pure verifier pass locally when PHP is available', (t) => {
  try {
    for (const file of [
      'tools/deploy/westy_diagnostics_migration_contract.php',
      'tools/deploy/apply_westy_diagnostics_migration.php',
      'tools/deploy/tests/westy_diagnostics_verifier_test.php',
    ]) execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['tools/deploy/tests/westy_diagnostics_verifier_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
  } catch (error) {
    if (error && error.code === 'ENOENT') { t.skip('PHP is unavailable locally'); return; }
    assert.fail(`protected verifier failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});
