'use strict';
/**
 * Phase 1.4 — time-series telemetry: behavioural + wiring guard.
 *
 * Runs the hermetic resolver test (portal/tests/telemetry_test.php — pure, DB-free) in CI, and
 * statically pins that the cron and the history endpoint route through the shared resolver, that
 * the long ranges finally READ the previously write-only rollup tables, and that the retention
 * inversion guard and the Mission-Control presence-write path are preserved.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const LIB = readN('portal/lib/telemetry.php');
const CRON = readN('portal/cron/metrics_rollup.php');
const HIST = readN('portal/public/metrics_history.php');
const SNAP = readN('portal/public/api/svc/metrics_snapshot.php');

const PHP_TEST_REL = 'portal/tests/telemetry_test.php';

test('the hermetic telemetry resolver suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 1.4 test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP telemetry test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 1\.4 TELEMETRY TESTS PASSED/, stdout);
});

test('lib/telemetry.php exposes the pure resolvers', () => {
  for (const fn of ['function telemetry_retention(', 'function telemetry_retention_is_sane(',
                    'function telemetry_prune_cutoffs(', 'function telemetry_source_for_range(',
                    'function telemetry_ranges(']) {
    assert.ok(LIB.includes(fn), `telemetry.php must define ${fn})`);
  }
  assert.ok(!/\bdb\(\)|require.*bootstrap/.test(LIB), 'the resolver must stay pure (no DB / no bootstrap)');
});

test('the rollup cron routes retention + cutoffs through the shared resolver', () => {
  assert.match(CRON, /require_once __DIR__ \. '\/\.\.\/lib\/telemetry\.php'/, 'cron must require the resolver');
  assert.match(CRON, /telemetry_retention\(cfg\('telemetry', \[\]\)\)/, 'retention windows come from the resolver');
  assert.match(CRON, /telemetry_retention_is_sane\(\$retention\)/, 'the inversion guard is the resolver predicate');
  assert.match(CRON, /telemetry_prune_cutoffs\(\$now, cfg\('telemetry', \[\]\)\)/, 'prune cutoffs come from the resolver');
  // The inversion guard must still refuse (fail closed) so no aggregate is pruned before its feeder.
  assert.match(CRON, /if \(!telemetry_retention_is_sane\(\$retention\)\)[\s\S]{0,200}exit\(1\)/,
    'an inverted retention config must still refuse to run');
  // A non-destructive dry-run must exist (prove bounds before enabling deletes) and must COUNT, not DELETE.
  assert.match(CRON, /\$dryRun/, 'a dry-run mode must exist');
  assert.match(CRON, /if \(\$dryRun\)[\s\S]{0,400}SELECT COUNT\(\*\) FROM agent_metric_samples/,
    'dry-run must COUNT (never DELETE) the raw tier');
});

test('the history endpoint consumes the rollup tables for the long ranges', () => {
  assert.match(HIST, /require_once __DIR__ \. '\/\.\.\/lib\/telemetry\.php'/, 'history must require the resolver');
  assert.match(HIST, /telemetry_source_for_range\(\$range\)/, 'the range→source decision is the resolver');
  // The long ranges must actually SELECT from the rollup table (previously it had zero readers).
  assert.match(HIST, /FROM agent_metric_rollup\b/, 'the rollup branch must read agent_metric_rollup');
  assert.match(HIST, /bucket = \? AND bucket_at >= \?/, 'the rollup read is keyed by bucket + bucket_at');
  // The raw branch must remain for the short ranges.
  assert.match(HIST, /FROM agent_metric_samples\b/, 'the raw branch must remain for short ranges');
  assert.match(HIST, /if \(\$src\['source'\] === 'rollup'\)/, 'the source decides which table is read');
});

test('the Mission-Control presence-write path is untouched', () => {
  // MC reads none of the metric tables, but it DOES depend on the single presence writer. This slice
  // must not have altered how metrics_snapshot.php writes presence / last_seen_at / agent_metrics_latest.
  assert.match(SNAP, /INSERT INTO agent_metrics_latest/, 'the latest-snapshot upsert must remain');
  // Pin the ACTUAL online presence writer statement (not a comment): the single MC-relied-upon
  // presence/last_seen_at write. (Quotes are backslash-escaped inside the PHP single-quoted SQL.)
  assert.match(SNAP, /UPDATE agents SET last_seen_at=NOW\(\)[^\n]*presence=\\'online\\'/, 'the online presence write must remain');
  assert.match(SNAP, /UPDATE agents SET presence=\\'offline\\'/, 'the offline presence write must remain');
  assert.match(SNAP, /require_service\(\)/, 'the snapshot endpoint stays service-signed');
});

test('snapshot sorts numeric agent IDs before retrying the whole transaction', () => {
  const code = SNAP.replace(/\/\/[^\n]*/g, '');
  const attempts = code.indexOf('for ($attempt = 1; $attempt <= $maxAttempts; $attempt++)');
  const begin = code.indexOf('$pdo->beginTransaction()');
  const items = code.indexOf('foreach ($items as $it)');
  const commit = code.indexOf('$pdo->commit()');
  assert.ok(attempts >= 0 && attempts < begin && begin < items && items < commit,
    'each of at most three attempts must enclose the full item loop and commit');
  const setup = code.slice(0, attempts);
  assert.match(setup, /\$maxAttempts = 3;/);
  assert.match(setup, /usort\(\$items,[^;]*\(int\)\$a\['agent_id'\] <=> \(int\)\$b\['agent_id'\]/);
  assert.match(setup, /\$e->getCode\(\) === '40001'/);
  assert.match(setup, /\$e->errorInfo\[0\] \?\? null\) === '40001'/);
  assert.match(setup, /\$e->errorInfo\[1\] \?\? 0\) === 1213/);
  const reset = code.slice(attempts, begin).replace(/\s+/g, ' ');
  for (const init of ['$updated = 0;', '$skipped = 0;', '$denied = [];', '$tenantByAgent = [];',
    '$histRows = [];', "$sampledAt = gmdate('Y-m-d H:i:s');"]) {
    assert.ok(reset.includes(init), 'each attempt must reset ' + init);
  }
  assert.match(code.slice(items, commit), /catch \(Throwable \$e\) \{\s*if \(\$isBatchRollback\(\$e\)\) throw \$e;\s*\$skipped\+\+;/,
    'a per-item catch must rethrow a transaction rollback before counting a skip');
  assert.match(code.slice(commit), /\$pdo->commit\(\);\s*break;\s*\} catch \(Throwable \$e\) \{\s*\$retry = \$attempt < \$maxAttempts && \$isBatchRollback\(\$e\)/,
    'commit must be inside the same retry boundary as the item writes');
});

