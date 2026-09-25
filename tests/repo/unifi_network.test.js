'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const crypto = require('node:crypto');
const {spawnSync} = require('node:child_process');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8').replace(/\r\n/g, '\n');
test('UniFi page authenticates an administrator and protects mutations with CSRF', () => {
  const page = read('portal/public/unifi_network.php');
  assert.ok(page.indexOf('require_admin(') < page.indexOf("=== 'POST'"));
  assert.ok(page.indexOf('csrf_check()') < page.indexOf('unifi_create('));
  assert.match(page, /client_dashboard_requested_id/);
  assert.match(read('portal/lib/snmp_client_presentation.php'), /unifi_network\.php\?id=<\?= \$clientId/);
});
test('tenant account mapping stays admin-only, explicit and credential-free in the client view', () => {
  const page = read('portal/public/unifi_account.php');
  const store = read('portal/lib/unifi_account_store.php');
  assert.ok(page.indexOf('require_admin()') < page.indexOf("=== 'POST'"));
  assert.ok(page.indexOf('csrf_check()') < page.indexOf('unifi_account_map('));
  assert.match(page, /render_unifi_account\(\$account, \$maps, \$clients/);
  assert.match(read('portal/lib/unifi_account_view.php'), /Choose a client/);
  assert.match(store, /unifi_owner\(\$pdo, \$clientId, true\)/);
  assert.match(store, /WHERE tenant_id=\? AND client_id=\?/);
  assert.match(store, /if \(\$mapped\) throw new DomainException/);
  assert.match(store, /\$columns = \$credential \? '\*' : 'tenant_id,public_ref,sites_json/);
});
test('official reader has TLS validation, no redirect or write transport, and a fixed destination', () => {
  const code = read('portal/lib/unifi_network.php');
  assert.match(code, /https:\/\/api\.ui\.com\/v1\/connector\/consoles\//);
  assert.match(code, /CURLOPT_HTTPGET => true/);
  assert.match(code, /CURLOPT_FOLLOWLOCATION => false/);
  assert.match(code, /CURLOPT_SSL_VERIFYPEER => true/);
  assert.doesNotMatch(code, /CURLOPT_(?:CUSTOMREQUEST|POST|UPLOAD)/);
});
test('protected migration manifest accepts only the pinned SQL', t => {
  if (spawnSync('php', ['-v']).error) { t.skip('PHP unavailable'); return; }
  const name = '2026-09-25_unifi_network.sql';
  const sql = read('portal/db/migrations/' + name);
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-unifi-manifest-'));
  t.after(() => fs.rmSync(dir, {recursive:true, force:true}));
  const manifest = {kind:'milepost-migration-package',schemaVersion:'1.0.0',migrationId:'unifi_network',
    targetSha:'a'.repeat(40),repoPath:'portal/db/migrations/' + name,fileName:name,
    fullSha256:crypto.createHash('sha256').update(sql).digest('hex'),
    execSha256:crypto.createHash('sha256').update(sql.slice(sql.indexOf('SET NAMES'))).digest('hex'),
    mode:'100644',sizeBytes:Buffer.byteLength(sql)};
  const file = path.join(dir, 'manifest.json');
  const run = () => { fs.writeFileSync(file,JSON.stringify(manifest)); return spawnSync('php',
    ['tools/deploy/apply_unifi_network_migration.php','validate-manifest','--manifest',file],{cwd:root,encoding:'utf8'}); };
  assert.equal(run().status, 0);
  manifest.fullSha256 = '0'.repeat(64);
  assert.notEqual(run().status, 0);
  assert.match(read('tools/deploy/remote_migrate.sh'), /MPM_ID_UNIFI_NETWORK/);
  assert.match(read('tools/deploy/confirm_migration.sh'), /SYNCED MILEPOST UNIFI NETWORK TOOLS FOR/);
});
test('account site migration is pinned, routed, and refuses tampered manifests', t => {
  if (spawnSync('php', ['-v']).error) { t.skip('PHP unavailable'); return; }
  const name = '2026-09-25_unifi_account_sites.sql';
  const sql = read('portal/db/migrations/' + name);
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-unifi-account-manifest-'));
  t.after(() => fs.rmSync(dir, {recursive:true, force:true}));
  const manifest = {kind:'milepost-migration-package',schemaVersion:'1.0.0',migrationId:'unifi_account_sites',
    targetSha:'a'.repeat(40),repoPath:'portal/db/migrations/' + name,fileName:name,
    fullSha256:crypto.createHash('sha256').update(sql).digest('hex'),
    execSha256:crypto.createHash('sha256').update(sql.slice(sql.indexOf('SET NAMES'))).digest('hex'),
    mode:'100644',sizeBytes:Buffer.byteLength(sql)};
  const file = path.join(dir, 'manifest.json');
  const run = () => { fs.writeFileSync(file,JSON.stringify(manifest)); return spawnSync('php',
    ['tools/deploy/apply_unifi_account_sites_migration.php','validate-manifest','--manifest',file],{cwd:root,encoding:'utf8'}); };
  assert.equal(run().status, 0);
  manifest.fullSha256 = '0'.repeat(64);
  assert.notEqual(run().status, 0);
  assert.match(read('tools/deploy/migration_lib.sh'), /MPM_ID_UNIFI_ACCOUNT_SITES="unifi_account_sites"/);
  assert.match(read('tools/deploy/remote_migrate.sh'), /apply_unifi_account_sites_migration\.php/);
  const workflow = read('.github/workflows/deploy-production.yml');
  const choices = workflow.split('      migration:')[1]?.split('        default: none')[0] ?? '';
  assert.match(choices, /^\s+- unifi_account_sites$/m, 'protected production workflow must offer the pinned migration');
  assert.match(workflow, /UniFi account sites → APPLY MILEPOST UNIFI ACCOUNT SITES MIGRATION/);
  assert.match(read('tools/deploy/confirm_migration.sh'), /APPLY MILEPOST UNIFI ACCOUNT SITES MIGRATION/);
});

test('protected archive entry gate admits only the pinned account migration path', t => {
  if (process.platform === 'win32') { t.skip('Bash archive gate runs in Linux CI'); return; }
  const accepts = entry => spawnSync('bash', ['-c',
    'source tools/deploy/migration_lib.sh; mpm_migration_entry_ok "$1"', 'bash', entry],
    {cwd:root,encoding:'utf8'});
  assert.equal(accepts('migration/2026-09-25_unifi_account_sites.sql').status, 0);
  assert.notEqual(accepts('migration/unpinned.sql').status, 0);
  assert.notEqual(accepts('migration/../2026-09-25_unifi_account_sites.sql').status, 0);
});
