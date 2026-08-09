<?php
/**
 * Milepost deploy — Phase 7 T-2 fixture tests: the REAL pure functions, driven against the REAL
 * committed migration file plus information_schema-shaped fixtures.
 *
 * WHY THIS FILE EXISTS. The migration scenario runner stubs introspect/apply with canned
 * `"schema_ok":true` JSON, so the T-2 applier's decision logic — the comment-aware statement
 * splitter, the ALTER-clause classifier, the run/skip/mixed decision, and the audit_log
 * resume-vs-drift distinction — would otherwise never be exercised against anything real. That exact
 * gap once let a wrong expectation ship (4A.4 run 29515119556). These tests are the strongest claim
 * this mechanism can make without a database: the splitter and classifier are proven against the
 * exact bytes the pinned artifact will hand them in production.
 *
 * Pure + hermetic: no database, no network, no filesystem writes. Exit 0 = pass.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
define('MP_P7T2_APPLIER_PURE_TESTS', true);             // load the pure functions; skip the CLI dispatch
require_once $root . '/apply_phase7_t2_tenancy_migration.php';

$failures = 0;
$checks   = 0;

function check(string $name, bool $cond): void {
    global $failures, $checks;
    $checks++;
    if ($cond) { echo "  ok   $name\n"; }
    else       { echo "  FAIL $name\n"; $failures++; }
}

/* ── 0. The compiled-in pins are coherent with the catalog and with themselves. ───────────────────── */

check('the applier id is the catalog id', MP_MIG_ID === 'phase7_t2_tenancy');
check('the anchor table is tenants', MP_MIG_TABLE === 'tenants');
check('the pins are real 64-hex digests, not placeholders', mp_pins_ready());

$ruleKeys = array_keys(mp_expected_tenant_columns()); sort($ruleKeys);
$pinned   = MP_MIG_SCOPED_TABLES; sort($pinned);
check('MP_MIG_SCOPED_TABLES and mp_expected_tenant_columns() agree exactly', $ruleKeys === $pinned);
check('the scope is sixteen tables', count($ruleKeys) === 16);

/* ── 1. The REAL migration file: splitter + classifier against the exact pinned bytes. ────────────── */

$migPath = dirname($root, 2) . '/portal/db/migrations/2026-08-10_phase7_t2_tenancy.sql';
$sql = file_get_contents($migPath);
check('the committed migration file is readable', $sql !== false);
$sql = str_replace(["\r\n", "\r"], "\n", (string)$sql);

check('the executable-section digest of the committed file matches the compiled-in pin',
    mp_exec_section_sha($sql) === MP_MIG_EXEC_SHA256);

$statements = mp_split_statements(mp_exec_section($sql));
check('the splitter finds a plausible statement count (50-60)', count($statements) >= 50 && count($statements) <= 60);

$kinds = ['session' => 0, 'create_table' => 0, 'insert' => 0, 'alter' => 0, 'empty' => 0];
$unclassified = 0;
$unknownOps = 0;
$altersByTable = [];
foreach ($statements as $stmt) {
    $info = mp_statement_ops($stmt);
    if (!array_key_exists($info['kind'], $kinds)) { $unclassified++; continue; }
    $kinds[$info['kind']]++;
    if ($info['kind'] === 'alter') {
        $altersByTable[$info['table']] = true;
        foreach ($info['ops'] as $op) { if ($op['kind'] === 'unknown') $unknownOps++; }
    }
}
check('every statement in the pinned artifact classifies (none "other"/unrecognised)', $unclassified === 0);
check('every ALTER clause in the pinned artifact classifies (no unknown ops)', $unknownOps === 0);
check('exactly one CREATE TABLE (tenants) and one INSERT (the house tenant)',
    $kinds['create_table'] === 1 && $kinds['insert'] === 1);
check('the two SET statements classify as session', $kinds['session'] === 2);
$alterTables = array_keys($altersByTable); sort($alterTables);
check('the ALTERs cover exactly the sixteen scoped tables', $alterTables === $ruleKeys);

// The house rule requires block comments; the splitter must not cut through one. The header of the
// real file contains prose semicolons, so surviving the real file IS the test — but pin the property
// with a minimal fixture too, so a regression names itself instead of failing as a count drift.
$tricky = "SET NAMES utf8mb4;\n/* prose with a semicolon at line end;\n   and another; */\nALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;\n/* trailing comment after the last statement */\n";
$trickySplit = mp_split_statements($tricky);
$trickyKinds = array_map(static fn($s) => mp_statement_ops($s)['kind'], $trickySplit);
check('a prose semicolon inside a block comment does not cut a statement',
    in_array('alter', $trickyKinds, true)
    && count(array_filter($trickyKinds, static fn($k) => $k === 'alter')) === 1);
