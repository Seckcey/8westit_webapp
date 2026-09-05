<?php
/** Exact payload, schema, recovery, and manifest contract for the dark identity v2 foundation. */
declare(strict_types=1);

/* Reuse the already-protected generic MySQL catalog and CHECK-expression canonicalizer. This file
   defines a separate migration identity, schema, lock, states, and applier. */
require_once __DIR__ . '/westy_failure_outbox_migration_contract.php';

const MP_MCIO_MIGRATION_ID = 'managed_customer_identity_outbox';
const MP_MCIO_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql';
const MP_MCIO_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_MCIO_MIGRATION_FULL_SHA256 = '4de96d087aa460e240603e37a9bdbafc3f1629586b092eb20420bd1ff089235c';
const MP_MCIO_MIGRATION_EXEC_SHA256 = '3f750d26729aeed6711da1cc17cb7e74c80877e175adefd751f10b2d6c36726c';
const MP_MCIO_MIGRATION_MODE = '100644';
const MP_MCIO_MIGRATION_SIZE_BYTES = 12610;
const MP_MCIO_MIGRATION_MAX_BYTES = 65536;
const MP_MCIO_MIGRATION_LOCK = 'milepost:migration:managed_customer_identity_outbox';
const MP_MCIO_APPLY_CONFIRMATION = 'APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION';
const MP_MCIO_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX TOOLS FOR ';
const MP_MCIO_BINDING_TABLE = 'managed_customer_identity_bindings';
const MP_MCIO_OUTBOX_TABLE = 'managed_customer_identity_outbox';

function mcio_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function mcio_exec_section(string $sql): string
{
    $sql = mcio_normalize_sql($sql);
    $at = strpos($sql, MP_MCIO_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/**
 * Split this one closed payload. Trigger BEGIN/END bodies stay one PDO statement even though their
 * internal declarations and guards use semicolons.
 *
 * @return list<string>
 */
function mcio_split_statements(string $sql): array
{
    $statements = [];
    $buffer = '';
    foreach (preg_split('/\n/', mcio_normalize_sql($sql)) ?: [] as $line) {
        if ($buffer === '' && trim($line) === '') continue;
        $buffer .= ($buffer === '' ? '' : "\n") . $line;
        $trimmed = trim($line);
        if (!str_ends_with($trimmed, ';')) continue;
        $isTrigger = preg_match('/^CREATE\s+TRIGGER\b/i', ltrim($buffer)) === 1;
        $hasBlock = $isTrigger && preg_match('/\bFOR\s+EACH\s+ROW\s+BEGIN\b/is', $buffer) === 1;
        if ($hasBlock && strcasecmp($trimmed, 'END;') !== 0) continue;
        $statements[] = rtrim(substr(rtrim($buffer), 0, -1));
        $buffer = '';
    }
    if (trim($buffer) !== '') return [];
    return $statements;
}

/** @param list<string> $statements */
function mcio_payload_shape_ok(array $statements): bool
{
    $patterns = [
        '/^SET NAMES utf8mb4$/i',
        "/^SET time_zone = '\\+00:00'$/i",
        '/^CREATE TABLE IF NOT EXISTS managed_customer_identity_bindings\b/is',
        '/^CREATE TRIGGER trg_mci_binding_no_update\b[\s\S]*BEFORE UPDATE ON managed_customer_identity_bindings/is',
        '/^CREATE TRIGGER trg_mci_binding_no_delete\b[\s\S]*BEFORE DELETE ON managed_customer_identity_bindings/is',
        '/^CREATE TABLE IF NOT EXISTS managed_customer_identity_outbox\b/is',
        '/^CREATE TRIGGER trg_mci_outbox_insert_guard\b[\s\S]*BEFORE INSERT ON managed_customer_identity_outbox/is',
        '/^CREATE TRIGGER trg_mci_outbox_business_immutable\b[\s\S]*BEFORE UPDATE ON managed_customer_identity_outbox/is',
        '/^CREATE TRIGGER trg_mci_outbox_no_delete\b[\s\S]*BEFORE DELETE ON managed_customer_identity_outbox/is',
    ];
    if (count($statements) !== count($patterns)) return false;
    foreach ($patterns as $index => $pattern) {
        if (preg_match($pattern, $statements[$index]) !== 1) return false;
    }
    return preg_match_all('/\bCREATE\s+TABLE\b/i', implode("\n", $statements)) === 2
        && preg_match_all('/\bCREATE\s+TRIGGER\b/i', implode("\n", $statements)) === 5
        && preg_match('/\b(?:DROP|ALTER|TRUNCATE|RENAME|LOAD\s+DATA|INSERT\s+INTO\s+tenants|UPDATE\s+tenants)\b/i',
            implode("\n", $statements)) !== 1;
}

/** @return list<string> */
function mcio_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = mcio_normalize_sql($sql);
    $source = $requireExactBytes ? $sql : $normalized;
    $exec = mcio_exec_section($source);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_MCIO_MIGRATION_SIZE_BYTES) {
        $errors[] = 'full payload size mismatch';
    }
    if (strlen($source) > MP_MCIO_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_MCIO_MIGRATION_FULL_SHA256, hash('sha256', $source))) {
        $errors[] = 'full payload hash mismatch';
    }
    if (!hash_equals(MP_MCIO_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) {
        $errors[] = 'executable payload hash mismatch';
    }
    if (!mcio_payload_shape_ok(mcio_split_statements($exec))) {
        $errors[] = 'payload must contain only the two pins, two tables, and five ordered guards';
    }
    return array_values(array_unique($errors));
}

