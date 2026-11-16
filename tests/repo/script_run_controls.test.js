'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8');
const controls = read('portal/lib/script_run_controls.php');
const tenancy = read('portal/lib/tenancy.php');

test('both catalog delete entry points delegate before any catalog lock or write', () => {
  const source = read('portal/lib/scripts.php');
  const deletes = source.slice(source.indexOf('function script_delete('), source.indexOf('function script_run_on_agent('));
  assert.equal((deletes.match(/script_run_delete_catalog\(/g) || []).length, 2);
  assert.doesNotMatch(deletes, /DELETE FROM scripts|FOR UPDATE|beginTransaction/);
  const transaction = controls.slice(controls.indexOf('function script_run_delete_catalog'), controls.indexOf('function script_run_continue'));
  assert.ok(transaction.indexOf('script_run_lock_catalog_roots(') < transaction.indexOf('FROM scripts'));
  assert.ok(transaction.indexOf('FROM scripts') < transaction.indexOf('script_run_lock_children('));
  assert.ok(transaction.indexOf('script_run_close_sets(') < transaction.indexOf('DELETE FROM scripts'));
  assert.match(transaction, /script_run_retry_transaction\(/);
  assert.doesNotMatch(transaction, /script_runs_enabled/);
});

test('rejection roots precede subject locks and all verification precedes child withdrawal', () => {
  const source = read('portal/lib/automation_approval.php');
  const record = source.slice(source.indexOf('function automation_approval_record('));
  assert.ok(record.indexOf('script_run_lock_catalog_roots(') < record.indexOf('mp_lock_row('));
  assert.ok(record.indexOf('$bestId !== $newId') < record.indexOf('script_run_lock_children('));
  assert.match(record, /\$kind === 'script' && \$decision === 'rejected'/);
  assert.match(record, /script_run_retry_transaction\(/);
  assert.match(record, /throw new AutomationApprovalRecordRefused/);
});

test('tenant lifecycle locks roots before endpoints and all jobs before repairs', () => {
  const life = tenancy.slice(tenancy.indexOf('function mp_tenant_lifecycle_atomic'), tenancy.indexOf('function mp_tenant_preflight_owner_tables'));
  assert.ok(life.indexOf('script_run_lock_affected(') < life.indexOf('mp_house_reclaim_client('));
  assert.ok(life.indexOf('ORDER BY a.id FOR UPDATE') < life.indexOf('mp_script_run_lifecycle_close('));
  assert.ok(life.indexOf('UPDATE jobs j') < life.indexOf('mp_script_run_lifecycle_close('));
  assert.ok(life.indexOf("$counts['jobs_expired'] = $jobs->rowCount()") < life.indexOf('mp_script_run_lifecycle_close('));
  assert.ok(life.indexOf('mp_script_run_lifecycle_close(') < life.indexOf('UPDATE agents a'));
  assert.match(life, /script_run_retry_transaction\(/);
  assert.doesNotMatch(life, /script_runs_assert_legacy_tenant/);
  const close = tenancy.slice(tenancy.indexOf('function mp_script_run_lifecycle_close'), tenancy.indexOf('function mp_script_run_builtin_delete'));
  assert.doesNotMatch(close, /SELECT .*FROM jobs|foreach \(\$ids/);
  assert.ok(close.indexOf('script_run_pending_children(') < close.indexOf('script_run_lock_children('));
  assert.ok(close.indexOf('script_run_lock_children(') < close.indexOf('script_run_close_sets('));
  const sets = controls.slice(controls.indexOf('function script_run_close_sets'), controls.indexOf('function script_run_lock_catalog_roots'));
  assert.doesNotMatch(sets, /script_run_fold_due|UPDATE jobs|UPDATE agents/);
});

test('built-in maintenance serializes registry and all parents before shared catalog mutation', () => {
  const source = tenancy.slice(tenancy.indexOf('function mp_script_run_builtin_delete'), tenancy.indexOf('function mp_tenant_lifecycle_atomic'));
  assert.match(source, /PHP_SAPI !== 'cli'/);
  assert.ok(source.indexOf('FROM tenants ORDER BY id FOR UPDATE') < source.indexOf('FROM script_runs'));
  assert.ok(source.indexOf('usort($runs') < source.indexOf('script_run_lock_target_sets'));
  assert.ok(source.indexOf('script_run_lock_target_sets') < source.indexOf('FROM scripts'));
  assert.ok(source.indexOf('FROM jobs WHERE id=? FOR UPDATE') < source.indexOf('script_run_lock_children('));
  assert.match(source, /DELETE FROM scripts WHERE id=\? AND tenant_id IS NULL/);
});

test('continuation keeps immutable history and saves the acting person without fleet guard scans', () => {
  const source = controls.slice(controls.indexOf('function script_run_continue'), controls.indexOf('function script_run_resume'));
  assert.match(source, /script_run_transaction\(/);
  assert.match(source, /script_run_can_execute\(/);
  assert.match(source, /script_run_catalog\(/);
  assert.match(source, /script_run_fold_due\(/);
  assert.match(source, /\(int\)\$run\['revision'\] !== \$revision/);
  assert.match(source, /JSON_EXTRACT\(detail,/);
  assert.match(source, /admission_revision=admission_revision\+1/);
  assert.match(source, /script_run_resume_floor\(\$remaining\)/);
  assert.match(source, /Acknowledge the pilot outcome/);
  assert.doesNotMatch(source, /endpoint_execution_guard|endpoint_shell_preferences|UPDATE jobs|SET expires_at|SET sent_at/);
});

test('token reset uses tenant before agent and never calls a run transaction under that lock', () => {
  const source = controls.slice(controls.indexOf('function script_run_reset_token'));
  assert.ok(source.indexOf('FROM tenants') < source.indexOf('FROM agents'));
  assert.ok(source.indexOf('FROM agents') < source.indexOf('UPDATE agents'));
  assert.match(source, /script_run_retry_transaction\(/);
  assert.match(source, /mp_audit_write\([\s\S]*'token_reset'/);
  assert.ok(source.indexOf('$q->rowCount() !== 1') < source.indexOf('mp_audit_write('));
  assert.doesNotMatch(source, /script_run_transaction|script_run_reconcile|script_run_lock_affected/);
  const page = read('portal/public/agent.php');
  const action = page.slice(page.indexOf("$action === 'reset_token'"), page.indexOf("$action === 'refresh_", page.indexOf("$action === 'reset_token'")));
  assert.match(action, /script_run_reset_token\(/);
  assert.match(action, /catch \(ScriptRunRefused \| ScriptRunUnavailable \$error\)/);
  assert.doesNotMatch(action, /UPDATE agents SET auth_token_hash/);
});

test('cron visits pending offline parents and checks bindings before children with admission off', () => {
  const source = read('portal/lib/script_run_lifecycle.php');
  const reconcile = source.slice(source.indexOf('function script_run_reconcile('));
  assert.ok(reconcile.indexOf('script_run_pending_review(') < reconcile.indexOf('script_run_lock_children('));
  assert.match(reconcile, /closed_at IS NULL AND id>\? ORDER BY id LIMIT 32/);
  assert.match(reconcile, /script_run_apply_pending_review\(/);
  assert.doesNotMatch(reconcile, /script_runs_enabled/);
  const tick = source.slice(source.indexOf('function script_run_reconcile_tenant('));
  assert.ok(tick.indexOf('script_run_reconcile_needed(') < tick.indexOf('script_run_reconcile($pdo'));
  const preview = controls.slice(controls.indexOf('function script_run_reconcile_needed('), controls.indexOf('function script_run_pending_review('));
  assert.match(preview, /FORCE INDEX \(idx_script_run_targets_run_state\)/);
  assert.match(preview, /script_run_pending_reviews\(/);
  assert.match(preview, /script_run_catalog_reason\(/);
  assert.doesNotMatch(preview, /FOR UPDATE|FOR SHARE|beginTransaction|UPDATE \w+ SET/);
});

test('control races use the existing isolated CI harness and keep statement-level writer coverage', () => {
  assert.match(read('portal/tests/script_run_lifecycle_mysql_test.php'), /require __DIR__ \. '\/script_run_controls_mysql_cases\.php'/);
  const cases = read('portal/tests/script_run_controls_mysql_cases.php');
  for (const contract of ["getenv('CI') !== 'true'", "['127.0.0.1', 'localhost']", 'MILEPOST_TEST_DB_ALLOW_DROP',
    'srm_wait_on_row(', 'srm_worker_check(', 'srm_wait_on_tenant(', 'synthetic_control_wait']) assert.ok(cases.includes(contract));
  assert.doesNotMatch(controls, /UPDATE jobs|INSERT INTO jobs/);
  assert.match(read('portal/tests/script_run_writer_scan_test.php'), /controls reuse reviewed writers and have no file exemption/);
});

test('cron preview retains every agent field used by locked pending and capability checks', () => {
  const preview = controls.slice(controls.indexOf('function script_run_reconcile_needed('), controls.indexOf('function script_run_pending_review('));
  for (const field of ['id', 'client_id', 'is_archived', 'agent_uid', 'auth_token_hash', 'isolated',
    'os_name', 'agent_version']) {
    assert.match(preview, new RegExp(`'${field}',\\s*a\\.${field}\\b`), field);
  }
  assert.match(preview, /'capabilities_json',CAST\(a\.capabilities_json AS CHAR\)/);
  assert.doesNotMatch(preview, /a\.platform|'platform'|SELECT platform|platformFields/);
  const recheck = controls.slice(controls.indexOf('function script_run_recheck_wait('), controls.indexOf('function script_run_apply_pending_review('));
  assert.ok(recheck.indexOf("$run['paused_at'] !== null") < recheck.indexOf("$reason === 'stopped'"));
  assert.match(recheck, /if \(\$run\['paused_at'\] !== null\) return \$reason/);
});

test('every persisted claim hold has a preview versus locked MySQL regression', () => {
  const admission = read('portal/lib/script_run_admission.php');
  const reasons = admission.match(/st\.reason_code NOT IN \(([^)]+)\)/)[1].match(/'[^']+'/g);
  const cases = read('portal/tests/script_run_controls_mysql_cases.php');
  const matrix = cases.slice(cases.indexOf('// Brief 5/7:'));
  for (const reason of reasons) assert.ok(matrix.includes(reason), `missing preview case for ${reason}`);
  assert.ok(matrix.includes("!array_key_exists('platform',$lockedAgent)"));
  assert.ok(matrix.includes("['held','resolved','withdrawn']"));
  assert.ok(matrix.includes('[false,true]as$paused'));
  assert.match(cases, /\$needed=script_run_reconcile_needed\(\$probe,\$run\)/);
  assert.match(cases, /\$review=script_run_reconcile\(\$probe,\$run\)/);
  assert.match(cases, /!\$review\['changed'\] \|\| \$needed/);
  assert.equal((cases.match(/ALTER TABLE agents ADD platform/g) || []).length, 1,
    'only the documented hypothetical-column case may add platform');
  assert.match(cases, /One hypothetical future-column case/);
  assert.match(cases, /finally \{unset\(\$probe\);\$p->exec\('ALTER TABLE agents DROP COLUMN platform'\);\}/);
});
