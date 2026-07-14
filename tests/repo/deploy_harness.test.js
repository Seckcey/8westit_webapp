'use strict';

/**
 * DEPLOYMENT HARNESS RUNNER — Phase 1E (test-only).
 *
 * Runs the Milepost deployment audit/apply/rollback harness (tools/deploy/tests/run_scenarios.sh) once per
 * scenario, against THROWAWAY temp directories and STUBBED commands. No production network, no real SSH.
 * Each scenario is a separate node test so a failure names the exact scenario.
 *
 * Requires bash + git + php + sha256sum + tar (all present on the ubuntu repo-guards runner). The scenario
 * script self-skips symlink creation where the OS does not support it (still enforced on Linux CI).
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const HARNESS = 'tools/deploy/tests/run_scenarios.sh';

const SCENARIOS = [
  'audit_success', 'audit_drift', 'noop_deploy', 'changed_deploy', 'new_file_deploy', 'deletion_deploy',
  'config_preserved', 'rollback_on_failure', 'acceptance_failure_rollback', 'state_mismatch',
  'missing_baseline', 'malformed_sha', 'archive_hash_mismatch', 'path_traversal', 'absolute_path',
  'duplicate_path', 'case_collision', 'forbidden_dir', 'binary_reject', 'symlink_reject', 'php_lint_fail',
  'lock_contention', 'acceptance_failure_rollback', 'forced_command_allow', 'forced_command_reject',
  'no_secret_output',
];

const haveBash = spawnSync('bash', ['-c', 'exit 0'], { encoding: 'utf8' }).status === 0;

test('the deployment harness script exists', () => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, HARNESS)), `${HARNESS} must exist`);
});

for (const scenario of [...new Set(SCENARIOS)]) {
  test(`deploy harness: ${scenario}`, (t) => {
    if (!haveBash) { t.skip('bash not available'); return; }
    const r = spawnSync('bash', [HARNESS, scenario], { cwd: REPO_ROOT, encoding: 'utf8', timeout: 120000 });
    const out = `${r.stdout || ''}\n${r.stderr || ''}`;
    assert.equal(r.status, 0, `scenario ${scenario} failed (exit ${r.status}):\n${out}`);
    assert.ok(/SCENARIO .*: PASS/.test(out), `scenario ${scenario} did not report PASS:\n${out}`);
  });
}
