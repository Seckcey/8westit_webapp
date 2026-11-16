<?php
declare(strict_types=1);
// On demand, read-only: php cron/suite_link_health.php [--tenant=<provider slug>]
// Prints one JSON object per client: whether Milepost linked it end to end. It writes nothing and
// prints no email address, note or payload. There is no schedule.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/suite_link_health.php';
try {
    $only = null;
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/\A--tenant=([a-z0-9][a-z0-9-]{0,62})\z/D', $argument, $m) === 1 && $only === null) $only = $m[1];
        else throw new InvalidArgumentException('usage: suite_link_health.php [--tenant=<provider slug>]');
    }
    $pdo = db();
    $tenants = $pdo->query("SELECT id, slug FROM tenants WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tenants as $tenant) {
        if ($only !== null && $tenant['slug'] !== $only) continue;
        foreach (tenant_scope((int)$tenant['id'], static fn(): array => mp_suite_link_health($pdo, (int)$tenant['id'])) as $row) {
            echo json_encode(['provider' => $tenant['slug']] + $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'link health check refused: ' . ($error instanceof InvalidArgumentException ? $error->getMessage() : get_class($error)) . "\n");
    exit(1);
}
