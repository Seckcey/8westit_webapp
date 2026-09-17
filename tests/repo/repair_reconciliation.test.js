const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const read = p => fs.readFileSync(p,'utf8').replace(/\r\n/g,'\n');

test('legacy closeout is a four-job evidence review, never a command or repair result writer', () => {
  const manifest=JSON.parse(read('portal/resources/repair_reconciliation_20260917.json'));
  assert.deepEqual(Object.keys(manifest.jobs),['426','432','438','1497']);
  assert.equal(manifest.agent_id,4);
  assert.equal(manifest.evidence_job_id,4639);
  const lib=read('portal/lib/repair_reconciliation.php');
  assert.doesNotMatch(lib,/(?:UPDATE|DELETE FROM|INSERT INTO) jobs\b|mp_job_insert|automation_dispatch_candidate|westy_workflow_send|invoice/i);
  assert.doesNotMatch(lib,/UPDATE repair_reconciliations|DELETE FROM repair_reconciliations/);
  const page=read('portal/public/repair_reconciliation.php');
  assert.match(page,/require_admin\(\)/);
  assert.match(page,/csrf_check\(\)/);
  assert.match(page,/unset\(\$tokens\[\$key\]\)/);
  assert.doesNotMatch(page,/\$_POST\[['"](?:job_id|fingerprint|payload|evidence)/);
  assert.match(page,/repair_reconciliation_record\(\$pdo,\(int\)\$review\['job'\]/);
});

test('closeout migration is separately pinned and cannot authorize job writes', () => {
  const code=`require 'tools/deploy/repair_reconciliation_migration_contract.php';
    $sql=file_get_contents(MP_RRC_MIGRATION_REPO_PATH);
    if(rrc_payload_errors($sql,true)!==[]) exit(1);
    if(rrc_payload_errors($sql."\\nUPDATE jobs SET exit_code=0;",true)===[]) exit(2);
    echo 'pins verified';`;
  assert.equal(execFileSync('php',['-r',code],{encoding:'utf8'}),'pins verified');
  assert.match(read('tools/deploy/confirm_migration.sh'),/APPLY MILEPOST REPAIR RECONCILIATION MIGRATION/);
  assert.match(read('tools/deploy/confirm_migration.sh'),/SYNCED MILEPOST REPAIR RECONCILIATION TOOLS FOR/);
  assert.match(read('portal/tests/repair_execution_mysql_test.php'),/committed closeout survives a killed worker/);
});
