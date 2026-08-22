<?php
/**
 * Exact payload, schema, and state contract for the Script Community Mine publisher index.
 *
 * This production migration contract is intentionally independent of portal runtime code. It accepts only
 * the exact protected Script Community foundation and adds one dark, nonunique lookup index. Publication,
 * withdrawal, imported-script, approval, schedule, automation, job, and execution rows are never mutated.
 */
declare(strict_types=1);

require_once __DIR__ . '/script_community_foundation_migration_contract.php';

const MP_SCMI_MIGRATION_ID = 'script_community_mine_index';
const MP_SCMI_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-21_script_community_mine_index.sql';
const MP_SCMI_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_SCMI_MIGRATION_FULL_SHA256 = '8c45b1db95e0fa71807f3cb084fe7edd9a6f0983c5fe3ee099f4082d37eb3b9f';
const MP_SCMI_MIGRATION_EXEC_SHA256 = '6da35bf06b80b6ba51fba5b4376b88ce94851187b8f36c01016c7995389cb4e4';
const MP_SCMI_MIGRATION_MODE = '100644';
const MP_SCMI_MIGRATION_SIZE_BYTES = 802;
const MP_SCMI_MIGRATION_MAX_BYTES = 65536;
const MP_SCMI_LOCK_WAIT_SECONDS = 5;
const MP_SCMI_MIGRATION_LOCK = 'milepost:migration:script_community_mine_index';
const MP_SCMI_APPLY_CONFIRMATION = 'APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION';
const MP_SCMI_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR ';
const MP_SCMI_PUBLICATIONS_TABLE = 'script_community_publications';
const MP_SCMI_INDEX = 'idx_scriptcommunitypub_publisher_id';

function scmi_bound_metadata_lock_wait(PDO $pdo): void
{
    $pdo->exec('SET SESSION lock_wait_timeout = ' . MP_SCMI_LOCK_WAIT_SECONDS);
}

function scmi_repo_root(): string
{
    return dirname(__DIR__, 2);
}

function scmi_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function scmi_exec_section(string $sql): string
{
    $sql = scmi_normalize_sql($sql);
    $at = strpos($sql, MP_SCMI_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function scmi_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', scmi_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

function scmi_flat_statement(string $statement): string
{
    return trim((string)(preg_replace('/\s+/', ' ', $statement) ?? ''));
}

/** @param list<string> $statements */
function scmi_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 4) return false;
    return $statements[0] === rtrim(MP_SCMI_MIGRATION_START_MARKER, ';')
        && $statements[1] === "SET time_zone = '+00:00'"
        && $statements[2] === 'SET SESSION lock_wait_timeout = ' . MP_SCMI_LOCK_WAIT_SECONDS
        && scmi_flat_statement($statements[3]) === 'ALTER TABLE script_community_publications'
            . ' ADD KEY idx_scriptcommunitypub_publisher_id (publisher_tenant_id, id),'
            . ' ALGORITHM=INPLACE, LOCK=NONE';
}

/**
 * @return list<string>
 * @param bool $requireExactBytes Production packages use true. Tests may normalize checkout line endings.
 */
function scmi_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = scmi_normalize_sql($sql);
    $hashSource = $requireExactBytes ? $sql : $normalized;
    $markerAt = strpos($hashSource, MP_SCMI_MIGRATION_START_MARKER);
    $exec = $markerAt === false ? '' : substr($hashSource, $markerAt);
    if ($exec === '') return ['executable marker is missing'];

    if ($requireExactBytes && strlen($sql) !== MP_SCMI_MIGRATION_SIZE_BYTES) {
        $errors[] = 'full payload size mismatch';
    }
    if (!hash_equals(MP_SCMI_MIGRATION_FULL_SHA256, hash('sha256', $hashSource))) {
        $errors[] = 'full payload hash mismatch';
    }
    if (!hash_equals(MP_SCMI_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) {
        $errors[] = 'executable payload hash mismatch';
    }

    $statements = scmi_split_statements($exec);
    if (!scmi_payload_shape_ok($statements)) {
        $errors[] = 'payload must contain the exact three SET statements and one bounded online additive Mine-index ALTER';
    }
    $all = implode("\n", $statements);
    if (preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|LOAD)\b/i', $all) === 1) {
        $errors[] = 'payload contains forbidden data mutation';
    }
    if (preg_match('/\b(?:CREATE|DROP|RENAME|CHANGE|MODIFY)\b/i', $all) === 1) {
        $errors[] = 'payload contains forbidden unrelated or destructive DDL';
    }
    return array_values(array_unique($errors));
}

/** @return array<string,mixed> */
function scmi_expected_index(): array
{
    return scp_index(['publisher_tenant_id', 'id'], false);
}

