'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync, spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');
const read = rel => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const sql = read('portal/db/migrations/2026-09-07_westy_alert_workflows.sql');
const catalog = read('tools/deploy/migration_lib.sh');
const contract = read('tools/deploy/westy_alert_workflows_migration_contract.php');
const remote = read('tools/deploy/remote_migrate.sh');
const confirm = read('tools/deploy/confirm_migration.sh');
const workflow = read('.github/workflows/deploy-production.yml');
const full = '1dda6b355e9d1ab46fa629e55f9298f50f9916b467999535c7f4d331de8f8f5d';
const exec = 'faa08c39637631c49ffe8cf42ef7233b5d60a74fa8be55c39228cd3a83ebeec5';
const sha = text => crypto.createHash('sha256').update(text).digest('hex');
test('workflow migration raw bytes and independent catalog/applier pins agree', () => {
  assert.equal(Buffer.byteLength(sql), 1477);
  assert.equal(sha(sql), full);
  assert.equal(sha(sql.slice(sql.indexOf('SET NAMES utf8mb4;'))), exec);
  for (const pin of [full, exec, '1477']) { assert.ok(catalog.includes(pin)); assert.ok(contract.includes(pin)); }
  assert.ok(catalog.includes('MPM_ID_WESTY_ALERT_WORKFLOWS="westy_alert_workflows"'));
  assert.ok(catalog.includes('path="$MPM_REPO_PATH_WESTY_ALERT_WORKFLOWS"'));
  assert.ok(catalog.includes('migration/$basewestyworkflows'));
  assert.ok(remote.includes('"$MPM_ID_WESTY_ALERT_WORKFLOWS") APPLIER="$HERE/apply_westy_alert_workflows_migration.php"'));
});
test('workflow migration requires target-bound tool sync and separate manual apply approval', () => {
  assert.match(workflow, /^\s+- westy_alert_workflows$/m);
  assert.ok(confirm.includes('westy_alert_workflows must be applied before the first portal release'));
  assert.ok(confirm.includes('SYNCED MILEPOST WESTY ALERT WORKFLOWS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}'));
  assert.ok(confirm.includes('APPLY MILEPOST WESTY ALERT WORKFLOWS MIGRATION'));
  assert.ok(remote.includes('"${WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY:-false}" == "true"'));
  assert.ok(remote.includes('"${WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY:-false}" != "true"'));
  assert.ok(remote.includes('"$APPLY_SESSIONS_ROWS" == "$PRE_SESSIONS_ROWS"'));
  assert.ok(remote.includes('"$APPLY_MARKED_SESSIONS" == "0"'));
});
test('workflow PHP lint and pure closed contract checks pass', () => {
  for (const file of ['tools/deploy/westy_alert_workflows_migration_contract.php', 'tools/deploy/apply_westy_alert_workflows_migration.php', 'tools/deploy/tests/westy_alert_workflows_verifier_test.php', 'portal/tests/westy_alert_workflows_migration_mysql_test.php']) {
    execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
  }
  execFileSync('php', ['tools/deploy/tests/westy_alert_workflows_verifier_test.php'], { cwd: REPO_ROOT, stdio: 'pipe' });
});

