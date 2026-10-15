<?php
/** Exact additive Coastmark association key and retained-assertion ledger for original commercial orders. */
declare(strict_types=1);
require_once __DIR__.'/customer_security_orders_migration_contract.php';
require_once __DIR__.'/customer_subject_access_migration_contract.php';
const MP_CSOA_MIGRATION_ID='customer_security_order_associations';
const MP_CSOA_MIGRATION_REPO_PATH='portal/db/migrations/2026-10-18_customer_security_order_associations.sql';
const MP_CSOA_MIGRATION_START_MARKER='SET NAMES utf8mb4;';
// The payload begins at its start marker, so the executable section is the whole file.
const MP_CSOA_MIGRATION_FULL_SHA256='ec0f67858f582e26e2e519815707210eaff0ea5401f6a22ba840591cffbb36db';
const MP_CSOA_MIGRATION_EXEC_SHA256='ec0f67858f582e26e2e519815707210eaff0ea5401f6a22ba840591cffbb36db';
const MP_CSOA_MIGRATION_MODE='100644';
const MP_CSOA_MIGRATION_SIZE_BYTES=2900;
const MP_CSOA_MIGRATION_MAX_BYTES=65536;
const MP_CSOA_CATALOG_SHA256='00fea89533fecea517d3f13beabf8b2ff326c74352f68018fb92923f03f784fc';
const MP_CSOA_MIGRATION_LOCK='milepost:migration:customer_security_order_associations';
const MP_CSOA_APPLY_CONFIRMATION='APPLY MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS MIGRATION';
const MP_CSOA_TOOL_SYNC_CONFIRMATION_PREFIX='SYNCED MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS TOOLS FOR ';
const MP_CSOA_TABLES=['customer_security_order_associations','customer_security_order_association_assertions'];

function csoa_split_statements(string $sql): array { return wd_split_statements($sql); }
function csoa_payload_shape_ok(array $s): bool
{
    if(count($s)!==2+count(MP_CSOA_TABLES) || $s[0]!=='SET NAMES utf8mb4' || $s[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_CSOA_TABLES as $i=>$table)if(!str_starts_with(wd_strip_comments($s[$i+2]),'CREATE TABLE IF NOT EXISTS '.$table.' ('))return false;
    return true;
}
function csoa_payload_errors(string $sql,bool $requireExactBytes=false): array
{
    $source=$requireExactBytes?$sql:cso_normalize_sql($sql);$errors=[];
    if(strlen($source)!==MP_CSOA_MIGRATION_SIZE_BYTES || strlen($source)>MP_CSOA_MIGRATION_MAX_BYTES)$errors[]='payload size mismatch';
    if(!hash_equals(MP_CSOA_MIGRATION_FULL_SHA256,hash('sha256',$source)))$errors[]='full payload hash mismatch';
    if(!hash_equals(MP_CSOA_MIGRATION_EXEC_SHA256,hash('sha256',cso_exec_section($source))))$errors[]='executable payload hash mismatch';
    if(!csoa_payload_shape_ok(csoa_split_statements(cso_exec_section($source))))$errors[]='only the two pinned tables are allowed';
    return $errors;
}
/** Any trigger on the two tables is drift: the pinned schema has none. */
function csoa_trigger_signature(PDO $p,string $schema): array
{
    $q=$p->prepare('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE IN (?,?) ORDER BY TRIGGER_NAME');
    $q->execute([$schema,...MP_CSOA_TABLES]);
    return array_values(array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN)));
}
function csoa_expected_catalog(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_security_order_associations_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_CSOA_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Order association schema catalog failed integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
/** Reads only the pinned customer access catalog; its migration SQL is not part of the installed tools. */
function csoa_access_catalog(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_subject_access_migration_catalog.json');
    if(!is_string($json)||!hash_equals(CSA_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Customer access schema catalog failed integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
/** Exact legacy S2, or exactly S2 plus the reviewed customer access column and guard on the order table. */
function csoa_order_ledger_ok(PDO $p,string $schema): bool
{
    $legacy=cso_migration_snapshot($p,$schema);
    if($legacy['schema_ok'])return true;
    if(!$legacy['prerequisites_ok'])return false;
    $expected=cso_expected_catalog($schema);$access=csoa_access_catalog($schema);
    $expected['tables']['customer_security_orders']=$access['tables']['customer_security_orders'];
    $expected['triggers']['cso_customer_access_immutable']=$access['triggers']['cso_customer_access_immutable'];ksort($expected['triggers']);
    foreach(MP_CSO_TABLES as $table)if(cso_table_signature($p,$schema,$table)!==$expected['tables'][$table])return false;
    return cso_trigger_signature($p,$schema)===$expected['triggers'];
}
function csoa_migration_snapshot(PDO $p,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients'] as $t)array_push($prerequisites,...wd_prerequisite_table_mismatches($p,$schema,$t));
    // The association names its original order row: the exact receipted order ledger must already be S2 or its reviewed access successor.
    if(!wd_table_exists($p,$schema,'customer_security_orders') || !csoa_order_ledger_ok($p,$schema))$prerequisites[]='order ledger prerequisite is not the exact schema';
    $catalog=csoa_expected_catalog($schema);$exists=0;$rows=0;$mismatches=[];
    foreach(MP_CSOA_TABLES as $table) {
        $actual=cso_table_signature($p,$schema,$table);
        if($actual['exists']){$exists++;$rows+=wd_table_count($p,$table,true);if($actual!==$catalog['tables'][$table])$mismatches[]=$table.' signature mismatch';}
    }
    $triggers=csoa_trigger_signature($p,$schema);
    $pristine=$exists===0 && $triggers===[];
    $complete=$exists===count(MP_CSOA_TABLES) && $triggers===$catalog['triggers'] && $mismatches===[];
    if(!$pristine && !$complete)$mismatches[]='partial objects or trigger drift';
    $state=$prerequisites===[]?($pristine?'S0':($complete?'S2':'DRIFT')):'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function csoa_apply_statements(PDO $p,string $schema,array $statements): array
{
    if(!csoa_payload_shape_ok($statements)||$p->inTransaction())throw new InvalidArgumentException('invalid migration context');
    $pre=csoa_migration_snapshot($p,$schema);
    if($pre['recovery_state']==='S2')throw new UnexpectedValueException('existing final schema');
    if($pre['recovery_state']!=='S0')throw new UnexpectedValueException('existing object drift');
    foreach($statements as $statement)$p->exec($statement);
    $post=csoa_migration_snapshot($p,$schema);
    if(!$post['schema_ok'] || $post['row_count']!==0)throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}
function csoa_migration_lock(PDO $p): bool { $q=$p->prepare('SELECT GET_LOCK(?,0)');return $q->execute([MP_CSOA_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1; }
function csoa_migration_unlock(PDO $p): void { try{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([MP_CSOA_MIGRATION_LOCK]);}catch(Throwable){} }
function csoa_manifest_errors(array $m): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CSOA_MIGRATION_ID,
        'targetSha'=>$m['targetSha']??null,'repoPath'=>MP_CSOA_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CSOA_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_CSOA_MIGRATION_FULL_SHA256,'execSha256'=>MP_CSOA_MIGRATION_EXEC_SHA256,'mode'=>MP_CSOA_MIGRATION_MODE,'sizeBytes'=>MP_CSOA_MIGRATION_SIZE_BYTES];
    return $m===$expected && is_string($m['targetSha']??null) && preg_match('/^[a-f0-9]{40}$/D',$m['targetSha'])===1?[]:['manifest values mismatch'];
}