/** @return array<string,array<string,mixed>> */
function mcio_expected_binding_columns(): array
{
    return [
        'tenant_id'=>wfo_column('int unsigned',false,null),
        'suite_customer_id'=>wfo_column('char(36)',false,null,'','ascii_bin'),
        'identity_tenant_slug'=>wfo_column('varchar(63)',false,null,'','ascii_bin'),
        'weekly_report_email'=>wfo_column('varchar(190)',false,null,'','ascii_bin'),
        'owner_invite_email'=>wfo_column('varchar(190)',true,null,'','ascii_bin'),
        'owner_role'=>wfo_column('varchar(32)',false,'client_owner','','ascii_bin'),
        'created_at'=>wfo_column('datetime',false,'current_timestamp','default_generated'),
    ];
}

/** @return array<string,array<string,mixed>> */
function mcio_expected_outbox_columns(): array
{
    return [
        'id'=>wfo_column('bigint unsigned',false,null,'auto_increment'),
        'tenant_id'=>wfo_column('int unsigned',false,null),
        'suite_customer_id'=>wfo_column('char(36)',false,null,'','ascii_bin'),
        'event_id'=>wfo_column('char(36)',false,null,'','ascii_bin'),
        'source_version'=>wfo_column('int unsigned',false,null),
        'status'=>wfo_column("enum('active','inactive')",false,null,'','utf8mb4_bin'),
        'payload_json'=>wfo_column('mediumtext',false,null,'','utf8mb4_bin'),
        'attempts'=>wfo_column('int unsigned',false,'0'),
        'max_attempts'=>wfo_column('int unsigned',false,'10'),
        'error_code'=>wfo_column('varchar(64)',false,'','','ascii_bin'),
        'http_status'=>wfo_column('smallint unsigned',true,null),
        'next_attempt_at'=>wfo_column('datetime',false,null),
        'delivered_at'=>wfo_column('datetime',true,null),
        'dead_lettered_at'=>wfo_column('datetime',true,null),
        'created_at'=>wfo_column('datetime',false,'current_timestamp','default_generated'),
    ];
}

function mcio_expected_binding_indexes(): array
{
    return [
        'PRIMARY'=>wfo_index(['tenant_id','suite_customer_id'],true),
        'uq_mci_binding_customer'=>wfo_index(['suite_customer_id'],true),
        'uq_mci_binding_slug'=>wfo_index(['identity_tenant_slug'],true),
    ];
}

function mcio_expected_outbox_indexes(): array
{
    return [
        'PRIMARY'=>wfo_index(['id'],true),
        'ix_mci_outbox_due'=>wfo_index(['tenant_id','delivered_at','dead_lettered_at','next_attempt_at','id'],false),
        'uq_mci_outbox_event'=>wfo_index(['event_id'],true),
        'uq_mci_outbox_version'=>wfo_index(['tenant_id','suite_customer_id','source_version'],true),
    ];
}

function mcio_expected_binding_foreign_keys(string $schema): array
{
    return wfo_expected_foreign_key('fk_mci_binding_tenant', $schema);
}