// Execute the actual remote state-machine branch with inert evidence and receipt stubs. This tests
// refusal/recovery decisions without loading deployment configuration or touching a database/host.
const start = remote.indexOf('elif [[ "$MIG_ID" == "$MPM_ID_WESTY_ALERT_WORKFLOWS" ]]; then\n  WESTY_WORKFLOW_DIAGNOSTICS_RECEIPT');
const end = remote.indexOf('elif [[ "$MIG_ID" == "$MPM_ID_WESTY_DIAG_FOLLOWUPS" ]]; then', start);
assert.ok(start > 0 && end > start);
const branch = remote.slice(start, end).replace(/^elif /, 'if ') + '\nfi\nprintf "CONTINUE:%s\\n" "$WESTY_ALERT_WORKFLOWS_PARTIAL_RECOVERY"\n';
const stubs = `set -euo pipefail
mp_log() { printf '%s\\n' "$*"; }
mp_die() { printf '%s\\n' "$*" >&2; exit 71; }
verify_receipted_prerequisite() { [[ "$HAS_DIAGNOSTICS" == true ]] || return 72; printf diagnostics-receipt; }
find_strong_migration_receipt() { [[ "$HAS_RECEIPT" == true ]] || return 1; printf workflow-receipt; }
find_verified_historical_feature_intent() { [[ "$HAS_INTENT" == true ]] || return 1; printf 'original.sql\\tsha\\t20260907T000000Z\\toriginal-target'; }
write_migration_receipt() { printf recovered-receipt; }
`;
const shell = process.platform === 'win32' ? 'C:\\Program Files\\Git\\bin\\bash.exe' : 'bash';
function scenario(state, changes = {}) {
  const marker = state !== 'S0';
  const env = { ...process.env, MPM_ID_WESTY_ALERT_WORKFLOWS: 'westy_alert_workflows', MPM_ID_WESTY_DIAGNOSTICS: 'westy_diagnostics', MIG_ID: 'westy_alert_workflows',
    PRE_RECOVERY_STATE: state, PRE_EXISTS: String(state === 'S2'), PRE_COLUMN: String(marker), PRE_COLUMN_OK: String(marker),
    PRE_SCHEMA_OK: String(state === 'S2'), PRE_PARTIAL_CREATE_OK: String(state === 'S1'), PRE_DRIFT: String(state === 'DRIFT'),
    PRE_PREREQUISITES_OK: 'true', PRE_ROWS_ARE_WESTY_WORKFLOW_OBJECTS: 'true', PRE_ROWS: '0', PRE_SESSIONS_ROWS: '25', PRE_MARKED_SESSIONS: '0', PRE_WORKFLOWS_ROWS: '0',
    HAS_DIAGNOSTICS: 'true', HAS_RECEIPT: 'false', HAS_INTENT: 'false', ...changes };
  return spawnSync(shell, ['-c', stubs + branch], { env, encoding: 'utf8', timeout: 10000 });
}
test('workflow remote state machine requires evidence before partial/final recovery', () => {
  let result = scenario('S0'); assert.equal(result.status, 0, result.stderr); assert.match(result.stdout, /CONTINUE:false/);
  result = scenario('S0', { HAS_DIAGNOSTICS: 'false' }); assert.notEqual(result.status, 0);
  result = scenario('S1'); assert.equal(result.status, 71); assert.match(result.stderr, /original backup/);
  result = scenario('S1', { HAS_INTENT: 'true' }); assert.equal(result.status, 0, result.stderr); assert.match(result.stdout, /CONTINUE:true/);
  result = scenario('S1', { HAS_INTENT: 'true', PRE_ROWS: '1', PRE_MARKED_SESSIONS: '1' }); assert.equal(result.status, 71);
  result = scenario('S2'); assert.equal(result.status, 71); assert.match(result.stderr, /verified pre-DDL intent/);
  result = scenario('S2', { HAS_INTENT: 'true' }); assert.equal(result.status, 0, result.stderr); assert.match(result.stdout, /No DDL was replayed/);
  result = scenario('S2', { HAS_INTENT: 'true', PRE_ROWS: '2', PRE_MARKED_SESSIONS: '1', PRE_WORKFLOWS_ROWS: '1' }); assert.equal(result.status, 71); assert.match(result.stderr, /populated/);
  result = scenario('S2', { HAS_RECEIPT: 'true', PRE_ROWS: '2', PRE_MARKED_SESSIONS: '1', PRE_WORKFLOWS_ROWS: '1' }); assert.equal(result.status, 0, result.stderr); assert.match(result.stdout, /ALREADY APPLIED/);
  result = scenario('S2', { HAS_RECEIPT: 'true', PRE_DRIFT: 'true' }); assert.equal(result.status, 71);
  result = scenario('DRIFT'); assert.equal(result.status, 71);
});
