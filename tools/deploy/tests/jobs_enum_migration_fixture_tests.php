<?php
/**
 * Milepost deploy — Phase 6.1c jobs.job_type ENUM fixture tests against information_schema-shaped data.
 *
 * WHY THIS FILE EXISTS. The migration scenario runner stubs introspect/apply with canned `"schema_ok":true`
 * JSON, so mp_compare_job_type_enum() would otherwise never be exercised against the shape a real MySQL
 * introspection produces. That exact class of gap once let a wrong expectation ship (4A.4 run 29515119556)
 * — and an UNWIDENED dispatch ENUM is exactly what drill 2 hit in production (SQLSTATE 1265 at job mint).
 * These tests drive the REAL pure functions with fixtures shaped exactly like mp_actual_job_type_enum()
 * normalizes information_schema — a canned truth value can never satisfy them.
 *
 * Pure + hermetic: no database, no network, no filesystem writes. Exit 0 = pass.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
define('MP_JE_APPLIER_PURE_TESTS', true);                 // load the pure functions; skip the CLI dispatch
require_once $root . '/apply_phase6_1c_jobs_enum_migration.php';

$failures = 0;
$checks   = 0;

function check(string $name, bool $cond): void {
    global $failures, $checks;
    $checks++;
    if ($cond) { echo "  ok   $name\n"; }
    else       { echo "  FAIL $name\n"; $failures++; }
}

/* ── enum fixtures: exactly what mp_actual_job_type_enum() produces from information_schema.COLUMNS ────── */

$expected = mp_expected_job_type_enum();

// The live PRE-migration production ENUM (evidenced via SHOW COLUMNS on 2026-08-01): the fourteen
// pre-existing job kinds, no isolation types.
$preLive = "enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy')";

check('the expected ENUM admits the fourteen pre-existing kinds plus both isolation types',
    substr_count($expected, "','") === 15
    && str_contains($expected, "'host_isolate'") && str_contains($expected, "'host_isolate_lift'"));
check('the expected ENUM keeps the pre-existing kinds first, in order, isolation types appended',
    str_ends_with($expected, "'lan_deploy','host_isolate','host_isolate_lift')"));
check('the exact post-migration live ENUM yields no mismatches',
    mp_compare_job_type_enum($expected, $expected) === []);
check('the live PRE-migration ENUM (drill-2 state) is caught',
    mp_compare_job_type_enum($expected, $preLive) === ['jobs.job_type enum mismatch']);
check('an absent column is reported absent',
    mp_compare_job_type_enum($expected, null) === ['jobs.job_type column absent']);
check('a non-enum column type is caught',
    mp_compare_job_type_enum($expected, 'varchar(32)') === ['jobs.job_type enum mismatch']);
check('an ENUM missing only host_isolate_lift is caught',
    mp_compare_job_type_enum($expected, $preLive === '' ? '' : substr($preLive, 0, -1) . ",'host_isolate')")
    === ['jobs.job_type enum mismatch']);
check('comparison is case-insensitive (information_schema normalization is lowercased but strict)',
    mp_compare_job_type_enum($expected, strtoupper($expected)) === []);

/* ── executable-section fixtures: the pin mechanism the apply path re-verifies ─────────────────────────── */

$fakeMigration = "-- comment header\n\nSET NAMES utf8mb4;\nSET time_zone = '+00:00';\n\nALTER TABLE jobs\n  MODIFY COLUMN job_type $expected NOT NULL DEFAULT 'powershell';\n";
$exec = mp_exec_section($fakeMigration);

check('the executable section starts at the marker',
    str_starts_with($exec, 'SET NAMES utf8mb4;'));
check('the executable section carries the ALTER through EOF',
    str_contains($exec, 'ALTER TABLE jobs') && str_ends_with(rtrim($exec), "'powershell';"));
check('CRLF input normalizes before hashing (Windows checkout can never drift the pin)',
    mp_exec_section_sha(str_replace("\n", "\r\n", $fakeMigration)) === mp_exec_section_sha($fakeMigration));
check('a tampered executable section hashes differently',
    mp_exec_section_sha($fakeMigration . "\nDROP TABLE jobs;\n") !== mp_exec_section_sha($fakeMigration));
check('a file without the marker yields an empty section (fails closed at the pin compare)',
    mp_exec_section("-- no marker\nALTER TABLE jobs;\n") === '');
check('statement splitting yields exactly the pinned statements',
    count(mp_split_statements($exec)) === 3);

echo ($failures === 0 ? "JOBS ENUM MIGRATION FIXTURE TESTS: PASS" : "JOBS ENUM MIGRATION FIXTURE TESTS: FAIL ($failures/$checks)"), "\n";
exit($failures === 0 ? 0 : 1);
