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

test('Ignore migration pins reject altered payloads',()=>{
 const output=execFileSync('php',['-r',`require 'tools/deploy/alert_ignores_migration_contract.php';
 $sql=ai_normalize_sql(file_get_contents(MP_AI_MIGRATION_REPO_PATH));
 if(ai_payload_errors($sql,true)!==[]) exit(1);
 if(ai_payload_errors($sql."\\nDROP TABLE alerts;",true)===[]) exit(2);
 echo 'pins verified';`],{cwd:REPO_ROOT,encoding:'utf8'});
 assert.match(output,/pins verified/);
});
