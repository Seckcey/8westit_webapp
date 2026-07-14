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
  // core behaviors
  'audit_success', 'audit_drift', 'noop_deploy', 'changed_deploy', 'new_file_deploy', 'deletion_deploy',
  'config_preserved', 'rollback_on_failure', 'acceptance_failure_rollback', 'state_mismatch',
  'missing_baseline', 'malformed_sha', 'archive_hash_mismatch',
  // C1 — malicious archives rejected before extraction (sentinel proves no outside write)
  'archive_member_traversal', 'archive_member_absolute', 'archive_symlink_member', 'archive_hardlink_member',
  'archive_oversize', 'archive_empty', 'archive_unexpected_toplevel',
  // C2 — CI gate (latest push run) + post-approval revalidation
  'gate_pass', 'latest_ci_failed', 'post_approval_drift',
  // C3 — race-free gate, state validation, count-not-in-exit
  'live_drift_with_state', 'over_255_discrepancies', 'lock_before_baseline', 'state_extra_content',
  'state_multiple_shas', 'state_symlink',
  // C4 — universal rollback at the final state-write stage + prior-state restoration
  'state_write_failure_rollback',
  // C5 — rename/move/copy delta, git tree-mode rejection, strict metadata
  'rename_deploy', 'move_out_deploy', 'move_in_deploy', 'copy_deploy', 'git_symlink_reject',
  'git_gitlink_reject', 'metadata_count_mismatch', 'metadata_malformed_json', 'metadata_duplicate_key',
  // C6 — canonical roots + script-local receiver config
  'backup_inside_public_html', 'state_inside_public_html', 'receiver_config_override_rejected',
  // C7 — receiver/SSH hardening + detached checksum
  'ssh_var_injection', 'archive_checksum_mismatch',
  // C8 — acceptance URL safety
  'unsafe_acceptance_url',
  // manifest-level attacks + original guards
  'path_traversal', 'absolute_path', 'duplicate_path', 'case_collision', 'forbidden_dir', 'binary_reject',
  'symlink_reject', 'php_lint_fail', 'lock_contention', 'forced_command_allow', 'forced_command_reject',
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
