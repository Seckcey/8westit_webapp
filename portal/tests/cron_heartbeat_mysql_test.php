<?php
/** Additive migration, real MySQL receipts/overlap, and the actual checker CLI. CI only. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
require_once __DIR__ . '/../lib/cron_heartbeat.php';
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || !$host || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', $base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$schema = 'milepost_heartbeat_test_' . bin2hex(random_bytes(6));
$config = ['db' => ['host' => $host, 'port' => (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306), 'name' => $schema,
    'user' => getenv('MILEPOST_TEST_DB_USER'), 'pass' => getenv('MILEPOST_TEST_DB_PASS') ?: '', 'charset' => 'utf8mb4']];
$GLOBALS['CONFIG'] = $config;
$admin = new PDO('mysql:host=' . $host . ';port=' . $config['db']['port'], $config['db']['user'], $config['db']['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
$root = sys_get_temp_dir() . '/mp-heartbeat-mysql-' . bin2hex(random_bytes(8));
$checks = 0;
function hbm_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
function hbm_run(string $file): array {
    $p = proc_open([PHP_BINARY, $file], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('Unable to start heartbeat checker fixture');
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); return [proc_close($p), $out, $err];
}
try {
    $pdo = cron_heartbeat_database();
    $pdo->exec("CREATE TABLE alerts(id INT PRIMARY KEY,status VARCHAR(10)); INSERT INTO alerts VALUES(1,'open')");
    $migration = __DIR__ . '/../db/migrations/2026-11-16_cron_heartbeats.sql';
    mp_test_execute_sql_file($pdo, $migration);
    mp_test_execute_sql_file($pdo, $migration);
    hbm_check($pdo->query('SELECT status FROM alerts WHERE id=1')->fetchColumn() === 'open', 'idempotent additive migration preserves existing alerts');
    foreach (['lib', 'cron', 'resources', 'config'] as $dir) {
        if (!mkdir($root . '/' . $dir, 0700, true)) throw new RuntimeException('Unable to create checker fixture');
    }
    copy(__DIR__ . '/../lib/cron_heartbeat.php', $root . '/lib/cron_heartbeat.php');
    copy(__DIR__ . '/../cron/cron_heartbeat_check.php', $root . '/cron/cron_heartbeat_check.php');
    file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
    file_put_contents($root . '/resources/milepost.crontab.manifest', "scheduled_job|60|* * * * *|synthetic fixture\n");
    $check = $root . '/cron/cron_heartbeat_check.php';
    $result = hbm_run($check);
    hbm_check($result[0] === 1 && str_contains($result[1], 'missing') && str_contains($result[2], 'MILEPOST_CRON_HEARTBEAT_FAILURE'), 'never-run scheduled job alarms even with an empty table');
    $first = new CronHeartbeat('scheduled_job', 60);
    $start = $pdo->query('SELECT * FROM cron_heartbeats')->fetch();
    hbm_check($start['last_started_at'] !== null && $start['last_finished_at'] === null && $start['last_exit'] === null, 'real start creates an unfinished receipt');
    usleep(1000);
    $second = new CronHeartbeat('scheduled_job', 60);
    $newStart = $pdo->query('SELECT last_started_at FROM cron_heartbeats')->fetchColumn();
    $first->finish(1);
    $current = $pdo->query('SELECT * FROM cron_heartbeats')->fetch();
    hbm_check($current['last_started_at'] === $newStart && $current['last_finished_at'] === null && $current['last_exit'] === null, 'an older invocation cannot overwrite the newer receipt');
    $second->finish();
    $result = hbm_run($check);
    hbm_check($result[0] === 0 && $result[2] === '' && str_contains($result[1], 'ok'), 'actual checker succeeds on a fresh real receipt');
    $failed = new CronHeartbeat('scheduled_job', 60);
    $failed->finish(3);
    $row = $pdo->query('SELECT * FROM cron_heartbeats')->fetch();
    hbm_check($row['last_exit'] === 'error' && $row['last_error'] === 'exit_nonzero' && strlen($row['host']) <= 128, 'real error receipt has only capped metadata');
    hbm_check(hbm_run($check)[0] === 1, 'fresh errors alarm without waiting for the stale cutoff');
    $pdo->exec("UPDATE cron_heartbeats SET last_exit='ok',last_started_at=UTC_TIMESTAMP()-INTERVAL 601 SECOND,last_finished_at=UTC_TIMESTAMP()-INTERVAL 601 SECOND");
    $result = hbm_run($check);
    hbm_check($result[0] === 1 && str_contains($result[1], 'stale'), 'actual checker detects a stopped minute cron after its ten minute grace');
    $pdo->exec('DROP TABLE cron_heartbeats');
    $result = hbm_run($check);
    hbm_check($result === [2, '', "MILEPOST_CRON_HEARTBEAT_FAILURE check_unavailable=1\n"], 'missing schema is an independent fixed nonzero alarm');
    $logs = [];
    $unavailable = new CronHeartbeat('missing_schema', 60, null, static function (string $message) use (&$logs): void { $logs[] = $message; });
    hbm_check($unavailable->finish(0) === 0 && count($logs) === 1
        && $logs[0] === 'CRON_HEARTBEAT_DB_ERROR job=missing_schema operation=start', 'actual missing-schema DB errors never break the underlying cron and log one fixed line per run');
    hbm_check($pdo->query('SELECT status FROM alerts WHERE id=1')->fetchColumn() === 'open', 'monitoring never changes alert ownership or state');
} finally {
    foreach (['lib/cron_heartbeat.php', 'cron/cron_heartbeat_check.php', 'config/config.php', 'resources/milepost.crontab.manifest'] as $file) {
        if (is_file($root . '/' . $file)) unlink($root . '/' . $file);
    }
    foreach (['lib', 'cron', 'config', 'resources'] as $dir) { if (is_dir($root . '/' . $dir)) rmdir($root . '/' . $dir); }
    if (is_dir($root)) rmdir($root);
    $admin->exec("DROP DATABASE `$schema`");
}
echo "CRON HEARTBEAT MYSQL TESTS PASSED: $checks checks\n";
