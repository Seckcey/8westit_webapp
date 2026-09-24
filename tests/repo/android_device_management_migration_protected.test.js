'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const sql = read('portal/db/migrations/2026-09-23_android_device_management.sql');
const applier = read('tools/deploy/apply_android_device_management_migration.php');
const catalog = read('tools/deploy/migration_lib.sh');
const remote = read('tools/deploy/remote_migrate.sh');
const confirm = read('tools/deploy/confirm_migration.sh');
const workflow = read('.github/workflows/deploy-production.yml');
const fullSha = crypto.createHash('sha256').update(sql).digest('hex');
const execSha = crypto.createHash('sha256').update(sql.slice(sql.indexOf('SET NAMES utf8mb4;'))).digest('hex');
const size = Buffer.byteLength(sql);

function php(args) {
  return spawnSync('php', args, { cwd: REPO_ROOT, encoding: 'utf8' });
}

test('Android SQL bytes are independently pinned by catalog and applier', () => {
  assert.notEqual(sql.indexOf('SET NAMES utf8mb4;'), -1);
  for (const value of [fullSha, execSha, String(size)]) {
    assert.ok(catalog.includes(value), `catalog is missing ${value}`);
    assert.ok(applier.includes(value), `applier is missing ${value}`);
  }
  assert.match(catalog, /MPM_ID_ANDROID_DEVICE_MANAGEMENT="android_device_management"/);
  assert.match(catalog, /MPM_TABLE_ANDROID_DEVICE_MANAGEMENT="android_enterprise_mappings"/);
  assert.match(catalog, /migration\/\$baseandroid/);
  assert.match(catalog, /MPM_SIZE_BYTES_ANDROID_DEVICE_MANAGEMENT/);
  assert.match(read('.gitattributes'), /^portal\/db\/migrations\/2026-09-23_android_device_management\.sql text eol=lf$/m);
});

