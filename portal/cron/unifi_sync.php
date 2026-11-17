<?php
/**
 * Run once a minute. A release alone does not install this cron or connect a customer.
 * /etc/cron.d example:
 * * * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/unifi_sync.php 2>&1 | /usr/bin/logger -t milepost-unifi
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('unifi_sync', 60);
}

require_once __DIR__ . '/../lib/unifi_store.php';
require_once __DIR__ . '/../lib/unifi_account_store.php';
$config = unifi_config();
if (($config['enabled'] ?? false) !== true) { echo "UniFi reader disabled.\n"; $mpHeartbeat?->finish(0); exit(0); }
if (!unifi_ready($config)) { fwrite(STDERR, "UniFi credential store unavailable.\n"); $mpHeartbeat?->finish(1); exit(1); }
$pdo = db();
$lock = $pdo->query("SELECT GET_LOCK('milepost:unifi-network-reader',0)");
if ((int)$lock->fetchColumn() !== 1) { echo "UniFi reader already running.\n"; $mpHeartbeat?->finish(0); exit(0); }
// Device-detail reads (one per device, for its uplink) have their own budget, so the inventory budget
// still reaches three sites per run. A site whose uplink reads run out keeps its last complete uplink
// set (unifi_snapshot_keep_uplinks) and tries again on its next refresh.
const MP_UNIFI_UPLINK_RUN_BUDGET = 64;
// Network reads (a site's network list and one details read per network, at most hourly per site)
// have a budget of their own too, so they never take what the inventory or the uplinks need. A site
// whose network reads run out keeps its last complete network list and tries again next refresh.
const MP_UNIFI_NETWORK_RUN_BUDGET = 40;
// Network reads also stop while fewer than this many seconds of the run remain: each read may take up
// to 20 s, and the later sites' inventory must still fit. A stopped read retries at the next refresh.
const MP_UNIFI_NETWORK_RESERVE_SEC = 20;
$checked = 0; $failed = 0; $requests = 0; $detailReads = 0; $networkReads = 0; $deadline = microtime(true) + 45;
try {
    $run = mp_run_active_tenants($pdo, static function () use ($pdo, $config, &$checked, &$failed, &$requests, &$detailReads, &$networkReads, $deadline): void {
        // The account-wide Site Manager snapshot is separate from each client's detailed
        // Network inventory. A failed read retains the previous complete snapshot.
        try {
            $account = tenant_query($pdo, 'SELECT tenant_id FROM unifi_accounts WHERE tenant_id=?
                AND (last_attempt_at IS NULL OR last_attempt_at<=UTC_TIMESTAMP()-INTERVAL 5 MINUTE)',
                [tenant_require()])->fetch();
            if ($account && $requests <= 50 && microtime(true) < $deadline) {
                $checked++;
                try {
                    unifi_account_refresh($pdo, $config, static function (string $cursor, string $key) use (&$requests, $deadline): array {
                        if (++$requests > 80 || microtime(true) >= $deadline) throw new UnifiReadError('reader_budget');
                        return unifi_account_http_get($key, $cursor);
                    });
                } catch (UnifiReadError $e) { $failed++; }
            }
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
        }
        $rows = tenant_query($pdo, 'SELECT * FROM unifi_connections WHERE tenant_id=? AND is_enabled=1
            AND (next_sync_at IS NULL OR next_sync_at<=UTC_TIMESTAMP()) ORDER BY next_sync_at,id LIMIT 3',
            [tenant_require()])->fetchAll();
        // The due sites are still chosen oldest-due first, but which of them goes first rotates every
        // minute, so no site always gets only what is left of the device-detail budget.
        $first = $rows === [] ? 0 : intdiv(time(), 60) % count($rows);
        $rows = array_merge(array_slice($rows, $first), array_slice($rows, 0, $first));
        foreach ($rows as $row) {
            // Reserve the maximum 13 inventory pages one complete supported site needs.
            if ($requests > 60 || microtime(true) >= $deadline) break;
            $reader = static function (string $path, int $offset) use ($row, $config, &$requests, &$detailReads, &$networkReads, $deadline): array {
                if (microtime(true) >= $deadline) throw new UnifiReadError('reader_budget');
                $detail = preg_match('~/devices/[0-9a-fA-F-]{36}$~D', $path) === 1;
                if (preg_match('~/networks(?:/[0-9a-fA-F-]{36})?$~D', $path) === 1) {
                    if (++$networkReads > MP_UNIFI_NETWORK_RUN_BUDGET || microtime(true) >= $deadline - MP_UNIFI_NETWORK_RESERVE_SEC) throw new UnifiReadError('reader_budget');
                } elseif ($detail ? ++$detailReads > MP_UNIFI_UPLINK_RUN_BUDGET : ++$requests > 80) throw new UnifiReadError('reader_budget');
                $key = unifi_open($row, $config);
                try { return unifi_http_get($row['console_id'], $key, $path, $offset); }
                finally { if (function_exists('sodium_memzero')) sodium_memzero($key); }
            };
            $checked++; if (!unifi_sync_one($pdo, $row, $config, $reader)) $failed++;
        }
    });
    echo 'UniFi reads: checked=' . $checked . ' failed=' . $failed . ' failed_tenants=' . $run['failed'] . PHP_EOL;
    $mpHeartbeat?->finish($failed > 0 || $run['exit_code'] !== 0 ? 1 : 0); exit($failed > 0 || $run['exit_code'] !== 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "UniFi reader failed; administrator review required.\n"); $mpHeartbeat?->finish(1); exit(1);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('milepost:unifi-network-reader')");
}
