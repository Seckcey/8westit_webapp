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

const { REPO_ROOT, screens } = require('./_helpers');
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
  // EXACT counts (not floors): a new mutation branch must consciously add its audit + etag
  // refresh AND bump these numbers — a floor would let an unaudited 9th branch pass silently.
  const audits = (PAGE.match(/audit\(\$uid,/g) || []).length;
  assert.strictEqual(audits, 10, `every mutation must audit; if you added a branch, add its audit() and bump this (saw ${audits})`);
  assert.match(PAGE, /function pol_redirect\(string \$tab\): void\s*\{\s*header\('Location: policies\.php\?tab='/,
    'pol_redirect must be a real Location redirect');
  const redirects = (PAGE.match(/pol_redirect\(/g) || []).length;
  assert.ok(redirects >= audits, 'every mutating branch must end in a PRG redirect');
  // Every mutation persists affected etags through one of the two refresh helpers.
  // 4 refresh call-sites remain in the page (group_delete, member_set,
  // policy_delete, assign_toggle/delete). Phase 6.2b moved assign_add's refresh into the SHARED
  // writer policy_admin_assign (one behavior, two front doors) — pinned in its new home below.
  // (group_add/rename and policy_save-insert change no existing device's resolution, so they
  // legitimately don't refresh.)
  const refreshes = (PAGE.match(/policy_refresh_scope_(etags|rows)\(|refresh_agent_policy_etag\(/g) || []).length;
  assert.match(PAGE, /policy_admin_update\(\$id, \$name, \$desc, \$v\['doc'\]\)/);
  assert.match(LIB, /function policy_admin_update\([\s\S]*?policy_refresh_scope_rows\(policy_admin_enabled_scopes\(\$pdo, \$id\)\)/);
  assert.ok(refreshes >= 4, `every resolution-changing mutation must refresh affected policy etags (saw ${refreshes})`);
  const assignFnStart = LIB.indexOf('function policy_admin_assign(');
  assert.ok(assignFnStart >= 0, 'the shared assign writer must exist in lib/policy_admin.php');
  const assignFnBody = LIB.slice(assignFnStart, LIB.indexOf('function ', assignFnStart + 10) === -1 ? LIB.length : LIB.indexOf('function ', assignFnStart + 10));
  assert.match(assignFnBody, /policy_refresh_scope_etags\(\$scopeType, \$scopeId\);/,
    'the shared assign writer must refresh the scope etags it changes (assign_add delegates here)');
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
  // T-7 (2026-08-10): the tenant-blind `$tables` map + interpolated existence probe became four
  // LITERAL ownership statements — an interpolated table name is invisible to both tenancy
  // scanners, and existence-only would bind policy to a FOREIGN client/site/group/device id.
  // Pin each type: the writer must verify the scope row exists AND belongs to the acting tenant.
  assert.match(LIB, /'SELECT id FROM clients WHERE id = \? AND tenant_id = \?'/,
    'client scope: ownership, not mere existence');
  assert.match(LIB, /'SELECT s\.id FROM sites s JOIN clients c ON c\.id = s\.client_id AND c\.tenant_id = \? WHERE s\.id = \?'/,
    'site scope: ownership through the client row');
  assert.match(LIB, /'SELECT g\.id FROM device_groups g JOIN clients c ON c\.id = g\.client_id AND c\.tenant_id = \? WHERE g\.id = \?'/,
    'group scope: ownership through the client row');
  assert.match(LIB, /'SELECT id FROM agents WHERE id = \? AND tenant_id = \? AND is_archived = 0'/,
    'device scope: ownership (agents carries its own tenant_id, R3) and still excludes archived agents');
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
  // The rail links the authoring page in MSP Admin, for administrators only (the page 403s a tech),
  // alongside Team, so a tech never sees a dead link. The one list of screens says both.
  const { byFile } = screens();
  assert.equal(byFile['policies.php'].place, 'admin', 'the nav must link the authoring page');
  assert.deepEqual(byFile['policies.php'].offered, ['house', 'admin'], 'Policies link must be inside the admin role check');
  assert.deepEqual(byFile['users.php'].offered, ['house', 'admin'], 'Users link stays inside the admin role check alongside Policies');
});
