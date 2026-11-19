'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8').replace(/\r\n/g, '\n');

test('Supervisor can queue sealed QA but has no execution or promotion path', () => {
  const source = read('portal/lib/ai_supervisor.php');
  assert.match(source, /westy_case_qa_enqueue\(\$pdo,\$w,/);
  assert.doesNotMatch(source, /['"/]ai\.php|\b(?:ai_complete\w*|ai_staff_complete|mp_job_insert|westy_case_log_step)\s*\(|INSERT\s+INTO\s+audit_log|resume|autonomy_raised|reopen/i);
  for (const table of ['ai_supervisor_reviews','ai_supervisor_actions','ai_supervisor_digests']) {
    assert.ok(read('portal/lib/tenancy.php').includes("'" + table + "'"));
  }
});
test('client writers only lower a single locked level or set an absent Stop', () => {
  const source = read('portal/lib/client_autonomy.php');
  const body = name => source.split('function client_autonomy_supervisor_' + name + '(')[1].split('\nfunction ')[0];
  const demote = body('demote');
  assert.match(demote, /if\s*\(\$class\s*===\s*'C0'\)\s*throw new DomainException/);
  assert.match(demote, /client_autonomy_supervisor_row\(/);
  assert.match(demote, /array_diff_assoc\(\$next,\$old\)!==\[\$column=>\$to\]/);
  assert.match(demote, /array_search\(\$from,westy_autonomy_levels\(\),true\)-1/);
  const stop = body('stop');
  assert.match(stop, /client_autonomy_supervisor_row\(/);
  assert.match(stop, /if\(\$old\['stopped_at'\]!==null\)return null/);
  assert.match(stop, /\$next\['stopped_at'\]=gmdate/);
  for (const writer of [demote, stop]) {
    assert.match(writer, /client_autonomy_store\(/);
    assert.doesNotMatch(writer, /\$next\['stopped_at'\]=null|client_autonomy_(write|resume)\(/);
  }
});
test('CLI reports its exits and dry runs skip the heartbeat writer', () => {
  const cron = read('portal/cron/ai_supervisor.php');
  assert.doesNotMatch(cron, /westy_diag_driver|['"/]ai\.php/);
  assert.match(cron, /PHP_SAPI !== 'cli'/);
  assert.match(cron, /if \(!\$dry\) \{[^}]*cron_heartbeat_start\('ai_supervisor', 900\)/);
  assert.match(cron, /mp_run_active_tenants\(\$pdo/);
  assert.match(cron, /diag_lock\(\$pdo,'supervisor'\)/);
  const after = cron.slice(cron.indexOf('cron_heartbeat_start('));
  assert.equal((after.match(/\bexit\(/g) || []).length, (after.match(/\$mpHeartbeat\?->finish\(([^)]+)\); exit\(\1\)/g) || []).length);
});
test('CI runs both Supervisor PHP suites and the repository guards', () => {
  const jobs = read('.github/workflows/ci.yml').split('\njobs:\n')[1].split(/^  ([\w-]+):[ \t]*$/m);
  const jobsRunning = command => {
    const matches = [];
    for (let i = 1; i < jobs.length; i += 2) {
      const commands = jobs[i + 1].split('\n').map(line => line.trim().replace(/^run:\s*/, ''));
      if (commands.includes(command)) matches.push(jobs[i]);
    }
    return matches;
  };
  assert.deepEqual(jobsRunning('php portal/tests/ai_supervisor_test.php'), ['php']);
  assert.deepEqual(jobsRunning('php portal/tests/ai_supervisor_mysql_test.php --sqlite'), ['php']);
  assert.deepEqual(jobsRunning('php portal/tests/ai_supervisor_mysql_test.php'), ['mysql']);
  assert.deepEqual(jobsRunning('node --test "tests/repo/*.test.js"'), ['guards']);
});
