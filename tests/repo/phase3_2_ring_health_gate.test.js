'use strict';
/**
 * Phase 3.2 slice — health-gated ring promotion guard.
 *
 * Runs the hermetic gate suite (portal/tests/patch_health_gate_test.php — pure, DB-FREE) in CI,
 * and statically pins the safety posture: DEFAULT OFF (gated on a fail-closed parsed config), the
 * gate can only HOLD a promotion at the single ring-advance point (never halt, never mutate,
 * never touch targets/jobs), the max_failure_pct auto-halt is untouched, and the sample config
 * ships the example commented out.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/patch_health_gate.php');
const CRON = readN('portal/cron/patch_rollout.php');
const SAMPLE = readN('portal/config/config.sample.php');

test('the hermetic health-gate suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/patch_health_gate_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the health-gate test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP health-gate test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 3\.2 HEALTH-GATE TESTS PASSED/, stdout);
});

test('lib/patch_health_gate.php is pure and decision-only', () => {
  const code = LIB.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(code), 'the gate lib must stay pure');
  assert.ok(LIB.includes('function mp_ring_gate_config(array $patchCfg): ?array'), 'config parser present');
  assert.ok(LIB.includes('function mp_ring_gate_verdict(array $gcfg, array $severities): array'), 'verdict present');
  for (const forbidden of [/INSERT\s/i, /UPDATE\s/i, /DELETE\s/i, /mp_job_insert\(/]) {
    assert.doesNotMatch(LIB, forbidden, `the gate lib must not ${forbidden} — decisions only`);
  }
});

test('the cron gate is default-off, hold-only, and placed at the single advance point', () => {
  assert.match(CRON, /\$gcfg = mp_ring_gate_config\(cfg\('patch', \[\]\)\)/, 'the cron must parse config through the pure lib');
  assert.match(CRON, /if \(\$gcfg !== null && \$total > 0\) \{/, 'the gate must be config-gated (absent = byte-identical)');
  assert.match(CRON, /promotion HELD by health gate/, 'a held promotion must be logged honestly');
  // Hold-only: the gate block must contain no writes — it reads severities and returns.
  const gateBlock = CRON.slice(CRON.indexOf('mp_ring_gate_config'), CRON.indexOf('promotion HELD'));
  for (const forbidden of [/UPDATE\s/i, /INSERT\s/i, /DELETE\s/i, /status='halted'/]) {
    assert.doesNotMatch(gateBlock, forbidden, 'the gate may only HOLD — it must not write or halt');
  }
  // The existing auto-halt is untouched.
  assert.match(CRON, /SET status='halted' WHERE id=\?/, 'the max_failure_pct auto-halt must survive');
  assert.match(CRON, /al\.status IN \('open','acked'\)/, 'the gate must consider ACTIVE alerts (open + acked)');
});

test('the sample config ships the gate OFF (commented example only)', () => {
  assert.match(SAMPLE, /'rollout_health_gate' =>/, 'the sample must document the gate');
  const line = SAMPLE.split('\n').find((l) => l.includes("'rollout_health_gate' =>"));
  assert.ok(line && /^\s*\/\//.test(line), 'the gate example must be COMMENTED OUT — absent = OFF is the shipped default');
});
