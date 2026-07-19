'use strict';

/**
 * RELEASE-SIGNING WORKFLOW GUARD — approved signing sprint (2026-07-19, Mary + Frankie).
 *
 * `.github/workflows/sign-release.yml` is the ONLY place production Authenticode signing happens.
 * These guards pin its posture so a drive-by edit cannot quietly turn it into something else:
 *   - manual dispatch ONLY (no push/PR/schedule/release/workflow_run trigger), main-only, exact
 *     main-tip SHA equality, and the literal confirmation phrase;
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

test('it signs through the existing pipeline, in the required order, with an independent verify', () => {
  assert.ok(/build-templates\.ps1 -Variant Both -SigningMode Production -Provider ArtifactSigning/.test(WF),
    'signing must go through build-templates.ps1 Production/ArtifactSigning (exe before packaging, MSIs after)');
  assert.ok(/-ReceiptDir/.test(WF), 'receipts are mandatory');
  assert.ok(/Invoke-MilepostAuthenticode\.ps1 -Mode Verify/.test(WF), 'an independent verify pass must run');
  assert.ok(/New-ImmutableArtifactEvidence\.ps1/.test(WF), 'the Phase 1D evidence emitter must run');
  assert.ok(/http:\/\/timestamp\.acs\.microsoft\.com/.test(WF), 'the Microsoft RFC 3161 TSA must be pinned');
  assert.ok(/persist-credentials:\s*false/.test(WF), 'checkout must not persist credentials');
  assert.ok(/ref:\s*\$\{\{\s*inputs\.expected_sha\s*\}\}/.test(WF), 'checkout must pin the approved SHA');
  assert.ok(/upload-artifact/.test(WF) && /if-no-files-found:\s*error/.test(WF),
    'artifacts must upload as workflow artifacts, failing when missing');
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
