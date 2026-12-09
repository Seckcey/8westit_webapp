const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const read = name => fs.readFileSync(path.join(REPO_ROOT, 'portal/lib', name + '.php'), 'utf8').replace(/\r\n/g, '\n');
function phpFunction(lib, name) {
  const match = read(lib).match(new RegExp('^function ' + name + '\\([^]*?\\n}', 'm'));
  assert.ok(match, name);
  return match[0];
}
const bodies = require('./repair_compact_os_catalog');
test('CompactOS runs one literal command', () => {
  for (const [key, mode] of [['fix_compact_os', 'always'], ['undo_compact_os', 'never'], ['diag_compact_os_due', null]]) {
    const script = bodies[key];
    assert.doesNotMatch(script, /[^\t\n\x20-\x7e]|\?\?|\?\./);
    assert.ok(Buffer.byteLength(script.replace(/\n/g, '\r\n')) <= 32768, key + ' fits the CRLF transport limit');
    assert.doesNotMatch(script, /\s\/c\b|\/s:|\.To(?:Lower|Upper)\(|\.(?:Caption|Description)\b|(?:=|&)\s*[^\n]*compact\.exe\s+\/CompactOS:query/i);
    if (mode) {
      assert.equal((script.match(/C:\\Windows\\System32\\compact\.exe/gi) || []).length, 1, key);
      assert.deepEqual(script.match(/\/CompactOS:\w+/gi), ['/CompactOS:' + mode]);
    } else assert.doesNotMatch(script, /\bStart-Process\b|\\compact\.exe|^\s*(?:Set|Remove|New|Add|Clear)-Item\b/im);
  }
});
test('compact_os is on by default and undo is outside the allow list', () => {
  assert.match(phpFunction('westy_capability_policy', 'westy_policy_later_capabilities'), /'compact_os'/);
  assert.doesNotMatch(phpFunction('westy_capability_policy', 'westy_policy_default_off'), /'compact_os'/);
  assert.match(read('westy_recipe_allow'), /const WESTY_ALLOW_RECIPES\s*=\s*\[\s*'maint_clear_temp',\s*'fix_compact_os'\s*,?\s*\]/);
});
test('CompactOS gates are in the authority path', () => {
  const authority = phpFunction('westy_repair', 'westy_repair_authority');
  const block = key => authority.match(new RegExp("if\\s*\\(\\$recipe\\['catalog_key'\\]\\s*===\\s*'" + key + "'\\)\\s*\\{([\\s\\S]*?)\\n    }"))?.[1] || '';
  for (const helper of ['westy_temp_cleanup_tried', 'westy_compact_prior_run', 'westy_repair_local_window']) {
    assert.ok(block('fix_compact_os').includes(helper + '('), helper);
  }
  for (const key of ['fix_component_cleanup_low_disk', 'fix_restart_overdue']) {
    assert.ok(block(key).includes('westy_compact_in_flight('), key);
  }
  assert.match(phpFunction('repair_recipes', 'westy_repair_sample_healthy'), /compact_os_due[^\n]*(?:===\s*0\b|===\s*'0')/);
});
test('new helpers carry the tenant', () => {
  for (const [lib, name] of [
    ['westy_recipe_allow', 'westy_recipe_allow_decision'], ['westy_recipe_allow', 'westy_recipe_allow_cancel_queued'],
    ['westy_repair', 'westy_compact_prior_run'], ['westy_repair', 'westy_compact_in_flight'],
    ['repair_recipes', 'westy_temp_cleanup_tried'], ['westy_repair', 'westy_compact_recovery_evidence'],
    ['westy_repair', 'westy_repair_local_window'], ['westy_repair', 'westy_compact_disk_alert_open'], ['westy_repair', 'westy_compact_undo_note'],
  ]) {
    const code = phpFunction(lib, name);
    assert.ok(/\btenant_id\b/i.test(code) && /\btenant_require\(/.test(code), name + ' scopes its evidence');
    assert.doesNotMatch(code, /tenant_prepare\s*\([^;]*\bFROM agents\b(?:(?!\bJOIN\b)[^;])*;/i);
  }
});
