'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');
const read = p => fs.readFileSync(path.join(REPO_ROOT, p), 'utf8').replace(/\r\n/g, '\n');
test('Central protected migration has matching SQL, shell and PHP pins', () => {
  const sql = read('portal/db/migrations/2026-09-22_central_device_accounts.sql');
  const hash = s => crypto.createHash('sha256').update(s).digest('hex');
  const contract = read('tools/deploy/central_devices_migration_contract.php');
  const catalog = read('tools/deploy/migration_lib.sh');
  for (const value of [hash(sql), hash(sql.slice(sql.indexOf('SET NAMES utf8mb4;')))]) {
    assert.ok(contract.includes(value)); assert.ok(catalog.includes(value));
  }
  assert.ok(contract.includes(`MIGRATION_SIZE_BYTES = ${Buffer.byteLength(sql)}`));
  assert.match(sql, /enabled TINYINT\(1\) NOT NULL DEFAULT 0/);
});
test('Central release requires its exact migration and tool-sync attestation', () => {
  const gate = read('tools/deploy/confirm_migration.sh');
  assert.match(gate, /selection" == "central_devices"/);
  assert.match(gate, /APPLY MILEPOST CENTRAL DEVICES MIGRATION/);
  assert.match(gate, /SYNCED MILEPOST CENTRAL DEVICES TOOLS FOR/);
  assert.match(read('.github/workflows/deploy-production.yml'), /- central_devices/);
  assert.match(read('tools/deploy/remote_migrate.sh'), /MPM_ID_CENTRAL_DEVICES.*apply_central_devices_migration\.php/);
});
test('Central protected migration refuses tampered payloads and manifests', () => {
  const output = execFileSync('php', ['tools/deploy/tests/central_devices_migration_test.php'], {cwd: REPO_ROOT, encoding: 'utf8'});
  assert.match(output, /PASS enabled-default tampering refused/);
  assert.match(output, /PASS extra manifest authority refused/);
});
