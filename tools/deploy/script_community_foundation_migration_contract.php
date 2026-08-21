<?php
/**
 * Exact payload, schema, and resumable-state contract for the Script Community foundation.
 *
 * This production migration contract is intentionally independent of portal runtime code. It builds on the
 * already-protected Script Catalog provenance contract because that exact scripts state is this migration's
 * prerequisite. Community publication rows are never executable; this contract only creates dark schema.
 */
declare(strict_types=1);

require_once __DIR__ . '/script_catalog_provenance_migration_contract.php';

const MP_SCFM_MIGRATION_ID = 'script_community_foundation';
const MP_SCFM_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-21_script_community_foundation.sql';
const MP_SCFM_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_SCFM_MIGRATION_FULL_SHA256 = '5b7aa32a969394b3cd9657d3e7caaa8361a0b8aadaa3111008f0dd39fbcea548';
const MP_SCFM_MIGRATION_EXEC_SHA256 = 'eed7f84f23e0f3b97bbff6042e65ecf28d4a8edfbf9a5457856b44117b909906';
const MP_SCFM_MIGRATION_MODE = '100644';
const MP_SCFM_MIGRATION_SIZE_BYTES = 6952;
const MP_SCFM_MIGRATION_MAX_BYTES = 65536;
const MP_SCFM_MIGRATION_LOCK = 'milepost:migration:script_community_foundation';
const MP_SCFM_APPLY_CONFIRMATION = 'APPLY MILEPOST SCRIPT COMMUNITY FOUNDATION MIGRATION';
const MP_SCFM_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST SCRIPT COMMUNITY FOUNDATION TOOLS FOR ';
const MP_SCFM_PUBLICATIONS_TABLE = 'script_community_publications';
const MP_SCFM_WITHDRAWALS_TABLE = 'script_community_withdrawals';

/** @return list<string> */
function scfm_target_script_columns(): array
{
    return ['community_publication_id', 'community_publisher_tenant_id'];
}

/** @return list<string> */
function scfm_known_script_columns(): array
{
    return [
        'id',
        'tenant_id',
        'name',
        'description',
        'language',
        'platform',
        'risk_level',
        'generated_by_ai',
        'ai_review_status',
        'review_required',
        'catalog_key',
        'catalog_revision',
        'catalog_imported_at',
        'community_publication_id',
        'community_publisher_tenant_id',
        'body',
        'version',
        'run_count',
        'created_by',
        'created_at',
        'updated_at',
    ];
}

function scfm_repo_root(): string
{
    return dirname(__DIR__, 2);
}

