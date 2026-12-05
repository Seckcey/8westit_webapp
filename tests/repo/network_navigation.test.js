/* Actual Network page and SQL over two synthetic workspaces; loopback HTTP, no app config or jobs. */
const test = require('node:test');
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs/promises');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');

test('Network retains a validated client after POST and excludes foreign unassigned nodes', {timeout:30000}, async () => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'mp-network-navigation-'));
  const portal = path.resolve(__dirname, '../../portal');
  let server, serverError='', log='', cookie='';
  try {
    for (const dir of ['lib','public','sessions']) await fs.mkdir(path.join(root,dir));
    for (const file of ['public/network.php','lib/network_navigation.php','lib/client_filter.php','lib/client_dashboard.php',
      'lib/lan_install.php','lib/windows_package.php','lib/endpoint_shell_policy.php']) await fs.copyFile(path.join(portal,file),path.join(root,file));
    await fs.writeFile(path.join(root,'lib/render.php'), `<?php
session_save_path(__DIR__.'/../sessions'); session_start();
const MP_ASSET_VER='fixture';
function enforce_https():void{}
function require_login():array{return ['id'=>1,'role'=>$_SERVER['HTTP_X_FIXTURE_ROLE']??'admin'];}
function csrf_token():string{return $_SESSION['csrf']='fixture-only';}
function csrf_check():void{if(($_POST['csrf']??null)!==($_SESSION['csrf']??'')){http_response_code(403);exit;}}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
require_once ${JSON.stringify(path.join(portal, 'tests', 'page_head_standin.php'))}; eval(render_functions_source(['mp_crumbs', 'mp_page_head', 'mp_tabs', 'mp_tab_family']));
function cfg(string $key,$default=null){return $default;}
function layout_header(...$args):void{}
function layout_footer():void{}
function tenant_require():int{return 1;}
function time_ago($v):string{return '1m ago';}
function agent_is_online(array $a):bool{return true;}
function db():PDO{static $p;if($p)return $p;
 $p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $p->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);
 CREATE TABLE agents (id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,hostname TEXT,local_ip TEXT,last_seen_at TEXT,heartbeat_secs INTEGER,is_archived INTEGER);
 CREATE TABLE lan_nodes (id INTEGER PRIMARY KEY,client_id INTEGER,agent_id INTEGER,ip TEXT,mac TEXT,hostname TEXT,is_online INTEGER,is_gateway INTEGER,matched_agent_id INTEGER,os_guess TEXT,open_ports TEXT,last_seen_at TEXT);
 CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY,client_id INTEGER,label TEXT,site TEXT,bundle_rustdesk INTEGER,expires_at TEXT,is_active INTEGER);
 CREATE TABLE jobs (id INTEGER PRIMARY KEY,agent_id INTEGER,payload TEXT,status TEXT,output TEXT,finished_at TEXT,job_type TEXT);
 INSERT INTO clients VALUES (10,1,'Example Studio'),(11,1,'Example Workshop'),(20,2,'Foreign Studio');
 INSERT INTO agents VALUES (1,1,10,'SCAN-A','192.0.2.1','2026-01-01',60,0),(2,1,NULL,'SCAN-B','198.51.100.1','2026-01-01',60,0),(3,2,NULL,'FOREIGN-SCAN','203.0.113.1','2026-01-01',60,0),(4,2,20,'FOREIGN-ASSIGNED','203.0.113.2','2026-01-01',60,0);
 INSERT INTO lan_nodes VALUES (1,10,1,'192.0.2.2','02:00:00:00:00:01','OWN-ASLEEP',0,0,NULL,'Windows','','2026-01-01'),(2,10,1,'192.0.2.3','','OWN-ONLINE',1,0,NULL,'Windows','','2026-01-01'),(3,NULL,2,'198.51.100.2','','OWN-UNASSIGNED',1,0,NULL,'Unknown','','2026-01-01'),(4,NULL,3,'203.0.113.3','','FOREIGN-UNASSIGNED',1,0,NULL,'Unknown','','2026-01-01'),(5,20,4,'203.0.113.4','','FOREIGN-NODE',1,0,NULL,'Unknown','','2026-01-01'),(6,NULL,999,'203.0.113.5','','ORPHAN-NODE',1,0,NULL,'Unknown','','2026-01-01');
 INSERT INTO enrollment_keys VALUES (1,10,'Example enrollment','Office',0,NULL,1);");return $p;}
function tenant_prepare(PDO $p,string $sql):PDOStatement{return $p->prepare($sql);}
function tenant_query(PDO $p,string $sql,array $args=[]):PDOStatement{$s=$p->prepare($sql);$s->execute($args);return $s;}
`);
    for (const file of ['tenancy','installer_delivery','update','jobs']) await fs.writeFile(path.join(root,'lib',file+'.php'),'<?php');
    await fs.writeFile(path.join(root,'lib/snmp_monitoring_gate_notice.php'),'<?php function snmp_monitoring_gate_notice(array $u,int $t,?int $c=null):?array{return null;} function render_snmp_monitoring_gate_notice(?array $s):void{}');
    await fs.writeFile(path.join(root,'lib/lan.php'), `<?php
function lan_enabled():bool{return ($_SERVER['HTTP_X_FIXTURE_ACTIONS']??'')!=='off';}
function lan_scan_interval_hours():int{return 6;}
function lan_subnet24(string $ip):string{return substr($ip,0,strrpos($ip,'.'));}
`);
    await fs.writeFile(path.join(root,'lib/lan_deploy.php'), `<?php
function lan_deploy_enabled():bool{return ($_SERVER['HTTP_X_FIXTURE_ACTIONS']??'')!=='off';}
function ld_creds_all(PDO $p):array{return [10=>[['id'=>1,'label'=>'Example sign-in','username'=>'EXAMPLE\\\\operator']]];}
function lan_node_deployable(array $n):bool{return $n['is_online'] && $n['os_guess']==='Windows' && !$n['matched_agent_id'];}
`);
    const probe=net.createServer(); probe.listen(0,'127.0.0.1'); await once(probe,'listening');
    const port=probe.address().port; await new Promise(resolve=>probe.close(resolve));
    const base='http://127.0.0.1:'+port+'/';
    server=spawn(process.env.MP_PHP_BINARY||'php',['-S','127.0.0.1:'+port,'-t',path.join(root,'public')],{stdio:['ignore','ignore','pipe']});
    server.on('error',e=>{serverError=e.message;}); server.stderr.on('data',b=>{log+=b;});
    const request=async(url,options={})=>{
      const response=await fetch(base+url,{redirect:'manual',...options,headers:{Cookie:cookie,...options.headers}});
      const setCookie=response.headers.get('set-cookie'); if(setCookie)cookie=setCookie.split(';')[0];
      return response;
    };
    let ready=false;
    for(let i=0;i<50;i++){
      if(serverError)throw Error(serverError);
      try{const r=await request('network.php');if(r.ok){await r.text();ready=true;break;}}catch{}
      await new Promise(r=>setTimeout(r,100));
    }
    assert.ok(ready,log);
    const get=async(query,headers={})=>{const r=await request('network.php'+query,{headers});assert.equal(r.status,200);return r.text();};
    const list=await get('');
    assert.match(list,/<a href="network.php\?client=10">Example Studio<\/a>/);
    assert.ok(!list.includes('Foreign Studio'));
    const client=await get('?client=10');
    assert.ok(client.includes('>Monitored devices</a>'));
    // One client's network is that client's Network tab for an administrator: the client's crumb and row lead,
    // Network marked, and the crumb replaces the head's Back button. A technician's row has no Network tab, so
    // a technician keeps today's head: no client row, and Back to client.
    assert.ok(client.includes('<div class="client-lead no-print"><nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="clients.php">Clients &amp; computers</a></li>'),"admin: the client's crumb leads");
    assert.ok(client.includes('<a class="seg-btn is-on" href="network_integrations.php?id=10" aria-current="page">Network</a>'),"admin: the client's row, Network marked");
    assert.ok(client.indexOf('client-lead')<client.indexOf('network-source-head') && client.indexOf('network-source-head')<client.indexOf('aria-label="Network sources"'),"admin: the client's row, then the network head, then its sources");
    assert.ok(client.includes('<div class="page-head network-source-head"><div class="page-head-copy"><h1>Network: Example Studio</h1></div></div>') && (client.match(/<h1/g)||[]).length===1,"admin: the network head is the one page head (mp_page_head), its one h1, no Back button");
    assert.ok(!client.includes('>Back to client</a>'),'admin: the crumb is the way back to the client');
    const techClient=await get('?client=10',{'X-Fixture-Role':'tech'});
    assert.ok(!techClient.includes('client-lead') && !techClient.includes('mp-tabs') && techClient.includes('>Back to client</a>'),"tech: today's head, no client row");
    assert.ok(techClient.includes('Network: Example Studio') && !techClient.includes('network_integrations.php'),'tech: the network head and no administrator source');
    assert.ok(techClient.includes('<h1>Network: Example Studio</h1></div><div class="page-head-actions"><a class="btn-ghost" href="client.php?id=10">Back to client</a></div>'),'tech: the page head, with Back to client as its action');
    const unassignedHead=await get('?client=0');
    assert.ok(!unassignedHead.includes('client-lead') && unassignedHead.includes('>All clients</a>'),'Unassigned is no client: no client row');
    const forms=[...client.matchAll(/<form method="post"[\s\S]*?<\/form>/g)].map(m=>m[0]);
    assert.equal(forms.length,5,'credential add/delete, scan, deploy and wake forms are rendered');
    for(const form of forms) assert.match(form,/<input type="hidden" name="client" value="10">/);
    for(const role of ['admin','tech']){
      const unassigned=await get('?client=0',{'X-Fixture-Role':role});
      assert.ok(unassigned.includes('OWN-UNASSIGNED'));
      for(const hidden of ['FOREIGN-UNASSIGNED','FOREIGN-NODE','ORPHAN-NODE','OWN-ONLINE'])assert.ok(!unassigned.includes(hidden),role+': '+hidden);
      const foreign=await get('?client=20',{'X-Fixture-Role':role});
      assert.ok(!foreign.includes('FOREIGN-NODE') && !foreign.includes('FOREIGN-UNASSIGNED'));
      // Another MSP's client, or a client that does not exist, is never chosen: the list shows every client
      // of this MSP, and no client's row or crumb (D7).
      for (const [what,page] of [['another MSP\'s client',foreign],['a client that does not exist',await get('?client=999',{'X-Fixture-Role':role})]]) {
        assert.ok(!page.includes('client-lead') && !page.includes('mp-tabs') && !page.includes('Foreign Studio'),role+': '+what+' shows no client row');
        assert.ok(page.includes('href="network.php?client=10">Example Studio</a>'),role+': '+what+' shows the list of this MSP\'s clients instead');
      }
    }
    // Disabled action switches exercise the real handlers without issuing any job or installation.
    for(const action of ['scan_now','wol_send','deploy']){
      const r=await request('network.php?client=10',{method:'POST',headers:{'X-Fixture-Actions':'off'},body:new URLSearchParams({csrf:'fixture-only',action,client:'10'})});
      assert.equal(r.status,302);assert.equal(r.headers.get('location'),'network.php?client=10');await r.text();
      const landing=await request(r.headers.get('location'));assert.equal(landing.status,200);
      const html=await landing.text();assert.ok(html.includes('Network: Example Studio'));
      assert.ok(html.includes('OWN-ONLINE') && !html.includes('FOREIGN-UNASSIGNED'));
      assert.match(html,/aria-current="page">Found by scan<\/a>/);
    }
    for(const value of ['20','999','0','-1','not-a-client','10&amp;next=elsewhere',null,['10']]){
      const body=new URLSearchParams({csrf:'fixture-only',action:'scan_now'});
      if(Array.isArray(value))body.set('client[]',value[0]);else if(value!==null)body.set('client',value);
      const r=await request('network.php?client=10',{method:'POST',headers:{'X-Fixture-Actions':'off'},body});
      assert.equal(r.status,302);assert.equal(r.headers.get('location'),'network.php',String(value));await r.text();
    }
    assert.doesNotMatch(log,/PHP (?:Warning|Fatal error|Parse error)/);
  } finally {
    if(server && server.exitCode===null && server.pid){const exited=once(server,'exit');server.kill();await exited;}
    await fs.rm(root,{recursive:true,force:true});
  }
});
