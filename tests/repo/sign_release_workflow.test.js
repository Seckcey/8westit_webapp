'use strict';

/**
 * RELEASE-SIGNING WORKFLOW GUARD — approved signing sprint (2026-07-19, Mary + Frankie).
 *
 * `.github/workflows/sign-release.yml` is the ONLY place production Authenticode signing happens.
 * These guards pin its posture so a drive-by edit cannot quietly turn it into something else:
 *   - manual dispatch ONLY (no push/PR/schedule/release/workflow_run trigger), main-only, exact
 *     main-tip SHA equality, exact expected-version interlocks, and the literal confirmation phrase;
 *   - the `milepost-signing` environment with OIDC (job-scoped id-token) and ZERO `secrets.`
 *     references — the six identifiers are non-secret environment VARIABLES;
 *   - it signs through the existing Phase 1C pipeline (build-templates → Invoke-MilepostAuthenticode)
 *     with an independent verify pass and the Phase 1D evidence emitter;
 *   - output is workflow artifacts ONLY: no server access, no deploy step, no SSH;
 *   - honesty survives: signing is NOT rollout — the wider-rollout gate stays CLOSED and the
 *     delivery-mode flip stays a separate founder decision;
 *   - `ci.yml` stays test-only: it gains no signing credential, environment, or OIDC surface.
 *
 * Reads files only. No network, no signing, no production system.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

// Negative scans must police EXECUTABLE content, not documentation: the workflow's header honestly
// says "no PFX, no client secret, no SSH", and the emitter's docblock says "no upload" — prose that
// would trip a naive scan of the raw text (same rationale as stripPsComments in the readiness guard).
const stripYamlComments = (s) => s.split('\n').filter((l) => !/^\s*#/.test(l)).join('\n');
const stripPsComments = (s) => s.replace(/<#[\s\S]*?#>/g, ' ').replace(/(^|\s)#.*$/gm, '$1');

const executableUses = (workflow) => workflow.split('\n').flatMap((line, index) => {
  if (/^\s*#/.test(line)) return [];
  const match = /^\s*uses\s*:\s*(.*?)\s*$/.exec(line);
  if (!match) return [];
  let value = match[1].replace(/\s+#.*$/, '').trim();
  if ((value.startsWith("'") && value.endsWith("'")) ||
      (value.startsWith('"') && value.endsWith('"'))) {
    value = value.slice(1, -1);
  }
  return [{ line: index + 1, value }];
});

const APPROVED_SIGNING_ACTIONS = new Map([
  ['actions/checkout', '9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0'], // v7.0.0
  ['azure/login', 'a457da9ea143d694b1b9c7c869ebb04ebe844ef5'], // v2.3.0
  ['actions/upload-artifact', 'ea165f8d65b6e75b540449e92b4886f43607fa02'], // v4.6.2
]);

const assertOnlyApprovedSigningActions = (workflow) => {
  const entries = executableUses(workflow);
  for (const [action, sha] of APPROVED_SIGNING_ACTIONS) {
    const prefix = `${action}@`;
    const matches = entries.filter(({ value }) => value.toLowerCase().startsWith(prefix));
    assert.strictEqual(matches.length, 1,
      `${action} must have exactly one executable uses entry (found ${matches.length})`);
    assert.strictEqual(matches[0].value, `${action}@${sha}`,
      `${action} must use only the reviewed immutable commit SHA`);
  }
  const expected = [...APPROVED_SIGNING_ACTIONS].map(([action, sha]) => `${action}@${sha}`).sort();
  const actual = entries.map(({ value }) => value).sort();
  assert.deepStrictEqual(actual, expected,
    'sign-release.yml must contain no executable uses entry outside the reviewed action allowlist');
};

const stepRunScript = (workflow, stepName) => {
  const lines = workflow.split('\n');
  const nameLine = lines.findIndex((line) => line.trim() === `- name: ${stepName}`);
  assert.notStrictEqual(nameLine, -1, `missing workflow step: ${stepName}`);
  const stepIndent = lines[nameLine].match(/^\s*/)[0].length;
  let stepEnd = lines.length;
  for (let i = nameLine + 1; i < lines.length; i += 1) {
    const match = /^(\s*)- name:/.exec(lines[i]);
    if (match && match[1].length === stepIndent) {
      stepEnd = i;
      break;
    }
  }
  const runLine = lines.slice(nameLine + 1, stepEnd)
    .findIndex((line) => /^\s*run:\s*\|\s*$/.test(line));
  assert.notStrictEqual(runLine, -1, `missing run block for workflow step: ${stepName}`);
  const absoluteRunLine = nameLine + 1 + runLine;
  const runIndent = lines[absoluteRunLine].match(/^\s*/)[0].length;
  return lines.slice(absoluteRunLine + 1, stepEnd)
    .map((line) => line.slice(Math.min(line.length, runIndent + 2)))
    .join('\n');
};

