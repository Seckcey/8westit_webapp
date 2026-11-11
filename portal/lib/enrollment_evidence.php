<?php
/** Non-secret enrollment receipts use the existing transaction-bound audit ledger. */
declare(strict_types=1);

function mp_enrollment_receipt_detail(int $keyId, int $clientId): string
{
    if ($keyId < 1 || $clientId < 1) throw new InvalidArgumentException('Invalid enrollment receipt');
    return 'v1 key=' . $keyId . ' client=' . $clientId;
}

/** Reinstallation may rotate an identity, but never move it between customers implicitly. */
function mp_enrollment_customer_matches(?array $existing, int $clientId): bool
{
    return $clientId > 0 && ($existing === null || (array_key_exists('client_id', $existing)
        && ($existing['client_id'] === null || (int)$existing['client_id'] === $clientId)));
}

function mp_computer_inventory_max_age(array $row): int
{
    // Windows sends inventory every six hours; allow one hour for the next successful upload.
    // Mac and Linux send it every 30 minutes and retain the two-hour grace window.
    return stripos((string)($row['os_name'] ?? ''), 'windows') !== false ? 7 * 3600 : 2 * 3600;
}

function mp_enrollment_connection_state(array $row, int $now): array
{
    $parse = static fn($v) => is_string($v) && $v !== '' ? strtotime($v . ' UTC') : false;
    $enrolled = $parse($row['enrolled_at'] ?? null);
    $seen = $parse($row['last_seen_at'] ?? null);
    $inventory = $parse($row['inventory_at'] ?? null);
    // Enrollment itself initializes last_seen_at. Only a later heartbeat is evidence of contact.
    if ($enrolled === false || $seen === false || $seen <= $enrolled || $seen > $now) {
        return ['state' => 'waiting', 'label' => 'Waiting for first check-in',
            'help' => 'Keep the computer online. If setup failed, reopen a fresh installer from this link.'];
    }
    $grace = max(150, min(3600, (int)($row['heartbeat_secs'] ?? 60) * 3));
    if ($now - $seen > $grace) return ['state' => 'stale', 'label' => 'Check-in overdue',
        'help' => 'The computer connected before. Check its power, internet connection and Milepost service.'];
    if ($inventory === false || $inventory <= $enrolled || $inventory > $now || $now - $inventory > mp_computer_inventory_max_age($row)) {
        return ['state' => 'inventory', 'label' => 'Connected; waiting for inventory',
            'help' => 'Milepost has heard from this installation and is waiting for fresh computer details.'];
    }
    return ['state' => 'reporting', 'label' => 'Connected and reporting',
        'help' => 'Fresh check-in and inventory received. Remote access and protection have their own readiness checks.'];
}

/** Has any computer that came in through this exact link been heard from since it enrolled? */
function mp_enrollment_first_check_in(PDO $pdo, int $tenantId, int $clientId, int $keyId, int $now): bool
{
    foreach (mp_enrollment_receipts($pdo, $tenantId, $clientId, $keyId) as $receipt) {
        if (mp_enrollment_connection_state($receipt, $now)['state'] !== 'waiting') return true;
    }
    return false;
}

/** Only current, still-owned generations from this exact link; never guess from customer totals. */
function mp_enrollment_receipts(PDO $pdo, int $tenantId, int $clientId, int $keyId): array
{
    if ($tenantId < 1 || $clientId < 1 || $keyId < 1) return [];
    $q = tenant_prepare($pdo,
        "SELECT r.id AS receipt_id, r.created_at AS enrolled_at, a.id AS agent_id,
                a.display_name, a.hostname, a.site, a.os_name, a.agent_version,
                a.last_seen_at, a.heartbeat_secs, i.updated_at AS inventory_at
           FROM audit_log r JOIN agents a ON a.id=r.agent_id AND a.tenant_id=r.tenant_id
           JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
           JOIN enrollment_keys k ON k.id=? AND k.client_id=c.id
           LEFT JOIN inventory i ON i.agent_id=a.id
          WHERE r.tenant_id=? AND c.tenant_id=? AND c.id=? AND a.is_archived=0
            AND r.action='enrollment_receipt' AND r.detail=?
            AND NOT EXISTS (SELECT 1 FROM audit_log later
                WHERE later.agent_id=a.id AND later.tenant_id=r.tenant_id AND later.id>r.id
                  AND later.action IN ('enroll','enroll_reattach','enrollment_receipt'))
          ORDER BY r.id DESC LIMIT 50", $tenantId);
    $q->execute([$keyId, $tenantId, $tenantId, $clientId, mp_enrollment_receipt_detail($keyId, $clientId)]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
