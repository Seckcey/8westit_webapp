<?php
/** The credential used by the last committed enrollment. */
declare(strict_types=1);
require_once __DIR__ . '/installer_delivery.php';

function mp_ec_fingerprint(string $credential): string
{
    return substr(hash('sha256', "milepost/enroll-credential/v1\0" . strtolower($credential)), 0, 32);
}

function mp_ec_record(PDO $pdo, int $tenantId, int $agentId, string $tokenHash, int $keyId, string $kind, string $fp): void
{
    $write = static function () use ($pdo, $agentId, $tokenHash, $keyId, $kind, $fp): void {
        $stmt = $pdo->prepare('UPDATE agents SET enroll_key_id = ?, enroll_cred_kind = ?, enroll_cred_fp = ?,
            enroll_cred_auth_hash = ?, enroll_cred_at = UTC_TIMESTAMP(), enroll_cred_offered_at = NULL
            WHERE id = ? AND tenant_id = ? AND auth_token_hash = ?');
        $stmt->execute([$keyId, $kind, $fp, $tokenHash, $agentId, tenant_require(), $tokenHash]);
    };
    if (tenant_bound() === $tenantId) $write();
    else tenant_scope($tenantId, $write);
}

function mp_ec_state(array $agent, mixed $presented, ?string $currentToken): string
{
    if (!array_key_exists('enroll_cred_kind', $agent) || !array_key_exists('enroll_cred_auth_hash', $agent)
        || !is_string($presented) || preg_match('/\A[0-9a-f]{32}\z/', $presented) !== 1) return 'off';
    $bound = $agent['enroll_cred_auth_hash'];
    $auth = $agent['auth_token_hash'] ?? null;
    if ($agent['enroll_cred_kind'] === null || !is_string($bound) || !is_string($auth)
        || !hash_equals($bound, $auth)) return 'unrecorded';
    $fp = $agent['enroll_cred_fp'] ?? null;
    if ($agent['enroll_cred_kind'] !== 'token' || !is_string($fp) || !hash_equals($fp, $presented)) return 'other';
    if ($currentToken === null || hash_equals($fp, mp_ec_fingerprint($currentToken))) return 'current';
    return 'stale';
}

function mp_ec_link_ok(array $agent, ?array $keyRow, int $now): bool
{
    if (!id_row_is_valid($keyRow, $now)) return false;
    $gate = mp_enroll_tenant_gate($keyRow);
    $tenantId = (int)($agent['tenant_id'] ?? 0);
    $clientId = (int)($agent['client_id'] ?? 0);
    return $gate['ok'] && $tenantId > 0 && $tenantId === $gate['tenant_id']
        && $clientId > 0 && $clientId === (int)$keyRow['client_id'];
}

function mp_ec_cutoff(mixed $configured, int $now): ?string
{
    if (!is_string($configured) || !preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $configured)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $configured, new DateTimeZone('UTC'));
    return $date !== false && $date->format('Y-m-d H:i:s') === $configured && $date->getTimestamp() <= $now ? $configured : null;
}

function mp_ec_offer(PDO $pdo, array $agent, mixed $presented, string $appSecret, int $now, mixed $recordedBefore): array
{
    $none = ['rotate' => false, 'token' => null];
    try {
        $keyId = (int)($agent['enroll_key_id'] ?? 0);
        $current = $keyId > 0 ? mp_et_make($appSecret, $keyId) : null;
        $state = mp_ec_state($agent, $presented, $current);
        if ($state === 'unrecorded') return ['rotate' => !$pdo->inTransaction(), 'token' => null];
        if ($state !== 'stale') return $none;
        $cutoff = mp_ec_cutoff($recordedBefore, $now);
        $recordedAt = $agent['enroll_cred_at'] ?? null;
        $offeredAt = $agent['enroll_cred_offered_at'] ?? null;
        if ($cutoff === null || !is_string($recordedAt) || $recordedAt === '' || $recordedAt >= $cutoff
            || ($offeredAt !== null && (!is_string($offeredAt) || $offeredAt === ''
                || $offeredAt >= gmdate('Y-m-d H:i:s', $now - 3600)))
            || $pdo->inTransaction()) return $none;

        $tenantId = (int)($agent['tenant_id'] ?? 0);
        $agentId = (int)$agent['id'];
        $tokenHash = $agent['auth_token_hash'];
        $offered = mp_active_tenant_write($pdo, $tenantId, static function (PDO $pdo) use (
            $tenantId, $agentId, $tokenHash, $keyId, $presented, $current, $now, $cutoff
        ): bool {
            $keys = tenant_prepare($pdo, 'SELECT k.id, k.client_id, k.is_active, k.expires_at,
                    c.tenant_id AS client_tenant_id, c.name AS client_name, c.notes AS client_notes, t.status AS tenant_status
                FROM enrollment_keys k JOIN clients c ON c.id = k.client_id JOIN tenants t ON t.id = c.tenant_id
                WHERE k.id = ? AND c.tenant_id = ? FOR UPDATE', $tenantId);
            $keys->execute([$keyId, $tenantId]);
            $links = $keys->fetchAll(PDO::FETCH_ASSOC);
            if (count($links) !== 1) return false;
            $link = $links[0];

            $computer = $pdo->prepare('SELECT id, tenant_id, client_id, auth_token_hash, enroll_key_id,
                    enroll_cred_kind, enroll_cred_fp, enroll_cred_auth_hash, enroll_cred_at
                FROM agents WHERE id = ? AND tenant_id = ? AND is_archived = 0 AND auth_token_hash = ? FOR UPDATE');
            $computer->execute([$agentId, $tenantId, $tokenHash]);
            $locked = $computer->fetch(PDO::FETCH_ASSOC);
            if (!$locked || (int)$locked['enroll_key_id'] !== $keyId || mp_ec_state($locked, $presented, $current) !== 'stale'
                || !mp_ec_link_ok($locked, $link, $now)
                || mp_house_reclaim_client_row_reserved(['tenant_id' => $link['client_tenant_id'],
                    'name' => $link['client_name'], 'notes' => $link['client_notes']])
                || $locked['enroll_cred_at'] === null || $locked['enroll_cred_at'] >= $cutoff) return false;

            $claim = $pdo->prepare("UPDATE agents SET enroll_cred_offered_at = UTC_TIMESTAMP()
                WHERE id = ? AND tenant_id = ? AND is_archived = 0 AND auth_token_hash = ? AND client_id = ? AND enroll_key_id = ?
                AND enroll_cred_kind = 'token' AND enroll_cred_fp = ? AND enroll_cred_auth_hash = ? AND enroll_cred_at < ?
                AND (enroll_cred_offered_at IS NULL OR enroll_cred_offered_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR)");
            $claim->execute([$agentId, $tenantId, $tokenHash, $link['client_id'], $keyId, $locked['enroll_cred_fp'],
                $tokenHash, $cutoff]);
            if ($claim->rowCount() !== 1) return false;
            mp_audit_write($pdo, $tenantId, null, $agentId, 'enroll_credential_offered', 'key=' . $keyId, null, true);
            return true;
        });
        return ['rotate' => false, 'token' => $offered ? $current : null];
    } catch (Throwable) {
        return $none;
    }
}
