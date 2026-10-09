'use strict';

/**
 * PHASE 6.1c — JOBS.JOB_TYPE ENUM WIDEN (i3 drill repair) GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job. It proves,
 * without a database, a network, or production:
 *
 *   1. the migration widens the jobs DISPATCH table's job_type ENUM to admit exactly the two
 *      isolation job types — closing the registry/dispatch gap that drill 2 evidenced in production
 *      (SQLSTATE 1265 at job mint, HTTP 500, invocation stranded 'approved', no job row) — as ONE
 *      ALTER with no trigger, no event, and no seed;
 *   2. registry ⇄ dispatch parity: the widened jobs ENUM admits every job type the tool_actions
 *      registry can reference (and vice versa for the isolation types);
 *   3. the applier pins the same values the shell catalog pins (drift = build failure), and its
 *      hermetic fixture suite exists and passes;
 *   4. tool_invoke fails SAFE on a dispatch-layer throw (invocation marked 'error', audited, clean
 *      JSON) — a fatal 500 stranding an approved invocation can never recur.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const MIG = readN('portal/db/migrations/2026-08-01_phase6_1c_jobs_enum.sql');
const MIG61C = readN('portal/db/migrations/2026-07-31_phase6_1c_isolation.sql');
const APPLIER = readN('tools/deploy/apply_phase6_1c_jobs_enum_migration.php');
const TOOLS = readN('portal/lib/tools.php');

const EXPECTED_ENUM = "enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift')";

test('migration: ONE ALTER widening jobs.job_type to the exact expected ENUM', () => {
  assert.match(MIG, /ALTER TABLE jobs\s+MODIFY COLUMN job_type /, 'the migration must ALTER jobs.job_type');
  assert.ok(MIG.includes(EXPECTED_ENUM), 'the widened ENUM must keep the fourteen pre-existing kinds in order and append both isolation types');
  const execAt = MIG.indexOf('SET NAMES utf8mb4;');
  assert.ok(execAt > 0, 'the migration must retain its executable section');
  const exec = MIG.slice(execAt);
  assert.equal((exec.match(/ALTER TABLE/g) || []).length, 1, 'exactly one ALTER — nothing else executes');
  for (const forbidden of [/TRIGGER/i, /EVENT\s/i, /INSERT INTO/i, /CREATE TABLE/i, /DROP /i]) {
    assert.doesNotMatch(exec, forbidden, `the executable section must not match ${forbidden} — one bounded ENUM widen only`);
  }
});

test('registry ⇄ dispatch parity: tool_actions and jobs admit the same isolation job types', () => {
  // The drill-2 root cause was registry (tool_actions, widened by i1) knowing a job type dispatch
  // (jobs, never widened) could not store. Both widens must admit the same two isolation types.
  assert.match(MIG61C, /MODIFY COLUMN job_type enum\('powershell','cmd','restart','message','host_isolate','host_isolate_lift'\)/,
    'the i1 registry widen must admit the two isolation types');
  assert.ok(MIG.includes("'host_isolate'") && MIG.includes("'host_isolate_lift'"),
    'this dispatch widen must admit the same two isolation types');
  // Every job type in the registry ENUM must exist in the dispatch ENUM.
  const regEnum = MIG61C.match(/MODIFY COLUMN job_type (enum\([^)]+\))/)[1];
  const regTypes = [...regEnum.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
  for (const t of regTypes) {
    assert.ok(EXPECTED_ENUM.includes(`'${t}'`), `dispatch ENUM must admit registry job type '${t}'`);
  }
});

test('the applier expects the SAME ENUM the migration writes (expectation ⇄ DDL parity)', () => {
  assert.ok(APPLIER.includes(EXPECTED_ENUM),
    'mp_expected_job_type_enum() must equal the migration DDL byte-for-byte — a gap here verifies against the wrong truth');
  assert.ok(APPLIER.includes("MP_MIG_TABLE            = 'jobs'"), 'the applier must target the jobs dispatch table');
  assert.ok(APPLIER.includes("'host_isolate'") && APPLIER.includes("'host_isolate_lift'"), 'the applier expectation must name both isolation types');
  // Refuses cleanly when the base table is absent; verifies post-state EXACTLY.
  assert.match(APPLIER, /the jobs table is absent/, 'the applier must refuse a missing jobs table honestly');
  assert.match(APPLIER, /mp_compare_job_type_enum\(mp_expected_job_type_enum\(\), \$actual\)/, 'the snapshot must compare the live ENUM to the exact expectation');
});

test('apply classifies the LIVE ENUM before the ALTER — an old migration can never shrink a newer one', () => {
  // The pinned ALTER re-declares the whole sixteen-value list. Run against the 17-value (Bitdefender)
  // or 19-value (native operations) ENUM it would drop values and still report the exact 16 as success.
  const apply = APPLIER.slice(APPLIER.indexOf("if ($sub === 'apply') {"));
  assert.ok(apply.length > 0 && APPLIER.includes("if ($sub === 'apply') {"), 'the apply subcommand must exist');
  const classify = apply.indexOf('mp_pre_alter_outcome(mp_actual_job_type_column($pdo, $schema))');
  const execute = apply.indexOf('foreach ($statements as $stmt) { $pdo->exec($stmt); }');
  assert.ok(classify > 0, 'apply must classify the live jobs.job_type column');
  assert.ok(execute > classify, 'the classification must happen BEFORE any pinned statement executes');
  const guard = apply.slice(classify, execute);
  assert.match(guard, /if \(\$pre\['outcome'\] === 'superseded'\) \{\s*mp_fail\('SUPERSEDED: /,
    'a superseded ENUM must exit non-zero before the ALTER, never record success');
  assert.match(guard, /if \(\$pre\['outcome'\] !== 'compatible'\) \{\s*mp_fail\('REFUSED: /,
    'anything not compatible must be refused before the ALTER');
  assert.doesNotMatch(guard, /mp_emit\(/, 'no success JSON may be emitted on the pre-ALTER path');
  // The compatible set is exactly the evidenced pre-state and the exact post-state; nothing broader.
  const preLive = EXPECTED_ENUM.replace(",'host_isolate','host_isolate_lift')", ')');
  assert.ok(APPLIER.includes(`return "${preLive}";`), 'mp_previous_job_type_enum() must pin the exact fourteen-value pre-state');
  assert.doesNotMatch(MIG, /bitdefender_install|linux_operation/, 'the pinned SQL itself is unchanged and knows no newer value');
});

test('the hermetic fixture suite exists and passes (no canned truth)', (t) => {
  const fixture = 'tools/deploy/tests/jobs_enum_migration_fixture_tests.php';
  assert.ok(fs.existsSync(path.join(REPO_ROOT, fixture)), 'the fixture suite must exist');
  let out;
  try {
    out = execFileSync('php', [fixture], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') { if (IN_CI) assert.fail('php unavailable in CI'); t.skip('php not available'); return; }
    assert.fail(`jobs-enum fixture tests failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /JOBS ENUM MIGRATION FIXTURE TESTS: PASS/, out);
});

test('tool_invoke fails SAFE on a dispatch-layer throw — never a fatal 500 stranding an approval', () => {
  // The drill-2 secondary defect: mp_job_dispatch_rt threw (unwidened ENUM) AFTER the invocation was
  // approved, leaving a stranded 'approved' ledger row behind an HTTP 500. The dispatch must be
  // wrapped: invocation -> 'error', audit 'dispatch_failed', clean JSON the UI can show.
  const mintAt = TOOLS.indexOf('mp_job_dispatch_rt(db(), $agentId, $uid, $jobType, $payload,');
  assert.ok(mintAt > 0, 'the dispatch call must exist');
  const before = TOOLS.slice(Math.max(0, mintAt - 400), mintAt);
  assert.match(before, /try \{/, 'the dispatch must be wrapped in try');
  const after = TOOLS.slice(mintAt, mintAt + 1000);
  assert.match(after, /\} catch \(Throwable \$e\) \{/, 'a dispatch throw must be caught');
  assert.match(after, /tool_invocation_mark_dispatch_failed\(db\(\), \$invId\)/,
    'the invocation must use the lifecycle-safe conditional error transition');
  assert.match(after, /dispatch_failed/, 'the failure must be audited as dispatch_failed');
  assert.match(after, /no command reached the device/, 'the operator-facing error must state the honest outcome');
  assert.match(after, /'code' => 500/, 'the failure must return a 500 code with a clean JSON body');
});
