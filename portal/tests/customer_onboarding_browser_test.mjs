/** Actual clients.php + identity engine; synthetic auth/SQLite, no ID, mail or endpoint requests. */
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,copyFile,cp,writeFile,readFile,rm,realpath} from 'node:fs/promises';
import {createRequire} from 'node:module';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
const {chromium}=createRequire(import.meta.url)('playwright');
const portal=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const parent=await realpath(os.tmpdir());
const root=await mkdtemp(path.join(parent,'mp-owner-browser-'));
const shots=process.env.MP_OWNER_SCREENSHOTS||path.join(parent,'mp-owner-shots');
let server,browser; let stderr=''; const errors=[];

// Keep the production tenancy, form, plan/apply and identity writers. Replace only
// environment/auth/render plumbing; all state lives in this disposable fixture.
const bootstrap=`<?php
function cfg($key,$default=null){return ['app_secret'=>str_repeat('synthetic-owner-secret-',4)][$key]??$default;}
function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
require_once ${JSON.stringify(path.join(portal,'tests','page_head_standin.php'))};eval(page_head_source());   // the real page head (lib/render.php)
function enforce_https():void{}
function db():PDO{static $p;return $p??=new PDO('sqlite:'.__DIR__.'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
`;
const render=`<?php
require_once __DIR__.'/bootstrap.php'; require_once __DIR__.'/tenancy.php';
session_start(); define('MP_ASSET_VER','fixture');
function require_login():array{tenant_bind((int)($_SERVER['HTTP_X_FIXTURE_TENANT']??1));return ['id'=>(int)($_SERVER['HTTP_X_FIXTURE_ACTOR']??44),'role'=>$_SERVER['HTTP_X_FIXTURE_ROLE']??'admin'];}
function csrf_token():string{return $_SESSION['csrf']??=bin2hex(random_bytes(16));}
function csrf_check():void{if(!isset($_SESSION['csrf'])||!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??''))){http_response_code(403);exit('CSRF');}}
function mp_remote_latest_receipts(PDO $p,int $tid,array $ids):array{return [];}
function layout_header($title,$user=null):void{echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.e($title).'</title><link rel="stylesheet" href="assets/w365/w365.css"><link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/experience.css"></head><body style="display:block"><main class="container" style="max-width:1200px;margin:auto;padding:24px">';}
function layout_footer():void{echo '</main></body></html>';}
`;
// Reuse the existing identity-engine fixture's table definitions, not its test data.
const schemaSource=await readFile(path.join(portal,'tests','managed_customer_identity_upgrade_test.php'),'utf8');
const schema=schemaSource.slice(schemaSource.indexOf("$pdo->exec('CREATE TABLE tenants"),schemaSource.indexOf('$write = static'))
  .replace('client_id INTEGER)', 'client_id INTEGER,tenant_id INTEGER,is_archived INTEGER,site TEXT,hostname TEXT,display_name TEXT,os_name TEXT,agent_version TEXT,last_user TEXT,capabilities_json TEXT,rustdesk_id TEXT,rustdesk_status_json TEXT,rustdesk_pass TEXT,last_seen_at TEXT,heartbeat_secs INTEGER)');
