<?php
/** Pure verifier tests for the production-owned Self-Healing v2 migration contract. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/self_healing_v2_migration_contract.php';

// The disposable MySQL suites reuse the exact same production contract without running this test driver.
if (defined('MP_SHV2_VERIFIER_LIBRARY_ONLY')) return;

$pass = 0;
$fail = 0;
$test = static function (string $name, bool $ok) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "ok $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
};

$path = shv2_repo_root() . '/' . MP_SHV2_MIGRATION_REPO_PATH;
$sql = is_file($path) ? file_get_contents($path) : false;
$test('tracked migration is readable', is_string($sql));
if (is_string($sql)) {
    $payloadErrors = shv2_payload_errors($sql);
    $test('payload bytes, statement set, order, and safety contract are exact', $payloadErrors === []);
    if ($payloadErrors !== []) echo '  ' . implode("\n  ", $payloadErrors) . "\n";
}

$expected = shv2_expected_schema('synthetic');
$test('canonical exact-schema fixture is accepted', shv2_signature_mismatches($expected, 'synthetic') === []);

$mutated = $expected;
$mutated['automation_run_outcomes']['meta']['collation'] = 'utf8mb4_general_ci';
$test('table metadata drift is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
$state = $mutated['automation_run_outcomes']['columns']['outcome_state'];
unset($mutated['automation_run_outcomes']['columns']['outcome_state']);
$mutated['automation_run_outcomes']['columns']['outcome_state'] = $state;
$test('column-order drift is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
$mutated['automation_run_outcomes']['columns']['outcome_state']['type'] =
    shv2_normalize_type("enum('dispatched','healed','failed')");
$test('seven-state ENUM drift is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
$mutated['automation_run_outcomes']['indexes']['idx_unexpected'] =
    $mutated['automation_run_outcomes']['indexes']['PRIMARY'];
$test('unexpected index drift is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
$mutated['automation_v2_policies']['foreign_keys']['fk_autov2policy_automation']['delete'] = 'RESTRICT';
$test('policy foreign-key cascade drift is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
$mutated['automation_run_outcomes']['foreign_keys']['fk_autorunoutcome_run']['delete'] = 'CASCADE';
$test('outcome-retention foreign-key drift is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
unset($mutated['automation_run_outcomes']['checks']['ck_autorunoutcome_lifecycle']);
$test('missing lifecycle CHECK is refused', shv2_signature_mismatches($mutated, 'synthetic') !== []);

$mutated = $expected;
$mutated['automation_v2_policies']['checks']['ck_autov2policy_bounds'] =
    shv2_normalize_expression('verification_timeout_min >= 1');
$test('weakened same-name CHECK clause is refused',
    shv2_signature_mismatches($mutated, 'synthetic') !== []);

$renderedTrigger = '((CHARACTER_LENGTH(`match_rule_key`) BETWEEN 1 AND 80)'
    . ' AND (CHAR_LENGTH(`match_metric_key`) BETWEEN 1 AND 40)'
    . ' AND (CHAR_LENGTH(`match_instance`) BETWEEN 1 AND 64))';
$test('CHECK normalization ignores MySQL grouping, backticks, and length-function spelling only',
    shv2_normalize_expression($renderedTrigger)
        === $expected['automation_v2_policies']['checks']['ck_autov2policy_trigger']);

$absent = shv2_classify_state([], [
    'automation_v2_policies' => false,
    'automation_run_outcomes' => false,
], []);
$test('fully absent is fresh state, not a resumable prefix or drift',
    $absent['table_exists'] === false && $absent['schema_ok'] === false
    && $absent['partial_create_ok'] === false && $absent['drift'] === false
    && $absent['row_count'] === 0);

$prefix = shv2_classify_state(
    ['automation_v2_policies'],
    ['automation_v2_policies' => true, 'automation_run_outcomes' => false],
    ['automation_v2_policies' => 0]
);
$test('only the exact empty policies-only prefix is resumable',
    $prefix['table_exists'] === true && $prefix['schema_ok'] === false
    && $prefix['partial_create_ok'] === true && $prefix['drift'] === false
    && $prefix['row_count'] === 0);

$nonemptyPrefix = shv2_classify_state(
    ['automation_v2_policies'],
    ['automation_v2_policies' => true, 'automation_run_outcomes' => false],
    ['automation_v2_policies' => 1]
);
$test('nonempty policies-only prefix is drift and cannot resume',
    $nonemptyPrefix['partial_create_ok'] === false && $nonemptyPrefix['drift'] === true
    && $nonemptyPrefix['row_count'] === 1);

$wrongOrder = shv2_classify_state(
    ['automation_run_outcomes'],
    ['automation_v2_policies' => false, 'automation_run_outcomes' => true],
    ['automation_run_outcomes' => 0]
);
$test('outcomes-only wrong-order state is drift',
    $wrongOrder['table_exists'] === true && $wrongOrder['partial_create_ok'] === false
    && $wrongOrder['drift'] === true);

$exactEmpty = shv2_classify_state(
    shv2_tables(),
    ['automation_v2_policies' => true, 'automation_run_outcomes' => true],
    ['automation_v2_policies' => 0, 'automation_run_outcomes' => 0]
);
$test('exact empty final state is schema-ok for receipt-gap recovery',
    $exactEmpty['schema_ok'] === true && $exactEmpty['partial_create_ok'] === false
    && $exactEmpty['drift'] === false && $exactEmpty['row_count'] === 0);

$exactPopulated = shv2_classify_state(
    shv2_tables(),
    ['automation_v2_policies' => true, 'automation_run_outcomes' => true],
    ['automation_v2_policies' => 1, 'automation_run_outcomes' => 1]
);
$test('exact populated final state stays schema-ok and exposes bounded nonempty-table count',
    $exactPopulated['schema_ok'] === true && $exactPopulated['drift'] === false
    && $exactPopulated['row_count'] === 2);

$test('schema has exactly two indirect-tenant tables',
    shv2_tables() === ['automation_v2_policies', 'automation_run_outcomes']
    && !isset($expected['automation_v2_policies']['columns']['tenant_id'])
    && !isset($expected['automation_run_outcomes']['columns']['tenant_id']));

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
