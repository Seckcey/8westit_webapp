<?php
/** Pure fixture tests for the real onboarding tutorial state migration applier. */
declare(strict_types=1);
define('MP_ONBOARDING_TUTORIAL_APPLIER_PURE_TESTS', true);
require __DIR__ . '/../apply_onboarding_tutorial_state_migration.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}

$migration = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql');
check('real migration readable', is_string($migration));
$normalized = is_string($migration) ? str_replace(["\r\n", "\r"], "\n", $migration) : '';
check('real full checksum matches compiled pin', $normalized !== '' && hash('sha256', $normalized) === MP_MIG_FULL_SHA256);
check('real executable checksum matches compiled pin', is_string($migration) && mp_exec_section_sha($migration) === MP_MIG_EXEC_SHA256);
$statements = mp_split_statements(mp_exec_section($normalized));
check('real migration passes the same payload-shape gate used by the CLI', mp_payload_shape_valid($statements));
check('payload-shape gate refuses an unparsed marker token', !mp_payload_shape_valid([
    MP_MIG_START_MARKER,
    $statements[1] ?? '',
]));

$expected = mp_expected_signature(true);
$actual = [
    'engine' => 'InnoDB',
    'collation' => 'utf8mb4_bin',
    'columns' => [],
    'indexes' => [],
    'foreign_keys' => $expected['foreign_keys'],
];
foreach ($expected['columns'] as $name => $spec) {
    $actual['columns'][$name] = [
        'column_type' => $spec[0],
        'nullable' => $spec[1],
        'extra' => $spec[2],
        'collation' => $spec[3] ?? '',
        'default' => $spec[4],
    ];
}
foreach ($expected['indexes'] as $name => $spec) {
    $actual['indexes'][$name] = [
        'columns' => $spec[0],
        'unique' => $spec[1],
        'type' => $spec[2],
        'sub_parts' => $spec[3],
        'visible' => $spec[4],
    ];
}
check('exact information_schema-shaped fixture passes', mp_compare_signature($expected, $actual) === []);

$partial = $actual;
$partial['foreign_keys'] = [];
check('exact CREATE-before-FK shape is recognized only by the partial signature',
    mp_compare_signature(mp_expected_signature(false), $partial) === []
    && mp_compare_signature($expected, $partial) !== []);
$oneFk = $partial;
$oneFk['foreign_keys']['fk_onboarding_tutorial_tenant'] = $expected['foreign_keys']['fk_onboarding_tutorial_tenant'];
check('one-FK half-shape is drift, not recoverable', mp_compare_signature(mp_expected_signature(false), $oneFk) !== []);

$drift = $actual;
$drift['columns']['status']['column_type'] = "enum('active','paused','completed')";
check('status enum drift is detected', in_array('column status type mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual;
$drift['columns']['last_scene']['column_type'] = "varchar(64)";
check('scene enum drift is detected', in_array('column last_scene type mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual;
$columns = $drift['columns'];
$drift['columns'] = ['user_id' => $columns['user_id'], 'tenant_id' => $columns['tenant_id']] + array_slice($columns, 2, null, true);
check('column-order drift is detected', in_array('column order mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual;
$drift['indexes']['PRIMARY']['columns'] = ['user_id', 'tutorial_key'];
check('tenant-less primary key drift is detected', in_array('index PRIMARY columns mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual;
$drift['indexes']['idx_onboarding_tutorial_user']['sub_parts'] = [8];
check('prefix-index drift is detected', in_array('index idx_onboarding_tutorial_user prefix mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual;
$drift['indexes']['idx_onboarding_tutorial_user']['type'] = 'HASH';
check('index-type drift is detected', in_array('index idx_onboarding_tutorial_user type mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual;
$drift['foreign_keys']['fk_onboarding_tutorial_user'][3] = 'RESTRICT';
check('user FK delete-rule drift is detected', in_array('foreign key fk_onboarding_tutorial_user mismatch', mp_compare_signature($expected, $drift), true));

check('partial recovery adds only the two pinned foreign keys',
    str_starts_with(MP_MIG_RECOVERY_ALTER, 'ALTER TABLE onboarding_tutorial_state')
    && substr_count(MP_MIG_RECOVERY_ALTER, 'ADD CONSTRAINT') === 2
    && str_contains(MP_MIG_RECOVERY_ALTER, 'fk_onboarding_tutorial_tenant')
    && str_contains(MP_MIG_RECOVERY_ALTER, 'fk_onboarding_tutorial_user')
    && !preg_match('/\b(?:DROP\s+TABLE|DELETE\s+FROM|UPDATE\s+onboarding_tutorial_state|INSERT\s+INTO)\b/i', MP_MIG_RECOVERY_ALTER));

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
