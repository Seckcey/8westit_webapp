'use strict';
/**
 * Phase 2.3 slice — dynamic baselines guard.
 *
 * Runs the hermetic baseline suite (portal/tests/baseline_test.php — pure, DB-free) in CI, and
 * statically pins the slice's safety posture: the baseline lib is pure and DETECTION-ONLY (it can
 * never raise an alert, write, or dispatch), the review page is read-only, the honesty floors
 * (minimum history, σ floor, absolute-deviation floor) stay present, and the "no alerting" promise
 * is stated wherever an operator will read it.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/baseline.php');
const PAGE = readN('portal/public/baselines.php');
const DOC = readN('docs/contracts/CONTROL_PLANE_API_V1.md');
const RENDER = readN('portal/lib/render.php');

test('the hermetic baseline suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/baseline_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the baseline test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP baseline test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 2\.3 BASELINE TESTS PASSED/, stdout);
});

test('lib/baseline.php is pure, detection-only, and keeps its honesty floors', () => {
  const code = LIB.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(code), 'the baseline lib must stay pure');
  for (const fn of ['function baseline_stats(array $rows): array',
                    'function baseline_assess(array $stats, array $recent, int $hod): array']) {
    assert.ok(LIB.includes(fn), `must define ${fn}`);
  }
  // The honesty floors are load-bearing constants — renaming/removing them needs a re-review.
  for (const c of ['MP_BASELINE_MIN_POINTS', 'MP_BASELINE_STD_FLOOR', 'MP_BASELINE_ANOM_ABS', 'MP_BASELINE_ELEV_ABS']) {
    assert.ok(LIB.includes(`const ${c}`), `the ${c} floor must stay`);
  }
  // Detection-only: nothing in the lib may write, alert, or dispatch.
  for (const forbidden of [/INSERT\s/i, /UPDATE\s/i, /DELETE\s/i, /alert_open|alerts_dispatch|alert_raise/i,
                           /mp_job_insert\(/, /rt_dispatch/, /mail\(|webhook/i]) {
    assert.doesNotMatch(LIB, forbidden, `the baseline lib must not ${forbidden} — detection only`);
  }
});

test('baselines.php is a read-only session page folding through the pure lib', () => {
  assert.match(PAGE, /require_login\(\)/, 'session page');
  assert.match(PAGE, /baseline_stats\(\$profileRows\)/, 'must fold through baseline_stats');
  assert.match(PAGE, /baseline_assess\(\$stats, \$recent,/, 'must fold through baseline_assess');
  for (const forbidden of [/REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
                           /INSERT\s/i, /UPDATE\s/i, /DELETE\s/i, /mp_job_insert\(/, /audit\(/]) {
    assert.doesNotMatch(PAGE, forbidden, `baselines.php must not ${forbidden} — this slice only reads`);
  }
  assert.match(PAGE, /raises no alert/i, 'the no-alerting promise must be stated on the page');
  assert.match(PAGE, /cannot tell/i, 'the empty/no-data ambiguity must be stated');
  assert.match(DOC, /\| `baselines\.php` \| session-page \|/, 'the API contract must inventory the page');
  assert.match(RENDER, /mp_nav_link\('baselines\.php'/, 'the nav must link the page');
});

test('the rollup reader passes the CANONICAL bucket enum value (regression: 2026-07-19)', () => {
  // agent_metric_rollup.bucket is ENUM('hour','day'). The page shipped passing 'hourly', which matches
  // ZERO rows in MySQL — no error, no warning, every device permanently "learning". The hermetic suite
  // proves the pure lib but cannot see a page's SQL parameter, so this literal is pinned here.
  assert.match(PAGE, /\$st->execute\(\['hour',/, "the profile query must bind bucket='hour'");
  assert.doesNotMatch(PAGE, /'hourly'/, "the invalid 'hourly' bucket value must never return");
});

test('baseline-driven ALERTING stays unwired (a separate approval-gated slice)', () => {
  // The alerting engine must not consume the baseline lib yet — wiring it in changes what pages
  // operators get paged for, which is a founder-approved release, not a refactor.
  for (const rel of ['portal/lib/alerts.php', 'portal/cron/alerts_dispatch.php']) {
    if (!fs.existsSync(path.join(REPO_ROOT, rel))) continue;
    assert.ok(!/baseline_assess|baseline_stats|baseline\.php/.test(readN(rel)),
      `${rel} must not consume the baseline lib without an approved activation slice`);
  }
});
