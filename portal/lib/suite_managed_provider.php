<?php
/** Local coordinator admission. A receipt never substitutes for current owner authority. */
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';

const SUITE_MANAGED_PROVIDER_OWNER_ROLES = ['admin'];

function suite_managed_provider(PDO $pdo, string $slug, bool $lock = false): ?array
{
    if (in_array($slug, ['8west', 'internal'], true)) return null;
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        && !(int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='suite_managed_providers' AND type='table'")->fetchColumn()) return null;
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR SHARE' : '';
    $tenantId = tenant_require();
    try {
        $q = tenant_prepare($pdo, 'SELECT * FROM suite_managed_providers WHERE tenant_id = ? AND provider_slug = ?' . $suffix, $tenantId);
        $q->execute([$tenantId, $slug]);
    } catch (PDOException $error) {
        // A historical foundation without the additive registry admits nobody.
        // Permission, connectivity, and other failures remain visible.
        if ($error->getCode() === '42S02') return null;
        throw $error;
    }
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || $row['lease_until'] <= gmdate('Y-m-d H:i:s')) return null;
    $q = tenant_prepare($pdo, 'SELECT id, tenant_id, role, is_active, suite_subject FROM users WHERE tenant_id = ? AND id = ?' . $suffix, (int)$row['tenant_id']);
    $q->execute([(int)$row['tenant_id'], (int)$row['owner_user_id']]);
    $owner = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($owner) || (int)$owner['is_active'] !== 1
        || !in_array($owner['role'], SUITE_MANAGED_PROVIDER_OWNER_ROLES, true)
        || !suite_managed_provider_owner_matches($row, $owner)) return null;
    $q = $pdo->prepare('SELECT * FROM tenants WHERE id = ? AND slug = ?' . $suffix);
    $q->execute([(int)$row['tenant_id'], $slug]);
    $tenant = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($tenant) || (isset($tenant['status']) && $tenant['status'] !== 'active')) return null;
    if (function_exists('suite_managed_provider_entitled')
        && !suite_managed_provider_entitled($pdo, $tenant, $owner)) return null;
    return $row;
}

/** Called only by the local coordinator CLI after the workspace adapter succeeds. */
function suite_managed_provider_register(PDO $pdo, array $manifest, int $tenantId, int $ownerId): array
{
    if (in_array($manifest['slug'], ['8west', 'internal'], true)
        || ($manifest['owner']['role'] ?? '') !== 'msp_owner'
        || !in_array('milepost', $manifest['products'], true)
        || !in_array('safeharbor', $manifest['products'], true)) {
        throw new RuntimeException('managed provider admission refused');
    }
    if ($pdo->inTransaction()) throw new RuntimeException('provider registration owns transaction');
    $pdo->beginTransaction();
    try {
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $q = $pdo->prepare('SELECT id FROM tenants WHERE id = ? AND slug = ?' . $suffix);
        $q->execute([$tenantId, $manifest['slug']]);
        if ((int)$q->fetchColumn() !== $tenantId) throw new RuntimeException('provider tenant mismatch');
        $q = tenant_prepare($pdo, 'SELECT * FROM suite_managed_providers WHERE tenant_id = ?' . $suffix, $tenantId);
        $q->execute([$tenantId]);
        $old = $q->fetch(PDO::FETCH_ASSOC);
        $identity = [$tenantId, $manifest['tenant_id'], $manifest['slug'], $ownerId, $manifest['owner']['subject']];
        if ($old && [(int)$old['tenant_id'], (int)$old['issuer_tenant_id'], $old['provider_slug'],
            (int)$old['owner_user_id'], $old['owner_subject']] !== $identity) {
            throw new RuntimeException('immutable provider ownership conflict');
        }
        $until = gmdate('Y-m-d H:i:s', time() + 300);
        if ($old) {
            $q = tenant_prepare($pdo, 'UPDATE suite_managed_providers SET lease_until = ? WHERE tenant_id = ?', $tenantId);
            $q->execute([$until, $tenantId]);
        } else {
            $q = tenant_prepare($pdo, 'INSERT INTO suite_managed_providers
                (tenant_id, issuer_tenant_id, provider_slug, owner_user_id, owner_subject, lease_until)
                VALUES (?, ?, ?, ?, ?, ?)', $tenantId);
            $q->execute([...$identity, $until]);
        }
        $row = suite_managed_provider($pdo, $manifest['slug']);
        if ($row === null) throw new RuntimeException('provider owner is no longer eligible');
        $pdo->commit();
        return $row;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function suite_managed_provider_owner_matches(array $row, array $owner): bool
{
    return $owner['suite_subject'] === $row['owner_subject'];
}

/** Current provider authority plus this customer's acknowledged immutable directory/ID history. */
function suite_managed_customer(PDO $pdo, string $slug, string $customerId, bool $lock = false): ?array
{
    $provider = suite_managed_provider($pdo, $slug, $lock);
    if ($provider === null) return null;
    $tid = (int)$provider['tenant_id'];
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR SHARE' : '';
    $q = tenant_prepare($pdo, "SELECT c.id AS client_id,c.tenant_id,c.suite_customer_id,b.identity_tenant_slug
        FROM clients c JOIN managed_customer_identity_bindings b
          ON b.tenant_id=c.tenant_id AND b.suite_customer_id=c.suite_customer_id
        JOIN managed_customer_outbox d ON d.tenant_id=c.tenant_id AND d.suite_customer_id=c.suite_customer_id
          AND d.source_version=c.suite_customer_version AND d.status='active' AND d.delivered_at IS NOT NULL
        JOIN managed_customer_identity_outbox i ON i.tenant_id=c.tenant_id AND i.suite_customer_id=c.suite_customer_id
          AND i.source_version=c.suite_customer_version AND i.status='active' AND i.delivered_at IS NOT NULL
        WHERE c.tenant_id=? AND c.suite_customer_id=?" . $suffix, $tid);
    $q->execute([$tid, $customerId]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

function suite_managed_provider_enrolled(PDO $pdo, int $tenantId): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        && !(int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='suite_managed_providers' AND type='table'")->fetchColumn()) return false;
    try {
        $q = tenant_prepare($pdo, 'SELECT COUNT(*) FROM suite_managed_providers WHERE tenant_id = ?', $tenantId);
        $q->execute([$tenantId]);
    } catch (PDOException $error) {
        if ($error->getCode() === '42S02') return false;
        throw $error;
    }
    return (int)$q->fetchColumn() === 1;
}
