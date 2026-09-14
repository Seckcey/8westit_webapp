<?php
declare(strict_types=1);
require_once __DIR__.'/../bitdefender_customer_deployments_migration_contract.php';
$sql=bcd_normalize_sql((string)file_get_contents(dirname(__DIR__,3).'/'.MP_BCD_MIGRATION_REPO_PATH));
$checks=0;
function bcd_verify_check(bool $ok,string $name):void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
bcd_verify_check(bcd_payload_errors($sql,true)===[],'real file matches immutable byte and statement pins');
foreach ([$sql."\n",str_replace('INT UNSIGNED NOT NULL','BIGINT UNSIGNED NOT NULL',$sql),str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),str_replace('mapping_revision = 1','mapping_revision > 0',$sql),$sql."\nDELETE FROM jobs;",str_replace('SET time_zone', 'SET bad_zone', $sql)] as $bad) {
    bcd_verify_check(bcd_payload_errors($bad,true)!==[],'tampered bytes refused');
}
$manifest=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_BCD_MIGRATION_ID,'targetSha'=>str_repeat('a',40),'repoPath'=>MP_BCD_MIGRATION_REPO_PATH,'fileName'=>basename(MP_BCD_MIGRATION_REPO_PATH),'fullSha256'=>MP_BCD_MIGRATION_FULL_SHA256,'execSha256'=>MP_BCD_MIGRATION_EXEC_SHA256,'mode'=>MP_BCD_MIGRATION_MODE,'sizeBytes'=>MP_BCD_MIGRATION_SIZE_BYTES];
bcd_verify_check(bcd_manifest_errors($manifest)===[],'exact manifest accepted');
$manifest['migrationId']='bitdefender_deployments';
bcd_verify_check(bcd_manifest_errors($manifest)!==[],'legacy migration identity cannot reuse artifact');
echo "BITDEFENDER CUSTOMER MIGRATION VERIFIER PASSED ($checks checks)\n";
