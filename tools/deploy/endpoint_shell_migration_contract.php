<?php
/** Exact additive desktop authority schema. No legacy ledger or content migration. */
declare(strict_types=1);
require_once __DIR__.'/westy_diagnostics_migration_contract.php';
require_once __DIR__.'/desktop_sessions_migration_contract.php';

const MP_ES_MIGRATION_ID = 'endpoint_shell';
const MP_ES_MIGRATION_REPO_PATH = 'portal/db/migrations/endpoint_shell_v1.sql';
const MP_ES_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_ES_MIGRATION_FULL_SHA256 = '83f77c10a793a91b9985cf4b8a4d0a7ab33a6bbceddd1602f9a7f6f5e2a4c66e';
const MP_ES_MIGRATION_EXEC_SHA256 = '3265c1c5956fa1affee1318dfade2ac2e02a2c1d98bb654d3309069003a35eac';
const MP_ES_MIGRATION_MODE = '100644';
const MP_ES_MIGRATION_SIZE_BYTES = 3641;
const MP_ES_MIGRATION_MAX_BYTES = 65536;
const MP_ES_CATALOG_SHA256 = '78112e768976ce893f883f5375914497d890ec9aad8590f0b981fbf14b5d841b';
const MP_ES_MIGRATION_LOCK = 'milepost:migration:endpoint_shell';
const MP_ES_APPLY_CONFIRMATION = 'APPLY MILEPOST ENDPOINT SHELL MIGRATION';
const MP_ES_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST ENDPOINT SHELL TOOLS FOR ';
const MP_ES_TABLES = ['endpoint_shell_presence','endpoint_shell_actions','endpoint_shell_preferences'];

function es_normalize_sql(string $sql):string{return wd_normalize_sql($sql);}
function es_exec_section(string $sql):string{return wd_exec_section($sql);}
function es_split_statements(string $sql):array{return wd_split_statements($sql);}
function es_payload_shape_ok(array $statements):bool
{
    if(count($statements)!==5||$statements[0]!=='SET NAMES utf8mb4'||$statements[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_ES_TABLES as $i=>$table){
        if(!str_starts_with($statements[$i+2],'CREATE TABLE '.$table.' (')
            ||preg_match('/\b(?:ALTER|INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|DROP|RENAME|GRANT|REVOKE)\b|\bCREATE\s+(?:TRIGGER|EVENT|PROCEDURE)\b/i',$statements[$i+2]))return false;
    }
    return true;
}
function es_payload_errors(string $sql,bool $requireExactBytes=false):array
{
    $source=$requireExactBytes?$sql:es_normalize_sql($sql);$errors=[];
    if(strlen($source)!==MP_ES_MIGRATION_SIZE_BYTES||strlen($source)>MP_ES_MIGRATION_MAX_BYTES)$errors[]='payload size mismatch';
    if(!hash_equals(MP_ES_MIGRATION_FULL_SHA256,hash('sha256',$source)))$errors[]='full payload hash mismatch';
    if(!hash_equals(MP_ES_MIGRATION_EXEC_SHA256,hash('sha256',es_exec_section($source))))$errors[]='executable payload hash mismatch';
    if(!es_payload_shape_ok(es_split_statements(es_exec_section($source))))$errors[]='two session pins and three additive tables required';
    return $errors;
}
function es_expected_tables(string $schema):array
{
    $json=file_get_contents(__DIR__.'/endpoint_shell_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_ES_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('desktop catalog integrity mismatch');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
function es_table_signature(PDO $pdo,string $schema,string $table):array
{
    if(!in_array($table,MP_ES_TABLES,true))throw new InvalidArgumentException('table outside desktop contract');
    $signature=wd_table_signature($pdo,$schema,$table);
    if($signature['exists']){
        // SHOW CREATE covers CHECK expressions, index prefix lengths, generated
        // expressions and every structural byte omitted by the shared projection.
        $definition=$pdo->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1];
        $signature['definition_sha256']=hash('sha256',preg_replace('/ AUTO_INCREMENT=[0-9]+\b/','',$definition));
    }
    return $signature;
}
function es_migration_snapshot(PDO $pdo,string $schema):array
{
    if(!preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$schema)||(string)$pdo->query('SELECT DATABASE()')->fetchColumn()!==$schema)
        throw new RuntimeException('selected database mismatch');
    $mismatches=[];
    if(!ds_migration_snapshot($pdo,$schema)['schema_ok'])$mismatches[]='exact desktop predecessor required';
    foreach(['tenants','clients','agents'] as $table)array_push($mismatches,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $expected=es_expected_tables($schema);$position=0;$gap=false;$rows=0;$counts=[];
    foreach(MP_ES_TABLES as $table){
        $actual=es_table_signature($pdo,$schema,$table);$count=0;
        if(!$actual['exists'])$gap=true;
        else{
            if($gap)$mismatches[]='non-prefix desktop schema';
            if($actual!==($expected[$table]??null))$mismatches[]=$table.' definition mismatch';
            $position++;$count=wd_table_count($pdo,$table,true);$rows+=$count;
        }
        $counts[$table]=$count;
    }
    if($position>0&&$position<3)$mismatches[]='partial desktop schema requires operator recovery';
    $drift=$mismatches!==[];
    return ['recovery_state'=>$drift?'DRIFT':($position===3?'S2':'S0'),'table_exists'=>$position>0,
        'schema_ok'=>!$drift&&$position===3,'partial_create_ok'=>false,
        'drift'=>$drift,'prerequisites_ok'=>$mismatches===[],'row_count'=>$rows,'table_counts'=>$counts,'mismatches'=>$mismatches];
}
function es_apply_statements(PDO $pdo,string $schema,array $statements):array
{
    if(!es_payload_shape_ok($statements)||$pdo->inTransaction())throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]);$pdo->exec($statements[1]);$pre=es_migration_snapshot($pdo,$schema);
    if($pre['schema_ok'])throw new UnexpectedValueException('existing final schema');
    if($pre['drift'])throw new UnexpectedValueException('existing object drift');
    $expected=es_expected_tables($schema);
    for($i=0;$i<3;$i++){
        $pdo->exec($statements[$i+2]);$table=MP_ES_TABLES[$i];
        if(es_table_signature($pdo,$schema,$table)!==$expected[$table]||wd_table_count($pdo,$table,true)!==0)throw new RuntimeException('desktop DDL checkpoint mismatch');
    }
    $post=es_migration_snapshot($pdo,$schema);
    if(!$post['schema_ok']||$post['row_count']!==0)throw new RuntimeException('desktop post-apply verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>$pre['recovery_state']];
}
function es_migration_lock(PDO $pdo):bool
{$q=$pdo->prepare('SELECT GET_LOCK(?,0)');return $q->execute([MP_ES_MIGRATION_LOCK])&&(int)$q->fetchColumn()===1;}
function es_migration_unlock(PDO $pdo):void
{try{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([MP_ES_MIGRATION_LOCK]);}catch(Throwable){}}
function es_manifest_errors(array $manifest):array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_ES_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_ES_MIGRATION_REPO_PATH,'fileName'=>basename(MP_ES_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_ES_MIGRATION_FULL_SHA256,'execSha256'=>MP_ES_MIGRATION_EXEC_SHA256,'mode'=>MP_ES_MIGRATION_MODE,'sizeBytes'=>MP_ES_MIGRATION_SIZE_BYTES];
    return $manifest===$expected&&is_string($manifest['targetSha']??null)&&preg_match('/\A[0-9a-f]{40}\z/D',$manifest['targetSha'])?[]:['manifest mismatch'];
}
