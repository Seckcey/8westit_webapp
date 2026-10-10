<?php
/** Exact employee assignment successor. No grants, account writes or down DDL. */
declare(strict_types=1);
require_once __DIR__.'/customer_subject_access_migration_contract.php';
const CDA_SQL_PATH='portal/db/migrations/2026-10-09_customer_device_access.sql';
const CDA_SQL_SHA256='a3718a1f95f71de4d4af79c1030c0a90ed876df12dc21340a8ff4d2675fe7d8d';
const CDA_CATALOG_SHA256='db7a7fc57762914008a66cb98f0fed752e7faabb993b0f51dd86ec8d66438d10';
const CDA_LOCK='milepost:migration:customer_device_access';

function cda_payload():array {
    $sql=wd_normalize_sql((string)file_get_contents(__DIR__.'/../../'.CDA_SQL_PATH));
    $json=(string)file_get_contents(__DIR__.'/customer_device_access_migration_catalog.json');
    if(strlen($sql)!==2366 || !hash_equals(CDA_SQL_SHA256,hash('sha256',$sql))
        || !hash_equals(CDA_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Employee access SQL/catalog integrity mismatch');
    $statements=wd_split_statements((string)preg_replace('/^--[^\n]*(?:\n|$)/m','',$sql));
    if(count($statements)!==2 || !str_starts_with($statements[0],'CREATE TABLE IF NOT EXISTS customer_device_access (')
        || !str_starts_with($statements[1],"ALTER TABLE customer_device_operations\n"))throw new RuntimeException('Unexpected employee access DDL');
    return [$statements,json_decode($json,true,64,JSON_THROW_ON_ERROR)];
}

function cda_actual(PDO $pdo,string $schema):array {
    $tables=[];
    foreach(['customer_device_access','customer_device_operations'] as $table)$tables[$table]=cso_table_signature($pdo,$schema,$table);
    $q=$pdo->prepare("SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE IN ('customer_device_access','customer_device_operations') ORDER BY TRIGGER_NAME");
    $q->execute([$schema]);$triggers=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$name=$r['TRIGGER_NAME'];unset($r['TRIGGER_NAME']);$r['ACTION_STATEMENT']=trim(wd_normalize_sql($r['ACTION_STATEMENT']));$triggers[$name]=$r;}
    return ['tables'=>$tables,'triggers'=>$triggers];
}

function cda_prefixes(string $schema):array {
    [, $catalog]=cda_payload();
    $existing=csa_prefixes($schema);$existing=end($existing);
    $pre=['tables'=>['customer_device_access'=>['exists'=>false],
        'customer_device_operations'=>$existing['tables']['customer_device_operations']],
        'triggers'=>['cdo_customer_access_immutable'=>$existing['triggers']['cdo_customer_access_immutable']]];
    $partial=$pre;
    $partial['tables']['customer_device_access']=json_decode(str_replace('@schema@',$schema,
        json_encode($catalog['assignment_table'],JSON_THROW_ON_ERROR)),true,64,JSON_THROW_ON_ERROR);
    $final=$partial;$final['tables']['customer_device_operations']['checks']['ck_cdo_role']=$catalog['employee_role_check'];
    return [$pre,$partial,$final];
}

function cda_plan(PDO $pdo):array {
    if($pdo->inTransaction())throw new RuntimeException('Migration requires its own connection');
    $schema=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if(preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$schema)!==1)throw new RuntimeException('Invalid target schema');
    foreach(['tenants','clients','agents'] as $table)if(wd_prerequisite_table_mismatches($pdo,$schema,$table)!==[])
        throw new RuntimeException('Employee assignment foreign-key prerequisite mismatch');
    $actual=cda_actual($pdo,$schema);
    $default=(string)$pdo->query('SELECT @@collation_database')->fetchColumn();
    $charsetDefault=(string)$pdo->query('SELECT @@default_collation_for_utf8mb4')->fetchColumn();
    $prefixes=cda_prefixes($schema);$step=array_search($actual,$prefixes,true);
    if($step===false)throw new RuntimeException('Schema drift: no exact reviewed employee access prefix matches');
    if($step===0 && $charsetDefault!=='utf8mb4_0900_ai_ci')throw new RuntimeException('Unsupported utf8mb4 CREATE default');
    $rows=['customer_device_operations'=>(int)$pdo->query('SELECT COUNT(*) FROM customer_device_operations')->fetchColumn()];
    if($actual['tables']['customer_device_access']['exists'])$rows['customer_device_access']=(int)$pdo->query('SELECT COUNT(*) FROM customer_device_access')->fetchColumn();
    if($step<2 && ($rows['customer_device_access']??0)!==0)throw new RuntimeException('Incomplete schema already has employee assignments');
    $identity=$pdo->query('SELECT @@server_uuid AS server_uuid,@@hostname AS hostname,@@port AS port,VERSION() AS mysql_version')->fetch(PDO::FETCH_ASSOC);
    $plan=['contract'=>'customer-device-access-migration-v1','target'=>$identity+['schema'=>$schema],
        'completed_statements'=>$step,'total_statements'=>2,'complete'=>$step===2,
        'sql_sha256'=>CDA_SQL_SHA256,'catalog_sha256'=>CDA_CATALOG_SHA256,
        'database_collation'=>$default,'utf8mb4_create_default'=>$charsetDefault,
        'assignment_collation'=>'utf8mb4_0900_ai_ci','row_counts'=>$rows,
        'schema_sha256'=>hash('sha256',json_encode($actual,JSON_THROW_ON_ERROR)),
        'rollback'=>'Retain assignment enforcement and additive schema, assignments, operation history and audit; never restore a pre-647 employee-visible runtime.'];
    return $plan+['sha256'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))];
}

