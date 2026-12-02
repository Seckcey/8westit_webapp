'use strict';

/**
 * AUTHENTICODE READINESS GUARD — Phase 1C (test-only).
 *
 * Phase 1C builds a real, fail-closed Authenticode pipeline WITHOUT a production certificate and WITHOUT
 * opening the wider-rollout gate. These guards keep that pipeline honest on every run:
 *   - the signing manifest classifies every artifact explicitly (no wildcards), and RustDesk is never
 *     re-signed by 8 West IT;
 *   - the signing tooling never accepts a PFX/password workflow, never uses SHA-1, requires RFC 3161
 *     timestamping in Production, verifies every artifact, and cannot silently fall back to unsigned;
 *   - the CI readiness job runs only the ephemeral self-signed test, with no secrets / OIDC / environment /
 *     artifacts / caches / self-hosted runner, and cannot invoke Production signing;
 *   - the byte-patched portal delivery path is classified as incompatible with signed immutable MSIs.
 *
 * The manifest CLASSIFIER is a real function exercised by synthetic must-catch / must-ignore probes. The
 * script/workflow checks are content assertions against the ACTUAL files, not a decorative regex museum.
 *
 * Reads files only. No network, no database, no production system, no Mission Control, no signing.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(REPO_ROOT, rel));

/**
 * Strip PowerShell comments so policy checks scan CODE, not documentation. A script that explains it
 * rejects a `-PfxPath` must not fail a "no -PfxPath" check. Handles block `<# #>` and line `#` comments
 * (line comments only when `#` starts the trimmed line or follows whitespace, to avoid clobbering `#` in
 * strings — good enough for these scripts, which use `#` only for comments).
 */
