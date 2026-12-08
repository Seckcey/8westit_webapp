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
const recipes = read('portal/lib/repair_recipes.php');
const between = (source, first, next) => {
  const start = source.indexOf(first);
  const end = source.indexOf(next, start + first.length);
  assert.ok(start >= 0 && end > start, first);
  return source.slice(start, end);
};

const fn = between(queue, 'function westy_queue_print_verify_agent(', 'function westy_queue_policy_hash(');
const tick = between(queue, '// This item is already observing.', 'if (time()-strtotime');
const gate = between(cron, '$queue = westy_queue_active($pdo);', '// Claim last_run_at');
const mint = between(jobs, '$sessionless = empty(', '$decision = mp_agent_job_decision');
const approval = between(queue, 'function westy_queue_execution_approval(', '$i=westy_queue_item_for_session');
const tokenMint = between(receipt, '// The mint selected the case computer', '$snapshot=');

function assertLiterals(site, source, expected) {
  // Consume comments and quoted strings as whole tokens, including multiline SQL and escaped quotes.
  const tokens = /'((?:\\[\s\S]|[^'\\])*)'|"((?:\\[\s\S]|[^"\\])*)"|(?:\/\/|#(?!\[))[^\n]*|\/\*[\s\S]*?\*\//g;
  const literals = new Set();
  for (const match of source.matchAll(tokens)) {
    const value = match[1] ?? match[2];
    if (value !== undefined) literals.add(value);
  }
  assert.deepEqual([...literals].sort(), expected, site);
}

test('the print wait predicate, tick, gates and token mint use only their listed PHP string literals', () => {
  assertLiterals('wait predicate', fn, [
    '', '/repair_recipes.php', '/script_catalog.php', '/westy_diag_driver.php', '/westy_stop.php', '42S02', '42S22',
    `SELECT j.id, j.payload, j.finished_at, ex.script_sha256, ex.delivered_at, ar.automation_id
            FROM automation_runs ar JOIN jobs j ON j.id=ar.job_id AND j.agent_id=ar.agent_id
            JOIN repair_executions ex ON ex.job_id=j.id AND ex.agent_id=j.agent_id AND ex.subject_id=ar.automation_id
            WHERE ex.tenant_id=? AND ex.session_id=? AND ex.owner_kind='automation'
                AND ex.delivered_at IS NOT NULL AND ex.refused_at IS NULL AND j.finished_at>=ex.delivered_at
                AND ar.id=? AND ar.alert_id=? AND ar.agent_id=? AND j.job_type='powershell' AND j.status='done' AND j.exit_code=0`,
    `SELECT w.*, i.rule_key FROM westy_alert_queue_items i
            JOIN westy_diag_sessions s ON s.tenant_id=i.tenant_id AND s.id=i.session_id AND s.agent_id=i.agent_id
            JOIN westy_alert_workflows w ON w.tenant_id=i.tenant_id AND w.id=s.workflow_key AND w.session_id=s.id
                AND w.alert_id=i.alert_id AND w.agent_id=i.agent_id AND w.customer_id=i.customer_id
            WHERE i.tenant_id=? AND i.queue_id=? AND i.id=? AND i.status='active'
                AND s.status='active' AND w.remote_state='working' AND w.pending_payload IS NULL`,
    'action_class', 'active_item_id', 'active_tenant', 'agent_id', 'alert_id', 'auto', 'automation_id', 'automation_run_id', 'automations', 'body',
    'check', 'delivered_at', 'dispatched', 'finished_at', 'fix', 'fix_compact_os', 'id', 'key', 'level', 'max_gap_seconds', 'no such column',
    'no such table', 'observing', 'off', 'payload', 'rule_key', 'running', 'script_id', 'script_sha256', 'scripts', 'self_heal',
    'session_id', 'sha256', 'sqlite', 'state', 'status', 'verification_timeout_min',
  ]);
  assertLiterals('queue tick', tick, ['', '/repair_recipes.php', 'agent_id', 'rule_key']);
  assertLiterals('scheduler', gate, ['body', 'language', 'ok', 'powershell', 'reason', 'script', 'skipped']);
  assertLiterals('job mint', mint, [
    '', 'A staff-selected Westy queue reserves automatic execution for this tenant.',
    'automation', 'cmd', 'kind', 'powershell', 'schedule', 'session_id', 'westy',
  ]);
  assertLiterals('execution approval', approval, [
    '', ':', 'active_item_id', 'agent_id', 'automation', 'job_type', 'owner_kind', 'owner_token', 'payload',
    'powershell', 'print', 'schedule', 'session_id', 'subject_id', 'wait', 'westy',
  ]);
  assertLiterals('receipt token mint', tokenMint, [':', 'active_item_id', 'print:', 'schedule', 'wait:']);
});

