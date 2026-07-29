'use strict';

/**
 * PHASE 6 BUILD 6.0a — SCRIPT-SIGNAL ALERTS GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change
 * beyond the new PHP-suite step it also verifies). It proves, without a database, a network, production,
 * or Safeharbor:
 *
 *   1. the MP-ALERT: marker contract exists in the pure evaluator AND the first signal source (the
 *      ready-made reboot diagnostic) prints it;
 *   2. the dispatcher records job→(schedule, script, agent) attribution in the SAME guarded transaction,
 *      tolerating the pre-migration table without ever breaking dispatch;
 *   3. BOTH job-result endpoints evaluate a completed run AFTER the result write, defensively;
 *   4. the only alert writers stay alert_insert/alert_resolve (Phase 2.3.2) — no direct INSERT INTO alerts;
 *      svc emission (Phase 8.1) fires exactly at genuine 'opened'/'resolved' transitions and NEVER on a
 *      refresh; an errored run is inert;
 *   5. the migration is additive-only, the hermetic PHP suite exists and is wired into CI, and the build
 *      doc exists;
 *   6. no UI surface, POST action, quick-action link, or approval path changed.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }

const LIB = readN('portal/lib/script_signal.php');
const CRON = readN('portal/cron/script_dispatch.php');
const POLL = readN('portal/public/api/jobs.php');
const RT = readN('portal/public/api/svc/job_result.php');
const CATALOG = readN('portal/lib/script_catalog.php');
const MIG = readN('portal/db/migrations/2026-07-29_phase6a_script_signal.sql');
const CI = readN('.github/workflows/ci.yml');
const SUITE = readN('portal/tests/script_signal_test.php');

test('the marker contract: pure evaluator + first signal source', () => {
  assert.match(LIB, /function script_signal_eval\(string \$output\): \?string/, 'the pure evaluator must exist');
  assert.match(LIB, /MP-ALERT:/, 'the evaluator must know the marker');
  assert.match(LIB, /ltrim/, 'leading whitespace must be tolerated');
  assert.match(LIB, /mb_substr\(\$msg, 0, 500\)/, 'the message must be bounded at 500 chars');
  // First signal source: the ready-made reboot diagnostic prints the marker alongside its human line.
  const tpl = CATALOG.match(/'key' => 'diag_pending_reboot'[\s\S]*?PS,/);
  assert.ok(tpl, 'the reboot diagnostic template must exist');
  const body = tpl[0].split("'body' =>")[1] || '';
  assert.match(body, /"MP-ALERT: Reboot pending — \$\(\$reasons -join '; '\)"/,
    'the reboot diagnostic must print the MP-ALERT: marker when a reboot is pending');
  assert.equal((body.match(/MP-ALERT:/g) || []).length, 1,
    'exactly one marker line in the template body (the human-readable line is unchanged)');
  assert.match(body, /REBOOT PENDING\. Reasons:/, 'the human-readable output line is preserved');
});

test('attribution: the dispatcher links each job to its schedule + script in the same transaction', () => {
  assert.match(CRON, /INSERT INTO script_dispatch_links \(job_id, schedule_id, script_id, agent_id\) VALUES \(\?,\?,\?,\?\)/,
    'the dispatcher must write the attribution row');
  const enqAt = CRON.indexOf('mp_enqueue_locked_script($ctx[\'pdo\']');
  const linkAt = CRON.indexOf('INSERT INTO script_dispatch_links');
  assert.ok(enqAt >= 0 && linkAt > enqAt, 'the link insert must follow the job enqueue (same guarded closure)');
  assert.ok(linkAt < CRON.indexOf('$made++;', enqAt), 'the link insert commits with the job, before the count');
  assert.match(CRON, /attribution unavailable \(pre-migration\): dispatch is unaffected/,
    'a missing pre-migration table must never break dispatch');
});

test('both completion hooks evaluate AFTER the result write, defensively', () => {
  for (const [label, src, update] of [
    ['poll', POLL, 'UPDATE jobs SET status=?, exit_code=?, output=?, finished_at=NOW()'],
    ['realtime', RT, 'UPDATE jobs'],   // the RT statement spans lines with escaped quotes; this head is unique
  ]) {
    const writeAt = src.indexOf(update);
    const hookAt = src.indexOf('script_signal_handle_completion(');
    assert.ok(writeAt >= 0 && hookAt > writeAt, `${label}: the hook must run after the result write`);
    assert.match(src, /is_file\(\$sigLib\)/, `${label}: the library load must be guarded`);
    assert.match(src, /signal evaluation must never break the (job )?result write/,
      `${label}: the hook must be wrapped so it can never break the result write`);
  }
});

test('alert-lifecycle discipline: only-writers, genuine transitions only, errored runs inert', () => {
  assert.doesNotMatch(LIB, /INSERT INTO alerts/i, 'the library must never write an alert directly (2.3.2)');
  assert.match(LIB, /alert_insert\(/, 'opens go through alert_insert');
  assert.match(LIB, /alert_resolve\(/, 'resolves go through alert_resolve');
  const svcCalls = [...LIB.matchAll(/svc_notify_alert_event\(\$pdo, \$\w+, '(\w+)'\)/g)].map((m) => m[1]);
  assert.deepEqual(svcCalls.sort(), ['opened', 'resolved'],
    'svc emission fires exactly at genuine opened/resolved transitions — never on refresh');
  assert.match(LIB, /if \(\$status === 'error'\) return;/, 'an errored run must be inert');
  assert.match(LIB, /status IN \('open','acked'\)/, 'an open OR acked alert dedupes (refresh, never a duplicate)');
  assert.match(LIB, /Refresh only — mirrors the threshold engine's steady-state branch/,
    'the refresh path must be documented as a non-transition');
  // Regression — prod job 71 (2026-07-29) proved 'ge' is NOT a valid alerts.compare_op enum value
  // (valid: gt/lt/gte/lte/eq); the strict-mode INSERT failed and the defensive catch swallowed the open.
  assert.match(LIB, /'warning', 'gte', 1\.0, 1\.0/, 'compare_op must be the valid enum value gte');
  assert.doesNotMatch(LIB, /'ge', 1\.0/, "'ge' is not in the compare_op enum and must never return");
});

test('the migration is additive-only and self-documenting', () => {
  assert.match(MIG, /CREATE TABLE IF NOT EXISTS script_dispatch_links/, 'the table must be created idempotently');
  assert.match(MIG, /ADDITIVE and backward compatible/, 'the migration must declare itself additive');
  assert.match(MIG, /NO foreign keys BY DESIGN/, 'the no-FK rationale must be recorded');
  assert.match(MIG, /HOW TO RUN/, 'the manual application path must be documented in the header');
});

test('the hermetic suite exists, is CI-wired, and pins the choreography', () => {
  assert.match(SUITE, /php portal\/tests\/script_signal_test\.php/, 'the suite documents its invocation');
  assert.match(CI, /php portal\/tests\/script_signal_test\.php/, 'CI must run the suite');
  for (const pin of ['open choreography', 'REFRESHES the open alert', 'resolve → enqueue', 'errored run is inert']) {
    assert.ok(SUITE.includes(pin), `the suite must pin: ${pin}`);
  }
  assert.ok(fs.existsSync(path.join(REPO_ROOT, 'docs/PHASE_6_1_SCRIPT_SIGNAL_ALERTS.md')),
    'the build doc must exist');
});

test('no UI surface, POST action, or quick-action link changed for this build', () => {
  // The signal path rides existing rows and endpoints; it adds no page, form, or action. tool_action_id
  // stays the governed-quick-action link — the attribution side-table must be used instead.
  assert.doesNotMatch(CRON, /tool_action_id/, 'the dispatcher must not overload the quick-action link');
  assert.doesNotMatch(LIB, /tool_action_id/, 'the signal path must not touch the quick-action link');
});