function stripPsComments(ps) {
  return ps
    .replace(/<#[\s\S]*?#>/g, ' ')
    .replace(/(^|\s)#.*$/gm, '$1');
}

const MANIFEST_REL = 'agent/signing/signing-manifest.json';
const RECEIPT_SCHEMA_REL = 'agent/signing/signing-receipt.schema.json';
const INVOKE_REL = 'agent/signing/Invoke-MilepostAuthenticode.ps1';
const READINESS_REL = 'agent/signing/Test-AuthenticodeReadiness.ps1';
const MODULE_REL = 'agent/signing/MilepostSigningPolicy.psm1';
const POLICY_TEST_REL = 'agent/signing/MilepostSigningPolicy.Tests.ps1';
const BUILD_REL = 'agent/build-templates.ps1';
const WORKFLOW_REL = '.github/workflows/windows-agent.yml';

/* ── The manifest classifier (the real parser these guards test) ─────────────────────────────────
 *
 * Returns the list of policy violations for a manifest object. The build/release must fail on any of them.
 * `knownFirstPartyExes` is the set of first-party executables the build is known to produce; any that lack
 * a manifest entry is an unclassified-artifact violation.
 */
function classifyManifest(manifest, knownFirstPartyExes = []) {
  const violations = [];
  const arts = Array.isArray(manifest && manifest.artifacts) ? manifest.artifacts : null;
  if (!arts) { violations.push('manifest has no artifacts array'); return violations; }

  const byExeName = (p) => (p || '').split(/[\\/]/).pop();
  const firstPartyExeNames = new Set(
    arts.filter((a) => a.type === 'exe' && a.party === 'first-party').map((a) => byExeName(a.pathTemplate))
  );

  for (const a of arts) {
    const name = a.logicalName || '(unnamed)';
    // A third-party artifact must never be marked for 8 West signing, and must be flagged never-re-sign.
    if (a.party === 'third-party') {
      if (a.signBeforePackaging || a.signAfterPackaging) violations.push(`third-party ${name} is marked for 8 West signing`);
      if (a.neverResign !== true) violations.push(`third-party ${name} is missing neverResign:true`);
    }
    // An artifact cannot be in both incompatible signing phases.
    if (a.signBeforePackaging && a.signAfterPackaging) violations.push(`${name} is in BOTH signing phases`);
    // A path template must not escape the repository / controlled staging directory.
    const p = a.pathTemplate || '';
    if (p.includes('..') || /^[A-Za-z]:[\\/]/.test(p) || p.startsWith('/') || p.startsWith('\\')) {
      violations.push(`${name} path escapes the repo/staging dir: ${p}`);
    }
    // A first-party executable required for release must actually be signed before packaging.
    if (a.type === 'exe' && a.party === 'first-party' && a.requiredForRelease && !a.signBeforePackaging) {
      violations.push(`first-party required exe ${name} is not signed before packaging`);
    }
  }

  // Every known first-party executable must have a manifest entry (no unclassified first-party exe).
  for (const exe of knownFirstPartyExes) {
    if (!firstPartyExeNames.has(byExeName(exe))) violations.push(`unclassified first-party executable: ${exe}`);
  }

  // At least one required-for-release artifact must exist, or the manifest is vacuous.
  if (!arts.some((a) => a.requiredForRelease)) violations.push('no requiredForRelease artifact in the manifest');

  return violations;
}

/* ── 1-3. Manifest existence + real-file classification ──────────────────────────────────────────── */

let MANIFEST = null;
test('the signing manifest exists and parses', () => {
  assert.ok(exists(MANIFEST_REL), `${MANIFEST_REL} must exist`);
  MANIFEST = JSON.parse(read(MANIFEST_REL));
  assert.ok(Array.isArray(MANIFEST.artifacts) && MANIFEST.artifacts.length > 0, 'manifest must classify artifacts');
});

test('the real manifest classifies the known artifacts with no violations', () => {
  const m = JSON.parse(read(MANIFEST_REL));
  const v = classifyManifest(m, ['EightWestAgent.exe', 'WestyDesktop.exe']);
  assert.deepEqual(v, [], 'the committed manifest must have zero classification violations:\n  ' + v.join('\n  '));

  // Explicit spot checks the task calls out.
  const exe = m.artifacts.find((a) => a.logicalName === 'agent-service-exe');
  assert.ok(exe && exe.party === 'first-party' && exe.signBeforePackaging === true && exe.signAfterPackaging === false,
    'EightWestAgent.exe must be first-party, signed before packaging');
  const rd = m.artifacts.find((a) => a.logicalName === 'rustdesk-bundled-installer');
  assert.ok(rd && rd.party === 'third-party' && rd.neverResign === true && !rd.signBeforePackaging && !rd.signAfterPackaging,
    'RustDesk must be third-party, neverResign, never marked for 8 West signing');
  const manager = read('agent/EightWestAgent/RustDeskManager.cs');
  assert.equal(rd.downloadUrl, manager.match(/DefaultInstallerUrl\s*=\s*"([^"]+)"/)[1]);
  assert.equal(rd.pinnedSha256, manager.match(/DefaultInstallerSha256\s*=\s*"([0-9A-F]{64})"/)[1]);
  const snmp = m.artifacts.find((a) => a.logicalName === 'sharp-snmp-library');
  assert.ok(snmp && snmp.party === 'third-party' && snmp.neverResign && snmp.timestampMandatory);
  assert.equal(snmp.expectedPublisher, 'CN=Yang Li, O=Yang Li, L=Toronto, S=Ontario, C=CA');
  const installers = m.artifacts.filter((a) => a.type === 'msi');
  assert.deepEqual(installers.filter((a) => !a.retired).map((a) => a.logicalName), ['installer-core-msi']);
  const retired = installers.filter((a) => a.retired === true);
  assert.deepEqual(retired.map((a) => a.logicalName).sort(), ['installer-full-msi', 'installer-lite-msi']);
  for (const entry of retired) {
    const variant = entry.logicalName.split('-')[1];
    assert.equal(entry.pathTemplate, `agent/dist/templates/agent-template-${variant}.msi`);
    assert.equal(entry.party, 'first-party');
    assert.equal(entry.signAfterPackaging, true);
    assert.equal(entry.requiredForRelease, false);
  }
  const copy = m.artifacts.find((a) => a.logicalName === 'installer-core-msi-versioned');
  assert.ok(copy && copy.redistributableUnchanged && !copy.signAfterPackaging && !copy.signBeforePackaging);
  for (const role of ['installer-core-msi']) {
    const msi = m.artifacts.find((a) => a.logicalName === role);
    assert.ok(msi && msi.signAfterPackaging === true && msi.signBeforePackaging === false, `${role} must be signed AFTER packaging`);
  }
});

test('the byte-patched portal path is classified as incompatible with signed immutable MSIs', () => {
  const m = JSON.parse(read(MANIFEST_REL));
  const bp = m.immutabilityContract && m.immutabilityContract.bytePatchedPortalPath;
  assert.ok(bp, 'manifest must document the byte-patched portal path');
  assert.equal(bp.compatibleWithSignedMsi, false, 'the byte-patched path must be marked incompatible with signed MSIs');
  assert.equal(bp.file, 'portal/public/download.php');
  assert.equal(m.signingPolicy.gateStatus, 'CLOSED', 'the gate must be recorded CLOSED');
});

/* ── manifest classifier self-test (synthetic probes) ────────────────────────────────────────────── */

test('manifest classifier self-test: violations are caught, valid manifests pass', () => {
  const base = () => ({
    artifacts: [
      { logicalName: 'exe', type: 'exe', party: 'first-party', pathTemplate: 'agent/x/EightWestAgent.exe', signBeforePackaging: true, signAfterPackaging: false, requiredForRelease: true },
      { logicalName: 'lite', type: 'msi', party: 'first-party', pathTemplate: 'agent/dist/templates/agent-template-lite.msi', signBeforePackaging: false, signAfterPackaging: true, requiredForRelease: true },
      { logicalName: 'rd', type: 'exe', party: 'third-party', pathTemplate: 'agent/installer/rustdesk-setup.exe', signBeforePackaging: false, signAfterPackaging: false, neverResign: true, requiredForRelease: false },
    ],
  });
  const MUST_CATCH = [
    ['third-party marked for signing', (m) => { m.artifacts[2].signAfterPackaging = true; return m; }],
    ['third-party missing neverResign', (m) => { delete m.artifacts[2].neverResign; return m; }],
    ['artifact in both phases', (m) => { m.artifacts[0].signAfterPackaging = true; return m; }],
    ['path escapes with ..', (m) => { m.artifacts[0].pathTemplate = '../../etc/passwd'; return m; }],
    ['absolute path escape', (m) => { m.artifacts[0].pathTemplate = 'C:\\Windows\\System32\\x.exe'; return m; }],
    ['first-party required exe not signed pre-packaging', (m) => { m.artifacts[0].signBeforePackaging = false; return m; }],
    ['unclassified first-party exe (missing entry)', (m) => { m.artifacts.splice(0, 1); return m; }],
    ['no required artifact', (m) => { m.artifacts.forEach((a) => (a.requiredForRelease = false)); return m; }],
  ];
  const missed = MUST_CATCH.filter(([, mut]) => classifyManifest(mut(base()), ['EightWestAgent.exe']).length === 0).map(([n]) => n);
  assert.deepEqual(missed, [], 'classifier failed to catch:\n  ' + missed.join('\n  '));

  // Must-ignore: the valid base manifest is clean.
  assert.deepEqual(classifyManifest(base(), ['EightWestAgent.exe']), [], 'a valid manifest must classify cleanly');
});

/* ── 4-11, 18, 23. Signing-tool policy (assertions against the ACTUAL script) ─────────────────────── */

test('the signing tool accepts no PFX/P12/private-key workflow and no password parameter', () => {
  // Scan CODE only — the script may DOCUMENT that it rejects PFX without that tripping the check.
  const code = stripPsComments(read(INVOKE_REL));
  // A dangerous PFX/password workflow is an actual PARAMETER declaration or a PFX-consuming/exporting cmdlet.
  for (const bad of [
    /\[string\]\s*\$Pfx\w*/i, /\$PfxPath\b/i, /\$PfxPassword\b/i, /\[string\]\s*\$\w*Password\b/i, /\$CertificatePassword\b/i,
    /\bImport-PfxCertificate\b/i, /\bExport-PfxCertificate\b/i, /\bGet-PfxCertificate\b/i, /\bGet-PfxData\b/i,
    /KeyExportPolicy\s+Exportable/i, /certutil.*-importpfx/i, /\.pfx\b/i, /\.p12\b/i,
  ]) {
    assert.ok(!bad.test(code), `Invoke-MilepostAuthenticode.ps1 code must not use ${bad}`);
  }
  // And the rejection is explicitly documented.
  assert.ok(/rejectExportablePfx|exportable PFX|non-exportable/i.test(read(INVOKE_REL) + read(MANIFEST_REL)),
    'the exportable-PFX workflow must be explicitly rejected in documentation');
});

test('no SHA-1 file/timestamp digest is used (the /sha1 cert-selector is not a digest)', () => {
  const s = read(INVOKE_REL) + '\n' + read(BUILD_REL) + '\n' + read(READINESS_REL) + '\n' + read(MODULE_REL);
  // Reject SHA-1 as a FILE or TIMESTAMP digest. `/sha1 <thumbprint>` selects a cert by thumbprint and is
  // NOT a digest — it must not trip this.
  for (const bad of [/\/fd\s+SHA1\b/i, /\/td\s+SHA1\b/i, /-FileDigest\s+SHA1\b/i, /FILE_DIGEST\s*=\s*'SHA1'/i, /TS_DIGEST\s*=\s*'SHA1'/i]) {
    assert.ok(!bad.test(s), `SHA-1 digest usage found: ${bad}`);
  }
  // And SHA-256 IS the file digest.
  assert.ok(/\$Script:FILE_DIGEST\s*=\s*'SHA256'/.test(read(INVOKE_REL)), 'the file digest must be SHA-256');
});

test('Production requires RFC 3161 timestamping and rejects SHA-1 / PFX / missing artifacts', () => {
  const s = read(INVOKE_REL);
  assert.ok(/function Assert-ProductionPolicy/.test(s), 'a Production preflight must exist');
  // Production refuses to run without a timestamp URL.
  assert.ok(/Production requires -TimestampUrl/i.test(s) && /\/tr\b/.test(s) && /\/td\b/.test(s),
    'Production must require -TimestampUrl and use /tr + /td');
  // Refuses SHA-1, missing artifacts, and the byte-patch path. ArtifactSigning Production is WIRED
  // (approved signing sprint, 2026-07-19, Mary + Frankie — the Phase 1C "not wired up" latch was
  // renegotiated, not silently dropped) but stays fail-closed: the non-secret metadata JSON and the
  // signing dlib are hard prerequisites, the signer subject must contain the manifest's required
  // publisher, and the receipt records the REAL provider.
  assert.ok(/SHA-1 is prohibited/i.test(s), 'Production must reject SHA-1');
  assert.ok(/Missing artifact/i.test(s), 'Production must refuse missing artifacts');
  assert.ok(/byte-patched delivery path/i.test(s), 'Production must refuse the byte-patched delivery path');
  assert.ok(/ArtifactSigning Production requires -ArtifactSigningMetadataPath/.test(s),
    'ArtifactSigning Production must hard-require the non-secret metadata JSON');
  assert.ok(/ArtifactSigning Production requires -TrustedSigningDlibPath/.test(s),
    'ArtifactSigning Production must hard-require the signing dlib');
  assert.ok(/does not contain the required publisher/.test(s),
    'the Production signer subject must be enforced against the manifest publisher');
  assert.ok(/New-Receipt \$ReceiptPath \$signtool \$Provider 'Production'/.test(s),
    'the Production receipt must record the REAL provider, never a hardcoded one');
  // The credential-free posture survives the wiring: no credential parameter sits beside the dlib path.
  assert.ok(!/\$\w*(ClientSecret|AccessToken|Credential)\w*\s*,/i.test(stripPsComments(s)),
    'the signer must not gain a credential parameter for ArtifactSigning');
});

test('verification is mandatory, and timestamp/verification failures are fatal', () => {
  const s = read(INVOKE_REL);
  assert.ok(/function Invoke-Verify/.test(s), 'a verification function must exist');
  assert.ok(/verify \/pa \/all \/v/.test(s), 'verification must use signtool verify /pa /all /v');
  // Verification failure is fatal.
  assert.ok(/Verification failed \(exit .*Fail/s.test(s) || /Fail "Verification failed/.test(s), 'a nonzero verify must fail closed');
  // A verify warning is treated as failure.
  assert.ok(/produced a warning/i.test(s), 'a verify warning must be treated as failure');
  // Timestamp failure is fatal (bounded retry then Fail).
  assert.ok(/requireTimestamp/.test(s) && /after \$attempt attempt/.test(s), 'timestamp failure must be fatal after bounded retries');
  // No timestamp in Production => fatal.
  assert.ok(/No timestamp found on/i.test(s), 'a missing timestamp in Production must be fatal');
});

test('a receipt is created only after full verification, and cannot fall back to unsigned', () => {
  const s = read(INVOKE_REL);
  assert.ok(/function New-Receipt/.test(s), 'a receipt function must exist');
  assert.ok(/Refusing to write a release receipt: not every artifact verified/i.test(s),
    'the receipt must be written only after every artifact verifies');
  // No silent unsigned fallback / skip-signing escape hatch.
  for (const bad of [/--skip-signing/i, /-SkipSigning\b/i, /continue.*unsigned/i, /fallback.*unsigned/i]) {
    assert.ok(!bad.test(s + read(BUILD_REL)), `no unsigned fallback allowed: ${bad}`);
  }
});

/* ── 21-22. Ephemeral test: finally cleanup + mutation expectation ────────────────────────────────── */

test('the readiness test cleans up the ephemeral certificate in a finally block', () => {
  const s = read(READINESS_REL);
  assert.ok(/\bfinally\b/.test(s), 'cleanup must be in a finally block');
  // Root-store cleanup uses the X509Store API (Remove-Item prompts a UI and fails non-interactively).
  assert.ok(/X509Store\('Root'/.test(s) && /\.Remove\(/.test(s), 'Root-store cleanup must use the X509Store API');
  assert.ok(/NonExportable/.test(s), 'the ephemeral cert must be non-exportable');
  assert.ok(/Never (exported|print).*private|never printed|is never printed/i.test(s) || /never exported/i.test(s),
    'the test must not export the key or print key material');
});

test('the readiness test expects byte-patching a signed MSI to FAIL verification', () => {
  const s = read(READINESS_REL);
  assert.ok(/mutationBroke/.test(s), 'the test must assert that a byte-patched MSI breaks verification');
  assert.ok(/still verif/i.test(s), 'the test must assert the original signed MSI still verifies');
  assert.ok(/Test mode omits network|timestamp.*optional|OMITS.*timestamp/i.test(s + read(INVOKE_REL)),
    'Test mode may omit network timestamping (documented)');
});

/* ── M1-M4: the shared policy module and its correct use ─────────────────────────────────────────── */

test('the signing-policy module and its unit test exist', () => {
  assert.ok(exists(MODULE_REL), 'MilepostSigningPolicy.psm1 must exist');
  assert.ok(exists(POLICY_TEST_REL), 'MilepostSigningPolicy.Tests.ps1 must exist');
  const mod = read(MODULE_REL);
  for (const fn of ['Get-SignatureDigest', 'Assert-Sha256Digest', 'Get-TimestampEvidence', 'Get-CertStoreSignArgs', 'Get-ManifestSigningDecision', 'ConvertTo-CanonicalRepoPath']) {
    assert.ok(new RegExp(`function ${fn}\\b`).test(mod), `the module must define ${fn}`);
  }
});

test('M1: digest evidence is parsed and fail-closed; the decorative SHA256 default is gone', () => {
  const mod = read(MODULE_REL);
  const inv = read(INVOKE_REL);
  // The parser recognizes both real SignTool forms and can return $null (no default).
  assert.ok(/Hash of file/.test(mod) && /Digest Algorithm/.test(mod), 'the parser must recognize both real SignTool digest forms');
  assert.ok(/return \$null/.test(mod), 'the parser must return $null for an unknown/absent digest (no default)');
  // The gate rejects SHA-1 and any non-SHA256 digest.
  assert.ok(/SHA-1 signature digest.*prohibited/i.test(mod), 'the digest gate must reject SHA-1');
  assert.ok(/only SHA256 is accepted/i.test(mod), 'the digest gate must reject any non-SHA256 digest');
  // The signer uses the fail-closed gate, and the old unconditional else default cannot return. Scan CODE
  // only (comments stripped) - the module's docstring legitimately quotes the old pattern to warn against it.
  assert.ok(/Assert-Sha256Digest/.test(inv), 'Invoke-Verify must call the fail-closed digest gate');
  assert.ok(!/else\s*\{\s*'SHA256'\s*\}/.test(stripPsComments(inv)), "the decorative else { 'SHA256' } default must not exist in the signer");
  assert.ok(!/else\s*\{\s*'SHA256'\s*\}/.test(stripPsComments(mod)), "the decorative else { 'SHA256' } default must not exist in the module");
});

test('M2: certificate-store selection retains the store and adds /sm only for LocalMachine', () => {
  const mod = read(MODULE_REL);
  const inv = read(INVOKE_REL);
  assert.ok(/ValidateSet\('CurrentUser', 'LocalMachine'\)\]\[string\]\$StoreLocation/.test(mod), 'Get-CertStoreSignArgs must take a validated StoreLocation');
  assert.ok(/\$StoreLocation -eq 'LocalMachine'.*\/sm|\$StoreLocation -eq 'LocalMachine'\)\s*\{\s*\$signArgs\.Add\('\/sm'\)/.test(mod), 'only a LocalMachine store may add /sm');
  assert.ok(/Certificate = \$cert; StoreLocation = \$store/.test(inv), 'Resolve-CodeSigningCertificate must return {Certificate, StoreLocation}');
  assert.ok(/StoreLocation \$store/.test(inv), 'the signer must pass the resolved store to the argument builder');
});

test('M3: Production enforces the manifest before certificate lookup, by canonical path', () => {
  const mod = read(MODULE_REL);
  const inv = read(INVOKE_REL);
  // The classifier rejects third-party, neverResign, versioned copies, and out-of-repo/traversal paths.
  assert.ok(/third-party artifact .* must never be re-signed/i.test(mod), 'third-party artifacts must be rejected');
  assert.ok(/marked neverResign/i.test(mod), 'neverResign artifacts must be rejected');
  assert.ok(/versioned copy.*must not be re-signed/i.test(mod), 'versioned copies must be rejected');
  assert.ok(/outside the repository|'\.\.' traversal|traversal/i.test(mod), 'out-of-repo / traversal paths must be rejected');
  // Production classifies each artifact via the manifest, and it does so BEFORE resolving a certificate.
  const prodStart = inv.indexOf("'Production' {");
  assert.ok(prodStart > 0, 'the Production switch case must exist');
  const idxManifest = inv.indexOf('Get-ManifestSigningDecision -Manifest $manifest', prodStart);
  const idxCert = inv.indexOf('Resolve-CodeSigningCertificate $CertificateThumbprint', prodStart);
  assert.ok(idxManifest > prodStart, 'Production must call Get-ManifestSigningDecision');
  assert.ok(idxCert > idxManifest, 'manifest classification must run BEFORE certificate lookup in Production');
});

test('M4: Production requires a receipt and records the ACTUAL parsed timestamp, never Get-Date', () => {
  const inv = read(INVOKE_REL);
  assert.ok(/Production requires -ReceiptPath/.test(inv), 'Production must require -ReceiptPath');
  // The receipt timestamp comes from parsed verification evidence, not the wall clock.
  assert.ok(!/TimestampTimeUtc\s*=\s*\(Get-Date\)/.test(inv), 'Production must not record Get-Date as the TSA timestamp');
  assert.ok(/TimestampTimeUtc = \$v\.TimestampTimeUtc/.test(inv), 'the receipt timestamp must be the parsed verification evidence');
  // Verification fails closed when a required timestamp cannot be parsed.
  assert.ok(/could not be parsed; refusing to record fabricated timestamp/i.test(inv), 'a required-but-unparseable timestamp must fail closed');
});

test('M4: the receipt schema distinguishes Test-null timestamps from mandatory Production evidence', () => {
  const schema = JSON.parse(read(RECEIPT_SCHEMA_REL));
  assert.equal(schema.if && schema.if.properties && schema.if.properties.mode && schema.if.properties.mode.const, 'Production',
    'the schema must have an if-condition keyed on Production mode');
  const item = schema.then.properties.artifacts.items;
  assert.ok(item.required.includes('timestampTimeUtc') && item.required.includes('timestampAuthority'),
    'Production receipts must require timestamp evidence');
  assert.equal(item.properties.timestampTimeUtc.minLength, 1, 'Production timestampTimeUtc must be a non-empty string');
  assert.equal(item.properties.signatureDigestAlgorithm.const, 'SHA256', 'Production digest must be SHA256');
  // Test receipts may still have null timestamp fields at the base level.
  const baseTs = schema.properties.artifacts.items.properties.timestampTimeUtc.type;
  assert.ok(Array.isArray(baseTs) && baseTs.includes('null'), 'a Test receipt may leave timestampTimeUtc null');
});

test('the readiness proof exercises the LocalMachine (/sm) path and asserts real SHA256 digest evidence', () => {
  const s = read(READINESS_REL);
  assert.ok(/Cert:\\LocalMachine\\My/.test(s), 'the ephemeral cert must be created in LocalMachine\\My to exercise /sm');
  assert.ok(/Get-SignatureDigest/.test(s) && /expected SHA256/i.test(s), 'the proof must assert the parsed digest evidence is SHA256');
  assert.ok(/LocalMachine\\Root/.test(s), 'trust must use LocalMachine\\Root (non-interactive under admin)');
});

/* ── 12-17, 19-20, 24. CI workflow readiness job policy ──────────────────────────────────────────── */

function readinessJobBlock() {
  const wf = read(WORKFLOW_REL);
  const m = wf.match(/^ {2}authenticode-readiness:\s*$([\s\S]*?)(?=^ {2}[a-z-]+:\s*$|(?![\s\S]))/m);
  return m ? m[1] : '';
}


test('the readiness job invokes the exact readiness script and not Production signing', () => {
  const block = readinessJobBlock();
  assert.ok(block.length > 0, 'could not isolate the readiness job block');
  assert.ok(/agent\/signing\/Test-AuthenticodeReadiness\.ps1/.test(block), 'the job must invoke the readiness script');
  assert.ok(/agent\/signing\/MilepostSigningPolicy\.Tests\.ps1/.test(block), 'the job must run the deterministic signing-policy unit tests');
  // It must NOT invoke Production mode or sign a release artifact.
  assert.ok(!/-SigningMode\s+Production/i.test(block) && !/-Mode\s+Production/i.test(block), 'the readiness job must not invoke Production signing');
  assert.ok(!/build-templates\.ps1/.test(block), 'the readiness job must not run the template build (which could sign templates)');
});

test('the readiness job uses no secrets, OIDC, environment, artifacts, caches, or self-hosted runner', () => {
  const block = readinessJobBlock();
  for (const [label, re] of [
    ['secrets', /\$\{\{\s*secrets\./],
    ['OIDC id-token', /id-token\s*:/i],
    ['azure login', /azure\/login|az\s+login|Connect-AzAccount/i],
    ['protected environment', /^\s*environment:\s*\S/m],
    ['artifact upload', /upload-artifact/i],
    ['cache action', /actions\/cache/i],
    ['self-hosted', /self-hosted/i],
  ]) {
    assert.ok(!re.test(block), `the readiness job must not use ${label}`);
  }
  assert.ok(/runs-on:\s*windows-2022/.test(block), 'the readiness job must run on windows-2022');
  assert.ok(/persist-credentials:\s*false/.test(block), 'checkout must not persist credentials');
});

test('no signing output is uploaded or published anywhere in the workflow or scripts', () => {
  const all = read(WORKFLOW_REL) + read(BUILD_REL) + read(READINESS_REL) + read(INVOKE_REL) + read(MODULE_REL) + read(POLICY_TEST_REL);
  for (const bad of [/upload-artifact/i, /gh\s+release/i, /\bpublish\b.*(nuget|release|package)/i, /az\s+storage\s+blob\s+upload/i]) {
    assert.ok(!bad.test(all), `no publish/upload allowed: ${bad}`);
  }
});

test('no code claims the wider-rollout gate is open', () => {
  const all = read(MANIFEST_REL) + read(INVOKE_REL) + read(READINESS_REL) + read(BUILD_REL) + read(MODULE_REL) + read(POLICY_TEST_REL);
  assert.ok(!/gate.{0,20}(is )?open|gate.{0,20}opened|rollout.{0,20}authorized|wider rollout.{0,20}unblocked/i.test(all),
    'nothing may claim the wider-rollout gate is open');
  assert.ok(/CLOSED/.test(read(MANIFEST_REL)), 'the manifest must record the gate CLOSED');
});

/* ── receipt schema sanity ───────────────────────────────────────────────────────────────────────── */

test('the receipt schema exists, parses, and forbids credential fields', () => {
  assert.ok(exists(RECEIPT_SCHEMA_REL), 'receipt schema must exist');
  const schema = JSON.parse(read(RECEIPT_SCHEMA_REL));
  const props = schema.properties.artifacts.items.properties;
  for (const req of ['sha256', 'signerSubject', 'certificateThumbprint', 'timestampAuthority', 'verificationResult', 'signatureDigestAlgorithm']) {
    assert.ok(props[req], `receipt artifact must record ${req}`);
  }
  // additionalProperties:false keeps secrets out; and no credential-shaped property name is defined.
  assert.equal(schema.properties.artifacts.items.additionalProperties, false, 'receipt must not allow arbitrary fields');
  for (const secret of ['password', 'privateKey', 'clientSecret', 'token', 'pfx']) {
    assert.ok(!Object.keys(props).map((k) => k.toLowerCase()).includes(secret.toLowerCase()), `receipt must not define ${secret}`);
  }
});
