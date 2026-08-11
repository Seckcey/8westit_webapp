const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const LIB = read('portal/lib/onboarding.php');
const PAGE = read('portal/public/onboarding.php');
const INDEX = read('portal/public/index.php');
const DEPLOY = read('portal/public/deploy.php');
const CLIENTS = read('portal/public/clients.php');

test('automatic onboarding is receipt-bound and tenant scoped', () => {
  assert.match(LIB, /tenant_provision_requests WHERE tenant_id = \?/);
  assert.match(LIB, /\$tenantId === MP_SINGLE_TENANT_ID/);
  assert.match(LIB, /clients c WHERE c\.tenant_id = \?/);
  assert.match(LIB, /JOIN clients c ON c\.id = k\.client_id AND c\.tenant_id = \?/);
  assert.match(LIB, /a\.tenant_id = \? OR \(a\.tenant_id = \? AND a\.origin_tenant_id = \?\)/);
  assert.match(LIB, /execute\(\[\$tenantId, MP_SINGLE_TENANT_ID, \$tenantId\]\)/);
  assert.doesNotMatch(LIB, /a\.is_archived = 0 AND a\.last_seen_at/);
});

test('new admins resume setup while technicians and completed tenants reach the dashboard', () => {
  assert.match(INDEX, /\(\$user\['role'\] \?\? ''\) === 'admin'/);
  assert.match(INDEX, /\$onboarding\['eligible'\] && !\$onboarding\['complete'\]/);
  assert.match(INDEX, /header\('Location: onboarding\.php'\)/);
});

test('wizard reuses the existing client deployment dashboard and ID team surfaces', () => {
  for (const href of ['clients.php?onboarding=1', 'deploy.php?onboarding=1', 'onboarding.php']) assert.match(PAGE, new RegExp(href.replace('?', '\\?')));
  assert.match(LIB, /suite_logout_url\(\)/);
  assert.match(LIB, /\/users\.php/);
  assert.doesNotMatch(PAGE, /INSERT|UPDATE|DELETE/i);
  assert.match(DEPLOY, /\$fromOnboarding/);
  assert.match(DEPLOY, /Location: deploy\.php' \. \(\$fromOnboarding \? '\?onboarding=1'/);
  assert.match(DEPLOY, /href="onboarding\.php">Back to setup checklist/);
  assert.match(CLIENTS, /Location: clients\.php' \. \(\$fromOnboarding \? '\?onboarding=1'/);
  assert.match(CLIENTS, /href="onboarding\.php">Back to setup checklist/);
});

test('the executable onboarding isolation suite passes', (t) => {
  let out;
  try {
    out = execFileSync('php', ['portal/tests/onboarding_test.php'], { cwd: ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (process.env.CI) assert.fail('php unavailable in CI');
      t.skip('php unavailable');
      return;
    }
    assert.fail(`onboarding suite failed:\n${(e.stdout || '')}${(e.stderr || '')}`);
  }
  assert.match(out, /PASS=8 FAIL=0/);
});
