'use strict';

/**
 * Static boundary for Westy's read-only get_network_topology tool (behaviour is proven by
 * portal/tests/westy_network_tool_test.php and westy_network_chat_test.php).
 *
 *   1. Registered read-only in westy_capability_policy.php and gated by the network_topology capability.
 *   2. Bound by the server: the chat endpoint resolves client_id through the tenant-scoped lookup and
 *      calls the tool with tenant_require(); the model supplies no argument.
 *   3. Device text reaches the provider only as the escaped data block in the USER turn. The system
 *      prompt gets fixed rules, never tool output.
 *   4. The bubble draws Milepost's diagram with createElementNS/textContent only and sends the client
 *      id only from the page's data-westy-client-id, digits only.
 *   5. The tool reads the client's saved automatic map with edits applied (the SNMP model only until
 *      the map tables exist). A network turn carries no proposal but a network map link fix, checked
 *      against that map; an administrator's Accept posts it to network_map_edit.php, marked source=westy.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const POLICY = read('portal/lib/westy_capability_policy.php');
const TOOL = read('portal/lib/westy_network_tool.php');
const EP = read('portal/public/api/assistant_chat.php');
const JS = read('portal/public/assets/js/westy.js');
const PRESENT = read('portal/lib/snmp_client_presentation.php');
const EDIT = read('portal/public/network_map_edit.php');
const EDITS = read('portal/lib/network_map_edits.php');
const SCHEMA = read('portal/lib/westy.php');
const CSS = read('portal/public/assets/css/app.css');
const fn = (src, name) => {
  const start = src.indexOf('function ' + name + '(');
  assert.ok(start >= 0, name + ' exists');
  const next = src.indexOf('\nfunction ', start + 1);
  return src.slice(start, next < 0 ? undefined : next);
};

test('the tool is registered read-only and gated by its own capability', () => {
  assert.match(POLICY, /'network_topology'=>\['label'=>'Network map'/);
  assert.match(POLICY, /'get_network_topology'=>\['capability'=>'network_topology','binding'=>'tenant_client','read_only'=>true/);
  assert.match(POLICY, /function westy_read_tool_allowed\(PDO \$pdo,string \$tool\): bool/);
  assert.match(TOOL, /if \(!westy_read_tool_allowed\(\$pdo, MP_WESTY_NETWORK_TOOL\)\) return \['ok' => false, 'reason' => 'restricted'\];/);
  assert.doesNotMatch(TOOL, /\b(?:INSERT|UPDATE|DELETE)\b\s/i, 'the tool library writes nothing');
});

test('Network map is off by default: it sends customer network data to the AI provider', () => {
  assert.match(POLICY, /function westy_policy_default_off\(\): array\s*\{ return \['network_topology','automatic_updates','computer_restart','component_cleanup'\]; \}/);
  assert.match(POLICY, /foreach\(westy_policy_default_off\(\) as \$key\)\$defaults\[\$key\]=false;/);
  assert.match(POLICY, /\$values\[\$key\]=westy_policy_defaults\(\)\[\$key\];/, 'stored older policies get the default, which is off');
  assert.match(POLICY, /array_merge\(\['screen_read','computer_use','shell_commands','file_access','system_tools'\],westy_policy_default_off\(\)\)/,
    'no policy storage at all also fails closed');
  assert.match(POLICY, /'help'=>'Off until an administrator turns it on/);
});

test('a technician never touches client_id, and a network turn never returns a draft', () => {
  assert.match(EP, /if \(\$rawClientId !== '' && \$role !== 'admin'\) \{/);
  const techBranch = EP.slice(EP.indexOf("if ($rawClientId !== '' && $role !== 'admin') {"), EP.indexOf("} elseif ($rawClientId !== '') {"));
  assert.doesNotMatch(techBranch, /client_dashboard_find_client|json_err|westy_tool_get_network_topology|\$boundClientId/,
    'no lookup, no 404 and no tool call for a non-admin, so existing and missing ids answer alike');
  // On a network turn the draft pipeline never sees the proposal: $rawProp is cleared before it.
  const turn = EP.slice(EP.indexOf("if ($networkTool === 'ran') {"), EP.indexOf('if (is_array($rawProp)) {'));
  assert.ok(turn.length > 0, 'the network-turn branch sits before the draft pipeline');
  assert.match(turn, /\$rawProp = null;\s*\} elseif \(\$rawKind === 'network_map_link'\) \{/);
  assert.match(turn, /\$mapFix = \$rawKind === 'network_map_link' \? westy_network_map_proposal\(\$rawProp, \$tool\) : null;/,
    'the only proposal a network turn may carry is a map fix checked against that turn\'s map');
  assert.match(turn, /\$proposalNote = \$mapFix === null \? ' proposal_dropped=network_turn' : ' proposal_refused=network_map_link';/);
  assert.match(turn, /\$proposalNote = ' proposal_dropped=not_network_turn';\s*\$rawProp = null;/, 'a map fix on any other turn is dropped');
  assert.match(EP, /\. \$proposalNote\);/, 'the audit says what was dropped, with fixed words only');
});

test('the tool reads the saved map with edits applied, and the SNMP model only until the map tables exist', () => {
  const tool = fn(TOOL, 'westy_tool_get_network_topology');
  assert.match(tool, /\(\$loaders\['map'\] \?\? 'network_map_for_page'\)\(\$pdo, \$tenantId, \$clientId\)/);
  assert.match(tool, /\(\$loaders\['edits'\] \?\? 'network_map_edits_load'\)\(\$pdo, \$tenantId, \$clientId\)/);
  assert.match(tool, /'map' => network_map_apply_edits\(\$saved, \$edits\)/);
  assert.match(tool, /\(\$loaders\['snmp'\] \?\? 'snmp_topology_client_model'\)\(\$pdo, \$tenantId, \$clientId\)/);
  assert.ok(tool.indexOf('westy_read_tool_allowed(') < tool.indexOf("$loaders['map']"), 'the capability gate runs before any map is read');
  assert.ok(tool.indexOf('client_dashboard_find_client(') < tool.indexOf("$loaders['map']"), 'the client is resolved in the tenant first');
  assert.doesNotMatch(TOOL, /ai_provider_complete|curl_|file_get_contents\(/, 'building or reading a map never needs the AI provider');
});

test('the capped encoder sheds devices no longer seen, then inferred links, then other links, then devices', () => {
  const enc = fn(TOOL, 'westy_network_encode_capped');
  assert.match(enc, /\[\['devices', static fn\(array \$d\): bool => \(\$d\['state'\] \?\? ''\) === 'not_seen'\],\s*\['links', static fn\(array \$l\): bool => \(\$l\['class'\] \?\? ''\) === 'inferred'\],\s*\['links', null\], \['devices', null\], \['changes', null\], \['lldp_checks', null\]\]/);
  assert.match(enc, /while \(strlen\(\$json\) > MP_WESTY_NETWORK_BLOCK_MAX_BYTES\)/);
});

test('a map fix is normalized against the saved map with the editor\'s own validation, and never applied by Westy', () => {
  const prop = fn(TOOL, 'westy_network_map_proposal');
  assert.match(prop, /network_map_edit_plan\(\$saved, \$edits, \$action, \$input,/, 'the editor\'s own validation, against the saved map');
  assert.match(prop, /in_array\(\$action, MP_NETWORK_MAP_SUGGESTABLE_ACTIONS, true\)/);
  assert.match(prop, /snmp_topology_text\(\$doc\['note'\] \?\? '', MP_NETWORK_MAP_NOTE_MAX\)/);
  assert.match(prop, /\$link\['class'\] !== 'inferred'/, 'only an inferred link can be confirmed or rejected');
  assert.doesNotMatch(prop, /human_summary|\$raw\['name'\]|\$raw\['description'\]/, 'the card never carries the model\'s own words');
  assert.doesNotMatch(prop, /network_map_edits_store\(|network_map_edit_handle\(|tenant_query|->prepare\(/, 'normalizing stores nothing');
  assert.match(EDITS, /const MP_NETWORK_MAP_SUGGESTABLE_ACTIONS = \['confirm_link', 'reject_link', 'add_link'\];/);
  assert.match(SCHEMA, /if \(\$kind === 'network_map_link'\) return \['ok' => false,/, 'the apply endpoint\'s normalizer refuses a map fix');
  assert.match(SCHEMA, /'enum' => \['policy_doc', 'schedule', 'automation', 'alert_rule', 'network_map_link'\]/, 'one enum value, no new property');
});

test('an accepted map fix goes only to network_map_edit.php, which tags its audit with the one fixed word', () => {
  assert.match(EDIT, /\$fromWesty = \(\$_POST\['source'\] \?\? null\) === 'westy';/);
  assert.match(EDIT, /if \(\$fromWesty && !in_array\(\$action, MP_NETWORK_MAP_SUGGESTABLE_ACTIONS, true\)\) \$refuse\(/);
  assert.match(EDIT, /\. \(\$fromWesty \? ' source=westy' : ''\)\);/);
  const apply = fn(JS.replace(/\n  function /g, '\nfunction '), 'applyMapFix');
  assert.match(apply, /fetch\('network_map_edit\.php', \{/);
  assert.match(apply, /body\.set\('csrf', root\.getAttribute\('data-csrf'\) \|\| ''\);/, 'the page\'s own CSRF token');
  assert.match(apply, /body\.set\('source', 'westy'\);/);
  assert.match(apply, /body\.set\('format', 'json'\);/);
  assert.equal((apply.match(/fetch\(/g) || []).length, 1);
  const card = fn(JS.replace(/\n  function /g, '\nfunction '), 'addMapFixCard');
  assert.match(card, /dismiss\.addEventListener\('click', function \(\) \{ card\.remove\(\); addMsg\('westy', 'No problem — the map is unchanged\.'\); \}\);/,
    'Dismiss sends nothing anywhere');
  assert.doesNotMatch(card, /fetch\(/);
  assert.doesNotMatch(card, /human_summary|prop\.name\b|prop\.description/, 'the card shows Milepost\'s names, never the model\'s words');
});

test('the bubble draws the saved map from checked definition keys, dash patterns and icon paths', () => {
  assert.match(JS, /var ICON_RE = \/\^\[MmLlHhVvCcSsQqTtAaZz0-9 \.,\\-\]\{1,400\}\$\/;/);
  assert.match(JS, /var DASH_RE = \/\^\(\?:\[0-9\]\{1,2\}\(\?:\\\.\[0-9\]\)\?\(\?: \[0-9\]\{1,2\}\(\?:\\\.\[0-9\]\)\?\)\{0,7\}\)\?\$\/;/);
  assert.match(JS, /var KEY_RE = \/\^\[a-z\]\[a-z_\]\{0,23\}\$\/;/);
  assert.match(JS, /if \(typeof pathData !== 'string' \|\| !ICON_RE\.test\(pathData\)\) return null;/);
  assert.match(JS, /typeof it\.dash !== 'string' \|\| !DASH_RE\.test\(it\.dash\)\) return null;/);
  assert.match(JS, /name\.textContent = en\.label;/, 'the legend is text');
  assert.match(JS, /Object\.prototype\.hasOwnProperty\.call\(obj, key\)/, 'icons, glyphs and badges are looked up as own string values only');
  assert.match(CSS, /#westy-panel \.westy-map-legend \.nm-legend-list \{ gap: 6px 14px; \}/);
});

test('the data block is ASCII-only and capped', () => {
  const encoder = TOOL.slice(TOOL.indexOf('function westy_network_encode_capped'), TOOL.indexOf('function westy_network_prompt_block'));
  assert.doesNotMatch(TOOL, /JSON_UNESCAPED_UNICODE/, 'lookalike characters must arrive as \\u escapes');
  assert.match(TOOL, /const MP_WESTY_NETWORK_BLOCK_MAX_BYTES = 49152;/);
  assert.match(encoder, /while \(strlen\(\$json\) > MP_WESTY_NETWORK_BLOCK_MAX_BYTES\)/);
  assert.match(TOOL, /\$model = westy_network_is_map\(\$result\) \? westy_network_map_for_prompt\(\$result\) : westy_network_model_for_prompt\(\$result\);\s*\$json = westy_network_encode_capped\(\$model\);/);
});

test('the server binds the tool to the session tenant, a tenant-resolved client and an administrator', () => {
  assert.match(EP, /client_dashboard_find_client\(db\(\), \$boundClientId\) === null\) \{\s*json_err\('That client is not available\.', 404\);/);
  assert.match(EP, /westy_tool_get_network_topology\(db\(\), tenant_require\(\), \$boundClientId, \$role\)/);
  assert.match(EP, /\$role = \(string\)\(\$user\['role'\] \?\? ''\);/, 'the role is the signed-in user\'s, never request input');
  assert.match(POLICY, /'roles'=>\['admin'\],/, 'admin-only, like the network page and its endpoint');
  assert.match(TOOL, /if \(!westy_read_tool_role_allowed\(MP_WESTY_NETWORK_TOOL, \$role\)\) return \['ok' => false, 'reason' => 'admin_only'\];/);
  assert.ok(TOOL.indexOf('westy_read_tool_role_allowed(') < TOOL.indexOf('client_dashboard_find_client($pdo'), 'the role is checked before any read');
  assert.match(TOOL, /tenant_require\(\) !== \$tenantId/);
  assert.match(TOOL, /\$client = client_dashboard_find_client\(\$pdo, \$clientId\);/);
});

test('tool output goes only into the user turn; the system prompt gets fixed rules', () => {
  assert.match(EP, /\$sys \.= \$networkSystem \?\? '';\s*\$userTurn \.= \$networkBlock \?\? '';/);
  assert.match(EP, /\$networkBlock = westy_network_prompt_block\(\$tool\);\s*\$networkSystem = \$networkFallback \? westy_network_snmp_system_rules\(\) : westy_network_system_rules\(\);/);
  assert.match(TOOL, /function westy_network_snmp_system_rules\(\): string/, 'both rule sets take no argument');
  assert.doesNotMatch(EP, /\$networkSystem \.?= [^;]*\$tool/, 'the system addition never carries tool output');
  assert.doesNotMatch(EP, /\$sys \.= \$networkBlock/);
  assert.match(EP, /ai_provider_complete\(\$sys, \$userTurn, westy_chat_schema\(\), \$selection\)/);
  assert.match(TOOL, /function westy_network_system_rules\(\): string/, 'the rules take no argument, so they cannot carry device text');
  assert.match(TOOL, /JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT/);
  assert.match(EP, /' tool=get_network_topology result=' \. \$networkTool/, 'audit names the outcome only');
});

test('the bubble draws the diagram with DOM APIs and textContent only', () => {
  assert.doesNotMatch(JS, /innerHTML|outerHTML|insertAdjacentHTML|document\.write/);
  assert.match(JS, /document\.createElementNS\(SVG_NS, name\)/);
  assert.match(JS, /tx\.textContent = n\[row\[0\]\];/);
  assert.match(JS, /pre\.textContent = d\.mermaid;/);
  assert.match(JS, /if \(!it \|\| typeof it\.d !== 'string' \|\| !PATH_RE\.test\(it\.d\)\) return;/, 'paths are shape-checked');
  assert.match(JS, /\/\^network_integrations\\\.php\\\?id=\[1-9\]\[0-9\]\{0,9\}#network-diagram\$\/\.test\(d\.page\)/, 'only the fixed page link');
  assert.match(JS, /if \(\/\^\[1-9\]\[0-9\]\{0,9\}\$\/\.test\(boundId\)\) body\.set\('client_id', boundId\);/);
  assert.match(PRESENT, /data-westy-client-id="<\?= \(int\)\$clientId \?>"/, 'the network page binds its own client');
});
