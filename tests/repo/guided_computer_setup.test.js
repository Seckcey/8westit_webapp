const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT: ROOT } = require('./_helpers.js');
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');

const deploy = read('portal/public/deploy.php');
const clients = read('portal/public/clients.php');
const setup = read('portal/lib/computer_setup.php');

test('setup resumes only under authentication and the active tenant boundary', () => {
  assert.ok(deploy.indexOf('require_login()') < deploy.indexOf('mp_computer_setup_find(db()'));
  assert.match(setup, /c\.tenant_id = \? AND t\.status = \\'active\\'/);
  assert.match(setup, /k\.is_active = 1 AND \(k\.expires_at IS NULL OR k\.expires_at > UTC_TIMESTAMP\(\)\)/);
  assert.match(deploy, /layout_header\('Add a computer', \$user, true, \$newReady\)/);
  assert.match(deploy, /layout_footer\(\$newReady\)/);
  const overview = deploy.slice(deploy.indexOf('$keys = tenant_query'), deploy.indexOf('$csrf ='));
  assert.doesNotMatch(overview, /key_value|k\.\*/);
});

test('guided setup retains reviewed identity and explicit installation boundaries', () => {
  assert.match(clients, /mp_managed_customer_web_onboarding_plan\(/);
  assert.match(clients, /mp_managed_customer_web_onboarding_apply\(/);
  assert.match(clients, /Edit details/);
  assert.match(clients, /It does not create another Milepost tenant/);
  assert.match(deploy, /'Choose client', 2 => 'Choose system', 3 => 'Connect computer'/);
  assert.match(deploy, /Creating a link does not connect a computer/);
  assert.match(deploy, /automatically asks for administrator approval/);
  assert.match(deploy, /administrator's credentials if the client uses a standard account/);
  assert.match(deploy, /error stays visible and gives the location of a local result log/);
  assert.match(deploy, /mp_enrollment_receipts\(db\(\), tenant_require\(\), \$selectedClientId, \$newKeyId\)/);
  assert.match(deploy, /Older computers are still available in the client’s computer list/);
  assert.match(deploy, /<details class="setup-details">\s*<summary>Technical details<\/summary>/);
  assert.doesNotMatch(read('portal/public/assets/js/setup.js'), /fetch\(|XMLHttpRequest|innerHTML/);
});

test('technician setup explains admin-only client creation instead of offering a dead end', () => {
  assert.match(deploy, /\$canAddClient = \(\$user\['role'\] \?\? ''\) === 'admin'/);
  assert.match(deploy, /if \(\$canAddClient\):[\s\S]*?<p class="setup-add-client"><a href="clients\.php\?add=1/);
  assert.match(deploy, /else:.*?Client missing\? Ask an administrator to add the business/);
});

test('scoped resume and honest progress work against a real isolated database', (t) => {
  try {
    const output = execFileSync('php', ['portal/tests/computer_setup_test.php'], { cwd: ROOT, encoding: 'utf8' });
    assert.match(output, /PASS=\d+ FAIL=0/);
  } catch (error) {
    if (error.code === 'ENOENT' && !process.env.CI) return t.skip('PHP unavailable locally');
    assert.fail(`Setup scope tests failed: ${error.stdout || ''}${error.stderr || error.message}`);
  }
});
