'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const {spawnSync, execFileSync} = require('node:child_process');
const {REPO_ROOT} = require('./_helpers');
const shell = process.platform === 'win32' ? 'C:\\Program Files\\Git\\bin\\bash.exe' : 'bash';
const read = rel => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const marker = 'portal/db/migrations/endpoint_terminal_v2.sql';
const sha = data => crypto.createHash('sha256').update(data).digest('hex');
function fixture(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-terminal-gate-'));
  t.after(() => fs.rmSync(dir, {recursive: true, force: true}));
  return dir;
}
test('terminal migration selects only the exact pinned payload and prefix catalog', () => {
  const sql = read(marker), catalog = read('tools/deploy/endpoint_terminal_migration_catalog.json');
  assert.equal(Buffer.byteLength(sql), 1363);
  assert.equal(sha(sql), '1f6cb07e00ab44cf4e7e8f1e33a1a2c4b3e93c5df4533d3428ad0fe3d55819ab');
  assert.equal(sha(sql.slice(sql.indexOf('SET NAMES utf8mb4;'))), 'ad44082af75c27bb7f3429e12d15a0dee548a38c44f2db913884da47c12a278e');
  assert.equal(sha(catalog), 'bcf485c342568d8fc62e106739e82b5059c7afcca91f4a2f63db009217d0e725');
  assert.match(read('.github/workflows/deploy-production.yml'), /^\s+- endpoint_terminal_v2$/m);
  const result = spawnSync(shell, ['-c', 'set -e; source "$1"; source "$2"; mpm_is_known_id endpoint_terminal_v2; mpm_migration_entry_ok migration/endpoint_terminal_v2.sql; mpm_id_for_basename endpoint_terminal_v2.sql; ! mpm_migration_entry_ok migration/arbitrary.sql; ! mpm_migration_entry_ok migration/../config.php', 'test', path.join(REPO_ROOT, 'tools/deploy/lib.sh'), path.join(REPO_ROOT, 'tools/deploy/migration_lib.sh')], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout.trim(), 'endpoint_terminal_v2');
});
test('terminal manifest rejects changed pins, target, mode and extra or duplicate fields without DB access', t => {
  const file = path.join(fixture(t), 'manifest.json');
  const manifest = {kind: 'milepost-migration-package', schemaVersion: '1.0.0', migrationId: 'endpoint_terminal_v2', targetSha: 'a'.repeat(40), repoPath: marker,
    fileName: 'endpoint_terminal_v2.sql', fullSha256: '1f6cb07e00ab44cf4e7e8f1e33a1a2c4b3e93c5df4533d3428ad0fe3d55819ab',
    execSha256: 'ad44082af75c27bb7f3429e12d15a0dee548a38c44f2db913884da47c12a278e', mode: '100644', sizeBytes: 1363};
  const run = value => {
    fs.writeFileSync(file, typeof value === 'string' ? value : JSON.stringify(value));
    return spawnSync('php', ['tools/deploy/apply_endpoint_terminal_migration.php', 'validate-manifest', '--manifest', file], {cwd: REPO_ROOT, encoding: 'utf8'});
  };
  const valid = run(manifest); assert.equal(valid.status, 0, valid.stderr);
  for (const change of [{migrationId: 'endpoint_shell'}, {targetSha: 'main'}, {fullSha256: '0'.repeat(64)}, {execSha256: '0'.repeat(64)}, {mode: '100755'}, {sizeBytes: 1364}, {command: 'arbitrary'}]) assert.notEqual(run({...manifest, ...change}).status, 0);
  assert.notEqual(run(JSON.stringify(manifest).replace('{', '{"mode":"100644",')).status, 0);
});
test('first v2 source release requires its exact target, migration and tooling attestation', t => {
  const dir = fixture(t), tools = path.join(dir, 'tools/deploy'); fs.mkdirSync(tools, {recursive: true});
  fs.writeFileSync(path.join(tools, 'confirm_migration.sh'), read('tools/deploy/confirm_migration.sh'));
  const git = args => execFileSync('git', ['-c', 'user.name=Gate Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...args], {cwd: dir, encoding: 'utf8'}).trim();
  git(['init', '-q']); git(['add', '.']); git(['commit', '-qm', 'predecessor']); const base = git(['rev-parse', 'HEAD']);
  fs.mkdirSync(path.dirname(path.join(dir, marker)), {recursive: true});
  for (const file of [marker, 'portal/db/migrations/endpoint_shell_v1.sql', 'portal/db/migrations/desktop_interactive_sessions_v1.sql', 'portal/db/migrations/2026-10-04_westy_tenant_policies.sql']) fs.writeFileSync(path.join(dir, file), read(file));
  const run = (target, extra = {}) => spawnSync(shell, [path.join(tools, 'confirm_migration.sh')], {cwd: dir, encoding: 'utf8', env: {...process.env,
    MP_RELEASE_MODE: 'deploy', MP_MIGRATION_MODE: 'apply', MP_MIGRATION_SELECTION: 'endpoint_terminal_v2', MP_MIGRATION_TARGET_SHA: target,
    MP_MIGRATION_EXPECTED_CURRENT_SHA: base, MP_MIGRATION_CONFIRMATION: 'APPLY MILEPOST ENDPOINT TERMINAL V2 MIGRATION',
    MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `SYNCED MILEPOST ENDPOINT TERMINAL V2 TOOLS FOR ${target}`, ...extra}});
  assert.notEqual(run(base).status, 0, 'untracked marker is not selected-target proof');
  git(['add', '.']); git(['commit', '-qm', 'terminal target']); const target = git(['rev-parse', 'HEAD']);
  const accepted = run(target); assert.equal(accepted.status, 0, accepted.stdout + accepted.stderr);
  for (const extra of [{MP_MIGRATION_SELECTION: 'none'}, {MP_MIGRATION_SELECTION: 'endpoint_shell'}, {MP_MIGRATION_CONFIRMATION: 'DEPLOY MILEPOST PRODUCTION'},
    {MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: ''}, {MP_MIGRATION_EXPECTED_CURRENT_SHA: 'main'}, {MP_RELEASE_MODE: 'adopt', MP_MIGRATION_MODE: 'audit'}]) assert.notEqual(run(target, extra).status, 0);
});
