<?php
/** Pure adversarial checks for the SNMP network-alert protected schema verifier. */
declare(strict_types=1);

define('MP_SNMP_ALERT_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__ . '/../apply_snmp_network_alerts_migration.php';

$passes = 0;
$fails = 0;
function snmp_alert_verifier_t(string $name,bool $ok): void
{
    global $passes,$fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}

$checks = mp_snmp_alert_mig_expected_checks()['network_alerts'];
$allCanonical = true;
foreach (mp_snmp_alert_mig_expected_checks() as $tableChecks) {
    foreach ($tableChecks as $expression) {
        $allCanonical = $allCanonical
            && !str_starts_with(mp_snmp_alert_mig_norm_expression($expression),'!invalid-');
    }
}
$expectedGeneration = mp_snmp_alert_mig_expected_columns()['network_alerts']['active_rule_key']['generation'];
$allCanonical = $allCanonical
    && !str_starts_with(mp_snmp_alert_mig_norm_expression($expectedGeneration),'!invalid-');
snmp_alert_verifier_t('every expected CHECK and generated expression has a parsed canonical form',
    $allCanonical);

$weakenedLifecycle = "((status = 'open' AND acked_at IS NULL"
    ." AND resolved_at IS NULL AND resolution_reason = '') OR "
    ."(status = 'acked' AND acked_at IS NOT NULL AND resolved_at IS NULL"
    ." AND resolution_reason = '') OR status = 'resolved')"
    ." AND resolved_at IS NOT NULL AND resolution_reason <> ''";
snmp_alert_verifier_t('lifecycle grouping cannot weaken the resolved branch',
    mp_snmp_alert_mig_norm_expression($checks['ck_netalert_lifecycle'])
        !== mp_snmp_alert_mig_norm_expression($weakenedLifecycle));
snmp_alert_verifier_t('lifecycle CHECK leaves nullable actor attribution to its SET NULL foreign key',
    !str_contains($checks['ck_netalert_lifecycle'],'acked_by'));

$weakenedTimes = 'last_observed_at >= opened_at AND acked_at IS NULL'
    .' OR acked_at >= opened_at AND (resolved_at IS NULL OR resolved_at >= opened_at)'
    .' AND (resolved_at IS NULL OR acked_at IS NULL OR resolved_at >= acked_at)'
    .' AND (resolved_at IS NULL OR resolved_at = last_observed_at)';
snmp_alert_verifier_t('time-check parentheses remain semantically significant',
    mp_snmp_alert_mig_norm_expression($checks['ck_netalert_times'])
        !== mp_snmp_alert_mig_norm_expression($weakenedTimes));

$generation = $expectedGeneration;
$mysqlRenderedGeneration = "((CASE WHEN ((`status` IN (_utf8mb4\\'open\\',_utf8mb4\\'acked\\')))"
    .' THEN `rule_key` ELSE NULL END))';
snmp_alert_verifier_t('MySQL escapes, redundant grouping, backticks, and charset introducers remain compatible',
    mp_snmp_alert_mig_norm_expression($generation)
        === mp_snmp_alert_mig_norm_expression($mysqlRenderedGeneration));
snmp_alert_verifier_t('generated-expression literal case is exact',
    mp_snmp_alert_mig_norm_expression($generation)
        !== mp_snmp_alert_mig_norm_expression(
            "CASE WHEN status IN ('OPEN','ACKED') THEN rule_key ELSE NULL END"));
snmp_alert_verifier_t('ENUM member case is exact',
    mp_snmp_alert_mig_norm_type("enum('open','acked','resolved')")
        !== mp_snmp_alert_mig_norm_type("enum('OPEN','ACKED','RESOLVED')"));
snmp_alert_verifier_t('literal default case is exact',
    mp_snmp_alert_mig_norm_default('availability')
        !== mp_snmp_alert_mig_norm_default('AVAILABILITY'));

$ordinary = [
    'column_type'=>'int unsigned',
    'nullable'=>false,
    'default'=>null,
    'extra'=>'INVISIBLE',
    'collation'=>'',
    'generation'=>'',
];
$ordinarySpec = mp_snmp_alert_mig_expected_columns()['network_alerts']['last_consecutive_failures'];
snmp_alert_verifier_t('ordinary columns reject unexpected INVISIBLE metadata',
    !mp_snmp_alert_mig_column_matches($ordinary,$ordinarySpec));
$ordinary['extra'] = '';
$ordinary['generation'] = '1';
snmp_alert_verifier_t('ordinary columns reject unexpected generation expressions',
    !mp_snmp_alert_mig_column_matches($ordinary,$ordinarySpec));

$index = mp_snmp_alert_mig_expected_indexes()['network_alert_deliveries']
    ['uq_netalertdelivery_event_target'];
snmp_alert_verifier_t('index contract pins full-column ascending visible BTREE metadata',
    array_key_exists('sub_part',$index['columns'][4])
    && $index['columns'][4]['sub_part'] === null
    && ($index['columns'][4]['order'] ?? '') === 'A'
    && array_key_exists('expression',$index['columns'][4])
    && $index['columns'][4]['expression'] === null
    && ($index['type'] ?? '') === 'BTREE'
    && ($index['visible'] ?? false) === true
    && ($index['comment'] ?? null) === '');

$fks = mp_snmp_alert_mig_expected_fks('Milepost_Test');
$policyFk = $fks['network_alerts']['fk_netalert_policy'];
snmp_alert_verifier_t('foreign-key contract pins schemas, referenced key, update, delete, and match',
    $policyFk['schema'] === 'milepost_test'
    && $policyFk['unique_schema'] === 'milepost_test'
    && $policyFk['unique'] === 'uq_netalertpolicy_device'
    && $policyFk['update'] === 'NO ACTION'
    && $policyFk['delete'] === 'RESTRICT'
    && $policyFk['match'] === 'NONE');

echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
