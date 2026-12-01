'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');

test('authentic install claims are distinct from authorization and attempt IDs use the raw nonce', () => {
  assert.match(read('portal/lib/installer_delivery.php'), /function id_install_ticket_claims\(/);
  assert.match(read('portal/lib/installer_funnel.php'), /milepost:install-funnel:attempt:v1/);
});
test('the stage route accepts only the HTTPS header credential and a bounded body', () => {
  const code = read('portal/public/installer_stage.php');
  assert.match(code, /enforce_https\(\)/);
  assert.match(code, /id_extract_install_ticket\(\$_SERVER\)/);
  assert.doesNotMatch(code, /\$_(?:GET|POST|REQUEST|COOKIE)/);
  assert.match(code, /php:\/\/input[\s\S]*2049/);
});
test('install results requires the current login and tenant', () => {
  const code = read('portal/public/install_report.php');
  assert.match(code, /require_login\(\)/);
  assert.match(code, /tenant_require\(\)/);
});
test('Windows handoff sources make no requests and publish no stage beacons', () => {
  const lib = read('portal/lib/installer_delivery.php');
  for (const marker of ['MP_OUTER_POWERSHELL','MP_ELEVATED_POWERSHELL']) {
    const body = lib.match(new RegExp("<<<'" + marker + "'([\\s\\S]*?)\\r?\\n" + marker + ';'))?.[1];
    assert.ok(body, marker);
    assert.doesNotMatch(body, /Invoke-(?:RestMethod|WebRequest)|Send-MpStageBeacon|installer_stage\.php/i);
  }
});
test('one library writes the new audit actions and both artifact paths measure the stream', () => {
  const lib = read('portal/lib/installer_funnel.php');
  assert.ok(lib.includes('mp_audit_write('), 'explicit tenant-aware writer');
  for (const dir of ['lib','public','cron']) {
    for (const item of fs.readdirSync(path.join(root,'portal',dir),{recursive:true,withFileTypes:true})) {
      if (!item.isFile() || !item.name.endsWith('.php')) continue;
      const file = path.join(item.parentPath,item.name);
      if (file === path.join(root,'portal/lib/installer_funnel.php')) continue;
      const code = fs.readFileSync(file,'utf8');
      assert.doesNotMatch(code, /\b(?:audit|mp_audit_write)\s*\([^;]*?['"]installer_(?:stage|artifact|manifest|enrollment_check)['"]/i,file);
    }
  }
  const artifact = read('portal/public/installer_artifact.php');
  for (const stream of ['fpassthru($handle)','readfile($path)']) {
    const pos = artifact.indexOf('$sent = '+stream);
    assert.ok(pos > 0 && artifact.lastIndexOf('ignore_user_abort(true)',pos) >= 0,stream);
    assert.ok(artifact.indexOf('connection_aborted()',pos) > pos,stream);
  }
});
