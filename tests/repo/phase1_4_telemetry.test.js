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
