<?php
/**
 * Exact payload, prerequisite, target-schema, and state contract for script-catalog provenance.
 *
 * Production migration tooling must be able to inspect an unmigrated portal without loading the portal
 * bootstrap. This file therefore has no application-runtime dependency and never reads credentials.
 */
declare(strict_types=1);

const MP_SCP_MIGRATION_ID = 'script_catalog_provenance';
const MP_SCP_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-21_script_catalog_provenance.sql';
const MP_SCP_MIGRATION_TABLE = 'scripts';
const MP_SCP_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_SCP_MIGRATION_FULL_SHA256 = '740135dfc58fd0d394a31e165c2d5e25b24ad4ea9a1ea12f6eeb1639e17794a0';
const MP_SCP_MIGRATION_EXEC_SHA256 = 'c53b81f0f8edf4c8b3cc5ff3e285ac532140901f95aea26942f7b3e3d20273f4';
const MP_SCP_MIGRATION_MODE = '100644';
const MP_SCP_MIGRATION_SIZE_BYTES = 1653;
const MP_SCP_MIGRATION_MAX_BYTES = 65536;
const MP_SCP_MIGRATION_LOCK = 'milepost:migration:script_catalog_provenance';
const MP_SCP_APPLY_CONFIRMATION = 'APPLY MILEPOST SCRIPT CATALOG PROVENANCE MIGRATION';
const MP_SCP_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST SCRIPT CATALOG PROVENANCE TOOLS FOR ';

/** @return list<string> */
function scp_target_columns(): array
{
    return ['catalog_key', 'catalog_revision', 'catalog_imported_at'];
}

function scp_repo_root(): string
{
    return dirname(__DIR__, 2);
}

function scp_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function scp_exec_section(string $sql): string
{
    $sql = scp_normalize_sql($sql);
    $at = strpos($sql, MP_SCP_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function scp_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', scp_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function scp_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 3
        || $statements[0] !== rtrim(MP_SCP_MIGRATION_START_MARKER, ';')
        || $statements[1] !== "SET time_zone = '+00:00'"
        || preg_match('/^ALTER\s+TABLE\s+scripts\b/i', $statements[2]) !== 1) {
        return false;
    }

    $alter = $statements[2];
    return preg_match_all('/\bADD\s+COLUMN\b/i', $alter) === 3
        && preg_match_all('/\bADD\s+UNIQUE\s+KEY\b/i', $alter) === 1
        && preg_match_all('/\bADD\s+CONSTRAINT\b/i', $alter) === 1
        && preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|CREATE|DROP|RENAME|CHANGE|MODIFY)\b/i', $alter) !== 1;
}

/**
 * @return list<string>
 * @param bool $requireExactBytes Production packages use true. Tests may normalize checkout line endings.
 */
