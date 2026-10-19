<?php
/**
 * EXECUTED proof of the Bitdefender Phase 2D migration against a real MySQL 8 server.
 *
 * This test exists because of what happened on 2026-09-12: the DB-free checks, the repo guards,
 * the two-tenant fixture (which creates its own minimal tables) and the audit-mode plan were all
 * green, and the first production apply still failed — `job_id BIGINT UNSIGNED` referenced
 * `jobs.id INT UNSIGNED`, and MySQL requires an exact type match for a foreign key. No test had
 * ever EXECUTED the real DDL against parent tables of the real types.
 *
 * So this one does: it creates the four parent tables with their LIVE production column types
 * (all `id INT UNSIGNED AUTO_INCREMENT`, measured 2026-09-12), brings `jobs.job_type` to its
 * PRE-migration ENUM with the previous plain-SQL migration, runs the real migration file the way
 * `deploy.sh --migrate` does, and then checks the resulting tables, keys and ENUM.
 *
 * Connection env is the same as tenancy_db_test.php. Uses its own scratch schema and drops it.
 */
declare(strict_types=1);

require_once __DIR__ . '/sql_file.php';

$passes = 0;
$failures = 0;
function bdm_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "  ok  $name\n"; }
    else { $failures++; echo "FAIL  $name\n"; }
}

$dbHost = getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('MILEPOST_TEST_DB_PORT') ?: '3306';
$dbUser = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$dbPass = getenv('MILEPOST_TEST_DB_PASS');
$schema = getenv('MILEPOST_TEST_BDD_DB_NAME') ?: 'milepost_bdd_migration_test';
if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', $schema) !== 1) {
    fwrite(STDERR, "refusing an unsafe scratch schema name\n");
    exit(1);
}

