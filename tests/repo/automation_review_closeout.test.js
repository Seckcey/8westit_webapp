'use strict';

/**
 * PHASE 4A.6 — AUTOMATION REVIEW CLOSEOUT GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change).
 * It proves, without a database, a network, production, or Mission Control:
 *
 *   1. the hermetic Phase 4A.6 PHP test passes (evidence honesty + no-body-leak) and is hermetic;
 *   2. playbook_review_snapshot() and activity_history_snapshot() are pure (no DB/network/fs/logging);
 *   3. job evidence is honest: mp_job_evidence_class() returns 'successful' ONLY for status 'done';
 *   4. production_ready is hard-coded false in both snapshots;
 *   5. the closeout page is GET-only: no POST/form/save/toggle/delete/activation control, no JS network call;
 *   6. the page authenticates BEFORE it gathers any data, with the existing (non-broadened) boundary;
 *   7. the readiness snapshot flips ONLY the two review_available statuses and stays pure + never ready;
 *   8. the SHA-frozen engine functions (automation_recent_runs, automation_playbook_templates) are unchanged;
 *   9. the hub adds only the read-only nav link + the new status label (its POST action set is unchanged);
 *  10. the slice touches exactly its nine declared paths and nothing forbidden (no schema/cron/engine-lib);
 *  11. frozen Mission Control / client-route paths stay byte-identical; the doc is honest.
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

const LIB = readN('portal/lib/automation_closeout.php');
const AUTO = readN('portal/lib/automation.php');
const PAGE = readN('portal/public/automation_closeout.php');
const HUB = readN('portal/public/automation.php');

const PHP_TEST_REL = 'portal/tests/automation_closeout_test.php';
const SPRINT_MARKER = PHP_TEST_REL;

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
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 4A.6 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP closeout test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. The hermetic behavioural proof. ────────────────────────────────────────────────────────────── */

