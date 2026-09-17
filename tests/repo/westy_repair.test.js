const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const read = p => fs.readFileSync(p,'utf8').replace(/\r\n/g,'\n');
test('repair delivery has exactly one fence before the queued-to-running transition', () => {
  const api=read('portal/public/api/jobs.php');
  assert.equal((api.match(/repair_execution_claim\(/g)||[]).length,1);
  assert.ok(api.indexOf('repair_execution_claim(')<api.indexOf('UPDATE jobs SET status="running", picked_at=NOW() WHERE id=? AND status="queued"'));
  assert.match(read('portal/lib/job_dispatch.php'),/repair_execution_required\(\$pdo,\$agentId\)[\s\S]*?'via'=>'poll'/);
});
test('repair migration pins and refused payload edits are executed by PHP', () => {
  const code=`require 'tools/deploy/repair_execution_migration_contract.php';
    $sql=file_get_contents(MP_REX_MIGRATION_REPO_PATH);
    if(rex_payload_errors($sql,true)!==[]) exit(1);
    if(rex_payload_errors($sql."\\nUPDATE users SET role='admin';",true)===[]) exit(2);
    echo 'pins verified';`;
  assert.equal(execFileSync('php',['-r',code],{encoding:'utf8'}),'pins verified');
  assert.match(read('tools/deploy/confirm_migration.sh'),/APPLY MILEPOST REPAIR EXECUTION MIGRATION/);
  assert.match(read('tools/deploy/confirm_migration.sh'),/SYNCED MILEPOST REPAIR EXECUTION TOOLS FOR/);
  assert.match(read('.github/workflows/ci.yml'),/php portal\/tests\/repair_execution_mysql_test.php/);
});
test('only the reviewed service recipe can be selected and learning cannot queue work', () => {
  const repair=read('portal/lib/westy_repair.php');
  assert.match(repair,/catalog_key.*fix_restart_spooler/);
  assert.match(repair,/rule_key.*svc_running:Spooler/);
  assert.doesNotMatch(repair,/maint_clear_temp/);
  const lessons=repair.slice(repair.indexOf('function westy_repair_lessons'));
  assert.doesNotMatch(lessons,/mp_job_insert|automation_dispatch_candidate|INSERT INTO|UPDATE /);
});
