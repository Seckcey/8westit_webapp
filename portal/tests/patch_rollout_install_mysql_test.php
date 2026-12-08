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
$metricsSchema = 'CREATE TABLE agent_metrics_latest (agent_id INT UNSIGNED PRIMARY KEY,uptime_secs BIGINT UNSIGNED,sampled_at DATETIME) ENGINE=InnoDB';
$p->exec($metricsSchema);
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
// Inject one named storage failure on the real cron connection. All other SQL and transactions run normally.
if (($fault = $argv[1] ?? '') !== '') {
    class HoldFixtureStatement extends PDOStatement {
        public static bool $fired = false;
        protected function __construct(private string $fault) {}
        public function execute(?array $params = null): bool {
            $args = $params ?? [];
            $calls = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            $hit = match ($this->fault) {
                'history_read' => in_array('patch_rollout_hold_latest', $calls, true) && in_array('rollout#3 %', $args, true),
                'post_mint_read', 'post_mint_refusal' => in_array('patch_rollout_hold_target', $calls, true)
                    && in_array('patch_target_step', $calls, true) && (int)end($args) === 11,
                'observer_refusal' => in_array('patch_rollout_hold_observe', $calls, true)
                    && in_array('patch_rollout_target_hold', $args, true) && (int)($args[2] ?? 0) === 52,
                'step_refusal' => in_array('rollout_online', $calls, true) && (int)($args[0] ?? 0) === 52,
            };
            if ($hit) {
                self::$fired = true;
                if (str_ends_with($this->fault, '_refusal')) throw new TenantNotScoped($this->fault);
                throw new PDOException($this->fault);
            }
            return parent::execute($params);
        }
    }
    db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [HoldFixtureStatement::class, [$fault]]);
    register_shutdown_function(static function () use ($fault): void {
        if (!HoldFixtureStatement::$fired) { fwrite(STDERR, "Fixture did not exercise $fault\n"); exit(3); }
    });
}
require __DIR__ . '/cron/patch_rollout.php';
PHP);
$failedTicks = 0;
$tick = static function (string $fault = '', int $expectedExit = 0) use ($root, &$failedTicks): void {
    $proc = proc_open([PHP_BINARY, $root . '/tick.php', $fault], [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Rollout cron could not start');
    $exit = proc_close($proc);
    if ($exit !== $expectedExit) {
        if ($exit !== 0) ++$failedTicks;
        throw new RuntimeException("Rollout cron exited $exit, expected $expectedExit ($fault)");
    }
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
$p->exec("UPDATE agent_patch_status SET pending_json='[]',last_scan_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR,reboot_pending=1 WHERE agent_id=11");
$tick();
$tick();
require_once $root . '/lib/patch.php';
$deadlines = $p->query("SELECT DATE_ADD(finished_at, INTERVAL 6 HOUR) AS scan_until, DATE_ADD(finished_at, INTERVAL 60 MINUTE) AS grace_until
    FROM jobs WHERE agent_id=11 AND job_type='patch_install'")->fetch(PDO::FETCH_ASSOC);
$wait = patch_rollout_hold_latest($p, 1)[11];
check($wait['state'] === 'held' && $wait['reason'] === 'scan_wait' && $wait['until'] === $deadlines['scan_until'],
    'a stale scan waits until six hours after the actual install completion');
$p->exec('UPDATE agent_patch_status SET last_scan_at=UTC_TIMESTAMP() WHERE agent_id=11');
$p->exec("UPDATE policies SET doc_json=JSON_SET(doc_json,'$.patch_settings.reboot.grace_min',60) WHERE id=2 AND tenant_id=1");
$tick();
$wait = patch_rollout_hold_latest($p, 1)[11];
check($wait['state'] === 'held' && $wait['reason'] === 'restart_grace' && $wait['until'] === $deadlines['grace_until'],
    'the restart grace deadline uses the same completion and policy as the mint');
$p->exec("UPDATE policies SET doc_json=JSON_SET(doc_json,'$.patch_settings.reboot.grace_min',0) WHERE id=2 AND tenant_id=1");
$tick();
$t = $target(11);
check($t['state'] === 'installed' && $t['reboot_job_id'] === null && $t['last_error'] === '' && $jobs(11) === ['patch_install'],
    'the installed computer waits for a restart window even after a fresh scan and zero grace');
$restartWait = patch_rollout_hold_latest($p, 1)[11];
check($restartWait['state'] === 'held' && $restartWait['reason'] === 'restart_window', 'a declined mint is observed as a restart wait');

$p->exec("INSERT INTO maintenance_windows(id,tenant_id,scope_type,scope_id,starts_at,ends_at,recurrence,is_enabled,purpose)
          VALUES(1,1,'client',3,UTC_TIMESTAMP() - INTERVAL 1 HOUR,UTC_TIMESTAMP() + INTERVAL 1 HOUR,'none',1,'restarts_only')");
$p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=3');
$p->exec('DROP TABLE agent_metrics_latest');
$tick('post_mint_refusal', 1);
check($jobs(11) === ['patch_install'] && $target(11)['reboot_job_id'] === null,
    'a tenant refusal during post-mint observation rolls the restart back');
$tick('post_mint_read');
check($jobs(11) === ['patch_install','restart'] && (int)$target(11)['reboot_job_id'] > 0
    && patch_rollout_hold_latest($p, 1)[11] === $restartWait,
    'an ordinary post-mint read failure commits the linked restart without inventing a release');
$tick();
$t = $target(14);
check($jobs(14) === ['patch_install', 'winget_install'] && $t['state'] === 'installing'
    && (int)$t['install_job_id'] > 0 && (int)$t['winget_job_id'] > (int)$t['install_job_id']
    && $t['kb_list'] === 'KB5000001' && $t['app_list'] === 'Example.App' && (int)$t['attempts'] === 1,
    'the newly online computer gets both tracks once, Windows first, inside its client window');
check($jobs(13) === ['winget_install'] && $target(13)['state'] === 'installing', 'the apps-only computer proceeds in the window');
check($jobs(11) === ['patch_install', 'restart'] && (int)$target(11)['reboot_job_id'] > 0 && $target(11)['app_list'] === '',
    'the window releases the restart without adding the skipped app to this plan');
$restartResult = patch_rollout_hold_latest($p, 1)[11];
check($restartResult['state'] === 'resumed' && $restartResult['result'] === 'restart sent', 'a linked restart ends the hold with its actual outcome');

// Deliver that exact restart with the telemetry table still missing.
require_once $root . '/lib/job_rt_claim.php';
$restartId = (int)$target(11)['reboot_job_id'];
$tokenHash = hash('sha256', 'rollout-install-fixture');
$p->exec('ALTER TABLE agents ADD auth_token_hash CHAR(64) NULL');
$p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=11')->execute([$tokenHash]);
$p->prepare("UPDATE jobs SET status='running', delivered_via='realtime', picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$restartId]);
$delivery = mp_job_rt_claim($p, ['id'=>11, 'auth_token_hash'=>$tokenHash], 1, $restartId, time());
check($delivery['reason'] === 'ok' && ($delivery['job']['id'] ?? null) === $restartId,
    'without the metrics table the tick exits zero, mints a restart, and the real claim delivers it');
$p->exec($metricsSchema);

// The three expected target failures must not halt this fixture's rollout.
$p->exec('UPDATE patch_rollouts SET max_failure_pct=100 WHERE id=1');
foreach (range(21, 30) as $id) {
    $agent->execute([$id, json_encode([...$capabilities, 'patch_scan'])]);
    $scan->execute([$id, json_encode($kbs)]);
}
$tick();
$p->exec("UPDATE jobs SET status='done', created_at=UTC_TIMESTAMP() - INTERVAL 9 HOUR, queued_at=UTC_TIMESTAMP() - INTERVAL 9 HOUR,
          picked_at=UTC_TIMESTAMP() - INTERVAL 9 HOUR, finished_at=UTC_TIMESTAMP() - INTERVAL 8 HOUR
          WHERE agent_id BETWEEN 21 AND 30 AND job_type='patch_install'");
$p->exec("UPDATE agent_patch_status SET pending_json='[]', last_scan_at=UTC_TIMESTAMP() - INTERVAL 7 HOUR, reboot_pending=1
          WHERE agent_id BETWEEN 21 AND 30");
// A possible wait for 25, 27 and 30 starts within the first 15 minutes after installation.
$p->exec("UPDATE jobs SET picked_at=UTC_TIMESTAMP() - INTERVAL 8 MINUTE, finished_at=UTC_TIMESTAMP() - INTERVAL 6 MINUTE
          WHERE agent_id IN (25,27,30) AND job_type='patch_install'");
$p->exec('UPDATE agent_patch_status SET last_scan_at=UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE agent_id IN (25,27,30)');
$tick();
$sampleTime = time();
$sample = $p->prepare('INSERT INTO agent_metrics_latest(agent_id,uptime_secs,sampled_at) VALUES(?,?,FROM_UNIXTIME(?))');
$sample->execute([21, 60, $sampleTime]);
$sample->execute([22, 60, $sampleTime]);
$sample->execute([23, 86400, $sampleTime]);           // Fresh evidence of a boot before the install.
$sample->execute([24, 86400, $sampleTime - 1800]);    // Stale evidence with no proof of a restart.
$sample->execute([25, 86400, $sampleTime - 300]);
$sample->execute([26, 6 * 3600 - 1800, $sampleTime - 1800]);  // An older sample proves a boot six hours ago.
$sample->execute([27, null, $sampleTime]);
$sample->execute([28, 60, $sampleTime]);
$sample->execute([29, 60, $sampleTime]);
$sample->execute([30, 86400, $sampleTime - 300]);
// A scan already in progress for 22 must be allowed to finish.
mp_job_insert($p, 22, null, 'patch_scan', '', ['status' => 'running']);
$historical = mp_job_insert($p, 28, null, 'patch_scan', '');
$p->prepare("UPDATE jobs SET status='error', created_at=FROM_UNIXTIME(?), finished_at=FROM_UNIXTIME(?) WHERE id=?")
    ->execute([$sampleTime - 3600, $sampleTime - 300, $historical]);
// The cron can also reuse an open scan queued before the boot.
$reused = mp_job_insert($p, 29, null, 'patch_scan', '');
$p->prepare('UPDATE jobs SET created_at=FROM_UNIXTIME(?) WHERE id=?')->execute([$sampleTime - 3600, $reused]);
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
$nullUptimeRestart = (int)$target(27)['reboot_job_id'];
check($nullUptimeRestart > 0 && $jobs(27) === ['patch_install', 'restart'], 'a fresh null uptime never delays a restart');
check($jobs(30) === ['patch_install'] && $target(30)['reboot_job_id'] === null, 'a recent stale sample waits inside the install deadline');
$t = $target(26);
check($jobs(26) === ['patch_install'] && $t['state'] === 'failed' && $t['reboot_job_id'] === null
    && $t['last_error'] === 'no patch scan received after the computer was restarted', 'no_scan_six_hours_after_boot_fails_target');

$p->exec("UPDATE jobs SET status='done', finished_at=UTC_TIMESTAMP() WHERE agent_id IN (21,22) AND job_type='patch_scan'");
$report = $p->prepare('UPDATE agent_patch_status SET last_scan_at=UTC_TIMESTAMP(), reboot_pending=? WHERE agent_id=?');
$report->execute([0, 21]);
$report->execute([1, 22]);
$p->exec('UPDATE agent_metrics_latest SET sampled_at=UTC_TIMESTAMP() - INTERVAL 901 SECOND WHERE agent_id=25');
// Age the install by one cron interval, then deliver another sample of the same age for each computer.
$p->exec("UPDATE jobs SET picked_at=picked_at - INTERVAL 15 MINUTE, finished_at=finished_at - INTERVAL 15 MINUTE
          WHERE agent_id IN (27,30) AND job_type='patch_install'");
$p->exec('UPDATE agent_metrics_latest SET sampled_at=UTC_TIMESTAMP() WHERE agent_id=27');
$p->exec('UPDATE agent_metrics_latest SET sampled_at=UTC_TIMESTAMP() - INTERVAL 300 SECOND WHERE agent_id=30');
$p->exec("UPDATE jobs SET status='error', finished_at=UTC_TIMESTAMP() WHERE agent_id=28 AND job_type='patch_scan' AND status='queued'");
$p->prepare("UPDATE jobs SET status='expired', finished_at=UTC_TIMESTAMP() WHERE id=?")->execute([$reused]);
$tick();
check($target(21)['state'] === 'verified' && $jobs(21) === ['patch_install', 'patch_scan'], 'rescan_clears_flag_target_verified');
check((int)$target(22)['reboot_job_id'] > 0 && $jobs(22) === ['patch_install', 'patch_scan', 'restart'], 'rescan_still_pending_mints_restart');
check((int)$target(25)['reboot_job_id'] > 0 && $jobs(25) === ['patch_install', 'restart'], 'recent_stale_sample_waits_then_mints: 901 seconds mints');
check((int)$target(27)['reboot_job_id'] === $nullUptimeRestart && $jobs(27) === ['patch_install', 'restart'],
    'a second fresh null uptime one cron interval later leaves exactly the original restart');
check((int)$target(30)['reboot_job_id'] > 0 && $jobs(30) === ['patch_install', 'restart'], 'another recent stale sample cannot extend the install deadline');
$tick();
foreach ([28 => ['patch_install','patch_scan','patch_scan'], 29 => ['patch_install','patch_scan']] as $id => $expectedJobs) {
    $t = $target($id);
    check($t['state'] === 'failed' && $t['last_error'] === 'patch scan after the restart did not complete'
        && $t['reboot_job_id'] === null && $t['reboot_scan_job_id'] === null && $jobs($id) === $expectedJobs,
        "a failed or expired rescan fails computer $id without requeuing it or counting an earlier boot's failure");
}
check($failedTicks === 1, 'the intentionally rejected rescan audit was the only nonzero exit outside the injected fault cases');

// One plan crosses two clients. Each blocked computer has a real approved update to install.
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_hold_fixture_client(tenant_id,id)');
$p->exec('INSERT INTO clients(id,tenant_id) VALUES(4,1),(5,1)');
mp_test_execute_sql_file($p, mp_test_migration('2026-11-19_client_autonomy.sql'));
$pauseUntil = gmdate('Y-m-d H:i:s', time() + 86400);
$p->prepare('UPDATE client_autonomy_policies SET updates_paused_at=UTC_TIMESTAMP(),updates_paused_until=?
    WHERE tenant_id=1 AND client_id=5')->execute([$pauseUntil]);
$p->exec("INSERT INTO patch_rollouts(id,tenant_id,scope_type,scope_id,ring_order,status) VALUES(2,1,'group',501,'[\"broad\"]','running')");
foreach ([41=>4, 42=>5, 43=>4] as $id => $client) {
    $p->prepare("INSERT INTO agents(id,tenant_id,client_id,group_id,os_name,agent_version,last_seen_at,capabilities_json)
        VALUES(?,1,?,501,'Windows 11','1.24.0',UTC_TIMESTAMP(),?)")->execute([$id, $client, json_encode($capabilities)]);
    $scan->execute([$id, json_encode($kbs)]);
}
$p->exec('UPDATE agents SET last_seen_at=NULL WHERE id=41');
repair_test_seed_unknown_job($p, 51000, 43, 'synthetic past delivery');
$expiry = $p->prepare('SELECT DATE_ADD(finished_at, INTERVAL ? DAY) FROM jobs WHERE id=51000');
$expiry->execute([repair_execution_hold_days()]);
$expectedHolds = [41=>['offline',null], 42=>['updates_paused',$pauseUntil], 43=>['earlier_command',$expiry->fetchColumn()]];
$events = static function () use ($p): array {
    return $p->query("SELECT tenant_id,agent_id,detail FROM audit_log WHERE action='patch_rollout_target_hold'
        AND detail LIKE 'rollout#2 %' ORDER BY agent_id,id")->fetchAll(PDO::FETCH_ASSOC);
};
$tick();
$firstHolds = $events();
check(count($firstHolds) === 3, 'exactly three computer holds recorded on the first tick');
foreach ($firstHolds as $row) {
    $id = (int)$row['agent_id'];
    $event = json_decode(substr($row['detail'], strlen('rollout#2 ')), true, 512, JSON_THROW_ON_ERROR);
    check((int)$row['tenant_id'] === 1 && $event['state'] === 'held' && [$event['reason'],$event['until']] === $expectedHolds[$id],
        "computer $id records its actual gate and UTC deadline for tenant 1");
    unset($expectedHolds[$id]);
}
check(!$expectedHolds, 'each computer has its own hold');
$tick();
check($events() === $firstHolds, 'an unchanged tick produces no additional hold events');
$p->exec('UPDATE client_autonomy_policies SET updates_paused_at=NULL,updates_paused_until=NULL WHERE tenant_id=1 AND client_id=5');
$p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND group_id=501');
$tick();
$after = $events();
check(count($after) === 5 && $jobs(43) === ['powershell'], 'the fenced computer stays held while its peers resume');
foreach ([41=>1,42=>3] as $id=>$index) {
    $event = json_decode(substr($after[$index]['detail'], strlen('rollout#2 ')), true, 512, JSON_THROW_ON_ERROR);
    check((int)$after[$index]['agent_id'] === $id && (int)$after[$index]['tenant_id'] === 1
        && $event['state'] === 'resumed' && $event['result'] === 'install started' && $jobs($id) === ['patch_install'],
        "computer $id resumes with its actual install job");
}
// A transaction-losing error must roll back the job, while an ordinary audit outage must let it proceed.
$p->exec('UPDATE jobs SET picked_at=UTC_TIMESTAMP()-INTERVAL 40 DAY, finished_at=UTC_TIMESTAMP()-INTERVAL 40 DAY WHERE id=51000');
$p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND id=43');
$p->exec("CREATE TRIGGER hold_fixture_deadlock BEFORE INSERT ON audit_log FOR EACH ROW
    BEGIN IF NEW.agent_id=43 AND NEW.action='patch_rollout_target_hold' THEN
        SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT='Synthetic serialization failure'; END IF; END");
check(denied($tick) && $jobs(43) === ['powershell'], 'serialization failure propagates and rolls back the install');
$p->exec('DROP TRIGGER hold_fixture_deadlock');
$p->exec("CREATE TRIGGER hold_fixture_outage BEFORE INSERT ON audit_log FOR EACH ROW
    BEGIN IF NEW.agent_id=43 AND NEW.action='patch_rollout_target_hold' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic audit outage'; END IF; END");
$tick();
check($jobs(43) === ['powershell','patch_install'] && $events() === $after, 'an ordinary audit failure neither blocks the install nor claims a release');
$p->exec('DROP TRIGGER hold_fixture_outage');

// Two equivalent fleets give a control for a failed history read. Each has work, an offline PC and a compliant PC.
$p->exec("UPDATE patch_rollouts SET status='halted' WHERE tenant_id=1 AND id IN (1,2)");
$caseAgent = $p->prepare("INSERT INTO agents(id,tenant_id,client_id,group_id,os_name,agent_version,last_seen_at,capabilities_json)
    VALUES(?,1,4,?,'Windows 11','1.24.0',UTC_TIMESTAMP(),?)");
foreach ([3=>51,4=>61] as $planId=>$base) {
    $p->prepare("INSERT INTO patch_rollouts(id,tenant_id,scope_type,scope_id,ring_order,status)
        VALUES(?,1,'group',?,'[\"broad\"]','running')")->execute([$planId,500 + $planId]);
    foreach (range($base, $base + 2) as $id) {
        $caseAgent->execute([$id,500 + $planId,json_encode($capabilities)]);
        $scan->execute([$id,json_encode($id === $base + 2 ? [] : $kbs)]);
        $appScan->execute([$id,'[]']);
    }
}
$p->exec('UPDATE agents SET last_seen_at=NULL WHERE id IN (52,62)');
$tick('history_read');
$decisions = $p->prepare('SELECT t.state,t.kb_list,t.app_list,t.attempts,j.job_type,j.payload,j.status
    FROM patch_rollout_targets t LEFT JOIN jobs j ON j.agent_id=t.agent_id WHERE t.rollout_id=? ORDER BY t.agent_id,j.id');
$decisions->execute([3]);
$withoutHistory = $decisions->fetchAll(PDO::FETCH_ASSOC);
$decisions->execute([4]);
check($withoutHistory === $decisions->fetchAll(PDO::FETCH_ASSOC)
    && array_column($withoutHistory,'state') === ['installing','pending','verified'] && $jobs(51) === ['patch_install'],
    'history read failure preserves the same targets, decisions and jobs as the healthy control');
$holdCount = $p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND action='patch_rollout_target_hold' AND detail LIKE ?");
$holdCount->execute(['rollout#3 %']);
check((int)$holdCount->fetchColumn() === 0 && (patch_rollout_hold_latest($p, 4)[62]['reason'] ?? null) === 'offline',
    'unavailable history writes nothing even when the equivalent control observes a new hold');

$caseAgent->execute([54,503,json_encode($capabilities)]);
$scan->execute([54,json_encode($kbs)]);
$tick('observer_refusal', 1);
check($jobs(54) === [] && (int)$p->query('SELECT COUNT(*) FROM patch_rollout_targets WHERE rollout_id=3 AND agent_id=54')->fetchColumn() === 0
    && patch_rollout_hold_latest($p, 3) === [], 'a tenant refusal from the observer fails and rolls back the rollout transaction');
$p->exec("UPDATE patch_rollout_targets SET state='failed' WHERE rollout_id=3 AND agent_id=53");
$p->exec('UPDATE patch_rollouts SET max_failure_pct=0 WHERE tenant_id=1 AND id=3');
$tick('step_refusal', 1);
check($jobs(52) === [] && $jobs(54) === ['patch_install']
    && $p->query('SELECT status FROM patch_rollouts WHERE tenant_id=1 AND id=3')->fetchColumn() === 'halted',
    'a tenant refusal in the step counts as a failure but commits the other computer and the halt verdict');
echo "Patch rollout install MySQL checks passed\n";
