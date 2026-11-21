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
echo "Patch rollout install MySQL checks passed\n";
