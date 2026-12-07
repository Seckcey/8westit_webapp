<?php
/** On-demand operator CLI. Planning performs only GETs and reports one action per client. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/bitdefender_auto_provision.php';
$options = mp_bd_auto_backfill_options(array_slice($argv, 1));
if ($options === null) {
    fwrite(STDERR, "Usage: php bitdefender_backfill.php --tenant=SLUG [--plan | --apply --admin-user-id=N]\n");
    exit(2);
}
try {
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
    require_once __DIR__ . '/../lib/managed_customer.php';
    $pdo = db();
    $raw = cfg('security_gateway', []);
    $config = is_array($raw) ? mp_bd_provision_config($raw) : null;
    $slug = $options['slug'];
    if ($config === null || !mp_security_gateway_tenant_allowed($slug, $config)) {
        fwrite(STDERR, "Provisioning configuration or tenant allowlist unavailable.\n"); exit(1);
    }
    $lookup = $pdo->prepare("SELECT id FROM tenants WHERE BINARY slug = ? AND status = 'active'");
    $lookup->execute([$slug]);
    $tenantId = (int)$lookup->fetchColumn();
    if ($tenantId <= 0) { fwrite(STDERR, "Active tenant unavailable.\n"); exit(1); }
    $result = tenant_scope($tenantId, static function () use ($pdo, $slug, $raw, $options): array {
        return $options['apply'] ? mp_bd_auto_apply($pdo, $slug, $raw, $options['admin'])
            : ['plan' => mp_bd_auto_plan($pdo, $slug, $raw)];
    });
    foreach ($result['plan'] as $row) {
        fwrite(STDOUT, $row['id'] . "\t" . $row['name'] . "\t" . $row['action'] . PHP_EOL);
    }
    if (isset($result['counts'])) {
        $counts = $result['counts'];
        fwrite(STDOUT, 'Processed ' . $counts['processed'] . ', ready ' . $counts['done'] . ', need an administrator ' . $counts['needs_admin'] . PHP_EOL);
    }
} catch (Throwable) {
    fwrite(STDERR, "Backfill could not finish. Check the two switches, tenant administrator, database and gateway access.\n");
    exit(1);
}
