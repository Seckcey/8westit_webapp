'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');
const read = p => fs.readFileSync(path.join(REPO_ROOT, p), 'utf8').replace(/\r\n/g, '\n');
const workflow = read('.github/workflows/sign-private-acceptance.yml');
const executable = workflow.split('\n').filter(l => !/^\s*#/.test(l)).join('\n');
const checker = read('agent/signing/Test-PrivateAcceptanceCandidate.ps1');
const receipt = read('agent/signing/New-PrivateAcceptanceReceipt.ps1');
const policy = JSON.parse(read('agent/signing/private-acceptance-allowlist.json'));

test('private authorization has a bounded lifecycle and pins the exact reviewed fourteen-file candidate', () => {
  assert.equal(typeof policy.signingAuthorized, 'boolean');
  if (!policy.signingAuthorized) {
    assert.equal(policy.executionApproval, null);
    assert.equal(policy.backendReadyReceipt, null);
    assert.equal(policy.expiresAtUtc, null);
  } else {
    assert.deepEqual(Object.keys(policy.executionApproval).sort(), ['approvedAtUtc', 'approvedBy', 'reference']);
    for (const value of [policy.executionApproval.approvedBy, policy.executionApproval.reference, policy.backendReadyReceipt]) {
      assert.equal(typeof value, 'string');
      assert.ok(value.trim().length > 0 && value.length <= 512);
    }
    for (const value of [policy.executionApproval.approvedAtUtc, policy.expiresAtUtc]) {
      assert.equal(typeof value, 'string');
      assert.match(value, /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);
      assert.equal(new Date(value).toISOString(), value.replace('Z', '.000Z'));
    }
    const duration = Date.parse(policy.expiresAtUtc) - Date.parse(policy.executionApproval.approvedAtUtc);
    assert.ok(duration > 0 && duration <= 24 * 60 * 60 * 1000);
  }
  assert.equal(policy.candidateCommit, 'a0b53d50bee6450daa2bfcff7fd6652f7114b202');
  assert.equal(policy.baseCommit, 'e68b28abfd0214a70d356af0dd9f1d43c1a7f427');
  assert.equal(policy.files.length, 14);
  assert.equal(new Set(policy.files.map(f => f.path)).size, 14);
  assert.equal(policy.variant, 'Full');
  assert.equal(policy.targetComputer, '8WV-FRANKIE');
});

test('lane is manual main-only, with no unreviewed actions or write/publication surface', () => {
  assert.match(executable, /on:\n  workflow_dispatch:/);
  assert.doesNotMatch(executable, /^\s+(push|pull_request|pull_request_target|schedule|workflow_run|release):/m);
  assert.equal((executable.match(/if: github.event_name == 'workflow_dispatch' && github.ref == 'refs\/heads\/main'/g) || []).length, 2);
  assert.match(executable, /permissions: \{\}/);
  assert.match(executable, /group: milepost-release-signing\n  cancel-in-progress: false/);
  assert.doesNotMatch(executable, /secrets\.|contents: write|actions: write|packages: write|attestations: write|self-hosted|\b(?:ssh|scp|msiexec|git push|gh release)\b|sign-release\.yml|Variant Both|Variant Lite/);
  const actions = [...executable.matchAll(/uses: (\S+)/g)].map(m => m[1]);
  const permitted = new Set([
    'actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0',
    'azure/login@a457da9ea143d694b1b9c7c869ebb04ebe844ef5',
    'actions/upload-artifact@ea165f8d65b6e75b540449e92b4886f43607fa02',
  ]);
  assert.equal(actions.length, 6);
  for (const action of actions) assert.ok(permitted.has(action), action);
});

test('preflight has no signing identity and sign job repeats main-controlled admission', () => {
  const preflight = executable.split('\n  sign:')[0];
  assert.doesNotMatch(preflight, /id-token|environment:|azure\/login/);
  const sign = executable.split('\n  sign:')[1];
  assert.match(sign, /needs: preflight/);
  assert.match(sign, /environment: milepost-signing/);
  assert.equal((sign.match(/id-token: write/g) || []).length, 1);
  assert.equal((executable.match(/ref: a0b53d50bee6450daa2bfcff7fd6652f7114b202/g) || []).length, 2);
  assert.doesNotMatch(executable, /ref:.*inputs\.candidate/);
  assert.match(sign, /Revalidate immediately before OIDC[\s\S]*Test-PrivateAcceptanceCandidate[\s\S]*uses: azure\/login/);
  assert.match(sign, /Revalidate and build[\s\S]*Test-PrivateAcceptanceCandidate[\s\S]*build-templates\.ps1 -Variant Full -SigningMode Production/);
  assert.equal((executable.match(/persist-credentials: false/g) || []).length, 4);
});

test('artifact output follows independent source, signature and extraction verification', () => {
  assert.match(executable, /New-PrivateAcceptanceReceipt\.ps1[\s\S]*uses: actions\/upload-artifact/);
  assert.match(executable, /retention-days: 7/);
  assert.doesNotMatch(executable, /if:.*always\(/);
  assert.match(receipt, /Assert-PrivatePeerSigners \$thumbprints\[0\] \$thumbprints\[1\]/);
  assert.match(receipt, /Invoke-PrivateAcceptanceAdmission/g);
  assert.match(receipt, /Packaged bytes differ from verified build/);
  assert.match(receipt, /installationAuthorized=\$false/);
  assert.doesNotMatch(receipt, /&\s+msiexec|New-SelfSignedCertificate|Import-Certificate|Cert:\\/);
  assert.match(checker, /Compare-Object[\s\S]*RawLines/);
  assert.match(checker, /Canonical source archive does not match review/);
  assert.match(checker, /\[DateTimeOffset\]\$Now = \[DateTimeOffset\]::UtcNow/);
  assert.doesNotMatch(executable, /-Now\b/);
});

test('real policy helpers reject hostile source, authorization and signature cases without side effects', () => {
  const shell = process.platform === 'win32' ? 'powershell.exe' : 'pwsh';
  const output = execFileSync(shell, ['-NoProfile', '-File', path.join(REPO_ROOT, 'agent/signing/PrivateAcceptancePolicy.Tests.ps1')], { encoding: 'utf8' });
  assert.match(output, /private acceptance policy checks passed/);
});
