'use strict';

/**
 * PHASE 4A.3 — AUTOMATION SAFETY INVENTORY GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change).
 * It proves, without a database, a network, production, or Mission Control:
 *
 *   1. the hermetic Phase 4A.3 PHP test passes and never touches the checkout's real config.php;
 *   2. automation_review_snapshot() is pure (no DB/network/filesystem) and never reads a body/payload/secret;
 *   3. production_ready is hard-coded false in the helper;
 *   4. the review page is GET-only: no POST/form/save/toggle/delete/activation control and no JS network call;
 *   5. the page authenticates BEFORE it gathers any data, using the existing boundary;
 *   6. the Automatic Fixes page adds only the read-only navigation link;
 *   7. no execution-engine file changes;
 *   8. the ORIGINAL implementation PR touched exactly its eleven expected paths (the 4A.3 slice plus the
 *      release-readiness documentation correction) — no migration/cron/agent/realtime/deploy/workflow file;
 *   9. every frozen Mission Control dependency path stays OUT of the diff (byte-identical to main);
 *  10. the release-closeout is truthful: 28b7b8c is the current accepted + next expected production SHA,
 *      f89a31e is preserved only as historical prior-production evidence (never current/next), CLAUDE.md
 *      calls the repo private, the Phase 1A doc is superseded, and the Phase 4A.3 docs record the slice as
 *      merged, deployed, and founder-supplied visually accepted — read-only, production_ready=false, with no
 *      activation and Phase 4A still incomplete;
 *  11. the four-file release-closeout change set is exactly its authorized documentation/guard files and
 *      touches no runtime, workflow, deployment-tooling, Mission Control contract, or client-route file.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles, CURRENT_PRODUCTION_SHA } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }
function sha256(s) { return crypto.createHash('sha256').update(s).digest('hex'); }

const LIB = readN('portal/lib/automation_review.php');
const PAGE = readN('portal/public/automation_review.php');
const HUB = readN('portal/public/automation.php');

const PHP_TEST_REL = 'portal/tests/phase4a3_automation_review_test.php';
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
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 4A.3 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP review test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}

function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. The hermetic behavioural proof. ───────────────────────────────────────────────────────────── */

