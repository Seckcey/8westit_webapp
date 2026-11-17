'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = p => fs.readFileSync(path.join(root, p), 'utf8');

test('S0 all staff execution checkpoints use the same decision', () => {
  const decision = read('portal/lib/westy_autonomy.php');
  assert.match(decision, /function westy_autonomy_decision\(/);
  assert.match(read('portal/lib/westy_diag_driver.php'), /\$gate=westy_autonomy_gate\(/);
  const alert = read('portal/lib/endpoint_terminal_alert.php');
  assert.match(alert, /return westy_autonomy_gate\([\s\S]*?==='run'/);
  const reserve = alert.slice(alert.indexOf('function endpoint_terminal_alert_reserve('));
  assert.ok(reserve.indexOf('!endpoint_terminal_alert_automatic(') < reserve.indexOf("if(($probe['terminal_review_json']??null)===null)return false"));
  for (const p of ['endpoint_terminal.php', 'repair_execution.php', 'westy_queue_policy.php'])
    assert.match(read('portal/lib/' + p), /endpoint_terminal_alert_automatic\(/, p);
  assert.doesNotMatch(read('portal/lib/repair_execution.php'), /elseif[^\n]*westy_workflow_probe_gate/);
  assert.match(alert, /catch\(Throwable\)\{return false;\}/);
});

test('S0 reviewer cannot independently grant staff automation; other products stay scoped', () => {
  for (const name of fs.readdirSync(path.join(root, 'portal/lib')).filter(n => n.endsWith('.php'))) {
    let source = read('portal/lib/' + name);
    // Explicit S0 exclusions: customer/Companion and desktop control retain their own policy.
    if (name === 'endpoint_terminal.php') source = source.slice(0, source.indexOf("if(!endpoint_shell_preference($pdo,$row,json_decode($row['actor_scope_json'],true)))return true;"));
    if (name === 'desktop_control_v2.php' || name === 'westy_autonomy.php') continue;
    assert.doesNotMatch(source, /\['decision'\]\s*===\s*'ordinary'/, name);
  }
});

test('S0 actor passes one JSON data envelope and preserves exact scripts', () => {
  const source = read('portal/lib/westy_diag_driver.php');
  assert.doesNotMatch(source, /\$turn\s*\.=|westy_diag_user_turn\(/);
  assert.match(source, /westy_autonomy_actor_turn\(/);
  assert.doesNotMatch(read('portal/lib/westy_diag.php'), /\$script\s*=.*trim\(\$script\)/);
  assert.match(read('portal/lib/westy_untrusted.php'), /WESTY_UNTRUSTED_TOTAL_BYTES=12000/);
});

test('S0 no AI isolation invocation and no missing CI test registration', () => {
  for (const name of fs.readdirSync(path.join(root, 'portal/lib')).filter(n => /^(westy_|ai(?:_|\.)|endpoint_terminal_alert)/.test(n)))
    assert.doesNotMatch(read('portal/lib/' + name), /\bhost_isolate\b|\btool_invoke\s*\(/i, name);
  const ci = read('.github/workflows/ci.yml');
  for (const name of ['westy_autonomy_test', 'westy_autonomy_policy_test', 'westy_autonomy_mysql_test']) assert.ok(ci.includes(name), name);
});
