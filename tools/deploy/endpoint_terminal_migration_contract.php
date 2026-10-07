<?php
/** Exact row-preserving v2 tail. Partial DDL is evidence for recovery, never permission to replay. */
declare(strict_types=1);
require_once __DIR__.'/endpoint_shell_migration_contract.php';

const MP_ET_MIGRATION_ID='endpoint_terminal_v2';
const MP_ET_MIGRATION_REPO_PATH='portal/db/migrations/endpoint_terminal_v2.sql';
const MP_ET_FULL_SHA256='1f6cb07e00ab44cf4e7e8f1e33a1a2c4b3e93c5df4533d3428ad0fe3d55819ab';
const MP_ET_EXEC_SHA256='ad44082af75c27bb7f3429e12d15a0dee548a38c44f2db913884da47c12a278e';
const MP_ET_SIZE=1363;
const MP_ET_CATALOG_SHA256='bcf485c342568d8fc62e106739e82b5059c7afcca91f4a2f63db009217d0e725';
const MP_ET_TABLES=['endpoint_shell_presence','endpoint_shell_actions','endpoint_shell_preferences',
    'desktop_interactive_sessions','desktop_interactive_actions','desktop_interactive_events','westy_diag_probes'];
const MP_ET_NEW_COLUMNS=[
    'endpoint_shell_actions'=>['terminal_json'=>null,'terminal_progress_json'=>null,'terminal_control_json'=>null,'terminal_dispatched_at'=>null],
    'endpoint_shell_preferences'=>['tool_restrictions_json'=>null,'tool_revision'=>0],
    'desktop_interactive_sessions'=>['control_version'=>1],
    'westy_diag_probes'=>['terminal_review_json'=>null],
];

