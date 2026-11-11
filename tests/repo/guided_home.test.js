/* A Home screen must preserve scoped facts and keep fleet controls available. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const ROOT = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(ROOT, file), 'utf8');

test('Home data truthfulness and two-tenant reader tests execute', t => {
  try {
    const output = execFileSync('php', ['portal/tests/home_test.php'], { cwd: ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    assert.match(output, /HOME TESTS: \d+ passed, 0 failed/);
  } catch (error) {
    if (error.code === 'ENOENT' && !process.env.CI) { t.skip('PHP not installed'); return; }
    assert.fail(`${error.stdout || ''}\n${error.stderr || error.message}`);
  }
});

test('Home selects no enrollment credential and preserves first-run receipt handling', () => {
  const home = read('portal/public/index.php');
  const model = read('portal/lib/home.php');
  assert.match(home, /require_login\(\)/);
  assert.match(home, /mp_onboarding_snapshot\(db\(\), tenant_require\(\)\)/);
  // Home always opens (it used to send an administrator with a running tour to Get set up, and they could not get back)
  assert.doesNotMatch(home, /header\('Location:/);
  assert.match(home, /href="onboarding\.php\?tour=1">Continue the tour<\/a>/);
  assert.match(home, /mp_home_snapshot\(\$tenantId/);
  assert.match(home, /mp_home_greeting\(\$user, \(string\)\(\$preferences\['time_zone'\]/);
  assert.doesNotMatch(home, /\$preferences\['timezone'\]/);
  assert.match(model, /'setup_allowed' => !mp_house_reclaim_client_row_reserved\(\$client\)/);
  assert.match(home, /\$canAddClient = \(\$user\['role'\] \?\? ''\) === 'admin'/);
  assert.match(model, /JOIN clients c ON c\.id = k\.client_id AND c\.tenant_id = \?/);
  assert.doesNotMatch(model, /SELECT[^;]*\b(?:key_value|auth_token_hash|rustdesk_password|payload_json)\b/is);
  assert.doesNotMatch(home, /Everything looks good|all systems healthy/);
});

test('full fleet keeps polling, additive online status, patch state and remote permission checks', () => {
  const fleet = read('portal/public/computers.php');
  assert.match(fleet, /agent_is_online_with_presence\(/);
  assert.match(fleet, /mp_remote_latest_receipts\(db\(\), tenant_require\(\), \$allIds\)/);
  assert.match(fleet, /render_agent_operator_action\(\$r, \$on\)/);
  assert.match(fleet, /render_agent_patch_state\(/);
  assert.match(fleet, /class="grid agents-grid"/);
  assert.match(read('portal/public/assets/js/app.js'), /fetch\('status\.php'/);
});

test('Home uses the approved day/night illustration and readable responsive task layout', () => {
  const home = read('portal/public/index.php');
  const css = read('portal/public/assets/css/home.css');
  for (const asset of ['experience-coast-day.png', 'experience-coast-night.png']) {
    assert.match(home, new RegExp(asset.replace('.', '\\.')));
    assert.ok(fs.statSync(path.join(ROOT, 'portal/public/assets/img', asset)).size > 1024, `${asset} exists as a real illustration`);
  }
  assert.match(home, /Start here/);
  assert.match(home, /Continue setup/);
  assert.match(home, /Your clients/);
  assert.match(home, /resources\/views\/home_recent_endpoints\.php/);
  assert.match(read('portal/resources/views/home_recent_endpoints.php'), /Recently connected/);
  assert.match(home, /data-mp-ask-westy/);
  assert.match(css, /@media\(max-width:600px\)/);
  assert.match(css, /overflow-wrap:anywhere/);
  assert.match(css, /html\[data-theme="dark"\]/);
  assert.match(css, /prefers-color-scheme:dark/);
});
