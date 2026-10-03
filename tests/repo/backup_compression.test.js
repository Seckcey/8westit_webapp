'use strict';
const test = require('node:test');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

test('historical SQL compression preserves backups and refuses unsafe candidates', { skip: process.platform !== 'linux' }, () => {
  execFileSync('python3', ['tools/ops/tests/test_milepost_backup_compress.py'], {
    cwd: REPO_ROOT, encoding: 'utf8', timeout: 30000,
  });
});
