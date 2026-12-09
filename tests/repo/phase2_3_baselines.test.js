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
const { REPO_ROOT, screens } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/baseline.php');
const PAGE = readN('portal/public/baselines.php');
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
  // The page is the Unusual behaviour tab of Health board (D6): the row of tabs links it, on noc.php and on the
  // page itself, and the rail marks Health board while it is open.
  assert.match(RENDER, /'health' => \[\['Now', 'noc\.php'\], \['Unusual behaviour', 'baselines\.php'\]\]/, 'the Health board row must link the page');
  assert.match(readN('portal/public/noc.php'), /mp_tabs\('Health board', mp_tab_family\('health', \$user\), 'noc\.php'\)/, 'Health board must draw that row');
  assert.equal(screens().byFile['baselines.php'].lit, 'noc.php', 'the rail must mark Health board on the page');
});

test('the rollup reader passes the CANONICAL bucket enum value (regression: 2026-07-19)', () => {
  // agent_metric_rollup.bucket is ENUM('hour','day'). The page shipped passing 'hourly', which matches
  // ZERO rows in MySQL — no error, no warning, every device permanently "learning". The hermetic suite
  // proves the pure lib but cannot see a page's SQL parameter, so this literal is pinned here.
  assert.match(PAGE, /\$st->execute\(\['hour',/, "the profile query must bind bucket='hour'");
  assert.doesNotMatch(PAGE, /'hourly'/, "the invalid 'hourly' bucket value must never return");
});

test('baseline-driven ALERTING stays gated (renegotiated 2026-07-19: Phase 2.3 slice 2 wired it DEFAULT-OFF)', () => {
  // History: this guard originally pinned "unwired — a separate approval-gated slice". That slice
  // is now docs/PHASE_2_3_2_BASELINE_ALERTING.md: the DISPATCH CRON (and only the cron) consumes
  // the baseline libs behind the fail-closed `alerts.baseline` parse — absent = OFF =
  // byte-identical behaviour, and TURNING IT ON remains a founder-approved config release.
  // What must now hold instead:
  assert.ok(!/baseline_assess|baseline_stats|baseline\.php|baseline_alerts/.test(readN('portal/lib/alerts.php')),
    'the alert ENGINE lib must stay baseline-free — consumption lives in the cron only');
  const CRON = readN('portal/cron/alerts_dispatch.php');
  assert.match(CRON, /\$bcfg = mp_baseline_alert_config\(/,
    'the cron must derive the feature state from the single fail-closed parse');
  assert.match(CRON, /if \(\$bcfg !== null && \(\(int\)gmdate\('i', \$nowTs\) % 15\) === 0\) \{/,
    'the ENTIRE baseline sweep must sit inside the null-gate (absent config = no rollup row is ever read) and the 15-minute throttle');
  // The sweep must flow through the EXISTING engine primitives — no parallel alert writer.
  const sweep = CRON.slice(CRON.indexOf('1c) Baseline-anomaly sweep'), CRON.indexOf('2) Drain the delivery outbox'));
  assert.ok(sweep.length > 0, 'the 1c sweep section must exist between reminders and the outbox drain');
  const openLoop = sweep.slice(sweep.indexOf("foreach ($dec['open']"), sweep.indexOf('$sweepResolved ='));
  assert.match(openLoop, /maintenance_active_for_agent\([\s\S]*?\bmp_baseline_alert_open\(\$pdo, \$o, \$bcfg\['severity'\], \$now\)/,
    'after the maintenance check the cron must pass the decision to the tested baseline opener');
  const include = sweep.indexOf("'/../lib/baseline_repair.php'");
  assert.ok(include >= 0 && include < sweep.indexOf('mp_baseline_alert_open('), 'the cron loads the opener before using it');
  const repair = readN('portal/lib/baseline_repair.php');
  const open = repair.match(/^function mp_baseline_alert_open\([\s\S]*?^}/m)?.[0] ?? '';
  for (const primitive of ['mp_active_tenant_write(', 'alert_insert(', 'alert_enqueue(', 'alert_dependency_reason(', 'svc_notify_alert_event(']) {
    assert.ok(open.includes(primitive), `the baseline opener must route through ${primitive}`);
  }
  assert.ok(open.includes('alert_ignore_blocks_open(') && open.indexOf('alert_ignore_blocks_open(') < open.indexOf('alert_insert('),
    'a standing ignore is checked before opening a baseline incident');
  for (const primitive of ['mp_baseline_alert_decisions(', 'alert_enqueue(', 'mp_baseline_alert_resolve(',
                           'maintenance_active_for_agent(', 'alert_dependency_reason(']) {
    assert.ok(sweep.includes(primitive), `the sweep must route through ${primitive}`);
  }
  assert.ok(!/INSERT INTO alerts|UPDATE alerts/i.test(sweep + open),
    'the sweep must never write the alerts table directly — engine primitives only');
});

test('the hermetic baseline-ALERT suite passes (Phase 2.3 slice 2)', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/baseline_alerts_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the baseline-alert test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP baseline-alert test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 2\.3\.2 BASELINE-ALERT TESTS PASSED/, stdout);
});

test('the baseline-alert lib is pure and the sample config ships the feature OFF', () => {
  const BLIB = readN('portal/lib/baseline_alerts.php');
  const keys = readN('portal/lib/alert_rule_keys.php').trim();
  assert.match(keys, /^<\?php\s+declare\(strict_types=1\);\s+const MP_BASELINE_ALERT_PREFIX = 'baseline:';$/);
  const include = "require_once __DIR__.'/alert_rule_keys.php';";
  assert.ok(BLIB.includes(include));
  assert.match(readN('portal/lib/alerts.php'), /str_starts_with\(\$key,MP_BASELINE_ALERT_PREFIX\)/);
  const code = BLIB.replace(include, '').replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(code), 'lib/baseline_alerts.php must stay pure');
  for (const forbidden of [/INSERT\s/i, /UPDATE\s/i, /DELETE\s/i, /mp_job_insert\(/, /rt_dispatch/, /mail\(|webhook/i,
                           /alert_insert\(|alert_enqueue\(|alert_resolve\(/]) {
    assert.doesNotMatch(code, forbidden, `the baseline-alert lib must not ${forbidden} — decisions only`);
  }
  const SAMPLE = readN('portal/config/config.sample.php');
  assert.match(SAMPLE, /\/\/ 'baseline' => \['severity' => 'warning', 'metrics' => \['cpu', 'mem'\]\],/,
    "config.sample.php must document alerts.baseline COMMENTED OUT (absent = OFF is the shipped default)");
});

test('baselines.php states the alerting state TRUTHFULLY (from the fail-closed parse, read-only)', () => {
  assert.match(PAGE, /mp_baseline_alert_config\(/, 'the page must derive the state from the same parse the cron uses');
  assert.match(PAGE, /empty\(\$alertsCfg\['enabled'\]\)/, 'the master alerts gate must fold into the displayed state');
  assert.match(PAGE, /no <code>alerts\.baseline<\/code> configured/, 'the OFF branch must name the config key');
  assert.match(PAGE, /alerting<\/b> is <b>on<\/b>/, 'the ON branch must state it plainly');
});
