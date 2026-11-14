'use strict';
/**
 * Audit D, D12: the client filter that stays across Alerts, Updates, Software and Network
 * (portal/lib/client_filter.php) only narrows what a list shows. A remembered filter must never narrow or
 * widen a write: every action and bulk action keeps working on exactly the ids it is sent.
 *
 * This guard proves it from the source:
 *   - only the list pages read the filter, and only after their own POST handling has finished;
 *   - no action endpoint, no API endpoint and no library other than the filter itself reads the
 *     remembered value or calls the filter;
 *   - the filter itself writes nothing to the database and reads clients only through the tenancy seam.
 * The behaviour (tenant boundary, memory, clearing, escaping) is tested in portal/tests/client_filter_test.php.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
// The list pages that show the filter.
const READERS = ['portal/public/alerts.php', 'portal/public/patches.php', 'portal/public/software.php', 'portal/public/network.php'];
const MARKERS = /mp_client_filter\b|mp_client_filter\(|MP_CLIENT_FILTER_SESSION_KEY|['"]mp_client_filter['"]/;

function files(dir, out = []) {
  for (const entry of fs.readdirSync(path.join(ROOT, dir), { withFileTypes: true })) {
    const rel = dir + '/' + entry.name;
    if (entry.isDirectory()) { if (!['vendor', 'w365', 'node_modules'].includes(entry.name)) files(rel, out); }
    else if (/\.(php|js)$/.test(entry.name)) out.push(rel);
  }
  return out;
}

test('the filter itself reads clients through the seam and writes nothing', () => {
  const src = read('portal/lib/client_filter.php');
  assert.match(src, /tenant_query\(db\(\), 'SELECT id, name FROM clients WHERE tenant_id = \? ORDER BY name', \[tenant_require\(\)\]\)/);
  assert.ok(!/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i.test(src.replace(/\/\*[\s\S]*?\*\//g, '')), 'no write statement');
  assert.ok(!/->prepare\(|->query\(|->exec\(/.test(src), 'no query outside the seam');
  assert.ok(!/\$_POST|\$_REQUEST/.test(src), 'it reads the address only, never a posted form');
});

test('only the list pages read the filter or the remembered value', () => {
  const users = files('portal/public').concat(files('portal/lib'), files('portal/cron'))
    .filter((f) => f !== 'portal/lib/client_filter.php' && MARKERS.test(read(f)));
  assert.deepEqual(users.sort(), READERS.slice().sort(), 'readers of the client filter');
});

test('no action or API endpoint reads it', () => {
  const actions = files('portal/public').filter((f) => /_action\.php$|\/api\//.test(f) || /\/(alerts|patches)_data\.php$/.test(f));
  assert.ok(actions.length > 10, 'the action and API endpoints are read: ' + actions.length);
  for (const f of actions) assert.ok(!MARKERS.test(read(f)), f + ' must not read the client filter');
});

test('each list page reads it only after its own POST handling has finished', () => {
  for (const f of READERS) {
    const src = read(f);
    const call = src.indexOf('mp_client_filter(');
    assert.ok(call > 0, f + ' calls the filter');
    const post = src.indexOf("REQUEST_METHOD'] ?? '') === 'POST'");
    // Updates and Alerts post to their own *_action.php endpoints; Software and Network handle their POSTs here.
    if (!['portal/public/patches.php', 'portal/public/alerts.php'].includes(f)) assert.ok(post >= 0, f + ' handles its own POST (and the guard finds it)');
    else assert.ok(post < 0, f + ' handles no POST of its own');
    if (post >= 0) {
      // the POST block always ends in a redirect and exit, before the page reads the filter
      const exit = src.indexOf('exit;', src.indexOf("header('Location: ", post));
      assert.ok(exit > post && exit < call, f + ': the POST block ends before the filter is read');
    }
    assert.ok(!/\$_POST\[[^\]]*\]\s*\??=|\$_POST\s*=/.test(src.slice(call)), f + ': nothing after the filter changes what is posted');
  }
});

test('the chip and the picker are page markup with their own styles, not shared ones', () => {
  for (const css of ['portal/public/assets/css/updates.css', 'portal/public/assets/css/fleet-screens.css', 'portal/public/assets/css/attention.css']) {
    assert.match(read(css), /\.client-filter\{/, css + ' styles the chip');
  }
  assert.ok(!/client-filter/.test(read('portal/public/assets/css/app.css')), 'app.css is unchanged');
  assert.ok(!/client_filter|client-filter/.test(read('portal/lib/render.php')), 'render.php is unchanged');
});

test('Alerts: the filter narrows only what is read; every action posts exactly what it always posted', () => {
  const page = read('portal/public/alerts.php');
  const data = read('portal/public/alerts_data.php');
  const action = read('portal/public/alerts_action.php');
  // the client chosen goes only into the list request, never into an action
  assert.ok(page.includes('let narrowTo = OPEN_CLIENT;') && page.includes('const client = narrowTo;'), 'the list is asked for by the client the page opened on');
  assert.ok(page.includes('function askFor(id) { if (narrowTo !== id) { narrowTo = id; load(); } }')
    && page.includes("rememberClient($('alert-client').value); askFor($('alert-client').value);"), 'a new choice is asked for by that client, so the server narrows it before its cap');
  // network equipment alerts are narrowed in SQL too, before each LIMIT, never after it in PHP
  const net = read('portal/lib/snmp_network_alerts.php'), rules = read('portal/lib/snmp_network_rules.php');
  assert.match(net, /function snmp_network_alerts_list\(string \$status = 'active', int \$limit = 200, \?int \$clientId = null\): array/);
  assert.match(net, /AND \{\$where\}" \. \(\$clientId !== null \? ' AND nd\.client_id=\?' : ''\) \. "\s*ORDER BY[^\n]*\n\s*LIMIT \{\$limit\}/, 'the client is a bound predicate before the LIMIT');
  assert.ok(net.includes('[$tenantId, $tenantId, $tenantId, $tenantId, $clientId]'), 'bound as a parameter');
  assert.match(rules, /function snmp_network_rule_alerts_list\(string\$status='active',int\$limit=200,\?int\$clientId=null\): array/);
  assert.match(rules, /OR \?='all'\)"\.\(\$clientId!==null\?' AND d\.client_id=\?':''\)\."\s*ORDER BY[^"]*LIMIT \?"/, 'the client is a bound predicate before the LIMIT');
  assert.ok(rules.includes('if($clientId!==null)$st->bindValue($next++,$clientId,PDO::PARAM_INT);'), 'bound as a parameter');
  assert.ok(data.includes('snmp_network_alerts_list($status, 300, $clientFilter)') && data.includes('snmp_network_rule_alerts_list($status,300,$clientFilter)') && !/array_filter\(snmp_network/.test(data), 'the endpoint passes the client, and filters nothing after the cap');
  assert.ok(page.includes('const clients = $(\'alert-client\'), chosenClient = chosenClientId();'), 'the Client choice opens on the remembered client');
  assert.match(page, /fetch\('alerts_data\.php\?status=' \+ encodeURIComponent\(state\) \+ \(client \? '&client=' \+ encodeURIComponent\(client\) : ''\)/, 'only the list request carries the client');
  const posts = page.slice(page.indexOf('async function post(params) {'));
  for (const m of page.matchAll(/fetch\('alerts_action\.php', \{[\s\S]*?body: new URLSearchParams\(params\)/g)) assert.ok(!/client/.test(m[0]), 'an action request has no client');
  for (const m of page.matchAll(/post\(\{[^}]*\}/g)) assert.ok(!/\bclient\b/.test(m[0]), 'no action payload names a client: ' + m[0]);
  assert.ok(!/OPEN_CLIENT|chosenClientId/.test(posts.slice(0, posts.indexOf('async function load()'))), 'the post helper does not read the filter');
  // the action endpoint never looks at a client filter, posted or remembered
  assert.ok(!/\$_GET\['client'\]|\$_POST\['client'\]|\$_REQUEST|mp_client_filter|MP_CLIENT_FILTER/.test(action), 'alerts_action.php ignores the filter');
  // the list endpoint takes an explicit, validated client and never the remembered one
  assert.ok(data.includes("$clientFilter = filter_var($_GET['client'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);")
    && data.includes("if ($clientFilter === false) json_err('client must be a positive whole number', 400);"), 'a positive whole number, or refused');
  assert.ok(data.includes('alerts_list($status, 300, false, $agentFilter, $clientFilter)'), 'computers are narrowed inside the workspace-scoped query, before the cap');
  assert.ok(!/\$_SESSION/.test(data), 'alerts_data.php reads no session state for the filter');
});