const compactExecutablePs = (script) => stripPsComments(script).replace(/\s+/g, ' ').trim();

const assertRefusalContract = (script, checks) => {
  const executable = compactExecutablePs(script);
  for (const { label, condition, refusal } of checks) {
    const required = `if (${condition}) { throw ${refusal} }`;
    assert.ok(executable.includes(required), `${label} must fail closed with its pinned REFUSED check`);
  }
};

const WF_REL = '.github/workflows/sign-release.yml';
const WF = read(WF_REL);
const WFX = stripYamlComments(WF);   // executable YAML only, for negative scans
const CI = read('.github/workflows/ci.yml');
const DEPLOY = read('.github/workflows/deploy-production.yml');

test('sign-release.yml is manual dispatch ONLY — no automatic trigger of any kind', () => {
  assert.ok(/^on:\s*\n\s+workflow_dispatch:/m.test(WF), 'the only top-level trigger must be workflow_dispatch');
  for (const [label, re] of [
    ['push trigger', /^\s+push:/m],
    ['pull_request trigger', /^\s+pull_request(_target)?:/m],
    ['schedule trigger', /^\s+schedule:/m],
    ['release trigger', /^\s+release:/m],
    ['workflow_run trigger', /^\s+workflow_run:/m],
    ['workflow_call trigger', /^\s+workflow_call:/m],
  ]) {
    assert.ok(!re.test(WF), `sign-release.yml must have no ${label}`);
  }
});

test('the gate: main-only, 40-hex expected_sha equal to the live main tip, literal confirmation', () => {
  assert.ok(/refs\/heads\/main/.test(WF), 'the workflow must refuse to run outside refs/heads/main');
  assert.ok(/\^\[0-9a-f\]\{40\}\$/.test(WF), 'expected_sha must be validated as exactly 40 hex chars');
  assert.ok(/git\/ref\/heads\/main/.test(WF), 'the main tip must be read from the GitHub API (fail-closed SHA equality)');
  assert.ok(/-cne 'SIGN MILEPOST RELEASE'/.test(WF), 'the confirmation must be a case-sensitive literal comparison');
  assert.ok(/GITHUB_SHA[^\n]*-ne[^\n]*EXPECTED_SHA|\$env:GITHUB_SHA -ne \$env:EXPECTED_SHA/.test(WF),
    'the run SHA must equal expected_sha (a race with a new push must refuse)');
});

