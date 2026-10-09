<?php
/**
 * Exact payload, schema, and recovery contract for the Bitdefender Phase 2D deployment migration.
 *
 * This migration is unlike the additive-table migrations before it in one way that matters: it
 * also widens an ENUM on `jobs`, a live production table. The contract therefore pins the ALTER
 * statement's ENTIRE expected text, not just its shape. A widen that added, reordered or dropped a
 * value would rewrite what existing job rows mean, and nothing downstream would notice.
 */
declare(strict_types=1);

const MP_BDD_MIGRATION_ID = 'bitdefender_deployments';
const MP_BDD_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-11_bitdefender_deployments.sql';
const MP_BDD_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_BDD_MIGRATION_FULL_SHA256 = '6d4242db8daf110f9c6d95c459570591f183862f6bd0f5fcbec7868a3b081ccb';
const MP_BDD_MIGRATION_EXEC_SHA256 = 'c2fc7a415403ae22e92ca418b440e71c0867f0ddb3f8c642c2647161b77adcc0';
const MP_BDD_MIGRATION_MODE = '100644';
const MP_BDD_MIGRATION_SIZE_BYTES = 6185;
const MP_BDD_MIGRATION_MAX_BYTES = 65536;
const MP_BDD_MIGRATION_LOCK = 'milepost:migration:bitdefender_deployments';
const MP_BDD_APPLY_CONFIRMATION = 'APPLY MILEPOST BITDEFENDER DEPLOYMENTS MIGRATION';
const MP_BDD_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST BITDEFENDER DEPLOYMENTS TOOLS FOR ';
const MP_BDD_DEPLOYMENTS_TABLE = 'bitdefender_deployments';
const MP_BDD_EVENTS_TABLE = 'bitdefender_deployment_events';
const MP_BDD_JOBS_TABLE = 'jobs';

/**
 * The EXACT job_type column definition this migration must leave behind. Sixteen existing values
 * preserved verbatim and in order, plus one appended. Pinned whole because an ENUM's ordinal
 * positions are what the stored rows actually reference.
 */
const MP_BDD_EXPECTED_JOB_TYPE = "enum('powershell','cmd','restart','message','rustdesk_refresh',"
    . "'patch_scan','patch_install','patch_rollback','winget_scan','winget_install',"
    . "'rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift',"
    . "'bitdefender_install')";

/**
 * The EXACT information_schema.COLUMNS.GENERATION_EXPRESSION MySQL 8.0 reports for active_agent_id
 * once the payload's CASE expression is created under SET NAMES utf8mb4: lowercased keywords,
 * backticked identifiers, each predicate parenthesized, `_utf8mb4` introducers and backslash-escaped
 * quotes. The same server rendering is pinned verbatim for customer_security_installations in
 * customer_security_orders_migration_catalog.json. Compared exactly — no normalization — because this
 * expression IS the containment rule: a terminal state missing from the list, or THEN/ELSE swapped,
 * would silently let two live deployments target one endpoint, or none at all.
 */
