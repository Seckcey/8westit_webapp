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
