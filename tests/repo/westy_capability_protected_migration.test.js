'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { spawnSync, execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');
const shell = process.platform === 'win32' ? 'C:\\Program Files\\Git\\bin\\bash.exe' : 'bash';
const read = rel => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const marker = 'portal/db/migrations/2026-10-04_westy_tenant_policies.sql';
const sha = data => crypto.createHash('sha256').update(data).digest('hex');
function fixture(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-capability-gate-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  return dir;
}

test('capability immutable SQL has independent full/executable pins and a fixed archive selection', () => {
  const sql = read(marker), lib = read('tools/deploy/migration_lib.sh');
  assert.equal(Buffer.byteLength(sql), 2365);
  assert.equal(sha(sql), 'bf9855a7c76344c68e49be35086d4ff6ec91227bedeaa5956791a347bc560a71');
  assert.equal(sha(sql.slice(sql.indexOf('SET NAMES utf8mb4;'))), '38b699989fce9dc91a1b107d41dffcb2828765d05a28e3775e3f11cdde8a30d1');
  assert.match(read('.github/workflows/deploy-production.yml'), /^\s+- westy_capability_policy$/m);
  const result = spawnSync(shell, ['-c', 'set -e; source "$1"; source "$2"; mpm_is_known_id westy_capability_policy; mpm_migration_entry_ok migration/2026-10-04_westy_tenant_policies.sql; mpm_id_for_basename 2026-10-04_westy_tenant_policies.sql; ! mpm_migration_entry_ok migration/arbitrary.sql; ! mpm_migration_entry_ok migration/../config.php', 'test', path.join(REPO_ROOT, 'tools/deploy/lib.sh'), path.join(REPO_ROOT, 'tools/deploy/migration_lib.sh')], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout.trim(), 'westy_capability_policy');
  assert.ok(lib.includes('mpm_exec_section "$file" "$id"'));
});

test('capability applier validates the closed package manifest without a database or config', t => {
  const dir = fixture(t), file = path.join(dir, 'manifest.json');
  const manifest = { kind: 'milepost-migration-package', schemaVersion: '1.0.0', migrationId: 'westy_capability_policy', targetSha: 'a'.repeat(40), repoPath: marker, fileName: path.posix.basename(marker), fullSha256: 'bf9855a7c76344c68e49be35086d4ff6ec91227bedeaa5956791a347bc560a71', execSha256: '38b699989fce9dc91a1b107d41dffcb2828765d05a28e3775e3f11cdde8a30d1', mode: '100644', sizeBytes: 2365 };
  const run = value => {
    fs.writeFileSync(file, JSON.stringify(value));
    return spawnSync('php', ['tools/deploy/apply_westy_capability_policy_migration.php', 'validate-manifest', '--manifest', file], { cwd: REPO_ROOT, encoding: 'utf8' });
  };
  assert.equal(run(manifest).status, 0);
  for (const change of [{ migrationId: 'customer_device_operations' }, { targetSha: 'main' }, { fullSha256: '0'.repeat(64) }, { execSha256: '0'.repeat(64) }, { sizeBytes: 2366 }, { mode: '100755' }, { arbitrary: 'command' }]) {
    assert.notEqual(run({ ...manifest, ...change }).status, 0);
  }
  fs.writeFileSync(file, JSON.stringify(manifest).replace('{', '{"targetSha":"' + 'b'.repeat(40) + '",'));
  assert.notEqual(spawnSync('php', ['tools/deploy/apply_westy_capability_policy_migration.php', 'validate-manifest', '--manifest', file], { cwd: REPO_ROOT }).status, 0);
});

test('first capability release needs its selected migration, exact phrase and target-bound tooling attestation', t => {
  const dir = fixture(t), tools = path.join(dir, 'tools/deploy');
  fs.mkdirSync(tools, { recursive: true });
  fs.writeFileSync(path.join(tools, 'confirm_migration.sh'), read('tools/deploy/confirm_migration.sh'));
  const git = args => execFileSync('git', ['-c', 'user.name=Gate Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...args], { cwd: dir, encoding: 'utf8' }).trim();
  git(['init', '-q']); git(['add', '.']); git(['commit', '-qm', 'predecessor']);
  const base = git(['rev-parse', 'HEAD']);
  fs.mkdirSync(path.dirname(path.join(dir, marker)), { recursive: true });
  fs.writeFileSync(path.join(dir, marker), read(marker));
  git(['add', '.']); git(['commit', '-qm', 'capability']);
  const target = git(['rev-parse', 'HEAD']);
  const env = { ...process.env, MP_RELEASE_MODE: 'deploy', MP_MIGRATION_MODE: 'apply', MP_MIGRATION_SELECTION: 'westy_capability_policy', MP_MIGRATION_TARGET_SHA: target, MP_MIGRATION_EXPECTED_CURRENT_SHA: base, MP_MIGRATION_CONFIRMATION: 'APPLY MILEPOST WESTY CAPABILITY POLICY MIGRATION', MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `SYNCED MILEPOST WESTY CAPABILITY POLICY TOOLS FOR ${target}` };
  const run = changes => spawnSync(shell, [path.join(tools, 'confirm_migration.sh')], { cwd: dir, env: { ...env, ...changes }, encoding: 'utf8' });
  const accepted = run({}); assert.equal(accepted.status, 0, accepted.stderr + accepted.stdout);
  for (const changes of [{ MP_MIGRATION_SELECTION: 'none' }, { MP_MIGRATION_CONFIRMATION: 'DEPLOY MILEPOST PRODUCTION' }, { MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: '' }, { MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `SYNCED MILEPOST WESTY CAPABILITY POLICY TOOLS FOR ${base}` }]) {
    assert.notEqual(run(changes).status, 0);
  }
});
