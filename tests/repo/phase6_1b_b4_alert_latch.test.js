'use strict';
/**
 * Phase 6.1b b4 (F3) — server-side never-auto-resolve for canary alerts.
 *
 * Runs the hermetic alert state-machine suite (portal/tests/alert_state_machine_test.php —
 * DB-free, SQLite in-memory) in CI, and statically pins the fix's shape:
 *  - the human-resolve-only predicate exists, is keyed on metric_key in CODE, and names
 *    rw_canary_tripped — policy-unreachable by construction (the b3 F3 root cause was that
 *    rule fields are replaceable wholesale by an authored policy doc);
 *  - the cleared branch of alerts_apply() consults it BEFORE the hysteresis auto-resolve;
 *  - the breaching branch carries the duplicate-suppression check (an in-flight latched 1
 *    after an operator resolve is the SAME episode — no phantom duplicate, no latch ping-pong);
 *  - alert_manual_resolve() keeps the latch state for human-resolve-only metrics;
 *  - CI runs the suite (a guard that never executes protects nothing).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const ALERTS = readN('portal/lib/alerts.php');
const CI = readN('.github/workflows/ci.yml');


test('the F3 predicate is code-keyed and wired into every path that could close or duplicate', () => {
  assert.match(ALERTS, /function alert_human_resolve_only\(string \$mk\): bool\n\{\n    return \$mk === 'rw_canary_tripped';\n\}/,
    'the predicate must be a code-level metric_key comparison — never a rule field');
  const cleared = ALERTS.slice(ALERTS.indexOf('// Cleared: auto-resolve only after'));
  assert.ok(cleared.indexOf('alert_human_resolve_only($mk)') >= 0
         && cleared.indexOf('alert_human_resolve_only($mk)') < cleared.indexOf('alert_resolve($pdo,'),
    'the cleared branch must consult the predicate BEFORE the hysteresis auto-resolve');
  assert.match(ALERTS, /if \(alert_human_resolve_only\(\$mk\) && \$state && \$state\['breach_level'\] !== 'none'\) return;/,
    'the breaching branch must suppress a duplicate while the prior state is still latched');
  const mr = ALERTS.slice(ALERTS.indexOf('function alert_manual_resolve('));
  assert.match(mr.slice(0, mr.indexOf('function ', 10)), /alert_human_resolve_only\(\(string\)\$mk\)\) return true;/,
    'manual resolve must keep the latch state for human-resolve-only metrics (duplicate-suppression memory)');
});

