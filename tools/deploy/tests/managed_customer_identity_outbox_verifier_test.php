<?php
/** DB-free checksum, payload, schema-shape, manifest, and applier contract tests. */
declare(strict_types=1);

require_once __DIR__ . '/../managed_customer_identity_outbox_migration_contract.php';

$passes = 0;
$failures = 0;
function mcio_verify(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$root = dirname(__DIR__, 3);
$path = $root . '/' . MP_MCIO_MIGRATION_REPO_PATH;
$sql = (string)file_get_contents($path);
mcio_verify(strlen($sql) === MP_MCIO_MIGRATION_SIZE_BYTES
    && hash_equals(MP_MCIO_MIGRATION_FULL_SHA256, hash('sha256', $sql))
    && hash_equals(MP_MCIO_MIGRATION_EXEC_SHA256, hash('sha256', mcio_exec_section($sql)))
    && mcio_payload_errors($sql, true) === [],
    'migration size, full hash, executable hash, and closed statement shape are pinned');

$statements = mcio_split_statements(mcio_exec_section($sql));
mcio_verify(count($statements) === 9 && mcio_payload_shape_ok($statements),
    'payload has two session pins, two ordered tables, and five trigger guards');
mcio_verify(str_contains($statements[6], 'DECLARE previous_version INT UNSIGNED;')
    && str_contains($statements[6], 'END IF;')
    && str_ends_with($statements[6], 'END'),
    'trigger-aware splitter preserves the complete guarded insert body as one statement');

$renamed = str_replace('managed_customer_identity_outbox', 'managed_customer_outbox', $sql);
$backfill = $sql . "\nINSERT INTO managed_customer_identity_bindings SELECT * FROM clients;\n";
mcio_verify(mcio_payload_errors($renamed, true) !== []
    && mcio_payload_errors($backfill, true) !== [],
    'renamed or backfilled payload bytes are refused');

mcio_verify(array_keys(mcio_expected_binding_columns()) === [
    'tenant_id','suite_customer_id','identity_tenant_slug','weekly_report_email',
    'owner_invite_email','owner_role','created_at',
] && array_keys(mcio_expected_outbox_columns()) === [
    'id','tenant_id','suite_customer_id','event_id','source_version','status','payload_json',
    'attempts','max_attempts','error_code','http_status','next_attempt_at','delivered_at',
    'dead_lettered_at','created_at',
], 'protected contract pins every ordered column in both tables');
mcio_verify(mcio_expected_binding_indexes() === [
    'PRIMARY'=>wfo_index(['tenant_id','suite_customer_id'],true),
    'uq_mci_binding_customer'=>wfo_index(['suite_customer_id'],true),
    'uq_mci_binding_slug'=>wfo_index(['identity_tenant_slug'],true),
] && mcio_expected_outbox_indexes() === [
    'PRIMARY'=>wfo_index(['id'],true),
    'ix_mci_outbox_due'=>wfo_index(['tenant_id','delivered_at','dead_lettered_at','next_attempt_at','id'],false),
    'uq_mci_outbox_event'=>wfo_index(['event_id'],true),
    'uq_mci_outbox_version'=>wfo_index(['tenant_id','suite_customer_id','source_version'],true),
], 'global identity uniqueness, ordered versions, and tenant due-order indexes are exact');

$bindingChecks = mcio_expected_binding_checks();
$outboxChecks = mcio_expected_outbox_checks();
$allChecksParse = true;
foreach ($bindingChecks + $outboxChecks as $normalized) {
    if (str_starts_with($normalized, '!invalid-check:')) $allChecksParse = false;
}
mcio_verify($allChecksParse
    && array_keys($bindingChecks) === [
        'chk_mci_binding_customer_uuid','chk_mci_binding_slug','chk_mci_binding_report_email',
        'chk_mci_binding_invite_email','chk_mci_binding_owner_role',
    ] && array_keys($outboxChecks) === [
        'chk_mci_outbox_customer_uuid','chk_mci_outbox_event_uuid','chk_mci_outbox_version',
        'chk_mci_outbox_attempts','chk_mci_outbox_http_status',
        'chk_mci_outbox_delivery_terminal','chk_mci_outbox_error_code','chk_mci_outbox_payload',
    ], 'master UUID, permanent slug, canonical contacts, role, delivery, and queue checks are exact');

$mysqlEscapedEmailCheck = <<<'SQL'
regexp_like(`weekly_report_email`,_utf8mb4\'^[a-z0-9.!#$%&\\\'*+/=?^_{}|~-]+@[a-z0-9.-]+[.][a-z0-9-]+$\')
SQL;
mcio_verify(
    hash_equals(
        $bindingChecks['chk_mci_binding_report_email'],
        wfo_normalize_check($mysqlEscapedEmailCheck),
    )
    && !hash_equals(
        $bindingChecks['chk_mci_binding_report_email'],
        wfo_normalize_check(str_replace('[a-z0-9-]+$', '[a-z0-9-]{2,}$', $mysqlEscapedEmailCheck)),
    ),
    'MySQL backslash-escaped apostrophe parses without weakening the email CHECK',
);

$bindingTriggers = [];
$outboxTriggers = [];
foreach ($statements as $statement) {
    $definition = mcio_trigger_definition_from_create_statement($statement);
    if ($definition === null) continue;
    $signature = [
        'timing'=>$definition['timing'],
        'event'=>$definition['event'],
        'statement'=>$definition['statement'],
    ];
    if ($definition['table'] === MP_MCIO_BINDING_TABLE) {
        $bindingTriggers[$definition['name']] = $signature;
    } elseif ($definition['table'] === MP_MCIO_OUTBOX_TABLE) {
        $outboxTriggers[$definition['name']] = $signature;
    }
}
ksort($bindingTriggers);
ksort($outboxTriggers);
$invertedLengthGuard = $outboxTriggers;
$invertedLengthGuard['trg_mci_outbox_insert_guard']['statement'] = str_replace(
    'CHAR_LENGTH(payload_display_name) > 128',
    'CHAR_LENGTH(payload_display_name) < 128',
    $invertedLengthGuard['trg_mci_outbox_insert_guard']['statement']
);
$weakenedImmutability = $outboxTriggers;
$weakenedImmutability['trg_mci_outbox_business_immutable']['statement'] = str_replace(
    'OLD.id',
    'NEW.id',
    $weakenedImmutability['trg_mci_outbox_business_immutable']['statement']
);
$changedLiteralCase = $outboxTriggers;
$changedLiteralCase['trg_mci_outbox_insert_guard']['statement'] = str_replace(
    "'8west'",
    "'8WEST'",
    $changedLiteralCase['trg_mci_outbox_insert_guard']['statement']
);
$changedLiteralBacktick = $outboxTriggers;
$changedLiteralBacktick['trg_mci_outbox_insert_guard']['statement'] = str_replace(
    "'8west'",
    "'8`west'",
    $changedLiteralBacktick['trg_mci_outbox_insert_guard']['statement']
);
$changedTableCase = $outboxTriggers;
$changedTableCase['trg_mci_outbox_insert_guard']['statement'] = str_replace(
    MP_MCIO_BINDING_TABLE,
    strtoupper(MP_MCIO_BINDING_TABLE),
    $changedTableCase['trg_mci_outbox_insert_guard']['statement']
);
mcio_verify(mcio_trigger_mismatches($bindingTriggers, MP_MCIO_BINDING_TABLE) === []
    && mcio_trigger_mismatches($outboxTriggers, MP_MCIO_OUTBOX_TABLE) === []
    && mcio_trigger_mismatches(array_slice($outboxTriggers, 1, null, true), MP_MCIO_OUTBOX_TABLE) !== []
    && $invertedLengthGuard !== $outboxTriggers
    && mcio_trigger_mismatches($invertedLengthGuard, MP_MCIO_OUTBOX_TABLE) !== []
    && $weakenedImmutability !== $outboxTriggers
    && mcio_trigger_mismatches($weakenedImmutability, MP_MCIO_OUTBOX_TABLE) !== []
    && $changedLiteralCase !== $outboxTriggers
    && mcio_trigger_mismatches($changedLiteralCase, MP_MCIO_OUTBOX_TABLE) !== []
    && $changedLiteralBacktick !== $outboxTriggers
    && mcio_trigger_mismatches($changedLiteralBacktick, MP_MCIO_OUTBOX_TABLE) !== []
    && $changedTableCase !== $outboxTriggers
    && mcio_trigger_mismatches($changedTableCase, MP_MCIO_OUTBOX_TABLE) !== []
    && mcio_trigger_definition_from_create_statement('new.id old.id business event is immutable') === null,
    'trigger verifier requires exact semantic bodies, literal bytes, and real CREATE statements');
mcio_verify(mcio_expected_trigger_owners() === [
    'trg_mci_binding_no_delete'=>MP_MCIO_BINDING_TABLE,
    'trg_mci_binding_no_update'=>MP_MCIO_BINDING_TABLE,
    'trg_mci_outbox_business_immutable'=>MP_MCIO_OUTBOX_TABLE,
    'trg_mci_outbox_insert_guard'=>MP_MCIO_OUTBOX_TABLE,
    'trg_mci_outbox_no_delete'=>MP_MCIO_OUTBOX_TABLE,
], 'all five schema-wide reserved trigger names have one exact owner');

$manifest = [
    'kind'=>'milepost-migration-package',
    'schemaVersion'=>'1.0.0',
    'migrationId'=>MP_MCIO_MIGRATION_ID,
    'targetSha'=>str_repeat('a', 40),
    'repoPath'=>MP_MCIO_MIGRATION_REPO_PATH,
    'fileName'=>basename(MP_MCIO_MIGRATION_REPO_PATH),
    'fullSha256'=>MP_MCIO_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_MCIO_MIGRATION_EXEC_SHA256,
    'mode'=>MP_MCIO_MIGRATION_MODE,
    'sizeBytes'=>MP_MCIO_MIGRATION_SIZE_BYTES,
];
mcio_verify(mcio_manifest_errors($manifest) === [], 'exact closed migration manifest is accepted');
$manifest['migrationId'] = 'managed_customer_outbox';
mcio_verify(mcio_manifest_errors($manifest) !== [], 'Safeharbor v1 outbox identity cannot reuse this manifest');

$contract = (string)file_get_contents($root . '/tools/deploy/managed_customer_identity_outbox_migration_contract.php');
$applier = (string)file_get_contents($root . '/tools/deploy/apply_managed_customer_identity_outbox_migration.php');
mcio_verify(str_contains($contract, "\$state === 'S0'")
    && str_contains($contract, "\$state === 'S1'")
    && str_contains($contract, "\$state === 'S2'")
    && str_contains($contract, 'post-binding S1 checkpoint verification failed')
    && str_contains($contract, 'post-apply exact empty S2 verification failed')
    && str_contains($contract, 'GET_LOCK(?,0)'),
    'contract closes pristine, binding-only, final, drift, checkpoint, and lock states');
mcio_verify(str_contains($applier, 'mcio_payload_errors($sql, true)')
    && str_contains($applier, 'mcio_migration_lock($pdo)')
    && !preg_match('/(?:echo|fwrite)[^\n]*(?:pass|dsn)/i', $applier),
    'applier requires exact bytes, a dedicated lock, and never prints credentials');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
