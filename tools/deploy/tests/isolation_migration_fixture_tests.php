<?php
/**
 * Milepost deploy — Phase 6.1c COLUMN + SEED fixture tests against information_schema-shaped data.
 *
 * WHY THIS FILE EXISTS. The migration scenario runner stubs introspect/apply with canned `"schema_ok":true`
 * JSON, so mp_compare_column() / mp_compare_seed_rows() would otherwise never be exercised against the shape
 * a real MySQL introspection produces. That exact gap once let a wrong expectation ship (4A.4 run
 * 29515119556). These tests drive the REAL pure functions with fixtures shaped exactly like
 * mp_actual_column() / mp_actual_seed_rows() normalize information_schema — a canned truth value can never
 * satisfy them.
 *
 * Pure + hermetic: no database, no network, no filesystem writes. Exit 0 = pass.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
define('MP_P61C_APPLIER_PURE_TESTS', true);             // load the pure functions; skip the CLI dispatch
require_once $root . '/apply_phase6_1c_migration.php';

$failures = 0;
$checks   = 0;

function check(string $name, bool $cond): void {
    global $failures, $checks;
    $checks++;
    if ($cond) { echo "  ok   $name\n"; }
    else       { echo "  FAIL $name\n"; $failures++; }
}

/* ── column fixtures: exactly what mp_actual_column() produces from information_schema.COLUMNS ────────── */

$colExact = [
    'data_type'   => 'tinyint',
    'column_type' => 'tinyint(1)',   // MySQL 8 retains the (1) display width ONLY for tinyint(1) (boolean)
    'nullable'    => false,
    'default'     => '0',
];

check('expected column pins tinyint(1) NOT NULL DEFAULT 0',
    mp_expected_column() === ['data_type' => 'tinyint', 'column_type' => 'tinyint(1)', 'nullable' => false, 'default' => '0']);
check('the exact live column yields no mismatches',
    mp_compare_column(mp_expected_column(), $colExact) === []);
check('an absent column is reported absent',
    mp_compare_column(mp_expected_column(), null) === ['column isolated absent']);
check('a wrong type (plain tinyint without the boolean width) is caught',
    mp_compare_column(mp_expected_column(), ['column_type' => 'tinyint', 'nullable' => false, 'default' => '0'])
    === ['column isolated type mismatch']);
check('a wrong type (int) is caught',
    mp_compare_column(mp_expected_column(), ['column_type' => 'int', 'nullable' => false, 'default' => '0'])
    === ['column isolated type mismatch']);
check('a nullable column is caught',
    mp_compare_column(mp_expected_column(), ['column_type' => 'tinyint(1)', 'nullable' => true, 'default' => '0'])
    === ['column isolated nullability mismatch']);
check('a missing default is caught',
    mp_compare_column(mp_expected_column(), ['column_type' => 'tinyint(1)', 'nullable' => false, 'default' => ''])
    === ['column isolated default mismatch']);
check('column type comparison is case-insensitive (information_schema normalization is lowercased but strict)',
    mp_compare_column(mp_expected_column(), ['column_type' => 'TINYINT(1)', 'nullable' => false, 'default' => '0']) === []);

/* ── seed-row fixtures: exactly what mp_actual_seed_rows() produces from tool_actions ─────────────────── */

$seedExact = [
    'host_isolate' => [
        'job_type' => 'host_isolate', 'payload_tmpl' => '',
        'tier' => 'destructive', 'max_blast_radius' => 1, 'requires_approval' => 1,
    ],
    'host_isolate_lift' => [
        'job_type' => 'host_isolate_lift', 'payload_tmpl' => '',
        'tier' => 'destructive', 'max_blast_radius' => 1, 'requires_approval' => 1,
    ],
];

[$m0, $p0] = mp_compare_seed_rows(mp_expected_seed_rows(), $seedExact);
check('both exact seed rows yield no mismatches and count 2', $m0 === [] && $p0 === 2);

