'use strict';

/**
 * Device scan page guard. Files only. The page that turns SNMP network scanning on for one client
 * is admin-only, CSRF-checked on every write, takes the tenant from the session, never echoes a
 * password, and audits ids only.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const page = read('portal/public/network_device_scan.php');
const lib = read('portal/lib/snmp_device_scan.php');
const nav = read('portal/lib/network_navigation.php');

test('the Device scan page is admin-only and checks CSRF before any write', () => {
  const admin = page.indexOf('require_admin(');
  const post = page.indexOf("($_SERVER['REQUEST_METHOD']??'')==='POST'");
  assert.ok(admin > 0 && post > admin, 'require_admin() runs before the POST branch');
  assert.match(page, /enforce_https\(\);/);
  assert.match(page.slice(post, post + 200), /csrf_check\(\);/);
  assert.doesNotMatch(page, /require_login\(/);
  assert.match(page, /require_once __DIR__ \. '\/\.\.\/lib\/render\.php';/);
});

test('every write takes the tenant from the session and the client from the checked id', () => {
  for (const call of ['device_scan_turn_on(db(),tenant_require(),$clientId,(int)$user[\'id\'],$_POST)',
    'device_scan_turn_off(db(),tenant_require(),$clientId,(int)$user[\'id\'])']) assert.ok(page.includes(call), call);
  assert.doesNotMatch(page, /\$_POST\['(tenant|client)_id'\]/);
  assert.match(page, /client_dashboard_find_client\(db\(\),\$clientId\)/);
});

test('passwords are never echoed and are wiped after the request', () => {
  assert.match(page, /sodium_memzero/);
  assert.doesNotMatch(page, /e\(\$_POST|\$_POST\['password'\][^;]*echo|value="<\?= e\(\(string\)\(\$_POST/);
  assert.doesNotMatch(page, /innerHTML/);
  assert.match(page, /type="password" name="password"[^>]*autocomplete="new-password"/);
});

test('computer names and status text reach the page only through e()', () => {
  assert.match(page, /echo device_scan_computer_option\(\$c,/);
  assert.match(lib, /'>'\.e\(\$label\)\.'<\/option>'/);
  for (const m of page.matchAll(/<\?=\s*([^?]*?)\s*\?>/g)) {
    const expr = m[1];
    if (/\$(status|c|cred|computers|flash|reason)\b/.test(expr) && !/^\(int\)|^e\(|^\$status\['last_scan'\]===null\?'None yet':e\(/.test(expr)
      && !/^\$(status|chosen|c|cred)[^;]*\?'(selected|checked|disabled)?':''$/.test(expr) && !/^\$status\['state'\]==='off'\?/.test(expr)
      && !/^\(\$status\['credential_id'\]/.test(expr) && !/^\$credentials===\[\]\?'checked':''$/.test(expr)
      && !/^\(\$flash\[0\]\?\?''\)==='ok'\?' alert-ok':''$/.test(expr))
      assert.fail(`unescaped output: ${expr}`);
  }
});

test('audit rows from the Device scan library carry ids, counts and the rule only', () => {
  const audits = [...lib.matchAll(/mp_audit_write\([^;]*;/g)].map((m) => m[0]);
  assert.strictEqual(audits.length, 4);
  for (const action of ['snmp_device_scan_turned_on', 'snmp_device_scan_turned_off', 'snmp_device_scan_range_added', 'snmp_device_scan_range_removed'])
    assert.ok(audits.some((a) => a.includes(`'${action}'`)), action);
  for (const a of audits) {
    assert.doesNotMatch(a, /\$range|\$cidr|\$input|\$confirm|\$phrase|\$name|password|username|local_ip|label/);
  }
  assert.match(lib, /snmp_client_credential_create\(\$tx,/, 'new logins go through the encrypted store inside the transaction');
  assert.match(lib, /'security_level'=>'auth_priv'/);
});

test('the Network tabs offer Device scan to admins only', () => {
  const adminBlock = nav.slice(nav.indexOf('if ($isAdmin && $id > 0) {'), nav.indexOf('?>'));
  assert.match(adminBlock, /\$links\['device_scan'\] = \['Device scan', 'network_device_scan\.php\?id=' \. \$id\];/);
});
