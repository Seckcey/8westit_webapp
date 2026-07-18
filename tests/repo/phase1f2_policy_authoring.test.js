'use strict';
/**
 * Phase 1F.2 — Policy & group authoring: repository guard.
 *
 * Locks the write-surface containment: admin-only live gates, CSRF-before-action, PRG on every
 * mutation, the strict validator in the save path (thresholds/patch_settings can never be
 * authored here), client-match on group membership, scope-existence checks on assignment, and
 * an etag refresh after every mutation so agents/backends learn about changes.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }

const PAGE = readN('portal/public/policies.php');
const LIB = readN('portal/lib/policy_admin.php');
const RENDER = readN('portal/lib/render.php');

const PHP_TEST_REL = 'portal/tests/policy_admin_test.php';

function runPhp(t) {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 1F.2 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP policy-admin test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

test('the Phase 1F.2 PHP validator test passes and is hermetic', (t) => {
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 1F\.2 POLICY-ADMIN TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot && outsideRepo(r.tempRoot), `fixture must live outside the checkout: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('policies.php gates: live https+admin statements, CSRF before any action', () => {
  assert.match(PAGE, /^enforce_https\(\);/m, 'enforce_https() must be a live statement');
  assert.match(PAGE, /^\$user = require_admin\(\);/m, 'require_admin() must be a live statement');
  const httpsAt = PAGE.search(/^enforce_https\(\);/m);
  const adminAt = PAGE.search(/^\$user = require_admin\(\);/m);
  assert.ok(httpsAt >= 0 && adminAt > httpsAt, 'gate order: enforce_https before require_admin');
  const csrfAt = PAGE.indexOf('csrf_check();');
  const firstAction = PAGE.indexOf("$_POST['action']");
  assert.ok(csrfAt >= 0 && firstAction > csrfAt, 'csrf_check() must run before the action is even read');
});

test('every mutation is PRG-redirected, audited, and refreshes affected policy etags', () => {
  const actions = PAGE.match(/\$action === '([a-z_]+)'/g) || [];
  assert.ok(actions.length >= 8, `expected the 8 authoring actions, saw: ${actions.join(', ')}`);
  const redirects = (PAGE.match(/pol_redirect\(/g) || []).length;
  assert.ok(redirects >= 10, 'every branch must end in a PRG redirect');
  assert.match(PAGE, /function pol_redirect\(string \$tab\): void\s*\{\s*header\('Location: policies\.php\?tab='/,
    'pol_redirect must be a real Location redirect');
  const audits = (PAGE.match(/audit\(\$uid,/g) || []).length;
  assert.ok(audits >= 8, `every mutation must audit (saw ${audits})`);
  const scopeRefresh = (PAGE.match(/policy_refresh_scope_etags\(/g) || []).length;
  const agentRefresh = (PAGE.match(/refresh_agent_policy_etag\(/g) || []).length;
  assert.ok(scopeRefresh >= 4 && agentRefresh >= 2,
    `mutations must refresh etags (scope=${scopeRefresh}, agent=${agentRefresh})`);
});

test('the save path routes through the strict validator (server-only keys unauthorable)', () => {
  assert.match(PAGE, /\$v = policy_validate_doc\(\$decoded\);/, 'policy_save must validate through policy_validate_doc');
  assert.match(PAGE, /if \(!\$v\['ok'\]\)/, 'a refused doc must stop the save');
  const fnStart = LIB.indexOf('function policy_validate_doc(');
  assert.ok(fnStart >= 0, 'policy_validate_doc must exist in lib/policy_admin.php');
  const fnBody = LIB.slice(fnStart, LIB.indexOf('function ', fnStart + 10));
  assert.match(fnBody, /default:/, 'the validator must have a refusing default case');
  assert.match(fnBody, /is not an authorable policy setting/, 'unknown keys must be refused with the honest message');
  assert.ok(!fnBody.includes("case 'thresholds'") && !fnBody.includes("case 'patch_settings'"),
    'thresholds/patch_settings must never become authorable cases here');
});

test('membership + assignment integrity checks are server-side', () => {
  assert.match(PAGE, /\(int\)\$group\['client_id'\] !== \(int\)\$agent\['client_id'\]/,
    'member_set must refuse a cross-client group (server-side, not just the filtered select)');
  assert.match(PAGE, /\$tables = \['client' => 'clients', 'site' => 'sites', 'group' => 'device_groups', 'device' => 'agents'\]/,
    'assign_add must verify the scope row exists in its real table');
  assert.match(PAGE, /max\(0, min\(10000, \(int\)/, 'priority must be int-clamped');
});

test('the page stays within its lane (no unsafe sinks; no server-only keys authored)', () => {
  assert.ok(!PAGE.includes('innerHTML'), 'policies.php must not contain innerHTML');
  // The one inline script is display glue (scope-picker sync): it may touch the DOM but must
  // make NO network calls. PHP-side PDO ->fetch() is unrelated and fine.
  const scriptAt = PAGE.indexOf('<' + 'script>');
  if (scriptAt >= 0) {
    const script = PAGE.slice(scriptAt, PAGE.indexOf('</' + 'script>', scriptAt));
    for (const banned of ['fetch(', 'XMLHttpRequest', 'WebSocket', 'location =', 'location.href']) {
      assert.ok(!script.includes(banned), `the inline script must not contain ${JSON.stringify(banned)}`);
    }
  }
  assert.ok(!/INSERT INTO policies \(name, description, doc_json[^)]*\)[^;]*thresholds/i.test(PAGE),
    'no write path may inject server-only keys');
  assert.match(RENDER, /mp_nav_link\('policies\.php'/, 'the nav must link the authoring page');
  const polAt = RENDER.indexOf("'policies.php'");
  const usersAt = RENDER.indexOf("'users.php'");
  assert.ok(polAt >= 0 && usersAt > polAt, 'Policies link must sit before the admin Users block');
});
