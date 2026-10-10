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
// A Node child of pwsh must not resolve PowerShell 7 modules inside Windows PS5.1.
const psOptions = { encoding: 'utf8', env: process.platform === 'win32'
  ? { ...process.env, PSModulePath: path.join(process.env.SystemRoot, 'System32/WindowsPowerShell/v1.0/Modules') }
  : process.env };

test('private authorization pins the complete reviewed source pair and defaults to disabled', () => {
  assert.equal(policy.schemaVersion, 2);
  assert.equal(typeof policy.signingAuthorized, 'boolean');
  if (!policy.signingAuthorized) {
    for (const key of ['executionApproval', 'backendReadyReceipt', 'expiresAtUtc']) assert.equal(policy[key], null);
  } else {
    assert.deepEqual(Object.keys(policy.executionApproval).sort(), ['approvedAtUtc', 'approvedBy', 'reference']);
    assert.deepEqual(Object.keys(policy.backendReadyReceipt).sort(), ['evidenceReference', 'evidenceSha256', 'kind', 'milepostSourceCommit', 'safeharborSourceCommit', 'verifiedAtUtc', 'verifiedBy']);
    assert.equal(policy.backendReadyReceipt.verifiedBy, 'codex:local:01a12151-7a43-7c02-893a-9f87ccbb8705');
    assert.equal(policy.backendReadyReceipt.evidenceReference, 'sha256:' + policy.backendReadyReceipt.evidenceSha256);
    const duration = Date.parse(policy.expiresAtUtc) - Date.parse(policy.executionApproval.approvedAtUtc);
    assert.ok(duration > 0 && duration <= 86400000);
  }
  assert.equal(policy.candidateCommit, '9dd51331b6c5916f31cad74c11a178f3cd791168');
  assert.equal(policy.baseCommit, 'd749cd03674e7a13982296f28c5155f323fd67e4');
  assert.equal(policy.variant, 'Full');
  assert.equal(policy.targetComputer, '8WV-FRANKIE');
  const { createHash } = require('node:crypto');
  const digest = lines => createHash('sha256').update(lines.join('\n') + '\n').digest('hex');
  const expected = {
    milepost: [37, '5ba224ef8e06006ad6b9e542a04a198d43f83a75e1e87dab23179defe42b654f', '1a5a1809710c0d7233a80dabbbf4284075dafdac95c23a04609fac50f75041de', 'c4d96275ffe851c274b849ede4214eff4d3e0037b33f163ff3e7e1b02088c0f1'],
    safeharbor: [16, 'e510a893b04a3987bf9d4c5fdb5237d37ec330ab2e5888689369877b2e63e72b', '1acaf340491cd4ad78e9213fe65fff5eb90f8b507883eb1a34d2a59f89c2a989', 'd9dd4071d55ec4295b5451bfff62e36381c0ee019ede8ad10e00dc1c8fcf7f36'],
  };
  for (const [name, [count, inventory, raw, ancestry]] of Object.entries(expected)) {
    const source = policy[name];
    assert.equal(source.files.length, count);
    assert.equal(new Set(source.files.map(f => f.path)).size, count);
    assert.equal(source.inventorySha256, inventory);
    assert.equal(digest(source.files.map(f => ['path','status','oldMode','newMode','oldBlob','newBlob','bytes','sha256'].map(k => f[k]).join('\t'))), inventory);
    assert.equal(digest(source.files.map(f => `:${f.oldMode} ${f.newMode} ${f.oldBlob} ${f.newBlob} ${f.status}\t${f.path}`)), raw);
    assert.equal(digest(source.ancestry), ancestry);
    for (const pin of [inventory, raw, ancestry, source.sourceArchiveSha256, source.baseCommit, source.candidateCommit]) assert.ok(checker.includes(pin), pin);
  }
  assert.equal(policy.safeharbor.candidateCommit, '4b1ff4fdf7efc4519f140de78f4d2cde6494c6bc');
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
  assert.equal((executable.match(/ref: 9dd51331b6c5916f31cad74c11a178f3cd791168/g) || []).length, 2);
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
  const output = execFileSync(shell, ['-NoProfile', '-File', path.join(REPO_ROOT, 'agent/signing/PrivateAcceptancePolicy.Tests.ps1')], psOptions);
  assert.match(output, /246 private acceptance policy checks passed/);
});

test('MSI proof validates exact embedded cabinets before comparing eleven installed file bytes', () => {
  assert.match(receipt, /OpenDatabase\(\$Msi, 0\)/);
  assert.match(receipt, /Get-PrivateMsiPayload \$msi \$payload \$sevenZip \$extract/);
  assert.match(receipt, /Get-PrivatePackagedProof \$payload \$extracted/);
  assert.match(receipt, /\$SevenZip x \$Msi 'cab1\.cab' 'cab2\.cab' 'cab3\.cab'/);
  assert.match(receipt, /Assert-PrivateArchiveFiles \$inner \$expected \$true[\s\S]*\$SevenZip x \$cabPath/);
  assert.match(receipt, /StringComparer\]::Ordinal/);
  assert.match(receipt, /Spanning cabinet refused/);
  assert.doesNotMatch(receipt, /\$SevenZip x \$Msi "-o\$extract"/i);
  const shell = process.platform === 'win32' ? 'powershell.exe' : 'pwsh';
  const output = execFileSync(shell, ['-NoProfile', '-File', path.join(REPO_ROOT, 'agent/signing/PrivateAcceptancePayload.Tests.ps1')], psOptions);
  assert.match(output, /47 private acceptance payload checks passed/);
});

test('trusted main independently pins actual runtime notices and icon inputs', () => {
  for (const pin of [
    '9e7c59c05cc1ce5677b1f94e835b2ac038ca3be14504e78d558eacdb0ea3f55d',
    'd17f227e4df5da1600391338865ce0f3055211760a36688f816941d58232d8dc',
    '9d71575ecfd9a843fc1677b0efb08053c6ba9fd686a0de1a6f5382fd3c220915',
    'aa5e89edcbbd01fc3fb188a527d8bdc0da5812305cab220c84348c14ea427288',
    '3c505dc54be731583470ef3584e5cb96d60df7add3e7e36294cf4dea8316a5cb',
    '453899ae368467c6576144ce9c5693e307d95769ce127877a0f3faa0214c5fff',
    '5aa937b51bf74a8b468f951cc813423377a80f821c02837fab1ab2d43681a422',
  ]) assert.ok(receipt.includes(pin), pin);
  assert.match(receipt, /Get-AuthenticodeSignature -LiteralPath \$Executable/);
  assert.match(receipt, /Get-PrivateRuntimeProof \$payload.CodexRuntimeExe \$payload.CodexRuntimeLicense \$payload.CodexRuntimeNotice/);
  assert.match(receipt, /Test-WestyIcon.ps1/);
  assert.match(checker, /'rev-list','--reverse','--topo-order','--parents'/);
  assert.match(checker, /'diff','--raw','--no-abbrev','--no-renames'/);
  assert.match(checker, /private-candidate-full-source.tar/);
  assert.doesNotMatch(executable, /8_west_helpdesk|PRIVATE_.*TOKEN|cross.repo/);
});

test('runtime proof accepts only exact consistent LF or CRLF raw notice pairs', () => {
  const shell = process.platform === 'win32' ? 'powershell.exe' : 'pwsh';
  const output = execFileSync(shell, ['-NoProfile', '-File', path.join(REPO_ROOT, 'agent/signing/PrivateAcceptanceRuntime.Tests.ps1')], psOptions);
  assert.match(output, /44 private acceptance runtime checks passed/);
});
