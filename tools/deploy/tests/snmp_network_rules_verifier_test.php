<?php
/** Pure adversarial checks for the typed SNMP network-rule protected schema verifier. */
declare(strict_types=1);
define('MP_SNMP_NRULE_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__.'/../apply_snmp_network_rules_migration.php';

$passes=0;$fails=0;
function snmp_nrule_verifier_t(string$name,bool$ok):void
{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}

$migration=file_get_contents(__DIR__.'/../../../portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql');
snmp_nrule_verifier_t('migration bytes exist',is_string($migration));if(!is_string($migration))$migration='';
$normalized=str_replace(["\r\n","\r"],"\n",$migration);
$statements=mp_snmp_nrule_mig_split(mp_snmp_nrule_mig_exec_section($normalized));
snmp_nrule_verifier_t('full and executable migration pins match independently',
    strlen($normalized)===11586&&hash('sha256',$normalized)===MP_SNMP_NRULE_MIG_FULL_SHA256
    &&strlen(mp_snmp_nrule_mig_exec_section($normalized))===10370
    &&mp_snmp_nrule_mig_exec_sha($normalized)===MP_SNMP_NRULE_MIG_EXEC_SHA256);
snmp_nrule_verifier_t('payload is exactly two session statements plus four CREATEs',
    mp_snmp_nrule_mig_payload_shape($statements)&&count($statements)===6
    &&count(array_filter($statements,static fn(string$s):bool=>str_starts_with($s,'CREATE TABLE IF NOT EXISTS ')))===4);
snmp_nrule_verifier_t('executable payload contains no row or destructive statement',
    preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im',
        mp_snmp_nrule_mig_exec_section($normalized))!==1);

$columns=mp_snmp_nrule_mig_expected_columns();
snmp_nrule_verifier_t('all four table column orders are pinned',
    array_keys($columns)===mp_snmp_nrule_mig_tables()
    &&array_keys($columns['network_rule_policies'])===[
        'id','tenant_id','device_id','if_index','rule_kind','direction','severity','threshold_value',
        'clear_threshold_value','sustain_count','clear_count','is_enabled','notifications_enabled','created_at','updated_at']
    &&array_keys($columns['network_rule_states'])===[
        'tenant_id','policy_id','device_id','if_index','last_interface_run_id','condition_state',
        'breach_streak','clear_streak','observed_value','last_evaluated_at','updated_at']
    &&array_keys($columns['network_rule_alerts'])[23]==='active_policy_id'
    &&array_keys($columns['network_rule_deliveries'])[11]==='sent_at');
snmp_nrule_verifier_t('enum literal case and generated active-key semantics are exact',
    mp_snmp_ifh_mig_norm_type($columns['network_rule_policies']['rule_kind']['type'])
        !==mp_snmp_ifh_mig_norm_type("enum('LINK_DOWN','utilization','error_rate','discard_rate')")
    &&mp_snmp_ifh_mig_norm_expression($columns['network_rule_alerts']['active_policy_id']['generation'])
        !==mp_snmp_ifh_mig_norm_expression("CASE WHEN status = 'open' THEN policy_id ELSE NULL END"));

$checks=mp_snmp_nrule_mig_expected_checks();$canonical=true;
foreach($checks as$tableChecks)foreach($tableChecks as$expression)
    $canonical=$canonical&&!str_starts_with(mp_snmp_ifh_mig_norm_expression($expression),'!invalid-');
snmp_nrule_verifier_t('every expected CHECK has a semantic canonical form',$canonical);
$lifecycle=$checks['network_rule_alerts']['ck_netrulealert_lifecycle'];
$weakerLifecycle=str_replace(" AND acked_at IS NOT NULL",'',$lifecycle);
snmp_nrule_verifier_t('ack and resolution lifecycle weakening is rejected',
    !str_contains($lifecycle,'acked_by')
    &&mp_snmp_ifh_mig_norm_expression($lifecycle)!==mp_snmp_ifh_mig_norm_expression($weakerLifecycle));
$policy=$checks['network_rule_policies']['ck_netrulepolicy_shape'];
snmp_nrule_verifier_t('hysteresis and notification-gate weakening is rejected',
    mp_snmp_ifh_mig_norm_expression($policy)!==mp_snmp_ifh_mig_norm_expression(
        str_replace(' AND (is_enabled = 1 OR notifications_enabled = 0)','',$policy))
    &&mp_snmp_ifh_mig_norm_expression($policy)!==mp_snmp_ifh_mig_norm_expression(
        str_replace(' AND clear_threshold_value < threshold_value','',$policy)));
$times=$checks['network_rule_alerts']['ck_netrulealert_times'];
snmp_nrule_verifier_t('incident timestamp regrouping and omission are rejected',
    mp_snmp_ifh_mig_norm_expression($times)!==mp_snmp_ifh_mig_norm_expression(
        str_replace(' AND (resolved_at IS NULL OR resolved_at = last_observed_at)','',$times))
    &&mp_snmp_ifh_mig_norm_expression($times)!==mp_snmp_ifh_mig_norm_expression(
        str_replace('(acked_at IS NULL OR acked_at >= opened_at)','acked_at IS NULL OR acked_at >= opened_at',$times)));

$ordinary=$columns['network_rule_policies']['sustain_count'];
$actual=['column_type'=>'smallint unsigned','nullable'=>false,'default'=>'3','extra'=>'INVISIBLE','collation'=>'','generation'=>''];
snmp_nrule_verifier_t('ordinary columns reject invisible and generated drift',
    !mp_snmp_ifh_mig_column_matches($actual,$ordinary)
    &&!mp_snmp_ifh_mig_column_matches(array_replace($actual,['extra'=>'','generation'=>'1']),$ordinary)
    &&mp_snmp_ifh_mig_column_matches(array_replace($actual,['extra'=>'']),$ordinary));

$indexes=mp_snmp_nrule_mig_expected_indexes();
$active=$indexes['network_rule_alerts']['uq_netrulealert_active'];
$prefix=$active;$prefix['columns'][1]['sub_part']=4;$descending=$active;$descending['columns'][1]['order']='D';
snmp_nrule_verifier_t('active uniqueness rejects prefix, order, visibility, type and comment drift',
    $prefix!==$active&&$descending!==$active&&$active['visible']===true&&$active['type']==='BTREE'
    &&$active['comment']===''&&$active['index_comment']==='');
$fks=mp_snmp_nrule_mig_expected_fks('Milepost_Test');
$policyFk=$fks['network_rule_alerts']['fk_netrulealert_policy'];
$actorFk=$fks['network_rule_alerts']['fk_netrulealert_user'];
snmp_nrule_verifier_t('policy and actor FKs pin schema, parent key and lifecycle actions',
    $policyFk['constraint_schema']==='milepost_test'&&$policyFk['schema']==='milepost_test'
    &&$policyFk['unique']==='uq_netrulepolicy_owner_id'&&$policyFk['update']==='NO ACTION'
    &&$policyFk['delete']==='RESTRICT'&&$policyFk['match']==='NONE'
    &&$actorFk['delete']==='SET NULL'&&$actorFk['unique']==='PRIMARY');

echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
