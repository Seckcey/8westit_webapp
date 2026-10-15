const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');

test('customer-protection-replacement-prepares migration travels through the real protected package and audit boundary', {skip:process.platform==='win32'}, () => {
  const root=fs.mkdtempSync(path.join(os.tmpdir(),'mp-customer-protection-replacement-prepares-package-'));
  try {
    const portal=path.join(root,'apps','portal'), backups=path.join(root,'backups'), output=path.join(root,'package'), extracted=path.join(root,'extracted');
    for (const directory of [path.join(portal,'public'),path.join(portal,'config'),backups,extracted]) fs.mkdirSync(directory,{recursive:true});
    fs.writeFileSync(path.join(portal,'config','config.php'),"<?php throw new RuntimeException('Package audit must not connect to a database');");
    const sha=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
    execFileSync('bash',['tools/deploy/build_migration.sh',sha,'customer_protection_replacement_prepares',output],{encoding:'utf8'});
    const archive=path.join(output,'milepost-migration.tar.gz');
    execFileSync('bash',['-c','set -euo pipefail; source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mp_inspect_and_extract_archive "$1" "$2" mpm_migration_entry_ok','prepares-package',archive,extracted],{encoding:'utf8'});
    assert.deepEqual(fs.readdirSync(path.join(extracted,'migration')),['2026-10-21_customer_protection_replacement_prepares.sql']);
    const manifest=path.join(extracted,'manifests','migration-metadata.json');
    assert.equal(execFileSync('php',['tools/deploy/apply_customer_protection_replacement_prepares_migration.php','validate-manifest','--manifest',manifest],{encoding:'utf8'}).trim(),sha);
    const audit=execFileSync('bash',['tools/deploy/remote_migrate.sh','audit',archive],{
      encoding:'utf8',env:{...process.env,MP_PORTAL_ROOT:portal,MP_DOCROOT:path.join(portal,'public'),MP_BACKUP_ROOT:backups,MP_LOCK_FILE:path.join(backups,'test.lock')}
    });
    assert.match(audit,/MIGRATION AUDIT/);
    assert.match(audit,/customer_protection_replacement_prepares/);
    assert.throws(()=>execFileSync('bash',['-c','set -euo pipefail; source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; printf "\\nDELETE FROM agents;\\n" >> "$1"; mpm_verify_file customer_protection_replacement_prepares "$1"','prepares-payload',path.join(extracted,'migration','2026-10-21_customer_protection_replacement_prepares.sql')],{encoding:'utf8',stdio:'pipe'}));
  } finally { fs.rmSync(root,{recursive:true,force:true}); }
});

test('customer-protection-replacement-prepares is a fixed, separately confirmed protected selection', () => {
  const read=(file)=>fs.readFileSync(file,'utf8').replace(/\r\n/g,'\n');
  assert.match(read('tools/deploy/migration_lib.sh'),/MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES="customer_protection_replacement_prepares"/);
  assert.match(read('tools/deploy/remote_migrate.sh'),/"\$MPM_ID_CUSTOMER_PROTECTION_REPLACEMENT_PREPARES"\) APPLIER="\$HERE\/apply_customer_protection_replacement_prepares_migration\.php"/);
  assert.match(read('.github/workflows/deploy-production.yml'),/^\s+- customer_protection_replacement_prepares$/m,'protected production workflow must offer the pinned migration');
  const confirm=read('tools/deploy/confirm_migration.sh');
  assert.match(confirm,/"APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES MIGRATION"/);
  assert.match(confirm,/SYNCED MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/);
  assert.match(read('.gitattributes'),/^portal\/db\/migrations\/2026-10-21_customer_protection_replacement_prepares\.sql text eol=lf$/m);
  const tenancy=read('portal/lib/tenancy.php');
  for (const table of ['customer_protection_replacement_heads','customer_protection_replacement_step_events','customer_protection_replacement_steps']) {
    assert.match(tenancy,new RegExp(`^\\s+'${table}',$`,'m'),`${table} is tenant scoped`);
  }
  // The catalog is hand-predicted until the owner measures it on MySQL 8.0.46; the contract says so.
  assert.match(read('tools/deploy/customer_protection_replacement_prepares_migration_contract.php'),/PREDICTED and FLAGGED/);
});
