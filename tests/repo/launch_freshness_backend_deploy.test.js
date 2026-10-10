'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync, spawnSync } = require('node:child_process');
const root = path.resolve(__dirname, '../..');
const verifier = 'tools/deploy/verify_launch_freshness_backend.sh';
const bash = process.platform === 'win32' ? 'C:/Program Files/Git/bin/bash.exe' : 'bash';
const read = p => fs.readFileSync(path.join(root, p), 'utf8').replace(/\r\n/g, '\n');
const base = 'f7522b44a2d4380238400b6f8cff63af64a6c168';
const candidate = '4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537';
const productHead = 'ef0d48abad33bfa0e50bcbaafc95630468ed0347';
const productMerge = '7409b31f517e4576fc87ad18003851ce4a36135a';
const backendDigest = 'f4f7557543ce04a7c588d1bc9f71efb821295f4d820a003ff0f1eaa8347a79ad';
const toBash = p => p.replace(/\\/g, '/').replace(/^([A-Za-z]):/, (_, drive) => '/' + drive.toLowerCase());

test('launch delivery fixes one file in either direction and rejects caller-selected identities', () => {
  const refs = direction => execFileSync(bash, [verifier, 'refs', direction], { cwd: root, encoding: 'utf8' }).trim().split(/\s+/);
  assert.deepEqual(refs('forward'), [
    base, candidate, '1', '0', '450',
    '868d35cdb17f5d4022c36edb2c8149d8d907aaeef0d12849dece0f6c07ba622b',
    'e77c9542baaeab8061f3eaaddf4aa99cc5852b65bd666bea2895a85f5455328a',
    'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
  ]);
  assert.deepEqual(refs('rollback'), [
    candidate, base, '1', '0', '450',
    '40b2353003025d1080f057d87b62a191284406daa96d27b92078fc0e67913f9f',
    '9b0673a438b13ddb51c679283bbf3543f525fc09870005a2af7950992cd68366',
    'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
  ]);
  for (const args of [['refs', 'arbitrary'], ['refs', 'forward', base], ['verify', 'forward'], ['source'], ['product', productMerge]]) {
    assert.notEqual(spawnSync(bash, [verifier, ...args], { cwd: root }).status, 0);
  }
});

test('launch workflow retains the protected receiver gates and independently verifies both jobs', () => {
  const w = read('.github/workflows/deploy-launch-freshness-backend.yml');
  assert.match(w, /workflow_dispatch:/);
  assert.match(w, /GITHUB_REF.*refs\/heads\/main/);
  assert.match(w, /GITHUB_EVENT_NAME.*workflow_dispatch/);
  assert.match(w, /group: milepost-production-deployment\n  cancel-in-progress: false/);
  assert.match(w, /environment: milepost-production/);
  assert.match(w, /default: audit/);
  assert.equal(w.split('ref: ' + candidate).length - 1, 2);
  assert.equal(w.split('ref: ${{ github.sha }}').length - 1, 2);
  for (const script of ['validate_gate.sh', 'verify_launch_freshness_backend.sh product', 'verify_launch_freshness_backend.sh source', 'verify_launch_freshness_backend.sh verify']) {
    assert.equal(w.split('bash tools/deploy/' + script).length - 1, 2, script);
  }
  for (const script of ['build_release.sh', 'confirm_deploy.sh', 'ssh_setup.sh', 'run_remote.sh']) assert.ok(w.includes(script));
  assert.doesNotMatch(w, /inputs\.(?:source|target|candidate|artifact)|run-id:|repository:|signingAuthorized|agent\/signing/);
  const permissions = w.match(/^permissions:\n((?: {2}[a-z-]+: [a-z]+\n)+)/m);
  assert.ok(permissions, 'explicit workflow permissions are required');
  assert.deepEqual(Object.fromEntries(permissions[1].trim().split('\n').map(line => line.trim().split(/:\s*/))), {
    contents: 'read', actions: 'read', 'pull-requests': 'read',
  });
  assert.match(w, /needs: validate/);
  for (const action of w.matchAll(/uses:\s*([^@\s]+)@([^\s]+)/g)) assert.match(action[2], /^[a-f0-9]{40}$/);
  assert.match(w, /actions\/upload-artifact@/);
  assert.match(w, /actions\/download-artifact@/);
});

test('source and archive checks pin the full one-file commit and every payload file', () => {
  const s = read(verifier);
  assert.ok(s.includes(candidate + ' ' + base));
  assert.ok(s.includes("expected='portal/lib/desktop_control_v2.php'"));
  assert.match(s, /git -C "\$candidate" diff --name-only/);
  assert.match(s, /untracked-files=all/);
  assert.match(s, /fixed \$name manifest differs from review/);
  for (const fn of ['mp_inspect_and_extract_archive', 'mp_verify_changed_manifest', 'mp_verify_baseline_manifest', 'mp_verify_deletions_manifest', 'mp_check_changed_deleted_disjoint']) assert.ok(s.includes(fn));
  assert.match(s, /archive payload set differs from review/);
  assert.ok(s.includes(productHead));
  assert.ok(s.includes(productMerge));
  assert.ok(s.includes(backendDigest));
  assert.doesNotMatch(s, /private-acceptance|signingAuthorized|deploy_private|sudo/);
});

