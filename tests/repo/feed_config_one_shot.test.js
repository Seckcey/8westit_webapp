'use strict';

/**
 * Offline guard for the incident-bound 2026-08-30 identity-feed configuration repair. Reads repository
 * files only: no network, SSH, config, secret, production system, or filesystem mutation.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const WF = read('.github/workflows/milepost-feed-config-repair.yml');
const CI = read('.github/workflows/ci.yml');
const PACKAGE_WF = read('.github/workflows/milepost-feed-config-package.yml');
const RECEIVER = read('tools/deploy/receiver.sh');
const REMOTE = read('tools/deploy/run_feed_config_remote.sh');
const LAUNCHER = read('tools/deploy/feed_config_one_shot/launcher.sh');
const CONTROLLER = read('tools/deploy/feed_config_one_shot/Controller.php');
const CONFIG_SOURCE = read('tools/deploy/feed_config_one_shot/config_source_exec.py');
const INSTALLER = read('tools/deploy/feed_config_one_shot/install_tool_package.py');
const INSTALLER_TEST = read('tools/deploy/feed_config_one_shot/tests/install_tool_package_test.py');
const PROVENANCE = read('tools/deploy/feed_config_one_shot/package_provenance.py');
const PROVENANCE_TEST = read('tools/deploy/feed_config_one_shot/tests/package_provenance_test.py');
const README = read('tools/deploy/feed_config_one_shot/README.md');

function uncommented(text) {
  return text.split(/\r?\n/).filter((line) => !/^\s*#/.test(line)).join('\n');
}

function assertExactPackagePublicationRefGate(workflow) {
  assert.match(workflow, /name: Refresh exact origin main for publishing[\s\S]*if: \$\{\{ github\.event_name == 'push' && github\.ref == 'refs\/heads\/main' \}\}[\s\S]*ref: main[\s\S]*persist-credentials:\s*false[\s\S]*fetch-depth:\s*0[\s\S]*clean:\s*true/);
  assert.match(workflow, /case "\$GITHUB_EVENT_NAME:\$GITHUB_REF" in[\s\S]*push:refs\/heads\/main\)[\s\S]*pull_request:refs\/pull\/\*\/merge\)/);
  assert.match(workflow, /remote_main="\$\(git show-ref --verify --hash refs\/remotes\/origin\/main\)"/);
  assert.match(workflow, /\[\[ "\$remote_main" == "\$TOOL_REVISION" \]\]/);
  assert.match(workflow, /git rev-parse --verify 'refs\/remotes\/origin\/main\^\{commit\}'/);
  assert.match(workflow, /merge_base="\$\(git merge-base --all "\$TOOL_REVISION" refs\/remotes\/origin\/main\)"/);
  assert.match(workflow, /\[\[ "\$merge_base" == "\$TOOL_REVISION" \]\]/);
  assert.match(workflow, /git merge-base --is-ancestor "\$TOOL_REVISION" refs\/remotes\/origin\/main/);
  assert.match(workflow, /git merge-base --is-ancestor refs\/remotes\/origin\/main "\$TOOL_REVISION"/);
}

test('repair workflow is manual-only, main-tip gated twice, serialized, and protected', () => {
  const code = uncommented(WF);
  assert.match(code, /^on:\s*\n\s{2}workflow_dispatch:/m);
  for (const forbidden of ['push:', 'pull_request:', 'pull_request_target:', 'schedule:', 'workflow_run:', 'release:']) {
    assert.ok(!code.includes(forbidden), `workflow must not contain trigger ${forbidden}`);
  }
  assert.match(code, /group:\s*milepost-production-deployment/);
  assert.match(code, /cancel-in-progress:\s*false/);
  assert.match(code, /environment:\s*milepost-production/);
  assert.match(code, /permissions:\s*\n\s{2}contents:\s*read\s*\n\s{2}actions:\s*read/);
  assert.doesNotMatch(code, /permissions:\s*(?:write-all|read-all)|^\s+[a-z-]+:\s*write\s*$/m);
  assert.equal((code.match(/bash tools\/deploy\/validate_gate\.sh/g) || []).length, 2,
    'the current-main + latest-green-CI gate must run before and after the environment boundary');
  assert.equal((code.match(/EXPECTED_CURRENT_SHA:\s*\$\{\{ inputs\.expected_main_sha \}\}/g) || []).length, 2);
  assert.equal((code.match(/MP_DEPLOY_MODE:\s*audit/g) || []).length, 2);
  assert.match(code, /GITHUB_REF[^\n]*refs\/heads\/main/);
  assert.equal((code.match(/git merge-base --is-ancestor "\$INSTALLED_TOOL_SHA" "\$EXPECTED_MAIN_SHA"/g) || []).length, 2,
    'immutable tool containment must be proved before and after approval');
  assert.equal((code.match(/git diff --quiet "\$INSTALLED_TOOL_SHA" "\$EXPECTED_MAIN_SHA"/g) || []).length, 2,
    'all installed source paths must remain unchanged after the installed revision');
  assert.equal((code.match(/actions\/workflows\/milepost-feed-config-package\.yml\/runs\?head_sha=\$INSTALLED_TOOL_SHA&event=push&status=completed/g) || []).length, 2,
    'the exact installed-tool package workflow must be proved before and after approval');
  assert.equal((code.match(/\.path==\\"\.github\/workflows\/milepost-feed-config-package\.yml\\"/g) || []).length, 2);
  assert.equal((code.match(/\.name==\\"Milepost Feed Config Install Package\\"/g) || []).length, 2);
  assert.equal((code.match(/"\$package_conclusion" == success/g) || []).length, 2);
});

test('workflow pins every action and keeps secrets after both validation gates and confirmation', () => {
  const uses = [...WF.matchAll(/^\s*uses:\s*([^\s#]+)/gm)].map((match) => match[1]);
  assert.ok(uses.length > 0);
  for (const action of uses) {
    assert.match(action, /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+@[0-9a-f]{40}$/,
      'action must be pinned to a full commit: ' + action);
  }
  assert.equal((WF.match(/persist-credentials:\s*false/g) || []).length, 2);
  const secondGate = WF.lastIndexOf('bash tools/deploy/validate_gate.sh');
  const confirm = WF.indexOf('- name: Confirm exact repair stage');
  const secret = WF.indexOf('SSH_PRIVATE_KEY: ${{ secrets.MILEPOST_SSH_PRIVATE_KEY }}');
  const remote = WF.indexOf('bash tools/deploy/run_feed_config_remote.sh');
  assert.ok(secondGate > 0 && secondGate < confirm && confirm < secret && secret < remote,
    'both gates and exact confirmation must precede secret material and the remote operation');
  assert.doesNotMatch(WF.slice(0, secret), /\$\{\{\s*secrets\./);
});

test('workflow accepts only five fixed stages and requires exact separate phrases', () => {
  for (const mode of ['plan', 'apply', 'finalize', 'recover', 'rollback']) {
    assert.match(WF, new RegExp(`^\\s{10}- ${mode}$`, 'm'), `missing fixed mode ${mode}`);
  }
  for (const phrase of [
    'PLAN MILEPOST ID FEED REPAIR',
    'APPLY MILEPOST ID FEED REPAIR',
    'FINALIZE MILEPOST ID FEED REPAIR AFTER BROWSER ACCEPTANCE',
    'RECOVER MILEPOST ID FEED REPAIR',
    'ROLLBACK MILEPOST ID FEED REPAIR',
  ]) assert.ok(WF.includes(`required='${phrase}'`), `missing exact phrase ${phrase}`);
  assert.match(WF, /expected_readiness_sha256:\s*\n\s+description:/);
  assert.match(WF, /expected_main_sha:\s*\n\s+description:/);
  assert.match(WF, /installed_tool_sha:\s*\n\s+description:/);
  assert.match(WF, /\[\[ "\$EXPECTED_READINESS_SHA256" =~ \^\[0-9a-f\]\{64\}\$ \]\]/);
  assert.doesNotMatch(WF, /server_tooling_confirmation|TOOLS INSTALLED FOR/);
});

test('a later green main commit cannot replace or strand the immutable repair identity', () => {
  assert.equal((WF.match(/EXPECTED_SHA:\s*\$\{\{ inputs\.expected_main_sha \}\}/g) || []).length, 2,
    'only the current-main CI gate consumes expected_main_sha');
  assert.equal((WF.match(/INSTALLED_TOOL_SHA:\s*\$\{\{ inputs\.installed_tool_sha \}\}/g) || []).length, 3,
    'containment runs twice and runtime receives the immutable installed SHA once');
  const runtime = WF.slice(WF.indexOf('- name: Invoke the fixed controller'));
  assert.match(runtime, /INSTALLED_TOOL_SHA:\s*\$\{\{ inputs\.installed_tool_sha \}\}/);
  assert.doesNotMatch(runtime, /expected_main_sha|EXPECTED_MAIN_SHA|EXPECTED_SHA:/,
    'later main identity must never enter receiver/controller/runtime receipts');
  assert.match(REMOTE, /: "\$\{INSTALLED_TOOL_SHA:\?INSTALLED_TOOL_SHA is required\}"/);
  assert.doesNotMatch(REMOTE, /EXPECTED_MAIN_SHA|EXPECTED_SHA/);
  for (const source of [
    'Controller.php', 'StaticConfig.php', 'atomic_ops.py', 'config_source_exec.py',
    'install_tool_package.py', 'launcher.sh', 'receiver.sh',
  ]) {
    assert.equal((WF.match(new RegExp(source.replace('.', '\\.'), 'g')) || []).length, 2,
      `${source} must be re-proved unchanged on a later main commit`);
  }
});

test('untrusted dispatch inputs are env-only and cannot form a shell command', () => {
  for (const line of WF.split(/\r?\n/)) {
    if (!/\$\{\{\s*inputs\./.test(line)) continue;
    assert.match(line, /^\s+[A-Z0-9_]+:\s*\$\{\{\s*inputs\.[a-z0-9_]+\s*\}\}\s*$/,
      `dispatch input must enter only through an env mapping: ${line}`);
  }
  assert.doesNotMatch(WF, /run:\s*[^\n]*\$\{\{\s*inputs\./);
  assert.doesNotMatch(WF, /continue-on-error|\|\|\s*true/);
});

test('receiver and client map only exact literals and transmit only the bounded identity frame', () => {
  const expected = {
    plan: 'milepost-feed-config-plan-20260830',
    apply: 'milepost-feed-config-apply-20260830',
    finalize: 'milepost-feed-config-finalize-20260830',
    recover: 'milepost-feed-config-recover-20260830',
    rollback: 'milepost-feed-config-rollback-20260830',
  };
  for (const [mode, command] of Object.entries(expected)) {
    assert.ok(RECEIVER.includes(`${command})`), `receiver missing ${command}`);
    assert.match(REMOTE, new RegExp(`${mode}\\)\\s+readonly RCMD='${command}'`));
  }
  assert.match(RECEIVER, /RUNNER=feed_config; MODE=(?:plan|apply|finalize|recover|rollback)/);
  assert.match(RECEIVER, /esac\s+readonly RUNNER MODE\s+.*if \[\[ "\$RUNNER" == "feed_config" \]\]/s,
    'forced-command selection must be immutable before any sourced normal dependency');
  assert.match(RECEIVER, /raw=sys\.stdin\.buffer\.read\(107\)/);
  assert.match(RECEIVER, /\(\[0-9a-f\]\{40\}\).*\(\[0-9a-f\]\{64\}\)/s);
  assert.match(RECEIVER,
    /printf '%s\\n%s\\n' "\$expected_tool_sha" "\$expected_readiness_sha256"[\s\\]*\| \/usr\/bin\/sudo -n "\$FEED_CONFIG_LAUNCHER" "\$MODE"/);
  const feedDispatch = RECEIVER.indexOf('if [[ "$RUNNER" == "feed_config" ]]');
  const feedExit = RECEIVER.indexOf('exit "$rc"', feedDispatch);
  const deployLibrary = RECEIVER.indexOf('source "$HERE/lib.sh"');
  const receiverConfig = RECEIVER.indexOf('source "$CONF"');
  assert.ok(feedDispatch > 0 && feedExit > feedDispatch
    && deployLibrary > feedExit && receiverConfig > deployLibrary,
  'terminal feed-config dispatch must not depend on normal deploy lib.sh or receiver.conf');
  const fixedDispatch = RECEIVER.slice(
    feedDispatch,
    feedExit,
  );
  assert.doesNotMatch(fixedDispatch, /\[\[[^\n]*(?:-f|-x|-L)[^\n]*FEED_CONFIG_LAUNCHER/,
    'the unprivileged receiver must not traverse the root-only tool tree before sudo');
  assert.match(REMOTE,
    /printf '%s\\n%s\\n' "\$INSTALLED_TOOL_SHA" "\$EXPECTED_READINESS_SHA256"[\s\\]*\| ssh -F "\$HOME\/\.ssh\/milepost_config" milepost-production "\$RCMD"/);
  assert.doesNotMatch(REMOTE, /\b(?:tar|scp|rsync)\b/);
  assert.doesNotMatch(RECEIVER, /eval .*SSH_ORIGINAL_COMMAND/);
});

test('the fixed controller is outside the deployable portal tree and selected before archive intake', () => {
  const fixed = '/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh';
  assert.ok(RECEIVER.includes(`readonly FEED_CONFIG_LAUNCHER='${fixed}'`));
  const dispatch = RECEIVER.indexOf('if [[ "$RUNNER" == "feed_config" ]]');
  const archive = RECEIVER.indexOf('TMPD="$(mktemp -d ');
  assert.ok(dispatch > 0 && archive > dispatch, 'fixed identity-frame dispatch must happen before archive intake');
});

test('launcher routes through the physical post-bootstrap config supervisor and binds both revisions', () => {
  assert.match(LAUNCHER, /\/usr\/bin\/python3 -I "\$CONFIG_SOURCE_EXEC" "\$mode" "\$expected_tool_sha" "\$expected_readiness_sha256"/);
  assert.match(LAUNCHER, /install-readiness/);
  assert.match(CONTROLLER, /count\(\$argv\) !== 4/);
  assert.match(CONTROLLER, /8west\.milepost\.feed-config-repair\.locks\.v2/);
  assert.match(CONTROLLER, /8west\.milepost\.feed-config-repair\.terminal\.v2/);
  assert.ok(CONTROLLER.includes('dafa08808d17b84a366f9e18e940f790bcb35bb4'));
  assert.ok(CONTROLLER.includes('/srv/8west/apps/ewid/shared/config.php'));
  assert.ok(!CONTROLLER.includes("'/srv/8west/apps/ewid/current/config/config.php'"));
  assert.match(CONFIG_SOURCE, /legacy-state-\(\[0-9\]\{8\}T\[0-9\]\{6\}Z\)/);
  assert.match(CONFIG_SOURCE, /expected_release_name = "legacy-"/);
  assert.match(CONFIG_SOURCE, /F_DUPFD_CLOEXEC/);
});

test('deterministic installer and clean-host bootstrap tests are mandatory in Linux CI', () => {
  assert.match(CI,
    /sudo -n env PYTHONDONTWRITEBYTECODE=1[\s\\]+python3 -B tools\/deploy\/feed_config_one_shot\/tests\/install_tool_package_test\.py/);
  assert.match(CI, /grep -Eq '\^Ran 46 tests in ' <<<"\$installer_output"/);
  assert.match(CI, /grep -Fxq 'TOTAL 34' <<<"\$controller_output"/);
  assert.match(CI, /grep -Fxq 'SKIPPED 0' <<<"\$controller_output"/);
  assert.match(CI, /grep -Eq '\^Ran 39 tests in ' <<<"\$atomic_output"/);
  assert.match(CI, /grep -Eq '\^Ran 42 tests in ' <<<"\$config_output"/);
  assert.match(CI, /grep -Eq '\^Ran 4 tests in ' <<<"\$provenance_output"/);
  for (const variable of ['controller_output', 'atomic_output', 'config_output', 'installer_output', 'provenance_output']) {
    assert.ok(CI.includes(`<<<"$${variable}"`), `CI is missing the exact output gate for ${variable}`);
  }
  assert.match(CI, /grep -Fxq 'OK' <<<"\$installer_output"/);
  assert.ok(CI.includes("! grep -Eq '^OK \\(skipped=' <<<\"$installer_output\""));
  for (const name of [
    'Controller.php', 'StaticConfig.php', 'atomic_ops.py', 'config_source_exec.py',
    'install_tool_package.py', 'launcher.sh', 'receiver.sh',
  ]) assert.ok(INSTALLER.includes(`"${name}"`), `installer missing ${name}`);
  assert.match(INSTALLER_TEST, /def test_clean_host_bootstraps_readiness_only_after_base_install_and_can_resume/);
  assert.match(README, /clean host has no bootstrap circle/);
  assert.ok(!README.includes('/srv/8west/apps/ewid/current/config/config.php'));
});

test('merged-main package workflow builds the exact normalized artifact and uploads only on main', () => {
  const code = uncommented(PACKAGE_WF);
  assert.match(PACKAGE_WF, /^name: Milepost Feed Config Install Package$/m);
  assert.match(code, /^on:\s*\n\s{2}pull_request:\s*\n\s{2}push:\s*\n\s{4}branches:\s*\[main\]/m);
  assert.match(code, /runs-on:\s*ubuntu-24\.04/);
  assert.match(code, /fetch-depth:\s*0/);
  assert.match(code, /persist-credentials:\s*false/);
  assert.match(code, /group:\s*\$\{\{ github\.workflow \}\}-\$\{\{ github\.sha \}\}/);
  assert.match(code, /cancel-in-progress:\s*false/);
  assert.equal((PACKAGE_WF.match(/\[\[ "\$\(id -u\)" != 0 \]\]/g) || []).length, 2,
    'both provenance tests and artifact construction must fail if accidentally run as root');
  assert.doesNotMatch(code, /\$\{\{\s*secrets\./);
  for (const action of [...PACKAGE_WF.matchAll(/^\s*uses:\s*([^\s#]+)/gm)].map((match) => match[1])) {
    assert.match(action, /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+@[0-9a-f]{40}$/,
      'package workflow action must be pinned: ' + action);
  }
  assert.equal((PACKAGE_WF.match(/github\.event_name == 'push' && github\.ref == 'refs\/heads\/main'/g) || []).length, 3,
    'main-only refresh, upload, and receipt must share the exact publishing condition');
  assertExactPackagePublicationRefGate(PACKAGE_WF);
  assert.match(PACKAGE_WF, /name:\s*\$\{\{ steps\.package\.outputs\.artifact_name \}\}/);
  assert.match(PACKAGE_WF, /artifact_name="milepost-feed-config-install-\$TOOL_REVISION"/);
  assert.match(PACKAGE_WF, /retention-days:\s*7/);
  assert.match(PACKAGE_WF, /compression-level:\s*0/);
  assert.match(PACKAGE_WF, /overwrite:\s*false/);
  assert.match(PACKAGE_WF, /ARTIFACT_DIGEST" =~ \^\[0-9a-f\]\{64\}\$/);
  assert.doesNotMatch(PACKAGE_WF, /ARTIFACT_DIGEST" =~ \^sha256:/);
  assert.match(PACKAGE_WF, /\/bin\/chmod 0700 -- "\$artifact_root" "\$artifact_root\/package"/);
  assert.match(PACKAGE_WF, /\/bin\/chmod 0600 --/);
  assert.match(PACKAGE_WF, /install_tool_package\.py"[\s\\]+build "\$GITHUB_WORKSPACE" "\$artifact_root\/package"/);
  assert.doesNotMatch(PACKAGE_WF, /install_tool_package\.py"[\s\\]+install\b/);
  for (const field of [
    'artifact-id', 'artifact-url', 'artifact-digest', 'repo', 'workflow', 'run-id',
    'run-attempt', 'artifact-name', 'merged-sha', 'manifest-sha256', 'package-tree-sha256',
  ]) assert.ok(PACKAGE_WF.includes(`- ${field}:`), `job summary missing ${field}`);
});

test('package publication gate rejects remote-main and ancestry proof drift', () => {
  assert.doesNotThrow(() => assertExactPackagePublicationRefGate(PACKAGE_WF));
  const adversarialRewrites = [
    ['refs/remotes/origin/main', 'refs/remotes/origin/reviewed-main'],
    ['[[ "$remote_main" == "$TOOL_REVISION" ]]', '[[ "$remote_main" =~ ^[0-9a-f]{40}$ ]]'],
    ['git merge-base --all "$TOOL_REVISION" refs/remotes/origin/main', 'git merge-base --all HEAD^ refs/remotes/origin/main'],
    ['git merge-base --is-ancestor refs/remotes/origin/main "$TOOL_REVISION"', 'git merge-base --is-ancestor "$TOOL_REVISION" refs/remotes/origin/main'],
    ['pull_request:refs/pull/*/merge)', 'pull_request:refs/pull/*)'],
  ];
  for (const [trusted, drift] of adversarialRewrites) {
    assert.ok(PACKAGE_WF.includes(trusted), `test precondition missing: ${trusted}`);
    const rewritten = PACKAGE_WF.replace(trusted, drift);
    assert.throws(() => assertExactPackagePublicationRefGate(rewritten), assert.AssertionError,
      `publication gate accepted adversarial rewrite: ${drift}`);
  }
});

test('package provenance binds the exact Git bytes, canonical JSON tree, and zero-skip native tests', () => {
  const mapping = [
    ['Controller.php', 'tools/deploy/feed_config_one_shot/Controller.php'],
    ['StaticConfig.php', 'tools/deploy/feed_config_one_shot/StaticConfig.php'],
    ['atomic_ops.py', 'tools/deploy/feed_config_one_shot/atomic_ops.py'],
    ['config_source_exec.py', 'tools/deploy/feed_config_one_shot/config_source_exec.py'],
    ['install_tool_package.py', 'tools/deploy/feed_config_one_shot/install_tool_package.py'],
    ['launcher.sh', 'tools/deploy/feed_config_one_shot/launcher.sh'],
    ['receiver.sh', 'tools/deploy/receiver.sh'],
  ];
  const orderBlock = PROVENANCE.slice(PROVENANCE.indexOf('SOURCE_MAPPING:'), PROVENANCE.indexOf('MAX_TRANSPORT_BYTES:'));
  let cursor = -1;
  for (const [name, source] of mapping) {
    const entry = `("${name}", "${source}")`;
    const next = orderBlock.indexOf(entry);
    assert.ok(next > cursor, `canonical package mapping is wrong at ${name}`);
    cursor = next;
  }
  assert.match(orderBlock, /PACKAGE_ORDER:[^\n]*tuple\(name for name, _ in SOURCE_MAPPING\) \+ \("install-manifest\.json",\)/);
  assert.match(PROVENANCE, /tuple\(\(spec\.name, spec\.repository_path\) for spec in INSTALLER\.SOURCES\)[\s\S]*== SOURCE_MAPPING/);
  assert.match(PROVENANCE, /PROVENANCE_SCHEMA[^\n]*8west\.milepost\.feed-config-repair\.package-provenance\.v1/);
  assert.match(PROVENANCE, /TREE_SCHEMA[^\n]*8west\.milepost\.feed-config-repair\.package-tree\.v1/);
  assert.match(PROVENANCE, /PACKAGE_MODE:\s*Final\s*=\s*0o700/);
  assert.match(PROVENANCE, /TRANSPORT_FILE_MODE:\s*Final\s*=\s*0o600/);
  assert.match(PROVENANCE, /"schema": TREE_SCHEMA,[\s\S]*"package_mode": PACKAGE_MODE,[\s\S]*"files": file_tree/);
  assert.match(PROVENANCE, /"mode": TRANSPORT_FILE_MODE,[\s\S]*"size": snapshot\.size,[\s\S]*"sha256": snapshot\.sha256/);
  assert.match(PROVENANCE, /"schema": PROVENANCE_SCHEMA,[\s\S]*"tool_revision": revision,[\s\S]*"manifest_sha256": manifest_sha256,[\s\S]*"package_tree_sha256": package_tree_sha256/);
  assert.match(PROVENANCE, /status", "--porcelain=v1", "-z", "--untracked-files=all"/);
  assert.match(PROVENANCE, /refs\/replace/);
  assert.match(PROVENANCE, /GIT_CONFIG_KEY_0": "safe\.directory"/);
  assert.match(PROVENANCE, /package_source_content_mismatch/);
  assert.match(PROVENANCE, /arguments\[0\] in \("create", "verify"\)/);
  assert.match(PROVENANCE, /operation = create_provenance if arguments\[0\] == "create" else verify_provenance/);
  assert.match(PROVENANCE_TEST, /def test_coherent_package_rewrite_is_rejected_against_exact_git/);
  assert.match(PROVENANCE_TEST, /def test_wrong_artifact_revision_identity_is_rejected/);
  assert.match(PACKAGE_WF, /grep -Eq '\^Ran 4 tests in ' <<<"\$provenance_tests"/);
  assert.match(PACKAGE_WF, /grep -Fxq 'OK' <<<"\$provenance_tests"/);
  assert.ok(PACKAGE_WF.includes("! grep -Eq '^OK \\(skipped=' <<<\"$provenance_tests\""));
  assert.match(PACKAGE_WF, /grep -Fxq 'TOTAL 34' <<<"\$controller_output"/);
  assert.match(PACKAGE_WF, /grep -Fxq 'SKIPPED 0' <<<"\$controller_output"/);
  assert.match(PACKAGE_WF, /grep -Fxq 'FAILED 0' <<<"\$controller_output"/);
  assert.match(PACKAGE_WF, /grep -Eq '\^Ran 39 tests in ' <<<"\$atomic_output"/);
  assert.match(PACKAGE_WF, /grep -Eq '\^Ran 42 tests in ' <<<"\$config_output"/);
  assert.match(PACKAGE_WF, /sudo -n env -i[\s\S]*install_tool_package_test\.py/);
  assert.match(PACKAGE_WF, /grep -Eq '\^Ran 46 tests in ' <<<"\$installer_output"/);
  assert.ok(PACKAGE_WF.includes("! grep -Eq '^OK \\(skipped=' <<<\"$installer_output\""));
});

test('native Linux one-shot crash and inherited-lock tests are mandatory in CI', () => {
  assert.match(CI, /runs-on:\s*ubuntu-24\.04/);
  assert.match(CI, /php tools\/deploy\/feed_config_one_shot\/tests\/controller_test\.php/);
  assert.match(CI,
    /PYTHONDONTWRITEBYTECODE=1 python3 -B[\s\\]+tools\/deploy\/feed_config_one_shot\/tests\/atomic_ops_test\.py/);
  assert.match(CI,
    /PYTHONDONTWRITEBYTECODE=1 python3 -B[\s\\]+tools\/deploy\/feed_config_one_shot\/tests\/config_source_exec_test\.py/);
  assert.doesNotMatch(CI, /continue-on-error:[^\n]*true/);
});
