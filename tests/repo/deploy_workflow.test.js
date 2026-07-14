'use strict';

/**
 * PRODUCTION DEPLOYMENT WORKFLOW GUARD — Phase 1E (test-only).
 *
 * `.github/workflows/deploy-production.yml` is the ONLY file that can deploy to production. This guard
 * enforces its trust model on every run: manual-only, main-only, the exact protected environment,
 * environment secrets confined to the deploy job, read-only permissions, exact-SHA + green-push-CI gates,
 * pinned actions, strict SSH, a restricted receiver protocol, no untrusted shell interpolation, no
 * password auth, and no automatic migration/config/installer behavior. It also re-asserts that the
 * existing ci.yml stays completely test-only.
 *
 * Reads files only. No network, no deployment.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(REPO_ROOT, rel));

const WF = '.github/workflows/deploy-production.yml';
const CI = '.github/workflows/ci.yml';
const GATE = 'tools/deploy/validate_gate.sh';
const SSH = 'tools/deploy/ssh_setup.sh';
const RECV = 'tools/deploy/receiver.sh';
const APPLY = 'tools/deploy/remote_apply.sh';
const BUILD = 'tools/deploy/build_release.sh';

/* ── existence ────────────────────────────────────────────────────────────────────────────────── */

test('all Phase 1E deployment files exist', () => {
  for (const f of [WF, GATE, SSH, RECV, APPLY, BUILD, 'tools/deploy/lib.sh', 'tools/deploy/run_remote.sh',
    'tools/deploy/confirm_deploy.sh', 'tools/deploy/tests/run_scenarios.sh']) {
    assert.ok(exists(f), `${f} must exist`);
  }
});

/* ── triggers: manual-only ────────────────────────────────────────────────────────────────────── */

test('the deploy workflow triggers ONLY on workflow_dispatch', () => {
  const wf = read(WF);
  assert.ok(/^on:\s*\n\s+workflow_dispatch:/m.test(wf), 'the only top-level trigger must be workflow_dispatch');
  for (const banned of ['push', 'pull_request', 'pull_request_target', 'schedule', 'release', 'workflow_run', 'repository_dispatch', 'deployment']) {
    assert.ok(!new RegExp(`^\\s{2,4}${banned}:\\s*$`, 'm').test(wf), `banned trigger present: ${banned}`);
  }
  for (const inp of ['expected_sha', 'expected_current_sha', 'mode', 'confirmation']) {
    assert.ok(wf.includes(`${inp}:`), `input ${inp} must be declared`);
  }
  assert.ok(/mode:[\s\S]*?type:\s*choice[\s\S]*?default:\s*audit/.test(wf), 'mode must be a choice defaulting to audit');
});

/* ── permissions: read-only ───────────────────────────────────────────────────────────────────── */

test('the deploy workflow token is read-only (contents+actions read, nothing else)', () => {
  const wf = read(WF);
  assert.ok(/permissions:\s*\n\s+contents:\s*read\s*\n\s+actions:\s*read\s*\n/.test(wf),
    'permissions must be exactly contents: read + actions: read');
  assert.ok(!/\b(write|write-all|read-all)\b/.test(wf.split('jobs:')[0]), 'no write permission may be granted');
});

/* ── concurrency ──────────────────────────────────────────────────────────────────────────────── */

test('deployments are serialized and never cancelled in flight', () => {
  const wf = read(WF);
  assert.ok(/concurrency:\s*\n\s+group:\s*milepost-production-deployment/.test(wf), 'concurrency group must be milepost-production-deployment');
  assert.ok(/cancel-in-progress:\s*false/.test(wf), 'cancel-in-progress must be false');
});

/* ── main-only + exact-SHA + green-CI gate ────────────────────────────────────────────────────── */

test('the workflow refuses to run outside main and deploys github.sha only', () => {
  const wf = read(WF);
  assert.ok(/GITHUB_REF.*!=.*refs\/heads\/main|"\$\{GITHUB_REF\}" != "refs\/heads\/main"/.test(wf),
    'the workflow must refuse to run outside refs/heads/main');
  const gate = read(GATE);
  assert.ok(/GITHUB_REF.*refs\/heads\/main/.test(gate), 'gate must require refs/heads/main');
  assert.ok(/\$EXPECTED_SHA.*==.*\$GITHUB_SHA|"\$EXPECTED_SHA" == "\$GITHUB_SHA"/.test(gate), 'gate must require expected_sha == github.sha');
  assert.ok(/\^\[0-9a-f\]\{40\}\$/.test(gate), 'gate must validate 40-hex SHAs');
  assert.ok(/rev-parse FETCH_HEAD/.test(gate) && /\$TIP.*==.*\$GITHUB_SHA/.test(gate), 'gate must confirm github.sha is the current origin/main tip');
  assert.ok(/workflows\/ci\.yml\/runs\?head_sha=/.test(gate) && /event=push/.test(gate) && /conclusion==\\?"?success/.test(gate),
    'gate must require a green PUSH-event ci.yml run for the SHA');
});

