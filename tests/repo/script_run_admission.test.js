'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n');
const source = read('portal/lib/script_run_admission.php');

test('saved-run busy inventory matches all gated Windows job branches', () => {
  const inventory = source.slice(source.indexOf('function script_run_busy_types'), source.indexOf('function script_run_budget'));
  const types = [...inventory.matchAll(/'([a-z_]+)'/g)].map(m => m[1]);
  assert.equal(new Set(types).size, 18);
  const worker = read('agent/EightWestAgent/Worker.cs');
  const dispatch = worker.slice(worker.indexOf('if (type == "patch_scan"'), worker.indexOf('var result = JobRunner.Run', worker.indexOf('if (type == "patch_scan"')));
  const gated = [...new Set([...dispatch.matchAll(/type == "([a-z_]+)"/g)].map(m => m[1]))];
  assert.equal(gated.length, 13, 'new specialized gated type requires reviewing this inventory');
  const runner = read('agent/EightWestAgent/JobRunner.cs');
  const generic = [...runner.matchAll(/case "([a-z_]+)":/g)].map(m => m[1]);
  assert.deepEqual(new Set(types), new Set([...gated, ...generic]));
  assert.match(read('agent/EightWestAgent/RealtimeClient.cs'), /JobRunner\.ExecGate/);
});

