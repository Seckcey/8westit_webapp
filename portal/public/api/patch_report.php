<?php
/**
 * POST /api/patch_report.php   (Authorization: Bearer <token>)
 * Agent uploads a Windows Update scan result (pending updates + reboot-pending). Stored as one
 * current row per agent in agent_patch_status. Mirrors api/inventory.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';     // require_agent() lives here
require_once __DIR__ . '/../../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../../lib/patch.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);

$agent = require_agent();
// The tenant derives from the AUTHENTICATED device — never from anything in the request body.
// Placed before any early return so every scoped read below this line is in scope.
tenant_bind(tenant_of_agent($agent));

// When patch management is off, accept the request but ignore it (so an agent that scans anyway
// doesn't error-loop); the agent is told via the heartbeat whether to scan at all.
if (!patch_enabled()) json_out(['ok' => true, 'disabled' => true]);

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 2_000_000) json_err('Payload too large', 413);
$data = json_decode($raw, true);
if (!is_array($data)) json_err('Invalid JSON');

try {
    patch_upsert_status((int)$agent['id'], $data);
} catch (Throwable $e) {
    error_log('patch_report: ' . $e->getMessage());
    json_err('Store failed', 500);
}

try {
    require_once __DIR__ . '/../../lib/alerts.php';
    if (alerts_enabled()) {
        // A newer scan may already have committed. Evaluate the latest report under the same
        // tenant lock the writer uses, so an older request cannot reopen a cleared alert.
        mp_active_tenant_write(db(), tenant_require(), static function (PDO $pdo) use ($agent): void {
            $id = (int)$agent['id'];
            $status = patch_status($id);
            if ($status === null) throw new RuntimeException('Patch status unavailable');
            $now = time();
            $samples = [];
            foreach (patch_age_metrics($status, $now) as $key => $value) $samples[] = [$key, '', $value];
            $failed = patch_failed_install_metric($pdo, $id, $status['pending_json'], $now);
            if ($failed !== null) $samples[] = ['win_patch_install_failed', '', $failed];
            alerts_evaluate($pdo, $id, $samples, gmdate('Y-m-d H:i:s', $now));
        });
    }
} catch (Throwable $e) {
    error_log('patch_report: alert evaluation unavailable');
}

json_out(['ok' => true]);
