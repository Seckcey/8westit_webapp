const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const read = p => fs.readFileSync(p,'utf8').replace(/\r\n/g,'\n');

test('closeout POST requires an explicit acknowledgement before invoking the recorder', () => {
  const root=fs.mkdtempSync(path.join(os.tmpdir(),'mp-closeout-request-'));
  try {
    fs.mkdirSync(path.join(root,'public'));
    fs.mkdirSync(path.join(root,'lib'));
    fs.copyFileSync('portal/public/repair_reconciliation.php',path.join(root,'public','repair_reconciliation.php'));
    fs.writeFileSync(path.join(root,'lib','render.php'),`<?php
function enforce_https() {} function require_admin() { return ['id'=>1]; }
function csrf_token() { return 'synthetic'; } function csrf_check() {}
function db() { return null; } function tenant_require() { return 1; }
function repair_reconciliation_manifest() { return ['tenant_id'=>1,'agent_id'=>1]; }
function repair_reconciliation_record(...$args) { echo 'RECORDED'; return ['job_id'=>20001]; }
function audit(...$args) { echo 'REFUSED'; }
`);
    for (const name of ['jobs','repair_reconciliation']) fs.writeFileSync(path.join(root,'lib',name+'.php'),'<?php');
    fs.writeFileSync(path.join(root,'request.php'),`<?php
ob_start();
$_SERVER['REQUEST_METHOD']='POST';
$_SESSION=['repair_closeout_reviews'=>['review'=>['actor'=>1,'job'=>20001,'fingerprint'=>'synthetic','expires'=>time()+60]]];
$_POST=['action'=>'record','review_token'=>'review'];
if ($argv[1]!=='missing') $_POST['confirm_unknown']=$argv[1]==='array'?['yes']:$argv[1];
require __DIR__.'/public/repair_reconciliation.php';
`);
    for (const value of ['missing','no','array']) {
      assert.equal(execFileSync('php',[path.join(root,'request.php'),value],{encoding:'utf8'}),'REFUSED');
    }
    assert.equal(execFileSync('php',[path.join(root,'request.php'),'yes'],{encoding:'utf8'}),'RECORDED');
  } finally {
    fs.rmSync(root,{recursive:true,force:true});
  }
});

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

test('closeout migration is one additive table and cannot write jobs', () => {
  const sql=read('portal/db/migrations/2026-09-17_repair_reconciliation.sql').replace(/\/\*[\s\S]*?\*\//g,'');
  assert.equal((sql.match(/\bCREATE TABLE\b/gi)||[]).length,1);
  assert.doesNotMatch(sql,/\b(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO|ALTER\s+TABLE|DROP)\b/i);
  assert.match(read('portal/tests/repair_execution_mysql_test.php'),/committed closeout survives a killed worker/);
});

test('assignment continuity is one audited move and follows actual lifecycle action names', () => {
  const move=JSON.parse(read('portal/resources/repair_assignment_continuity_20261003.json'));
  assert.equal(move.tenant_id,1);
  assert.equal(move.agent_id,4);
  assert.equal(move.from_client_id,2);
  assert.equal(move.to_client_id,12);
  assert.equal(move.audit_id,179962);
  assert.equal(move.audit_at,'2026-10-03 04:43:29');
  assert.match(move.agent_uid_sha256,/^[a-f0-9]{64}$/);
  const helper=read('portal/lib/repair_reconciliation.php');
  const page=read('portal/public/agent.php');
  const controls=read('portal/lib/script_run_controls.php');
  const resetAction=page.slice(page.indexOf("$action === 'reset_token'"),page.indexOf("$action === 'archive'"));
  const resetHelper=controls.slice(controls.indexOf('function script_run_reset_token('));
  // The POST stays reset_token; the required token_reset audit moved into the ordered helper.
  assert.match(resetAction,/\$user\['role'\].*'admin'/);
  assert.match(resetAction,/require_once __DIR__ \. '\/\.\.\/lib\/script_run_controls\.php'/);
  assert.match(resetAction,/script_run_reset_token\(db\(\), \$id, \(int\)\$user\['id'\]\)/);
  assert.match(resetHelper,/script_run_retry_transaction\(/);
  assert.match(resetHelper,/mp_audit_write\(\$pdo, tenant_require\(\), \$actorId, \$agentId, 'token_reset', '', null, true\)/,
    'actual administrator lifecycle token_reset remains a required audit in the called helper');
  assert.match(page,/audit\(\(int\)\$user\['id'\], \$id, 'archive', 'alerts_resolved=' \. \$resolved\)/);
  for(const action of ['token_reset','archive']) {
    assert.ok(helper.includes(`'${action}'`),`lifecycle ${action} invalidates continuity`);
  }
  assert.match(helper,/repair_reconciliation_context\(\$pdo,\$jobId,false,true,\$snapshot\)/);
  assert.match(helper,/repair_reconciliation_context\(\$pdo,\$jobId,true\)/);
  assert.match(helper,/!\$historicalRead \|\| \$fresh/);
});