test('the Phase 4A.3 PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);

  const r = runPhp(t);
  if (r.skipped) return;

  assert.match(r.stdout, /PHASE 4A\.3 REVIEW TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot, 'the test must report its MP_TEMP_ROOT fixture path');
  assert.ok(outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p4a3-[0-9a-f]+$/i, `the fixture must use the mp-p4a3- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
  // NOTE: the checkout config.php is deliberately NOT observed here. That the PHP test never touches the
  // checkout config is proven RACE-FREE by the source-hermeticity test below (it writes only under
  // sys_get_temp_dir and never constructs the checkout config path). Observing the shared checkout config.php
  // at runtime would race with a sibling guard file that transiently writes a sentinel in a parallel process.
});

test('the Phase 4A.3 PHP test source is hermetic and stubs no database', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p4a3-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.match(SRC, /127\.0\.0\.1/, 'the fixture DB must point at an unreachable local endpoint');
  assert.ok(!/function\s+db\s*\(/.test(SRC), 'the test must not stub db() — purity is proven against the real path');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
});

/* ── 2/3. The snapshot helper is pure, safe, and never production_ready. ───────────────────────────── */

test('automation_review_snapshot() is pure — no DB, network, filesystem, or logging', () => {
  const fn = phpFunction(LIB, 'automation_review_snapshot');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->exec\(/, /\bcfg\s*\(/,
    /curl_/, /file_get_contents/, /file_put_contents/, /fopen\(/, /error_log\(/, /\bmail\(/]) {
    assert.doesNotMatch(fn, forbidden, `the snapshot must be pure — no ${forbidden}`);
  }
  // It must never read a sensitive field off an input row (whitelist-only construction).
  for (const leak of [/\['body'\]/, /\['payload'\]/, /\['secret'\]/, /\['api_key'\]/, /\['token'\]/,
    /\['stdout'\]/, /\['stderr'\]/, /\['pass'\]/, /\['ip'\]/]) {
    assert.doesNotMatch(fn, leak, `the snapshot must never read ${leak}`);
  }
  // production_ready is hard-coded false in the helper — a literal, not derived from any input.
  assert.match(fn, /'production_ready'\s*=>\s*false\b/, 'production_ready must be a hard-coded false');
  assert.ok(!/'production_ready'\s*=>\s*true\b/.test(fn), 'production_ready must never be set true');
  assert.ok(!/'production_ready'\s*=>\s*\$/.test(fn), 'production_ready must not be derived from a variable');
});

test('the helper reuses the existing pure gate policy (no second gate implementation)', () => {
  const fn = phpFunction(LIB, 'automation_review_snapshot');
  assert.match(fn, /phase4_gate_is_on\s*\(/, 'must read the event/ai gate via the existing helper');
  assert.match(fn, /scheduled_scripts_enabled\s*\(/, 'must read the scheduled gate via the existing helper');
  // It must not re-implement schedule/event matching, and must require the shared library (not re-declare it).
  assert.match(LIB, /require_once __DIR__ \. '\/automation\.php'/, 'must load the shared automation library');
  for (const engine of ['schedule_is_due', 'automation_matches', 'schedule_scope_agents']) {
    assert.ok(!new RegExp(`function\\s+${engine}\\s*\\(`).test(LIB), `must not re-implement ${engine}()`);
  }
});

/* ── 4. The page is READ-ONLY / GET-only. ─────────────────────────────────────────────────────────── */

test('the review page is GET-only: rejects non-GET with 405, and has no mutation surface', () => {
  assert.ok(!/\$_POST/.test(PAGE), 'the page must not read $_POST');
  assert.ok(!/<form/i.test(PAGE), 'the page must contain no form');
  assert.ok(!/method\s*=\s*["']post["']/i.test(PAGE), 'the page must submit nothing');
  assert.ok(!/name\s*=\s*["']action["']/i.test(PAGE), 'the page must carry no POST action field');
  assert.ok(!/csrf/i.test(PAGE), 'a read-only GET page needs no CSRF token');
  for (const verb of [/set_enabled\s*\(/, /_save\s*\(/, /_delete\s*\(/, /_toggle/, /\baudit\s*\(/]) {
    assert.doesNotMatch(PAGE, verb, `the page must not call a mutating path (${verb})`);
  }
  // No client-side network call.
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /\bwebsocket/i, /<script/i]) {
    assert.doesNotMatch(PAGE, net, `the page must issue no JS network request (${net})`);
  }
  // M1: it MUST reject every non-GET method (via the PURE policy) with a 405 and Allow: GET.
  assert.match(PAGE, /mp_review_method_allowed\s*\(\s*\$_SERVER\['REQUEST_METHOD'\]/, 'must gate on the request method');
  assert.match(PAGE, /http_response_code\s*\(\s*405\s*\)/, 'a rejected method must return 405');
  assert.match(PAGE, /header\s*\(\s*['"]Allow:\s*GET['"]\s*\)/, 'a rejected method must emit Allow: GET');
  // The rejection branch must exit WITHOUT gathering any data or touching the database.
  const guardAt = PAGE.search(/if\s*\(\s*!\s*mp_review_method_allowed\s*\(/);
  assert.ok(guardAt >= 0, 'the method guard must be a rejection branch');
  const exitAt = PAGE.indexOf('exit;', guardAt);
  assert.ok(exitAt > guardAt, 'the method guard must exit on rejection');
  const rejectBlock = PAGE.slice(guardAt, exitAt);
  for (const gather of [/scripts_list\s*\(/, /schedules_list\s*\(/, /automations_list\s*\(/,
    /automation_recent_runs\s*\(/, /automation_review_snapshot\s*\(/, /\bdb\s*\(/, /->query\(/, /->prepare\(/]) {
    assert.doesNotMatch(rejectBlock, gather, `the non-GET reject path must gather no data (${gather})`);
  }
});

test('mp_review_method_allowed() is pure and strictly GET-only', () => {
  const fn = phpFunction(LIB, 'mp_review_method_allowed');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /\bcfg\s*\(/, /file_get_contents/, /fopen\(/, /error_log/]) {
    assert.doesNotMatch(fn, forbidden, `the method policy must be pure — no ${forbidden}`);
  }
  // Allowed only when empty (missing REQUEST_METHOD acts as GET) or exactly GET.
  assert.match(fn, /===\s*''\s*\|\|\s*\$m\s*===\s*'GET'/, 'only an empty method or GET is allowed');
});

test('the page authenticates BEFORE it rejects a method and BEFORE it gathers any data', () => {
  // Strip comments first: the header docblock NAMES the helper, which is not a call site.
  const code = stripPhpComments(PAGE);
  const loginAt = code.search(/require_login\s*\(/);
  const httpsAt = code.search(/enforce_https\s*\(/);
  const methodAt = code.search(/mp_review_method_allowed\s*\(/);
  assert.ok(loginAt >= 0, 'the page must require login');
  assert.ok(httpsAt >= 0, 'the page must enforce HTTPS');
  // M1 ordering: enforce_https -> require_login -> reject non-GET -> gather.
  assert.ok(httpsAt < loginAt, 'HTTPS must be enforced before login');
  assert.ok(methodAt > loginAt, 'the method rejection must come AFTER require_login()');
  for (const gather of ['automation_review_snapshot', 'scripts_list', 'schedules_list', 'automations_list', 'automation_recent_runs']) {
    const at = code.search(new RegExp(`${gather}\\s*\\(`));
    if (at >= 0) {
      assert.ok(at > loginAt, `the page must call require_login() before ${gather}()`);
      assert.ok(at > methodAt, `the page must reject a non-GET method before ${gather}()`);
    }
  }
  // It must not invent a broader access model than the hub page.
  assert.ok(!/require_admin\s*\(/.test(PAGE), 'no new/broader role model');
  // The recent history is bounded by the shared limit constant, not an ad-hoc larger number.
  assert.match(PAGE, /automation_recent_runs\s*\(\s*MP_AUTOMATION_REVIEW_RECENT_LIMIT\s*\)/, 'recent history must be bounded by the shared limit');
});

test('M2: strict recurrence validation is a pure helper the snapshot uses', () => {
  const fn = phpFunction(LIB, 'mp_review_schedule_valid');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /\bcfg\s*\(/, /file_get_contents/, /fopen\(/, /error_log/]) {
    assert.doesNotMatch(fn, forbidden, `mp_review_schedule_valid must be pure — no ${forbidden}`);
  }
  assert.match(fn, /'interval'/, 'must handle interval');
  assert.match(fn, /'daily'/, 'must handle daily');
  assert.match(fn, /'weekly'/, 'must handle weekly');
  assert.match(fn, /mp_review_time_valid\s*\(/, 'daily/weekly must validate at_time');
  assert.match(fn, /mp_review_int_in_range\s*\([^)]*0\s*,\s*6\s*\)/, 'weekly must validate dow within 0-6');
  // The snapshot uses the strict validator (not the old recurrence-name-only inline check).
  const snap = phpFunction(LIB, 'automation_review_snapshot');
  assert.match(snap, /mp_review_schedule_valid\s*\(/, 'the snapshot must use the strict validator');
  assert.ok(!/in_array\s*\(\s*\$rec\s*,\s*\[\s*'interval'\s*,\s*'daily'\s*,\s*'weekly'\s*\]/.test(snap),
    'the snapshot must not keep the old recurrence-name-only validity check');
  // The strict time validator enforces two-digit HH:MM[:SS] with real bounds.
  const tv = phpFunction(LIB, 'mp_review_time_valid');
  assert.match(tv, /\[0-9\]\{2\}/, 'must require two-digit time fields');
  assert.match(tv, /23/, 'must bound the hour at 23');
  assert.match(tv, /59/, 'must bound minutes/seconds at 59');
});

test('M3: unknown severity is reported truthfully, never normalized to any (helper + page)', () => {
  const snap = phpFunction(LIB, 'automation_review_snapshot');
  // The old normalize-unknown-to-any pattern must be gone.
  assert.ok(!/\?\s*\$sev\s*:\s*'any'/.test(snap), 'must not normalize an unknown severity to any');
  assert.match(snap, /'severity_valid'\s*=>/, 'must expose severity_valid');
  assert.match(snap, /'unrecognized'/, 'an unknown severity must become "unrecognized"');
  assert.match(snap, /Unrecognized severity condition; requires explicit review\./, 'must add the explicit-review finding');
  // severity_any must key on the RAW value being exactly 'any' (so unknown != any), and 'any' still flags broad.
  assert.match(snap, /\$sevAny\s*=\s*\$sevRaw\s*===\s*'any'/, 'severity_any must be raw === any');
  assert.match(snap, /Any severity — matches every severity; requires explicit review\./, 'any must still be flagged broad');
  // The page shows the normalized severity, never the raw match_severity value.
  assert.match(PAGE, /\$au\['severity'\]/, 'the page must display the normalized severity');
  assert.ok(!/match_severity/.test(PAGE), 'the page must not display the raw match_severity');
});

/* ── 6. The hub page adds only the read-only navigation link. ─────────────────────────────────────── */

test('the Automatic Fixes page adds exactly the read-only review link, nothing else', () => {
  assert.match(HUB, /href="automation_review\.php"/, 'a link to the review page must exist');
  // The link is a plain anchor (navigation), never a form/POST.
  const linkIdx = HUB.indexOf('automation_review.php');
  const around = HUB.slice(Math.max(0, linkIdx - 60), linkIdx + 60);
  assert.match(around, /<a\b[^>]*href="automation_review\.php"/, 'the review link must be a plain <a> navigation');
  // The change introduced no new POST action on the hub (the known action set is unchanged).
  const actions = [...HUB.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]).sort();
  assert.deepEqual([...new Set(actions)].sort(), ['automation_delete', 'automation_save', 'automation_toggle',
    'playbook_add', 'schedule_delete', 'schedule_save', 'schedule_toggle', 'script_delete', 'script_save'],
    'the hub must not gain or lose a POST action');
});

/* ── 7/8/9. Scope, engine freeze, and the Mission Control freeze. ─────────────────────────────────── */

const EXPECTED = [
  // Original Phase 4A.3 automation-safety-inventory slice.
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md',
  'docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md',
  'portal/lib/automation_review.php',
  'portal/public/automation.php',
  'portal/public/automation_review.php',
  'portal/tests/phase4a3_automation_review_test.php',
  'tests/repo/phase4a3_automation_review.test.js',
  // Release-readiness documentation correction added to the same draft PR (docs only, no runtime).
  'CLAUDE.md',
  'docs/PHASE_1A_VERIFIED_CURRENT_STATE.md',
  'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md',
];

// The frozen Mission Control dependency + accepted client-route paths. None may enter this sprint's diff.
const FROZEN = [
  'portal/public/client.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/auth.php',
  'portal/lib/patch.php',
  'portal/lib/render.php',
  'portal/public/index.php',
  'portal/public/login.php',
  'portal/tests/client_dashboard_test.php',
  'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  'docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md',
  '.github/workflows/ci.yml',
];

test('Phase 4A.3 touches exactly the eleven expected paths, and nothing forbidden', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.3 change set'); return; }

  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'Phase 4A.3 must touch only its eleven declared files:\n  ' + outside.join('\n  '));

  const FORBIDDEN = [
    [/^portal\/db\//, 'migration / schema'],
    [/^portal\/cron\//, 'cron'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
    [/^portal\/config\/config\.sample\.php$/, 'sample config'],
    [/^\.gitattributes$/, 'line-ending config'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'Phase 4A.3 must not touch:\n  ' + hits.join('\n  '));
});

test('no execution-engine library changes in this sprint', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.3 change set'); return; }
  for (const engineFile of ['portal/lib/scripts.php', 'portal/lib/automation.php', 'portal/cron/automation_run.php', 'portal/cron/script_dispatch.php']) {
    assert.ok(!changed.includes(engineFile), `${engineFile} holds execution-engine logic — it must not change in Phase 4A.3`);
  }
});

test('every frozen Mission Control / client-route path stays byte-identical (absent from the diff)', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.3 change set'); return; }
  const violated = FROZEN.filter((f) => changed.includes(f));
  assert.deepEqual(violated, [], 'these accepted Mission Control dependency paths must not change:\n  ' + violated.join('\n  '));

  // Cross-check content against origin/main where git is available (belt and suspenders). Compare on
  // line-ending-normalized text so a CRLF working-tree checkout on Windows is not a false positive — the
  // authoritative unchanged-ness is the diff-absence check above; git itself ignores that checkout artifact.
  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    for (const f of FROZEN) {
      let mainBlob;
      try { mainBlob = execFileSync('git', ['show', `${base}:${f}`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
      catch { continue; }
      const nowN = readN(f);
      const mainN = mainBlob.replace(/\r\n/g, '\n');
      assert.equal(sha256(nowN), sha256(mainN), `${f} must be byte-identical to origin/main`);
    }
  }
});

/* ── Release-closeout scope guard (the four-file documentation/guard closeout). ───────────────────────
 *
 * The production-release + visual-acceptance closeout is a SEPARATE branch/PR from the implementation PR. It
 * changes exactly four documentation/guard files and — unlike the implementation PR — does NOT touch the
 * portal PHP behavioural test (SPRINT_MARKER) or any runtime file. The eleven-file implementation guard above
 * self-skips on this change set (SPRINT_MARKER is absent), so it cannot falsely fail here.
 */
const CLOSEOUT_EXPECTED = [
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md',
  'docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md',
  'tests/repo/phase4a3_automation_review.test.js',
];

// Runtime + integration paths that must remain byte-identical to main across the closeout (the 4A.3
// implementation files, the frozen client-route/Mission Control set, and both production workflows).
const CLOSEOUT_FROZEN = FROZEN.concat([
  'portal/lib/automation_review.php',
  'portal/public/automation.php',
  'portal/public/automation_review.php',
  'portal/tests/phase4a3_automation_review_test.php',
  '.github/workflows/deploy-production.yml',
]);

/** True when the change set is the release-closeout (all four docs/guard files, and NOT the impl PHP test). */
function isCloseoutChangeSet(changed) {
  return !changed.includes(SPRINT_MARKER) && CLOSEOUT_EXPECTED.every((f) => changed.includes(f));
}

test('the release-closeout change set is exactly the four authorized documentation/guard files', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isCloseoutChangeSet(changed)) { t.skip('not the Phase 4A.3 release-closeout change set'); return; }

  const outside = changed.filter((f) => !CLOSEOUT_EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'the closeout must touch only its four documentation/guard files:\n  ' + outside.join('\n  '));

  const FORBIDDEN_CLOSEOUT = [
    [/^portal\/(lib|public|cron|db|config)\//, 'portal runtime / config / migration'],
    [/^portal\/tests\//, 'portal integration test'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'workflow'],
    [/^docs\/contracts\//, 'Mission Control / client-route contract'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN_CLOSEOUT) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'the closeout must not touch runtime/workflow/deploy/contract files:\n  ' + hits.join('\n  '));
});

test('the release-closeout keeps every runtime and integration file byte-identical to main', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isCloseoutChangeSet(changed)) { t.skip('not the Phase 4A.3 release-closeout change set'); return; }
  const violated = CLOSEOUT_FROZEN.filter((f) => changed.includes(f));
  assert.deepEqual(violated, [], 'these runtime/integration paths must not change in the closeout:\n  ' + violated.join('\n  '));

  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    for (const f of CLOSEOUT_FROZEN) {
      let mainBlob;
      try { mainBlob = execFileSync('git', ['show', `${base}:${f}`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
      catch { continue; }
      assert.equal(sha256(readN(f)), sha256(mainBlob.replace(/\r\n/g, '\n')), `${f} must be byte-identical to origin/main`);
    }
  }
});

/* ── Documentation honesty. ───────────────────────────────────────────────────────────────────────── */

test('the Phase 4A.3 doc is honest: released, deployed, visually accepted, read-only, no activation, phase incomplete', () => {
  const text = readN('docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md');
  const lower = text.toLowerCase();
  assert.match(lower, /read-only/, 'must state the surface is read-only');
  assert.match(lower, /activat/, 'must address activation');
  assert.match(lower, /production_ready.{0,40}false|always false/, 'must state production_ready is always false');
  assert.match(lower, /no migration/, 'must state no migration/schema change');
  assert.match(lower, /byte-identical|frozen/, 'must state the client route is frozen/byte-identical');
  assert.match(lower, /deployed to production|deployed at|deployed through|released and.{0,40}accepted/, 'must state it is released/deployed');
  assert.match(lower, /visually accepted|visual acceptance|all green/, 'must record the authenticated visual acceptance');
  assert.match(lower, /founder-supplied|founder supplied/, 'the visual acceptance must be founder-supplied');
  assert.match(lower, /phase 4a remains incomplete|remains incomplete/, 'must state Phase 4A remains incomplete');
  assert.match(text, /28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3/, 'must record the production release SHA');
  assert.match(text, /f89a31e944fc1a3a58f3990fbef3f2d3da68875b/, 'must preserve the prior-production SHA as historical evidence');
  // Stale pre-release "undeployed/unmerged" language must be gone.
  assert.ok(!/must remain unmerged|unmerged and undeployed/i.test(text), 'stale "unmerged/undeployed" language must be gone');
  // No sensitive material in the doc.
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'the doc must not contain an IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'the doc must not contain credential material');
});

test('the Phase 4A.2 doc records the deployment/acceptance closeout', () => {
  const lower = readN('docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md').toLowerCase();
  assert.match(lower, /f89a31e944fc1a3a58f3990fbef3f2d3da68875b/, 'must record the combined release merge SHA');
  assert.match(lower, /deploy/, 'must record the production deployment');
  assert.match(lower, /scheduled.{0,30}off|master switch.{0,30}off/, 'must record the scheduled gate displayed Off');
  assert.match(lower, /no activation|nothing.{0,20}activated/, 'must state no activation occurred');
});

/* ── Production-release + visual-acceptance closeout (Phase 4A.3). ─────────────────────────────────────
 *
 * These guards make the release-closeout truth deterministic. Current accepted production and the next
 * protected-deployment expected_current_sha come from the SHARED constant CURRENT_PRODUCTION_SHA in
 * _helpers.js — never a local copy. This file originally hard-coded 28b7b8c here; production then advanced
 * twice and this guard began demanding the docs state a SHA that was no longer live. One source now.
 *
 * The Phase 4A.3 release SHA (28b7b8c), the prior production f89a31e, the first bootstrap 596a290, and the
 * evidence-only snapshot 5432d57 are preserved ONLY as historical evidence and must NOT be presented as the
 * current/next expected production state. Phase 4A.3 is merged, deployed, and founder-supplied visually
 * accepted; it activated nothing and Phase 4A stays incomplete.
 */

const PRODUCTION_SHA = CURRENT_PRODUCTION_SHA;                      // current accepted production (shared source)
const RELEASE_4A3_SHA = '28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3';  // HISTORICAL: the Phase 4A.3 release itself
const PRIOR_PROD_SHA = 'f89a31e944fc1a3a58f3990fbef3f2d3da68875b';  // historical prior production (Sprint 2.2 + 4A.2)
const BOOTSTRAP_SHA = '596a2906447de0b465c7e665d7930adce124a591';   // historical first controlled bootstrap
const SNAPSHOT_SHA = '5432d572232aef300be20e2a9beeb84886e4b08e';    // evidence-only snapshot commit (never merge)
const RELEASE_RUNS = ['29446616605', '29447507663', '29447870277']; // merge push CI, production audit, deployment
const RELEASE_DOCS = ['docs/MILEPOST_PRODUCT_ROADMAP.md', 'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md'];

test('the roadmap and Phase 1E doc name the CURRENT accepted AND next expected production SHA', () => {
  for (const rel of RELEASE_DOCS) {
    const text = readN(rel);
    assert.ok(text.includes(PRODUCTION_SHA), `${rel} must record the current accepted production SHA ${PRODUCTION_SHA}`);
    assert.match(text, new RegExp('expected_current_sha=' + PRODUCTION_SHA),
      `${rel} must set the next expected_current_sha to ${PRODUCTION_SHA}`);
    // Prior production, the 4A.3 release, and the first bootstrap are preserved (not erased) as history.
    assert.ok(text.includes(RELEASE_4A3_SHA), `${rel} must preserve the Phase 4A.3 release SHA as historical evidence`);
    assert.ok(text.includes(PRIOR_PROD_SHA), `${rel} must preserve the prior-production SHA as historical evidence`);
    assert.ok(text.includes(BOOTSTRAP_SHA), `${rel} must preserve the historical bootstrap SHA as evidence`);
    // The three release run IDs are recorded.
    for (const run of RELEASE_RUNS) assert.ok(text.includes(run), `${rel} must record release run ${run}`);
  }
  // The evidence-only snapshot commit is preserved in the roadmap and flagged never-merge.
  const roadmap = readN('docs/MILEPOST_PRODUCT_ROADMAP.md');
  assert.ok(roadmap.includes(SNAPSHOT_SHA), 'the roadmap must preserve the evidence-only snapshot commit');
  assert.match(roadmap.toLowerCase(), /never be merged|must never.{0,20}merge/,
    'the roadmap must record that the snapshot commit is evidence-only and must never be merged');
});

test('no prior/bootstrap SHA is presented as the current production or next expected_current_sha', () => {
  for (const rel of RELEASE_DOCS) {
    const text = readN(rel);
    for (const [label, sha] of [['prior-production', PRIOR_PROD_SHA], ['bootstrap', BOOTSTRAP_SHA],
                               ['superseded 4A.3 release', RELEASE_4A3_SHA]]) {
      assert.ok(!text.includes('expected_current_sha=' + sha),
        `${rel} must not set expected_current_sha to the ${label} SHA`);
      assert.ok(!new RegExp('expected[_ ]current[_ ]sha[\\s`:=]*' + sha, 'i').test(text),
        `${rel} must not present the ${label} SHA as the next expected_current_sha`);
      assert.ok(!new RegExp('current accepted production( sha)?[\\s`:=]*' + sha, 'i').test(text),
        `${rel} must not present the ${label} SHA as current accepted production`);
    }
  }
});

