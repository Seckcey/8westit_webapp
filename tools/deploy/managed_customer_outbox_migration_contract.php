<?php
/**
 * Exact payload, prerequisite, schema, and recovery contract for the managed-customer outbox migration.
 *
 * This file is intentionally independent of the portal bootstrap. The protected runner can inspect an
 * unmigrated production database without loading application code, and no function here prints credentials.
 */
declare(strict_types=1);

const MP_MCO_MIGRATION_ID = 'managed_customer_outbox';
const MP_MCO_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-26_managed_customer_outbox.sql';
const MP_MCO_MIGRATION_TABLE = 'managed_customer_outbox';
const MP_MCO_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_MCO_MIGRATION_FULL_SHA256 = '0b8386d743e2f225d08246c299edfb4fc305d9d323b8b46e5c60682a34313f2f';
const MP_MCO_MIGRATION_EXEC_SHA256 = '725148ff77576f05524378c636fcb326b514f293a4c713284c7ad971144b320f';
const MP_MCO_MIGRATION_MODE = '100644';
const MP_MCO_MIGRATION_SIZE_BYTES = 2637;
const MP_MCO_MIGRATION_MAX_BYTES = 65536;
const MP_MCO_MIGRATION_LOCK = 'milepost:migration:managed_customer_outbox';
const MP_MCO_APPLY_CONFIRMATION = 'APPLY MILEPOST MANAGED CUSTOMER OUTBOX MIGRATION';
const MP_MCO_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST MANAGED CUSTOMER OUTBOX TOOLS FOR ';

function mco_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function mco_exec_section(string $sql): string
{
    $sql = mco_normalize_sql($sql);
    $at = strpos($sql, MP_MCO_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function mco_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', mco_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function mco_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 4
        || $statements[0] !== rtrim(MP_MCO_MIGRATION_START_MARKER, ';')
        || $statements[1] !== "SET time_zone = '+00:00'"
        || preg_match('/^ALTER\s+TABLE\s+clients\b/i', $statements[2]) !== 1
        || preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+managed_customer_outbox\b/i', $statements[3]) !== 1) {
        return false;
    }
    if (preg_match_all('/\bADD\s+COLUMN\b/i', $statements[2]) !== 2
        || preg_match_all('/\bADD\s+UNIQUE\s+KEY\b/i', $statements[2]) !== 1
        || preg_match_all('/\bADD\s+CONSTRAINT\b/i', $statements[2]) !== 1) {
        return false;
    }
    $ddl = $statements[2] . "\n" . $statements[3];
    return preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|CHANGE|MODIFY)\b/i', $ddl) !== 1;
}

/** @return list<string> */
function mco_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = mco_normalize_sql($sql);
    $source = $requireExactBytes ? $sql : $normalized;
    $execAt = strpos($source, MP_MCO_MIGRATION_START_MARKER);
    $exec = $execAt === false ? '' : substr($source, $execAt);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_MCO_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_MCO_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_MCO_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_MCO_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) $errors[] = 'executable payload hash mismatch';
    if (!mco_payload_shape_ok(mco_split_statements($exec))) {
        $errors[] = 'payload must contain two session pins, one additive clients ALTER, and one additive outbox CREATE';
    }
    return array_values(array_unique($errors));
}

/** @return list<array{0:string,1:string}>|null */
function mco_check_tokens(string $clause): ?array
{
    $clause = str_replace('`', '', $clause);
    $tokens = [];
    $offset = 0;
    $length = strlen($clause);
    while ($offset < $length) {
        $tail = substr($clause, $offset);
        if (preg_match('/\A\s*(?:(<=|>=|<>|!=|=|<|>)|([A-Za-z_][A-Za-z0-9_]*)|([0-9]+)|(\()|(\)))/', $tail, $m) !== 1) {
            return null;
        }
        $offset += strlen($m[0]);
        if (($m[1] ?? '') !== '') $tokens[] = ['op', $m[1] === '<>' ? '!=' : $m[1]];
        elseif (($m[2] ?? '') !== '') $tokens[] = ['word', strtolower($m[2])];
        elseif (($m[3] ?? '') !== '') $tokens[] = ['number', ltrim($m[3], '0') === '' ? '0' : ltrim($m[3], '0')];
        elseif (($m[4] ?? '') !== '') $tokens[] = ['left', '('];
        else $tokens[] = ['right', ')'];
    }
    return $tokens;
}

