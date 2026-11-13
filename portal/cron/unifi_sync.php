<?php
/**
 * Run once a minute. A release alone does not install this cron or connect a customer.
 * /etc/cron.d example:
 * * * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/unifi_sync.php 2>&1 | /usr/bin/logger -t milepost-unifi
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/unifi_store.php';
require_once __DIR__ . '/../lib/unifi_account_store.php';
$config = unifi_config();
if (($config['enabled'] ?? false) !== true) { echo "UniFi reader disabled.\n"; exit(0); }
if (!unifi_ready($config)) { fwrite(STDERR, "UniFi credential store unavailable.\n"); exit(1); }
$pdo = db();
$lock = $pdo->query("SELECT GET_LOCK('milepost:unifi-network-reader',0)");
if ((int)$lock->fetchColumn() !== 1) { echo "UniFi reader already running.\n"; exit(0); }
$checked = 0; $failed = 0; $requests = 0; $deadline = microtime(true) + 45;
try {
    $run = mp_run_active_tenants($pdo, static function () use ($pdo, $config, &$checked, &$failed, &$requests, $deadline): void {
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
        foreach ($rows as $row) {
            // Reserve the maximum 45 requests one complete supported site can need: 13 inventory pages
            // plus one uplink read for each of up to MP_UNIFI_UPLINK_MAX_DEVICES devices.
            if ($requests > 80 - 13 - MP_UNIFI_UPLINK_MAX_DEVICES || microtime(true) >= $deadline) break;
            $reader = static function (string $path, int $offset) use ($row, $config, &$requests, $deadline): array {
                if (++$requests > 80 || microtime(true) >= $deadline) throw new UnifiReadError('reader_budget');
                $key = unifi_open($row, $config);
                try { return unifi_http_get($row['console_id'], $key, $path, $offset); }
                finally { if (function_exists('sodium_memzero')) sodium_memzero($key); }
            };
            $checked++; if (!unifi_sync_one($pdo, $row, $config, $reader)) $failed++;
        }
    });
    echo 'UniFi reads: checked=' . $checked . ' failed=' . $failed . ' failed_tenants=' . $run['failed'] . PHP_EOL;
    exit($failed > 0 || $run['exit_code'] !== 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "UniFi reader failed; administrator review required.\n"); exit(1);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('milepost:unifi-network-reader')");
}
