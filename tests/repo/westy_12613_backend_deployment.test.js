'use strict';

// Focused source/artifact and workflow boundary checks. All fixtures are local,
// built from the pinned Git objects already present in CI's full-depth checkout.
// No production, network, database, provider, or native input operation.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

// Keep each fixed historical route against its closed trusted controller.
// Current private signing controls are covered by their separate fixtures.
const routes = [
  {
    version: '1.26.13', id: '12613',
    old: 'cc25a818ba03312d7dd0880b247db24904cf0d1f',
    candidate: 'f068406c6e6f07df85d89f073384eee8e31776ea',
    safeharbor: 'd35c657a185e06d54d1012b87fe4fff8f0284a40',
    forward: ['13', '0', '445'], rollback: ['9', '4', '449'],
    policyController: 'b0a80417186c6d99d9bbb234d793181f95a0d663',
    payload: 'files/lib/computer_clock.php',
  },
  {
    version: '1.26.14', id: '12614',
    old: 'f068406c6e6f07df85d89f073384eee8e31776ea',
    candidate: 'd749cd03674e7a13982296f28c5155f323fd67e4',
    safeharbor: 'c0bab8901e7fbfcb25275dfa7696a9b7c66c93e0',
    forward: ['4', '0', '449'], rollback: ['4', '0', '449'],
    policyController: '5b66a331270d8b5b9dd61452080f94af15fdd0b9',
    payload: 'files/lib/desktop_control_v2.php',
  },
];

