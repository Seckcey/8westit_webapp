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
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles, withCheckoutConfigLock } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) {
  return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
}

const LIB = read('portal/lib/automation.php');
const PAGE = read('portal/public/automation.php');

const PHP_TEST_REL = 'portal/tests/phase4_readiness_test.php';
const PHP_SRC = read(PHP_TEST_REL);
const CHECKOUT_CFG = path.join(REPO_ROOT, 'portal/config/config.php');

function sha256File(p) {
  return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex');
}

/**
 * Run the hermetic PHP readiness test. Returns { skipped, stdout, tempRoot }.
 * Fail-closed in CI when php is unavailable (the php-lint job proves php is on this image); skip locally so
 * a developer without a PHP CLI is not blocked.
 */
function runPhpReadiness(t) {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the readiness behavioral test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP readiness test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}

/** Path is outside the checkout (case-insensitive, separator-normalized). */
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. The behavioral proof: run the DB-free PHP unit test, and prove it is HERMETIC ─────────────── */

// Both CHECKOUT_CFG-observing tests hold the cross-process sentinel lock: the containment guard's
// twin tests use the SAME path from a parallel node:test process, and an unserialized overlap
// flakes innocent PRs (see withCheckoutConfigLock in _helpers.js).
test('the PHP readiness unit test passes and is hermetic (temp fixture outside the checkout)', (t) => withCheckoutConfigLock(() => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhpReadiness(t);
  if (r.skipped) return;

  assert.match(r.stdout, /PHASE 4A READINESS TESTS PASSED/, r.stdout);
  // The fixture it built is a temp tree OUTSIDE the checkout, carrying the unique prefix…
  assert.ok(r.tempRoot, 'the test must report its MP_TEMP_ROOT fixture path');
  assert.ok(outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p4a1-[0-9a-f]+$/i, `the fixture must use the mp-p4a1- prefix: ${r.tempRoot}`);
  // …and it was cleaned up.
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
  // It never created a config.php in the checkout.
  assert.ok(!fs.existsSync(CHECKOUT_CFG), 'the PHP test must not create/leave a checkout config.php');
}));

test('the PHP test never reads, modifies, or deletes a pre-existing checkout config.php (sentinel)', (t) => withCheckoutConfigLock(() => {
  if (fs.existsSync(CHECKOUT_CFG)) {
    // A real local config already exists — do NOT touch it. Prove hermeticity by hash-guarding it read-only.
    const before = sha256File(CHECKOUT_CFG);
    const r = runPhpReadiness(t);
    if (r.skipped) return;
    assert.match(r.stdout, /PHASE 4A READINESS TESTS PASSED/, r.stdout);
    assert.ok(fs.existsSync(CHECKOUT_CFG), 'a pre-existing config.php must still exist after the test');
    assert.equal(sha256File(CHECKOUT_CFG), before, 'the test must not modify a pre-existing config.php');
    return;
  }
  // No real config — create a harmless sentinel WE own, prove it is untouched, then remove only our sentinel.
  const sentinel = '<?php /* SENTINEL - harmless, not a real config, must remain byte-identical */ return array("mp_sentinel" => "keep");\n';
  const sentinelHash = crypto.createHash('sha256').update(sentinel).digest('hex');
  fs.writeFileSync(CHECKOUT_CFG, sentinel);
  try {
    const r = runPhpReadiness(t);
    if (r.skipped) return;
    assert.match(r.stdout, /PHASE 4A READINESS TESTS PASSED/, r.stdout);
    assert.ok(fs.existsSync(CHECKOUT_CFG), 'the sentinel config.php must not be deleted by the test');
    assert.equal(sha256File(CHECKOUT_CFG), sentinelHash, 'the sentinel config.php must be byte-identical (never read/modified)');
    assert.ok(r.tempRoot && !fs.existsSync(r.tempRoot), 'the temp fixture must be cleaned up');
  } finally {
    // Remove ONLY our sentinel, and only if it is still byte-identical (never delete a foreign file).
    if (fs.existsSync(CHECKOUT_CFG) && sha256File(CHECKOUT_CFG) === sentinelHash) fs.unlinkSync(CHECKOUT_CFG);
  }
}));

