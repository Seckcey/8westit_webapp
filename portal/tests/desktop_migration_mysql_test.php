<?php
/** Real policy-to-desktop protected chain; fixture is synthetic and self-cleaning. */
declare(strict_types=1);
require __DIR__.'/westy_capability_migration_mysql_test.php';
require __DIR__.'/../../tools/deploy/desktop_sessions_migration_contract.php';
$desktopStart=$pass;
copy($repo.'/'.MP_DS_MIGRATION_REPO_PATH,$scratch.'/git/'.MP_DS_MIGRATION_REPO_PATH);
policy_run_ok(['git','add','.'],$scratch.'/git');
policy_run_ok(['git','-c','user.name=Migration Fixture','-c','user.email=fixture@example.invalid','commit','-qm','Reviewed desktop fixture payload'],$scratch.'/git');
$desktopTarget=trim(policy_run_ok(['git','rev-parse','HEAD'],$scratch.'/git'));
policy_run_ok(['bash','tools/deploy/build_migration.sh',$desktopTarget,MP_DS_MIGRATION_ID,$scratch.'/desktop'],$scratch.'/git');
$desktopArchive=$scratch.'/desktop/milepost-migration.tar.gz';
$sql=file_get_contents($repo.'/'.MP_DS_MIGRATION_REPO_PATH);$statements=ds_split_statements(ds_exec_section($sql));
check(ds_payload_errors($sql,true)===[],'desktop exact payload pins: '.implode(', ',ds_payload_errors($sql,true)));
check(ds_payload_errors($sql."\n",true)!==[],'desktop payload byte drift refused');
check(denied(static fn()=>ds_migration_snapshot($p,$freshSchema)),'desktop selected database mismatch refused');
foreach([1,2] as $boundary){
    for($i=0;$i<$boundary;$i++)$p->exec($statements[$i+2]);
    check(ds_migration_snapshot($p,$schema)['drift'],'empty desktop partial boundary refuses '.$boundary);
    $p->exec("INSERT INTO desktop_interactive_sessions(session_id,tenant_id,client_id,agent_id,native_capability_hash,windows_sid,logon_sid,windows_session,last_native_at,created_at,expires_at) VALUES(REPEAT('a',32),1,1,1,REPEAT('b',64),'fixture','fixture',1,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    check($runner('apply',$desktopArchive)[0]!==0,'populated partial boundary refuses protected replay '.$boundary);
    for($i=$boundary-1;$i>=0;$i--)$p->exec('DROP TABLE '.MP_DS_TABLES[$i]);
}
$p->exec($statements[4]);check(ds_migration_snapshot($p,$schema)['drift'],'non-prefix isolated desktop table refuses');$p->exec('DROP TABLE desktop_interactive_events');
rename($receiptPath,$receiptPath.'.held');
check($runner('apply',$desktopArchive)[0]!==0&&ds_migration_snapshot($p,$schema)['recovery_state']==='S0','desktop requires original exact policy receipt before DDL');
rename($receiptPath.'.held',$receiptPath);
$queueReceiptPath=null;
foreach(glob($scratch.'/backups/milepost-migration-receipt-*.json') as $file){$r=json_decode(file_get_contents($file),true);if($r['migrationId']===MP_WAQ_MIGRATION_ID)$queueReceiptPath=$file;}
check($queueReceiptPath!==null,'desktop prerequisite has original queue receipt');
rename($queueReceiptPath,$queueReceiptPath.'.held');
check($runner('apply',$desktopArchive)[0]!==0,'desktop independently requires queue receipt even after policy prestaging');
rename($queueReceiptPath.'.held',$queueReceiptPath);
$policyReceiptBytes=file_get_contents($receiptPath);$badPolicy=json_decode($policyReceiptBytes,true);$badPolicy['unexpected']=true;
file_put_contents($receiptPath,json_encode($badPolicy));
check($runner('apply',$desktopArchive)[0]!==0,'tampered policy receipt cannot authorize desktop tail');
file_put_contents($receiptPath,$policyReceiptBytes);
$before=$evidence();
check($runner('apply',$desktopArchive,['MP_MYSQLDUMP'=>'/bin/false'])[0]!==0&&$before===$evidence(),'desktop backup failure writes no DDL or completion evidence');
$apply($desktopArchive);check(ds_migration_snapshot($p,$schema)['schema_ok'],'protected desktop chain creates full exact catalog');
$desktopReceiptPath=null;
foreach(glob($scratch.'/backups/milepost-migration-receipt-*.json') as $file){$receipt=json_decode(file_get_contents($file),true);if($receipt['migrationId']===MP_DS_MIGRATION_ID)$desktopReceiptPath=$file;}
check($desktopReceiptPath!==null,'desktop completion has its own migration-bound receipt');
$receiptBytes=file_get_contents($desktopReceiptPath);$receipt=json_decode($receiptBytes,true);$desktopBackup=$scratch.'/backups/'.$receipt['backupFile'];$backupBytes=file_get_contents($desktopBackup);
check(hash_equals($receipt['backupSha256'],hash('sha256',$backupBytes))&&str_contains($backupBytes,'CREATE TABLE `westy_tenant_policies`')&&!str_contains($backupBytes,'CREATE TABLE `desktop_interactive_sessions`'),'desktop real backup precedes DDL and contains policy predecessor');
$p->exec("INSERT INTO desktop_interactive_events(tenant_id,client_id,agent_id,session_id,event,details_json,created_at) VALUES(1,1,1,REPEAT('a',32),'fixture',JSON_OBJECT(),UTC_TIMESTAMP())");
$before=$evidence();check(str_contains($apply($desktopArchive),'ALREADY APPLIED')&&$before===$evidence(),'receipted repeat preserves populated desktop evidence without replay');
rename($desktopReceiptPath,$desktopReceiptPath.'.held');check($runner('apply',$desktopArchive)[0]!==0,'unreceipted desktop final refuses');rename($desktopReceiptPath.'.held',$desktopReceiptPath);
file_put_contents($desktopBackup,$backupBytes.'changed');check($runner('apply',$desktopArchive)[0]!==0,'desktop backup tamper refuses');file_put_contents($desktopBackup,$backupBytes);
$bad=json_decode($receiptBytes,true);$bad['database']='wrong';file_put_contents($desktopReceiptPath,json_encode($bad));check($runner('apply',$desktopArchive)[0]!==0,'desktop receipt mismatch refuses');file_put_contents($desktopReceiptPath,$receiptBytes);
$p->exec('ALTER TABLE desktop_interactive_events ADD unexpected INT NULL');check($runner('apply',$desktopArchive)[0]!==0,'desktop catalog drift refuses');$p->exec('ALTER TABLE desktop_interactive_events DROP COLUMN unexpected');
check((int)$p->query('SELECT COUNT(*) FROM desktop_interactive_events')->fetchColumn()===1,'all refusal paths preserve desktop receipts');
$module=json_decode(file_get_contents($repo.'/portal/db/modules/desktop_sessions.json'),true,32,JSON_THROW_ON_ERROR);
check($module['payload']===MP_DS_MIGRATION_REPO_PATH&&$module['sha256']===MP_DS_MIGRATION_FULL_SHA256&&$module['catalogSha256']===MP_DS_CATALOG_SHA256&&$module['prerequisiteMigration']==='westy_capability_policy','canonical desktop module pins the same payload and predecessor');
$policyModule=json_decode(file_get_contents($repo.'/portal/db/modules/westy_capability_policy.json'),true,32,JSON_THROW_ON_ERROR);
check($module['freshNamespaceSources']===array_merge($policyModule['freshNamespaceSources'],[['path'=>$policyModule['payload'],'applyPayload'=>true]]),'desktop fresh namespace uses the tested canonical prerequisite chain');
ds_apply_statements($fresh,$freshSchema,$statements);
foreach(MP_DS_TABLES as $table)check(ds_table_signature($fresh,$freshSchema,$table)===ds_table_signature($p,$schema,$table),'fresh canonical/additive full desktop catalog parity '.$table);
echo ($pass-$desktopStart)." protected desktop migration checks passed\n";