test('Android is selectable only through the protected release path', () => {
  assert.match(workflow, /^\s+- android_device_management$/m);
  assert.match(confirm, /APPLY MILEPOST ANDROID DEVICE MANAGEMENT MIGRATION/);
  assert.match(confirm, /SYNCED MILEPOST ANDROID DEVICE MANAGEMENT TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/);
  assert.match(confirm, /apply Android device management schema before the first Android portal release/);
  assert.match(remote, /MPM_ID_ANDROID_DEVICE_MANAGEMENT"\) APPLIER="\$HERE\/apply_android_device_management_migration\.php"/);
  assert.match(remote, /find_strong_migration_receipt "\$MIG_ID"/);
  assert.match(remote, /Android device management requires pristine S0/);
  assert.match(remote, /APPLY_ANDROID_RECOVERY_STATE/);
  assert.match(remote, /verified logical backup:/);
  assert.match(remote, /write_migration_receipt/);
  assert.doesNotMatch(workflow, /android.*(?:database|host|sql).*type:\s*string/i);
});

test('first Android release refuses none and requires both exact confirmations', (t) => {
  if (process.platform === 'win32') { t.skip('hermetic shell scenario runs on the Linux validation host'); return; }
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-android-confirm-'));
  t.after(() => fs.rmSync(tmp, { recursive: true, force: true }));
  fs.mkdirSync(path.join(tmp, 'tools', 'deploy'), { recursive: true });
  fs.copyFileSync(path.join(REPO_ROOT, 'tools/deploy/confirm_migration.sh'), path.join(tmp, 'tools/deploy/confirm_migration.sh'));
  const git = (...args) => spawnSync('git', args, { cwd: tmp, encoding: 'utf8' });
  assert.equal(git('init', '-q').status, 0);
  assert.equal(git('config', 'user.name', 'validation').status, 0);
  assert.equal(git('config', 'user.email', 'validation@example.invalid').status, 0);
  assert.equal(git('add', '.').status, 0);
  assert.equal(git('commit', '-q', '-m', 'baseline').status, 0);
  const baseline = git('rev-parse', 'HEAD').stdout.trim();
  const marker = path.join(tmp, 'portal', 'db', 'migrations', '2026-09-23_android_device_management.sql');
  fs.mkdirSync(path.dirname(marker), { recursive: true });
  fs.writeFileSync(marker, '-- target-only marker\n');
  const run = (selection, applyPhrase, toolingPhrase) => spawnSync('bash', ['tools/deploy/confirm_migration.sh'], {
    cwd: tmp, encoding: 'utf8', env: { ...process.env,
      MP_RELEASE_MODE: 'deploy', MP_MIGRATION_MODE: 'apply', MP_MIGRATION_SELECTION: selection,
      MP_MIGRATION_EXPECTED_CURRENT_SHA: baseline, MP_MIGRATION_TARGET_SHA: baseline,
      MP_MIGRATION_CONFIRMATION: applyPhrase, MP_MIGRATION_SERVER_TOOLING_CONFIRMATION: toolingPhrase,
    },
  });
  const none = run('none', '', '');
  assert.notEqual(none.status, 0);
  assert.match(none.stdout + none.stderr, /apply Android device management schema before the first Android portal release/);
  const wrongTooling = run('android_device_management', 'APPLY MILEPOST ANDROID DEVICE MANAGEMENT MIGRATION', 'wrong');
  assert.notEqual(wrongTooling.status, 0);
  assert.match(wrongTooling.stdout + wrongTooling.stderr, /sync and hash-check the Android device management server migration tools/);
  const exact = run('android_device_management', 'APPLY MILEPOST ANDROID DEVICE MANAGEMENT MIGRATION',
    `SYNCED MILEPOST ANDROID DEVICE MANAGEMENT TOOLS FOR ${baseline}`);
  assert.equal(exact.status, 0, exact.stdout + exact.stderr);
});

test('protected runner contract has no free-form confirmation or arbitrary SQL command', () => {
  for (const command of ['validate-manifest', 'introspect', 'backup-defaults', 'apply']) {
    assert.ok(applier.includes(command), `missing ${command} runner command`);
  }
  for (const field of ['recovery_state', 'schema_ok', 'drift', 'prerequisites_ok',
    'mappings_row_count', 'devices_row_count', 'row_count_is_android_object_count']) {
    assert.ok(applier.includes(field), `missing ${field} state field`);
    assert.ok(remote.includes(field), `protected shell does not consume ${field}`);
  }
  assert.doesNotMatch(applier, /--confirm/);
  assert.doesNotMatch(applier, /\beval\s*\(/);
  assert.match(applier, /count\(\$q\)!==5/);
  assert.match(applier, /ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id/);
  assert.match(applier, /migration payload checksum, size, or statement shape mismatch/);
});

test('manifest validation rejects missing metadata and corrupt hashes without a database', (t) => {
  const probe = php(['-v']);
  if (probe.error && probe.error.code === 'ENOENT') { t.skip('PHP is unavailable'); return; }
  assert.equal(probe.status, 0, probe.stderr);
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-android-migration-'));
  t.after(() => fs.rmSync(tmp, { recursive: true, force: true }));
  const base = {
    kind: 'milepost-migration-package', schemaVersion: '1.0.0',
    migrationId: 'android_device_management', targetSha: 'a'.repeat(40),
    repoPath: 'portal/db/migrations/2026-09-23_android_device_management.sql',
    fileName: '2026-09-23_android_device_management.sql',
    fullSha256: fullSha, execSha256: execSha, mode: '100644', sizeBytes: size,
  };
  const run = (name, value) => {
    const file = path.join(tmp, name);
    fs.writeFileSync(file, JSON.stringify(value));
    return php(['tools/deploy/apply_android_device_management_migration.php', 'validate-manifest', '--manifest', file]);
  };
  const valid = run('valid.json', base);
  assert.equal(valid.status, 0, valid.stderr);
  assert.equal(valid.stdout.trim(), base.targetSha);
  const corrupt = run('corrupt.json', { ...base, fullSha256: '0'.repeat(64) });
  assert.notEqual(corrupt.status, 0);
  assert.match(corrupt.stderr, /manifest values mismatch/);
  const missing = { ...base };
  delete missing.execSha256;
  const absent = run('missing.json', missing);
  assert.notEqual(absent.status, 0);
  assert.match(absent.stderr, /manifest values mismatch/);
});

test('SQL is additive, empty, and owns clients through the observed production index addition', () => {
  assert.equal((sql.match(/CREATE TABLE IF NOT EXISTS/g) || []).length, 2);
  assert.equal((sql.match(/ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id/g) || []).length, 1);
  assert.match(sql, /FOREIGN KEY \(tenant_id, client_id\)\s+REFERENCES clients\s*\(tenant_id, id\)/);
  assert.doesNotMatch(sql, /\b(?:INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|DROP\s+TABLE|TRUNCATE\s+TABLE|RENAME\s+TABLE|LOAD\s+DATA)\b/i);
  assert.doesNotMatch(sql, /\b(?:CREATE TRIGGER|CREATE EVENT|GRANT)\b/i);
});
