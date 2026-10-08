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
    assert.equal(policy.backendReadyReceipt.verifiedBy, 'codex:local:01a11ca3-b30d-7890-a5e4-d3d8ec190e1e');
    assert.equal(policy.backendReadyReceipt.evidenceReference, 'sha256:' + policy.backendReadyReceipt.evidenceSha256);
    const duration = Date.parse(policy.expiresAtUtc) - Date.parse(policy.executionApproval.approvedAtUtc);
    assert.ok(duration > 0 && duration <= 86400000);
  }
  assert.equal(policy.candidateCommit, '71b20143bed6760e0faeb70482e1f5a31890c519');
  assert.equal(policy.baseCommit, '054210ee23b012eebfc807793c1643bba8faf363');
  assert.equal(policy.variant, 'Full');
  assert.equal(policy.targetComputer, '8WV-FRANKIE');
  const { createHash } = require('node:crypto');
  const digest = lines => createHash('sha256').update(lines.join('\n') + '\n').digest('hex');
  const expected = {
    milepost: [145, '10fffe49833c1972137b8af5878024dc3d6041558fc0df63312c5bfc7b43e50a', 'd1c7c36f650136ab5ddd1764574c573faf86c72732d444d1b67a9c8e2d0c930f', 'adde452bd95b2c894b39f0962881e60d60e4c5f726dbe776f3879205705c65f5'],
    safeharbor: [47, 'a050080fedcb437848727268c838dadb44f9a36e854d955ba064cd83e2a280f1', 'f6b9617fe163b49c0ee89721d3b232eee408df2f1c970d8f0f5722e654411d38', '95a91abe43f8c57181204f4c7b8adfea861d8a68a1295943c70539cb3fb30140'],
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
  assert.equal(policy.safeharbor.candidateCommit, '9c5e6b25728a2d4bb28ca8dcd52453155b1a506a');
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
  assert.equal((executable.match(/ref: 71b20143bed6760e0faeb70482e1f5a31890c519/g) || []).length, 2);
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
  assert.match(output, /200 private acceptance policy checks passed/);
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
    '1eafbdb0aa8ffccc2f91bbe5ef41539e3b0668a514b62932732efc95d7aed7eb',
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
