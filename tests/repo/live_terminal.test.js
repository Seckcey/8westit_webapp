'use strict';

/**
 * PHASE 5.2 — LIVE BACKGROUND TERMINAL GUARD (test-only).
 *
 * Runs automatically in CI via `node --test "tests/repo/*.test.js"`. Proves, without a database, network,
 * production, or Mission Control:
 *
 *   1. the hermetic Phase 5.2 PHP test passes (DEFAULT-OFF gate, validation, audit no-leak) and is hermetic;
 *   2. terminal_enabled() is a DEFAULT-OFF, fail-closed release switch; the endpoint gates in the right
 *      order (auth → admin → POST → CSRF → kill-switch → 404-archived) and is admin-only server-side;
 *   3. the enqueue helper reuses the authoritative RT-first / poll-fallback pattern with the guarded demotion
 *      (no second engine, no phantom-running strand, no double-run);
 *   4. NO-LOG PROOF: neither new file calls error_log()/file_put_contents()/fwrite(); the audit detail comes
 *      only from the safe helper; the command payload is never echoed/audited;
 *   5. the panel is safe: explicit Start, textContent-only rendering (no unsafe DOM sink), fetches ONLY
 *      terminal_action.php + agent_jobs.php, honest no-cancel wording, no "stream" claim, bounded output;
 *   6. the transport is byte-untouched (api/jobs.php, agent_jobs.php, api/svc/* identical to main) — no schema
 *      migration, no agent/realtime-backend change;
 *   7. the release switch is DEFAULT-OFF in the sample config and listed in CLAUDE.md's kill-switch set;
 *   8. the slice touches exactly its declared paths; docs are honest.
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

const LIB = readN('portal/lib/terminal_panel.php');
const ENDPOINT = readN('portal/public/terminal_action.php');
const AGENT = readN('portal/public/agent.php');
const WS = readN('portal/lib/agent_workspace.php');
const SAMPLE = readN('portal/config/config.sample.php');
const CLAUDE = readN('CLAUDE.md');

const PHP_TEST_REL = 'portal/tests/terminal_test.php';
const SPRINT_MARKER = PHP_TEST_REL;

function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1').replace(/(^|\s)#[^\n]*/g, '$1');
}
/** PHP single-quoted SQL escapes `\'` — unescape so quote-anchored patterns match the SQL literals. */
function unescape(src) { return src.replace(/\\'/g, "'"); }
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
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 5.2 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP terminal test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. Hermetic behavioural proof. ────────────────────────────────────────────────────────────────── */

test('the Phase 5.2 PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 5\.2 TERMINAL TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot && outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p52-[0-9a-f]+$/i, `the fixture must use the mp-p52- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the Phase 5.2 PHP test source is hermetic and asserts the no-leak proof', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'fixture under the OS temp dir');
  assert.match(SRC, /mp-p52-/, 'unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'immediate cleanup');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
  assert.match(SRC, /sentinel command cannot appear/, 'must assert the audit no-leak proof');
});

/* ── 2. Release switch + endpoint gate order. ──────────────────────────────────────────────────────── */

test('terminal_enabled() is a DEFAULT-OFF, fail-closed, injectable release switch', () => {
  const fn = phpFunction(LIB, 'terminal_enabled');
  assert.match(fn, /function terminal_enabled\(\?array \$t = null\)/, 'injectable (?array $t = null)');
  assert.match(fn, /return !empty\(\$t\['enabled'\]\)/, 'only a truthy enabled opens it (missing/malformed = OFF)');
  assert.ok(!/return true/.test(fn), 'must never default ON');
});

test('terminal_action.php gates in the correct order and is admin-only server-side', () => {
  // Require auth.php (transitively bootstrap) — not a bare-bootstrap lib (CLAUDE.md JSON-endpoint rule).
  assert.match(ENDPOINT, /require_once __DIR__ \. '\/\.\.\/lib\/auth\.php'/, 'must require auth.php');
  const CODE = stripPhpComments(ENDPOINT);   // order is checked in code, not the docblock prose
  const order = ['enforce_https', 'current_user', "'admin'", 'REQUEST_METHOD', 'csrf_check', 'terminal_enabled',
    'is_archived=0', 'mp_terminal_validate', 'mp_terminal_enqueue', 'audit('];
  let last = -1;
  for (const tok of order) {
    const at = CODE.indexOf(tok);
    assert.ok(at > last, `gate/step "${tok}" must appear in order (after the previous step)`);
    last = at;
  }
  // Exact status codes.
  assert.match(ENDPOINT, /json_err\('Unauthorized', 401\)/, '401 without a session');
  assert.match(ENDPOINT, /!== 'admin'\) json_err\([^)]*403\)/, 'admin-only → 403');
  assert.match(ENDPOINT, /json_err\('POST required', 405\)/, 'non-POST → 405');
  assert.match(ENDPOINT, /!terminal_enabled\(\)\) json_err\([^)]*503\)/, 'kill-switch off → 503');
  assert.match(ENDPOINT, /json_err\('Not found', 404\)/, 'missing/archived agent → 404');
  // Device boundary, STRENGTHENED 2026-08-09. This used to pin a bare existence check
  // (`SELECT id FROM agents WHERE id=? AND is_archived=0`), which answers "does this device exist"
  // — the wrong question, because $_POST['agent_id'] is attacker-controlled and every other gate in
  // this endpoint concerns WHAT runs and BY WHICH ROLE, never WHOSE MACHINE. T-7 (2026-08-10)
  // delivered the tenant predicate the 2026-08-09 strengthening anticipated — explicitly in the
  // SQL, per the verify-don't-rewrite decision — so the pin now demands the predicated form.
  assert.match(ENDPOINT,
    /tenant_prepare\(db\(\), 'SELECT a\.id FROM agents a JOIN clients c ON c\.id = a\.client_id AND c\.tenant_id = \? WHERE a\.id=\? AND a\.is_archived=0'\)/,
    'device boundary: OWNERSHIP via the tenancy seam, tenant-predicated (T-7), and not-archived only');
  // current_user(), NOT require_login() (which would redirect a fetch to login.php).
  assert.ok(!/require_login\s*\(/.test(ENDPOINT), 'must use current_user(), not require_login()');
});

