'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const read = rel => fs.readFileSync(path.join(root, rel), 'utf8').replace(/\r\n/g, '\n');
const setupFile = 'portal/lib/westy_case_setup.php';
const repairFile = 'portal/lib/westy_repair.php';
const adminFile = 'portal/lib/westy_admin_actions.php';
const setup = read(setupFile);
const repair = read(repairFile);
const admin = read(adminFile);

function productionPhp(dir) {
  const files = [];
  for (const entry of fs.readdirSync(path.join(root, dir), {withFileTypes: true})) {
    if (/^(?:config\.php$|network_snmp|snmp_)/i.test(entry.name)) continue;
    const rel = dir + '/' + entry.name;
    if (entry.isDirectory()) files.push(...productionPhp(rel));
    else if (entry.isFile() && entry.name.endsWith('.php')) files.push(rel);
  }
  return files;
}

test('the empty repair choice is the sole application entry for case setup', () => {
  const calls = [];
  for (const file of ['portal/lib','portal/public','portal/cron'].flatMap(productionPhp)) {
    const src = read(file).replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
    for (const m of src.matchAll(/\b(westy_case_setup_before_repair|WestyCaseSetup::(?:run|plan)|westy_admin_save_setting)\b/g)) {
      if (!/\bfunction\s+$/.test(src.slice(0, m.index))) calls.push([file, m[1]]);
    }
  }
  assert.deepEqual(calls.sort(), [
    [repairFile,'westy_case_setup_before_repair'], [setupFile,'WestyCaseSetup::run'],
    [adminFile,'westy_admin_save_setting'], [setupFile,'westy_admin_save_setting'],
  ].sort());
  assert.match(repair, /\$choices=westy_repair_choices\(\$pdo,\$w\);\s*if \(!\$choices\) \{\s*require_once __DIR__\.'\/westy_case_setup.php';\s*return westy_case_setup_before_repair\(\$pdo, \$session, \$w\);\s*\}/);
  assert.match(setup, /function westy_case_setup_before_repair\(PDO \$pdo, array \$session, array \$workflow\)/);
});

test('the closed step map uses the settings catalog and its existing writer only', () => {
  const actions = [...setup.matchAll(/self::(\w+)\s*=>\s*'(\w+)'/g)].map(m => m.slice(1,3));
  assert.deepEqual(actions, [['Import','catalog_import'],['Create','automation_create'],['Enable','automation_enable'],['Monitor','policy_monitor_add']]);
  const executors = ['westy_admin_import','westy_admin_save_rule','westy_admin_enable','westy_admin_monitor'];
  for (const [i,[,key]] of actions.entries()) {
    assert.match(admin, new RegExp("'" + key + "'=>\\[[^\\n]*'" + executors[i] + "'"));
  }
  assert.match(setup, /\$action = westy_admin_actions\(\)\[\$step->action\(\)\]/);
  assert.match(setup, /\$args = \$action\['validator'\]\(\$next\['args'\], true\)[\s\S]*?westy_admin_context\(\$pdo, \$action\['key'\], \$args, \$discovered\)[\s\S]*?westy_admin_save_setting\(/);
  assert.doesNotMatch(setup, /automation_approval_(?:record|guarded)\w*|automation_approval_decisions|automation_standing_set\w*|policy_admin_(?:assign|create)\w*|\b(?:DELETE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|REPLACE\s+INTO)\b/i);
  assert.doesNotMatch(setup, /\b(?:westy_admin_(?:chat|import|save_rule|enable|monitor|disable|recipe)|automation_(?:save|set_enabled|enable_locked)|schedule_\w+|script_import\w*|policy_admin_\w+|call_user_func\w*|eval)\s*\(|\['executor'\]\s*\(/);
  const includes = [...setup.matchAll(/require_once\s+__DIR__\.'\/([^']+)'/g)].map(m => m[1]);
  assert.deepEqual(includes, ['westy_admin_actions.php','ai_staff.php','policy_admin.php','westy_case_log.php','westy_routes.php']);
});

test('setup enforces the same recipe capability predicates as repair authority', () => {
  const authority = repair.slice(repair.indexOf('function westy_repair_authority'), repair.indexOf('function ',repair.indexOf('function westy_repair_authority') + 9));
  const a = authority.replace(/\s+/g,'').replaceAll("$recipe['catalog_key']", '$key');
  const s = setup.slice(setup.indexOf('private static function authority'), setup.indexOf('private static function verifyCoverage')).replace(/\s+/g,'');
  const keys = src => [...src.matchAll(/westy_policy_allows\(\$pdo,'([^']+)'\)/g)].map(m => m[1]);
  assert.deepEqual(keys(s), keys(a));
  assert.match(a, /\$service=mp_catalog_restart_service_name\(\$key\)/);
  for (const src of [a.replaceAll('$service!==null', 'mp_catalog_restart_service_name($key)!==null'), s]) {
    assert.match(src, /\$key==='maint_clear_temp'&&\(?\!westy_policy_allows\(\$pdo,'temporary_cleanup'\)/);
    assert.match(src, /in_array\(\$key,\['fix_restart_spooler','maint_clear_print_queue'\],true\)&&!westy_policy_allows\(\$pdo,'print_repair'\)/);
    assert.match(src, /\(mp_catalog_restart_service_name\(\$key\)!==null\|\|\$key==='sec_defender_update_sigs'\)&&!westy_policy_allows\(\$pdo,'low_risk_actions'\)/);
  }
});