/** @return array<string,mixed> */
function scmi_expected_publications_schema(string $schema = 'synthetic'): array
{
    $expected = scfm_expected_publications_schema($schema);
    $expected['indexes'][MP_SCMI_INDEX] = scmi_expected_index();
    ksort($expected['indexes']);
    return $expected;
}

/** @return array<string,mixed> */
function scmi_publications_without_target_index(array $publications): array
{
    if (isset($publications['indexes']) && is_array($publications['indexes'])) {
        unset($publications['indexes'][MP_SCMI_INDEX]);
        ksort($publications['indexes']);
    }
    return $publications;
}

/**
 * Validate the frozen predecessor foundation while allowing only this migration's candidate index to vary.
 *
 * @return list<string>
 */
function scmi_foundation_mismatches(
    array $scripts,
    array $publications,
    array $withdrawals,
    ?string $schema = null,
    ?array $tenants = null
): array {
    $schema ??= scfm_signature_schema($scripts);
    $mismatches = [];
    if ($tenants !== null) array_push($mismatches, ...scfm_tenants_anchor_mismatches($tenants));
    array_push($mismatches, ...scfm_final_scripts_mismatches($scripts, $schema));
    array_push($mismatches, ...scfm_exact_table_mismatches(
        MP_SCMI_PUBLICATIONS_TABLE,
        scmi_publications_without_target_index($publications),
        scfm_expected_publications_schema($schema)
    ));
    array_push($mismatches, ...scfm_exact_table_mismatches(
        MP_SCFM_WITHDRAWALS_TABLE,
        $withdrawals,
        scfm_expected_withdrawals_schema($schema)
    ));
    return array_slice(array_values(array_unique($mismatches)), 0, 60);
}

/** @return array<string,mixed> */
function scmi_classify_state(
    array $scripts,
    array $publications,
    array $withdrawals,
    int $publicationRows,
    ?string $schema = null,
    ?array $tenants = null
): array {
    $foundationMismatches = scmi_foundation_mismatches(
        $scripts,
        $publications,
        $withdrawals,
        $schema,
        $tenants
    );
    $indexes = $publications['indexes'] ?? null;
    $indexExists = is_array($indexes) && array_key_exists(MP_SCMI_INDEX, $indexes);
    $indexOk = $indexExists && $indexes[MP_SCMI_INDEX] === scmi_expected_index();

    $state = 'DRIFT';
    if ($foundationMismatches === [] && !$indexExists) $state = 'I0';
    elseif ($foundationMismatches === [] && $indexOk) $state = 'I1';

    $mismatches = [];
    if ($state === 'I0') {
        $mismatches[] = 'Mine publisher index absent';
    } elseif ($state === 'DRIFT') {
        array_push($mismatches, ...$foundationMismatches);
        if ($indexExists && !$indexOk) $mismatches[] = 'Mine publisher index definition mismatch';
        if ($mismatches === []) $mismatches[] = 'mixed or malformed Mine-index migration state';
    }

    return [
        'recovery_state' => $state,
        'table_exists' => ($publications['table_exists'] ?? false) === true,
        'schema_ok' => $state === 'I1',
        'foundation_schema_ok' => $foundationMismatches === [],
        'row_count' => max(0, $publicationRows),
        'row_count_is_publication_row_count' => true,
        'index_exists' => $indexExists,
        'index_ok' => $indexOk,
        // Generic migration-runner compatibility: the sole target object is an index, not a column.
        'column_exists' => $indexExists,
        'column_ok' => $indexOk,
        'partial_create_ok' => false,
        'present_objects' => $indexExists ? ['index:' . MP_SCMI_INDEX] : [],
        'drift' => $state === 'DRIFT',
        'mismatches' => array_slice(array_values(array_unique($mismatches)), 0, 60),
    ];
}

function scmi_publication_row_count(PDO $pdo, bool $tableExists): int
{
    if (!$tableExists) return 0;
    $value = $pdo->query('SELECT COUNT(*) FROM `' . MP_SCMI_PUBLICATIONS_TABLE . '`')->fetchColumn();
    if (!is_int($value) && !is_string($value)) {
        throw new RuntimeException('publication row count is unavailable');
    }
    if (preg_match('/^(?:0|[1-9][0-9]*)$/D', (string)$value) !== 1) {
        throw new RuntimeException('publication row count is invalid');
    }
    $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($count === false) throw new RuntimeException('publication row count exceeds the supported range');
    return $count;
}

