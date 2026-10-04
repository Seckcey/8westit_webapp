<?php
/** Real protected runner, backup/intent/receipt recovery boundaries and canonical module parity. */
declare(strict_types=1);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
require __DIR__.'/../../tools/deploy/westy_capability_policy_migration_contract.php';
queue_reset();
$repo=dirname(__DIR__,2);$tools=$repo.'/tools/deploy';
$scratch=sys_get_temp_dir().'/mp-policy-runner-'.bin2hex(random_bytes(6));
mkdir($scratch.'/backups',0700,true);mkdir($scratch.'/git/tools/deploy',0700,true);
mkdir($scratch.'/git/portal/db/migrations',0700,true);
$portal=$scratch.'/app/current';mkdir($portal.'/public',0700,true);mkdir($portal.'/config',0700);
copy($root.'/config/config.php',$portal.'/config/config.php');
$freshSchema=$schema.'_fresh';
register_shutdown_function(static function()use($scratch,$admin,$freshSchema):void{
    $admin->exec("DROP DATABASE IF EXISTS `$freshSchema`");
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($scratch);
});
function policy_command(array $command,?string $cwd=null,array $env=[]):array{
    $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes,$cwd,array_merge(getenv(),$env));
    if(!is_resource($process))throw new RuntimeException('Could not run isolated migration command');
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);
    return [proc_close($process),$output];
}
function policy_run_ok(array $command,?string $cwd=null,array $env=[]):string{
    [$code,$output]=policy_command($command,$cwd,$env);
    if($code!==0)throw new RuntimeException('Isolated migration command failed: '.$output);
    return $output;
}
foreach(['build_migration.sh','migration_lib.sh','lib.sh'] as $file)copy($tools.'/'.$file,$scratch.'/git/tools/deploy/'.$file);
foreach([MP_WCP_MIGRATION_PATH,MP_WAQ_MIGRATION_REPO_PATH] as $file)copy($repo.'/'.$file,$scratch.'/git/'.$file);
policy_run_ok(['git','init','-q'],$scratch.'/git');
policy_run_ok(['git','config','core.autocrlf','false'],$scratch.'/git');
policy_run_ok(['git','add','.'],$scratch.'/git');
policy_run_ok(['git','-c','user.name=Migration Fixture','-c','user.email=fixture@example.invalid','commit','-qm','Reviewed fixture payloads'],$scratch.'/git');
$target=trim(policy_run_ok(['git','rev-parse','HEAD'],$scratch.'/git'));
foreach(['westy_capability_policy','westy_alert_queue'] as $id){
    policy_run_ok(['bash','tools/deploy/build_migration.sh',$target,$id,$scratch.'/'.$id],$scratch.'/git');
}
$archive=$scratch.'/westy_capability_policy/milepost-migration.tar.gz';
$env=['MP_PORTAL_ROOT'=>$portal,'MP_DOCROOT'=>$portal.'/public','MP_BACKUP_ROOT'=>$scratch.'/backups','MP_LOCK_FILE'=>$scratch.'/lock'];
$runner=static fn(string $mode,string $package,array $extra=[]):array=>policy_command(['bash',$tools.'/remote_migrate.sh',$mode,$package],null,array_merge($env,$extra));
$apply=static function(string $package)use($runner):string{[$code,$output]=$runner('apply',$package);if($code!==0)throw new RuntimeException($output);return $output;};
$evidence=static fn():array=>glob($scratch.'/backups/milepost-*');
$configBytes=file_get_contents($portal.'/config/config.php');
file_put_contents($portal.'/config/config.php',"<?php throw new RuntimeException('Audit must not load config');");
[$auditCode,$auditOutput]=$runner('audit',$archive);
check($auditCode===0&&$evidence()===[],'package audit verifies exact pins without loading configuration or connecting to MySQL: '.$auditOutput);
file_put_contents($portal.'/config/config.php',$configBytes);
check($runner('apply',$archive)[0]!==0&&wcp_snapshot($p,$schema)['state']==='ready'&&$evidence()===[],'unreceipted exact queue predecessor cannot authorize policy DDL');
foreach(['westy_queue_approvals','westy_alert_queue_items','westy_alert_queues'] as $table)$p->exec('DROP TABLE '.$table);
$apply($scratch.'/westy_alert_queue/milepost-migration.tar.gz');
check(waq_migration_snapshot($p,$schema)['schema_ok'],'actual protected predecessor runner creates exact queue schema and real backup receipt');
$before=$evidence();
check($runner('apply',$archive,['MP_MYSQLDUMP'=>'/bin/false'])[0]!==0&&$evidence()===$before&&wcp_snapshot($p,$schema)['state']==='ready','backup failure creates no policy DDL or completion evidence');
$output=$apply($archive);
check(wcp_snapshot($p,$schema)['state']==='applied'&&wcp_snapshot($p,$schema)['rows']===0,'protected policy apply creates exact empty catalog');
$receipts=glob($scratch.'/backups/milepost-migration-receipt-*.json');$receiptPath=null;
foreach($receipts as $file){$r=json_decode(file_get_contents($file),true);if($r['migrationId']===MP_WCP_MIGRATION_ID)$receiptPath=$file;}
check($receiptPath!==null,'policy completion receipt is migration-bound');
$receiptBytes=file_get_contents($receiptPath);$receipt=json_decode($receiptBytes,true);
$backupPath=$scratch.'/backups/'.$receipt['backupFile'];$backupBytes=file_get_contents($backupPath);
check(hash_equals($receipt['backupSha256'],hash('sha256',$backupBytes))&&str_contains($backupBytes,'CREATE TABLE `westy_alert_queues`')&&!str_contains($backupBytes,'CREATE TABLE `westy_tenant_policies`'),'real logical backup contains predecessor rows and precedes policy DDL');
$intents=glob($scratch.'/backups/milepost-migration-intent-*.json');$policyIntents=[];
foreach($intents as $file){$i=json_decode(file_get_contents($file),true);if($i['migrationId']===MP_WCP_MIGRATION_ID)$policyIntents[]=$i;}
check(count($policyIntents)===1&&$policyIntents[0]['backupSha256']===$receipt['backupSha256'],'one pre-DDL intent retains the same verified original backup');
check((fileperms($backupPath)&0777)===0600&&(fileperms($receiptPath)&0777)===0600&&glob($scratch.'/backups/.*.cnf')===[],'backup and receipt remain private and temporary credential options are removed');
$p->exec('INSERT INTO westy_automatic_intake(tenant_id,revision,after_alert_id,stopped,updated_at) VALUES(1,7,123,1,UTC_TIMESTAMP())');
$before=$evidence();$output=$apply($archive);
check(str_contains($output,'ALREADY APPLIED')&&$evidence()===$before&&(int)$p->query('SELECT stopped FROM westy_automatic_intake WHERE tenant_id=1')->fetchColumn()===1,'verified repeat preserves populated Stop/cursor history without DDL, backup or new receipt');
rename($receiptPath,$receiptPath.'.held');
check($runner('apply',$archive)[0]!==0,'exact final schema without receipt refuses even with original intent');
rename($receiptPath.'.held',$receiptPath);
file_put_contents($backupPath,$backupBytes.'-- changed');
check($runner('apply',$archive)[0]!==0,'tampered original backup defeats an otherwise valid receipt');
file_put_contents($backupPath,$backupBytes);
$badReceipt=$receipt;$badReceipt['unreviewed']=true;file_put_contents($receiptPath,json_encode($badReceipt));
check($runner('apply',$archive)[0]!==0,'unexpected receipt fields refuse idempotent acceptance');
file_put_contents($receiptPath,$receiptBytes);
$p->exec('ALTER TABLE westy_automatic_intake ADD unexpected INT NULL');
check($runner('apply',$archive)[0]!==0,'receipted schema drift refuses without replay');
$p->exec('ALTER TABLE westy_automatic_intake DROP COLUMN unexpected');
$p->exec('RENAME TABLE westy_automatic_intake TO held_policy_intake');
check($runner('apply',$archive)[0]!==0,'partial namespace refuses despite original receipt and intent');
$p->exec('RENAME TABLE held_policy_intake TO westy_automatic_intake');
check($evidence()===$before&&str_contains($apply($archive),'ALREADY APPLIED'),'all refusals preserve original evidence and recovered exact state verifies without replay');