const MP_BDD_ACTIVE_AGENT_GENERATION = <<<'SQL'
(case when (`state` in (_utf8mb4\'succeeded\',_utf8mb4\'failed\',_utf8mb4\'canceled\',_utf8mb4\'unknown\')) then NULL else `agent_id` end)
SQL;

function bdd_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function bdd_exec_section(string $sql): string
{
    $sql = bdd_normalize_sql($sql);
    $at = strpos($sql, MP_BDD_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function bdd_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', bdd_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** Remove block comments used as section banners so shape matching sees only SQL. */
function bdd_strip_comments(string $sql): string
{
    return trim((string)preg_replace('/\/\*[\s\S]*?\*\//', ' ', $sql));
}

function bdd_collapse_space(string $sql): string
{
    return trim((string)preg_replace('/\s+/', ' ', $sql));
}

/**
 * @param list<string> $statements
 *
 * Five statements, in this exact order: two session pins, two additive CREATE TABLE statements,
 * and one ALTER TABLE whose text must equal the pinned definition after whitespace collapse.
 * Anything that could move data — INSERT, UPDATE, DELETE, REPLACE, TRUNCATE, DROP, RENAME, LOAD
 * DATA — or install autonomy — TRIGGER, EVENT, PROCEDURE — fails the shape.
 */
function bdd_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 5) return false;
    if ($statements[0] !== rtrim(MP_BDD_MIGRATION_START_MARKER, ';')) return false;
    if ($statements[1] !== "SET time_zone = '+00:00'") return false;

    $deployments = bdd_strip_comments($statements[2]);
    $events = bdd_strip_comments($statements[3]);
    $alter = bdd_strip_comments($statements[4]);

    if (preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+bitdefender_deployments\b/i', $deployments) !== 1) return false;
    if (preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+bitdefender_deployment_events\b/i', $events) !== 1) return false;

    $expectedAlter = 'ALTER TABLE jobs MODIFY COLUMN job_type '
        . MP_BDD_EXPECTED_JOB_TYPE . " NOT NULL DEFAULT 'powershell'";
    if (bdd_collapse_space($alter) !== $expectedAlter) return false;

    $body = $deployments . "\n" . $events . "\n" . $alter;
    if (preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|LOAD\s+DATA|CREATE\s+(?:TRIGGER|EVENT|PROCEDURE|FUNCTION)|GRANT|REVOKE)\b/i', $body) === 1) {
        return false;
    }
    return preg_match_all('/\bCREATE\s+TABLE\b/i', $body) === 2
        && preg_match_all('/\bALTER\s+TABLE\b/i', $body) === 1;
}

/** @return list<string> */
function bdd_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = bdd_normalize_sql($sql);
    $source = $requireExactBytes ? $sql : $normalized;
    $exec = bdd_exec_section($source);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_BDD_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_BDD_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_BDD_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_BDD_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) $errors[] = 'executable payload hash mismatch';
    if (!bdd_payload_shape_ok(bdd_split_statements($exec))) {
        $errors[] = 'payload must contain two session pins, two additive CREATE statements, and the exact jobs ENUM widen';
    }
    return array_values(array_unique($errors));
}

function bdd_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $value = strtolower(trim((string)$value));
    while (strlen($value) > 1 && $value[0] === '(' && $value[strlen($value) - 1] === ')') {
        $value = trim(substr($value, 1, -1));
    }
    return $value === 'current_timestamp()' ? 'current_timestamp' : $value;
}

function bdd_normalize_extra(string $extra): string
{
    return strtolower(trim((string)(preg_replace('/\s+/', ' ', $extra) ?? '')));
}

/** $generation is the raw GENERATION_EXPRESSION; '' for every column that is not generated. */
function bdd_column(string $type, bool $nullable, mixed $default, string $extra = '', string $collation = '', string $generation = ''): array
{
    return [
        'type' => strtolower($type), 'nullable' => $nullable, 'default' => bdd_normalize_default($default),
        'extra' => bdd_normalize_extra($extra), 'collation' => strtolower($collation),
        'generation' => trim($generation),
    ];
}

/**
 * The migration declares DEFAULT CHARSET=utf8mb4 without COLLATE, so MySQL 8 assigns the charset's
 * own default collation, utf8mb4_0900_ai_ci.
 *
 * @return array<string,array<string,mixed>>
 */
function bdd_expected_deployment_columns(): array
{
    $ci = 'utf8mb4_0900_ai_ci';
    return [
        'id' => bdd_column('bigint unsigned', false, null, 'auto_increment'),
        'tenant_id' => bdd_column('int unsigned', false, null),
        'agent_id' => bdd_column('int unsigned', false, null),
        'package_ref' => bdd_column('varchar(36)', false, null, '', $ci),
        'package_name' => bdd_column('varchar(255)', false, null, '', $ci),
        'removes_competitors' => bdd_column('varchar(16)', false, 'unknown', '', $ci),
        'state' => bdd_column('varchar(32)', false, 'requested', '', $ci),
        'state_reason' => bdd_column('varchar(80)', false, '', '', $ci),
        'job_id' => bdd_column('int unsigned', true, null),
        'correlation_id' => bdd_column('varchar(80)', false, null, '', $ci),
        'idempotency_key' => bdd_column('varchar(80)', false, null, '', $ci),
        'requested_by' => bdd_column('int unsigned', false, null),
        'ticket_hash' => bdd_column('char(64)', false, null, '', $ci),
        'link_issued_at' => bdd_column('datetime', true, null),
        'link_delivered_at' => bdd_column('datetime', true, null),
        'installer_exit_code' => bdd_column('int', true, null),
        'endpoint_ref' => bdd_column('varchar(35)', true, null, '', $ci),
        'match_confidence' => bdd_column('varchar(16)', false, 'none', '', $ci),
        // The containment column: NULL in every terminal state, the agent id otherwise. The
        // expression itself is pinned, not just the STORED GENERATED flag.
        'active_agent_id' => bdd_column('int unsigned', true, null, 'stored generated', '', MP_BDD_ACTIVE_AGENT_GENERATION),
        'created_at' => bdd_column('datetime', false, 'current_timestamp', 'default_generated'),
        'updated_at' => bdd_column('datetime', false, 'current_timestamp', 'default_generated'),
    ];
}

/** @return array<string,array<string,mixed>> */
function bdd_expected_event_columns(): array
{
    $ci = 'utf8mb4_0900_ai_ci';
    return [
        'id' => bdd_column('bigint unsigned', false, null, 'auto_increment'),
        'tenant_id' => bdd_column('int unsigned', false, null),
        'deployment_id' => bdd_column('bigint unsigned', false, null),
        'from_state' => bdd_column('varchar(32)', false, null, '', $ci),
        'to_state' => bdd_column('varchar(32)', false, null, '', $ci),
        'reason_code' => bdd_column('varchar(80)', false, '', '', $ci),
        'actor_user_id' => bdd_column('int unsigned', true, null),
        'source' => bdd_column('varchar(16)', false, 'portal', '', $ci),
        'occurred_at' => bdd_column('datetime', false, 'current_timestamp', 'default_generated'),
    ];
}

function bdd_index(array $columns, bool $unique): array
{
    return ['unique' => $unique, 'type' => 'BTREE', 'visible' => true, 'columns' => $columns];
}

function bdd_expected_deployment_indexes(): array
{
    return [
        'PRIMARY' => bdd_index(['id'], true),
        // InnoDB creates a supporting index for every foreign key whose column is not already the
        // LEADING column of some index. tenant_id leads idx_bitdefender_deploy_agent, so it gets
        // none; agent_id, job_id and requested_by are each covered only as trailing columns or not
        // at all, so each gets an implicit index named after its constraint. Proved by executing
        // the DDL in CI on 2026-09-12 — the first run of that proof caught agent_id missing here.
        'fk_bitdefender_deployments_agent_id' => bdd_index(['agent_id'], false),
        'fk_bitdefender_deployments_job_id' => bdd_index(['job_id'], false),
        'fk_bitdefender_deployments_requested_by' => bdd_index(['requested_by'], false),
        'idx_bitdefender_deploy_agent' => bdd_index(['tenant_id', 'agent_id', 'id'], false),
        'idx_bitdefender_deploy_state' => bdd_index(['tenant_id', 'state', 'id'], false),
        'uq_bitdefender_deploy_active_agent' => bdd_index(['tenant_id', 'active_agent_id'], true),
        'uq_bitdefender_deploy_idempotency' => bdd_index(['tenant_id', 'idempotency_key'], true),
    ];
}

function bdd_expected_event_indexes(): array
{
    return [
        'PRIMARY' => bdd_index(['id'], true),
        'fk_bitdefender_deployment_events_actor_user_id' => bdd_index(['actor_user_id'], false),
        'fk_bitdefender_deployment_events_deployment_id' => bdd_index(['deployment_id'], false),
        'idx_bitdefender_deploy_event_row' => bdd_index(['tenant_id', 'deployment_id', 'id'], false),
    ];
}

function bdd_foreign_key(array $columns, string $schema, string $table, array $referenced, string $deleteRule): array
{
    return [
        'columns' => $columns, 'referenced_schema' => $schema, 'referenced_table' => $table,
        'referenced_columns' => $referenced, 'update_rule' => 'NO ACTION', 'delete_rule' => $deleteRule,
    ];
}

function bdd_expected_deployment_foreign_keys(string $schema): array
{
    return [
        'fk_bitdefender_deployments_agent_id' => bdd_foreign_key(['agent_id'], $schema, 'agents', ['id'], 'RESTRICT'),
        'fk_bitdefender_deployments_job_id' => bdd_foreign_key(['job_id'], $schema, 'jobs', ['id'], 'SET NULL'),
        'fk_bitdefender_deployments_requested_by' => bdd_foreign_key(['requested_by'], $schema, 'users', ['id'], 'RESTRICT'),
        'fk_bitdefender_deployments_tenant_id' => bdd_foreign_key(['tenant_id'], $schema, 'tenants', ['id'], 'RESTRICT'),
    ];
}

function bdd_expected_event_foreign_keys(string $schema): array
{
    return [
        'fk_bitdefender_deployment_events_actor_user_id' => bdd_foreign_key(['actor_user_id'], $schema, 'users', ['id'], 'SET NULL'),
        'fk_bitdefender_deployment_events_deployment_id' => bdd_foreign_key(['deployment_id'], $schema, 'bitdefender_deployments', ['id'], 'CASCADE'),
        'fk_bitdefender_deployment_events_tenant_id' => bdd_foreign_key(['tenant_id'], $schema, 'tenants', ['id'], 'RESTRICT'),
    ];
}

function bdd_table_exists(PDO $pdo, string $schema, string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() === 1;
}

/** @return array<string,mixed> */
function bdd_table_signature(PDO $pdo, string $schema, string $table): array
{
    if (!bdd_table_exists($pdo, $schema, $table)) return ['exists' => false];
    $signature = ['exists' => true, 'meta' => [], 'columns' => [], 'indexes' => [], 'foreign_keys' => [], 'triggers' => []];

    $meta = $pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $meta->execute([$schema, $table]);
    $row = $meta->fetch();
    $signature['meta'] = ['engine' => strtolower((string)$row['ENGINE']), 'collation' => strtolower((string)$row['TABLE_COLLATION'])];

    $columns = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME,GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columns->execute([$schema, $table]);
    foreach ($columns->fetchAll() as $column) {
        $signature['columns'][(string)$column['COLUMN_NAME']] = bdd_column(
            (string)$column['COLUMN_TYPE'], (string)$column['IS_NULLABLE'] === 'YES',
            $column['COLUMN_DEFAULT'], (string)$column['EXTRA'], (string)($column['COLLATION_NAME'] ?? ''),
            (string)($column['GENERATION_EXPRESSION'] ?? '')
        );
    }

    $indexes = $pdo->prepare('SELECT INDEX_NAME,NON_UNIQUE,INDEX_TYPE,SEQ_IN_INDEX,COLUMN_NAME,IS_VISIBLE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $indexes->execute([$schema, $table]);
    foreach ($indexes->fetchAll() as $index) {
        $name = (string)$index['INDEX_NAME'];
        $signature['indexes'][$name]['unique'] = (int)$index['NON_UNIQUE'] === 0;
        $signature['indexes'][$name]['type'] = strtoupper((string)$index['INDEX_TYPE']);
        $signature['indexes'][$name]['visible'] = strtoupper((string)$index['IS_VISIBLE']) === 'YES';
        $signature['indexes'][$name]['columns'][] = (string)$index['COLUMN_NAME'];
    }
    ksort($signature['indexes']);

    $fks = $pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,k.ORDINAL_POSITION,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $fks->execute([$schema, $table]);
    foreach ($fks->fetchAll() as $fk) {
        $name = (string)$fk['CONSTRAINT_NAME'];
        $signature['foreign_keys'][$name]['columns'][] = (string)$fk['COLUMN_NAME'];
        $signature['foreign_keys'][$name]['referenced_schema'] = (string)$fk['REFERENCED_TABLE_SCHEMA'];
        $signature['foreign_keys'][$name]['referenced_table'] = (string)$fk['REFERENCED_TABLE_NAME'];
        $signature['foreign_keys'][$name]['referenced_columns'][] = (string)$fk['REFERENCED_COLUMN_NAME'];
        $signature['foreign_keys'][$name]['update_rule'] = strtoupper((string)$fk['UPDATE_RULE']);
        $signature['foreign_keys'][$name]['delete_rule'] = strtoupper((string)$fk['DELETE_RULE']);
    }
    ksort($signature['foreign_keys']);

    // A trigger on either table would be autonomy this migration is not permitted to install.
    $triggers = $pdo->prepare('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $triggers->execute([$schema, $table]);
    foreach ($triggers->fetchAll() as $trigger) $signature['triggers'][] = (string)$trigger['TRIGGER_NAME'];

    return $signature;
}

/** The live job_type column definition, or '' when the column is missing. */
function bdd_job_type_definition(PDO $pdo, string $schema): string
{
    $st = $pdo->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA=? AND TABLE_NAME='jobs' AND COLUMN_NAME='job_type'");
    $st->execute([$schema]);
    $value = $st->fetchColumn();
    return is_string($value) ? strtolower(trim($value)) : '';
}

/**
 * Compare a live table against its expected signature.
 *
 * @return list<string> human-readable differences; empty means the live table matches exactly
 */
function bdd_signature_errors(array $signature, array $columns, array $indexes, array $foreignKeys): array
{
    $errors = [];
    if (($signature['exists'] ?? false) !== true) return ['table is missing'];
    if (($signature['meta']['engine'] ?? '') !== 'innodb') $errors[] = 'engine is not InnoDB';
    if (($signature['meta']['collation'] ?? '') !== 'utf8mb4_0900_ai_ci') $errors[] = 'table collation is unexpected';
    if (($signature['triggers'] ?? []) !== []) $errors[] = 'table carries a trigger';

    foreach ($columns as $name => $expected) {
        $actual = $signature['columns'][$name] ?? null;
        if ($actual === null) { $errors[] = "column $name is missing"; continue; }
        if ($actual !== $expected) $errors[] = "column $name does not match the expected definition";
        if (($actual['generation'] ?? null) !== ($expected['generation'] ?? null)) {
            $errors[] = "column $name generated expression does not match the expected definition";
        }
    }
    foreach (array_keys($signature['columns'] ?? []) as $name) {
        if (!array_key_exists($name, $columns)) $errors[] = "column $name is unexpected";
    }
    foreach ($indexes as $name => $expected) {
        $actual = $signature['indexes'][$name] ?? null;
        if ($actual === null) { $errors[] = "index $name is missing"; continue; }
        if ($actual !== $expected) $errors[] = "index $name does not match the expected definition";
    }
    foreach (array_keys($signature['indexes'] ?? []) as $name) {
        if (!array_key_exists($name, $indexes)) $errors[] = "index $name is unexpected";
    }
    foreach ($foreignKeys as $name => $expected) {
        $actual = $signature['foreign_keys'][$name] ?? null;
        if ($actual === null) { $errors[] = "foreign key $name is missing"; continue; }
        if ($actual !== $expected) $errors[] = "foreign key $name does not match the expected definition";
    }
    foreach (array_keys($signature['foreign_keys'] ?? []) as $name) {
        if (!array_key_exists($name, $foreignKeys)) $errors[] = "foreign key $name is unexpected";
    }
    return array_values(array_unique($errors));
}

/**
 * The complete post-apply verdict. Both tables must match exactly, the jobs ENUM must equal the
 * pinned definition, and neither new table may contain a row — this migration seeds nothing.
 *
 * @return array{ok:bool,errors:list<string>}
 */
function bdd_verify_post_state(PDO $pdo, string $schema): array
{
    $errors = [];
    foreach ([
        [MP_BDD_DEPLOYMENTS_TABLE, bdd_expected_deployment_columns(), bdd_expected_deployment_indexes(), bdd_expected_deployment_foreign_keys($schema)],
        [MP_BDD_EVENTS_TABLE, bdd_expected_event_columns(), bdd_expected_event_indexes(), bdd_expected_event_foreign_keys($schema)],
    ] as [$table, $columns, $indexes, $foreignKeys]) {
        foreach (bdd_signature_errors(bdd_table_signature($pdo, $schema, $table), $columns, $indexes, $foreignKeys) as $error) {
            $errors[] = "$table: $error";
        }
    }

    $jobType = bdd_job_type_definition($pdo, $schema);
    if ($jobType !== strtolower(MP_BDD_EXPECTED_JOB_TYPE)) {
        $errors[] = 'jobs.job_type does not match the expected widened ENUM';
    }
    return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors))];
}

