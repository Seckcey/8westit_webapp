<?php
/** Exact additive conserved-unit replacement steps, head revisions and their append-only history. */
declare(strict_types=1);
require_once __DIR__.'/customer_benefit_protection_migration_contract.php';
const MP_CPRPM_MIGRATION_ID='customer_protection_replacement_prepares';
const MP_CPRPM_MIGRATION_REPO_PATH='portal/db/migrations/2026-10-21_customer_protection_replacement_prepares.sql';
const MP_CPRPM_MIGRATION_START_MARKER='SET NAMES utf8mb4;';
// The payload begins at its start marker, so the executable section is the whole file.
const MP_CPRPM_MIGRATION_FULL_SHA256='4186eba7d167a6b41bfe9c8fe9eecf961ea8dfacfe0873632cf3d234796d3c58';
const MP_CPRPM_MIGRATION_EXEC_SHA256='4186eba7d167a6b41bfe9c8fe9eecf961ea8dfacfe0873632cf3d234796d3c58';
const MP_CPRPM_MIGRATION_MODE='100644';
const MP_CPRPM_MIGRATION_SIZE_BYTES=11089;
const MP_CPRPM_MIGRATION_MAX_BYTES=65536;
// PREDICTED and FLAGGED: hand-written from the payload and the measured conventions of the earlier
// catalogs, never measured here. The owner measures it on MySQL 8.0.46 S2
// (MILEPOST_TEST_EXPORT_REPLACEMENT_PREPARES_CATALOG=YES) and replaces bytes and pin if they differ.
const MP_CPRPM_CATALOG_SHA256='3b1aa902616b91e91fdb64e38d7ad8fdfb3c41bc2a1118d3afe77983d7ca1ff4';
const MP_CPRPM_MIGRATION_LOCK='milepost:migration:customer_protection_replacement_prepares';
const MP_CPRPM_APPLY_CONFIRMATION='APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES MIGRATION';
const MP_CPRPM_TOOL_SYNC_CONFIRMATION_PREFIX='SYNCED MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES TOOLS FOR ';
const MP_CPRPM_TABLES=['customer_protection_replacement_steps','customer_protection_replacement_heads','customer_protection_replacement_step_events'];
const MP_CPRPM_TRIGGERS=['cprs_immutable','cprs_retained','cprh_immutable','cprh_retained','cprse_append_only','cprse_retained'];

