<?php
/** Exact additive benefit-protection records: owner requests, physical bindings, aliases, observations, intents and history. */
declare(strict_types=1);
require_once __DIR__.'/customer_security_orders_migration_contract.php';
const MP_CBPM_MIGRATION_ID='customer_benefit_protection';
const MP_CBPM_MIGRATION_REPO_PATH='portal/db/migrations/2026-10-15_customer_benefit_protection.sql';
const MP_CBPM_MIGRATION_START_MARKER='SET NAMES utf8mb4;';
// The payload begins at its start marker, so the executable section is the whole file.
const MP_CBPM_MIGRATION_FULL_SHA256='f9c55cacbfaa7ace82e0b6fed36e2f52945db3faa4526c7da9423704a25ca830';
const MP_CBPM_MIGRATION_EXEC_SHA256='f9c55cacbfaa7ace82e0b6fed36e2f52945db3faa4526c7da9423704a25ca830';
const MP_CBPM_MIGRATION_MODE='100644';
const MP_CBPM_MIGRATION_SIZE_BYTES=17909;
const MP_CBPM_MIGRATION_MAX_BYTES=65536;
const MP_CBPM_CATALOG_SHA256='5a69f9ac586a62bc79f69092000e7a2808e971df55a18b74f9ad788472c06614';
const MP_CBPM_MIGRATION_LOCK='milepost:migration:customer_benefit_protection';
const MP_CBPM_APPLY_CONFIRMATION='APPLY MILEPOST CUSTOMER BENEFIT PROTECTION MIGRATION';
const MP_CBPM_TOOL_SYNC_CONFIRMATION_PREFIX='SYNCED MILEPOST CUSTOMER BENEFIT PROTECTION TOOLS FOR ';
const MP_CBPM_TABLES=['customer_benefit_owner_requests','customer_physical_bindings','customer_physical_binding_aliases',
    'customer_physical_observations','customer_benefit_protection_intents','customer_benefit_protection_events'];
const MP_CBPM_TRIGGERS=['cpb_immutable','cpb_retained','cpba_supersede_only','cpba_retained','cpo_append_only','cpo_retained',
    'cbpi_facts_immutable','cbpi_retained','cbpi_insert_event','cbpi_update_event','cbpe_append_only','cbpe_retained',
    'cbor_supersede_only','cbor_retained'];

