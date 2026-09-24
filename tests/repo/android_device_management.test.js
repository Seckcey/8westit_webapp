'use strict';
const test=require('node:test');const assert=require('node:assert');const fs=require('node:fs');const path=require('node:path');
const{REPO_ROOT}=require('./_helpers');const read=(p)=>fs.readFileSync(path.join(REPO_ROOT,p),'utf8').replace(/\r\n/g,'\n');
const migration=read('portal/db/migrations/2026-09-23_android_device_management.sql');
const lib=read('portal/lib/android_management.php');const page=read('portal/public/android_devices.php');
const view=read('portal/lib/android_management_view.php');
const mapping=read('portal/public/api/admin/android_mapping.php');const sync=read('portal/public/api/admin/android_sync.php');
const applier=read('tools/deploy/apply_android_device_management_migration.php');
const mysqlTest=read('portal/tests/android_management_mysql_test.php');

test('Android schema is additive, tenant/customer owned, and secret free',()=>{
 const created=[...migration.matchAll(/CREATE TABLE IF NOT EXISTS\s+([a-z_]+)/gi)].map(m=>m[1]);
 assert.deepStrictEqual(created,['android_enterprise_mappings','android_devices']);
 assert.doesNotMatch(migration.replace(/\/\*[\s\S]*?\*\//g,''),/(?:^|;)\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/im);
 for(const table of created){const block=migration.slice(migration.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`),migration.indexOf(';',migration.indexOf(`CREATE TABLE IF NOT EXISTS ${table}`)));
  assert.match(block,/tenant_id\s+INT UNSIGNED NOT NULL/);assert.match(block,/FOREIGN KEY \(tenant_id\)\s+REFERENCES tenants\(id\)/);}
 assert.match(migration,/UNIQUE KEY uq_android_enterprise_name \(enterprise_name\)/);
 assert.match(migration,/UNIQUE KEY uq_android_binding_ref \(binding_ref\)/);
 assert.match(migration,/fk_android_mapping_client[\s\S]*?ON DELETE RESTRICT/);
 assert.match(migration,/fk_android_device_client[\s\S]*?ON DELETE RESTRICT/);
 assert.doesNotMatch(migration,/private_key|access_token|refresh_token|enrollment_token/i);
});

test('Android migration has a dedicated checksum-pinned verifier',()=>{
 assert.match(applier,/MP_ANDROID_MIGRATION_SHA256='[a-f0-9]{64}'/);
 assert.match(applier,/GET_LOCK\(\?,10\)/);assert.match(applier,/MP_ANDROID_MIGRATION_LOCK/);
 assert.match(applier,/recovery_state/);assert.match(applier,/Android schema is not pristine S0/);
 assert.match(applier,/fk_android_mapping_client[\s\S]*?RESTRICT/);
 assert.doesNotMatch(applier,/\b(?:password|private_key|access_token)\b/i);
 assert.match(mysqlTest,/MILEPOST_TEST_DB_ALLOW_DROP/);assert.match(mysqlTest,/fk_android_mapping_client/);
});

test('connector is AMAPI read-only, bounded, and uses protected out-of-tree credentials',()=>{
 assert.match(lib,/MP_ANDROID_API_ROOT = 'https:\/\/androidmanagement\.googleapis\.com\/v1'/);
 assert.match(lib,/MP_ANDROID_MAX_PAGES = 100/);assert.match(lib,/MP_ANDROID_MAX_DEVICES = 10000/);
 assert.match(lib,/MP_ANDROID_SYNC_DEADLINE_SECONDS = 45/);
 assert.match(lib,/pageSize'\s*=>\s*100/);assert.match(lib,/function android_provider_devices/);
 assert.doesNotMatch(lib,/enrollmentTokens|issueCommand|:issueCommand|CURLOPT_POST[^\n]+androidmanagement|\/policies/i);
 assert.match(lib,/realpath\(dirname\(APP_ROOT\)\)/);assert.match(lib,/is_link\(\$path\)/);
 assert.match(lib,/\(\$before\['mode'\] & 0077\)/);assert.doesNotMatch(lib,/error_log\([^\n]*(?:token|private_key|credential_file)/i);
});

test('admin surfaces derive tenant from session and revalidate the customer mapping',()=>{
 for(const source of [mapping,sync]){assert.match(source,/require_admin\(/);assert.match(source,/csrf_check\(\)/);assert.match(source,/tenant_require\(\)/);assert.doesNotMatch(source,/\$_POST\['tenant_id'\]/);}
 assert.match(lib,/suite_customer_id IS NOT NULL AND suite_customer_version>0/);
 assert.match(lib,/function android_enterprise_binding/);assert.match(lib,/enterprise_bindings/);
 assert.match(lib,/function android_binding_matches_mapping/);assert.match(lib,/mp_active_tenant_write\(\$pdo,\$tenantId/);
 assert.match(lib,/credential_project_mismatch/);
 assert.match(lib,/sync_revision/);assert.match(lib,/function android_mapping_lock/);
 assert.match(lib,/c\.suite_customer_id=m\.suite_customer_id/);
 assert.match(view,/Setup required/);assert.match(view,/Configured, waiting for provider verification/);
 assert.match(view,/Last reported/);assert.match(view,/Unknown/);assert.match(view,/does not infer desktop-style online\/offline presence/i);
 assert.match(page,/require_admin\(/);assert.match(page,/android_render_page\(/);
});

test('Android inventory remains distinct from desktop control',()=>{
 assert.match(view,/read-only sync/i);assert.match(view,/does not infer desktop-style online\/offline presence/i);
 const docs=read('docs/ANDROID_DEVICE_MANAGEMENT.md');
 for(const term of ['no custom Android daemon','remote screen control','administrator-confirmed device commands'])assert.match(docs,new RegExp(term,'i'));
 assert.doesNotMatch(lib,/\bagents\b|linux|windows|job_type|remote_session/i);
});
