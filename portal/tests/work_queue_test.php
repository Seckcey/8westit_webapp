<?php
/**
 * Phase 5.1 — Technician Work Queue: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/work_queue_test.php
 *
 * It builds a unique private tree beneath the OS temp dir, copies the ACTUAL current work_queue.php into it,
 * and requires the COPY. work_queue_snapshot() / mp_work_item_rank() are PURE (no db()/cfg()/network/fs), so
 * a clean pass is itself evidence the snapshot never reaches a database. (work_queue_recent_failed_jobs() is
 * the one DB reader and is deliberately NOT called here.) The tree is torn down on shutdown; it never touches
 * the checkout's real portal/config/config.php.
 *
 * Load-bearing proofs: (a) priority ordering + honest empty/truncation; (b) no device/job secret (RustDesk
 * id, payload, output, IP) ever leaks into the snapshot.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p51-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true) || !@mkdir($root . '/portal/lib', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['activity_events.php', 'operator_language.php', 'work_queue.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
require_once $root . '/portal/lib/activity_events.php';   // R2: the queue delegates to the shared event vocabulary
require_once $root . '/portal/lib/work_queue.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$SENTINEL = 'FAKE_SECRET_MUST_NOT_LEAK';

/* Fixtures. Agent rows carry HOSTILE fields (rustdesk_id/rustdesk_pass/auth_token_hash) that must never leak. */
$agents = [
    ['id' => 1, 'hostname' => 'WKS-01', 'display_name' => 'Reception PC', 'client_name' => 'Acme', '_online' => true,
     'last_seen_at' => '2026-07-17 10:00:00', 'rustdesk_id' => $SENTINEL, 'rustdesk_pass' => $SENTINEL, 'auth_token_hash' => $SENTINEL],
    ['id' => 2, 'hostname' => 'WKS-02', 'display_name' => '', 'client_name' => 'Acme', '_online' => false,
     'last_seen_at' => '2026-07-16 09:00:00', 'rustdesk_id' => $SENTINEL],
    ['id' => 3, 'hostname' => 'SRV-01', 'display_name' => 'File Server', 'client_name' => 'Beta', '_online' => true,
     'last_seen_at' => '2026-07-17 11:00:00', 'rustdesk_id' => ''],
];
$alerts = [
    ['agent_id' => 1, 'severity' => 'critical', 'status' => 'open', 'rule_key' => 'disk_pct:C:', 'message' => 'Disk almost full', 'opened_at' => '2026-07-17 09:30:00'],
    ['agent_id' => 3, 'severity' => 'warning', 'status' => 'acked', 'rule_key' => 'cpu', 'message' => 'High CPU', 'opened_at' => '2026-07-17 08:00:00'],
    ['agent_id' => 2, 'severity' => 'info', 'status' => 'resolved', 'rule_key' => 'x', 'message' => 'resolved one', 'opened_at' => '2026-07-15 00:00:00'],
];
$patchFleet = [
    1 => ['pending_count' => 5, 'critical_count' => 2, 'reboot_pending' => 0, 'last_scan_at' => '2026-07-17 07:00:00'],
    3 => ['pending_count' => 3, 'critical_count' => 0, 'reboot_pending' => 0, 'last_scan_at' => '2026-07-17 06:00:00'],
    99 => ['pending_count' => 9, 'critical_count' => 9, 'reboot_pending' => 1, 'last_scan_at' => '2026-07-17 05:00:00'], // archived/unknown → skipped
];
$failedJobs = [
    ['id' => 500, 'agent_id' => 3, 'job_type' => 'powershell', 'status' => 'error', 'created_at' => '2026-07-17 10:30:00', 'finished_at' => '2026-07-17 10:31:00',
     'hostname' => 'SRV-01', 'output' => $SENTINEL, 'payload' => $SENTINEL],
    ['id' => 501, 'agent_id' => 1, 'job_type' => 'patch_install', 'status' => 'expired', 'created_at' => '2026-07-17 09:00:00', 'finished_at' => '',
     'hostname' => 'WKS-01', 'output' => $SENTINEL],
];

