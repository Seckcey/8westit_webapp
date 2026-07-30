'use strict';

/**
 * PHASE 1.6 R2 — ACTIVITY-EVENT CONVERGENCE GUARD (test-only).
 *
 * Proves, without a database/network/production/Mission Control:
 *   1. all three hermetic PHP suites pass unchanged in behavior (activity_events, work_queue,
 *      workspace_completion) — byte-identical output on every pinned fixture;
 *   2. the shared source vocabulary lives ONLY in lib/activity_events.php (one whitelist per
 *      source semantic), and the lib stays pure;
 *   3. the Work Queue and the Workspace summary DELEGATE to that vocabulary — no consumer
 *      hand-whitelists a source anymore (the old literal whitelists are GONE);
 *   4. agent.php feeds the Workspace summary SHARED EVENTS (the same events the Timeline
 *      renders from the same rows) — no third dialect;
 *   5. the Timeline endpoint is byte-identical to main (output contract untouched);
 *   6. the slice touches exactly its declared paths; engines/schema/crons/workflows/assets frozen;
 *   7. the slice doc + the capability-baseline row are honest (1.6 COMPLETE, convergence stated).
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }
function sha256(s) { return crypto.createHash('sha256').update(s).digest('hex'); }

const LIB = readN('portal/lib/activity_events.php');
const WQ_LIB = readN('portal/lib/work_queue.php');
const WS = readN('portal/lib/agent_workspace.php');
const AGENT = readN('portal/public/agent.php');
const TL = readN('portal/public/agent_timeline.php');

const SPRINT_MARKER = 'docs/PHASE_1_6_R2_EVENT_CONVERGENCE.md';

function runPhp(t, rel, banner) {
  let stdout;
  try {
    stdout = execFileSync('php', [rel], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail(`php is unavailable in CI — ${rel} must not skip`);
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP test ${rel} failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, banner, stdout);
  return { skipped: false, stdout };
}

/* ── 1. Hermetic behavioural proof: all three suites pass. ───────────────────────────────────────── */

test('the activity-event mapper suite passes (extended with the R2 vocabulary checks)', (t) => {
  runPhp(t, 'portal/tests/activity_events_test.php', /PHASE 1\.6 ACTIVITY-EVENT TESTS PASSED/);
});
test('the work-queue suite passes (byte-identical output on every pinned fixture)', (t) => {
  runPhp(t, 'portal/tests/work_queue_test.php', /PHASE 5\.1 WORK QUEUE TESTS PASSED/);
});
test('the workspace-completion suite passes (incl. the shared-event parity checks)', (t) => {
  runPhp(t, 'portal/tests/workspace_completion_test.php', /PHASE 5\.1 WORKSPACE COMPLETION TESTS PASSED/);
});

/* ── 2. The shared vocabulary lives ONLY in the event lib, and the lib stays pure. ───────────────── */