test('CLAUDE.md no longer identifies the live repository as public, and states it is private', () => {
  const md = readN('CLAUDE.md');
  assert.ok(!/repo(?:sitory)?\s+is\s+(?:currently\s+)?public/i.test(md),
    'CLAUDE.md must not describe the live repository as public');
  assert.ok(!/This GitHub repo is PUBLIC/i.test(md), 'the old "This GitHub repo is PUBLIC" claim must be gone');
  assert.match(md, /currently\s+private/i, 'CLAUDE.md must state the repository is currently private');
  // The permanent secret-handling rule survives and stays visibility-independent.
  assert.match(md, /never commit `?config\.php`? or any secret/i, 'the never-commit-secrets rule must remain');
  assert.match(md, /regardless of (?:repository )?visibility/i, 'the secret rule must hold regardless of visibility');
});

test('the Phase 1A verified-current-state doc is visibly superseded for current status', () => {
  const text = readN('docs/PHASE_1A_VERIFIED_CURRENT_STATE.md');
  assert.match(text, /superseded/i, 'the 1A doc must announce it is superseded');
  assert.match(text, /historical/i, 'the 1A doc must announce it is a historical baseline');
  assert.match(text, /no longer.{0,40}authoritative/i, 'the 1A doc must state it is no longer authoritative for current status');
  assert.ok(!/AUTHORITATIVE for current state/.test(text),
    'the 1A doc must not still claim to be authoritative for current state');
  assert.ok(text.includes('MILEPOST_PRODUCT_ROADMAP.md'), 'the 1A doc must point readers to the roadmap for current status');
});

