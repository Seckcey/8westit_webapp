<?php
/**
 * Milepost deploy — Phase 4A.4 SIGNATURE tests against a realistic information_schema-normalized fixture.
 *
 * WHY THIS FILE EXISTS. The migration scenario runner stubs introspect/apply with canned
 * `"schema_ok":true` JSON, so mp_expected_signature() / mp_compare_signature() were never exercised against
 * the shape a real MySQL/InnoDB table actually produces. That gap let a wrong expectation ship: the expected
 * index map omitted the index InnoDB creates automatically to back the declared foreign key
 * fk_aad_decided_by, so post-apply verification failed against a correctly created table (run 29515119556).
 *
 * These tests build the ACTUAL signature the way mp_snapshot() would from information_schema — including
 * that backing index — and drive the real functions. A canned truth value can never satisfy them.
 *
 * Pure + hermetic: no database, no network, no filesystem writes. Exit 0 = pass.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
define('MP_APPLIER_PURE_TESTS', true);                  // load the pure functions; skip the CLI dispatch
require_once $root . '/apply_phase4a4_migration.php';

$failures = 0;
$checks   = 0;

function check(string $name, bool $cond): void {
    global $failures, $checks;
    $checks++;
    if ($cond) { echo "  ok   $name\n"; }
    else       { echo "  FAIL $name\n"; $failures++; }
}

/**
 * The signature a REAL MySQL 8.0 / InnoDB table produces for this migration, normalized exactly as
 * mp_snapshot() normalizes it (information_schema.COLUMNS + .STATISTICS + .KEY_COLUMN_USAGE /
 * .REFERENTIAL_CONSTRAINTS). Note `fk_aad_decided_by` under BOTH indexes and foreign_keys: InnoDB requires
 * an index on a foreign key's referencing column and creates one named after the constraint when the DDL
 * declares none. STATISTICS reports it like any other index.
 */
function mysql_actual_signature(): array {
    return [
        'engine'  => 'InnoDB',
        'charset' => 'utf8mb4_0900_ai_ci',   // information_schema exposes the collation, not the bare charset
        'columns' => [
            'id'           => ['column_type' => 'bigint unsigned',                        'nullable' => false, 'extra' => 'auto_increment'],
            'subject_type' => ['column_type' => "enum('script','schedule','automation')", 'nullable' => false, 'extra' => ''],
            'subject_id'   => ['column_type' => 'int unsigned',                           'nullable' => false, 'extra' => ''],
            'fingerprint'  => ['column_type' => 'char(64)',                               'nullable' => false, 'extra' => ''],
            'decision'     => ['column_type' => "enum('approved','rejected')",            'nullable' => false, 'extra' => ''],
            'note'         => ['column_type' => 'varchar(500)',                           'nullable' => false, 'extra' => ''],
            'decided_by'   => ['column_type' => 'int unsigned',                           'nullable' => true,  'extra' => ''],
            'decided_at'   => ['column_type' => 'datetime',                               'nullable' => false, 'extra' => 'DEFAULT_GENERATED'],
        ],
        'indexes' => [
            'PRIMARY'              => ['id'],
            'fk_aad_decided_by'    => ['decided_by'],   // <-- InnoDB's auto-created FK backing index
            'idx_aad_subject_fp'   => ['subject_type', 'subject_id', 'fingerprint', 'id'],
            'idx_aad_subject_hist' => ['subject_type', 'subject_id', 'id'],
        ],
        'foreign_keys' => [
            'fk_aad_decided_by' => ['decided_by', 'users', 'id', 'SET NULL'],
        ],
    ];
}

echo "Phase 4A.4 signature fixture tests\n";

/* ── 1. The real MySQL-rendered signature (WITH the FK backing index) must pass cleanly. ─────────────── */
$m = mp_compare_signature(mp_expected_signature(), mysql_actual_signature());
check('a real MySQL/InnoDB signature carrying fk_aad_decided_by => [decided_by] passes with zero mismatches',
      $m === []);
if ($m !== []) { echo "       unexpected mismatches: " . implode(' | ', $m) . "\n"; }

/* ── 2. The same signature WITHOUT the backing index must now fail as MISSING. This is the regression
      lock: it proves the expectation is genuinely asserted, not merely tolerated. ───────────────────── */
$a = mysql_actual_signature();
unset($a['indexes']['fk_aad_decided_by']);
$m = mp_compare_signature(mp_expected_signature(), $a);
check('without the FK backing index -> exactly "missing index fk_aad_decided_by"',
      $m === ['missing index fk_aad_decided_by']);
if ($m !== ['missing index fk_aad_decided_by']) { echo "       got: " . implode(' | ', $m) . "\n"; }