const init=`<?php require __DIR__.'/lib/bootstrap.php'; $pdo=db();
${schema}
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,role TEXT,is_active INTEGER,suite_subject TEXT);
CREATE TABLE suite_managed_providers(tenant_id INTEGER PRIMARY KEY,issuer_tenant_id INTEGER,provider_slug TEXT,owner_user_id INTEGER,owner_subject TEXT,lease_until TEXT);
INSERT INTO users VALUES(72,2,'admin',1,'synthetic-owner');
INSERT INTO suite_managed_providers VALUES(2,72,'other',72,'synthetic-owner','2999-01-01 00:00:00');
ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT;
ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission TEXT;
INSERT INTO clients(id,tenant_id,name,notes) VALUES(900,1,'Unbound legacy',''),(901,2,'Foreign legacy','');");
`;
// Private fixture probe: inspect synthetic DB/session and simulate pre-change reviews/lifecycle drift.
const probe=`<?php require __DIR__.'/../lib/render.php'; require __DIR__.'/../lib/managed_customer_web_onboarding.php'; require_login();
header('Content-Type: application/json');
if(($_GET['change']??'')==='old-plan')$_SESSION['mp_customer_onboarding_plan']['plan_version']=1;
if(($_GET['change']??'')==='inactive')db()->exec("UPDATE managed_customer_identity_outbox SET status='inactive' WHERE suite_customer_id=".db()->quote((string)($_GET['id']??'')));
if(($_GET['change']??'')==='suspend')db()->exec("UPDATE tenants SET status='suspended' WHERE id=1");
// Deliberately corrupt only this disposable database to exercise unavailable links.
if(($_GET['change']??'')==='binding-key') {
    foreach(['clients','managed_customer_identity_bindings','managed_customer_outbox','managed_customer_identity_outbox'] as $table)
        db()->exec("UPDATE $table SET suite_customer_id=".db()->quote((string)$_GET['value'])." WHERE suite_customer_id=".db()->quote((string)$_GET['id']));
}
if(($_GET['change']??'')==='ambiguous-binding') {
    db()->exec('ALTER TABLE managed_customer_identity_bindings RENAME TO fixture_bindings');
    db()->exec('CREATE VIEW managed_customer_identity_bindings AS SELECT * FROM fixture_bindings UNION ALL SELECT * FROM fixture_bindings WHERE suite_customer_id='.db()->quote((string)$_GET['id']));
}
if(($_GET['change']??'')==='restore-bindings') {
    db()->exec('DROP VIEW managed_customer_identity_bindings');
    db()->exec('ALTER TABLE fixture_bindings RENAME TO managed_customer_identity_bindings');
}
echo json_encode(['database_sha256'=>hash_file('sha256',__DIR__.'/../lib/fixture.sqlite'),'clients'=>db()->query('SELECT * FROM clients ORDER BY id')->fetchAll(),'bindings'=>db()->query('SELECT * FROM managed_customer_identity_bindings')->fetchAll(),'events'=>db()->query('SELECT payload_json FROM managed_customer_identity_outbox')->fetchAll(),'plan'=>$_SESSION['mp_customer_onboarding_plan']??null]);
`;
const runPhp=script=>new Promise((resolve,reject)=>{
  const p=spawn(process.env.MP_PHP_BINARY||'php',[script],{cwd:root}); let out='';
  p.stdout.on('data',v=>out+=v);p.stderr.on('data',v=>out+=v);
  p.on('error',reject);p.on('exit',code=>code===0?resolve():reject(Error(out)));
});
try {
  await mkdir(path.join(root,'lib'));await mkdir(path.join(root,'public'));await mkdir(shots,{recursive:true});
  for(const name of ['tenancy','managed_customer','managed_customer_identity_v2','managed_customer_identity','managed_customer_operator','managed_customer_web_onboarding','installer_delivery','suite_managed_provider','client_dashboard'])
    await copyFile(path.join(portal,'lib',name+'.php'),path.join(root,'lib',name+'.php'));
  await writeFile(path.join(root,'lib','bootstrap.php'),bootstrap);await writeFile(path.join(root,'lib','render.php'),render);
  await writeFile(path.join(root,'lib','onboarding.php'),'<?php function mp_onboarding_tutorial_default_state():array{return [];}');
  await writeFile(path.join(root,'lib','realtime.php'),'<?php function rt_enabled():bool{return false;}');
  await writeFile(path.join(root,'lib','patch.php'),'<?php function patch_fleet(int $id):array{return [];}');
  await writeFile(path.join(root,'init.php'),init);await runPhp('init.php');
  await copyFile(path.join(portal,'public','clients.php'),path.join(root,'public','clients.php'));
  await copyFile(path.join(portal,'public','client.php'),path.join(root,'public','client.php'));
  await writeFile(path.join(root,'public','probe.php'),probe);
  await cp(path.join(portal,'public','assets'),path.join(root,'public','assets'),{recursive:true});
  const port=process.env.MP_OWNER_TEST_PORT||'18986'; const base='http://127.0.0.1:'+port;
  server=spawn(process.env.MP_PHP_BINARY||'php',['-S','127.0.0.1:'+port,'-t',path.join(root,'public')],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',v=>stderr+=v);
  for(let i=0;i<50;i++){try{if((await fetch(base+'/clients.php')).ok)break;}catch{}if(i===49)throw Error(stderr);await new Promise(r=>setTimeout(r,100));}
  browser=await chromium.launch({headless:true});
  const getState=async context=>(await context.request.get(base+'/probe.php')).json();
  const statusLink=page=>page.getByRole('link',{name:'Manage Users for This Client'});
  // The client ID and the owner choice sit in "More options", closed on a fresh form.
  const moreOpen=page=>page.locator('#customer-more-options').evaluate(el=>el.open);
  const openMore=async page=>{if(!(await moreOpen(page)))await page.locator('#customer-more-options > summary').click();};
  const checkEntry=async(context,page,url,customerId)=>{
    const before=(await getState(context)).database_sha256;
    const response=await page.goto(url);
    assert.equal(await statusLink(page).getAttribute('href'),'https://id.8westit.com/settings.php?section=people&provider=8west&customer_id='+customerId);
    assert.ok((await response.text()).includes('href="https://id.8westit.com/settings.php?section=people&amp;provider=8west&amp;customer_id='+customerId+'"'),'href escapes query separator');
    assert.equal((await getState(context)).database_sha256,before,'rendered entry GET writes no database state');
  };
  for(const width of [1440,390]) {
    const context=await browser.newContext({viewport:{width,height:1000}});const page=await context.newPage();
    page.on('pageerror',e=>errors.push(e.message));
    await page.goto(base+'/clients.php?add=1');
    // An empty form: the browser refuses the business name first, and the client ID inside the closed
    // section as well. Only the first refused box is acted on: the person stays in the business name,
    // and the section they have not opened stays closed.
    await page.locator('#customer-report-email').focus();
    await page.getByRole('button',{name:'Review client'}).click();
    await page.waitForFunction(()=>document.activeElement&&document.activeElement.id==='customer-name',null,{timeout:5000});
    await page.waitForTimeout(250);
    assert.equal(await page.evaluate(()=>document.activeElement.id),'customer-name','an empty form leaves the person in the business name');
    assert.equal(await page.locator('#customer-id-slug').evaluate(el=>el.willValidate&&!el.validity.valid),true,'the client ID is refused too, and is not acted on');
    assert.equal(await moreOpen(page),false,'an empty form does not open More options');
    await page.locator('#customer-name').fill('House Client '+width);
    await page.locator('#customer-report-email').fill('Reports@Example.test');
    assert.equal(await moreOpen(page),false,'a fresh form asks for the name and the report contact only');
    assert.equal(await page.locator('#customer-id-slug').inputValue(),'house-client-'+width,'the client ID is still suggested while its section is closed');
    assert.equal(await page.locator('#customer-owner-email').inputValue(),'','report never prefills owner');
    assert.equal(await page.locator('#customer-invite-owner').isChecked(),false,'house owner is opt-in');
    assert.equal(await page.locator('#customer-invite-owner').isVisible(),false,'house workspace: the unticked owner choice stays in More options');
    // A box inside the closed section that the browser refuses: the section opens, the person is put in
    // the box and nothing is sent, on the first press of the button.
    await page.locator('#customer-id-slug').evaluate(el=>{el.value='Not A Valid ID';});
    await page.getByRole('button',{name:'Review client'}).click();
    await page.waitForFunction(()=>document.activeElement&&document.activeElement.id==='customer-id-slug',null,{timeout:5000});
    assert.equal(await moreOpen(page),true,'a refused box opens More options on the first submit');
    assert.equal(await page.locator('#customer-id-slug').evaluate(el=>el.validity.patternMismatch),true);
    assert.equal(await page.getByRole('heading',{name:'Review House Client '+width}).count(),0,'nothing was sent');
    await page.locator('#customer-id-slug').fill('house-client-'+width);
    await openMore(page);
    await page.locator('#customer-invite-owner').check();
    assert.equal(await page.locator('#customer-owner-email').evaluate(el=>el.required),true);
    await page.locator('#customer-owner-email').fill('First.Owner@Example.test');
    await page.getByRole('button',{name:'Review client'}).click();
    await page.getByRole('heading',{name:'Review House Client '+width}).waitFor();
    assert.equal((await getState(context)).bindings.length,width===1440?0:3,'review writes no binding');
    assert.match(await page.locator('.client-review-summary').innerText(),/reports@example.test/);
    assert.match(await page.locator('.client-review-summary').innerText(),/first.owner@example.test/);
    assert.match(await page.locator('.client-review-summary').innerText(),/Customer portal owner \(no invitation\)/,'the house workspace sends no invitation from this step');
    assert.match(await page.locator('body').innerText(),/Nothing has been created yet\./);
    // the caveats are one click away, word for word, in "What else does Add client do?"
    await page.getByText('What else does Add client do?').click();
    assert.match(await page.locator('body').innerText(),/It does not queue or send an owner invitation/);
    assert.match(await page.locator('body').innerText(),/It does not create another Milepost tenant\./);
    assert.match(await page.locator('body').innerText(),/The client ID name cannot be renamed later\. No invitation email is sent by this step\./);
    await page.getByRole('link',{name:'Edit details'}).click();
    assert.equal(await moreOpen(page),true,'editing a review opens More options');
    assert.equal(await page.getByRole('button',{name:'Cancel'}).count(),0,'no Cancel beside Back to review: it would throw the review away');
    assert.equal(await page.getByRole('link',{name:'Back to review'}).count(),1);
    assert.equal(await page.locator('#customer-owner-email').inputValue(),'first.owner@example.test');
    assert.equal(await page.locator('#customer-report-email').inputValue(),'reports@example.test');
    await page.locator('#customer-owner-email').fill('Selected.Owner@Example.test');
    await page.getByRole('button',{name:'Review client'}).click();
    await page.getByRole('heading',{name:'Review House Client '+width}).waitFor();
    await page.screenshot({path:path.join(shots,'first-owner-review-'+width+'.png'),fullPage:true});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    await page.getByRole('button',{name:'Add client',exact:true}).click();
    await page.getByRole('heading',{name:'House Client '+width+' is saved'}).waitFor();
    const state=await getState(context);const client=state.clients.find(c=>c.name==='House Client '+width);
    const binding=state.bindings.find(b=>b.suite_customer_id===client.suite_customer_id);
    assert.equal(binding.weekly_report_email,'reports@example.test');assert.equal(binding.owner_invite_email,'selected.owner@example.test');
    assert.equal(await statusLink(page).getAttribute('href'),'https://id.8westit.com/settings.php?section=people&provider=8west&customer_id='+client.suite_customer_id);
    assert.equal(await page.locator('a[href*="managed-clients.php"]').count(),0);
    assert.deepEqual(JSON.parse(state.events.find(e=>JSON.parse(e.payload_json).customer_id===client.suite_customer_id).payload_json).owner_invite_email,'selected.owner@example.test');
    // Edit details adds a fragment; a same-fragment navigation would not re-request
    // the PHP page after changing the synthetic identity headers.
    const savedLocation=new URL(page.url());savedLocation.hash='';const savedUrl=savedLocation.href;
    const detailUrl=base+'/client.php?id='+client.id;
    await checkEntry(context,page,savedUrl,client.suite_customer_id);
    await page.goto(base+'/clients.php');
    // The client list: a box that narrows it as you type and asks the server nothing, a tag only where
    // something needs saying, and the shared details in the row's menu.
    const listRows=page.locator('[data-client-list] tbody tr');
    const shown=()=>listRows.evaluateAll(rows=>rows.filter(r=>!r.hidden).map(r=>r.cells[0].querySelector('strong').textContent));
    const everyone=await shown();
    assert.ok(everyone.length>=2&&everyone.includes('House Client '+width)&&everyone.includes('Unbound legacy'),'the list has the clients: '+everyone.join(', '));
    let asked=0;const counting=()=>{asked++;};page.on('request',counting);
    await page.locator('[data-client-filter]').fill('  HOUSE client '+width+' ');
    assert.deepEqual(await shown(),['House Client '+width],'typing narrows the list, whatever the capitals or spaces');
    assert.equal(await page.locator('[data-client-filter-none]').isVisible(),false);
    await page.locator('[data-client-filter]').fill('zz no such client');
    assert.deepEqual(await shown(),[]);
    assert.equal(await page.locator('[data-client-filter-none]').isVisible(),true,'nothing matching says so');
    await page.locator('[data-client-filter]').fill('');
    assert.deepEqual(await shown(),everyone,'clearing the box brings every client back');
    assert.equal(await page.locator('[data-client-filter-none]').isVisible(),false);
    assert.equal(asked,0,'narrowing the list asks the server nothing');page.off('request',counting);
    const legacyRow=listRows.filter({hasText:'Unbound legacy'});
    assert.deepEqual(await legacyRow.locator('.client-row-tags .tag').allTextContents(),['Not linked to other apps'],'a client that is not linked says so in a tag');
    assert.equal(await legacyRow.getByRole('link',{name:'Shared details'}).count(),0,'and has no shared details to open');
    const houseRow=listRows.filter({has:page.getByRole('link',{name:'House Client '+width,exact:true})});
    assert.equal(await houseRow.getByRole('link',{name:'Shared details'}).isVisible(),false,'the shared details are inside the row menu');
    await houseRow.locator('details.client-row-menu > summary').click();
    assert.ok((await houseRow.getByRole('link',{name:'Shared details'}).getAttribute('href')).startsWith('suite_customer_metadata.php?customer_id='+client.suite_customer_id+'&expected_version='),'which opens this client\'s shared details');
    assert.ok(await houseRow.getByRole('button',{name:'Remove client'}).isVisible(),'beside removing the client');
    const listText=await page.locator('[data-client-list]').innerText();
    assert.ok(!/Shared client ·|Shared name & status|Milepost only ·|not a shared client/.test(listText),'the jargon line under each name is gone');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'client list overflow at '+width);
    await page.getByRole('link',{name:'House Client '+width,exact:true}).click();
    assert.equal(page.url(),detailUrl,'normal saved client link supports revisit');
    // The client's page: the administrator's two links sit with its actions, the rest in one menu.
    const actions=page.locator('.client-dashboard-actions');
    assert.equal(await actions.getByRole('link',{name:'Monitoring',exact:true}).getAttribute('href'),'customer_monitoring.php?id='+client.id);
    assert.equal(await actions.getByRole('link',{name:'Manage Users for This Client'}).count(),1,'the people link is one of the client\'s actions');
    assert.ok((await statusLink(page).getAttribute('title')).startsWith('8 West ID checks your current access to this client.'));
    assert.equal(await page.getByRole('link',{name:'View all clients'}).isVisible(),false,'the less-used links are in the More menu');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'client page overflow with the menu closed at '+width);
    await page.locator('details.client-more > summary').click();
    assert.deepEqual((await page.locator('.client-more-menu a').allTextContents()).map(s=>s.trim()),['Network monitoring','Protection','View all clients']);
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'client page overflow with the menu open at '+width);
    await page.locator('details.client-more > summary').click();
    assert.equal(await statusLink(page).getAttribute('href'),'https://id.8westit.com/settings.php?section=people&provider=8west&customer_id='+client.suite_customer_id);
    await checkEntry(context,page,detailUrl,client.suite_customer_id);
    for(const role of ['tech','readonly']) {
      await context.setExtraHTTPHeaders({'X-Fixture-Role':role});await page.goto(savedUrl);assert.equal(await statusLink(page).count(),0);
      await page.goto(detailUrl);assert.equal(await statusLink(page).count(),0);
    }
    await context.setExtraHTTPHeaders({'X-Fixture-Tenant':'2'});await page.goto(savedUrl);assert.equal(await statusLink(page).count(),0);assert.doesNotMatch(await page.locator('body').innerText(),new RegExp('House Client '+width));
    assert.equal((await page.goto(detailUrl)).status(),404);assert.equal(await statusLink(page).count(),0);
    await context.setExtraHTTPHeaders({});
    await page.goto(base+'/clients.php?created=900');assert.equal(await statusLink(page).count(),0,'unbound legacy has no link');
    await page.goto(base+'/client.php?id=900');assert.equal(await statusLink(page).count(),0);
    for(const id of ['999999','0','-1','invalid','1%22%3E%3Cscript%3E','1&id=2']) {
      const before=(await getState(context)).database_sha256;
      await page.goto(base+'/clients.php?created='+id);assert.equal(await statusLink(page).count(),0,'missing or malformed saved client has no link');
      assert.equal((await page.goto(base+'/client.php?id='+id)).status(),404);assert.equal(await statusLink(page).count(),0);
      assert.equal((await getState(context)).database_sha256,before,'unavailable GET writes no database state');
    }
    await context.request.get(base+'/probe.php?change=inactive&id='+client.suite_customer_id);
    await page.goto(savedUrl);assert.equal(await statusLink(page).count(),0,'inactive identity history has no link');
    await page.goto(detailUrl);assert.equal(await statusLink(page).count(),0);
    for(const mode of ['report','portal']) {
      await page.goto(base+'/clients.php?add=1');await page.locator('#customer-name').fill(mode+' '+width);
      await page.locator('#customer-report-email').fill('reports@example.test');await openMore(page);await page.locator('#customer-invite-owner').check();await page.locator('#customer-owner-email').fill('ignored@example.test');
      if(mode==='report')await page.locator('#customer-invite-owner').uncheck();else await page.locator('#customer-portal-only').check();
      assert.equal(await page.locator('#customer-owner-email').isDisabled(),true);
      await page.getByRole('button',{name:'Review client'}).click();await page.getByRole('heading',{name:'Review '+mode+' '+width}).waitFor();
      const plan=(await getState(context)).plan;assert.equal(plan.owner_invite_email,null);assert.equal(plan.weekly_report_email,mode==='portal'?null:'reports@example.test');
      await context.request.get(base+'/probe.php?change=old-plan');await page.goto(base+'/clients.php');
      await page.getByRole('heading',{name:'Review '+mode+' '+width}).waitFor();
      await page.getByRole('button',{name:'Add client',exact:true}).click();await page.getByRole('heading',{name:mode+' '+width+' is saved'}).waitFor();
      const ownerless=(await getState(context)).clients.find(c=>c.name===mode+' '+width);
      await checkEntry(context,page,base+'/clients.php?created='+ownerless.id,ownerless.suite_customer_id);
      await checkEntry(context,page,base+'/client.php?id='+ownerless.id,ownerless.suite_customer_id);
      await page.goto(base+'/client.php?id='+ownerless.id);
      assert.equal(await statusLink(page).getAttribute('href'),'https://id.8westit.com/settings.php?section=people&provider=8west&customer_id='+ownerless.suite_customer_id,'bound ownerless client keeps ID recovery entry');
    }
    await context.close();
  }
  const context=await browser.newContext();const page=await context.newPage();
  await page.goto(base+'/clients.php?add=1');const csrf=await page.locator('input[name="csrf"]').first().inputValue();
  const input={csrf,action:'plan_identity',name:'Draft test',identity_tenant_slug:'draft-test',weekly_report_email:'reports@example.test',invite_owner:'1'};
  const before=(await getState(context)).bindings.length;
  for(const owner of ['', 'invalid']) {
    await context.request.post(base+'/clients.php',{form:{...input,owner_invite_email:owner},maxRedirects:0});
    await page.goto(base+'/clients.php?add=1');assert.match(await page.getByRole('status').innerText(),/valid first-owner email/);
    assert.equal(await page.locator('#customer-owner-email').inputValue(),owner,'invalid draft preserved');
  }
  // Missing report is not bypassed by a valid selected owner.
  await context.request.post(base+'/clients.php',{form:{...input,weekly_report_email:'',owner_invite_email:'owner@example.test'},maxRedirects:0});
  await page.goto(base+'/clients.php');assert.match(await page.getByRole('status').innerText(),/admin email/);
  assert.equal((await context.request.post(base+'/clients.php',{form:{...input,csrf:'wrong'}})).status(),403);
  await context.request.post(base+'/clients.php',{form:{...input,owner_invite_email:'owner@example.test'},maxRedirects:0});
  await context.request.get(base+'/probe.php?change=old-plan');
  await context.request.post(base+'/clients.php',{form:{csrf,action:'apply_identity'},maxRedirects:0});
  assert.equal((await getState(context)).bindings.length,before,'pre-change review cannot write');
  await page.goto(base+'/clients.php?add=1');assert.equal(await page.locator('#customer-owner-email').inputValue(),'owner@example.test');
  for(const headers of [{'X-Fixture-Role':'tech'},{'X-Fixture-Actor':'45'},{'X-Fixture-Tenant':'2'}]) {
    await context.setExtraHTTPHeaders({});await context.request.post(base+'/clients.php',{form:{...input,owner_invite_email:'owner@example.test'},maxRedirects:0});
    await context.setExtraHTTPHeaders(headers);await context.request.post(base+'/clients.php',{form:{csrf,action:'apply_identity'},maxRedirects:0});
    assert.equal((await getState(context)).bindings.length,before,'changed authority cannot apply');
  }
  await context.setExtraHTTPHeaders({'X-Fixture-Tenant':'2','X-Fixture-Actor':'72'});
  await page.goto(base+'/clients.php?add=1');assert.equal(await page.locator('#customer-owner-email').count(),0);
  assert.equal(await page.locator('#customer-invite-owner').isChecked(),true,'MSP default remains selected');
  // Invitations are on for this MSP: the box that invites the report contact is in plain sight on a
  // fresh form, with More options still closed, and the review says which way it went.
  assert.equal(await moreOpen(page),false);
  assert.equal(await page.locator('#customer-invite-owner').isVisible(),true,'the invitation choice is visible without opening anything');
  assert.match(await page.locator('label:has(#customer-invite-owner)').innerText(),/Invite this contact to the customer portal as its owner/);
  assert.equal(await page.getByRole('button',{name:'Cancel'}).count(),1,'a fresh form can be cancelled');
  await page.locator('#customer-name').fill('No Invitation MSP');await page.locator('#customer-report-email').fill('reports@example.test');
  await page.locator('#customer-invite-owner').uncheck();
  await page.getByRole('button',{name:'Review client'}).click();await page.getByRole('heading',{name:'Review No Invitation MSP'}).waitFor();
  assert.match(await page.locator('.client-review-summary').innerText(),/Customer portal owner \(no invitation\)\s*Nobody yet/);
  assert.equal((await getState(context)).plan.owner_invite_email,null);
  await page.getByRole('button',{name:'Cancel'}).click();await page.getByRole('status').filter({hasText:'Nothing was created'}).waitFor();
  await page.goto(base+'/clients.php?add=1');
  assert.equal(await page.locator('#customer-invite-owner').isChecked(),true,'a cancelled review leaves no ticked or unticked choice behind');
  await page.locator('#customer-name').fill('Independent MSP');await page.locator('#customer-report-email').fill('MSP.Owner@Example.test');
  await page.getByRole('button',{name:'Review client'}).click();await page.getByRole('heading',{name:'Review Independent MSP'}).waitFor();
  assert.match(await page.locator('.client-review-summary').innerText(),/Customer portal owner \(will be invited\)\s*msp\.owner@example\.test/);
  const providerPlan=(await getState(context)).plan;assert.equal(providerPlan.owner_invite_email,'msp.owner@example.test');assert.equal(providerPlan.identity_tenant_slug,'m72-independent-msp');
  await context.request.get(base+'/probe.php?change=old-plan');await page.goto(base+'/clients.php');
  await page.getByRole('heading',{name:'Review Independent MSP'}).waitFor();
  await page.getByRole('button',{name:'Add client',exact:true}).click();await page.getByRole('heading',{name:'Independent MSP is saved'}).waitFor();
  assert.equal(await page.locator('a[href="https://id.8westit.com/managed-clients.php"]').count(),1);assert.equal(await statusLink(page).count(),0);
  await context.setExtraHTTPHeaders({});
  const bound=(await getState(context)).clients.find(c=>c.name==='portal 390');
  const assertUnavailable=async()=>{
    const before=(await getState(context)).database_sha256;
    for(const url of ['/clients.php?created='+bound.id,'/client.php?id='+bound.id]) {
      await page.goto(base+url);assert.equal(await statusLink(page).count(),0);
    }
    assert.equal((await getState(context)).database_sha256,before,'invalid binding GET writes no database state');
  };
  for(const invalid of ['AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA','11111111-1111-1111-8111-111111111111','invalid"&client=other']) {
    await context.request.get(base+'/probe.php?'+new URLSearchParams({change:'binding-key',id:bound.suite_customer_id,value:invalid}));
    await assertUnavailable();
    await context.request.get(base+'/probe.php?'+new URLSearchParams({change:'binding-key',id:invalid,value:bound.suite_customer_id}));
  }
  await context.request.get(base+'/probe.php?'+new URLSearchParams({change:'ambiguous-binding',id:bound.suite_customer_id}));
  await assertUnavailable();
  await context.request.get(base+'/probe.php?change=restore-bindings');
  await checkEntry(context,page,base+'/client.php?id='+bound.id,bound.suite_customer_id);
  await context.setExtraHTTPHeaders({});await context.request.get(base+'/probe.php?change=suspend');await page.goto(base+'/clients.php?created=902');assert.equal(await statusLink(page).count(),0);
  await context.close();assert.deepEqual(errors,[]);assert.doesNotMatch(stderr,/PHP (?:Warning|Fatal error)/);
  console.log('PASS first-owner browser: actual draft/edit/review/apply, house/MSP/null contacts, stale/forged authority and exact binding link at 1440px and 390px; screenshots '+shots);
} finally {
  if(browser)await browser.close();
  if(server){server.kill();await new Promise(resolve=>server.once('exit',resolve));}
  const actual=await realpath(root);assert.ok(actual.startsWith(parent+path.sep));await rm(actual,{recursive:true,force:true});
}
