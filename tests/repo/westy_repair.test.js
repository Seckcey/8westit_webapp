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
test('reviewed repair recipes require exact opt-in and evidence; learning cannot queue work', () => {
  const repair=read('portal/lib/westy_repair.php');
  assert.match(execFileSync('php',['portal/tests/repair_recipes_test.php'],{encoding:'utf8'}),/PASS repair recipe evidence/);
  const lessons=repair.slice(repair.indexOf('function westy_repair_lessons'));
  assert.doesNotMatch(lessons,/mp_job_insert|automation_dispatch_candidate|INSERT INTO|UPDATE /);
});
