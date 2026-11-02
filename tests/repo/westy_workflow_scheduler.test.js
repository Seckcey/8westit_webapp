'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {REPO_ROOT} = require('./_helpers');

test('Westy scheduler owns exactly its existing log and lock, with no replacement or expiry', () => {
  const config = fs.readFileSync(`${REPO_ROOT}/tools/deploy/westy-workflow/milepost-westy-workflow.tmpfiles.conf`, 'utf8');
  assert.deepEqual(config.split(/\r?\n/).filter(line => line && !line.startsWith('#')), [
    'f /var/log/milepost-westy-workflow.log 0640 eightwest-milepost eightwest-milepost - -',
    'f /run/lock/milepost-westy-workflow.lock 0640 eightwest-milepost eightwest-milepost - -',
  ]);
});

test('actual Linux tmpfiles and logrotate preserve held descriptors and run-user access', {
  skip: process.platform !== 'linux' ? 'Linux filesystem fixture runs in required repository CI' : false,
  timeout: 60000,
}, () => {
  const args = ['-B', 'tools/deploy/westy-workflow/test_scheduler.py'];
  // Root is needed only for synthetic UID transitions in a private temporary root.
  // No host accounts, cron entries, service state or production paths are changed.
  const output = process.getuid() === 0
    ? execFileSync('python3', args, {cwd: REPO_ROOT, encoding: 'utf8'})
    : execFileSync('sudo', ['-n', 'python3', ...args], {cwd: REPO_ROOT, encoding: 'utf8'});
  assert.match(output, /PASS Westy scheduler lifecycle/);
});