for (const route of routes) test.describe('fixed backend route ' + route.version, () => {
const WF = '.github/workflows/deploy-westy-' + route.id + '-backend.yml';
const VERIFY = 'tools/deploy/verify_westy_' + route.id + '_backend.sh';
const OLD = route.old;
const CANDIDATE = route.candidate;
const SH = route.safeharbor;
const read = rel => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const unix = value => value.replaceAll('\\', '/').replace(/^([A-Za-z]):\//, (_, drive) => '/' + drive.toLowerCase() + '/');
const hash = value => crypto.createHash('sha256').update(value).digest('hex');
const bash = (process.platform === 'win32'
  ? ['C:\\Program Files\\Git\\bin\\bash.exe', 'bash'] : ['bash'])
  .find(cmd => spawnSync(cmd, ['-c', 'exit 0']).status === 0);
const pwsh = ['pwsh', process.env.PSHome && path.join(process.env.PSHome, 'pwsh.exe')]
  .filter(Boolean).find(cmd => spawnSync(cmd, ['-NoProfile', '-Command', 'exit 0']).status === 0);
const wf = read(WF);
const job = name => {
  const match = wf.match(new RegExp('^  ' + name + ':\\n([\\s\\S]*?)(?=^  [a-z]+:|$(?![\\s\\S]))', 'm'));
  assert.ok(match, 'missing job ' + name);
  return match[1];
};
const step = (jobName, name) => {
  const match = job(jobName).match(new RegExp('^      - name: ' + name + '\\n([\\s\\S]*?)(?=^      - name:|$(?![\\s\\S]))', 'm'));
  assert.ok(match, 'missing step ' + name);
  return match[1];
};
const runBlock = (jobName, name) => {
  const match = step(jobName, name).match(/        run: \|\n((?:          .*\n|          \n)+)/);
  assert.ok(match, 'missing run block ' + name);
  return match[1].replace(/^          /gm, '');
};
const run = (cmd, args, options = {}) => spawnSync(cmd, args, {
  encoding: 'utf8', cwd: REPO_ROOT, timeout: 180000, maxBuffer: 4 * 1024 * 1024, ...options,
});
const ok = result => {
  assert.equal(result.status, 0, (result.stdout || '') + (result.stderr || '') + (result.error || ''));
  return result.stdout.trim();
};
const refuse = (result, pattern) => {
  assert.equal(result.error, undefined, 'a spawn failure or timeout is not a demonstrated refusal');
  assert.ok(Number.isInteger(result.status), 'refusal requires a known native exit code');
  assert.notEqual(result.status, 0, 'unexpected acceptance: ' + result.stdout);
  if (pattern) assert.match(result.stdout + result.stderr, pattern);
};
const shell = (script, args = [], options = {}) => run(bash, ['-c', script, '--', ...args], options);

let root;
let archives;
test.before(() => {
  assert.ok(bash, 'Bash is required for the actual artifact verifier');
  assert.ok(pwsh, 'PowerShell is required for the actual source-checking run block');
  ok(run('php', ['-v']));
  for (const sha of [OLD, CANDIDATE, route.policyController].filter(Boolean)) {
    ok(run('git', ['cat-file', '-e', sha + '^{commit}']));
  }
  root = fs.mkdtempSync(path.join(os.tmpdir(), 'westy-' + route.id + '-route-test-'));
  archives = {};
  for (const [direction, current, target] of [['forward', OLD, CANDIDATE], ['rollback', CANDIDATE, OLD]]) {
    const out = path.join(root, direction);
    assert.equal(fs.existsSync(out), false);
    ok(run(bash, [unix(path.join(REPO_ROOT, 'tools/deploy/build_release.sh')), current, target, unix(out)]));
    archives[direction] = path.join(out, 'milepost-release.tar.gz');
  }
});
test.after(() => {
  if (root) {
    assert.equal(path.dirname(root), path.resolve(os.tmpdir()));
    assert.ok(path.basename(root).startsWith('westy-' + route.id + '-route-test-'));
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('manual exact inputs, read-only permissions, shared environment and serialization', () => {
  assert.deepEqual([...wf.matchAll(/^      ([a-z_]+):$/gm)].map(m => m[1]),
    ['expected_main_sha', 'direction', 'mode', 'confirmation']);
  assert.match(wf, /^on:\n  workflow_dispatch:/m);
  assert.doesNotMatch(wf, /^  (push|pull_request|pull_request_target|schedule|workflow_run|release|repository_dispatch):/m);
  assert.match(wf, /permissions:\n  contents: read\n  actions: read\n/);
  assert.match(wf, /concurrency:\n  group: milepost-production-deployment\n  cancel-in-progress: false/);
  assert.match(job('deploy'), /environment: milepost-production/);
  assert.doesNotMatch(job('validate'), /secrets\.|environment:/);
  assert.match(wf, /options:\n          - audit\n          - deploy\n        default: audit/);
  assert.match(wf, /options:\n          - forward\n          - rollback\n        default: forward/);
  assert.equal((wf.match(/persist-credentials: false/g) || []).length, 4);
  assert.equal((wf.match(/fetch-depth: 0/g) || []).length, 4);
  assert.equal((wf.match(new RegExp('ref: ' + CANDIDATE, 'g')) || []).length, 2);
  assert.equal((wf.match(/ref: \$\{\{ github.sha \}\}/g) || []).length, 2);
  const actions = [...wf.matchAll(/uses: ([^\s]+)/g)].map(m => m[1]);
  const allowed = new Set([
    'actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0',
    'actions/upload-artifact@b4b15b8c7c6ac21ea08fcf65892d2ee8f75cf882',
    'actions/download-artifact@fa0a91b85d4f404e444e00e005971372dc801d16',
  ]);
  assert.equal(actions.length, 6);
  actions.forEach(action => assert.ok(allowed.has(action), action));
  assert.doesNotMatch(step('deploy', 'Download verified same-run archive'), /run-id:|repository:|github-token:/);
  assert.match(step('validate', 'Build and verify fixed backend artifact'),
    /bash "\$GITHUB_WORKSPACE\/trusted-main\/tools\/deploy\/build_release.sh"/);
  assert.doesNotMatch(wf, /\b(?:ssh|scp|curl)\s|continue-on-error:|secrets\.(?!MILEPOST_SSH_PRIVATE_KEY|MILEPOST_SSH_KNOWN_HOSTS)/);
});

test('both proof passes and existing confirmation precede the first SSH secret', () => {
  const deploy = job('deploy');
  const boundary = deploy.indexOf('secrets.MILEPOST_SSH_PRIVATE_KEY');
  assert.ok(boundary > 0);
  for (const marker of ['validate_gate.sh', 'Assert-PrivateCandidateSource', path.basename(VERIFY) + ' verify', 'confirm_deploy.sh']) {
    assert.ok(deploy.indexOf(marker) > 0 && deploy.indexOf(marker) < boundary, marker);
  }
  assert.ok(deploy.indexOf('ssh_setup.sh') < deploy.indexOf('run_remote.sh'));
  for (const name of ['Verify current main and latest push CI', 'Verify exact reviewed source']) {
    assert.equal(runBlock('validate', name), runBlock('deploy', name), name + ' must repeat unchanged');
  }
  const source = runBlock('deploy', 'Verify exact reviewed source');
  assert.ok(source.includes(CANDIDATE) && source.includes(SH));
  assert.match(source, /Assert-PrivateAcceptanceScope/);
  assert.doesNotMatch(source, /Invoke-PrivateAcceptanceAdmission|Assert-PrivateAcceptancePolicy/);
  assert.doesNotMatch(wf, /revalidate_after_approval\.sh|MP_MIGRATION|migrate|adopt|recovery/);
  for (const block of wf.split('        run: |\n').slice(1)) {
    assert.doesNotMatch(block.split(/(?=^      - name:)/m)[0], /\$\{\{/,
      'untrusted expressions must be passed through environment variables');
  }
});

test('fixed tuples cannot be replaced by environment values or additional arguments', () => {
  const verifier = unix(path.join(REPO_ROOT, VERIFY));
  const refs = direction => run(bash, [verifier, 'refs', direction], {
    env: { ...process.env, EXPECTED_CURRENT_SHA: 'a'.repeat(40), TARGET_SHA: 'b'.repeat(40) },
  });
  assert.deepEqual(ok(refs('forward')).split('\t').slice(0, 5), [OLD, CANDIDATE, ...route.forward]);
  assert.deepEqual(ok(refs('rollback')).split('\t').slice(0, 5), [CANDIDATE, OLD, ...route.rollback]);
  for (const direction of ['', 'Forward', 'main', CANDIDATE, 'forward;exit 0']) refuse(refs(direction));
  refuse(run(bash, [verifier, 'refs', 'forward', CANDIDATE]));
  const imported = shell('before="$(set +o)"; source "$1"; after="$(set +o)"; [[ "$before" == "$after" ]]', [verifier], { cwd: root });
  ok(imported);
  assert.equal(imported.stdout, '');
});

function verify(direction, archive, extraEnv = {}) {
  const scratch = fs.mkdtempSync(path.join(root, 'scratch-'));
  const result = run(bash, [unix(path.join(REPO_ROOT, VERIFY)), 'verify', direction, unix(archive)],
    { env: { ...process.env, TMPDIR: unix(scratch), ...extraEnv } });
  assert.deepEqual(fs.readdirSync(scratch), [], 'verification must clean its own scratch on success and refusal');
  return result;
}
function sidecar(archive) {
  fs.writeFileSync(archive + '.sha256', hash(fs.readFileSync(archive)) + '  milepost-release.tar.gz\n');
}
function mutation(name, mutate) {
  const dir = fs.mkdtempSync(path.join(root, name + '-'));
  for (const item of ['files', 'manifests']) fs.cpSync(path.join(root, 'forward', item), path.join(dir, item), { recursive: true });
  mutate(dir);
  const archive = path.join(dir, 'milepost-release.tar.gz');
  ok(shell('tar -C "$1" -czf "$2" files manifests', [unix(dir), unix(archive)]));
  sidecar(archive);
  return archive;
}

test('actual forward and inverse artifacts match all fixed manifests and payload bytes', () => {
  for (const direction of ['forward', 'rollback']) assert.match(ok(verify(direction, archives[direction])), /artifact verified/);
  refuse(verify('rollback', archives.forward), /fixed baseline manifest/);
  refuse(verify('forward', archives.rollback), /fixed baseline manifest/);
});

test('metadata source, counts, shape, duplicates and malformed JSON are refused', () => {
  const cases = [
    ['target', obj => { obj.targetSha = OLD; }],
    ['current', obj => { obj.expectedCurrentSha = CANDIDATE; }],
    ['count', obj => { obj.changedCount = Number(route.forward[0]) - 1; }],
    ['type', obj => { obj.baselineCount = route.forward[2]; }],
    ['extra', obj => { obj.unreviewed = true; }],
    ['missing', obj => { delete obj.kind; }],
  ];
  for (const [name, change] of cases) {
    const archive = mutation(name, dir => {
      const file = path.join(dir, 'manifests/release-metadata.json');
      const obj = JSON.parse(fs.readFileSync(file, 'utf8'));
      change(obj); fs.writeFileSync(file, JSON.stringify(obj));
    });
    refuse(verify('forward', archive), /metadata/);
  }
  for (const [name, text] of [['duplicate', '{"kind":"x","kind":"y"}'], ['malformed', '{"kind":']]) {
    refuse(verify('forward', mutation(name, dir => fs.writeFileSync(path.join(dir, 'manifests/release-metadata.json'), text))), /metadata/);
  }
});

test('changed modes, baseline drift, deletion drift, payload tampering and extras are refused', () => {
  for (const name of ['baseline', 'changed', 'deletions']) {
    const archive = mutation(name, dir => {
      const file = path.join(dir, 'manifests/' + name + '.tsv');
      const old = fs.readFileSync(file, 'utf8');
      fs.writeFileSync(file, name === 'changed' ? old.replace('100644', '100755') : old + '\n');
    });
    refuse(verify('forward', archive), /manifest differs/);
  }
  const payload = route.payload;
  refuse(verify('forward', mutation('payload', dir => fs.appendFileSync(path.join(dir, payload), '\nchanged\n'))), /sha256 mismatch/);
  refuse(verify('forward', mutation('missing-payload', dir => fs.unlinkSync(path.join(dir, payload)))), /staged file missing/);
  refuse(verify('forward', mutation('extra-payload', dir => fs.writeFileSync(path.join(dir, 'files/lib/unreviewed.php'), '<?php'))), /payload set/);
});

test('checksum failure, truncated gzip, size cap and unexpected archive member are refused', () => {
  const broken = path.join(fs.mkdtempSync(path.join(root, 'broken-')), 'milepost-release.tar.gz');
  fs.copyFileSync(archives.forward, broken);
  fs.writeFileSync(broken + '.sha256', '0'.repeat(64) + '  milepost-release.tar.gz\n');
  refuse(verify('forward', broken), /checksum mismatch/);
  fs.writeFileSync(broken, fs.readFileSync(broken).subarray(0, -8)); sidecar(broken);
  refuse(verify('forward', broken), /gzip did not decompress cleanly.*truncated/);
  refuse(verify('forward', archives.forward, { MP_MAX_ARCHIVE_BYTES: '1' }), /archive too large/);
  refuse(verify('forward', mutation('unexpected', dir => fs.writeFileSync(path.join(dir, 'manifests/extra.json'), '{}'))), /disallowed entry/);
});

test('actual workflow main gate refuses a stale controller, failing latest CI, unknown mode and direction', () => {
  const bin = fs.mkdtempSync(path.join(root, 'fake-gh-'));
  fs.writeFileSync(path.join(bin, 'gh'), '#!/usr/bin/env bash\ncase "$2" in\n*/git/ref/heads/main) printf "%s\\n" "$FAKE_MAIN" ;;\n*/actions/workflows/ci.yml/runs\\?*) printf "%s\\n" "$FAKE_CI" ;;\n*) exit 88 ;;\nesac\n', { mode: 0o755 });
  const controller = 'a'.repeat(40);
  const gate = runBlock('deploy', 'Verify current main and latest push CI');
  const invoke = changes => shell('export PATH="$1:$PATH"; shift\n' + gate, [unix(bin)], {
    env: { ...process.env, GH_TOKEN: 'test', GITHUB_REF: 'refs/heads/main',
      GITHUB_SHA: controller, GITHUB_REPOSITORY: 'Seckcey/8westit_webapp', EXPECTED_SHA: controller,
      FAKE_MAIN: controller, FAKE_CI: 'success', MP_DEPLOY_MODE: 'audit', WESTY_DIRECTION: 'forward', ...changes },
  });
  ok(invoke({}));
  refuse(invoke({ GITHUB_REF: 'refs/heads/unreviewed' }), /refs\/heads\/main/);
  refuse(invoke({ EXPECTED_SHA: CANDIDATE }), /expected_sha != github.sha/);
  refuse(invoke({ FAKE_MAIN: 'b'.repeat(40) }), /current tip/);
  refuse(invoke({ FAKE_CI: 'failure' }), /latest completed push/);
  refuse(invoke({ FAKE_CI: '' }), /latest completed push/);
  refuse(invoke({ MP_DEPLOY_MODE: 'migrate' }), /unsupported mode/);
  refuse(invoke({ WESTY_DIRECTION: 'main' }), /unknown fixed/);
});

test('actual source proof accepts the fixed clean candidate and refuses controller, source and policy drift', () => {
  const workspace = fs.mkdtempSync(path.join(root, 'source-'));
  const trusted = path.join(workspace, 'trusted-main');
  const selected = path.join(workspace, 'selected-candidate');
  fs.mkdirSync(path.join(trusted, 'agent/signing'), { recursive: true });
  for (const name of ['Test-PrivateAcceptanceCandidate.ps1', 'private-acceptance-allowlist.json']) {
    const destination = path.join(trusted, 'agent/signing', name);
    if (route.policyController) {
      const historical = run('git', ['show', route.policyController + ':agent/signing/' + name]);
      ok(historical);
      fs.writeFileSync(destination, historical.stdout);
    } else {
      fs.copyFileSync(path.join(REPO_ROOT, 'agent/signing', name), destination);
    }
  }
  ok(run('git', ['init', '-q', trusted]));
  ok(run('git', ['-C', trusted, 'add', '.']));
  ok(run('git', ['-C', trusted, '-c', 'user.name=Local Test', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'trusted fixture']));
  const controller = ok(run('git', ['-C', trusted, 'rev-parse', 'HEAD']));
  ok(run('git', ['clone', '--shared', '--no-checkout', '--quiet', REPO_ROOT, selected]));
  ok(run('git', ['-C', selected, '-c', 'core.autocrlf=false', 'checkout', '--quiet', '--detach', CANDIDATE]));
  const script = path.join(workspace, 'source-proof.ps1');
  fs.writeFileSync(script, runBlock('deploy', 'Verify exact reviewed source'));
  const invoke = changes => {
    const temp = fs.mkdtempSync(path.join(workspace, 'run-'));
    return run(pwsh, ['-NoProfile', '-File', script], { cwd: trusted, env: {
      ...process.env, GITHUB_SHA: controller, GITHUB_WORKSPACE: workspace, RUNNER_TEMP: temp, ...changes,
    } });
  };
  assert.match(ok(invoke({})), /Exact source verified/);
  refuse(invoke({ GITHUB_SHA: 'b'.repeat(40) }), /Trusted main checkout changed/);
  fs.writeFileSync(path.join(selected, 'unreviewed.txt'), 'dirty');
  refuse(invoke({}), /Candidate checkout changed/);
  fs.unlinkSync(path.join(selected, 'unreviewed.txt'));
  ok(run('git', ['-C', selected, 'checkout', '--quiet', '--detach', OLD]));
  refuse(invoke({}));
  ok(run('git', ['-C', selected, 'checkout', '--quiet', '--detach', CANDIDATE]));
  const policyPath = path.join(trusted, 'agent/signing/private-acceptance-allowlist.json');
  const policy = JSON.parse(fs.readFileSync(policyPath, 'utf8'));
  policy.safeharbor.candidateCommit = 'b'.repeat(40);
  fs.writeFileSync(policyPath, JSON.stringify(policy));
  ok(run('git', ['-C', trusted, 'add', '.']));
  ok(run('git', ['-C', trusted, '-c', 'user.name=Local Test', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'changed policy fixture']));
  refuse(invoke({ GITHUB_SHA: ok(run('git', ['-C', trusted, 'rev-parse', 'HEAD'])) }), /Fixed backend source binding changed/);
});

});
