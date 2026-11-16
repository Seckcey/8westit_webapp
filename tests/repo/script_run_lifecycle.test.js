'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8');

test('settlement transaction locks tenant, parent, targets before children', () => {
  const source = read('portal/lib/script_run_lifecycle.php');
  const transaction = source.slice(source.indexOf('function script_run_transaction'), source.indexOf('function script_run_lock_children'));
  assert.ok(transaction.indexOf('FROM tenants') < transaction.indexOf('FROM script_runs'));
  assert.ok(transaction.indexOf('FROM script_runs') < transaction.indexOf('FROM script_run_targets'));
  assert.match(transaction, /ORDER BY agent_id FOR UPDATE/);
  assert.ok(transaction.indexOf('inTransaction()') < transaction.indexOf('script_run_retry_transaction('));
  const children = source.slice(source.indexOf('function script_run_lock_children'), source.indexOf('function script_run_delivery_matches'));
  assert.match(children, /usort\(/);
  assert.ok(children.indexOf('FROM jobs') < children.indexOf('FROM repair_executions'));
  const receipt = source.slice(source.indexOf('function script_run_receive'), source.indexOf('function script_run_cancel'));
  assert.ok(receipt.indexOf('script_run_transaction(') < receipt.indexOf('FROM agents'));
  assert.ok(receipt.indexOf('FROM agents') < receipt.indexOf('script_run_lock_children('));
  assert.ok(receipt.indexOf('script_run_lock_children(') < receipt.indexOf('UPDATE jobs'));
  assert.match(receipt, /script_run_receipt_children\(\$run, \$targets, \$tenant, \$now, \$jobId\)/);
  assert.ok(receipt.indexOf("if ($target['result_sha256'] !== null)") < receipt.indexOf('script_run_lock_children('));
  assert.ok(receipt.indexOf("if ($target['result_sha256'] !== null)") < receipt.indexOf('script_run_delivery_matches('));
  assert.doesNotMatch(receipt, /client_id_snapshot|credential_sha256|script_runs_enabled/);
});

test('settlement retries only pre-commit contention and isolates inconsistent delivered children', () => {
  const source = read('portal/lib/script_run_lifecycle.php');
  const retry = source.slice(source.indexOf('function script_run_retry_transaction'), source.indexOf('function script_run_transaction'));
  assert.match(retry, /\$attempt <= 3/);
  assert.match(retry, /\[1213, 1205\]/);
  assert.ok(retry.indexOf('rollBack()') < retry.indexOf('usleep('));
  assert.match(retry, /if \(\$committing \|\|/);
  const fold = source.slice(source.indexOf('function script_run_fold_due'), source.indexOf('function script_run_finish'));
  assert.match(fold, /array_key_exists\(\(int\)\$target\['job_id'\], \$jobs\)/);
  assert.match(fold, /script_run_unavailable_target\(/);
  assert.doesNotMatch(fold, /throw new ScriptRunRefused\('Delivered child storage inconsistent'/);
});

test('settlement cannot mint or enable runs and preserves the unrelated timeout', () => {
  const source = read('portal/lib/script_run_lifecycle.php');
  assert.doesNotMatch(source, /mp_job_insert\s*\(|INSERT INTO jobs|script_runs_enabled\s*\(/);
  assert.match(read('portal/lib/repair_execution.php'), /const MP_SHORT_JOB_RUNNING_TIMEOUT_MINUTES = 15/);
  assert.match(read('portal/config/config.sample.php'), /'script_runs' => \['enabled' => false\]/);
  const api = read('portal/public/api/jobs.php');
  const post = api.slice(api.indexOf("if ($method === 'POST')"));
  assert.ok(post.indexOf('script_run_receive(') < post.indexOf('UPDATE jobs'));
  assert.match(post, /json_out\(script_run_receive\(/);
  const get = api.slice(0, api.indexOf("if ($method === 'POST')"));
  assert.doesNotMatch(get, /script_run_(receive|cancel|reconcile|create)\s*\(/);
  assert.ok(get.indexOf('script_run_claim(') > get.indexOf('job claim commit failed'));
});

test('cron is CLI-only, includes inactive tenants, and reports bounded counts', () => {
  const source = read('portal/cron/script_run_reconcile.php');
  assert.match(source, /PHP_SAPI !== 'cli'/);
  assert.match(source, /SELECT id FROM tenants WHERE id>\? ORDER BY id LIMIT 32/);
  assert.match(source, /tenant_scope\(/);
  assert.doesNotMatch(source, /script_runs_enabled|mp_run_active_tenants|getMessage\(|mp_job_insert/);
  assert.match(source, /exit\(\$counts\['internal_error'\] > 0 \? 1 : 0\)/);
  assert.match(read('deploy/script-runs.cron.example'), /^\* \* \* \* \* eightwest-milepost \/usr\/bin\/php /m);
  const ci = read('.github/workflows/ci.yml');
  for (const file of ['script_run_lifecycle_test.php','script_run_lifecycle_mysql_test.php']) assert.ok(ci.includes('php portal/tests/'+file));
});

test('M3 explicitly permits technician text reading only in the future permission slice', () => {
  const doc = read('docs/MULTI_COMPUTER_SCRIPTS_DESIGN.md');
  assert.match(doc, /technicians may see script text/);
  assert.doesNotMatch(doc, /[Pp]ending Frank's decision/);
  assert.match(doc, /permission code stays unchanged until PR T/);
});

test('every existing computer command history reader preserves the original run tenant', () => {
  for (const file of ['agent.php','agent_jobs.php','job_status.php','agent_timeline.php']) {
    const source = read('portal/public/'+file);
    assert.match(source, /script_runs_history_filter\(db\(\)/);
    assert.match(source, /\$runHistory\['params'\]/);
  }
});