check('a trailing comment-only chunk classifies as empty (skipped, never handed to the driver)',
    end($trickyKinds) === 'empty' && mp_statement_status(['kind' => 'empty', 'table' => null, 'ops' => []], []) === 'skip');

/* ── 2. The skip/run/mixed decision, against information_schema-shaped fixtures. ──────────────────── */

$freshBundle = [
    'tables' => array_fill_keys($ruleKeys, true),           // base schema present, no tenants table
    'columns' => [], 'indexes' => [], 'fks_all' => [], 'fks_tenant' => [],
    'seed_row_present' => false, 'unresolved' => [],
];

$usersAlter = 'ALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id';
$usersInfo = mp_statement_ops($usersAlter);
check('a fresh database runs the users ADD COLUMN', mp_statement_status($usersInfo, $freshBundle) === 'run');

$appliedBundle = $freshBundle;
$appliedBundle['columns']['users']['tenant_id'] = [
    'data_type' => 'int', 'column_type' => 'int unsigned', 'nullable' => false, 'default' => '1', 'extra' => '',
];
check('an already-exact users column skips its ADD COLUMN', mp_statement_status($usersInfo, $appliedBundle) === 'skip');

$driftBundle = $freshBundle;
$driftBundle['columns']['users']['tenant_id'] = [
    'data_type' => 'int', 'column_type' => 'int unsigned', 'nullable' => true, 'default' => null, 'extra' => '',
];
check('a users column in a NON-pinned shape does not count as satisfied (drift is refused upstream)',
    mp_statement_status($usersInfo, $driftBundle) === 'run');

// Multi-clause agents ALTER: all five clauses additive, judged all-or-none; a partial set is 'mixed'.
$agentsAlter = 'ALTER TABLE agents ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id, '
    . 'ADD COLUMN origin_tenant_id INT UNSIGNED NULL AFTER tenant_id, '
    . 'ADD COLUMN origin_client_id INT UNSIGNED NULL AFTER origin_tenant_id, '
    . "ADD COLUMN origin_client_name VARCHAR(128) NOT NULL DEFAULT '' AFTER origin_client_id, "
    . 'ADD COLUMN reclaimed_at DATETIME NULL AFTER origin_client_name';
$agentsInfo = mp_statement_ops($agentsAlter);
check('the agents ALTER decomposes into five add_column ops',
    count($agentsInfo['ops']) === 5
    && count(array_filter($agentsInfo['ops'], static fn($o) => $o['kind'] === 'add_column')) === 5);

$mixedBundle = $freshBundle;
$mixedBundle['columns']['agents']['tenant_id'] = [
    'data_type' => 'int', 'column_type' => 'int unsigned', 'nullable' => false, 'default' => '1', 'extra' => '',
];
check('a partially-landed multi-clause ALTER is MIXED — refused for review, never guessed at',
    mp_statement_status($agentsInfo, $mixedBundle) === 'mixed');

// Drop-only ALTER: absence is not evidence, so it runs fresh and skips only once the index is gone.
$dropInfo = mp_statement_ops('ALTER TABLE users DROP INDEX uq_users_username');
$withOld = $freshBundle;
$withOld['indexes']['users']['uq_users_username'] = ['unique' => true, 'columns' => ['username']];
check('a drop-only ALTER runs while the old index exists', mp_statement_status($dropInfo, $withOld) === 'run');
check('a drop-only ALTER skips once the index is gone', mp_statement_status($dropInfo, $freshBundle) === 'skip');

// The FK statement.
$fkInfo = mp_statement_ops('ALTER TABLE users ADD CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT');
check('an ADD CONSTRAINT … FOREIGN KEY classifies as add_fk, not as a column named "constraint"',
    $fkInfo['ops'][0]['kind'] === 'add_fk' && $fkInfo['ops'][0]['name'] === 'fk_users_tenant');
$withFk = $freshBundle;
$withFk['fks_all']['users']['fk_users_tenant'] = true;
check('an already-present FK skips its statement', mp_statement_status($fkInfo, $withFk) === 'skip');

// CREATE / INSERT idempotence.
$createInfo = mp_statement_ops('CREATE TABLE IF NOT EXISTS tenants (id INT)');
$withTenants = $freshBundle; $withTenants['tables']['tenants'] = true;
check('CREATE TABLE skips once tenants exists', mp_statement_status($createInfo, $withTenants) === 'skip');
$insertInfo = mp_statement_ops("INSERT IGNORE INTO tenants (id, slug, name, status) VALUES (1, '8west', '8 West IT', 'active')");
$withSeed = $withTenants; $withSeed['seed_row_present'] = true;
check('the house-tenant INSERT skips once row 1 exists', mp_statement_status($insertInfo, $withSeed) === 'skip');

