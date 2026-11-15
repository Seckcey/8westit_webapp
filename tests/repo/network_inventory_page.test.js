'use strict';

/**
 * Executes the real "All devices" page (portal/public/network_inventory.php) with its real libraries
 * under PHP's built-in server: only sign-in, the page frame and the database are stand-ins (SQLite in
 * memory, with the same columns). An administrator sees this client's merged devices, escaped; a
 * technician is refused; another tenant's client and any other address are not pages; nothing warns.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const { spawn } = require('node:child_process');
const { once } = require('node:events');

test('the All devices page runs for an administrator, refuses everyone else and shows only this client', { timeout: 30000 }, async () => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'mp-network-inventory-page-'));
  const portal = path.resolve(__dirname, '../../portal');
  let server, serverError = '', log = '';
  try {
    for (const dir of ['lib', 'public', 'sessions']) await fs.mkdir(path.join(root, dir));
    for (const file of ['public/network_inventory.php', 'lib/network_inventory.php', 'lib/network_inventory_merge.php', 'lib/network_inventory_view.php',
      'lib/network_navigation.php', 'lib/unifi_network.php', 'lib/client_dashboard.php']) await fs.copyFile(path.join(portal, file), path.join(root, file));
    await fs.writeFile(path.join(root, 'lib/tenancy.php'), '<?php');
    await fs.writeFile(path.join(root, 'lib/render.php'), `<?php
session_save_path(__DIR__.'/../sessions'); session_start();
const MP_ASSET_VER='fixture';
function enforce_https():void{}
function require_login(?string $r=null):array{return ['id'=>1,'role'=>$_SERVER['HTTP_X_FIXTURE_ROLE']??'admin'];}
function require_admin(?string $r=null):array{$u=require_login($r);if($u['role']!=='admin'){http_response_code(403);exit('This page is for administrators only.');}return $u;}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
require_once ${JSON.stringify(path.join(portal, 'tests', 'page_head_standin.php'))}; eval(render_functions_source(['mp_crumbs', 'mp_page_head', 'mp_tabs', 'mp_tab_family']));
function cfg(string $key,$default=null){return $default;}
function layout_header(string $title,...$args):void{echo '<title>'.e($title).'</title>';}
function layout_footer():void{echo '<!-- footer -->';}
function tenant_require():int{return 1;}
function db():PDO{static $p;if($p)return $p;
 $p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $p->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);
 CREATE TABLE agents (id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,hostname TEXT,display_name TEXT,local_ip TEXT,last_seen_at TEXT,heartbeat_secs INTEGER,is_archived INTEGER);
 CREATE TABLE inventory (agent_id INTEGER PRIMARY KEY,data_json TEXT);
 CREATE TABLE lan_nodes (id INTEGER PRIMARY KEY,client_id INTEGER,agent_id INTEGER,ip TEXT,mac TEXT,hostname TEXT,os_guess TEXT,open_ports TEXT,is_online INTEGER,is_gateway INTEGER,matched_agent_id INTEGER,last_seen_at TEXT);
 CREATE TABLE network_devices (id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,sys_name TEXT,vendor TEXT,model TEXT,base_mac TEXT,device_status TEXT,last_seen_at TEXT);
 CREATE TABLE network_device_addresses (id INTEGER PRIMARY KEY,tenant_id INTEGER,device_id INTEGER,ip_address TEXT,is_primary INTEGER);
 CREATE TABLE unifi_connections (id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,last_success_at TEXT,snapshot_json TEXT);
 INSERT INTO clients VALUES (10,1,'Example & Studio'),(20,2,'Foreign Studio');
 INSERT INTO agents VALUES (1,1,10,'front-desk','FRONT-DESK','192.0.2.20',datetime('now','-1 minutes'),60,0),(2,2,20,'FOREIGN-PC','','192.0.2.20',datetime('now','-1 minutes'),60,0);
 INSERT INTO inventory VALUES (1,'{\\"network\\":[{\\"mac\\":\\"AA:BB:CC:00:00:01\\"}]}');
 INSERT INTO lan_nodes VALUES (1,10,1,'192.0.2.1','EE:00:00:00:00:01','gateway','','',1,1,NULL,datetime('now','-2 minutes')),(2,20,2,'192.0.2.50','CC:00:00:00:00:50','FOREIGN-PRINTER','','',1,0,NULL,datetime('now','-2 minutes'));
 INSERT INTO network_devices VALUES (5,1,10,'closet-switch','Ubiquiti','USW','aa:00:00:00:00:02','reachable',datetime('now','-3 minutes')),(6,2,20,'FOREIGN-SWITCH','','','','reachable',datetime('now','-3 minutes'));
 INSERT INTO network_device_addresses VALUES (1,1,5,'192.0.2.2',1),(2,2,6,'192.0.2.2',1);
 INSERT INTO unifi_connections VALUES (1,1,10,datetime('now','-1 minutes'),'{\\"devices\\":[{\\"id\\":\\"0a000000-0000-4000-8000-000000000001\\",\\"name\\":\\"<b>Gateway</b>\\",\\"state\\":\\"ONLINE\\",\\"ip\\":\\"192.0.2.1\\",\\"mac\\":\\"ee:00:00:00:00:01\\",\\"features\\":[\\"gateway\\"]}],\\"clients\\":[{\\"id\\":\\"0a000000-0000-4000-8000-000000000002\\",\\"name\\":\\"laptop wifi\\",\\"type\\":\\"WIRELESS\\",\\"ip\\":\\"192.0.2.120\\",\\"mac\\":\\"aa:bb:cc:00:00:01\\"}]}'),(2,2,20,datetime('now','-1 minutes'),'{\\"devices\\":[{\\"id\\":\\"0a000000-0000-4000-8000-000000000003\\",\\"name\\":\\"FOREIGN-AP\\",\\"state\\":\\"ONLINE\\",\\"ip\\":\\"192.0.2.3\\",\\"mac\\":\\"aa:00:00:00:00:03\\",\\"features\\":[\\"accessPoint\\"]}]}');
 ALTER TABLE agents ADD COLUMN site_id INTEGER; ALTER TABLE network_devices ADD COLUMN site_id INTEGER; ALTER TABLE unifi_connections ADD COLUMN local_site_id INTEGER;
 UPDATE agents SET site_id=1 WHERE id=1; UPDATE network_devices SET site_id=1 WHERE id=5; UPDATE unifi_connections SET local_site_id=1 WHERE id=1;");return $p;}
function tenant_prepare(PDO $p,string $sql,?int $t=null):PDOStatement{return $p->prepare($sql);}
function tenant_query(PDO $p,string $sql,array $args=[],?int $t=null):PDOStatement{$s=$p->prepare($sql);$s->execute($args);return $s;}
`);
    const probe = net.createServer(); probe.listen(0, '127.0.0.1'); await once(probe, 'listening');
    const port = probe.address().port; await new Promise((resolve) => probe.close(resolve));
    server = spawn(process.env.MP_PHP_BINARY || 'php', ['-S', '127.0.0.1:' + port, '-t', path.join(root, 'public')], { stdio: ['ignore', 'ignore', 'pipe'] });
    server.on('error', (e) => { serverError = e.message; }); server.stderr.on('data', (b) => { log += b; });
    const get = async (query, role = 'admin') => {
      const r = await fetch(`http://127.0.0.1:${port}/network_inventory.php${query}`, { redirect: 'manual', headers: { 'X-Fixture-Role': role } });
      return { status: r.status, html: await r.text() };
    };
    let ready = false;
    for (let i = 0; i < 50; i++) {
      if (serverError) throw Error(serverError);
      try { const r = await get('?id=10'); if (r.status === 200) { ready = true; break; } } catch {}
      await new Promise((r) => setTimeout(r, 100));
    }
    assert.ok(ready, log);

    const page = await get('?id=10');
    assert.equal(page.status, 200);
    assert.match(page.html, /<title>All devices - Example &amp; Studio<\/title>/);
    assert.match(page.html, /<a href="network_inventory\.php\?id=10" aria-current="page">All devices<\/a>/);
    assert.match(page.html, /<a class="seg-btn is-on" href="network_integrations\.php\?id=10" aria-current="page">Network<\/a>/, "the client's row leads, with Network marked");
    assert.match(page.html, /<th scope="row"><a href="agent\.php\?id=1">FRONT-DESK<\/a><\/th>/, 'the computer names its row');
    assert.match(page.html, /<dt>Other address<\/dt><dd>192\.0\.2\.120<\/dd>/, "the computer's Wi-Fi sighting joined it through its adapter MAC");
    assert.match(page.html, /&lt;b&gt;Gateway&lt;\/b&gt;/, 'a UniFi name is escaped');
    assert.ok(!page.html.includes('<b>Gateway</b>'));
    assert.match(page.html, /<th scope="row">closet-switch<\/th>/);
    assert.match(page.html, /<a href="network_inventory\.php\?id=10" aria-current="true">All <b>3<\/b><\/a>/);
    assert.ok(!/FOREIGN/.test(page.html), "no other tenant's computer, scan node, SNMP device or UniFi device");

    const filtered = await get('?id=10&seen=SNMP');
    assert.equal(filtered.status, 200);
    assert.match(filtered.html, /aria-current="true">SNMP <b>1<\/b><\/a>/);
    assert.equal((filtered.html.match(/<th scope="row">/g) || []).length, 1);

    const tech = await get('?id=10', 'tech');
    assert.equal(tech.status, 403);
    assert.ok(!tech.html.includes('FRONT-DESK') && !tech.html.includes('closet-switch'));

    for (const query of ['?id=20', '?id=10&seen=Westy', '?seen=SNMP&id=10', '?id=10&x=1', '?id=010', '', '?id=10&seen=SNMP&seen=SNMP']) {
      const r = await get(query);
      assert.equal(r.status, 404, query);
      assert.match(r.html, /This client is not available\./, query);
      assert.ok(!r.html.includes('FOREIGN') && !r.html.includes('FRONT-DESK'), query);
    }
    assert.doesNotMatch(log, /PHP (?:Warning|Notice|Deprecated|Fatal error|Parse error)/, log);
  } finally {
    if (server && server.exitCode === null && server.pid) { const exited = once(server, 'exit'); server.kill(); await exited; }
    await fs.rm(root, { recursive: true, force: true });
  }
});
