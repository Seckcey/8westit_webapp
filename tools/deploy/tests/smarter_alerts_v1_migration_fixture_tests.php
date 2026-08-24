<?php
declare(strict_types=1);
define('MP_SMARTER_ALERTS_APPLIER_PURE_TESTS', true);
require __DIR__ . '/../apply_smarter_alerts_v1_migration.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name): void {
    global $passed, $failed;
    echo ($ok ? '  ok  ' : 'FAIL  ') . $name . "\n";
    $ok ? $passed++ : $failed++;
}

$migration = (string)file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-22_smarter_alerts_v1.sql');
check(mp_full_sha($migration) === MP_MIG_FULL_SHA256, 'full migration pin matches');
check(mp_exec_section_sha($migration) === MP_MIG_EXEC_SHA256, 'executable migration pin matches');
$statements = mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $migration)));
check(count($statements) === 3, 'payload has exactly the two session guards and one CREATE');
check(str_starts_with($statements[2], 'CREATE TABLE IF NOT EXISTS alert_workflows'), 'only DDL creates the pinned workflow table');
check(!preg_match('/^\s*(?:DROP|DELETE|UPDATE|INSERT|REPLACE|ALTER|TRUNCATE)\b/im', $statements[2]), 'migration contains no destructive or row-changing statement');

$expected = mp_expected_signature();
$actual = ['engine'=>$expected['engine'],'collation'=>$expected['collation'],'columns'=>[],'indexes'=>[],'foreign_keys'=>$expected['foreign_keys']];
foreach ($expected['columns'] as $name => $spec) $actual['columns'][$name] = [
    'column_type'=>$spec[0], 'nullable'=>$spec[1], 'extra'=>$spec[2], 'default'=>$spec[3],
];
foreach ($expected['indexes'] as $name => $spec) $actual['indexes'][$name] = ['columns'=>$spec[0],'unique'=>$spec[1]];
check(mp_compare_signature($expected, $actual) === [], 'exact live signature is accepted');
$actual['columns']['source_id']['column_type'] = 'int unsigned';
check(in_array('column source_id type mismatch', mp_compare_signature($expected, $actual), true), 'column drift is refused');
$actual['columns']['source_id']['column_type'] = 'bigint unsigned';
unset($actual['foreign_keys']['fk_alertworkflow_tenant']);
check(in_array('missing foreign key fk_alertworkflow_tenant', mp_compare_signature($expected, $actual), true), 'tenant ownership drift is refused');

echo "\nSMARTER ALERTS MIGRATION FIXTURE: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
