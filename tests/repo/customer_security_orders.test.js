const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');

test('customer-security-orders migration travels through the real protected package and audit boundary', {skip:process.platform==='win32'}, () => {
  const root=fs.mkdtempSync(path.join(os.tmpdir(),'mp-customer-security-orders-package-'));
  try {
    const portal=path.join(root,'apps','portal'), backups=path.join(root,'backups'), output=path.join(root,'package'), extracted=path.join(root,'extracted');
    for (const directory of [path.join(portal,'public'),path.join(portal,'config'),backups,extracted]) fs.mkdirSync(directory,{recursive:true});
    fs.writeFileSync(path.join(portal,'config','config.php'),"<?php throw new RuntimeException('Package audit must not connect to a database');");
    const sha=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
    execFileSync('bash',['tools/deploy/build_migration.sh',sha,'customer_security_orders',output],{encoding:'utf8'});
    const archive=path.join(output,'milepost-migration.tar.gz');
    execFileSync('bash',['-c','set -euo pipefail; source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; mp_inspect_and_extract_archive "$1" "$2" mpm_migration_entry_ok','customer-package',archive,extracted],{encoding:'utf8'});
    assert.deepEqual(fs.readdirSync(path.join(extracted,'migration')),['2026-10-03_customer_security_orders.sql']);
    const manifest=path.join(extracted,'manifests','migration-metadata.json');
    assert.equal(execFileSync('php',['tools/deploy/apply_customer_security_orders_migration.php','validate-manifest','--manifest',manifest],{encoding:'utf8'}).trim(),sha);
    const audit=execFileSync('bash',['tools/deploy/remote_migrate.sh','audit',archive],{
      encoding:'utf8',env:{...process.env,MP_PORTAL_ROOT:portal,MP_DOCROOT:path.join(portal,'public'),MP_BACKUP_ROOT:backups,MP_LOCK_FILE:path.join(backups,'test.lock')}
    });
    assert.match(audit,/MIGRATION AUDIT/);
    assert.throws(()=>execFileSync('bash',['-c','set -euo pipefail; source tools/deploy/lib.sh; source tools/deploy/migration_lib.sh; printf "\\nDELETE FROM agents;\\n" >> "$1"; mpm_verify_file customer_security_orders "$1"','customer-payload',path.join(extracted,'migration','2026-10-03_customer_security_orders.sql')],{encoding:'utf8',stdio:'pipe'}));
  } finally { fs.rmSync(root,{recursive:true,force:true}); }
});
