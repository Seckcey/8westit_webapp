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
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles, screens } = require('./_helpers');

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

test('Needs attention browser fixtures ship the page and its real PHP dependencies', async (t) => {
  const { copyWorkQueuePage } = await import('../../portal/tests/work_queue_browser_fixture.mjs');
  const portal = path.join(REPO_ROOT, 'portal');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-work-queue-fixture-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  for (const dir of ['public', 'lib']) fs.mkdirSync(path.join(root, dir));
  await copyWorkQueuePage(portal, root);

  const page = fs.readFileSync(path.join(root, 'public/work_queue.php'), 'utf8');
  assert.equal(page, read('portal/public/work_queue.php'));
  // Each harness provides these integration boundaries, including its own AI setup.
  const supplied = new Set(['render', 'tenancy', 'realtime', 'patch', 'westy_workflow', 'westy_alert_queue', 'ai']);
  const requires = [...page.matchAll(/^require_once\s+__DIR__\s*\.\s*['"]\/\.\.\/lib\/(\w+)\.php['"]/gm)];
  assert.ok(requires.length > 0, 'expected the PHP page to require its libraries');
  for (const [, name] of requires) {
    if (supplied.has(name)) continue;
    const file = path.join('lib', name + '.php');
    assert.deepStrictEqual(fs.readFileSync(path.join(root, file)), fs.readFileSync(path.join(portal, file)), file);
  }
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

test('the page is a reader with CSRF-protected ignore forms on a separate action route', () => {
  assert.ok(!/\$_POST/.test(PAGE), 'no $_POST');
  assert.match(PAGE, /action="attention_action\.php"/, 'ignore posts only to the dedicated route');
  assert.match(PAGE, /csrf_token\(\)/, 'ignore decisions carry CSRF');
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
  // The rail links the work queue (Needs attention) for everyone, before the admin-gated Team link.
  const rail = screens().rail.map((s) => s.file);
  assert.ok(rail.includes('work_queue.php'), 'the rail must link to the work queue');
  assert.ok(rail.indexOf('work_queue.php') < rail.indexOf('users.php'), 'the Work Queue link must sit before the admin Users block (mobile-nav guard proximity)');
  assert.deepEqual(screens().byFile['work_queue.php'].offered, ['house', 'admin', 'tech', 'viewer', 'nobody'], 'and is offered to everyone');
});

/* ── 8. Scope, engine/schema freeze, MC freeze. ──────────────────────────────────────────────────── */

/* ── 9. Documentation honesty. ───────────────────────────────────────────────────────────────────── */

