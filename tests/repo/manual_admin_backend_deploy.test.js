const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync, spawnSync } = require('node:child_process');
const root = path.resolve(__dirname, '../..');
const verifier = 'tools/deploy/verify_manual_admin_backend.sh';
const bash = process.platform === 'win32' ? 'C:/Program Files/Git/bin/bash.exe' : 'bash';
const read = p => fs.readFileSync(path.join(root, p), 'utf8').replace(/\r\n/g, '\n');
const base = 'd749cd03674e7a13982296f28c5155f323fd67e4';
const candidate = 'f7522b44a2d4380238400b6f8cff63af64a6c168';

test('fixed backend pair cannot select caller-supplied sources or counts', () => {
  const forward = execFileSync(bash, [verifier, 'refs', 'forward'], { cwd: root, encoding: 'utf8' }).trim().split(/\s+/);
  const rollback = execFileSync(bash, [verifier, 'refs', 'rollback'], { cwd: root, encoding: 'utf8' }).trim().split(/\s+/);
  assert.deepEqual(forward.slice(0, 5), [base, candidate, '5', '0', '449']);
  assert.deepEqual(rollback.slice(0, 5), [candidate, base, '4', '1', '450']);
  for (const value of [...forward.slice(5), ...rollback.slice(5)]) assert.match(value, /^[a-f0-9]{64}$/);
  for (const args of [['refs', 'arbitrary'], ['refs', 'forward', base], ['verify', 'forward'], ['source']]) {
    assert.notEqual(spawnSync(bash, [verifier, ...args], { cwd: root }).status, 0);
  }
});

test('backend controller retains manual main, latest CI, environment and serialized receiver gates', () => {
  const w = read('.github/workflows/deploy-manual-admin-backend.yml');
  assert.match(w, /workflow_dispatch:/);
  assert.match(w, /GITHUB_REF.*refs\/heads\/main/);
  assert.match(w, /GITHUB_EVENT_NAME.*workflow_dispatch/);
  assert.match(w, /group: milepost-production-deployment\n  cancel-in-progress: false/);
  assert.match(w, /environment: milepost-production/);
  assert.match(w, /default: audit/);
  assert.equal(w.split(`ref: ${candidate}`).length - 1, 2);
  assert.equal(w.split('bash tools/deploy/validate_gate.sh').length - 1, 2);
  assert.equal(w.split('verify_manual_admin_backend.sh source').length - 1, 2);
  for (const script of ['build_release.sh', 'confirm_deploy.sh', 'ssh_setup.sh', 'run_remote.sh']) assert.ok(w.includes(script));
  assert.doesNotMatch(w, /inputs\.(?:source|target|candidate|artifact)|agent\/signing|signingAuthorized/);
  assert.match(w, /actions: read/);
  assert.match(w, /contents: read/);
});

test('source and archive verifier bind the entire five-file correction and exact payload inventory', () => {
  const s = read(verifier);
  assert.ok(s.includes(`${candidate} ${base}`));
  for (const file of ['endpoint_execution_preferences.php', 'jobs.php', 'manual_admin_commands.php', 'repair_execution.php']) {
    assert.ok(s.includes(`portal/lib/${file}`));
  }
  assert.ok(s.includes('portal/public/agent.php'));
  assert.match(s, /git -C "\$candidate" diff --name-only/);
  assert.match(s, /untracked-files=all/);
  assert.match(s, /fixed \$name manifest differs from review/);
  assert.match(s, /mp_verify_changed_manifest/);
  assert.match(s, /mp_verify_baseline_manifest/);
  assert.match(s, /mp_verify_deletions_manifest/);
  assert.match(s, /archive payload set differs from review/);
  assert.doesNotMatch(s, /private-acceptance|signingAuthorized|deploy_private|sudo/);
});

test('manual route uses the authenticated admin and shows typed refusals without inserting directly', () => {
  const page = read('portal/public/agent.php');
  const route = page.slice(page.indexOf("if ($action === 'queue_job')"), page.indexOf("} elseif ($action === 'bitdefender_deploy')"));
  assert.match(route, /if \(!\$isAdmin\)/);
  assert.match(route, /'subject_id'=>\(int\)\$user\['id'\]/);
  assert.match(route, /mp_job_dispatch_rt\(db\(\), \$id, \(int\)\$user\['id'\], \$type, \$payload, \$commandOptions\)/);
  assert.match(route, /catch \(MpManualCommandRefused \$error\)/);
  assert.doesNotMatch(route, /INSERT INTO jobs|execution_guard|\$_POST\['(?:subject_id|execution)'\]/);
});
