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
const { selected } = require('../../tools/ci/plan');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const HARNESS = 'tools/deploy/tests/run_scenarios.sh';

const SCENARIOS = [
  // Harness self-protection - checked setup, canonical recursive removal, and exact cleanup status
  'cleanup_guard_success', 'cleanup_guard_adversarial', 'cleanup_exit_status_success',
  // core behaviors
  'audit_success', 'audit_drift', 'noop_deploy', 'changed_deploy', 'new_file_deploy', 'deletion_deploy',
  'config_preserved', 'config_missing_releases_lock', 'rollback_on_failure', 'acceptance_failure_rollback',
  'reload_runs_before_acceptance', 'reload_failure_rolls_back', 'receiver_reload_conf_wins', 'state_mismatch',
  'missing_baseline', 'malformed_sha', 'archive_hash_mismatch',
  // C11 — bounded archive resource use (bomb/members/file/total/sparse/truncated/corrupt)
  'archive_decompression_bomb', 'archive_too_many_members', 'archive_member_too_large',
  'archive_total_too_large', 'archive_sparse_entry', 'archive_truncated_listing', 'archive_corrupt',
  'remote_staging_cleanup',
  // C18 — complete/valid gzip decompression
  'gzip_crc_corrupt', 'gzip_truncated_footer', 'gzip_partial_corrupt', 'uncompressed_at_limit',
  'uncompressed_one_over',
  // C1 — malicious archives rejected before extraction (sentinel proves no outside write)
  'archive_member_traversal', 'archive_member_absolute', 'archive_symlink_member', 'archive_hardlink_member',
  'archive_empty', 'archive_unexpected_toplevel',
  // C2 + private-repo main-tip hotfix — gate reads the main tip via the REST API (no git fetch)
  'gate_pass', 'gate_main_moved', 'gate_api_failure', 'gate_malformed_tip', 'gate_empty_tip',
  'gate_no_token_leak', 'no_git_fetch_in_gates', 'latest_ci_failed', 'post_approval_drift',
  // C3 — race-free gate, state validation, count-not-in-exit
  'live_drift_with_state', 'over_255_discrepancies', 'lock_before_baseline', 'state_extra_content',
  'state_multiple_shas', 'state_symlink',
  // C4/C17 — universal + verified rollback
  'state_write_failure_rollback', 'rollback_incomplete',
  // C5 — rename/move/copy delta, git tree-mode rejection, strict metadata
  'rename_deploy', 'move_out_deploy', 'move_in_deploy', 'copy_deploy', 'git_symlink_reject',
  'git_gitlink_reject', 'metadata_count_mismatch', 'metadata_malformed_json', 'metadata_duplicate_key',
  // C13 — live-tree symlink/special escapes
  'live_symlink_dir_escape', 'live_special_fifo',
  // C19 — exact live Unix modes + byte-for-byte state restoration
  'live_mode_0666', 'live_mode_0777', 'state_rollback_exact',
  // C20 — reject live hard links
  'live_hardlink_reject',
  // C14 — strict baseline manifest
  'baseline_bad_mode', 'baseline_dup_path', 'baseline_unsafe_path', 'baseline_bad_fields',
  'changed_and_deleted_conflict',
  // C15 — git file modes
  'mode_new_executable', 'mode_644_to_755', 'mode_755_to_644', 'mode_only_change', 'mode_rollback_restore',
  // C16 — race-safe lock ownership
  'lock_ownership_race', 'pilot_window_refuses_deploy', 'pilot_stop_marker_refuses_deploy',
  'pilot_lock_contention_refuses_deploy', 'pilot_audit_ignores_control_state',
  // C6 — canonical roots + script-local receiver config
  'backup_inside_app_root', 'state_inside_app_root', 'receiver_config_override_rejected',
  // Phase 1E.2 — EC2 root retargeting (DocumentRoot relationship + broad-root denylist) + adopt bootstrap
  'ec2_docroot_relationship_wrong', 'ec2_broad_root_rejected',
  'adopt_success', 'adopt_state_exists', 'adopt_mismatch', 'adopt_target_not_current',
  // C12/C17 — receiver temp cleanup + no acceptance override
  'receiver_cleanup_audit', 'receiver_cleanup_deploy', 'receiver_cleanup_validation_fail',
  'receiver_cleanup_apply_fail', 'receiver_no_http_override',
  // C21 — receiver.conf is the sole source for every optional cap
  'receiver_env_cleared', 'receiver_cap_reaches_remote', 'receiver_cap_default_when_omitted',
  'caps_hard_ceiling', 'path_backslash_contracts',
  // C7 — receiver/SSH hardening + detached checksum
  'ssh_setup_default_port', 'ssh_setup_custom_port', 'ssh_setup_key_validation_failure',
  'ssh_setup_known_host_failure', 'ssh_setup_unexpected_failure_status', 'ssh_var_injection',
  'archive_checksum_mismatch',
  // C8 — acceptance URL safety
  'unsafe_acceptance_url',
  // manifest-level attacks + original guards
  'path_traversal', 'absolute_path', 'duplicate_path', 'case_collision', 'forbidden_dir', 'binary_reject',
  'symlink_reject', 'php_lint_fail', 'lock_contention', 'forced_command_allow', 'forced_command_reject',
  'no_secret_output',
];

