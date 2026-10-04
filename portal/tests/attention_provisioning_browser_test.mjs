/** Real attention page, action handler and provisioning forms. Synthetic auth/SQLite; no external calls. */
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,copyFile,cp,writeFile,rm} from 'node:fs/promises';
import {createRequire} from 'node:module';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
const require=createRequire(import.meta.url);
const {chromium}=require('playwright');
const portal=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const root=await mkdtemp(path.join(os.tmpdir(),'mp-attention-browser-'));
const shots=process.env.MP_ATTENTION_SCREENSHOTS||path.join(os.tmpdir(),'mp-attention-shots');
let server,browser;const errors=[];
const shell=`<?php
session_start();define('MP_ASSET_VER','test');
function db():PDO {static $db;if(!$db){$db=new PDO('sqlite:'.__DIR__.'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,tenant_id INTEGER,role TEXT,is_active INTEGER);CREATE TABLE IF NOT EXISTS clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);CREATE TABLE IF NOT EXISTS agents(id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,hostname TEXT,display_name TEXT,is_archived INTEGER);CREATE TABLE IF NOT EXISTS alerts(id INTEGER PRIMARY KEY,agent_id INTEGER,rule_key TEXT,status TEXT,severity TEXT,message TEXT,opened_at TEXT);CREATE TABLE IF NOT EXISTS alert_ignores(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,scope TEXT,agent_id INTEGER,client_id INTEGER,alert_id INTEGER,rule_key TEXT,created_by INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,restored_by INTEGER,restored_at TEXT);INSERT OR IGNORE INTO users VALUES(1,1,'admin',1);INSERT OR IGNORE INTO clients VALUES(1,1,'Example Dental');INSERT OR IGNORE INTO agents VALUES(10,1,1,'FRONT-DESK','Front desk',0),(11,1,1,'BACK-OFFICE','Back office',0);INSERT OR IGNORE INTO alerts VALUES(100,10,'disk_pct:C:','open','warning','Storage almost full','2026-09-22 12:00:00'),(101,11,'disk_pct:C:','open','warning','Storage almost full','2026-09-22 12:00:00')");}return $db;}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function enforce_https():void{}
function require_login():array{return ['id'=>1,'role'=>'admin'];}
function tenant_require():int{return 1;}
function tenant_effective():int{return 1;}
function tenant_prepare(PDO $db,string $sql,?int $t=null):PDOStatement{return $db->prepare($sql);}
function tenant_query(PDO $db,string $sql,array $p):PDOStatement{$s=$db->prepare($sql);$s->execute($p);return $s;}
function mp_active_tenant_write(PDO $db,int $t,callable $fn):mixed{$db->beginTransaction();try{$r=$fn($db);$db->commit();return $r;}catch(Throwable $e){$db->rollBack();throw $e;}}
function csrf_token():string{return 'synthetic-csrf';}
function csrf_check():void{if(($_POST['csrf']??'')!==csrf_token()){http_response_code(403);exit('CSRF required');}}
function audit(...$args):void{}
function rt_enabled():bool{return false;}
function agent_is_online_with_presence(array $a,array $live):bool{return true;}
function patch_enabled():bool{return false;}
function westy_queue_enabled():bool{return false;}
function westy_queue_installed(PDO $pdo):bool{return false;}
// This attention/provisioning fixture has no installed Westy policy or queue schema.
function westy_policy_read(PDO $pdo):?array{return null;}
function alerts_list(...$args):array{return alert_ignore_attach(db(),1,db()->query('SELECT a.*,g.tenant_id,g.client_id FROM alerts a JOIN agents g ON g.id=a.agent_id')->fetchAll());}
function layout_header(string $title,array $user):void{echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).'</title><link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/experience.css"></head><body><main class="container">';}
function layout_footer():void{echo '</main></body></html>';}
`;
try {
 await mkdir(path.join(root,'lib'));await mkdir(path.join(root,'public'));await mkdir(shots,{recursive:true});
 await writeFile(path.join(root,'lib','fixture.php'),shell);
 for(const name of ['render','auth','tenancy','realtime','patch','westy_workflow','westy_alert_queue']) await writeFile(path.join(root,'lib',name+'.php'),"<?php require_once __DIR__.'/fixture.php';");
 for(const name of ['alert_ignore','work_queue','activity_events','operator_language','bitdefender_provisioning']) await copyFile(path.join(portal,'lib',name+'.php'),path.join(root,'lib',name+'.php'));
 await writeFile(path.join(root,'lib','bitdefender_customers.php'),'<?php');
 for(const name of ['work_queue','attention_action']) await copyFile(path.join(portal,'public',name+'.php'),path.join(root,'public',name+'.php'));
 await cp(path.join(portal,'public','assets','css'),path.join(root,'public','assets','css'),{recursive:true});
 await mkdir(path.join(root,'public','assets','js'));
 await copyFile(path.join(portal,'public','assets','js','westy_queue_selection.js'),path.join(root,'public','assets','js','westy_queue_selection.js'));
 await writeFile(path.join(root,'public','provision_fixture.php'),`<?php require_once __DIR__.'/../lib/fixture.php';require_once __DIR__.'/../lib/bitdefender_provisioning.php';layout_header('Bitdefender creation',['role'=>'admin']);echo '<link rel="stylesheet" href="assets/css/bitdefender.css"><div class="bd-workspace">';mp_bd_provision_render(['canProvision'=>true,'client'=>['id'=>1,'name'=>'Example Dental']],($_GET['kind']??'company'));echo '</div>';layout_footer();`);
 await writeFile(path.join(root,'public','bitdefender_provision.php'),`<?php require_once __DIR__.'/../lib/fixture.php';require_once __DIR__.'/../lib/bitdefender_provisioning.php';csrf_check();$p=mp_bd_provision_payload($_POST,require_login());if(!$p){http_response_code(400);exit('Invalid form');}header('Content-Type: application/json');echo json_encode($p);`);
 server=spawn(process.env.MP_PHP_BINARY||'php',['-S','127.0.0.1:18974','-t',path.join(root,'public')],{stdio:['ignore','ignore','pipe']});
 let stderr='';server.stderr.on('data',v=>stderr+=v);
 const base='http://127.0.0.1:18974';
 for(let i=0;i<50;i++){try{if((await fetch(base+'/work_queue.php')).ok)break;}catch{}await new Promise(r=>setTimeout(r,100));if(i===49)throw Error(stderr);}
 browser=await chromium.launch({headless:true});
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:1000}});page.on('pageerror',e=>errors.push(e.message));
  page.on('console',message=>{if(message.type()==='error')errors.push(message.text());});
  await page.goto(base+'/work_queue.php');
  assert.equal(await page.locator('#westy-selection').count(),0,'unavailable policy does not expose queue controls');
  assert.equal(await page.getByText(/^Automatic alert investigation is/).count(),0,'unavailable policy does not claim automatic investigation');
  assert.equal(await page.locator('tr[data-kind="alert"]').count(),2);
  await page.locator('.attention-ignore summary').first().click();
  for(const name of ['Ignore Once','Ignore for this Device','Ignore for this Client']) assert.ok(await page.getByRole('button',{name,exact:true}).first().isVisible());
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'attention horizontal overflow');
  await page.screenshot({path:path.join(shots,'attention-'+width+'.png'),fullPage:true});
  await page.getByRole('button',{name:'Ignore for this Client',exact:true}).first().click();
  assert.equal(await page.locator('tr[data-kind="alert"]').count(),0);
  await page.reload();assert.equal(await page.locator('tr[data-kind="alert"]').count(),0);
  await page.getByRole('link',{name:/Manage ignored alerts/}).click();
  assert.equal(await page.locator('[aria-current="page"]').count(),1);
  await page.getByRole('button',{name:'Restore',exact:true}).click();
  await page.getByRole('link',{name:/Current work/}).click();
  assert.equal(await page.locator('tr[data-kind="alert"]').count(),2);
  for(const kind of ['company','package']){
   await page.goto(base+'/provision_fixture.php?kind='+kind);await page.locator('summary').click();
   assert.equal(await page.locator('[name="client_id"]').inputValue(),'1');
   const phrase=kind==='company'?'CREATE BITDEFENDER CLIENT':'CREATE BITDEFENDER PACKAGE';
   await page.locator('[name="confirmation"]').fill(phrase);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'provisioning horizontal overflow');
   await page.screenshot({path:path.join(shots,kind+'-'+width+'.png'),fullPage:true});
   await page.locator('button[type="submit"]').click();
   const payload=JSON.parse(await page.locator('body').innerText());assert.equal(payload.confirmation,phrase);assert.equal(payload.actor.role,'admin');
   if(kind==='package'){assert.equal(payload.modules.antimalware,true);assert.equal(payload.modules.edrSensor,true);assert.equal(payload.remove_competitors,false);}
  }
  await page.close();
 }
 assert.deepEqual(errors,[]);assert.ok(!/PHP (Warning|Fatal|Parse)/.test(stderr),stderr);
 console.log('PASS: desktop/mobile dropdown, durable client ignore, restore, creation forms and submitted payloads; no browser/PHP errors.');
} finally {await browser?.close();server?.kill();await rm(root,{recursive:true,force:true});}
