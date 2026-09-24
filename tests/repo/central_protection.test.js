'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {REPO_ROOT} = require('./_helpers');
test('Central protection validates current facts and real tenancy-scoped receipt reads', () => {
  const output = execFileSync('php', ['portal/tests/central_protection_test.php'], {cwd: REPO_ROOT, encoding:'utf8'});
  assert.match(output, /Central protection checks passed/);
});
