'use strict';

/**
 * PHASE 4A.5 — SCRIPT LIBRARY SAFETY AUDIT GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change).
 * It proves, without a database, a network, production, or Mission Control:
 *
 *   1. the hermetic Phase 4A.5 PHP test passes and never touches the checkout's real config.php;
 *   2. script_safety_snapshot() is pure (no DB/network/filesystem/logging) and — although it READS each
 *      script body to derive risk signals — it NEVER emits a body/payload/secret (no 'body' output key);
 *   3. mp_script_risk_signals() returns catalogue KEYS only, never body text;
 *   4. production_ready is hard-coded false in the helper;
 *   5. the audit page is GET-only: no POST/form/save/toggle/delete/activation control and no JS network call;
 *   6. the page authenticates BEFORE it gathers any data, using the existing (non-broadened) boundary;
 *   7. the Automatic Fixes page adds only the read-only navigation link (its POST action set is unchanged);
 *   8. no execution-engine library (scripts.php / lib automation.php / crons) changes in this slice;
 *   9. the slice touches exactly its seven declared paths and nothing forbidden;
 *  10. every frozen Mission Control / client-route path stays byte-identical to main;
 *  11. the Phase 4A.5 doc is honest: read-only, activates nothing, production_ready false, no migration,
 *      Phase 4A still incomplete, and free of secrets/IPs.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }
function sha256(s) { return crypto.createHash('sha256').update(s).digest('hex'); }

const LIB = readN('portal/lib/script_audit.php');
const PAGE = readN('portal/public/script_audit.php');
const HUB = readN('portal/public/automation.php');

const PHP_TEST_REL = 'portal/tests/script_audit_test.php';
const SPRINT_MARKER = PHP_TEST_REL;

/** Strip PHP block and line comments, so prose that merely NAMES a function is not read as a call site. */
function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

/** From `function NAME(` through the first line that is exactly `}` — excludes docblocks. */
function phpFunction(src, name) {
  const i = src.indexOf(`function ${name}(`);
  assert.ok(i >= 0, `function ${name}() must exist`);
  const end = src.indexOf('\n}\n', i);
  assert.ok(end >= 0, `function ${name}() must terminate`);
  return src.slice(i, end + 3);
}

function runPhp(t) {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 4A.5 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP audit test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}

function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. The hermetic behavioural proof (includes the no-body-leak assertion). ──────────────────────── */

