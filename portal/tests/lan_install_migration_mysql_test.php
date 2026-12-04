<?php
/** Compare the fresh P1 schema and an upgrade from the historical LAN tables on disposable MySQL. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/sql_file.php';

function li_db_expect(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

function li_table_ddl(PDO $db, string $table): string
{
    // SHOW CREATE includes column order, indexes, defaults, collations and named foreign keys.
    // The next sequence value is row data and differs between the empty and populated databases.
    return preg_replace('/ AUTO_INCREMENT=\d+\b/', '', $db->query("SHOW CREATE TABLE `$table`")->fetchColumn(1));
}

function li_prior_jobs_alter(PDO $db, string $migration): void
{
    $sql = file_get_contents(mp_test_migration($migration));
    $alters = array_filter(mp_test_sql_statements($sql), static fn(string $s): bool =>
        preg_match('/^ALTER TABLE jobs\b/im', $s) === 1);
    li_db_expect(count($alters) === 1, "expected one jobs ALTER in $migration");
    $db->exec(reset($alters));
}

function li_predecessor(PDO $db, array $parentDefinitions): void
{
    foreach ($parentDefinitions as $ddl) $db->exec($ddl);
    // Freeze the bootstrap jobs columns and keys before P1. The two shipped ENUM migrations
    // below supply the historical dispatch types independently of the new schema and migration.
    $db->exec(<<<'SQL'
CREATE TABLE jobs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  agent_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  job_type ENUM('powershell') NOT NULL DEFAULT 'powershell',
  payload MEDIUMTEXT NOT NULL DEFAULT (''),
  status ENUM('queued','running','done','error','expired') NOT NULL DEFAULT 'queued',
  exit_code INT NULL,
  output MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  picked_at DATETIME NULL,
  finished_at DATETIME NULL,
  script_run_id INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
  KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
  KEY idx_jobs_agent_status (agent_id, status),
  CONSTRAINT fk_jobs_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE,
  CONSTRAINT fk_jobs_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
    mp_test_execute_sql_file($db, mp_test_migration('2026-07-23_lan_deploy.sql'));
    li_prior_jobs_alter($db, '2026-09-24_native_agent_operations.sql');
}

function li_job_types(PDO $db): array
{
    $enum = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND COLUMN_NAME='job_type'")->fetchColumn();
    preg_match_all("/'([^']+)'/", $enum, $matches);
    return $matches[1];
}

function li_seed_old_rows(PDO $db, array $oldTypes, bool $withHistory): void
{
    $db->exec("INSERT INTO clients (id, name) VALUES (10, 'Fixture A'), (11, 'Fixture B'), (12, 'Fixture C')");
    $db->exec("INSERT INTO agents (id, client_id, agent_uid, auth_token_hash)
        VALUES (31, 12, '00000000-0000-4000-8000-000000000031', REPEAT('0',64))");
    $db->exec("INSERT INTO lan_deploy_creds (client_id, label, username, secret_enc, created_at) VALUES
        (10, 'Fixture A', 'example-a', REPEAT(X'00FF01', 16), '2026-12-01 09:00:00'),
        (11, 'Fixture B', 'example-b', REPEAT(X'FE00', 256), '2026-12-02 09:00:00')");
    $insert = $db->prepare("INSERT INTO jobs (agent_id, job_type, payload, status, exit_code, output,
        created_at, picked_at, finished_at, script_run_id)
        VALUES (31, ?, '{}', 'done', 0, 'fixture result', '2026-12-01 09:00:00', '2026-12-01 09:01:00',
                '2026-12-01 09:02:00', ?)");
    foreach ($oldTypes as $i => $type) $insert->execute([$type, $i + 1]);
    if ($withHistory) {
        $db->exec("UPDATE jobs SET queued_at='2026-12-01 09:00:00', delivered_via='realtime',
            tool_action_id='fixture', created_by_ai_staff_id=73");
    }
}

function li_prove_keys(PDO $db): void
{
    $indexes = $db->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lan_install_targets'
        GROUP BY INDEX_NAME")->fetchAll(PDO::FETCH_COLUMN);
    li_db_expect(in_array('client_id,ip,id', $indexes, true), 'client history index in lookup order');
    $secretKey = $db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='lan_install_job_secrets' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    li_db_expect($secretKey === ['job_id'], 'one account row per job');
    $job = $db->prepare("INSERT INTO jobs (agent_id, job_type) VALUES (31, 'lan_install')");
    $job->execute();
    $first = (int)$db->lastInsertId();
    $job->execute();
    $second = (int)$db->lastInsertId();
    $insert = $db->prepare('INSERT INTO lan_install_targets (job_id, client_id, ip) VALUES (?, 12, ?)');
    $insert->execute([$first, '192.0.2.1']);
    $insert->execute([$first, '192.0.2.2']);
    $insert->execute([$second, '192.0.2.1']);
    $duplicate = false;
    try {
        $insert->execute([$first, '192.0.2.1']);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        $duplicate = true;
    }
    li_db_expect($duplicate, 'duplicate IP within one job must fail with duplicate-key error');
    $defaults = $db->query("SELECT COUNT(*) FROM lan_install_targets WHERE state='queued' AND cleanup='none'
        AND node_id IS NULL AND mac IS NULL AND host_name IS NULL AND reason_code IS NULL AND detail IS NULL
        AND msi_exit IS NULL AND started_at IS NULL AND finished_at IS NULL AND enrolled_agent_id IS NULL")->fetchColumn();
    li_db_expect((int)$defaults === 3, 'queued targets start with empty result and enrollment facts');
    $secret = $db->prepare("INSERT INTO lan_install_job_secrets (job_id, username, secret_enc) VALUES (?, 'example', X'00FE')");
    $secret->execute([$first]);
    $secret->execute([$second]);
    $db->prepare('DELETE FROM jobs WHERE id=?')->execute([$first]);
    foreach (['lan_install_targets', 'lan_install_job_secrets'] as $table) {
        $survivors = $db->query("SELECT job_id FROM $table")->fetchAll(PDO::FETCH_COLUMN);
        li_db_expect(array_map('intval', $survivors) === [$second], "job deletion cascades only its own $table rows");
    }
    $db->exec('DELETE FROM clients WHERE id=12');
    li_db_expect((int)$db->query('SELECT COUNT(*) FROM lan_install_targets')->fetchColumn() === 0, 'client deletion cascades to targets');
    li_db_expect((int)$db->query('SELECT job_id FROM lan_install_job_secrets')->fetchColumn() === $second, 'other job survives client deletion');
}

$host = getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('MILEPOST_TEST_DB_PORT') ?: '3306';
$user = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$pass = getenv('MILEPOST_TEST_DB_PASS');
$owned = [];
$failed = false;
$stage = 'connect to scratch MySQL';
try {
    $db = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass === false ? null : $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $version = $db->query('SELECT VERSION()')->fetchColumn();
    $newDatabase = static function () use ($db, &$owned): string {
        $name = 'mp_lan_install_test_' . bin2hex(random_bytes(6));
        $db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
        $owned[] = $name;
        $db->exec("USE `$name`");
        return $name;
    };
    $stage = 'load fresh schema';
    $fresh = $newDatabase();
    mp_test_execute_sql_file($db, __DIR__ . '/../db/schema.sql');
    $parents = array_map(static fn(string $name): string => li_table_ddl($db, $name), ['users', 'clients', 'agents']);
    $tables = ['jobs', 'lan_deploy_creds', 'lan_install_targets', 'lan_install_job_secrets'];
    // The bootstrap schema omits four historical jobs columns. Compare it literally first, then
    // exercise the same upgrade and row preservation with the real historical ALTERs on both sides.
    $history = ['2026-06-30_phase1_realtime.sql', '2026-11-18_ai_staff_registry.sql'];
    foreach ([false, true] as $withHistory) {
        $stage = $withHistory ? 'compare migrated installations' : 'compare bootstrap installations';
        $db->exec("USE `$fresh`");
        if ($withHistory) foreach ($history as $file) li_prior_jobs_alter($db, $file);
        $expected = [];
        foreach ($tables as $table) $expected[$table] = li_table_ddl($db, $table);
        $newDatabase();
        li_predecessor($db, $parents);
        if ($withHistory) foreach ($history as $file) li_prior_jobs_alter($db, $file);
        $checks = $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('jobs','lan_deploy_creds') AND CONSTRAINT_TYPE='CHECK'")->fetchColumn();
        li_db_expect((int)$checks === 0, 'predecessor tables have no CHECK constraints');
        $oldTypes = li_job_types($db);
        li_db_expect(count($oldTypes) === 19 && end($oldTypes) === 'macos_operation', 'start with the shipped 19-type ENUM');
        li_seed_old_rows($db, $oldTypes, $withHistory);
        $jobs = $db->query('SELECT * FROM jobs ORDER BY id')->fetchAll();
        $creds = $db->query('SELECT * FROM lan_deploy_creds ORDER BY id')->fetchAll();
        $stage = 'apply P1 migration';
        mp_test_execute_sql_file($db, mp_test_migration('2026-12-04_lan_install_v2.sql'));
        li_db_expect(li_job_types($db) === [...$oldTypes, 'lan_install'], 'append only the new job type');
        foreach ($tables as $table) li_db_expect(li_table_ddl($db, $table) === $expected[$table], "schema parity for $table");
        li_db_expect($jobs === $db->query('SELECT * FROM jobs ORDER BY id')->fetchAll(), 'all historical job rows survive unchanged');
        $expectedCreds = array_map(static fn(array $row): array => $row + ['last_used_at' => null, 'last_used_job_id' => null], $creds);
        li_db_expect($expectedCreds === $db->query('SELECT * FROM lan_deploy_creds ORDER BY id')->fetchAll(),
            'both accounts retain their metadata and opaque bytes and start with NULL usage');
        li_db_expect((int)$db->query('SELECT (SELECT COUNT(*) FROM lan_install_targets) +
            (SELECT COUNT(*) FROM lan_install_job_secrets)')->fetchColumn() === 0, 'new tables begin empty');
        $stage = 'exercise target and job-secret keys';
        li_prove_keys($db);
    }
} catch (Throwable $e) {
    $failed = true;
    $why = $e instanceof PDOException ? 'MySQL error ' . ($e->errorInfo[1] ?? $e->getCode()) : $e->getMessage();
    fwrite(STDERR, "FAIL $stage ($why)\n");
} finally {
    foreach ($owned as $name) $db->exec("DROP DATABASE `$name`");
}
if (!$failed) echo "LAN install migration tests passed on MySQL $version\n";
exit($failed ? 1 : 0);
