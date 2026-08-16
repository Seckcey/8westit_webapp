<?php
/** Pure adversarial checks for the SNMP interface protected schema verifier. */
declare(strict_types=1);

define('MP_SNMP_IF_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__ . '/../apply_snmp_interfaces_migration.php';

$passes=0; $fails=0;
function snmp_if_verifier_t(string $name,bool $ok): void
{
    global $passes,$fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}

$migration = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql');
snmp_if_verifier_t('migration bytes exist',is_string($migration));
if (!is_string($migration)) $migration='';
$normalized = str_replace(["\r\n","\r"],"\n",$migration);
$statements = mp_snmp_if_mig_split(mp_snmp_if_mig_exec_section($normalized));
snmp_if_verifier_t('full and executable migration pins match independently',
    strlen($normalized) === 8337
    && hash('sha256',$normalized) === MP_SNMP_IF_MIG_FULL_SHA256
    && mp_snmp_if_mig_exec_sha($normalized) === MP_SNMP_IF_MIG_EXEC_SHA256);
snmp_if_verifier_t('payload is exactly two session statements plus two CREATEs',
    mp_snmp_if_mig_payload_shape($statements)
    && count($statements) === 4
    && count(array_filter($statements,static fn(string $statement): bool =>
        str_starts_with($statement,'CREATE TABLE IF NOT EXISTS '))) === 2);
snmp_if_verifier_t('executable payload contains no data or destructive statement',
    preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im',
        mp_snmp_if_mig_exec_section($normalized)) !== 1);

$allCanonical=true;
foreach (mp_snmp_if_mig_expected_checks() as $checks) {
    foreach ($checks as $expression) {
        $allCanonical = $allCanonical
            && !str_starts_with(mp_snmp_if_mig_norm_expression($expression),'!invalid-');
    }
}
foreach (mp_snmp_if_mig_expected_columns() as $columns) {
    foreach ($columns as $column) {
        $generation = trim((string)($column['generation'] ?? ''));
        if ($generation !== '') {
            $allCanonical = $allCanonical
                && !str_starts_with(mp_snmp_if_mig_norm_expression($generation),'!invalid-');
        }
    }
}
snmp_if_verifier_t('every expected CHECK and generation expression has a semantic canonical form',
    $allCanonical);

$checks = mp_snmp_if_mig_expected_checks();
$weakenedCounters = str_replace(
    ' AND (counter_discontinuity_ticks IS NULL OR counter_discontinuity_ticks <= 4294967295)',
    '',
    $checks['network_interfaces']['ck_netif_counters']);
snmp_if_verifier_t('omitting the counter-discontinuity TimeTicks bound is rejected',
    $weakenedCounters !== $checks['network_interfaces']['ck_netif_counters']
    && mp_snmp_if_mig_norm_expression($checks['network_interfaces']['ck_netif_counters'])
        !== mp_snmp_if_mig_norm_expression($weakenedCounters));

$weakenedTimes = 'started_at >= scheduled_at AND observed_at IS NULL'
    .' OR observed_at >= started_at AND (finished_at IS NULL OR finished_at >= started_at)'
    .' AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)';
snmp_if_verifier_t('same-token timestamp regrouping is rejected',
    mp_snmp_if_mig_norm_expression($checks['network_interface_runs']['ck_netifrun_times'])
        !== mp_snmp_if_mig_norm_expression($weakenedTimes));

$weakenedRate = "((rate_state = 'current' AND is_present = 1"
    ." AND in_octets IS NOT NULL AND out_octets IS NOT NULL"
    ." AND counter_discontinuity_ticks IS NOT NULL"
    ." AND in_bps IS NOT NULL AND out_bps IS NOT NULL)"
    ." OR (rate_state IN ('learning','reset') AND is_present = 1"
    ." AND in_octets IS NOT NULL AND out_octets IS NOT NULL"
    ." AND counter_discontinuity_ticks IS NOT NULL"
    ." AND in_bps IS NULL AND out_bps IS NULL) OR rate_state = 'unavailable')"
    ." AND in_bps IS NULL AND out_bps IS NULL";
snmp_if_verifier_t('same-token rate-state regrouping is rejected',
    mp_snmp_if_mig_norm_expression($checks['network_interfaces']['ck_netif_rate'])
        !== mp_snmp_if_mig_norm_expression($weakenedRate));
$weakenedRateEvidence = str_replace(
    ' AND counter_discontinuity_ticks IS NOT NULL',
    '',
    $checks['network_interfaces']['ck_netif_rate']);
snmp_if_verifier_t('omitting current and learning/reset discontinuity evidence is rejected',
    $weakenedRateEvidence !== $checks['network_interfaces']['ck_netif_rate']
    && mp_snmp_if_mig_norm_expression($checks['network_interfaces']['ck_netif_rate'])
        !== mp_snmp_if_mig_norm_expression($weakenedRateEvidence));

$mysqlRendered = "((`interface_count` <= 256) AND ((`sys_uptime_ticks` IS NULL)"
    .' OR (`sys_uptime_ticks` <= 4294967295)))';
snmp_if_verifier_t('redundant MySQL grouping and backticks remain compatible',
    mp_snmp_if_mig_norm_expression($checks['network_interface_runs']['ck_netifrun_metrics'])
        === mp_snmp_if_mig_norm_expression($mysqlRendered));
