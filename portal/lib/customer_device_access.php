<?php
/** Employee entitlement stays separate from customer membership and enrollment. */
declare(strict_types=1);

const MP_CP_OPERATE_ROLES = ['client_owner', 'client_admin', 'client_staff'];
const MP_DA_LINK_TTL = 172800;

function mp_da_manager(array $scope): bool
{ return in_array($scope['role'] ?? '', ['client_owner', 'client_admin'], true); }

/** Owners, admins and staff use every computer of their own company (Frank, 2026-11-15). A viewer
 * still sees only the computers an owner or admin invited them to. Only managers handle invites. */
function mp_da_all_devices(array $scope): bool
{ return in_array($scope['role'] ?? '', MP_CP_OPERATE_ROLES, true); }

function mp_da_principal_tenant(array $scope): string
{ return (string)($scope['access']['identity_tenant_slug'] ?? $scope['identity_tenant_slug']); }

/** SQL is composed only from fixed code and a validated alias; values stay bound. */
function mp_da_filter(array $scope, string $alias = 'a'): array
{
    if (!preg_match('/\A[a-z]+\z/D', $alias)) throw new InvalidArgumentException('Invalid device alias');
    if (mp_da_all_devices($scope)) return ['sql' => '1=1', 'params' => []];
    return ['sql' => "EXISTS (SELECT 1 FROM customer_device_access da
        WHERE da.tenant_id={$alias}.tenant_id AND da.client_id={$alias}.client_id AND da.agent_id={$alias}.id
          AND da.customer_id=? AND da.identity_tenant_slug=? AND da.recipient_subject=?
          AND da.recipient_identity_tenant_slug=? AND da.accepted_at IS NOT NULL AND da.revoked_at IS NULL)",
        'params' => [$scope['customer_id'], $scope['identity_tenant_slug'], $scope['subject'], mp_da_principal_tenant($scope)]];
}

/** Rechecked on direct access and execution delivery, not just the device picker. */
function mp_da_require(PDO $pdo, array $scope, int $agentId, bool $lock = false): void
{
    if (mp_da_all_devices($scope)) return;
    if (($scope['role'] ?? '') !== 'client_viewer') throw new CustomerPortalRefused('device_unavailable', 404);
    $q = tenant_prepare($pdo, 'SELECT reference FROM customer_device_access
        WHERE tenant_id=? AND client_id=? AND customer_id=? AND agent_id=? AND identity_tenant_slug=?
          AND recipient_subject=? AND recipient_identity_tenant_slug=? AND accepted_at IS NOT NULL AND revoked_at IS NULL
        ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), $scope['tenant_id']);
    $q->execute([$scope['tenant_id'], $scope['client_id'], $scope['customer_id'], $agentId,
        $scope['identity_tenant_slug'], $scope['subject'], mp_da_principal_tenant($scope)]);
    if ($q->fetchColumn() === false) throw new CustomerPortalRefused('device_unavailable', 404);
}

function mp_da_state(array $row, int $now): string
{
    if ($row['revoked_at'] !== null) return 'revoked';
    if ($row['accepted_at'] !== null) return 'active';
    return $row['expires_at'] > gmdate('Y-m-d H:i:s', $now) ? 'pending' : 'expired';
}

function mp_da_projection(array $row, int $now): array
{
    return ['reference' => $row['reference'], 'state' => mp_da_state($row, $now),
        'employee' => $row['recipient_name'], 'created_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($row['created_at'] . ' UTC')),
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($row['expires_at'] . ' UTC'))];
}

