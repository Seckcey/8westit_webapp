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
 *   3. tool_invoke fails SAFE on a dispatch-layer throw (invocation marked 'error', audited, clean
 *      JSON) — a fatal 500 stranding an approved invocation can never recur.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const MIG = readN('portal/db/migrations/2026-08-01_phase6_1c_jobs_enum.sql');
const MIG61C = readN('portal/db/migrations/2026-07-31_phase6_1c_isolation.sql');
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