const haveBash = spawnSync('bash', ['-c', 'exit 0'], { encoding: 'utf8' }).status === 0;

function makeProbeDirectory(t) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-harness-probe-'));
  t.after(() => {
    for (const entry of fs.readdirSync(directory)) {
      const target = path.join(directory, entry);
      assert.ok(!fs.lstatSync(target).isDirectory(), `unexpected probe subdirectory: ${target}`);
      fs.unlinkSync(target);
    }
    fs.rmdirSync(directory);
  });
  return directory;
}

function writeExecutable(file, contents) {
  fs.writeFileSync(file, contents, 'utf8');
  fs.chmodSync(file, 0o755);
}

function runHarnessProbe(scenario, environment = {}) {
  return spawnSync('bash', [HARNESS, scenario], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
    timeout: 120000,
    env: { ...process.env, ...environment },
  });
}

test('the deployment harness script exists', () => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, HARNESS)), `${HARNESS} must exist`);
});

test('deploy harness: repository-root resolution failure preserves the exact status', (t) => {
  if (!haveBash) { t.skip('bash not available'); return; }
  const directory = makeProbeDirectory(t);
  const bashEnv = path.join(directory, 'root-failure.sh');
  writeExecutable(bashEnv, '#!/usr/bin/env bash\ncd() { return 75; }\n');
  const r = runHarnessProbe('cleanup_exit_status_success', { BASH_ENV: bashEnv });
  const out = `${r.stdout || ''}\n${r.stderr || ''}`;
  assert.equal(r.status, 75, `root-resolution failure status was not preserved:\n${out}`);
  assert.match(out, /repository root \(status 75\)/, `root-resolution refusal was not reported:\n${out}`);
});

test('deploy harness: mktemp failure preserves the exact status and creates no workspace', (t) => {
  if (!haveBash) { t.skip('bash not available'); return; }
  const directory = makeProbeDirectory(t);
  const bashEnv = path.join(directory, 'mktemp-failure.sh');
  writeExecutable(bashEnv, '#!/usr/bin/env bash\nmktemp() { return 76; }\n');
  const r = runHarnessProbe('cleanup_exit_status_success', { BASH_ENV: bashEnv });
  const out = `${r.stdout || ''}\n${r.stderr || ''}`;
  assert.equal(r.status, 76, `mktemp failure status was not preserved:\n${out}`);
  assert.match(out, /harness workspace \(status 76\)/, `mktemp refusal was not reported:\n${out}`);
});

test('deploy harness: successful cleanup preserves an incoming failure status', (t) => {
  if (!haveBash) { t.skip('bash not available'); return; }
  const r = runHarnessProbe('cleanup_exit_status_failure');
  const out = `${r.stdout || ''}\n${r.stderr || ''}`;
  assert.equal(r.status, 23, `incoming failure status was not preserved:\n${out}`);
  assert.match(out, /intentional harness failure/, `intentional failure was not reported:\n${out}`);
  assert.doesNotMatch(out, /cleanup failed/, `successful cleanup was reported as failed:\n${out}`);
});

for (const [name, scenario, expectedStatus] of [
  ['success', 'cleanup_exit_status_success', 77],
  ['pre-existing failure', 'cleanup_exit_status_failure', 23],
]) {
  test(`deploy harness: cleanup failure is reported after ${name}`, (t) => {
    if (!haveBash) { t.skip('bash not available'); return; }
    const directory = makeProbeDirectory(t);
    const bashEnv = path.join(directory, 'cleanup-failure.sh');
    writeExecutable(bashEnv, '#!/usr/bin/env bash\nrm() { return 77; }\n');
    const r = runHarnessProbe(scenario, { BASH_ENV: bashEnv });
    const out = `${r.stdout || ''}\n${r.stderr || ''}`;
    assert.equal(r.status, expectedStatus, `final status was not preserved correctly:\n${out}`);
    assert.match(out, /cleanup failed \(status 77\)/, `cleanup failure was not reported:\n${out}`);
  });
}

for (const scenario of [...new Set(SCENARIOS)]) {
  test(`deploy harness: ${scenario}`, { skip: !selected('deploy') && 'deployment inputs unchanged' }, (t) => {
    if (!haveBash) { t.skip('bash not available'); return; }
    const r = spawnSync('bash', [HARNESS, scenario], { cwd: REPO_ROOT, encoding: 'utf8', timeout: 120000 });
    const out = `${r.stdout || ''}\n${r.stderr || ''}`;
    assert.equal(r.status, 0, `scenario ${scenario} failed (exit ${r.status}):\n${out}`);
    assert.ok(/SCENARIO .*: PASS/.test(out), `scenario ${scenario} did not report PASS:\n${out}`);
  });
}