/** @return array<string,mixed> */
function scmi_migration_snapshot(PDO $pdo, string $schema): array
{
    // This public read API may be called outside the CLI applier. Bound its first metadata/table access too.
    scmi_bound_metadata_lock_wait($pdo);
    scfm_require_schema_trigger_privilege($pdo, $schema);
    $scripts = scfm_db_table_signature($pdo, $schema, 'scripts');
    $tenants = scfm_db_table_signature($pdo, $schema, 'tenants');
    $publications = scfm_db_table_signature($pdo, $schema, MP_SCMI_PUBLICATIONS_TABLE);
    $withdrawals = scfm_db_table_signature($pdo, $schema, MP_SCFM_WITHDRAWALS_TABLE);
    $rows = scmi_publication_row_count(
        $pdo,
        ($publications['table_exists'] ?? false) === true
    );
    return scmi_classify_state($scripts, $publications, $withdrawals, $rows, $schema, $tenants);
}

/** @return list<string> */
function scmi_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    $snapshot = scmi_migration_snapshot($pdo, $schema);
    return ($snapshot['foundation_schema_ok'] ?? false) === true
        && ($snapshot['drift'] ?? true) === false
        ? []
        : (array)($snapshot['mismatches'] ?? []);
}

/**
 * Apply only the exact I0 -> I1 transition. MySQL DDL implicitly commits, so ambient transactions are refused.
 *
 * @param list<string> $statements
 * @return array{pre:array<string,mixed>,post:array<string,mixed>,resumed_from:string}
 */
function scmi_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!scmi_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');

    // Establish the exact session controls before any table introspection so both preflight reads and the
    // online ALTER have the same bounded metadata-lock behavior, including direct library callers.
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pdo->exec($statements[2]);

    $pre = scmi_migration_snapshot($pdo, $schema);
    $state = (string)($pre['recovery_state'] ?? 'DRIFT');
    if ($state === 'I1') throw new UnexpectedValueException('existing final schema');
    if ($state !== 'I0') throw new UnexpectedValueException('existing object drift');

    $pdo->exec($statements[3]);

    $post = scmi_migration_snapshot($pdo, $schema);
    if (($post['recovery_state'] ?? null) !== 'I1'
        || ($post['schema_ok'] ?? false) !== true
        || ($post['row_count'] ?? null) !== ($pre['row_count'] ?? null)) {
        throw new RuntimeException(
            'post-apply exact schema or row-preservation verification failed: '
            . implode('; ', (array)($post['mismatches'] ?? []))
        );
    }
    return ['pre' => $pre, 'post' => $post, 'resumed_from' => 'I0'];
}

function scmi_migration_lock(PDO $pdo): bool
{
    $statement = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $statement->execute([MP_SCMI_MIGRATION_LOCK]) && (int)$statement->fetchColumn() === 1;
}

function scmi_migration_unlock(PDO $pdo): void
{
    try {
        $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([MP_SCMI_MIGRATION_LOCK]);
    } catch (Throwable $e) { }
}

/** @return list<string> */
function scmi_manifest_errors(array $manifest): array
{
    $errors = [];
    $keys = ['kind', 'schemaVersion', 'migrationId', 'targetSha', 'repoPath', 'fileName',
        'fullSha256', 'execSha256', 'mode', 'sizeBytes'];
    if (array_keys($manifest) !== $keys) return ['manifest key set or order mismatch'];
    if (($manifest['kind'] ?? null) !== 'milepost-migration-package') $errors[] = 'manifest kind mismatch';
    if (($manifest['schemaVersion'] ?? null) !== '1.0.0') $errors[] = 'manifest schema version mismatch';
    if (($manifest['migrationId'] ?? null) !== MP_SCMI_MIGRATION_ID) $errors[] = 'manifest migration id mismatch';
    if (($manifest['repoPath'] ?? null) !== MP_SCMI_MIGRATION_REPO_PATH) $errors[] = 'manifest repository path mismatch';
    if (($manifest['fileName'] ?? null) !== basename(MP_SCMI_MIGRATION_REPO_PATH)) {
        $errors[] = 'manifest file name mismatch';
    }
    if (($manifest['fullSha256'] ?? null) !== MP_SCMI_MIGRATION_FULL_SHA256) $errors[] = 'manifest full hash mismatch';
    if (($manifest['execSha256'] ?? null) !== MP_SCMI_MIGRATION_EXEC_SHA256) $errors[] = 'manifest executable hash mismatch';
    if (($manifest['mode'] ?? null) !== MP_SCMI_MIGRATION_MODE) $errors[] = 'manifest mode mismatch';
    if (($manifest['sizeBytes'] ?? null) !== MP_SCMI_MIGRATION_SIZE_BYTES) $errors[] = 'manifest size mismatch';
    if (!isset($manifest['targetSha']) || !is_string($manifest['targetSha'])
        || preg_match('/^[0-9a-f]{40}$/D', $manifest['targetSha']) !== 1) {
        $errors[] = 'manifest target SHA mismatch';
    }
    return array_values(array_unique($errors));
}
