<?php
/**
 * DB-free checksum, payload, schema-shape and post-state contract tests for the Bitdefender
 * Phase 2D migration.
 *
 * Every negative case below is a mutation that a careless edit could plausibly introduce. The
 * ENUM cases matter most: this is the first protected migration in the repository that touches a
 * live production table, and an ENUM's ordinal positions are what existing rows reference.
 */
declare(strict_types=1);

require_once __DIR__ . '/../bitdefender_deployments_migration_contract.php';

$passes = 0;
$failures = 0;
function bdd_verify_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$root = dirname(__DIR__, 3);
$path = $root . '/' . MP_BDD_MIGRATION_REPO_PATH;
$raw = (string)file_get_contents($path);
// The repository pins this file to LF via .gitattributes; a Windows checkout expands it, so the
// byte-exact assertions run against the normalized form the Linux receiver actually sees.
$sql = str_replace(["\r\n", "\r"], "\n", $raw);

bdd_verify_check(
    strlen($sql) === MP_BDD_MIGRATION_SIZE_BYTES
    && hash_equals(MP_BDD_MIGRATION_FULL_SHA256, hash('sha256', $sql))
    && hash_equals(MP_BDD_MIGRATION_EXEC_SHA256, hash('sha256', bdd_exec_section($sql)))
    && bdd_payload_errors($sql, true) === [],
    'migration size, full hash, executable hash, and statement shape are pinned'
);

$statements = bdd_split_statements(bdd_exec_section($sql));
bdd_verify_check(count($statements) === 5 && bdd_payload_shape_ok($statements),
    'payload contains two session pins, two ordered CREATE statements, and one ENUM widen');

/* ── the ENUM widen is the dangerous statement; prove every way it can go wrong is caught ──── */

bdd_verify_check(
    bdd_payload_errors(str_replace("'host_isolate_lift','bitdefender_install'", "'bitdefender_install','host_isolate_lift'", $sql), true) !== [],
    'REORDERING existing ENUM values is refused — ordinals are what stored job rows reference'
);
bdd_verify_check(
    bdd_payload_errors(str_replace(",'wol_send'", '', $sql), true) !== [],
    'DROPPING an existing ENUM value is refused'
);
bdd_verify_check(
    bdd_payload_errors(str_replace("'bitdefender_install')", "'bitdefender_install','bitdefender_uninstall')", $sql), true) !== [],
    'smuggling a SECOND new job type into the widen is refused'
);
bdd_verify_check(
    bdd_payload_errors(str_replace("NOT NULL DEFAULT 'powershell'", "NOT NULL DEFAULT 'bitdefender_install'", $sql), true) !== [],
    'changing the column DEFAULT is refused — it would alter what an unspecified job means'
);
bdd_verify_check(
    bdd_payload_errors(str_replace('ALTER TABLE jobs', 'ALTER TABLE agents', $sql), true) !== [],
    'pointing the ALTER at a different table is refused'
);

/* ── nothing may move data or install autonomy ─────────────────────────────────────────────── */

foreach ([
    'data mutation' => "\nUPDATE jobs SET status='queued';\n",
    'seed row' => "\nINSERT INTO bitdefender_deployments (tenant_id) VALUES (1);\n",
    'destructive drop' => "\nDROP TABLE bitdefender_deployment_events;\n",
    'trigger' => "\nCREATE TRIGGER bd_after AFTER INSERT ON bitdefender_deployments FOR EACH ROW SET @x=1;\n",
    'grant' => "\nGRANT ALL ON bitdefender_deployments TO 'someone'@'%';\n",
] as $label => $appended) {
    bdd_verify_check(bdd_payload_errors($sql . $appended, true) !== [], "appended $label is refused");
}

/* ── the containment column and the tenancy keys are exact ─────────────────────────────────── */