function cda_apply(PDO $pdo,string $expected,callable $record):array {
    if(preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1)throw new RuntimeException('Exact reviewed plan hash required');
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([CDA_LOCK]);
    if((int)$q->fetchColumn()!==1)throw new RuntimeException('Employee access migration lock is held');
    try{
        $plan=cda_plan($pdo);
        if(!hash_equals($plan['sha256'],$expected))throw new RuntimeException('Migration plan changed; review a fresh plan');
        $record(['event'=>'begin','plan'=>$plan]);[$statements]=cda_payload();
        $prefixes=cda_prefixes($plan['target']['schema']);
        $pdo->exec("SET time_zone = '+00:00'");
        foreach($statements as $i=>$sql){
            if($i<$plan['completed_statements'])continue;
            if(cda_actual($pdo,$plan['target']['schema'])!==$prefixes[$i])throw new RuntimeException('Schema changed during migration');
            $pdo->exec($sql);
            if(cda_actual($pdo,$plan['target']['schema'])!==$prefixes[$i+1])throw new RuntimeException('Post-statement catalog verification failed');
            $record(['event'=>'verified','completed_statements'=>$i+1]);
        }
        $after=cda_plan($pdo);
        if(!$after['complete'] || $after['row_counts']!==($plan['row_counts']+['customer_device_access'=>0]))
            throw new RuntimeException('Post-apply schema or preserved row counts changed');
        $record(['event'=>'complete','plan'=>$after]);return $after;
    }finally{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([CDA_LOCK]);}
}

/** EXPLAIN checks effective runtime privileges without executing reads of assignment rows or writes. */
function cda_runtime_readiness(PDO $runtime,array $plan):array {
    $identity=$runtime->query('SELECT @@server_uuid AS server_uuid,@@hostname AS hostname,@@port AS port,VERSION() AS mysql_version')->fetch(PDO::FETCH_ASSOC);
    $identity['schema']=(string)$runtime->query('SELECT DATABASE()')->fetchColumn();
    if(!$plan['complete'] || $identity!==$plan['target'])
        throw new RuntimeException('Runtime connection does not match the completed migration target');
    foreach([
        'EXPLAIN SELECT * FROM customer_device_access WHERE id=0',
        "EXPLAIN INSERT INTO customer_device_access (tenant_id,client_id,customer_id,agent_id,identity_tenant_slug,reference,request_hash,token_hash,creator_scope_json,created_at,expires_at) SELECT 0,0,'',0,'','','','','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP() WHERE FALSE",
        'EXPLAIN UPDATE customer_device_access SET recipient_subject=recipient_subject,recipient_identity_tenant_slug=recipient_identity_tenant_slug,recipient_name=recipient_name,accepted_at=accepted_at,revoked_at=revoked_at WHERE id=0',
    ] as $sql)$runtime->query($sql)->fetchAll();
    return ['ready'=>true,'schema_sha256'=>$plan['schema_sha256'],'privileges'=>['SELECT','INSERT','UPDATE'],'method'=>'EXPLAIN only; no grants or row changes'];
}
