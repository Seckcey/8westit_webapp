'use strict';
/**
 * Phase 1.6 slice 2 — canonical job-mint helper: behavioural + wiring guard.
 *
 * `jobs.id` is the portal-minted canonical idempotency key. This guard (a) runs the hermetic
 * mint-helper suite (portal/tests/jobs_lib_test.php — pure, DB-free) in CI, and (b) statically pins
 * that lib/jobs.php is now the ONE place a jobs row is minted: the five routed files carry no raw
 * INSERT INTO jobs anymore, a repo-wide sweep proves the only remaining raw sites are the two
 * deliberately-excluded frozen ones (the Phase 4A-frozen script engine and the guard-pinned
 * terminal enqueue), and the load-bearing no-double-run demotion guard survives in the lib.
 *
 * A NEW raw `INSERT INTO jobs` anywhere in portal/ fails this guard — route it through
 * mp_job_insert() or (exceptionally) extend the allowlist with a reviewed justification.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const LIB = readN('portal/lib/jobs.php');

/** PHP source with block + line comments removed (so docblock prose never trips code-only pins). */
function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '').replace(/^\s*#[^\n]*/gm, '');
}
const LIB_CODE = stripPhpComments(LIB);

const PHP_TEST_REL = 'portal/tests/jobs_lib_test.php';

/* ── 1. The hermetic suite is the behavioural contract — it must run (and pass) in CI. ───────────── */

test('the hermetic job-mint suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the job-mint test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP job-mint test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 1\.6\.2 JOB-MINT TESTS PASSED/, stdout);
});

test('the hermetic dispatch-orchestration suite passes (slice 3)', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/job_dispatch_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the dispatch test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP dispatch test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 1\.6\.3 DISPATCH TESTS PASSED/, stdout);
});

/* ── 2. The lib is pure plumbing, fail-closed, and keeps the no-double-run guard. ────────────────── */

test('lib/jobs.php is the one pure, fail-closed mint helper', () => {
  assert.ok(LIB.includes('function mp_job_insert(PDO $pdo, int $agentId, ?int $createdBy, string $jobType, string $payload, array $opts = []): int'),
    'mp_job_insert must take an injected PDO and return the minted id');
  assert.ok(LIB.includes('function mp_job_demote_to_poll(PDO $pdo, int $jobId): void'),
    'mp_job_demote_to_poll must exist');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require.*bootstrap/.test(LIB_CODE),
    'the mint lib must stay pure (no db()/cfg()/bootstrap) — policy and auth live at the call sites');
  assert.match(LIB_CODE, /throw new InvalidArgumentException/,
    'invalid inputs must throw — never silently mint an unreviewed row shape');
  assert.match(LIB_CODE, /WHERE id=\? AND status='running'/,
    "the demotion must keep the AND status='running' guard (a completed job is never reverted — no double-run)");
  // The mint may only ever INSERT (or, for the demotion, run the one fixed UPDATE) on the jobs table.
  for (const forbidden of [/DELETE\s+FROM/i, /CREATE\s+TABLE/i, /INSERT INTO (?!jobs)/i, /SELECT\s/i]) {
    assert.doesNotMatch(LIB_CODE, forbidden, `the mint lib must not ${forbidden}`);
  }
});

/* ── 3. The routed files consume the helper and carry no raw INSERT anymore. ─────────────────────── */

// Slice 3 moved the RT-first ORCHESTRATION (mint → dispatch → demote/fallback) out of agent.php
// and tools.php into lib/job_dispatch.php — those two now call mp_job_dispatch_rt() and hold no
// direct RT mint or demotion at all. The dispatcher is the only place (besides the frozen
// terminal) where the pre-claimed mint and the guarded demotion live.
const ROUTED = {
  // (7 prior + 1 for the wol_send Wake action, added with LAN discovery's device-page Wake button)
  'portal/public/agent.php':            { requires: "require_once __DIR__ . '/../lib/job_dispatch.php'", mints: 8, dispatches: 1 },
  'portal/lib/tools.php':               { requires: "require_once __DIR__ . '/job_dispatch.php'",        mints: 0, dispatches: 1 },
  // terminal_panel.php is standalone-loadable BY DESIGN (its hermetic fixture requires it without
  // the portal tree), so helpers resolve at call time — its CALLERS load lib/job_dispatch.php.
  'portal/lib/terminal_panel.php':      { requires: null, mints: 0, dispatches: 1 },
  'portal/public/terminal_action.php':  { requires: "require_once __DIR__ . '/../lib/job_dispatch.php'", mints: 0, dispatches: 0 },
  'portal/public/patches_action.php':   { requires: "require_once __DIR__ . '/../lib/jobs.php'", mints: 1, dispatches: 0 },
  'portal/cron/patch_rollout.php':      { requires: "require_once __DIR__ . '/../lib/jobs.php'", mints: 3, dispatches: 0 },
  'portal/public/api/svc/job_create.php': { requires: "require_once __DIR__ . '/../../../lib/jobs.php'", mints: 2, dispatches: 0 },
  'portal/lib/job_dispatch.php':        { requires: "require_once __DIR__ . '/jobs.php'",        mints: 2, dispatches: 0 },
};

