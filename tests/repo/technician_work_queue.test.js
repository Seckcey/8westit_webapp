'use strict';

/**
 * PHASE 5.1 — TECHNICIAN WORK QUEUE GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job. It proves, without a
 * database, a network, production, or Mission Control:
 *
 *   1. the hermetic Phase 5.1 PHP test passes (priority/empty/truncation + no-secret-leak) and is hermetic;
 *   2. work_queue_snapshot() is PURE (no DB/network/fs/logging) and emits no body/output/payload/token/ip;
 *   3. work_queue_recent_failed_jobs() is a bounded, READ-ONLY reader (SELECT only, LIMIT, non-archived);
 *   4. the page is GET-only and read-only: no POST/form/CSRF, no write SQL, no mutation/execution/activation;
 *   5. the inline filter script is inert: no network call and no unsafe DOM sink;
 *   6. auth + single-tenant isolation are preserved (enforce_https + require_login; no new per-client scoping);
 *   7. it reuses existing routes/helpers and adds a nav link; no CSS/JS change (MP_ASSET_VER not bumped);
 *   8. the slice touches only its declared paths; no schema/migration/cron/engine change; MC paths frozen;
 *   9. the doc is honest.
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

const LIB = readN('portal/lib/work_queue.php');
const PAGE = readN('portal/public/work_queue.php');
const RENDER = readN('portal/lib/render.php');

const PHP_TEST_REL = 'portal/tests/work_queue_test.php';
const SPRINT_MARKER = PHP_TEST_REL;
const R2_MARKER = 'docs/PHASE_1_6_R2_EVENT_CONVERGENCE.md';
const GUIDED_EXPERIENCE_MARKER = 'docs/design/MILEPOST_GUIDED_EXPERIENCE.md';
// The Phase 1.6 R2 convergence change set touches this slice's files under its OWN guard
// (tests/repo/phase1_6_r2_convergence.test.js) — the scoped 5.1 assertions stand down for it.
function isOwnSlice(changed) { return changed.includes(SPRINT_MARKER) && !changed.includes(R2_MARKER) && !changed.includes(GUIDED_EXPERIENCE_MARKER); }

function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}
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
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 5.1 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP work-queue test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. Hermetic behavioural proof. ────────────────────────────────────────────────────────────────── */

test('the Phase 5.1 PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 5\.1 WORK QUEUE TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot && outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p51-[0-9a-f]+$/i, `the fixture must use the mp-p51- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the Phase 5.1 PHP test source is hermetic and asserts the no-leak proof', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p51-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
  assert.match(SRC, /no device\/job secret sentinel leaks/, 'must assert no device/job secret leaks');
});

/* ── 2. The aggregator is pure and never emits a secret. ──────────────────────────────────────────── */

