'use strict';
/**
 * Phase 2.4 slice — NOC dashboard guard.
 *
 * Runs the hermetic snapshot suite (portal/tests/noc_test.php — pure, DB-free) in CI, and
 * statically pins the slice's safety posture: the NOC page and its fleet-data endpoint are
 * READ-ONLY (no POST handling, no writes, no execution/activation surface), auth follows the
 * documented classes, the shared chart reuse is real (src override, not a forked renderer), and
 * the honest-ambiguity language survives.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/noc.php');
const PAGE = readN('portal/public/noc.php');
const DATA = readN('portal/public/noc_data.php');
const RENDER = readN('portal/lib/render.php');
const APPJS = readN('portal/public/assets/js/app.js');
const DOC = readN('docs/contracts/CONTROL_PLANE_API_V1.md');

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
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(LIB.replace(/\/\*[\s\S]*?\*\//g, '')),
    'lib/noc.php must stay pure (no db()/cfg()/requires) so the hermetic suite proves it');
  assert.match(PAGE, /noc_snapshot\(\$agents, \$alerts, \$patchFleet, \$patchOn\)/, 'the page must fold through the pure snapshot');
});

test('the NOC surfaces are READ-ONLY: no POST handling, no writes, no execution', () => {
  for (const [name, src] of [['noc.php', PAGE], ['noc_data.php', DATA], ['lib/noc.php', LIB]]) {
    for (const forbidden of [
      /REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
      // SQL-shaped write verbs only — page prose may legitimately say "auto-update" etc.
      /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i,
      /mp_job_insert\(/, /script_run_on_agent\(/, /rt_dispatch/, /set_enabled/, /audit\(/,
    ]) {
      assert.doesNotMatch(src, forbidden, `${name} must not match ${forbidden} — this slice only reads`);
    }
  }
});

test('auth matches the documented classes (page: session; data: session-json-read)', () => {
  assert.match(PAGE, /require_login\(\)/, 'noc.php must be a session page');
  assert.match(DATA, /if \(!current_user\(\)\) json_err\('Unauthorized', 401\)/, 'noc_data.php must use the session-JSON 401 pattern');
  assert.match(DATA, /telemetry_source_for_range\(/, 'ranges must go through the shared whitelisting resolver');
  // The control-plane contract inventories both.
  assert.match(DOC, /\| `noc\.php` \| session-page \|/, 'noc.php must be in the API contract');
  assert.match(DOC, /\| `noc_data\.php` \| session-json-read \|/, 'noc_data.php must be in the API contract');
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
  assert.match(RENDER, /mp_nav_link\('noc\.php'/, 'render.php nav must link the NOC');
  assert.match(PAGE, /cannot tell/i, 'the empty/ambiguity honesty must be stated on the page');
  assert.match(LIB, /AMBIGUOUS/i, 'the lib must document the empty-vs-unavailable ambiguity');
});