test('every routed file mints only via the helpers, in the expected counts', () => {
  for (const [rel, want] of Object.entries(ROUTED)) {
    const raw = readN(rel);
    const src = stripPhpComments(raw);   // counts/pins are about CODE, not docblock prose
    if (want.requires !== null) assert.ok(raw.includes(want.requires), `${rel} must require its lib (${want.requires})`);
    assert.ok(!/INSERT INTO jobs/i.test(src), `${rel} must not hand-inline INSERT INTO jobs`);
    const mints = (src.match(/mp_job_insert\(/g) || []).length;
    assert.equal(mints, want.mints, `${rel} must call mp_job_insert exactly ${want.mints}× (found ${mints})`);
    const disp = (src.match(/(?<!function )mp_job_dispatch_rt\(/g) || []).length;   // calls, not the definition
    assert.equal(disp, want.dispatches, `${rel} must call mp_job_dispatch_rt exactly ${want.dispatches}× (found ${disp})`);
    assert.ok(!/UPDATE jobs SET status=/i.test(src) || rel === 'portal/lib/jobs.php',
      `${rel} must not hand-inline the demotion UPDATE`);
  }
  // The guarded demotion lives ONLY in the dispatcher now (plus the frozen terminal + jobs.php itself).
  const dispatcher = stripPhpComments(readN('portal/lib/job_dispatch.php'));
  assert.match(dispatcher, /mp_job_demote_to_poll\(\$pdo, \$jobId\)/, 'the dispatcher must demote via the guarded helper');
  for (const rel of ['portal/public/agent.php', 'portal/lib/tools.php']) {
    assert.ok(!/mp_job_demote_to_poll\(/.test(stripPhpComments(readN(rel))),
      `${rel} must no longer demote directly — the dispatcher owns the fallback`);
  }
});

test('the RT-first mint stays born-claimed (running + realtime) where minting still happens', () => {
  const dispatcher = readN('portal/lib/job_dispatch.php');
  const svc = readN('portal/public/api/svc/job_create.php');
  assert.match(dispatcher, /'status' => 'running', 'delivered_via' => 'realtime'/,
    'the dispatcher must mint pre-claimed for RT (status=running, delivered_via=realtime)');
  assert.match(dispatcher, /'path' => 'rt_fallback'/, 'the guarded demotion path must survive');
  assert.match(svc, /mp_job_insert\([^;]*'status' => 'running', 'delivered_via' => 'realtime'/s,
    'job_create.php must keep the pre-claimed RT mint');
  assert.match(svc, /'status' => 'queued', 'delivered_via' => 'poll'/, 'job_create.php poll mint must stay queued-explicit');
});

/* ── 4. Repo-wide sweep: the ONLY raw INSERT INTO jobs sites left are the reviewed allowlist. ────── */

// lib/scripts.php  — Phase 4A-reviewed execution engine; script_run_on_agent() is SHA-frozen
//                    byte-identical by phase4a2_containment.test.js and mp_enqueue_locked_script()
//                    is pinned by phase4a4_automation_approval.test.js. Routing them is a Phase 4A
//                    decision, not a refactor.
// (terminal_panel.php left this list in Phase 1.6 slice 4 — it now delegates to the dispatcher.)
// portal/tests/*_test.php — the hermetic suites ASSERT the exact SQL strings the helpers must
//                    emit; those expected-value literals are the tests, not write paths.
const RAW_INSERT_ALLOWLIST = new Set([
  'portal/lib/jobs.php',
  'portal/lib/scripts.php',
  'portal/tests/jobs_lib_test.php',
  'portal/tests/job_dispatch_test.php',
]);

function phpFilesUnder(relRoot) {
  const out = [];
  const walk = (abs, rel) => {
    for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
      if (entry.name === 'node_modules' || entry.name === '.git') continue;
      const a = path.join(abs, entry.name);
      const r = `${rel}/${entry.name}`;
      if (entry.isDirectory()) walk(a, r);
      else if (entry.name.endsWith('.php')) out.push(r);
    }
  };
  walk(path.join(REPO_ROOT, relRoot), relRoot);
  return out;
}

test('no raw INSERT INTO jobs exists anywhere in portal/ outside the reviewed allowlist', () => {
  const offenders = [];
  for (const rel of phpFilesUnder('portal')) {
    if (RAW_INSERT_ALLOWLIST.has(rel)) continue;
    if (/INSERT INTO jobs/i.test(readN(rel))) offenders.push(rel);
  }
  assert.deepEqual(offenders, [],
    'A raw INSERT INTO jobs appeared outside the allowlist. Route it through mp_job_insert() ' +
    '(portal/lib/jobs.php) instead:\n  ' + offenders.join('\n  '));
});

test('the excluded frozen site still exists exactly as documented (exclusion stays honest)', () => {
  // If it loses its raw INSERT (e.g. a future Phase 4A sprint routes it), remove it from the
  // allowlist in the SAME change — an allowlist entry with no raw INSERT is a stale exemption.
  assert.match(readN('portal/lib/scripts.php'), /INSERT INTO jobs/,
    'portal/lib/scripts.php no longer contains a raw INSERT INTO jobs — remove it from RAW_INSERT_ALLOWLIST');
});