$now = strtotime('2026-07-17 12:00:00 UTC');
$snap = work_queue_snapshot($alerts, $patchFleet, $agents, $failedJobs, true, 250, $now);
$blob = json_encode($snap);

/* ── 1. Aggregation + normalization. ──────────────────────────────────────────────────────────────── */
t('phase 5.1', $snap['phase'] === '5.1');
t('not empty', $snap['empty'] === false);
// 2 active alerts (resolved skipped) + 1 offline + 2 patch (agent 99 skipped) + 2 jobs = 7
t('totals: 2 alerts, 1 offline, 2 patches, 2 jobs', $snap['totals']['alerts'] === 2
    && $snap['totals']['offline'] === 1 && $snap['totals']['patches'] === 2 && $snap['totals']['jobs'] === 2);
t('totals.items = 7', $snap['totals']['items'] === 7);
t('resolved alert is skipped', strpos($blob, 'resolved one') === false);
t('unknown/archived patch agent (99) is skipped', (static function () use ($snap): bool {
    foreach ($snap['items'] as $it) { if ($it['kind'] === 'patch' && $it['agent_id'] === 99) return false; }
    return true;
})());

/* ── 2. Priority ordering: critical alert first; a failed job outranks a warning alert. ───────────── */
$first = $snap['items'][0];
t('highest-priority item is the critical alert', $first['kind'] === 'alert' && $first['severity'] === 'critical');
t('critical alert rank 100', mp_work_item_rank('alert', 'critical') === 100);
t('failed job rank (70) beats warning alert (60)', mp_work_item_rank('job', 'error') > mp_work_item_rank('alert', 'warning'));
t('current critical updates outrank failed commands', mp_work_item_rank('patch', 'critical') > mp_work_item_rank('job', 'error'));
t('offline rank 50', mp_work_item_rank('offline', 'warning') === 50);
// Sorted descending by rank.
$ranks = array_map(static fn ($x) => $x['rank'], $snap['items']);
$sorted = $ranks; rsort($sorted);
t('items are sorted by descending priority', $ranks === $sorted);

/* ── 3. Deep links use existing routes. ──────────────────────────────────────────────────────────── */
$byKind = [];
foreach ($snap['items'] as $it) { $byKind[$it['kind']][] = $it; }
t('alert links to the device page', strpos($byKind['alert'][0]['href'], 'agent.php?id=') === 0);
t('patch links to the device software tab', (static function () use ($byKind): bool {
    foreach ($byKind['patch'] as $it) { if (strpos($it['href'], 'agent.php?id=') !== 0 || strpos($it['href'], '&tab=software') === false) return false; }
    return true;
})());
t('offline links to the device page', strpos($byKind['offline'][0]['href'], 'agent.php?id=') === 0);
t('device display_name preferred, hostname fallback', (static function () use ($snap): bool {
    $names = [];
    foreach ($snap['items'] as $it) { $names[$it['agent_id']] = $it['device']; }
    return ($names[1] ?? '') === 'Reception PC' && ($names[2] ?? '') === 'WKS-02';   // #2 has blank display_name
})());

/* ── 4. Offline detection follows the injected _online flag. ──────────────────────────────────────── */
t('offline item is the not-online agent (#2)', $byKind['offline'][0]['agent_id'] === 2);
t('online agents are not listed offline', count($byKind['offline']) === 1);

/* ── 5. THE SAFETY PROOF: no RustDesk id / job output / payload / token leaks. ─────────────────────── */
t('SAFETY — no device/job secret sentinel leaks into the snapshot', strpos($blob, $SENTINEL) === false);
t('no hostile keys (rustdesk_id/output/payload/auth_token_hash) leak', strpos($blob, 'rustdesk') === false
    && strpos($blob, 'output') === false && strpos($blob, '"payload"') === false && strpos($blob, 'auth_token') === false);

