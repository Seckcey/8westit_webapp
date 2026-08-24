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
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(REPO_ROOT, rel));

const WF = '.github/workflows/deploy-production.yml';
const CI = '.github/workflows/ci.yml';
const GATE = 'tools/deploy/validate_gate.sh';
const REVALIDATE = 'tools/deploy/revalidate_after_approval.sh';
const SSH = 'tools/deploy/ssh_setup.sh';
const RECV = 'tools/deploy/receiver.sh';
const APPLY = 'tools/deploy/remote_apply.sh';
const BUILD = 'tools/deploy/build_release.sh';
const LIB = 'tools/deploy/lib.sh';
const VERIFY = 'tools/deploy/verify_archive.sh';
const CONFIRM_MIGRATION = 'tools/deploy/confirm_migration.sh';
const CONFIRM_DEPLOY = 'tools/deploy/confirm_deploy.sh';

const bashCommand = ['bash', 'C:\\Program Files\\Git\\bin\\bash.exe']
  .find((candidate) => spawnSync(candidate, ['-c', 'exit 0'], { encoding: 'utf8' }).status === 0);
const haveBash = Boolean(bashCommand);

function runChecked(command, args, options = {}) {
  const result = spawnSync(command, args, { encoding: 'utf8', ...options });
  assert.equal(result.status, 0, `${command} ${args.join(' ')} failed:\n${result.stdout || ''}${result.stderr || ''}`);
  return (result.stdout || '').trim();
}

function makeChainFixture(t, { legacyMarkerMissing = false } = {}) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-migration-chain-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const deployDir = path.join(root, 'tools', 'deploy');
  fs.mkdirSync(deployDir, { recursive: true });
  fs.copyFileSync(path.join(REPO_ROOT, CONFIRM_MIGRATION), path.join(deployDir, 'confirm_migration.sh'));
  const legacyMarker = path.join(root, 'portal', 'db', 'migrations', '2026-08-10_tenant_provision_requests.sql');
  if (!legacyMarkerMissing) {
    fs.mkdirSync(path.dirname(legacyMarker), { recursive: true });
    fs.writeFileSync(legacyMarker, '-- already accepted legacy marker\n');
  }

  runChecked('git', ['init', '-q'], { cwd: root });
  runChecked('git', ['config', 'user.email', 'workflow-test@example.invalid'], { cwd: root });
  runChecked('git', ['config', 'user.name', 'Workflow Test'], { cwd: root });
  runChecked('git', ['add', '.'], { cwd: root });
  runChecked('git', ['commit', '-q', '-m', 'baseline'], { cwd: root });
  const baseline = runChecked('git', ['rev-parse', 'HEAD'], { cwd: root });

  for (const marker of [
    'portal/db/migrations/2026-08-21_self_healing_v2.sql',
    'portal/db/migrations/2026-08-21_script_catalog_provenance.sql',
    'portal/db/migrations/2026-08-21_script_community_foundation.sql',
    'portal/db/migrations/2026-08-21_script_community_mine_index.sql',
  ]) {
    const absolute = path.join(root, ...marker.split('/'));
    fs.mkdirSync(path.dirname(absolute), { recursive: true });
    fs.writeFileSync(absolute, '-- fixed marker\n');
  }
  if (legacyMarkerMissing) {
    fs.mkdirSync(path.dirname(legacyMarker), { recursive: true });
    fs.writeFileSync(legacyMarker, '-- newly introduced legacy marker\n');
  }
  runChecked('git', ['add', 'portal/db/migrations'], { cwd: root });
  runChecked('git', ['commit', '-q', '-m', 'target'], { cwd: root });
  const target = runChecked('git', ['rev-parse', 'HEAD'], { cwd: root });
  return { root, baseline, target, script: path.join(deployDir, 'confirm_migration.sh') };
}

const migrationPhrases = {
  self_healing_v2: ['APPLY MILEPOST SELF HEALING V2 MIGRATION', 'SYNCED MILEPOST SELF HEALING V2 TOOLS FOR '],
  script_catalog_provenance: ['APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION', 'SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR '],
  script_community_foundation: ['APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION', 'SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR '],
  script_community_mine_index: ['APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION', 'SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR '],
};

function runChainConfirmation(fixture, releaseMode, selection) {
  const phrases = migrationPhrases[selection] || ['', ''];
  return spawnSync(bashCommand, [fixture.script], {
    cwd: fixture.root,
    encoding: 'utf8',
    env: {
      PATH: process.env.PATH,
      MP_RELEASE_MODE: releaseMode,
      MP_MIGRATION_MODE: releaseMode === 'audit' || releaseMode === 'adopt' ? 'audit' : 'apply',
      MP_MIGRATION_SELECTION: selection,
      MP_MIGRATION_CONFIRMATION: phrases[0],
      MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `${phrases[1]}${fixture.target}`,
      MP_MIGRATION_TARGET_SHA: fixture.target,
      MP_MIGRATION_EXPECTED_CURRENT_SHA: fixture.baseline,
    },
  });
}

/* ── existence ────────────────────────────────────────────────────────────────────────────────── */

