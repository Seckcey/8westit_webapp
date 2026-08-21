<?php
/**
 * Exact payload, schema, and resumable-state contract for the Self-Healing v2 migration.
 *
 * This is production migration tooling. It is intentionally independent of the portal bootstrap so the
 * protected runner can inspect an unmigrated database without loading application runtime code.
 */
declare(strict_types=1);

const MP_SHV2_MIGRATION_ID = 'self_healing_v2';
const MP_SHV2_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-21_self_healing_v2.sql';
const MP_SHV2_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_SHV2_MIGRATION_FULL_SHA256 = '95ff13edced5d729dbe1b6d8f2ee0c19a53472ff4f68c0e64cd56e92e4f80a6f';
const MP_SHV2_MIGRATION_EXEC_SHA256 = '59ed10ce30a28518e0293e05d114f0ead2808d384392225c8844005ef7775853';
const MP_SHV2_MIGRATION_MODE = '100644';
const MP_SHV2_MIGRATION_SIZE_BYTES = 7408;
const MP_SHV2_MIGRATION_LOCK = 'milepost:migration:self_healing_v2';

/** @return list<string> */
function shv2_tables(): array
{
    return ['automation_v2_policies', 'automation_run_outcomes'];
}

/** @return list<string> */
function shv2_prerequisite_tables(): array
{
    return ['automations', 'automation_runs'];
}

function shv2_repo_root(): string
{
    return dirname(__DIR__, 2);
}

