<?php
/** Pure adversarial checks for the SNMP interface-history protected schema verifier. */
declare(strict_types=1);
define('MP_SNMP_IFH_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__.'/../apply_snmp_interface_history_migration.php';

$passes=0;$fails=0;
function snmp_ifh_verifier_t(string$name,bool$ok):void
{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}

$migration=file_get_contents(__DIR__.'/../../../portal/db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql');
snmp_ifh_verifier_t('migration bytes exist',is_string($migration));if(!is_string($migration))$migration='';
$normalized=str_replace(["\r\n","\r"],"\n",$migration);
$statements=mp_snmp_ifh_mig_split(mp_snmp_ifh_mig_exec_section($normalized));
snmp_ifh_verifier_t('full and executable migration pins match independently',
    strlen($normalized)===7695&&hash('sha256',$normalized)===MP_SNMP_IFH_MIG_FULL_SHA256
    &&mp_snmp_ifh_mig_exec_sha($normalized)===MP_SNMP_IFH_MIG_EXEC_SHA256);
snmp_ifh_verifier_t('payload is exactly two session statements plus two CREATEs',
    mp_snmp_ifh_mig_payload_shape($statements)&&count($statements)===4
    &&count(array_filter($statements,static fn(string$s):bool=>str_starts_with($s,'CREATE TABLE IF NOT EXISTS ')))===2);
snmp_ifh_verifier_t('executable payload contains no row or destructive statement',
    preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im',
        mp_snmp_ifh_mig_exec_section($normalized))!==1);

$columns=mp_snmp_ifh_mig_expected_columns();
snmp_ifh_verifier_t('sample evidence columns are pinned in exact order',
    array_keys($columns['network_interface_metric_samples'])===[
        'id','tenant_id','device_id','if_index','interface_run_id','observed_at','sys_uptime_ticks',
        'counter_discontinuity_ticks','in_octets','out_octets','in_discards','in_errors','out_discards',
        'out_errors','traffic_state','in_bps','out_bps','reliability_state','in_discards_per_sec',
        'in_errors_per_sec','out_discards_per_sec','out_errors_per_sec','recorded_at']);
snmp_ifh_verifier_t('rollup identity and six-metric enum remain exact',
    array_slice(array_keys($columns['network_interface_metric_rollups']),0,6)===
        ['tenant_id','device_id','if_index','bucket_kind','bucket_start','metric_key']
    &&str_contains($columns['network_interface_metric_rollups']['metric_key']['type'],'out_errors_per_sec'));

$checks=mp_snmp_ifh_mig_expected_checks();$canonical=true;
foreach($checks as$tableChecks)foreach($tableChecks as$expression)
    $canonical=$canonical&&!str_starts_with(mp_snmp_ifh_mig_norm_expression($expression),'!invalid-');
snmp_ifh_verifier_t('every expected CHECK has a semantic canonical form',$canonical);
$traffic=$checks['network_interface_metric_samples']['ck_netifmetricsample_traffic'];
$weakenedTraffic=str_replace(" AND counter_discontinuity_ticks IS NOT NULL",'', $traffic);
snmp_ifh_verifier_t('counter-evidence omission from traffic lifecycle is rejected',
    mp_snmp_ifh_mig_norm_expression($traffic)!==mp_snmp_ifh_mig_norm_expression($weakenedTraffic));
$reliability=$checks['network_interface_metric_samples']['ck_netifmetricsample_reliability'];
$weakenedReliability="(reliability_state = 'current' AND counter_discontinuity_ticks IS NOT NULL"
    ." AND in_discards IS NOT NULL AND in_errors IS NOT NULL AND out_discards IS NOT NULL"
    ." AND out_errors IS NOT NULL AND in_discards_per_sec IS NOT NULL AND in_errors_per_sec IS NOT NULL"
    ." AND out_discards_per_sec IS NOT NULL) OR out_errors_per_sec IS NOT NULL";
snmp_ifh_verifier_t('same-token reliability regrouping is rejected',
    mp_snmp_ifh_mig_norm_expression($reliability)!==mp_snmp_ifh_mig_norm_expression($weakenedReliability));
$times=$checks['network_interface_metric_rollups']['ck_netifmetricrollup_times'];
snmp_ifh_verifier_t('bucket timestamp ordering and literal case remain exact',
    mp_snmp_ifh_mig_norm_expression($times)!==mp_snmp_ifh_mig_norm_expression(
        str_replace(' AND first_observed_at >= bucket_start','',$times))
    &&mp_snmp_ifh_mig_norm_type("enum('hour','day')")!==mp_snmp_ifh_mig_norm_type("enum('HOUR','day')"));

$ordinary=$columns['network_interface_metric_samples']['in_errors'];
$actual=['column_type'=>'bigint unsigned','nullable'=>true,'default'=>null,'extra'=>'INVISIBLE',
    'collation'=>'','generation'=>''];
snmp_ifh_verifier_t('ordinary columns reject invisible and generated drift',
    !mp_snmp_ifh_mig_column_matches($actual,$ordinary)
    &&!mp_snmp_ifh_mig_column_matches(array_replace($actual,['extra'=>'','generation'=>'1']),$ordinary)
    &&mp_snmp_ifh_mig_column_matches(array_replace($actual,['extra'=>'']),$ordinary));
$indexes=mp_snmp_ifh_mig_expected_indexes();
$series=$indexes['network_interface_metric_samples']['idx_netifmetricsample_series'];
$prefix=$series;$prefix['columns'][3]['sub_part']=4;$descending=$series;$descending['columns'][3]['order']='D';
snmp_ifh_verifier_t('index contract distinguishes prefix, order, visibility, type and comments',
    $prefix!==$series&&$descending!==$series&&$series['visible']===true&&$series['type']==='BTREE'
    &&$series['comment']===''&&$series['index_comment']==='');
$fks=mp_snmp_ifh_mig_expected_fks('Milepost_Test');
$runFk=$fks['network_interface_metric_samples']['fk_netifmetricsample_run'];
snmp_ifh_verifier_t('run FK pins schema, parent key, update, delete and match',
    $runFk['constraint_schema']==='milepost_test'&&$runFk['schema']==='milepost_test'
    &&$runFk['unique']==='uq_netifrun_owner_id'&&$runFk['update']==='NO ACTION'
    &&$runFk['delete']==='CASCADE'&&$runFk['match']==='NONE');

echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