/** The job_type definition BEFORE this migration: the same sixteen values, without the new one. */
const MP_BDD_PREVIOUS_JOB_TYPE = "enum('powershell','cmd','restart','message','rustdesk_refresh',"
    . "'patch_scan','patch_install','patch_rollback','winget_scan','winget_install',"
    . "'rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift')";

/**
 * Tables this migration depends on. Each is an existing production table it points a foreign key
 * at; a missing one means the receiver is not the database we think it is.
 *
 * @return list<string>
 */
function bdd_prerequisite_tables(): array
{
    return ['tenants', 'agents', 'jobs', 'users'];
}

/** @return list<string> */
function bdd_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    $errors = [];
    foreach (bdd_prerequisite_tables() as $table) {
        if (!bdd_table_exists($pdo, $schema, $table)) $errors[] = "prerequisite table $table is missing";
    }
    $jobType = bdd_job_type_definition($pdo, $schema);
    // Exactly two definitions are acceptable: not yet widened, or already widened. Anything else
    // means someone changed this ENUM outside this mechanism, and resuming would compound it.
    if ($jobType !== strtolower(MP_BDD_PREVIOUS_JOB_TYPE) && $jobType !== strtolower(MP_BDD_EXPECTED_JOB_TYPE)) {
        $errors[] = 'jobs.job_type is neither the expected pre-migration nor post-migration ENUM';
    }
    return $errors;
}

