'use strict';

/**
 * PHASE 5.1 — WORKSPACE COMPLETION GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job. It proves, without a
 * database, a network, production, or Mission Control:
 *
 *   1. the hermetic Phase 5.1 completion PHP test passes (default-ON semantics, chip honesty, deep links,
 *      no-leak proofs) and is hermetic;
 *   2. workspace_enabled() is DEFAULT-ON with the kill-switch retained and honored (explicit enabled=false
 *      forces the classic layout), injectable for tests; the classic fallback path survives in agent.php;
 *   3. mp_workspace_summary() is PURE and its renderer links only to agent.php?id=&tab= (allowlisted tabs);
 *   4. the Workspace tab allowlist and the timeline endpoint's auth (session + internal roles, 404 for
 *      missing/archived) are unchanged;
 *   5. the Work Queue page's refresh is inert (timed location.reload only — still NO fetch/XHR/socket, no
 *      form, no unsafe DOM sink) and filter state persists via the URL hash;
 *   6. the sample config + CLAUDE.md record the DEFAULT-ON + kill-switch semantics honestly;
 *   7. the slice touches exactly its declared paths; engines/schema/crons/workflows/assets stay frozen;
 *   8. docs/roadmap stay honest (code-complete; founder visual acceptance pending; no activation claims).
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

const RENDER = readN('portal/lib/render.php');
const WS = readN('portal/lib/agent_workspace.php');
const AGENT = readN('portal/public/agent.php');
const WQ_PAGE = readN('portal/public/work_queue.php');
const WQ_LIB = readN('portal/lib/work_queue.php');
const TIMELINE = readN('portal/public/agent_timeline.php');
const SAMPLE = readN('portal/config/config.sample.php');
const CLAUDE = readN('CLAUDE.md');

const PHP_TEST_REL = 'portal/tests/workspace_completion_test.php';
const SPRINT_MARKER = PHP_TEST_REL;
const R2_MARKER = 'docs/PHASE_1_6_R2_EVENT_CONVERGENCE.md';
// The Phase 1.6 R2 convergence change set touches this slice's files under its OWN guard
// (tests/repo/phase1_6_r2_convergence.test.js) — the scoped 5.1 assertions stand down for it.
function isOwnSlice(changed) { return changed.includes(SPRINT_MARKER) && !changed.includes(R2_MARKER); }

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
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 5.1 completion behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP workspace-completion test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. Hermetic behavioural proof. ────────────────────────────────────────────────────────────────── */

test('the Phase 5.1 completion PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 5\.1 WORKSPACE COMPLETION TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot && outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p51w-[0-9a-f]+$/i, `the fixture must use the mp-p51w- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the completion PHP test source is hermetic and asserts the no-leak proof', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p51w-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
  assert.match(SRC, /no sentinel \(alert message \/ job output \/ payload\) leaks/, 'must assert the no-leak proof');
});

/* ── 2. workspace_enabled(): DEFAULT-ON, kill-switch retained, classic fallback intact. ────────────── */

