'use strict';
// Phones & tablets is one everyday menu entry for admins and technicians. Google Android is a view inside it
// (admins only), not a second tab, and neither page lives under Advanced tools.
const test=require('node:test');const assert=require('node:assert');const fs=require('node:fs');const path=require('node:path');
const{REPO_ROOT}=require('./_helpers');const read=(p)=>fs.readFileSync(path.join(REPO_ROOT,p),'utf8').replace(/\r\n/g,'\n');
const render=read('portal/lib/render.php');const mobile=read('portal/public/mobile_devices.php');const android=read('portal/public/android_devices.php');

test('Phones & tablets is in the main menu for admins and technicians, not under Advanced tools',()=>{
 const start=render.indexOf('<nav class="topnav"');const nav=render.slice(start,render.indexOf('</nav>',start));
 const split=nav.indexOf('<details class="nav-advanced"');assert.ok(start>=0&&split>0);
 const basic=nav.slice(0,split);const advanced=nav.slice(split);
 assert.match(basic,/if \(\$u && in_array\(\(string\)\(\$u\['role'\] \?\? ''\), \['admin', 'tech'\], true\)\): \?>\s*<\?php mp_nav_link\('mobile_devices\.php', 'mobile', 'Phones &amp; tablets', \$mpActive\); \?>/);
 assert.doesNotMatch(advanced,/mobile_devices\.php|android_devices\.php/);
 assert.doesNotMatch(nav,/Android devices/);
 assert.match(render,/'android_devices\.php' => 'mobile_devices\.php'/);
});

test('both views share the Phones & tablets heading and keep their own access checks',()=>{
 assert.match(mobile,/require_login\('mobile_devices\.php'\)/);assert.match(mobile,/\['admin', 'tech'\]/);
 assert.match(mobile,/mp_phones_tablets_head\('intune', \(\$user\['role'\] \?\? ''\) === 'admin'\)/);
 assert.match(android,/require_admin\('android_devices\.php'\)/);assert.match(android,/mp_phones_tablets_head\('google',true\)/);
 assert.match(android,/layout_header\('Phones & tablets'/);
});

test('the technician view says "client", tells times on the person\'s clock and has no inline style',()=>{
 const view=read('portal/lib/mobile_devices.php');const shown=view.slice(view.indexOf('function mp_phones_tablets_head'));
 // what the page prints: "client", as the rail and every other page say. (The code's own names keep "customer".)
 const printed=shown.replace(/<\?(php|=)[\s\S]*?\?>/g,' ').replace(/^\s*(\/\/|\*|\/\*).*$/gm,'');
 assert.doesNotMatch(printed,/customer/i);
 for(const said of ['Connected clients','<th>Client</th>','No client is connected yet','How to connect a client','Read-only.'])assert.ok(shown.includes(said),said);
 assert.doesNotMatch(shown,/style="/);
 assert.ok(shown.includes('<div class="page-head phones-head">'));
 // Last reported: the person's zone and 12 or 24 hours, by Audit trail's helper, never a raw UTC stamp
 assert.ok(view.includes("require_once __DIR__.'/audit_trail.php';")&&shown.includes('$when = mp_audit_when($utc, $zone, $now, $clock24);'));
 assert.ok(shown.includes("<td><?= $reported($d['last_reported_at']) ?></td>")&&!shown.includes("' UTC'], $d['last_reported_at']"));
 // the how-to is open only while no client is connected
 assert.ok(shown.includes('<details class="card phones-howto"<?= $connected === [] ? \' open\' : \'\' ?>>'));
 // both pages link the page stylesheet that holds what the inline styles did
 assert.match(mobile,/assets\/css\/phones\.css\?v=' \. e\(MP_ASSET_VER\) \. '-ph1">/);assert.match(android,/assets\/css\/phones\.css\?v='\.e\(MP_ASSET_VER\)\.'-ph1">/);
 // still read-only: the view has no form and no request
 assert.doesNotMatch(shown,/<form|method="post"|fetch\(|XMLHttpRequest/);
});

test('the Google Android view says "client" too, and only its words changed',()=>{
 for(const file of ['portal/lib/android_management_view.php','portal/lib/android_operations_view.php']){
  const view=read(file);
  // what the page prints: everything outside a PHP tag and outside an HTML tag
  const printed=view.replace(/<\?(php|=)[\s\S]*?\?>/g,' ').replace(/<\?php[\s\S]*$/,' ').replace(/<[^>]*>/g,' ');
  assert.doesNotMatch(printed,/customer/i,file);
  assert.ok(view.includes('<th>Client</th>'),file);
 }
 // the code's own names are as they were: the list the page is given, and the fields its forms post
 const management=read('portal/lib/android_management_view.php');
 assert.ok(management.includes('function android_render_page(array $state,array $customers,array $devices,string $csrf,?array $flash=null):void'));
 assert.ok(management.includes('<label>Client<select name="client_id" required>')&&management.includes('foreach($customers as$c)'));
});
