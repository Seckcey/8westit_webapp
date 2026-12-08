const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const read = name => fs.readFileSync(path.join(__dirname, '../../portal/lib', name + '.php'), 'utf8').replace(/\r\n/g, '\n');
const repair = read('westy_repair');
const dispatch = read('automation_dispatch');
const rule = 'custom_component_cleanup_due:C:';
const key = 'fix_component_cleanup_low_disk';

test('component cleanup has independent selection and execution capability checks', () => {
  const config = read('repair_recipes').split('function westy_repair_recipe_config_allows(')[1].split('\n}')[0];
  assert.ok(config.includes("'" + key + "'=>westy_policy_allows($pdo,'component_cleanup')"));
  const authority = repair.split('function westy_repair_authority(')[1].split('\n}')[0];
  const block = authority.split("if ($recipe['catalog_key'] === '" + key + "') {")[1].split('\n    }')[0];
  assert.match(block, /!mp_catalog_component_cleanup\(\$rule, \(string\)\$script\['body'\]\) \|\| \$automation\['match_rule'\] !== \$rule/);
  assert.match(block, /!\$contract\['ok'\] \|\| \$contract\['mode'\] !== 'v2' \|\| !westy_policy_allows\(\$pdo, 'component_cleanup'\)/);
});

test('case-only dispatch checks the contract and configuration before locking the device', () => {
  const scoped = dispatch.slice(dispatch.indexOf('function automation_dispatch_candidate_scoped('));
  const contract = scoped.indexOf('automation_v2_contract(');
  const malformed = scoped.indexOf("return ['ok'=>false,'reason'=>'malformed']", contract);
  assert.ok(contract >= 0 && malformed > contract && malformed < scoped.indexOf('westy_repair_authority('));
  const config = scoped.indexOf('!westy_repair_enabled() || westy_stop_config()');
  assert.ok(config >= 0 && config < scoped.indexOf('SELECT ag.id, ag.client_id'));
  assert.doesNotMatch(scoped, /SELECT status FROM tenants WHERE id=\? FOR UPDATE/, 'the approval guard already holds the active tenant lock');
});

test('dispatch protects either side of the cleanup pair before the cross-automation device limit', () => {
  const begin = dispatch.indexOf('$componentCleanup = mp_catalog_component_cleanup');
  const lock = dispatch.indexOf('FOR UPDATE', dispatch.indexOf('SELECT ag.id, ag.client_id', begin));
  const retry = dispatch.indexOf('if ($prior)', lock);
  const cap = dispatch.indexOf('if ($restart || $componentCleanup ||', retry);
  const reserve = dispatch.indexOf('INSERT INTO automation_runs', cap);
  assert.ok(begin >= 0 && lock > begin && retry > lock && cap > retry && reserve > cap);
  const gate = dispatch.slice(begin, lock);
  assert.ok(gate.includes("$al['rule_key'] === '" + rule + "' || ($ctx['script']['catalog_key'] ?? '') === '" + key + "'"));
  assert.ok(gate.includes("!$componentCleanup || !$isV2 || ($ctx['script']['catalog_key'] ?? '') !== '" + key + "'"));
  const sessionOnly = dispatch.indexOf("return ['ok'=>false,'reason'=>'westy_only']", dispatch.indexOf('if ($sessionId===null && $caseRequired) {'));
  assert.ok(dispatch.split('function automation_westy_case_catalog(')[1].split('\n}')[0].includes("'" + key + "'"));
  assert.ok(sessionOnly > cap && sessionOnly < dispatch.indexOf('if ($preview) return') && sessionOnly < reserve);
  const history = dispatch.slice(cap, dispatch.indexOf('if ($cap > 0)', cap));
  assert.match(history, /\$decisionTs - \(\$componentCleanup \? 30 : 1\) \* 86400/);
  assert.match(history, /WHERE a\.tenant_id=\? AND ar\.agent_id=\? AND o\.trigger_rule_key=\? AND ar\.created_at>\? LIMIT 1 FOR UPDATE/);
  assert.ok(history.includes("[tenant_require(),$al['agent_id'],$al['rule_key'],gmdate('Y-m-d H:i:s',$since)]"));
});

test('only the named cleanup predicate and completed-job proof supply historical delivery time', () => {
  const observation = repair.split('$printDeliveryAt = null;')[1].split('$serviceObservationRun=null;')[0];
  assert.match(observation, /mp_catalog_component_cleanup\(\$e\['rule_key'\], \$job\['payload'\]\) \|\| mp_catalog_compact_os\(\$e\['rule_key'\], \$job\['payload'\]\)\)\s*&& westy_queue_print_verify_agent\(\$pdo, westy_queue_active\(\$pdo\), null, \(int\)\$job\['id'\]\) === \(int\)\$w\['agent_id'\]/);
  assert.match(observation, /\$printDeliveryAt = self_healing_v2_utc_parse\(\$receipt\['delivered_at'\]\)/);
});
