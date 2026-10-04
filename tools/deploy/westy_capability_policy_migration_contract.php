<?php
/** Exact additive capability-policy contract used by the protected migration runner. */
declare(strict_types=1);
require_once __DIR__.'/westy_alert_queue_migration_contract.php';
require_once __DIR__.'/westy_failure_outbox_migration_contract.php';

const MP_WCP_SQL_SHA256='bf9855a7c76344c68e49be35086d4ff6ec91227bedeaa5956791a347bc560a71';
const MP_WCP_SQL_SIZE=2365;
const MP_WCP_CATALOG_SHA256='ac08ab28f631b1f7723195279e2c49012e07122c4e1a20ec3df783d73c73450d';
const MP_WCP_MIGRATION_PATH='portal/db/migrations/2026-10-04_westy_tenant_policies.sql';
const MP_WCP_MIGRATION_ID='westy_capability_policy';
const MP_WCP_EXEC_SHA256='38b699989fce9dc91a1b107d41dffcb2828765d05a28e3775e3f11cdde8a30d1';
const MP_WCP_TABLES=['westy_tenant_policies','westy_automatic_intake','westy_automatic_queue_origins'];

function wcp_payload_valid(string $sql): bool
{
    if(strlen($sql)!==MP_WCP_SQL_SIZE||!hash_equals(MP_WCP_SQL_SHA256,hash('sha256',$sql)))return false;
    $statements=wd_split_statements(wd_exec_section($sql));
    if(count($statements)!==5||$statements[0]!=='SET NAMES utf8mb4'||$statements[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_WCP_TABLES as $i=>$table){
        $statement=trim((string)preg_replace('/^--[^\n]*(?:\n|$)/m','',$statements[$i+2]));
        if(!str_starts_with($statement,'CREATE TABLE '.$table.' ('))return false;
    }
    return true;
}

function wcp_expected(string $schema): array
{
    if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$schema))throw new RuntimeException('Invalid capability schema name');
    $json=file_get_contents(__DIR__.'/westy_capability_policy_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_WCP_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Westy capability catalog integrity check failed');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}

/** Populated policy rows are preserved; partial or altered DDL is never automatically replayed. */
function wcp_snapshot(PDO $pdo,string $schema): array
{
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$schema)throw new RuntimeException('Capability database identity mismatch');
    $base=waq_migration_snapshot($pdo,$schema);$errors=[];$present=0;$rows=0;
    if(!$base['schema_ok'])$errors[]='exact predecessor queue schema required';
    foreach(wcp_expected($schema) as $table=>$expected){
        $actual=wfo_table_signature($pdo,$schema,$table);
        if(!$actual['exists'])continue;
        $present++;$rows+=wd_table_count($pdo,$table,true);
        foreach(['meta','columns','indexes','foreign_keys','checks','triggers'] as $field)if($actual[$field]!==$expected[$field])$errors[]=$table.' '.$field.' mismatch';
    }
    if($present!==0&&$present!==3)$errors[]='partial capability schema requires operator recovery';
    $state=$errors===[]?($present===3?'applied':'ready'):'drift';
    return ['state'=>$state,'rows'=>$rows,'errors'=>$errors,
        'recovery_state'=>match($state){'ready'=>'S0','applied'=>'S2',default=>'DRIFT'},
        'table_exists'=>$present>0,'schema_ok'=>$state==='applied','partial_create_ok'=>false,
        'drift'=>$state==='drift','prerequisites_ok'=>$base['schema_ok'],'row_count'=>$rows,'mismatches'=>$errors];
}

function wcp_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WCP_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_WCP_MIGRATION_PATH,
        'fileName'=>basename(MP_WCP_MIGRATION_PATH),'fullSha256'=>MP_WCP_SQL_SHA256,
        'execSha256'=>MP_WCP_EXEC_SHA256,'mode'=>'100644','sizeBytes'=>MP_WCP_SQL_SIZE];
    return $manifest===$expected&&is_string($manifest['targetSha']??null)
        &&preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1?[]:['manifest identity or pins mismatch'];
}

/** Requires the release owner's write freeze. DDL failure retains partial evidence and refuses replay. */
function wcp_apply(PDO $pdo,string $schema,string $sql): array
{
    if($pdo->inTransaction()||!wcp_payload_valid($sql)||$pdo->query('SELECT DATABASE()')->fetchColumn()!==$schema)throw new RuntimeException('Westy capability payload or database identity refused');
    $lock=$pdo->prepare('SELECT GET_LOCK(?,0)');$lock->execute(['milepost:migration:westy_capability_policy']);
    if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Westy capability migration lock is busy');
    try{
        $before=wcp_snapshot($pdo,$schema);
        if($before['state']!=='ready')throw new RuntimeException($before['state']==='applied'?'Existing final schema requires its original receipt':'Schema drift refused');
        foreach(wd_split_statements(wd_exec_section($sql)) as $statement)$pdo->exec($statement);
        $after=wcp_snapshot($pdo,$schema);
        if($after['state']!=='applied'||$after['rows']!==0)throw new RuntimeException('Post-apply verification failed; retain write freeze and backup');
        return ['sql_sha256'=>MP_WCP_SQL_SHA256,'before'=>$before,'after'=>$after];
    }finally{$unlock=$pdo->prepare('SELECT RELEASE_LOCK(?)');$unlock->execute(['milepost:migration:westy_capability_policy']);}
}