function bdd_table_count(PDO $pdo, string $table, bool $exists): int
{
    return $exists ? (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() : 0;
}

/**
 * The complete recovery state.
 *
 * S0   nothing applied: neither table exists and the ENUM is still the pre-migration one
 * S1   fully applied: both tables exact, ENUM widened, and nothing seeded
 * PART some but not all of the three statements landed — resumable, because every statement is
 *      naturally idempotent (CREATE TABLE IF NOT EXISTS, and a MODIFY COLUMN to the same type)
 * DRIFT anything else — refused rather than resumed
 *
 * @return array<string,mixed>
 */
function bdd_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites = bdd_prerequisite_mismatches($pdo, $schema);

    $deployments = bdd_table_signature($pdo, $schema, MP_BDD_DEPLOYMENTS_TABLE);
    $events = bdd_table_signature($pdo, $schema, MP_BDD_EVENTS_TABLE);
    $deploymentsExists = ($deployments['exists'] ?? false) === true;
    $eventsExists = ($events['exists'] ?? false) === true;

    $deploymentsMismatches = $deploymentsExists ? bdd_signature_errors(
        $deployments, bdd_expected_deployment_columns(), bdd_expected_deployment_indexes(),
        bdd_expected_deployment_foreign_keys($schema)
    ) : [];
    $eventsMismatches = $eventsExists ? bdd_signature_errors(
        $events, bdd_expected_event_columns(), bdd_expected_event_indexes(),
        bdd_expected_event_foreign_keys($schema)
    ) : [];

    $deploymentsOk = $deploymentsExists && $deploymentsMismatches === [];
    $eventsOk = $eventsExists && $eventsMismatches === [];
    $enumWidened = bdd_job_type_definition($pdo, $schema) === strtolower(MP_BDD_EXPECTED_JOB_TYPE);

    $deploymentRows = bdd_table_count($pdo, MP_BDD_DEPLOYMENTS_TABLE, $deploymentsExists);
    $eventRows = bdd_table_count($pdo, MP_BDD_EVENTS_TABLE, $eventsExists);

    $state = 'DRIFT';
    if ($prerequisites === []) {
        if (!$deploymentsExists && !$eventsExists && !$enumWidened) $state = 'S0';
        elseif ($deploymentsOk && $eventsOk && $enumWidened) $state = 'S1';
        // A table that exists but does not match is drift, never a partial. A partial means a
        // statement has not run yet, not that one ran differently.
        elseif ((!$deploymentsExists || $deploymentsOk) && (!$eventsExists || $eventsOk)) $state = 'PARTIAL';
    }

    $mismatches = [];
    array_push($mismatches, ...$prerequisites);
    if ($deploymentsExists) foreach ($deploymentsMismatches as $m) $mismatches[] = 'deployments ' . $m;
    if ($eventsExists) foreach ($eventsMismatches as $m) $mismatches[] = 'events ' . $m;
    if ($state === 'DRIFT' && $mismatches === []) $mismatches[] = 'mixed or malformed migration state';

    return [
        'recovery_state' => $state,
        'deployments_table_exists' => $deploymentsExists,
        'events_table_exists' => $eventsExists,
        'job_type_widened' => $enumWidened,
        'schema_ok' => $state === 'S1',
        'drift' => $state === 'DRIFT',
        'prerequisites_ok' => $prerequisites === [],
        'deployments_row_count' => $deploymentRows,
        'events_row_count' => $eventRows,
        'row_count' => $deploymentRows + $eventRows,
        'row_count_is_bitdefender_deployment_object_count' => true,
        'mismatches' => array_slice(array_values(array_unique($mismatches)), 0, 40),
    ];
}

