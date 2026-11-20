'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8').replace(/\r\n/g, '\n');

test('Westy settings code cannot record or perform a guarded approval', () => {
  // Existing page libraries retain their own human approval paths. Inspect only our own code
  // and new literal includes it adds, never the implementation of an existing dependency.
  const existing = new Set(['ai_staff.php','policy_admin.php','automation.php','automation_approval.php',
    'repair_recipes.php','westy_capability_policy.php']);
  const visited = new Set();
  function check(name) {
    if (visited.has(name)) return;
    visited.add(name);
    const src = read('portal/lib/' + name);
    assert.doesNotMatch(src, /automation_approval_(?:record|guarded(?:_locked)?)\s*\(|automation_standing_set_by_admin\s*\(|automation_approval_decisions/i, name);
    // PR 1 turns items off through these two literal calls. Enables must go through the locked page writers.
    const withoutOff = src.replace(/\b(?:automation|schedule)_set_enabled\s*\(\s*\$id\s*,\s*false\s*\)/gi, '');
    assert.doesNotMatch(withoutOff, /\b(?:mp_set_row_enabled|(?:automation|schedule)_set_enabled)\s*\(/i, name);
    // Find PHP keywords outside strings and comments, then check the literal path in the original.
    const code = src.replace(/'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, m => ' '.repeat(m.length));
    for (const token of code.matchAll(/\b(?:require|include)(?:_once)?\b/g)) {
      const include = /^(?:require|include)(?:_once)?\s+__DIR__\s*\.\s*['"]\/([a-z0-9_]+\.php)['"]\s*;/.exec(src.slice(token.index));
      assert.ok(include, 'Review the dependency loaded by ' + name);
      if (!existing.has(include[1])) check(include[1]);
    }
  }
  check('westy_admin_actions.php');
  check('westy_admin_chat.php');
  assert.doesNotMatch(read('portal/lib/automation_standing.php'), /automation_approval_record\s*\(|automation_approval_decisions/i);
});

test('only the confirmed chat path calls the settings runner', () => {
  const uses = [];
  const lockedCalls = [];
  const owningCalls = [];
  function visit(dir) {
    for (const entry of fs.readdirSync(path.join(root,dir),{withFileTypes:true})) {
      const rel = dir + '/' + entry.name;
      if (entry.isDirectory()) { visit(rel); continue; }
      if (!entry.name.endsWith('.php') || entry.name === 'config.php') continue;
      const src = read(rel);
      const code = src.replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
      if (/^westy(?:_|\.)/.test(entry.name)) {
        assert.doesNotMatch(src, /automation_approval_(?:record|guarded(?:_locked)?)\s*\(|automation_standing_set_by_admin\s*\(|automation_approval_decisions/i, rel);
        const allowedOff = rel === 'portal/lib/westy_admin_actions.php'
          ? code.replace(/\b(?:automation|schedule)_set_enabled\(\$id, false\)/g, '') : code;
        assert.doesNotMatch(allowedOff, /\b(?:mp_set_row_enabled|(?:automation|schedule)_set_enabled)\s*\(|UPDATE\s+(?:automations|script_schedules)\s+SET\s+is_enabled\s*=/i, rel);
      }
      // SNMP is outside the scope of the new locked-call scan for enable writers.
      if (!/^(?:network_snmp|snmp_)/.test(entry.name)) {
        for (const match of code.matchAll(/\b(automation_approval_guarded_locked|(?:automation|schedule)_(?:enable_locked|apply_toggle))\s*\(/gi)) {
          const before = code.slice(0, match.index);
          if (/\bfunction\s+$/.test(before)) continue;
          const owner = [...before.matchAll(/\bfunction\s+(\w+)\s*\(/g)].at(-1)?.[1];
          lockedCalls.push([rel, owner, match[1]]);
        }
      }
      for (const match of code.matchAll(/\bautomation_approval_guarded\s*\(/g)) {
        if (!/\bfunction\s+$/.test(code.slice(0, match.index))) owningCalls.push(rel);
      }
      if (rel !== 'portal/lib/automation_standing.php' && rel !== 'portal/public/automation_approvals.php') {
        assert.doesNotMatch(src, /\bautomation_standing_set_by_admin\s*\(/i, rel);
      }
      for (const match of src.matchAll(/\bwesty_admin_(action_run|chat_action)\s*\(/g)) {
        if (!/\bfunction\s+$/.test(src.slice(0,match.index))) uses.push([rel,match[1]]);
      }
    }
  }
  for (const dir of ['portal/lib','portal/public','portal/cron']) visit(dir);
  assert.deepEqual(owningCalls.sort(), ['portal/cron/script_dispatch.php','portal/lib/automation.php',
    'portal/lib/automation_dispatch.php','portal/lib/scripts.php']);
  for (const file of ['portal/cron/script_dispatch.php','portal/lib/automation_dispatch.php']) {
    assert.match(read(file), /automation_approval_guarded\('[^']+', [^\n]+static function[\s\S]*?^\s*\}, true\);/m, file);
  }
  assert.deepEqual(lockedCalls.sort(), [
    ['portal/lib/automation.php','automation_apply_toggle','automation_approval_guarded_locked'],
    ['portal/lib/automation.php','automation_enable_locked','automation_apply_toggle'],
    ['portal/lib/automation.php','automation_set_enabled','automation_apply_toggle'],
    ['portal/lib/automation_approval.php','automation_approval_guarded','automation_approval_guarded_locked'],
    ['portal/lib/scripts.php','schedule_apply_toggle','automation_approval_guarded_locked'],
    ['portal/lib/scripts.php','schedule_enable_locked','schedule_apply_toggle'],
    ['portal/lib/scripts.php','schedule_set_enabled','schedule_apply_toggle'],
    ['portal/lib/westy_admin_actions.php','westy_admin_enable','automation_enable_locked'],
    ['portal/lib/westy_admin_actions.php','westy_admin_enable','schedule_enable_locked'],
  ]);
  assert.deepEqual(uses.sort(), [
    ['portal/lib/westy_admin_chat.php','action_run'], ['portal/public/api/assistant_chat.php','chat_action'],
  ]);
  const ep = read('portal/public/api/assistant_chat.php');
  const call = ep.indexOf('westy_admin_chat_action(db(), $user, $typedMessage,');
  assert.ok(call > ep.indexOf('csrf_check();') && call > ep.indexOf('ai_provider_complete($sys, $userTurn'));
  assert.match(ep, /if \(!\$chatRateAvailable\(\)\) return [^\n]+rate_limit[\s\S]*?ai_provider_complete\(\$system, \$typed, \$schema, \$selection\)[\s\S]*?settings_confirmation msg_len=/);
  assert.doesNotMatch(read('portal/public/api/assistant_apply.php'), /westy_admin_action/);
  const bubble = read('portal/public/assets/js/westy.js');
  assert.match(read('portal/lib/westy.php'), /<textarea\s+id="westy-input"[^>]*><\/textarea>/);
  assert.match(bubble, /function retryAfterUncertainReply\(\)[^}]*body\.set\('settings_suggest_only', '1'\)/);
  assert.match(bubble, /res\.j === null\) retryAfterUncertainReply\(\)/);
  assert.match(bubble, /\.catch\(function \(\) \{\s*if \(attempts < 2\) \{ retryAfterUncertainReply\(\)/);
});

test('settings acquire staff and cap locks before revalidating a target and recording the change', () => {
  const src = read('portal/lib/westy_admin_actions.php');
  function ordered(body, fragments) {
    let cursor = -1;
    for (const fragment of fragments) {
      const next = body.indexOf(fragment, cursor + 1);
      assert.ok(next > cursor, 'Missing or misplaced ' + fragment);
      cursor = next;
    }
  }
  const runner = src.slice(src.indexOf('function westy_admin_action_run('), src.indexOf('function westy_admin_catalog_index('));
  ordered(runner, ['csrf_check()', 'westy_admin_context($pdo, $key, $args)', 'mp_active_tenant_write(',
    'SELECT id FROM users', 'if (!$user) throw', "if ($action['class'] === 'A0') return $action['executor']($pdo, $key)",
    'westy_stop_config()', 'westy_intake_state($pdo, true)', 'westy_admin_require_staff(',
    'westy_admin_context($pdo, $key, $args, $discovered)', 'ai_staff_scope(', "$action['executor']($pdo, $key, $args, $ctx)",
    'ai_staff_action(', 'mp_audit_write(']);
  const staff = src.slice(src.indexOf('function westy_admin_require_staff('), src.indexOf('function westy_admin_action_run('));
  ordered(staff, ['westy_admin_check_client_stops($pdo, $clients, true)', 'ai_staff_sponsor_now($pdo)',
    "ai_staff_member($pdo, 'l1_tech', true)", 'ai_staff_caps($pdo, true)', 'SELECT COUNT(*) FROM ai_actions']);
});

test('each catalog fix shares one tenant override control and one auditable writer', () => {
  const page = read('portal/public/script_catalog.php');
  assert.match(page, /foreach \(westy_repair_recipes\(\) as \$rule => \$recipe\)/);
  assert.match(page, /isset\(\$recipeRules\[\$e0\['key'\]\]\)/);
  assert.match(page, /implode\(' and ', \$recipeRules\[\$e0\['key'\]\]\)/);
  assert.match(page, /csrf_check\(\);[\s\S]*?westy_recipe_override_by_admin\(db\(\), \(int\)\$user\['id'\]/);
  assert.match(read('portal/lib/westy_admin_actions.php'), /westy_recipe_override_write\(\$pdo, \$catalogKey, \$disabled, null, \(int\)ai_staff_current\(\)\['id'\]\)/);
});
