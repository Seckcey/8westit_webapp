<?php
/** Pure fixture tests for the real tenant provisioning migration applier. */
declare(strict_types=1);
define('MP_TENANT_PROVISION_APPLIER_PURE_TESTS', true);
require __DIR__ . '/../apply_tenant_provision_requests_migration.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; } }

$migration = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-10_tenant_provision_requests.sql');
check('real migration readable', is_string($migration));
check('real executable checksum matches compiled pin', is_string($migration) && mp_exec_section_sha($migration) === MP_MIG_EXEC_SHA256);
$statements = is_string($migration) ? mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $migration))) : [];
check('real migration has exactly SET NAMES plus CREATE TABLE', count($statements) === 2
    && str_starts_with($statements[0], 'SET NAMES utf8mb4')
    && str_contains($statements[1], 'CREATE TABLE IF NOT EXISTS tenant_provision_requests'));

$expected = mp_expected_signature();
$actual = [
    'engine' => 'InnoDB', 'collation' => 'utf8mb4_bin',
    'columns' => [], 'indexes' => [], 'foreign_keys' => $expected['foreign_keys'],
];
foreach ($expected['columns'] as $name => $spec) {
    $actual['columns'][$name] = ['column_type' => $spec[0], 'nullable' => $spec[1], 'extra' => $spec[2],
        'collation' => $spec[3] ?? '', 'default' => $spec[4]];
}
foreach ($expected['indexes'] as $name => $spec) {
    $actual['indexes'][$name] = ['columns' => $spec[0], 'unique' => $spec[1]];
}
check('exact information_schema-shaped fixture passes', mp_compare_signature($expected, $actual) === []);
$drift = $actual; $drift['indexes']['uq_tenant_provision_slug']['unique'] = false;
check('non-unique slug index is detected', in_array('index uq_tenant_provision_slug uniqueness mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual; $drift['columns']['correlation_id']['collation'] = 'ascii_general_ci';
check('case-insensitive correlation collation is detected', in_array('column correlation_id collation mismatch', mp_compare_signature($expected, $drift), true));
$drift = $actual; unset($drift['foreign_keys']['fk_tenant_provision_requests_tenant']);
check('missing tenant foreign key is detected', in_array('missing foreign key fk_tenant_provision_requests_tenant', mp_compare_signature($expected, $drift), true));
$drift = $actual; $drift['columns']['created_at']['default'] = null;
check('missing created_at current timestamp default is detected', in_array('column created_at default mismatch', mp_compare_signature($expected, $drift), true));

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