function mcio_expected_outbox_foreign_keys(string $schema): array
{
    return ['fk_mci_outbox_binding'=>[
        'columns'=>['tenant_id','suite_customer_id'],
        'referenced_schema'=>$schema,
        'referenced_table'=>MP_MCIO_BINDING_TABLE,
        'referenced_columns'=>['tenant_id','suite_customer_id'],
        'update_rule'=>'NO ACTION',
        'delete_rule'=>'RESTRICT',
    ]];
}

function mcio_expected_binding_checks(): array
{
    $slug = "identity_tenant_slug REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'";
    foreach ([
        '8west','internal','admin','administrator','api','billing','support','help','security','login',
        'signup','account','accounts','system','root','staff','test','demo','www','mail','id','sso','auth',
    ] as $reserved) $slug .= " AND identity_tenant_slug <> '$reserved'";
    $email = "'^[a-z0-9.!#$%&''*+/=?^_{}|~-]+@[a-z0-9.-]+[.][a-z0-9-]+$'";
    return [
        'chk_mci_binding_customer_uuid'=>wfo_normalize_check(
            "suite_customer_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$' "
            . "AND suite_customer_id <> '4ebaeefa-b101-47f8-ac76-e49ab309d272'"
        ),
        'chk_mci_binding_slug'=>wfo_normalize_check($slug),
        'chk_mci_binding_report_email'=>wfo_normalize_check("weekly_report_email REGEXP $email"),
        'chk_mci_binding_invite_email'=>wfo_normalize_check(
            "owner_invite_email IS NULL OR owner_invite_email REGEXP $email"
        ),
        'chk_mci_binding_owner_role'=>wfo_normalize_check("owner_role = 'client_owner'"),
    ];
}

function mcio_expected_outbox_checks(): array
{
    return [
        'chk_mci_outbox_customer_uuid'=>wfo_normalize_check(
            "suite_customer_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$' "
            . "AND suite_customer_id <> '4ebaeefa-b101-47f8-ac76-e49ab309d272'"
        ),
        'chk_mci_outbox_event_uuid'=>wfo_normalize_check(
            "event_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'"
        ),
        'chk_mci_outbox_version'=>wfo_normalize_check('source_version > 0'),
        'chk_mci_outbox_attempts'=>wfo_normalize_check('max_attempts > 0 AND attempts <= max_attempts'),
        'chk_mci_outbox_http_status'=>wfo_normalize_check(
            'http_status IS NULL OR (http_status >= 100 AND http_status <= 599)'
        ),
        'chk_mci_outbox_delivery_terminal'=>wfo_normalize_check(
            'delivered_at IS NULL OR dead_lettered_at IS NULL'
        ),
        'chk_mci_outbox_error_code'=>wfo_normalize_check(
            "error_code = '' OR error_code REGEXP '^[a-z0-9_:-]{1,64}$'"
        ),
        'chk_mci_outbox_payload'=>wfo_normalize_check("payload_json <> ''"),
    ];
}

