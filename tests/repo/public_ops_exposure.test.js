'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (name) => fs.readFileSync(path.join(REPO_ROOT, name), 'utf8');
const bash = ['C:\\Program Files\\Git\\bin\\bash.exe', 'bash'].find((candidate) =>
  spawnSync(candidate, ['-c', 'exit 0'], { encoding: 'utf8' }).status === 0);
const shellPath = (value) => value.replaceAll('\\', '/').replace(/^([A-Za-z]):\//, (_, drive) => `/${drive.toLowerCase()}/`);

function checked(command, args, cwd) {
  const result = spawnSync(command, args, { cwd, encoding: 'utf8' });
  assert.equal(result.status, 0, `${command}: ${result.stdout || ''}${result.stderr || ''}`);
  return result.stdout.trim();
}

test('operations references cannot be served from the portal source tree', () => {
  assert.equal(fs.existsSync(path.join(REPO_ROOT, 'portal/public/mc-tunnel-kit')), false);
  const walk = (dir) => {
    for (const item of fs.readdirSync(dir, { withFileTypes: true })) {
      const file = path.join(dir, item.name);
      if (item.isDirectory()) walk(file);
      else assert.equal(item.name.toLowerCase().endsWith('.service'), false, file);
    }
  };
  walk(path.join(REPO_ROOT, 'portal/public'));
  assert.ok(read('ops/mc-tunnel-kit/README.md').includes('inactive example'));
});

test('inactive tunnel example requires known host identity and a loopback listener', () => {
  const unit = read('ops/mc-tunnel-kit/mc-db-tunnel.service');
  assert.match(unit, /StrictHostKeyChecking=yes/);
  assert.match(unit, /-L 127\.0\.0\.1:13306:127\.0\.0\.1:3306/);
  assert.doesNotMatch(unit, /StrictHostKeyChecking=(?:accept-new|no)|-L (?:0\.0\.0\.0|\[?::)/);
});

