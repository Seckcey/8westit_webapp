'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const fs=require('node:fs');
const path=require('node:path');
const {REPO_ROOT}=require('./_helpers');
for (const name of ['alert_ignore','bitdefender_provisioning']) {
 test(`${name} behavior and tenant boundaries`,()=>{
  const output=execFileSync('php',[`portal/tests/${name}_test.php`],{cwd:REPO_ROOT,encoding:'utf8'});
  assert.match(output,/TESTS PASSED/);
 });
}
test('both new browser writes require POST, login, CSRF and a selected tenant',()=>{
 for(const route of ['attention_action','bitdefender_provision']) {
  const source=fs.readFileSync(path.join(REPO_ROOT,`portal/public/${route}.php`),'utf8');
  for(const check of ['require_login()','csrf_check()','tenant_require()','POST']) assert.ok(source.includes(check),`${route}: ${check}`);
 }
});