final class McoCheckParser
{
    /** @param list<array{0:string,1:string}> $tokens */
    public function __construct(private array $tokens, private int $position = 0) { }

    public function parse(): ?array
    {
        try {
            $node = $this->parseOr();
            return $this->position === count($this->tokens) ? $node : null;
        } catch (RuntimeException $e) {
            return null;
        }
    }

    private function current(string $kind, ?string $value = null): bool
    {
        $token = $this->tokens[$this->position] ?? null;
        return is_array($token) && $token[0] === $kind && ($value === null || $token[1] === $value);
    }

    private function take(string $kind, ?string $value = null): array
    {
        if (!$this->current($kind, $value)) throw new RuntimeException('invalid check expression');
        return $this->tokens[$this->position++];
    }

    private function parseOr(): array
    {
        $node = $this->parseAnd();
        while ($this->current('word', 'or')) {
            $this->position++;
            $node = ['or', $node, $this->parseAnd()];
        }
        return $node;
    }

    private function parseAnd(): array
    {
        $node = $this->parsePredicate();
        while ($this->current('word', 'and')) {
            $this->position++;
            $node = ['and', $node, $this->parsePredicate()];
        }
        return $node;
    }

    private function parsePredicate(): array
    {
        if ($this->current('left')) {
            $this->position++;
            $node = $this->parseOr();
            $this->take('right');
            return $node;
        }
        $identifier = $this->take('word')[1];
        if ($this->current('word', 'is')) {
            $this->position++;
            $not = false;
            if ($this->current('word', 'not')) { $this->position++; $not = true; }
            $this->take('word', 'null');
            return [$not ? 'is_not_null' : 'is_null', $identifier];
        }
        $operator = $this->take('op')[1];
        if ($this->current('word')) $right = ['identifier', $this->take('word')[1]];
        elseif ($this->current('number')) $right = ['number', $this->take('number')[1]];
        else throw new RuntimeException('invalid check operand');
        return ['compare', $operator, ['identifier', $identifier], $right];
    }
}

function mco_parse_check_clause(string $clause): ?array
{
    $tokens = mco_check_tokens($clause);
    return $tokens === null ? null : (new McoCheckParser($tokens))->parse();
}

function mco_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $value = strtolower(trim((string)$value));
    while (strlen($value) > 1 && $value[0] === '(' && $value[strlen($value) - 1] === ')') {
        $value = trim(substr($value, 1, -1));
    }
    return $value === 'current_timestamp()' ? 'current_timestamp' : $value;
}

