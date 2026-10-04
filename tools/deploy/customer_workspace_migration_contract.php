<?php
/** Exact, atomic CHECK expansion; requires the established release write freeze. */
declare(strict_types=1);
require_once __DIR__.'/customer_device_operations_migration_contract.php';
const MP_CW_SQL_SHA256='02911b1601305aaeb1459f8bf67031e5551695ce2b12aac2e25b6d4653062a02';
const MP_CW_CHECKS_SHA256='6853877346ef6dd73933dcb27b23a7dcf9099d930ed210fdf4cddb5cb08e901e';
const MP_CW_MIGRATION_ID='customer_workspace_recipes';
const MP_CW_MIGRATION_PATH='portal/db/migrations/2026-10-04_customer_workspace_recipes.sql';
const MP_CW_EXEC_SHA256='92165cb04ebb071d2f0319505ee2bf4c74ad31962a82ab7fa5aa555ff03670b9';
const MP_CW_SQL_SIZE=1297;

function cw_manifest_errors(array $manifest):array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CW_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_CW_MIGRATION_PATH,
        'fileName'=>basename(MP_CW_MIGRATION_PATH),'fullSha256'=>MP_CW_SQL_SHA256,
        'execSha256'=>MP_CW_EXEC_SHA256,'mode'=>'100644','sizeBytes'=>MP_CW_SQL_SIZE];
    return $manifest===$expected && is_string($manifest['targetSha']??null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}

function cw_payload_valid(string $sql):bool
{
    $start=strpos($sql,"ALTER TABLE customer_device_operations\n");
    return strlen($sql)===MP_CW_SQL_SIZE && hash_equals(MP_CW_SQL_SHA256,hash('sha256',$sql))
        && $start!==false && hash_equals(MP_CW_EXEC_SHA256,hash('sha256',substr($sql,$start)))
        && substr_count(substr($sql,$start),';')===1;
}

function cw_expected(string $schema):array
{
    $json=file_get_contents(__DIR__.'/customer_workspace_checks.json');
    if(!is_string($json)||!hash_equals(MP_CW_CHECKS_SHA256,hash('sha256',$json)))throw new RuntimeException('Workspace catalog integrity failed');
    $expected=cdo_expected_tables($schema)['customer_device_operations'];
    $expected['checks']=json_decode($json,true,16,JSON_THROW_ON_ERROR);return $expected;
}

function cw_snapshot(PDO $pdo,string $schema):array
{
    $base=cdo_expected_tables($schema)['customer_device_operations'];$next=cw_expected($schema);$actual=cdo_table_signature($pdo,$schema);
    $same=static function(array $expected)use($actual):bool{foreach(['exists','meta','columns','indexes','foreign_keys','checks','triggers'] as $key)if(($expected[$key]??null)!==($actual[$key]??null))return false;return true;};
    return ['state'=>$same($next)?'applied':($same($base)?'ready':'drift'),'rows'=>wd_table_count($pdo,'customer_device_operations',true)];
}

function cw_data_digest(PDO $pdo):string
{
    $hash=hash_init('sha256');$q=$pdo->query('SELECT * FROM customer_device_operations ORDER BY id');
    while($row=$q->fetch(PDO::FETCH_ASSOC))hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR)."\n");
    return hash_final($hash);
}

/** Closed protected-runner projection; a populated predecessor is valid, drift is not. */
function cw_runner_snapshot(PDO $pdo,string $schema):array
{
    $snapshot=cw_snapshot($pdo,$schema);$prerequisites=[];
    foreach(['tenants','clients','agents'] as $table)array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $state=$prerequisites===[]?$snapshot['state']:'drift';
    return $snapshot+['recovery_state'=>$state==='ready'?'W0':($state==='applied'?'W1':'DRIFT'),
        'table_exists'=>true,'schema_ok'=>$state==='applied','drift'=>$state==='drift',
        'prerequisites_ok'=>$prerequisites===[],'partial_create_ok'=>false,
        'row_count'=>$snapshot['rows'],'data_sha256'=>cw_data_digest($pdo)];
}

/** Caller holds both the release write freeze and the existing CDO migration lock. */
function cw_apply(PDO $pdo,string $schema,string $sql):array
{
    if($pdo->inTransaction()||!cw_payload_valid($sql))throw new RuntimeException('Workspace payload refused');
    $pre=cw_snapshot($pdo,$schema);
    if($pre['state']!=='ready')throw new RuntimeException($pre['state']==='applied'?'Workspace already applied; verify original receipt':'Workspace schema drift refused');
    $before=cw_data_digest($pdo);$pdo->exec($sql);$post=cw_snapshot($pdo,$schema);$after=cw_data_digest($pdo);
    if($post['state']!=='applied'||$pre['rows']!==$post['rows']||!hash_equals($before,$after))throw new RuntimeException('Workspace post-apply verification failed; retain backup and write freeze');
    return ['sql_sha256'=>MP_CW_SQL_SHA256,'before'=>$pre,'after'=>$post,'data_sha256'=>$after];
}
