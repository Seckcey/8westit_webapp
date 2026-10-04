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
const marker = 'portal/db/migrations/2026-10-04_customer_workspace_recipes.sql';
const sha = data => crypto.createHash('sha256').update(data).digest('hex');
function fixture(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-workspace-gate-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  return dir;
}

test('workspace immutable SQL has independent full/executable pins and a fixed archive selection', () => {
  const sql = read(marker), lib = read('tools/deploy/migration_lib.sh');
  assert.equal(Buffer.byteLength(sql), 1297);
  assert.equal(sha(sql), '02911b1601305aaeb1459f8bf67031e5551695ce2b12aac2e25b6d4653062a02');
  assert.equal(sha(sql.slice(sql.indexOf('ALTER TABLE customer_device_operations\n'))), '92165cb04ebb071d2f0319505ee2bf4c74ad31962a82ab7fa5aa555ff03670b9');
  assert.match(read('.github/workflows/deploy-production.yml'), /^\s+- customer_workspace_recipes$/m);
  const result = spawnSync(shell, ['-c', 'set -e; source "$1"; source "$2"; mpm_is_known_id customer_workspace_recipes; mpm_migration_entry_ok migration/2026-10-04_customer_workspace_recipes.sql; mpm_id_for_basename 2026-10-04_customer_workspace_recipes.sql; ! mpm_migration_entry_ok migration/arbitrary.sql; ! mpm_migration_entry_ok migration/../config.php', 'test', path.join(REPO_ROOT, 'tools/deploy/lib.sh'), path.join(REPO_ROOT, 'tools/deploy/migration_lib.sh')], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout.trim(), 'customer_workspace_recipes');
  assert.ok(lib.includes('mpm_exec_section "$file" "$id"'));
});

test('workspace applier validates the closed package manifest without a database or config', t => {
  const dir = fixture(t), file = path.join(dir, 'manifest.json');
  const manifest = { kind: 'milepost-migration-package', schemaVersion: '1.0.0', migrationId: 'customer_workspace_recipes', targetSha: 'a'.repeat(40), repoPath: marker, fileName: path.posix.basename(marker), fullSha256: '02911b1601305aaeb1459f8bf67031e5551695ce2b12aac2e25b6d4653062a02', execSha256: '92165cb04ebb071d2f0319505ee2bf4c74ad31962a82ab7fa5aa555ff03670b9', mode: '100644', sizeBytes: 1297 };
  const run = value => {
    fs.writeFileSync(file, JSON.stringify(value));
    return spawnSync('php', ['tools/deploy/apply_customer_workspace_migration.php', 'validate-manifest', '--manifest', file], { cwd: REPO_ROOT, encoding: 'utf8' });
  };
  assert.equal(run(manifest).status, 0);
  for (const change of [{ migrationId: 'customer_device_operations' }, { targetSha: 'main' }, { fullSha256: '0'.repeat(64) }, { execSha256: '0'.repeat(64) }, { sizeBytes: 1298 }, { mode: '100755' }, { arbitrary: 'command' }]) {
    assert.notEqual(run({ ...manifest, ...change }).status, 0);
  }
});

test('first workspace release needs its selected migration, exact phrase and target-bound tooling attestation', t => {
  const dir = fixture(t), tools = path.join(dir, 'tools/deploy');
  fs.mkdirSync(tools, { recursive: true });
  fs.writeFileSync(path.join(tools, 'confirm_migration.sh'), read('tools/deploy/confirm_migration.sh'));
  const git = args => execFileSync('git', ['-c', 'user.name=Gate Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...args], { cwd: dir, encoding: 'utf8' }).trim();
  git(['init', '-q']); git(['add', '.']); git(['commit', '-qm', 'predecessor']);
  const base = git(['rev-parse', 'HEAD']);
  fs.mkdirSync(path.dirname(path.join(dir, marker)), { recursive: true });
  fs.writeFileSync(path.join(dir, marker), read(marker));
  git(['add', '.']); git(['commit', '-qm', 'workspace']);
  const target = git(['rev-parse', 'HEAD']);
  const env = { ...process.env, MP_RELEASE_MODE: 'deploy', MP_MIGRATION_MODE: 'apply', MP_MIGRATION_SELECTION: 'customer_workspace_recipes', MP_MIGRATION_TARGET_SHA: target, MP_MIGRATION_EXPECTED_CURRENT_SHA: base, MP_MIGRATION_CONFIRMATION: 'APPLY MILEPOST CUSTOMER WORKSPACE RECIPES MIGRATION', MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `SYNCED MILEPOST CUSTOMER WORKSPACE RECIPES TOOLS FOR ${target}` };
  const run = changes => spawnSync(shell, [path.join(tools, 'confirm_migration.sh')], { cwd: dir, env: { ...env, ...changes }, encoding: 'utf8' });
  const accepted = run({}); assert.equal(accepted.status, 0, accepted.stderr + accepted.stdout);
  for (const changes of [{ MP_MIGRATION_SELECTION: 'none' }, { MP_MIGRATION_CONFIRMATION: 'DEPLOY MILEPOST PRODUCTION' }, { MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: '' }, { MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `SYNCED MILEPOST CUSTOMER WORKSPACE RECIPES TOOLS FOR ${base}` }]) {
    assert.notEqual(run(changes).status, 0);
  }
});
