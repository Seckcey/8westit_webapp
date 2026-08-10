'use strict';
/**
 * Phase 7 pool-activation runtime guards.
 *
 * These source-connected checks pin the production seams that the hermetic PHP suites exercise in
 * isolation: authentication must validate mode/schema before session mutation, Stage A must not
 * gain tenant creation merely by entering pool mode, and a successful admission must commit its
 * permanent rollback marker atomically with the registry row.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const between = (source, start, end) => {
  const a = source.indexOf(start);
  assert.ok(a >= 0, `missing start marker: ${start}`);
  const b = source.indexOf(end, a + start.length);
  assert.ok(b > a, `missing end marker after ${start}: ${end}`);
  return source.slice(a, b);
};
const ordered = (source, markers, label) => {
  let cursor = -1;
  for (const marker of markers) {
    const next = source.indexOf(marker, cursor + 1);
    assert.ok(next > cursor, `${label}: expected ${JSON.stringify(marker)} after offset ${cursor}`);
    cursor = next;
  }
};

const TENANCY = read('portal/lib/tenancy.php');
const AUTH = read('portal/lib/auth.php');
const ENROLL = read('portal/public/api/enroll.php');
const TENANTS = read('portal/public/tenants.php');
const SAMPLE = read('portal/config/config.sample.php');
const READINESS = read('portal/lib/tenancy_readiness.php');
const BOOTSTRAP = read('portal/lib/bootstrap.php');

test('tenant admission is an exact, default-off, one-slug gate independent of pool mode', () => {
  const gate = between(TENANCY, 'function mp_tenant_admission_slug()', 'function mp_tenant_create_atomic(');
  assert.match(gate, /\(\$admission\['enabled'\] \?\? null\) !== true/);
  assert.match(gate, /!is_string\(\$slug\) \|\| !mp_tenant_slug_valid\(\$slug\)/);
  assert.match(gate, /in_array\(\$slug, \['8west', 'internal'\], true\)/);
  assert.match(gate, /hash_equals\(\$approved, \$slug\)/);

  const sampleAdmission = between(SAMPLE, "'admission' => [", '        ],');
  assert.match(sampleAdmission, /'enabled' => false/);
  assert.match(sampleAdmission, /'approved_slug' => ''/);
});

test('session rehydrate, SSO, local login, and enrollment validate mode before authority changes', () => {
  const current = between(AUTH, 'function current_user()', 'function suite_sso_claims()');
  ordered(current, ['tenant_mode()', 'logout()', 'throw $e', "tenant_resolve_by('user_id'"], 'current_user');

  const sso = between(AUTH, 'function suite_sso_attempt()', 'function require_admin()');
  ordered(sso, ['$runtimeMode = tenant_mode()', "tenant_resolve_by('suite_subject'", 'session_start_secure()', "$_SESSION['uid']"], 'suite_sso_attempt');

  const local = between(AUTH, 'function login_attempt(', 'function logout()');
  ordered(local, ['$runtimeMode = tenant_mode()', 'tenant_resolve($u, $runtimeMode)', 'session_start_secure()', "$_SESSION['uid']"], 'login_attempt');
  assert.doesNotMatch(local, /TenantContextMissing/);

  ordered(ENROLL, ['tenant_mode()', "json_err('Enrollment unavailable', 503)", '$in = read_json_body()'], 'enroll endpoint');
});

test('production tenant creation gates before insert and atomically couples the durable marker', () => {
  const action = between(TENANTS, "if ($action === 'tenant_create')", "if ($action === 'tenant_rename')");
  ordered(action, [
    "$postedSlug = $_POST['slug'] ?? null",
    "$slug = is_string($postedSlug) ? $postedSlug : ''",
    "tenant_mode() !== 'pool'",
    '!mp_tenant_admission_allows($slug)',
    'mp_tenant_create_atomic(',
    'if (db() !== $transactionPdo)',
    "audit($uid, null, 'tenant_create'",
  ], 'tenants.php tenant_create');
  assert.doesNotMatch(action, /\$slug\s*=\s*(?:strtolower|trim)\(/,
    'the posted slug must be checked verbatim; case/whitespace normalization widens an exact approval');

  const atomic = between(TENANCY, 'function mp_tenant_create_atomic(', 'function mp_tenant_registry_exists(');
  ordered(atomic, [
    '$pdo->beginTransaction()',
    'INSERT INTO tenants',
    '$writeAdmissionMarker($newId, $pdo)',
    '$pdo->commit()',
  ], 'mp_tenant_create_atomic success');
  assert.match(atomic, /catch \(Throwable \$e\)[\s\S]*if \(\$pdo->inTransaction\(\)\) \$pdo->rollBack\(\);[\s\S]*throw \$e;/);
});

test('both Stage-A and rollback decisions refuse while tenant admission is open', () => {
  assert.match(READINESS, /'tenant_admission_disabled'\s*=> mp_tenant_admission_slug\(\) === null/);
  const decision = between(READINESS, 'function mp_pool_house_decide(', 'function mp_pool_preflight_decide(');
  assert.match(decision, /'tenant_admission_disabled'\s*=> \(\$snapshot\['tenant_admission_disabled'\] \?\? null\) === true/);
});

test('the exceptional cross-tenant safety audit is CLI-only, read-only, and has one caller', () => {
  const audit = between(TENANCY, 'function mp_tenant_preflight_global_counts(', 'function mp_tenant_registry_exists(');
  assert.match(audit, /PHP_SAPI !== 'cli'/);
  assert.match(audit, /mp_tenant_preflight_owner_tables\(\)/);
  assert.doesNotMatch(audit, /\b(?:INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|REPLACE|TRUNCATE)\b/i);
  assert.match(READINESS, /\$globalCounts = mp_tenant_preflight_global_counts\(\$pdo\)/);

  const production = [TENANCY, AUTH, ENROLL, TENANTS, READINESS, BOOTSTRAP].join('\n');
  assert.equal((production.match(/mp_tenant_preflight_global_counts\(/g) || []).length, 2,
    'the global audit may appear only at its definition and the readiness collector');
});

test('preflight bootstrap converts check/include failures to fixed catchable output', () => {
  const preflight = between(BOOTSTRAP, 'if ($preflightBootstrap) {', '/** Open a shared PDO connection. */');
  ordered(preflight, ['ob_start()', '$loadedConfig = @include $configPath', 'ob_end_clean()', '$CONFIG = $loadedConfig'], 'preflight config load');
  assert.match(preflight, /catch \(Throwable \$e\)[\s\S]*throw new RuntimeException\('configuration unavailable'\)/);
  assert.match(preflight, /if \(!is_array\(\$loadedConfig\) \|\| \$configOutput !== ''\)[\s\S]*throw new RuntimeException\('configuration unavailable'\)/);
});