/* ── 3. Enqueue reuses the authoritative RT-first / poll-fallback pattern. ─────────────────────────── */

test('mp_terminal_enqueue() delegates to the SHARED RT-first orchestration (Phase 1.6 slice 4)', () => {
  // The tracked follow-up this guard's original in-body SQL pins anticipated: the third inline
  // copy of the mint→push→demote pattern is gone. The safety semantics it pinned (pre-claimed RT
  // mint, the AND status='running' no-double-run demotion, the polling floor) now live in — and
  // are pinned + hermetically proven for — lib/job_dispatch.php (phase1_6_job_mint.test.js +
  // portal/tests/job_dispatch_test.php). Here we pin the delegation itself, so the terminal can
  // never drift back to a private transport copy.
  const fn = unescape(phpFunction(LIB, 'mp_terminal_enqueue'));
  assert.match(fn, /mp_job_dispatch_rt\(db\(\), \$agentId, \$userId, \$type, \$payload\)/,
    'the enqueue must delegate to the shared dispatcher');
  assert.ok(!/INSERT INTO jobs|UPDATE jobs/i.test(fn), 'no inline transport SQL may return to the terminal');
  // The dispatcher itself must still carry the load-bearing semantics this test historically pinned.
  const dispatcher = readN('portal/lib/job_dispatch.php');
  assert.match(dispatcher, /'status' => 'running', 'delivered_via' => 'realtime'/, 'pre-claimed RT mint survives in the dispatcher');
  assert.match(readN('portal/lib/jobs.php'), /WHERE id=\? AND status='running'/, "the AND status='running' demotion guard survives in the mint lib");
  // It must NOT invent a new transport/table or write output/exit itself.
  for (const forbidden of [/CREATE TABLE/i, /websocket/i, /new PDO/i, /'exit_code'/, /SET output/i]) {
    assert.doesNotMatch(fn, forbidden, `enqueue must not ${forbidden} — it only mints a jobs row`);
  }
});

