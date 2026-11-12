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

test('the tool is registered read-only and gated by its own capability', () => {
  assert.match(POLICY, /'network_topology'=>\['label'=>'Network map'/);
  assert.match(POLICY, /'get_network_topology'=>\['capability'=>'network_topology','binding'=>'tenant_client','read_only'=>true/);
  assert.match(POLICY, /function westy_read_tool_allowed\(PDO \$pdo,string \$tool\): bool/);
  assert.match(TOOL, /if \(!westy_read_tool_allowed\(\$pdo, MP_WESTY_NETWORK_TOOL\)\) return \['ok' => false, 'reason' => 'restricted'\];/);
  assert.doesNotMatch(TOOL, /\b(?:INSERT|UPDATE|DELETE)\b\s/i, 'the tool library writes nothing');
});

test('Network map is off by default: it sends customer network data to the AI provider', () => {
  assert.match(POLICY, /function westy_policy_default_off\(\): array\s*\{ return \['network_topology'\]; \}/);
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
  assert.match(EP, /if \(\$networkTool === 'ran'\) \$rawProp = null;\s*if \(is_array\(\$rawProp\)\) \{/);
  assert.match(EP, /\$proposalDropped \? ' proposal_dropped=network_turn' : ''/);
});

test('the data block is ASCII-only and capped', () => {
  const encoder = TOOL.slice(TOOL.indexOf('function westy_network_encode_capped'), TOOL.indexOf('function westy_network_prompt_block'));
  assert.doesNotMatch(TOOL, /JSON_UNESCAPED_UNICODE/, 'lookalike characters must arrive as \\u escapes');
  assert.match(TOOL, /const MP_WESTY_NETWORK_BLOCK_MAX_BYTES = 49152;/);
  assert.match(encoder, /while \(strlen\(\$json\) > MP_WESTY_NETWORK_BLOCK_MAX_BYTES\)/);
  assert.match(TOOL, /\$json = westy_network_encode_capped\(westy_network_model_for_prompt\(\$result\)\);/);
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
  assert.match(EP, /\$networkBlock = westy_network_prompt_block\(\$tool\);\s*\$networkSystem = westy_network_system_rules\(\);/);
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