function mco_normalize_extra(string $extra): string
{
    $parts = preg_split('/\s+/', strtolower(trim($extra)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    sort($parts, SORT_STRING);
    return implode(' ', $parts);
}

function mco_column(string $type, bool $nullable, mixed $default, string $extra = '', string $collation = ''): array
{
    return [
        'type' => strtolower($type),
        'nullable' => $nullable,
        'default' => mco_normalize_default($default),
        'extra' => mco_normalize_extra($extra),
        'collation' => strtolower($collation),
    ];
}

/** @return array<string,array<string,mixed>> */
function mco_expected_outbox_columns(): array
{
    return [
        'id' => mco_column('bigint unsigned', false, null, 'auto_increment'),
        'tenant_id' => mco_column('int unsigned', false, null),
        'suite_customer_id' => mco_column('char(36)', false, null, '', 'ascii_bin'),
        'event_id' => mco_column('char(36)', false, null, '', 'ascii_bin'),
        'source_version' => mco_column('int unsigned', false, null),
        'status' => mco_column("enum('active','inactive')", false, null, '', 'utf8mb4_bin'),
        'payload_json' => mco_column('mediumtext', false, null, '', 'utf8mb4_bin'),
        'attempts' => mco_column('int unsigned', false, '0'),
        'max_attempts' => mco_column('int unsigned', false, '10'),
        'last_error' => mco_column('varchar(64)', false, '', '', 'utf8mb4_bin'),
        'last_http_status' => mco_column('smallint unsigned', true, null),
        'next_attempt_at' => mco_column('datetime', false, null),
        'delivered_at' => mco_column('datetime', true, null),
        'dead_lettered_at' => mco_column('datetime', true, null),
        'created_at' => mco_column('datetime', false, 'current_timestamp', 'default_generated'),
    ];
}

function mco_index(array $columns, bool $unique): array
{
    return [
        'unique' => $unique,
        'type' => 'BTREE',
        'visible' => true,
        'parts' => array_map(static fn(string $column): array => [
            'column' => $column, 'expression' => null, 'sub_part' => null, 'order' => 'A',
        ], $columns),
    ];
}

/** @return array<string,array<string,mixed>> */
function mco_expected_outbox_indexes(): array
{
    return [
        'PRIMARY' => mco_index(['id'], true),
        'ix_managed_customer_due' => mco_index(
            ['tenant_id', 'delivered_at', 'dead_lettered_at', 'next_attempt_at', 'id'], false
        ),
        'uq_managed_customer_event' => mco_index(['event_id'], true),
        'uq_managed_customer_version' => mco_index(['suite_customer_id', 'source_version'], true),
    ];
}

/** @return array<string,array<string,mixed>> */
function mco_expected_outbox_foreign_keys(string $schema): array
{
    return [
        'fk_managed_customer_outbox_tenant' => [
            'columns' => ['tenant_id'],
            'referenced_schema' => $schema,
            'referenced_table' => 'tenants',
            'referenced_columns' => ['id'],
            'update_rule' => 'NO ACTION',
            'delete_rule' => 'RESTRICT',
        ],
    ];
}

/** @return array<string,array<string,mixed>> */
function mco_expected_outbox_checks(): array
{
    return [
        'chk_managed_customer_attempts' => [
            'clause' => mco_parse_check_clause('max_attempts > 0 AND attempts <= max_attempts'),
            'enforced' => true,
        ],
        'chk_managed_customer_source_version' => [
            'clause' => mco_parse_check_clause('source_version > 0'),
            'enforced' => true,
        ],
    ];
}

/** @return array<string,mixed> */
function mco_expected_outbox_signature(string $schema = 'synthetic'): array
{
    return [
        'meta' => ['engine' => 'innodb', 'collation' => 'utf8mb4_bin'],
        'columns' => mco_expected_outbox_columns(),
        'indexes' => mco_expected_outbox_indexes(),
        'foreign_keys' => mco_expected_outbox_foreign_keys($schema),
        'checks' => mco_expected_outbox_checks(),
        'triggers' => [],
    ];
}

/** @return array<string,array<string,mixed>> */
function mco_expected_client_foreign_keys(string $schema = 'synthetic'): array
{
    return [
        'fk_clients_tenant' => [
            'columns' => ['tenant_id'],
            'referenced_schema' => $schema,
            'referenced_table' => 'tenants',
            'referenced_columns' => ['id'],
            'update_rule' => 'NO ACTION',
            'delete_rule' => 'RESTRICT',
        ],
    ];
}

function mco_table_exists(PDO $pdo, string $schema, string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() === 1;
}

/** @return array<string,array<string,mixed>> */
function mco_foreign_key_signature(PDO $pdo, string $schema, string $table): array
{
    $foreignKeys = [];
    $st = $pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,k.ORDINAL_POSITION,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['CONSTRAINT_NAME'];
        $foreignKeys[$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $foreignKeys[$name]['referenced_schema'] = (string)$row['REFERENCED_TABLE_SCHEMA'];
        $foreignKeys[$name]['referenced_table'] = (string)$row['REFERENCED_TABLE_NAME'];
        $foreignKeys[$name]['referenced_columns'][] = (string)$row['REFERENCED_COLUMN_NAME'];
        $foreignKeys[$name]['update_rule'] = strtoupper((string)$row['UPDATE_RULE']);
        $foreignKeys[$name]['delete_rule'] = strtoupper((string)$row['DELETE_RULE']);
    }
    ksort($foreignKeys, SORT_STRING);
    return $foreignKeys;
}

function mco_privilege_list_includes_trigger(string $privileges): bool
{
    return preg_match(
        '/(?:^|,\s*)(?:TRIGGER|ALL(?:\s+PRIVILEGES)?)(?:\s*(?:,|$))/i',
        trim($privileges)
    ) === 1;
}

function mco_privilege_scope_covers_schema(string $scope, string $schema): bool
{
    $scope = trim($scope);
    if ($scope === '*.*') return true;
    if (preg_match('/^(`(?:``|[^`])+`|[A-Za-z0-9_$-]+)\.\*$/D', $scope, $match) !== 1) {
        return false;
    }
    $scopedSchema = (string)$match[1];
    if (str_starts_with($scopedSchema, '`')) {
        $scopedSchema = str_replace('``', '`', substr($scopedSchema, 1, -1));
    }
    return $scopedSchema === $schema;
}

/** @param list<string> $grantLines */
function mco_grants_prove_schema_trigger(array $grantLines, string $schema): bool
{
    foreach ($grantLines as $line) {
        if (preg_match('/^REVOKE\s+(.+?)\s+ON\s+(.+?)\s+FROM\s+/i', trim($line), $match) === 1
            && mco_privilege_list_includes_trigger((string)$match[1])
            && mco_privilege_scope_covers_schema((string)$match[2], $schema)) {
            return false;
        }
    }
    foreach ($grantLines as $line) {
        if (preg_match('/^GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', trim($line), $match) === 1
            && mco_privilege_list_includes_trigger((string)$match[1])
            && mco_privilege_scope_covers_schema((string)$match[2], $schema)) {
            return true;
        }
    }
    return false;
}

/** @return list<string> */
function mco_effective_grant_lines(PDO $pdo): array
{
    $rows = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_NUM);
    $grantLines = [];
    foreach ($rows as $row) {
        if (count($row) !== 1 || !isset($row[0]) || !is_string($row[0]) || trim($row[0]) === '') {
            throw new RuntimeException('effective MySQL grants are not trustworthy');
        }
        $grantLines[] = trim($row[0]);
    }
    if ($grantLines === []) throw new RuntimeException('effective MySQL grants are not observable');
    return $grantLines;
}

function mco_require_schema_trigger_privilege(PDO $pdo, string $schema): void
{
    if (!mco_grants_prove_schema_trigger(mco_effective_grant_lines($pdo), $schema)) {
        throw new RuntimeException('effective schema TRIGGER privilege is not proven');
    }
}

/** @return list<string> */
function mco_trigger_names(PDO $pdo, string $schema, string $table): array
{
    $st = $pdo->prepare('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $st->execute([$schema, $table]);
    return array_values(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
}

/** @return array<string,mixed> */
function mco_table_signature(PDO $pdo, string $schema, string $table): array
{
    $signature = ['meta' => [], 'columns' => [], 'indexes' => [], 'foreign_keys' => [], 'checks' => [], 'triggers' => []];
    $st = $pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    $meta = $st->fetch();
    if (is_array($meta)) {
        $signature['meta'] = [
            'engine' => strtolower((string)$meta['ENGINE']),
            'collation' => strtolower((string)$meta['TABLE_COLLATION']),
        ];
    }

    $st = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $signature['columns'][(string)$row['COLUMN_NAME']] = mco_column(
            (string)$row['COLUMN_TYPE'], strcasecmp((string)$row['IS_NULLABLE'], 'YES') === 0,
            $row['COLUMN_DEFAULT'], (string)$row['EXTRA'], (string)($row['COLLATION_NAME'] ?? '')
        );
    }

    $st = $pdo->prepare('SELECT INDEX_NAME,COLUMN_NAME,EXPRESSION,NON_UNIQUE,INDEX_TYPE,IS_VISIBLE,SEQ_IN_INDEX,SUB_PART,COLLATION FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['INDEX_NAME'];
        $signature['indexes'][$name]['unique'] = (int)$row['NON_UNIQUE'] === 0;
        $signature['indexes'][$name]['type'] = strtoupper((string)$row['INDEX_TYPE']);
        $signature['indexes'][$name]['visible'] = strcasecmp((string)$row['IS_VISIBLE'], 'YES') === 0;
        $signature['indexes'][$name]['parts'][] = [
            'column' => $row['COLUMN_NAME'] === null ? null : (string)$row['COLUMN_NAME'],
            'expression' => $row['EXPRESSION'] === null ? null : (string)$row['EXPRESSION'],
            'sub_part' => $row['SUB_PART'] === null ? null : (int)$row['SUB_PART'],
            'order' => (string)($row['COLLATION'] ?? ''),
        ];
    }
    ksort($signature['indexes'], SORT_STRING);

    $signature['foreign_keys'] = mco_foreign_key_signature($pdo, $schema, $table);

    $st = $pdo->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK' ORDER BY tc.CONSTRAINT_NAME");
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $signature['checks'][(string)$row['CONSTRAINT_NAME']] = [
            'clause' => mco_parse_check_clause((string)$row['CHECK_CLAUSE']),
            'enforced' => strcasecmp((string)$row['ENFORCED'], 'YES') === 0,
        ];
    }
    $signature['triggers'] = mco_trigger_names($pdo, $schema, $table);
    return $signature;
}

/** @return list<string> */
function mco_outbox_signature_mismatches(array $actual, string $schema = 'synthetic'): array
{
    $expected = mco_expected_outbox_signature($schema);
    $mismatches = [];
    foreach (['meta', 'columns', 'indexes', 'foreign_keys', 'checks', 'triggers'] as $part) {
        if (($actual[$part] ?? null) !== $expected[$part]) $mismatches[] = "outbox $part mismatch";
    }
    return $mismatches;
}

/** @return array<string,mixed> */
function mco_client_target_signature(PDO $pdo, string $schema): array
{
    $actual = ['columns' => [], 'notes_ordinal' => null, 'indexes' => [], 'foreign_keys' => [], 'checks' => [], 'triggers' => []];
    $st = $pdo->prepare("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME,ORDINAL_POSITION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='clients' AND COLUMN_NAME IN ('notes','suite_customer_id','suite_customer_version') ORDER BY ORDINAL_POSITION");
    $st->execute([$schema]);
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['COLUMN_NAME'];
        if ($name === 'notes') { $actual['notes_ordinal'] = (int)$row['ORDINAL_POSITION']; continue; }
        $actual['columns'][$name] = mco_column(
            (string)$row['COLUMN_TYPE'], strcasecmp((string)$row['IS_NULLABLE'], 'YES') === 0,
            $row['COLUMN_DEFAULT'], (string)$row['EXTRA'], (string)($row['COLLATION_NAME'] ?? '')
        ) + ['ordinal' => (int)$row['ORDINAL_POSITION']];
    }

    $st = $pdo->prepare("SELECT INDEX_NAME,COLUMN_NAME,EXPRESSION,NON_UNIQUE,INDEX_TYPE,IS_VISIBLE,SEQ_IN_INDEX,SUB_PART,COLLATION FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME='clients' ORDER BY INDEX_NAME,SEQ_IN_INDEX");
    $st->execute([$schema]);
    $allIndexes = [];
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['INDEX_NAME'];
        $allIndexes[$name]['unique'] = (int)$row['NON_UNIQUE'] === 0;
        $allIndexes[$name]['type'] = strtoupper((string)$row['INDEX_TYPE']);
        $allIndexes[$name]['visible'] = strcasecmp((string)$row['IS_VISIBLE'], 'YES') === 0;
        $allIndexes[$name]['parts'][] = [
            'column' => $row['COLUMN_NAME'] === null ? null : (string)$row['COLUMN_NAME'],
            'expression' => $row['EXPRESSION'] === null ? null : (string)$row['EXPRESSION'],
            'sub_part' => $row['SUB_PART'] === null ? null : (int)$row['SUB_PART'],
            'order' => (string)($row['COLLATION'] ?? ''),
        ];
    }
    foreach ($allIndexes as $name => $index) {
        $columns = array_column($index['parts'], 'column');
        $targetsManagedExpression = false;
        foreach (array_column($index['parts'], 'expression') as $expression) {
            if (is_string($expression)
                && (stripos($expression, 'suite_customer_id') !== false
                    || stripos($expression, 'suite_customer_version') !== false)) {
                $targetsManagedExpression = true;
                break;
            }
        }
        if ($name === 'uq_clients_suite_customer_id'
            || in_array('suite_customer_id', $columns, true)
            || in_array('suite_customer_version', $columns, true)
            || $targetsManagedExpression) {
            $actual['indexes'][$name] = $index;
        }
    }
    ksort($actual['indexes'], SORT_STRING);

    $st = $pdo->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME='clients' AND tc.CONSTRAINT_TYPE='CHECK' ORDER BY tc.CONSTRAINT_NAME");
    $st->execute([$schema]);
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['CONSTRAINT_NAME'];
        $clause = (string)$row['CHECK_CLAUSE'];
        if ($name === 'chk_clients_suite_customer_pair' || stripos($clause, 'suite_customer_') !== false) {
            $actual['checks'][$name] = [
                'clause' => mco_parse_check_clause($clause),
                'enforced' => strcasecmp((string)$row['ENFORCED'], 'YES') === 0,
            ];
        }
    }
    $actual['foreign_keys'] = mco_foreign_key_signature($pdo, $schema, 'clients');
    $actual['triggers'] = mco_trigger_names($pdo, $schema, 'clients');
    return $actual;
}

