<?php
/**
 * Milepost deploy — Phase 7 T-6 applier fixture tests (hermetic, DB-free, CLI-only).
 *
 * Drives the REAL pure functions of apply_phase7_t6_tenant_settings_migration.php — the exec-section
 * extractor + checksum, the statement splitter, the expected-signature comparator — against the REAL
 * committed migration file and information_schema-shaped fixtures. The scenario runner's canned JSON
 * can never substitute for this (the run-29515119556 lesson): a canned truth value cannot satisfy a
 * comparator that reads the actual artifact.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }

define('MP_T6_APPLIER_PURE_TESTS', 1);
require __DIR__ . '/../apply_phase7_t6_tenant_settings_migration.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else       { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── 1. The REAL migration file: marker, pinned exec-section checksum, statement split. ────────── */

$mig = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-10_phase7_t6_tenant_settings.sql');
t('the committed migration file is readable', $mig !== false);
$mig = (string)$mig;

t('the executable section starts at the pinned marker', mp_exec_section($mig) !== '');
t('the executable-section checksum matches the compiled-in pin',
    mp_exec_section_sha($mig) === MP_MIG_EXEC_SHA256);

$stmts = mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $mig)));
t('the executable section splits into exactly three statements (SET NAMES + CREATE + seed)',
    count($stmts) === 3);
t('statement 1 is the charset pin', stripos($stmts[0], 'SET NAMES utf8mb4') === 0);
t('statement 2 creates tenant_settings idempotently',
    stripos($stmts[1], 'CREATE TABLE IF NOT EXISTS tenant_settings') === 0);
t('statement 2 carries the pinned FK name',
    strpos($stmts[1], 'fk_tenant_settings_tenant') !== false);
t('statement 3 seeds the house tenant idempotently',
    stripos($stmts[2], 'INSERT IGNORE INTO tenant_settings') === 0
    && strpos($stmts[2], '(1, NULL)') !== false);
t('no statement mutates any other object (ON UPDATE / ON DELETE column clauses aside)',
    !preg_match('/(?<!ON )\b(?:UPDATE|DELETE|DROP|ALTER)\b/i', $stmts[1] . ' ' . $stmts[2]));

/* ── 2. The signature comparator against information_schema-shaped fixtures. ───────────────────── */

/** The exact actual-signature shape a healthy post-T-6 introspection produces. */
function mp_fixture_actual(): array
{
    return [
        'engine'  => 'InnoDB',
        'charset' => 'utf8mb4_0900_ai_ci',
        'columns' => [
            'tenant_id'      => ['data_type' => 'int',      'column_type' => 'int unsigned', 'nullable' => false, 'extra' => ''],
            'alert_email_to' => ['data_type' => 'text',     'column_type' => 'text',         'nullable' => true,  'extra' => ''],
            'created_at'     => ['data_type' => 'datetime', 'column_type' => 'datetime',     'nullable' => false, 'extra' => 'default_generated'],
            'updated_at'     => ['data_type' => 'datetime', 'column_type' => 'datetime',     'nullable' => false, 'extra' => 'default_generated on update current_timestamp'],
        ],
        'indexes' => ['PRIMARY' => ['tenant_id']],
        'foreign_keys' => ['fk_tenant_settings_tenant' => ['tenant_id', 'tenants', 'id', 'RESTRICT']],
    ];
}

t('a healthy post-T-6 shape produces zero mismatches',
    mp_compare_signature(mp_expected_signature(), mp_fixture_actual()) === []);

$bad = mp_fixture_actual();
$bad['columns']['alert_email_to']['nullable'] = false;
t('a nullability drift is reported', in_array('column alert_email_to nullability mismatch',
    mp_compare_signature(mp_expected_signature(), $bad), true));

$bad = mp_fixture_actual();
unset($bad['foreign_keys']['fk_tenant_settings_tenant']);
t('a missing FK is reported', in_array('missing foreign key fk_tenant_settings_tenant',
    mp_compare_signature(mp_expected_signature(), $bad), true));

$bad = mp_fixture_actual();
$bad['foreign_keys']['fk_tenant_settings_tenant'][3] = 'CASCADE';
t('a cascade delete rule is refused (RESTRICT is the pinned posture)',
    mp_compare_signature(mp_expected_signature(), $bad) !== []);

$bad = mp_fixture_actual();
$bad['columns']['surprise'] = ['data_type' => 'text', 'column_type' => 'text', 'nullable' => true, 'extra' => ''];
t('an unexpected column is reported', in_array('unexpected column surprise',
    mp_compare_signature(mp_expected_signature(), $bad), true));

$bad = mp_fixture_actual();
$bad['indexes']['sneaky_idx'] = ['alert_email_to'];
t('an unexpected index is reported', in_array('unexpected index sneaky_idx',
    mp_compare_signature(mp_expected_signature(), $bad), true));

/* ── 3. The exec-section extractor refuses a marker-less payload. ──────────────────────────────── */

t('a payload without the marker yields an empty exec section (fails the checksum, refused)',
    mp_exec_section('SELECT 1;') === '' && mp_exec_section_sha('SELECT 1;') === '');

echo "\n";
if ($FAIL === 0) { echo "ALL {$PASS} CHECKS PASSED\n"; exit(0); }
echo "{$FAIL} CHECK(S) FAILED ({$PASS} passed)\n";
exit(1);