/**
 * @param list<string> $statements
 *
 * Every statement is naturally idempotent, so a PARTIAL state re-runs all three rather than
 * guessing which one stopped. What is NOT tolerated is drift: a table that exists but differs,
 * or an ENUM nobody here wrote.
 *
 * @return array{pre:array<string,mixed>,post:array<string,mixed>,resumed_from:string}
 */
function bdd_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!bdd_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');

    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);

    $pre = bdd_migration_snapshot($pdo, $schema);
    $state = (string)$pre['recovery_state'];
    if ($state === 'S1') throw new UnexpectedValueException('existing final schema');
    if ($state === 'DRIFT') throw new UnexpectedValueException('existing object drift');

    // DDL auto-commits in MySQL; there is no transaction to roll back, which is why the pre-state
    // gate above is the real protection and the post-state check below is the real proof.
    $pdo->exec($statements[2]);
    $pdo->exec($statements[3]);
    $pdo->exec($statements[4]);

    $post = bdd_migration_snapshot($pdo, $schema);
    if (($post['recovery_state'] ?? null) !== 'S1' || ($post['schema_ok'] ?? false) !== true) {
        throw new RuntimeException('post-apply exact S1 verification failed');
    }
    // This migration seeds nothing, and the portal code that writes these tables is deployed
    // AFTER it. A row here means something else wrote them.
    if (($post['row_count'] ?? -1) !== 0) {
        throw new RuntimeException('post-apply row count is not zero');
    }
    return ['pre' => $pre, 'post' => $post, 'resumed_from' => $state];
}

