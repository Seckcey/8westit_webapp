<?php
/** Exact, atomic CHECK expansion; requires the established release write freeze. */
declare(strict_types=1);
require_once __DIR__.'/customer_device_operations_migration_contract.php';
const MP_CW_SQL_SHA256='02911b1601305aaeb1459f8bf67031e5551695ce2b12aac2e25b6d4653062a02';
const MP_CW_CHECKS_SHA256='6853877346ef6dd73933dcb27b23a7dcf9099d930ed210fdf4cddb5cb08e901e';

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

/** Caller holds both the release write freeze and the existing CDO migration lock. */
function cw_apply(PDO $pdo,string $schema,string $sql):array
{
    if($pdo->inTransaction()||!hash_equals(MP_CW_SQL_SHA256,hash('sha256',$sql)))throw new RuntimeException('Workspace payload refused');
    $pre=cw_snapshot($pdo,$schema);
    if($pre['state']!=='ready')throw new RuntimeException($pre['state']==='applied'?'Workspace already applied; verify original receipt':'Workspace schema drift refused');
    $before=cw_data_digest($pdo);$pdo->exec($sql);$post=cw_snapshot($pdo,$schema);$after=cw_data_digest($pdo);
    if($post['state']!=='applied'||$pre['rows']!==$post['rows']||!hash_equals($before,$after))throw new RuntimeException('Workspace post-apply verification failed; retain backup and write freeze');
    return ['sql_sha256'=>MP_CW_SQL_SHA256,'before'=>$pre,'after'=>$post,'data_sha256'=>$after];
}
