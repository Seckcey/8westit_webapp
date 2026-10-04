<?php
/** Real dump/restore of a disposable predecessor ledger, then the exact ALTER. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/../../tools/deploy/customer_workspace_migration_contract.php';
$restored=$schema.'_restore';
$dump=$root.'/workspace-predecessor.sql';
$dbConfig=$GLOBALS['CONFIG']['db'];
$args=['--protocol=tcp','--host='.$dbConfig['host'],'--port='.$dbConfig['port'],'--user='.$dbConfig['user']];
$environment=getenv();$environment['MYSQL_PWD']=$dbConfig['pass'];
$run=static function(array $command,array $io)use($environment):void{
    $process=proc_open($command,$io+[2=>['pipe','w']],$pipes,null,$environment);
    if(!is_resource($process))throw new RuntimeException('Disposable database client unavailable');
    $diagnostic=stream_get_contents($pipes[2]);fclose($pipes[2]);
    if(proc_close($process)!==0)throw new RuntimeException('Disposable dump/restore client failed; no raw SQL or credentials logged');
};
$before=cw_data_digest($p);
$run(['mysqldump',...$args,'--single-transaction','--skip-comments','--no-tablespaces',$schema],
    [0=>['file','/dev/null','r'],1=>['file',$dump,'w']]);
check(filesize($dump)>0,'predecessor dump is nonempty');
$admin->exec("CREATE DATABASE `$restored` CHARACTER SET utf8mb4");
try{
    $run(['mysql',...$args,$restored],[0=>['file',$dump,'r'],1=>['file','/dev/null','w']]);
    $copy=new PDO($dsn.';dbname='.$restored,$dbConfig['user'],$dbConfig['pass'],$options);
    check(cw_snapshot($copy,$restored)['state']==='ready','real scratch restore retains the exact predecessor catalog');
    check(hash_equals($before,cw_data_digest($copy)),'dump and scratch restore preserve every operation receipt byte');
    $portal=$root.'/restore';mkdir($portal.'/config',0700,true);
    file_put_contents($portal.'/config/config.php','<?php return '.var_export(['db'=>array_replace($dbConfig,['name'=>$restored])],true).';');
    $invoke=static function(array $arguments)use($portal):array{
        $command=[PHP_BINARY,__DIR__.'/../../tools/deploy/apply_customer_workspace_migration.php',...$arguments,'--portal-root',$portal];
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $output=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        return [proc_close($process),json_decode($output,true)];
    };
    $plan=$invoke(['plan']);check($plan[0]===0&&$plan[1]['state']==='ready','real CLI plans the restored predecessor without changing it');
    $receipt=$root.'/workspace-apply-receipt.jsonl';
    $arguments=['apply','--expect-rows',(string)$plan[1]['row_count'],'--expect-data-sha256',$plan[1]['data_sha256'],'--migration-file',__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql','--receipt',$receipt,'--confirm','APPLY REVIEWED WORKSPACE CONSTRAINTS UNDER WRITE FREEZE'];
    $result=$invoke($arguments);
    check($result[0]===0&&$result[1]['after']['state']==='applied'&&hash_equals($before,cw_data_digest($copy)),'real CLI workspace migration on the restored database preserves receipt content');
    $records=array_map(static fn($line)=>json_decode($line,true),file($receipt,FILE_IGNORE_NEW_LINES));
    check(array_column($records,'state')===['started','verified']&&(fileperms($receipt)&0077)===0,'CLI retains protected intent and verified receipt around DDL');
    check($invoke($arguments)[0]!==0,'CLI refuses reuse of its protected receipt');
    check(cw_snapshot($p,$schema)['state']==='ready'&&hash_equals($before,cw_data_digest($p)),'migration rehearsal leaves the backup source unchanged');
    echo "PASS real predecessor dump, scratch restore and exact workspace migration rehearsal\n";
}finally{$copy=null;$admin->exec("DROP DATABASE `$restored`");unlink($dump);}

// Exercise the real fixed package and restricted receiver, not an alternate production DDL path.
$release=$root.'/protected';$portal=$release.'/app/apps/milepost/current';$backups=$release.'/backups';$tooling=$release.'/deploy';$gitRoot=$release.'/git';
foreach([$portal.'/config',$portal.'/public',$backups,$tooling,$gitRoot.'/portal/db/migrations'] as $dir)mkdir($dir,0700,true);
foreach(glob(__DIR__.'/../../tools/deploy/*') as $file)if(is_file($file))copy($file,$tooling.'/'.basename($file));
file_put_contents($portal.'/config/config.php','<?php return '.var_export(['db'=>$dbConfig],true).';');
$capture=static function(array $command,?string $cwd=null,?string $input=null,array $extraEnv=[])use($environment,$dbConfig):array{
    $io=[0=>['file',$input??'/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']];
    $process=proc_open($command,$io,$pipes,$cwd,array_replace($environment,$extraEnv));
    if(!is_resource($process))throw new RuntimeException('Protected fixture process unavailable');
    $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    $status=proc_close($process);
    if($dbConfig['pass']!==''&&(str_contains($stdout,$dbConfig['pass'])||str_contains($stderr,$dbConfig['pass'])))throw new RuntimeException('Protected fixture leaked a credential');
    return [$status,$stdout,$stderr];
};
$sqlPath=$gitRoot.'/'.MP_CW_MIGRATION_PATH;copy(__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql',$sqlPath);
foreach([['git','init','-q'],['git','add','.'],['git','-c','user.name=Migration Fixture','-c','user.email=fixture@example.invalid','-c','commit.gpgsign=false','-c','core.hooksPath=/dev/null','commit','-qm','Pinned synthetic migration source']] as $command){
    if($capture($command,$gitRoot)[0]!==0)throw new RuntimeException('Protected fixture Git setup failed');
}
$target=trim($capture(['git','rev-parse','HEAD'],$gitRoot)[1]);
$package=$release.'/package';
$built=$capture(['bash',$tooling.'/build_migration.sh',$target,MP_CW_MIGRATION_ID,$package],$gitRoot);
check($built[0]===0,'actual protected packager accepts exact one-ALTER Git blob');
$archive=$package.'/milepost-migration.tar.gz';
$receiverConfig=static function(string $dumpTool='mysqldump')use($tooling,$portal,$backups,$release):void{
    $values=['MP_PORTAL_ROOT'=>$portal,'MP_DOCROOT'=>$portal.'/public','MP_BACKUP_ROOT'=>$backups,
        'MP_STATE_FILE'=>$release.'/state/current.sha','MP_BASE_URL'=>'https://fixture.invalid',
        'MP_PHP'=>PHP_BINARY,'MP_MYSQLDUMP'=>$dumpTool];$lines=[];
    foreach($values as $key=>$value)$lines[]=$key.'='.escapeshellarg($value);
    file_put_contents($tooling.'/receiver.conf',implode("\n",$lines)."\n");
};
$receiverConfig();
$receive=static fn(string $command,string $payload)=>$capture(['bash',$tooling.'/receiver.sh'],null,$payload,['SSH_ORIGINAL_COMMAND'=>$command]);
check($receive('milepost-migrate-audit',$archive)[0]===0&&cw_snapshot($p,$schema)['state']==='ready','restricted receiver audits real package without changing database');
check($receive('milepost-migrate; echo injected',$archive)[0]!==0,'restricted receiver rejects nonliteral migration command');
check($receive('milepost-migrate',$archive)[0]!==0&&cw_data_digest($p)===$before,'protected runner refuses missing predecessor receipt');

// Synthetic predecessor receipt is explicitly a test fixture, bound to a real predecessor dump.
$oldTarget=str_repeat('a',40);$stamp='20261004T000000Z';$oldBackup='milepost-dbbackup-'.$stamp.'-'.$oldTarget.'.sql';
$run(['mysqldump',...$args,'--single-transaction','--skip-comments','--no-tablespaces',$schema],
    [0=>['file','/dev/null','r'],1=>['file',$backups.'/'.$oldBackup,'w']]);
file_put_contents($backups.'/milepost-migration-receipt-'.$stamp.'-'.$oldTarget.'.json',json_encode([
    'kind'=>'milepost-migration-receipt','migrationId'=>MP_CDO_MIGRATION_ID,'table'=>'customer_device_operations',
    'checksum'=>MP_CDO_MIGRATION_EXEC_SHA256,'targetSha'=>$oldTarget,'appliedAtUtc'=>$stamp,
    'backupFile'=>$oldBackup,'backupSha256'=>hash_file('sha256',$backups.'/'.$oldBackup),'verification'=>'ok'],JSON_THROW_ON_ERROR));
$receiverConfig('/bin/false');
check($receive('milepost-migrate',$archive)[0]!==0&&cw_snapshot($p,$schema)['state']==='ready'&&cw_data_digest($p)===$before,'failed protected backup prevents DDL and preserves operation content');
$receiverConfig();
$tampered=$release.'/tampered.tar.gz';
$manifestPath=$package.'/pkg/manifests/migration-metadata.json';$manifestBytes=file_get_contents($manifestPath);
$manifest=json_decode($manifestBytes,true);$manifest['execSha256']=str_repeat('0',64);file_put_contents($manifestPath,json_encode($manifest));
$capture(['tar','-czf',$tampered,'migration','manifests'],$package.'/pkg');file_put_contents($manifestPath,$manifestBytes);
check($receive('milepost-migrate',$tampered)[0]!==0&&cw_snapshot($p,$schema)['state']==='ready','protected receiver refuses tampered manifest before DDL');
$applied=$receive('milepost-migrate',$archive);
if($applied[0]!==0)throw new RuntimeException('Protected workspace apply failed: '.substr($applied[2],0,1500));
check(cw_snapshot($p,$schema)['state']==='applied'&&cw_data_digest($p)===$before,'real restricted receiver applies exact CHECK expansion preserving populated history');
$receipts=glob($backups.'/milepost-migration-receipt-*-'.$target.'.json');check(count($receipts)===1,'protected runner records one final target-bound migration receipt');
$receiptBytes=file_get_contents($receipts[0]);$record=json_decode($receiptBytes,true);$backupPath=$backups.'/'.$record['backupFile'];
check(hash_file('sha256',$backupPath)===$record['backupSha256']&&(fileperms($backupPath)&0077)===0,'protected receipt binds actual private logical-backup bytes');
$intents=glob($backups.'/milepost-migration-intent-*-'.$target.'.json');$detail=glob($backups.'/milepost-workspace-apply-*-'.$target.'.jsonl');
check(count($intents)===1&&count($detail)===1,'protected pre-DDL intent and detailed apply evidence are retained');
$beforeFiles=glob($backups.'/*');$again=$receive('milepost-migrate',$archive);
check($again[0]===0&&str_contains($again[1],'ALREADY APPLIED')&&glob($backups.'/*')===$beforeFiles,'verified protected replay creates no backup, DDL or new receipt');
rename($receipts[0],$receipts[0].'.held');
check($receive('milepost-migrate',$archive)[0]!==0&&cw_data_digest($p)===$before,'unreceipted expanded schema refuses replay despite retained pre-DDL intent');
rename($receipts[0].'.held',$receipts[0]);

// Restore the exact runner-produced backup into a new disposable name, never over the source.
$restored=$schema.'_protected_restore';$admin->exec("CREATE DATABASE `$restored` CHARACTER SET utf8mb4");
$restoreFile=$release.'/protected-restore.sql';
file_put_contents($restoreFile,str_replace('`'.$schema.'`','`'.$restored.'`',file_get_contents($backupPath)));
try{
    $run(['mysql',...$args,$restored],[0=>['file',$restoreFile,'r'],1=>['file','/dev/null','w']]);
    $copy=new PDO($dsn.';dbname='.$restored,$dbConfig['user'],$dbConfig['pass'],$options);
    check(cw_snapshot($copy,$restored)['state']==='ready'&&cw_data_digest($copy)===$before,'actual protected-runner backup restores exact predecessor schema and every receipt byte');
}finally{$copy=null;$admin->exec("DROP DATABASE `$restored`");unlink($restoreFile);}
check(cw_snapshot($p,$schema)['state']==='applied'&&cw_data_digest($p)===$before,'scratch restore never rewrites the migrated source');
check(!is_dir($backups.'/.mp-deploy.lock')&&!is_dir($release.'/.snmp-health-pilot-operation.lock')&&glob($backups.'/.mp-migrate-defaults-*')===[],'protected receiver releases only its locks and removes temporary credential files');
echo "PASS real protected workspace package, receiver, backup, migration, replay refusal and scratch restore\n";
