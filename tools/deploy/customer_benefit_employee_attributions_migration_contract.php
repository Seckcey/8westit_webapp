<?php
/** Exact additive SBE employee attributions: one append-only table beside the existing owner requests. */
declare(strict_types=1);
require_once __DIR__.'/customer_benefit_protection_migration_contract.php';
const MP_CBEAM_MIGRATION_ID='customer_benefit_employee_attributions';
const MP_CBEAM_MIGRATION_REPO_PATH='portal/db/migrations/2026-10-20_customer_benefit_employee_attributions.sql';
const MP_CBEAM_MIGRATION_START_MARKER='SET NAMES utf8mb4;';
// The payload begins at its start marker, so the executable section is the whole file.
const MP_CBEAM_MIGRATION_FULL_SHA256='010786bc93048bbc29719f919efc05e687da1ce1b9590a3fb69e88f2c0850a4b';
const MP_CBEAM_MIGRATION_EXEC_SHA256='010786bc93048bbc29719f919efc05e687da1ce1b9590a3fb69e88f2c0850a4b';
const MP_CBEAM_MIGRATION_MODE='100644';
const MP_CBEAM_MIGRATION_SIZE_BYTES=5501;
const MP_CBEAM_MIGRATION_MAX_BYTES=65536;
// PREDICTED by hand from the payload and the measured conventions of the earlier catalogs; the owner
// measures it on MySQL 8.0.46 S2 and replaces bytes and pin if they differ (A110/A113).
const MP_CBEAM_CATALOG_SHA256='fdfab5844afe8ca8d7eb6ab563f5611cb6bf6f8ec601481cbe839825a17b3a55';
const MP_CBEAM_MIGRATION_LOCK='milepost:migration:customer_benefit_employee_attributions';
const MP_CBEAM_APPLY_CONFIRMATION='APPLY MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS MIGRATION';
const MP_CBEAM_TOOL_SYNC_CONFIRMATION_PREFIX='SYNCED MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS TOOLS FOR ';
const MP_CBEAM_TABLES=['customer_benefit_employee_attributions'];
const MP_CBEAM_TRIGGERS=['cbea_owner_request_equal','cbea_immutable','cbea_retained'];

function cbeam_payload_shape_ok(array $s): bool
{
    if(count($s)!==2+count(MP_CBEAM_TABLES)+count(MP_CBEAM_TRIGGERS) || $s[0]!=='SET NAMES utf8mb4' || $s[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_CBEAM_TABLES as $i=>$table)if(!str_starts_with(wd_strip_comments($s[$i+2]),'CREATE TABLE IF NOT EXISTS '.$table.' ('))return false;
    foreach(MP_CBEAM_TRIGGERS as $i=>$trigger)if(!str_starts_with($s[$i+2+count(MP_CBEAM_TABLES)],'CREATE TRIGGER '.$trigger.' '))return false;
    return true;
}
function cbeam_payload_errors(string $sql,bool $requireExactBytes=false): array
{
    $source=$requireExactBytes?$sql:cso_normalize_sql($sql);$errors=[];
    if(strlen($source)!==MP_CBEAM_MIGRATION_SIZE_BYTES || strlen($source)>MP_CBEAM_MIGRATION_MAX_BYTES)$errors[]='payload size mismatch';
    if(!hash_equals(MP_CBEAM_MIGRATION_FULL_SHA256,hash('sha256',$source)))$errors[]='full payload hash mismatch';
    if(!hash_equals(MP_CBEAM_MIGRATION_EXEC_SHA256,hash('sha256',cso_exec_section($source))))$errors[]='executable payload hash mismatch';
    if(!cbeam_payload_shape_ok(cso_split_statements(cso_exec_section($source))))$errors[]='only the pinned table and guards are allowed';
    return $errors;
}
/** Every trigger on the table, in binary name order, so a same-table extra guard is drift too. */
function cbeam_trigger_signature(PDO $p,string $schema): array
{
    $q=$p->prepare('SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $q->execute([$schema,...MP_CBEAM_TABLES]);$s=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$name=$r['TRIGGER_NAME'];unset($r['TRIGGER_NAME']);$r['ACTION_STATEMENT']=trim(str_replace("\r\n","\n",$r['ACTION_STATEMENT']));$s[$name]=$r;}
    ksort($s,SORT_STRING);
    return $s;
}
function cbeam_expected_catalog(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_benefit_employee_attributions_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_CBEAM_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Employee attribution schema catalog failed integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
function cbeam_migration_snapshot(PDO $p,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients'] as $t)array_push($prerequisites,...wd_prerequisite_table_mismatches($p,$schema,$t));
    // The attribution names an owner request: the exact benefit ledger must already be S2.
    if(!wd_table_exists($p,$schema,'customer_benefit_owner_requests') || !cbpm_migration_snapshot($p,$schema)['schema_ok']){
        $prerequisites[]='benefit protection prerequisite is not the exact schema';
    }
    $catalog=cbeam_expected_catalog($schema);$exists=0;$rows=0;$mismatches=[];
    foreach(MP_CBEAM_TABLES as $table) {
        $actual=cso_table_signature($p,$schema,$table);
        if($actual['exists']){$exists++;$rows+=wd_table_count($p,$table,true);if($actual!==$catalog['tables'][$table])$mismatches[]=$table.' signature mismatch';}
    }
    $triggers=cbeam_trigger_signature($p,$schema);
    $pristine=$exists===0 && $triggers===[];
    $complete=$exists===count(MP_CBEAM_TABLES) && $triggers===$catalog['triggers'] && $mismatches===[];
    if(!$pristine && !$complete)$mismatches[]='partial objects or trigger drift';
    $state=$prerequisites===[]?($pristine?'S0':($complete?'S2':'DRIFT')):'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function cbeam_apply_statements(PDO $p,string $schema,array $statements): array
{
    if(!cbeam_payload_shape_ok($statements)||$p->inTransaction())throw new InvalidArgumentException('invalid migration context');
    $pre=cbeam_migration_snapshot($p,$schema);
    if($pre['recovery_state']==='S2')throw new UnexpectedValueException('existing final schema');
    if($pre['recovery_state']!=='S0')throw new UnexpectedValueException('existing object drift');
    foreach($statements as $statement)$p->exec($statement);
    $post=cbeam_migration_snapshot($p,$schema);
    if(!$post['schema_ok'] || $post['row_count']!==0)throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}
function cbeam_migration_lock(PDO $p): bool { $q=$p->prepare('SELECT GET_LOCK(?,0)');return $q->execute([MP_CBEAM_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1; }
function cbeam_migration_unlock(PDO $p): void { try{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([MP_CBEAM_MIGRATION_LOCK]);}catch(Throwable){} }
function cbeam_manifest_errors(array $m): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CBEAM_MIGRATION_ID,
        'targetSha'=>$m['targetSha']??null,'repoPath'=>MP_CBEAM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CBEAM_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_CBEAM_MIGRATION_FULL_SHA256,'execSha256'=>MP_CBEAM_MIGRATION_EXEC_SHA256,'mode'=>MP_CBEAM_MIGRATION_MODE,'sizeBytes'=>MP_CBEAM_MIGRATION_SIZE_BYTES];
    return $m===$expected && is_string($m['targetSha']??null) && preg_match('/^[a-f0-9]{40}$/D',$m['targetSha'])===1?[]:['manifest values mismatch'];
}
