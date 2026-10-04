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
const marker = 'portal/db/migrations/desktop_interactive_sessions_v1.sql';
const sha = value => crypto.createHash('sha256').update(value).digest('hex');

test('desktop migration has exact payload/catalog pins and a closed archive selection', () => {
  const sql = read(marker), catalog = read('tools/deploy/desktop_sessions_migration_catalog.json');
  assert.equal(Buffer.byteLength(sql), 5046);
  assert.equal(sha(sql), '1f166ffe599aa5d10c1f5d28b34f1b001e8c6eb5c8494e016b535cfcf6bd0579');
  assert.equal(sha(sql.slice(sql.indexOf('SET NAMES utf8mb4;'))), '9c78ad5f8123e5f84a7eda3b46e5a5fb3df0618e7e4a99cbe6212d16ed8aac27');
  assert.equal(sha(catalog), 'cb9e1e06f5d2e1177dcfc4ea2ec20edf7b36d9d6d5499aad58fbc3072339636b');
  const result = spawnSync(shell, ['-c', 'set -e; source "$1"; source "$2"; mpm_is_known_id desktop_sessions; mpm_migration_entry_ok migration/desktop_interactive_sessions_v1.sql; mpm_id_for_basename desktop_interactive_sessions_v1.sql; ! mpm_migration_entry_ok migration/arbitrary.sql', 'test', path.join(REPO_ROOT, 'tools/deploy/lib.sh'), path.join(REPO_ROOT, 'tools/deploy/migration_lib.sh')], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout.trim(), 'desktop_sessions');
});

test('combined first-source release uses only desktop tail; standalone policy and DB prestaging remain closed', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-desktop-gate-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const tools = path.join(dir, 'tools/deploy'); fs.mkdirSync(tools, { recursive: true });
  fs.writeFileSync(path.join(tools, 'confirm_migration.sh'), read('tools/deploy/confirm_migration.sh'));
  const git = args => execFileSync('git', ['-c', 'user.name=Gate Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...args], { cwd: dir, encoding: 'utf8' }).trim();
  git(['init', '-q']); git(['add', '.']); git(['commit', '-qm', 'accepted predecessor']); const base = git(['rev-parse', 'HEAD']);
  fs.mkdirSync(path.join(dir, 'portal/db/migrations'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'portal/db/migrations/2026-10-04_westy_tenant_policies.sql'), '-- synthetic standalone policy marker\n');
  git(['add', '.']); git(['commit', '-qm', 'standalone policy']); let target = git(['rev-parse', 'HEAD']);
  const run = (selection, changes = {}) => {
    const phrase = selection === 'desktop_sessions' ? 'DESKTOP SESSIONS' : 'WESTY CAPABILITY POLICY';
    return spawnSync(shell, [path.join(tools, 'confirm_migration.sh')], { cwd: dir, encoding: 'utf8', env: { ...process.env,
      MP_RELEASE_MODE: 'deploy', MP_MIGRATION_MODE: 'apply', MP_MIGRATION_SELECTION: selection,
      MP_MIGRATION_TARGET_SHA: target, MP_MIGRATION_EXPECTED_CURRENT_SHA: base,
      MP_MIGRATION_CONFIRMATION: `APPLY MILEPOST ${phrase} MIGRATION`,
      MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: `SYNCED MILEPOST ${phrase} TOOLS FOR ${target}`, ...changes } });
  };
  assert.equal(run('westy_capability_policy').status, 0);
  assert.notEqual(run('desktop_sessions').status, 0, 'standalone policy cannot pretend to have a desktop tail');
  fs.writeFileSync(path.join(dir, marker), read(marker));
  assert.notEqual(run('desktop_sessions').status, 0, 'untracked local marker cannot stand in for the selected target');
  git(['add', '.']); git(['commit', '-qm', 'combined desktop target']); target = git(['rev-parse', 'HEAD']);
  let result = run('desktop_sessions'); assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.notEqual(run('westy_capability_policy').status, 0, 'policy alone cannot complete combined source release');
  assert.equal(run('westy_capability_policy', { MP_RELEASE_MODE: 'migrate' }).status, 0, 'policy DB-only prestaging leaves source acceptance unchanged');
  result = run('desktop_sessions'); assert.equal(result.status, 0, 'same old accepted SHA still supports the guarded final tail');
  for (const changes of [{ MP_MIGRATION_SELECTION: 'none' }, { MP_MIGRATION_CONFIRMATION: 'DEPLOY MILEPOST PRODUCTION' },
    { MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: '' }, { MP_MIGRATION_EXPECTED_CURRENT_SHA: 'main' },
    { MP_RELEASE_MODE: 'adopt', MP_MIGRATION_MODE: 'audit' }]) assert.notEqual(run('desktop_sessions', changes).status, 0);
});
