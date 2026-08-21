<?php
/**
 * Pure exact-payload and exact-schema verifier for the Self-Healing v2 Slice 1 migration.
 *
 * The normal test path reads only the tracked SQL file and synthetic PHP arrays. It opens no database,
 * reads no portal configuration, and performs no network or filesystem writes. The MySQL integration test
 * defines MP_SHV2_VERIFIER_LIBRARY_ONLY and reuses the same exact metadata contract against
 * information_schema.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const MP_SHV2_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-08-21_self_healing_v2.sql';
const MP_SHV2_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_SHV2_MIGRATION_FULL_SHA256 = '95ff13edced5d729dbe1b6d8f2ee0c19a53472ff4f68c0e64cd56e92e4f80a6f';
const MP_SHV2_MIGRATION_EXEC_SHA256 = '59ed10ce30a28518e0293e05d114f0ead2808d384392225c8844005ef7775853';

/** @return list<string> */
function shv2_tables(): array
{
    return ['automation_v2_policies', 'automation_run_outcomes'];
}

/** @return array<string,mixed> */
function shv2_expected_schema(): array
{
    $column = static fn(
        string $type,
        bool $nullable,
        mixed $default,
        string $extra = '',
        string $collation = ''
    ): array => [
        'type' => $type,
        'nullable' => $nullable,
        'default' => $default,
        'extra' => $extra,
        'collation' => $collation,
    ];
    $indexColumn = static fn(string $name): array => [
        'name' => $name,
        'sub_part' => null,
        'order' => 'A',
        'expression' => null,
    ];

    return [
        'automation_v2_policies' => [
            'meta' => ['engine' => 'innodb', 'collation' => 'utf8mb4_bin'],
            'columns' => [
                'automation_id' => $column('int unsigned', false, null),
                'match_rule_key' => $column('varchar(80)', false, null, '', 'utf8mb4_bin'),
                'match_metric_key' => $column('varchar(40)', false, null, '', 'utf8mb4_bin'),
                'match_instance' => $column('varchar(64)', false, null, '', 'utf8mb4_bin'),
                'verification_timeout_min' => $column('smallint unsigned', false, '5'),
                'circuit_failure_limit' => $column('tinyint unsigned', false, '3'),
                'circuit_window_min' => $column('smallint unsigned', false, '60'),
                'tenant_hourly_cap' => $column('smallint unsigned', false, '10'),
                'eligible_seen_within_min' => $column('smallint unsigned', false, '10'),
                'created_at' => $column('datetime', false, 'current_timestamp', 'default_generated'),
                'updated_at' => $column(
                    'datetime',
                    false,
                    'current_timestamp',
                    'default_generated on update current_timestamp'
                ),
            ],
            'indexes' => [
                'PRIMARY' => [
                    'columns' => [$indexColumn('automation_id')],
                    'unique' => true,
                    'type' => 'BTREE',
                    'visible' => true,
                ],
            ],
            'foreign_keys' => [
                'fk_autov2policy_automation' => [
                    'columns' => ['automation_id'],
                    'table' => 'automations',
                    'ref' => ['id'],
                    'update' => 'RESTRICT',
                    'delete' => 'CASCADE',
                ],
            ],
            'checks' => [
                'ck_autov2policy_bounds' => true,
                'ck_autov2policy_times' => true,
                'ck_autov2policy_trigger' => true,
            ],
        ],
        'automation_run_outcomes' => [
            'meta' => ['engine' => 'innodb', 'collation' => 'utf8mb4_bin'],
            'columns' => [
                'automation_run_id' => $column('int unsigned', false, null),
                'outcome_state' => $column(
                    "enum('dispatched','job_done','verification_pending','healed','not_healed','no_fresh_evidence','failed')",
                    false,
                    'dispatched',
                    '',
                    'utf8mb4_bin'
                ),
                'reason_code' => $column(
                    "enum('none','job_error','job_expired','job_missing','alert_resolved','alert_still_open','no_fresh_evidence','verification_timeout','internal_error')",
                    false,
                    'none',
                    '',
                    'utf8mb4_bin'
                ),
                'approval_fingerprint' => $column('char(64)', false, null, '', 'ascii_bin'),
                'trigger_rule_key' => $column('varchar(80)', false, null, '', 'utf8mb4_bin'),
                'trigger_metric_key' => $column('varchar(40)', false, null, '', 'utf8mb4_bin'),
                'trigger_instance' => $column('varchar(64)', false, null, '', 'utf8mb4_bin'),
                'verification_timeout_min' => $column('smallint unsigned', false, null),
                'job_terminal_at' => $column('datetime', true, null),
                'verification_due_at' => $column('datetime', true, null),
                'evidence_observed_at' => $column('datetime', true, null),
                'terminal_at' => $column('datetime', true, null),
                'created_at' => $column('datetime', false, 'current_timestamp', 'default_generated'),
                'updated_at' => $column(
                    'datetime',
                    false,
                    'current_timestamp',
                    'default_generated on update current_timestamp'
                ),
            ],
            'indexes' => [
                'PRIMARY' => [
                    'columns' => [$indexColumn('automation_run_id')],
                    'unique' => true,
                    'type' => 'BTREE',
                    'visible' => true,
                ],
                'idx_autorunoutcome_state_due' => [
                    'columns' => [
                        $indexColumn('outcome_state'),
                        $indexColumn('verification_due_at'),
                        $indexColumn('automation_run_id'),
                    ],
                    'unique' => false,
                    'type' => 'BTREE',
                    'visible' => true,
                ],
            ],
            'foreign_keys' => [
                'fk_autorunoutcome_run' => [
                    'columns' => ['automation_run_id'],
                    'table' => 'automation_runs',
                    'ref' => ['id'],
                    'update' => 'RESTRICT',
                    'delete' => 'RESTRICT',
                ],
            ],
            'checks' => [
                'ck_autorunoutcome_fingerprint' => true,
                'ck_autorunoutcome_lifecycle' => true,
                'ck_autorunoutcome_snapshot' => true,
                'ck_autorunoutcome_times' => true,
            ],
        ],
    ];
}

