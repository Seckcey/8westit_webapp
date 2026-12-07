'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname, '../../portal', file), 'utf8');

test('only sessionless v2 presence refusals use the offline counter', () => {
  const dispatch = read('lib/automation_dispatch.php');
  const refusal = `if (empty($eligible['ok'])) {
    if ($sessionId === null && in_array($eligible['reason_code'], ['endpoint_offline', 'endpoint_stale'], true)) {
      return ['ok' => false, 'reason' => 'offline'];
    }
    return ['ok' => false, 'reason' => 'safety_blocked'];
  }`;
  assert.ok(dispatch.replace(/\s+/g, '').includes(refusal.replace(/\s+/g, '')));
  assert.equal((dispatch.match(/'reason'\s*=>\s*'offline'/g) || []).length, 1);
  const cron = read('cron/automation_run.php');
  assert.match(cron, /\$counts\s*=\s*\[[^\]]*'offline'\s*=>\s*0/);
  assert.match(cron, /\$k\s*===\s*'safety_blocked'[^;]*\$counts\['offline'\]\s*>\s*0/);
});

test('the case outcome report retains its existing refusal buckets', () => {
  const report = read('lib/westy_outcome_report.php');
  const reasons = report.match(/in_array\(\$m\[3\],\s*\[([^\]]+)\],\s*true\)\s*\?\s*\$m\[3\]\s*:\s*'other'/);
  assert.ok(reasons);
  assert.deepEqual(Array.from(reasons[1].matchAll(/'([^']+)'/g), match => match[1]), [
    'approval_blocked', 'stale', 'missing_reference', 'storage_unavailable', 'malformed',
    'safety_blocked', 'westy_only', 'skipped', 'internal_error',
  ]);
});

test('the workflow minute line reports held, unbound and expired counts in order', () => {
  const cron = read('cron/westy_workflow.php');
  const fields = Array.from(cron.matchAll(/' (takeback_\w+|resume_expired)='\s*\.\s*\$takeback\['(\w+)'\]/g),
    match => [match[1], match[2]]);
  assert.deepEqual(fields.slice(-4), [
    ['takeback_waiting', 'waiting'], ['takeback_held', 'held'],
    ['takeback_unbound', 'unbound'], ['resume_expired', 'expired'],
  ]);
  assert.match(cron, /\$takeback\['expired'\]\s*\.\s*' tenants='/);
});

test('the unbound-grant diagnostic uses a durable tenant-scoped first sight', () => {
  const tick = read('lib/westy_workflow_continuation.php').split('function westy_continuation_tick(')[1];
  assert.match(tick, /catch\s*\(WestyTakebackUnbound\)\s*\{[^}]*westy_takeback_unbound_seen\(\$pdo,\s*\$id\)/);
  const seen = read('lib/westy_takeback.php').split('function westy_takeback_unbound_seen(')[1]?.split('\n}')[0];
  assert.ok(seen);
  assert.match(seen, /mp_active_tenant_write\(/);
  assert.match(seen, /->prepare\(\s*"SELECT [^"]*FROM audit_log WHERE tenant_id=\? AND action='westy_takeback_unbound' AND detail=\?/);
  assert.match(seen, /mp_audit_write\([^)]*'westy_takeback_unbound'/);
});
