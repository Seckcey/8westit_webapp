<?php
/** Additive, resumable only at an exact reviewed schema prefix. No grants or down DDL. */
declare(strict_types=1);
require_once __DIR__.'/customer_security_orders_migration_contract.php';
const CSA_TABLES=['customer_subject_access','customer_subject_access_events','customer_device_operations','customer_portal_enrollments','customer_security_orders'];
const CSA_NEW_TABLES=['customer_subject_access','customer_subject_access_events'];
const CSA_TRIGGERS=['cdo_customer_access_immutable','cpe_customer_access_immutable','cso_customer_access_immutable',
    'customer_subject_access_update','customer_subject_access_no_delete','customer_subject_access_insert_event',
    'customer_subject_access_update_event','customer_subject_access_events_no_update','customer_subject_access_events_no_delete'];
const CSA_SQL_SHA256='08314a2e9622eebabe84bd53d082ed00ed5306f3b68e12154a2e341b180d565e';
const CSA_CATALOG_SHA256='eea814113d34dc8e283c707b2d65e04fde4d48819ada5366b2cef27620d6363b';
function csa_actual(PDO $pdo,string $schema):array {
    $tables=[];foreach(CSA_TABLES as $table)$tables[$table]=cso_table_signature($pdo,$schema,$table);
    $q=$pdo->prepare('SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE IN (?,?,?,?,?) ORDER BY TRIGGER_NAME');
    $q->execute([$schema,...CSA_TABLES]);$triggers=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$name=$r['TRIGGER_NAME'];unset($r['TRIGGER_NAME']);$r['ACTION_STATEMENT']=trim(str_replace("\r\n","\n",$r['ACTION_STATEMENT']));$triggers[$name]=$r;}
    return ['tables'=>$tables,'triggers'=>$triggers];
}
function csa_payload():array {
    $sql=file_get_contents(__DIR__.'/../../portal/db/migrations/2026-10-06_customer_subject_access.sql');
    $catalog=file_get_contents(__DIR__.'/customer_subject_access_migration_catalog.json');
    if(!hash_equals(CSA_SQL_SHA256,hash('sha256',$sql)) || !hash_equals(CSA_CATALOG_SHA256,hash('sha256',$catalog)))
        throw new RuntimeException('Customer access SQL/catalog integrity mismatch');
    $statements=cso_split_statements(cso_exec_section($sql));
    if(count($statements)!==16)throw new RuntimeException('Unexpected customer access statement count');
    return [$statements,$catalog];
}
function csa_prefixes(string $schema):array {
    [$statements,$json]=csa_payload();
    $final=json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
    $current=$final;
    foreach(CSA_NEW_TABLES as $table)$current['tables'][$table]=['exists'=>false];
    foreach(array_diff(CSA_TABLES,CSA_NEW_TABLES) as $table){
        unset($current['tables'][$table]['columns']['customer_access_json']);
        $current['tables'][$table]['triggers']=array_values(array_diff($current['tables'][$table]['triggers'],CSA_TRIGGERS));
    }
    foreach(CSA_TRIGGERS as $name)unset($current['triggers'][$name]);
    $prefixes=[$current];
    foreach($statements as $sql){
        if(preg_match('/^CREATE TABLE (\w+)/',$sql,$m)){
            $current['tables'][$m[1]]=$final['tables'][$m[1]];$current['tables'][$m[1]]['triggers']=[];
        }elseif(preg_match('/^ALTER TABLE (\w+) ADD COLUMN customer_access_json JSON NULL$/',$sql,$m)){
            $current['tables'][$m[1]]['columns']['customer_access_json']=$final['tables'][$m[1]]['columns']['customer_access_json'];
        }elseif(preg_match('/^CREATE TRIGGER (\w+)/',$sql,$m)){
            $t=$final['triggers'][$m[1]];$current['triggers'][$m[1]]=$t;ksort($current['triggers']);
            $current['tables'][$t['EVENT_OBJECT_TABLE']]['triggers'][]=$m[1];sort($current['tables'][$t['EVENT_OBJECT_TABLE']]['triggers']);
        }elseif(!str_starts_with($sql,'SET '))throw new RuntimeException('Unexpected customer access DDL');
        $prefixes[]=$current;
    }
    if($current!==$final)throw new RuntimeException('Customer access catalog does not describe the executable SQL');
    return $prefixes;
}
function csa_plan(PDO $pdo):array {
    if($pdo->inTransaction())throw new RuntimeException('Migration requires its own connection');
    $schema=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if(preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$schema)!==1)throw new RuntimeException('Invalid target schema');
    $actual=csa_actual($pdo,$schema);$prefixes=csa_prefixes($schema);$step=null;
    // Session pins produce identical prefixes; safely repeat them when starting.
    foreach($prefixes as $i=>$prefix)if($actual===$prefix){$step=$i===2?0:$i;break;}
    if($step===null)throw new RuntimeException('Schema drift: no exact reviewed migration prefix matches');
    $rows=[];
    foreach(CSA_TABLES as $table)if($actual['tables'][$table]['exists'])$rows[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    if($step<count($prefixes)-1){
        foreach(CSA_NEW_TABLES as $table)if(($rows[$table]??0)!==0)throw new RuntimeException('Incomplete schema already has access rows');
        foreach(array_diff(CSA_TABLES,CSA_NEW_TABLES) as $table)
            if(isset($actual['tables'][$table]['columns']['customer_access_json'])
                && (int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE customer_access_json IS NOT NULL')->fetchColumn()!==0)
                throw new RuntimeException('Incomplete schema already has membership receipts');
    }
    $identity=$pdo->query('SELECT @@server_uuid AS server_uuid,@@hostname AS hostname,@@port AS port,VERSION() AS mysql_version')->fetch(PDO::FETCH_ASSOC);
    $plan=['contract'=>'customer-subject-access-migration-v1','target'=>$identity+['schema'=>$schema],
        'completed_statements'=>$step,'total_statements'=>count($prefixes)-1,'complete'=>$step===count($prefixes)-1,
        'sql_sha256'=>CSA_SQL_SHA256,'catalog_sha256'=>CSA_CATALOG_SHA256,'row_counts'=>$rows,
        'schema_sha256'=>hash('sha256',json_encode($actual,JSON_THROW_ON_ERROR)),
        'rollback'=>'Revoke memberships with a new generation; restore application code; retain additive schema and audit rows.'];
    return $plan+['sha256'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))];
}
function csa_apply(PDO $pdo,string $expected,callable $record):array {
    if(preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1)throw new RuntimeException('Exact reviewed plan hash required');
    if((int)$pdo->query("SELECT GET_LOCK('milepost:migration:customer_subject_access',0)")->fetchColumn()!==1)throw new RuntimeException('Customer access migration lock is held');
    try{
        $plan=csa_plan($pdo);
        if(!hash_equals($plan['sha256'],$expected))throw new RuntimeException('Migration plan changed; review a fresh plan');
        $record(['event'=>'begin','plan'=>$plan]);[$statements]=csa_payload();$schema=$plan['target']['schema'];
        $prefixes=csa_prefixes($schema);
        foreach($statements as $i=>$sql){
            if($i<$plan['completed_statements']){if(str_starts_with($sql,'SET '))$pdo->exec($sql);continue;}
            if(csa_actual($pdo,$schema)!==$prefixes[$i])throw new RuntimeException('Schema changed during migration');
            $pdo->exec($sql);
            if(csa_actual($pdo,$schema)!==$prefixes[$i+1])throw new RuntimeException('Post-statement catalog verification failed');
            $record(['event'=>'verified','completed_statements'=>$i+1]);
        }
        $after=csa_plan($pdo);if(!$after['complete'])throw new RuntimeException('Migration incomplete');
        $record(['event'=>'complete','plan'=>$after]);return $after;
    }finally{$pdo->query("SELECT RELEASE_LOCK('milepost:migration:customer_subject_access')");}
}
