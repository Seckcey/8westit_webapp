<?php
declare(strict_types=1);
// Invoked on demand by the suite coordinator at
// /srv/8west/apps/milepost/current/cron/suite_integration_inspect.php; no independent cron schedule.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/bootstrap.php';
require_once __DIR__.'/../lib/suite_workspace_manifest.php';
require_once __DIR__.'/../lib/suite_managed_provider.php';
try {
    [$manifest,$hash] = suite_workspace_manifest_read('milepost',$argv);
    $pdo=db();
    $q=$pdo->prepare('SELECT id FROM tenants WHERE slug=?'); $q->execute([$manifest['slug']]);
    $tenantId=(int)$q->fetchColumn(); tenant_bind($tenantId);
    $provider=suite_managed_provider($pdo,$manifest['slug']);
    if ($provider===null || (int)$provider['issuer_tenant_id']!==$manifest['tenant_id']
        || $provider['owner_subject']!==$manifest['owner']['subject']) throw new RuntimeException('Owner unavailable.');
    $q=tenant_query($pdo, 'SELECT o.suite_customer_id,o.source_version,o.status,o.payload_json
        FROM managed_customer_identity_outbox o
        WHERE o.tenant_id=? AND o.source_version=(SELECT MAX(n.source_version)
            FROM managed_customer_identity_outbox n WHERE n.tenant_id=? AND n.suite_customer_id=o.suite_customer_id)
        ORDER BY o.suite_customer_id', [$tenantId,$tenantId], $tenantId);
    $clients=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $payload=json_decode($row['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $clients[]=['customer_id'=>$row['suite_customer_id'],'source_version'=>(int)$row['source_version'],
            'status'=>$row['status'],'name'=>$payload['display_name'],'identity_slug'=>$payload['identity_tenant_slug']];
    }
    echo json_encode(['tenant_id'=>$manifest['tenant_id'],'manifest_sha256'=>$hash,
        'local_id'=>$tenantId,'clients'=>$clients],JSON_THROW_ON_ERROR)."\n";
} catch(Throwable) { fwrite(STDERR,"integration inspection refused\n"); exit(1); }