function mco_expected_client_check(): array
{
    return [
        'chk_clients_suite_customer_pair' => [
            'clause' => mco_parse_check_clause('(suite_customer_id IS NULL AND suite_customer_version = 0) OR (suite_customer_id IS NOT NULL AND suite_customer_version > 0)'),
            'enforced' => true,
        ],
    ];
}

/** @return list<string> */
function mco_client_target_mismatches(array $actual, string $schema = 'synthetic'): array
{
    $mismatches = [];
    $columns = $actual['columns'] ?? [];
    if (array_keys($columns) !== ['suite_customer_id', 'suite_customer_version']) {
        $mismatches[] = 'clients managed-customer column set or order mismatch';
    } else {
        $id = $columns['suite_customer_id'];
        $version = $columns['suite_customer_version'];
        $idSpec = $id; unset($idSpec['ordinal']);
        $versionSpec = $version; unset($versionSpec['ordinal']);
        if ($idSpec !== mco_column('char(36)', true, null, '', 'ascii_bin')) {
            $mismatches[] = 'clients suite_customer_id column mismatch';
        }
        if ($versionSpec !== mco_column('int unsigned', false, '0')) {
            $mismatches[] = 'clients suite_customer_version column mismatch';
        }
        $notesOrdinal = $actual['notes_ordinal'] ?? null;
        if (!is_int($notesOrdinal) || ($id['ordinal'] ?? null) !== $notesOrdinal + 1
            || ($version['ordinal'] ?? null) !== ($id['ordinal'] ?? 0) + 1) {
            $mismatches[] = 'clients managed-customer column adjacency mismatch';
        }
    }
    if (($actual['indexes'] ?? null) !== [
        'uq_clients_suite_customer_id' => mco_index(['suite_customer_id'], true),
    ]) $mismatches[] = 'clients managed-customer index set mismatch';
    if (($actual['foreign_keys'] ?? null) !== mco_expected_client_foreign_keys($schema)) {
        $mismatches[] = 'clients foreign key set mismatch';
    }
    if (($actual['checks'] ?? null) !== mco_expected_client_check()) {
        $mismatches[] = 'clients managed-customer check constraint mismatch';
    }
    if (($actual['triggers'] ?? null) !== []) $mismatches[] = 'clients trigger set mismatch';
    return $mismatches;
}

