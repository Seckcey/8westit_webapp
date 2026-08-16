<?php
/** Pure adversarial checks for the SNMP LLDP protected schema verifier. */
declare(strict_types=1);

define('MP_SNMP_LLDP_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__ . '/../apply_snmp_lldp_topology_migration.php';

$passes=0;$fails=0;
function snmp_lldp_verifier_t(string$name,bool$ok):void
{
    global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}
}

$migration=file_get_contents(__DIR__.'/../../../portal/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql');
snmp_lldp_verifier_t('migration bytes exist',is_string($migration));if(!is_string($migration))$migration='';
$normalized=str_replace(["\r\n","\r"],"\n",$migration);
$statements=mp_snmp_lldp_mig_split(mp_snmp_lldp_mig_exec_section($normalized));
snmp_lldp_verifier_t('full and executable migration pins match independently',
    strlen($normalized)===9358&&hash('sha256',$normalized)===MP_SNMP_LLDP_MIG_FULL_SHA256
    &&mp_snmp_lldp_mig_exec_sha($normalized)===MP_SNMP_LLDP_MIG_EXEC_SHA256);
snmp_lldp_verifier_t('payload is exactly two session statements plus two CREATEs',
    mp_snmp_lldp_mig_payload_shape($statements)&&count($statements)===4
    &&count(array_filter($statements,static fn(string$s):bool=>str_starts_with($s,'CREATE TABLE IF NOT EXISTS ')))===2);
snmp_lldp_verifier_t('executable payload contains no data or destructive statement',
    preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im',
        mp_snmp_lldp_mig_exec_section($normalized))!==1);

$canonical=true;
foreach(mp_snmp_lldp_mig_expected_checks()as$checks)foreach($checks as$expression)
    $canonical=$canonical&&!str_starts_with(mp_snmp_lldp_mig_norm_expression($expression),'!invalid-');
snmp_lldp_verifier_t('every expected CHECK has a semantic canonical form',$canonical);
$checks=mp_snmp_lldp_mig_expected_checks();
$times=$checks['network_lldp_runs']['ck_netlldprun_times'];
$weakenedTimes='started_at >= scheduled_at AND observed_at IS NULL OR observed_at >= started_at'
    .' AND (finished_at IS NULL OR finished_at >= started_at)'
    .' AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)';
snmp_lldp_verifier_t('same-token timestamp regrouping is rejected',
    mp_snmp_lldp_mig_norm_expression($times)!==mp_snmp_lldp_mig_norm_expression($weakenedTimes));
$presence=$checks['network_lldp_neighbors']['ck_netlldpneighbor_presence'];
$weakenedPresence=str_replace(' AND missing_since >= last_seen_at','',$presence);
snmp_lldp_verifier_t('omitting missing-neighbor timestamp ordering is rejected',
    $presence!==$weakenedPresence
    &&mp_snmp_lldp_mig_norm_expression($presence)!==mp_snmp_lldp_mig_norm_expression($weakenedPresence));
$ids=$checks['network_lldp_neighbors']['ck_netlldpneighbor_ids'];
$weakenedIds=str_replace('local_port_num BETWEEN 1 AND 4096 AND ','',$ids);
snmp_lldp_verifier_t('omitting the bounded local-port number is rejected',
    $ids!==$weakenedIds
    &&mp_snmp_lldp_mig_norm_expression($ids)!==mp_snmp_lldp_mig_norm_expression($weakenedIds));
$status=$checks['network_lldp_runs']['ck_netlldprun_status'];
snmp_lldp_verifier_t('quoted lifecycle literal case remains exact',
    mp_snmp_lldp_mig_norm_expression($status)!==mp_snmp_lldp_mig_norm_expression(str_replace("'running'","'RUNNING'",$status)));
$regexp="neighbor_key REGEXP '^[0-9a-f]{64}$'";
$regexpLike="regexp_like(`neighbor_key`,_utf8mb4\\'^[0-9a-f]{64}$\\')";
snmp_lldp_verifier_t('MySQL REGEXP_LIKE rendering preserves the exact pattern',
    mp_snmp_lldp_mig_norm_expression($regexp)===mp_snmp_lldp_mig_norm_expression($regexpLike)
    &&mp_snmp_lldp_mig_norm_expression($regexp)!==mp_snmp_lldp_mig_norm_expression(str_replace('[0-9a-f]','[0-9A-F]',$regexpLike)));
