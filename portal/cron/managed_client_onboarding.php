<?php
declare(strict_types=1);
// Invoked on demand by the suite coordinator at
// /srv/8west/apps/milepost/current/cron/managed_client_onboarding.php; no independent cron schedule.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/managed_customer_identity_delivery.php';
require_once __DIR__ . '/../lib/suite_workspace_manifest.php';
require_once __DIR__ . '/../lib/suite_managed_provider.php';
try {
    [$manifest, $hash] = suite_workspace_manifest_read('milepost', $argv);
    $pdo = db();
    $q = $pdo->prepare('SELECT id FROM tenants WHERE slug = ?');
    $q->execute([$manifest['slug']]);
    $tenantId = (int)$q->fetchColumn();
    tenant_bind($tenantId);
    $provider = suite_managed_provider($pdo, $manifest['slug']);
    if ($provider === null || (int)$provider['issuer_tenant_id'] !== $manifest['tenant_id']
        || $provider['owner_subject'] !== $manifest['owner']['subject']) throw new RuntimeException('provider unavailable');
    $tenantId = (int)$provider['tenant_id'];
    $result = tenant_scope($tenantId, static function () use ($pdo, $tenantId): array {
        $directory = mp_managed_customer_dispatch_due($pdo, 100);
        $identity = mp_managed_customer_identity_dispatch_due(mp_managed_customer_identity_dispatch_database(), 100);
        $q = tenant_query($pdo, 'SELECT b.suite_customer_id AS customer_id,
                MAX(o.source_version) AS source_version
            FROM managed_customer_identity_bindings b JOIN managed_customer_identity_outbox o
              ON o.tenant_id=b.tenant_id AND o.suite_customer_id=b.suite_customer_id
            WHERE b.tenant_id=? AND o.tenant_id=? GROUP BY b.suite_customer_id
            ORDER BY b.suite_customer_id', [$tenantId,$tenantId], $tenantId);
        $clients = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $clients[] = ['customer_id'=>$row['customer_id'],'source_version'=>(int)$row['source_version']];
        }
        return ['clients'=>$clients,'failed'=>$directory['failed']+$identity['failed']];
    });
    echo json_encode(['tenant_id'=>$manifest['tenant_id'],'manifest_sha256'=>$hash,
        'status'=>$result['failed'] ? 'failed' : ($result['clients'] === [] ? 'waiting_for_input' : 'provisioning'),
        'clients'=>$result['clients']],JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) { fwrite(STDERR,"managed client dispatch refused\n"); exit(1); }