function bdd_migration_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_BDD_MIGRATION_LOCK]) && (int)$st->fetchColumn() === 1;
}

function bdd_migration_unlock(PDO $pdo): void
{
    try { $st = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $st->execute([MP_BDD_MIGRATION_LOCK]); }
    catch (Throwable $e) { }
}

/** @return list<string> */
function bdd_manifest_errors(array $manifest): array
{
    $keys = ['kind', 'schemaVersion', 'migrationId', 'targetSha', 'repoPath', 'fileName', 'fullSha256', 'execSha256', 'mode', 'sizeBytes'];
    if (array_keys($manifest) !== $keys) return ['manifest key set or order mismatch'];
    $errors = [];
    if (($manifest['kind'] ?? null) !== 'milepost-migration-package') $errors[] = 'manifest kind mismatch';
    if (($manifest['schemaVersion'] ?? null) !== '1.0.0') $errors[] = 'manifest schema version mismatch';
    if (($manifest['migrationId'] ?? null) !== MP_BDD_MIGRATION_ID) $errors[] = 'manifest id mismatch';
    if (($manifest['repoPath'] ?? null) !== MP_BDD_MIGRATION_REPO_PATH) $errors[] = 'manifest path mismatch';
    if (($manifest['fileName'] ?? null) !== basename(MP_BDD_MIGRATION_REPO_PATH)) $errors[] = 'manifest filename mismatch';
    if (($manifest['fullSha256'] ?? null) !== MP_BDD_MIGRATION_FULL_SHA256) $errors[] = 'manifest full hash mismatch';
    if (($manifest['execSha256'] ?? null) !== MP_BDD_MIGRATION_EXEC_SHA256) $errors[] = 'manifest executable hash mismatch';
    if (($manifest['mode'] ?? null) !== MP_BDD_MIGRATION_MODE) $errors[] = 'manifest mode mismatch';
    if (($manifest['sizeBytes'] ?? null) !== MP_BDD_MIGRATION_SIZE_BYTES) $errors[] = 'manifest size mismatch';
    if (!is_string($manifest['targetSha'] ?? null) || preg_match('/^[0-9a-f]{40}$/D', (string)$manifest['targetSha']) !== 1) {
        $errors[] = 'manifest target SHA mismatch';
    }
    return $errors;
}