function shv2_normalize_sql(string $sql): string
{
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function shv2_exec_section(string $sql): string
{
    $sql = shv2_normalize_sql($sql);
    $at = strpos($sql, MP_SHV2_MIGRATION_START_MARKER);
    return $at === false ? '' : substr($sql, $at);
}

/** @return list<string> */
function shv2_split_statements(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', shv2_normalize_sql($sql)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @param list<string> $statements */
function shv2_payload_shape_ok(array $statements): bool
{
    return count($statements) === 4
        && $statements[0] === rtrim(MP_SHV2_MIGRATION_START_MARKER, ';')
        && $statements[1] === "SET time_zone = '+00:00'"
        && str_starts_with($statements[2], 'CREATE TABLE IF NOT EXISTS automation_v2_policies (')
        && str_starts_with($statements[3], 'CREATE TABLE IF NOT EXISTS automation_run_outcomes (');
}

/**
 * @return list<string>
 * @param bool $requireExactBytes Production packages use true. Tests may normalize checkout line endings.
 */
function shv2_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $errors = [];
    $normalized = shv2_normalize_sql($sql);
    $hashSource = $requireExactBytes ? $sql : $normalized;
    $markerAt = strpos($hashSource, MP_SHV2_MIGRATION_START_MARKER);
    $exec = $markerAt === false ? '' : substr($hashSource, $markerAt);
    if ($exec === '') return ['executable marker is missing'];
    if ($requireExactBytes && strlen($sql) !== MP_SHV2_MIGRATION_SIZE_BYTES) {
        $errors[] = 'full payload size mismatch';
    }
    if (!hash_equals(MP_SHV2_MIGRATION_FULL_SHA256, hash('sha256', $hashSource))) {
        $errors[] = 'full payload hash mismatch';
    }
    if (!hash_equals(MP_SHV2_MIGRATION_EXEC_SHA256, hash('sha256', $exec))) {
        $errors[] = 'executable payload hash mismatch';
    }

    $statements = shv2_split_statements($exec);
    if (!shv2_payload_shape_ok($statements)) {
        $errors[] = 'payload must contain the exact two SET statements and ordered two CREATE statements';
        return array_values(array_unique($errors));
    }
    foreach ($statements as $statement) {
        if (preg_match('/^(?:INSERT|UPDATE|DELETE|ALTER|DROP|REPLACE|TRUNCATE|CALL|DO)\b/i', $statement) === 1) {
            $errors[] = 'payload contains a mutation other than the two additive CREATE statements';
        }
    }
    $createOnly = $statements[2] . "\n" . $statements[3];
    if (preg_match('/(?:^|\n)\s*tenant_id\s+/i', $createOnly) === 1) {
        $errors[] = 'indirect-tenant tables must not duplicate tenant_id';
    }
    if (preg_match('/(?:^|\n)\s*(?:stdout|stderr|output|raw_error|error_text|payload|script_body|command)\s+/i', $createOnly) === 1) {
        $errors[] = 'outcome schema contains a forbidden raw-output or payload column';
    }

    $flat = preg_replace('/\s+/', ' ', $createOnly) ?: '';
    foreach ([
        'PRIMARY KEY (automation_id)',
        'FOREIGN KEY (automation_id) REFERENCES automations(id) ON DELETE CASCADE ON UPDATE RESTRICT',
        'CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40',
        'CHAR_LENGTH(match_instance) BETWEEN 1 AND 64',
        'verification_timeout_min BETWEEN 1 AND 1440',
        'PRIMARY KEY (automation_run_id)',
        'KEY idx_autorunoutcome_state_due (outcome_state, verification_due_at, automation_run_id)',
        'FOREIGN KEY (automation_run_id) REFERENCES automation_runs(id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        "approval_fingerprint REGEXP '^[0-9a-f]{64}$'",
        "outcome_state = 'no_fresh_evidence' AND reason_code = 'no_fresh_evidence'",
        "outcome_state = 'not_healed' AND reason_code IN ('alert_still_open','verification_timeout')",
    ] as $needle) {
        if (!str_contains($flat, $needle)) $errors[] = "required payload contract missing: $needle";
    }
    return array_values(array_unique($errors));
}

/** @return list<array{0:string,1:string}>|null */
function shv2_sql_tokens(string $sql): ?array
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
final class Shv2ExpressionParser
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
        $left = $this->parsePredicate();
        while ($this->match('id', 'and')) $left = $this->combine('and', $left, $this->parsePredicate());
        return $left;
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
            $this->expect('id', 'when');
            $condition = $this->parseOr();
            $this->expect('id', 'then');
            $whenTrue = $this->parseOr();
            $this->expect('id', 'else');
            $whenFalse = $this->parseOr();
            $this->expect('id', 'end');
            return ['case', $condition, $whenTrue, $whenFalse];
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

function shv2_normalize_expression(string $clause): string
{
    $tokens = shv2_sql_tokens($clause);
    $parsed = $tokens === null ? null : (new Shv2ExpressionParser($tokens))->parse();
    return $parsed === null
        ? '!invalid-expression:' . hash('sha256', $clause)
        : (string)json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function shv2_normalize_type(string $type): string
{
    $type = (string)preg_replace_callback(
        '/^\s*(tinyint|smallint|mediumint|int|integer|bigint)\s*\(\s*\d+\s*\)/i',
        static fn(array $match): string => strtolower((string)$match[1]),
        trim($type),
        1
    );
    $tokens = shv2_sql_tokens($type);
    return $tokens === null
        ? '!invalid-type:' . hash('sha256', $type)
        : (string)json_encode($tokens, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function shv2_normalize_default(mixed $value): ?string
{
    if ($value === null) return null;
    $default = trim((string)$value);
    if (preg_match('/^\(*\s*current_timestamp\s*(?:\(\s*\))?\s*\)*$/i', $default) === 1) {
        return 'current_timestamp';
    }
    return 'literal:' . $default;
}

function shv2_normalize_extra(string $extra): string
{
    $extra = strtolower(trim($extra));
    $extra = (string)preg_replace('/\bdefault_generated\b\s*/', '', $extra);
    return str_replace('current_timestamp()', 'current_timestamp', trim($extra));
}

/** @return array<string,mixed> */
function shv2_column(string $type, bool $nullable, mixed $default, string $extra = '', string $collation = ''): array
{
    return [
        'type' => shv2_normalize_type($type),
        'nullable' => $nullable,
        'default' => shv2_normalize_default($default),
        'extra' => shv2_normalize_extra($extra),
        'collation' => strtolower($collation),
        'generation' => '',
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function shv2_expected_columns(): array
{
    return [
        'automation_v2_policies' => [
            'automation_id' => shv2_column('int unsigned', false, null),
            'match_rule_key' => shv2_column('varchar(80)', false, null, '', 'utf8mb4_bin'),
            'match_metric_key' => shv2_column('varchar(40)', false, null, '', 'utf8mb4_bin'),
            'match_instance' => shv2_column('varchar(64)', false, null, '', 'utf8mb4_bin'),
            'verification_timeout_min' => shv2_column('smallint unsigned', false, '5'),
            'circuit_failure_limit' => shv2_column('tinyint unsigned', false, '3'),
            'circuit_window_min' => shv2_column('smallint unsigned', false, '60'),
            'tenant_hourly_cap' => shv2_column('smallint unsigned', false, '10'),
            'eligible_seen_within_min' => shv2_column('smallint unsigned', false, '10'),
            'created_at' => shv2_column('datetime', false, 'current_timestamp'),
            'updated_at' => shv2_column('datetime', false, 'current_timestamp', 'on update current_timestamp'),
        ],
        'automation_run_outcomes' => [
            'automation_run_id' => shv2_column('int unsigned', false, null),
            'outcome_state' => shv2_column(
                "enum('dispatched','job_done','verification_pending','healed','not_healed','no_fresh_evidence','failed')",
                false,
                'dispatched',
                '',
                'utf8mb4_bin'
            ),
            'reason_code' => shv2_column(
                "enum('none','job_error','job_expired','job_missing','alert_resolved','alert_still_open','no_fresh_evidence','verification_timeout','internal_error')",
                false,
                'none',
                '',
                'utf8mb4_bin'
            ),
            'approval_fingerprint' => shv2_column('char(64)', false, null, '', 'ascii_bin'),
            'trigger_rule_key' => shv2_column('varchar(80)', false, null, '', 'utf8mb4_bin'),
            'trigger_metric_key' => shv2_column('varchar(40)', false, null, '', 'utf8mb4_bin'),
            'trigger_instance' => shv2_column('varchar(64)', false, null, '', 'utf8mb4_bin'),
            'verification_timeout_min' => shv2_column('smallint unsigned', false, null),
            'job_terminal_at' => shv2_column('datetime', true, null),
            'verification_due_at' => shv2_column('datetime', true, null),
            'evidence_observed_at' => shv2_column('datetime', true, null),
            'terminal_at' => shv2_column('datetime', true, null),
            'created_at' => shv2_column('datetime', false, 'current_timestamp'),
            'updated_at' => shv2_column('datetime', false, 'current_timestamp', 'on update current_timestamp'),
        ],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function shv2_expected_indexes(): array
{
    $one = static function (array $columns, bool $unique): array {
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
    };
    return [
        'automation_v2_policies' => [
            'PRIMARY' => $one(['automation_id'], true),
        ],
        'automation_run_outcomes' => [
            'PRIMARY' => $one(['automation_run_id'], true),
            'idx_autorunoutcome_state_due' => $one(
                ['outcome_state', 'verification_due_at', 'automation_run_id'],
                false
            ),
        ],
    ];
}

/** @return array<string,array<string,array<string,mixed>>> */
function shv2_expected_foreign_keys(string $schema): array
{
    $schema = strtolower($schema);
    $one = static fn(array $columns, string $table, array $ref, string $delete): array => [
        'columns' => $columns,
        'constraint_schema' => $schema,
        'schema' => $schema,
        'table' => $table,
        'ref' => $ref,
        'unique_schema' => $schema,
        'unique' => 'PRIMARY',
        'update' => 'RESTRICT',
        'delete' => $delete,
        'match' => 'NONE',
    ];
    return [
        'automation_v2_policies' => [
            'fk_autov2policy_automation' => $one(['automation_id'], 'automations', ['id'], 'CASCADE'),
        ],
        'automation_run_outcomes' => [
            'fk_autorunoutcome_run' => $one(['automation_run_id'], 'automation_runs', ['id'], 'RESTRICT'),
        ],
    ];
}

/** @return array<string,array<string,string>> */
function shv2_expected_check_clauses(): array
{
    return [
        'automation_v2_policies' => [
            'ck_autov2policy_bounds' => 'verification_timeout_min BETWEEN 1 AND 1440'
                . ' AND circuit_failure_limit BETWEEN 1 AND 20'
                . ' AND circuit_window_min BETWEEN 1 AND 1440'
                . ' AND tenant_hourly_cap BETWEEN 1 AND 1000'
                . ' AND eligible_seen_within_min BETWEEN 1 AND 1440',
            'ck_autov2policy_times' => 'updated_at >= created_at',
            'ck_autov2policy_trigger' => 'CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80'
                . ' AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40'
                . ' AND CHAR_LENGTH(match_instance) BETWEEN 1 AND 64',
        ],
        'automation_run_outcomes' => [
            'ck_autorunoutcome_fingerprint' => "approval_fingerprint REGEXP '^[0-9a-f]{64}$'",
            'ck_autorunoutcome_lifecycle' => "(outcome_state = 'dispatched' AND reason_code = 'none'"
                . ' AND job_terminal_at IS NULL AND verification_due_at IS NULL'
                . ' AND evidence_observed_at IS NULL AND terminal_at IS NULL) OR '
                . "(outcome_state = 'job_done' AND reason_code = 'none'"
                . ' AND job_terminal_at IS NOT NULL AND verification_due_at IS NULL'
                . ' AND evidence_observed_at IS NULL AND terminal_at IS NULL) OR '
                . "(outcome_state = 'verification_pending' AND reason_code = 'none'"
                . ' AND job_terminal_at IS NOT NULL AND verification_due_at IS NOT NULL'
                . ' AND evidence_observed_at IS NULL AND terminal_at IS NULL) OR '
                . "(outcome_state = 'healed' AND reason_code = 'alert_resolved'"
                . ' AND job_terminal_at IS NOT NULL AND verification_due_at IS NOT NULL'
                . ' AND evidence_observed_at IS NOT NULL AND terminal_at IS NOT NULL) OR '
                . "(outcome_state = 'not_healed'"
                . " AND reason_code IN ('alert_still_open','verification_timeout')"
                . ' AND job_terminal_at IS NOT NULL AND verification_due_at IS NOT NULL'
                . ' AND evidence_observed_at IS NOT NULL AND terminal_at IS NOT NULL) OR '
                . "(outcome_state = 'no_fresh_evidence' AND reason_code = 'no_fresh_evidence'"
                . ' AND job_terminal_at IS NOT NULL AND verification_due_at IS NOT NULL'
                . ' AND evidence_observed_at IS NULL AND terminal_at IS NOT NULL) OR '
                . "(outcome_state = 'failed'"
                . " AND reason_code IN ('job_error','job_expired','job_missing','internal_error')"
                . ' AND terminal_at IS NOT NULL AND ('
                . "(reason_code IN ('job_error','job_expired') AND job_terminal_at IS NOT NULL) OR "
                . "(reason_code = 'job_missing' AND job_terminal_at IS NULL"
                . ' AND verification_due_at IS NULL AND evidence_observed_at IS NULL) OR '
                . "reason_code = 'internal_error'))",
            'ck_autorunoutcome_snapshot' => 'CHAR_LENGTH(trigger_rule_key) BETWEEN 1 AND 80'
                . ' AND CHAR_LENGTH(trigger_metric_key) BETWEEN 1 AND 40'
                . ' AND CHAR_LENGTH(trigger_instance) BETWEEN 1 AND 64'
                . ' AND verification_timeout_min BETWEEN 1 AND 1440',
            'ck_autorunoutcome_times' => 'updated_at >= created_at'
                . ' AND (job_terminal_at IS NULL OR job_terminal_at >= created_at)'
                . ' AND (verification_due_at IS NULL OR'
                . ' (job_terminal_at IS NOT NULL AND verification_due_at > job_terminal_at))'
                . ' AND (evidence_observed_at IS NULL OR'
                . ' (job_terminal_at IS NOT NULL AND evidence_observed_at >= job_terminal_at))'
                . ' AND (terminal_at IS NULL OR terminal_at >= created_at)'
                . ' AND (terminal_at IS NULL OR job_terminal_at IS NULL OR terminal_at >= job_terminal_at)'
                . ' AND (terminal_at IS NULL OR evidence_observed_at IS NULL'
                . ' OR terminal_at >= evidence_observed_at)',
        ],
    ];
}

/** @return array<string,array<string,string>> */
function shv2_expected_checks(): array
{
    $out = [];
    foreach (shv2_expected_check_clauses() as $table => $checks) {
        foreach ($checks as $name => $clause) $out[$table][$name] = shv2_normalize_expression($clause);
        ksort($out[$table]);
    }
    return $out;
}

/** @return array<string,mixed> */
function shv2_expected_schema(string $schema = 'synthetic'): array
{
    $columns = shv2_expected_columns();
    $indexes = shv2_expected_indexes();
    $foreignKeys = shv2_expected_foreign_keys($schema);
    $checks = shv2_expected_checks();
    $out = [];
    foreach (shv2_tables() as $table) {
        $out[$table] = [
            'meta' => ['engine' => 'innodb', 'collation' => 'utf8mb4_bin'],
            'columns' => $columns[$table],
            'indexes' => $indexes[$table],
            'foreign_keys' => $foreignKeys[$table],
            'checks' => $checks[$table],
        ];
    }
    return $out;
}

function shv2_table_exists(PDO $pdo, string $schema, string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() > 0;
}

/** @return array<string,mixed> */
function shv2_db_signature(PDO $pdo, string $schema): array
{
    $signature = [];
    foreach (shv2_tables() as $table) {
        $metaSt = $pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
        $metaSt->execute([$schema, $table]);
        $meta = $metaSt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($meta)) continue;

        $columnsSt = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,'
            . ' COLLATION_NAME,GENERATION_EXPRESSION FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $columnsSt->execute([$schema, $table]);
        $columns = [];
        foreach ($columnsSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[(string)$row['COLUMN_NAME']] = [
                'type' => shv2_normalize_type((string)$row['COLUMN_TYPE']),
                'nullable' => strcasecmp((string)$row['IS_NULLABLE'], 'YES') === 0,
                'default' => shv2_normalize_default($row['COLUMN_DEFAULT']),
                'extra' => shv2_normalize_extra((string)$row['EXTRA']),
                'collation' => strtolower((string)($row['COLLATION_NAME'] ?? '')),
                'generation' => trim((string)($row['GENERATION_EXPRESSION'] ?? '')),
            ];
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
        $checksSt->execute([$schema, $table]);
        $checks = [];
        foreach ($checksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $canonical = shv2_normalize_expression((string)$row['CHECK_CLAUSE']);
            $checks[(string)$row['CONSTRAINT_NAME']] = strcasecmp((string)$row['ENFORCED'], 'YES') === 0
                ? $canonical : '!not-enforced:' . $canonical;
        }

        ksort($indexes);
        ksort($foreignKeys);
        ksort($checks);
        $signature[$table] = [
            'meta' => [
                'engine' => strtolower((string)$meta['ENGINE']),
                'collation' => strtolower((string)$meta['TABLE_COLLATION']),
            ],
            'columns' => $columns,
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
            'checks' => $checks,
        ];
    }
    return $signature;
}

function shv2_signature_schema(array $actual): string
{
    foreach ($actual as $table) {
        foreach (($table['foreign_keys'] ?? []) as $foreignKey) {
            $schema = (string)($foreignKey['constraint_schema'] ?? '');
            if ($schema !== '') return $schema;
        }
    }
    return 'synthetic';
}

/** @return list<string> */
function shv2_table_signature_mismatches(string $table, array $actual, string $schema): array
{
    $expected = shv2_expected_schema($schema)[$table] ?? null;
    if (!is_array($expected)) return ["$table is not in the migration contract"];
    $mismatches = [];
    if (($actual['meta'] ?? null) !== $expected['meta']) $mismatches[] = "$table engine or collation mismatch";
    $actualColumns = $actual['columns'] ?? [];
    if (array_keys($actualColumns) !== array_keys($expected['columns'])) {
        $mismatches[] = "$table column set or order mismatch";
    }
    foreach ($expected['columns'] as $name => $spec) {
        if (($actualColumns[$name] ?? null) !== $spec) $mismatches[] = "$table column $name mismatch";
    }
    foreach (['indexes' => 'index', 'foreign_keys' => 'foreign key', 'checks' => 'check constraint'] as $key => $label) {
        $got = $actual[$key] ?? [];
        $want = $expected[$key];
        ksort($got);
        ksort($want);
        if ($got !== $want) {
            if ($key === 'checks') {
                foreach ($want as $name => $clause) {
                    if (($got[$name] ?? null) !== $clause) $mismatches[] = "$table check constraint $name mismatch";
                }
                foreach (array_diff_key($got, $want) as $name => $clause) {
                    $mismatches[] = "$table unexpected check constraint $name";
                }
            } else {
                $mismatches[] = "$table $label set mismatch";
            }
        }
    }
    return array_values(array_unique($mismatches));
}

/** @return list<string> */
function shv2_signature_mismatches(array $actual, ?string $schema = null): array
{
    $schema ??= shv2_signature_schema($actual);
    $expected = shv2_expected_schema($schema);
    $mismatches = [];
    if (array_keys($actual) !== array_keys($expected)) $mismatches[] = 'table set or order mismatch';
    foreach ($expected as $table => $want) {
        $got = $actual[$table] ?? null;
        if (!is_array($got)) { $mismatches[] = "$table missing"; continue; }
        array_push($mismatches, ...shv2_table_signature_mismatches($table, $got, $schema));
    }
    return array_values(array_unique($mismatches));
}

/**
 * @param list<string> $presentTables
 * @param array<string,bool> $exactByTable
 * @param array<string,int> $rowsByTable Values are 0/1 row-presence indicators, never data.
 * @return array<string,mixed>
 */
function shv2_classify_state(array $presentTables, array $exactByTable, array $rowsByTable): array
{
    $tables = shv2_tables();
    $present = array_fill_keys($presentTables, true);
    $nonemptyTables = 0;
    foreach ($rowsByTable as $hasRows) $nonemptyTables += (int)$hasRows > 0 ? 1 : 0;

    $all = count($presentTables) === count($tables);
    foreach ($tables as $table) {
        $all = $all && isset($present[$table]) && (($exactByTable[$table] ?? false) === true);
    }
    $policiesOnly = $presentTables === ['automation_v2_policies'];
    $partial = $policiesOnly
        && (($exactByTable['automation_v2_policies'] ?? false) === true)
        && $nonemptyTables === 0;
    $tableExists = $presentTables !== [];
    return [
        'table_exists' => $tableExists,
        'schema_ok' => $all,
        'row_count' => $nonemptyTables,
        'row_count_is_nonempty_table_count' => true,
        'column_exists' => $all,
        'column_ok' => $all,
        'partial_create_ok' => $partial,
        'present_tables' => $presentTables,
        'rows_by_table' => $rowsByTable,
        'drift' => $tableExists && !$all && !$partial,
    ];
}

/** @return array<string,mixed> */
function shv2_migration_snapshot(PDO $pdo, string $schema): array
{
    $signature = shv2_db_signature($pdo, $schema);
    $present = [];
    $exact = [];
    $rowsByTable = [];
    $mismatches = [];
    foreach (shv2_tables() as $table) {
        if (!isset($signature[$table])) { $exact[$table] = false; continue; }
        $present[] = $table;
        $rowsByTable[$table] = (int)$pdo->query(
            'SELECT EXISTS(SELECT 1 FROM `' . $table . '` LIMIT 1)'
        )->fetchColumn();
        $tableMismatches = shv2_table_signature_mismatches($table, $signature[$table], $schema);
        $exact[$table] = $tableMismatches === [];
        array_push($mismatches, ...$tableMismatches);
    }
    $state = shv2_classify_state($present, $exact, $rowsByTable);
    if ($state['drift'] && $mismatches === []) {
        $mismatches[] = $present === ['automation_run_outcomes']
            ? 'outcomes table exists without its policies-table prefix'
            : 'existing tables are not the exact empty resumable prefix';
    }
    $state['mismatches'] = array_slice(array_values(array_unique($mismatches)), 0, 40);
    return $state;
}

/** @return list<string> */
function shv2_missing_prerequisites(PDO $pdo, string $schema): array
{
    $missing = [];
    foreach (shv2_prerequisite_tables() as $table) {
        if (!shv2_table_exists($pdo, $schema, $table)) $missing[] = $table;
    }
    return $missing;
}

/**
 * Refuse before the first auto-committing CREATE unless both referenced parents can produce the exact
 * pinned foreign keys. This prevents a compatible automations parent from committing the policies table
 * before an incompatible automation_runs parent fails the second CREATE.
 *
 * @return list<string>
 */
function shv2_prerequisite_mismatches(PDO $pdo, string $schema): array
{
    $mismatches = [];
    foreach (shv2_prerequisite_tables() as $table) {
        $meta = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
        $meta->execute([$schema, $table]);
        $engine = $meta->fetchColumn();
        if ($engine === false) { $mismatches[] = "$table missing"; continue; }
        if (strcasecmp((string)$engine, 'InnoDB') !== 0) $mismatches[] = "$table engine mismatch";

        $column = $pdo->prepare('SELECT COLUMN_TYPE,IS_NULLABLE,GENERATION_EXPRESSION'
            . ' FROM information_schema.COLUMNS'
            . " WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME='id'");
        $column->execute([$schema, $table]);
        $id = $column->fetch(PDO::FETCH_ASSOC);
        if (!is_array($id)
            || shv2_normalize_type((string)($id['COLUMN_TYPE'] ?? '')) !== shv2_normalize_type('int unsigned')
            || strcasecmp((string)($id['IS_NULLABLE'] ?? ''), 'NO') !== 0
            || trim((string)($id['GENERATION_EXPRESSION'] ?? '')) !== '') {
            $mismatches[] = "$table id column is not exact int unsigned non-null";
        }

        $indexes = $pdo->prepare('SELECT INDEX_NAME,COLUMN_NAME,SEQ_IN_INDEX,NON_UNIQUE'
            . ' FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $indexes->execute([$schema, $table]);
        $primary = [];
        $primaryUnique = false;
        foreach ($indexes->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string)$row['INDEX_NAME'] !== 'PRIMARY') continue;
            $primary[(int)$row['SEQ_IN_INDEX']] = (string)$row['COLUMN_NAME'];
            $primaryUnique = $primaryUnique || (int)$row['NON_UNIQUE'] === 0;
        }
        ksort($primary);
        if (!$primaryUnique || array_values($primary) !== ['id']) {
            $mismatches[] = "$table id is not the sole primary key";
        }
    }
    return array_slice(array_values(array_unique($mismatches)), 0, 10);
}

/**
 * Apply only missing statements from the sole recoverable empty prefix and verify the exact final state.
 * The caller owns the connection-level advisory lock and the protected runner owns backup/intent/receipt.
 *
 * @param list<string> $statements
 * @return array{pre:array<string,mixed>,post:array<string,mixed>}
 */
function shv2_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!shv2_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    $prerequisiteMismatches = shv2_prerequisite_mismatches($pdo, $schema);
    if ($prerequisiteMismatches !== []) {
        throw new RuntimeException('incompatible prerequisite ' . $prerequisiteMismatches[0]);
    }
    $pre = shv2_migration_snapshot($pdo, $schema);
    if ($pre['drift']) throw new UnexpectedValueException('existing object drift');

    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $present = array_fill_keys($pre['present_tables'], true);
    foreach (shv2_tables() as $index => $table) {
        if (!isset($present[$table])) $pdo->exec($statements[$index + 2]);
    }
    $post = shv2_migration_snapshot($pdo, $schema);
    if (!$post['schema_ok']) throw new RuntimeException('post-apply exact schema verification failed');
    return ['pre' => $pre, 'post' => $post];
}

function shv2_migration_lock(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    return $st->execute([MP_SHV2_MIGRATION_LOCK]) && (int)$st->fetchColumn() === 1;
}

function shv2_migration_unlock(PDO $pdo): void
{
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([MP_SHV2_MIGRATION_LOCK]);
    } catch (Throwable $e) { }
}
