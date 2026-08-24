<?php
/** Pure verifier tests for the protected Script Community foundation migration contract. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/script_community_foundation_migration_contract.php';

if (defined('MP_SCFM_VERIFIER_LIBRARY_ONLY')) return;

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
    MP_SCFM_MIGRATION_ID === 'script_community_foundation'
    && MP_SCFM_MIGRATION_REPO_PATH === 'portal/db/migrations/2026-08-21_script_community_foundation.sql'
    && MP_SCFM_MIGRATION_START_MARKER === 'SET NAMES utf8mb4;'
    && MP_SCFM_MIGRATION_LOCK === 'milepost:migration:script_community_foundation'
    && MP_SCFM_APPLY_CONFIRMATION === 'APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION'
    && MP_SCFM_TOOL_SYNC_CONFIRMATION_PREFIX === 'SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR '
);

$test('immutable merged payload pins and 64 KiB ceiling are exact',
    MP_SCFM_MIGRATION_FULL_SHA256 === '5b7aa32a969394b3cd9657d3e7caaa8361a0b8aadaa3111008f0dd39fbcea548'
    && MP_SCFM_MIGRATION_EXEC_SHA256 === 'eed7f84f23e0f3b97bbff6042e65ecf28d4a8edfbf9a5457856b44117b909906'
    && MP_SCFM_MIGRATION_MODE === '100644'
    && MP_SCFM_MIGRATION_SIZE_BYTES === 6952
    && MP_SCFM_MIGRATION_MAX_BYTES === 65536
);

$privilegeRefused = false;
try { scfm_require_trigger_privilege_proof(false); }
catch (RuntimeException $e) {
    $privilegeRefused = $e->getMessage() === 'effective schema TRIGGER privilege is not proven';
}
$test('effective SHOW GRANTS proof honors active-role grants and target-schema partial revokes',
    scfm_grants_prove_schema_trigger([
        "GRANT TRIGGER ON `synthetic`.* TO `operator`@`%`",
    ], 'synthetic')
    && scfm_grants_prove_schema_trigger([
        "GRANT ALL PRIVILEGES ON *.* TO `root`@`%` WITH GRANT OPTION",
    ], 'synthetic')
    && !scfm_grants_prove_schema_trigger([
        "GRANT SELECT ON `synthetic`.* TO `reader`@`%`",
        "GRANT TRIGGER ON `different_schema`.* TO `reader`@`%`",
    ], 'synthetic')
    && !scfm_grants_prove_schema_trigger([
        "GRANT TRIGGER ON `Synthetic`.* TO `operator`@`%`",
    ], 'synthetic')
    && scfm_grants_prove_schema_trigger([
        "GRANT USAGE ON *.* TO `operator`@`%`",
        "GRANT `trigger_role`@`%` TO `operator`@`%`",
        "GRANT TRIGGER ON `synthetic`.* TO `trigger_role`@`%`",
    ], 'synthetic')
    && !scfm_grants_prove_schema_trigger([
        "GRANT ALL PRIVILEGES ON *.* TO `operator`@`%`",
        "REVOKE TRIGGER ON `synthetic`.* FROM `operator`@`%`",
    ], 'synthetic')
    && !scfm_grants_prove_schema_trigger([
        "GRANT ALL PRIVILEGES ON *.* TO `operator`@`%`",
        "REVOKE ALL PRIVILEGES ON `synthetic`.* FROM `operator`@`%`",
    ], 'synthetic')
    && $privilegeRefused
);

$path = scfm_repo_root() . '/' . MP_SCFM_MIGRATION_REPO_PATH;
$sql = is_file($path) ? file_get_contents($path) : false;
$test('migration is readable', is_string($sql));
if (is_string($sql)) {
    $payloadErrors = scfm_payload_errors($sql);
    $normalized = scfm_normalize_sql($sql);
    $statements = scfm_split_statements(scfm_exec_section($normalized));
    $test('payload bytes, statement order, dark schema, and no-DML contract are exact',
        $payloadErrors === [] && scfm_payload_shape_ok($statements),
        $payloadErrors === [] ? null : implode('; ', $payloadErrors)
    );
    $markerPrefix = substr(
        $normalized,
        0,
        (int)strpos($normalized, MP_SCFM_MIGRATION_START_MARKER)
    );
    $markerCharacters = preg_match_all('/./us', $markerPrefix, $unused);
    $test('normalized checkout bytes and executable marker offset match the merged blob',
        strlen($normalized) === MP_SCFM_MIGRATION_SIZE_BYTES
        && $markerCharacters === 766
    );
    $verbs = array_map(
        static fn(string $statement): string => strtoupper((string)strtok($statement, " \r\n\t")),
        $statements
    );
    $test('payload is exactly two session statements, two ordered CREATEs, and one ALTER',
        count($statements) === 5
        && $verbs === ['SET', 'SET', 'CREATE', 'CREATE', 'ALTER']
    );
    $mutated = str_replace('OCTET_LENGTH(body) BETWEEN 1 AND 262144',
        'OCTET_LENGTH(body) BETWEEN 1 AND 262145', $sql);
    $test('a body-cap mutation is rejected by frozen payload pins and required shape',
        $mutated !== $sql && scfm_payload_errors($mutated) !== []
    );
}

$schema = 'synthetic';
$tenants = scfm_expected_tenants_anchor();
$preScripts = scfm_expected_pre_scripts_schema($schema);
$finalScripts = scfm_expected_final_scripts_schema($schema);
$publications = scfm_expected_publications_schema($schema);
$withdrawals = scfm_expected_withdrawals_schema($schema);
$absent = scfm_absent_signature();
$empty = ['publications' => 0, 'withdrawals' => 0, 'community_scripts' => 0, 'reserved_prefix' => 0];

$test('canonical publication and withdrawal schemas are exact self-fixtures',
    scfm_exact_table_mismatches(MP_SCFM_PUBLICATIONS_TABLE, $publications, $publications) === []
    && scfm_exact_table_mismatches(MP_SCFM_WITHDRAWALS_TABLE, $withdrawals, $withdrawals) === []
    && $publications['triggers'] === []
    && $withdrawals['triggers'] === []
);
$triggerFixture = [
    'name' => 'trg_scriptcommunity_rogue',
    'action' => 'ROW',
    'timing' => 'BEFORE',
    'event' => 'INSERT',
    'statement' => 'SET NEW.description = NEW.description',
];
$triggeredPublications = $publications;
$triggeredPublications['triggers'][$triggerFixture['name']] = $triggerFixture;
$triggeredWithdrawals = $withdrawals;
$triggeredWithdrawals['triggers'][$triggerFixture['name']] = $triggerFixture;
$triggeredS1 = scfm_classify_state(
    $preScripts, $triggeredPublications, $absent, $empty, $schema, $tenants
);
$test('any trigger on either immutable community table is exact-schema drift',
    scfm_exact_table_mismatches(
        MP_SCFM_PUBLICATIONS_TABLE, $triggeredPublications, $publications
    ) !== []
    && scfm_exact_table_mismatches(
        MP_SCFM_WITHDRAWALS_TABLE, $triggeredWithdrawals, $withdrawals
    ) !== []
    && $triggeredS1['recovery_state'] === 'DRIFT'
    && $triggeredS1['partial_create_ok'] === false
);
$test('canonical pre-community and final scripts signatures are mutually exclusive',
    scfm_pre_scripts_mismatches($preScripts, $schema) === []
    && scfm_final_scripts_mismatches($finalScripts, $schema) === []
    && scfm_final_scripts_mismatches($preScripts, $schema) !== []
    && scfm_pre_scripts_mismatches($finalScripts, $schema) !== []
);
$test('tenants anchor requires InnoDB INT UNSIGNED auto-increment id as sole primary key',
    scfm_tenants_anchor_mismatches($tenants) === []
);

$s0 = scfm_classify_state($preScripts, $absent, $absent, $empty, $schema, $tenants);
$test('S0 is the sole clean no-object pre-state and reports table_exists false',
    $s0['recovery_state'] === 'S0'
    && $s0['table_exists'] === false
    && $s0['schema_ok'] === false
    && $s0['partial_create_ok'] === false
    && $s0['drift'] === false
    && $s0['row_count'] === 0
);

$preUnexpectedObjects = $preScripts;
$preUnexpectedObjects['columns']['COMMUNITY_Shadow_Tenant_ID'] = scfm_column(
    'int unsigned', true, null
);
$preUnexpectedObjects['ordinals']['COMMUNITY_Shadow_Tenant_ID'] = 20;
$preUnexpectedObjects['indexes']['UQ_COMMUNITY_BODY'] = scp_index(
    ['COMMUNITY_Shadow_Tenant_ID'], true
);
$preUnexpectedObjects['foreign_keys']['FK_SCRIPTS_COMMUNITY_SHADOW'] = scfm_foreign_key(
    ['COMMUNITY_Shadow_Tenant_ID'], $schema, 'tenants', ['id'], 'PRIMARY'
);
$preUnexpectedState = scfm_classify_state(
    $preUnexpectedObjects, $absent, $absent, $empty, $schema, $tenants
);
$preUnexpectedText = implode('; ', $preUnexpectedState['mismatches']);
$test('S0 preflight case-insensitively rejects unexpected community columns indexes and foreign keys',
    $preUnexpectedState['recovery_state'] === 'DRIFT'
    && str_contains($preUnexpectedText, 'unexpected community column COMMUNITY_Shadow_Tenant_ID')
    && str_contains($preUnexpectedText, 'extra unique index UQ_COMMUNITY_BODY is not allowed')
    && str_contains($preUnexpectedText, 'unexpected community index UQ_COMMUNITY_BODY')
    && str_contains($preUnexpectedText, 'extra foreign key FK_SCRIPTS_COMMUNITY_SHADOW is not allowed')
);

$preSemanticExtras = $preScripts;
$preSemanticExtras['indexes']['uq_scripts_global_catalog_key'] = scp_index(['catalog_key'], true);
$preSemanticExtras['foreign_keys']['fk_scripts_catalog_gate'] = scfm_foreign_key(
    ['catalog_key'], $schema, 'script_catalog_gate', ['catalog_key'], 'PRIMARY'
);
$preSemanticState = scfm_classify_state(
    $preSemanticExtras, $absent, $absent, $empty, $schema, $tenants
);
$preSemanticText = implode('; ', $preSemanticState['mismatches']);
$test('S0 rejects generic extra UNIQUE indexes and foreign keys before any CREATE',
    $preSemanticState['recovery_state'] === 'DRIFT'
    && str_contains($preSemanticText, 'extra unique index uq_scripts_global_catalog_key is not allowed')
    && str_contains($preSemanticText, 'extra foreign key fk_scripts_catalog_gate is not allowed')
);

$preNonuniqueIndex = $preScripts;
$preNonuniqueIndex['indexes']['idx_scripts_review_required'] = scp_index(['review_required'], false);
$finalNonuniqueIndex = $finalScripts;
$finalNonuniqueIndex['indexes']['idx_scripts_review_required'] = scp_index(['review_required'], false);
$test('unrelated nonunique scripts indexes remain additive in pre and final states',
    scfm_classify_state(
        $preNonuniqueIndex, $absent, $absent, $empty, $schema, $tenants
    )['recovery_state'] === 'S0'
    && scfm_final_scripts_mismatches($finalNonuniqueIndex, $schema) === []
);

$preGeneratedProvenance = $preScripts;
$preGeneratedProvenance['columns']['body_probe'] = scfm_column('varchar(64)', true, null);
$preGeneratedProvenance['columns']['body_probe']['generation']
    = "JSON_EXTRACT(`body`, '$.x')";
$preFunctionalProvenance = $preScripts;
$preFunctionalProvenance['indexes']['idx_scripts_body_probe'] = scp_index(['body'], false);
$preFunctionalProvenance['indexes']['idx_scripts_body_probe']['columns'][0]['name'] = null;
$preFunctionalProvenance['indexes']['idx_scripts_body_probe']['columns'][0]['expression']
    = "(JSON_EXTRACT(`body`, '$.x'))";
$preGeneratedState = scfm_classify_state(
    $preGeneratedProvenance, $absent, $absent, $empty, $schema, $tenants
);
$preFunctionalState = scfm_classify_state(
    $preFunctionalProvenance, $absent, $absent, $empty, $schema, $tenants
);
$test('preflight rejects every generated column and functional index expression',
    $preGeneratedState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $preGeneratedState['mismatches']),
        'generated column body_probe is not allowed'
    )
    && $preFunctionalState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $preFunctionalState['mismatches']),
        'functional index idx_scripts_body_probe is not allowed'
    )
);

$finalGeneratedProvenance = $finalScripts;
$finalGeneratedProvenance['columns']['body_probe'] = scfm_column('varchar(64)', true, null);
$finalGeneratedProvenance['columns']['body_probe']['generation']
    = "JSON_EXTRACT(`body`, '$.x')";
$finalFunctionalProvenance = $finalScripts;
$finalFunctionalProvenance['indexes']['idx_scripts_body_probe'] = scp_index(['body'], false);
$finalFunctionalProvenance['indexes']['idx_scripts_body_probe']['columns'][0]['name'] = null;
$finalFunctionalProvenance['indexes']['idx_scripts_body_probe']['columns'][0]['expression']
    = "(JSON_EXTRACT(`body`, '$.x'))";
$test('S3 rejects neutral-name generated and functional body expressions',
    str_contains(
        implode('; ', scfm_final_scripts_mismatches($finalGeneratedProvenance, $schema)),
        'generated column body_probe is not allowed'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($finalFunctionalProvenance, $schema)),
        'functional index idx_scripts_body_probe is not allowed'
    )
);

$preRequiredAdditive = $preScripts;
$preRequiredAdditive['columns']['required_marker'] = scfm_column('int', false, null);
$preRequiredState = scfm_classify_state(
    $preRequiredAdditive, $absent, $absent, $empty, $schema, $tenants
);
$finalRequiredAdditive = $finalScripts;
$finalRequiredAdditive['columns']['required_marker'] = scfm_column('int', false, null);
$autoUpdatedAdditive = $finalScripts;
$autoUpdatedAdditive['columns']['touch_marker'] = scfm_column(
    'datetime', true, null, 'on update current_timestamp'
);
$inertAdditive = $finalScripts;
$inertAdditive['columns']['optional_marker'] = scfm_column('int', true, null);
$inertAdditive['columns']['defaulted_marker'] = scfm_column('int', false, 0);
$test('unknown write-blocking columns fail while inert additive columns remain compatible',
    $preRequiredState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $preRequiredState['mismatches']),
        'additive column required_marker requires an omitted value'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($finalRequiredAdditive, $schema)),
        'additive column required_marker requires an omitted value'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($autoUpdatedAdditive, $schema)),
        'additive column touch_marker mutates write semantics'
    )
    && scfm_final_scripts_mismatches($inertAdditive, $schema) === []
);

$badUserForeignKey = $preScripts;
$badUserForeignKey['foreign_keys']['fk_scripts_user']['delete'] = 'CASCADE';
$badUserForeignKeyState = scfm_classify_state(
    $badUserForeignKey, $absent, $absent, $empty, $schema, $tenants
);
$badFinalUserForeignKey = $finalScripts;
$badFinalUserForeignKey['foreign_keys']['fk_scripts_user']['table'] = 'tenants';
$test('legacy scripts user FK is exact in both pre-community and final signatures',
    $badUserForeignKeyState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $badUserForeignKeyState['mismatches']),
        'foreign key fk_scripts_user mismatch'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($badFinalUserForeignKey, $schema)),
        'foreign key fk_scripts_user mismatch'
    )
);

$caseVariantSchema = 'Synthetic';
$preCaseVariantForeignKey = $preScripts;
$preCaseVariantForeignKey['foreign_keys']['fk_scripts_tenant']['schema'] = $caseVariantSchema;
$preCaseVariantForeignKey['foreign_keys']['fk_scripts_tenant']['unique_schema'] = $caseVariantSchema;
$preCaseVariantState = scfm_classify_state(
    $preCaseVariantForeignKey, $absent, $absent, $empty, $schema, $tenants
);
$finalCaseVariantForeignKey = $finalScripts;
$finalCaseVariantForeignKey['foreign_keys']['fk_scripts_community_publication']['schema']
    = $caseVariantSchema;
$finalCaseVariantForeignKey['foreign_keys']['fk_scripts_community_publication']['unique_schema']
    = $caseVariantSchema;
$test('case-variant cross-schema foreign keys fail closed in pre and final states',
    $preCaseVariantState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $preCaseVariantState['mismatches']),
        'foreign key fk_scripts_tenant mismatch'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($finalCaseVariantForeignKey, $schema)),
        'foreign key fk_scripts_community_publication mismatch'
    )
    && scfm_pre_scripts_mismatches(
        scfm_expected_pre_scripts_schema($caseVariantSchema),
        $caseVariantSchema
    ) === []
    && scfm_final_scripts_mismatches(
        scfm_expected_final_scripts_schema($caseVariantSchema),
        $caseVariantSchema
    ) === []
);

$preCommunityCheck = $preScripts;
$preCommunityCheck['checks']['ck_scripts_key_prefix'] = scfm_normalize_expression(
    "LEFT(catalog_key, 1) <> 'c'"
);
$preCommunityCheckState = scfm_classify_state(
    $preCommunityCheck, $absent, $absent, $empty, $schema, $tenants
);
$preCommunityTrigger = $preScripts;
$preCommunityTrigger['triggers']['trg_scripts_body_rewrite'] = [
    'name' => 'trg_scripts_body_rewrite',
    'action' => 'ROW',
    'timing' => 'BEFORE',
    'event' => 'INSERT',
    'statement' => 'SET NEW.body = CONCAT(NEW.body, \' rewrite\')',
];
$preCommunityTriggerState = scfm_classify_state(
    $preCommunityTrigger, $absent, $absent, $empty, $schema, $tenants
);
$test('S0 preflight rejects every extra scripts CHECK and trigger before any table exists',
    $preCommunityCheckState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $preCommunityCheckState['mismatches']),
        'extra check constraint ck_scripts_key_prefix is not allowed'
    )
    && $preCommunityTriggerState['recovery_state'] === 'DRIFT'
    && str_contains(
        implode('; ', $preCommunityTriggerState['mismatches']),
        'scripts trigger trg_scripts_body_rewrite is not allowed'
    )
);

$reserved = $empty;
$reserved['reserved_prefix'] = 17;
$collision = scfm_classify_state($preScripts, $absent, $absent, $reserved, $schema, $tenants);
$test('reserved community prefix collision makes S0 drift before any CREATE',
    $collision['recovery_state'] === 'DRIFT'
    && $collision['table_exists'] === false
    && $collision['drift'] === true
    && $collision['reserved_prefix_row_count'] === 1
    && str_contains(implode('; ', $collision['mismatches']), 'reserved community catalog-key prefix')
);

$s1 = scfm_classify_state($preScripts, $publications, $absent, $empty, $schema, $tenants);
$test('S1 is exact empty publications-only and is resumable with table_exists true',
    $s1['recovery_state'] === 'S1'
    && $s1['table_exists'] === true
    && $s1['partial_create_ok'] === true
    && $s1['drift'] === false
    && $s1['row_count'] === 0
);

$s2 = scfm_classify_state($preScripts, $publications, $withdrawals, $empty, $schema, $tenants);
$test('S2 is exact two-table empty checkpoint and is resumable',
    $s2['recovery_state'] === 'S2'
    && $s2['table_exists'] === true
    && $s2['partial_create_ok'] === true
    && $s2['drift'] === false
    && $s2['row_count'] === 0
);

$s3 = scfm_classify_state($finalScripts, $publications, $withdrawals, $empty, $schema, $tenants);
$test('S3 is exact final schema and never a partial-create retry',
    $s3['recovery_state'] === 'S3'
    && $s3['table_exists'] === true
    && $s3['schema_ok'] === true
    && $s3['partial_create_ok'] === false
    && $s3['drift'] === false
);

$populated = ['publications' => 900, 'withdrawals' => 4, 'community_scripts' => 80, 'reserved_prefix' => 80];
$populatedS3 = scfm_classify_state(
    $finalScripts, $publications, $withdrawals, $populated, $schema, $tenants
);
$test('S3 evidence is bounded to three surface-presence bits and leaks no cardinalities',
    $populatedS3['recovery_state'] === 'S3'
    && $populatedS3['row_count'] === 3
    && $populatedS3['publication_row_count'] === 1
    && $populatedS3['withdrawal_row_count'] === 1
    && $populatedS3['community_script_row_count'] === 1
    && $populatedS3['row_count_is_bounded_surface_presence'] === true
);

$nonemptyS1Counts = $empty;
$nonemptyS1Counts['publications'] = 1;
$nonemptyS1 = scfm_classify_state(
    $preScripts, $publications, $absent, $nonemptyS1Counts, $schema, $tenants
);
$test('nonempty publications-only state is drift and never resumable',
    $nonemptyS1['recovery_state'] === 'DRIFT'
    && $nonemptyS1['partial_create_ok'] === false
    && $nonemptyS1['drift'] === true
);

$wrongOrder = scfm_classify_state($preScripts, $absent, $withdrawals, $empty, $schema, $tenants);
$test('withdrawals-before-publications wrong order fails closed',
    $wrongOrder['recovery_state'] === 'DRIFT'
    && $wrongOrder['partial_create_ok'] === false
    && str_contains(implode('; ', $wrongOrder['mismatches']), 'before publications')
);

$malformedPublications = $publications;
$malformedPublications['indexes']['uq_scriptcommunitypub_key_revision']['unique'] = false;
$malformedS1 = scfm_classify_state(
    $preScripts, $malformedPublications, $absent, $empty, $schema, $tenants
);
$test('same-name malformed publication object fails closed',
    $malformedS1['recovery_state'] === 'DRIFT'
    && str_contains(implode('; ', $malformedS1['mismatches']), 'indexes mismatch')
);

$partialScripts = $preScripts;
$partialScripts['columns']['community_publication_id'] = scfm_column('bigint unsigned', true, null);
$partialScripts['ordinals']['community_publication_id'] = 14;
$partialScripts['ordinals']['body'] = 15;
$partialScriptsState = scfm_classify_state(
    $partialScripts, $publications, $withdrawals, $empty, $schema, $tenants
);
$test('any partial scripts extension is drift and never resumable',
    $partialScriptsState['recovery_state'] === 'DRIFT'
    && $partialScriptsState['column_exists'] === true
    && $partialScriptsState['partial_create_ok'] === false
);

$badTenant = $tenants;
$badTenant['meta']['engine'] = 'myisam';
$badTenant['indexes']['PRIMARY'] = scp_index(['id', 'slug'], true);
$badTenantState = scfm_classify_state(
    $preScripts, $absent, $absent, $empty, $schema, $badTenant
);
$test('tenant engine or non-sole id primary-key drift blocks before first CREATE',
    $badTenantState['recovery_state'] === 'DRIFT'
    && str_contains(implode('; ', $badTenantState['mismatches']), 'tenants engine mismatch')
    && str_contains(implode('; ', $badTenantState['mismatches']), 'sole-id primary key mismatch')
);

$weakenedPublication = $publications;
$weakenedPublication['checks']['ck_scriptcommunitypub_snapshot'] = scfm_normalize_expression(
    'CHAR_LENGTH(name) BETWEEN 1 AND 160'
);
$weakenedPublicationMismatches = scfm_exact_table_mismatches(
    MP_SCFM_PUBLICATIONS_TABLE, $weakenedPublication, $publications
);
$test('weakened publication snapshot CHECK is rejected',
    str_contains(
        implode('; ', $weakenedPublicationMismatches),
        'check constraint ck_scriptcommunitypub_snapshot mismatch'
    )
);

$weakenedFinal = $finalScripts;
$weakenedFinal['checks']['ck_scripts_catalog_provenance'] = scfm_normalize_expression(
    'catalog_key IS NULL OR catalog_key IS NOT NULL'
);
$test('weakened final scripts provenance CHECK is rejected',
    scfm_final_scripts_mismatches($weakenedFinal, $schema) !== []
);

$genericPrefixCheck = $finalScripts;
$genericPrefixCheck['checks']['ck_scripts_key_prefix'] = scfm_normalize_expression(
    "LEFT(catalog_key, 1) <> 'c'"
);
$communityExpressionCheck = $finalScripts;
$communityExpressionCheck['checks']['ck_scripts_import_guard'] = scfm_normalize_expression(
    'community_publication_id IS NULL OR community_publisher_tenant_id IS NOT NULL'
);
$communityNamedCheck = $finalScripts;
$communityNamedCheck['checks']['ck_scripts_community_namespace_guard'] = scfm_normalize_expression(
    'OCTET_LENGTH(body) > 0'
);
$test('only the pinned scripts provenance CHECK is accepted in final state',
    str_contains(
        implode('; ', scfm_final_scripts_mismatches($genericPrefixCheck, $schema)),
        'extra check constraint ck_scripts_key_prefix is not allowed'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($communityExpressionCheck, $schema)),
        'extra check constraint ck_scripts_import_guard is not allowed'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($communityNamedCheck, $schema)),
        'extra check constraint ck_scripts_community_namespace_guard is not allowed'
    )
);

$finalSemanticExtras = $finalScripts;
$finalSemanticExtras['indexes']['uq_scripts_global_catalog_key'] = scp_index(['catalog_key'], true);
$finalSemanticExtras['foreign_keys']['fk_scripts_catalog_gate'] = scfm_foreign_key(
    ['catalog_key'], $schema, 'script_catalog_gate', ['catalog_key'], 'PRIMARY'
);
$finalSemanticText = implode('; ', scfm_final_scripts_mismatches($finalSemanticExtras, $schema));
$test('S3 rejects generic extra UNIQUE indexes and foreign keys',
    str_contains($finalSemanticText, 'extra unique index uq_scripts_global_catalog_key is not allowed')
    && str_contains($finalSemanticText, 'extra foreign key fk_scripts_catalog_gate is not allowed')
);

$genericScriptsTrigger = $finalScripts;
$genericScriptsTrigger['triggers']['trg_scripts_body_rewrite'] = [
    'name' => 'trg_scripts_body_rewrite',
    'action' => 'ROW',
    'timing' => 'BEFORE',
    'event' => 'INSERT',
    'statement' => 'SET NEW.body = CONCAT(NEW.body, \' rewrite\')',
];
$communityStatementTrigger = $finalScripts;
$communityStatementTrigger['triggers']['trg_scripts_import_rewrite'] = [
    'name' => 'trg_scripts_import_rewrite',
    'action' => 'ROW',
    'timing' => 'BEFORE',
    'event' => 'INSERT',
    'statement' => 'SET NEW.body = IF(NEW.community_publication_id IS NULL, NEW.body, \'rewrite\')',
];
$test('any scripts trigger fails closed in both generic and community-rewrite forms',
    str_contains(
        implode('; ', scfm_final_scripts_mismatches($genericScriptsTrigger, $schema)),
        'scripts trigger trg_scripts_body_rewrite is not allowed'
    )
    && str_contains(
        implode('; ', scfm_final_scripts_mismatches($communityStatementTrigger, $schema)),
        'scripts trigger trg_scripts_import_rewrite is not allowed'
    )
);

$mysqlRenderedKey = '((char_length(`catalog_key`) = 42)'
    . ' and (left(`catalog_key`,10) = _utf8mb4\'community_\')'
    . ' and (not(regexp_like(substr(`catalog_key`,11),_utf8mb4\'[^0-9a-f]\'))))';
$test('CHECK canonicalizer accepts MySQL backticks charset introducers functions and REGEXP_LIKE',
    scfm_normalize_expression($mysqlRenderedKey)
        === $publications['checks']['ck_scriptcommunitypub_catalog_key'],
    scfm_normalize_expression($mysqlRenderedKey)
);

$mysqlRenderedSnapshot = "((char_length(`name`) between 1 and 160)"
    . " and (char_length(`platform`) between 1 and 40)"
    . " and (`platform` = `language`)"
    . " and (length(`body`) between 1 and 262144)"
    . " and (((`risk_level` = _utf8mb4'low') and (`review_required` = 0))"
    . " or ((`risk_level` in (_utf8mb4'medium',_utf8mb4'high'))"
    . " and (`review_required` = 1))))";
$test('CHECK canonicalizer accepts MySQL byte-length rendering for the publication snapshot',
    scfm_normalize_expression($mysqlRenderedSnapshot)
        === $publications['checks']['ck_scriptcommunitypub_snapshot'],
    scfm_normalize_expression($mysqlRenderedSnapshot)
);

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