test('all Phase 1E deployment files exist', () => {
  for (const f of [WF, GATE, REVALIDATE, SSH, RECV, APPLY, BUILD, LIB, VERIFY, 'tools/deploy/run_remote.sh',
    'tools/deploy/confirm_deploy.sh', 'tools/deploy/validate_release_metadata.php',
    'tools/deploy/receiver.conf.example', 'tools/deploy/tests/run_scenarios.sh']) {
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
  for (const inp of ['expected_sha', 'expected_current_sha', 'mode', 'confirmation', 'migration',
                     'migration_confirmation', 'migration_server_tooling_confirmation']) {
    assert.ok(wf.includes(`${inp}:`), `input ${inp} must be declared`);
  }
  assert.ok(/mode:[\s\S]*?type:\s*choice[\s\S]*?default:\s*audit/.test(wf), 'mode must be a choice defaulting to audit');
  assert.match(wf, /options:\s*\n\s*- audit\s*\n\s*- adopt\s*\n\s*- migrate\s*\n\s*- deploy/,
    'mode choices must include the explicit database-only migrate path');
  // The optional migration is a FIXED choice (no free-form path/SQL/command/database input) defaulting to none.
  assert.ok(/migration:[\s\S]*?type:\s*choice[\s\S]*?phase4a4_approval_table[\s\S]*?default:\s*none/.test(wf),
    'migration must be a fixed choice (none | phase4a4_approval_table) defaulting to none');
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
  // The main tip is resolved via the REST API (private repo + persist-credentials:false), never git fetch.
  assert.ok(/mp_get_remote_main_tip/.test(gate) && /\$TIP.*==.*\$GITHUB_SHA/.test(gate), 'gate must confirm github.sha is the current main tip (via the REST helper)');
  assert.ok(!/git fetch/.test(gate.replace(/^\s*#.*$/gm, '')), 'gate must NOT execute git fetch (the checkout carries no credentials)');
  // The CI-status check lives in lib.sh and requires the LATEST completed push run to be success.
  assert.ok(/mp_require_green_latest_push_ci/.test(gate), 'gate must call the shared latest-run CI check');
  const lib = read(LIB);
  assert.ok(/workflows\/ci\.yml\/runs\?head_sha=/.test(lib) && /event=push/.test(lib)
    && /sort_by\(\.run_started_at\)\s*\|\s*last/.test(lib) && /conclusion/.test(lib),
    'lib.sh must require the LATEST push-event ci.yml run for the SHA to be success');
});

/* ── C2: post-approval revalidation runs before the SSH secret is written ──────────────────────── */

test('the protected deploy job re-validates after approval, before SSH setup', () => {
  const wf = read(WF);
  const deploy = jobBlock(wf, 'deploy');
  const iReval = deploy.indexOf('revalidate_after_approval.sh');
  const iSsh = deploy.indexOf('ssh_setup.sh');
  const iStream = deploy.indexOf('run_remote.sh');
  assert.ok(iReval > 0, 'deploy job must run revalidate_after_approval.sh');
  assert.ok(iSsh > 0 && iReval < iSsh, 'post-approval revalidation must run BEFORE ssh_setup writes the key');
  // The pre-approval gate still runs in the validate job.
  assert.ok(jobBlock(wf, 'validate').includes('validate_gate.sh'), 'validate job must run the pre-approval gate');
  // Revalidation re-checks tip, latest CI, and the artifact metadata.
  const rev = read(REVALIDATE);
  assert.ok(/mp_get_remote_main_tip/.test(rev) && /no longer the tip/i.test(rev), 'revalidation must re-check the main tip (via the REST helper)');
  assert.ok(!/git fetch/.test(rev.replace(/^\s*#.*$/gm, '')), 'revalidation must NOT execute git fetch');
  assert.ok(/mp_require_green_latest_push_ci/.test(rev), 'revalidation must re-check the latest green CI');
  assert.ok(/targetSha/.test(rev) && /expectedCurrentSha/.test(rev) && /META_PATH/.test(rev),
    'revalidation must re-check the downloaded artifact metadata');
  // The artifact is re-verified against its detached checksum before streaming.
  assert.ok(iStream > 0, 'deploy job must stream via run_remote.sh');
  assert.ok(deploy.includes('verify_archive.sh'), 'deploy job must verify the artifact checksum');
  assert.ok(/verify_archive\.sh/.test(read('tools/deploy/run_remote.sh')), 'run_remote must verify the checksum before streaming');
});

/* ── C6: the approved roots are NOT GitHub variables (server-side receiver.conf is the authority) ─ */

test('unused root GitHub variables are removed; only SSH coordinates remain', () => {
  const wf = read(WF);
  for (const v of ['MILEPOST_PORTAL_ROOT', 'MILEPOST_BACKUP_ROOT', 'MILEPOST_BASE_URL']) {
    assert.ok(!new RegExp(`vars\\.${v}`).test(wf), `the misleading unused variable ${v} must be removed`);
  }
  const usedVars = [...wf.matchAll(/\$\{\{\s*vars\.([A-Z_]+)\s*\}\}/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(usedVars)].sort(), ['MILEPOST_SSH_HOST', 'MILEPOST_SSH_PORT', 'MILEPOST_SSH_USER'],
    'only the SSH connection coordinates may be GitHub variables');
  // The receiver reads ONLY its script-local conf and never a client-provided config path.
  const recv = read(RECV);
  assert.ok(/CONF="\$HERE\/receiver\.conf"/.test(recv), 'receiver must use its script-local receiver.conf');
  assert.ok(!/MILEPOST_RECEIVER_CONF/.test(recv), 'receiver must not honor a client-provided config path');
});

/* ── C1: the remote inspects the archive before extracting it ──────────────────────────────────── */

test('the remote validates the archive fully before extraction', () => {
  const lib = read(LIB);
  assert.ok(/mp_inspect_and_extract_archive/.test(lib), 'lib.sh must define a safe inspect+extract helper');
  assert.ok(/mp_archive_size_limit/.test(lib), 'lib.sh must enforce a compressed size limit');
  assert.ok(/--no-same-owner --no-same-permissions/.test(lib), 'extraction must neutralize ownership/permissions');
  const apply = read(APPLY);
  assert.ok(/mp_inspect_and_extract_archive/.test(apply), 'remote_apply must inspect+extract via the safe helper');
  assert.ok(!/tar -xzf "\$ARCHIVE"/.test(apply.replace(/^\s*#.*$/gm, '')), 'remote_apply must not raw-extract before validating');
});

/* ── C3/C4: lock-before-baseline, no count-in-exit, universal rollback, atomic state ───────────── */

test('the remote gate is race-free and rolls back universally', () => {
  const apply = read(APPLY);
  const iLock = apply.indexOf('acquire_lock');
  const iGate = apply.search(/mp_read_state_file|compare_baseline_to_live/);
  assert.ok(iLock > 0 && iLock < apply.indexOf('deploy refused:'), 'the lock must be acquired before the deploy state/baseline gate');
  assert.ok(/set -Eeuo pipefail/.test(apply), 'remote_apply must use set -E so ERR traps propagate');
  assert.ok(/trap 'abort[^']*' ERR/.test(apply) && /INT/.test(apply) && /TERM/.test(apply),
    'remote_apply must install a universal ERR/INT/TERM rollback handler');
  assert.ok(/MP_DISC/.test(apply) && !/return "\$disc"/.test(apply),
    'discrepancy counts must not be encoded in an exit status');
  assert.ok(/mktemp -d "\$MP_BACKUP_ROOT\/milepost-backup-/.test(apply), 'backups must use a collision-resistant mktemp dir');
  assert.ok(/STATE_TMP=.*mp-tmp/.test(apply) && /mv -f "\$STATE_TMP" "\$MP_STATE_FILE"/.test(apply),
    'state must be updated atomically via a temp sibling + rename');
  assert.ok(/restore_state/.test(apply), 'rollback must restore or remove the state file');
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

function namedStep(block, name) {
  const start = block.indexOf(`- name: ${name}`);
  if (start < 0) return '';
  const rest = block.slice(start + 1);
  const next = rest.search(/^\s{6}- name:/m);
  return next < 0 ? block.slice(start) : block.slice(start, start + 1 + next);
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

test('database-only migrate applies one fixed migration and cannot release portal bytes or state', () => {
  const wf = read(WF);
  const validate = jobBlock(wf, 'validate');
  const deploy = jobBlock(wf, 'deploy');
  const guard = namedStep(validate, 'Gate database-only migrate inputs');
  assert.match(guard, /if:\s*\$\{\{ inputs\.mode == 'migrate' \}\}/,
    'the database-only input guard must run only for migrate mode');
  assert.match(guard, /"\$MP_MIGRATION" != "none"/,
    'migrate must select exactly one fixed migration rather than none');
  assert.match(guard, /"\$MP_MIGRATION_RECOVERY" == "none"/,
    'migrate must refuse every incident recovery path');

  for (const [name, block] of [
    ['portal release build', namedStep(validate, 'Build the release package (git-tracked deployable files only)')],
    ['portal release verification', namedStep(deploy, 'Verify the release artifact against its detached checksum')],
    ['portal release stream', namedStep(deploy, 'Stream the release to the restricted receiver (audit/deploy)')],
  ]) {
    assert.match(block, /if:\s*\$\{\{ inputs\.mode != 'migrate' \}\}/,
      `${name} must be structurally unreachable in migrate mode`);
  }
  const packageMigration = namedStep(validate, 'Package the selected protected migration');
  assert.match(packageMigration, /if:\s*\$\{\{ inputs\.migration != 'none' \}\}/,
    'only the single fixed migration choice may be packaged');
  const applyMigration = namedStep(deploy, 'Apply/audit the protected migration (before the portal deploy)');
  assert.match(applyMigration, /inputs\.mode == 'deploy' \|\| inputs\.mode == 'migrate'/,
    'migrate must invoke the protected receiver in apply mode exactly once');
  assert.equal((applyMigration.match(/run_remote\.sh/g) || []).length, 1,
    'the selected migration must have exactly one normal protected-receiver invocation');
  assert.match(wf, /MP_RELEASE_MODE:\s*\$\{\{ inputs\.mode \}\}/,
    'the release mode must be passed to the migration prerequisite gate');

  const globalConfirm = read(CONFIRM_DEPLOY);
  assert.match(globalConfirm, /migrate\)[\s\S]*MIGRATE MILEPOST DATABASE ONLY/,
    'migrate must require its exact global database-only confirmation phrase');
  const revalidate = read(REVALIDATE);
  assert.match(revalidate, /MODE" == "migrate"[\s\S]*mp_require_green_latest_push_ci/,
    'migrate must revalidate current-main-tip green CI without release metadata');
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
  for (const opt of ['BatchMode yes', 'IdentitiesOnly yes', 'StrictHostKeyChecking yes', 'UserKnownHostsFile',
    'PasswordAuthentication no', 'RequestTTY no', 'ClearAllForwardings yes']) {
    assert.ok(s.includes(opt), `ssh setup must set ${opt}`);
  }
  // Scan CODE (comments stripped) — a comment saying "no ssh-keyscan" must not trip these.
  const code = s.replace(/^\s*#.*$/gm, '');
  assert.ok(!/ssh-keyscan/.test(code), 'no ssh-keyscan trust-on-first-use is allowed');
  assert.ok(!/set -x/.test(code), 'no set -x (would risk leaking the key)');
  // C7: host/port/user are validated before the config is written, and the key/known_hosts are checked.
  assert.ok(/MILEPOST_SSH_HOST.*=~.*\^\[A-Za-z0-9\]/.test(code), 'ssh setup must validate the host shape');
  assert.ok(/MILEPOST_SSH_PORT.*65535/.test(code), 'ssh setup must bound the port to 1-65535');
  assert.ok(/MILEPOST_SSH_USER.*=~/.test(code), 'ssh setup must validate the user shape');
  assert.ok(/ssh-keygen -y/.test(code), 'ssh setup must validate the private key with ssh-keygen without printing it');
  assert.ok(/ssh-keygen -F/.test(code), 'ssh setup must confirm known_hosts has a pinned entry for the host');
});

/* ── C5: build enables rename/copy detection, validates tree modes, strict metadata ────────────── */

test('the release builder handles renames/copies and validates git tree modes', () => {
  const build = read(BUILD);
  assert.ok(/--find-renames/.test(build) && /--find-copies/.test(build), 'build must enable rename + copy detection');
  assert.ok(/mp_git_require_regular_blob/.test(build), 'build must validate the git mode of every added path');
  assert.ok(/120000/.test(build) && /160000/.test(build), 'build must reject symlink (120000) and gitlink (160000) modes');
  assert.ok(/mp_die "baseline entry/.test(build), 'build must FAIL CLOSED on an unsafe baseline entry (no silent skip)');
  // Strict metadata validation exists and is invoked by the remote.
  const meta = read('tools/deploy/validate_release_metadata.php');
  assert.ok(/duplicate JSON key/.test(meta) && /JSON_THROW_ON_ERROR/.test(meta), 'metadata validator must reject dup keys and malformed JSON');
  assert.ok(/does not match the changed manifest/.test(meta), 'metadata validator must require counts to match the manifests');
  assert.ok(/validate_release_metadata\.php/.test(read(APPLY)), 'remote_apply must run the strict metadata validator');
});

/* ── C8: acceptance is HTTPS-only, a defined route, no redirects, no leaked body ───────────────── */

test('HTTP acceptance is HTTPS-only, refuses redirects, and probes a defined route', () => {
  const apply = read(APPLY);
  assert.ok(/mp_validate_https_base_url/.test(apply), 'remote_apply must validate the base URL is safe HTTPS');
  assert.ok(/--proto '=https'/.test(apply), 'the default acceptance must force HTTPS only');
  assert.ok(/--max-redirs 0/.test(apply), 'the default acceptance must refuse redirects');
  assert.ok(/MP_ACCEPT_PATH/.test(apply), 'acceptance must probe a defined route, not the bare host');
  assert.ok(/-o \/dev\/null/.test(apply), 'the acceptance response body must not be logged');
  const lib = read(LIB);
  assert.ok(/must not embed credentials/.test(lib) && /query string/.test(lib) && /fragment/.test(lib),
    'the base URL validator must reject credentials, query, and fragment');
});

test('the restricted receiver allows ONLY the fixed Milepost commands and rejects everything else', () => {
  const r = read(RECV);
  assert.ok(/milepost-audit\)\s*RUNNER=apply;\s*MODE=audit/.test(r) && /milepost-deploy\)\s*RUNNER=apply;\s*MODE=deploy/.test(r),
    'receiver must allow milepost-audit and milepost-deploy (deploy runner)');
  // Phase 1E.2: the state-only first-EC2 adopt command dispatches to the same apply runner in adopt mode.
  assert.ok(/milepost-adopt\)\s*RUNNER=apply;\s*MODE=adopt/.test(r),
    'receiver must allow milepost-adopt (apply runner, adopt mode)');
  assert.ok(/milepost-migrate-audit\)\s*RUNNER=migrate;\s*MODE=audit/.test(r) && /milepost-migrate\)\s*RUNNER=migrate;\s*MODE=apply/.test(r),
    'receiver must allow the two migration commands (migrate runner)');
  assert.ok(/\*\)\s*echo "rejected/.test(r), 'receiver must reject every other SSH_ORIGINAL_COMMAND');
  assert.ok(/SSH_ORIGINAL_COMMAND/.test(r), 'receiver must gate on SSH_ORIGINAL_COMMAND');
  // The migration commands dispatch to the dedicated remote_migrate.sh (never remote_apply.sh).
  assert.ok(/migrate\)\s*RUNNER_SCRIPT="remote_migrate\.sh"/.test(r), 'migration must dispatch to remote_migrate.sh');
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
  assert.match(applyCode, /snapshot_config_under_lock\(\)[\s\S]*?LOCK_HELD[\s\S]*?CONFIG_SHA_BEFORE="\$\(mp_sha256 "\$CONFIG_PHP"\)"/,
    'config snapshot helper must require lock ownership before hashing config.php');
  assert.equal((applyCode.match(/^\s*snapshot_config_under_lock\s*$/gm) || []).length, 3,
    'audit, adopt, and deploy must each take exactly one config snapshot under lock');
  const auditStart = applyCode.indexOf('if [[ "$MODE" == "audit" ]]');
  const adoptStart = applyCode.indexOf('if [[ "$MODE" == "adopt" ]]');
  const deployStart = applyCode.indexOf('DEPLOY target=');
  assert.ok(auditStart >= 0 && adoptStart > auditStart && deployStart > adoptStart,
    'audit, adopt, and deploy blocks must remain distinct and ordered');
  for (const [name, block] of [
    ['audit', applyCode.slice(auditStart, adoptStart)],
    ['adopt', applyCode.slice(adoptStart, deployStart)],
    ['deploy', applyCode.slice(deployStart)],
  ]) {
    const acquire = block.indexOf('acquire_lock');
    const snapshot = block.indexOf('snapshot_config_under_lock');
    assert.ok(acquire >= 0 && snapshot > acquire,
      `${name} must acquire the shared lock before it snapshots config.php`);
  }
  assert.ok(!/>\s*"\$CONFIG_PHP"|>>\s*"\$CONFIG_PHP"|tee[^\n]*CONFIG_PHP/.test(applyCode), 'apply must never write config.php');
  assert.ok(/byte-identical/.test(read(APPLY)), 'apply must assert config.php stays byte-identical');
  // The PORTAL deploy path (remote_apply.sh) NEVER runs SQL or a migration — that invariant is unchanged.
  for (const bad of [/\bmysql\b/i, /\bmigrat/i, /ENROLLKEY=/, /\.msi\b/, /installers\//]) {
    assert.ok(!bad.test(applyCode), `apply code must not reference ${bad}`);
  }
  // The deploy WORKFLOW may orchestrate the CONSTRAINED, fixed-selection migration (delegated to the
  // dedicated tooling), but must never run a mysql client, arbitrary/inline SQL, installers, scp, or rsync.
  const wfCode = stripComments(read(WF));
  for (const bad of [/\bmysql\b/i, /installers\//, /\bscp\b/, /\brsync\b/,
                     /CREATE\s+TABLE/i, /INSERT\s+INTO/i, /\bDROP\s+TABLE\b/i, /--defaults-extra-file/]) {
    assert.ok(!bad.test(wfCode), `deploy workflow code must not reference ${bad}`);
  }
  // Build packages only the deployable areas, never config/db/installers.
  const build = read(BUILD);
  assert.ok(/portal\/lib portal\/public portal\/resources portal\/cron/.test(read('tools/deploy/lib.sh')),
    'deployable areas must be lib/public/resources/cron only');
  assert.ok(!/portal\/config|portal\/db|portal\/installers/.test(build.replace(/#.*$/gm, '')),
    'build must not package config/db/installers (outside comments)');
});

test('the workflow migration is a FIXED selection with a DISTINCT phrase, applied before the deploy', () => {
  const wf = read(WF);
  // Only the pinned id is selectable — no free-form path/SQL/command/database input.
  assert.ok(/options:\s*\n\s*-\s*none\s*\n\s*-\s*phase4a4_approval_table/.test(wf),
    'migration options must begin with none + the pinned catalog');
  assert.ok(/-\s*tenant_provision_requests/.test(wf),
    'the automatic tenant-provisioning migration must be a fixed selection');
  assert.ok(/-\s*phase3_recurring_patching/.test(wf),
    'the recurring-patching migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_foundation/.test(wf),
    'the SNMP foundation migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_client_secrets/.test(wf),
    'the SNMP client-secrets migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_health_monitoring/.test(wf),
    'the SNMP health-monitoring migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_network_alerts/.test(wf),
    'the SNMP network-alert migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_interfaces/.test(wf),
    'the SNMP interfaces migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_lldp_topology/.test(wf),
    'the SNMP LLDP topology migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_interface_history/.test(wf),
    'the SNMP interface-history migration must be a fixed selection');
  assert.ok(/-\s*phase7_3_snmp_network_rules/.test(wf),
    'the SNMP network-rules migration must be a fixed selection');
  assert.ok(/-\s*self_healing_v2/.test(wf),
    'Self-Healing v2 must be a fixed migration selection');
  assert.ok(/-\s*script_catalog_provenance/.test(wf),
    'script-catalog provenance must be a fixed migration selection');
  assert.ok(/-\s*script_community_foundation/.test(wf),
    'script-community foundation must be a fixed migration selection');
  assert.ok(/-\s*script_community_mine_index/.test(wf),
    'script-community Mine index must be a fixed migration selection');
  // Each migration is gated by its OWN phrase in confirm_migration.sh; the workflow must name the
  // new selection's exact phrase and keep it distinct from the portal deploy phrase.
  assert.ok(/APPLY MILEPOST TENANT PROVISIONING MIGRATION/.test(wf),
    'tenant provisioning migration must require its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'), /SYNCED MILEPOST RECURRING PATCHING TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'recurring patching must require a target-SHA-bound server-tool sync attestation');
  assert.match(read('tools/deploy/confirm_migration.sh'), /SYNCED MILEPOST SNMP FOUNDATION TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP foundation must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP FOUNDATION MIGRATION/.test(wf),
    'SNMP foundation migration must name its distinct phrase');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP CLIENT SECRETS MIGRATION/.test(wf),
    'SNMP client-secrets migration must name its distinct phrase');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP HEALTH MONITORING MIGRATION/.test(wf),
    'SNMP health-monitoring migration must name its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'), /SYNCED MILEPOST SNMP HEALTH MONITORING TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP health monitoring must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP NETWORK ALERTS MIGRATION/.test(wf),
    'SNMP network-alert migration must name its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SNMP NETWORK ALERTS TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP network alerts must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP INTERFACES MIGRATION/.test(wf),
    'SNMP interfaces migration must name its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SNMP INTERFACES TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP interfaces must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP LLDP TOPOLOGY MIGRATION/.test(wf),
    'SNMP LLDP topology migration must name its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SNMP LLDP TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP LLDP topology must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP INTERFACE HISTORY MIGRATION/.test(wf),
    'SNMP interface-history migration must name its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SNMP INTERFACE HISTORY TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP interface history must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST PHASE7_3 SNMP NETWORK RULES MIGRATION/.test(wf),
    'SNMP network-rules migration must name its distinct phrase');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SNMP NETWORK RULES TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'SNMP network rules must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST SELF HEALING V2 MIGRATION/.test(wf),
    'Self-Healing v2 must name its distinct confirmation phrase in the workflow help');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SELF HEALING V2 TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'Self-Healing v2 must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION/.test(wf),
    'script-catalog provenance must name its distinct confirmation phrase in the workflow help');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'script-catalog provenance must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION/.test(wf),
    'script-community foundation must name its distinct confirmation phrase in the workflow help');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'script-community foundation must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION/.test(wf),
    'script-community Mine index must name its distinct confirmation phrase in the workflow help');
  assert.match(read('tools/deploy/confirm_migration.sh'),
    /SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'script-community Mine index must require a target-SHA-bound server-tool sync attestation');
  assert.ok(/DEPLOY MILEPOST PRODUCTION/.test(wf), 'the deploy phrase remains distinct');
  // Delegated entirely to the dedicated, pinned migration tooling.
  assert.ok(/build_migration\.sh/.test(wf) && /confirm_migration\.sh/.test(wf),
    'the workflow must use the dedicated migration packaging + confirmation tooling');
  assert.match(wf, /MP_MIGRATION_TARGET_SHA:\s*\$\{\{ inputs\.expected_sha \}\}/,
    'the server-tool sync attestation must bind to the exact release target');
  assert.match(wf, /MP_MIGRATION_EXPECTED_CURRENT_SHA:\s*\$\{\{ inputs\.expected_current_sha \}\}/,
    'the first-release migration prerequisite must inspect the accepted production commit');
  assert.match(wf, /name: Checkout the client-side deploy scripts[\s\S]{0,500}fetch-depth:\s*0/,
    'the protected job must fetch enough history to inspect the accepted production tree');
  assert.match(wf, /MP_MIGRATION_SERVER_TOOLING_CONFIRMATION:\s*\$\{\{ inputs\.migration_server_tooling_confirmation \}\}/,
    'the workflow must pass the separate server-tool sync attestation to the gate');
  const confirm = read('tools/deploy/confirm_migration.sh');
  const confirmStepStart = wf.indexOf('- name: Confirm migration phrase and server-tool sync');
  const confirmStepEnd = wf.indexOf('\n      - name:', confirmStepStart + 1);
  assert.ok(confirmStepStart > 0 && confirmStepEnd > confirmStepStart,
    'the migration prerequisite confirmation step must exist as one bounded step');
  assert.doesNotMatch(wf.slice(confirmStepStart, confirmStepEnd), /^\s*if:/m,
    'the prerequisite gate must run even when migration=none');
  assert.match(confirm, /portal\/db\/migrations\/2026-08-10_tenant_provision_requests\.sql/,
    'the first-release prerequisite must use the fixed receipt-migration marker');
  assert.match(confirm, /git -C "\$REPO_ROOT" cat-file -e "\$\{MP_MIGRATION_EXPECTED_CURRENT_SHA\}:\$provision_marker"/,
    'the gate must inspect the exact accepted baseline commit rather than trusting prose');
  assert.match(confirm, /\[\[ "\$selection" == "tenant_provision_requests" \]\][\s\S]{0,220}must be applied before the first portal release/,
    'a baseline without the marker must refuse none or a different migration');
  assert.match(confirm, /self_healing_v2_marker="portal\/db\/migrations\/2026-08-21_self_healing_v2\.sql"/,
    'the Self-Healing v2 prerequisite must use the fixed tracked migration marker');
  assert.match(confirm,
    /script_catalog_provenance_marker="portal\/db\/migrations\/2026-08-21_script_catalog_provenance\.sql"/,
    'the script-catalog provenance prerequisite must use the fixed tracked migration marker');
  assert.match(confirm,
    /script_community_foundation_marker="portal\/db\/migrations\/2026-08-21_script_community_foundation\.sql"/,
    'the script-community prerequisite must use the fixed tracked migration marker');
  assert.match(confirm,
    /script_community_mine_index_marker="portal\/db\/migrations\/2026-08-21_script_community_mine_index\.sql"/,
    'the Mine-index prerequisite must use the fixed tracked migration marker');
  assert.match(confirm,
    /"self_healing_v2:\$self_healing_v2_marker"[\s\S]*"script_catalog_provenance:\$script_catalog_provenance_marker"[\s\S]*"script_community_foundation:\$script_community_foundation_marker"[\s\S]*"script_community_mine_index:\$script_community_mine_index_marker"/,
    'the pending chain must end with the Mine publisher-history index after its foundation');
  assert.match(confirm,
    /required_release_selection="\$\{pending_chain\[\$pending_tail_index\]\}"[\s\S]*latest newly introduced Self-Healing\/script-library chain member/,
    'a release-capable audit/deploy must select the newest introduced chain member');
  assert.match(confirm,
    /MP_RELEASE_MODE" == "migrate"[\s\S]*selected_pending[\s\S]*exactly one newly introduced member/,
    'database-only migrate may stage one selected member of the newly introduced chain');
  for (const legacy of ['provision_marker', 'onboarding_marker', 'patching_marker']) {
    assert.match(confirm, new RegExp(`MP_RELEASE_MODE" != "migrate" && -f "\\$REPO_ROOT/\\$${legacy}"`),
      `${legacy} portal-release prerequisite must not block a database-only staging run`);
  }
  const communityDoc = read('docs/SCRIPT_COMMUNITY_FOUNDATION.md');
  assert.match(communityDoc, /application and database foundation are deployed/i,
    'the community handoff must record the separately authorized application release');
  assert.match(communityDoc, /all four schemas have been applied to production/i,
    'the community handoff must record the verified database-only production foundation');
  assert.match(communityDoc, /dark portal source deployed/i,
    'the community handoff must preserve the initial dark-release evidence');
  assert.match(communityDoc, /community release gates are live/i,
    'the handoff must record the separately authorized production activation');
  assert.match(communityDoc, /all three were activated on 2026-08-22/i,
    'the handoff must identify which gated actions were activated and when');
  assert.match(communityDoc, /SCRIPT_COMMUNITY_FOUNDATION_PARTIAL_RECOVERY/,
    'the handoff must name the bounded S1/S2 recovery marker');
  assert.match(confirm, /SYNCED MILEPOST TENANT PROVISIONING TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'tenant provisioning audit/apply must require the target-SHA-bound server-tool sync phrase');
  assert.match(confirm, /\$selection" == "tenant_provision_requests"[\s\S]*MP_MIGRATION_MODE" == "apply"/,
    'server-tool sync must be checked before the apply-only DDL phrase so audit is covered too');
  // Migration-first: the migration is applied BEFORE the portal deploy stream.
  const applyIdx = wf.indexOf('Apply/audit the protected migration');
  const deployIdx = wf.indexOf('Stream the release to the restricted receiver');
  assert.ok(applyIdx > 0 && deployIdx > applyIdx, 'the migration must be applied before the portal deploy stream');
});

test('migrate global confirmation is exact and distinct from every per-migration phrase', (t) => {
  if (!haveBash) { t.skip('bash not available locally'); return; }
  const script = path.join(REPO_ROOT, CONFIRM_DEPLOY);
  const good = spawnSync(bashCommand, [script], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
    env: { PATH: process.env.PATH, MODE: 'migrate', CONFIRMATION: 'MIGRATE MILEPOST DATABASE ONLY' },
  });
  assert.equal(good.status, 0, `${good.stdout || ''}${good.stderr || ''}`);
  for (const wrong of ['', 'DEPLOY MILEPOST PRODUCTION', 'APPLY MILEPOST SELF HEALING V2 MIGRATION',
    'APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION',
    'MIGRATE MILEPOST DATABASE ONLY ']) {
    const refused = spawnSync(bashCommand, [script], {
      cwd: REPO_ROOT,
      encoding: 'utf8',
      env: { PATH: process.env.PATH, MODE: 'migrate', CONFIRMATION: wrong },
    });
    assert.notEqual(refused.status, 0, `migrate unexpectedly accepted ${JSON.stringify(wrong)}`);
  }
});

test('ordered chain allows one migration-only stage but final release requires the Mine-index tail', (t) => {
  if (!haveBash) { t.skip('bash not available locally'); return; }
  const fixture = makeChainFixture(t);

  for (const selection of ['self_healing_v2', 'script_catalog_provenance', 'script_community_foundation',
    'script_community_mine_index']) {
    const staged = runChainConfirmation(fixture, 'migrate', selection);
    assert.equal(staged.status, 0,
      `migrate must allow one pending chain member (${selection}):\n${staged.stdout || ''}${staged.stderr || ''}`);
  }
  for (const selection of ['none', 'phase4a4_approval_table']) {
    const refused = runChainConfirmation(fixture, 'migrate', selection);
    assert.notEqual(refused.status, 0, `migrate must refuse non-pending selection ${selection}`);
    assert.match(`${refused.stdout || ''}${refused.stderr || ''}`, /exactly one newly introduced member/);
  }

  const prematureRelease = runChainConfirmation(fixture, 'deploy', 'self_healing_v2');
  assert.notEqual(prematureRelease.status, 0, 'release must not stop at an earlier staged chain member');
  assert.match(`${prematureRelease.stdout || ''}${prematureRelease.stderr || ''}`,
    /release requires migration=script_community_mine_index/,
    'the final release must name the newly introduced chain tail');
  const finalRelease = runChainConfirmation(fixture, 'deploy', 'script_community_mine_index');
  assert.equal(finalRelease.status, 0,
    `Mine-index-tail release should pass the client-side gate:\n${finalRelease.stdout || ''}${finalRelease.stderr || ''}`);
});

test('database-only staging bypasses older portal-release markers without weakening their release gate', (t) => {
  if (!haveBash) { t.skip('bash not available locally'); return; }
  const fixture = makeChainFixture(t, { legacyMarkerMissing: true });
  const staged = runChainConfirmation(fixture, 'migrate', 'self_healing_v2');
  assert.equal(staged.status, 0,
    `an older newly introduced release marker must not hijack migrate mode:\n${staged.stdout || ''}${staged.stderr || ''}`);

  const release = runChainConfirmation(fixture, 'deploy', 'script_community_mine_index');
  assert.notEqual(release.status, 0, 'the older portal-release prerequisite must remain enforced for deploy');
  assert.match(`${release.stdout || ''}${release.stderr || ''}`, /tenant_provision_requests must be applied/);
});

/* ── C11: bounded archive resource use + materialized listings ─────────────────────────────────── */

test('the archive inspector bounds resources and materializes tar listings', () => {
  const lib = read(LIB);
  for (const fn of ['mp_uncompressed_limit', 'mp_members_limit', 'mp_file_limit', 'mp_total_limit', 'mp_manifest_limit']) {
    assert.ok(new RegExp(`${fn}\\(\\)`).test(lib), `lib.sh must define ${fn}`);
  }
  // Decompress to a capped plain tar (bomb defense) and reject an over-cap decompressed size.
  assert.ok(/gzip -dc .* \| head -c/.test(lib), 'inspector must cap decompression with head -c');
  assert.ok(/decompression bomb/i.test(lib), 'inspector must reject a decompression bomb');
  // Listings are materialized to files and each tar exit is checked (not hidden in a process sub).
  assert.ok(/tar[^\n]*-tvf "\$plain" > "\$listing"/.test(lib), 'verbose listing must be materialized to a file');
  assert.ok(/tar[^\n]*-tf "\$plain" > "\$names"/.test(lib), 'name listing must be materialized to a file');
  assert.ok(/too many members/i.test(lib) && /max file size/i.test(lib) && /total uncompressed bytes/i.test(lib),
    'inspector must enforce member/file/total caps');
  // Independent post-extraction re-confirmation.
  assert.ok(/extracted total bytes exceed|extracted file exceeds|extracted tree has too many/.test(lib),
    'inspector must independently re-confirm the extracted tree');
  assert.ok(/mp_check_manifest_sizes/.test(read(APPLY)), 'remote_apply must bound manifest sizes');
});

/* ── C12: the receiver runs remote_apply as a CHILD (never exec) and cleans its temp ───────────── */

test('the receiver preserves its EXIT cleanup (no exec) and removes its temp material', () => {
  const recv = read(RECV);
  const code = recv.replace(/^\s*#.*$/gm, '');
  assert.ok(!/exec\s+bash/.test(code), 'receiver must NOT exec away its cleanup');
  assert.ok(/bash "\$HERE\/\$RUNNER_SCRIPT"[^\n]*\|\| rc=\$\?/.test(code) && /exit "\$rc"/.test(code),
    'receiver must run the selected runner as a child and preserve its exact exit status');
  // The runner is one of exactly two server-pinned scripts — never a client-controlled path.
  assert.ok(/RUNNER_SCRIPT="remote_apply\.sh"/.test(code) && /RUNNER_SCRIPT="remote_migrate\.sh"/.test(code),
    'the runner must resolve to remote_apply.sh or remote_migrate.sh only');
  assert.ok(/trap 'rm -rf "\$TMPD"[^\n]*' EXIT/.test(code), 'receiver must remove its private temp dir on EXIT');
});

/* ── C13: live-tree symlink/special-file escape prevention ─────────────────────────────────────── */

test('audit + deploy reject symlink/special live paths and confine to the portal root', () => {
  const lib = read(LIB), apply = read(APPLY);
  assert.ok(/mp_safe_live_target\(\)/.test(lib) && /mp_live_has_symlinked_component\(\)/.test(lib),
    'lib.sh must provide live-path safety helpers');
  assert.ok(/escapes the portal root/.test(lib), 'a live path resolving outside the portal root must be rejected');
  assert.ok(/mp_safe_live_target "\$MP_PORTAL_ROOT"/.test(apply), 'deploy must validate every manifested live target before mutating');
  assert.ok(/SPECIAL/.test(apply), 'the live-tree audit must enumerate symlink/special entries as discrepancies');
});

/* ── C14/C15: strict baseline manifest + git file modes ────────────────────────────────────────── */

test('the baseline manifest is validated strictly and git file modes are carried + applied', () => {
  const lib = read(LIB), apply = read(APPLY), build = read(BUILD);
  assert.ok(/mp_verify_baseline_manifest\(\)/.test(lib), 'lib.sh must strictly validate the baseline manifest');
  assert.ok(/mp_verify_baseline_manifest "\$BASELINE"/.test(apply), 'remote_apply must run the baseline validator');
  assert.ok(/mp_check_changed_deleted_disjoint/.test(apply), 'a path may never be both changed and deleted');
  // Build records a 4th (mode) column; remote applies the exact mode and verifies it.
  assert.ok(/printf '%s\\t%s\\t%s\\t%s\\n'/.test(build), 'changed.tsv + baseline.tsv must carry the git mode');
  assert.ok(/mp_mode_perms/.test(apply) && /chmod "0\$perms"/.test(apply), 'deploy must apply the exact target git mode');
  assert.ok(/post-write mode .* != expected/.test(apply), 'deploy must verify the applied mode');
});

/* ── C16: race-safe lock ownership ─────────────────────────────────────────────────────────────── */

test('the lock is ownership-token protected and never removed by generic cleanup', () => {
  const lib = read(LIB), apply = read(APPLY);
  assert.ok(/mp_lock_acquire\(\)/.test(lib) && /mp_lock_release\(\)/.test(lib), 'lib.sh must provide token lock helpers');
  assert.ok(/\$lock\/owner/.test(lib) && /cur" == "\$token/.test(lib), 'release must check the ownership token');
  assert.ok(/the LOCK is NOT in here/.test(apply) || !/CLEANUP_DIRS\+=\("\$MP_LOCK_FILE"\)/.test(apply),
    'the lock must NOT be placed into generic staging cleanup');
});

/* ── C17: verified rollback, success finalization, no acceptance override in production ─────────── */

test('rollback is verified, finalization is trap-protected, and the receiver has no acceptance override', () => {
  const apply = read(APPLY);
  assert.ok(/verify_rollback\(\)/.test(apply), 'remote_apply must verify the rollback');
  assert.ok(/ROLLBACK INCOMPLETE/.test(apply) && /MANUAL RECOVERY/.test(apply), 'an incomplete rollback must fail loudly with recovery guidance');
  assert.ok(/POST_STATE/.test(apply), 'the state commit point must be tracked so a post-commit failure does not roll back into a mixed state');
  // Traps are only cleared AFTER finalization, at the very end.
  const lastTrapClear = apply.lastIndexOf('trap - ERR INT TERM');
  const stateCommit = apply.indexOf('POST_STATE=1');
  assert.ok(lastTrapClear > stateCommit && stateCommit > 0, 'ERR/INT/TERM protection must remain active through finalization');
  // Production acceptance is the built-in probe only; the receiver never forwards a check override.
  const recv = read(RECV).replace(/^\s*#.*$/gm, '');
  assert.ok(/unset MP_TEST_HTTP_CHECK MP_HTTP_CHECK/.test(recv), 'receiver must unset any client acceptance override');
  assert.ok(!/export[^\n]*MP_HTTP_CHECK/.test(recv), 'receiver must not forward MP_HTTP_CHECK');
  const example = read('tools/deploy/receiver.conf.example');
  assert.ok(!/^\s*(export\s+)?MP_HTTP_CHECK=/m.test(example) && !/^\s*(export\s+)?MP_TEST_HTTP_CHECK=/m.test(example),
    'receiver.conf.example must not set an acceptance override');
  // First-run historical-hybrid honesty is documented and enforced.
  assert.ok(/historical hybrid/i.test(read('docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md')),
    'the historical-hybrid first-run reality must be documented');
});

/* ── C18: complete/valid gzip decompression ────────────────────────────────────────────────────── */

test('the inspector requires a complete, valid gzip stream (no partial/suppressed decompression)', () => {
  const lib = read(LIB);
  assert.ok(/PIPESTATUS/.test(lib), 'the decompression pipeline status must be captured, not suppressed');
  assert.ok(/gzs="\$\{ps\[0\]/.test(lib), 'gzip exit status must be evaluated');
  assert.ok(/gzip did not decompress cleanly/.test(lib), 'a truncated/bad-CRC/corrupt gzip must be rejected');
  // The old suppress-everything form must be gone.
  assert.ok(!/head -c[^\n]*> "\$plain" \) 2>\/dev\/null \|\| true/.test(lib), 'the decompression result must no longer be suppressed with || true');
});

/* ── C19: exact live Unix modes ────────────────────────────────────────────────────────────────── */

test('audit/deploy/rollback enforce EXACT live Unix modes (only 644/755)', () => {
  const lib = read(LIB), apply = read(APPLY);
  assert.ok(/mp_file_mode\(\)/.test(lib) && /mp_mode_matches\(\)/.test(lib), 'lib.sh must provide exact-mode helpers');
  assert.ok(/mp_mode_matches "\$live" "\$mode"/.test(apply), 'the baseline compare must require the exact live mode');
  assert.ok(!/\[\[ ! -x "\$live" \]\]/.test(apply), 'the mode check must be exact, not just the executable bit');
  assert.ok(/exact mode not restored/.test(apply), 'rollback must verify the exact restored mode');
  assert.ok(/prior state not restored byte-for-byte/.test(apply) && /prior state mode not restored/.test(apply),
    'rollback must verify the state file byte-for-byte and its previous mode');
});

/* ── C20: reject live hard links ───────────────────────────────────────────────────────────────── */

test('deployable live files must have link count 1 (hard links refused everywhere)', () => {
  const lib = read(LIB), apply = read(APPLY);
  assert.ok(/mp_file_nlink\(\)/.test(lib) && /mp_is_hardlinked\(\)/.test(lib), 'lib.sh must provide a hard-link helper');
  assert.ok(/is hard-linked \(link count > 1\)/.test(lib), 'mp_safe_live_target must refuse a hard-linked target');
  assert.ok(/hard-linked, link count > 1/.test(apply), 'the full-tree audit must report hard-linked files as SPECIAL');
  assert.ok(/restored with link count > 1/.test(apply), 'rollback verification must require link count 1');
});

/* ── C21: receiver.conf is the sole source for every optional cap ──────────────────────────────── */

test('the receiver clears inherited config and re-exports every cap from receiver.conf only', () => {
  const recv = read(RECV);
  const code = recv.replace(/^\s*#.*$/gm, '');
  // Every deployment var (roots + all six caps + the test hook) is cleared before sourcing the conf.
  for (const v of ['MP_PORTAL_ROOT', 'MP_MAX_ARCHIVE_BYTES', 'MP_MAX_UNCOMPRESSED_BYTES', 'MP_MAX_ARCHIVE_MEMBERS',
    'MP_MAX_FILE_BYTES', 'MP_MAX_TOTAL_BYTES', 'MP_MAX_MANIFEST_BYTES', 'MP_TEST_HTTP_CHECK']) {
    assert.ok(new RegExp(`MP_CONFIG_VARS=\\([\\s\\S]*?${v}[\\s\\S]*?\\)`).test(code), `${v} must be in the cleared set`);
  }
  assert.ok(/for _v in "\$\{MP_CONFIG_VARS\[@\]\}"; do unset/.test(code), 'inherited config vars must be unset before sourcing the conf');
  // The clearing happens BEFORE sourcing receiver.conf.
  assert.ok(code.indexOf('unset "$_v"') < code.indexOf('source "$CONF"'), 'vars must be cleared before the conf is sourced');
  // Every optional cap is exported to remote_apply.
  for (const v of ['MP_MAX_ARCHIVE_BYTES', 'MP_MAX_UNCOMPRESSED_BYTES', 'MP_MAX_ARCHIVE_MEMBERS',
    'MP_MAX_FILE_BYTES', 'MP_MAX_TOTAL_BYTES', 'MP_MAX_MANIFEST_BYTES']) {
    assert.ok(new RegExp(`for _v in[\\s\\S]*?${v}`).test(code), `${v} must be exported to remote_apply`);
  }
  // The caps table is documented (example + operator doc).
  const example = read('tools/deploy/receiver.conf.example');
  for (const v of ['MP_MAX_UNCOMPRESSED_BYTES', 'MP_MAX_ARCHIVE_MEMBERS', 'MP_MAX_TOTAL_BYTES', 'MP_MAX_MANIFEST_BYTES']) {
    assert.ok(example.includes(v), `receiver.conf.example must document ${v}`);
  }
  assert.ok(/hard ceiling/i.test(read('docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md')),
    'the operator doc must document each cap default + hard ceiling');
});

/* ── PHP-runtime bounce: deploy reloads mod_php BEFORE the acceptance probe ─────────────────────── */

test('the deploy bounces the PHP runtime after the tree goes live and before acceptance', () => {
  const apply = read(APPLY), recv = read(RECV), example = read('tools/deploy/receiver.conf.example');
  // The default is the pinned, sudoers-gated Apache reload; the conf knob + sudoers rule are documented.
  assert.ok(/RELOAD_CMD="\$\{MP_RELOAD_CMD:-sudo -n \/usr\/bin\/systemctl reload apache2\}"/.test(apply),
    'remote_apply must default MP_RELOAD_CMD to the pinned sudo systemctl reload');
  assert.ok(example.includes('MP_RELOAD_CMD') && /sudoers/i.test(example),
    'receiver.conf.example must document MP_RELOAD_CMD and the required sudoers rule');
  // Order: the bounce runs before the HTTP acceptance probe (raw file order).
  const bounceAt = apply.indexOf('$RELOAD_CMD || fail_deploy');
  const acceptAt = apply.indexOf('MP_TEST_HTTP_CHECK:-');
  assert.ok(bounceAt > -1 && acceptAt > -1 && bounceAt < acceptAt,
    'the runtime bounce must execute BEFORE the acceptance probe');
  // A failed bounce fails the deploy (rolling the tree back); it is never swallowed.
  assert.ok(/\$RELOAD_CMD \|\| fail_deploy/.test(apply), 'a failed bounce must fail the deploy');
  // C21: the receiver clears any inherited value and exports only the conf-provided one.
  const code = recv.replace(/^\s*#.*$/gm, '');
  assert.ok(/MP_CONFIG_VARS=\([\s\S]*?MP_RELOAD_CMD[\s\S]*?\)/.test(code), 'MP_RELOAD_CMD must be in the cleared set');
  assert.ok(/for _v in[\s\S]*?MP_RELOAD_CMD/.test(code), 'MP_RELOAD_CMD must be exported to remote_apply');
});

test('deploy is serialized with the bounded SNMP pilot and refuses active control state', () => {
  const apply = read(APPLY);
  assert.match(apply, /snmp-health-pilot-window\.json/, 'deploy must check the fixed pilot window');
  assert.match(apply, /snmp-health-pilot-stop-requested/, 'deploy must check the fixed stop marker');
  assert.match(apply, /\.snmp-health-pilot-operation\.lock/, 'deploy must use the shared pilot-operation lock');
  assert.match(apply, /umask 077; mkdir "\$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK" 2>\/dev\/null/,
    'pilot lock directory must be private when it becomes visible');
  assert.match(apply, /chmod 0600 "\$MP_SNMP_HEALTH_PILOT_OPERATION_LOCK\/owner"/,
    'pilot lock owner token must remain private');

  const deploy = apply.slice(apply.indexOf('# C3 step 2:'));
  const acquire = deploy.indexOf('acquire_pilot_lock');
  const refuse = deploy.indexOf('refuse_active_pilot_under_lock');
  const snapshot = deploy.indexOf('snapshot_config_under_lock');
  assert.ok(acquire >= 0 && refuse > acquire && snapshot > refuse,
    'deploy must acquire the pilot lock and refuse control state before observing or changing production');
  assert.match(deploy, /release_pilot_lock[\s\S]*release_lock/,
    'deploy failure/finalization paths must release the pilot lock before the deploy lock');

  const audit = apply.slice(apply.indexOf('if [[ "$MODE" == "audit" ]]'), apply.indexOf('# =========================== ADOPT'));
  assert.doesNotMatch(audit, /acquire_pilot_lock|refuse_active_pilot_under_lock/,
    'read-only audit must not acquire or mutate pilot control state');
});

/* ── private-repo main-tip hotfix: REST lookup, no git fetch, persist-credentials false ────────── */

test('the main tip is resolved via the read-only REST API, never git fetch or persisted credentials', () => {
  const wf = read(WF), lib = read(LIB), gate = read(GATE), rev = read(REVALIDATE);
  // Checkout still refuses to persist credentials, and no token is embedded in a remote URL.
  assert.ok(/persist-credentials:\s*false/.test(wf), 'checkout must keep persist-credentials: false');
  assert.ok(!/x-access-token:|@github\.com/.test(wf), 'no token may be embedded in a git remote URL');
  // Neither gate script shells out to git fetch (comments stripped); both use the REST helper.
  for (const [name, s] of [[GATE, gate], [REVALIDATE, rev]]) {
    assert.ok(!/git fetch/.test(s.replace(/^\s*#.*$/gm, '')), `${name} must not execute git fetch`);
    assert.ok(/mp_get_remote_main_tip "\$GITHUB_REPOSITORY"/.test(s), `${name} must resolve the tip via the REST helper`);
  }
  // The helper queries the exact ref, validates the repo name, returns one 40-hex SHA, and fails closed.
  assert.ok(/mp_get_remote_main_tip\(\)/.test(lib), 'lib.sh must define mp_get_remote_main_tip');
  assert.ok(/git\/ref\/heads\/main/.test(lib) && /\.object\.sha/.test(lib), 'the helper must query the exact refs/heads/main ref');
  assert.ok(/\[A-Za-z0-9._-\]\+\/\[A-Za-z0-9._-\]\+/.test(lib), 'the helper must validate the owner/repo name');
  assert.ok(/\^\[0-9a-f\]\{40\}\$/.test(lib), 'the helper must return exactly one 40-hex SHA');
  assert.ok(/could not resolve refs\/heads\/main/.test(lib), 'the helper must fail closed on API/empty/malformed output');
  // The token is never echoed by the helper or the gate scripts.
  assert.ok(!/echo[^\n]*GH_TOKEN|printf[^\n]*GH_TOKEN/.test(lib + gate + rev), 'the GH token must never be printed');
  // The latest-green-push-CI requirement is still enforced.
  assert.ok(/mp_require_green_latest_push_ci/.test(gate), 'the gate must still require the latest green push CI');
});

/* ── environment-protection documentation is accurate (no unavailable required-reviewer claim) ──── */

test('docs and workflow no longer claim an unavailable required-reviewer rule', () => {
  const files = ['.github/workflows/deploy-production.yml', 'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md',
    'README.md', 'CLAUDE.md'];
  const forbid = [/required\s+reviewer/i, /required\s+manual\s+reviewer/i, /administrators?\s+(may\s+not|cannot)\s+bypass/i,
    /secrets?\s+become\s+available\s+\*{0,2}only\s+after\s+approval/i, /approved\s+by\s+a\s+required\s+reviewer/i];
  // A line is allowed if it clearly DESCRIBES the ABSENCE of the rule (negation, conditional, or a quoted
  // phrase being denied) rather than claiming it exists.
  const allow = /not (available|exposed|configured|expose|rely)|does not|do not|no (independent|required)|and no|if the plan later|later gain|would|never|unavailable|absent|not be relied|no reviewer|no ["“]/i;
  for (const f of files) {
    const text = read(f);
    for (const re of forbid) {
      const bad = text.split(/\r?\n/).filter((l) => re.test(l) && !allow.test(l));
      assert.deepEqual(bad, [], `${f} still claims an unavailable required-reviewer protection:\n  ${bad.join('\n  ')}`);
    }
  }
  // The Phase 1E doc must state the actual, available protection accurately.
  const doc = read('docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md');
  assert.ok(/does not expose required-reviewer|no independent GitHub reviewer gate|not exposed on the current/i.test(doc),
    'the doc must state that no required-reviewer gate is available on this plan');
  assert.ok(/deployment branch (limited|restricted) to `?main`?/i.test(doc), 'the doc must state the branch restriction that IS available');
});

/* ── ci.yml stays completely test-only ────────────────────────────────────────────────────────── */

test('the existing ci.yml remains test-only (no deploy, env, secret, ssh, or production)', () => {
  const ci = read(CI);
  const shellcheck = jobBlock(ci, 'shellcheck');
  assert.ok(shellcheck.length > 0, 'ci.yml must contain the separate test-only ShellCheck job');
  assert.ok(!/environment:/.test(ci), 'ci.yml must not reference an environment');
  assert.ok(!/\$\{\{\s*secrets\./.test(ci), 'ci.yml must not reference secrets');
  assert.ok(!/milepost-production/.test(ci), 'ci.yml must not reference the production environment');

  // Phase 1E.1 names every deployment script as a literal static-analysis input. Permit only the two names
  // this older guard previously rejected, only inside the ShellCheck job, and only as quoted array entries.
  const withoutShellcheck = ci.replace(shellcheck, '');
  for (const bad of [/(^|\s)ssh\s/m, /(^|\s)scp\s/m, /ssh_setup|run_remote|deploy-production/]) {
    assert.ok(!bad.test(withoutShellcheck), `ci.yml must contain no deployment reference outside ShellCheck inputs: ${bad}`);
  }
  for (const staticInput of ['tools/deploy/run_remote.sh', 'tools/deploy/ssh_setup.sh']) {
    const containingLines = shellcheck.split(/\r?\n/).filter((line) => line.includes(staticInput));
    assert.deepEqual(
      containingLines.map((line) => line.trim()),
      [`'${staticInput}'`],
      `${staticInput} may appear only once as an exact quoted ShellCheck array entry, never as a command`
    );
  }
  // The deploy workflow is a SEPARATE file (ci.yml must not embed it).
  assert.ok(!/workflow_dispatch/.test(ci) || /pull_request/.test(ci), 'ci.yml stays test-only triggers');
});
