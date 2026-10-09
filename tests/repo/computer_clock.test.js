const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
test('endpoint clock normalization and DST behavior', () => {
  const result = execFileSync('php', ['portal/tests/computer_clock_test.php'], {
    cwd: path.resolve(__dirname, '../..'), encoding: 'utf8'
  });
  assert.match(result, /computer clock checks passed/);
});
test('actual device projection keeps computers separate', () => {
  const result = execFileSync('php', ['portal/tests/computer_clock_projection_test.php'], {
    cwd: path.resolve(__dirname, '../..'), encoding: 'utf8'
  });
  assert.match(result, /3 actual device projection clock checks passed/);
  assert.match(result, /5 actual diagnostic time and tenant-isolation checks passed/);
});