test('hint stays indexed, bounded, and read only; claim uses fresh ordered transactions', () => {
  const reads = source.slice(source.indexOf('function script_run_budget'), source.indexOf('function script_run_catalog'));
  assert.doesNotMatch(reads, /FOR UPDATE|FOR SHARE|INSERT|UPDATE |DELETE|json_decode|script_body/);
  assert.match(reads, /ORDER BY st\.last_considered_at, st\.run_id LIMIT 32/);
  assert.match(reads, /slot_expires_at>\?/);
  assert.match(reads, /INTERVAL 60 SECOND/);
  assert.match(reads, /\['tenant'\] >= 25 \|\| \$budget\['minute'\] >= 60/);
  assert.match(source, /return script_run_transaction\(\$pdo, \$runId/);
  assert.ok(source.indexOf('script_run_fold_due(') < source.indexOf('mp_job_insert('));
  assert.ok(source.indexOf('FROM agents WHERE id=? AND tenant_id=? FOR UPDATE') < source.indexOf('SELECT * FROM users'));
  assert.match(source, /finally \{ unset\(self::\$active\[\$pdo\]\); \}/);
  assert.match(source, /catch \(ScriptRunAdmissionWait \$wait\)/);
  assert.doesNotMatch(source.slice(source.indexOf('final class ScriptRunAdmission\n'), source.indexOf('function script_run_mint_guard')), /catch \(PDOException/);
});

test('canonical mint and repair cannot adopt arbitrary caller hints', () => {
  assert.match(source, /private function __construct/);
  const mint = read('portal/lib/jobs.php');
  assert.ok(mint.indexOf('script_run_mint_guard(') < mint.indexOf("$sql = 'INSERT INTO jobs"));
  assert.match(mint, /\$coordinateExecution = \$linkedRun \|\|/);
  const repair = read('portal/lib/repair_execution.php');
  assert.match(repair, /return saved_script_command_authorized\(/);
  assert.match(repair, /ScriptRunAdmission::current\(\$pdo\) === null/);
  const auth = source.slice(source.indexOf('function saved_script_command_authorized'), source.indexOf('function script_run_reserve'));
  assert.match(auth, /SELECT \* FROM jobs WHERE id=\? AND agent_id=\? AND script_run_id=\? FOR UPDATE/);
  assert.match(auth, /\$mint \? \$target\['job_id'\] !== null : \(int\)\$target\['job_id'\]/);
  assert.match(auth, /\$job\['created_by'\].*\$p->run\['created_by'\]/);
  assert.match(auth, /execution_guard_deny/);
  assert.match(read('portal/lib/script_run_lifecycle.php'), /\(\$user\['role'\] \?\? ''\) === 'admin'/);
});

test('shared built-in locks and one delivery clock stay explicit', () => {
  const approval = read('portal/lib/automation_approval.php');
  const shared = approval.slice(approval.indexOf('function mp_lock_builtin_script_shared'), approval.indexOf('function mp_locked_fingerprint'));
  assert.equal((shared.match(/FOR SHARE/g) || []).length, 2);
  assert.doesNotMatch(shared, /FOR UPDATE/);
  assert.match(source, /if \(!\$p->catalog\['shared'\]\) tenant_query\(\$pdo, 'UPDATE scripts SET run_count/);
  assert.match(source, /\$catalog\['shared'\] && script_run_catalog\(\$pdo, \$run, true\)/);
  const dispatch = source.slice(source.indexOf('function script_run_mark_dispatched'), source.indexOf('function script_run_claim(PDO'));
  assert.match(dispatch, /sent_at=\?, slot_expires_at=DATE_ADD\(\?, INTERVAL 360 SECOND\)/);
  assert.match(dispatch, /\[\$p->now, \$p->now,/);
  assert.match(dispatch, /picked_at=\?/);
  assert.doesNotMatch(dispatch, /NOW\(\)|UTC_TIMESTAMP|gmdate|time\(/);
  assert.match(source, /SET delivered_at=\?/);
  assert.match(dispatch, /'creator_id'.*\$p->run\['created_by'\]/);
  assert.match(dispatch, /'actor_id'.*\$p->actor\['id'\]/);
});

test('ordinary polling owns priority and service/by-id never gain admission', () => {
  const api = read('portal/public/api/jobs.php');
  assert.ok(api.indexOf('script_run_claim(') > api.indexOf('job claim commit failed'));
  assert.match(api, /if \(!is_array\(\$job\)\) \{[^]*?script_runs_enabled\(\) && script_runs_storage_available\(\$pdo\)/);
  const byId = api.slice(api.indexOf("if ($method === 'GET' &&"), api.indexOf("if ($method === 'GET')"));
  assert.doesNotMatch(byId, /script_run_claim\(/);
  for (const file of ['portal/lib/job_rt_claim.php','portal/public/api/svc/job_requeue.php','portal/public/api/svc/job_result.php']) {
    assert.doesNotMatch(read(file), /script_run_claim\(|script_run_admission.php/);
  }
});

test('heartbeat contains optional probe failures and emits only bounded diagnostics', () => {
  const api = read('portal/public/api/heartbeat.php');
  const hook = api.slice(api.indexOf('if (script_runs_enabled())'), api.indexOf("$resp = ['ok' => true"));
  assert.match(hook, /script_run_heartbeat_hint\(db\(\), \$pendingAgent\)/);
  assert.doesNotMatch(hook, /script_runs_storage_available/);
  const wrapper = source.slice(source.indexOf('function script_run_heartbeat_hint('), source.indexOf('function script_run_heartbeat_hint_read'));
  assert.match(wrapper, /try \{ return script_run_heartbeat_hint_read/);
  assert.match(wrapper, /catch \(Throwable \$error\)/);
  assert.match(wrapper, /return 0/);
  assert.match(wrapper, /new WeakMap/);
  assert.doesNotMatch(wrapper, /getMessage|getTrace|script_body|auth_token_hash/);
});

test('persistent holds are filtered and re-armed outside heartbeat with current authority', () => {
  const candidates = source.slice(source.indexOf('function script_run_candidates'), source.indexOf('function script_run_heartbeat_hint('));
  for (const reason of ['script_review_required', 'script_version_changed', 'script_approval_unavailable',
    'admission_access_changed', 'stopped', 'execution_guard_deny', 'capability_changed']) {
    assert.ok(candidates.includes(`'${reason}'`), reason);
  }
  assert.match(candidates, /st\.reason_code NOT IN/);
  const controls = read('portal/lib/script_run_controls.php');
  const recovery = controls.slice(controls.indexOf('function script_run_recheck_wait'), controls.indexOf('function script_run_apply_pending_review'));
  assert.match(recovery, /mp_cleanup_payload_stopped/);
  assert.match(recovery, /endpoint_execution_guard_subject_allows/);
  assert.match(recovery, /script_run_guard_waiting\([^]*false\)/);
  assert.doesNotMatch(recovery, /UPDATE\s+\w+\s+SET|INSERT\s+INTO|DELETE\s+FROM/);
});

test('per-run refusals roll back before isolation and never swallow database failures', () => {
  const claim = source.slice(source.indexOf('function script_run_claim(PDO'), source.indexOf('function script_run_record_claim_refusal'));
  assert.match(claim, /catch \(ScriptRunRefused \$refused\)/);
  assert.match(claim, /script_run_record_claim_refusal\(\$pdo, \$id/);
  assert.match(claim, /script_run_record_claim_refusal\([^\n]*\$refused->runRevision\)/);
  assert.doesNotMatch(claim, /\$row\['revision'\]/);
  const lifecycle = read('portal/lib/script_run_lifecycle.php');
  assert.match(lifecycle, /\$refused->runRevision = \(int\)\$run\['revision'\]/);
  assert.doesNotMatch(claim, /catch \((?:Throwable|PDOException|RuntimeException)/);
  const refusal = source.slice(source.indexOf('function script_run_record_claim_refusal'));
  assert.match(refusal, /script_run_retry_transaction/);
  assert.ok(refusal.indexOf('FROM tenants') < refusal.indexOf('FROM script_runs'));
  assert.ok(refusal.indexOf('FROM script_runs') < refusal.indexOf('FROM script_run_targets'));
  assert.match(refusal, /script_run_audit/);
  assert.doesNotMatch(refusal, /UPDATE jobs|INSERT INTO jobs|UPDATE repair_executions/);
  assert.match(source, /catch \(ScriptRunRefused \$refused\) \{\s*\$pdo->exec\('ROLLBACK TO SAVEPOINT script_run_mint'\)/);
});

test('admission and preview classify exactly the canonical mint fields', () => {
  const mint = read('portal/lib/jobs.php');
  const fields = mint.match(/SELECT ([\w, ]+)\s+FROM agents\s+WHERE id = \?/)[1].split(',').map(f => f.trim());
  assert.deepEqual(fields, ['id', 'os_name', 'capabilities_json', 'agent_version', 'client_id']);
  const decision = source.slice(source.indexOf('function script_run_job_decision('), source.indexOf('function script_run_busy_types('));
  const projected = [...decision.matchAll(/'([a-z_]+)'/g)].map(m => m[1]);
  assert.deepEqual(projected, fields);
  assert.match(decision, /mp_agent_job_decision\(array_intersect_key\(\$agent, array_flip\(/);
  const controls = read('portal/lib/script_run_controls.php');
  for (const src of [source.slice(source.indexOf('final class ScriptRunAdmission')), controls]) {
    assert.match(src, /script_run_job_decision\(\$agent, \$run\['script_language'\]\)/);
    assert.doesNotMatch(src, /mp_agent_job_decision\(/);
    const lockedFields = src.match(/SELECT ([\w,\s]+) FROM agents WHERE id=\? AND tenant_id=\? FOR UPDATE/)[1]
      .split(',').map(f => f.trim());
    assert.deepEqual(lockedFields, [...fields, 'agent_uid', 'auth_token_hash', 'is_archived', 'isolated']);
  }
});

test('poll candidates reach locked compatibility checks while hints filter compatibility', () => {
  const candidates = source.slice(source.indexOf('function script_run_candidates('), source.indexOf('function script_run_heartbeat_hint('));
  assert.match(candidates, /bool \$compatibleOnly = false/);
  assert.match(candidates, /\$languages = \['powershell', 'cmd'\]/);
  assert.match(candidates, /if \(\$compatibleOnly\) \$languages = array_values\(array_filter\(\$languages,\s*static fn\(string \$type\): bool => script_run_job_decision\(\$agent, \$type\)\['ok'\]\)\)/);
  assert.doesNotMatch(candidates, /mp_agent_allowed_job_types|mp_agent_platform/);
  const hint = source.slice(source.indexOf('function script_run_heartbeat_hint_read('), source.indexOf('function script_run_catalog('));
  assert.match(hint, /script_run_candidates\(\$pdo, \$agent, \$cursor, true\)/);
  const claim = source.slice(source.indexOf('function script_run_claim(PDO'), source.indexOf('function script_run_record_claim_refusal('));
  assert.match(claim, /script_run_candidates\(\$pdo, \$authenticated, \$cursor\)/);
});

test('mint contract loss holds the target without swallowing infrastructure failures', () => {
  const mint = read('portal/lib/jobs.php');
  const mintBody = mint.slice(mint.indexOf('function mp_job_insert'), mint.indexOf('function mp_job_active_tenant_effect'));
  assert.match(mintBody, /SELECT id, os_name, capabilities_json, agent_version, client_id\s+FROM agents\s+WHERE id = \? AND tenant_id = \? AND is_archived = 0 FOR UPDATE/);
  assert.match(mintBody, /throw new MpJobContractRefused\('mp_job_insert: agent job contract refused '/);
  const refusal = source.slice(source.indexOf('catch (MpJobContractRefused $refused)'),
    source.indexOf('catch (ScriptRunRefused $refused)'));
  assert.match(refusal, /ROLLBACK TO SAVEPOINT script_run_mint/);
  assert.ok(refusal.indexOf('RELEASE SAVEPOINT script_run_mint') < refusal.indexOf('script_run_admission_wait('));
  assert.match(refusal, /script_run_admission_wait\(\$pdo, \$run, \$target, 'capability_changed', \$now\)/);
  assert.match(refusal, /return \['job' => null\]/);
  assert.doesNotMatch(refusal, /getMessage|script_run_unavailable_target|script_run_finish|catch \((?:Throwable|PDOException|RuntimeException)/);
  const cases = read('portal/tests/script_run_controls_mysql_cases.php');
  for (const evidence of ['refuseMintContractOnce=$fault', "['unknown_platform','capability_missing']",
    'claim records a wait without reaching canonical mint', 'same poll claims the next run',
    'held intent remains recoverable', 'mint SQL error stays visible']) assert.ok(cases.includes(evidence), evidence);
  const observer = read('portal/tests/script_run_admission_review_mysql_cases.php');
  assert.ok(observer.includes('SELECT id, os_name, capabilities_json, agent_version, client_id\\s+FROM agents'),
    'real contract fault must still match the restored mint read');
});

test('admission SQL and races execute only inside the lifecycle scratch CI schema', () => {
  const cases = read('portal/tests/script_run_admission_mysql_cases.php');
  assert.match(cases, /getenv\('CI'\) !== 'true'/);
  assert.match(cases, /\['127\.0\.0\.1', 'localhost'\]/);
  assert.match(cases, /MILEPOST_TEST_DB_ALLOW_DROP/);
  assert.match(cases, /milepost_run_settlement_test_/);
  assert.ok(cases.includes("mp_test_migration('endpoint_shell_v1.sql')"), 'native admission must run against the shipped action table');
  assert.doesNotMatch(cases, /\$p->exec\(['"]CREATE TABLE endpoint_shell_actions\b/i);
  assert.match(cases, /srm_wait_on_tenant\(/);
  assert.match(cases, /srm_wait_on_row\(/);
  assert.match(cases, /srm_worker_check\(/);
  assert.match(cases, /mp_lock_builtin_script_shared/);
  assert.match(read('portal/tests/script_run_lifecycle_mysql_test.php'), /require __DIR__ \. '\/script_run_admission_mysql_cases.php'/);
  const review = read('portal/tests/script_run_admission_review_mysql_cases.php');
  for (const contract of ["getenv('CI') !== 'true'", "['127.0.0.1', 'localhost']", 'MILEPOST_TEST_DB_ALLOW_DROP',
    'srm_wait_on_tenant(', 'srm_worker_check(', 'srr_refuse_claim', 'srr_fail_refusal']) assert.ok(review.includes(contract));
  assert.match(read('portal/tests/script_run_lifecycle_mysql_test.php'), /require __DIR__ \. '\/script_run_admission_review_mysql_cases.php'/);
});
