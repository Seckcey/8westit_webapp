'use strict';
/**
 * Phase 2.4 slice — NOC dashboard guard.
 *
 * Runs the hermetic snapshot suite (portal/tests/noc_test.php — pure, DB-free) in CI, and
 * statically pins the slice's safety posture: the NOC files contain NO write path of their own
 * (no POST handling, no write SQL, no execution/activation surface), auth follows the documented
 * classes, the shared chart reuse is real (src override, not a forked renderer), and the
 * honest-ambiguity language survives.
 *
 * Renegotiated 2026-07-19 (Phase 2.4 slice 3): the board gained ONE action class — acknowledging
 * an alert — implemented as a browser fetch to the EXISTING, already-reviewed alerts_action.php
 * endpoint (session + csrf_check + audit all live THERE). The SNMP availability slice preserves
 * that boundary for network-device acknowledgements. The NOC page/endpoint/lib still carry no POST
 * handler, form, write SQL, dispatch, or audit call of their own; a dedicated test below pins that
 * both resource families delegate acknowledgement to that single endpoint and nothing else.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const vm = require('node:vm');
const { REPO_ROOT, screens } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/noc.php');
const PAGE = readN('portal/public/noc.php');
const DATA = readN('portal/public/noc_data.php');
const ALERT_ACTION = readN('portal/public/alerts_action.php');
const RENDER = readN('portal/lib/render.php');
const APPJS = readN('portal/public/assets/js/app.js');

function refreshHarness() {
  const state = { open: false, busy: false, failed: false, focused: false, chart: false,
    reloads: 0, requests: 0, valid: true, ok: true, redirected: false, throws: false };
  const status = { hidden: true };
  const chart = {};
  const nextBoard = { dataset: { csrf: 'fresh-token' }, querySelector: () => ({}) };
  const currentBoard = { dataset: { actionGeneration: '0' }, querySelector: () => chart, replaceWith: () => state.reloads++ };
  const replacement = { dataset: { csrf: 'fresh-token' }, querySelectorAll: () => [],
    querySelector: () => ({ replaceWith: node => assert.equal(node, chart) }) };
  const document = {
    visibilityState: 'visible',
    activeElement: { closest: () => state.focused ? {} : null },
    querySelector: selector => selector === '.noc-page' ? currentBoard
      : selector.includes('data-range') ? (state.chart ? {} : null)
      : selector.includes('details') ? (state.open ? {} : null)
      : (state.busy || state.failed ? {} : null),
    getElementById: () => status,
    importNode: () => replacement,
    addEventListener: (event, fn) => { state.click = () => fn({ target: { closest: () => ({}) } }); },
  };
  vm.runInNewContext(readN('portal/public/assets/js/noc_refresh.js'), {
    document, URL, AbortController,
    DOMParser: class { parseFromString() { return { querySelector: () => state.valid ? nextBoard : null }; } },
    fetch: async () => {
      state.requests++;
      if (state.throws) throw new Error('offline');
      if (state.duringFetch) state.duringFetch();
      return { ok: state.ok, redirected: state.redirected, url: 'https://board.example/noc.php',
        headers: { get: () => 'text/html' }, text: async () => '<div class="noc-page"></div>' };
    },
    window: { location: { href: 'https://board.example/noc.php', origin: 'https://board.example', pathname: '/noc.php', reload: () => assert.fail('must not navigate after validating the response') },
      mpNocBindActions: (node, token) => { assert.equal(node, replacement); assert.equal(token, 'fresh-token'); },
      setInterval: (fn, ms) => { state.tick = fn; state.delay = ms; },
      setTimeout: () => 1, clearTimeout: () => {} },
  });
  state.flush = () => new Promise(resolve => setImmediate(resolve));
  return { state, document, status, currentBoard };
}

test('board refresh guards include failed controls and recheck work begun during the fetch', async () => {
  const { state, document } = refreshHarness();
  assert.equal(state.delay, 60000);
  for (const key of ['open', 'busy', 'failed', 'focused', 'chart']) {
    state[key] = true; state.tick(); await state.flush(); assert.equal(state.requests, 0, key); state[key] = false;
  }
  document.visibilityState = 'hidden'; state.tick(); await state.flush(); assert.equal(state.requests, 0);
  document.visibilityState = 'visible'; state.duringFetch = () => { state.focused = true; };
  state.tick(); await state.flush(); assert.equal(state.reloads, 0, 'do not interrupt new work');
  state.duringFetch = null; state.focused = false; state.tick(); await state.flush(); assert.equal(state.reloads, 1); assert.equal(state.requests, 2, 'one request per attempt, not a second navigation');
});

test('both refresh modes discard snapshots after an action starts and finishes in flight', async () => {
  for (const manual of [true, false]) {
    const { state, currentBoard } = refreshHarness();
    state.duringFetch = () => { currentBoard.dataset.actionGeneration = '1'; };
    if (manual) state.click(); else state.tick();
    await state.flush(); assert.equal(state.reloads, 0, 'completed success/failure still invalidates the snapshot');
    state.duringFetch = null; state.click(); await state.flush(); assert.equal(state.reloads, 1);
  }
});

test('refresh failure backs off visibly until an explicit successful Refresh', async () => {
  for (const failure of ['throws', 'invalid', 'http', 'redirect']) {
    const { state, status } = refreshHarness();
    state.throws = failure === 'throws'; state.valid = failure !== 'invalid'; state.ok = failure !== 'http'; state.redirected = failure === 'redirect';
    state.tick(); await state.flush();
    assert.equal(state.reloads, 0, failure); assert.equal(status.hidden, false, failure);
    state.tick(); await state.flush(); assert.equal(state.requests, 1, 'no automatic retry loop');
    state.throws = false; state.valid = state.ok = true; state.redirected = false;
    state.focused = true; state.click(); await state.flush();
    assert.equal(state.reloads, 1, 'explicit Refresh recovers'); assert.equal(status.hidden, true);
  }
});

test('the hermetic NOC snapshot suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/noc_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the NOC test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP NOC test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 2\.4 NOC TESTS PASSED/, stdout);
});

test('lib/noc.php is pure and the page consumes it', () => {
  assert.ok(LIB.includes('function noc_snapshot(array $agents, array $alerts, array $patchFleet, bool $patchOn): array'),
    'the snapshot signature is the tested contract');
  // The shared wording helper is also pure. Permit that exact dependency, never bootstrap/config/DB.
  const pureSource = (LIB.replace("require_once __DIR__ . '/operator_language.php';", '')
    + readN('portal/lib/operator_language.php')).replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(pureSource),
    'NOC and its presentation dependency must stay pure (no database or bootstrap)');
  assert.match(PAGE, /noc_snapshot\(\$agents, \$alerts, \$patchFleet, \$patchOn\)/, 'the page must fold through the pure snapshot');
});

test('the NOC files carry NO write path of their own: no POST handling, no writes, no execution', () => {
  for (const [name, src] of [['noc.php', PAGE], ['noc_data.php', DATA], ['lib/noc.php', LIB]]) {
    for (const forbidden of [
      /REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
      // SQL-shaped write verbs only — page prose may legitimately say "auto-update" etc.
      /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i,
      /mp_job_insert\(/, /script_run_on_agent\(/, /rt_dispatch/, /set_enabled/, /audit\(/,
    ]) {
      assert.doesNotMatch(src, forbidden, `${name} must not match ${forbidden} — mutations live in alerts_action.php only`);
    }
  }
});

test('the board ack delegates both resource families to the ONE reviewed endpoint and renders only for open alerts', () => {
  // The pure fold exists and the page consumes it.
  assert.ok(LIB.includes('function noc_top_alerts(array $alerts, int $nowTs, int $limit = 10): array'),
    'the pure noc_top_alerts fold must exist with the tested signature');
  assert.match(PAGE, /noc_top_alerts\(\$alerts, time\(\), \d+\)/, 'the page must fold through noc_top_alerts');
  // The ONLY action endpoint the page references is the existing reviewed alerts_action.php.
  const actionRefs = [...new Set(PAGE.match(/[a-z_]+_action\.php/g) || [])];
  assert.deepEqual(actionRefs, ['alerts_action.php'],
    `the board may reference alerts_action.php and nothing else (found: ${actionRefs.join(', ')})`);
  assert.match(PAGE, /'ack_action'=>'network_ack'/, 'network incidents receive the fixed network acknowledgement action');
  assert.match(PAGE, /data-ack-action/, 'the fixed server-selected acknowledgement action is carried on the button');
  assert.match(PAGE, /action: btn\.dataset\.ackAction \|\| 'ack'/,
    'the board sends only the selected resource acknowledgement, defaulting endpoint alerts to ack');
  assert.match(ALERT_ACTION, /if \(\$action === 'network_ack'\)[\s\S]*snmp_network_alert_ack\(\$id, \$uid\)/,
    'the existing reviewed endpoint owns network acknowledgement');
  assert.doesNotMatch(ALERT_ACTION, /\$action === 'network_resolve'/,
    'network availability recovery remains observation-driven, never manually resolved');
  assert.doesNotMatch(PAGE, /action: '(resolve|rule_save|rule_delete|mw_save|mw_delete)'/,
    'resolve and rule/window mutations stay on the Alerts page');
  // CSRF comes from the session token; the ack button renders ONLY for status open.
  assert.match(PAGE, /csrf_token\(\)/, 'the fetch must carry the session CSRF token');
  assert.match(PAGE, /\$al\['status'\] === 'open'.*\n?.*data-ack/, 'the ack control must render only for open alerts');
  // DOM safety: the flip-to-acked path builds nodes, never HTML strings.
  assert.match(PAGE, /createElement/, 'the status flip must build DOM nodes');
  assert.doesNotMatch(PAGE, /innerHTML/, 'no innerHTML on the board');
  // Cap honesty: truncation is stated in the heading, never silent.
  assert.match(PAGE, /truncated'\] \? /, 'the heading must disclose truncation');
});

test('auth matches the documented classes (page: session; data: session-json-read)', () => {
  assert.match(PAGE, /require_login\(\)/, 'noc.php must be a session page');
  assert.match(DATA, /if \(!current_user\(\)\) json_err\('Unauthorized', 401\)/, 'noc_data.php must use the session-JSON 401 pattern');
  assert.match(DATA, /telemetry_source_for_range\(/, 'ranges must go through the shared whitelisting resolver');
  // The control-plane contract inventories both.
});

test('the chart is the SHARED renderer via src override (no forked chart code)', () => {
  assert.match(PAGE, /data-metric-history-src="noc_data\.php"/, 'the page must point the shared chart at the fleet endpoint');
  assert.match(APPJS, /data-metric-history-src/, 'app.js must support the src override');
  assert.ok(!/buildSvg|polyline/i.test(PAGE), 'noc.php must not fork the SVG chart renderer inline');
  // Same response shape promise: the endpoint emits the pct/latest families.
  assert.match(DATA, /'pct'\s*=>/, 'noc_data.php must emit the shared pct family');
  assert.match(DATA, /'latest'\s*=>/, 'noc_data.php must emit the (empty) latest family for shape parity');
});

test('the fleet version card is read-only visibility, honest about the gate (Phase 1.3 slice)', () => {
  assert.ok(LIB.includes('function noc_version_snapshot(array $agents, string $targetVersion): array'),
    'the pure version fold must exist');
  assert.match(LIB, /NEVER counted "below target"/i, 'the unknown-version honesty rule must stay documented');
  assert.match(PAGE, /noc_version_snapshot\(\$agents,/, 'the page must fold through the pure fn');
  assert.match(PAGE, /Rollout remains gated|rollout stays gated/, 'the card must state that rollout stays gated — visibility is not authorization');
  assert.ok(!/update_agent_version|target_version=|UPDATE agents/i.test(PAGE), 'the card must not gain any push/update control');
});

test('navigation links the NOC and the honest-ambiguity language survives', () => {
  assert.equal(screens().byFile['noc.php'].place, 'tools', 'the rail must link the NOC (Health board, in Technician tools)');
  assert.match(PAGE, /cannot tell/i, 'the empty/ambiguity honesty must be stated on the page');
  assert.match(LIB, /AMBIGUOUS/i, 'the lib must document the empty-vs-unavailable ambiguity');
});


test('Health board wires tiles and refresh, keeps client-first order and discloses agent details', () => {
  assert.match(PAGE, /layout_header\('Health board'/);
  assert.match(PAGE, /render_noc_number_tiles\(\$k\)/);
  assert.match(PAGE, /id="noc-refresh"/);
  assert.match(PAGE, /assets\/js\/noc_refresh\.js/);
  assert.match(PAGE, /e\(\$al\['title'\]\)/);
  assert.match(PAGE, /e\(\$al\['summary'\]\)/);
  assert.match(PAGE, /e\(\$al\['age_label'\]\)/);
  assert.match(PAGE, /Reported detail<\/summary>[\s\S]*?e\(\$al\['message'\]\)/);
  const markers = ['render_noc_number_tiles($k)', '<h3>Clients</h3>', '<h3>Open alerts', '<h3>Fleet performance', '<h3>Busiest right now', '<summary>Agent details</summary>', '<h3>Agent versions', '<h3>Agent capabilities'];
  const positions = markers.map(marker => PAGE.indexOf(marker));
  assert.ok(positions.every((pos, i) => pos >= 0 && (i === 0 || pos > positions[i - 1])), 'board sections must follow the operational order');
  assert.match(PAGE, /<details class="card noc-agent-details">/);
  assert.match(PAGE, />I'm on it<\/button>/);
  assert.match(PAGE, /Mark resolved. and rule changes stay there/);
  assert.match(PAGE, /btn.textContent = 'Try again'/);
});


test('failed action state and page-local cache versions survive the board integration', () => {
  assert.match(PAGE, /btn.dataset.failed = 'true'/);
  assert.match(PAGE, /button.dataset.failed = 'true'/);
  assert.match(PAGE, /select.dataset.failed = 'true'/);
  assert.match(PAGE, /id="noc-refresh-status"[^>]*hidden>Auto-refresh paused/);
  assert.match(PAGE, /noc\.css\?v=[^\n]+-noc3/);
  assert.match(PAGE, /noc_refresh\.js\?v=[^\n]+-noc3/);
  assert.match(PAGE, /foreach \(\$snap\['clients'\] as \$c\)/);
});
