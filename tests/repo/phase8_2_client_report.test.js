'use strict';
/**
 * Phase 8.2 slice — per-client executive report guard.
 *
 * Runs the hermetic report suite (portal/tests/client_report_test.php — pure, DB-free) in CI, and
 * statically pins the slice's safety posture: the report lib is pure with fail-closed cross-client
 * isolation, the page is READ-ONLY (no POST handling, no writes, no execution surface), the rollup
 * reader binds the CANONICAL bucket/metric literals (the bug class the baselines page shipped),
 * and the honest-ambiguity language survives. This is an INTERNAL OPERATOR page: Safeharbor owns
 * customer portal/report delivery, while Milepost contributes tenant/asset/telemetry context only.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/client_report.php');
const PAGE = readN('portal/public/client_report.php');
/** Comment-stripped view, for pins about what the CODE does rather than what a comment mentions. */
const PAGE_CODE = PAGE.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');
const NOC = readN('portal/public/noc.php');
const DOC = readN('docs/contracts/CONTROL_PLANE_API_V1.md');

test('the hermetic client-report suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/client_report_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the client-report test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP client-report test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 8\.2 CLIENT REPORT TESTS PASSED/, stdout);
});

test('lib/client_report.php is pure, isolation is documented, and the page consumes it', () => {
  assert.ok(LIB.includes('function mp_client_report(array $client, array $agents, array $alerts, array $patchFleet, array $coverage, array $opts = []): array'),
    'the report signature is the tested contract');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(LIB.replace(/\/\*[\s\S]*?\*\//g, '')),
    'lib/client_report.php must stay pure (no db()/cfg()/requires) so the hermetic suite proves it');
  assert.match(LIB, /CROSS-CLIENT ISOLATION/, 'the fail-closed isolation rule must stay documented');
  assert.match(LIB, /AMBIGUOUS/, 'the empty-vs-unavailable ambiguity must stay documented');
  assert.match(LIB, /NOT uptime/i, 'coverage must stay documented as presence, not uptime');
  assert.match(PAGE, /mp_client_report\(/, 'the page must fold through the pure report fn');
});

test('the report surfaces are READ-ONLY: no POST handling, no writes, no execution', () => {
  for (const [name, src] of [['client_report.php', PAGE], ['lib/client_report.php', LIB]]) {
    for (const forbidden of [
      /REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
      /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i,
      /mp_job_insert\(/, /mp_job_dispatch_rt\(/, /script_run_on_agent\(/, /rt_dispatch/, /audit\(/,
    ]) {
      assert.doesNotMatch(src, forbidden, `${name} must not match ${forbidden} — this slice only reads`);
    }
  }
  assert.ok(!/\.innerHTML\s*=/.test(PAGE), 'no innerHTML assignment — DOM stays server-rendered/textContent');
});

test('auth + routing match the documented class, with the neutral-404 posture', () => {
  assert.match(PAGE, /enforce_https\(\)/, 'https enforced');
  assert.match(PAGE, /require_login\(\)/, 'client_report.php must be a session page');
  // 2026-08-06: this pinned client_dashboard_requested_id(), which enforces the DASHBOARD contract
  // of exactly ONE query parameter — so every range link the page renders returned null and showed
  // the neutral "unavailable" panel. The guard passed anyway because it only checked the call was
  // PRESENT, never that a rendered link resolved. It now pins the report-route helper, which keeps
  // the same anti-smuggling posture (raw query must equal a canonical shape) while permitting the
  // one documented `range` parameter.
  assert.match(PAGE, /mp_client_report_request\(/, 'id+range parsing must reuse the hardened canonical-route helper');
  // Comment-stripped: the pin is that the CODE does not call it. The docblock above the parse
  // deliberately NAMES the old helper so the next reader learns why it was wrong.
  assert.doesNotMatch(PAGE_CODE, /client_dashboard_requested_id\(/,
    'the single-parameter dashboard contract must NOT be used here — it rejects every range link');
  assert.match(PAGE, /http_response_code\(404\)/, 'unknown/invalid clients must 404 neutrally');
  assert.match(DOC, /\| `client_report\.php` \| session-page \|/, 'client_report.php must be in the API contract');
});

test('the rollup reader binds the CANONICAL literals (regression class: baselines bucket bug)', () => {
  assert.match(PAGE, /bucket = 'hour' AND metric_key = 'cpu'/,
    "the coverage query must bind bucket='hour' + metric_key='cpu' — the canonical values the resolver uses");
  assert.doesNotMatch(PAGE, /'hourly'/, 'the invalid plural bucket value must never appear');
});

test('the range input is a strict whitelist and the period maths go through the pure lib', () => {
  // ONE source of truth: the pills are rendered FROM the same constant the parser whitelists
  // against, so a range can never be advertised as a link the parser then rejects.
  assert.match(PAGE, /const MP_CLIENT_REPORT_RANGES = \[7, 30, 90\];/, 'the canonical ranges must be one pinned constant');
  assert.match(PAGE, /foreach \(MP_CLIENT_REPORT_RANGES as \$d\)/, 'the range pills must be rendered FROM that constant, never hand-listed');
  assert.match(PAGE, /mp_client_report_request\(\$_GET, \$rawQuery, MP_CLIENT_REPORT_RANGES,/,
    'the parser must whitelist against that SAME constant — otherwise links and parser can drift');
  assert.ok(!/\(int\)\s*\$_GET\['range'\]/.test(PAGE), 'the raw range must never be cast straight into SQL windows');
});

test('honest-ambiguity language survives on every empty state', () => {
  assert.match(PAGE, /cannot tell/i, 'empty states must state the ambiguity');
  assert.match(PAGE, /not proof of health|never proof of health/i, 'an empty report must never read as healthy');
  assert.match(PAGE, /not proof of\s+downtime/i, 'missing telemetry must never read as downtime');
  assert.match(PAGE, /not uptime/i, 'the coverage-is-not-uptime footnote must be on the page');
  assert.match(PAGE, /unavailable is not the same as compliant/i, 'patch-off must never read as compliant');
});

test('the NOC links each client to its report (read-only affordance)', () => {
  assert.match(NOC, /client_report\.php\?id=/, 'noc.php must link client reports');
});
