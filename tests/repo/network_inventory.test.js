'use strict';

/**
 * One device list per client (Network phase 3) guard. Files only. The list is a read-only projection:
 * no write of any kind, every read through the tenancy seam with the tenant and the client, agents and
 * lan_nodes only through the client row, UniFi only from saved snapshots, a Milepost computer always
 * names its row, and nothing else (Westy, an export) reads the list in this phase.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const code = (src) => src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*(?:\/\/|#).*$/gm, '');
const reads = read('portal/lib/network_inventory.php');
const merge = read('portal/lib/network_inventory_merge.php');
const fn = (src, name) => {
  const start = src.indexOf(`function ${name}(`);
  assert.ok(start >= 0, name);
  const next = src.indexOf('\nfunction ', start + 10);
  return src.slice(start, next < 0 ? undefined : next);
};

test('the device list never writes, locks or calls out', () => {
  for (const [name, src] of [['network_inventory.php', reads], ['network_inventory_merge.php', merge]]) {
    const body = code(src);
    assert.doesNotMatch(body, /\b(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE|LOCK|GRANT)\b/, `${name} must not write SQL`);
    assert.doesNotMatch(body, /FOR SHARE|->exec\(|->query\(|->beginTransaction\(/, `${name} reads only through prepared statements`);
    assert.doesNotMatch(body, /\baudit\(|curl_|file_put_contents|fopen|fputcsv|unifi_read_url|unifi_pages\(|unifi_snapshot\(/, `${name} has no side effects`);
  }
  assert.doesNotMatch(code(merge), /->prepare\(|PDO/, 'the merge is pure');
});

test('every read goes through the tenancy seam and carries the tenant and the client', () => {
  const body = code(fn(reads, 'network_inventory_sightings'));
  assert.doesNotMatch(body, /\$pdo->prepare\(/);
  assert.strictEqual((body.match(/tenant_prepare\(\$pdo, /g) || []).length, 4, 'one seam read per source');
  assert.match(body, /if \(\$tenantId <= 0 \|\| \$clientId <= 0\) return \[\];/);
  assert.strictEqual((body.match(/->execute\(\[\$tenantId, \$clientId\]\);/g) || []).length, 4);
});

test('computers and LAN scan nodes are read only through this tenant\'s client row', () => {
  const body = code(fn(reads, 'network_inventory_sightings'));
  assert.match(body, /FROM agents a\n\s+JOIN clients c ON c\.id = a\.client_id AND c\.tenant_id = a\.tenant_id\n\s+LEFT JOIN inventory i ON i\.agent_id = a\.id\n\s+WHERE c\.tenant_id = \? AND c\.id = \? AND a\.is_archived = 0/);
  assert.match(body, /FROM lan_nodes n\n\s+JOIN clients c ON c\.id = n\.client_id\n\s+JOIN agents r ON r\.id = n\.agent_id AND r\.tenant_id = c\.tenant_id\n\s+WHERE c\.tenant_id = \? AND c\.id = \?/);
  assert.strictEqual((body.match(/FROM lan_nodes/g) || []).length, 1);
  assert.match(body, /'agent_id' => isset\(\$computers\[\$matched\]\) \? \$matched : null,/, 'a scan match counts only for this client\'s computers');
  assert.match(body, /SELECT a\.id, a\.hostname, a\.display_name, a\.local_ip, a\.last_seen_at, a\.heartbeat_secs, a\.site_id,/);
  assert.match(body, /n\.matched_agent_id, r\.site_id AS scanner_site_id\n/, 'a scan node\'s site is the site of the computer that ran the scan');
  assert.match(body, /d\.last_seen_at, d\.site_id,/);
  assert.match(body, /SELECT u\.id, u\.last_success_at, u\.snapshot_json, u\.local_site_id FROM unifi_connections u/);
});

test('SNMP and UniFi reads are this tenant\'s and client\'s saved rows; UniFi only from saved snapshots', () => {
  const body = code(fn(reads, 'network_inventory_sightings'));
  assert.match(body, /WHERE a\.tenant_id = d\.tenant_id AND a\.device_id = d\.id AND a\.is_primary = 1 ORDER BY a\.id DESC LIMIT 1\) AS ip_address/);
  assert.match(body, /WHERE d\.tenant_id = \? AND d\.client_id = \? AND d\.device_status <> 'retired'/);
  assert.match(body, /FROM unifi_connections u\n\s+WHERE u\.tenant_id = \? AND u\.client_id = \? AND u\.snapshot_json IS NOT NULL/);
  assert.match(fn(merge, 'network_inventory_unifi_sightings'), /json_decode\(\$snapshotJson, true, 16, JSON_THROW_ON_ERROR\)/);
});

test('the merge: MAC first, never two computers, the IP rule only when nothing says the rows differ', () => {
  const m = fn(merge, 'network_inventory_merge');
  assert.match(m, /if \(\$ra !== \$rb && !\(\$meta\[\$ra\]\['agent'\] && \$meta\[\$rb\]\['agent'\]\)\) \$union\(\$ra, \$rb\);/);
  assert.match(m, /\$different = static fn\(array \$x, array \$y\): bool => \(\$x\['mac'\] && \$y\['mac'\]\) \|\| \(\$x\['agent'\] && \$y\['agent'\]\)\n\s+\|\| array_intersect_key\(\$x\['sources'\], \$y\['sources'\]\) !== \[\]\n\s+\|\| \(\$x\['sites'\] !== \[\] && \$y\['sites'\] !== \[\] && array_intersect_key\(\$x\['sites'\], \$y\['sites'\]\) === \[\]\);/,
    'known and different sites are different devices');
  assert.match(m, /if \(\$item\['source'\] === 'scan' && \$item\['agent_id'\] !== null && !network_inventory_scan_match\(\$item, \$computers\[\$item\['agent_id'\]\] \?\? null\)\) \$items\[\$i\]\['agent_id'\] = null;/,
    'a scan node keeps its matched computer only when the match is trusted');
  assert.ok(m.indexOf('network_inventory_scan_match(') < m.indexOf('/* 1 and 2:'), 'the match is checked before any union');
  const match = fn(merge, 'network_inventory_scan_match');
  assert.match(match, /if \(is_int\(\$site\) && is_int\(\$computerSite\) && \$site !== \$computerSite\) return false;/);
  assert.match(match, /if \(\$mac !== ''\) return in_array\(\$mac, \$macs, true\);\n\s+\$ip = \(string\)\(\$node\['ip'\] \?\? ''\);\n\s+return \$ip/,
    'a node with a MAC needs one of the computer\'s own; a node with no MAC needs the current address while online');
  assert.doesNotMatch(match, /if \(\$macs !== \[\]\) return true;/, 'known adapter MACs never excuse a node with no MAC');
  assert.match(match, /return \$ip !== '' && \$ip === \(string\)\(\$computer\['ip'\] \?\? ''\) && \(\$computer\['online'\] \?\? false\) === true;/);
  assert.match(m, /\$age >= -300 && \$age <= \$limit/);
  assert.match(merge, /const MP_NETWORK_INVENTORY_IP_DAYS = 7;/);
  assert.match(merge, /const MP_NETWORK_INVENTORY_MAX_ROWS = 1000;/);
  assert.match(m, /'rows' => array_slice\(\$rows, 0, MP_NETWORK_INVENTORY_MAX_ROWS\), 'total' => count\(\$rows\)/);
});

test('a Milepost computer always names its row and gives its status', () => {
  assert.match(merge, /const MP_NETWORK_INVENTORY_SOURCES = \['computer' => 'Milepost', 'snmp' => 'SNMP', 'unifi_device' => 'UniFi', 'unifi_client' => 'UniFi', 'scan' => 'Scan'\];/);
  const row = fn(merge, 'network_inventory_row');
  assert.match(row, /foreach \(array_keys\(MP_NETWORK_INVENTORY_SOURCES\) as \$source\) \{/);
  assert.match(row, /foreach \(\$computers !== \[\] \? \$computers : \$members as \$m\) \{\n\s+\$online = \$online \|\| \$m\['online'\];\n\s+if \(\$m\['seen_at'\] !== null && \(\$last === null \|\| \$m\['seen_at'\] > \$last\)\) \$last = \$m\['seen_at'\];/);
  assert.match(fn(merge, 'network_inventory_sighting'), /'name' => network_inventory_text\(/, 'device names are cleaned of bidi and control characters');
});

test('no Westy tool or export reads the list in this phase', () => {
  const allowed = new Set(['portal/lib/network_inventory.php', 'portal/lib/network_inventory_merge.php', 'portal/public/network_inventory.php']);
  const walk = (dir) => fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true }).flatMap((entry) => {
    const rel = `${dir}/${entry.name}`;
    if (entry.isDirectory()) return rel === 'portal/tests' || rel === 'portal/public/assets/w365' ? [] : walk(rel);
    return entry.name.endsWith('.php') || entry.name.endsWith('.js') ? [rel] : [];
  });
  const files = walk('portal');
  const readers = files.filter((rel) => !allowed.has(rel) && /network_inventory_(?:for_client|sightings|merge)\(/.test(read(rel)));
  assert.deepStrictEqual(readers, [], 'only the list\'s own files and its page read it');
  const westy = files.filter((rel) => /westy/i.test(rel) && /network_inventory/.test(read(rel)));
  assert.deepStrictEqual(westy, [], 'no Westy file touches the list');
  for (const rel of ['portal/public/network_inventory.php', 'portal/lib/network_inventory_view.php']) {
    assert.doesNotMatch(read(rel), /text\/csv|fputcsv|Content-Disposition|application\/json|json_out\(/, `${rel} offers no export`);
  }
});

test('the page is administrators only, reads only after that, and has no form or action', () => {
  const page = read('portal/public/network_inventory.php');
  const view = read('portal/lib/network_inventory_view.php');
  assert.ok(page.indexOf('require_admin(') > 0 && page.indexOf('require_admin(') < page.indexOf('client_dashboard_find_client('));
  assert.ok(page.indexOf('require_admin(') < page.indexOf('network_inventory_for_client('));
  assert.match(page, /network_inventory_for_client\(db\(\), tenant_require\(\), \$clientId, null, \$request\['seen'\]\)/);
  for (const src of [page, view]) {
    assert.doesNotMatch(src, /<form\b|\$_POST|csrf_check\(|REQUEST_METHOD/, 'read-only: no form and no action');
    assert.doesNotMatch(src, /innerHTML|<script\b/, 'no script on the page');
  }
});

test('every value the view prints goes through e() or is an integer it built', () => {
  const view = read('portal/lib/network_inventory_view.php');
  const echoes = [...view.matchAll(/<\?=\s*([\s\S]*?)\s*\?>/g)].map((m) => m[1]);
  assert.ok(echoes.length > 20);
  for (const expr of echoes) {
    assert.match(expr, /^(?:e\(|\$id$|\$computer$|\$seen === (?:''|\$label) \? ' aria-current="true"' : ''$|\$lastSeen === '' \? 'Not seen yet' : 'Last seen ' \. e\(\$lastSeen\)$)/, expr);
  }
});

test('All devices is the first Network tab, and only administrators have it', () => {
  const nav = read('portal/lib/network_navigation.php');
  assert.match(nav, /if \(\$isAdmin && \$id > 0\) \{\n\s+\$links\['inventory'\] = \['All devices', 'network_inventory\.php\?id=' \. \$id\];\n\s+\$links\['monitored'\]/);
  assert.ok(nav.indexOf("$links['inventory']") < nav.indexOf("$links['scan']"));
  assert.match(read('portal/lib/network_inventory_view.php'), /render_network_navigation\(\$client, 'inventory', true, \$lead\);/);
  assert.ok(read('portal/lib/screens.php').includes("['network_inventory.php', '', 'network_integrations.php'],"), 'the page has its place in the one list of screens');
});

test('CI runs the merge test and the MySQL proof', () => {
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci, /php portal\/tests\/network_inventory_test\.php/);
  assert.match(ci, /php portal\/tests\/network_inventory_view_test\.php/);
  assert.match(ci, /php portal\/tests\/network_inventory_db_test\.php/);
});
