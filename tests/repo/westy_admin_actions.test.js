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
  function visit(dir) {
    for (const entry of fs.readdirSync(path.join(root,dir),{withFileTypes:true})) {
      const rel = dir + '/' + entry.name;
      if (entry.isDirectory()) { visit(rel); continue; }
      if (!entry.name.endsWith('.php') || entry.name === 'config.php') continue;
      const src = read(rel);
      if (rel !== 'portal/lib/automation_standing.php' && rel !== 'portal/public/automation_approvals.php') {
        assert.doesNotMatch(src, /\bautomation_standing_set_by_admin\s*\(/i, rel);
      }
      for (const match of src.matchAll(/\bwesty_admin_(action_run|chat_action)\s*\(/g)) {
        if (!/\bfunction\s+$/.test(src.slice(0,match.index))) uses.push([rel,match[1]]);
      }
    }
  }
  for (const dir of ['portal/lib','portal/public','portal/cron']) visit(dir);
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

test('each catalog fix shares one tenant override control and one auditable writer', () => {
  const page = read('portal/public/script_catalog.php');
  assert.match(page, /foreach \(westy_repair_recipes\(\) as \$rule => \$recipe\)/);
  assert.match(page, /isset\(\$recipeRules\[\$e0\['key'\]\]\)/);
  assert.match(page, /implode\(' and ', \$recipeRules\[\$e0\['key'\]\]\)/);
  assert.match(page, /csrf_check\(\);[\s\S]*?westy_recipe_override_by_admin\(db\(\), \(int\)\$user\['id'\]/);
  assert.match(read('portal/lib/westy_admin_actions.php'), /westy_recipe_override_write\(\$pdo, \$catalogKey, \$disabled, null, \(int\)ai_staff_current\(\)\['id'\]\)/);
});