snmp_lldp_verifier_t('ENUM member and default case remain exact',
    mp_snmp_lldp_mig_norm_type("enum('running','completed','failed','cancelled')")
        !==mp_snmp_lldp_mig_norm_type("enum('RUNNING','completed','failed','cancelled')")
    &&mp_snmp_lldp_mig_norm_default('running')!==mp_snmp_lldp_mig_norm_default('RUNNING'));

$columns=mp_snmp_lldp_mig_expected_columns();$runNames=array_keys($columns['network_lldp_runs']);
snmp_lldp_verifier_t('run evidence columns are pinned in exact order',
    array_slice($runNames,9,5)===['sys_uptime_ticks','remote_table_change_ticks','local_chassis_subtype',
        'local_chassis_id_hex','report_hash']);
$neighborNames=array_keys($columns['network_lldp_neighbors']);
snmp_lldp_verifier_t('neighbor identity tuple and latest-run evidence are pinned in exact order',
    array_slice($neighborNames,2,9)===['neighbor_key','last_lldp_run_id','local_port_num',
        'local_port_id_subtype','local_port_id_hex','local_port_desc','remote_chassis_id_subtype',
        'remote_chassis_id_hex','remote_port_id_subtype']);
$hexSpec=$columns['network_lldp_neighbors']['remote_chassis_id_hex'];
$actual=['column_type'=>'varchar(510)','nullable'=>false,'default'=>null,'extra'=>'',
    'collation'=>'ascii_bin','generation'=>''];
$wrongCollation=$actual;$wrongCollation['collation']='utf8mb4_bin';
snmp_lldp_verifier_t('identifier column rejects omission and non-binary charset drift',
    mp_snmp_lldp_mig_column_matches($actual,$hexSpec)
    &&!mp_snmp_lldp_mig_column_matches(null,$hexSpec)
    &&!mp_snmp_lldp_mig_column_matches($wrongCollation,$hexSpec));
$ordinarySpec=$columns['network_lldp_neighbors']['local_port_num'];
$ordinary=['column_type'=>'smallint unsigned','nullable'=>false,'default'=>null,'extra'=>'INVISIBLE',
    'collation'=>'','generation'=>''];
snmp_lldp_verifier_t('ordinary column rejects unexpected INVISIBLE metadata',
    !mp_snmp_lldp_mig_column_matches($ordinary,$ordinarySpec));
$ordinary['extra']='';$ordinary['generation']='1';
snmp_lldp_verifier_t('ordinary column rejects unexpected generation expression',
    !mp_snmp_lldp_mig_column_matches($ordinary,$ordinarySpec));

$index=mp_snmp_lldp_mig_expected_indexes()['network_lldp_neighbors']['idx_netlldpneighbor_remote_chassis'];
$prefix=$index;$prefix['columns'][2]['sub_part']=4;
$descending=$index;$descending['columns'][1]['order']='D';
$invisible=$index;$invisible['visible']=false;
snmp_lldp_verifier_t('full index contract distinguishes prefix, DESC, and invisible drift',
    $prefix!==$index&&$descending!==$index&&$invisible!==$index
    &&$index['type']==='BTREE'&&$index['comment']===''&&$index['index_comment']==='');
$fks=mp_snmp_lldp_mig_expected_fks('Milepost_Test');
$runFk=$fks['network_lldp_neighbors']['fk_netlldpneighbor_run'];
snmp_lldp_verifier_t('foreign-key contract pins schema, parent key, update, delete, and match',
    $runFk['constraint_schema']==='milepost_test'&&$runFk['schema']==='milepost_test'
    &&$runFk['unique_schema']==='milepost_test'&&$runFk['unique']==='uq_netlldprun_owner_id'
    &&$runFk['update']==='NO ACTION'&&$runFk['delete']==='RESTRICT'&&$runFk['match']==='NONE');

echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