test('visible telemetry uses real WSS readings, ages them without invented samples, and releases on hide', async () => {
  const vm = require('node:vm');
  const app = readN('portal/public/assets/js/app.js');
  const start = app.indexOf('  function fmtPct('), end = app.indexOf('  // ── Phase 5.3 UI redesign');
  assert.ok(start > 0 && end > start);
  const elements = new Map(), events = {}, windowEvents = {}, requests = [], sockets = [], intervals = [];
  const element = (key) => {
    if (!elements.has(key)) {
      const classes = new Set();
      elements.set(key, { textContent: '', innerHTML: '', style: {}, hidden: false, setAttribute() {},
        classList: { toggle(name, on) { if (on) classes.add(name); else classes.delete(name); }, contains: (name) => classes.has(name) } });
    }
    return elements.get(key);
  };
  const box = { getAttribute: (k) => k === 'data-agent-live' ? '42' : '60', getClientRects: () => [{}], querySelector: element };
  const document = { hidden: false, querySelector: (q) => q === '[data-agent-live]' ? box : null,
    addEventListener: (name, handler) => { events[name] = handler; } };
  let now = 100000, aborts = 0;
  class Clock extends Date { static now() { return now; } }
  class Socket {
    constructor(url, protocol) { this.url = url; this.protocol = protocol; this.messages = []; sockets.push(this); }
    send(value) { this.messages.push(JSON.parse(value)); }
    close() { this.closed = true; if (this.onclose) this.onclose({ code: 1000, reason: '' }); }
  }
  const window = { crypto: require('node:crypto').webcrypto, WebSocket: Socket,
    addEventListener: (name, handler) => { windowEvents[name] = handler; } };
  const initial = { ok: true, source: 'realtime', online: true, cpu: 10, mem: 20, disk_c: 30,
    sampled_age_secs: 0, received_at: 100, sampled_at: 90, metrics_interval: 2, stale: false,
    rates: { net_up_kbps: null }, stream: { url: 'wss://example.test/agent?view=metrics', ticket: 'private-ticket' } };
  vm.runInNewContext('(function(){' + app.slice(start, end) + '})();', {
    window, document, Date: Clock, Uint8Array, WebSocket: Socket,
    AbortController: class { constructor() { this.signal = {}; } abort() { aborts++; } },
    fetch: (url) => { requests.push(url); return Promise.resolve({ status: 200, json: () => Promise.resolve(initial) }); },
    setInterval: (fn) => { intervals.push(fn); return intervals.length; }, clearInterval() {},
    setTimeout: () => 1, clearTimeout() {},
  });
  await new Promise((r) => setImmediate(r));
  assert.equal(sockets.length, 1); assert.equal(sockets[0].url.includes('private-ticket'), false);
  sockets[0].onopen(); assert.equal(sockets[0].messages[0].d.ticket, 'private-ticket');
  sockets[0].onmessage({ data: JSON.stringify({ t: 'metrics_view', d: { online: true, cpu: 42, mem: 80, disk_c: 96,
    received_at: 100, sampled_at: 91, server_time: 100, metrics_interval: 2,
    series: [{ k: 'disk_read_bps', i: '', v: 2048 }, { k: 'net_down_kbps', i: '', v: 1500 }] } }) });
  assert.equal(element('[data-metric="cpu"]').textContent, '42');
  assert.equal(element('[data-rate="disk_read_bps"]').textContent, '2.0 KiB/s');
  assert.equal(element('[data-rate="net_down_kbps"]').textContent, '1.5 Mbps');
  assert.equal(element('[data-rate="net_up_kbps"]').textContent, 'Not reported', 'a rate with no reading says "Not reported", as every other tile does');
  // The bar's colour follows how full it is: calm below 75%, amber from 75%, red from 90%.
  const level = (key) => ['is-high', 'is-full'].filter((name) => element('[data-bar="' + key + '"]').classList.contains(name)).join(' ');
  assert.equal(level('cpu'), '', '42% is calm');
  assert.equal(level('mem'), 'is-high', '80% is amber');
  assert.equal(level('disk_c'), 'is-full', '96% is red');
  assert.equal(element('[data-bar="disk_c"]').style.width, '96%');
  const spark = element('[data-spark="cpu"]').innerHTML;
  now += 20000; intervals[0]();
  assert.match(element('[data-live-fresh]').textContent, /Stale/);
  assert.equal(element('[data-spark="cpu"]').innerHTML, spark, 'aging never adds a sample');
  sockets[0].onmessage({ data: JSON.stringify({ t: 'metrics_view', d: { online: true, cpu: 60,
    received_at: 120, sampled_at: 999999, server_time: 120, sample_duration_ms: 20000, metrics_interval: 2 } }) });
  assert.match(element('[data-live-fresh]').textContent, /Stale/, 'slow collection is stale even when just received');
  assert.equal(element('[data-spark="cpu"]').innerHTML, spark, 'a slow frame does not add a fresh sparkline point');
  document.hidden = true; events.visibilitychange();
  assert.equal(sockets[0].closed, true); assert.ok(requests.some((url) => url.includes('watch=0')));
  const before = requests.length; intervals[0](); assert.equal(requests.length, before, 'hidden views do no ongoing work');
  windowEvents.pagehide(); assert.equal(aborts, 0, 'completed requests need no abort');
});