test('the Phase 4A.6 PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 4A\.6 CLOSEOUT TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot, 'the test must report its MP_TEMP_ROOT fixture path');
  assert.ok(outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p4a6-[0-9a-f]+$/i, `the fixture must use the mp-p4a6- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the Phase 4A.6 PHP test source is hermetic and asserts the honesty + no-leak proofs', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p4a6-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.ok(!/function\s+db\s*\(/.test(SRC), 'the test must not stub db()');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
  assert.match(SRC, /no playbook body \/ sentinel leaks/, 'must assert no playbook body leaks');
  assert.match(SRC, /successful counts ONLY status=done/, 'must assert success is only status=done');
});

/* ── 2/3/4. Pure, honest, never production-ready. ──────────────────────────────────────────────────── */

for (const fn of ['playbook_review_snapshot', 'activity_history_snapshot']) {
  test(`${fn}() is pure — no DB, network, filesystem, or logging`, () => {
    const body = phpFunction(LIB, fn);
    for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->exec\(/, /\bcfg\s*\(/,
      /curl_/, /file_get_contents/, /file_put_contents/, /fopen\(/, /error_log\(/, /\bmail\(/]) {
      assert.doesNotMatch(body, forbidden, `${fn} must be pure — no ${forbidden}`);
    }
    assert.match(body, /'production_ready'\s*=>\s*false\b/, `${fn} production_ready must be hard-coded false`);
    assert.ok(!/'production_ready'\s*=>\s*true\b/.test(body), `${fn} production_ready must never be true`);
    assert.ok(!/'production_ready'\s*=>\s*\$/.test(body), `${fn} production_ready must not be variable-derived`);
    assert.ok(!/'body'\s*=>/.test(body), `${fn} must not emit a body field`);
  });
}

test('mp_job_evidence_class() reports success ONLY for status "done" (no invented success)', () => {
  const fn = phpFunction(LIB, 'mp_job_evidence_class');
  // 'successful' must appear on exactly the 'done' case, and NULL/absent cases must be missing/no_job.
  assert.match(fn, /case 'done':\s*return \['successful'/, "only 'done' yields 'successful'");
  assert.ok(!/case '(queued|running|error|expired)':\s*return \['successful'/.test(fn), 'no other status yields successful');
  assert.match(fn, /\$id <= 0\)\s*return \['no_job'/, 'a NULL/absent job id is no_job');
  assert.match(fn, /\$jobStatus === null[^\n]*return \['missing'/, 'a NULL status with a job id is missing');
  assert.match(fn, /default:\s*return \['unknown'/, 'an unrecognized status is unknown, never guessed');
  // The catalogue-reuse dependency is required (no second signal engine).
  assert.match(LIB, /require_once __DIR__ \. '\/script_audit\.php'/, 'must reuse the 4A.5 signal catalogue');
});

/* ── 5/6. The page is READ-ONLY / GET-only and authenticates first. ────────────────────────────────── */

test('the closeout page is GET-only with no mutation/execution surface', () => {
  assert.ok(!/\$_POST/.test(PAGE), 'no $_POST');
  assert.ok(!/<form/i.test(PAGE), 'no form');
  assert.ok(!/method\s*=\s*["']post["']/i.test(PAGE), 'submits nothing');
  assert.ok(!/name\s*=\s*["']action["']/i.test(PAGE), 'no POST action field');
  assert.ok(!/csrf/i.test(PAGE), 'no CSRF needed on a read-only page');
  for (const verb of [/set_enabled\s*\(/, /_save\s*\(/, /_delete\s*\(/, /_toggle/, /\baudit\s*\(/,
    /script_run_on_agent\s*\(/, /playbook_add/]) {
    assert.doesNotMatch(PAGE, verb, `no mutating/execution path (${verb})`);
  }
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /\bwebsocket/i, /<script/i]) {
    assert.doesNotMatch(PAGE, net, `no JS network request (${net})`);
  }
  assert.match(PAGE, /mp_closeout_method_allowed\s*\(\s*\$_SERVER\['REQUEST_METHOD'\]/, 'must gate on the method');
  assert.match(PAGE, /http_response_code\s*\(\s*405\s*\)/, 'a rejected method returns 405');
  assert.match(PAGE, /header\s*\(\s*['"]Allow:\s*GET['"]\s*\)/, 'a rejected method emits Allow: GET');
  const guardAt = PAGE.search(/if\s*\(\s*!\s*mp_closeout_method_allowed\s*\(/);
  const exitAt = PAGE.indexOf('exit;', guardAt);
  assert.ok(guardAt >= 0 && exitAt > guardAt, 'the method guard must be a rejection branch that exits');
  const rejectBlock = PAGE.slice(guardAt, exitAt);
  for (const gather of [/playbook_review_snapshot\s*\(/, /activity_history_snapshot\s*\(/, /automation_recent_runs\s*\(/, /\bdb\s*\(/]) {
    assert.doesNotMatch(rejectBlock, gather, `the reject path must gather no data (${gather})`);
  }
});

test('mp_closeout_method_allowed() is pure and strictly GET-only', () => {
  const fn = phpFunction(LIB, 'mp_closeout_method_allowed');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /\bcfg\s*\(/, /file_get_contents/, /fopen\(/, /error_log/]) {
    assert.doesNotMatch(fn, forbidden, `pure — no ${forbidden}`);
  }
  assert.match(fn, /===\s*''\s*\|\|\s*\$m\s*===\s*'GET'/, 'only empty or GET is allowed');
});

test('the page authenticates BEFORE it rejects a method and BEFORE it gathers any data', () => {
  const code = stripPhpComments(PAGE);
  const loginAt = code.search(/require_login\s*\(/);
  const httpsAt = code.search(/enforce_https\s*\(/);
  const methodAt = code.search(/mp_closeout_method_allowed\s*\(/);
  assert.ok(loginAt >= 0 && httpsAt >= 0, 'must enforce https + login');
  assert.ok(httpsAt < loginAt, 'HTTPS before login');
  assert.ok(methodAt > loginAt, 'method rejection after login');
  for (const gather of ['playbook_review_snapshot', 'activity_history_snapshot', 'automation_recent_runs', 'automation_playbook_templates']) {
    const at = code.search(new RegExp(`${gather}\\s*\\(`));
    if (at >= 0) { assert.ok(at > loginAt && at > methodAt, `${gather}() must come after auth + method gate`); }
  }
  assert.ok(!/require_admin\s*\(/.test(PAGE), 'no new/broader role model');
});

/* ── 7/8. Readiness flip + engine freeze in automation.php. ─────────────────────────────────────────── */

test('the readiness snapshot reports all three audit surfaces as review_available, stays pure + not ready', () => {
  const snap = phpFunction(AUTO, 'phase4_readiness_snapshot');
  // production_ready stays literal false; snapshot stays DB-free.
  assert.match(snap, /'production_ready'\s*=>\s*false\b/, 'production_ready must stay false');
  assert.ok(!/'production_ready'\s*=>\s*true\b/.test(snap), 'production_ready must never be true');
  // The readiness snapshot legitimately reads config via cfg() for its live default; it must stay DB-free and
  // offline (no db()/query/network/filesystem) — matching the Phase 4A.1 purity contract, which allows cfg().
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->exec\(/, /curl_/, /file_get_contents/, /fopen\(/, /fsockopen/]) {
    assert.doesNotMatch(snap, forbidden, `the snapshot must stay DB-free/offline — no ${forbidden}`);
  }
  // All three non-gated audit surfaces now expose read-only review surfaces (4A.5 script library; 4A.6
  // playbooks + activity), so none remains audit_pending.
  assert.match(snap, /'key'\s*=>\s*'script_library'[\s\S]*?'status'\s*=>\s*'review_available'/, 'script_library => review_available (its 4A.5 review surface exists)');
  assert.match(snap, /'key'\s*=>\s*'self_healing_playbooks'[\s\S]*?'status'\s*=>\s*'review_available'/, 'self_healing_playbooks => review_available');
  assert.match(snap, /'key'\s*=>\s*'activity_history'[\s\S]*?'status'\s*=>\s*'review_available'/, 'activity_history => review_available');
  assert.ok(!/'status'\s*=>\s*'audit_pending'/.test(snap), 'no audit surface may remain audit_pending — all three are review_available');
});

test('empty activity history is honestly ambiguous (never "nothing dispatched"); counts are window-only', () => {
  const fn = phpFunction(LIB, 'activity_history_snapshot');
  // The engine reader returns [] for BOTH no-rows and query-failure, so empty must not assert nothing dispatched.
  assert.match(fn, /unavailable/i, 'the empty summary must flag that recent history may be unavailable');
  assert.ok(!/nothing has dispatched|reported honestly as zero/i.test(fn), 'the empty summary must not claim nothing dispatched');
  // The page labels the count as a recent-window figure, not an all-time total.
  assert.match(PAGE, /Dispatch records shown/, 'the page must label the count as records shown (window)');
  assert.ok(!/Dispatched \(total\)/.test(PAGE), 'the page must not label the count as an all-time total');
  assert.match(PAGE, /recent-history window|not all-time/i, 'the page must state counts are the recent window, not all-time');
  // The page empty state must carry the same honest ambiguity.
  assert.match(PAGE, /unavailable/i, 'the page empty state must flag possible unavailability');
});

test('the SHA-frozen engine functions in automation.php are byte-identical to main', (t) => {
  // Marker-gated 2026-08-09 (Phase 7 Slice B — authorized narrow correction, the SAME correction
  // Phase 4A.4 applied to the 4A.2 engine-file freeze): this test was written WITHOUT the
  // sprint-marker gate its sibling scope tests in this file use, so it silently became a
  // PERMANENT repository-wide freeze of six functions against live main — and false-failed the
  // first later sprint that legitimately touches them (Slice B's mechanical tenancy-seam routing,
  // reviewed and re-pinned in phase4a2_containment.test.js ENGINE_FROZEN, which remains the
  // durable engine-freeze authority). It still fully enforces "4A.6 edits only
  // phase4_readiness_snapshot" WITHIN a 4A.6 diff, and self-skips on other sprints.
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.6 change set'); return; }
  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (!base) { t.skip('git/origin unavailable — cannot diff against main'); return; }
  let mainAuto;
  try { mainAuto = execFileSync('git', ['show', `${base}:portal/lib/automation.php`], { cwd: REPO_ROOT, encoding: 'utf8' }).replace(/\r\n/g, '\n'); }
  catch { t.skip('cannot read automation.php from main'); return; }
  for (const name of ['automation_recent_runs', 'automation_playbook_templates', 'automation_matches',
    'automations_list', 'automation_enabled', 'phase4_gate_is_on']) {
    assert.equal(sha256(phpFunction(AUTO, name)), sha256(phpFunction(mainAuto, name)),
      `${name}() must be byte-identical to main (Phase 4A.6 edits only phase4_readiness_snapshot)`);
  }
});

/* ── 9. The hub adds only the read-only link + the new status label. ───────────────────────────────── */

test('the Automatic Fixes page adds the read-only closeout link + status label, no new POST action', () => {
  assert.match(HUB, /href="automation_closeout\.php"/, 'a link to the closeout page must exist');
  const around = HUB.slice(Math.max(0, HUB.indexOf('automation_closeout.php') - 60), HUB.indexOf('automation_closeout.php') + 60);
  assert.match(around, /<a\b[^>]*href="automation_closeout\.php"/, 'the link must be a plain <a> navigation');
  assert.match(HUB, /'review_available'\s*=>\s*\[/, 'the readiness meta must render the new review_available status');
  const actions = [...HUB.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(actions)].sort(), ['automation_delete', 'automation_save', 'automation_toggle',
    'playbook_add', 'schedule_delete', 'schedule_save', 'schedule_toggle', 'script_delete', 'script_save'],
    'the hub must not gain or lose a POST action');
});

/* ── 10/11. Slice scope, engine freeze, MC freeze, doc honesty. ────────────────────────────────────── */

const EXPECTED = [
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md',
  'portal/lib/automation.php',
  'portal/lib/automation_closeout.php',
  'portal/public/automation.php',
  'portal/public/automation_closeout.php',
  'portal/tests/automation_closeout_test.php',
  'portal/tests/phase4_readiness_test.php',
  'tests/repo/automation_review_closeout.test.js',
];

const FROZEN = [
  'portal/lib/script_audit.php',          // 4A.5 catalogue — reused, never modified
  'portal/public/script_audit.php',
  'portal/lib/automation_review.php',
  'portal/public/automation_review.php',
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

test('no execution-engine (dispatch/matching/schema/cron) file changes in this slice', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.6 change set'); return; }
  for (const engineFile of ['portal/lib/scripts.php', 'portal/cron/automation_run.php',
    'portal/cron/script_dispatch.php', 'portal/lib/automation_approval.php']) {
    assert.ok(!changed.includes(engineFile), `${engineFile} is execution-engine logic — it must not change in Phase 4A.6`);
  }
});

test('Phase 4A.6 touches exactly the nine declared paths, and nothing forbidden', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.6 change set'); return; }

  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'Phase 4A.6 must touch only its nine declared files:\n  ' + outside.join('\n  '));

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
  assert.deepEqual(hits, [], 'Phase 4A.6 must not touch:\n  ' + hits.join('\n  '));
});

test('every frozen Mission Control / client-route / reused-4A.5 path stays byte-identical', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.6 change set'); return; }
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

test('the Phase 4A.6 doc is honest: read-only, activates nothing, production_ready false, phase incomplete', () => {
  const text = readN('docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md');
  const lower = text.toLowerCase();
  assert.match(lower, /read-only/, 'must state the surface is read-only');
  assert.match(lower, /activat/, 'must address activation');
  assert.match(lower, /production_ready.{0,40}false|always false/, 'must state production_ready stays false');
  assert.match(lower, /no migration|no schema/, 'must state no migration/schema change');
  assert.match(lower, /never.{0,40}success|not.{0,20}invent.{0,20}success|no invented success/, 'must state success is never invented');
  assert.match(lower, /phase 4a remains incomplete|remains incomplete/, 'must state Phase 4A remains incomplete');
  assert.match(lower, /activates nothing|no activation|nothing.{0,20}activated/, 'must state it activates nothing');
  assert.match(lower, /unavailable/, 'must state an empty activity result can mean unavailable history (ambiguous)');
  assert.match(lower, /window|not all-time|recent-history/, 'must state activity counts are the recent window, not all-time');
  assert.match(lower, /all three/, 'must state all three audit surfaces are review_available');
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'no IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'no credential material');
});
