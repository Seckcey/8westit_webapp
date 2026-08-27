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

const MIGRATION = read('portal/db/migrations/2026-08-27_westy_failure_outbox.sql');
const CATALOG = read('tools/deploy/migration_lib.sh');
const CONTRACT = read('tools/deploy/westy_failure_outbox_migration_contract.php');
const APPLIER = read('tools/deploy/apply_westy_failure_outbox_migration.php');
const REMOTE = read('tools/deploy/remote_migrate.sh');
const CONFIRM = read('tools/deploy/confirm_migration.sh');
const WORKFLOW = read('.github/workflows/deploy-production.yml');
const CI = read('.github/workflows/ci.yml');
const RUNTIME = read('portal/lib/westy_failure.php');
const CHAT = read('portal/public/api/assistant_chat.php');

const FULL = '56009d2ccb902be89544bbe390d9b5773dc851f3a97865b481b0935043e78831';
const EXEC = 'dfe6111e0d74b8b30a565b2ba3cf572940a9c1bba46dfd760e2d78b35349cf61';
const REL = 'portal/db/migrations/2026-08-27_westy_failure_outbox.sql';

test('Westy failure migration bytes and catalog/applier pins agree', () => {
  assert.equal(Buffer.byteLength(MIGRATION), 3458, 'migration size drift');
  assert.equal(sha(MIGRATION), FULL, 'full SHA-256 drift');
  const at = MIGRATION.indexOf('SET NAMES utf8mb4;');
  assert.ok(at >= 0, 'executable marker missing');
  assert.equal(sha(MIGRATION.slice(at)), EXEC, 'executable SHA-256 drift');
  for (const pin of [
    'MPM_ID_WESTY_FAILURE_OUTBOX="westy_failure_outbox"',
    `MPM_REPO_PATH_WESTY_FAILURE_OUTBOX="${REL}"`,
    `MPM_FULL_SHA256_WESTY_FAILURE_OUTBOX="${FULL}"`,
    `MPM_EXEC_SHA256_WESTY_FAILURE_OUTBOX="${EXEC}"`,
    'MPM_MODE_WESTY_FAILURE_OUTBOX="100644"',
    'MPM_SIZE_BYTES_WESTY_FAILURE_OUTBOX="3458"',
    'MPM_TABLE_WESTY_FAILURE_OUTBOX="westy_failure_outbox"',
  ]) assert.ok(CATALOG.includes(pin), `catalog pin missing: ${pin}`);
  for (const pin of [
    "const MP_WFO_MIGRATION_ID = 'westy_failure_outbox';",
    `const MP_WFO_MIGRATION_REPO_PATH = '${REL}';`,
    `const MP_WFO_MIGRATION_FULL_SHA256 = '${FULL}';`,
    `const MP_WFO_MIGRATION_EXEC_SHA256 = '${EXEC}';`,
    'const MP_WFO_MIGRATION_SIZE_BYTES = 3458;',
  ]) assert.ok(CONTRACT.includes(pin), `contract pin missing: ${pin}`);
  assert.match(CATALOG, /\$id" == "\$MPM_ID_WESTY_FAILURE_OUTBOX"/,
    'catalog field lookup must have a dedicated branch');
  assert.match(CATALOG, /basename "\$MPM_REPO_PATH_WESTY_FAILURE_OUTBOX"[\s\S]*MPM_ID_WESTY_FAILURE_OUTBOX/,
    'archive basename must reverse-map only to the fixed id');
});

test('protected migration closes both tables and ordered auto-commit recovery states', () => {
  for (const seam of [
    'wfo_payload_shape_ok', 'wfo_expected_health_columns', 'wfo_expected_outbox_columns',
    'wfo_expected_health_indexes', 'wfo_expected_outbox_indexes', 'wfo_expected_health_checks',
    'wfo_expected_outbox_checks', 'IS_VISIBLE', 'wfo_tenants_prerequisite_mismatches',
    "'recovery_state'=>$state", "'row_count_is_westy_object_count'=>true",
    'post-health S1 checkpoint verification failed', 'post-apply exact empty S2 verification failed',
    'GET_LOCK(?,0)',
  ]) assert.ok(CONTRACT.includes(seam), `strict migration seam missing: ${seam}`);
  assert.match(CONTRACT,
    /if \(\$state==='S0'\)[\s\S]*\$pdo->exec\(\$statements\[2\]\)[\s\S]*S1[\s\S]*\$pdo->exec\(\$statements\[3\]\)/,
    'fresh apply must checkpoint the exact health-only S1 before creating the outbox');
  assert.match(APPLIER, /wfo_payload_errors\(\$sql,true\)/,
    'applier must require exact raw bytes');
  assert.match(APPLIER, /wfo_migration_lock\(\$pdo\)[\s\S]*wfo_apply_statements/,
    'database transition must hold its dedicated advisory lock');
  assert.doesNotMatch(APPLIER, /echo[^\n]*(?:pass|dsn)|fwrite[^\n]*(?:pass|dsn)/i,
    'applier must not print credentials or connection strings');
});