function shv2_repo_root(): string
{
    return dirname(__DIR__, 3);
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
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

/** @return list<string> */
function shv2_payload_errors(string $sql): array
{
    $errors = [];
    $normalized = shv2_normalize_sql($sql);
    $exec = shv2_exec_section($normalized);
    if ($exec === '') return ['executable marker is missing'];
    if (hash('sha256', $normalized) !== MP_SHV2_MIGRATION_FULL_SHA256) $errors[] = 'full payload hash mismatch';
    if (hash('sha256', $exec) !== MP_SHV2_MIGRATION_EXEC_SHA256) $errors[] = 'executable payload hash mismatch';

    $statements = shv2_split_statements($exec);
    if (count($statements) !== 4) {
        $errors[] = 'payload must contain exactly two SET statements and two CREATE statements';
        return $errors;
    }
    if ($statements[0] !== rtrim(MP_SHV2_MIGRATION_START_MARKER, ';')) $errors[] = 'SET NAMES statement mismatch';
    if ($statements[1] !== "SET time_zone = '+00:00'") $errors[] = 'UTC statement mismatch';
    if (!str_starts_with($statements[2], 'CREATE TABLE IF NOT EXISTS automation_v2_policies (')) {
        $errors[] = 'policy table is missing or out of order';
    }
    if (!str_starts_with($statements[3], 'CREATE TABLE IF NOT EXISTS automation_run_outcomes (')) {
        $errors[] = 'outcome table is missing or out of order';
    }
    foreach ($statements as $statement) {
        if (preg_match('/^(?:INSERT|UPDATE|DELETE|ALTER|DROP|REPLACE|TRUNCATE|CALL|DO)\b/i', $statement) === 1) {
            $errors[] = 'payload contains mutation other than the two additive CREATE statements';
        }
    }
    $createOnly = $statements[2] . "\n" . $statements[3];
    if (preg_match('/(?:^|\n)\s*tenant_id\s+/i', $createOnly) === 1) $errors[] = 'indirect-tenant tables must not duplicate tenant_id';
    if (preg_match('/(?:^|\n)\s*(?:stdout|stderr|output|raw_error|error_text|payload|script_body|command)\s+/i', $createOnly) === 1) {
        $errors[] = 'outcome schema contains a forbidden raw-output or payload column';
    }

    $flat = preg_replace('/\s+/', ' ', $createOnly) ?: '';
    $required = [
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
    ];
    foreach ($required as $needle) {
        if (!str_contains($flat, $needle)) $errors[] = "required payload contract missing: $needle";
    }
    return array_values(array_unique($errors));
}

function shv2_normalize_default(mixed $value): mixed
{
    if ($value === null) return null;
    $value = strtolower(trim((string)$value));
    return trim($value, '()');
}

/** @return list<string> */
function shv2_signature_mismatches(array $actual): array
{
    $expected = shv2_expected_schema();
    $mismatches = [];
    if (array_keys($actual) !== array_keys($expected)) $mismatches[] = 'table set or order mismatch';
    foreach ($expected as $table => $want) {
        $got = $actual[$table] ?? null;
        if (!is_array($got)) { $mismatches[] = "$table missing"; continue; }
        if (($got['meta'] ?? null) !== $want['meta']) $mismatches[] = "$table engine or collation mismatch";
        $gotColumns = $got['columns'] ?? [];
        if (array_keys($gotColumns) !== array_keys($want['columns'])) $mismatches[] = "$table column set or order mismatch";
        foreach ($want['columns'] as $name => $spec) {
            if (($gotColumns[$name] ?? null) !== $spec) $mismatches[] = "$table column $name mismatch";
        }
        foreach (['indexes' => 'index', 'foreign_keys' => 'foreign key', 'checks' => 'check constraint'] as $key => $label) {
            $gotSet = $got[$key] ?? [];
            $wantSet = $want[$key];
            ksort($gotSet);
            ksort($wantSet);
            if ($gotSet !== $wantSet) $mismatches[] = "$table $label set mismatch";
        }
    }
    return array_values(array_unique($mismatches));
}

/** @return array<string,mixed> */
function shv2_db_signature(PDO $pdo, string $schema): array
{
    $signature = [];
    foreach (shv2_tables() as $table) {
        $metaSt = $pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
        $metaSt->execute([$schema, $table]);
        $meta = $metaSt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($meta)) continue;

        $columnsSt = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME'
            . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $columnsSt->execute([$schema, $table]);
        $columns = [];
        foreach ($columnsSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[(string)$row['COLUMN_NAME']] = [
                'type' => strtolower((string)$row['COLUMN_TYPE']),
                'nullable' => strcasecmp((string)$row['IS_NULLABLE'], 'YES') === 0,
                'default' => shv2_normalize_default($row['COLUMN_DEFAULT']),
                'extra' => strtolower(trim(preg_replace('/\s+/', ' ', (string)$row['EXTRA']) ?: '')),
                'collation' => strtolower((string)($row['COLLATION_NAME'] ?? '')),
            ];
        }

        $indexesSt = $pdo->prepare('SELECT INDEX_NAME,COLUMN_NAME,NON_UNIQUE,SUB_PART,COLLATION,INDEX_TYPE,IS_VISIBLE,EXPRESSION'
            . ' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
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
        }

        $fksSt = $pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,'
            . ' r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k'
            . ' JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA'
            . ' AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME'
            . ' WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL'
            . ' ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
        $fksSt->execute([$schema, $table]);
        $foreignKeys = [];
        foreach ($fksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string)$row['CONSTRAINT_NAME'];
            $foreignKeys[$name]['columns'][] = (string)$row['COLUMN_NAME'];
            $foreignKeys[$name]['table'] = (string)$row['REFERENCED_TABLE_NAME'];
            $foreignKeys[$name]['ref'][] = (string)$row['REFERENCED_COLUMN_NAME'];
            $foreignKeys[$name]['update'] = strtoupper((string)$row['UPDATE_RULE']);
            $foreignKeys[$name]['delete'] = strtoupper((string)$row['DELETE_RULE']);
        }

        $checksSt = $pdo->prepare("SELECT tc.CONSTRAINT_NAME,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc"
            . " WHERE tc.CONSTRAINT_SCHEMA=? AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK'"
            . ' ORDER BY tc.CONSTRAINT_NAME');
        $checksSt->execute([$schema, $table]);
        $checks = [];
        foreach ($checksSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $checks[(string)$row['CONSTRAINT_NAME']] = strcasecmp((string)$row['ENFORCED'], 'YES') === 0;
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

if (!defined('MP_SHV2_VERIFIER_LIBRARY_ONLY')) {
    $pass = 0;
    $fail = 0;
    $test = static function (string $name, bool $ok) use (&$pass, &$fail): void {
        if ($ok) { $pass++; echo "ok $name\n"; }
        else { $fail++; echo "FAIL $name\n"; }
    };

    $path = shv2_repo_root() . '/' . MP_SHV2_MIGRATION_REPO_PATH;
    $sql = is_file($path) ? file_get_contents($path) : false;
    $test('tracked migration is readable', is_string($sql));
    if (is_string($sql)) {
        $payloadErrors = shv2_payload_errors($sql);
        $test('payload bytes, statement set, order, and safety contract are exact', $payloadErrors === []);
        if ($payloadErrors !== []) echo '  ' . implode("\n  ", $payloadErrors) . "\n";
    }

    $expected = shv2_expected_schema();
    $test('canonical exact-schema fixture is accepted', shv2_signature_mismatches($expected) === []);

    $mutated = $expected;
    $mutated['automation_run_outcomes']['meta']['collation'] = 'utf8mb4_general_ci';
    $test('table metadata drift is refused', shv2_signature_mismatches($mutated) !== []);

    $mutated = $expected;
    $state = $mutated['automation_run_outcomes']['columns']['outcome_state'];
    unset($mutated['automation_run_outcomes']['columns']['outcome_state']);
    $mutated['automation_run_outcomes']['columns']['outcome_state'] = $state;
    $test('column-order drift is refused', shv2_signature_mismatches($mutated) !== []);

    $mutated = $expected;
    $mutated['automation_run_outcomes']['columns']['outcome_state']['type'] = "enum('dispatched','healed','failed')";
    $test('seven-state ENUM drift is refused', shv2_signature_mismatches($mutated) !== []);

    $mutated = $expected;
    $mutated['automation_run_outcomes']['indexes']['idx_unexpected'] = $mutated['automation_run_outcomes']['indexes']['PRIMARY'];
    $test('unexpected index drift is refused', shv2_signature_mismatches($mutated) !== []);

    $mutated = $expected;
    $mutated['automation_v2_policies']['foreign_keys']['fk_autov2policy_automation']['delete'] = 'RESTRICT';
    $test('policy foreign-key cascade drift is refused', shv2_signature_mismatches($mutated) !== []);

    $mutated = $expected;
    $mutated['automation_run_outcomes']['foreign_keys']['fk_autorunoutcome_run']['delete'] = 'CASCADE';
    $test('outcome-retention foreign-key drift is refused', shv2_signature_mismatches($mutated) !== []);

    $mutated = $expected;
    unset($mutated['automation_run_outcomes']['checks']['ck_autorunoutcome_lifecycle']);
    $test('missing lifecycle CHECK is refused', shv2_signature_mismatches($mutated) !== []);

    $test('schema has exactly two indirect-tenant tables',
        shv2_tables() === ['automation_v2_policies', 'automation_run_outcomes']
        && !isset($expected['automation_v2_policies']['columns']['tenant_id'])
        && !isset($expected['automation_run_outcomes']['columns']['tenant_id']));

    echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
    exit($fail === 0 ? 0 : 1);
}