function cprpm_payload_shape_ok(array $s): bool
{
    if(count($s)!==2+count(MP_CPRPM_TABLES)+count(MP_CPRPM_TRIGGERS) || $s[0]!=='SET NAMES utf8mb4' || $s[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_CPRPM_TABLES as $i=>$table)if(!str_starts_with(wd_strip_comments($s[$i+2]),'CREATE TABLE IF NOT EXISTS '.$table.' ('))return false;
    foreach(MP_CPRPM_TRIGGERS as $i=>$trigger)if(!str_starts_with($s[$i+2+count(MP_CPRPM_TABLES)],'CREATE TRIGGER '.$trigger.' '))return false;
    return true;
}
function cprpm_payload_errors(string $sql,bool $requireExactBytes=false): array
{
    $source=$requireExactBytes?$sql:cso_normalize_sql($sql);$errors=[];
    if(strlen($source)!==MP_CPRPM_MIGRATION_SIZE_BYTES || strlen($source)>MP_CPRPM_MIGRATION_MAX_BYTES)$errors[]='payload size mismatch';
    if(!hash_equals(MP_CPRPM_MIGRATION_FULL_SHA256,hash('sha256',$source)))$errors[]='full payload hash mismatch';
    if(!hash_equals(MP_CPRPM_MIGRATION_EXEC_SHA256,hash('sha256',cso_exec_section($source))))$errors[]='executable payload hash mismatch';
    if(!cprpm_payload_shape_ok(cso_split_statements(cso_exec_section($source))))$errors[]='only pinned tables and guards are allowed';
    return $errors;
}
/** Every trigger on the three tables, in binary name order, so a same-table extra guard is drift too. */
function cprpm_trigger_signature(PDO $p,string $schema): array
{
    $q=$p->prepare('SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE IN (?,?,?) ORDER BY TRIGGER_NAME');
    $q->execute([$schema,...MP_CPRPM_TABLES]);$s=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$name=$r['TRIGGER_NAME'];unset($r['TRIGGER_NAME']);$r['ACTION_STATEMENT']=trim(str_replace("\r\n","\n",$r['ACTION_STATEMENT']));$s[$name]=$r;}
    ksort($s,SORT_STRING);
    return $s;
}
function cprpm_expected_catalog(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_protection_replacement_prepares_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_CPRPM_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Protection replacement prepare schema catalog failed integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
function cprpm_migration_snapshot(PDO $p,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients'] as $t)array_push($prerequisites,...wd_prerequisite_table_mismatches($p,$schema,$t));
    // Steps and heads name benefit intents and the NEW job: the exact benefit ledger must already be S2.
    if(!wd_table_exists($p,$schema,'customer_benefit_protection_intents') || !cbpm_migration_snapshot($p,$schema)['schema_ok']){
        $prerequisites[]='benefit protection prerequisite is not the exact schema';
    }
    if(!wd_table_exists($p,$schema,'bitdefender_deployments'))$prerequisites[]='deployment ledger prerequisite is missing';
    $catalog=cprpm_expected_catalog($schema);$exists=0;$rows=0;$mismatches=[];
    foreach(MP_CPRPM_TABLES as $table) {
        $actual=cso_table_signature($p,$schema,$table);
        if($actual['exists']){$exists++;$rows+=wd_table_count($p,$table,true);if($actual!==$catalog['tables'][$table])$mismatches[]=$table.' signature mismatch';}
    }
    $triggers=cprpm_trigger_signature($p,$schema);
    $pristine=$exists===0 && $triggers===[];
    $complete=$exists===count(MP_CPRPM_TABLES) && $triggers===$catalog['triggers'] && $mismatches===[];
    if(!$pristine && !$complete)$mismatches[]='partial objects or trigger drift';
    $state=$prerequisites===[]?($pristine?'S0':($complete?'S2':'DRIFT')):'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function cprpm_apply_statements(PDO $p,string $schema,array $statements): array
{
    if(!cprpm_payload_shape_ok($statements)||$p->inTransaction())throw new InvalidArgumentException('invalid migration context');
    $pre=cprpm_migration_snapshot($p,$schema);
    if($pre['recovery_state']==='S2')throw new UnexpectedValueException('existing final schema');
    if($pre['recovery_state']!=='S0')throw new UnexpectedValueException('existing object drift');
    foreach($statements as $statement)$p->exec($statement);
    $post=cprpm_migration_snapshot($p,$schema);
    if(!$post['schema_ok'] || $post['row_count']!==0)throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}
function cprpm_migration_lock(PDO $p): bool { $q=$p->prepare('SELECT GET_LOCK(?,0)');return $q->execute([MP_CPRPM_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1; }
function cprpm_migration_unlock(PDO $p): void { try{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([MP_CPRPM_MIGRATION_LOCK]);}catch(Throwable){} }
function cprpm_manifest_errors(array $m): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CPRPM_MIGRATION_ID,
        'targetSha'=>$m['targetSha']??null,'repoPath'=>MP_CPRPM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CPRPM_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_CPRPM_MIGRATION_FULL_SHA256,'execSha256'=>MP_CPRPM_MIGRATION_EXEC_SHA256,'mode'=>MP_CPRPM_MIGRATION_MODE,'sizeBytes'=>MP_CPRPM_MIGRATION_SIZE_BYTES];
    return $m===$expected && is_string($m['targetSha']??null) && preg_match('/^[a-f0-9]{40}$/D',$m['targetSha'])===1?[]:['manifest values mismatch'];
}