test('workspace_enabled() is DEFAULT-ON with an always-honored kill-switch, injectable for tests', () => {
  const fn = phpFunction(RENDER, 'workspace_enabled');
  assert.match(fn, /function workspace_enabled\(\?array \$w = null\)/, 'must be injectable (?array $w = null)');
  assert.match(fn, /array_key_exists\('enabled'/, 'an explicit enabled key must decide');
  assert.match(fn, /return true;\s*\/\/ Phase 5\.1: DEFAULT ON/, 'the default must be ON (Phase 5.1)');
  // The docblock must present it as a kill-switch whose OFF is always honored, not a removed switch.
  const docAt = RENDER.indexOf('function workspace_enabled');
  const doc = RENDER.slice(Math.max(0, docAt - 900), docAt);
  assert.match(doc, /KILL-SWITCH/i, 'the docblock must present the config key as a kill-switch');
  assert.match(doc, /always honored/i, 'turning OFF must be documented as always honored');
  assert.match(doc, /activates no automation/i, 'must state the Workspace activates no automation');
});

test('agent.php keeps the classic layout as the kill-switch fallback and the strict tab allowlist', () => {
  assert.match(AGENT, /if \(workspace_enabled\(\)\) \{/, 'agent.php must still gate on workspace_enabled()');
  assert.match(AGENT, /\/\/ Classic layout — byte-identical to the pre-refactor agent\.php\./, 'the classic fallback must survive');
  assert.match(AGENT, /\$WS_TAB_ALLOW = \['overview','actions','console','software','scripts','timeline'\]/, 'the tab allowlist must be unchanged');
  assert.match(AGENT, /in_array\(\$_GET\['tab'\] \?\? '', \$WS_TAB_ALLOW, true\)/, 'raw ?tab= must stay allowlist-validated');
  // The new per-device alerts read is bounded and reads only safe columns.
  assert.match(AGENT, /SELECT severity, status FROM alerts/, 'the alerts read must select severity+status only');
  assert.match(AGENT, /status IN \('open','acked'\)/, 'the alerts read must cover open+acked');
  assert.match(AGENT, /LIMIT 50/, 'the alerts read must be bounded');
  assert.match(AGENT, /'summary' => mp_workspace_summary\(/, 'the workspace ctx must carry the pure summary');
});

/* ── 3. The summary builder is pure; the renderer links only to allowlisted tabs. ──────────────────── */

test('mp_workspace_summary() is pure and leak-free by construction', () => {
  const fn = phpFunction(WS, 'mp_workspace_summary');
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->exec\(/, /\bcfg\s*\(/,
    /curl_/, /file_get_contents/, /fopen\(/, /error_log\(/]) {
    assert.doesNotMatch(fn, forbidden, `the summary builder must be pure — no ${forbidden}`);
  }
  for (const leak of [/'message'\s*=>/, /'output'\s*=>/, /'payload'\s*=>/, /rustdesk/i, /'ip'\s*=>/, /token/i]) {
    assert.doesNotMatch(fn, leak, `the summary output must not carry ${leak}`);
  }
  assert.match(fn, /'tab' => 'timeline'/, 'alerts must target the Timeline tab');
  assert.match(fn, /'tab' => 'software'/, 'updates must target the Software tab');
  assert.match(fn, /'tab' => 'console'/, 'failed jobs must target the Console tab');
  assert.match(fn, /found/, 'the quiet state must say "found" (never a health verdict)');
});

test('the summary renderer emits only agent.php tab links and is wired into the workspace shell', () => {
  const fn = phpFunction(WS, 'mp_render_workspace_summary');
  assert.match(fn, /href="agent\.php\?id=<\?= \$agentId \?>&amp;tab=<\?= e\(\(string\)\$c\['tab'\]\) \?>"/,
    'chip links must go only to agent.php?id=&tab=');
  assert.doesNotMatch(fn, /<form|<script|onclick/i, 'the strip must be inert markup');
  assert.match(WS, /if \(!empty\(\$ctx\['summary'\]\) && is_array\(\$ctx\['summary'\]\)\) \{\s*mp_render_workspace_summary\(\$id, \$ctx\['summary'\]\);/,
    'the shell must render the strip only when the page supplies summary data');
});

/* ── 4. Timeline endpoint auth unchanged. ──────────────────────────────────────────────────────────── */

test('the timeline endpoint keeps session auth, internal-role gating, and 404 for missing/archived', () => {
  assert.match(TIMELINE, /current_user\(\)/, 'must session-authenticate');
  assert.match(TIMELINE, /json_err\('Unauthorized', 401\)/, 'must 401 without a session');
  assert.match(TIMELINE, /in_array\(\$u\['role'\] \?\? '', \['admin', 'tech'\], true\)/, 'must gate to internal roles');
  assert.match(TIMELINE, /is_archived=0/, 'must exclude archived devices');
  assert.match(TIMELINE, /json_err\('Not found', 404\)/, 'must 404 for missing/archived');
});

/* ── 5. Work Queue: tab-aware links + inert refresh + hash-persistent filters. ─────────────────────── */

test('queue items deep-link to the right Workspace tabs', () => {
  assert.match(WQ_LIB, /'agent\.php\?id=' \. \$aid \. '&tab=timeline'/, 'alert items must target the Timeline tab');
  assert.match(WQ_LIB, /'agent\.php\?id=' \. \$aid \. '&tab=console'/, 'failed-job items must target the Console tab');
  assert.match(WQ_LIB, /'agent\.php\?id=' \. \$aid \. '&tab=software'/, 'update items must target the Software tab');
});

test('the queue refresh is a timed visible-only reload — no network API, no form, no unsafe sink', () => {
  assert.match(WQ_PAGE, /id="wq-refresh"/, 'a manual Refresh control must exist');
  assert.match(WQ_PAGE, /setInterval\(/, 'the timed refresh must exist');
  assert.match(WQ_PAGE, /60000/, 'the refresh cadence must be 60 s');
  assert.match(WQ_PAGE, /document\.visibilityState === 'visible'/, 'the reload must run only while visible');
  assert.match(WQ_PAGE, /document\.activeElement !== search/, 'the reload must not interrupt typing in the filter');
  assert.match(WQ_PAGE, /window\.location\.reload\(\)/, 'the refresh must be a full server re-render (no parallel API)');
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /new WebSocket/i, /\.ajax\(/]) {
    assert.doesNotMatch(WQ_PAGE, net, `the page must still issue no network request (${net})`);
  }
  for (const sink of [/innerHTML/, /outerHTML/, /insertAdjacentHTML/, /document\.write/, /\beval\s*\(/, /new Function/]) {
    assert.doesNotMatch(WQ_PAGE, sink, `the page must still use no unsafe DOM sink (${sink})`);
  }
  assert.ok(!/<form/i.test(WQ_PAGE), 'the page must still contain no form');
  // Filter persistence across the reload.
  assert.match(WQ_PAGE, /window\.location\.hash/, 'filter state must restore from the URL hash');
  assert.match(WQ_PAGE, /history\.replaceState/, 'filter state must persist to the URL hash');
  assert.match(WQ_PAGE, /gmdate\('H:i'\)/, 'the page must stamp when it was rendered (UTC)');
  assert.match(WQ_PAGE, /mp-next/, 'the most-urgent next-step banner must exist');
});

/* ── 6. Sample config + CLAUDE.md record the semantics honestly. ───────────────────────────────────── */

test('config.sample.php ships workspace enabled=true and documents the kill-switch', () => {
  assert.match(SAMPLE, /'workspace' => \[\s*'enabled' => true,\s*\]/, 'the sample must ship the Phase 5.1 default (ON)');
  const at = SAMPLE.indexOf("'workspace' =>");
  const doc = SAMPLE.slice(Math.max(0, at - 700), at);
  assert.match(doc, /KILL-SWITCH/i, 'the sample must present the key as a kill-switch');
  assert.match(doc, /DEFAULT ON/i, 'the sample must state the default is ON');
  // The phrase wraps across a // comment continuation, so match its two halves independently.
  assert.match(doc, /activates/i, 'the sample must address activation');
  assert.match(doc, /no automation, schedule, AI, or unattended execution/i, 'the sample must state no automation is activated');
});

test('CLAUDE.md no longer lists workspace.enabled as DEFAULT-OFF and records the exception honestly', () => {
  const killList = CLAUDE.match(/DEFAULT-OFF `config\.php` switches\s*\(([^)]*)\)/);
  assert.ok(killList, 'the kill-switch list must still exist');
  assert.ok(!killList[1].includes('workspace.enabled'), 'workspace.enabled must be out of the DEFAULT-OFF list');
  assert.match(CLAUDE, /`workspace\.enabled`[\s\S]{0,220}DEFAULT-ON/, 'the exception must be recorded as DEFAULT-ON');
  assert.match(CLAUDE, /forces the classic device layout/, 'the kill-switch effect must be documented');
});

/* ── 7. Scope + freeze. ────────────────────────────────────────────────────────────────────────────── */

const EXPECTED = [
  'CLAUDE.md',
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md',
  'portal/config/config.sample.php',
  'portal/lib/agent_workspace.php',
  'portal/lib/render.php',
  'portal/lib/work_queue.php',
  'portal/public/agent.php',
  'portal/public/work_queue.php',
  'portal/tests/workspace_completion_test.php',
  'tests/repo/technician_workspace_completion.test.js',
];

const FROZEN = [
  'portal/lib/scripts.php',
  'portal/lib/automation.php',
  'portal/lib/automation_approval.php',
  'portal/cron/automation_run.php',
  'portal/cron/script_dispatch.php',
  'portal/public/agent_timeline.php',
  'portal/public/client.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/auth.php',
  'portal/lib/alerts.php',
  'portal/lib/patch.php',
  'portal/public/assets/css/app.css',
  'portal/public/assets/js/app.js',
  'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  'docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md',
  '.github/workflows/ci.yml',
  '.github/workflows/deploy-production.yml',
];

test('no schema/migration/cron/agent/realtime/deploy/workflow change in this slice', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isOwnSlice(changed)) { t.skip('not the Phase 5.1 completion change set'); return; }
  const FORBIDDEN = [
    [/^portal\/db\//, 'migration / schema'],
    [/^portal\/cron\//, 'cron'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'the completion slice must not touch:\n  ' + hits.join('\n  '));
});

test('the completion slice touches exactly its eleven declared paths', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isOwnSlice(changed)) { t.skip('not the Phase 5.1 completion change set'); return; }
  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'the slice must touch only its eleven declared files:\n  ' + outside.join('\n  '));
});

test('frozen engine / client-route / asset / workflow paths stay byte-identical to main', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!isOwnSlice(changed)) { t.skip('not the Phase 5.1 completion change set'); return; }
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

/* ── 8. Docs honesty. ──────────────────────────────────────────────────────────────────────────────── */

test('the Phase 5.1 doc records the accepted bounded slice honestly (enabled UI + retained kill-switch)', () => {
  const text = readN('docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md');
  const lower = text.toLowerCase();
  assert.match(lower, /default-on/, 'must record the workspace UI default-ON');
  assert.match(lower, /kill-switch retained|kill-switch \(/, 'must record the retained kill-switch');
  assert.match(lower, /always honored/, 'must state turning OFF is always honored');
  assert.match(lower, /founder authenticated visual acceptance completed|founder-accepted/, 'must record completed founder acceptance');
  assert.match(lower, /activates \*\*no\*\*|no automation, schedule, ai/, 'must state no automation is activated');
  assert.match(lower, /no network\s+request/, 'must state the refresh adds no network request');
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'no IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'no credential material');
});

test('the roadmap marks 5.1 complete only as an accepted bounded slice, not original Phase 5', () => {
  const roadmap = readN('docs/MILEPOST_PRODUCT_ROADMAP.md');
  assert.match(roadmap, /5\.1[^\n]*COMPLETE as a bounded slice/i, 'the 5.1 row must bound the completion claim');
  assert.match(roadmap, /5\.1[^\n]*founder-accepted/i, 'the completed founder acceptance must be recorded');
  assert.match(roadmap, /5\.1[^\n]*does not complete original Phase 5/i,
    'the bounded 5.1 slice must never imply the broader original Phase 5 is complete');
});