function cbpm_payload_shape_ok(array $s): bool
{
    if(count($s)!==2+count(MP_CBPM_TABLES)+count(MP_CBPM_TRIGGERS) || $s[0]!=='SET NAMES utf8mb4' || $s[1]!=="SET time_zone = '+00:00'")return false;
    foreach(MP_CBPM_TABLES as $i=>$table)if(!str_starts_with(wd_strip_comments($s[$i+2]),'CREATE TABLE IF NOT EXISTS '.$table.' ('))return false;
    foreach(MP_CBPM_TRIGGERS as $i=>$trigger)if(!str_starts_with($s[$i+2+count(MP_CBPM_TABLES)],'CREATE TRIGGER '.$trigger.' '))return false;
    return true;
}
function cbpm_payload_errors(string $sql,bool $requireExactBytes=false): array
{
    $source=$requireExactBytes?$sql:cso_normalize_sql($sql);$errors=[];
    if(strlen($source)!==MP_CBPM_MIGRATION_SIZE_BYTES || strlen($source)>MP_CBPM_MIGRATION_MAX_BYTES)$errors[]='payload size mismatch';
    if(!hash_equals(MP_CBPM_MIGRATION_FULL_SHA256,hash('sha256',$source)))$errors[]='full payload hash mismatch';
    if(!hash_equals(MP_CBPM_MIGRATION_EXEC_SHA256,hash('sha256',cso_exec_section($source))))$errors[]='executable payload hash mismatch';
    if(!cbpm_payload_shape_ok(cso_split_statements(cso_exec_section($source))))$errors[]='only pinned tables and guards are allowed';
    return $errors;
}
/** Every trigger on the six tables, in binary name order, so a same-table extra guard is drift too. */
function cbpm_trigger_signature(PDO $p,string $schema): array
{
    $q=$p->prepare('SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE IN (?,?,?,?,?,?) ORDER BY TRIGGER_NAME');
    $q->execute([$schema,...MP_CBPM_TABLES]);$s=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$name=$r['TRIGGER_NAME'];unset($r['TRIGGER_NAME']);$r['ACTION_STATEMENT']=trim(str_replace("\r\n","\n",$r['ACTION_STATEMENT']));$s[$name]=$r;}
    ksort($s,SORT_STRING);
    return $s;
}
function cbpm_expected_catalog(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_benefit_protection_migration_catalog.json');
    if(!is_string($json)||!hash_equals(MP_CBPM_CATALOG_SHA256,hash('sha256',$json)))throw new RuntimeException('Benefit protection schema catalog failed integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
function cbpm_migration_snapshot(PDO $p,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients'] as $t)array_push($prerequisites,...wd_prerequisite_table_mismatches($p,$schema,$t));
    if(!wd_table_exists($p,$schema,'bitdefender_deployments'))$prerequisites[]='deployment ledger missing';
    else {
        $q=$p->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='bitdefender_deployments' AND COLUMN_NAME='id'");
        $q->execute([$schema]);
        if(strtolower((string)$q->fetchColumn())!=='bigint unsigned')$prerequisites[]='deployment ledger prerequisite mismatch';
    }
    $catalog=cbpm_expected_catalog($schema);$exists=0;$rows=0;$mismatches=[];
    foreach(MP_CBPM_TABLES as $table) {
        $actual=cso_table_signature($p,$schema,$table);
        if($actual['exists']){$exists++;$rows+=wd_table_count($p,$table,true);if($actual!==$catalog['tables'][$table])$mismatches[]=$table.' signature mismatch';}
    }
    $triggers=cbpm_trigger_signature($p,$schema);
    $pristine=$exists===0 && $triggers===[];
    $complete=$exists===count(MP_CBPM_TABLES) && $triggers===$catalog['triggers'] && $mismatches===[];
    if(!$pristine && !$complete)$mismatches[]='partial objects or trigger drift';
    $state=$prerequisites===[]?($pristine?'S0':($complete?'S2':'DRIFT')):'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function cbpm_apply_statements(PDO $p,string $schema,array $statements): array
{
    if(!cbpm_payload_shape_ok($statements)||$p->inTransaction())throw new InvalidArgumentException('invalid migration context');
    $pre=cbpm_migration_snapshot($p,$schema);
    if($pre['recovery_state']==='S2')throw new UnexpectedValueException('existing final schema');
    if($pre['recovery_state']!=='S0')throw new UnexpectedValueException('existing object drift');
    foreach($statements as $statement)$p->exec($statement);
    $post=cbpm_migration_snapshot($p,$schema);
    if(!$post['schema_ok'] || $post['row_count']!==0)throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}
function cbpm_migration_lock(PDO $p): bool { $q=$p->prepare('SELECT GET_LOCK(?,0)');return $q->execute([MP_CBPM_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1; }
function cbpm_migration_unlock(PDO $p): void { try{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([MP_CBPM_MIGRATION_LOCK]);}catch(Throwable){} }
function cbpm_manifest_errors(array $m): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CBPM_MIGRATION_ID,
        'targetSha'=>$m['targetSha']??null,'repoPath'=>MP_CBPM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CBPM_MIGRATION_REPO_PATH),
        'fullSha256'=>MP_CBPM_MIGRATION_FULL_SHA256,'execSha256'=>MP_CBPM_MIGRATION_EXEC_SHA256,'mode'=>MP_CBPM_MIGRATION_MODE,'sizeBytes'=>MP_CBPM_MIGRATION_SIZE_BYTES];
    return $m===$expected && is_string($m['targetSha']??null) && preg_match('/^[a-f0-9]{40}$/D',$m['targetSha'])===1?[]:['manifest values mismatch'];
}