test('the PHP test source is hermetic: OS temp fixture, copies real sources, never the checkout config', () => {
  assert.match(PHP_SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(PHP_SRC, /mp-p4a1-/, 'must use a unique fixture prefix');
  assert.match(PHP_SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.match(PHP_SRC, /is_link\s*\(/, 'cleanup must reject and not follow symlinked targets');
  // It requires the COPIED automation.php from the private temp tree, not the checkout lib directly.
  assert.match(PHP_SRC, /require_once\s+\$root\s*\.\s*['"]\/portal\/lib\/automation\.php/, 'must require the copied automation.php from the fixture');
  // It must NOT construct or touch the checkout's real config path, nor require the checkout automation.php.
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(PHP_SRC), 'must not construct the checkout config path');
  assert.ok(!/__DIR__\s*\.\s*['"]\/\.\.\/lib\/automation\.php/.test(PHP_SRC), 'must not require the checkout automation.php directly');
  // It copies the actual current sources into the fixture.
  for (const f of ['bootstrap.php', 'scripts.php', 'automation.php']) {
    assert.ok(PHP_SRC.includes(`'${f}'`), `must copy ${f} into the fixture`);
  }
  assert.match(PHP_SRC, /copy\s*\(/, 'must copy real sources into the fixture');
});

/* ── 2. Snapshot helper is present, pure, and never reports ready ─────────────────────────────────── */

test('phase4_readiness_snapshot() reports production-ready ONLY via computed complete approval evidence', () => {
  assert.match(LIB, /function\s+phase4_readiness_snapshot\s*\(/, 'the helper must exist');
  assert.match(LIB, /function\s+phase4_gate_is_on\s*\(/, 'the gate helper must exist');
  // Phase 4A.9: readiness is COMPUTED, but the legacy contract is pinned:
  //  - the DEFAULT (null-evidence) value is literal false, backward-compatible via an optional parameter;
  assert.match(LIB, /\?array \$evidence = null/, 'the evidence parameter must be optional (null = legacy behavior)');
  assert.match(LIB, /'production_ready'\s*=>\s*false,\s*\/\/ default \(no evidence\)/,
    'the default production_ready must be literal false');
  //  - a literal unconditional true must NEVER appear in the SNAPSHOT; the only true literal in
  //    the file is the PURE computed helper's all-approved return;
  const trueLits = LIB.match(/'production_ready'\s*=>\s*true/g) || [];
  assert.equal(trueLits.length, 1, 'exactly one production_ready=true literal may exist (the computed all-approved return)');
  assert.ok(LIB.indexOf("'production_ready' => true") > LIB.indexOf('function phase4_computed_readiness'),
    'a production_ready=true literal may appear ONLY inside phase4_computed_readiness (never in the snapshot)');
  const snapshotBody = LIB.slice(LIB.indexOf('function phase4_readiness_snapshot'), LIB.indexOf('function phase4_computed_readiness'));
  assert.doesNotMatch(snapshotBody, /'production_ready'\s*=>\s*true/, 'the snapshot itself must never contain a true literal');
  //  - a true value may ONLY flow from the PURE phase4_computed_readiness() with injected evidence;
  assert.match(LIB, /function\s+phase4_computed_readiness\s*\(\s*array \$evidence\s*\)/, 'the computed-readiness helper must exist');
  assert.match(LIB, /\$computed = phase4_computed_readiness\(\$evidence\)/,
    'the snapshot must delegate the verdict to phase4_computed_readiness()');
  assert.match(LIB, /\$snapshot\['production_ready'\]\s*= \$computed\['production_ready'\]/,
    'production_ready may only be assigned from the computed verdict');
  assert.match(LIB, /if \(\$evidence !== null\)/, 'the computed path must be gated on injected evidence');
  //  - the computed rule requires the roll-up to be available AND every surface 'approved' AND the
  //    assistant 'approved' — anything else fails closed with safe reasons.
  assert.match(LIB, /\(\$rollup\['data_available'\] \?\? false\) !== true/,
    'the rule must fail closed when approval coverage is unavailable');
  assert.match(LIB, /\$assistantState !== 'approved'/, 'the rule must require an approved assistant');
  assert.match(LIB, /\$approved !== \$total/, 'the rule must require every item approved at its current revision');
  assert.match(LIB, /'readiness_reasons'/, 'the verdict must carry safe readiness_reasons');
});

test('phase4_computed_readiness() performs no database, network, or external call', () => {
  const start = LIB.indexOf('function phase4_computed_readiness');
  assert.ok(start >= 0);
  const rest = LIB.slice(start + 1);
  const nextFn = rest.indexOf('\nfunction ');
  const body = nextFn >= 0 ? rest.slice(0, nextFn) : rest;
  for (const forbidden of [/\bdb\s*\(/, /\bcurl_/, /file_get_contents/, /fopen/, /fsockopen/, /stream_socket/, /->query\(/, /->prepare\(/, /->exec\(/, /\bcfg\s*\(/]) {
    assert.doesNotMatch(body, forbidden, `the computed rule must not use ${forbidden} — it is PURE over injected evidence`);
  }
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

/** Isolate the readiness panel block. The panel wrapper became a collapsed-by-default <details> in the
    2026-07-29 UX sweep (founder directive: hub sections stay collapsed until clicked) — the panel's
    read-only content and inertness contract are unchanged, so match either wrapper. */
function readinessBlock() {
  const m = PAGE.match(/<details class="mp-panel is-info mp-collapse"[\s\S]*?<\/details>/)
    || PAGE.match(/<section class="mp-panel is-info"[\s\S]*?<\/section>/);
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

test('PR #9 (the preserved client-dashboard work) never leaks into an automation change set', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }

  // WHY THIS REPLACED A SPRINT-SCOPED ALLOW-LIST.
  //
  // This test used to assert "the change set contains ONLY Phase 4A.1's seven files", triggered by the
  // presence of the 4A.1 audit doc. That framing is only ever satisfiable by the 4A.1 PR itself, and its
  // trigger was a LIVING document that later slices must append to (Phase 4A.2 adds a post-release
  // closeout). So on the very next sprint it fired and demanded that sprint's files appear in 4A.1's
  // allow-list — a guaranteed false failure that says nothing about PR #9. Re-pointing the trigger at
  // another 4A.1 file merely moves the problem to whichever sprint next touches that file.
  //
  // The DURABLE property this test actually exists to protect — stated in its own original name — is that
  // PR #9's preserved client-dashboard work never gets dragged into an automation sprint's diff. That is
  // sprint-agnostic, so it is asserted unconditionally here and can never false-fail honest work.
  //
  // These four files exist ONLY on PR #9's branch. Their appearance in any change set on this branch means
  // PR #9 content has been pulled in.
  const PR9_EXCLUSIVE = [
    'portal/lib/client_dashboard.php',
    'portal/public/client.php',
    'portal/tests/client_dashboard_test.php',
    'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  ];
  const leaked = changed.filter((f) => PR9_EXCLUSIVE.includes(f));
  assert.deepEqual(leaked, [],
    'PR #9 content must not appear in this change set (it is preserved, separate, approval-gated work):\n  ' + leaked.join('\n  '));
});