/* ── 3. A backing index of the WRONG SHAPE must fail (not silently accepted because the name matches). ─ */
$a = mysql_actual_signature();
$a['indexes']['fk_aad_decided_by'] = ['decided_by', 'id'];
$m = mp_compare_signature(mp_expected_signature(), $a);
check('a wrongly-shaped fk_aad_decided_by index -> "index fk_aad_decided_by columns mismatch"',
      $m === ['index fk_aad_decided_by columns mismatch']);

$a = mysql_actual_signature();
$a['indexes']['fk_aad_decided_by'] = ['decision'];
$m = mp_compare_signature(mp_expected_signature(), $a);
check('an fk_aad_decided_by index on the wrong column -> columns mismatch',
      $m === ['index fk_aad_decided_by columns mismatch']);

/* ── 4. An UNRELATED extra index must still be rejected — the fix must not have opened a hole. ───────── */
$a = mysql_actual_signature();
$a['indexes']['idx_someone_added_this'] = ['note'];
$m = mp_compare_signature(mp_expected_signature(), $a);
check('an unrelated extra index is still rejected as unexpected',
      $m === ['unexpected index idx_someone_added_this']);

/* ── 5. The expected foreign key must still exist and match exactly. ─────────────────────────────────── */
$exp = mp_expected_signature();
check('expected signature still declares the fk_aad_decided_by foreign key',
      ($exp['foreign_keys']['fk_aad_decided_by'] ?? null) === ['decided_by', 'users', 'id', 'SET NULL']);

$a = mysql_actual_signature();
unset($a['foreign_keys']['fk_aad_decided_by']);
$m = mp_compare_signature(mp_expected_signature(), $a);
check('a missing foreign key is still reported even though the backing index is present',
      in_array('missing foreign key fk_aad_decided_by', $m, true));

$a = mysql_actual_signature();
$a['foreign_keys']['fk_aad_decided_by'] = ['decided_by', 'users', 'id', 'CASCADE'];
$m = mp_compare_signature(mp_expected_signature(), $a);
check('a foreign key with the wrong delete rule is still rejected',
      $m === ['foreign key fk_aad_decided_by mismatch']);

/* ── 6. The expectation itself: the backing index is declared, and the FK is NOT double-counted away. ── */
$exp = mp_expected_signature();
check('expected indexes now include the InnoDB FK backing index',
      ($exp['indexes']['fk_aad_decided_by'] ?? null) === ['decided_by']);
check('expected indexes still include the two explicit KEYs and PRIMARY',
      ($exp['indexes']['PRIMARY'] ?? null) === ['id']
   && ($exp['indexes']['idx_aad_subject_fp'] ?? null) === ['subject_type', 'subject_id', 'fingerprint', 'id']
   && ($exp['indexes']['idx_aad_subject_hist'] ?? null) === ['subject_type', 'subject_id', 'id']);
check('expected index map has exactly four entries (no others crept in)',
      count($exp['indexes']) === 4);

/* ── 7. Other real-schema drift must still be caught (the fix is narrow). ────────────────────────────── */
$a = mysql_actual_signature();
$a['engine'] = 'MyISAM';
check('engine drift still caught', in_array('engine mismatch', mp_compare_signature(mp_expected_signature(), $a), true));

$a = mysql_actual_signature();
$a['columns']['note']['column_type'] = 'varchar(1000)';
check('column type drift still caught', in_array('column note type mismatch', mp_compare_signature(mp_expected_signature(), $a), true));

$a = mysql_actual_signature();
$a['columns']['secret_payload'] = ['column_type' => 'text', 'nullable' => true, 'extra' => ''];
check('an unexpected extra column still caught', in_array('unexpected column secret_payload', mp_compare_signature(mp_expected_signature(), $a), true));

/* ── 8. INCIDENT REPRODUCTION. Drive the OLD (pre-fix) expectation against the same real signature and
      prove it yields the exact mismatch production reported in run 29515119556:
          {"schema_ok":false,"row_count":0,"mismatches":["unexpected index fk_aad_decided_by"]}
      This pins the test to the real defect rather than merely restating the new behaviour. ───────────── */
$oldExpected = mp_expected_signature();
unset($oldExpected['indexes']['fk_aad_decided_by']);        // exactly the pre-fix expectation
$m = mp_compare_signature($oldExpected, mysql_actual_signature());
check('the pre-fix expectation reproduces run 29515119556 exactly: ["unexpected index fk_aad_decided_by"]',
      $m === ['unexpected index fk_aad_decided_by']);
check('...and the corrected expectation clears that same signature',
      mp_compare_signature(mp_expected_signature(), mysql_actual_signature()) === []);

echo "\n$checks checks, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
