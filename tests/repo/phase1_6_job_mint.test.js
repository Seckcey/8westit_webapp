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

const ROUTED = {
  'portal/public/agent.php':            { requires: "require_once __DIR__ . '/../lib/jobs.php'", mints: 9, demotes: true },
  'portal/lib/tools.php':               { requires: "require_once __DIR__ . '/jobs.php'",        mints: 2, demotes: true },
  'portal/public/patches_action.php':   { requires: "require_once __DIR__ . '/../lib/jobs.php'", mints: 1, demotes: false },
  'portal/cron/patch_rollout.php':      { requires: "require_once __DIR__ . '/../lib/jobs.php'", mints: 3, demotes: false },
  'portal/public/api/svc/job_create.php': { requires: "require_once __DIR__ . '/../../../lib/jobs.php'", mints: 2, demotes: false },
};

test('every routed file requires the lib, mints only via mp_job_insert, and demotes only via the helper', () => {
  for (const [rel, want] of Object.entries(ROUTED)) {
    const raw = readN(rel);
    const src = stripPhpComments(raw);   // counts/pins are about CODE, not docblock prose
    assert.ok(raw.includes(want.requires), `${rel} must require the jobs lib (${want.requires})`);
    assert.ok(!/INSERT INTO jobs/i.test(src), `${rel} must not hand-inline INSERT INTO jobs anymore`);
    const mints = (src.match(/mp_job_insert\(/g) || []).length;
    assert.equal(mints, want.mints, `${rel} must call mp_job_insert exactly ${want.mints}× (found ${mints})`);
    if (want.demotes) {
      assert.match(src, /mp_job_demote_to_poll\(db\(\), \$jobId\)/, `${rel} must demote via the guarded helper`);
      assert.ok(!/UPDATE jobs SET status=/i.test(src), `${rel} must not hand-inline the demotion UPDATE`);
    }
  }
});

test('the RT-first mints stay born-claimed (running + realtime) at each RT call site', () => {
  const agent = readN('portal/public/agent.php');
  const tools = readN('portal/lib/tools.php');
  const svc = readN('portal/public/api/svc/job_create.php');
  for (const [name, src] of [['agent.php', agent], ['tools.php', tools], ['job_create.php', svc]]) {
    assert.match(src, /mp_job_insert\([^;]*'status' => 'running', 'delivered_via' => 'realtime'/s,
      `${name} must keep the pre-claimed RT mint (status=running, delivered_via=realtime)`);
  }
  // The svc poll mint keeps its explicit queued_at semantics (status queued, via poll).
  assert.match(svc, /'status' => 'queued', 'delivered_via' => 'poll'/, 'job_create.php poll mint must stay queued-explicit');
});

/* ── 4. Repo-wide sweep: the ONLY raw INSERT INTO jobs sites left are the reviewed allowlist. ────── */

// lib/scripts.php  — Phase 4A-reviewed execution engine; script_run_on_agent() is SHA-frozen
//                    byte-identical by phase4a2_containment.test.js and mp_enqueue_locked_script()
//                    is pinned by phase4a4_automation_approval.test.js. Routing them is a Phase 4A
//                    decision, not a refactor.
// lib/terminal_panel.php — mp_terminal_enqueue()'s INSERT SQL is pinned in-body by
//                    live_terminal.test.js; converging it onto the shared helper is tracked
//                    follow-up work (its docblock says so).
// portal/tests/jobs_lib_test.php — the hermetic suite ASSERTS the exact SQL strings the helper must
//                    emit; those expected-value literals are the test, not a write path.
const RAW_INSERT_ALLOWLIST = new Set([
  'portal/lib/jobs.php',
  'portal/lib/scripts.php',
  'portal/lib/terminal_panel.php',
  'portal/tests/jobs_lib_test.php',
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

test('the two excluded frozen sites still exist exactly as documented (exclusion stays honest)', () => {
  // If either loses its raw INSERT (e.g. a future sprint routes it), remove it from the allowlist
  // in the SAME change — an allowlist entry with no raw INSERT is a stale exemption.
  for (const rel of ['portal/lib/scripts.php', 'portal/lib/terminal_panel.php']) {
    assert.match(readN(rel), /INSERT INTO jobs/,
      `${rel} no longer contains a raw INSERT INTO jobs — remove it from RAW_INSERT_ALLOWLIST`);
  }
});
