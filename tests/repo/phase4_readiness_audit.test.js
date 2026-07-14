'use strict';

/**
 * PHASE 4A.1 — AUTOMATION READINESS AUDIT SURFACE GUARD (test-only).
 *
 * This runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job. It:
 *
 *   1. drives the DB-free PHP unit test for phase4_readiness_snapshot() (so the behavioral proof runs in
 *      CI without any change to the workflow files);
 *   2. statically verifies the Automatic Fixes page renders the read-only readiness message and adds NO
 *      new POST action or configuration-changing control, while preserving the existing forms/CSRF;
 *   3. verifies the snapshot helper is pure (no DB / network / external call) and never reports ready;
 *   4. verifies the docs do not claim Phase 4 / Phase 4A is complete or production-ready, and that the
 *      roadmap and Phase 1E doc record the first controlled production bootstrap;
 *   5. verifies this sprint's diff is self-contained and does not overlap the preserved PR #9 work.
 *
 * Reads repository files (and runs the repo's own PHP unit test). No database, no network, no production
 * system, no Mission Control.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) {
  return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
}

const LIB = read('portal/lib/automation.php');
const PAGE = read('portal/public/automation.php');

/* ── 1. The behavioral proof: run the DB-free PHP unit test ───────────────────────────────────────── */

