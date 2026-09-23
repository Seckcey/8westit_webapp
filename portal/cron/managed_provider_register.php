<?php
declare(strict_types=1);
// Invoked on demand by the suite coordinator at
// /srv/8west/apps/milepost/current/cron/managed_provider_register.php; no independent cron schedule.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/suite_workspace_manifest.php';
require_once __DIR__ . '/../lib/suite_managed_provider.php';
try {
    [$manifest, $hash] = suite_workspace_manifest_read('milepost', $argv);
    $pdo = db();
    $q = $pdo->prepare('SELECT * FROM tenants WHERE slug = ?');
    $q->execute([$manifest['slug']]);
    $tenant = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($tenant)) throw new RuntimeException('workspace missing');
    tenant_bind((int)$tenant['id']);
    $q = tenant_prepare($pdo, 'SELECT * FROM users WHERE tenant_id = ? AND suite_subject = ?', (int)$tenant['id']);
    $q->execute([(int)$tenant['id'], $manifest['owner']['subject']]);
    $owner = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($owner)) throw new RuntimeException('owner missing');
    // Authority is carried only over the coordinator-owned local stdin transport.
    $provider = suite_managed_provider_register($pdo, $manifest, (int)$tenant['id'], (int)$owner['id']);
    
    echo json_encode(['tenant_id'=>$manifest['tenant_id'], 'manifest_sha256'=>$hash,
        'status'=>'admitted'], JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "managed provider admission refused\n"); exit(1);
}
