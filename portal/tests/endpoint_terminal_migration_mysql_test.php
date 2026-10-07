<?php
/** Actual protected runner over populated legacy history, exact prefix refusals and original evidence. */
declare(strict_types=1);
require __DIR__.'/endpoint_shell_migration_mysql_test.php';
require __DIR__.'/../../tools/deploy/endpoint_terminal_migration_contract.php';
$terminalStart=$pass;
// The predecessor test deliberately leaves a drifted empty action table; recreate its exact pristine DDL.
$p->exec('DROP TABLE endpoint_shell_actions');
$shellStatements=es_split_statements(es_exec_section(file_get_contents($repo.'/'.MP_ES_MIGRATION_REPO_PATH)));
$p->exec($shellStatements[3]);
$terminalSql=file_get_contents($repo.'/'.MP_ET_MIGRATION_REPO_PATH);
check(et_payload_valid($terminalSql)&&!et_payload_valid($terminalSql."\n"),'terminal payload requires exact immutable bytes');
check(et_snapshot($p,$schema)['recovery_state']==='T0','populated desktop predecessor and original probe schema match T0');
check(denied(fn()=>et_snapshot($p,$freshSchema)),'terminal introspection rejects a different database');
copy($repo.'/'.MP_ET_MIGRATION_REPO_PATH,$scratch.'/git/'.MP_ET_MIGRATION_REPO_PATH);
policy_run_ok(['git','add','.'],$scratch.'/git');
policy_run_ok(['git','-c','user.name=Migration Fixture','-c','user.email=fixture@example.invalid','commit','-qm','Reviewed terminal v2 fixture'],$scratch.'/git');
$terminalTarget=trim(policy_run_ok(['git','rev-parse','HEAD'],$scratch.'/git'));
policy_run_ok(['bash','tools/deploy/build_migration.sh',$terminalTarget,MP_ET_MIGRATION_ID,$scratch.'/terminal'],$scratch.'/git');
$terminalArchive=$scratch.'/terminal/milepost-migration.tar.gz';
$p->exec("INSERT INTO endpoint_shell_presence VALUES(REPEAT('a',32),1,1,1,UTC_TIMESTAMP())");
$p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,1,'fixture',0,UTC_TIMESTAMP())");
$p->exec("INSERT INTO endpoint_shell_actions(action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,conversation_id,run_id,origin_channel,request_key,request_hash,script_sha256,mode,effect,state,result_json,created_at,expires_at)
 VALUES(REPEAT('a',32),1,1,1,REPEAT('b',32),'fixture',JSON_OBJECT('subject','fixture'),REPEAT('c',32),REPEAT('d',32),'portal',REPEAT('e',32),REPEAT('f',64),REPEAT('1',64),'inspect','Original effect','completed',JSON_OBJECT('output','Original history'),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO desktop_interactive_sessions(session_id,tenant_id,client_id,agent_id,native_capability_hash,windows_sid,logon_sid,windows_session,last_native_at,created_at,expires_at)
 VALUES(REPEAT('a',32),1,1,1,REPEAT('b',64),'fixture-sid','fixture-logon',1,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO desktop_interactive_actions(action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,conversation_id,origin_channel,request_key,request_hash,state,action_json,result_json,created_at,expires_at)
 VALUES(REPEAT('a',32),REPEAT('a',32),1,1,1,REPEAT('a',32),'fixture',REPEAT('b',32),'portal',REPEAT('c',32),REPEAT('d',64),'executed',JSON_OBJECT('original',true),JSON_OBJECT('ok',true),UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$p->exec("INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,status) VALUES(1,1,1,'done')");$terminalSession=(int)$p->lastInsertId();
$p->exec("INSERT INTO westy_diag_probes(session_id,seq,script,script_sha256,result_excerpt) VALUES($terminalSession,1,'Original script',REPEAT('a',64),'Original result')");
$terminalBefore=et_snapshot($p,$schema);check($terminalBefore['row_count']===7,'every affected history table is populated');
$terminalSaved=[];
// Recreate from the original payloads: replaying SHOW CREATE rewrites CHECK literal encodings in MySQL.
$originalDefinitions=file_get_contents($repo.'/'.MP_ES_MIGRATION_REPO_PATH)."\n".file_get_contents($repo.'/'.MP_DS_MIGRATION_REPO_PATH)."\n".file_get_contents($repo.'/'.MP_WD_MIGRATION_REPO_PATH);
foreach(MP_ET_TABLES as $table){
    if(preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?'.preg_quote($table,'/').' \([\s\S]*?^\) ENGINE=[^;]+;/m',$originalDefinitions,$definition)!==1)throw new RuntimeException('Original fixture definition absent');
    $terminalSaved[$table]=['ddl'=>$definition[0],'rows'=>$p->query('SELECT * FROM '.$table)->fetchAll()];
}
$terminalRestore=static function()use($p,$terminalSaved):void{
    foreach($terminalSaved as $table=>$saved){
        $p->exec('DROP TABLE '.$table);$p->exec($saved['ddl']);
        foreach($saved['rows'] as $row){$columns=implode(',',array_map(static fn($k)=>'`'.$k.'`',array_keys($row)));
            $q=$p->prepare('INSERT INTO '.$table.'('.$columns.') VALUES('.implode(',',array_fill(0,count($row),'?')).')');$q->execute(array_values($row));}
    }
};
check(denied(fn()=>et_apply($p,$schema,$terminalSql,7,str_repeat('0',64)))&&et_snapshot($p,$schema)['recovery_state']==='T0','changed pre-backup digest prevents all DDL');
foreach([1,2,3,4,5,6] as $boundary){
    $interrupted=false;$interruptionMessage='';
    try{et_apply($p,$schema,$terminalSql,7,$terminalBefore['data_sha256'],static function(int $step)use($boundary):void{if($step===$boundary)throw new RuntimeException('Synthetic interrupted process');});}
    catch(RuntimeException $failure){$interrupted=true;$interruptionMessage=$failure->getMessage();}
    $snapshot=et_snapshot($p,$schema);
    check($interrupted&&$snapshot['recovery_state']==='T'.$boundary&&$snapshot['data_sha256']===$terminalBefore['data_sha256'],'exact interrupted checkpoint preserves original content T'.$boundary.' ('.$snapshot['recovery_state'].', '.$interruptionMessage.')');
    $beforeEvidence=$evidence();check($runner('apply',$terminalArchive)[0]!==0&&$evidence()===$beforeEvidence,'protected runner refuses unreceipted T'.$boundary.' without backup replacement or replay');
    check(denied(fn()=>et_apply($p,$schema,$terminalSql,7,$terminalBefore['data_sha256'])),'low-level applier also refuses partial/final replay T'.$boundary);
    $constraints=$p->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='endpoint_shell_actions' AND CONSTRAINT_TYPE='CHECK'")->fetchAll(PDO::FETCH_COLUMN);
    check(in_array($boundary<6?'endpoint_shell_staff_binding':'endpoint_terminal_staff_binding',$constraints,true),'binding constraint never absent at T'.$boundary);
    $terminalRestore();
    check(et_snapshot($p,$schema)===$terminalBefore,'synthetic restore returns exact predecessor and content after T'.$boundary);
}
$steps=et_statements($terminalSql);$p->exec($steps[3]);
check(et_snapshot($p,$schema)['recovery_state']==='DRIFT'&&$runner('apply',$terminalArchive)[0]!==0,'non-prefix column order is drift, never resumable');$terminalRestore();
foreach([$shellReceipt,$desktopReceiptPath] as $required){
    rename($required,$required.'.held');check($runner('apply',$terminalArchive)[0]!==0,'original predecessor receipt required');rename($required.'.held',$required);
}
$beforeEvidence=$evidence();check($runner('apply',$terminalArchive,['MP_MYSQLDUMP'=>'/bin/false'])[0]!==0&&$evidence()===$beforeEvidence&&et_snapshot($p,$schema)['recovery_state']==='T0','failed real backup precedes all terminal DDL');
$apply($terminalArchive);$terminalAfter=et_snapshot($p,$schema);
check($terminalAfter['recovery_state']==='T6'&&$terminalAfter['row_count']===7&&$terminalAfter['data_sha256']===$terminalBefore['data_sha256'],'protected apply preserves every legacy row and value');
check(et_defaults_unchanged($p,6),'new fields preserve legacy mode, opt-out, and null content');
$terminalReceipt=null;$terminalIntent=null;
foreach(glob($scratch.'/backups/milepost-migration-*.json') as $file){$r=json_decode(file_get_contents($file),true);
    if(($r['migrationId']??null)!==MP_ET_MIGRATION_ID)continue;
    if($r['kind']==='milepost-migration-receipt')$terminalReceipt=$file;else $terminalIntent=$file;
}
check($terminalReceipt!==null&&$terminalIntent!==null,'original protected backup intent and final receipt retained');
$terminalProof=json_decode(file_get_contents($terminalReceipt),true);$terminalBackup=$scratch.'/backups/'.$terminalProof['backupFile'];$terminalBackupBytes=file_get_contents($terminalBackup);
check(str_contains($terminalBackupBytes,'Original history')&&!str_contains($terminalBackupBytes,'`terminal_json`'),'actual backup contains old populated schema and content before DDL');
$checkpointFiles=glob($scratch.'/backups/milepost-terminal-apply-*.jsonl');
$checkpointRows=array_map(static fn($line)=>json_decode($line,true),file($checkpointFiles[0],FILE_IGNORE_NEW_LINES));
check(array_column($checkpointRows,'state')===['started','T1','T2','T3','T4','T5','T6','verified'],'durable per-DDL checkpoints preserve precise interruption position');
foreach([$terminalReceipt,$terminalIntent] as $required){rename($required,$required.'.held');check($runner('apply',$terminalArchive)[0]!==0,'missing original v2 evidence refuses final adoption');rename($required.'.held',$required);}
file_put_contents($terminalBackup,$terminalBackupBytes.'changed');check($runner('apply',$terminalArchive)[0]!==0,'original backup tampering refuses final adoption');file_put_contents($terminalBackup,$terminalBackupBytes);
$beforeEvidence=$evidence();check(str_contains($apply($terminalArchive),'ALREADY APPLIED')&&$beforeEvidence===$evidence(),'receipted repeat does not issue DDL or replace original evidence');
$p->exec("UPDATE endpoint_shell_actions SET terminal_json=JSON_OBJECT('version',2),terminal_progress_json=JSON_OBJECT('state','completed')");
check(str_contains($apply($terminalArchive),'ALREADY APPLIED'),'legitimate later v2 history does not invalidate schema receipt');
// Canonical fresh namespace reaches the same final catalog through the pinned module payload.
$diag=file_get_contents($repo.'/portal/db/migrations/2026-09-02_westy_diagnostics.sql');
preg_match('/CREATE TABLE IF NOT EXISTS westy_diag_probes \([\s\S]*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',$diag,$match);$fresh->exec($match[0]);
$freshBefore=et_snapshot($fresh,$freshSchema);et_apply($fresh,$freshSchema,$terminalSql,0,$freshBefore['data_sha256']);
foreach(MP_ET_TABLES as $table)check(et_table_signature($fresh,$freshSchema,$table)===et_table_signature($p,$schema,$table),'fresh/additive v2 catalog parity '.$table);
$module=json_decode(file_get_contents($repo.'/portal/db/modules/endpoint_terminal_v2.json'),true);
check($module['catalogSha256']===MP_ET_CATALOG_SHA256&&$module['sha256']===MP_ET_FULL_SHA256&&$module['prerequisiteMigration']==='endpoint_shell','canonical v2 module pins schema and predecessor');
$p->exec('ALTER TABLE endpoint_shell_actions ADD unexpected INT NULL');check($runner('apply',$terminalArchive)[0]!==0,'final drift refuses even with original receipts');
echo ($pass-$terminalStart)." protected populated terminal v2 migration checks passed\n";