function et_statements(string $sql):array
{return array_map('wd_strip_comments',wd_split_statements(wd_exec_section($sql)));}
function et_payload_valid(string $sql):bool
{
    return strlen($sql)===MP_ET_SIZE && hash_equals(MP_ET_FULL_SHA256,hash('sha256',$sql))
        && hash_equals(MP_ET_EXEC_SHA256,hash('sha256',wd_exec_section($sql))) && count(et_statements($sql))===8;
}
function et_catalog():array
{
    $file=__DIR__.'/endpoint_terminal_migration_catalog.json';
    if(!is_file($file)||is_link($file)||!hash_equals(MP_ET_CATALOG_SHA256,hash_file('sha256',$file)))throw new RuntimeException('Terminal catalog integrity failed');
    return json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
}
/** SHOW CREATE covers types, exact CHECK expressions, generated expressions, indexes and FK targets. */
function et_table_signature(PDO $pdo,string $schema,string $table):array
{
    if(!in_array($table,MP_ET_TABLES,true))throw new InvalidArgumentException('Table outside terminal contract');
    $signature=wd_table_signature($pdo,$schema,$table);
    if(!$signature['exists'])return $signature;
    $definition=$pdo->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1];
    return ['definition_sha256'=>hash('sha256',preg_replace('/ AUTO_INCREMENT=[0-9]+\b/','',$definition)),
        'foreign_keys'=>array_map(static function(array $fk)use($schema):array{
            // Keep cross-database FKs visible; only the selected namespace is abstracted.
            if($fk['referenced_schema']===$schema)$fk['referenced_schema']='@schema@';return $fk;
        },$signature['foreign_keys']),'triggers'=>$signature['triggers']];
}
/** Hash the original ordered column projection, excluding only v2 columns. No row values leave the process. */
function et_data_digest(PDO $pdo,array $catalog):string
{
    $hash=hash_init('sha256');
    foreach(MP_ET_TABLES as $table){
        $projection=$catalog['projection'][$table];
        foreach(array_merge($projection['columns'],$projection['primary']) as $name)
            if(!is_string($name)||preg_match('/^[a-z0-9_]+$/D',$name)!==1)throw new RuntimeException('Invalid catalog projection');
        $quote=static fn(string $s):string=>'`'.$s.'`';
        hash_update($hash,$table."\n");
        $q=$pdo->query('SELECT '.implode(',',array_map($quote,$projection['columns'])).' FROM `'.$table.'` ORDER BY '.implode(',',array_map($quote,$projection['primary'])));
        while($row=$q->fetch(PDO::FETCH_ASSOC))hash_update($hash,serialize($row)."\n");
    }
    return hash_final($hash);
}
function et_snapshot(PDO $pdo,string $schema):array
{
    if(preg_match('/^[A-Za-z0-9_]{1,64}$/D',$schema)!==1||$pdo->query('SELECT DATABASE()')->fetchColumn()!==$schema)throw new RuntimeException('Database identity mismatch');
    $catalog=et_catalog();$actual=[];$rows=0;$allExist=true;
    foreach(MP_ET_TABLES as $table){
        $actual[$table]=et_table_signature($pdo,$schema,$table);
        $exists=($actual[$table]['exists']??true)===true;$allExist=$allExist&&$exists;
        if($exists)$rows+=wd_table_count($pdo,$table,true);
    }
    $position=array_search($actual,$catalog['states'],true);
    $prerequisites=wcp_snapshot($pdo,$schema)['schema_ok'];
    foreach(['tenants','clients','agents','jobs','westy_diag_sessions'] as $table)
        if(wd_prerequisite_table_mismatches($pdo,$schema,$table)!==[])$prerequisites=false;
    $exact=$position!==false&&$prerequisites;
    return ['recovery_state'=>$exact?'T'.$position:'DRIFT','table_exists'=>$allExist,
        'schema_ok'=>$exact&&$position===6,'partial_create_ok'=>false,'drift'=>!$exact,
        'prerequisites_ok'=>$prerequisites,'row_count'=>$rows,
        'data_sha256'=>$exact?et_data_digest($pdo,$catalog):'',
        'checkpoint'=>$exact?$position:null];
}
/** Fresh defaults are checked only during DDL. Subsequent legitimate v2 history may populate them. */
function et_defaults_unchanged(PDO $pdo,int $checkpoint):bool
{
    foreach(array_slice(MP_ET_NEW_COLUMNS,0,min($checkpoint,4),true) as $table=>$columns){
        $conditions=[];foreach($columns as $name=>$value)$conditions[]=$value===null?'`'.$name.'` IS NOT NULL':'`'.$name.'` <> '.(int)$value;
        if((int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'` WHERE '.implode(' OR ',$conditions))->fetchColumn()!==0)return false;
    }
    return true;
}
/** Caller owns the global release lock, write freeze and durable original backup/intent. */
function et_apply(PDO $pdo,string $schema,string $sql,int $rows,string $digest,?callable $checkpoint=null):array
{
    if($pdo->inTransaction()||!et_payload_valid($sql))throw new RuntimeException('Terminal payload refused');
    $pre=et_snapshot($pdo,$schema);
    if($pre['recovery_state']!=='T0'||$pre['row_count']!==$rows||!hash_equals($digest,$pre['data_sha256']))throw new RuntimeException('Terminal preflight changed; no automatic recovery');
    $statements=et_statements($sql);$pdo->exec($statements[0]);$pdo->exec($statements[1]);
    for($step=1;$step<=6;$step++){
        $pdo->exec($statements[$step+1]);$post=et_snapshot($pdo,$schema);
        if($post['recovery_state']!=='T'.$step||$post['row_count']!==$rows||!hash_equals($digest,$post['data_sha256'])||!et_defaults_unchanged($pdo,$step))
            throw new RuntimeException('Terminal checkpoint mismatch; retain freeze and original evidence');
        if($checkpoint!==null)$checkpoint($step,$post);
    }
    return $post;
}
function et_manifest_errors(array $manifest):array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_ET_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_ET_MIGRATION_REPO_PATH,'fileName'=>basename(MP_ET_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_ET_FULL_SHA256,'execSha256'=>MP_ET_EXEC_SHA256,'mode'=>'100644','sizeBytes'=>MP_ET_SIZE];
    return $manifest===$expected&&is_string($manifest['targetSha']??null)&&preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1?[]:['Manifest mismatch'];
}
