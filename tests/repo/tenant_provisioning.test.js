'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const ENDPOINT = read('portal/public/api/svc/tenant_provision.php');
const LIB = read('portal/lib/tenant_provisioning.php');
const TENANTS = read('portal/public/tenants.php');
const CONFIG = read('portal/config/config.sample.php');
const CONTRACT = read('docs/AUTOMATED_MSP_PROVISIONING.md');

test('automated provisioning has a dedicated default-off pool-only service boundary', () => {
  assert.match(CONFIG, /'tenant_provisioning'\s*=>\s*\[[\s\S]*?'enabled'\s*=>\s*false/);
  assert.match(CONFIG, /'secret'\s*=>\s*'CHANGE_ME_64_HEX'/);
  assert.match(ENDPOINT, /mp_tenant_provision_authenticate\(/);
  assert.match(ENDPOINT, /mp_tenant_provision_read_body\(/);
  assert.doesNotMatch(ENDPOINT, /file_get_contents\('php:\/\/input'/);
  assert.match(ENDPOINT, /tenant_mode\(\)\s*!==\s*'pool'/);
  assert.match(LIB, /HTTP_X_MILEPOST_PROVISIONING/);
  assert.doesNotMatch(LIB, /cfg\('service_secret'/);
  assert.doesNotMatch(TENANTS, /tenant_create|mp_tenant_create_atomic|name=["']slug["']/,
    'the retired browser/manual tenant creation path must remain absent');
  assert.match(TENANTS, /signed 8 West ID provisioning endpoint is the sole customer[\s\S]*tenant creation path/i);
});

test('the global receipt ledger is documented and runtime writes stay in its narrow seam', () => {
  const tenancy = read('portal/lib/tenancy.php');
  assert.match(tenancy, /`tenant_provision_requests`[\s\S]*global control-plane identity ledger/);
  const endpoint = read('portal/public/api/svc/tenant_provision.php');
  assert.doesNotMatch(endpoint, /INSERT INTO tenant_provision_requests/,
    'the endpoint must delegate the atomic receipt write to the library seam');
});

test('durable idempotency and bounded response contract are present', () => {
  assert.match(LIB, /INSERT INTO tenant_provision_requests/);
  assert.match(LIB, /mp_tenant_create_atomic\(/);
  assert.match(LIB, /mp_tenant_provision_existing/);
  assert.match(ENDPOINT, /'invalid_request', 400/);
  assert.match(ENDPOINT, /'unauthorized', 401/);
  assert.match(ENDPOINT, /'provision_conflict', 409/);
  assert.match(ENDPOINT, /'unavailable', 503/);
  assert.doesNotMatch(ENDPOINT, /getMessage\(|json_err\(\$e/);
});

test('the protected release cannot reach the new migration before exact server-tool sync proof', () => {
  for (const name of [
    'migration_lib.sh',
    'remote_migrate.sh',
    'apply_tenant_provision_requests_migration.php',
  ]) {
    assert.match(CONTRACT, new RegExp(`tools/deploy/${name.replaceAll('.', '\\.')}`),
      `the out-of-band install contract must name ${name}`);
  }
  assert.match(CONTRACT, /root:mpdeploy[\s\S]{0,100}(?:mode `0640`|640 regular file)/,
    'all three server tools must have exact owner/group/mode/type proof');
  assert.match(CONTRACT, /sudo test ! -L "\$live_path"/,
    'the live server tools must be proven non-symlinks');
  assert.match(CONTRACT, /commit_hash="\$\(git show "\$\{EXPECTED_SHA\}:\$source_path" \| sha256sum/,
    'the install source must be hash-checked against the exact target commit blob');
  assert.match(CONTRACT, /live_hash="\$\(sudo sha256sum "\$live_path"[\s\S]{0,160}test "\$live_hash" = "\$source_hash"/,
    'each installed live file must hash-identically to the checked source');
  assert.match(CONTRACT, /workflow also refuses `migration=none`[\s\S]{0,180}application\s+cannot land first/i,
    'the first portal release must be mechanically blocked until its receipt migration is selected');
  assert.match(CONTRACT, /sync and hash-check server tools; protected migration\s+audit; protected migration apply[\s\S]{0,160}portal deploy/i,
    'server tools and the receipt table must land before application code');
});

test('the executable provisioning suite passes', (t) => {
  let out;
  try {
    out = execFileSync('php', ['portal/tests/tenant_provisioning_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (process.env.CI) assert.fail('php unavailable in CI'); t.skip('php unavailable'); return; }
    assert.fail(`provisioning suite failed:\n${(e.stdout || '')}${(e.stderr || '')}`);
  }
  assert.match(out, /FAIL=0/);
});
