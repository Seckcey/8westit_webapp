<?php
/**
 * Owner-run, CLI-only, READ-ONLY Stage-A pool activation preflight.
 *
 * Usage (on the named deployed environment):
 *   php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=single
 *   php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=pool
 *   php cron/tenancy_pool_preflight.php --stage=rollback-eligibility
 *
 * Owner-run only; never install this as a scheduled cron entry. On the current EC2 host invoke the
 * deployed file under /srv/8west/apps/milepost/current/cron with one of the exact argument sets above.
 *
 * Output is bounded JSON containing booleans and counts only. Exit 0 = GO for that measured stage;
 * exit 1 = NO-GO; exit 2 = invalid invocation. This command never flips config and never mutates DB.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$args = array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1);
$houseInvocation = count($args) === 2
    && $args[0] === '--stage=house-only'
    && in_array($args[1], ['--expect-mode=single', '--expect-mode=pool'], true);
$rollbackInvocation = $args === ['--stage=rollback-eligibility'];
if (!$houseInvocation && !$rollbackInvocation) {
    fwrite(STDERR, "usage: php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=single|pool | --stage=rollback-eligibility\n");
    exit(2);
}
$stage = $houseInvocation ? 'house-only' : 'rollback-eligibility';
$expectedMode = $houseInvocation ? substr($args[1], strlen('--expect-mode=')) : '';

$receipt = [
    'kind'          => 'milepost-pool-preflight-v1',
    'stage'         => $stage,
    'ok'            => false,
    'checks'        => ['preflight_executed' => false],
    'counts'        => [],
];
if ($houseInvocation) $receipt['expected_mode'] = $expectedMode;

try {
    // If the file disappears after the precheck, bootstrap must throw back into this bounded JSON
    // handler rather than executing its historical browser-facing status-0 exit.
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
    // bootstrap.php's browser-facing missing-config response historically exits 0. Guard before
    // loading it so this owner-run CLI can never turn a missing/unreadable config into a false GO.
    $configPath = dirname(__DIR__) . '/config/config.php';
    if (!is_file($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('preflight bootstrap unavailable');
    }
    require_once __DIR__ . '/../lib/tenancy_readiness.php';
    if ($houseInvocation) {
        $snapshot = mp_pool_preflight_snapshot(db());
        $decision = mp_pool_preflight_decide($snapshot, $expectedMode);
        $receipt['observed_mode'] = $snapshot['runtime_mode'];
    } else {
        // Rollback eligibility is intentionally independent of the current mode. A malformed mode
        // must not hide otherwise-safe house-only ownership evidence from the recovery operator.
        $snapshot = mp_pool_house_snapshot(db());
        $decision = mp_pool_house_decide($snapshot);
    }
    $receipt['ok'] = $decision['ok'];
    $receipt['checks'] = ['preflight_executed' => true] + $decision['checks'];
    $receipt['counts'] = $decision['counts'];
} catch (Throwable $e) {
    // Fixed outward reason only. DB/config/customer/error values stay out of logs and receipts.
    $receipt['error'] = 'preflight_unavailable';
}

echo json_encode($receipt, JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($receipt['ok'] ? 0 : 1);