/* ── 3. audit_log: the two-statement backfill, resume vs drift. ───────────────────────────────────── */

$auditAdd    = mp_statement_ops('ALTER TABLE audit_log ADD COLUMN tenant_id INT UNSIGNED NULL DEFAULT 1 AFTER id');
$auditModify = mp_statement_ops('ALTER TABLE audit_log MODIFY COLUMN tenant_id INT UNSIGNED NULL DEFAULT NULL');

$intermediate = ['data_type' => 'int', 'column_type' => 'int unsigned', 'nullable' => true, 'default' => '1', 'extra' => ''];
$final        = ['data_type' => 'int', 'column_type' => 'int unsigned', 'nullable' => true, 'default' => null, 'extra' => ''];

check('the half-applied audit shape IS the recognised intermediate', mp_is_audit_intermediate($intermediate));
check('the final audit shape is NOT the intermediate', !mp_is_audit_intermediate($final));
check('a NOT NULL audit column is NOT the intermediate (that is drift)',
    !mp_is_audit_intermediate(['data_type' => 'int', 'column_type' => 'int unsigned', 'nullable' => false, 'default' => '1', 'extra' => '']));

$resumeBundle = $freshBundle;
$resumeBundle['columns']['audit_log']['tenant_id'] = $intermediate;
check('on resume, the audit ADD COLUMN is skipped (the intermediate shape proves it ran)',
    mp_statement_status($auditAdd, $resumeBundle) === 'skip');
check('the audit MODIFY always runs (idempotent; it is what finishes the half-applied state)',
    mp_statement_status($auditModify, $resumeBundle) === 'run');

/* ── 4. Column/index comparison semantics the acceptance snapshot rides on. ───────────────────────── */

check('integer display widths are normalised away (an old dump\'s int(10) unsigned still matches)',
    mp_compare_column_shape('x', ['column_type' => 'int unsigned'], ['column_type' => 'int(10) unsigned', 'nullable' => false, 'default' => '1']) === []);
check('a default of empty-string is distinct from NULL',
    mp_compare_column_shape('x', ['default' => ''], ['nullable' => false, 'default' => null]) !== []);
check('an absent index fails a present=true spec',
    mp_compare_index(['table' => 't', 'index' => 'i', 'present' => true, 'unique' => true, 'columns' => ['a']], null) !== []);
check('a surviving index fails a present=false spec',
    mp_compare_index(['table' => 't', 'index' => 'i', 'present' => false], ['unique' => true, 'columns' => ['a']]) !== []);
check('column order matters in a composite unique',
    mp_compare_index(['table' => 't', 'index' => 'i', 'present' => true, 'unique' => true, 'columns' => ['tenant_id', 'name']],
        ['unique' => true, 'columns' => ['name', 'tenant_id']]) !== []);

/* ── 5. The rules encode the three rulings, not one setting. ──────────────────────────────────────── */

$rules = mp_expected_tenant_columns();
check('users is NOT NULL DEFAULT 1 (the statement that could take the UI down, pinned safe)',
    $rules['users']['nullable'] === false && $rules['users']['default'] === '1');
check('scripts is nullable with DEFAULT 1 and backfilled (fail-closed into one tenant)',
    $rules['scripts']['nullable'] === true && $rules['scripts']['default'] === '1' && $rules['scripts']['backfill'] === true);
check('tool_actions is nullable DEFAULT NULL (product-wide catalogue, R4)',
    $rules['tool_actions']['nullable'] === true && $rules['tool_actions']['default'] === null);
check('audit_log is nullable DEFAULT NULL and carries NO foreign key (R6)',
    $rules['audit_log']['nullable'] === true && $rules['audit_log']['default'] === null && $rules['audit_log']['fk'] === false);
check('svc_outbox DOES carry the tenants FK (its no-FK rule is about alerts, preserved intact)',
    $rules['svc_outbox']['fk'] === true);
$fkCount = count(array_filter($rules, static fn($r) => $r['fk']));
check('exactly fifteen of sixteen tables carry the FK', $fkCount === 15);

echo "\n";
if ($failures === 0) { echo "ALL $checks CHECKS PASSED\n"; exit(0); }
echo "$failures of $checks CHECKS FAILED\n";
exit(1);