try {
    $admin = new PDO("mysql:host=$dbHost;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass === false ? null : $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "MySQL is not reachable for the executed migration proof\n");
    exit(1);
}

$admin->exec("DROP DATABASE IF EXISTS `$schema`");
$admin->exec("CREATE DATABASE `$schema` DEFAULT CHARSET=utf8mb4");
$pdo = new PDO("mysql:host=$dbHost;port=$dbPort;dbname=$schema;charset=utf8mb4", $dbUser, $dbPass === false ? null : $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+00:00'");

/* ── the four parent tables, with the LIVE production id types ─────────────────────────────── */
// Measured on production 2026-09-12: agents, jobs, tenants, users all have `id int unsigned
// auto_increment`. If production ever changes these, this fixture must change with it — that is
// the point: the migration is proved against the real shapes, not convenient ones.
$pdo->exec("CREATE TABLE tenants (id INT UNSIGNED NOT NULL AUTO_INCREMENT, slug VARCHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active', PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE users (id INT UNSIGNED NOT NULL AUTO_INCREMENT, email VARCHAR(255) NOT NULL,
    PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE agents (id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT UNSIGNED NOT NULL DEFAULT 1,
    hostname VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE jobs (id INT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id INT UNSIGNED NOT NULL,
    job_type VARCHAR(32) NOT NULL DEFAULT 'powershell',
    payload TEXT NULL, status VARCHAR(16) NOT NULL DEFAULT 'queued',
    PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// The last migration before this one that set jobs.job_type gives the pre-migration ENUM.
mp_test_execute_sql_file($pdo, mp_test_migration('2026-08-01_phase6_1c_jobs_enum.sql'));
$jobTypes = static function () use ($pdo): array {
    $type = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'jobs' AND COLUMN_NAME = 'job_type'")->fetchColumn();
    preg_match_all("/'((?:[^']|'')*)'/", $type, $match);
    return $match[1];
};
$previousJobTypes = $jobTypes();
bdm_check(count($previousJobTypes) === 16 && !in_array('bitdefender_install', $previousJobTypes, true),
    'jobs.job_type starts at the sixteen-value pre-migration ENUM');

/* ── execute the REAL migration file, exactly as deploy.sh --migrate would ─────────────────── */
$error = '';
try {
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-11_bitdefender_deployments.sql'));
} catch (Throwable $e) {
    $error = get_class($e) . ': ' . $e->getMessage();
}
bdm_check($error === '', 'the real DDL executes against real parent types without error' . ($error !== '' ? " — $error" : ''));
bdm_check((int)$pdo->query('SELECT (SELECT COUNT(*) FROM bitdefender_deployments) + (SELECT COUNT(*) FROM bitdefender_deployment_events)')->fetchColumn() === 0,
    'the migration seeded nothing');
bdm_check($jobTypes() === array_merge($previousJobTypes, ['bitdefender_install']),
    'jobs.job_type is the seventeen-value ENUM, bitdefender_install appended and nothing reordered');

/* ── the foreign keys really bind to the real parents ──────────────────────────────────────── */
$fkTargets = $pdo->query("SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = '$schema' AND TABLE_NAME = 'bitdefender_deployments' AND REFERENCED_TABLE_NAME IS NOT NULL
    ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
bdm_check($fkTargets === [
    'fk_bitdefender_deployments_agent_id' => 'agents',
    'fk_bitdefender_deployments_job_id' => 'jobs',
    'fk_bitdefender_deployments_requested_by' => 'users',
    'fk_bitdefender_deployments_tenant_id' => 'tenants',
], 'all four foreign keys were created and point at the intended parents');

/* ── the containment rule is enforced by the database itself ───────────────────────────────── */
$pdo->exec("INSERT INTO tenants (id, slug) VALUES (1, '8west')");
$pdo->exec("INSERT INTO users (id, email) VALUES (7, 'admin@example.test')");
$pdo->exec("INSERT INTO agents (id, tenant_id, hostname) VALUES (41, 1, 'CANARY')");
$insert = "INSERT INTO bitdefender_deployments (tenant_id, agent_id, package_ref, package_name, state,
    correlation_id, idempotency_key, requested_by, ticket_hash)
    VALUES (1, 41, 'pkg_" . str_repeat('a', 32) . "', 'pkg', :state, :corr, :idem, 7, '" . str_repeat('0', 64) . "')";
$st = $pdo->prepare($insert);
$st->execute(['state' => 'installing', 'corr' => 'corr-one', 'idem' => 'idem-0000000000-one']);
$second = false;
try {
    $st->execute(['state' => 'requested', 'corr' => 'corr-two', 'idem' => 'idem-0000000000-two']);
    $second = true;
} catch (PDOException $e) {
    $second = (string)$e->getCode() === '23000' ? false : null;
}
bdm_check($second === false, 'a second live deployment for the same endpoint is refused by the unique key (23000)');
$pdo->exec("UPDATE bitdefender_deployments SET state = 'failed' WHERE correlation_id = 'corr-one'");
$st->execute(['state' => 'requested', 'corr' => 'corr-three', 'idem' => 'idem-0000000000-three']);
bdm_check((int)$pdo->query('SELECT COUNT(*) FROM bitdefender_deployments')->fetchColumn() === 2,
    'once the first deployment is terminal, a new one for the same endpoint is allowed');
bdm_check((int)$pdo->query("SELECT COUNT(*) FROM bitdefender_deployments WHERE active_agent_id IS NULL")->fetchColumn() === 1,
    'the generated column is NULL for the terminal row and set for the live one');

/* ── the ENUM widen accepts the new job type and preserved every existing one ──────────────── */
$pdo->exec("INSERT INTO jobs (agent_id, job_type) VALUES (41, 'bitdefender_install')");
$pdo->exec("INSERT INTO jobs (agent_id, job_type) VALUES (41, 'host_isolate_lift')");
bdm_check((int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE job_type IN ('bitdefender_install','host_isolate_lift')")->fetchColumn() === 2,
    'the widened ENUM stores the new job type and still stores the last pre-existing one');

$admin->exec("DROP DATABASE IF EXISTS `$schema`");

echo "\n" . ($failures === 0 ? 'BITDEFENDER DEPLOYMENTS MIGRATION MYSQL PROOF PASSED' : 'BITDEFENDER DEPLOYMENTS MIGRATION MYSQL PROOF FAILED')
    . " ($passes passed, $failures failed)\n";
exit($failures === 0 ? 0 : 1);