test('release version is explicit, strict x.y.z, and checked against source + built artifacts', () => {
  assert.ok(/^\s{6}expected_version:\s*\n(?:\s{8}.+\n)*?\s{8}required:\s*true\s*$/m.test(WF),
    'workflow_dispatch must require expected_version');
  const gate = compactExecutablePs(stepRunScript(WF,
    'Fail-closed gate (branch, confirmation phrase, exact main tip)'));
  const exactVersionGate = "if ($env:EXPECTED_VERSION -notmatch '^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)$') { throw 'REFUSED: expected_version must be exactly numeric x.y.z with no leading zeroes.' }";
  assert.ok(gate.includes(exactVersionGate), 'expected_version must be validated as strict numeric x.y.z');

  const source = stepRunScript(WF, 'Fail-closed version interlock (source declarations)');
  const sourceExecutable = compactExecutablePs(source);
  for (const marker of [
    "Get-Content 'agent/EightWestAgent/EightWestAgent.csproj' -Raw",
    "Get-Content 'agent/EightWestAgent/Worker.cs' -Raw",
    "Get-Content 'agent/installer/Product.wxs' -Raw",
    "$resolverMatches[0].Groups['body'].Value",
    'VERSION SOURCE OK',
  ]) {
    assert.ok(sourceExecutable.includes(marker), `source interlock must execute ${marker}`);
  }
  assertRefusalContract(source, [
    {
      label: 'csproj declaration cardinality',
      condition: '$projectVersions.Count -ne 1',
      refusal: '"REFUSED: expected exactly one csproj Version declaration; found $($projectVersions.Count)."',
    },
    {
      label: 'Worker Version binding cardinality',
      condition: '$versionDeclarations.Count -ne 1',
      refusal: '"REFUSED: expected exactly one Worker Version declaration bound to ResolveRunningVersion; found $($versionDeclarations.Count)."',
    },
    {
      label: 'ResolveRunningVersion cardinality',
      condition: '$resolverMatches.Count -ne 1',
      refusal: '"REFUSED: expected exactly one ResolveRunningVersion method; found $($resolverMatches.Count)."',
    },
    {
      label: 'scoped Worker fallback cardinality',
      condition: '$workerMatches.Count -ne 1',
      refusal: '"REFUSED: expected exactly one numeric fallback inside ResolveRunningVersion; found $($workerMatches.Count)."',
    },
    {
      label: 'MSI fallback cardinality',
      condition: '$wixMatches.Count -ne 1',
      refusal: '"REFUSED: expected exactly one numeric MSI AgentVersion fallback; found $($wixMatches.Count)."',
    },
    {
      label: 'csproj equality',
      condition: '$csprojVersion -cne $expected',
      refusal: '"REFUSED: csproj Version \'$csprojVersion\' does not equal expected_version \'$expected\'."',
    },
    {
      label: 'Worker equality',
      condition: '$workerVersion -cne $expected',
      refusal: '"REFUSED: Worker version \'$workerVersion\' does not equal expected_version \'$expected\'."',
    },
    {
      label: 'MSI fallback equality',
      condition: '$wixVersion -cne $expectedMsi',
      refusal: '"REFUSED: MSI fallback \'$wixVersion\' does not equal expected \'$expectedMsi\'."',
    },
  ]);

  const artifacts = stepRunScript(WF, 'Fail-closed version interlock (built EXE + signed MSIs)');
  const artifactExecutable = compactExecutablePs(artifacts);
  for (const marker of [
    "Resolve-Path 'agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe'",
    '[Reflection.AssemblyName]::GetAssemblyName($exe).Version',
    'New-Object -ComObject WindowsInstaller.Installer',
    'agent/dist/templates/agent-template-lite.msi',
    'agent/dist/templates/agent-template-full.msi',
    './agent/Test-MilepostMsi.ps1 -MsiPath $msi -ExpectedVersion $expectedMsi',
    "Property='ProductVersion'",
    'VERSION ARTIFACT OK',
  ]) {
    assert.ok(artifactExecutable.includes(marker), `artifact interlock must execute ${marker}`);
  }
  assert.ok(!artifactExecutable.includes('$LASTEXITCODE'),
    'PowerShell MSI validation must fail by terminating error, never by stale native LASTEXITCODE state');
  assertRefusalContract(artifacts, [
    {
      label: 'built EXE ProductVersion equality',
      condition: '$productVersion -cne $expected',
      refusal: '"REFUSED: built EXE ProductVersion \'$productVersion\' does not equal expected_version \'$expected\'."',
    },
    {
      label: 'built Worker reported-version equality',
      condition: '$workerReportedVersion -cne $expected',
      refusal: '"REFUSED: built Worker reported version \'$workerReportedVersion\' does not equal expected_version \'$expected\'."',
    },
    {
      label: 'missing MSI ProductVersion',
      condition: '$null -eq $record',
      refusal: '"REFUSED: MSI ProductVersion is missing from $Path."',
    },
    {
      label: 'built MSI ProductVersion equality',
      condition: '$msiVersion -cne $expectedMsi',
      refusal: '"REFUSED: $msi ProductVersion \'$msiVersion\' does not equal expected \'$expectedMsi\'."',
    },
  ]);

  // The customer catalog must describe all four actual archived packages. A
  // green canonical-template check alone cannot establish their release identity.
  for (const marker of [
    '. ./portal/resources/immutable_installer_bootstrap.ps1',
    '$packageRoot = "agent/dist/packages/$env:EXPECTED_SHA"',
    '$catalog.source_clean -isnot [bool]',
    '$catalog.source_commit -cne $env:EXPECTED_SHA',
    '(& git rev-parse HEAD).Trim() -cne $env:EXPECTED_SHA',
    'git status --porcelain --untracked-files=normal',
    "$catalog.schema -cne 'milepost.windows-packages.v1'",
    "-cne 'embedded,modular'", "-cne 'full,lite'",
    "foreach ($layout in @('embedded', 'modular'))",
    "foreach ($variant in @('lite', 'full'))",
    '$catalog.versions.agent -cne $expected', '$catalog.versions.msi -cne $expectedMsi',
    '$catalog.versions.companion -cne $companionVersion',
    '$companionVersion -cne [string]$companionProject.Project.PropertyGroup.Version',
    '$catalog.versions.executor -cne $runtime.release',
    '(Get-Item -LiteralPath $runtimePath).Length -ne $runtime.size',
    '(Get-FileHash -LiteralPath $runtimePath -Algorithm SHA256).Hash.ToLowerInvariant() -cne $runtime.sha256',
    "$catalog.features.included -join ','", "-cne 'agent,westy,execution'",
    '$catalog.features.agent_exe_sha256', '$catalog.features.companion_exe_sha256',
    '$catalog.features.executor_sha256 -cne $runtime.sha256',
    'git ls-files agent portal/lib portal/public portal/resources',
    '$hasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($sourceInventory))',
    '$modules = @(if ($layout -eq \'modular\') { \'execution\'; if ($variant -eq \'full\') { \'remote\' } })',
    '$package.payloads.Count -ne $modules.Count', '$package.payloads[$i].module -cne $modules[$i]',
    '$package.payloads[$i].filename -cne "milepost-$($modules[$i]).cab"',
    'foreach ($artifact in (@($package) + @($package.payloads)))',
    '(Get-Item -LiteralPath $file).Length -ne $artifact.bytes',
    '(Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash.ToLowerInvariant() -cne $artifact.sha256',
    '$signature = Get-AuthenticodeSignature -LiteralPath $msi',
    "[string]$signature.Status -cne 'Valid'", '$null -eq $signature.TimeStamperCertificate',
    '$signature.SignerCertificate.Subject.IndexOf($publisher, [StringComparison]::OrdinalIgnoreCase) -lt 0',
    '$package.signature.thumbprint -cne $signature.SignerCertificate.Thumbprint',
    "$package.signature.digestAlgorithm -cne 'SHA256'", "$package.signature.timestamp -cne 'rfc3161'",
    'Assert-MpPackageSeal -MsiPath $msi -Package $package',
    '(Get-FileHash -LiteralPath "agent/dist/templates/agent-template-$variant.msi" -Algorithm SHA256).Hash.ToLowerInvariant() -cne $package.sha256',
  ]) {
    assert.ok(artifactExecutable.includes(marker), `archived-package interlock must execute ${marker}`);
  }
  assertRefusalContract(artifacts, [
    {
      label: 'unchanged source inventory', condition: '$catalog.features.source_inventory_sha256 -cne $inventoryHash',
      refusal: "'REFUSED: package source inventory changed.'",
    },
    {
      label: 'actual modular core size', condition: "$layout -eq 'modular' -and $package.bytes -ge 25000000",
      refusal: "'REFUSED: modular core is not below 25 MB.'",
    },
  ]);
  assert.ok(!/Invoke-MpImmutableInstall|Assert-MpAdministrator|Start-Process/.test(artifacts),
    'package inspection imports the bootstrap as a library and must not start enrollment, elevation or installation');

  assert.ok(WF.indexOf('Fail-closed version interlock (source declarations)') > WF.indexOf('Checkout the approved commit'),
    'source version checks must run after exact-SHA checkout');
  assert.ok(WF.indexOf('Fail-closed version interlock (built EXE + signed MSIs)') > WF.indexOf('Build + sign'),
    'artifact version checks must run after the signed build');
  assert.ok(WF.indexOf('Fail-closed version interlock (built EXE + signed MSIs)') < WF.indexOf('Upload signed artifacts'),
    'artifact version checks must pass before upload');
});

