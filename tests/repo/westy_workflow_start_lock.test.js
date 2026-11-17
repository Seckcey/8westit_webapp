'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const api = fs.readFileSync(path.join(root, 'portal/public/api/assistant_diag.php'), 'utf8');
const driver = fs.readFileSync(path.join(root, 'portal/lib/westy_diag_driver.php'), 'utf8');

test('initial session lock is acquired inside creation transaction and released on request shutdown', () => {
  const start = api.slice(api.indexOf("case 'start':"), api.indexOf("case 'poll':"));
  const transaction = start.slice(start.indexOf('$sid = mp_active_tenant_write'), start.indexOf('\n    });', start.indexOf('$sid = mp_active_tenant_write')));
  assert.match(transaction, /westy_diag_session_create[\s\S]*diag_lock\(\$pdo, 'session:' \. \$sid\)/);
  assert.match(transaction, /if \(\$newSessionLock === null\) throw/);
  assert.match(start, /register_shutdown_function[\s\S]*&\$newSessionLock[\s\S]*diag_unlock\(\$pdo, \$newSessionLock\)/);
  assert.match(api, /'start-agent:' \. \(int\)\(\$_POST\['agent_id'\]/);
});

test('real driver rechecks persisted active session after provider and ticket ownership work', () => {
  assert.match(driver, /function diag_session_matches_state[\s\S]*westy_diag_session_get[\s\S]*=== \$state[\s\S]*=== \$agentId/);
  assert.match(driver, /function diag_session_still_active[\s\S]*diag_session_matches_state\(\$pdo, \$tid, \$sid, \$agentId, 'active'\)/);
  const providerIndex = driver.indexOf("$r = ai_staff_complete($pdo,'planner'");
  assert.ok(providerIndex >= 0, 'planner uses the reserve/provider/settle seam');
  const afterProvider = driver.slice(providerIndex);
  assert.ok(afterProvider.indexOf('diag_session_still_active') < afterProvider.indexOf("if (!empty($t['done']))"));
  const finalOwnership = driver.slice(driver.indexOf('// A provider request can take seconds.'));
  assert.ok(finalOwnership.indexOf('diag_session_still_active') < finalOwnership.indexOf('westy_diag_probe_add'));
});

test('approval rechecks persisted awaiting state and computer after ownership refresh and before decision', () => {
  const approve = api.slice(api.indexOf("case 'approve':"), api.indexOf("case 'deny':"));
  const refresh = approve.indexOf('westy_workflow_can_work');
  const state = approve.indexOf("diag_session_matches_state($pdo, $tid, $sid, $agentId, 'awaiting_approval')");
  const decision = approve.indexOf('westy_diag_probe_decide');
  assert.ok(refresh >= 0 && state > refresh && decision > state);
});