/** @return list<string> */
function mco_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    $mismatches = [];
    foreach (['clients', 'tenants'] as $table) {
        $st = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
        $st->execute([$schema, $table]);
        $engine = $st->fetchColumn();
        if ($engine === false) { $mismatches[] = "$table table missing"; continue; }
        if (strcasecmp((string)$engine, 'InnoDB') !== 0) $mismatches[] = "$table engine mismatch";
    }
    foreach ([['clients', 'id'], ['clients', 'tenant_id'], ['tenants', 'id']] as [$table, $column]) {
        $st = $pdo->prepare('SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?');
        $st->execute([$schema, $table, $column]);
        $row = $st->fetch();
        if (!is_array($row) || strtolower((string)$row['COLUMN_TYPE']) !== 'int unsigned'
            || strcasecmp((string)$row['IS_NULLABLE'], 'NO') !== 0) {
            $mismatches[] = "$table.$column is not exact int unsigned non-null";
        }
    }
    $st = $pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='clients' AND COLUMN_NAME='notes'");
    $st->execute([$schema]);
    $notes = $st->fetch();
    if (!is_array($notes) || strtolower((string)$notes['COLUMN_TYPE']) !== 'text'
        || strcasecmp((string)$notes['IS_NULLABLE'], 'YES') !== 0) {
        $mismatches[] = 'clients.notes prerequisite mismatch';
    }
    foreach (['clients', 'tenants'] as $table) {
        $st = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
        $st->execute([$schema, $table]);
        if ($st->fetchAll(PDO::FETCH_COLUMN) !== ['id']) $mismatches[] = "$table primary key mismatch";
    }
    if (mco_foreign_key_signature($pdo, $schema, 'clients') !== mco_expected_client_foreign_keys($schema)) {
        $mismatches[] = 'clients tenant ownership foreign key mismatch';
    }
    if (mco_trigger_names($pdo, $schema, 'clients') !== []) $mismatches[] = 'clients triggers must be absent';
    return array_slice(array_values(array_unique($mismatches)), 0, 20);
}

