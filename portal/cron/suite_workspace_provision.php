<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/bootstrap.php';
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
    $query = $pdo->prepare('SELECT tenant_id, role, is_active FROM users WHERE suite_subject = ? FOR UPDATE');
    $query->execute([$manifest['owner']['subject']]);
    $user = $query->fetch(PDO::FETCH_ASSOC);
    if ($user && ((int)$user['tenant_id'] !== (int)$tenant['id'] || $user['role'] !== 'admin' || !(int)$user['is_active'])) {
        throw new RuntimeException('existing owner is not admitted');
    }
    if (!$user) {
        $query = $pdo->prepare('SELECT id FROM users WHERE email = ? AND tenant_id = ? FOR UPDATE');
        $query->execute([$manifest['owner']['email'], $tenant['id']]);
        if ($query->fetchColumn() !== false) throw new RuntimeException('email ownership collision');
        $pdo->prepare('INSERT INTO users (tenant_id, username, password_hash, full_name, role, email, suite_subject)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                $tenant['id'], 'ewid-' . $manifest['owner']['subject'], password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                mb_substr($manifest['owner']['name'], 0, 128), 'admin', $manifest['owner']['email'], $manifest['owner']['subject'],
            ]);
    }
    $pdo->commit();
    suite_workspace_receipt($manifest, $hash, 'milepost', ['add_clients', 'install_agents', 'add_network_credentials']);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "workspace provisioning refused\n");
    exit(1);
}
