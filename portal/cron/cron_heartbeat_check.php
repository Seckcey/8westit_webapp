<?php
/** Independent read-only dead-man check. No alert rows, dispatchers, HTTP or mail transport needed. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../lib/cron_heartbeat.php';
try {
    $expected = cron_heartbeat_manifest();
    $rows = cron_heartbeat_database()->query('SELECT job_name,expected_interval_s,last_started_at,last_finished_at,last_exit FROM cron_heartbeats')->fetchAll();
    $statuses = cron_heartbeat_statuses($rows, $expected, time());
    fwrite(STDOUT, sprintf("%-38s %10s %10s %10s %s\n", 'job', 'interval_s', 'grace_s', 'age_s', 'state'));
    $failed = 0;
    foreach ($statuses as $status) {
        fwrite(STDOUT, sprintf("%-38s %10d %10d %10s %s\n", $status['job'], $status['interval_s'],
            $status['grace_s'], $status['age_s'] ?? '-', $status['state']));
        if ($status['unhealthy']) $failed++;
    }
    if ($failed) fwrite(STDERR, "MILEPOST_CRON_HEARTBEAT_FAILURE unhealthy_jobs=$failed\n");
    exit($failed ? 1 : 0);
} catch (Throwable) {
    // Never expose config, credentials, SQL or exception messages in the independent alarm channel.
    fwrite(STDERR, "MILEPOST_CRON_HEARTBEAT_FAILURE check_unavailable=1\n");
    exit(2);
}