$seedMissingLift = $seedExact; unset($seedMissingLift['host_isolate_lift']);
[$m1, $p1] = mp_compare_seed_rows(mp_expected_seed_rows(), $seedMissingLift);
check('a missing lift row is reported and counts 1', $m1 === ['seed row host_isolate_lift absent'] && $p1 === 1);

$seedWrongTier = $seedExact; $seedWrongTier['host_isolate']['tier'] = 'normal';
[$m2, $p2] = mp_compare_seed_rows(mp_expected_seed_rows(), $seedWrongTier);
check('a non-destructive tier is caught and the row does not count',
    $m2 === ['seed row host_isolate field tier mismatch'] && $p2 === 1);

$seedNoApproval = $seedExact; $seedNoApproval['host_isolate']['requires_approval'] = 0;
[$m3, $p3] = mp_compare_seed_rows(mp_expected_seed_rows(), $seedNoApproval);
check('dropping the approval requirement is caught',
    $m3 === ['seed row host_isolate field requires_approval mismatch'] && $p3 === 1);

$seedTemplate = $seedExact; $seedTemplate['host_isolate']['payload_tmpl'] = 'netsh advfirewall ...';
[$m4, $p4] = mp_compare_seed_rows(mp_expected_seed_rows(), $seedTemplate);
check('a non-empty payload template is caught (dedicated job types carry no shell template)',
    $m4 === ['seed row host_isolate field payload_tmpl mismatch'] && $p4 === 1);

// is_enabled is deliberately NOT a compared field: a founder's later enable/disable toggle must never read
// as drift. The compared field set carries no is_enabled key at all.
check('the pinned seed fields exclude is_enabled (founder toggle is never drift)',
    !array_key_exists('is_enabled', mp_expected_seed_rows()['host_isolate'])
    && !array_key_exists('is_enabled', mp_expected_seed_rows()['host_isolate_lift']));

/* ── job_type ENUM fixtures: the widen the live database needs for the dedicated job types ────────────── */

check('the expected job_type ENUM admits the live four kinds plus both isolation job types',
    mp_expected_job_type_enum() === "enum('powershell','cmd','restart','message','host_isolate','host_isolate_lift')");
check('the exact widened ENUM yields no mismatches',
    mp_compare_job_type_enum(mp_expected_job_type_enum(), "enum('powershell','cmd','restart','message','host_isolate','host_isolate_lift')") === []);
check('the narrow live ENUM (the revision-1 failure cause) is caught',
    mp_compare_job_type_enum(mp_expected_job_type_enum(), "enum('powershell','cmd','restart','message')")
    === ['tool_actions.job_type enum mismatch']);
check('an absent job_type column is reported absent',
    mp_compare_job_type_enum(mp_expected_job_type_enum(), null) === ['tool_actions.job_type column absent']);
check('ENUM comparison is case-insensitive (information_schema normalization is lowercased)',
    mp_compare_job_type_enum(mp_expected_job_type_enum(), "ENUM('powershell','cmd','restart','message','host_isolate','host_isolate_lift')") === []);

/* ── executable-section split (the applied statements come from the pinned artifact only) ─────────────── */

$exec = mp_exec_section("header comment\nSET NAMES utf8mb4;\nALTER TABLE x;\n");
check('the executable section starts at the marker', str_starts_with($exec, 'SET NAMES utf8mb4;'));
check('a missing marker yields an empty executable section', mp_exec_section("ALTER TABLE x;\n") === '');
$stmts = mp_split_statements("SET NAMES utf8mb4;\nSET time_zone = '+00:00';\n\nALTER TABLE agents\n  ADD COLUMN isolated TINYINT(1) NOT NULL DEFAULT 0;\n");
check('the executable section splits into per-statement units', count($stmts) === 3);

echo $failures === 0 ? "ISOLATION MIGRATION FIXTURE TESTS: PASS ($checks checks)\n"
                     : "ISOLATION MIGRATION FIXTURE TESTS: FAIL ($failures of $checks)\n";
exit($failures === 0 ? 0 : 1);
