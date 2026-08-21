<?php
/** MySQL 8 proof for the additive Self-Healing v2 policy/outcome schema. Synthetic throwaway DB only. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('MP_SHV2_VERIFIER_LIBRARY_ONLY', true);
require_once __DIR__ . '/self_healing_v2_verifier_test.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');

if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "Self-Healing v2 migration DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_self_healing_v2';
if (preg_match('/^[a-zA-Z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n");
    exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passCount = 0;
$failCount = 0;

function shv2_db_test(string $name, bool $ok): void
{
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "ok $name\n"; }
    else { $failCount++; echo "FAIL $name\n"; }
}

function shv2_db_throws(callable $fn): bool
{
    try { $fn(); }
    catch (Throwable $e) { return true; }
    return false;
}

try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $admin = new PDO($serverDsn, $user, $password, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");

    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

    // Minimal production-shaped parents. The outcome and policy tables deliberately inherit tenancy through
    // these existing rows rather than carrying a second tenant_id that could disagree.
    $pdo->exec('CREATE TABLE automations (
        id INT UNSIGNED NOT NULL,
        tenant_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id),
        KEY idx_fixture_automations_tenant (tenant_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    // First prove an incompatible second parent is rejected before either auto-committing CREATE. This is
    // deliberately checked with the first parent already compatible: otherwise a weak preflight could create
    // the policies table successfully and then fail on the outcomes FK.
    $pdo->exec('CREATE TABLE automation_runs (
        id BIGINT UNSIGNED NOT NULL,
        automation_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id),
        KEY idx_fixture_runs_automation (automation_id),
        CONSTRAINT fk_fixture_runs_automation FOREIGN KEY (automation_id)
          REFERENCES automations(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');

    $migrationPath = shv2_repo_root() . '/' . MP_SHV2_MIGRATION_REPO_PATH;
    $sql = file_get_contents($migrationPath);
    if (!is_string($sql)) throw new RuntimeException('migration file is unavailable');
    $payloadErrors = shv2_payload_errors($sql);
    if ($payloadErrors !== []) throw new RuntimeException('migration payload mismatch: ' . implode('; ', $payloadErrors));
    $statements = shv2_split_statements(shv2_exec_section($sql));

    $badParents = shv2_prerequisite_mismatches($pdo, $schema);
    shv2_db_test('incompatible automation_runs id is detected before the first CREATE',
        $badParents !== []
        && shv2_db_throws(static fn() => shv2_apply_statements($pdo, $schema, $statements))
        && shv2_db_signature($pdo, $schema) === []);

    $pdo->exec('DROP TABLE automation_runs');
    $pdo->exec('CREATE TABLE automation_runs (
        id INT UNSIGNED NOT NULL,
        automation_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id),
        KEY idx_fixture_runs_automation (automation_id),
        CONSTRAINT fk_fixture_runs_automation FOREIGN KEY (automation_id)
          REFERENCES automations(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    shv2_db_test('both parent prerequisites are FK-compatible before migration',
        shv2_prerequisite_mismatches($pdo, $schema) === []);

    $before = shv2_migration_snapshot($pdo, $schema);
    shv2_db_test('both additive tables are absent before the migration',
        $before['table_exists'] === false && $before['schema_ok'] === false
        && $before['partial_create_ok'] === false && $before['drift'] === false);

    // A second-table-only crash shape is never a valid prefix, even though the table itself is exact/empty.
    $pdo->exec($statements[3]);
    $wrongOrder = shv2_migration_snapshot($pdo, $schema);
    shv2_db_test('real outcomes-only wrong-order state is drift and is refused',
        $wrongOrder['table_exists'] === true && $wrongOrder['partial_create_ok'] === false
        && $wrongOrder['drift'] === true
        && shv2_db_throws(static fn() => shv2_apply_statements($pdo, $schema, $statements)));
    $pdo->exec('DROP TABLE automation_run_outcomes');

    // MySQL DDL auto-commits. Only an exact empty first-table prefix may resume the second CREATE.
    $pdo->exec($statements[0]);
    $pdo->exec($statements[1]);
    $pdo->exec($statements[2]);
    $prefix = shv2_migration_snapshot($pdo, $schema);
    shv2_db_test('real exact empty policies-only prefix is resumable',
        $prefix['table_exists'] === true && $prefix['schema_ok'] === false
        && $prefix['partial_create_ok'] === true && $prefix['drift'] === false);

    $pdo->exec('INSERT INTO automations (id,tenant_id) VALUES (900,1)');
    $pdo->exec("INSERT INTO automation_v2_policies
      (automation_id,match_rule_key,match_metric_key,match_instance)
      VALUES (900,'disk_pct:C:','disk_pct','C:')");
    $nonemptyPrefix = shv2_migration_snapshot($pdo, $schema);
    shv2_db_test('real nonempty prefix is drift and apply refuses it',
        $nonemptyPrefix['row_count'] === 1 && $nonemptyPrefix['partial_create_ok'] === false
        && $nonemptyPrefix['drift'] === true
        && shv2_db_throws(static fn() => shv2_apply_statements($pdo, $schema, $statements)));
    $pdo->exec('DELETE FROM automation_v2_policies WHERE automation_id=900');
    $pdo->exec('DELETE FROM automations WHERE id=900');

    $resume = shv2_apply_statements($pdo, $schema, $statements);
    shv2_db_test('apply resumes the sole exact empty prefix and verifies the final schema',
        $resume['pre']['partial_create_ok'] === true && $resume['post']['schema_ok'] === true
        && $resume['post']['row_count'] === 0);

    $exact = shv2_db_signature($pdo, $schema);
    $exactMismatches = shv2_signature_mismatches($exact);
    shv2_db_test('real MySQL metadata matches the exact two-table signature', $exactMismatches === []);
    if ($exactMismatches !== []) echo '  ' . implode("\n  ", $exactMismatches) . "\n";
    shv2_db_test('migration leaves both tables empty',
        (int)$pdo->query('SELECT COUNT(*) FROM automation_v2_policies')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_run_outcomes')->fetchColumn() === 0);
    $emptyRetry = shv2_apply_statements($pdo, $schema, $statements);
    shv2_db_test('exact empty final state is idempotent for runner-owned receipt-gap recovery',
        $emptyRetry['pre']['schema_ok'] === true && $emptyRetry['pre']['row_count'] === 0
        && $emptyRetry['post']['schema_ok'] === true);

    $other = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $lockHeld = shv2_migration_lock($pdo);
    $lockRefused = $lockHeld && !shv2_migration_lock($other);
    shv2_migration_unlock($pdo);
    shv2_db_test('migration advisory lock refuses a concurrent second connection', $lockRefused);

    $tenantColumns = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS"
        . " WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('automation_v2_policies','automation_run_outcomes')"
        . " AND COLUMN_NAME='tenant_id'");
    $tenantColumns->execute([$schema]);
    shv2_db_test('both new tables remain indirect-tenant by construction', (int)$tenantColumns->fetchColumn() === 0);

    $pdo->exec('INSERT INTO automations (id,tenant_id) VALUES (101,1),(202,2),(303,1)');
    $policy = $pdo->prepare('INSERT INTO automation_v2_policies
      (automation_id,match_rule_key,match_metric_key,match_instance,verification_timeout_min,
       circuit_failure_limit,circuit_window_min,tenant_hourly_cap,eligible_seen_within_min)
      VALUES (?,?,?,?,?,?,?,?,?)');
    $policy->execute([101, 'disk_pct:C:', 'disk_pct', 'C:', 15, 3, 60, 10, 10]);
    $policy->execute([202, 'av_signature_age:Windows Defender', 'av_signature_age', 'Windows Defender', 480, 3, 720, 4, 15]);

    shv2_db_test('policy is one-to-one with its automation', shv2_db_throws(static function () use ($policy): void {
        $policy->execute([101, 'service_state:Spooler', 'service_state', 'Spooler', 5, 3, 60, 10, 10]);
    }));
    shv2_db_test('policy FK refuses a missing automation', shv2_db_throws(static function () use ($policy): void {
        $policy->execute([999, 'service_state:Spooler', 'service_state', 'Spooler', 5, 3, 60, 10, 10]);
    }));
    shv2_db_test('exact trigger CHECK refuses any blank rule, metric, or instance',
        shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_v2_policies SET match_rule_key='' WHERE automation_id=101"))
        && shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_v2_policies SET match_metric_key='' WHERE automation_id=101"))
        && shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_v2_policies SET match_instance='' WHERE automation_id=101")));
    shv2_db_test('policy bounds admit long Defender verification but refuse out-of-range controls',
        (int)$pdo->query('SELECT verification_timeout_min FROM automation_v2_policies WHERE automation_id=202')->fetchColumn() === 480
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_v2_policies SET verification_timeout_min=0 WHERE automation_id=101'))
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_v2_policies SET verification_timeout_min=1441 WHERE automation_id=101'))
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_v2_policies SET circuit_failure_limit=21 WHERE automation_id=101'))
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_v2_policies SET circuit_window_min=1441 WHERE automation_id=101'))
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_v2_policies SET tenant_hourly_cap=0 WHERE automation_id=101'))
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_v2_policies SET eligible_seen_within_min=1441 WHERE automation_id=101')));

    $pdo->exec('INSERT INTO automation_runs (id,automation_id) VALUES
      (1001,101),(1002,101),(1003,101),(1004,101),(2001,202),(2002,202),(3001,303)');
    $outcome = $pdo->prepare('INSERT INTO automation_run_outcomes
      (automation_run_id,approval_fingerprint,trigger_rule_key,trigger_metric_key,trigger_instance,verification_timeout_min)
      VALUES (?,?,?,?,?,?)');
    $outcome->execute([1001, str_repeat('a', 64), 'disk_pct:C:', 'disk_pct', 'C:', 15]);
    $outcome->execute([2001, str_repeat('b', 64), 'av_signature_age:Windows Defender', 'av_signature_age', 'Windows Defender', 480]);

    shv2_db_test('outcome is one-to-one with its automation run', shv2_db_throws(static function () use ($outcome): void {
        $outcome->execute([1001, str_repeat('c', 64), 'disk_pct:C:', 'disk_pct', 'C:', 15]);
    }));
    shv2_db_test('outcome FK refuses a missing automation run', shv2_db_throws(static function () use ($outcome): void {
        $outcome->execute([9999, str_repeat('c', 64), 'disk_pct:C:', 'disk_pct', 'C:', 15]);
    }));
    shv2_db_test('outcome snapshot refuses malformed approval and broad trigger identities',
        shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET approval_fingerprint='ABC' WHERE automation_run_id=1001"))
        && shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET trigger_rule_key='' WHERE automation_run_id=1001"))
        && shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET trigger_metric_key='' WHERE automation_run_id=1001"))
        && shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET trigger_instance='' WHERE automation_run_id=1001"))
        && shv2_db_throws(static fn() => $pdo->exec('UPDATE automation_run_outcomes SET verification_timeout_min=1441 WHERE automation_run_id=1001')));
    shv2_db_test('seven-state lifecycle refuses a terminal label without its evidence shape',
        shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='healed' WHERE automation_run_id=1001")));
    shv2_db_test('bounded reason ENUM and state/reason mapping are enforced',
        shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET reason_code='anything' WHERE automation_run_id=1001"))
        && shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='no_fresh_evidence',reason_code='verification_timeout',job_terminal_at='2030-01-01 00:00:00',verification_due_at='2030-01-01 00:15:00',terminal_at='2030-01-01 00:15:00' WHERE automation_run_id=1001")));

    // One run proves the three nonterminal states in order, including the contract that job_done has no due
    // timestamp. It then becomes a healed terminal row only with fresh evidence after job completion.
    $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='job_done',job_terminal_at='2030-01-01 00:00:00'
      WHERE automation_run_id=1001");
    shv2_db_test('job_done is representable with job terminal time and due still NULL',
        (string)$pdo->query('SELECT outcome_state FROM automation_run_outcomes WHERE automation_run_id=1001')->fetchColumn() === 'job_done'
        && $pdo->query('SELECT verification_due_at FROM automation_run_outcomes WHERE automation_run_id=1001')->fetchColumn() === null);
    $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='verification_pending',verification_due_at='2030-01-01 00:15:00'
      WHERE automation_run_id=1001");
    shv2_db_test('verification_pending requires the terminal job and a future due time',
        (string)$pdo->query('SELECT outcome_state FROM automation_run_outcomes WHERE automation_run_id=1001')->fetchColumn() === 'verification_pending');
    $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='healed',reason_code='alert_resolved',
      evidence_observed_at='2030-01-01 00:04:00',terminal_at='2030-01-01 00:04:00'
      WHERE automation_run_id=1001");
    shv2_db_test('healed requires alert-resolved reason and post-job fresh evidence',
        (string)$pdo->query('SELECT outcome_state FROM automation_run_outcomes WHERE automation_run_id=1001')->fetchColumn() === 'healed');

    $terminalInsert = $pdo->prepare('INSERT INTO automation_run_outcomes
      (automation_run_id,outcome_state,reason_code,approval_fingerprint,trigger_rule_key,trigger_metric_key,
       trigger_instance,verification_timeout_min,job_terminal_at,verification_due_at,evidence_observed_at,terminal_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $terminalInsert->execute([1002, 'not_healed', 'alert_still_open', str_repeat('c', 64),
        'disk_pct:C:', 'disk_pct', 'C:', 15, '2030-01-01 01:00:00', '2030-01-01 01:15:00',
        '2030-01-01 01:14:00', '2030-01-01 01:15:00']);
    $terminalInsert->execute([1003, 'no_fresh_evidence', 'no_fresh_evidence', str_repeat('d', 64),
        'disk_pct:C:', 'disk_pct', 'C:', 15, '2030-01-01 02:00:00', '2030-01-01 02:15:00',
        null, '2030-01-01 02:15:00']);
    $terminalInsert->execute([1004, 'not_healed', 'verification_timeout', str_repeat('e', 64),
        'disk_pct:C:', 'disk_pct', 'C:', 15, '2030-01-01 03:00:00', '2030-01-01 03:15:00',
        '2030-01-01 03:14:00', '2030-01-01 03:15:00']);
    $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='failed',reason_code='job_error',
      job_terminal_at='2030-01-01 04:00:00',terminal_at='2030-01-01 04:00:00'
      WHERE automation_run_id=2001");
    $pdo->prepare('INSERT INTO automation_run_outcomes
      (automation_run_id,outcome_state,reason_code,approval_fingerprint,trigger_rule_key,trigger_metric_key,
       trigger_instance,verification_timeout_min,terminal_at)
      VALUES (?,?,?,?,?,?,?,?,?)')->execute([2002, 'failed', 'job_missing', str_repeat('f', 64),
        'av_signature_age:Windows Defender', 'av_signature_age', 'Windows Defender', 480, '2030-01-01 05:00:00']);
    shv2_db_test('terminal lifecycle admits healed, both not-healed reasons, no-fresh-evidence, and failed shapes',
        (int)$pdo->query("SELECT COUNT(*) FROM automation_run_outcomes WHERE outcome_state='healed'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM automation_run_outcomes WHERE outcome_state='not_healed'")->fetchColumn() === 2
        && (int)$pdo->query("SELECT COUNT(*) FROM automation_run_outcomes WHERE outcome_state='no_fresh_evidence'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM automation_run_outcomes WHERE outcome_state='failed'")->fetchColumn() === 2);
    shv2_db_test('timestamp ordering rejects evidence before job completion',
        shv2_db_throws(static fn() => $pdo->exec("UPDATE automation_run_outcomes SET evidence_observed_at='2029-12-31 23:59:59' WHERE automation_run_id=1002")));

    $policyByTenant = $pdo->query('SELECT a.tenant_id,COUNT(*) AS n FROM automation_v2_policies p
      JOIN automations a ON a.id=p.automation_id GROUP BY a.tenant_id ORDER BY a.tenant_id')->fetchAll();
    $outcomeByTenant = $pdo->query('SELECT a.tenant_id,COUNT(*) AS n FROM automation_run_outcomes o
      JOIN automation_runs ar ON ar.id=o.automation_run_id
      JOIN automations a ON a.id=ar.automation_id GROUP BY a.tenant_id ORDER BY a.tenant_id')->fetchAll();
    $policyByTenant = array_map(static fn(array $row): array => [
        'tenant_id' => (int)$row['tenant_id'], 'n' => (int)$row['n'],
    ], $policyByTenant);
    $outcomeByTenant = array_map(static fn(array $row): array => [
        'tenant_id' => (int)$row['tenant_id'], 'n' => (int)$row['n'],
    ], $outcomeByTenant);
    shv2_db_test('two-tenant policy ownership is inherited only through automations',
        $policyByTenant === [['tenant_id' => 1, 'n' => 1], ['tenant_id' => 2, 'n' => 1]]);
    shv2_db_test('two-tenant outcome ownership is inherited only through run and automation parents',
        $outcomeByTenant === [['tenant_id' => 1, 'n' => 4], ['tenant_id' => 2, 'n' => 2]]
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_run_outcomes o
          JOIN automation_runs ar ON ar.id=o.automation_run_id
          JOIN automations a ON a.id=ar.automation_id WHERE a.tenant_id=1')->fetchColumn() === 4);

    $populatedSignature = shv2_db_signature($pdo, $schema);
    shv2_db_test('legitimate populated rows do not weaken the exact-schema verdict',
        shv2_signature_mismatches($populatedSignature) === []);
    $policyRowsBeforeRetry = (int)$pdo->query('SELECT COUNT(*) FROM automation_v2_policies')->fetchColumn();
    $outcomeRowsBeforeRetry = (int)$pdo->query('SELECT COUNT(*) FROM automation_run_outcomes')->fetchColumn();
    $populatedRetry = shv2_apply_statements($pdo, $schema, $statements);
    shv2_db_test('exact populated final state is idempotent and preserves runtime rows for receipt validation',
        $populatedRetry['pre']['schema_ok'] === true && $populatedRetry['pre']['row_count'] === 2
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_v2_policies')->fetchColumn() === $policyRowsBeforeRetry
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_run_outcomes')->fetchColumn() === $outcomeRowsBeforeRetry);

    shv2_db_test('direct run deletion is refused once outcome evidence exists',
        shv2_db_throws(static fn() => $pdo->exec('DELETE FROM automation_runs WHERE id=2001')));
    shv2_db_test('parent automation deletion is refused and retains policy, runs, and outcomes',
        shv2_db_throws(static fn() => $pdo->exec('DELETE FROM automations WHERE id=202'))
        && (int)$pdo->query('SELECT COUNT(*) FROM automations WHERE id=202')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_v2_policies WHERE automation_id=202')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_runs WHERE automation_id=202')->fetchColumn() === 2
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_run_outcomes WHERE automation_run_id IN (2001,2002)')->fetchColumn() === 2
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_run_outcomes')->fetchColumn() === 6);

    $pdo->exec('DELETE FROM automations WHERE id=303');
    shv2_db_test('automation with no v2 outcome remains deletable and its legacy run cascades',
        (int)$pdo->query('SELECT COUNT(*) FROM automations WHERE id=303')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM automation_runs WHERE id=3001')->fetchColumn() === 0);

    $pdo->exec('ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_bounds,
      ADD CONSTRAINT ck_autov2policy_bounds CHECK (verification_timeout_min >= 1)');
    $weakenedChecks = shv2_signature_mismatches(shv2_db_signature($pdo, $schema));
    shv2_db_test('real weakened same-name CHECK clause fails the exact signature',
        in_array('automation_v2_policies check constraint ck_autov2policy_bounds mismatch', $weakenedChecks, true));
    $pdo->exec('ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_bounds,
      ADD CONSTRAINT ck_autov2policy_bounds CHECK (
        verification_timeout_min BETWEEN 1 AND 1440
        AND circuit_failure_limit BETWEEN 1 AND 20
        AND circuit_window_min BETWEEN 1 AND 1440
        AND tenant_hourly_cap BETWEEN 1 AND 1000
        AND eligible_seen_within_min BETWEEN 1 AND 1440
      )');
    shv2_db_test('restored exact CHECK clause returns the schema to exact',
        shv2_signature_mismatches(shv2_db_signature($pdo, $schema)) === []);

    $pdo->exec('ALTER TABLE automation_run_outcomes DROP INDEX idx_autorunoutcome_state_due');
    shv2_db_test('real index drift makes the exact-schema verifier fail closed',
        shv2_signature_mismatches(shv2_db_signature($pdo, $schema)) !== []);
} catch (Throwable $e) {
    fwrite(STDERR, 'Self-Healing v2 migration DB test error: ' . $e->getMessage() . "\n");
    $failCount++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); }
        catch (Throwable $e) { $failCount++; }
    }
}

echo "ALL $passCount CHECKS PASSED; FAIL=$failCount\n";
exit($failCount === 0 ? 0 : 1);