function mcio_normalize_trigger_statement(string $statement): string
{
    $normalized = '';
    $quote = null;
    $pendingSpace = false;
    $length = strlen($statement);
    for ($index = 0; $index < $length; $index++) {
        $character = $statement[$index];
        if ($quote === "'") {
            $normalized .= $character;
            if ($character === '\\' && $index + 1 < $length) {
                $normalized .= $statement[++$index];
            } elseif ($character === "'") {
                if ($index + 1 < $length && $statement[$index + 1] === "'") {
                    $normalized .= $statement[++$index];
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($quote === '"') {
            $normalized .= $character;
            if ($character === '\\' && $index + 1 < $length) {
                $normalized .= $statement[++$index];
            } elseif ($character === '"') {
                if ($index + 1 < $length && $statement[$index + 1] === '"') {
                    $normalized .= $statement[++$index];
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($quote === '`') {
            if ($character === '`') {
                if ($index + 1 < $length && $statement[$index + 1] === '`') {
                    $normalized .= '`';
                    $index++;
                } else {
                    $quote = null;
                }
            } else {
                $normalized .= $character;
            }
            continue;
        }
        if (ctype_space($character)) {
            $pendingSpace = $normalized !== '';
            continue;
        }
        if ($pendingSpace) {
            $normalized .= ' ';
            $pendingSpace = false;
        }
        if ($character === "'" || $character === '"') {
            $quote = $character;
            $normalized .= $character;
        } elseif ($character === '`') {
            $quote = '`';
        } else {
            $normalized .= $character;
        }
    }
    return trim($normalized);
}

/** @return null|array{name:string,timing:string,event:string,table:string,statement:string} */
function mcio_trigger_definition_from_create_statement(string $create): ?array
{
    if (preg_match(
        '/^CREATE\s+TRIGGER\s+([a-z0-9_]+)\s+(BEFORE|AFTER)\s+(INSERT|UPDATE|DELETE)'
            . '\s+ON\s+([a-z0-9_]+)\s+FOR\s+EACH\s+ROW\s+([\s\S]+)$/i',
        trim($create),
        $matches
    ) !== 1) return null;
    return [
        'name'=>strtolower($matches[1]),
        'timing'=>strtoupper($matches[2]),
        'event'=>strtoupper($matches[3]),
        'table'=>strtolower($matches[4]),
        'statement'=>mcio_normalize_trigger_statement($matches[5]),
    ];
}

/** @return array<string,array{timing:string,event:string,statement:string}> */
function mcio_trigger_signature(PDO $pdo, string $schema, string $table): array
{
    $st = $pdo->prepare('SELECT TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
        FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $st->execute([$schema, $table]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string)$row['TRIGGER_NAME']] = [
            'timing'=>strtoupper((string)$row['ACTION_TIMING']),
            'event'=>strtoupper((string)$row['EVENT_MANIPULATION']),
            'statement'=>mcio_normalize_trigger_statement((string)$row['ACTION_STATEMENT']),
        ];
    }
    return $out;
}

/** @return array<string,string> */
function mcio_expected_trigger_owners(): array
{
    return [
        'trg_mci_binding_no_delete'=>MP_MCIO_BINDING_TABLE,
        'trg_mci_binding_no_update'=>MP_MCIO_BINDING_TABLE,
        'trg_mci_outbox_business_immutable'=>MP_MCIO_OUTBOX_TABLE,
        'trg_mci_outbox_insert_guard'=>MP_MCIO_OUTBOX_TABLE,
        'trg_mci_outbox_no_delete'=>MP_MCIO_OUTBOX_TABLE,
    ];
}

/** @return list<string> */
function mcio_reserved_trigger_owner_mismatches(PDO $pdo, string $schema): array
{
    $st = $pdo->prepare('SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? ORDER BY TRIGGER_NAME');
    $st->execute([$schema]);
    $expected = mcio_expected_trigger_owners();
    $mismatches = [];
    foreach ($st->fetchAll() as $row) {
        $name = strtolower((string)$row['TRIGGER_NAME']);
        if (!array_key_exists($name, $expected)) continue;
        $owner = strtolower((string)$row['EVENT_OBJECT_TABLE']);
        if ($owner !== $expected[$name]) {
            $mismatches[] = "reserved trigger $name belongs to unexpected table";
        }
    }
    return array_values(array_unique($mismatches));
}

/** @return array<string,array{timing:string,event:string,action_sha256:string}> */
function mcio_expected_trigger_signatures(string $table): array
{
    return $table === MP_MCIO_BINDING_TABLE ? [
        'trg_mci_binding_no_delete'=>['timing'=>'BEFORE','event'=>'DELETE',
            'action_sha256'=>'4aaa954a9b655f5294d9971d999bbe4b4d29b28ed07dbf366e40eea554482cfd'],
        'trg_mci_binding_no_update'=>['timing'=>'BEFORE','event'=>'UPDATE',
            'action_sha256'=>'4aaa954a9b655f5294d9971d999bbe4b4d29b28ed07dbf366e40eea554482cfd'],
    ] : [
        'trg_mci_outbox_business_immutable'=>['timing'=>'BEFORE','event'=>'UPDATE',
            'action_sha256'=>'dc938865e2170402f401022bdfd06ca20ea81234188e2a7a61df255a16436a5a'],
        'trg_mci_outbox_insert_guard'=>['timing'=>'BEFORE','event'=>'INSERT',
            'action_sha256'=>'99c6f12893994667e429033e55d5a7adca268423fbabc3318def326bee162572'],
        'trg_mci_outbox_no_delete'=>['timing'=>'BEFORE','event'=>'DELETE',
            'action_sha256'=>'93f2d394f8e7adc5b4068a8ae5474c77dd6b06f5be25fa15fadad472f36d7337'],
    ];
}

/** @return list<string> */
function mcio_trigger_mismatches(array $actual, string $table): array
{
    $expected = mcio_expected_trigger_signatures($table);
    if (array_keys($actual) !== array_keys($expected)) return ['trigger names mismatch'];
    $mismatches = [];
    foreach ($expected as $name => $rule) {
        if (($actual[$name]['timing'] ?? null) !== $rule['timing']
            || ($actual[$name]['event'] ?? null) !== $rule['event']) {
            $mismatches[] = "$name timing/event mismatch";
            continue;
        }
        $statement = mcio_normalize_trigger_statement((string)($actual[$name]['statement'] ?? ''));
        if (!hash_equals($rule['action_sha256'], hash('sha256', $statement))) {
            $mismatches[] = "$name body mismatch";
        }
    }
    return $mismatches;
}

/** @return list<string> */
function mcio_table_mismatches(
    array $actual,
    array $columns,
    array $indexes,
    array $foreignKeys,
    array $checks,
    array $triggers,
    string $table
): array {
    if (($actual['exists'] ?? false) !== true) return ['table is absent'];
    $mismatches = [];
    if (($actual['meta'] ?? null) !== ['engine'=>'innodb','collation'=>'utf8mb4_bin']) {
        $mismatches[] = 'table metadata mismatch';
    }
    if (($actual['columns'] ?? null) !== $columns) $mismatches[] = 'columns mismatch';
    if (($actual['indexes'] ?? null) !== $indexes) $mismatches[] = 'indexes mismatch';
    if (($actual['foreign_keys'] ?? null) !== $foreignKeys) $mismatches[] = 'foreign keys mismatch';
    $actualChecks = $actual['checks'] ?? null;
    $expectedChecks = [];
    foreach ($checks as $name => $clause) $expectedChecks[$name] = ['clause'=>$clause,'enforced'=>true];
    if (is_array($actualChecks)) ksort($actualChecks);
    ksort($expectedChecks);
    if ($actualChecks !== $expectedChecks) $mismatches[] = 'checks mismatch';
    array_push($mismatches, ...mcio_trigger_mismatches($triggers, $table));
    return $mismatches;
}

/** @return array<string,mixed> */
function mcio_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites = array_merge(
        wfo_tenants_prerequisite_mismatches($pdo, $schema),
        mcio_reserved_trigger_owner_mismatches($pdo, $schema)
    );
    $binding = wfo_table_signature($pdo, $schema, MP_MCIO_BINDING_TABLE);
    $outbox = wfo_table_signature($pdo, $schema, MP_MCIO_OUTBOX_TABLE);
    $bindingExists = ($binding['exists'] ?? false) === true;
    $outboxExists = ($outbox['exists'] ?? false) === true;
    $bindingTriggers = $bindingExists
        ? mcio_trigger_signature($pdo, $schema, MP_MCIO_BINDING_TABLE) : [];
    $outboxTriggers = $outboxExists
        ? mcio_trigger_signature($pdo, $schema, MP_MCIO_OUTBOX_TABLE) : [];
    $bindingMismatches = $bindingExists ? mcio_table_mismatches(
        $binding,
        mcio_expected_binding_columns(),
        mcio_expected_binding_indexes(),
        mcio_expected_binding_foreign_keys($schema),
        mcio_expected_binding_checks(),
        $bindingTriggers,
        MP_MCIO_BINDING_TABLE
    ) : [];
    $outboxMismatches = $outboxExists ? mcio_table_mismatches(
        $outbox,
        mcio_expected_outbox_columns(),
        mcio_expected_outbox_indexes(),
        mcio_expected_outbox_foreign_keys($schema),
        mcio_expected_outbox_checks(),
        $outboxTriggers,
        MP_MCIO_OUTBOX_TABLE
    ) : [];
    $bindingRows = wfo_table_count($pdo, MP_MCIO_BINDING_TABLE, $bindingExists);
    $outboxRows = wfo_table_count($pdo, MP_MCIO_OUTBOX_TABLE, $outboxExists);
    $state = 'DRIFT';
    if ($prerequisites === [] && !$bindingExists && !$outboxExists) $state = 'S0';
    elseif ($prerequisites === [] && $bindingExists && !$outboxExists
        && $bindingMismatches === [] && $bindingRows === 0) $state = 'S1';
    elseif ($prerequisites === [] && $bindingExists && $outboxExists
        && $bindingMismatches === [] && $outboxMismatches === []) $state = 'S2';
    $mismatches = $prerequisites;
    if ($bindingExists) foreach ($bindingMismatches as $item) $mismatches[] = 'binding ' . $item;
    elseif ($outboxExists) $mismatches[] = 'binding table absent while outbox exists';
    if ($outboxExists) foreach ($outboxMismatches as $item) $mismatches[] = 'outbox ' . $item;
    if ($state === 'DRIFT' && $mismatches === []) {
        $mismatches[] = 'mixed, populated partial, or malformed migration state';
    }
    return [
        'recovery_state'=>$state,
        'table_exists'=>$outboxExists,
        'column_exists'=>$bindingExists,
        'column_ok'=>$bindingExists && $bindingMismatches === [],
        'schema_ok'=>$state === 'S2',
        'partial_create_ok'=>$state === 'S1',
        'drift'=>$state === 'DRIFT',
        'prerequisites_ok'=>$prerequisites === [],
        'binding_row_count'=>$bindingRows,
        'outbox_row_count'=>$outboxRows,
        'row_count'=>$bindingRows + $outboxRows,
        'row_count_is_managed_customer_identity_object_count'=>true,
        'mismatches'=>array_slice(array_values(array_unique($mismatches)), 0, 40),
    ];
}

/** @param list<string> $statements */
function mcio_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!mcio_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pre = mcio_migration_snapshot($pdo, $schema);
    $state = (string)$pre['recovery_state'];
    if ($state === 'S2') throw new UnexpectedValueException('existing final schema');
    if ($state === 'DRIFT') throw new UnexpectedValueException('existing object drift');
    if ($state === 'S0') {
        foreach (array_slice($statements, 2, 3) as $statement) $pdo->exec($statement);
        $checkpoint = mcio_migration_snapshot($pdo, $schema);
        if (($checkpoint['recovery_state'] ?? null) !== 'S1'
            || ($checkpoint['row_count'] ?? -1) !== 0) {
            throw new RuntimeException('post-binding S1 checkpoint verification failed');
        }
    }
    foreach (array_slice($statements, 5, 4) as $statement) $pdo->exec($statement);
    $post = mcio_migration_snapshot($pdo, $schema);
    if (($post['recovery_state'] ?? null) !== 'S2'
        || ($post['schema_ok'] ?? false) !== true
        || ($post['row_count'] ?? -1) !== 0) {
        throw new RuntimeException('post-apply exact empty S2 verification failed');
    }
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>$state];
}

function mcio_migration_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_MCIO_MIGRATION_LOCK]) && (int)$st->fetchColumn() === 1;
}

