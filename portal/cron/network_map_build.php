<?php
/**
 * Rebuild every active tenant's client network maps from what Milepost already sees. Read-only
 * towards every source; it writes only network_maps and network_map_nodes, never an edit, and never
 * calls an AI provider or a device. Run every 10 minutes. A release alone does not install this cron:
 *
 * /etc/cron.d/milepost line (same user, lock and log layout as the SNMP health rollup):
 * 3,13,23,33,43,53 * * * * eightwest-milepost /usr/bin/flock -n /srv/8west/logs/milepost/.network-map-build.lock /usr/bin/php /srv/8west/apps/milepost/current/cron/network_map_build.php >> /srv/8west/logs/milepost/network-map-build.log 2>> /srv/8west/logs/milepost/php-error.log
 *
 * Output is counts only, never a client name or device detail.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('network_map_build', 600);
}

require_once __DIR__ . '/../lib/network_map_store.php';

$pdo = db();
if (!network_map_tables_present($pdo)) { echo "Network map tables are not installed.\n"; $mpHeartbeat?->finish(0); exit(0); }
$lock = $pdo->query("SELECT GET_LOCK('milepost:network-map-builder',0)");
if ((int)$lock->fetchColumn() !== 1) { echo "Network map builder already running.\n"; $mpHeartbeat?->finish(0); exit(0); }
$built = 0; $unchanged = 0; $busy = 0; $failed = 0; $deadline = microtime(true) + 240;
try {
    $run = mp_run_active_tenants($pdo, static function () use ($pdo, &$built, &$unchanged, &$busy, &$failed, $deadline): void {
        // Oldest map first, so a run that hits its time budget picks up where the last one stopped.
        $clients = tenant_query($pdo, 'SELECT c.id FROM clients c
              LEFT JOIN network_maps m ON m.tenant_id = c.tenant_id AND m.client_id = c.id
             WHERE c.tenant_id = ?
             ORDER BY m.built_at IS NOT NULL, m.built_at, c.id', [tenant_require()])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($clients as $clientId) {
            if (microtime(true) >= $deadline) return;
            try {
                $before = network_map_load($pdo, tenant_require(), (int)$clientId);
                $result = network_map_rebuild($pdo, tenant_require(), (int)$clientId);
                if ($result === null) $busy++;
                elseif (($result['saved'] ?? false) !== true
                    || ($before !== null && $result['map_version'] === $before['map_version'])) $unchanged++;
                else $built++;
            } catch (TenantScopeMissing|TenantNotScoped $e) {
                throw $e;
            } catch (Throwable $e) {
                $failed++;
            }
        }
    });
    echo 'Network maps: changed=' . $built . ' unchanged=' . $unchanged . ' busy=' . $busy . ' failed=' . $failed
        . ' failed_tenants=' . $run['failed'] . PHP_EOL;
    $mpHeartbeat?->finish($failed > 0 || $run['exit_code'] !== 0 ? 1 : 0); exit($failed > 0 || $run['exit_code'] !== 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Network map builder failed; administrator review required.\n"); $mpHeartbeat?->finish(1); exit(1);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('milepost:network-map-builder')");
}
