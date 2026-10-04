<?php
/** Invoked with a verified manifest by the suite onboarding timer, not a standalone cron:
 * php /srv/8west/apps/milepost/current/cron/suite_workspace_provision.php --apply
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/suite_workspace_manifest.php';
try {
    [$manifest, $hash, $adopt] = suite_workspace_manifest_read('milepost', $argv);
    $pdo = db();
    $pdo->beginTransaction();
    $query = $pdo->prepare('SELECT id, status FROM tenants WHERE slug = ? FOR UPDATE');
    $query->execute([$manifest['slug']]);
    $tenant = $query->fetch(PDO::FETCH_ASSOC);
    // Tenant creation stays with the existing ID -> Milepost receipt protocol.
    if (!$tenant || $tenant['status'] !== 'active') throw new RuntimeException('tenant not provisioned');
    $tenantId = (int)$tenant['id'];
    $query = tenant_query($pdo, 'SELECT tenant_id, role, is_active FROM users WHERE tenant_id = ? AND suite_subject = ? FOR UPDATE',
        [$tenantId, $manifest['owner']['subject']], $tenantId);
    $user = $query->fetch(PDO::FETCH_ASSOC);
    if ($user && ((int)$user['tenant_id'] !== (int)$tenant['id'] || $user['role'] !== 'admin' || !(int)$user['is_active'])) {
        throw new RuntimeException('existing owner is not admitted');
    }
    if (!$user) {
        $query = tenant_query($pdo, 'SELECT id FROM users WHERE email = ? AND tenant_id = ? FOR UPDATE',
            [$manifest['owner']['email'], $tenantId], $tenantId);
        if ($query->fetchColumn() !== false) throw new RuntimeException('email ownership collision');
        tenant_query($pdo, 'INSERT INTO users (tenant_id, username, password_hash, full_name, role, email, suite_subject)
            VALUES (?, ?, ?, ?, ?, ?, ?)', [
                $tenantId, 'ewid-' . $manifest['owner']['subject'], password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                mb_substr($manifest['owner']['name'], 0, 128), 'admin', $manifest['owner']['email'], $manifest['owner']['subject'],
            ], $tenantId);
    }
    $pdo->commit();
    suite_workspace_receipt($manifest, $hash, 'milepost', ['add_clients', 'install_agents', 'add_network_credentials'], (string)$tenantId);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "workspace provisioning refused\n");
    exit(1);
}
