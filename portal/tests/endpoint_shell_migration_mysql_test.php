<?php
/** New protected tail on the real disposable desktop migration chain. */
declare(strict_types=1);
require __DIR__.'/desktop_migration_mysql_test.php';
require __DIR__.'/../../tools/deploy/endpoint_shell_migration_contract.php';
$start=$pass;
copy($repo.'/'.MP_ES_MIGRATION_REPO_PATH,$scratch.'/git/'.MP_ES_MIGRATION_REPO_PATH);
policy_run_ok(['git','add','.'],$scratch.'/git');
policy_run_ok(['git','-c','user.name=Migration Fixture','-c','user.email=fixture@example.invalid','commit','-qm','Reviewed shell fixture payload'],$scratch.'/git');
$target=trim(policy_run_ok(['git','rev-parse','HEAD'],$scratch.'/git'));
policy_run_ok(['bash','tools/deploy/build_migration.sh',$target,MP_ES_MIGRATION_ID,$scratch.'/shell'],$scratch.'/git');
$archive=$scratch.'/shell/milepost-migration.tar.gz';$sql=file_get_contents($repo.'/'.MP_ES_MIGRATION_REPO_PATH);
$statements=es_split_statements(es_exec_section($sql));
check(es_payload_errors($sql,true)===[],'shell exact payload pins');
check(es_payload_errors($sql."\n",true)!==[],'shell payload drift refused');
foreach([1,2] as $boundary){
 for($i=0;$i<$boundary;$i++)$p->exec($statements[$i+2]);
 check(es_migration_snapshot($p,$schema)['drift'],'partial shell boundary refuses '.$boundary);
 check($runner('apply',$archive)[0]!==0,'protected runner refuses partial shell DDL');
 for($i=$boundary-1;$i>=0;$i--)$p->exec('DROP TABLE '.MP_ES_TABLES[$i]);
}
rename($desktopReceiptPath,$desktopReceiptPath.'.held');
check($runner('apply',$archive)[0]!==0,'shell requires original desktop receipt');
rename($desktopReceiptPath.'.held',$desktopReceiptPath);
$before=$evidence();check($runner('apply',$archive,['MP_MYSQLDUMP'=>'/bin/false'])[0]!==0&&$before===$evidence(),'shell backup failure precedes all DDL');
$apply($archive);check(es_migration_snapshot($p,$schema)['schema_ok'],'protected tail creates exact empty shell schema');
$shellReceipt=null;
foreach(glob($scratch.'/backups/milepost-migration-receipt-*.json') as $file){$r=json_decode(file_get_contents($file),true);if($r['migrationId']===MP_ES_MIGRATION_ID)$shellReceipt=$file;}
check($shellReceipt!==null,'original shell receipt retained');
$before=$evidence();check(str_contains($apply($archive),'ALREADY APPLIED')&&$before===$evidence(),'receipted repeat never replays shell DDL');
rename($shellReceipt,$shellReceipt.'.held');check($runner('apply',$archive)[0]!==0,'unreceipted final shell schema refuses');rename($shellReceipt.'.held',$shellReceipt);
es_apply_statements($fresh,$freshSchema,$statements);
foreach(MP_ES_TABLES as $table)check(es_table_signature($fresh,$freshSchema,$table)===es_table_signature($p,$schema,$table),'fresh/additive shell catalog parity '.$table);
$module=json_decode(file_get_contents($repo.'/portal/db/modules/endpoint_shell.json'),true);
check($module['sha256']===MP_ES_MIGRATION_FULL_SHA256&&$module['catalogSha256']===MP_ES_CATALOG_SHA256&&$module['prerequisiteMigration']==='desktop_sessions','canonical module pins reviewed shell tail');
// Run destructive drift probes only after comparing pristine schemas. MySQL
// rewrites CHECK literals from _utf8mb4 to _ascii during ALTER; dropping the
// injected column does not restore the original exact SHOW CREATE contract.
$p->exec('ALTER TABLE endpoint_shell_actions ADD unexpected INT NULL');
check($runner('apply',$archive)[0]!==0,'shell definition drift refuses');
$p->exec('ALTER TABLE endpoint_shell_actions DROP COLUMN unexpected');
check(es_migration_snapshot($p,$schema)['drift'],'dropping the injected column does not excuse rewritten CHECK definitions');
check($runner('apply',$archive)[0]!==0,'rewritten CHECK definitions still refuse receipted replay');
echo ($pass-$start)." protected endpoint shell migration checks passed\n";