test('credential-free: OIDC + environment variables; NO secrets reference anywhere', () => {
  assert.ok(/environment:\s*milepost-signing/.test(WF), 'the sign job must run in the milepost-signing environment');
  assert.ok(/id-token:\s*write/.test(WF), 'OIDC federation (id-token: write) must be the credential mechanism');
  assert.ok(/^permissions:\s*\{\}/m.test(WF), 'top-level permissions must be empty (job-scoped only)');
  assert.ok(!/\$\{\{\s*secrets\./.test(WF), 'sign-release.yml must reference NO secrets.* at all');
  for (const v of ['AZURE_TENANT_ID', 'AZURE_CLIENT_ID', 'AZURE_SUBSCRIPTION_ID',
    'TRUSTED_SIGNING_ENDPOINT', 'TRUSTED_SIGNING_ACCOUNT', 'TRUSTED_SIGNING_PROFILE']) {
    assert.ok(new RegExp(`vars\\.${v}`).test(WF), `${v} must come from environment VARIABLES (vars.*)`);
  }
  // No PFX / key-material path can appear in EXECUTABLE content (the header prose may name them
  // to say they do not exist).
  assert.ok(!/pfx|p12|BEGIN [A-Z ]*PRIVATE KEY|client[-_]?secret/i.test(WFX), 'no key-material or client-secret surface');
});

test('every executable action use is exactly once and pinned to its reviewed immutable commit', () => {
  assertOnlyApprovedSigningActions(WF);

  const azurePin = 'uses: azure/login@a457da9ea143d694b1b9c7c869ebb04ebe844ef5 # v2.3.0';
  const commentBypass = WF.replace(azurePin,
    '# uses: azure/login@a457da9ea143d694b1b9c7c869ebb04ebe844ef5\n        uses: azure/login@v2');
  assert.notStrictEqual(commentBypass, WF, 'action-refusal fixture must replace the Azure Login pin');
  assert.throws(() => assertOnlyApprovedSigningActions(commentBypass),
    /must use only the reviewed immutable commit SHA/,
    'a reviewed SHA present only in a comment must not excuse a mutable executable ref');

  const uploadPin = 'uses: actions/upload-artifact@ea165f8d65b6e75b540449e92b4886f43607fa02 # v4.6.2';
  const duplicateRef = WF.replace(uploadPin,
    `${uploadPin}\n        uses: actions/upload-artifact@v4`);
  assert.notStrictEqual(duplicateRef, WF, 'action-refusal fixture must duplicate upload-artifact');
  assert.throws(() => assertOnlyApprovedSigningActions(duplicateRef),
    /must have exactly one executable uses entry/,
    'an approved invocation alongside a second unapproved invocation must fail closed');
});

test('it signs through the existing pipeline, in the required order, with an independent verify', () => {
  assert.ok(/build-templates\.ps1 -Variant Both -PackageLayout Both -SigningMode Production -Provider ArtifactSigning/.test(WF),
    'signing must build both layouts and variants through the existing Production/ArtifactSigning order');
  assert.ok(/-ReceiptDir/.test(WF), 'receipts are mandatory');
  assert.ok(/Invoke-MilepostAuthenticode\.ps1 -Mode Verify/.test(WF), 'an independent verify pass must run');
  assert.ok(/New-ImmutableArtifactEvidence\.ps1/.test(WF), 'the Phase 1D evidence emitter must run');
  assert.ok(/http:\/\/timestamp\.acs\.microsoft\.com/.test(WF), 'the Microsoft RFC 3161 TSA must be pinned');
  assert.ok(/persist-credentials:\s*false/.test(WF), 'checkout must not persist credentials');
  assert.ok(/ref:\s*\$\{\{\s*inputs\.expected_sha\s*\}\}/.test(WF), 'checkout must pin the approved SHA');
  assert.ok(/upload-artifact/.test(WF) && /if-no-files-found:\s*error/.test(WF),
    'artifacts must upload as workflow artifacts, failing when missing');
  const build = compactExecutablePs(stepRunScript(WF,
    'Build + sign (exe BEFORE packaging, MSIs AFTER; fail-closed pipeline)'));
  assert.ok(build.includes('Copy-Item -LiteralPath "agent/dist/packages/$env:EXPECTED_SHA/embedded/$variant/agent-template-$variant.msi"'),
    'canonical legacy artifacts must be byte-preserving copies of the complete embedded pair');
  assert.ok(build.indexOf('Copy-Item') > build.indexOf('./agent/build-templates.ps1'),
    'embedded aliases must be copied only after signing, before retained version/evidence checks');
  const verify = compactExecutablePs(stepRunScript(WF,
    'Independent verify pass (signtool verify /pa /all /v on every artifact)'));
  for (const marker of ["foreach ($layout in @('embedded', 'modular'))", "foreach ($variant in @('lite', 'full'))",
    'agent/dist/packages/$env:EXPECTED_SHA/$layout/$variant/agent-template-$variant.msi',
    'agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe',
    'agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe', '$archivedMsis']) {
    assert.ok(verify.includes(marker), `independent signature verification must cover ${marker}`);
  }
  assert.ok(/^\s+agent\/dist\/packages\/\$\{\{ inputs\.expected_sha \}\}\/$/m.test(WF),
    'upload must retain the complete exact-source package directory, including catalog and cabinets');
  const summary = compactExecutablePs(stepRunScript(WF, 'Release summary (log markers + digests)'));
  for (const marker of ['windows-package-catalog.json', 'milepost-execution.cab', 'milepost-remote.cab',
    '$packageFiles', 'bytes={1}', 'sha256={2}']) {
    assert.ok(summary.includes(marker), `release summary must identify ${marker}`);
  }
  assert.ok(!summary.includes('every artifact signed'), 'catalog and cabinets must not be described as individually signed');
});

test('no production-server or deploy surface exists in the signing workflow', () => {
  for (const [label, re] of [
    ['ssh/scp/rsync', /\b(ssh|scp|rsync|sshpass)\b/i],
    ['deploy tooling', /remote_apply|remote_migrate|deploy-state|milepost-production/],
    ['server hostname', /8westit\.com/],
    ['database access', /mysql|mariadb|phpmyadmin/i],
    ['config secrets', /config\.php/],
  ]) {
    assert.ok(!re.test(WFX), `sign-release.yml executable content must contain no ${label}`);
  }
});

test('honesty: signing is not rollout — the gate language survives, and nothing claims it open', () => {
  assert.ok(/wider-rollout gate stays CLOSED/i.test(WF), 'the workflow must state the gate stays CLOSED');
  assert.ok(/immutable delivery/i.test(WF), 'the immutable-delivery-only constraint must be stated');
  assert.ok(!/gate.{0,20}(is )?open|gate.{0,20}opened|rollout.{0,20}authorized/i.test(WF),
    'nothing may claim the wider-rollout gate is open or rollout authorized');
  assert.ok(/SIGN RELEASE OK/.test(WF), 'the operator log marker must exist (verify by marker, not by green check)');
});

test('ci.yml stays test-only and the deploy workflow stays signing-free', () => {
  assert.ok(!/milepost-signing|azure\/login|id-token|Trusted\.Signing|TRUSTED_SIGNING/i.test(CI),
    'ci.yml must gain no signing environment, OIDC, or Trusted Signing surface');
  assert.ok(!/SigningMode\s+Production|sign-release/.test(DEPLOY),
    'the deploy workflow must not invoke or reference release signing');
});

test('the evidence emitter is fail-closed and portal-schema anchored', () => {
  const s = read('agent/signing/New-ImmutableArtifactEvidence.ps1');
  assert.ok(/milepost-immutable-artifact-evidence/.test(s), 'the evidence kind must match the portal constant');
  assert.ok(/not 'Valid'/.test(s), 'evidence must refuse any artifact whose Authenticode status is not Valid');
  assert.ok(/\^\[a-f0-9\]\{64\}\$/.test(s), 'the sha256 shape the portal enforces must be validated at write time');
  assert.ok(/forbidden material/.test(s), 'the secret-free check must exist');
  assert.ok(!/Invoke-WebRequest|Invoke-RestMethod|curl|Upload/i.test(stripPsComments(s)),
    'the emitter code must not touch the network (its docblock may say so in prose)');
});