test('the wait and tick select only an exact rule and its two catalog bodies from the closed map', () => {
  const map = between(recipes, 'function westy_repair_evidence_checks()', '\n}');
  assert.equal(map.replace(/\s+/g, ' '), "function westy_repair_evidence_checks(): array { return [ "
    + "'custom_print_jobs_stuck:Spooler' => ['check' => 'diag_print_jobs_stuck', 'fix' => 'maint_clear_print_queue'], "
    + "'custom_restart_overdue_days:Windows' => ['check' => 'diag_restart_overdue', 'fix' => 'fix_restart_overdue'], "
    + "'custom_compact_os_due:C:' => ['check' => 'diag_compact_os_due', 'fix' => 'fix_compact_os'], "
    + "'custom_component_cleanup_due:C:' => ['check' => 'diag_system_drive_cleanup_due', 'fix' => 'fix_component_cleanup_low_disk'], ];");
  for (const part of [fn, tick, gate, mint, approval, tokenMint]) {
    assert.doesNotMatch(part, /\$catalog\s*\[\s*['"]/);
  }
  assert.match(fn, /\$evidence = westy_repair_evidence_checks\(\)\[\$w\['rule_key'\] \?\? ''\] \?\? null;\s*if \(\$evidence === null\) return null;/);
  assert.match(fn, /!hash_equals\(\$catalog\[\$evidence\['check'\]\]\['body'\], \$scheduleBody\)/);
  assert.match(fn, /\$clear = \$catalog\[\$evidence\['fix'\]\]/);
  assert.match(fn, /!hash_equals\(\$clear\['body'\], \$fix\['payload'\]\)/);
  const eligible = between(fn, 'function westy_queue_print_verify_agent(', 'catch (PDOException');
  for (const part of [eligible, tick, gate, mint, approval]) {
    assert.doesNotMatch(part, /\b(?:preg_match|str_starts_with|str_contains|stripos|strpos|fnmatch|LIKE|REGEXP)\b/i);
  }
  assert.doesNotMatch(eligible, /\bin_array\b/);
  assert.match(fn, /westy_repair_current_attempt\(\$pdo, \$w, true\)/);
  assert.match(fn, /westy_queue_session_can_dispatch\(\$pdo, \$sid, true, true\)/);
  assert.deepEqual([...fn.matchAll(/\breturn (?!null;)([^;]+);/g)].map(match => match[1]), ["(int)$w['agent_id']"]);
  assert.match(tick, /if \(isset\(westy_repair_evidence_checks\(\)\[\$item\['rule_key'\] \?\? ''\]\) && mp_active_tenant_write\([\s\S]+?westy_queue_print_verify_agent\(\$pdo,westy_queue_active\(\$pdo\),null\) === \(int\)\$item\['agent_id'\]\)\) return;/);
});

test('only the waiting case computer is removed from a non-check schedule before the busy filter and claim', () => {
  const selected = [
    'if ($queue !== null) {',
    '$caseAgent = westy_queue_print_verify_agent($pdo, $queue, null);',
    "if ($caseAgent === null) return ['ok' => false, 'reason' => 'skipped'];",
    "if (in_array($caseAgent, $agents, true) && ($ctx['script']['language'] !== 'powershell'",
    "|| westy_queue_print_verify_agent($pdo, $queue, (string)$ctx['script']['body']) !== $caseAgent)) {",
    '$agents = array_diff($agents, [$caseAgent]);',
    '} }',
  ].join(' ');
  assert.ok(gate.replace(/\s+/g, ' ').includes(selected));
  assert.ok(cron.indexOf('schedule_runnable_agents($pdo, $agents') < cron.indexOf(gate));
  assert.match(gate, /\$agents = array_filter\(\$agents,[\s\S]+!repair_execution_schedule_busy\(\$pdo, \$id\)\);\s*if \(!\$agents\) return \['ok' => false, 'reason' => 'skipped'\]/);
});

test('mint and delivery keep a schedule on its permitted computer and original active item', () => {
  assert.match(mint, /\$queue = westy_queue_active\(\$pdo\)/);
  assert.match(mint, /if \(\$sessionless && \$execution\['kind'\] === 'schedule' && in_array\(\$jobType, \['powershell','cmd'\], true\)\) \{\s*\$caseAgent = westy_queue_print_verify_agent\(\$pdo, \$queue, null\)/);
  assert.match(mint, /if \(\$caseAgent === null \|\| \(\$agentId === \$caseAgent && \(\$jobType !== 'powershell'\s*\|\| westy_queue_print_verify_agent\(\$pdo, \$queue, \$payload\) !== \$agentId\)\)\)/);
  assert.match(mint, /throw new RuntimeException\('A staff-selected Westy queue reserves automatic execution for this tenant\.'/);
  assert.match(jobs, /\$caseAgent !== null \|\| repair_execution_required\(\$pdo,\$agentId\)/);
  assert.match(tokenMint, /\$prefix = \$caseAgent !== null && \$agentId !== \$caseAgent \? 'wait:' : 'print:';\s*\$ownerToken = \$prefix\.\(int\)\(\$queue\['active_item_id'\] \?\? 0\)\.':'\.bin2hex\(random_bytes\(20\)\)/);
  assert.match(approval, /if \(\$sid && \(\$r\['owner_kind'\] \?\? ''\) === 'schedule' && westy_queue_active\(\$pdo\) !== null\) return false/);
  assert.match(approval, /if \(\$kind !== 'schedule'\) return \$queue === null/);
  assert.match(approval, /westy_queue_print_verify_agent\(\$pdo, \$queue, \(string\)\$job\['payload'\]\) === \(int\)\$r\['agent_id'\]/);
  assert.match(approval, /if \(\$queue === null\) return \$owner\[0\] !== 'print';/);
  assert.match(approval, /if \(in_array\(\$owner\[0\], \['print','wait'\], true\) && \(\$owner\[1\] \?\? ''\) !== \(string\)\(\$queue\['active_item_id'\] \?\? ''\)\) return false;/);
  assert.match(approval, /if \(\$owner\[0\] === 'wait'\) \{\s*\$caseAgent = westy_queue_print_verify_agent\(\$pdo, \$queue, null\);\s*return \$caseAgent !== null && \$caseAgent !== \(int\)\$r\['agent_id'\];/);
  assert.match(receipt, /!westy_queue_execution_approval\(\$pdo,\$r,\$job,\$printDeliveryAt\)\) return false/);
  assert.match(receipt, /\$ok=repair_execution_authorized\(\$pdo,\$r,\$job,\$agent\);/);
  assert.match(repair, /westy_queue_print_verify_agent\(\$pdo, westy_queue_active\(\$pdo\), null, \(int\)\$job\['id'\]\) === \(int\)\$w\['agent_id'\]/);
});