test('mp_terminal_validate() allows only powershell/cmd and bounds the command', () => {
  const fn = phpFunction(LIB, 'mp_terminal_validate');
  assert.match(fn, /in_array\(\$type, \['powershell', 'cmd'\], true\)/, 'only interactive shells');
  assert.match(fn, /MP_TERMINAL_MAX_COMMAND_CHARS/, 'must bound the command length');
  assert.ok(!/'restart'|'message'|'patch|'winget|'rustdesk/.test(fn), 'must not admit non-terminal job types');
});

/* ── 4. NO-LOG PROOF. ─────────────────────────────────────────────────────────────────────────────── */

test('no command text or output can reach logs or audit detail', () => {
  // Neither new file writes to a log or the filesystem (checked in code, not the docblock that PROMISES this).
  for (const src of [stripPhpComments(LIB), stripPhpComments(ENDPOINT)]) {
    for (const sink of [/error_log\s*\(/, /file_put_contents\s*\(/, /\bfwrite\s*\(/, /\bfopen\s*\(/, /syslog\s*\(/]) {
      assert.doesNotMatch(src, sink, `the new code must not write logs/files (${sink})`);
    }
  }
  // The audit detail is produced ONLY by the safe helper, and that helper cannot receive the command.
  assert.match(ENDPOINT, /audit\(\(int\)\$user\['id'\], \$agentId, 'terminal_run', mp_terminal_audit_detail\(/,
    'the audit call must use the safe detail helper');
  assert.ok(!/audit\([^)]*\$payload/.test(ENDPOINT), 'the payload must never be passed to audit()');
  const detail = phpFunction(LIB, 'mp_terminal_audit_detail');
  assert.match(detail, /function mp_terminal_audit_detail\(string \$type, string \$via, int \$jobId\)/,
    'the audit-detail signature must not accept a command/output argument');
  assert.ok(!/\$payload|\$output|\$cmd/.test(detail), 'the audit-detail body must not reference a command/output');
});

/* ── 5. Panel safety. ─────────────────────────────────────────────────────────────────────────────── */

test('the terminal panel is explicit-start, textContent-only, and fetches only the two allowed endpoints', () => {
  // Explicit human start; nothing auto-runs.
  assert.match(LIB, /id="term-start"/, 'a Start control must exist');
  assert.match(LIB, /startBtn\.addEventListener\('click', start\)/, 'the session starts only on an explicit click');
  // No unsafe DOM sink anywhere in the panel (output is rendered via textContent/createElement).
  for (const sink of [/innerHTML/, /outerHTML/, /insertAdjacentHTML/, /document\.write/, /\beval\s*\(/, /new Function/]) {
    assert.doesNotMatch(LIB, sink, `the panel must use no unsafe DOM sink (${sink})`);
  }
  // Fetches ONLY terminal_action.php and agent_jobs.php — no other endpoint, no websocket.
  const fetches = [...LIB.matchAll(/fetch\(\s*'([^']+?)(?:\?|')/g)].map((m) => m[1]);
  const allowed = new Set(['terminal_action.php', 'agent_jobs.php']);
  for (const f of fetches) assert.ok(allowed.has(f), `unexpected fetch target: ${f}`);
  assert.ok(fetches.includes('terminal_action.php') && fetches.includes('agent_jobs.php'), 'must use both allowed endpoints');
  assert.ok(!/new WebSocket|XMLHttpRequest|sendBeacon/.test(LIB), 'no websocket/XHR/beacon');
  // Bounded output + polling + history so an agent/long session cannot exhaust the browser.
  assert.match(LIB, /OUT_CLIP\s*=/, 'rendered output is clipped');
  assert.match(LIB, /MAX_BLOCKS\s*=/, 'rendered blocks are bounded');
  assert.match(LIB, /POLL_MAX\s*=/, 'polling attempts are hard-capped');
  assert.match(LIB, /HIST_MAX\s*=/, 'the ↑/↓ command history is bounded');
  assert.match(LIB, /hist\.splice\(0, hist\.length - HIST_MAX\)/, 'history is trimmed after each push');
});

test('session state is generation-guarded and restore is honest about non-watched running jobs', () => {
  // A monotonic session generation prevents a stale (closed-session) response from mutating a reopened one.
  assert.match(LIB, /var gen = 0/, 'a session generation counter must exist');
  assert.match(LIB, /function start\(\)[\s\S]*?gen\+\+/, 'start() must bump the generation');
  assert.match(LIB, /function close\(\)[\s\S]*?gen\+\+/, 'close() must bump the generation');
  assert.match(LIB, /var myGen = gen/, 'async producers must capture the generation');
  assert.match(LIB, /myGen !== gen/, 'async handlers must drop responses from a superseded session');
  assert.match(LIB, /g !== gen/, 'poll() must be generation-bound too');
  // Restore only live-watches the NEWEST running job; others are a static snapshot (no false live claim).
  assert.match(LIB, /lastRunIdx/, 'restore must pick the newest running job to watch');
  assert.match(LIB, /restored — see Recent commands for live status/, 'non-watched restored running jobs must not claim to be live');
});

test('the panel is honest: bounded polling (never "stream"), no invented cancel', () => {
  assert.match(LIB, /not a streamed shell/i, 'the panel must state it is not a streamed shell');
  assert.ok(!/\bstreaming\b/i.test(LIB), 'the panel must not claim to stream');
  assert.match(LIB, /has no remote cancel/i, 'Close must state there is no remote cancel');
  // The known status vocabulary only — no fabricated "cancelled".
  assert.ok(!/cancelled|canceled/i.test(LIB), 'the terminal must not invent a cancelled state');
  assert.match(LIB, /expired/, 'must surface the real expired state');
});

test('the terminal renders only when admin AND terminal.enabled, wired through the Console tab', () => {
  // agent.php builds the closure only for admins + enabled, loads the lib at page scope (never top-level lib require).
  assert.match(AGENT, /if \(\$isAdmin\) \{\s*require_once __DIR__ \. '\/\.\.\/lib\/terminal_panel\.php';/,
    'terminal_panel.php must be required at page scope, gated on admin');
  assert.match(AGENT, /if \(terminal_enabled\(\)\) \{/, 'the closure must be built only when the switch is on');
  assert.match(AGENT, /'terminal' => \$render_terminal/, 'the closure passes into the workspace ctx');
  // The Console tab renders it only when callable (null otherwise → no surface).
  assert.match(WS, /if \(!empty\(\$C\['terminal'\]\) && is_callable\(\$C\['terminal'\]\)\) \{ \$C\['terminal'\]\(\); \}/,
    'the Console tab must render the terminal only when the closure is callable');
  // The pinned Phase 5.1 tab allowlist is NOT modified (terminal lives inside the Console tab, not a new tab).
  assert.match(AGENT, /\$WS_TAB_ALLOW = \['overview','actions','console','software','scripts','timeline','performance','details'\]/,
    'the tab allowlist must stay byte-identical (no new terminal tab)');
});

/* ── 6. Transport untouched (no second engine, no schema). ─────────────────────────────────────────── */

test('the job transport is byte-identical to main (no schema/agent/realtime-backend change)', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 5.2 change set'); return; }
  const FROZEN_TRANSPORT = [
    'portal/public/api/jobs.php',
    'portal/public/agent_jobs.php',
    'portal/public/job_status.php',
    'portal/public/api/svc/job_result.php',
    'portal/public/api/svc/job_requeue.php',
    'portal/lib/realtime.php',
    'portal/db/schema.sql',
  ];
  const touched = FROZEN_TRANSPORT.filter((f) => changed.includes(f));
  assert.deepEqual(touched, [], 'Phase 5.2 must not modify the transport:\n  ' + touched.join('\n  '));
  for (const f of ['portal/db/', 'agent/', 'realtime/']) {
    const hits = changed.filter((c) => c.startsWith(f));
    assert.deepEqual(hits, [], `Phase 5.2 must not touch ${f}:\n  ` + hits.join('\n  '));
  }

  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    for (const f of FROZEN_TRANSPORT) {
      let mainBlob;
      try { mainBlob = execFileSync('git', ['show', `${base}:${f}`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
      catch { continue; }
      assert.equal(sha256(readN(f)), sha256(mainBlob.replace(/\r\n/g, '\n')), `${f} must be byte-identical to origin/main`);
    }
  }
});

/* ── 7. Release switch is DEFAULT-OFF + documented. ────────────────────────────────────────────────── */

test('config.sample.php ships terminal.enabled=false and documents it as a release switch', () => {
  assert.match(SAMPLE, /'terminal' => \[\s*'enabled' => false,\s*\]/, 'the sample must ship terminal DEFAULT OFF');
  const at = SAMPLE.indexOf("'terminal' =>");
  const doc = SAMPLE.slice(Math.max(0, at - 700), at);
  assert.match(doc, /RELEASE SWITCH|DEFAULT OFF/i, 'must present it as a DEFAULT-OFF release switch');
  assert.match(doc, /admin-only/i, 'must state admin-only');
  assert.match(doc, /no remote cancel|not automation/i, 'must state the honesty/human-directed posture');
});

test('CLAUDE.md lists terminal.enabled among the DEFAULT-OFF kill-switches', () => {
  const killList = CLAUDE.match(/DEFAULT-OFF `config\.php` switches\s*\(([^)]*)\)/);
  assert.ok(killList, 'the kill-switch list must exist');
  assert.ok(killList[1].includes('terminal.enabled'), 'terminal.enabled must be in the DEFAULT-OFF list');
});

/* ── 8. Scope + doc honesty. ───────────────────────────────────────────────────────────────────────── */

const EXPECTED = [
  'CLAUDE.md',
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_5_2_LIVE_TERMINAL.md',
  'portal/config/config.sample.php',
  'portal/lib/agent_workspace.php',
  'portal/lib/render.php',
  'portal/lib/terminal_panel.php',
  'portal/public/agent.php',
  'portal/public/assets/css/app.css',
  'portal/public/terminal_action.php',
  'portal/tests/terminal_test.php',
  'tests/repo/live_terminal.test.js',
];

test('Phase 5.2 touches exactly its twelve declared paths, and no forbidden tree', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 5.2 change set'); return; }
  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'Phase 5.2 must touch only its twelve declared files:\n  ' + outside.join('\n  '));
  const FORBIDDEN = [
    [/^portal\/db\//, 'migration / schema'],
    [/^portal\/cron\//, 'cron'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
    [/^portal\/tests\/(work_queue|workspace_completion|phase4|script_audit|automation_closeout|client_dashboard)/, 'another sprint marker'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'Phase 5.2 must not touch:\n  ' + hits.join('\n  '));
});

test('the Phase 5.2 doc is honest: code defaults OFF, production activation accepted, transport reused', () => {
  const text = readN('docs/PHASE_5_2_LIVE_TERMINAL.md');
  const lower = text.toLowerCase();
  assert.match(lower, /default-off|default off/, 'must state DEFAULT-OFF');
  assert.match(lower, /activated in production on 2026-07-18|production[^\n]*on by explicit/i,
    'must record the separately approved production activation');
  assert.match(lower, /existing job transport|existing transport|no schema/, 'must state transport reuse / no schema');
  assert.match(lower, /no.{0,20}(remote cancel|cancel)/, 'must state there is no remote cancel');
  assert.match(lower, /not a streamed shell|not.{0,20}stream/, 'must state it does not stream');
  assert.match(lower, /admin-only/, 'must state admin-only');
  assert.match(lower, /no.{0,30}(schedule|automation).{0,30}|no schedule, automation/, 'must state no automation is enabled');
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'no IP address / 4-part dotted number');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'no credential material');
});