function scfm_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function scfm_exec_section(string $sql): string
{
    $sql = scfm_normalize_sql($sql);
    $at = strpos($sql, MP_SCFM_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function scfm_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', scfm_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function scfm_payload_shape_ok(array $statements): bool
{
    return count($statements) === 5
        && $statements[0] === rtrim(MP_SCFM_MIGRATION_START_MARKER, ';')
        && $statements[1] === "SET time_zone = '+00:00'"
        && str_starts_with($statements[2], 'CREATE TABLE IF NOT EXISTS script_community_publications (')
        && str_starts_with($statements[3], 'CREATE TABLE IF NOT EXISTS script_community_withdrawals (')
        && str_starts_with($statements[4], 'ALTER TABLE scripts');
}

/**
 * @return list<string>
 * @param bool $requireExactBytes Production packages use true. Tests may normalize checkout line endings.
 */
function scfm_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = scfm_normalize_sql($sql);
    $hashSource = $requireExactBytes ? $sql : $normalized;
    $markerAt = strpos($hashSource, MP_SCFM_MIGRATION_START_MARKER);
    $exec = $markerAt === false ? '' : substr($hashSource, $markerAt);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_SCFM_MIGRATION_SIZE_BYTES) {
        $errors[] = 'full payload size mismatch';
    }
    if (!hash_equals(MP_SCFM_MIGRATION_FULL_SHA256, hash('sha256', $hashSource))) {
        $errors[] = 'full payload hash mismatch';
    }
    if (!hash_equals(MP_SCFM_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) {
        $errors[] = 'executable payload hash mismatch';
    }

    $statements = scfm_split_statements($exec);
    if (!scfm_payload_shape_ok($statements)) {
        $errors[] = 'payload must contain the exact two SET, ordered two CREATE, and final scripts ALTER statements';
        return array_values(array_unique($errors));
    }
    foreach ($statements as $index => $statement) {
        if (preg_match('/^(?:INSERT|UPDATE|DELETE|DROP|REPLACE|TRUNCATE|CALL|DO)\b/i', $statement) === 1) {
            $errors[] = 'payload contains forbidden data mutation or destructive DDL';
        }
        if ($index !== 4 && preg_match('/^ALTER\b/i', $statement) === 1) {
            $errors[] = 'payload contains an ALTER outside the exact final scripts statement';
        }
    }
    $flat = preg_replace('/\s+/', ' ', implode("\n", array_slice($statements, 2))) ?: '';
    foreach ([
        'UNIQUE KEY uq_scriptcommunitypub_source_version',
        'UNIQUE KEY uq_scriptcommunitypub_key_revision',
        'UNIQUE KEY uq_scriptcommunitypub_identity',
        "LEFT(catalog_key, 10) = 'community_'",
        'platform = language',
        'OCTET_LENGTH(body) BETWEEN 1 AND 262144',
        'CONSTRAINT fk_scriptcommunitywithdrawal_publication FOREIGN KEY',
        'DROP CHECK ck_scripts_catalog_provenance',
        "LEFT(catalog_key, 10) <> 'community_'",
        'tenant_id <> community_publisher_tenant_id',
        'CONSTRAINT fk_scripts_community_publication FOREIGN KEY',
        'CONSTRAINT fk_scripts_community_publisher_tenant FOREIGN KEY',
    ] as $needle) {
        if (!str_contains($flat, $needle)) $errors[] = "required payload contract missing: $needle";
    }
    return array_values(array_unique($errors));
}

/** Semantic canonicalizer for the fixed CHECK grammar used by this migration. */
final class ScfmExpressionParser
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
        $aliases = [
            'character_length' => 'char_length',
            'char_length' => 'char_length',
            'length' => 'octet_length',
            'octet_length' => 'octet_length',
            'left' => 'left',
            'substring' => 'substring',
            'substr' => 'substring',
            'trim' => 'trim',
        ];
        if (is_array($token) && $token[0] === 'id' && isset($aliases[$token[1]])
            && (($this->tokens[$this->position + 1] ?? null) === ['sym', '('])) {
            $name = $aliases[$token[1]];
            $this->position += 2;
            $arguments = [];
            do { $arguments[] = $this->parseOr(); }
            while ($this->match('sym', ','));
            $this->expect('sym', ')');
            return ['call', $name, ...$arguments];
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

function scfm_normalize_expression(string $clause): string
{
    $tokens = scp_sql_tokens($clause);
    $parsed = $tokens === null ? null : (new ScfmExpressionParser($tokens))->parse();
    return $parsed === null
        ? '!invalid-expression:' . hash('sha256', $clause)
        : (string)json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** @return array<string,mixed> */
function scfm_column(
    string $type,
    bool $nullable,
    mixed $default,
    string $extra = '',
    ?string $charset = null,
    ?string $collation = null
): array {
    return scp_column($type, $nullable, $default, $extra, $charset, $collation);
}

/** @return array<string,mixed> */
function scfm_foreign_key(
    array $columns,
    string $schema,
    string $table,
    array $referencedColumns,
    string $unique,
    string $update = 'RESTRICT',
    string $delete = 'RESTRICT'
): array {
    return [
        'columns' => $columns,
        'constraint_schema' => $schema,
        'schema' => $schema,
        'table' => $table,
        'ref' => $referencedColumns,
        'unique_schema' => $schema,
        'unique' => $unique,
        'update' => $update,
        'delete' => $delete,
        'match' => 'NONE',
    ];
}

/** @return array<string,mixed> */
function scfm_absent_signature(): array
{
    return [
        'table_exists' => false, 'meta' => [], 'columns' => [], 'ordinals' => [],
        'indexes' => [], 'foreign_keys' => [], 'checks' => [], 'triggers' => [],
    ];
}

/** @return array<string,mixed> */
function scfm_expected_publications_schema(string $schema = 'synthetic'): array
{
    $columns = [
        'id' => scfm_column('bigint unsigned', false, null, 'auto_increment'),
        'catalog_key' => scfm_column('varchar(64)', false, null, '', 'ascii', 'ascii_bin'),
        'catalog_revision' => scfm_column('char(64)', false, null, '', 'ascii', 'ascii_bin'),
        'publisher_tenant_id' => scfm_column('int unsigned', false, null),
        'source_script_id' => scfm_column('int unsigned', false, null),
        'source_script_version' => scfm_column('int unsigned', false, null),
        'name' => scfm_column('varchar(160)', false, null, '', 'utf8mb4', 'utf8mb4_bin'),
        'description' => scfm_column('varchar(500)', false, '', '', 'utf8mb4', 'utf8mb4_bin'),
        'language' => scfm_column("enum('powershell','cmd')", false, null, '', 'utf8mb4', 'utf8mb4_bin'),
        'platform' => scfm_column('varchar(40)', false, null, '', 'utf8mb4', 'utf8mb4_bin'),
        'risk_level' => scfm_column("enum('low','medium','high')", false, null, '', 'utf8mb4', 'utf8mb4_bin'),
        'review_required' => scfm_column('tinyint(1)', false, null),
        'body' => scfm_column('mediumtext', false, null, '', 'utf8mb4', 'utf8mb4_bin'),
        'published_by' => scfm_column('int unsigned', false, null),
        'published_at' => scfm_column('datetime', false, 'current_timestamp'),
    ];
    $ordinals = [];
    $ordinal = 1;
    foreach ($columns as $name => $_) $ordinals[$name] = $ordinal++;
    return [
        'table_exists' => true,
        'meta' => ['engine' => 'innodb'],
        'columns' => $columns,
        'ordinals' => $ordinals,
        'indexes' => [
            'PRIMARY' => scp_index(['id'], true),
            'uq_scriptcommunitypub_identity' => scp_index(
                ['id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
                true
            ),
            'uq_scriptcommunitypub_key_revision' => scp_index(['catalog_key', 'catalog_revision'], true),
            'uq_scriptcommunitypub_source_version' => scp_index(
                ['publisher_tenant_id', 'source_script_id', 'source_script_version'],
                true
            ),
        ],
        'foreign_keys' => [
            'fk_scriptcommunitypub_publisher' => scfm_foreign_key(
                ['publisher_tenant_id'], $schema, 'tenants', ['id'], 'PRIMARY'
            ),
        ],
        'checks' => [
            'ck_scriptcommunitypub_catalog_key' => scfm_normalize_expression(
                "CHAR_LENGTH(catalog_key) = 42 AND LEFT(catalog_key, 10) = 'community_'"
                . " AND SUBSTRING(catalog_key, 11) NOT REGEXP '[^0-9a-f]'"
            ),
            'ck_scriptcommunitypub_catalog_revision' => scfm_normalize_expression(
                "CHAR_LENGTH(catalog_revision) = 64 AND catalog_revision NOT REGEXP '[^0-9a-f]'"
            ),
            'ck_scriptcommunitypub_snapshot' => scfm_normalize_expression(
                'CHAR_LENGTH(name) BETWEEN 1 AND 160'
                . ' AND CHAR_LENGTH(platform) BETWEEN 1 AND 40'
                . ' AND platform = language'
                . ' AND OCTET_LENGTH(body) BETWEEN 1 AND 262144'
                . " AND ((risk_level = 'low' AND review_required = 0)"
                . " OR (risk_level IN ('medium','high') AND review_required = 1))"
            ),
            'ck_scriptcommunitypub_source' => scfm_normalize_expression(
                'publisher_tenant_id > 0 AND source_script_id > 0'
                . ' AND source_script_version > 0 AND published_by > 0'
            ),
        ],
        'triggers' => [],
    ];
}

/** @return array<string,mixed> */
function scfm_expected_withdrawals_schema(string $schema = 'synthetic'): array
{
    $columns = [
        'publication_id' => scfm_column('bigint unsigned', false, null),
        'catalog_key' => scfm_column('varchar(64)', false, null, '', 'ascii', 'ascii_bin'),
        'catalog_revision' => scfm_column('char(64)', false, null, '', 'ascii', 'ascii_bin'),
        'publisher_tenant_id' => scfm_column('int unsigned', false, null),
        'reason' => scfm_column('varchar(500)', false, null, '', 'utf8mb4', 'utf8mb4_bin'),
        'withdrawn_by' => scfm_column('int unsigned', false, null),
        'withdrawn_at' => scfm_column('datetime', false, 'current_timestamp'),
    ];
    $ordinals = [];
    $ordinal = 1;
    foreach ($columns as $name => $_) $ordinals[$name] = $ordinal++;
    return [
        'table_exists' => true,
        'meta' => ['engine' => 'innodb'],
        'columns' => $columns,
        'ordinals' => $ordinals,
        'indexes' => [
            'PRIMARY' => scp_index(['publication_id'], true),
            'idx_scriptcommunitywithdrawal_publication' => scp_index(
                ['publication_id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
                false
            ),
        ],
        'foreign_keys' => [
            'fk_scriptcommunitywithdrawal_publication' => scfm_foreign_key(
                ['publication_id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
                $schema,
                MP_SCFM_PUBLICATIONS_TABLE,
                ['id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
                'uq_scriptcommunitypub_identity'
            ),
        ],
        'checks' => [
            'ck_scriptcommunitywithdrawal_evidence' => scfm_normalize_expression(
                'CHAR_LENGTH(TRIM(reason)) BETWEEN 1 AND 500 AND withdrawn_by > 0'
            ),
        ],
        'triggers' => [],
    ];
}

function scfm_expected_scripts_check_clause(): string
{
    return 'CASE'
        . ' WHEN catalog_key IS NULL AND catalog_revision IS NULL AND catalog_imported_at IS NULL'
        . ' AND community_publication_id IS NULL AND community_publisher_tenant_id IS NULL THEN 1'
        . ' WHEN tenant_id IS NOT NULL AND catalog_key IS NOT NULL AND catalog_revision IS NOT NULL'
        . ' AND catalog_imported_at IS NOT NULL AND community_publication_id IS NULL'
        . ' AND community_publisher_tenant_id IS NULL'
        . ' AND CHAR_LENGTH(catalog_key) BETWEEN 3 AND 64'
        . " AND catalog_key NOT REGEXP '[^a-z0-9_]'"
        . " AND LEFT(catalog_key, 10) <> 'community_'"
        . ' AND CHAR_LENGTH(catalog_revision) = 64'
        . " AND catalog_revision NOT REGEXP '[^0-9a-f]' THEN 1"
        . ' WHEN tenant_id IS NOT NULL AND catalog_key IS NOT NULL AND catalog_revision IS NOT NULL'
        . ' AND catalog_imported_at IS NOT NULL AND community_publication_id IS NOT NULL'
        . ' AND community_publication_id > 0 AND community_publisher_tenant_id IS NOT NULL'
        . ' AND community_publisher_tenant_id > 0 AND tenant_id <> community_publisher_tenant_id'
        . ' AND CHAR_LENGTH(catalog_key) = 42'
        . " AND LEFT(catalog_key, 10) = 'community_'"
        . " AND SUBSTRING(catalog_key, 11) NOT REGEXP '[^0-9a-f]'"
        . ' AND CHAR_LENGTH(catalog_revision) = 64'
        . " AND catalog_revision NOT REGEXP '[^0-9a-f]' THEN 1"
        . ' ELSE 0 END = 1';
}

/** @return array<string,mixed> */
function scfm_expected_pre_scripts_schema(string $schema = 'synthetic'): array
{
    $expected = scp_expected_schema($schema);
    $expected['foreign_keys']['fk_scripts_tenant'] = scfm_foreign_key(
        ['tenant_id'], $schema, 'tenants', ['id'], 'PRIMARY', 'NO ACTION', 'RESTRICT'
    );
    $expected['foreign_keys']['fk_scripts_user'] = scfm_foreign_key(
        ['created_by'], $schema, 'users', ['id'], 'PRIMARY', 'NO ACTION', 'SET NULL'
    );
    return $expected;
}

/** @return array<string,mixed> */
function scfm_expected_final_scripts_schema(string $schema = 'synthetic'): array
{
    $expected = scfm_expected_pre_scripts_schema($schema);
    $expected['columns']['community_publication_id'] = scfm_column('bigint unsigned', true, null);
    $expected['columns']['community_publisher_tenant_id'] = scfm_column('int unsigned', true, null);
    $expected['ordinals']['community_publication_id'] = 14;
    $expected['ordinals']['community_publisher_tenant_id'] = 15;
    $expected['ordinals']['body'] = 16;
    $expected['indexes']['idx_scripts_community_publication'] = scp_index(
        ['community_publication_id', 'catalog_key', 'catalog_revision', 'community_publisher_tenant_id'],
        false
    );
    $expected['indexes']['idx_scripts_community_publisher_tenant'] = scp_index(
        ['community_publisher_tenant_id'], false
    );
    $expected['foreign_keys']['fk_scripts_community_publication'] = scfm_foreign_key(
        ['community_publication_id', 'catalog_key', 'catalog_revision', 'community_publisher_tenant_id'],
        $schema,
        MP_SCFM_PUBLICATIONS_TABLE,
        ['id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
        'uq_scriptcommunitypub_identity'
    );
    $expected['foreign_keys']['fk_scripts_community_publisher_tenant'] = scfm_foreign_key(
        ['community_publisher_tenant_id'], $schema, 'tenants', ['id'], 'PRIMARY'
    );
    $expected['checks']['ck_scripts_catalog_provenance'] = scfm_normalize_expression(
        scfm_expected_scripts_check_clause()
    );
    return $expected;
}

function scfm_privilege_list_includes_trigger(string $privileges): bool
{
    return preg_match(
        '/(?:^|,\s*)(?:TRIGGER|ALL(?:\s+PRIVILEGES)?)(?:\s*(?:,|$))/i',
        trim($privileges)
    ) === 1;
}

function scfm_privilege_scope_covers_schema(string $scope, string $schema): bool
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
function scfm_grants_prove_schema_trigger(array $grantLines, string $schema): bool
{
    foreach ($grantLines as $line) {
        if (preg_match('/^REVOKE\s+(.+?)\s+ON\s+(.+?)\s+FROM\s+/i', trim($line), $match) === 1
            && scfm_privilege_list_includes_trigger((string)$match[1])
            && scfm_privilege_scope_covers_schema((string)$match[2], $schema)) {
            return false;
        }
    }
    foreach ($grantLines as $line) {
        if (preg_match('/^GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', trim($line), $match) === 1
            && scfm_privilege_list_includes_trigger((string)$match[1])
            && scfm_privilege_scope_covers_schema((string)$match[2], $schema)) {
            return true;
        }
    }
    return false;
}

/** @return list<string> */
function scfm_fetch_grant_lines(PDO $pdo, string $sql): array
{
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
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

/** @return list<string> */
function scfm_effective_grant_lines(PDO $pdo): array
{
    return scfm_fetch_grant_lines($pdo, 'SHOW GRANTS');
}

function scfm_require_trigger_privilege_proof(bool $proven): void
{
    if (!$proven) throw new RuntimeException('effective schema TRIGGER privilege is not proven');
}

function scfm_require_schema_trigger_privilege(PDO $pdo, string $schema): void
{
    scfm_require_trigger_privilege_proof(
        scfm_grants_prove_schema_trigger(scfm_effective_grant_lines($pdo), $schema)
    );
}

/** @return array<string,array{name:string,action:string,timing:string,event:string,statement:string}> */
function scfm_db_triggers(PDO $pdo, string $schema, string $table): array
{
    $statement = $pdo->prepare('SELECT TRIGGER_NAME,ACTION_ORIENTATION,ACTION_TIMING,'
        . ' EVENT_MANIPULATION,ACTION_STATEMENT FROM information_schema.TRIGGERS'
        . ' WHERE TRIGGER_SCHEMA=? AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
    $statement->execute([$schema, $table]);
    $triggers = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['TRIGGER_NAME'];
        $triggers[$name] = [
            'name' => $name,
            'action' => strtoupper((string)$row['ACTION_ORIENTATION']),
            'timing' => strtoupper((string)$row['ACTION_TIMING']),
            'event' => strtoupper((string)$row['EVENT_MANIPULATION']),
            'statement' => trim((string)$row['ACTION_STATEMENT']),
        ];
    }
    ksort($triggers);
    return $triggers;
}

/** @return array<string,mixed> */
function scfm_db_table_signature(PDO $pdo, string $schema, string $table): array
{
    $metaSt = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES'
        . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $metaSt->execute([$schema, $table]);
    $meta = $metaSt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($meta)) return scfm_absent_signature();

    $columnsSt = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,'
        . ' CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION,ORDINAL_POSITION'
        . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $columnsSt->execute([$schema, $table]);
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
    $indexesSt->execute([$schema, $table]);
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
    $fksSt->execute([$schema, $table]);
    $foreignKeys = [];
    foreach ($fksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['CONSTRAINT_NAME'];
        $foreignKeys[$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $foreignKeys[$name]['constraint_schema'] = (string)$row['CONSTRAINT_SCHEMA'];
        $foreignKeys[$name]['schema'] = (string)$row['REFERENCED_TABLE_SCHEMA'];
        $foreignKeys[$name]['table'] = (string)$row['REFERENCED_TABLE_NAME'];
        $foreignKeys[$name]['ref'][] = (string)$row['REFERENCED_COLUMN_NAME'];
        $foreignKeys[$name]['unique_schema'] = (string)$row['UNIQUE_CONSTRAINT_SCHEMA'];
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
    $checksSt->execute([$schema, $table]);
    $checks = [];
    foreach ($checksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $canonical = scfm_normalize_expression((string)$row['CHECK_CLAUSE']);
        $checks[(string)$row['CONSTRAINT_NAME']] = strcasecmp((string)$row['ENFORCED'], 'YES') === 0
            ? $canonical : '!not-enforced:' . $canonical;
    }

    $triggers = scfm_db_triggers($pdo, $schema, $table);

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
        'triggers' => $triggers,
    ];
}

/** @return list<string> */
function scfm_exact_table_mismatches(string $table, array $actual, array $expected): array
{
    if (($actual['table_exists'] ?? false) !== true) return ["$table table missing"];
    $mismatches = [];
    if (($actual['meta']['engine'] ?? null) !== 'innodb') $mismatches[] = "$table engine mismatch";
    if (array_keys($actual['columns'] ?? []) !== array_keys($expected['columns'])) {
        $mismatches[] = "$table ordered column set mismatch";
    }
    foreach ($expected['columns'] as $name => $fields) {
        if (!isset($actual['columns'][$name]) || !is_array($actual['columns'][$name])) {
            $mismatches[] = "$table column $name missing";
            continue;
        }
        foreach ($fields as $field => $value) {
            if (($actual['columns'][$name][$field] ?? null) !== $value) {
                $mismatches[] = "$table column $name $field mismatch";
            }
        }
        if (($actual['ordinals'][$name] ?? null) !== $expected['ordinals'][$name]) {
            $mismatches[] = "$table column $name ordinal mismatch";
        }
    }
    foreach (($expected['checks'] ?? []) as $name => $clause) {
        if (!array_key_exists($name, $actual['checks'] ?? [])) {
            $mismatches[] = "$table check constraint $name missing";
        } elseif (($actual['checks'][$name] ?? null) !== $clause) {
            $mismatches[] = "$table check constraint $name mismatch";
        }
    }
    foreach (array_keys($actual['checks'] ?? []) as $name) {
        if (!array_key_exists($name, $expected['checks'] ?? [])) {
            $mismatches[] = "$table unexpected check constraint $name";
        }
    }
    foreach (['indexes', 'foreign_keys', 'checks', 'triggers'] as $kind) {
        if (($actual[$kind] ?? null) !== $expected[$kind]) $mismatches[] = "$table $kind mismatch";
    }
    return array_slice(array_values(array_unique($mismatches)), 0, 40);
}

/** @return list<string> */
function scfm_scripts_community_object_mismatches(array $actual, bool $allowPinnedTargets): array
{
    $mismatches = [];
    $allowedColumns = array_fill_keys(scfm_target_script_columns(), true);
    $knownColumns = array_fill_keys(scfm_known_script_columns(), true);
    foreach (($actual['columns'] ?? []) as $name => $definition) {
        $normalizedName = strtolower((string)$name);
        if (str_starts_with($normalizedName, 'community_')
            && !($allowPinnedTargets && isset($allowedColumns[$normalizedName]))) {
            $mismatches[] = "scripts unexpected community column $name";
        }
        $generation = is_array($definition) ? ($definition['generation'] ?? '') : null;
        if (!is_string($generation)) {
            $mismatches[] = "scripts generated column $name expression is not trustworthy";
        } elseif (trim($generation) !== '') {
            $mismatches[] = "scripts generated column $name is not allowed";
        }
        if (!isset($knownColumns[$normalizedName])) {
            if (!is_array($definition)
                || !array_key_exists('nullable', $definition)
                || !is_bool($definition['nullable'])
                || !array_key_exists('default', $definition)
                || !array_key_exists('extra', $definition)
                || !is_string($definition['extra'])) {
                $mismatches[] = "scripts additive column $name definition is not trustworthy";
                continue;
            }
            if ($definition['nullable'] === false && $definition['default'] === null
                && is_string($generation) && trim($generation) === '') {
                $mismatches[] = "scripts additive column $name requires an omitted value";
            }
            $extra = strtolower(trim($definition['extra']));
            if (str_contains($extra, 'auto_increment') || str_contains($extra, 'on update')) {
                $mismatches[] = "scripts additive column $name mutates write semantics";
            }
        }
    }

    $allowedIndexes = [
        'idx_scripts_community_publication' => true,
        'idx_scripts_community_publisher_tenant' => true,
    ];
    $allowedUniqueIndexes = [
        'primary' => true,
        'uq_scripts_tenant_name' => true,
        'uq_scripts_tenant_catalog_key' => true,
    ];
    foreach (($actual['indexes'] ?? []) as $name => $definition) {
        $normalizedName = strtolower((string)$name);
        if (($definition['unique'] ?? false) === true
            && !isset($allowedUniqueIndexes[$normalizedName])) {
            $mismatches[] = "scripts extra unique index $name is not allowed";
        }
        $usesCommunity = str_contains($normalizedName, 'community_');
        foreach (($definition['columns'] ?? []) as $column) {
            $columnName = strtolower((string)($column['name'] ?? ''));
            $usesCommunity = $usesCommunity || str_starts_with($columnName, 'community_');
            $expression = is_array($column) ? ($column['expression'] ?? null) : false;
            if ($expression !== null) $mismatches[] = "scripts functional index $name is not allowed";
        }
        if ($usesCommunity && !($allowPinnedTargets && isset($allowedIndexes[$normalizedName]))) {
            $mismatches[] = "scripts unexpected community index $name";
        }
    }

    $allowedForeignKeys = [
        'fk_scripts_user' => true,
        'fk_scripts_tenant' => true,
    ];
    if ($allowPinnedTargets) {
        $allowedForeignKeys['fk_scripts_community_publication'] = true;
        $allowedForeignKeys['fk_scripts_community_publisher_tenant'] = true;
    }
    foreach (($actual['foreign_keys'] ?? []) as $name => $definition) {
        $normalizedName = strtolower((string)$name);
        if (!isset($allowedForeignKeys[$normalizedName])) {
            $mismatches[] = "scripts extra foreign key $name is not allowed";
        }
    }

    foreach (($actual['checks'] ?? []) as $name => $normalizedExpression) {
        $normalizedName = strtolower((string)$name);
        if ($normalizedName === 'ck_scripts_catalog_provenance') continue;
        $mismatches[] = "scripts extra check constraint $name is not allowed";
    }

    foreach (($actual['triggers'] ?? []) as $name => $definition) {
        $mismatches[] = "scripts trigger $name is not allowed";
    }
    return array_values(array_unique($mismatches));
}

function scfm_signature_schema(array $actual): string
{
    $schema = (string)($actual['foreign_keys']['fk_scripts_tenant']['constraint_schema'] ?? '');
    return $schema === '' ? 'synthetic' : $schema;
}

/** Preserve inherited catalog checks while separately enforcing exact-case FK schemas here. */
function scfm_catalog_compatible_scripts_signature(array $actual): array
{
    foreach (['constraint_schema', 'schema', 'unique_schema'] as $field) {
        if (isset($actual['foreign_keys']['fk_scripts_tenant'][$field])
            && is_string($actual['foreign_keys']['fk_scripts_tenant'][$field])) {
            $actual['foreign_keys']['fk_scripts_tenant'][$field]
                = strtolower($actual['foreign_keys']['fk_scripts_tenant'][$field]);
        }
    }
    return $actual;
}

/** @return list<string> */
function scfm_pre_scripts_mismatches(array $actual, ?string $schema = null): array
{
    $schema ??= scfm_signature_schema($actual);
    $mismatches = scp_signature_mismatches(
        scfm_catalog_compatible_scripts_signature($actual),
        $schema
    );
    $expectedForeignKeys = scfm_expected_pre_scripts_schema($schema)['foreign_keys'];
    foreach (['fk_scripts_tenant', 'fk_scripts_user'] as $name) {
        if (($actual['foreign_keys'][$name] ?? null) !== $expectedForeignKeys[$name]) {
            $mismatches[] = "scripts foreign key $name mismatch";
        }
    }
    return array_values(array_unique(array_merge(
        $mismatches,
        scfm_scripts_community_object_mismatches($actual, false)
    )));
}

/** @return list<string> */
function scfm_final_scripts_mismatches(array $actual, ?string $schema = null): array
{
    $schema ??= scfm_signature_schema($actual);
    if (($actual['table_exists'] ?? false) !== true) return ['scripts table missing'];
    $expected = scfm_expected_final_scripts_schema($schema);
    $mismatches = [];
    if (($actual['meta']['engine'] ?? null) !== 'innodb') $mismatches[] = 'scripts engine mismatch';

    foreach (['id', 'tenant_id', 'review_required', 'catalog_key', 'catalog_revision',
        'catalog_imported_at', 'community_publication_id', 'community_publisher_tenant_id', 'body'] as $name) {
        array_push($mismatches, ...scp_compare_column(
            $name, $expected['columns'][$name], $actual['columns'][$name] ?? null
        ));
    }
    foreach (['id' => 1, 'tenant_id' => 2, 'review_required' => 10, 'catalog_key' => 11,
        'catalog_revision' => 12, 'catalog_imported_at' => 13, 'community_publication_id' => 14,
        'community_publisher_tenant_id' => 15, 'body' => 16] as $name => $ordinal) {
        if (($actual['ordinals'][$name] ?? null) !== $ordinal) {
            $mismatches[] = "scripts column $name ordinal mismatch";
        }
    }
    foreach (['PRIMARY', 'uq_scripts_tenant_name', 'uq_scripts_tenant_catalog_key',
        'idx_scripts_community_publication', 'idx_scripts_community_publisher_tenant'] as $name) {
        if (($actual['indexes'][$name] ?? null) !== $expected['indexes'][$name]) {
            $mismatches[] = "scripts index $name mismatch";
        }
    }
    foreach (['fk_scripts_user', 'fk_scripts_tenant', 'fk_scripts_community_publication',
        'fk_scripts_community_publisher_tenant'] as $name) {
        if (($actual['foreign_keys'][$name] ?? null) !== $expected['foreign_keys'][$name]) {
            $mismatches[] = "scripts foreign key $name mismatch";
        }
    }
    if (($actual['checks']['ck_scripts_catalog_provenance'] ?? null)
        !== $expected['checks']['ck_scripts_catalog_provenance']) {
        $mismatches[] = 'scripts check constraint ck_scripts_catalog_provenance mismatch';
    }
    array_push($mismatches, ...scfm_scripts_community_object_mismatches($actual, true));
    return array_slice(array_values(array_unique($mismatches)), 0, 40);
}

/** @return list<string> */
function scfm_present_scripts_objects(array $signature): array
{
    $present = [];
    foreach (scfm_target_script_columns() as $column) {
        if (isset($signature['columns'][$column])) $present[] = "column:$column";
    }
    foreach (['idx_scripts_community_publication', 'idx_scripts_community_publisher_tenant'] as $index) {
        if (isset($signature['indexes'][$index])) $present[] = "index:$index";
    }
    foreach (['fk_scripts_community_publication', 'fk_scripts_community_publisher_tenant'] as $foreignKey) {
        if (isset($signature['foreign_keys'][$foreignKey])) $present[] = "foreign-key:$foreignKey";
    }
    return $present;
}

/** @return array<string,mixed> */
function scfm_expected_tenants_anchor(): array
{
    return [
        'table_exists' => true,
        'meta' => ['engine' => 'innodb'],
        'columns' => [
            'id' => scfm_column('int unsigned', false, null, 'auto_increment'),
        ],
        'ordinals' => ['id' => 1],
        'indexes' => ['PRIMARY' => scp_index(['id'], true)],
        'foreign_keys' => [],
        'checks' => [],
    ];
}

/** @return list<string> */
function scfm_tenants_anchor_mismatches(array $actual): array
{
    if (($actual['table_exists'] ?? false) !== true) return ['tenants table missing'];
    $mismatches = [];
    if (($actual['meta']['engine'] ?? null) !== 'innodb') $mismatches[] = 'tenants engine mismatch';
    $expected = scfm_expected_tenants_anchor();
    $id = $actual['columns']['id'] ?? null;
    if (!is_array($id)) $mismatches[] = 'tenants column id missing';
    else {
        foreach ($expected['columns']['id'] as $field => $value) {
            if (($id[$field] ?? null) !== $value) $mismatches[] = "tenants column id $field mismatch";
        }
    }
    if (($actual['ordinals']['id'] ?? null) !== 1) $mismatches[] = 'tenants column id ordinal mismatch';
    if (($actual['indexes']['PRIMARY'] ?? null) !== $expected['indexes']['PRIMARY']) {
        $mismatches[] = 'tenants sole-id primary key mismatch';
    }
    return array_values(array_unique($mismatches));
}

/**
 * @param array{publications:int,withdrawals:int,community_scripts:int,reserved_prefix:int} $counts
 * @return array<string,mixed>
 */
function scfm_classify_state(
    array $scripts,
    array $publications,
    array $withdrawals,
    array $counts,
    ?string $schema = null,
    ?array $tenants = null
): array {
    $schema ??= scfm_signature_schema($scripts);
    $publicationExists = ($publications['table_exists'] ?? false) === true;
    $withdrawalExists = ($withdrawals['table_exists'] ?? false) === true;
    $scriptsObjects = scfm_present_scripts_objects($scripts);
    $preMismatches = scfm_pre_scripts_mismatches($scripts, $schema);
    $finalMismatches = scfm_final_scripts_mismatches($scripts, $schema);
    $publicationMismatches = $publicationExists
        ? scfm_exact_table_mismatches(
            MP_SCFM_PUBLICATIONS_TABLE,
            $publications,
            scfm_expected_publications_schema($schema)
        ) : [];
    $withdrawalMismatches = $withdrawalExists
        ? scfm_exact_table_mismatches(
            MP_SCFM_WITHDRAWALS_TABLE,
            $withdrawals,
            scfm_expected_withdrawals_schema($schema)
        ) : [];

    $tenantMismatches = $tenants === null ? [] : scfm_tenants_anchor_mismatches($tenants);
    $publicationRows = (int)($counts['publications'] ?? 0) > 0 ? 1 : 0;
    $withdrawalRows = (int)($counts['withdrawals'] ?? 0) > 0 ? 1 : 0;
    $communityScriptRows = (int)($counts['community_scripts'] ?? 0) > 0 ? 1 : 0;
    $reservedPrefixRows = (int)($counts['reserved_prefix'] ?? 0) > 0 ? 1 : 0;
    $state = 'DRIFT';
    if (!$publicationExists && !$withdrawalExists && $scriptsObjects === []
        && $preMismatches === [] && $tenantMismatches === [] && $reservedPrefixRows === 0) {
        $state = 'S0';
    } elseif ($publicationExists && !$withdrawalExists && $scriptsObjects === []
        && $preMismatches === [] && $publicationMismatches === []
        && $tenantMismatches === [] && $publicationRows === 0 && $reservedPrefixRows === 0) {
        $state = 'S1';
    } elseif ($publicationExists && $withdrawalExists && $scriptsObjects === []
        && $preMismatches === [] && $publicationMismatches === [] && $withdrawalMismatches === []
        && $tenantMismatches === [] && $publicationRows === 0
        && $withdrawalRows === 0 && $reservedPrefixRows === 0) {
        $state = 'S2';
    } elseif ($publicationExists && $withdrawalExists
        && $publicationMismatches === [] && $withdrawalMismatches === []
        && $finalMismatches === [] && $tenantMismatches === []) {
        $state = 'S3';
    }

    $mismatches = [];
    if ($state === 'S0') $mismatches[] = 'script community foundation absent';
    elseif ($state === 'S1') $mismatches[] = 'withdrawals table and scripts extension absent';
    elseif ($state === 'S2') $mismatches[] = 'scripts extension absent';
    elseif ($state === 'DRIFT') {
        if ($reservedPrefixRows > 0 && $scriptsObjects === []) {
            $mismatches[] = 'reserved community catalog-key prefix already present before scripts extension';
        }
        array_push($mismatches, ...$tenantMismatches);
        if ($publicationExists && $publicationMismatches !== []) array_push($mismatches, ...$publicationMismatches);
        if ($withdrawalExists && $withdrawalMismatches !== []) array_push($mismatches, ...$withdrawalMismatches);
        if ($scriptsObjects === []) array_push($mismatches, ...$preMismatches);
        else array_push($mismatches, ...$finalMismatches);
        if ($publicationRows > 0 && $state !== 'S3') $mismatches[] = 'partial publications table is nonempty';
        if ($withdrawalRows > 0 && $state !== 'S3') $mismatches[] = 'partial withdrawals table is nonempty';
        if ($withdrawalExists && !$publicationExists) $mismatches[] = 'withdrawals table exists before publications table';
        if ($scriptsObjects !== [] && (!$publicationExists || !$withdrawalExists)) {
            $mismatches[] = 'scripts extension exists before both community tables';
        }
        if ($mismatches === []) $mismatches[] = 'mixed or malformed community migration state';
    }

    return [
        'recovery_state' => $state,
        'table_exists' => $publicationExists || $withdrawalExists || $scriptsObjects !== [],
        'schema_ok' => $state === 'S3',
        'row_count' => $publicationRows + $withdrawalRows + $communityScriptRows,
        'row_count_is_bounded_surface_presence' => true,
        'publication_row_count' => $publicationRows,
        'withdrawal_row_count' => $withdrawalRows,
        'community_script_row_count' => $communityScriptRows,
        'reserved_prefix_row_count' => $reservedPrefixRows,
        'column_exists' => $scriptsObjects !== [],
        'column_ok' => $state === 'S3',
        'partial_create_ok' => in_array($state, ['S1', 'S2'], true),
        'present_objects' => array_merge(
            $publicationExists ? ['table:' . MP_SCFM_PUBLICATIONS_TABLE] : [],
            $withdrawalExists ? ['table:' . MP_SCFM_WITHDRAWALS_TABLE] : [],
            $scriptsObjects
        ),
        'drift' => $state === 'DRIFT',
        'mismatches' => array_slice(array_values(array_unique($mismatches)), 0, 60),
    ];
}

function scfm_table_has_rows(PDO $pdo, string $table, bool $exists): int
{
    return $exists
        ? ((int)$pdo->query("SELECT EXISTS(SELECT 1 FROM `$table` LIMIT 1)")->fetchColumn() > 0 ? 1 : 0)
        : 0;
}

/** @return array<string,mixed> */
function scfm_migration_snapshot(PDO $pdo, string $schema): array
{
    scfm_require_schema_trigger_privilege($pdo, $schema);
    $scripts = scfm_db_table_signature($pdo, $schema, 'scripts');
    $tenants = scfm_db_table_signature($pdo, $schema, 'tenants');
    $publications = scfm_db_table_signature($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE);
    $withdrawals = scfm_db_table_signature($pdo, $schema, MP_SCFM_WITHDRAWALS_TABLE);
    $publicationExists = ($publications['table_exists'] ?? false) === true;
    $withdrawalExists = ($withdrawals['table_exists'] ?? false) === true;
    $communityColumnsExist = true;
    foreach (scfm_target_script_columns() as $column) {
        $communityColumnsExist = $communityColumnsExist && isset($scripts['columns'][$column]);
    }
    $counts = [
        'publications' => scfm_table_has_rows($pdo, MP_SCFM_PUBLICATIONS_TABLE, $publicationExists),
        'withdrawals' => scfm_table_has_rows($pdo, MP_SCFM_WITHDRAWALS_TABLE, $withdrawalExists),
        'community_scripts' => $communityColumnsExist
            ? ((int)$pdo->query(
                'SELECT EXISTS(SELECT 1 FROM `scripts` WHERE `community_publication_id` IS NOT NULL'
                . ' OR `community_publisher_tenant_id` IS NOT NULL LIMIT 1)'
            )->fetchColumn() > 0 ? 1 : 0)
            : 0,
        'reserved_prefix' => ($scripts['table_exists'] ?? false) === true
            ? ((int)$pdo->query(
                "SELECT EXISTS(SELECT 1 FROM `scripts` WHERE LEFT(`catalog_key`,10)='community_' LIMIT 1)"
            )->fetchColumn() > 0 ? 1 : 0)
            : 0,
    ];
    return scfm_classify_state($scripts, $publications, $withdrawals, $counts, $schema, $tenants);
}

/** @return list<string> */
function scfm_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    $snapshot = scfm_migration_snapshot($pdo, $schema);
    return $snapshot['drift'] ? $snapshot['mismatches'] : [];
}

/**
 * Resume only the two exact empty DDL checkpoints. All other partial or mixed states fail closed.
 *
 * @param list<string> $statements
 * @return array{pre:array<string,mixed>,post:array<string,mixed>,resumed_from:string}
 */
function scfm_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!scfm_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    scfm_require_schema_trigger_privilege($pdo, $schema);
    $tenantMismatches = scfm_tenants_anchor_mismatches(
        scfm_db_table_signature($pdo, $schema, 'tenants')
    );
    if ($tenantMismatches !== []) {
        throw new RuntimeException('incompatible prerequisite ' . $tenantMismatches[0]);
    }
    $pre = scfm_migration_snapshot($pdo, $schema);
    $state = (string)$pre['recovery_state'];
    if ($state === 'S3') throw new UnexpectedValueException('existing final schema');
    if ($state === 'DRIFT') throw new UnexpectedValueException('existing object drift');
    if (!in_array($state, ['S0', 'S1', 'S2'], true)) {
        throw new UnexpectedValueException('existing partial objects');
    }

    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    if ($state === 'S0') {
        $pdo->exec($statements[2]);
        $checkpoint = scfm_migration_snapshot($pdo, $schema);
        if (($checkpoint['recovery_state'] ?? null) !== 'S1') {
            throw new RuntimeException(
                'post-publications exact empty checkpoint verification failed: '
                . implode('; ', (array)($checkpoint['mismatches'] ?? []))
            );
        }
        $state = 'S1';
    }
    if ($state === 'S1') {
        $pdo->exec($statements[3]);
        $checkpoint = scfm_migration_snapshot($pdo, $schema);
        if (($checkpoint['recovery_state'] ?? null) !== 'S2') {
            throw new RuntimeException(
                'post-withdrawals exact empty checkpoint verification failed: '
                . implode('; ', (array)($checkpoint['mismatches'] ?? []))
            );
        }
        $state = 'S2';
    }
    if ($state !== 'S2') throw new RuntimeException('unreachable migration checkpoint');
    $pdo->exec($statements[4]);

    $post = scfm_migration_snapshot($pdo, $schema);
    if (($post['recovery_state'] ?? null) !== 'S3' || !$post['schema_ok'] || $post['row_count'] !== 0) {
        throw new RuntimeException(
            'post-apply exact empty schema verification failed: '
            . implode('; ', (array)($post['mismatches'] ?? []))
        );
    }
    return ['pre' => $pre, 'post' => $post, 'resumed_from' => (string)$pre['recovery_state']];
}

function scfm_migration_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_SCFM_MIGRATION_LOCK]) && (int)$st->fetchColumn() === 1;
}

function scfm_migration_unlock(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_SCFM_MIGRATION_LOCK]);
    } catch (Throwable $e) { }
}