function mcio_migration_unlock(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_MCIO_MIGRATION_LOCK]);
    } catch (Throwable $e) { }
}

/** @return list<string> */
function mcio_manifest_errors(array $manifest): array
{
    $keys = ['kind','schemaVersion','migrationId','targetSha','repoPath','fileName',
        'fullSha256','execSha256','mode','sizeBytes'];
    if (array_keys($manifest) !== $keys) return ['manifest key set or order mismatch'];
    $errors = [];
    if (($manifest['kind'] ?? null) !== 'milepost-migration-package') $errors[] = 'manifest kind mismatch';
    if (($manifest['schemaVersion'] ?? null) !== '1.0.0') $errors[] = 'manifest schema version mismatch';
    if (($manifest['migrationId'] ?? null) !== MP_MCIO_MIGRATION_ID) $errors[] = 'manifest id mismatch';
    if (($manifest['repoPath'] ?? null) !== MP_MCIO_MIGRATION_REPO_PATH) $errors[] = 'manifest path mismatch';
    if (($manifest['fileName'] ?? null) !== basename(MP_MCIO_MIGRATION_REPO_PATH)) {
        $errors[] = 'manifest filename mismatch';
    }
    if (($manifest['fullSha256'] ?? null) !== MP_MCIO_MIGRATION_FULL_SHA256) $errors[] = 'manifest full hash mismatch';
    if (($manifest['execSha256'] ?? null) !== MP_MCIO_MIGRATION_EXEC_SHA256) $errors[] = 'manifest executable hash mismatch';
    if (($manifest['mode'] ?? null) !== MP_MCIO_MIGRATION_MODE) $errors[] = 'manifest mode mismatch';
    if (($manifest['sizeBytes'] ?? null) !== MP_MCIO_MIGRATION_SIZE_BYTES) $errors[] = 'manifest size mismatch';
    if (!is_string($manifest['targetSha'] ?? null)
        || preg_match('/^[0-9a-f]{40}$/D', (string)$manifest['targetSha']) !== 1) {
        $errors[] = 'manifest target SHA mismatch';
    }
    return $errors;
}