// Real Git ancestry, checkout cleanliness and SHA256 are exercised in a private
// synthetic repository. Only the immutable merge/hash pins in its copied verifier
// are replaced with synthetic equivalents; production files and GitHub are untouched.
function fixture(t, options = {}) {
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'launch-backend-gate-'));
  t.after(() => {
    assert.equal(path.dirname(path.resolve(tmp)), path.resolve(os.tmpdir()));
    assert.ok(path.basename(tmp).startsWith('launch-backend-gate-'));
    fs.rmSync(tmp, { recursive: true, force: true });
  });
  const repo = path.join(tmp, 'repo');
  const mock = path.join(tmp, 'mock');
  fs.mkdirSync(repo);
  fs.mkdirSync(mock);
  const git = (...args) => execFileSync('git', ['-c', 'core.autocrlf=false', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=' + toBash(path.join(tmp, 'no-hooks')), ...args], { cwd: repo, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
  git('init', '--quiet', '--initial-branch=main');
  git('config', 'user.name', 'Synthetic test');
  git('config', 'user.email', 'synthetic@example.invalid');
  const payload = '<?php\n// Synthetic launch backend fixture.\n';
  fs.mkdirSync(path.join(repo, 'portal/lib'), { recursive: true });
  fs.writeFileSync(path.join(repo, 'portal/lib/desktop_control_v2.php'), payload);
  git('add', '.');
  git('commit', '--quiet', '-m', 'Synthetic product');
  const merge = git('rev-parse', 'HEAD');
  const hash = crypto.createHash('sha256').update(payload).digest('hex');
  let script = read(verifier);
  assert.equal(script.split(productMerge).length - 1, 1);
  assert.equal(script.split(backendDigest).length - 1, 1);
  script = script.replace(productMerge, merge).replace(backendDigest, options.wrongHash ? '0'.repeat(64) : hash);
  fs.mkdirSync(path.join(repo, 'tools/deploy'), { recursive: true });
  fs.writeFileSync(path.join(repo, verifier), script);
  fs.writeFileSync(path.join(repo, 'tools/deploy/lib.sh'), read('tools/deploy/lib.sh'));
  if (options.unrelated) {
    git('checkout', '--quiet', '--orphan', 'unrelated');
    git('rm', '--quiet', '--cached', '-r', '.');
  }
  git('add', '.');
  git('commit', '--quiet', '-m', 'Synthetic controller');
  const controller = git('rev-parse', 'HEAD');
  const fields = {
    number: '679', merged: 'true', baseRepo: 'Seckcey/8westit_webapp', baseRef: 'main',
    headRepo: 'Seckcey/8westit_webapp', head: productHead, merge,
    ...options.pr,
  };
  const ci = (sha, overrides = {}) => Object.values({
    id: '3001', head: sha, branch: 'main', event: 'push', status: 'completed', conclusion: 'success', attempt: '1', ...overrides,
  }).join('\t') + '\n';
  const files = {
    PR: Object.values(fields).join('\t') + '\n',
    PRODUCT_CI: ci(merge, options.productCi),
    WINDOWS_CI: ci(merge, options.windowsCi),
    CONTROLLER_CI: ci(controller, options.controllerCi),
    CALLS: '',
  };
  const env = {
    ...process.env, GITHUB_REPOSITORY: 'Seckcey/8westit_webapp', GITHUB_REF: 'refs/heads/main',
    GITHUB_EVENT_NAME: 'workflow_dispatch', GITHUB_SHA: controller, GH_TOKEN: 'EXAMPLE_TOKEN',
    MOCK_PRODUCT_SHA: merge, MOCK_CONTROLLER_SHA: controller, MOCK_FAIL: options.apiFailure || '',
    ...options.env,
  };
  for (const [name, content] of Object.entries(files)) {
    const p = path.join(tmp, name);
    fs.writeFileSync(p, content);
    env['MOCK_' + name + '_FILE'] = toBash(p);
  }
  fs.writeFileSync(path.join(mock, 'gh'), [
    '#!/usr/bin/env bash',
    'set -euo pipefail',
    '[[ "$1" == api && "$3" == --jq ]] || exit 90',
    'printf "%s\\n" "$2" >> "$MOCK_CALLS_FILE"',
    'case "$2" in',
    '  repos/Seckcey/8westit_webapp/pulls/679) [[ "$MOCK_FAIL" != pr ]] || exit 91; cat "$MOCK_PR_FILE" ;;',
    '  "repos/Seckcey/8westit_webapp/actions/workflows/ci.yml/runs?head_sha=$MOCK_PRODUCT_SHA&event=push&per_page=100") [[ "$MOCK_FAIL" != ci ]] || exit 92; cat "$MOCK_PRODUCT_CI_FILE" ;;',
    '  "repos/Seckcey/8westit_webapp/actions/workflows/companion-launch.yml/runs?head_sha=$MOCK_PRODUCT_SHA&event=push&per_page=100") cat "$MOCK_WINDOWS_CI_FILE" ;;',
    '  "repos/Seckcey/8westit_webapp/actions/workflows/ci.yml/runs?head_sha=$MOCK_CONTROLLER_SHA&event=push&per_page=100") cat "$MOCK_CONTROLLER_CI_FILE" ;;',
    '  *) exit 93 ;;',
    'esac',
    '',
  ].join('\n'), { mode: 0o755 });
  if (options.dirty) fs.writeFileSync(path.join(repo, 'unreviewed'), 'untracked\n');
  const result = spawnSync(bash, ['-c', 'export PATH="$1:$PATH"; exec bash "$2" product', '--', toBash(mock), verifier], { cwd: repo, env, encoding: 'utf8' });
  assert.ifError(result.error);
  return { ...result, calls: fs.readFileSync(path.join(tmp, 'CALLS'), 'utf8'), merge, controller };
}

test('merged product proof accepts only the reviewed product and current controller CI', async t => {
  await t.test('valid merged product and all three push proofs pass', t => {
    const r = fixture(t);
    assert.equal(r.status, 0, r.stderr + r.stdout);
    assert.match(r.stdout + r.stderr, /reviewed product verified/);
    assert.equal(r.calls.trim().split('\n').length, 4);
    assert.ok(r.calls.includes('companion-launch.yml/runs?head_sha=' + r.merge));
    assert.ok(r.calls.includes('ci.yml/runs?head_sha=' + r.controller));
    assert.doesNotMatch(r.calls, /status=completed/);
  });
  const cases = [
    ['unmerged product', { pr: { merged: 'false' } }, /exact reviewed, merged product/],
    ['wrong PR number', { pr: { number: '680' } }, /exact reviewed, merged product/],
    ['foreign base repository', { pr: { baseRepo: 'other/repo' } }, /exact reviewed, merged product/],
    ['wrong base branch', { pr: { baseRef: 'preview' } }, /exact reviewed, merged product/],
    ['foreign head repository', { pr: { headRepo: 'other/repo' } }, /exact reviewed, merged product/],
    ['changed reviewed head', { pr: { head: 'a'.repeat(40) } }, /exact reviewed, merged product/],
    ['different merge commit', { pr: { merge: 'b'.repeat(40) } }, /exact reviewed, merged product/],
    ['missing merge commit', { pr: { merge: '' } }, /exact reviewed, merged product/],
    ['merge outside main history', { unrelated: true }, /not in the controller main history/],
    ['wrong merged backend bytes', { wrongHash: true }, /backend differs/],
    ['untracked controller changes', { dirty: true }, /trusted main checkout changed/],
    ['wrong controller SHA', { env: { GITHUB_SHA: 'a'.repeat(40) } }, /trusted main checkout changed/],
    ['foreign controller repository', { env: { GITHUB_REPOSITORY: 'other/repo' } }, /authenticated manual main/],
    ['non-main controller', { env: { GITHUB_REF: 'refs/heads/preview' } }, /authenticated manual main/],
    ['non-manual event', { env: { GITHUB_EVENT_NAME: 'push' } }, /authenticated manual main/],
    ['missing authentication', { env: { GH_TOKEN: '' } }, /authenticated manual main/],
    ['PR API failure', { apiFailure: 'pr' }, /could not read reviewed PR679/],
    ['CI API failure', { apiFailure: 'ci' }, /could not read latest product CI/],
    ['failed product push', { productCi: { conclusion: 'failure' } }, /latest push CI/],
    ['queued newer product push', { productCi: { status: 'queued', conclusion: '' } }, /latest push CI/],
    ['wrong CI commit', { productCi: { head: 'a'.repeat(40) } }, /latest push CI/],
    ['wrong CI branch', { productCi: { branch: 'preview' } }, /latest push CI/],
    ['PR-only CI cannot substitute', { productCi: { event: 'pull_request' } }, /latest push CI/],
    ['missing CI run', { productCi: { id: '' } }, /latest push CI/],
    ['failed Windows product CI', { windowsCi: { conclusion: 'failure' } }, /latest push CI/],
    ['pending Windows product CI', { windowsCi: { status: 'in_progress', conclusion: '' } }, /latest push CI/],
    ['failed controller push', { controllerCi: { conclusion: 'failure' } }, /latest push CI/],
    ['pending controller rerun', { controllerCi: { status: 'in_progress', conclusion: '' } }, /latest push CI/],
  ];
  for (const [name, options, message] of cases) {
    await t.test(name, t => {
      const r = fixture(t, options);
      assert.notEqual(r.status, 0, name);
      assert.match(r.stdout + r.stderr, message, name);
    });
  }
});