test('the PHP readiness unit test passes (phase4_readiness_snapshot behavior)', (t) => {
  const testFile = 'portal/tests/phase4_readiness_test.php';
  assert.ok(fs.existsSync(path.join(REPO_ROOT, testFile)), `${testFile} must exist`);

  let out;
  try {
    out = execFileSync('php', [testFile], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    // php missing / not on PATH: fail closed in CI (the php-lint job proves php is on this image), skip
    // locally so a developer without a PHP CLI is not blocked.
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the readiness behavioral test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    // A non-zero exit is a genuine test failure: surface the PHP output.
    assert.fail(`PHP readiness test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /PHASE 4A READINESS TESTS PASSED/, out);
  // The throwaway config fixture must clean itself up.
  assert.ok(
    !fs.existsSync(path.join(REPO_ROOT, 'portal/config/config.php')),
    'the PHP test must not leave a config.php behind'
  );
});

/* ── 2. Snapshot helper is present, pure, and never reports ready ─────────────────────────────────── */

test('phase4_readiness_snapshot() is defined and never reports production-ready', () => {
  assert.match(LIB, /function\s+phase4_readiness_snapshot\s*\(/, 'the helper must exist');
  assert.match(LIB, /function\s+phase4_gate_is_on\s*\(/, 'the gate helper must exist');
  // The overall result is hard-coded false this sprint.
  assert.match(LIB, /'production_ready'\s*=>\s*false/, 'production_ready must be literal false');
  assert.doesNotMatch(LIB, /'production_ready'\s*=>\s*true/, 'production_ready must never be true');
});

test('the snapshot helper performs no database, network, or external call', () => {
  // Isolate the function body (from its definition to the next top-level function).
  const start = LIB.indexOf('function phase4_readiness_snapshot');
  assert.ok(start >= 0);
  const rest = LIB.slice(start + 1);
  const nextFn = rest.indexOf('\nfunction ');
  const body = nextFn >= 0 ? rest.slice(0, nextFn) : rest;

  for (const forbidden of [/\bdb\s*\(/, /\bcurl_/, /file_get_contents/, /fopen/, /fsockopen/, /stream_socket/, /->query\(/, /->prepare\(/, /->exec\(/]) {
    assert.doesNotMatch(body, forbidden, `the snapshot must not use ${forbidden} — it is DB-free and offline`);
  }
  // The two non-secret gates are the ONLY config it reads.
  assert.match(body, /phase4_gate_is_on/, 'the snapshot must derive gates via phase4_gate_is_on');
});

/* ── 3. The page renders a read-only readiness panel and changes nothing ──────────────────────────── */

/** Isolate the readiness panel block: <section class="mp-panel is-info" ...> ... </section>. */
function readinessBlock() {
  const m = PAGE.match(/<section class="mp-panel is-info"[\s\S]*?<\/section>/);
  assert.ok(m, 'the read-only readiness panel (mp-panel is-info) must be present');
  return m[0];
}

test('the page renders the read-only readiness panel and message', () => {
  const block = readinessBlock();
  assert.match(PAGE, /phase4_readiness_snapshot\s*\(/, 'the page must call the read-only snapshot helper');
  assert.match(block, /informational only/i, 'the panel must say it is informational only');
  assert.match(block, /changes nothing/i, 'the panel must say it changes nothing');
  // It must distinguish switch-enabled from reviewed-and-approved.
  assert.match(block, /not the same as reviewed and approved/i, 'the panel must distinguish switch-on from production-approved');
});

test('the readiness panel is inert: no form, control, action, script, or config path', () => {
  const block = readinessBlock();
  for (const forbidden of [/<form/i, /<button/i, /<input/i, /onclick/i, /<script/i, /\baction\s*=/i, /config\.php/i]) {
    assert.doesNotMatch(block, forbidden, `the read-only panel must not contain ${forbidden}`);
  }
});

test('the page adds no new POST action; the action set is exactly the pre-existing one', () => {
  // Every POST action the page can handle, from the hidden action inputs.
  const actions = new Set([...PAGE.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]));
  const expected = [
    'script_save', 'script_delete',
    'schedule_save', 'schedule_delete', 'schedule_toggle',
    'automation_save', 'automation_delete', 'automation_toggle',
    'playbook_add',
  ].sort();
  assert.deepEqual([...actions].sort(), expected,
    'the readiness surface must add no new POST action / configuration-changing control');
});

test('existing auth, CSRF, and management forms are preserved', () => {
  for (const needle of [
    'require_login()', 'csrf_token()', 'csrf_check()', 'name="csrf"',
    'value="schedule_save"', 'value="automation_save"', 'value="script_save"', 'value="playbook_add"',
  ]) {
    assert.ok(PAGE.includes(needle), `the page must still contain: ${needle}`);
  }
});

test('no runtime dispatch path is added to the page', () => {
  // Dispatch belongs to cron/agent endpoints, never this management page. Assert the page introduces none.
  for (const forbidden of [/script_run_on_agent/, /script_dispatch/, /automation_run\s*\(/]) {
    assert.doesNotMatch(PAGE, forbidden, `the page must not invoke ${forbidden}`);
  }
});

test('the readiness panel does not bump MP_ASSET_VER or add CSS/JS files', () => {
  assert.doesNotMatch(PAGE, /MP_ASSET_VER/, 'the page must not touch the asset version');
  // The render.php asset version constant must be unchanged in this sprint's diff (checked separately below).
});

/* ── 4. Documentation is honest ───────────────────────────────────────────────────────────────────── */

// Adjacent-phrase blocklist. Chosen so it does NOT trip on legitimate copy like "does NOT complete Phase 4A"
// or "Phase 4A completes its audit" — only on a positive completion/readiness claim.
const FORBIDDEN_CLAIMS = [
  'phase 4a is complete',
  'phase 4a is production-ready',
  'phase 4a is production ready',
  'phase 4a is production-approved',
  'phase 4a is ready for production',
  'phase 4 is production-ready',
  'phase 4 is production ready',
  'phase 4 is production-approved',
];

function assertNoCompletionClaim(rel) {
  const lower = read(rel).toLowerCase();
  const hits = FORBIDDEN_CLAIMS.filter((c) => lower.includes(c));
  assert.deepEqual(hits, [], `${rel} must not claim Phase 4/4A is complete or production-ready: ${hits.join(', ')}`);
}

test('the Phase 4A.1 audit doc exists and does not claim completion/production-readiness', () => {
  const rel = 'docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md';
  const text = read(rel);
  assert.match(text, /read-only/i, 'the audit doc must describe a read-only slice');
  assert.match(text, /does not complete\s+Phase\s*4A/i, 'the audit doc must state it does not complete Phase 4A');
  assert.match(text, /scheduled-script master gate/i, 'the audit doc must record the scheduled-script master-gate follow-up');
  assert.match(text, /separately approved/i, 'the audit doc must state the next slice needs separate approval');
  assertNoCompletionClaim(rel);
});

test('the roadmap records the first controlled Phase 1E bootstrap and does not mark Phase 4A complete', () => {
  const rel = 'docs/MILEPOST_PRODUCT_ROADMAP.md';
  const text = read(rel);
  assert.ok(text.includes('29347326080'), 'the roadmap must record deployment run 29347326080');
  assert.ok(text.includes('596a2906447de0b465c7e665d7930adce124a591'), 'the roadmap must record the accepted production SHA');
  assert.match(text, /Phase 4A[^.\n]*NOT complete/i, 'the roadmap must state Phase 4A is not complete');
  assertNoCompletionClaim(rel);
});

test('the Phase 1E doc records the successful first controlled bootstrap', () => {
  const text = read('docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md');
  assert.ok(text.includes('29347326080'), 'run id must be recorded');
  assert.ok(text.includes('596a2906447de0b465c7e665d7930adce124a591'), 'accepted SHA must be recorded');
  assert.ok(text.includes('5432d572232aef300be20e2a9beeb84886e4b08e'), 'bootstrap baseline must be recorded');
  // The security design section must remain (not rewritten away).
  assert.match(text, /Trust model/i, 'the Phase 1E security design must remain');
});

/* ── 5. PR #9 non-overlap: this sprint's diff is self-contained ───────────────────────────────────── */

test('Phase 4A.1 diff is self-contained and does not overlap PR #9 (scoped to this sprint)', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }

  // This containment applies only while THIS sprint's own change is under evaluation (its audit doc is in
  // the diff). On unrelated future PRs the audit doc is not in the diff, so this test is inert and cannot
  // break them. It proves PR #9's client-dashboard files are not part of this sprint's diff.
  const AUDIT_DOC = 'docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md';
  if (!changed.includes(AUDIT_DOC)) { t.skip('not the Phase 4A.1 change set'); return; }

  const ALLOWED = [
    /^portal\/lib\/automation\.php$/,
    /^portal\/public\/automation\.php$/,
    /^portal\/tests\/phase4_readiness_test\.php$/,
    /^tests\/repo\/phase4_readiness_audit\.test\.js$/,
    /^docs\/PHASE_4A1_AUTOMATION_READINESS_AUDIT\.md$/,
    /^docs\/MILEPOST_PRODUCT_ROADMAP\.md$/,
    /^docs\/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT\.md$/,
  ];
  const outside = changed.filter((f) => !ALLOWED.some((re) => re.test(f)));
  assert.deepEqual(outside, [],
    'Phase 4A.1 must touch only its declared files; PR #9 / other content must not appear:\n  ' + outside.join('\n  '));
});