/* ── two jobs: validate (no secrets) → deploy (protected env + secrets) ───────────────────────── */

// Slice a top-level job's block (robust for the LAST job, unlike a `\Z` lookahead which is not JS regex).
function jobBlock(wf, id) {
  const start = wf.search(new RegExp(`^  ${id}:\\s*$`, 'm'));
  if (start < 0) return '';
  const rest = wf.slice(start + 1);
  const next = rest.search(/^ {2}[a-z-]+:\s*$/m);
  return next < 0 ? rest : rest.slice(0, next);
}

test('the validation job holds NO production secrets, the deploy job uses the protected environment', () => {
  const wf = read(WF);
  const validate = jobBlock(wf, 'validate');
  const deploy = jobBlock(wf, 'deploy');
  assert.ok(validate.length > 0 && deploy.length > 0, 'both validate and deploy jobs must exist');
  // Validate job: no environment, no secrets.
  assert.ok(!/environment:/.test(validate), 'the validate job must NOT reference an environment');
  assert.ok(!/\$\{\{\s*secrets\./.test(validate), 'the validate job must NOT reference any secret');
  // Deploy job: the exact protected environment + needs validate.
  assert.ok(/environment:\s*milepost-production/.test(deploy), 'the deploy job must reference environment milepost-production');
  assert.ok(/needs:\s*validate/.test(deploy), 'the deploy job must depend on validate');
  // Secrets appear ONLY in the deploy job.
  const wfSecrets = [...wf.matchAll(/\$\{\{\s*secrets\.([A-Z_]+)\s*\}\}/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(wfSecrets)].sort(), ['MILEPOST_SSH_KNOWN_HOSTS', 'MILEPOST_SSH_PRIVATE_KEY'],
    'only the two SSH secrets may be referenced');
  for (const s of wfSecrets) {
    assert.ok(deploy.includes(`secrets.${s}`), `secret ${s} must be used only in the deploy job`);
  }
});

/* ── pinned first-party actions ───────────────────────────────────────────────────────────────── */

test('every action is a first-party action pinned to a full commit SHA', () => {
  const wf = read(WF);
  const uses = [...wf.matchAll(/uses:\s*(\S+)/g)].map((m) => m[1]);
  assert.ok(uses.length > 0, 'the workflow must use at least one action');
  for (const u of uses) {
    assert.ok(/^actions\//.test(u), `only first-party actions/* allowed: ${u}`);
    assert.ok(/@[0-9a-f]{40}$/.test(u), `action not pinned to a full commit SHA: ${u}`);
  }
  assert.ok(/persist-credentials:\s*false/.test(wf), 'checkout must not persist credentials');
  assert.ok(/runs-on:\s*ubuntu-24\.04/.test(wf), 'runners must be fixed GitHub-hosted labels');
});

/* ── strict SSH client + restricted receiver ──────────────────────────────────────────────────── */

test('the SSH client is strict (batch, identities-only, strict host-key checking, publickey-only)', () => {
  const s = read(SSH);
  for (const opt of ['BatchMode yes', 'IdentitiesOnly yes', 'StrictHostKeyChecking yes', 'UserKnownHostsFile', 'PasswordAuthentication no']) {
    assert.ok(s.includes(opt), `ssh setup must set ${opt}`);
  }
  // Scan CODE (comments stripped) — a comment saying "no ssh-keyscan" must not trip these.
  const code = s.replace(/^\s*#.*$/gm, '');
  assert.ok(!/ssh-keyscan/.test(code), 'no ssh-keyscan trust-on-first-use is allowed');
  assert.ok(!/set -x/.test(code), 'no set -x (would risk leaking the key)');
});

test('the restricted receiver allows ONLY the two Milepost commands and rejects everything else', () => {
  const r = read(RECV);
  assert.ok(/milepost-audit\)\s*MODE=audit/.test(r) && /milepost-deploy\)\s*MODE=deploy/.test(r),
    'receiver must allow milepost-audit and milepost-deploy');
  assert.ok(/\*\)\s*echo "rejected/.test(r), 'receiver must reject every other SSH_ORIGINAL_COMMAND');
  assert.ok(/SSH_ORIGINAL_COMMAND/.test(r), 'receiver must gate on SSH_ORIGINAL_COMMAND');
  // The client command is matched EXACTLY (case with literal patterns), never eval/exec of the raw string.
  assert.ok(!/eval .*SSH_ORIGINAL_COMMAND/.test(r), 'receiver must never eval SSH_ORIGINAL_COMMAND');
});

/* ── no untrusted shell interpolation ─────────────────────────────────────────────────────────── */

test('untrusted inputs never reach a run: block (only env: mappings)', () => {
  const wf = read(WF);
  // No github.event / head_ref interpolation anywhere.
  assert.ok(!/\$\{\{\s*github\.event\./.test(wf) && !/\$\{\{\s*github\.head_ref/.test(wf),
    'no github.event.* / head_ref interpolation');
  // Every `${{ inputs.X }}` must be an env mapping line (KEY: ${{ inputs.X }}), never inline in a script.
  for (const line of wf.split(/\r?\n/)) {
    if (/\$\{\{\s*inputs\./.test(line)) {
      assert.ok(/^\s*[A-Za-z0-9_]+:\s*\$\{\{\s*inputs\./.test(line),
        `input interpolation must be an env mapping, not inline: ${line.trim()}`);
    }
  }
});

/* ── no automatic migration / config / installer behavior ─────────────────────────────────────── */

test('deployment never edits config.php, runs SQL/migrations, or uploads installers', () => {
  // Scan CODE only (full-line bash/YAML comments stripped) — a comment saying "never runs migrations" is fine.
  const stripComments = (s) => s.replace(/^\s*#.*$/gm, '');
  const applyCode = stripComments(read(APPLY));
  // config.php is only hashed, never written.
  assert.ok(/CONFIG_SHA_BEFORE/.test(applyCode), 'apply must snapshot config.php sha');
  assert.ok(!/>\s*"\$CONFIG_PHP"|>>\s*"\$CONFIG_PHP"|tee[^\n]*CONFIG_PHP/.test(applyCode), 'apply must never write config.php');
  assert.ok(/byte-identical/.test(read(APPLY)), 'apply must assert config.php stays byte-identical');
  for (const bad of [/\bmysql\b/i, /\bmigrat/i, /ENROLLKEY=/, /\.msi\b/, /installers\//]) {
    assert.ok(!bad.test(applyCode), `apply code must not reference ${bad}`);
  }
  const wfCode = stripComments(read(WF));
  for (const bad of [/\bmysql\b/i, /migrat/i, /installers\//, /scp\b/, /rsync\b/]) {
    assert.ok(!bad.test(wfCode), `deploy workflow code must not reference ${bad}`);
  }
  // Build packages only the deployable areas, never config/db/installers.
  const build = read(BUILD);
  assert.ok(/portal\/lib portal\/public portal\/resources portal\/cron/.test(read('tools/deploy/lib.sh')),
    'deployable areas must be lib/public/resources/cron only');
  assert.ok(!/portal\/config|portal\/db|portal\/installers/.test(build.replace(/#.*$/gm, '')),
    'build must not package config/db/installers (outside comments)');
});

/* ── ci.yml stays completely test-only ────────────────────────────────────────────────────────── */

test('the existing ci.yml remains test-only (no deploy, env, secret, ssh, or production)', () => {
  const ci = read(CI);
  assert.ok(!/environment:/.test(ci), 'ci.yml must not reference an environment');
  assert.ok(!/\$\{\{\s*secrets\./.test(ci), 'ci.yml must not reference secrets');
  assert.ok(!/milepost-production/.test(ci), 'ci.yml must not reference the production environment');
  for (const bad of [/(^|\s)ssh\s/m, /(^|\s)scp\s/m, /ssh_setup|run_remote|deploy-production/]) {
    assert.ok(!bad.test(ci), `ci.yml must contain no deployment reference: ${bad}`);
  }
  // The deploy workflow is a SEPARATE file (ci.yml must not embed it).
  assert.ok(!/workflow_dispatch/.test(ci) || /pull_request/.test(ci), 'ci.yml stays test-only triggers');
});