bdd_verify_check(
    bdd_expected_deployment_columns()['active_agent_id'] === bdd_column('int unsigned', true, null, 'stored generated'),
    'the generated containment column is pinned as STORED and nullable'
);
bdd_verify_check(
    bdd_expected_deployment_indexes()['uq_bitdefender_deploy_active_agent'] === bdd_index(['tenant_id', 'active_agent_id'], true),
    'the unique key that prevents two overlapping deployments is pinned'
);
bdd_verify_check(
    bdd_expected_deployment_indexes()['uq_bitdefender_deploy_idempotency'] === bdd_index(['tenant_id', 'idempotency_key'], true),
    'the idempotency key is unique PER TENANT, never globally'
);
bdd_verify_check(
    bdd_expected_deployment_columns()['ticket_hash'] === bdd_column('char(64)', false, null, '', 'utf8mb4_0900_ai_ci'),
    'the one-shot ticket is stored only as a 64-character hash'
);

/* ── no column anywhere may hold an installation link ──────────────────────────────────────── */

$allColumns = array_merge(
    array_keys(bdd_expected_deployment_columns()),
    array_keys(bdd_expected_event_columns())
);
$linkShaped = array_filter($allColumns, static function (string $name): bool {
    foreach (['link_url', 'install_url', 'installer_url', 'installation_link', 'download_url', 'setupdownloader'] as $needle) {
        if (str_contains($name, $needle)) return true;
    }
    return false;
});
bdd_verify_check($linkShaped === [], 'no column in either table is shaped to hold an installation link');
bdd_verify_check(!str_contains(strtolower($sql), 'installation_link') && !str_contains(strtolower($sql), 'setupdownloader'),
    'the migration text itself never names an installation link');

/* ── every foreign key and its deliberate ON DELETE rule ───────────────────────────────────── */

bdd_verify_check(array_keys(bdd_expected_deployment_foreign_keys('synthetic')) === [
    'fk_bitdefender_deployments_agent_id',
    'fk_bitdefender_deployments_job_id',
    'fk_bitdefender_deployments_requested_by',
    'fk_bitdefender_deployments_tenant_id',
], 'the deployment ledger pins all four foreign keys');
bdd_verify_check(
    bdd_expected_deployment_foreign_keys('s')['fk_bitdefender_deployments_tenant_id']['delete_rule'] === 'RESTRICT'
    && bdd_expected_deployment_foreign_keys('s')['fk_bitdefender_deployments_agent_id']['delete_rule'] === 'RESTRICT',
    'deleting a tenant or an agent is RESTRICTED while a deployment references it'
);
bdd_verify_check(
    bdd_expected_deployment_foreign_keys('s')['fk_bitdefender_deployments_job_id']['delete_rule'] === 'SET NULL',
    'a pruned job leaves the deployment history intact rather than deleting it'
);
bdd_verify_check(
    bdd_expected_event_foreign_keys('s')['fk_bitdefender_deployment_events_deployment_id']['delete_rule'] === 'CASCADE',
    'transition history follows its deployment'
);

/* ── the expected post-apply ENUM is the exact widened definition ──────────────────────────── */

bdd_verify_check(
    substr_count(MP_BDD_EXPECTED_JOB_TYPE, "','") === 16
    && str_contains(MP_BDD_EXPECTED_JOB_TYPE, "enum('powershell',")
    && str_ends_with(MP_BDD_EXPECTED_JOB_TYPE, "'bitdefender_install')"),
    'the expected post-state ENUM holds exactly seventeen values, appended not inserted'
);
bdd_verify_check(
    str_contains(bdd_normalize_sql($sql), MP_BDD_EXPECTED_JOB_TYPE),
    'the migration text and the expected post-state ENUM are the same string'
);

/* ── the operator confirmations are distinct and specific ──────────────────────────────────── */

bdd_verify_check(
    MP_BDD_APPLY_CONFIRMATION !== MP_BDD_TOOL_SYNC_CONFIRMATION_PREFIX
    && str_contains(MP_BDD_APPLY_CONFIRMATION, 'BITDEFENDER DEPLOYMENTS')
    && str_ends_with(MP_BDD_TOOL_SYNC_CONFIRMATION_PREFIX, 'FOR '),
    'the apply and tool-sync confirmations are distinct and name this migration'
);

echo "\n" . ($failures === 0 ? 'BITDEFENDER DEPLOYMENTS VERIFIER PASSED' : 'BITDEFENDER DEPLOYMENTS VERIFIER FAILED')
    . " ($passes passed, $failures failed)\n";
exit($failures === 0 ? 0 : 1);