test('remote runner admits only safe Westy S0, empty S1, or receipted exact S2', () => {
  assert.match(REMOTE, /MPM_ID_WESTY_FAILURE_OUTBOX"\) APPLIER="\$HERE\/apply_westy_failure_outbox_migration\.php"/,
    'selected id must map to its dedicated applier');
  assert.match(REMOTE, /apply_westy_failure_outbox_migration\.php[\s\S]*westy_failure_outbox_migration_contract\.php[\s\S]*migration applier is missing/,
    'server must refuse when the newly attested tools are absent');
  assert.match(REMOTE, /WESTY_FAILURE_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated exact S2 idempotency must require a strong receipt');
  assert.match(REMOTE, /PRE_RECOVERY_STATE" == "S0"[\s\S]*PRE_RECOVERY_STATE" == "S1"[\s\S]*not an admitted S0\/S1 state without a receipt/,
    'unreceipted apply must be limited to pristine S0 or exact empty health-first S1');
  assert.match(REMOTE, /APPLY_HEALTH_ROWS" == "0"[\s\S]*APPLY_WESTY_OUTBOX_ROWS" == "0"/,
    'first receipt must follow an exact empty S2 postflight');
  assert.match(REMOTE, /delivery remains default off; no ticket, close, endpoint action, AI action, credential, or customer content created/,
    'success text must preserve the dark ownership boundary');
});

test('manual workflow, exact confirmations, first-release gate, and CI are wired', () => {
  assert.match(WORKFLOW, /^\s+- westy_failure_outbox$/m, 'manual workflow selection missing');
  assert.match(WORKFLOW, /APPLY MILEPOST WESTY FAILURE OUTBOX MIGRATION/,
    'workflow must disclose the exact per-id phrase');
  assert.match(CONFIRM, /westy_failure_outbox_marker="portal\/db\/migrations\/2026-08-27_westy_failure_outbox\.sql"/,
    'first release must compare the accepted tree with the migration marker');
  assert.match(CONFIRM, /westy_failure_outbox must be applied before the first portal release/,
    'portal streaming must refuse before both tables exist');
  assert.match(CONFIRM, /SYNCED MILEPOST WESTY FAILURE OUTBOX TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'migration requires target-bound server-tool synchronization');
  assert.match(CONFIRM, /westy_failure_outbox\)[\s\S]*APPLY MILEPOST WESTY FAILURE OUTBOX MIGRATION/,
    'apply requires its own phrase');
  for (const invocation of [
    'php portal/tests/westy_failure_test.php',
    'php portal/tests/westy_failure_dispatch_driver_test.php',
    'php tools/deploy/tests/westy_failure_outbox_verifier_test.php',
    'php portal/tests/westy_failure_mysql_test.php',
  ]) assert.ok(CI.includes(invocation), `CI invocation missing: ${invocation}`);
});

test('runtime has a separate default-off, failure-only Safeharbor contract', () => {
  assert.match(RUNTIME, /const MP_WESTY_FAILURE_SERVICE = 'milepost-westy'/);
  assert.match(RUNTIME, /const MP_WESTY_FAILURE_ENDPOINT = 'https:\/\/safeharbor\.8westit\.com\/api\/svc\/westy\.php'/);
  assert.match(RUNTIME, /\(\$raw\['enabled'\] \?\? null\) === true/,
    'transport must require a literal true gate');
  assert.match(RUNTIME, /\$services !== \[\] && \$services !== \[MP_WESTY_FAILURE_SERVICE\]/,
    'service allowlist must admit only the fixed identity');
  assert.match(RUNTIME, /\['provider_call_failed', 'empty_response'\]/,
    'wire vocabulary must be failure-only');
  assert.match(RUNTIME,
    /hash_equals\(\(string\)\$row\['payload_sha256'\], hash\('sha256', \(string\)\$row\['payload_json'\]\)\)/,
    'dispatcher must recompute and verify the frozen payload hash before sending');
  const deliveryUpdates = [...RUNTIME.matchAll(/UPDATE westy_failure_outbox\s+SET([\s\S]*?)WHERE/g)]
    .map((match) => match[1]);
  assert.equal(deliveryUpdates.length, 2, 'runtime must have only the two bounded delivery-state updates');
  for (const setClause of deliveryUpdates) {
    assert.doesNotMatch(setClause, /(?:tenant_id|event_id|payload_json|payload_sha256)\s*=/,
      'application delivery must never rewrite tenant, event, payload, or hash fields');
  }
  assert.doesNotMatch(RUNTIME, /['"](?:resolved|closed|recovered)['"]\s*=>/,
    'runtime must have no success/close/resolve wire event');
  assert.match(CHAT, /empty\(\$r\['refusal'\]\)[\s\S]*mp_westy_failure_record/,
    'provider refusal must not enqueue a provider-failure ticket');
  assert.match(CHAT,
    /\$providerCallWasEligible = \$reportProviderFailure && ai_provider_ready\(\$provider\);[\s\S]*if \(\$providerCallWasEligible && empty\(\$r\['refusal'\]\)\)/,
    'missing-key/setup failures before a real provider call must not enqueue an outage ticket');
  const providerDispatchAt = CHAT.indexOf('ai_provider_complete($sys, $userTurn, westy_chat_schema(), $selection)');
  const reporterUuidAt = CHAT.indexOf('mp_westy_failure_uuidv4()');
  assert.ok(providerDispatchAt >= 0 && reporterUuidAt > providerDispatchAt,
    'optional reporter UUID generation must not be able to fail before provider dispatch');
  assert.match(CHAT, /\$reply === ''[\s\S]*'empty_response'/,
    'only a genuinely empty successful reply uses the empty-response failure class');
  assert.match(CHAT, /mp_westy_failure_record_success/,
    'non-empty success may update local health only');
});

test('PHP syntax and pure verifier pass locally when PHP is available', (t) => {
  try {
    for (const file of [
      'tools/deploy/westy_failure_outbox_migration_contract.php',
      'tools/deploy/apply_westy_failure_outbox_migration.php',
      'tools/deploy/tests/westy_failure_outbox_verifier_test.php',
    ]) execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['tools/deploy/tests/westy_failure_outbox_verifier_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
  } catch (error) {
    if (error && error.code === 'ENOENT') { t.skip('PHP is unavailable locally'); return; }
    assert.fail(`protected verifier failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});
