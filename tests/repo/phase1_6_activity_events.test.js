'use strict';
/**
 * Phase 1.6 — unified activity-event model: behavioural + wiring guard.
 *
 * Runs the hermetic mapper test (portal/tests/activity_events_test.php — pure, DB-free) in CI, and
 * statically pins that the timeline now consumes the shared normalization lib (the "one event
 * model") while keeping its leak-safe SELECT boundary and auth intact.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const LIB = readN('portal/lib/activity_events.php');
const TL = readN('portal/public/agent_timeline.php');

const PHP_TEST_REL = 'portal/tests/activity_events_test.php';

test('the hermetic activity-event mapper suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 1.6 test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP activity-event test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 1\.6 ACTIVITY-EVENT TESTS PASSED/, stdout);
});

test('lib/activity_events.php is the one pure event model', () => {
  for (const fn of ['function mp_event_from_job(', 'function mp_event_from_alert(',
                    'function mp_event_from_automation_run(', 'function mp_event_from_audit(',
                    'function mp_events_merge(', 'function mp_event_public(',
                    'function mp_event_cursor_parse(']) {
    assert.ok(LIB.includes(fn), `activity_events.php must define ${fn})`);
  }
  assert.ok(!/\bdb\(\)|require.*bootstrap/.test(LIB), 'the event lib must stay pure (no DB / no bootstrap)');
  // Fail-closed leak posture: the audit mapper parses a token but must never assign the raw detail out.
  assert.ok(!/'detail' => \$raw\b/.test(LIB), 'the audit mapper must never emit the raw detail verbatim');
});

test('the timeline consumes the shared lib and keeps its leak-safe boundary', () => {
  assert.match(TL, /require_once __DIR__ \. '\/\.\.\/lib\/activity_events\.php'/, 'timeline must require the event lib');
  for (const call of ['mp_event_from_job($r)', 'mp_event_from_alert($r)', 'mp_event_from_automation_run($r)',
                      'mp_event_from_audit($r)', 'mp_events_merge($events)', "array_map('mp_event_public'"]) {
    assert.ok(TL.includes(call), `timeline must delegate to ${call}`);
  }
  // The inline mapping/merge must be GONE (so the tested lib is the only mapper — no drift).
  assert.ok(!/\$JOB_LABEL = \[/.test(TL), 'the inline JOB_LABEL map must be gone (moved to the lib)');
  assert.ok(!/usort\(\$events/.test(TL), 'the inline merge sort must be gone (moved to the lib)');
  // Leak boundary: the SELECTs must still be explicit safe columns — never payload/output/raw ip.
  assert.ok(!/\bj\.payload\b|\bj\.output\b|a\.ip\b/.test(TL), 'the timeline SELECTs must never fetch payload/output/ip');
  // Auth unchanged (also pinned unconditionally by the workspace guard).
  assert.match(TL, /json_err\('Unauthorized', 401\)/, 'session auth preserved');
  assert.match(TL, /in_array\(\$u\['role'\] \?\? '', \['admin', 'tech'\], true\)/, 'internal-role gating preserved');
  assert.match(TL, /json_err\('Not found', 404\)/, '404 for missing/archived preserved');
});
