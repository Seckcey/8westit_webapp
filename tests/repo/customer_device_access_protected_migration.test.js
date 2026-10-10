'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

test('protected employee payload refuses tampering independently of a database', t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-employee-payload-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const source = 'portal/db/migrations/2026-10-09_customer_device_access.sql';
  const catalog = 'tools/deploy/customer_device_access_migration_catalog.json';
  for (const file of [source, catalog, ...[
    'customer_device_access_migration_contract.php', 'customer_subject_access_migration_contract.php',
    'customer_security_orders_migration_contract.php', 'westy_diagnostics_migration_contract.php',
  ].map(name => `tools/deploy/${name}`)]) {
    fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
    fs.copyFileSync(path.join(REPO_ROOT, file), path.join(root, file));
  }
  const run = () => spawnSync('php', ['-r', "require 'tools/deploy/customer_device_access_migration_contract.php'; echo count(cda_payload()[0]);"], { cwd: root, encoding: 'utf8' });
  const initial = run(); assert.equal(initial.status, 0, initial.stderr); assert.equal(initial.stdout, '2');
  const original = fs.readFileSync(path.join(root, source));
  fs.appendFileSync(path.join(root, source), '\nGRANT SELECT ON *.* TO nobody;\n');
  assert.notEqual(run().status, 0);
  fs.writeFileSync(path.join(root, source), original);
  fs.appendFileSync(path.join(root, catalog), '\n');
  assert.notEqual(run().status, 0);
});

test('operator rejects unsupported and duplicate options before opening a database', () => {
  for (const args of [['--mode=grant'], ['--mode=verify', '--mode=apply'], ['--sql=arbitrary.sql']]) {
    const result = spawnSync('php', ['tools/deploy/apply_customer_device_access_migration.php', ...args], { cwd: REPO_ROOT, encoding: 'utf8' });
    assert.notEqual(result.status, 0); assert.equal(JSON.parse(result.stderr).ok, false);
  }
});