function scp_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = scp_normalize_sql($sql);
    $hashSource = $requireExactBytes ? $sql : $normalized;
    $markerAt = strpos($hashSource, MP_SCP_MIGRATION_START_MARKER);
    $exec = $markerAt === false ? '' : substr($hashSource, $markerAt);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_SCP_MIGRATION_SIZE_BYTES) {
        $errors[] = 'full payload size mismatch';
    }
    if (strlen($hashSource) > MP_SCP_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds the maximum size';
    if (!hash_equals(MP_SCP_MIGRATION_FULL_SHA256, hash('sha256', $hashSource))) {
        $errors[] = 'full payload hash mismatch';
    }
    if (!hash_equals(MP_SCP_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) {
        $errors[] = 'executable payload hash mismatch';
    }

    $statements = scp_split_statements($exec);
    if (!scp_payload_shape_ok($statements)) {
        $errors[] = 'payload must contain the exact two SET statements and one additive scripts ALTER';
        return array_values(array_unique($errors));
    }

    $flat = preg_replace('/\s+/', ' ', $statements[2]) ?: '';
    foreach ([
        'ADD COLUMN catalog_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER review_required',
        'ADD COLUMN catalog_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER catalog_key',
        'ADD COLUMN catalog_imported_at DATETIME NULL DEFAULT NULL AFTER catalog_revision',
        'ADD UNIQUE KEY uq_scripts_tenant_catalog_key (tenant_id, catalog_key)',
        'ADD CONSTRAINT ck_scripts_catalog_provenance CHECK',
        'catalog_key NOT REGEXP',
        'catalog_revision NOT REGEXP',
    ] as $needle) {
        if (!str_contains($flat, $needle)) $errors[] = "required payload contract missing: $needle";
    }
    if (preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/i', implode("\n", $statements)) === 1) {
        $errors[] = 'payload contains a data mutation or backfill';
    }
    return array_values(array_unique($errors));
}

/** @return list<array{0:string,1:string}>|null */
function scp_sql_tokens(string $sql): ?array
{
    $sql = str_replace("\\'", "'", $sql);
    $tokens = [];
    $length = strlen($sql);
    for ($offset = 0; $offset < $length;) {
        $char = $sql[$offset];
        if (ctype_space($char)) { $offset++; continue; }

        if ($char === '_' && preg_match(
            '/^_(?:utf8mb4|utf8mb3|utf8|latin1|ascii|binary)(?=\')/i',
            substr($sql, $offset),
            $match
        ) === 1) {
            $offset += strlen((string)$match[0]);
            continue;
        }
        if ($char === '`') {
            $value = '';
            $offset++;
            $closed = false;
            while ($offset < $length) {
                if ($sql[$offset] === '`') {
                    if ($offset + 1 < $length && $sql[$offset + 1] === '`') {
                        $value .= '`'; $offset += 2; continue;
                    }
                    $offset++; $closed = true; break;
                }
                $value .= $sql[$offset++];
            }
            if (!$closed || $value === '') return null;
            $tokens[] = ['id', strtolower($value)];
            continue;
        }
        if ($char === "'") {
            $value = '';
            $offset++;
            $closed = false;
            while ($offset < $length) {
                $current = $sql[$offset];
                if ($current === "'") {
                    if ($offset + 1 < $length && $sql[$offset + 1] === "'") {
                        $value .= "'"; $offset += 2; continue;
                    }
                    $offset++; $closed = true; break;
                }
                if ($current === '\\' && $offset + 1 < $length
                    && ($sql[$offset + 1] === "'" || $sql[$offset + 1] === '\\')) {
                    $value .= $sql[$offset + 1]; $offset += 2; continue;
                }
                $value .= $current;
                $offset++;
            }
            if (!$closed) return null;
            $tokens[] = ['str', $value];
            continue;
        }
        if (ctype_digit($char)) {
            $end = $offset + 1;
            while ($end < $length && ctype_digit($sql[$end])) $end++;
            $number = ltrim(substr($sql, $offset, $end - $offset), '0');
            $tokens[] = ['num', $number === '' ? '0' : $number];
            $offset = $end;
            continue;
        }
        if (preg_match('/[A-Za-z_]/A', $char) === 1) {
            $end = $offset + 1;
            while ($end < $length && preg_match('/[A-Za-z0-9_]/A', $sql[$end]) === 1) $end++;
            $tokens[] = ['id', strtolower(substr($sql, $offset, $end - $offset))];
            $offset = $end;
            continue;
        }
        $pair = $offset + 1 < $length ? substr($sql, $offset, 2) : '';
        if (in_array($pair, ['<>', '>=', '<=', '!='], true)) {
            $tokens[] = ['sym', $pair === '!=' ? '<>' : $pair];
            $offset += 2;
            continue;
        }
        if (str_contains('=><+(),', $char)) {
            $tokens[] = ['sym', $char];
            $offset++;
            continue;
        }
        return null;
    }
    return $tokens;
}

/** Semantic canonicalizer for the fixed CHECK grammar used by this migration. */
final class ScpExpressionParser
{
    /** @param list<array{0:string,1:string}> $tokens */
    public function __construct(private array $tokens, private int $position = 0) { }

    public function parse(): ?array
    {
        try {
            if ($this->tokens === []) return null;
            $expression = $this->parseOr();
            return $this->position === count($this->tokens) ? $expression : null;
        } catch (RuntimeException $e) {
            return null;
        }
    }

    private function tokenIs(string $kind, ?string $value = null): bool
    {
        $token = $this->tokens[$this->position] ?? null;
        return is_array($token) && $token[0] === $kind && ($value === null || $token[1] === $value);
    }

    private function match(string $kind, string $value): bool
    {
        if (!$this->tokenIs($kind, $value)) return false;
        $this->position++;
        return true;
    }

    private function expect(string $kind, string $value): void
    {
        if (!$this->match($kind, $value)) throw new RuntimeException('unexpected expression token');
    }

    private function combine(string $operator, array $left, array $right): array
    {
        $combined = [$operator];
        foreach ([$left, $right] as $operand) {
            if (($operand[0] ?? null) === $operator) array_push($combined, ...array_slice($operand, 1));
            else $combined[] = $operand;
        }
        return $combined;
    }

    private function parseOr(): array
    {
        $left = $this->parseAnd();
        while ($this->match('id', 'or')) $left = $this->combine('or', $left, $this->parseAnd());
        return $left;
    }

    private function parseAnd(): array
    {
        $left = $this->parseNot();
        while ($this->match('id', 'and')) $left = $this->combine('and', $left, $this->parseNot());
        return $left;
    }

    private function parseNot(): array
    {
        if ($this->match('id', 'not')) return ['not', $this->parseNot()];
        return $this->parsePredicate();
    }

    private function parsePredicate(): array
    {
        $left = $this->parseAdditive();
        if ($this->tokenIs('sym')
            && in_array((string)$this->tokens[$this->position][1], ['=', '<>', '>=', '<=', '>', '<'], true)) {
            $operator = (string)$this->tokens[$this->position++][1];
            return ['compare', $operator, $left, $this->parseAdditive()];
        }
        if ($this->match('id', 'is')) {
            $not = $this->match('id', 'not');
            $this->expect('id', 'null');
            return [$not ? 'is-not-null' : 'is-null', $left];
        }
        if ($this->match('id', 'in')) {
            $this->expect('sym', '(');
            $values = [];
            do { $values[] = $this->parseAdditive(); }
            while ($this->match('sym', ','));
            $this->expect('sym', ')');
            return ['in', $left, ...$values];
        }
        if ($this->match('id', 'between')) {
            $minimum = $this->parseAdditive();
            $this->expect('id', 'and');
            return ['between', $left, $minimum, $this->parseAdditive()];
        }
        if ($this->match('id', 'not')) {
            $this->expect('id', 'regexp');
            return ['not', ['regexp', $left, $this->parseAdditive()]];
        }
        if ($this->match('id', 'regexp')) return ['regexp', $left, $this->parseAdditive()];
        return $left;
    }

    private function parseAdditive(): array
    {
        $left = $this->parsePrimary();
        while ($this->match('sym', '+')) $left = $this->combine('add', $left, $this->parsePrimary());
        return $left;
    }

    private function parsePrimary(): array
    {
        if ($this->match('sym', '(')) {
            $inside = $this->parseOr();
            $this->expect('sym', ')');
            return $inside;
        }
        if ($this->match('id', 'case')) {
            $branches = [];
            do {
                $this->expect('id', 'when');
                $condition = $this->parseOr();
                $this->expect('id', 'then');
                $branches[] = [$condition, $this->parseOr()];
            } while ($this->tokenIs('id', 'when'));
            $this->expect('id', 'else');
            $otherwise = $this->parseOr();
            $this->expect('id', 'end');
            return ['case', $branches, $otherwise];
        }
        if ($this->match('id', 'regexp_like')) {
            $this->expect('sym', '(');
            $subject = $this->parseOr();
            $this->expect('sym', ',');
            $pattern = $this->parseOr();
            $this->expect('sym', ')');
            return ['regexp', $subject, $pattern];
        }
        $token = $this->tokens[$this->position] ?? null;
        if (is_array($token) && $token[0] === 'id'
            && in_array($token[1], ['char_length', 'character_length'], true)
            && (($this->tokens[$this->position + 1] ?? null) === ['sym', '('])) {
            $this->position += 2;
            $argument = $this->parseOr();
            $this->expect('sym', ')');
            return ['call', 'char_length', $argument];
        }
        if (!is_array($token)) throw new RuntimeException('expression operand is absent');
        $this->position++;
        if ($token[0] === 'id' && $token[1] === 'null') return ['null'];
        if ($token[0] === 'id') return ['identifier', $token[1]];
        if ($token[0] === 'str') return ['string', $token[1]];
        if ($token[0] === 'num') return ['number', $token[1]];
        throw new RuntimeException('expression operand is invalid');
    }
}

function scp_normalize_expression(string $clause): string
{
    $tokens = scp_sql_tokens($clause);
    $parsed = $tokens === null ? null : (new ScpExpressionParser($tokens))->parse();
    return $parsed === null
        ? '!invalid-expression:' . hash('sha256', $clause)
        : (string)json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function scp_normalize_type(string $type): string
{
    $type = (string)preg_replace_callback(
        '/^\s*(tinyint|smallint|mediumint|int|integer|bigint)\s*\(\s*\d+\s*\)/i',
        static fn(array $match): string => strtolower((string)$match[1]),
        trim($type),
        1
    );
    $tokens = scp_sql_tokens($type);
    return $tokens === null
        ? '!invalid-type:' . hash('sha256', $type)
        : (string)json_encode($tokens, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function scp_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $default = trim((string)$value);
    if (preg_match('/^\(*\s*current_timestamp\s*(?:\(\s*\))?\s*\)*$/i', $default) === 1) {
        return 'current_timestamp';
    }
    return 'literal:' . $default;
}

function scp_normalize_extra(string $extra): string
{
    $extra = strtolower(trim($extra));
    $extra = (string)preg_replace('/\bdefault_generated\b\s*/', '', $extra);
    return str_replace('current_timestamp()', 'current_timestamp', trim($extra));
}

/** @return array<string,mixed> */
function scp_column(
    string $type,
    bool $nullable,
    mixed $default,
    string $extra = '',
    ?string $charset = null,
    ?string $collation = null
): array {
    $out = [
        'type' => scp_normalize_type($type),
        'nullable' => $nullable,
        'default' => scp_normalize_default($default),
        'extra' => scp_normalize_extra($extra),
        'generation' => '',
    ];
    if ($charset !== null) $out['charset'] = strtolower($charset);
    if ($collation !== null) $out['collation'] = strtolower($collation);
    return $out;
}

/** @return array<string,array<string,mixed>> */
function scp_expected_columns(): array
{
    return [
        'id' => scp_column('int unsigned', false, null, 'auto_increment'),
        'tenant_id' => scp_column('int unsigned', true, '1'),
        'review_required' => scp_column('tinyint(1)', false, '0'),
        'catalog_key' => scp_column('varchar(64)', true, null, '', 'ascii', 'ascii_bin'),
        'catalog_revision' => scp_column('char(64)', true, null, '', 'ascii', 'ascii_bin'),
        'catalog_imported_at' => scp_column('datetime', true, null),
        'body' => scp_column('mediumtext', false, null),
    ];
}

/** @return array<string,mixed> */
function scp_index(array $columns, bool $unique): array
{
    return [
        'columns' => array_map(static fn(string $name): array => [
            'name' => $name, 'sub_part' => null, 'order' => 'A', 'expression' => null,
        ], $columns),
        'unique' => $unique,
        'type' => 'BTREE',
        'visible' => true,
        'comment' => '',
        'index_comment' => '',
    ];
}

/** @return array<string,array<string,mixed>> */
function scp_expected_indexes(): array
{
    return [
        'PRIMARY' => scp_index(['id'], true),
        'uq_scripts_tenant_name' => scp_index(['tenant_id', 'name'], true),
        'uq_scripts_tenant_catalog_key' => scp_index(['tenant_id', 'catalog_key'], true),
    ];
}

/** @return array<string,array<string,mixed>> */
function scp_expected_foreign_keys(string $schema): array
{
    $schema = strtolower($schema);
    return [
        'fk_scripts_tenant' => [
            'columns' => ['tenant_id'],
            'constraint_schema' => $schema,
            'schema' => $schema,
            'table' => 'tenants',
            'ref' => ['id'],
            'unique_schema' => $schema,
            'unique' => 'PRIMARY',
            'update' => 'NO ACTION',
            'delete' => 'RESTRICT',
            'match' => 'NONE',
        ],
    ];
}

function scp_expected_check_clause(): string
{
    return 'CASE WHEN catalog_key IS NULL'
        . ' AND catalog_revision IS NULL'
        . ' AND catalog_imported_at IS NULL THEN 1'
        . ' WHEN tenant_id IS NOT NULL'
        . ' AND catalog_key IS NOT NULL'
        . ' AND catalog_revision IS NOT NULL'
        . ' AND catalog_imported_at IS NOT NULL'
        . ' AND CHAR_LENGTH(catalog_key) BETWEEN 3 AND 64'
        . " AND catalog_key NOT REGEXP '[^a-z0-9_]'"
        . ' AND CHAR_LENGTH(catalog_revision) = 64'
        . " AND catalog_revision NOT REGEXP '[^0-9a-f]'"
        . ' THEN 1 ELSE 0 END = 1';
}

/** @return array<string,string> */
function scp_expected_checks(): array
{
    return ['ck_scripts_catalog_provenance' => scp_normalize_expression(scp_expected_check_clause())];
}

/** @return array<string,mixed> */
function scp_expected_schema(string $schema = 'synthetic'): array
{
    return [
        'table_exists' => true,
        'meta' => ['engine' => 'innodb'],
        'columns' => scp_expected_columns(),
        'ordinals' => [
            'id' => 1,
            'tenant_id' => 2,
            'review_required' => 10,
            'catalog_key' => 11,
            'catalog_revision' => 12,
            'catalog_imported_at' => 13,
            'body' => 14,
        ],
        'indexes' => scp_expected_indexes(),
        'foreign_keys' => scp_expected_foreign_keys($schema),
        'checks' => scp_expected_checks(),
    ];
}

/** @return array<string,mixed> */
function scp_expected_fresh_schema(string $schema = 'synthetic'): array
{
    $fresh = scp_expected_schema($schema);
    foreach (scp_target_columns() as $column) {
        unset($fresh['columns'][$column], $fresh['ordinals'][$column]);
    }
    unset($fresh['indexes']['uq_scripts_tenant_catalog_key']);
    unset($fresh['checks']['ck_scripts_catalog_provenance']);
    $fresh['ordinals']['body'] = 11;
    return $fresh;
}

function scp_table_exists(PDO $pdo, string $schema, string $table = MP_SCP_MIGRATION_TABLE): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() > 0;
}

/** @return array<string,mixed> */
function scp_db_signature(PDO $pdo, string $schema): array
{
    $metaSt = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES'
        . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $metaSt->execute([$schema, MP_SCP_MIGRATION_TABLE]);
    $meta = $metaSt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($meta)) {
        return [
            'table_exists' => false, 'meta' => [], 'columns' => [], 'ordinals' => [],
            'indexes' => [], 'foreign_keys' => [], 'checks' => [],
        ];
    }

    $columnsSt = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,'
        . ' CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION,ORDINAL_POSITION'
        . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columnsSt->execute([$schema, MP_SCP_MIGRATION_TABLE]);
    $columns = [];
    $ordinals = [];
    foreach ($columnsSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['COLUMN_NAME'];
        $columns[$name] = [
            'type' => scp_normalize_type((string)$row['COLUMN_TYPE']),
            'nullable' => strcasecmp((string)$row['IS_NULLABLE'], 'YES') === 0,
            'default' => scp_normalize_default($row['COLUMN_DEFAULT']),
            'extra' => scp_normalize_extra((string)$row['EXTRA']),
            'generation' => trim((string)($row['GENERATION_EXPRESSION'] ?? '')),
            'charset' => strtolower((string)($row['CHARACTER_SET_NAME'] ?? '')),
            'collation' => strtolower((string)($row['COLLATION_NAME'] ?? '')),
        ];
        $ordinals[$name] = (int)$row['ORDINAL_POSITION'];
    }

    $indexesSt = $pdo->prepare('SELECT INDEX_NAME,COLUMN_NAME,NON_UNIQUE,SUB_PART,COLLATION,INDEX_TYPE,'
        . ' IS_VISIBLE,EXPRESSION,`COMMENT`,INDEX_COMMENT FROM information_schema.STATISTICS'
        . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $indexesSt->execute([$schema, MP_SCP_MIGRATION_TABLE]);
    $indexes = [];
    foreach ($indexesSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['INDEX_NAME'];
        $indexes[$name]['columns'][] = [
            'name' => $row['COLUMN_NAME'] === null ? null : (string)$row['COLUMN_NAME'],
            'sub_part' => $row['SUB_PART'] === null ? null : (int)$row['SUB_PART'],
            'order' => strtoupper((string)($row['COLLATION'] ?? '')),
            'expression' => $row['EXPRESSION'] === null ? null : (string)$row['EXPRESSION'],
        ];
        $indexes[$name]['unique'] = (int)$row['NON_UNIQUE'] === 0;
        $indexes[$name]['type'] = strtoupper((string)$row['INDEX_TYPE']);
        $indexes[$name]['visible'] = strcasecmp((string)$row['IS_VISIBLE'], 'YES') === 0;
        $indexes[$name]['comment'] = (string)($row['COMMENT'] ?? '');
        $indexes[$name]['index_comment'] = (string)($row['INDEX_COMMENT'] ?? '');
    }

    $fksSt = $pdo->prepare('SELECT k.CONSTRAINT_SCHEMA,k.CONSTRAINT_NAME,k.COLUMN_NAME,'
        . ' k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,'
        . ' r.UNIQUE_CONSTRAINT_SCHEMA,r.UNIQUE_CONSTRAINT_NAME,r.UPDATE_RULE,r.DELETE_RULE,r.MATCH_OPTION'
        . ' FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r'
        . ' ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME'
        . ' AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME'
        . ' WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL'
        . ' ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
    $fksSt->execute([$schema, MP_SCP_MIGRATION_TABLE]);
    $foreignKeys = [];
    foreach ($fksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['CONSTRAINT_NAME'];
        $foreignKeys[$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $foreignKeys[$name]['constraint_schema'] = strtolower((string)$row['CONSTRAINT_SCHEMA']);
        $foreignKeys[$name]['schema'] = strtolower((string)$row['REFERENCED_TABLE_SCHEMA']);
        $foreignKeys[$name]['table'] = (string)$row['REFERENCED_TABLE_NAME'];
        $foreignKeys[$name]['ref'][] = (string)$row['REFERENCED_COLUMN_NAME'];
        $foreignKeys[$name]['unique_schema'] = strtolower((string)$row['UNIQUE_CONSTRAINT_SCHEMA']);
        $foreignKeys[$name]['unique'] = (string)$row['UNIQUE_CONSTRAINT_NAME'];
        $foreignKeys[$name]['update'] = strtoupper((string)$row['UPDATE_RULE']);
        $foreignKeys[$name]['delete'] = strtoupper((string)$row['DELETE_RULE']);
        $foreignKeys[$name]['match'] = strtoupper((string)$row['MATCH_OPTION']);
    }

    $checksSt = $pdo->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED"
        . " FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc"
        . " ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME"
        . " WHERE tc.CONSTRAINT_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK'"
        . ' ORDER BY tc.CONSTRAINT_NAME');
    $checksSt->execute([$schema, MP_SCP_MIGRATION_TABLE]);
    $checks = [];
    foreach ($checksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $canonical = scp_normalize_expression((string)$row['CHECK_CLAUSE']);
        $checks[(string)$row['CONSTRAINT_NAME']] = strcasecmp((string)$row['ENFORCED'], 'YES') === 0
            ? $canonical : '!not-enforced:' . $canonical;
    }

    ksort($indexes);
    ksort($foreignKeys);
    ksort($checks);
    return [
        'table_exists' => true,
        'meta' => ['engine' => strtolower((string)$meta['ENGINE'])],
        'columns' => $columns,
        'ordinals' => $ordinals,
        'indexes' => $indexes,
        'foreign_keys' => $foreignKeys,
        'checks' => $checks,
    ];
}

/** @return list<string> */
function scp_compare_column(string $name, array $expected, mixed $actual): array
{
    if (!is_array($actual)) return ["scripts column $name missing"];
    foreach ($expected as $field => $value) {
        if (($actual[$field] ?? null) !== $value) return ["scripts column $name $field mismatch"];
    }
    return [];
}

function scp_signature_schema(array $actual): string
{
    $schema = (string)($actual['foreign_keys']['fk_scripts_tenant']['constraint_schema'] ?? '');
    return $schema === '' ? 'synthetic' : strtolower($schema);
}

/** @return list<string> */
function scp_prerequisite_signature_mismatches(array $actual, ?string $schema = null): array
{
    $schema ??= scp_signature_schema($actual);
    if (($actual['table_exists'] ?? false) !== true) return ['scripts table missing'];
    $mismatches = [];
    if (($actual['meta']['engine'] ?? null) !== 'innodb') $mismatches[] = 'scripts engine mismatch';

    $expectedColumns = scp_expected_columns();
    foreach (['id', 'tenant_id', 'review_required', 'body'] as $name) {
        array_push($mismatches, ...scp_compare_column(
            $name,
            $expectedColumns[$name],
            $actual['columns'][$name] ?? null
        ));
    }
    foreach (['id' => 1, 'tenant_id' => 2, 'review_required' => 10] as $name => $ordinal) {
        if (($actual['ordinals'][$name] ?? null) !== $ordinal) {
            $mismatches[] = "scripts column $name ordinal mismatch";
        }
    }
    $presentTargetColumns = 0;
    foreach (scp_target_columns() as $column) {
        if (isset($actual['columns'][$column])) $presentTargetColumns++;
    }
    $expectedBodyOrdinal = $presentTargetColumns === 0 ? 11 : ($presentTargetColumns === 3 ? 14 : null);
    if ($expectedBodyOrdinal !== null && ($actual['ordinals']['body'] ?? null) !== $expectedBodyOrdinal) {
        $mismatches[] = 'scripts column body ordinal mismatch';
    }

    $expectedIndexes = scp_expected_indexes();
    foreach (['PRIMARY', 'uq_scripts_tenant_name'] as $name) {
        if (($actual['indexes'][$name] ?? null) !== $expectedIndexes[$name]) {
            $mismatches[] = "scripts index $name mismatch";
        }
    }
    $expectedForeignKey = scp_expected_foreign_keys($schema)['fk_scripts_tenant'];
    if (($actual['foreign_keys']['fk_scripts_tenant'] ?? null) !== $expectedForeignKey) {
        $mismatches[] = 'scripts foreign key fk_scripts_tenant mismatch';
    }
    return array_slice(array_values(array_unique($mismatches)), 0, 20);
}

/** @return list<string> */
function scp_target_signature_mismatches(array $actual): array
{
    $mismatches = [];
    $expectedColumns = scp_expected_columns();
    foreach (scp_target_columns() as $name) {
        array_push($mismatches, ...scp_compare_column(
            $name,
            $expectedColumns[$name],
            $actual['columns'][$name] ?? null
        ));
    }
    foreach ([
        'review_required' => 10,
        'catalog_key' => 11,
        'catalog_revision' => 12,
        'catalog_imported_at' => 13,
        'body' => 14,
    ] as $name => $ordinal) {
        if (($actual['ordinals'][$name] ?? null) !== $ordinal) {
            $mismatches[] = "scripts column $name ordinal mismatch";
        }
    }
    $expectedIndex = scp_expected_indexes()['uq_scripts_tenant_catalog_key'];
    if (($actual['indexes']['uq_scripts_tenant_catalog_key'] ?? null) !== $expectedIndex) {
        $mismatches[] = 'scripts index uq_scripts_tenant_catalog_key mismatch';
    }
    $expectedCheck = scp_expected_checks()['ck_scripts_catalog_provenance'];
    if (($actual['checks']['ck_scripts_catalog_provenance'] ?? null) !== $expectedCheck) {
        $mismatches[] = 'scripts check constraint ck_scripts_catalog_provenance mismatch';
    }
    return array_slice(array_values(array_unique($mismatches)), 0, 20);
}

/** @return list<string> */
function scp_signature_mismatches(array $actual, ?string $schema = null): array
{
    return array_values(array_unique(array_merge(
        scp_prerequisite_signature_mismatches($actual, $schema),
        scp_target_signature_mismatches($actual)
    )));
}

/** @return list<string> */
function scp_present_target_objects(array $signature): array
{
    $present = [];
    foreach (scp_target_columns() as $column) {
        if (isset($signature['columns'][$column])) $present[] = "column:$column";
    }
    if (isset($signature['indexes']['uq_scripts_tenant_catalog_key'])) {
        $present[] = 'index:uq_scripts_tenant_catalog_key';
    }
    if (isset($signature['checks']['ck_scripts_catalog_provenance'])) {
        $present[] = 'check:ck_scripts_catalog_provenance';
    }
    return $present;
}

/**
 * Classify only schema and bounded provenance presence. Receipt authorization remains exclusively in the
 * protected runner: exact+zero can close a receipt gap; exact+populated requires an identity-matching receipt.
 *
 * @return array<string,mixed>
 */
function scp_classify_state(array $signature, int $provenanceRowCount, ?string $schema = null): array
{
    $tableExists = ($signature['table_exists'] ?? false) === true;
    $presentObjects = scp_present_target_objects($signature);
    $columnExists = false;
    foreach (scp_target_columns() as $column) {
        $columnExists = $columnExists || isset($signature['columns'][$column]);
    }

    $columnMismatches = [];
    $expectedColumns = scp_expected_columns();
    foreach (scp_target_columns() as $column) {
        array_push($columnMismatches, ...scp_compare_column(
            $column,
            $expectedColumns[$column],
            $signature['columns'][$column] ?? null
        ));
    }
    foreach (['review_required' => 10, 'catalog_key' => 11, 'catalog_revision' => 12,
        'catalog_imported_at' => 13, 'body' => 14] as $name => $ordinal) {
        if (($signature['ordinals'][$name] ?? null) !== $ordinal) {
            $columnMismatches[] = "scripts column $name ordinal mismatch";
        }
    }

    $prerequisiteMismatches = scp_prerequisite_signature_mismatches($signature, $schema);
    $targetMismatches = scp_target_signature_mismatches($signature);
    $schemaOk = $tableExists && $prerequisiteMismatches === [] && $targetMismatches === [];
    $mismatches = array_values(array_unique(array_merge($prerequisiteMismatches, $targetMismatches)));
    if ($presentObjects === [] && $tableExists && $prerequisiteMismatches === []) {
        $mismatches = ['script catalog provenance extension absent'];
    }
    return [
        'table_exists' => $tableExists,
        'schema_ok' => $schemaOk,
        'row_count' => max(0, $provenanceRowCount),
        'row_count_is_provenance_row_count' => true,
        'column_exists' => $columnExists,
        'column_ok' => $columnMismatches === [],
        'partial_create_ok' => false,
        'present_objects' => $presentObjects,
        'drift' => $tableExists && (
            $prerequisiteMismatches !== [] || ($presentObjects !== [] && !$schemaOk)
        ),
        'mismatches' => array_slice($mismatches, 0, 40),
    ];
}

/** @param list<string> $presentColumns */
function scp_provenance_count_sql(array $presentColumns): string
{
    $predicates = [];
    foreach (scp_target_columns() as $column) {
        if (in_array($column, $presentColumns, true)) $predicates[] = "`$column` IS NOT NULL";
    }
    return $predicates === []
        ? 'SELECT 0'
        : 'SELECT COUNT(*) FROM `scripts` WHERE ' . implode(' OR ', $predicates);
}

/** @return array<string,mixed> */
function scp_migration_snapshot(PDO $pdo, string $schema): array
{
    $signature = scp_db_signature($pdo, $schema);
    $presentColumns = [];
    foreach (scp_target_columns() as $column) {
        if (isset($signature['columns'][$column])) $presentColumns[] = $column;
    }
    $rowCount = 0;
    if (($signature['table_exists'] ?? false) === true) {
        $rowCount = (int)$pdo->query(scp_provenance_count_sql($presentColumns))->fetchColumn();
    }
    return scp_classify_state($signature, $rowCount, $schema);
}

/** @return list<string> */
function scp_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    return scp_prerequisite_signature_mismatches(scp_db_signature($pdo, $schema), $schema);
}

/**
 * Apply the single pinned ALTER only from the exact fresh state. Exact-final states must be resolved by the
 * protected runner: a matching receipt permits a retry, while receipt-gap recovery is exact+zero only.
 *
 * @param list<string> $statements
 * @return array{pre:array<string,mixed>,post:array<string,mixed>}
 */
function scp_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!scp_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    $prerequisiteMismatches = scp_prerequisite_mismatches($pdo, $schema);
    if ($prerequisiteMismatches !== []) {
        throw new RuntimeException('incompatible prerequisite ' . $prerequisiteMismatches[0]);
    }

    $pre = scp_migration_snapshot($pdo, $schema);
    if ($pre['schema_ok']) throw new UnexpectedValueException('existing final schema');
    if ($pre['drift']) throw new UnexpectedValueException('existing object drift');
    if ($pre['present_objects'] !== []) throw new UnexpectedValueException('existing partial objects');

    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pdo->exec($statements[2]);

    $post = scp_migration_snapshot($pdo, $schema);
    if (!$post['schema_ok'] || $post['row_count'] !== 0) {
        throw new RuntimeException('post-apply exact empty schema verification failed');
    }
    return ['pre' => $pre, 'post' => $post];
}

function scp_migration_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_SCP_MIGRATION_LOCK]) && (int)$st->fetchColumn() === 1;
}

function scp_migration_unlock(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_SCP_MIGRATION_LOCK]);
    } catch (Throwable $e) { }
}
