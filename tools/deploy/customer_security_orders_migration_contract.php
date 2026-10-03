<?php
/** Exact additive order/install ledger and rollback-runtime execution fences. */
declare(strict_types=1);
require_once __DIR__.'/westy_diagnostics_migration_contract.php';
const MP_CSO_MIGRATION_ID='customer_security_orders';
const MP_CSO_MIGRATION_REPO_PATH='portal/db/migrations/2026-10-03_customer_security_orders.sql';
const MP_CSO_MIGRATION_START_MARKER='SET NAMES utf8mb4;';
const MP_CSO_MIGRATION_FULL_SHA256='b4a8a4c34de12a70a87951169bfc565624589deef273718550297b0f50091d9d';
const MP_CSO_MIGRATION_EXEC_SHA256='0e31a5effd2ea1a4623b49f66f723146acb83c4d2e85efa17a613af6c8a67f0e';
const MP_CSO_MIGRATION_MODE='100644';
const MP_CSO_MIGRATION_SIZE_BYTES=13287;
const MP_CSO_MIGRATION_MAX_BYTES=65536;
const MP_CSO_CATALOG_SHA256='6b5333bffb7928c31f9ded270e9f5e36a04ab47e79ffb09f0a564868d6854737';
const MP_CSO_MIGRATION_LOCK='milepost:migration:customer_security_orders';
const MP_CSO_APPLY_CONFIRMATION='APPLY MILEPOST CUSTOMER SECURITY ORDERS MIGRATION';
const MP_CSO_TOOL_SYNC_CONFIRMATION_PREFIX='SYNCED MILEPOST CUSTOMER SECURITY ORDERS TOOLS FOR ';
const MP_CSO_TABLES=['customer_security_orders','customer_security_installations','customer_security_agent_locks'];
const MP_CSO_TRIGGERS=['cso_guard_customer_install_insert','cso_guard_customer_job_insert','cso_guard_installation_facts',
    'cso_guard_order_facts','cso_guard_legacy_install_insert','cso_guard_legacy_install_update','cso_guard_customer_job_update'];