/* ── 6. Honest empty + patch-off + truncation. ───────────────────────────────────────────────────── */
$empty = work_queue_snapshot([], [], [], [], true);
t('empty inputs => empty flag true, zero items', $empty['empty'] === true && $empty['totals']['items'] === 0);
$patchOff = work_queue_snapshot($alerts, $patchFleet, $agents, $failedJobs, false);
t('patch_on=false => no patch items and patch_on flag false', $patchOff['totals']['patches'] === 0 && $patchOff['patch_on'] === false);
// Truncation: build many offline agents.
$many = [];
for ($i = 1; $i <= 300; $i++) { $many[] = ['id' => $i, 'hostname' => 'H' . $i, 'display_name' => '', 'client_name' => 'C', '_online' => false, 'last_seen_at' => '2026-07-17 00:00:00']; }
$trunc = work_queue_snapshot([], [], $many, [], false, 250);
t('over-cap => truncated flag, cap honored, honest total', $trunc['truncated'] === true
    && count($trunc['items']) === 250 && $trunc['total_before_cap'] === 300);

/* ── 7. Severity + status vocab stays whitelisted (a bad value never surfaces raw). ───────────────── */
$weird = work_queue_snapshot([
    ['agent_id' => 1, 'severity' => 'apocalyptic', 'status' => 'weird', 'rule_key' => 'r', 'message' => 'm', 'opened_at' => '2026-07-17 00:00:00'],
], [], $agents, [], false);
t('unknown severity normalized to warning', $weird['items'][0]['severity'] === 'warning');
t('unknown alert status normalized to open', $weird['items'][0]['status_label'] === 'open');
t('raw bad severity never surfaces', strpos(json_encode($weird), 'apocalyptic') === false);

/* ── Freshness: past command outcomes are not unresolved incidents. ─────────────────────────────── */
$atAge = static fn (int $age): string => gmdate('Y-m-d H:i:s', $now - $age);
$historyFixture = [
    ['id' => 601, 'agent_id' => 1, 'job_type' => 'patch_scan', 'status' => 'error', 'finished_at' => $atAge(33 * 86400), 'payload' => $SENTINEL],
    ['id' => 602, 'agent_id' => 1, 'job_type' => 'patch_scan', 'status' => 'expired', 'finished_at' => $atAge(7 * 86400)],
    ['id' => 603, 'agent_id' => 1, 'job_type' => 'cmd', 'status' => 'error', 'finished_at' => ''],
    ['id' => 604, 'agent_id' => 1, 'job_type' => 'cmd', 'status' => 'error', 'finished_at' => $atAge(-3600)],
    ['id' => 605, 'agent_id' => 1, 'job_type' => 'cmd', 'status' => 'error', 'finished_at' => '2026-02-31 10:00:00'],
];
$oldAlert = [['agent_id' => 1, 'severity' => 'critical', 'status' => 'acked', 'rule_key' => 'svc_running:wuauserv',
    'message' => 'Service wuauserv 0 (≤ 1)', 'opened_at' => $atAge(34 * 86400)]];
$aged = work_queue_snapshot($oldAlert, $patchFleet, $agents, $historyFixture, true, 250, $now);
t('33-day command failure is preserved only in older history', count($aged['history_items']) === 1
    && $aged['history_items'][0]['technical_detail'] === 'Command #601 · error'
    && $aged['totals']['jobs'] === 4);
t('exact seven-day boundary remains current', count(array_filter($aged['items'], static fn ($it) => $it['technical_detail'] === 'Command #602 · expired')) === 1);
t('old unresolved critical alert remains the first current item', $aged['items'][0]['kind'] === 'alert'
    && $aged['items'][0]['status_label'] === 'acked' && $aged['items'][0]['age_seconds'] === 34 * 86400);
t('history has explicit age and review link', $aged['history_items'][0]['age_label'] === '33 days ago'
    && $aged['history_items'][0]['href'] === 'agent.php?id=1&tab=console'
    && $aged['history_items'][0]['review_label'] === 'Review command');
t('missing, future and invalid timestamps stay unknown', mp_operator_age('', $now)['seconds'] === null
    && mp_operator_age($atAge(-3600), $now)['seconds'] === null
    && mp_operator_age('2026-02-31 10:00:00', $now)['seconds'] === null);
