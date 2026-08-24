<?php
/** Pure verifier tests for the production-owned script-catalog provenance migration contract. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/script_catalog_provenance_migration_contract.php';

// Disposable MySQL tests may reuse the exact production contract without running this driver.
if (defined('MP_SCP_VERIFIER_LIBRARY_ONLY')) return;

$pass = 0;
$fail = 0;
$test = static function (string $name, bool $ok, ?string $detail = null) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "ok $name\n"; }
    else {
        $fail++;
        echo "FAIL $name" . ($detail === null ? '' : ': ' . $detail) . "\n";
    }
};

$test('public migration identity and confirmation tokens are exact',
    MP_SCP_MIGRATION_ID === 'script_catalog_provenance'
    && MP_SCP_MIGRATION_REPO_PATH === 'portal/db/migrations/2026-08-21_script_catalog_provenance.sql'
    && MP_SCP_MIGRATION_TABLE === 'scripts'
    && MP_SCP_MIGRATION_START_MARKER === 'SET NAMES utf8mb4;'
    && MP_SCP_MIGRATION_LOCK === 'milepost:migration:script_catalog_provenance'
    && MP_SCP_APPLY_CONFIRMATION === 'APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION'
    && MP_SCP_TOOL_SYNC_CONFIRMATION_PREFIX === 'SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR '
);

$test('immutable payload pins are exact',
    MP_SCP_MIGRATION_FULL_SHA256 === '740135dfc58fd0d394a31e165c2d5e25b24ad4ea9a1ea12f6eeb1639e17794a0'
    && MP_SCP_MIGRATION_EXEC_SHA256 === 'c53b81f0f8edf4c8b3cc5ff3e285ac532140901f95aea26942f7b3e3d20273f4'
    && MP_SCP_MIGRATION_MODE === '100644'
    && MP_SCP_MIGRATION_SIZE_BYTES === 1653
    && MP_SCP_MIGRATION_MAX_BYTES === 65536
);

$path = scp_repo_root() . '/' . MP_SCP_MIGRATION_REPO_PATH;
$sql = is_file($path) ? file_get_contents($path) : false;
$test('migration is readable', is_string($sql));
if (is_string($sql)) {
    $payloadErrors = scp_payload_errors($sql);
    $test('payload bytes, statement set, order, and no-backfill contract are exact',
        $payloadErrors === [],
        $payloadErrors === [] ? null : implode('; ', $payloadErrors)
    );
    $normalized = scp_normalize_sql($sql);
    $statements = scp_split_statements(scp_exec_section($normalized));
    $test('payload is exactly two session statements and one additive scripts ALTER',
        count($statements) === 3
        && scp_payload_shape_ok($statements)
        && preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/i', implode("\n", $statements)) !== 1
    );
    $test('normalized checkout bytes match the frozen production size',
        strlen($normalized) === MP_SCP_MIGRATION_SIZE_BYTES
    );

    $mutatedSql = str_replace('NULL DEFAULT NULL AFTER catalog_key', 'NOT NULL AFTER catalog_key', $sql);
    $test('a target-column mutation is refused by both payload pins and shape contract',
        $mutatedSql !== $sql && scp_payload_errors($mutatedSql) !== []
    );
}

$expected = scp_expected_schema('synthetic');
$test('canonical exact final schema fixture is accepted',
    scp_signature_mismatches($expected, 'synthetic') === []
);

$liveNamedFixture = scp_expected_schema('milepost_test');
$test('schema identity is inferred from the live tenant foreign key when omitted',
    scp_signature_mismatches($liveNamedFixture) === []
);

$fresh = scp_expected_fresh_schema('synthetic');
$test('canonical pre-migration scripts foundation is accepted',
    scp_prerequisite_signature_mismatches($fresh, 'synthetic') === []
);

$mutated = $expected;
$mutated['meta']['engine'] = 'myisam';
$test('non-InnoDB prerequisite is refused',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $expected;
$mutated['columns']['tenant_id']['nullable'] = false;
$test('tenant ownership column drift is refused',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $expected;
$mutated['columns']['review_required']['default'] = scp_normalize_default('1');
$test('review anchor drift is refused before ALTER',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $fresh;
$mutated['ordinals']['body'] = 12;
$test('unexpected column after the review anchor is refused before ALTER',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $expected;
$mutated['indexes']['PRIMARY'] = scp_index(['tenant_id', 'id'], true);
$test('non-sole id primary key is refused',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $expected;
$mutated['indexes']['uq_scripts_tenant_name']['unique'] = false;
$test('tenant/name ownership-index drift is refused',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $expected;
$mutated['foreign_keys']['fk_scripts_tenant']['delete'] = 'CASCADE';
$test('tenant foreign-key deletion drift is refused',
    scp_prerequisite_signature_mismatches($mutated, 'synthetic') !== []
);

$mutated = $expected;
$mutated['ordinals']['catalog_key'] = 12;
$mutated['ordinals']['catalog_revision'] = 11;
$test('provenance column-order drift is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mutated = $expected;
$mutated['columns']['catalog_key']['collation'] = 'ascii_general_ci';
$test('catalog-key binary collation drift is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mutated = $expected;
$mutated['columns']['catalog_revision']['type'] = scp_normalize_type('varchar(64)');
$test('catalog revision fixed-width type drift is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mutated = $expected;
$mutated['indexes']['uq_scripts_tenant_catalog_key'] = scp_index(['catalog_key', 'tenant_id'], true);
$test('tenant/catalog-key index order drift is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mutated = $expected;
unset($mutated['checks']['ck_scripts_catalog_provenance']);
$test('missing provenance CHECK is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mutated = $expected;
$mutated['checks']['ck_scripts_catalog_provenance'] =
    scp_normalize_expression('catalog_key IS NULL OR catalog_key IS NOT NULL');
$test('weakened same-name provenance CHECK is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mutated = $expected;
$mutated['checks']['ck_scripts_catalog_provenance'] =
    '!not-enforced:' . $mutated['checks']['ck_scripts_catalog_provenance'];
$test('non-enforced provenance CHECK is refused',
    scp_target_signature_mismatches($mutated) !== []
);

$mysqlRendered = '((CASE WHEN ((`catalog_key` IS NULL) AND (`catalog_revision` IS NULL)'
    . ' AND (`catalog_imported_at` IS NULL)) THEN 1 WHEN ((`tenant_id` IS NOT NULL)'
    . ' AND (`catalog_key` IS NOT NULL) AND (`catalog_revision` IS NOT NULL)'
    . ' AND (`catalog_imported_at` IS NOT NULL)'
    . ' AND (CHARACTER_LENGTH(`catalog_key`) BETWEEN 3 AND 64)'
    . " AND (NOT(REGEXP_LIKE(`catalog_key`,_utf8mb4'[^a-z0-9_]')))"
    . ' AND (CHAR_LENGTH(`catalog_revision`) = 64)'
    . " AND (NOT(REGEXP_LIKE(`catalog_revision`,_utf8mb4'[^0-9a-f]'))))"
    . ' THEN 1 ELSE 0 END) = 1)';
$test('CHECK canonicalizer accepts MySQL grouping, backticks, charset introducers, and REGEXP_LIKE rewrite',
    scp_normalize_expression($mysqlRendered)
        === $expected['checks']['ck_scripts_catalog_provenance'],
    scp_normalize_expression($mysqlRendered)
);

$freshState = scp_classify_state($fresh, 0);
$test('exact fresh foundation is eligible to apply but is not schema-ok',
    $freshState['table_exists'] === true
    && $freshState['schema_ok'] === false
    && $freshState['column_exists'] === false
    && $freshState['column_ok'] === false
    && $freshState['partial_create_ok'] === false
    && $freshState['drift'] === false
    && $freshState['row_count'] === 0
);

$badPrerequisites = [];
$variant = $fresh;
$variant['meta']['engine'] = 'myisam';
$badPrerequisites[] = $variant;
$variant = $fresh;
$variant['columns']['tenant_id']['nullable'] = false;
$badPrerequisites[] = $variant;
$variant = $fresh;
$variant['indexes']['uq_scripts_tenant_name']['unique'] = false;
$badPrerequisites[] = $variant;
$variant = $fresh;
$variant['foreign_keys']['fk_scripts_tenant']['delete'] = 'CASCADE';
$badPrerequisites[] = $variant;
$badPrerequisitesFailClosed = true;
foreach ($badPrerequisites as $variant) {
    $state = scp_classify_state($variant, 0);
    $badPrerequisitesFailClosed = $badPrerequisitesFailClosed
        && $state['table_exists'] === true
        && $state['present_objects'] === []
        && $state['schema_ok'] === false
        && $state['drift'] === true;
}
$test('engine, tenant-column, ownership-index, and tenant-FK prerequisite drift fails closed before backup',
    $badPrerequisitesFailClosed
);

$partial = $fresh;
$partial['columns']['catalog_key'] = scp_expected_columns()['catalog_key'];
$partial['ordinals']['catalog_key'] = 11;
$partialState = scp_classify_state($partial, 0);
$test('any partial provenance object is drift and is never resumable',
    $partialState['column_exists'] === true
    && $partialState['schema_ok'] === false
    && $partialState['partial_create_ok'] === false
    && $partialState['drift'] === true
);

$exactEmpty = scp_classify_state($expected, 0);
$test('exact final zero-provenance state exposes the sole receipt-gap candidate',
    $exactEmpty['schema_ok'] === true
    && $exactEmpty['drift'] === false
    && $exactEmpty['row_count'] === 0
    && $exactEmpty['row_count_is_provenance_row_count'] === true
);

$exactPopulated = scp_classify_state($expected, 7);
$test('exact populated state remains schema-ok but exposes receipt-bound provenance count',
    $exactPopulated['schema_ok'] === true
    && $exactPopulated['drift'] === false
    && $exactPopulated['row_count'] === 7
    && $exactPopulated['row_count_is_provenance_row_count'] === true
);

$drifted = $expected;
$drifted['checks']['ck_scripts_catalog_provenance'] = scp_normalize_expression('catalog_key IS NULL');
$driftedState = scp_classify_state($drifted, 0);
$test('receipted target-object drift remains fail-closed at schema classification',
    $driftedState['schema_ok'] === false && $driftedState['drift'] === true
);

$countSql = scp_provenance_count_sql(scp_target_columns());
$test('row_count SQL counts rows with any provenance and never counts all scripts',
    $countSql === 'SELECT COUNT(*) FROM `scripts` WHERE `catalog_key` IS NOT NULL'
        . ' OR `catalog_revision` IS NOT NULL OR `catalog_imported_at` IS NOT NULL'
    && scp_provenance_count_sql([]) === 'SELECT 0'
);

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
