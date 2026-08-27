<?php
/** DB-free contract proof for the protected managed-customer migration verifier and state machine. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../managed_customer_outbox_migration_contract.php';
define('MP_MCO_APPLIER_LIBRARY_ONLY', true);
require_once __DIR__ . '/../apply_managed_customer_outbox_migration.php';

$passes = 0;
$failures = 0;
function mco_test(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$migrationPath = __DIR__ . '/../../../portal/db/migrations/2026-08-26_managed_customer_outbox.sql';
$migration = file_get_contents($migrationPath);
mco_test(is_string($migration), 'pinned migration is readable');
if (!is_string($migration)) { echo "\n$passes passed, $failures failed\n"; exit(1); }

mco_test(MP_MCO_MIGRATION_ID === 'managed_customer_outbox'
    && MP_MCO_MIGRATION_TABLE === 'managed_customer_outbox'
    && MP_MCO_MIGRATION_SIZE_BYTES === 2637
    && MP_MCO_APPLY_CONFIRMATION === 'APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION',
    'identity, size, table, and confirmation pins are closed');
mco_test(mco_payload_errors($migration, true) === [], 'exact migration bytes, hashes, and statement shape pass');
$statements = mco_split_statements(mco_exec_section($migration));
mco_test(count($statements) === 4 && mco_payload_shape_ok($statements), 'payload is S0 session pins, ALTER, then CREATE');
$badStatements = $statements;
$badStatements[2] .= "\nDELETE FROM clients";
mco_test(!mco_payload_shape_ok($badStatements), 'payload shape refuses data mutation');
$badStatements = $statements;
[$badStatements[2], $badStatements[3]] = [$badStatements[3], $badStatements[2]];
mco_test(!mco_payload_shape_ok($badStatements), 'payload shape refuses wrong DDL order');

$clientClause = '(suite_customer_id IS NULL AND suite_customer_version = 0) OR (suite_customer_id IS NOT NULL AND suite_customer_version > 0)';
$mysqlClientClause = '(((`suite_customer_id` is null) and (`suite_customer_version` = 0)) or ((`suite_customer_id` is not null) and (`suite_customer_version` > 0)))';
mco_test(mco_parse_check_clause($clientClause) === mco_parse_check_clause($mysqlClientClause),
    'CHECK parser accepts MySQL wrapping without weakening expression semantics');
$wrongGrouping = 'suite_customer_id IS NULL AND (suite_customer_version = 0 OR suite_customer_id IS NOT NULL) AND suite_customer_version > 0';
mco_test(mco_parse_check_clause($clientClause) !== mco_parse_check_clause($wrongGrouping),
    'CHECK parser rejects a grouping change with the same predicate words');
mco_test(mco_parse_check_clause('source_version > 0 AND') === null, 'CHECK parser fails closed on malformed input');

mco_test(mco_grants_prove_schema_trigger([
    "GRANT SELECT, INSERT, UPDATE, TRIGGER ON `fixture_db`.* TO `milepost`@`%`",
], 'fixture_db'), 'schema-level TRIGGER grant proves complete trigger visibility');
mco_test(mco_grants_prove_schema_trigger([
    "GRANT ALL PRIVILEGES ON *.* TO `milepost`@`%`",
], 'fixture_db'), 'global ALL PRIVILEGES proves trigger visibility');
mco_test(!mco_grants_prove_schema_trigger([
    "GRANT SELECT, INSERT, UPDATE ON `fixture_db`.* TO `milepost`@`%`",
], 'fixture_db'), 'ordinary DML grants do not prove trigger visibility');
mco_test(!mco_grants_prove_schema_trigger([
    "GRANT TRIGGER ON `other_db`.* TO `milepost`@`%`",
], 'fixture_db'), 'another schema trigger grant does not prove target visibility');
mco_test(!mco_grants_prove_schema_trigger([
    "GRANT ALL PRIVILEGES ON *.* TO `milepost`@`%`",
    "REVOKE TRIGGER ON `fixture_db`.* FROM `milepost`@`%`",
], 'fixture_db'), 'an explicit target-schema trigger revoke fails closed');

$outbox = mco_expected_outbox_signature('fixture_db');
mco_test(mco_outbox_signature_mismatches($outbox, 'fixture_db') === [], 'exact full outbox signature passes');
mco_test(
    $outbox['foreign_keys']['fk_managed_customer_outbox_tenant']['update_rule'] === 'NO ACTION'
        && $outbox['foreign_keys']['fk_managed_customer_outbox_tenant']['delete_rule'] === 'RESTRICT',
    'outbox foreign key pins MySQL default update metadata and restrictive deletion'
);
$mutated = $outbox;
$mutated['columns']['max_attempts']['default'] = '9';
mco_test(mco_outbox_signature_mismatches($mutated, 'fixture_db') === ['outbox columns mismatch'],
    'outbox verifier detects a retry-limit default drift');
$mutated = $outbox;
$mutated['indexes']['uq_managed_customer_version']['parts'][1]['column'] = 'event_id';
mco_test(mco_outbox_signature_mismatches($mutated, 'fixture_db') === ['outbox indexes mismatch'],
    'outbox verifier detects an idempotency-index drift');
$mutated = $outbox;
$mutated['indexes']['ix_managed_customer_due']['visible'] = false;
mco_test(mco_outbox_signature_mismatches($mutated, 'fixture_db') === ['outbox indexes mismatch'],
    'outbox verifier detects an invisible dispatch-due index');
$mutated = $outbox;
$mutated['foreign_keys']['fk_managed_customer_outbox_tenant']['referenced_table'] = 'clients';
mco_test(mco_outbox_signature_mismatches($mutated, 'fixture_db') === ['outbox foreign_keys mismatch'],
    'outbox verifier refuses accidental client ownership');
$mutated = $outbox;
$mutated['checks']['chk_managed_customer_attempts']['clause'] = mco_parse_check_clause('attempts < max_attempts');
mco_test(mco_outbox_signature_mismatches($mutated, 'fixture_db') === ['outbox checks mismatch'],
    'outbox verifier detects retry CHECK drift');
$mutated = $outbox;
$mutated['triggers'][] = 'unexpected_outbox_trigger';
mco_test(mco_outbox_signature_mismatches($mutated, 'fixture_db') === ['outbox triggers mismatch'],
    'outbox verifier rejects any unexpected trigger');

$client = [
    'notes_ordinal' => 4,
    'columns' => [
        'suite_customer_id' => mco_column('char(36)', true, null, '', 'ascii_bin') + ['ordinal' => 5],
        'suite_customer_version' => mco_column('int unsigned', false, '0') + ['ordinal' => 6],
    ],
    'indexes' => ['uq_clients_suite_customer_id' => mco_index(['suite_customer_id'], true)],
    'foreign_keys' => mco_expected_client_foreign_keys('fixture_db'),
    'checks' => mco_expected_client_check(),
    'triggers' => [],
];
mco_test(mco_client_target_mismatches($client, 'fixture_db') === [], 'exact clients identity fragment passes');
mco_test(
    $client['foreign_keys']['fk_clients_tenant']['update_rule'] === 'NO ACTION'
        && $client['foreign_keys']['fk_clients_tenant']['delete_rule'] === 'RESTRICT',
    'client tenant foreign key matches the existing MySQL ownership metadata'
);
$mutated = $client;
$mutated['columns']['suite_customer_id']['collation'] = 'ascii_general_ci';
mco_test(in_array('clients suite_customer_id column mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier detects case-insensitive UUID storage');
$mutated = $client;
$mutated['columns']['suite_customer_version']['ordinal'] = 9;
mco_test(in_array('clients managed-customer column adjacency mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier detects wrong additive column placement');
$mutated = $client;
$mutated['indexes']['unexpected_suite_version'] = mco_index(['suite_customer_version'], false);
mco_test(in_array('clients managed-customer index set mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier rejects an unexpected target index');
$mutated = $client;
$mutated['indexes']['unexpected_suite_expression'] = [
    'unique' => false, 'type' => 'BTREE', 'visible' => true,
    'parts' => [[
        'column' => null, 'expression' => '(lower(`suite_customer_id`))',
        'sub_part' => null, 'order' => 'A',
    ]],
];
mco_test(in_array('clients managed-customer index set mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier rejects a functional index over managed identity');
$mutated = $client;
$mutated['foreign_keys']['fk_extra_managed'] = [
    'columns' => ['suite_customer_id'], 'referenced_schema' => 'fixture_db',
    'referenced_table' => 'other_customers', 'referenced_columns' => ['id'],
    'update_rule' => 'RESTRICT', 'delete_rule' => 'RESTRICT',
];
mco_test(in_array('clients foreign key set mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier rejects an unexpected foreign key on managed identity');
$mutated = $client;
$mutated['foreign_keys']['fk_clients_tenant']['columns'][] = 'suite_customer_version';
$mutated['foreign_keys']['fk_clients_tenant']['referenced_columns'][] = 'id';
mco_test(in_array('clients foreign key set mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier rejects a composite tenant foreign key masquerading under the expected name');
$mutated = $client;
$mutated['triggers'][] = 'unexpected_clients_trigger';
mco_test(in_array('clients trigger set mismatch', mco_client_target_mismatches($mutated, 'fixture_db'), true),
    'clients verifier rejects any unexpected trigger');

$s0 = mco_classify_state(true, true, false, false, false, 0, 0);
$s1 = mco_classify_state(true, false, true, false, false, 0, 0);
$s2 = mco_classify_state(true, false, true, true, true, 0, 0);
$s2Populated = mco_classify_state(true, false, true, true, true, 3, 5);
mco_test($s0['recovery_state'] === 'S0' && !$s0['schema_ok'] && !$s0['partial_create_ok'] && !$s0['drift'],
    'S0 is exact pristine prerequisites');
mco_test($s1['recovery_state'] === 'S1' && !$s1['schema_ok'] && $s1['partial_create_ok'] && !$s1['drift'],
    'S1 is the only exact empty resumable ALTER prefix');
mco_test($s2['recovery_state'] === 'S2' && $s2['schema_ok'] && !$s2['partial_create_ok'] && !$s2['drift'],
    'S2 is the exact empty post-state');
mco_test($s2Populated['recovery_state'] === 'S2' && $s2Populated['row_count'] === 8 && !$s2Populated['drift'],
    'receipted S2 may later contain adopted clients and durable events');
mco_test(mco_classify_state(true, true, false, true, true, 0, 0)['recovery_state'] === 'DRIFT',
    'outbox before the clients ALTER is non-resumable drift');
mco_test(mco_classify_state(true, false, true, false, false, 1, 0)['recovery_state'] === 'DRIFT',
    'a populated S1 prefix is non-resumable drift');
mco_test(mco_classify_state(true, false, true, true, false, 0, 0)['recovery_state'] === 'DRIFT',
    'malformed outbox is drift');
mco_test(mco_classify_state(false, true, false, false, false, 0, 0)['recovery_state'] === 'DRIFT',
    'incompatible prerequisites are drift');

$target = str_repeat('a', 40);
$manifest = [
    'kind' => 'milepost-migration-package',
    'schemaVersion' => '1.0.0',
    'migrationId' => MP_MCO_MIGRATION_ID,
    'targetSha' => $target,
    'repoPath' => MP_MCO_MIGRATION_REPO_PATH,
    'fileName' => basename(MP_MCO_MIGRATION_REPO_PATH),
    'fullSha256' => MP_MCO_MIGRATION_FULL_SHA256,
    'execSha256' => MP_MCO_MIGRATION_EXEC_SHA256,
    'mode' => MP_MCO_MIGRATION_MODE,
    'sizeBytes' => MP_MCO_MIGRATION_SIZE_BYTES,
];
$manifestPath = tempnam(sys_get_temp_dir(), 'mco-manifest-');
$manifestOk = is_string($manifestPath)
    && file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_SLASHES)) !== false
    && mco_applier_validate_manifest($manifestPath) === $target;
if (is_string($manifestPath)) @unlink($manifestPath);
mco_test($manifestOk, 'closed package manifest validates only the pinned identity and exact target');

$applier = file_get_contents(__DIR__ . '/../apply_managed_customer_outbox_migration.php');
mco_test(is_string($applier)
    && str_contains($applier, 'mco_migration_lock($pdo)')
    && str_contains($applier, 'mco_payload_errors($sql, true)')
    && str_contains($applier, 'mco_apply_statements($pdo, (string)$db[\'name\'], $statements)'),
    'applier wires exact payload validation, advisory lock, and guarded state transition');
mco_test(is_string($applier) && !str_contains($applier, "'password="),
    'applier source does not embed or print a credential option key');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