/** @return array<string,mixed> */
function mco_classify_state(
    bool $prerequisitesOk,
    bool $clientAbsent,
    bool $clientExact,
    bool $outboxExists,
    bool $outboxExact,
    int $adoptedClientCount,
    int $outboxRowCount
): array {
    $state = 'DRIFT';
    if ($prerequisitesOk && $adoptedClientCount >= 0 && $outboxRowCount >= 0
        && !($clientAbsent && $clientExact)) {
        if ($clientAbsent && !$outboxExists) $state = 'S0';
        elseif ($clientExact && !$outboxExists && $adoptedClientCount === 0) $state = 'S1';
        elseif ($clientExact && $outboxExists && $outboxExact) $state = 'S2';
    }
    return [
        'table_exists' => $outboxExists,
        'column_exists' => !$clientAbsent,
        'column_ok' => $clientExact,
        'schema_ok' => $state === 'S2',
        'partial_create_ok' => $state === 'S1',
        'drift' => $state === 'DRIFT',
        'recovery_state' => $state,
        'row_count' => $adoptedClientCount + $outboxRowCount,
        'row_count_is_managed_customer_object_count' => true,
        'adopted_client_count' => $adoptedClientCount,
        'outbox_row_count' => $outboxRowCount,
    ];
}

/** @return array<string,mixed> */
function mco_migration_snapshot(PDO $pdo, string $schema): array
{
    mco_require_schema_trigger_privilege($pdo, $schema);
    $prerequisiteMismatches = mco_prerequisite_mismatches($pdo, $schema);
    $clientActual = mco_client_target_signature($pdo, $schema);
    $clientHasAnything = ($clientActual['columns'] ?? []) !== []
        || ($clientActual['indexes'] ?? []) !== [] || ($clientActual['checks'] ?? []) !== [];
    $clientAbsent = !$clientHasAnything;
    $clientMismatches = $clientAbsent ? [] : mco_client_target_mismatches($clientActual, $schema);
    $clientExact = !$clientAbsent && $clientMismatches === [];

    $outboxExists = mco_table_exists($pdo, $schema, MP_MCO_MIGRATION_TABLE);
    $outboxMismatches = [];
    if ($outboxExists) {
        $outboxMismatches = mco_outbox_signature_mismatches(
            mco_table_signature($pdo, $schema, MP_MCO_MIGRATION_TABLE), $schema
        );
    }
    $clientsRows = (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
    $adoptedRows = $clientExact
        ? (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id IS NOT NULL OR suite_customer_version <> 0')->fetchColumn()
        : 0;
    $outboxRows = $outboxExists
        ? (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn()
        : 0;

    $state = mco_classify_state(
        $prerequisiteMismatches === [], $clientAbsent, $clientExact, $outboxExists,
        $outboxExists && $outboxMismatches === [], $adoptedRows, $outboxRows
    );
    $mismatches = array_merge($prerequisiteMismatches, $clientMismatches, $outboxMismatches);
    if ($state['drift'] && $mismatches === []) $mismatches[] = 'managed-customer objects are in a non-resumable order or populated prefix';
    return [
        'prerequisites_ok' => $prerequisiteMismatches === [],
        'prerequisite_mismatches' => $prerequisiteMismatches,
        'clients_row_count' => $clientsRows,
    ] + $state + ['mismatches' => array_slice(array_values(array_unique($mismatches)), 0, 40)];
}

/** @param list<string> $statements @return array{pre:array<string,mixed>,post:array<string,mixed>} */
function mco_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!mco_payload_shape_ok($statements)) throw new RuntimeException('payload statement shape mismatch');
    $pre = mco_migration_snapshot($pdo, $schema);
    if (($pre['recovery_state'] ?? '') === 'DRIFT') throw new RuntimeException('existing object drift');
    if (($pre['recovery_state'] ?? '') === 'S2') throw new RuntimeException('existing final schema');
    if (!in_array(($pre['recovery_state'] ?? ''), ['S0', 'S1'], true)) {
        throw new RuntimeException('invalid pre-state');
    }
    $clientsBefore = (int)$pre['clients_row_count'];
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    if ($pre['recovery_state'] === 'S0') {
        $pdo->exec($statements[2]);
        $checkpoint = mco_migration_snapshot($pdo, $schema);
        if (($checkpoint['recovery_state'] ?? '') !== 'S1'
            || ($checkpoint['partial_create_ok'] ?? false) !== true
            || (int)($checkpoint['clients_row_count'] ?? -1) !== $clientsBefore
            || (int)($checkpoint['row_count'] ?? -1) !== 0) {
            throw new RuntimeException('post-alter S1 checkpoint verification failed');
        }
    }
    $pdo->exec($statements[3]);
    $post = mco_migration_snapshot($pdo, $schema);
    if (($post['recovery_state'] ?? '') !== 'S2' || ($post['schema_ok'] ?? false) !== true
        || ($post['drift'] ?? true) !== false
        || (int)($post['clients_row_count'] ?? -1) !== $clientsBefore
        || (int)($post['row_count'] ?? -1) !== 0) {
        throw new RuntimeException('post-apply exact empty S2 verification failed');
    }
    return ['pre' => $pre, 'post' => $post];
}

function mco_migration_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $st->execute([MP_MCO_MIGRATION_LOCK]);
    return (int)$st->fetchColumn() === 1;
}

function mco_migration_unlock(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_MCO_MIGRATION_LOCK]);
    } catch (Throwable $e) { }
}
