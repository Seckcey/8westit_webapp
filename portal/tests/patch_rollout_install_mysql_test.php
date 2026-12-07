<?php
/** Run the real rollout cron in the disposable repair MySQL fixture, one process per tick. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP', true);
require __DIR__ . '/repair_execution_mysql_test.php';

$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
mp_test_execute_sql_file($p, mp_test_migration('2026-07-02_phase3_patch_rollout.sql'));
$p->exec('ALTER TABLE patch_rollouts ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1');
foreach (['2026-07-02_phase3_patch.sql', '2026-07-02_phase3_winget.sql', '2026-07-02_phase3_winget_rollout.sql',
          '2026-08-12_phase3_recurring_patch_plans.sql'] as $migration) {
    mp_test_execute_sql_file($p, mp_test_migration($migration));
}
$p->exec('ALTER TABLE agents ADD heartbeat_secs INT NOT NULL DEFAULT 60');
$p->exec('CREATE TABLE agent_metrics_latest (agent_id INT UNSIGNED PRIMARY KEY,uptime_secs BIGINT UNSIGNED,sampled_at DATETIME) ENGINE=InnoDB');
$p->exec('INSERT INTO clients(id,tenant_id) VALUES(3,1)');
$p->prepare('INSERT INTO policies(id,tenant_id,doc_json) VALUES(2,1,?)')->execute([json_encode([
    'patch_settings' => ['winget' => ['auto_upgrade' => true], 'reboot' => ['grace_min' => 0]],
], JSON_THROW_ON_ERROR)]);
$p->exec("INSERT INTO policy_assignments VALUES(2,1,2,'client',3,100,1)");
$p->exec("INSERT INTO patch_rollouts(id,tenant_id,scope_type,scope_id,ring_order,status)
          VALUES(1,1,'client',3,'[\"broad\"]','running')");

$agent = $p->prepare("INSERT INTO agents(id,tenant_id,client_id,os_name,agent_version,last_seen_at,capabilities_json)
                      VALUES(?,1,3,'Windows 11','1.24.0',UTC_TIMESTAMP(),?)");
$scan = $p->prepare('INSERT INTO agent_patch_status(agent_id,last_scan_at,pending_json) VALUES(?,UTC_TIMESTAMP(),?)');
$appScan = $p->prepare('INSERT INTO agent_app_updates(agent_id,last_scan_at,apps_json) VALUES(?,UTC_TIMESTAMP(),?)');
$kbs = [['kb' => 'KB5000001', 'classification' => 'SecurityUpdates']];
$apps = [['id' => 'Example.App']];
$capabilities = ['powershell_jobs', 'action_patch_install', 'action_patch_reboot'];
// Computer 15 repeats the mixed case without WinGet support. Its Windows update must still proceed.
$offers = [11 => [$kbs, $apps], 12 => [$kbs, []], 13 => [[], $apps], 14 => [$kbs, $apps], 15 => [$kbs, $apps]];
foreach ($offers as $id => [$kbOffer, $appOffer]) {
    $agent->execute([$id, json_encode($id === 15 ? $capabilities : [...$capabilities, 'action_winget_install'])]);
    $scan->execute([$id, json_encode($kbOffer)]);
    $appScan->execute([$id, json_encode($appOffer)]);
}
$p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE id=14');

mkdir($root . '/cron', 0700);
copy(__DIR__ . '/../cron/patch_rollout.php', $root . '/cron/patch_rollout.php');
file_put_contents($root . '/tick.php', <<<'PHP'
<?php
require __DIR__ . '/lib/bootstrap.php';
$GLOBALS['CONFIG']['patch'] = ['enabled' => true];
$GLOBALS['CONFIG']['winget'] = ['enabled' => true];
require __DIR__ . '/cron/patch_rollout.php';
PHP);
$tick = static function () use ($root): void {
    $proc = proc_open([PHP_BINARY, $root . '/tick.php'], [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($proc) || proc_close($proc) !== 0) throw new RuntimeException('Rollout cron failed');
};
$target = static function (int $agentId) use ($p): array {
    $st = $p->prepare('SELECT * FROM patch_rollout_targets WHERE rollout_id=1 AND agent_id=?');
    $st->execute([$agentId]);
    return $st->fetch(PDO::FETCH_ASSOC);
};
$jobs = static function (int $agentId) use ($p): array {
    $st = $p->prepare('SELECT job_type FROM jobs WHERE agent_id=? ORDER BY id');
    $st->execute([$agentId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};

$tick();
$tick();
foreach ([11, 12, 15] as $id) {
    $t = $target($id);
    check($jobs($id) === ['patch_install'] && $t['state'] === 'installing' && (int)$t['attempts'] === 1
        && (int)$t['install_job_id'] > 0 && $t['kb_list'] === 'KB5000001' && $t['app_list'] === '' && $t['winget_job_id'] === null,
        "two ticks without windows send exactly one Windows update for computer $id");
}
check($jobs(13) === [] && $target(13)['state'] === 'pending', 'an apps-only computer stays pending without a window');
check($jobs(14) === [] && $target(14)['state'] === 'pending', 'an offline computer stays pending without a job');

// A successful KB install and a fresh scan that requires a restart reach the real restart decision.
$p->exec("UPDATE jobs SET status='done', picked_at=UTC_TIMESTAMP() - INTERVAL 3 MINUTE,
          finished_at=UTC_TIMESTAMP() - INTERVAL 2 MINUTE WHERE agent_id=11 AND job_type='patch_install'");
$p->exec("UPDATE agent_patch_status SET pending_json='[]',last_scan_at=UTC_TIMESTAMP(),reboot_pending=1 WHERE agent_id=11");
$tick();
$tick();
$t = $target(11);
check($t['state'] === 'installed' && $t['reboot_job_id'] === null && $t['last_error'] === '' && $jobs(11) === ['patch_install'],
    'the installed computer waits for a restart window even after a fresh scan and zero grace');

$p->exec("INSERT INTO maintenance_windows(id,tenant_id,scope_type,scope_id,starts_at,ends_at,recurrence,is_enabled,purpose)
          VALUES(1,1,'client',3,UTC_TIMESTAMP() - INTERVAL 1 HOUR,UTC_TIMESTAMP() + INTERVAL 1 HOUR,'none',1,'restarts_only')");
$p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=3');
$tick();
$tick();
$t = $target(14);
check($jobs(14) === ['patch_install', 'winget_install'] && $t['state'] === 'installing'
    && (int)$t['install_job_id'] > 0 && (int)$t['winget_job_id'] > (int)$t['install_job_id']
    && $t['kb_list'] === 'KB5000001' && $t['app_list'] === 'Example.App' && (int)$t['attempts'] === 1,
    'the newly online computer gets both tracks once, Windows first, inside its client window');
check($jobs(13) === ['winget_install'] && $target(13)['state'] === 'installing', 'the apps-only computer proceeds in the window');
check($jobs(11) === ['patch_install', 'restart'] && (int)$target(11)['reboot_job_id'] > 0 && $target(11)['app_list'] === '',
    'the window releases the restart without adding the skipped app to this plan');

// Drive six computers through a real install in the open window. All report the KB gone and a restart pending.
foreach ([21, 22, 23, 24, 25, 26] as $id) {
    $agent->execute([$id, json_encode([...$capabilities, 'patch_scan'])]);
    $scan->execute([$id, json_encode($kbs)]);
}
$tick();
$p->exec("UPDATE jobs SET status='done', created_at=UTC_TIMESTAMP() - INTERVAL 9 HOUR, queued_at=UTC_TIMESTAMP() - INTERVAL 9 HOUR,
          picked_at=UTC_TIMESTAMP() - INTERVAL 9 HOUR, finished_at=UTC_TIMESTAMP() - INTERVAL 8 HOUR
          WHERE agent_id BETWEEN 21 AND 26 AND job_type='patch_install'");
$p->exec("UPDATE agent_patch_status SET pending_json='[]', last_scan_at=UTC_TIMESTAMP() - INTERVAL 7 HOUR, reboot_pending=1
          WHERE agent_id BETWEEN 21 AND 26");
$tick();  // All six targets are now installed.
$sampleTime = time();
$sample = $p->prepare('INSERT INTO agent_metrics_latest(agent_id,uptime_secs,sampled_at) VALUES(?,?,FROM_UNIXTIME(?))');
$sample->execute([21, 60, $sampleTime]);
$sample->execute([22, 60, $sampleTime]);
$sample->execute([23, 86400, $sampleTime]);           // Fresh evidence of a boot before the install.
$sample->execute([24, 86400, $sampleTime - 1800]);    // Stale evidence with no proof of a restart.
$sample->execute([25, 86400, $sampleTime - 300]);
$sample->execute([26, 6 * 3600 - 1800, $sampleTime - 1800]);  // An older sample proves a boot six hours ago.
// A scan already in progress for 22 must be allowed to finish.
mp_job_insert($p, 22, null, 'patch_scan', '', ['status' => 'running']);
$p->exec("ALTER TABLE audit_log ADD CONSTRAINT reject_restart_rescan CHECK (agent_id <> 21 OR action <> 'patch_scan')");
check(denied($tick) && $jobs(21) === ['patch_install'] && $target(21)['state'] === 'installed',
    'a failed rescan audit rolls back the scan and leaves the installed target eligible for retry');
$p->exec('ALTER TABLE audit_log DROP CHECK reject_restart_rescan');
$tick();
$tick();
foreach ([21, 22] as $id) {
    $t = $target($id);
    check($jobs($id) === ['patch_install', 'patch_scan'] && $t['state'] === 'installed'
        && $t['reboot_job_id'] === null && $t['reboot_scan_job_id'] === null,
        "person_restarted_no_restart_job_and_one_rescan: computer $id waits for its single scan across two ticks");
}
$audits = $p->query("SELECT agent_id,detail FROM audit_log WHERE tenant_id=1 AND agent_id IN (21,22) AND action='patch_scan'")
    ->fetchAll(PDO::FETCH_ASSOC);
$queuedScan = (int)$p->query("SELECT id FROM jobs WHERE agent_id=21 AND job_type='patch_scan'")->fetchColumn();
check(count($audits) === 1 && (int)$audits[0]['agent_id'] === 21
    && $audits[0]['detail'] === "Computer already restarted after updates. Queued patch scan job #$queuedScan.",
    'only the newly queued patch scan gets one audit entry with its job and restart reason');
check($jobs(23) === ['patch_install', 'restart'] && (int)$target(23)['reboot_job_id'] > 0, 'no_fresh_boot_mints_restart_as_today');
check($jobs(24) === ['patch_install', 'restart'] && (int)$target(24)['reboot_job_id'] > 0, 'stale_metrics_mints_restart_as_today');
check($jobs(25) === ['patch_install'] && $target(25)['reboot_job_id'] === null, 'recent_stale_sample_waits_then_mints: 300 seconds waits');
$t = $target(26);
check($jobs(26) === ['patch_install'] && $t['state'] === 'failed' && $t['reboot_job_id'] === null
    && $t['last_error'] === 'no patch scan received after the computer was restarted', 'no_scan_six_hours_after_boot_fails_target');

$p->exec("UPDATE jobs SET status='done', finished_at=UTC_TIMESTAMP() WHERE agent_id IN (21,22) AND job_type='patch_scan'");
$report = $p->prepare('UPDATE agent_patch_status SET last_scan_at=UTC_TIMESTAMP(), reboot_pending=? WHERE agent_id=?');
$report->execute([0, 21]);
$report->execute([1, 22]);
$p->exec('UPDATE agent_metrics_latest SET sampled_at=UTC_TIMESTAMP() - INTERVAL 901 SECOND WHERE agent_id=25');
$tick();
check($target(21)['state'] === 'verified' && $jobs(21) === ['patch_install', 'patch_scan'], 'rescan_clears_flag_target_verified');
check((int)$target(22)['reboot_job_id'] > 0 && $jobs(22) === ['patch_install', 'patch_scan', 'restart'], 'rescan_still_pending_mints_restart');
check((int)$target(25)['reboot_job_id'] > 0 && $jobs(25) === ['patch_install', 'restart'], 'recent_stale_sample_waits_then_mints: 901 seconds mints');
echo "Patch rollout install MySQL checks passed\n";