/** Existing customer binding + device ownership are re-proved under their locks. */
function mp_da_dispatch(PDO $pdo, array $config, array $scope, string $action, array $input, int $now): array
{
    if ($action !== 'device_access_redeem' && !mp_da_manager($scope)) throw new CustomerPortalRefused('role', 403);
    if ($action === 'device_access_redeem' && !in_array($scope['role'], ['client_staff', 'client_viewer'], true)) throw new CustomerPortalRefused('role', 403);
    if ($pdo->inTransaction()) throw new CustomerPortalRefused('transaction_unavailable', 503);
    $pdo->beginTransaction();
    try {
        mp_cp_authorized($scope, null, $now);
        $s = mp_cp_binding($pdo, $config, $scope, true);
        $result = tenant_scope($s['tenant_id'], static function () use ($pdo, $config, $s, $action, $input, $now): array {
            if ($action === 'device_access_redeem') return mp_da_redeem($pdo, $config, $s, $input, $now);
            if ($action === 'device_access_revoke') {
                $q = tenant_prepare($pdo, 'SELECT * FROM customer_device_access WHERE tenant_id=? AND client_id=? AND customer_id=? AND reference=? FOR UPDATE');
                $q->execute([$s['tenant_id'], $s['client_id'], $s['customer_id'], $input['reference']]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                if (!$row) throw new CustomerPortalRefused('device_access_unavailable', 404);
                // A moved device cannot be managed through the old customer grant.
                mp_da_owned_agent($pdo, $s, (int)$row['agent_id']);
                if ($row['revoked_at'] === null) {
                    if ($row['accepted_at'] !== null) {
                        // "Revoke access" removes every active grant for this exact employee/computer,
                        // including separately accepted links. Other employees and pending links remain distinct.
                        tenant_prepare($pdo, 'UPDATE customer_device_access SET revoked_at=?
                            WHERE tenant_id=? AND client_id=? AND customer_id=? AND agent_id=? AND identity_tenant_slug=?
                              AND recipient_subject=? AND recipient_identity_tenant_slug=? AND accepted_at IS NOT NULL AND revoked_at IS NULL')
                            ->execute([gmdate('Y-m-d H:i:s', $now), $s['tenant_id'], $s['client_id'], $s['customer_id'], $row['agent_id'],
                                $row['identity_tenant_slug'], $row['recipient_subject'], $row['recipient_identity_tenant_slug']]);
                    } else {
                        tenant_prepare($pdo, 'UPDATE customer_device_access SET revoked_at=? WHERE tenant_id=? AND id=?')
                            ->execute([gmdate('Y-m-d H:i:s', $now), $s['tenant_id'], $row['id']]);
                    }
                    mp_cp_audit($pdo, $s, 'device_access_revoked', $row['reference']);
                    $row['revoked_at'] = gmdate('Y-m-d H:i:s', $now);
                }
                return mp_da_projection($row, $now);
            }
            $agent = mp_co_agent($pdo, $s, $input['device_reference'], $config['secret']);
            if ($action === 'device_access_list') {
                $q = tenant_prepare($pdo, 'SELECT * FROM customer_device_access WHERE tenant_id=? AND client_id=? AND customer_id=? AND agent_id=? AND id>? ORDER BY id LIMIT 51');
                $q->execute([$s['tenant_id'], $s['client_id'], $s['customer_id'], $agent['id'], $input['after']]);
                $rows = $q->fetchAll(PDO::FETCH_ASSOC); $more = count($rows) > 50; $rows = array_slice($rows, 0, 50);
                return ['items' => array_map(static fn(array $r): array => mp_da_projection($r, $now), $rows),
                    'next_after' => $more ? (int)end($rows)['id'] : null];
            }
            if ($action !== 'device_access_create') throw new CustomerPortalRefused('invalid_request', 400);
            $hash = hash('sha256', json_encode([$s['subject'], $input['request_key']], JSON_THROW_ON_ERROR));
            $q = tenant_prepare($pdo, 'SELECT * FROM customer_device_access WHERE tenant_id=? AND client_id=? AND request_hash=? FOR UPDATE');
            $q->execute([$s['tenant_id'], $s['client_id'], $hash]); $row = $q->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $original = array_diff_key($s, ['tenant_id' => true, 'client_id' => true]);
                if ((int)$row['agent_id'] !== (int)$agent['id'] || json_decode($row['creator_scope_json'], true) != $original) {
                    throw new CustomerPortalRefused('device_access_changed', 409);
                }
                return mp_da_projection($row, $now) + ['token' => null];
            }
            $ref = bin2hex(random_bytes(16)); $token = bin2hex(random_bytes(32));
            $created = gmdate('Y-m-d H:i:s', $now); $expiry = gmdate('Y-m-d H:i:s', $now + MP_DA_LINK_TTL);
            $original = array_diff_key($s, ['tenant_id' => true, 'client_id' => true]);
            tenant_prepare($pdo, 'INSERT INTO customer_device_access
                (tenant_id,client_id,customer_id,agent_id,identity_tenant_slug,reference,request_hash,token_hash,creator_scope_json,created_at,expires_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$s['tenant_id'], $s['client_id'], $s['customer_id'], $agent['id'],
                    $s['identity_tenant_slug'], $ref, $hash, hash('sha256', $token), json_encode($original, JSON_THROW_ON_ERROR), $created, $expiry]);
            mp_cp_audit($pdo, $s, 'device_access_link_created', $ref);
            return mp_da_projection(['reference' => $ref, 'recipient_name' => null, 'created_at' => $created,
                'expires_at' => $expiry, 'accepted_at' => null, 'revoked_at' => null], $now) + ['token' => $token];
        });
        mp_cp_authorized($scope, null, $now);
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function mp_da_owned_agent(PDO $pdo, array $scope, int $agent): void
{
    $q = tenant_prepare($pdo, 'SELECT a.id FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        WHERE c.tenant_id=? AND c.suite_customer_id=? AND a.tenant_id=? AND a.client_id=? AND a.id=? AND a.is_archived=0 FOR UPDATE');
    $q->execute([$scope['tenant_id'], $scope['customer_id'], $scope['tenant_id'], $scope['client_id'], $agent]);
    if ($q->fetchColumn() === false) throw new CustomerPortalRefused('device_unavailable', 404);
}

function mp_da_redeem(PDO $pdo, array $config, array $scope, array $input, int $now): array
{
    $q = tenant_prepare($pdo, 'SELECT * FROM customer_device_access
        WHERE tenant_id=? AND client_id=? AND customer_id=? AND identity_tenant_slug=? AND token_hash=? FOR UPDATE');
    $q->execute([$scope['tenant_id'], $scope['client_id'], $scope['customer_id'], $scope['identity_tenant_slug'], hash('sha256', $input['token'])]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['revoked_at'] !== null) throw new CustomerPortalRefused('device_access_unavailable', 404);
    mp_da_owned_agent($pdo, $scope, (int)$row['agent_id']);
    if ($row['accepted_at'] !== null) {
        if ($row['recipient_subject'] !== $scope['subject'] || $row['recipient_identity_tenant_slug'] !== mp_da_principal_tenant($scope)) throw new CustomerPortalRefused('device_access_unavailable', 404);
        return mp_da_projection($row, $now);
    }
    if ($row['expires_at'] <= gmdate('Y-m-d H:i:s', $now)) throw new CustomerPortalRefused('device_access_unavailable', 404);
    $creator = json_decode($row['creator_scope_json'], true, 12, JSON_THROW_ON_ERROR);
    mp_cp_authorized($creator, null, $now);
    $binding = mp_cp_binding($pdo, $config, $creator, true);
    tenant_bind($scope['tenant_id']);
    if (!mp_da_manager($creator) || $binding['tenant_id'] !== $scope['tenant_id'] || $binding['client_id'] !== $scope['client_id']) throw new CustomerPortalRefused('device_access_unavailable', 404);
    tenant_prepare($pdo, 'UPDATE customer_device_access SET recipient_subject=?,recipient_identity_tenant_slug=?,recipient_name=?,accepted_at=? WHERE tenant_id=? AND id=? AND accepted_at IS NULL AND revoked_at IS NULL')
        ->execute([$scope['subject'], mp_da_principal_tenant($scope), $input['display_name'], gmdate('Y-m-d H:i:s', $now), $scope['tenant_id'], $row['id']]);
    mp_cp_audit($pdo, $scope, 'device_access_accepted', $row['reference']);
    return mp_da_projection(array_replace($row, ['recipient_name' => $input['display_name'], 'accepted_at' => gmdate('Y-m-d H:i:s', $now)]), $now);
}
