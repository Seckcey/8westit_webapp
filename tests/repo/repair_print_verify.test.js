const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8').replace(/\r\n/g, '\n');
const queue = read('portal/lib/westy_alert_queue.php');
const cron = read('portal/cron/script_dispatch.php');
const jobs = read('portal/lib/jobs.php');
const receipt = read('portal/lib/repair_execution.php');
const repair = read('portal/lib/westy_repair.php');
const between = (source, first, next) => {
  const start = source.indexOf(first);
  const end = source.indexOf(next, start + first.length);
  assert.ok(start >= 0 && end > start, first);
  return source.slice(start, end);
};

test('the waiting print predicate has one rule, one diagnostic and one completed catalog fix', () => {
  const fn = between(queue, 'function westy_queue_print_verify_agent(', 'function westy_queue_policy_hash(');
  assert.deepEqual([...fn.matchAll(/'((?:custom_|diag_|maint_)[\w:]+)'/g)].map(match => match[1]).sort(),
    ['custom_print_jobs_stuck:Spooler', 'diag_print_jobs_stuck', 'maint_clear_print_queue']);
  assert.match(fn, /\$w\['rule_key'\] !== 'custom_print_jobs_stuck:Spooler'/);
  assert.match(fn, /!hash_equals\(\$catalog\['diag_print_jobs_stuck'\]\['body'\], \$scheduleBody\)/);
  assert.match(fn, /\$clear = \$catalog\['maint_clear_print_queue'\]/);
  assert.match(fn, /!hash_equals\(\$clear\['body'\], \$fix\['payload'\]\)/);
  assert.doesNotMatch(between(fn, 'function westy_queue_print_verify_agent(', 'catch (PDOException'),
    /\b(?:preg_match|str_starts_with|str_contains|stripos|strpos|fnmatch|in_array|LIKE|REGEXP)\b/i);
  assert.match(fn, /westy_repair_current_attempt\(\$pdo, \$w, true\)/);
  assert.match(fn, /westy_queue_session_can_dispatch\(\$pdo, \$sid, true, true\)/);
  assert.deepEqual([...fn.matchAll(/\breturn (?!null;)([^;]+);/g)].map(match => match[1]), ["(int)$w['agent_id']"]);
});

test('the scheduler holds all other work before the busy filter and the schedule claim', () => {
  const gate = between(cron, '$queue = westy_queue_active($pdo);', '// Claim last_run_at');
  const skipped = "return ['ok' => false, 'reason' => 'skipped'];";
  const selected = [
    'if ($queue !== null) {',
    "if ($ctx['script']['language'] !== 'powershell') " + skipped,
    "$verifyAgent = westy_queue_print_verify_agent($pdo, $queue, (string)$ctx['script']['body']);",
    'if ($verifyAgent === null || !in_array($verifyAgent, $agents, true)) ' + skipped,
    '$agents = [$verifyAgent];',
    '}',
  ].join(' ');
  assert.ok(gate.replace(/\s+/g, ' ').includes(selected));
  assert.ok(cron.indexOf('schedule_runnable_agents($pdo, $agents') < cron.indexOf(gate));
  assert.match(gate, /\$agents = array_filter\(\$agents,[\s\S]+!repair_execution_schedule_busy\(\$pdo, \$id\)\);\s*if \(!\$agents\) return \['ok' => false, 'reason' => 'skipped'\]/);
});

test('mint and session-less receipt both check the actual payload and the one waiting agent', () => {
  const mint = between(jobs, 'if (!$customerExecution && in_array($execution', '$decision = mp_agent_job_decision');
  assert.match(mint, /\$queue = westy_queue_active\(\$pdo\)/);
  assert.match(mint, /&& !\(\$sessionless && \$execution\['kind'\] === 'schedule' && \$jobType === 'powershell'\s*&& westy_queue_print_verify_agent\(\$pdo, \$queue, \$payload\) === \$agentId/);
  assert.match(mint, /throw new RuntimeException\('A staff-selected Westy queue reserves automatic execution for this tenant\.'/);
  const approval = between(queue, 'function westy_queue_execution_approval(', '$i=westy_queue_item_for_session');
  assert.match(approval, /if \(\$sid && \(\$r\['owner_kind'\] \?\? ''\) === 'schedule' && westy_queue_active\(\$pdo\) !== null\) return false/);
  assert.match(approval, /if \(\$kind !== 'schedule'\) return \$queue === null/);
  assert.match(approval, /westy_queue_print_verify_agent\(\$pdo, \$queue, \(string\)\$job\['payload'\]\) === \(int\)\$r\['agent_id'\]/);
  assert.match(approval, /\$owner\[0\] === 'print' && \(\$queue === null \|\|[^\n]+\$queue\['active_item_id'\]/);
  assert.match(receipt, /!westy_queue_execution_approval\(\$pdo,\$r,\$job,\$printDeliveryAt\)\) return false/);
  assert.match(receipt, /\$ok=repair_execution_authorized\(\$pdo,\$r,\$job,\$agent\);/);
  assert.match(repair, /westy_queue_print_verify_agent\(\$pdo, westy_queue_active\(\$pdo\), null, \(int\)\$job\['id'\]\) === \(int\)\$w\['agent_id'\]/);
});
