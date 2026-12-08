'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8').replace(/\r\n/g, '\n');
const fn = (source, name) => {
  const start = source.indexOf('function ' + name + '(');
  assert.ok(start >= 0, name);
  return source.slice(start, source.indexOf('\n}', start) + 2);
};
const execution = read('portal/lib/repair_execution.php');
const hold = /repair_execution_expired_hold\s*\(/;

test('staff and scheduled admission check the same expired-command hold', () => {
  assert.match(fn(execution, 'repair_execution_staff_assert_idle'), hold);
  assert.match(fn(execution, 'repair_execution_schedule_busy'), hold);
});

test('the hold uses an integer-bound UTC window and publishes its deadline', () => {
  assert.match(fn(execution, 'repair_execution_expired_hold'), /repair_execution_hold_days\(\)/);
  assert.match(execution, /COALESCE\(j\.finished_at,\s*r\.delivered_at,\s*j\.picked_at\)/i);
  assert.match(execution, />\s*UTC_TIMESTAMP\(\)\s*-\s*INTERVAL\s+\?\s+DAY/i);
  assert.match(execution, /bindValue\([^\n]*PDO::PARAM_INT/);
  assert.doesNotMatch(execution, /INTERVAL\s+\$\w+\s+DAY/i);
  assert.match(fn(execution, 'repair_execution_hold_notice'), /'releases_at'/);
  assert.match(read('portal/public/agent.php'), /data-utc="<\?= e\(\$holdNotice\['releases_at'\]\)/);
});

test('the tenant workflow tick audits lapses independently of settlement and execution switches', () => {
  const cron = read('portal/cron/westy_workflow.php');
  const settle = cron.indexOf('repair_settlement_tick($pdo)');
  const lapse = cron.indexOf('repair_execution_hold_lapse_tick($pdo)');
  assert.ok(settle >= 0 && lapse > settle && lapse < cron.indexOf('mp_hw_tick($pdo)'));
  assert.match(cron, /hold_lapsed=/);
  assert.doesNotMatch(fn(execution, 'repair_execution_hold_lapse_tick'), /repair_execution_required\(|is_enabled/);
  assert.match(read('portal/lib/audit_trail.php'), /'execution_hold_lapsed'\s*=>\s*'Hold ended: an earlier command had no result within the hold period'/);
});

test('schedules remove held devices before the coordination shortcut and claiming the slot', () => {
  const cron = read('portal/cron/script_dispatch.php');
  const check = cron.search(hold);
  const shortcut = cron.indexOf('!repair_execution_required(');
  assert.ok(check >= 0 && check < shortcut && shortcut < cron.indexOf('UPDATE script_schedules SET last_run_at'));
  assert.match(read('portal/lib/automation_dispatch.php'),
    /else\s*if\s*\(\$sessionId === null \|\| westy_autonomy_unattended\(\$pdo, \$sessionId\)\)\s*{\s*if \(repair_execution_expired_hold\(\$pdo, \(int\)\$al\['agent_id'\], \$sessionId\) !== null\)\s*{\s*return \['ok'=>false,'reason'=>'safety_blocked'\]/);
});

test('poll checks deferred shell work after expiry and before choosing a payload', () => {
  const poll = read('portal/public/api/jobs.php');
  const sweep = poll.indexOf('MP_SHORT_JOB_RUNNING_TIMEOUT_MINUTES');
  const defer = poll.indexOf('repair_execution_poll_deferred(');
  const choose = poll.indexOf('$candidate = $next; break;');
  assert.ok(sweep >= 0 && sweep < defer && defer < choose);
  assert.match(poll.slice(defer, choose), /\)\) continue;/);
  const deferred = fn(execution, 'repair_execution_poll_deferred');
  assert.match(deferred, /expires_at>UTC_TIMESTAMP\(\) FOR UPDATE/);
  assert.match(deferred, /repair_execution_legacy_background_job\([\s\S]*?repair_execution_expired_hold\(/);
  assert.match(deferred, /repair_execution_legacy_background_authorized\(/);
  assert.doesNotMatch(fn(execution, 'repair_execution_legacy_background_authorized'), /is_enabled\s*=/);
  assert.match(fn(execution, 'repair_execution_claim_scoped'), /repair_execution_background_receipt\(\$r\).*repair_execution_expired_hold\(/s);
  assert.match(read('portal/lib/audit_trail.php'), /'unattended_script_queued'\s*=>\s*'Queued an unattended script'/);
});

test('weekly plans wait before installing and keep the ring failure calculation independent', () => {
  const rollout = read('portal/cron/patch_rollout.php');
  const step = fn(rollout, 'patch_target_step');
  const pending = step.indexOf("if ($state === 'pending')");
  const online = step.indexOf('if (!rollout_online');
  const mint = step.indexOf('mp_job_insert(');
  const installing = step.indexOf("if ($state === 'installing')");
  const check = step.search(hold);
  assert.ok(pending >= 0 && pending < online && online < check && check < mint && mint < installing);
  assert.match(step.slice(online, mint), /\$expired = repair_execution_expired_hold\(\$pdo, \$aid, null, null, false\);\s*if \(\$expired !== null\) \{\s*\$hold = \['reason'=>'earlier_command', 'until'=>\$expired\['releases_at'\]\];\s*return;\s*\}/,
    'a held pending target returns before changing state or starting an install');
  assert.match(step.slice(online, mint), /if \(\$kbs \|\| \$apps \|\| !\$windowsKnown \|\| !\$appsKnown\)\s*\{\s*\$expired = repair_execution_expired_hold\(\$pdo, \$aid, null, null, false\);/);
  assert.equal((step.match(/\brepair_execution_expired_hold\s*\(/g) || []).length, 1);
  assert.ok(check < step.indexOf("SET state='verified'") && check < step.indexOf('rollout_install_failed('));
  assert.doesNotMatch(step.slice(installing), hold);

  const tick = fn(rollout, 'patch_rollout_tick');
  const stepped = tick.indexOf('patch_target_step(');
  const decide = tick.indexOf('patch_rollout_halt_verdict($byRing,');
  const halt = tick.indexOf("UPDATE patch_rollouts SET status='halted'");
  const advance = tick.indexOf('patch_ring_may_advance(');
  assert.ok(stepped >= 0 && stepped < decide && decide < halt && halt < advance);
  const tally = tick.slice(stepped, decide);
  assert.match(tally, /GROUP BY t\.ring,\s*t\.state/);
  assert.ok(tally.includes("$byRing[$r['ring']][$r['state']] = (int)$r['c'];"), 'pass each stored target state to the verdict');
  assert.doesNotMatch(tick.slice(stepped, halt), /['"]pending['"]/, 'the halt decision must not reclassify pending targets');
  const fenceReference = /repair_execution_|execution_held/;
  assert.doesNotMatch(tick.slice(stepped, advance), fenceReference);

  const verdict = fn(read('portal/lib/patch_schedule.php'), 'patch_rollout_halt_verdict');
  assert.doesNotMatch(verdict, fenceReference);
  assert.match(verdict, /\$failed\s*=\s*\$states\['failed'\]\s*\?\?\s*0;/);
  assert.match(verdict, /\$total\s*=\s*array_sum\(\$states\);/);
  assert.match(verdict, /\$runFailed\s*\+=\s*\$failed;/);
  assert.doesNotMatch(verdict, /\$(?:failed|runFailed)\s*\+?=[^;]*\[['"](?:pending|held)['"]\]/,
    'held targets belong only in the total, for both the ring and the run');
});

test('one hold message feeds the escaped device banner and plain-text plan progress', () => {
  const lib = path.join(__dirname, '../../portal/lib');
  const definitions = fs.readdirSync(lib).filter(f => f.endsWith('.php') && f !== 'config.php')
    .flatMap(f => [...read('portal/lib/' + f).matchAll(/const\s+REPAIR_EXECUTION_HELD_TEXT\s*=/g)]);
  assert.equal(definitions.length, 1);
  const device = read('portal/public/agent.php');
  assert.match(device, /repair_execution_hold_notice\(/);
  for (const field of ['text', 'since', 'job_id', 'path']) {
    assert.ok(device.includes("e(" + (field === 'job_id' ? '(string)' : '') + "$holdNotice['" + field + "'])"), field);
  }
  const plans = read('portal/public/patches.php');
  assert.match(plans, /p\.held\s*>\s*0/);
  assert.match(plans, /held: an earlier command expired with no result\. Open the computer to see how to release it\./);
  for (const source of [device, plans]) {
    assert.doesNotMatch(source, /innerHTML[^\n]*(?:[Hh]eld|holdNotice)|(?:[Hh]eld|holdNotice)[^\n]*innerHTML/);
  }
});

test('agent.php $render_flash closure does not capture $rotationNotice in its use list', () => {
  const device = read('portal/public/agent.php');
  const flashClosure = device.match(/\$render_flash\s*=\s*(?:static\s+)?function\s*\(([^)]*)\)\s*use\s*\(([^)]*)\)/);
  assert.ok(flashClosure, 'agent.php defines $render_flash with a parameter list and use list');
  assert.match(flashClosure[1], /\$rotationNotice\b/,
    '$render_flash accepts $rotationNotice as a parameter');
  assert.doesNotMatch(flashClosure[2], /\$rotationNotice\b/,
    '$render_flash must not capture $rotationNotice in its use list');
});
