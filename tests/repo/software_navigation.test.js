/* Real Software POST/redirect/GET, isolated PHP session and throwaway SQLite. No app config. */
const test = require('node:test');
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs/promises');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');

test('license save, edit, delete and validation return to the visible Licenses tab', {timeout: 30000}, async () => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'mp-software-navigation-'));
  const portal = path.resolve(__dirname, '../../portal');
  let server, serverError = '', log = '', cookie = '';
  try {
    for (const dir of ['lib', 'public', 'sessions']) await fs.mkdir(path.join(root, dir));
    for (const file of ['public/software.php', 'lib/software_inventory_view.php', 'lib/client_filter.php']) {
      await fs.copyFile(path.join(portal, file), path.join(root, file));
    }
    await fs.writeFile(path.join(root, 'lib/render.php'), `<?php
session_save_path(__DIR__.'/../sessions'); session_start();
const MP_ASSET_VER='fixture';
function enforce_https():void{}
function require_login():array{return ['id'=>1,'role'=>$_SERVER['HTTP_X_FIXTURE_ROLE']??'admin'];}
function csrf_token():string{return $_SESSION['csrf']='fixture-only';}
function csrf_check():void{if(($_POST['csrf']??null)!==($_SESSION['csrf']??'')){http_response_code(403);exit;}}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
require_once ${JSON.stringify(path.join(portal, 'tests', 'page_head_standin.php'))}; eval(render_functions_source(['mp_crumbs', 'mp_page_head']));
function layout_header(...$args):void{}
function mp_nav_icon(string $name):string{return '<svg class="nav-ico"></svg>';}
function layout_footer():void{}
function audit(...$args):void{}
function tenant_require():int{return 1;}
function db():PDO{static $p;if($p)return $p;
 $p=new PDO('sqlite:'.__DIR__.'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $p->exec('CREATE TABLE IF NOT EXISTS software_licenses (id INTEGER PRIMARY KEY,tenant_id INTEGER,product TEXT,vendor TEXT,match_name TEXT,seats INTEGER,license_key TEXT,expires_at TEXT,notes TEXT,created_by INTEGER)');
 $p->exec('CREATE TABLE IF NOT EXISTS clients (id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT)');return $p;}
function tenant_query(PDO $p,string $sql,array $args=[]):PDOStatement{$s=$p->prepare($sql);$s->execute($args);return $s;}
function tenant_prepare(PDO $p,string $sql):PDOStatement{return $p->prepare($sql);}
`);
    await fs.writeFile(path.join(root, 'lib/tenancy.php'), '<?php');
    await fs.writeFile(path.join(root, 'lib/software.php'), `<?php
function software_inventory_computers():array{return [];}
function licenses_list():array{return db()->query('SELECT *,0 AS seats_used FROM software_licenses WHERE tenant_id=1')->fetchAll();}
`);
    const probe = net.createServer(); probe.listen(0, '127.0.0.1'); await once(probe, 'listening');
    const port = probe.address().port; await new Promise(resolve => probe.close(resolve));
    const base = 'http://127.0.0.1:' + port + '/';
    server = spawn(process.env.MP_PHP_BINARY || 'php', ['-S', '127.0.0.1:' + port, '-t', path.join(root, 'public')], {stdio:['ignore','ignore','pipe']});
    server.on('error', e => { serverError = e.message; });
    server.stderr.on('data', b => { log += b; });
    const request = async (url, options = {}) => {
      const response = await fetch(base + url, {redirect:'manual', ...options, headers:{Cookie:cookie, ...options.headers}});
      const setCookie = response.headers.get('set-cookie'); if (setCookie) cookie = setCookie.split(';')[0];
      return response;
    };
    let ready = false;
    for (let i=0;i<50;i++) {
      if (serverError) throw Error(serverError);
      try {const r=await request('software.php'); if(r.ok) {await r.text(); ready=true; break;}} catch {}
      await new Promise(r=>setTimeout(r,100));
    }
    assert.ok(ready, log);
    const post = async (fields, message, headers = {}) => {
      const r = await request('software.php?tab=licences', {method:'POST', body:new URLSearchParams({csrf:'fixture-only', ...fields}), headers});
      assert.equal(r.status,302); assert.equal(r.headers.get('location'),'software.php?tab=licences'); await r.text();
      const landing = await request(r.headers.get('location')); assert.equal(landing.status,200);
      const html = await landing.text();
      assert.match(html, /<section[^>]*id="sw-licences"\s*>/);
      assert.match(html, /<section[^>]*id="sw-installed" hidden>/);
      assert.match(html, /aria-current="page">Licenses<\/a>/);
      assert.ok(html.includes(message), message);
      return html;
    };
    let html = await post({action:'license_save',product:'Example Editor',seats:'5'}, 'License saved.');
    assert.ok(html.includes('<b>Example Editor</b>'));
    html = await post({action:'license_save',id:'1',product:'Example Editor Updated',seats:'6'}, 'License saved.');
    assert.ok(html.includes('<b>Example Editor Updated</b>'));
    await post({action:'license_save',product:''}, 'Product name is required.');
    await post({action:'license_save',product:'Forbidden Test'}, 'Only admins can manage licenses.', {'X-Fixture-Role':'tech'});
    html = await post({action:'license_delete',id:'1'}, 'License deleted.');
    assert.ok(!html.includes('<b>Example Editor Updated</b>'));
    assert.ok(html.includes('<b>No licenses tracked yet</b>'));
    assert.doesNotMatch(log, /PHP (?:Warning|Fatal error|Parse error)/);
  } finally {
    if (server && server.exitCode === null && server.pid) {const exited=once(server,'exit'); server.kill(); await exited;}
    await fs.rm(root, {recursive:true,force:true});
  }
});