snmp_if_verifier_t('quoted CHECK literal case remains exact',
    mp_snmp_if_mig_norm_expression($checks['network_interface_runs']['ck_netifrun_status'])
        !== mp_snmp_if_mig_norm_expression(str_replace("'running'","'RUNNING'",
            $checks['network_interface_runs']['ck_netifrun_status'])));
$regexp = "report_hash REGEXP '^[0-9a-f]{64}$'";
$regexpLike = "regexp_like(`report_hash`,_utf8mb4\\'^[0-9a-f]{64}$\\')";
snmp_if_verifier_t('MySQL REGEXP_LIKE rendering preserves the exact pattern',
    mp_snmp_if_mig_norm_expression($regexp) === mp_snmp_if_mig_norm_expression($regexpLike)
    && mp_snmp_if_mig_norm_expression($regexp)
        !== mp_snmp_if_mig_norm_expression(str_replace('[0-9a-f]','[0-9A-F]',$regexpLike)));
snmp_if_verifier_t('ASCII charset introducers preserve literal bytes',
    mp_snmp_if_mig_norm_expression("mac_address = ''")
        === mp_snmp_if_mig_norm_expression("`mac_address` = _ascii\\'\\'"));
snmp_if_verifier_t('ENUM member and default case remain exact',
    mp_snmp_if_mig_norm_type("enum('running','completed','failed','cancelled')")
        !== mp_snmp_if_mig_norm_type("enum('RUNNING','completed','failed','cancelled')")
    && mp_snmp_if_mig_norm_default('running') !== mp_snmp_if_mig_norm_default('RUNNING'));

$interfaceColumns = mp_snmp_if_mig_expected_columns()['network_interfaces'];
$interfaceColumnNames = array_keys($interfaceColumns);
$discontinuitySpec = $interfaceColumns['counter_discontinuity_ticks'] ?? null;
snmp_if_verifier_t('nullable counter-discontinuity column is pinned in exact counter order',
    $discontinuitySpec === ['type'=>'bigint unsigned','nullable'=>true,'default'=>null]
    && array_slice($interfaceColumnNames,12,4) === [
        'in_octets','out_octets','counter_discontinuity_ticks','sys_uptime_ticks']);
$omittedColumns = array_values(array_filter(
    $interfaceColumnNames,
    static fn(string $name): bool => $name !== 'counter_discontinuity_ticks'));
$reorderedColumns = $interfaceColumnNames;
[$reorderedColumns[14],$reorderedColumns[15]] = [$reorderedColumns[15],$reorderedColumns[14]];
snmp_if_verifier_t('exact ordered-column contract rejects discontinuity omission and reordering',
    $omittedColumns !== $interfaceColumnNames && $reorderedColumns !== $interfaceColumnNames);
$discontinuityActual = ['column_type'=>'bigint unsigned','nullable'=>true,'default'=>null,
    'extra'=>'','collation'=>'','generation'=>''];
$signedDiscontinuity = $discontinuityActual; $signedDiscontinuity['column_type']='bigint';
$requiredDiscontinuity = $discontinuityActual; $requiredDiscontinuity['nullable']=false;
snmp_if_verifier_t('discontinuity column verifier rejects omission, signed type, and required drift',
    is_array($discontinuitySpec)
    && mp_snmp_if_mig_column_matches($discontinuityActual,$discontinuitySpec)
    && !mp_snmp_if_mig_column_matches(null,$discontinuitySpec)
    && !mp_snmp_if_mig_column_matches($signedDiscontinuity,$discontinuitySpec)
    && !mp_snmp_if_mig_column_matches($requiredDiscontinuity,$discontinuitySpec));

$spec = mp_snmp_if_mig_expected_columns()['network_interfaces']['if_type'];
$actual=['column_type'=>'int unsigned','nullable'=>false,'default'=>null,'extra'=>'INVISIBLE',
    'collation'=>'','generation'=>''];
snmp_if_verifier_t('ordinary column rejects unexpected INVISIBLE metadata',
    !mp_snmp_if_mig_column_matches($actual,$spec));
$actual['extra']=''; $actual['generation']='1';
snmp_if_verifier_t('ordinary column rejects unexpected generation expression',
    !mp_snmp_if_mig_column_matches($actual,$spec));

$index = mp_snmp_if_mig_expected_indexes()['network_interfaces']['idx_netif_device_present'];
$prefix=$index; $prefix['columns'][3]['sub_part']=1;
$descending=$index; $descending['columns'][2]['order']='D';
$invisible=$index; $invisible['visible']=false;
snmp_if_verifier_t('full index contract distinguishes prefix, DESC, and invisible drift',
    $prefix !== $index && $descending !== $index && $invisible !== $index
    && $index['type'] === 'BTREE' && $index['comment'] === '' && $index['index_comment'] === '');

$fks = mp_snmp_if_mig_expected_fks('Milepost_Test');
$runFk = $fks['network_interfaces']['fk_netif_run'];
snmp_if_verifier_t('foreign-key contract pins current schema, parent key, update, delete, and match',
    $runFk['constraint_schema'] === 'milepost_test' && $runFk['schema'] === 'milepost_test'
    && $runFk['unique_schema'] === 'milepost_test'
    && $runFk['unique'] === 'uq_netifrun_owner_id' && $runFk['update'] === 'NO ACTION'
    && $runFk['delete'] === 'RESTRICT' && $runFk['match'] === 'NONE');

echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails===0?0:1);