// Fresh module namespace uses canonical prerequisite definitions, never a second copy of policy SQL.
$module=json_decode(file_get_contents($repo.'/portal/db/modules/westy_capability_policy.json'),true,32,JSON_THROW_ON_ERROR);
check($module['payload']===MP_WCP_MIGRATION_PATH&&$module['sha256']===MP_WCP_SQL_SHA256&&$module['catalogSha256']===MP_WCP_CATALOG_SHA256&&$module['tables']===MP_WCP_TABLES,'canonical module references the independently pinned authoritative payload and catalog');
$admin->exec("CREATE DATABASE `$freshSchema` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
$fresh=new PDO($dsn.';dbname='.$freshSchema,$config['db']['user'],$config['db']['pass'],$options);
foreach($module['freshNamespaceSources'] as $source){
    $sql=str_replace("\r\n","\n",file_get_contents($repo.'/'.$source['path']));
    if(isset($source['createTables']))foreach($source['createTables'] as $table){
        if(preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?'.preg_quote($table,'/').' \([\s\S]*?^\) ENGINE=[^;]+;/m',$sql,$match)!==1)throw new RuntimeException('Canonical prerequisite not found: '.$table);
        $definition=$match[0];
        if($source['path']==='portal/db/schema.sql'&&$table==='jobs'){
            // The frozen HostGator-era literal TEXT default is not valid MySQL 8 syntax.
            // Preserve its empty-string meaning using the expression spelling in this fixture only.
            $definition=str_replace("payload      MEDIUMTEXT NOT NULL DEFAULT ''", "payload      MEDIUMTEXT NOT NULL DEFAULT ('')",$definition,$compatCount);
            check($compatCount===1,'fresh fixture makes only the declared legacy TEXT-default syntax adaptation');
        }
        $fresh->exec($definition);
    }
    else foreach(wd_split_statements(wd_exec_section($sql)) as $statement)$fresh->exec($statement);
}
check(wcp_snapshot($fresh,$freshSchema)['state']==='ready','fresh canonical prerequisite namespace satisfies the same exact additive preflight');
$policySql=file_get_contents($repo.'/'.$module['payload']);wcp_apply($fresh,$freshSchema,$policySql);
check(wcp_snapshot($fresh,$freshSchema)['state']==='applied','fresh module creates the full exact three-table catalog');
foreach(MP_WCP_TABLES as $table){
    $additive=str_replace($schema,'@schema@',json_encode(wfo_table_signature($p,$schema,$table)));
    $freshShape=str_replace($freshSchema,'@schema@',json_encode(wfo_table_signature($fresh,$freshSchema,$table)));
    check($additive===$freshShape,'fresh and additive full catalog parity for '.$table);
}
check(denied(static fn()=>wcp_snapshot($fresh,$schema)),'introspection cannot verify a different database identity');
echo "$pass protected capability migration and canonical namespace checks passed\n";
