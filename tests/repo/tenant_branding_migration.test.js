'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');
const path = require('node:path');
const read = p => fs.readFileSync(path.join(REPO_ROOT,p),'utf8').replace(/\r\n/g,'\n');
test('tenant branding executes image, storage, auth, replay and pool isolation cases', () => {
  const output = execFileSync('php',['portal/tests/tenant_branding_test.php'],{cwd:REPO_ROOT,encoding:'utf8',timeout:30000});
  assert.match(output,/\d+ passed, 0 failed/);
});
test('new branding migration is one atomic ALTER after T-6', () => {
  const sql=read('portal/db/migrations/2026-10-11_tenant_branding.sql');
  assert.equal((sql.match(/ALTER TABLE/g)||[]).length,1);
  assert.equal((sql.match(/ADD COLUMN/g)||[]).length,6);
  assert.doesNotMatch(sql,/ADD COLUMN IF NOT EXISTS|DROP TABLE|UPDATE tenant_settings|INSERT INTO/i);
});
