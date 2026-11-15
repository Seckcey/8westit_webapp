'use strict';
/**
 * Audit D, D7: a client's network pages are led by the client's crumb and row of tabs, with Network marked.
 *
 * This runs the REAL unifi_network.php and network_device_scan.php, with the real client lead
 * (lib/client_dashboard.php), the real network head (lib/network_navigation.php), the real UniFi view and
 * the real page head and tabs from lib/render.php, over a synthetic client list on loopback HTTP. Only
 * sign-in, the database and each page's own data reads are stand-ins: the UniFi page reads no connection,
 * and Device scan reports itself unavailable, so neither page needs its schema. Nothing is written.
 *
 * What it proves, for each page:
 *   - an administrator gets the client's crumb and row first, with Network marked, then the network head
 *     without a Back button (the crumb is the way back), then the network sources with this page marked;
 *   - a technician is refused by the page itself and is shown no row;
 *   - another MSP's client, or a client that does not exist, is not found, and shows no row.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const fs = require('node:fs/promises');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');

const portal = path.resolve(__dirname, '../../portal');

test('a client\'s UniFi and Device scan pages are led by the client\'s row, for administrators only', { timeout: 30000 }, async () => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'mp-client-network-pages-'));
  let server; let serverError = ''; let log = '';
  try {
    for (const dir of ['lib', 'public', 'sessions']) await fs.mkdir(path.join(root, dir));
    for (const file of ['public/unifi_network.php', 'public/network_device_scan.php', 'lib/client_dashboard.php',
      'lib/network_navigation.php', 'lib/unifi_view.php']) await fs.copyFile(path.join(portal, file), path.join(root, file));
    await fs.writeFile(path.join(root, 'lib/render.php'), `<?php
session_save_path(__DIR__.'/../sessions'); session_start();
const MP_ASSET_VER='fixture';
const MP_SINGLE_TENANT_ID=1;
function enforce_https():void{}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function cfg(string $key,$default=null){return $default;}
function require_admin(?string $returnTo=null):array{
  $role=$_SERVER['HTTP_X_FIXTURE_ROLE']??'admin';
  if($role!=='admin'){http_response_code(403);echo 'Administrators only';exit;}
  return ['id'=>1,'tenant_id'=>2,'role'=>'admin'];
}
function csrf_token():string{return 'fixture-only';}
function csrf_check():void{http_response_code(403);exit;}
function audit(...$args):void{}
function layout_header(string $title,$user=null,bool $count=true,bool $sensitive=false):void{echo '<title>'.e($title).'</title><main>';}
function layout_footer(bool $sensitive=false):void{echo '</main>';}
function tenant_require():int{return 2;}
function tenant_prepare(PDO $p,string $sql,?int $tenant=null):PDOStatement{return $p->prepare($sql);}
function db():PDO{static $p;if($p)return $p;
  $p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  $p->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);
    INSERT INTO clients VALUES (10,2,'Example Studio'),(20,3,'Foreign Studio');");
  return $p;}
require_once ${JSON.stringify(path.join(portal, 'tests', 'page_head_standin.php'))}; eval(page_head_source());
`);
    // The UniFi page's own reads: no connection yet, no sites, nothing mapped.
    await fs.writeFile(path.join(root, 'lib/unifi_store.php'), `<?php
class UnifiReadError extends RuntimeException { public string $reason = ''; }
function unifi_config():array{return [];}
function unifi_ready(array $c):bool{return false;}
function unifi_connections(PDO $p,int $clientId):array{return [];}
function unifi_local_sites(PDO $p,int $clientId):array{return [];}
function unifi_snmp_matches(PDO $p,int $clientId,?int $site):array{return [];}
function unifi_error_message(string $reason):string{return 'UniFi could not be read.';}
`);
    await fs.writeFile(path.join(root, 'lib/unifi_account_store.php'), "<?php\nfunction unifi_account_client_sites(PDO $p,int $clientId):array{return [];}\n");
    await fs.writeFile(path.join(root, 'lib/unifi_network.php'), '<?php\n');
    // Device scan's own reads: unavailable, so it shows its head and says so, and reads nothing else.
    await fs.writeFile(path.join(root, 'lib/snmp_device_scan.php'), `<?php
function device_scan_return_path(int $clientId):string{return 'network_device_scan.php?id='.$clientId;}
// exactly the shape device_scan_status() (lib/snmp_device_scan.php) returns before its schema is installed
function device_scan_status(PDO $p,int $tenant,int $clientId):array{return ['state'=>'unavailable','range'=>null,'computer_id'=>null,'computer'=>null,'credential_id'=>null,'last_scan'=>null,'devices_found'=>0,'reasons'=>[],'ranges'=>[]];}
function device_scan_rule_words(...$args):string{return '';}
function device_scan_computer_option(...$args):string{return '';}
`);
    const probe = net.createServer(); probe.listen(0, '127.0.0.1'); await once(probe, 'listening');
    const port = probe.address().port; await new Promise((resolve) => probe.close(resolve));
    const base = 'http://127.0.0.1:' + port + '/';
    // Every PHP warning and notice is logged to the server's output here, whatever this machine's php.ini
    // says, so the check at the end means the same on every machine.
    server = spawn(process.env.MP_PHP_BINARY || 'php', ['-d', 'log_errors=1', '-d', 'error_reporting=-1', '-d', 'display_errors=0',
      '-S', '127.0.0.1:' + port, '-t', path.join(root, 'public')], { stdio: ['ignore', 'ignore', 'pipe'] });
    server.on('error', (e) => { serverError = e.message; }); server.stderr.on('data', (b) => { log += b; });
    const get = async (url, role = 'admin') => {
      const response = await fetch(base + url, { redirect: 'manual', headers: { 'X-Fixture-Role': role } });
      return { status: response.status, html: await response.text() };
    };
    let ready = false;
    for (let i = 0; i < 50 && !ready; i++) {
      if (serverError) throw Error(serverError);
      try { ready = (await get('unifi_network.php?id=10')).status !== 0; } catch { await new Promise((r) => setTimeout(r, 100)); }
    }
    assert.ok(ready, log);

    for (const [page, source] of [['unifi_network.php', 'UniFi'], ['network_device_scan.php', 'Device scan']]) {
      const admin = await get(page + '?id=10');
      assert.equal(admin.status, 200, page + ': ' + admin.html.slice(0, 600) + log);
      const lead = admin.html.indexOf('<div class="client-lead no-print">');
      assert.ok(lead >= 0, page + ': an administrator gets the client\'s lead');
      assert.ok(admin.html.includes('<li><span class="mp-crumb-sep" aria-hidden="true">/</span><a href="client.php?id=10">Example Studio</a></li>'),
        page + ': the crumb leads to the client');
      assert.ok(admin.html.includes('<a class="seg-btn is-on" href="network_integrations.php?id=10" aria-current="page">Network</a>'),
        page + ': the client\'s row has Network marked');
      assert.equal((admin.html.match(/aria-current="page"/g) || []).length, 2, page + ': one tab marked in the client\'s row, one source marked below it');
      assert.ok(lead < admin.html.indexOf('network-source-head') && admin.html.indexOf('network-source-head') < admin.html.indexOf('aria-label="Network sources"'),
        page + ': the lead, then the network head, then the network sources');
      assert.ok(admin.html.includes('<div class="page-head network-source-head"><div class="page-head-copy"><h1>Network: Example Studio</h1></div></div>')
        && (admin.html.match(/<h1/g) || []).length === 1, page + ': the network head is the one page head (mp_page_head), the page\'s one h1');
      assert.ok(!admin.html.includes('Back to client'), page + ': the crumb is the way back, so the head has no Back button');
      assert.match(admin.html, new RegExp('aria-current="page">' + source + '</a>'), page + ': the network sources mark this page');

      const tech = await get(page + '?id=10', 'tech');
      assert.equal(tech.status, 403, page + ': the page itself refuses a technician');
      assert.ok(!tech.html.includes('client-lead') && !tech.html.includes('mp-tabs'), page + ': and shows a technician no row');

      for (const id of ['20', '999']) {
        const missing = await get(page + '?id=' + id);
        assert.equal(missing.status, 404, page + ': client ' + id + ' (another MSP\'s, or none) is not found');
        assert.ok(!missing.html.includes('client-lead') && !missing.html.includes('Foreign Studio'), page + ': and shows no row and no name');
      }
    }
    assert.doesNotMatch(log, /PHP (?:Warning|Fatal error|Parse error|Deprecated)/, log);
  } finally {
    if (server && server.exitCode === null && server.pid) { const exited = once(server, 'exit'); server.kill(); await exited; }
    await fs.rm(root, { recursive: true, force: true });
  }
});
