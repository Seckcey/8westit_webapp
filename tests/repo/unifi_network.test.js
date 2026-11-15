'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8').replace(/\r\n/g, '\n');
test('UniFi page authenticates an administrator and protects mutations with CSRF', () => {
  const page = read('portal/public/unifi_network.php');
  assert.ok(page.indexOf('require_admin(') < page.indexOf("=== 'POST'"));
  assert.ok(page.indexOf('csrf_check()') < page.indexOf('unifi_create('));
  assert.match(page, /client_dashboard_requested_id/);
  assert.match(read('portal/lib/snmp_client_presentation.php'), /render_network_navigation/);
  assert.match(read('portal/lib/network_navigation.php'), /unifi_network\.php\?id=/);
});
test('tenant account mapping stays admin-only, explicit and credential-free in the client view', () => {
  const page = read('portal/public/unifi_account.php');
  const store = read('portal/lib/unifi_account_store.php');
  assert.ok(page.indexOf('require_admin()') < page.indexOf("=== 'POST'"));
  assert.ok(page.indexOf('csrf_check()') < page.indexOf('unifi_account_map('));
  assert.match(page, /render_unifi_account\(\$account, \$maps, \$clients/);
  assert.match(read('portal/lib/unifi_account_view.php'), /Choose a client/);
  assert.match(store, /unifi_owner\(\$pdo, \$clientId, true\)/);
  assert.match(store, /WHERE tenant_id=\? AND client_id=\?/);
  assert.match(store, /if \(\$mapped\) throw new DomainException/);
  assert.match(store, /\$columns = \$credential \? '\*' : 'tenant_id,public_ref,sites_json/);
});
test('official reader has TLS validation, no redirect or write transport, and a fixed destination', () => {
  const code = read('portal/lib/unifi_network.php');
  assert.match(code, /https:\/\/api\.ui\.com\/v1\/connector\/consoles\//);
  assert.match(code, /CURLOPT_HTTPGET => true/);
  assert.match(code, /CURLOPT_FOLLOWLOCATION => false/);
  assert.match(code, /CURLOPT_SSL_VERIFYPEER => true/);
  assert.doesNotMatch(code, /CURLOPT_(?:CUSTOMREQUEST|POST|UPLOAD)/);
});
test('device-detail uplink reads have their own bounded budget, so inventory still reaches three sites a run', () => {
  const cron = read('portal/cron/unifi_sync.php');
  assert.match(cron, /const MP_UNIFI_UPLINK_RUN_BUDGET = \d+;/);
  assert.match(cron, /if \(\$requests > 60 \|\| microtime\(true\) >= \$deadline\) break;/);
  assert.match(cron, /\$detail \? \+\+\$detailReads > MP_UNIFI_UPLINK_RUN_BUDGET : \+\+\$requests > 80/);
  assert.match(cron, /preg_match\('~\/devices\/\[0-9a-fA-F-\]\{36\}\$~D', \$path\)/);
});
test('network reads have their own bounded budget and run after the inventory, never failing it', () => {
  const cron = read('portal/cron/unifi_sync.php');
  assert.match(cron, /const MP_UNIFI_NETWORK_RUN_BUDGET = \d+;/);
  assert.match(cron, /const MP_UNIFI_NETWORK_RESERVE_SEC = 20;/);
  assert.match(cron, /if \(preg_match\('~\/networks\(\?:\/\[0-9a-fA-F-\]\{36\}\)\?\$~D', \$path\) === 1\) \{\n\s+if \(\+\+\$networkReads > MP_UNIFI_NETWORK_RUN_BUDGET \|\| microtime\(true\) >= \$deadline - MP_UNIFI_NETWORK_RESERVE_SEC\) throw new UnifiReadError\('reader_budget'\);\n\s+\} elseif \(\$detail \?/);
  /* A failed networks read waits 30 minutes; only a read cut short by the worker's own budget retries at once. */
  const code = read('portal/lib/unifi_network.php');
  assert.match(code, /const MP_UNIFI_NETWORK_RETRY_SEC = 1800;/);
  assert.match(code, /\$failure !== '' && \$failure !== 'reader_budget' && \$sinceTry !== null && \$sinceTry < MP_UNIFI_NETWORK_RETRY_SEC/);
  const store = read('portal/lib/unifi_store.php');
  assert.match(store, /unifi_snapshot_networks\(unifi_snapshot_keep_uplinks\(unifi_snapshot\(\$reader, \$row\['unifi_site_id'\]\),/);
  assert.match(code, /function unifi_snapshot_networks\([^)]*\): array\n\{[\s\S]*?catch \(Throwable \$e\) \{ \$result = \['status' => 'invalid_response', 'list' => \[\]\]; \}/);
  assert.match(code, /'~\^\/v1\/sites\/' \. \$uuid \. '\/\(\?:devices\|networks\)\/' \. \$uuid \. '\$~D'/);
});
test('which due UniFi site goes first rotates each run, so the detail budget is shared fairly over time', () => {
  const cron = read('portal/cron/unifi_sync.php');
  assert.match(cron, /ORDER BY next_sync_at,id LIMIT 3/);
  assert.match(cron, /\$first = \$rows === \[\] \? 0 : intdiv\(time\(\), 60\) % count\(\$rows\);/);
  assert.match(cron, /\$rows = array_merge\(array_slice\(\$rows, \$first\), array_slice\(\$rows, 0, \$first\)\);\n\s+foreach \(\$rows as \$row\)/);
});