t('history must not leak a command payload', strpos(json_encode($aged), $SENTINEL) === false);
$historyOnly = work_queue_snapshot([], [], [['id' => 1, 'hostname' => 'PC', '_online' => true]], [$historyFixture[0]], false, 250, $now);
t('history-only snapshot has honest empty current work and retained history', $historyOnly['empty'] === true
    && $historyOnly['totals']['items'] === 0 && $historyOnly['history_totals']['items'] === 1);
t('service copy is cautious and original evidence preserved', $aged['items'][0]['title'] === 'Windows Update needs a check'
    && str_contains($aged['items'][0]['detail'], 'Some services pause when idle')
    && str_contains($aged['items'][0]['technical_detail'], 'Service wuauserv 0 (≤ 1)'));
$bits = mp_operator_alert_language(['metric_key' => 'svc_running', 'instance' => 'BITS', 'message' => 'Service BITS 0 (≤ 1)']);
t('BITS uses its recognizable purpose with original reading available', $bits['title'] === 'Windows background download service needs a check'
    && str_contains($bits['technical_detail'], 'Service BITS'));
$custom = mp_operator_alert_language(['rule_key' => 'custom_backup_age_hours', 'message' => 'Backup age 30 hours']);
t('unrecognized/custom alerts retain their original title rather than invented diagnosis', $custom['title'] === 'Backup age 30 hours');
$storage = mp_operator_alert_language(['metric_key' => 'disk_free_pct', 'rule_key' => 'disk.low', 'instance' => 'C:', 'message' => 'Disk C: 6% free (<10%)']);
t('storage presentation follows the metric even when the rule uses a custom name', $storage['title'] === 'Storage space needs a check (C:)'
    && str_contains($storage['technical_detail'], 'Disk C: 6% free (<10%)'));

/* ── 8. R2: the queue's source semantics ARE the shared event vocabulary. ──────────────────────────── */
t('R2: severity decision IS the shared event whitelist', mp_event_alert_sev('apocalyptic') === $weird['items'][0]['severity']
    && mp_event_from_alert(['severity' => 'apocalyptic', 'status' => 'open'])['severity'] === 'warning');
t('R2: status vocabularies are the shared taxonomy consts', MP_EVENT_ALERT_STATUS === ['open', 'acked', 'resolved']
    && MP_EVENT_JOB_FAILED === ['error', 'expired']);

// A fresh page request must load its own readiness dependency. Warm driver tests
// already include ai.php and cannot detect a false "waiting for AI setup" banner.
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($portalDir . '/lib', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'php') continue;
    $target = $root . '/portal/lib/' . substr($file->getPathname(), strlen($portalDir . '/lib/'));
    if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
    copy($file->getPathname(), $target);
}
mkdir($root . '/portal/config', 0700, true);
mkdir($root . '/portal/public', 0700, true);
file_put_contents($root . '/portal/config/config.php', '<?php return ["ai"=>["enabled"=>false]];');
$page = file_get_contents($portalDir . '/public/work_queue.php');
$boundary = strpos($page, 'enforce_https();');
t('cold page probe finds the request boundary before authentication or database reads', $boundary !== false);
if ($boundary !== false) {
    $probe = $root . '/portal/public/work_queue_bootstrap.php';
    file_put_contents($probe, substr($page, 0, $boundary) . <<<'PHP'
$loaded = function_exists('ai_tenant_readiness');
echo json_encode(['loaded'=>$loaded,'readiness'=>$loaded ? ai_tenant_readiness(1) : null]);
PHP);
    $output = []; $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1', $output, $code);
    $cold = json_decode(implode("\n", $output), true);
    echo 'COLD_WORK_QUEUE ' . json_encode(['exit'=>$code,'result'=>$cold]) . "\n";
    t('cold Work Queue page loads the real AI readiness helper without the diagnostic driver', $code === 0 && ($cold['loaded'] ?? false) === true);
    t('cold readiness still reports actually disabled AI as not ready', ($cold['readiness']['ready'] ?? null) === false);
}

echo "\n";
if ($FAIL > 0) { echo "PHASE 5.1 WORK QUEUE TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 5.1 WORK QUEUE TESTS PASSED: all $PASS checks passed.\n";
exit(0);
