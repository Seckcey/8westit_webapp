'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { createHash } = require('node:crypto');
const { REPO_ROOT } = require('./_helpers');
const { join } = require('node:path');

test('reviewed tenant catalog preserves signed routing and material approvals', () => {
  const output = execFileSync('php', ['portal/tests/tenant_ai_catalog_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.match(output, /tenant_ai_catalog_test: \d+ checks passed/);
});

