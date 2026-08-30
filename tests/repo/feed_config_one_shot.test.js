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
const RECEIVER = read('tools/deploy/receiver.sh');
const REMOTE = read('tools/deploy/run_feed_config_remote.sh');

function uncommented(text) {
  return text.split(/\r?\n/).filter((line) => !/^\s*#/.test(line)).join('\n');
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
  assert.equal((code.match(/EXPECTED_CURRENT_SHA:\s*\$\{\{ inputs\.expected_sha \}\}/g) || []).length, 2);
  assert.equal((code.match(/MP_DEPLOY_MODE:\s*audit/g) || []).length, 2);
  assert.match(code, /GITHUB_REF[^\n]*refs\/heads\/main/);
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
  const confirm = WF.indexOf('- name: Confirm exact repair stage and installed server tool');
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
  assert.match(WF, /MILEPOST FEED REPAIR TOOLS INSTALLED FOR \$EXPECTED_SHA/);
});

test('untrusted dispatch inputs are env-only and cannot form a shell command', () => {
  for (const line of WF.split(/\r?\n/)) {
    if (!/\$\{\{\s*inputs\./.test(line)) continue;
    assert.match(line, /^\s+[A-Z_]+:\s*\$\{\{\s*inputs\.[a-z_]+\s*\}\}\s*$/,
      `dispatch input must enter only through an env mapping: ${line}`);
  }
  assert.doesNotMatch(WF, /run:\s*[^\n]*\$\{\{\s*inputs\./);
  assert.doesNotMatch(WF, /continue-on-error|\|\|\s*true/);
});

test('receiver and client map only exact literals and transmit no payload', () => {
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
  assert.match(RECEIVER, /\/usr\/bin\/sudo -n "\$FEED_CONFIG_LAUNCHER" "\$MODE" <\/dev\/null/);
  const fixedDispatch = RECEIVER.slice(
    RECEIVER.indexOf('if [[ "$RUNNER" == "feed_config" ]]'),
    RECEIVER.indexOf('# Read the release archive'),
  );
  assert.doesNotMatch(fixedDispatch, /\[\[[^\n]*(?:-f|-x|-L)[^\n]*FEED_CONFIG_LAUNCHER/,
    'the unprivileged receiver must not traverse the root-only tool tree before sudo');
  assert.match(REMOTE, /ssh -F "\$HOME\/\.ssh\/milepost_config" milepost-production "\$RCMD" <\/dev\/null/);
  assert.doesNotMatch(REMOTE, /\b(?:tar|scp|rsync)\b/);
  assert.doesNotMatch(RECEIVER, /eval .*SSH_ORIGINAL_COMMAND/);
});

test('the fixed controller is outside the deployable portal tree and selected before archive intake', () => {
  const fixed = '/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh';
  assert.ok(RECEIVER.includes(`readonly FEED_CONFIG_LAUNCHER='${fixed}'`));
  const dispatch = RECEIVER.indexOf('if [[ "$RUNNER" == "feed_config" ]]');
  const archive = RECEIVER.indexOf('TMPD="$(mktemp -d ');
  assert.ok(dispatch > 0 && archive > dispatch, 'fixed no-payload dispatch must happen before archive intake');
});

test('native Linux one-shot crash and inherited-lock tests are mandatory in CI', () => {
  assert.match(CI, /runs-on:\s*ubuntu-24\.04/);
  assert.match(CI, /php tools\/deploy\/feed_config_one_shot\/tests\/controller_test\.php/);
  assert.match(CI,
    /PYTHONDONTWRITEBYTECODE=1 python3 -B tools\/deploy\/feed_config_one_shot\/tests\/atomic_ops_test\.py/);
  assert.doesNotMatch(CI, /continue-on-error:[^\n]*true/);
});
