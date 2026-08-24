<?php
/** Pure verifier tests for the protected Script Community Mine publisher-index migration contract. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/script_community_mine_index_migration_contract.php';

if (defined('MP_SCMI_VERIFIER_LIBRARY_ONLY')) return;

$pass = 0;
$fail = 0;
$test = static function (string $name, bool $ok, ?string $detail = null) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "ok $name\n"; }
    else {
        $fail++;
        echo "FAIL $name" . ($detail === null ? '' : ': ' . $detail) . "\n";
    }
};

$test('public migration identity and protected confirmation tokens are exact',
    MP_SCMI_MIGRATION_ID === 'script_community_mine_index'
    && MP_SCMI_MIGRATION_REPO_PATH === 'portal/db/migrations/2026-08-21_script_community_mine_index.sql'
    && MP_SCMI_MIGRATION_START_MARKER === 'SET NAMES utf8mb4;'
    && MP_SCMI_PUBLICATIONS_TABLE === 'script_community_publications'
    && MP_SCMI_INDEX === 'idx_scriptcommunitypub_publisher_id'
    && MP_SCMI_MIGRATION_LOCK === 'milepost:migration:script_community_mine_index'
    && MP_SCMI_APPLY_CONFIRMATION === 'APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION'
    && MP_SCMI_TOOL_SYNC_CONFIRMATION_PREFIX
        === 'SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR '
);

$test('immutable payload pins, bounded metadata-lock wait, and 64 KiB ceiling are exact',
    MP_SCMI_MIGRATION_FULL_SHA256 === '8c45b1db95e0fa71807f3cb084fe7edd9a6f0983c5fe3ee099f4082d37eb3b9f'
    && MP_SCMI_MIGRATION_EXEC_SHA256 === '6da35bf06b80b6ba51fba5b4376b88ce94851187b8f36c01016c7995389cb4e4'
    && MP_SCMI_MIGRATION_MODE === '100644'
    && MP_SCMI_MIGRATION_SIZE_BYTES === 802
    && MP_SCMI_MIGRATION_MAX_BYTES === 65536
    && MP_SCMI_LOCK_WAIT_SECONDS === 5
);

$path = scmi_repo_root() . '/' . MP_SCMI_MIGRATION_REPO_PATH;
$sql = is_file($path) ? file_get_contents($path) : false;
$test('migration is readable', is_string($sql));
if (is_string($sql)) {
    $normalized = scmi_normalize_sql($sql);
    $statements = scmi_split_statements(scmi_exec_section($normalized));
    $payloadErrors = scmi_payload_errors($sql);
    $test('payload bytes, size, statement order, and exact online DDL are accepted',
        $payloadErrors === []
        && strlen($normalized) === MP_SCMI_MIGRATION_SIZE_BYTES
        && hash('sha256', $normalized) === MP_SCMI_MIGRATION_FULL_SHA256
        && scmi_payload_shape_ok($statements),
        $payloadErrors === [] ? null : implode('; ', $payloadErrors)
    );
    $test('payload is exactly three session statements and one nonunique visible ascending index ALTER',
        count($statements) === 4
        && $statements[2] === 'SET SESSION lock_wait_timeout = 5'
        && scmi_flat_statement($statements[3]) === 'ALTER TABLE script_community_publications'
            . ' ADD KEY idx_scriptcommunitypub_publisher_id (publisher_tenant_id, id),'
            . ' ALGORITHM=INPLACE, LOCK=NONE'
        && preg_match('/\bUNIQUE\b/i', $statements[3]) !== 1
        && preg_match('/\bDESC\b/i', $statements[3]) !== 1
        && preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|LOAD)\b/i', implode("\n", $statements)) !== 1
    );

    // Mutate the normalized source so the negative tests are equally meaningful on CRLF checkouts.
    $shapeMutations = [
        'index name' => str_replace('idx_scriptcommunitypub_publisher_id', 'idx_wrong', $normalized),
        'table' => str_replace('script_community_publications', 'script_community_withdrawals', $normalized),
        'column order' => str_replace('(publisher_tenant_id, id)', '(id, publisher_tenant_id)', $normalized),
        'unique' => str_replace('ADD KEY', 'ADD UNIQUE KEY', $normalized),
        'descending' => str_replace('(publisher_tenant_id, id)', '(publisher_tenant_id DESC, id)', $normalized),
        'prefix' => str_replace('(publisher_tenant_id, id)', '(publisher_tenant_id(2), id)', $normalized),
        'metadata lock timeout missing' => str_replace("SET SESSION lock_wait_timeout = 5;\n", '', $normalized),
        'metadata lock timeout widened' => str_replace('lock_wait_timeout = 5', 'lock_wait_timeout = 31536000', $normalized),
        'algorithm' => str_replace(",\n  ALGORITHM=INPLACE", '', $normalized),
        'lock' => str_replace(",\n  LOCK=NONE", '', $normalized),
        'if not exists' => str_replace('ADD KEY', 'ADD KEY IF NOT EXISTS', $normalized),
        'data DML' => $normalized . "\nDELETE FROM script_community_publications;\n",
        'extra DDL' => $normalized . "\nALTER TABLE script_community_publications DROP KEY uq_scriptcommunitypub_identity;\n",
    ];
    $allMutationsRefused = true;
    $acceptedMutations = [];
    foreach ($shapeMutations as $name => $mutated) {
        $mutatedStatements = scmi_split_statements(scmi_exec_section($mutated));
        $refused = $mutated !== $normalized
            && !scmi_payload_shape_ok($mutatedStatements)
            && scmi_payload_errors($mutated) !== [];
        if (!$refused) $acceptedMutations[] = $name;
        $allMutationsRefused = $allMutationsRefused && $refused;
    }
    $test('wrong target, order, uniqueness, direction, prefix, lock bound, online clauses, extra DML and extra DDL all refuse',
        $allMutationsRefused,
        $acceptedMutations === [] ? null : implode(', ', $acceptedMutations)
    );

    $byteMutation = substr_replace($normalized, 'X', 1, 1);
    $test('any full-payload byte mutation is rejected by immutable hashes',
        $byteMutation !== $normalized
        && str_contains(implode('; ', scmi_payload_errors($byteMutation)), 'full payload hash mismatch')
    );
}

$schema = 'synthetic';
$scripts = scfm_expected_final_scripts_schema($schema);
$tenants = scfm_expected_tenants_anchor();
$foundationPublications = scfm_expected_publications_schema($schema);
$indexedPublications = scmi_expected_publications_schema($schema);
$withdrawals = scfm_expected_withdrawals_schema($schema);

$test('target index fixture is full-width ascending visible nonunique BTREE with no expressions',
    scmi_expected_index() === scp_index(['publisher_tenant_id', 'id'], false)
    && $indexedPublications['indexes'][MP_SCMI_INDEX] === [
        'columns' => [
            ['name' => 'publisher_tenant_id', 'sub_part' => null, 'order' => 'A', 'expression' => null],
            ['name' => 'id', 'sub_part' => null, 'order' => 'A', 'expression' => null],
        ],
        'unique' => false,
        'type' => 'BTREE',
        'visible' => true,
        'comment' => '',
        'index_comment' => '',
    ]
);

$i0 = scmi_classify_state($scripts, $foundationPublications, $withdrawals, 23, $schema, $tenants);
$test('I0 is only the exact populated foundation with the Mine index absent',
    $i0['recovery_state'] === 'I0'
    && $i0['foundation_schema_ok'] === true
    && $i0['schema_ok'] === false
    && $i0['index_exists'] === false
    && $i0['drift'] === false
    && $i0['row_count'] === 23
    && $i0['row_count_is_publication_row_count'] === true
    && $i0['partial_create_ok'] === false
);

$i1 = scmi_classify_state($scripts, $indexedPublications, $withdrawals, 23, $schema, $tenants);
$test('I1 is only the exact populated foundation plus the exact Mine index',
    $i1['recovery_state'] === 'I1'
    && $i1['foundation_schema_ok'] === true
    && $i1['schema_ok'] === true
    && $i1['index_exists'] === true
    && $i1['index_ok'] === true
    && $i1['drift'] === false
    && $i1['row_count'] === 23
    && $i1['mismatches'] === []
);

$targetVariants = [];
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['unique'] = true;
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['visible'] = false;
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['columns'] = array_reverse($variant['indexes'][MP_SCMI_INDEX]['columns']);
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['columns'][1]['order'] = 'D';
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['columns'][0]['sub_part'] = 2;
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['columns'][0]['name'] = null;
$variant['indexes'][MP_SCMI_INDEX]['columns'][0]['expression'] = 'publisher_tenant_id + 0';
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['type'] = 'HASH';
$targetVariants[] = $variant;
$variant = $indexedPublications;
$variant['indexes'][MP_SCMI_INDEX]['index_comment'] = 'surprise';
$targetVariants[] = $variant;

$allTargetDriftRefused = true;
foreach ($targetVariants as $variant) {
    $state = scmi_classify_state($scripts, $variant, $withdrawals, 23, $schema, $tenants);
    $allTargetDriftRefused = $allTargetDriftRefused
        && $state['recovery_state'] === 'DRIFT'
        && $state['foundation_schema_ok'] === true
        && $state['index_exists'] === true
        && $state['index_ok'] === false
        && str_contains(implode('; ', $state['mismatches']), 'definition mismatch');
}
$test('unique, invisible, reordered, descending, prefixed, functional, non-BTREE and commented targets drift',
    $allTargetDriftRefused
);

$extraIndex = $foundationPublications;
$extraIndex['indexes']['idx_scriptcommunitypub_name'] = scp_index(['name'], false);
$extraState = scmi_classify_state($scripts, $extraIndex, $withdrawals, 23, $schema, $tenants);
$test('an unrelated additive publication index is predecessor-foundation drift',
    $extraState['recovery_state'] === 'DRIFT'
    && $extraState['foundation_schema_ok'] === false
    && str_contains(implode('; ', $extraState['mismatches']), 'indexes mismatch')
);

$caseVariant = $foundationPublications;
$caseVariant['indexes']['IDX_SCRIPTCOMMUNITYPUB_PUBLISHER_ID'] = scmi_expected_index();
$caseState = scmi_classify_state($scripts, $caseVariant, $withdrawals, 23, $schema, $tenants);
$test('a case-variant lookalike index is drift, not I0 or I1',
    $caseState['recovery_state'] === 'DRIFT'
    && $caseState['index_exists'] === false
    && $caseState['foundation_schema_ok'] === false
);

$badScripts = $scripts;
$badScripts['checks']['ck_scripts_catalog_provenance'] = scfm_normalize_expression('catalog_key IS NULL');
$badWithdrawals = $withdrawals;
$badWithdrawals['triggers']['trg_withdrawal_rewrite'] = [
    'name' => 'trg_withdrawal_rewrite',
    'action' => 'ROW',
    'timing' => 'BEFORE',
    'event' => 'INSERT',
    'statement' => 'SET NEW.reason = NEW.reason',
];
$badTenants = $tenants;
$badTenants['meta']['engine'] = 'myisam';
$test('scripts, withdrawals, and tenant-anchor predecessor drift all fail closed',
    scmi_classify_state($badScripts, $foundationPublications, $withdrawals, 0, $schema, $tenants)['recovery_state']
        === 'DRIFT'
    && scmi_classify_state($scripts, $foundationPublications, $badWithdrawals, 0, $schema, $tenants)['recovery_state']
        === 'DRIFT'
    && scmi_classify_state($scripts, $foundationPublications, $withdrawals, 0, $schema, $badTenants)['recovery_state']
        === 'DRIFT'
);

$missing = scfm_absent_signature();
$missingState = scmi_classify_state($scripts, $missing, $withdrawals, 0, $schema, $tenants);
$test('a missing publications table is drift and never a fresh state',
    $missingState['recovery_state'] === 'DRIFT'
    && $missingState['table_exists'] === false
    && $missingState['partial_create_ok'] === false
);

$manifest = [
    'kind' => 'milepost-migration-package',
    'schemaVersion' => '1.0.0',
    'migrationId' => MP_SCMI_MIGRATION_ID,
    'targetSha' => str_repeat('a', 40),
    'repoPath' => MP_SCMI_MIGRATION_REPO_PATH,
    'fileName' => basename(MP_SCMI_MIGRATION_REPO_PATH),
    'fullSha256' => MP_SCMI_MIGRATION_FULL_SHA256,
    'execSha256' => MP_SCMI_MIGRATION_EXEC_SHA256,
    'mode' => MP_SCMI_MIGRATION_MODE,
    'sizeBytes' => MP_SCMI_MIGRATION_SIZE_BYTES,
];
$badManifestValue = $manifest;
$badManifestValue['targetSha'] = str_repeat('A', 40);
$badManifestOrder = $manifest;
$value = $badManifestOrder['kind'];
unset($badManifestOrder['kind']);
$badManifestOrder['kind'] = $value;
$extraManifestKey = $manifest;
$extraManifestKey['unexpected'] = true;
$test('manifest accepts only the exact ordered metadata and lowercase 40-hex target SHA',
    scmi_manifest_errors($manifest) === []
    && scmi_manifest_errors($badManifestValue) !== []
    && scmi_manifest_errors($badManifestOrder) !== []
    && scmi_manifest_errors($extraManifestKey) !== []
);

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