function cso_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function cso_exec_section(string $sql): string { return wd_exec_section($sql); }
function cso_split_statements(string $sql): array
{
    $parts=explode('DELIMITER $$',cso_normalize_sql($sql));
    if(count($parts)!==2 || !str_ends_with(trim($parts[1]),'DELIMITER ;'))return [];
    $statements=wd_split_statements($parts[0]);
    foreach(explode('$$',substr(trim($parts[1]),0,-strlen('DELIMITER ;'))) as $statement)if(trim($statement)!=='')$statements[]=trim($statement);
    return $statements;
}
function cso_payload_shape_ok(array $s): bool
{
    if(count($s)!==12 || $s[0]!=='SET NAMES utf8mb4' || $s[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_CSO_TABLES as $i=>$table)if(!str_starts_with($s[$i+2],'CREATE TABLE IF NOT EXISTS '.$table.' ('))return false;
    foreach(MP_CSO_TRIGGERS as $i=>$trigger)if(!str_starts_with($s[$i+5],'CREATE TRIGGER IF NOT EXISTS '.$trigger.' BEFORE '))return false;
    return true;
}
function cso_payload_errors(string $sql,bool $requireExactBytes=false): array
{
    $source=$requireExactBytes?$sql:cso_normalize_sql($sql);$errors=[];
    if(strlen($source)!==MP_CSO_MIGRATION_SIZE_BYTES || strlen($source)>MP_CSO_MIGRATION_MAX_BYTES)$errors[]='payload size mismatch';
    if(!hash_equals(MP_CSO_MIGRATION_FULL_SHA256,hash('sha256',$source)))$errors[]='full payload hash mismatch';
    if(!hash_equals(MP_CSO_MIGRATION_EXEC_SHA256,hash('sha256',cso_exec_section($source))))$errors[]='executable payload hash mismatch';
    if(!cso_payload_shape_ok(cso_split_statements(cso_exec_section($source))))$errors[]='only pinned tables and guards are allowed';
    return $errors;
}
function cso_table_signature(PDO $p,string $schema,string $table): array
{
    $s=wd_table_signature($p,$schema,$table);if(!$s['exists'])return $s;
    $q=$p->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc
        JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
        WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK' ORDER BY tc.CONSTRAINT_NAME");
    $q->execute([$schema,$table]);$s['checks']=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$s['checks'][$r['CONSTRAINT_NAME']]=['enforced'=>$r['ENFORCED']==='YES','clause'=>$r['CHECK_CLAUSE']];
    $q=$p->prepare("SELECT COLUMN_NAME,GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND GENERATION_EXPRESSION<>'' ORDER BY COLUMN_NAME");
    $q->execute([$schema,$table]);$s['generated']=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$s['generated'][$r['COLUMN_NAME']]=$r['GENERATION_EXPRESSION'];
    return $s;
}
function cso_trigger_signature(PDO $p,string $schema): array
{
    $q=$p->prepare("SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND LEFT(TRIGGER_NAME,4)='cso_' ORDER BY TRIGGER_NAME");
    $q->execute([$schema]);$s=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$name=$r['TRIGGER_NAME'];unset($r['TRIGGER_NAME']);$r['ACTION_STATEMENT']=trim(str_replace("\r\n","\n",$r['ACTION_STATEMENT']));$s[$name]=$r;}
    return $s;
}
function cso_expected_catalog(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_security_orders_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_CSO_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Order schema catalog failed integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
function cso_migration_snapshot(PDO $p,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients','agents','jobs'] as $t)array_push($prerequisites,...wd_prerequisite_table_mismatches($p,$schema,$t));
    if(!wd_table_exists($p,$schema,'bitdefender_deployments'))$prerequisites[]='legacy installation ledger missing';
    else {
        $q=$p->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');$q->execute([$schema,'bitdefender_deployments']);
        if(array_diff(['tenant_id','agent_id','state','link_delivered_at','installer_exit_code'],$q->fetchAll(PDO::FETCH_COLUMN))!==[])$prerequisites[]='legacy ledger prerequisite mismatch';
    }
    $catalog=cso_expected_catalog($schema);$exists=0;$rows=0;$mismatches=[];
    foreach(MP_CSO_TABLES as $table) {
        $actual=cso_table_signature($p,$schema,$table);
        if($actual['exists']){$exists++;$rows+=wd_table_count($p,$table,true);if($actual!==$catalog['tables'][$table])$mismatches[]=$table.' signature mismatch';}
    }
    $triggers=cso_trigger_signature($p,$schema);
    $pristine=$exists===0 && $triggers===[];
    $complete=$exists===3 && $triggers===$catalog['triggers'] && $mismatches===[];
    if(!$pristine && !$complete)$mismatches[]='partial objects or trigger drift';
    $state=$prerequisites===[]?($pristine?'S0':($complete?'S2':'DRIFT')):'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function cso_apply_statements(PDO $p,string $schema,array $statements): array
{
    if(!cso_payload_shape_ok($statements)||$p->inTransaction())throw new InvalidArgumentException('invalid migration context');
    $pre=cso_migration_snapshot($p,$schema);
    if($pre['recovery_state']==='S2')throw new UnexpectedValueException('existing final schema');
    if($pre['recovery_state']!=='S0')throw new UnexpectedValueException('existing object drift');
    foreach($statements as $statement)$p->exec($statement);
    $post=cso_migration_snapshot($p,$schema);
    if(!$post['schema_ok'] || $post['row_count']!==0)throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}
function cso_migration_lock(PDO $p): bool { $q=$p->prepare('SELECT GET_LOCK(?,0)');return $q->execute([MP_CSO_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1; }
function cso_migration_unlock(PDO $p): void { try{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([MP_CSO_MIGRATION_LOCK]);}catch(Throwable){} }
function cso_manifest_errors(array $m): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CSO_MIGRATION_ID,
        'targetSha'=>$m['targetSha']??null,'repoPath'=>MP_CSO_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CSO_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_CSO_MIGRATION_FULL_SHA256,'execSha256'=>MP_CSO_MIGRATION_EXEC_SHA256,'mode'=>MP_CSO_MIGRATION_MODE,'sizeBytes'=>MP_CSO_MIGRATION_SIZE_BYTES];
    return $m===$expected && is_string($m['targetSha']??null) && preg_match('/^[a-f0-9]{40}$/D',$m['targetSha'])===1?[]:['manifest values mismatch'];
}