test('work_queue_snapshot() is pure — no DB, network, filesystem, or logging; emits no secret field', () => {
  const fn = phpFunction(LIB, 'work_queue_snapshot');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->exec\(/, /\bcfg\s*\(/,
    /curl_/, /file_get_contents/, /file_put_contents/, /fopen\(/, /error_log\(/, /\bmail\(/]) {
    assert.doesNotMatch(fn, forbidden, `the snapshot must be pure — no ${forbidden}`);
  }
  for (const leak of [/'body'\s*=>/, /'output'\s*=>/, /'payload'\s*=>/, /'rustdesk_id'\s*=>/, /'rustdesk_pass'\s*=>/, /'auth_token/, /'public_ip'\s*=>/]) {
    assert.doesNotMatch(fn, leak, `the snapshot output must not carry ${leak}`);
  }
});

test('mp_work_item_rank() is a pure deterministic priority (no I/O)', () => {
  const fn = phpFunction(LIB, 'mp_work_item_rank');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /\bcfg\s*\(/, /file_get_contents/, /error_log/]) {
    assert.doesNotMatch(fn, forbidden, `pure — no ${forbidden}`);
  }
  assert.match(fn, /'alert'/, 'must rank alerts');
  assert.match(fn, /'job'/, 'must rank failed jobs');
});

/* ── 3. The failed-jobs reader is bounded and READ-ONLY. ──────────────────────────────────────────── */

test('work_queue_recent_failed_jobs() is a bounded, read-only reader', () => {
  const fn = phpFunction(LIB, 'work_queue_recent_failed_jobs');
  assert.match(fn, /SELECT/i, 'must be a SELECT');
  for (const write of [/\bINSERT\b/i, /\bUPDATE\b/i, /\bDELETE\b/i, /\bREPLACE\b/i, /->exec\(/]) {
    assert.doesNotMatch(fn, write, `the reader must never write (${write})`);
  }
  assert.match(fn, /LIMIT\s+\$limit/, 'must bound the read with a LIMIT');
  assert.match(fn, /is_archived\s*=\s*0/, 'must exclude archived agents');
  assert.match(fn, /status IN \('error','expired'\)/, 'must read only failed jobs');
  assert.match(fn, /catch \(Throwable/, 'must fail closed (returns [] on error)');
});

/* ── 4/5. The page is READ-ONLY / GET-only, and its inline filter is inert. ───────────────────────── */

test('the page is GET-only and read-only (no POST/form/CSRF/write/mutation)', () => {
  assert.ok(!/\$_POST/.test(PAGE), 'no $_POST');
  assert.ok(!/<form/i.test(PAGE), 'no form');
  assert.ok(!/method\s*=\s*["']post["']/i.test(PAGE), 'submits nothing');
  assert.ok(!/csrf/i.test(PAGE), 'no CSRF needed on a read-only page');
  // SQL-write detection is phrase-specific so the English word "Update(s)" in the UI never false-positives.
  for (const write of [/\bINSERT\s+INTO\b/i, /\bUPDATE\s+\w+\s+SET\b/i, /\bDELETE\s+FROM\b/i, /\bREPLACE\s+INTO\b/i,
    /->exec\(/, /_save\s*\(/, /_delete\s*\(/, /set_enabled\s*\(/, /_toggle\b/, /\baudit\s*\(/]) {
    assert.doesNotMatch(PAGE, write, `the page must not mutate (${write})`);
  }
  // It reads via existing helpers and one bounded SELECT; no MC access.
  assert.ok(!/mission|mc_|missioncontrol/i.test(PAGE), 'no Mission Control access');
});

test('the inline filter script is inert: no network call, no unsafe DOM sink', () => {
  assert.match(PAGE, /<script>/, 'the product page uses an inline filter script');
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /new WebSocket/i, /\.ajax\(/]) {
    assert.doesNotMatch(PAGE, net, `the filter script must issue no network request (${net})`);
  }
  for (const sink of [/innerHTML/, /outerHTML/, /insertAdjacentHTML/, /document\.write/, /\beval\s*\(/, /new Function/]) {
    assert.doesNotMatch(PAGE, sink, `the filter script must use no unsafe DOM sink (${sink})`);
  }
});

/* ── 6. Auth + isolation preserved. ──────────────────────────────────────────────────────────────── */

test('the page enforces HTTPS + login before gathering, adds no broader role or per-client scoping', () => {
  const code = stripPhpComments(PAGE);
  const httpsAt = code.search(/enforce_https\s*\(/);
  const loginAt = code.search(/require_login\s*\(/);
  assert.ok(httpsAt >= 0 && loginAt >= 0 && httpsAt < loginAt, 'enforce_https() then require_login() first');
  for (const gather of ['work_queue_snapshot', 'alerts_list', 'patch_fleet', 'work_queue_recent_failed_jobs']) {
    const at = code.search(new RegExp(`${gather}\\s*\\(`));
    if (at >= 0) assert.ok(at > loginAt, `must require_login() before ${gather}()`);
  }
  assert.ok(!/require_admin\s*\(/.test(PAGE), 'no broader (admin-only) role model — single-tenant staff view');
  // Same non-archived, whole-fleet read as the Dashboard — no per-client WHERE added.
  assert.match(PAGE, /is_archived\s*=\s*0/, 'must read the non-archived fleet');
  assert.ok(!/client_id\s*=\s*[?:]/.test(PAGE), 'must not add a per-client scoping filter');
});

/* ── 7. Reuse + nav link + no CSS/JS change. ─────────────────────────────────────────────────────── */

test('the page reuses existing routes/helpers and the nav links to it', () => {
  assert.match(PAGE, /layout_header\s*\(/, 'reuses the shared layout');
  assert.doesNotMatch(PAGE, /render_agent_operator_action\s*\(/, 'reviewing a queued issue must not offer a remote launch');
  assert.match(PAGE, /href="<\?= e\(\$it\['href'\]\) \?>">[\s\S]*?\$it\['review_label'\]/,
    'the primary row action must use the exact issue-specific link and label from the snapshot');
  assert.match(PAGE, /agent\.php\?id=/, 'links to the existing device route');
  // The nav gained a Work Queue link (added before the admin-gated Users block).
  // Phase 5.3: the nav emits links through mp_nav_link('<href>', …) — accept either form.
  assert.ok(
    /mp_nav_link\('work_queue\.php'/.test(RENDER) || /href="work_queue\.php"/.test(RENDER),
    'render.php nav must link to the work queue'
  );
  const usersAt = RENDER.indexOf('users.php');
  const wqAt = RENDER.indexOf('work_queue.php');
  assert.ok(wqAt >= 0 && wqAt < usersAt, 'the Work Queue link must sit before the admin Users block (mobile-nav guard proximity)');
});

/* ── 8. Scope, engine/schema freeze, MC freeze. ──────────────────────────────────────────────────── */

const EXPECTED = [
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md',
  'portal/lib/render.php',
  'portal/lib/work_queue.php',
  'portal/public/work_queue.php',
  'portal/tests/work_queue_test.php',
  'tests/repo/technician_work_queue.test.js',
];

const FROZEN = [
  'portal/public/client.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/auth.php',
  'portal/lib/scripts.php',
  'portal/lib/automation.php',
  'portal/cron/automation_run.php',
  'portal/cron/script_dispatch.php',
  'portal/public/assets/css/app.css',
  'portal/public/assets/js/app.js',
  'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  'docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md',
  '.github/workflows/ci.yml',
  '.github/workflows/deploy-production.yml',
];

test('no schema/migration/cron/engine/config change in this slice', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isOwnSlice(changed)) { t.skip('not the Phase 5.1 change set'); return; }
  const FORBIDDEN = [
    [/^portal\/db\//, 'migration / schema'],
    [/^portal\/cron\//, 'cron'],
    [/^portal\/config\//, 'config'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'Phase 5.1 must not touch:\n  ' + hits.join('\n  '));
});

test('Phase 5.1 touches exactly its seven declared paths', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isOwnSlice(changed)) { t.skip('not the Phase 5.1 change set'); return; }
  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'Phase 5.1 must touch only its seven declared files:\n  ' + outside.join('\n  '));
});

test('frozen Mission Control / client-route / engine / asset paths stay byte-identical to main', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isOwnSlice(changed)) { t.skip('not the Phase 5.1 change set'); return; }
  const violated = FROZEN.filter((f) => changed.includes(f));
  assert.deepEqual(violated, [], 'these frozen paths must not change:\n  ' + violated.join('\n  '));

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

/* ── 9. Documentation honesty. ───────────────────────────────────────────────────────────────────── */

test('the Phase 5.1 doc is honest: read-only, reuses data, no write-back / no Mission Control', () => {
  const text = readN('docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md');
  const lower = text.toLowerCase();
  assert.match(lower, /read-only/, 'must state the surface is read-only');
  assert.match(lower, /no.{0,20}(write-back|write back|mutation)|changes nothing/, 'must state no write-back');
  assert.match(lower, /no.{0,20}mission control|mission control.{0,20}(untouched|not)/, 'must state no Mission Control access');
  assert.match(lower, /no.{0,20}(new schema|migration)|reuses|existing data/, 'must state it reuses existing data / no new schema');
  assert.match(lower, /empty|unavailable/, 'must describe the honest empty/unavailable state');
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'no IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'no credential material');
});
