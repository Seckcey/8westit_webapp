'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

test('agent update migration packages exact Git bytes and refuses missing schema proof or confirmation', { skip: process.platform === 'win32' }, () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-update-migration-'));
  const repo = path.join(root, 'source');
  const tools = path.join(repo, 'tools/deploy');
  const sql = 'portal/db/migrations/2026-10-07_agent_update_policy.sql';
  fs.mkdirSync(tools, { recursive: true });
  const run = (exe, args, env = {}) => spawnSync(exe, args, { cwd: repo, encoding: 'utf8', env: { ...process.env, ...env } });
  const ok = (r) => { assert.equal(r.status, 0, r.stdout + r.stderr); return r.stdout.trim(); };
  const git = (...args) => ok(run('git', args));
  try {
    for (const file of ['lib.sh', 'migration_lib.sh', 'build_migration.sh', 'confirm_migration.sh']) {
      fs.copyFileSync(path.join(REPO_ROOT, 'tools/deploy', file), path.join(tools, file));
    }
    git('init', '-q'); git('config', 'user.email', 'fixture@example.test'); git('config', 'user.name', 'Fixture');
    git('add', '.'); git('commit', '-qm', 'Before policy schema');
    const before = git('rev-parse', 'HEAD');
    fs.mkdirSync(path.dirname(path.join(repo, sql)), { recursive: true });
    fs.copyFileSync(path.join(REPO_ROOT, sql), path.join(repo, sql));
    git('add', '.'); git('commit', '-qm', 'Policy schema');
    const target = git('rev-parse', 'HEAD');
    const output = path.join(root, 'package');
    ok(run('bash', [path.join(tools, 'build_migration.sh'), target, 'agent_update_policy', output]));
    const manifest = path.join(output, 'pkg/manifests/migration-metadata.json');
    const payload = path.join(output, 'pkg/migration', path.basename(sql));
    assert.deepEqual(fs.readFileSync(payload), fs.readFileSync(path.join(REPO_ROOT, sql)));
    const applier = path.join(REPO_ROOT, 'tools/deploy/apply_agent_update_policy_migration.php');
    assert.equal(ok(run('php', [applier, 'validate-manifest', '--manifest', manifest])), target);
    const app = path.join(root, 'apps/milepost/portal');
    const backups = path.join(root, 'backups');
    fs.mkdirSync(path.join(app, 'config'), { recursive: true });
    fs.mkdirSync(path.join(app, 'public')); fs.mkdirSync(backups);
    // A database connection would fail: audit must only inspect the package.
    fs.writeFileSync(path.join(app, 'config/config.php'), '<?php throw new RuntimeException("audit connected");');
    const audit = ok(run('bash', [path.join(REPO_ROOT, 'tools/deploy/remote_migrate.sh'), 'audit', path.join(output, 'milepost-migration.tar.gz')], {
      MP_PORTAL_ROOT: app, MP_DOCROOT: path.join(app, 'public'), MP_BACKUP_ROOT: backups,
    }));
    assert.match(audit, /agent_update_policy/); assert.match(audit, /four durable device-policy columns/);
    assert.deepEqual(fs.readdirSync(backups), []);
    const gate = path.join(tools, 'confirm_migration.sh');
    const base = { MP_MIGRATION_MODE: 'apply', MP_RELEASE_MODE: 'deploy', MP_MIGRATION_SELECTION: 'none',
      MP_MIGRATION_TARGET_SHA: target, MP_MIGRATION_EXPECTED_CURRENT_SHA: before };
    let r = run('bash', [gate], base);
    assert.notEqual(r.status, 0); assert.match(r.stdout + r.stderr, /agent update policy schema/);
    r = run('bash', [gate], { ...base, MP_RELEASE_MODE: 'adopt', MP_MIGRATION_MODE: 'audit', MP_MIGRATION_SELECTION: 'agent_update_policy' });
    assert.notEqual(r.status, 0); assert.match(r.stdout + r.stderr, /cannot use source adoption/);
    const selected = { ...base, MP_RELEASE_MODE: 'migrate', MP_MIGRATION_SELECTION: 'agent_update_policy' };
    r = run('bash', [gate], selected);
    assert.notEqual(r.status, 0); assert.match(r.stdout + r.stderr, /sync and hash-check/);
    selected.MP_MIGRATION_SERVER_TOOLING_CONFIRMATION = `SYNCED MILEPOST AGENT UPDATE POLICY TOOLS FOR ${target}`;
    r = run('bash', [gate], selected);
    assert.notEqual(r.status, 0); assert.match(r.stdout + r.stderr, /exact agent_update_policy migration confirmation/);
    selected.MP_MIGRATION_CONFIRMATION = 'APPLY MILEPOST AGENT UPDATE POLICY MIGRATION';
    ok(run('bash', [gate], selected));
    const changed = JSON.parse(fs.readFileSync(manifest)); changed.sizeBytes++;
    fs.writeFileSync(manifest, JSON.stringify(changed));
    assert.notEqual(run('php', [applier, 'validate-manifest', '--manifest', manifest]).status, 0);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