test('lib/activity_events.php defines the shared source vocabulary and stays pure', () => {
  assert.match(LIB, /const MP_EVENT_ALERT_SEV = \['info', 'warning', 'critical'\];/, 'one severity whitelist');
  assert.match(LIB, /const MP_EVENT_ALERT_STATUS = \['open', 'acked', 'resolved'\];/, 'one alert-status taxonomy');
  assert.match(LIB, /const MP_EVENT_JOB_FAILED = \['error', 'expired'\];/, 'one failed-job vocabulary');
  assert.match(LIB, /function mp_event_alert_sev\(/, 'the shared severity helper must exist');
  // The mapper itself must delegate to the shared helper (no parallel whitelist in the mapper).
  assert.match(LIB, /\$sev = mp_event_alert_sev\(\$r\['severity'\] \?\? ''\);/, 'the alert mapper must use the shared helper');
  assert.ok(!/\bdb\(\)|require.*bootstrap/.test(LIB), 'the event lib must stay pure (no DB / no bootstrap)');
  assert.ok(!/'detail' => \$raw\b/.test(LIB), 'the audit mapper must never emit the raw detail verbatim');
});

/* ── 3. The consumers DELEGATE — no hand-whitelists survive (the no-new-hand-merge proof). ────────── */

test('the Work Queue delegates to the shared vocabulary — its own whitelists are gone', () => {
  assert.match(WQ_LIB, /require_once __DIR__ \. '\/activity_events\.php'/, 'the queue must load the event lib');
  assert.match(WQ_LIB, /mp_event_alert_sev\(\$al\['severity'\] \?\? ''\)/, 'alert severity must come from the shared helper');
  assert.match(WQ_LIB, /MP_EVENT_ALERT_STATUS, true/, 'alert status must use the shared taxonomy');
  assert.match(WQ_LIB, /MP_EVENT_JOB_FAILED, true/, 'failed-job status must use the shared vocabulary');
  // The hand-merge dialect is GONE (these literals may now live only in lib/activity_events.php).
  for (const gone of [/\['critical', 'warning', 'info'\]/, /\['open', 'acked', 'resolved'\]/, /\['error', 'expired'\]/]) {
    assert.doesNotMatch(WQ_LIB, gone, `the queue must not hand-whitelist ${gone}`);
  }
});

test('the Workspace summary delegates the failed-job vocabulary — its literal is gone', () => {
  assert.match(WS, /require_once __DIR__ \. '\/activity_events\.php'/, 'the workspace lib must load the event lib');
  assert.match(WS, /MP_EVENT_JOB_FAILED, true/, 'the failed-job count must use the shared vocabulary');
  assert.doesNotMatch(WS, /\['error', 'expired'\]/, 'the summary must not hand-whitelist failed statuses');
});

test('agent.php feeds the summary SHARED EVENTS (same row → same event as the Timeline)', () => {
  assert.match(AGENT, /require_once __DIR__ \. '\/\.\.\/lib\/activity_events\.php';.*R2/s, 'agent.php must load the event lib for the summary');
  assert.match(AGENT, /array_map\('mp_event_from_alert', \$alertsOpen\)/, 'alert rows must flow through the shared alert mapper');
  assert.match(AGENT, /array_map\('mp_event_from_job', \$jobRows\)/, 'job rows must flow through the shared job mapper');
  assert.match(AGENT, /'summary' => mp_workspace_summary\(/, 'the summary call itself is unchanged (injection seam kept)');
  // The bounded per-device read is untouched (its pinned shape is a separate contract).
  assert.match(AGENT, /SELECT severity, status FROM alerts/, 'the alerts read keeps its pinned safe columns');
});

/* ── 4. The Timeline endpoint is byte-identical to main (output contract untouched). ─────────────── */

test('agent_timeline.php stays byte-identical to origin/main', (t) => {
  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (!base) { t.skip('git unavailable'); return; }
  let mainBlob;
  try { mainBlob = execFileSync('git', ['show', `${base}:portal/public/agent_timeline.php`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
  catch { t.skip('origin/main blob unavailable'); return; }
  assert.equal(sha256(TL), sha256(mainBlob.replace(/\r\n/g, '\n')), 'the Timeline endpoint must not change in this slice');
});

/* ── 5. Scope + freeze (marker-gated). ───────────────────────────────────────────────────────────── */

const EXPECTED = [
  'docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md',
  'docs/PHASE_1_6_R2_EVENT_CONVERGENCE.md',
  'portal/lib/activity_events.php',
  'portal/lib/agent_workspace.php',
  'portal/lib/work_queue.php',
  'portal/public/agent.php',
  'portal/tests/activity_events_test.php',
  'portal/tests/work_queue_test.php',
  'portal/tests/workspace_completion_test.php',
  'tests/repo/phase1_6_r2_convergence.test.js',
  'tests/repo/technician_work_queue.test.js',
  'tests/repo/technician_workspace_completion.test.js',
];

const FROZEN = [
  'portal/public/agent_timeline.php',
  'portal/lib/scripts.php',
  'portal/lib/automation.php',
  'portal/lib/automation_approval.php',
  'portal/cron/automation_run.php',
  'portal/cron/script_dispatch.php',
  'portal/public/client.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/auth.php',
  'portal/lib/alerts.php',
  'portal/lib/patch.php',
  'portal/public/assets/css/app.css',
  'portal/public/assets/js/app.js',
  'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  'docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md',
  '.github/workflows/ci.yml',
  '.github/workflows/deploy-production.yml',
];

test('no schema/migration/cron/agent/realtime/deploy/workflow change in this slice', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 1.6 R2 change set'); return; }
  const FORBIDDEN = [
    [/^portal\/db\//, 'migration / schema'],
    [/^portal\/cron\//, 'cron'],
    [/^portal\/config\//, 'config'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'R2 must not touch:\n  ' + hits.join('\n  '));
});

test('the R2 slice touches exactly its twelve declared paths', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 1.6 R2 change set'); return; }
  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'R2 must touch only its declared files:\n  ' + outside.join('\n  '));
});

test('frozen engine / client-route / asset / contract / workflow paths stay byte-identical to main', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 1.6 R2 change set'); return; }
  const violated = FROZEN.filter((f) => changed.includes(f));
  assert.deepEqual(violated, [], 'these frozen paths must not change:\n  ' + violated.join('\n  '));

  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    for (const f of FROZEN) {
      let mainBlob;
      try { mainBlob = execFileSync('git', ['show', `${base}:${f}`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
      catch { continue; }
      assert.equal(sha256(readN(f)), sha256(mainBlob.replace(/\r\n/g, '\n')), `${f} must be byte-identical to origin/main`);
    }
  }
});

/* ── 6. Documentation honesty. ───────────────────────────────────────────────────────────────────── */

test('the R2 slice doc is honest (convergence, byte-identical, no activation)', () => {
  const text = readN(SPRINT_MARKER);
  const lower = text.toLowerCase();
  assert.match(lower, /convergence|converge/, 'must name the convergence');
  assert.match(lower, /byte-identical/, 'must record the byte-identical output contract');
  assert.match(lower, /no new (hand-merge|dialect)/, 'must record the no-new-dialect rule');
  assert.match(lower, /read-only|changes nothing|no write/, 'must state nothing is written or activated');
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'no IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'no credential material');
});

test('the capability baseline now marks 1.6 COMPLETE', () => {
  const base = readN('docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md');
  assert.match(base, /1\.6[^\n]*\*\*COMPLETE\*\*/, 'the 1.6 baseline row must honestly read COMPLETE');
});