test('the Phase 4A.3 doc records the slice merged, deployed, and founder-supplied visually accepted', () => {
  const text = readN('docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md');
  const lower = text.toLowerCase();
  assert.match(lower, /\bmerged\b/, 'must record the slice as merged');
  assert.match(lower, /deployed to production|deployed at|deployed through/, 'must record the production deployment');
  assert.match(lower, /visually accepted|visual acceptance|all green/, 'must record the authenticated visual acceptance');
  assert.match(lower, /founder-supplied|founder supplied/, 'the acceptance must be founder-supplied, not an automated test');
  assert.match(lower, /not an automated authenticated test|not an automated/, 'must state acceptance is not an automated authenticated test');
  // The 4A.3 doc records ITS OWN release, which is now HISTORICAL — not whatever is live today.
  assert.match(text, new RegExp(RELEASE_4A3_SHA), 'must record the Phase 4A.3 production release SHA');
  for (const run of RELEASE_RUNS) assert.ok(text.includes(run), `must record release run ${run}`);
  // The release activated nothing; enabling anything needs a separate future authorization.
  assert.match(lower, /activated nothing|no activation|nothing.{0,20}activated/, 'must state the release activated nothing');
  assert.match(lower, /do(?:es)? not constitute approval/, 'historical successful runs must not constitute approval');
  assert.match(lower, /separate future release authoriz|separate.{0,40}authoriz/, 'enabling a rule/schedule needs a separate future authorization');
  // Stale pre-release "unmerged/undeployed" language must be gone.
  assert.ok(!/must remain unmerged|unmerged and undeployed/i.test(text), 'stale "unmerged/undeployed" language must be gone');
});