test('the Phase 4A.5 PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);

  const r = runPhp(t);
  if (r.skipped) return;

  assert.match(r.stdout, /PHASE 4A\.5 SCRIPT AUDIT TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot, 'the test must report its MP_TEMP_ROOT fixture path');
  assert.ok(outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p4a5-[0-9a-f]+$/i, `the fixture must use the mp-p4a5- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the Phase 4A.5 PHP test source is hermetic and stubs no database', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p4a5-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.ok(!/function\s+db\s*\(/.test(SRC), 'the test must not stub db() — purity is proven against the real path');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
  // The load-bearing safety assertion must be present.
  assert.match(SRC, /no script body \/ sentinel leaks/, 'must assert no body/sentinel leaks into the snapshot');
});

/* ── 2/3/4. The helper is pure, reads the body only to classify, and never emits it. ───────────────── */

test('script_safety_snapshot() is pure — no DB, network, filesystem, or logging', () => {
  const fn = phpFunction(LIB, 'script_safety_snapshot');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->exec\(/, /\bcfg\s*\(/,
    /curl_/, /file_get_contents/, /file_put_contents/, /fopen\(/, /error_log\(/, /\bmail\(/]) {
    assert.doesNotMatch(fn, forbidden, `the snapshot must be pure — no ${forbidden}`);
  }
  // It legitimately READS the body (to classify), but must NEVER place a body/payload/secret in the OUTPUT.
  assert.match(fn, /mp_script_risk_signals\s*\(\s*\(string\)\(\$s\['body'\]/, 'the body must be read only into the signal classifier');
  assert.ok(!/'body'\s*=>/.test(fn), 'no output row may carry a body field');
  assert.ok(!/'payload'\s*=>/.test(fn), 'no output row may carry a payload field');
  assert.ok(!/'secret'\s*=>/.test(fn), 'no output row may carry a secret field');
  // production_ready is a hard-coded false literal — never true, never derived from a variable.
  assert.match(fn, /'production_ready'\s*=>\s*false\b/, 'production_ready must be a hard-coded false');
  assert.ok(!/'production_ready'\s*=>\s*true\b/.test(fn), 'production_ready must never be set true');
  assert.ok(!/'production_ready'\s*=>\s*\$/.test(fn), 'production_ready must not be derived from a variable');
});

test('mp_script_risk_signals() returns catalogue KEYS only — never body text', () => {
  const fn = phpFunction(LIB, 'mp_script_risk_signals');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /\bcfg\s*\(/, /file_get_contents/, /fopen\(/, /error_log/]) {
    assert.doesNotMatch(fn, forbidden, `the classifier must be pure — no ${forbidden}`);
  }
  // It may only push the catalogue KEY — never the body or a matched substring.
  assert.match(fn, /\$hits\[\]\s*=\s*\$key\s*;/, 'the classifier must push the catalogue key');
  assert.ok(!/\$hits\[\]\s*=\s*\$body/.test(fn), 'the classifier must never return the body');
  assert.ok(!/substr\s*\(\s*\$body/.test(fn), 'the classifier must never return a body substring');
  assert.ok(!/preg_match\s*\([^)]*,\s*\$body\s*,\s*\$/.test(fn), 'the classifier must not capture matched text into a variable');
  // The catalogue is fixed data (no I/O).
  const cat = phpFunction(LIB, 'mp_script_risk_catalogue');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /\bcfg\s*\(/, /file_get_contents/, /curl_/]) {
    assert.doesNotMatch(cat, forbidden, `the catalogue must be fixed data — no ${forbidden}`);
  }
});

/* ── 5. The page is READ-ONLY / GET-only. ─────────────────────────────────────────────────────────── */

test('the audit page is GET-only: rejects non-GET with 405, and has no mutation surface', () => {
  assert.ok(!/\$_POST/.test(PAGE), 'the page must not read $_POST');
  assert.ok(!/<form/i.test(PAGE), 'the page must contain no form');
  assert.ok(!/method\s*=\s*["']post["']/i.test(PAGE), 'the page must submit nothing');
  assert.ok(!/name\s*=\s*["']action["']/i.test(PAGE), 'the page must carry no POST action field');
  assert.ok(!/csrf/i.test(PAGE), 'a read-only GET page needs no CSRF token');
  for (const verb of [/set_enabled\s*\(/, /_save\s*\(/, /_delete\s*\(/, /_toggle/, /\baudit\s*\(/, /script_run_on_agent\s*\(/]) {
    assert.doesNotMatch(PAGE, verb, `the page must not call a mutating/execution path (${verb})`);
  }
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /\bwebsocket/i, /<script/i]) {
    assert.doesNotMatch(PAGE, net, `the page must issue no JS network request (${net})`);
  }
  assert.match(PAGE, /mp_script_audit_method_allowed\s*\(\s*\$_SERVER\['REQUEST_METHOD'\]/, 'must gate on the request method');
  assert.match(PAGE, /http_response_code\s*\(\s*405\s*\)/, 'a rejected method must return 405');
  assert.match(PAGE, /header\s*\(\s*['"]Allow:\s*GET['"]\s*\)/, 'a rejected method must emit Allow: GET');
  // The rejection branch must exit WITHOUT gathering any data or touching the database.
  const guardAt = PAGE.search(/if\s*\(\s*!\s*mp_script_audit_method_allowed\s*\(/);
  assert.ok(guardAt >= 0, 'the method guard must be a rejection branch');
  const exitAt = PAGE.indexOf('exit;', guardAt);
  assert.ok(exitAt > guardAt, 'the method guard must exit on rejection');
  const rejectBlock = PAGE.slice(guardAt, exitAt);
  for (const gather of [/scripts_list\s*\(/, /script_get\s*\(/, /schedules_list\s*\(/, /automations_list\s*\(/,
    /script_safety_snapshot\s*\(/, /\bdb\s*\(/, /->query\(/, /->prepare\(/]) {
    assert.doesNotMatch(rejectBlock, gather, `the non-GET reject path must gather no data (${gather})`);
  }
});

test('mp_script_audit_method_allowed() is pure and strictly GET-only', () => {
  const fn = phpFunction(LIB, 'mp_script_audit_method_allowed');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /\bcfg\s*\(/, /file_get_contents/, /fopen\(/, /error_log/]) {
    assert.doesNotMatch(fn, forbidden, `the method policy must be pure — no ${forbidden}`);
  }
  assert.match(fn, /===\s*''\s*\|\|\s*\$m\s*===\s*'GET'/, 'only an empty method or GET is allowed');
});

test('the page authenticates BEFORE it rejects a method and BEFORE it gathers any data', () => {
  const code = stripPhpComments(PAGE);
  const loginAt = code.search(/require_login\s*\(/);
  const httpsAt = code.search(/enforce_https\s*\(/);
  const methodAt = code.search(/mp_script_audit_method_allowed\s*\(/);
  assert.ok(loginAt >= 0, 'the page must require login');
  assert.ok(httpsAt >= 0, 'the page must enforce HTTPS');
  assert.ok(httpsAt < loginAt, 'HTTPS must be enforced before login');
  assert.ok(methodAt > loginAt, 'the method rejection must come AFTER require_login()');
  for (const gather of ['script_safety_snapshot', 'scripts_list', 'script_get', 'schedules_list', 'automations_list']) {
    const at = code.search(new RegExp(`${gather}\\s*\\(`));
    if (at >= 0) {
      assert.ok(at > loginAt, `the page must call require_login() before ${gather}()`);
      assert.ok(at > methodAt, `the page must reject a non-GET method before ${gather}()`);
    }
  }
  assert.ok(!/require_admin\s*\(/.test(PAGE), 'no new/broader role model');
});

/* ── 7. The hub page adds only the read-only navigation link. ─────────────────────────────────────── */

test('the Automatic Fixes page adds exactly the read-only audit link, nothing else', () => {
  assert.match(HUB, /href="script_audit\.php"/, 'a link to the audit page must exist');
  const linkIdx = HUB.indexOf('script_audit.php');
  const around = HUB.slice(Math.max(0, linkIdx - 60), linkIdx + 60);
  assert.match(around, /<a\b[^>]*href="script_audit\.php"/, 'the audit link must be a plain <a> navigation');
  const actions = [...HUB.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(actions)].sort(), ['automation_delete', 'automation_save', 'automation_toggle',
    'playbook_add', 'schedule_delete', 'schedule_save', 'schedule_toggle', 'script_delete', 'script_save'],
    'the hub must not gain or lose a POST action');
});

/* ── 8/9/10. Engine freeze, slice scope, and the Mission Control freeze. ──────────────────────────── */

const EXPECTED = [
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md',
  'portal/lib/script_audit.php',
  'portal/public/automation.php',
  'portal/public/script_audit.php',
  'portal/tests/script_audit_test.php',
  'tests/repo/script_library_safety_audit.test.js',
];

const FROZEN = [
  'portal/public/client.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/auth.php',
  'portal/lib/render.php',
  'portal/public/index.php',
  'portal/public/login.php',
  'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  'docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md',
  '.github/workflows/ci.yml',
  '.github/workflows/deploy-production.yml',
];

test('no execution-engine library changes in this slice', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.5 change set'); return; }
  for (const engineFile of ['portal/lib/scripts.php', 'portal/lib/automation.php',
    'portal/cron/automation_run.php', 'portal/cron/script_dispatch.php']) {
    assert.ok(!changed.includes(engineFile), `${engineFile} holds execution-engine logic — it must not change in Phase 4A.5`);
  }
});

test('Phase 4A.5 touches exactly the seven declared paths, and nothing forbidden', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.5 change set'); return; }

  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'Phase 4A.5 must touch only its seven declared files:\n  ' + outside.join('\n  '));

  const FORBIDDEN = [
    [/^portal\/db\//, 'migration / schema'],
    [/^portal\/cron\//, 'cron'],
    [/^portal\/config\//, 'config / sample config'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
    [/^\.gitattributes$/, 'line-ending config'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'Phase 4A.5 must not touch:\n  ' + hits.join('\n  '));
});

test('every frozen Mission Control / client-route path stays byte-identical (absent from the diff)', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.5 change set'); return; }
  const violated = FROZEN.filter((f) => changed.includes(f));
  assert.deepEqual(violated, [], 'these accepted Mission Control / client-route paths must not change:\n  ' + violated.join('\n  '));

  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    for (const f of FROZEN) {
      let mainBlob;
      try { mainBlob = execFileSync('git', ['show', `${base}:${f}`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
      catch { continue; }
      assert.equal(sha256(readN(f)), sha256(mainBlob.replace(/\r\n/g, '\n')), `${f} must be byte-identical to origin/main`);
    }
  }
});

/* ── 11. Documentation honesty. ───────────────────────────────────────────────────────────────────── */

test('the Phase 4A.5 doc is honest: read-only, activates nothing, production_ready false, phase incomplete', () => {
  const text = readN('docs/PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md');
  const lower = text.toLowerCase();
  assert.match(lower, /read-only/, 'must state the surface is read-only');
  assert.match(lower, /activat/, 'must address activation');
  assert.match(lower, /production_ready.{0,40}false|always false/, 'must state production_ready is always false');
  assert.match(lower, /no migration|no schema/, 'must state no migration/schema change');
  assert.match(lower, /never.{0,30}(body|script body)|no script body/, 'must state the body is never shown');
  assert.match(lower, /phase 4a remains incomplete|remains incomplete/, 'must state Phase 4A remains incomplete');
  assert.match(lower, /activates nothing|no activation|nothing.{0,20}activated/, 'must state it activates nothing');
  // No sensitive material in the doc.
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'the doc must not contain an IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'the doc must not contain credential material');
});
