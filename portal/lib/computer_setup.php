<?php
/** Read-only setup presentation. Callers load authentication and the tenancy seam first. */
declare(strict_types=1);

function mp_computer_setup_id(mixed $value): ?int
{
    if (is_int($value)) return $value > 0 ? $value : null;
    if (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value)) return null;
    $id = (int)$value;
    return $id > 0 && (string)$id === $value ? $id : null;
}

/** A presentation choice never enables a platform whose delivery gate is closed. */
function mp_computer_setup_system(mixed $value, bool $macEnabled, bool $linuxEnabled): string
{
    return ($value === 'mac' && $macEnabled) || ($value === 'linux' && $linuxEnabled)
        ? $value : 'windows';
}

/** How long a technician may keep using the one setup link they made: as long as a downloaded installer is valid. */
const MP_COMPUTER_SETUP_OWN_LINK_SECS = 14400;

/**
 * The one setup link this session's person made and may still use, as its row number (0 when none).
 * $note is what deploy.php saved in the session when the link was made. It counts only for the same
 * person, in the same workspace, made in the past and no longer ago than MP_COMPUTER_SETUP_OWN_LINK_SECS.
 * The same rule as deploy.php applies to resume=; setup_status.php takes it from here.
 */
function mp_computer_setup_own_link(mixed $note, int $userId, int $tenantId, int $now): int
{
    return is_array($note)
        && (int)($note['uid'] ?? 0) === $userId
        && (int)($note['tenant'] ?? 0) === $tenantId
        && is_int($note['at'] ?? null) && $note['at'] <= $now && $now - $note['at'] <= MP_COMPUTER_SETUP_OWN_LINK_SECS
        ? (int)($note['id'] ?? 0) : 0;
}

/**
 * May this person be told anything about this setup link? An administrator: any link (the lookup then
 * keeps it to their workspace). Anyone else: only the link they made here. Decided before any lookup.
 */
function mp_computer_setup_may_open(bool $isAdmin, int $keyId, int $ownLinkId): bool
{
    return $keyId > 0 && ($isAdmin || $keyId === $ownLinkId);
}

/**
 * Resume only an active, unexpired link owned by the current active organization.
 * Immutable delivery never reads the enrollment credential. Legacy mode explicitly opts in.
 */
function mp_computer_setup_find(PDO $pdo, int $tenantId, int $keyId, bool $legacy = false): ?array
{
    if ($tenantId < 1 || $keyId < 1) return null;
    $keyField = $legacy ? ', k.key_value' : '';
    $statement = tenant_prepare($pdo,
        'SELECT k.id, k.client_id, k.site, k.created_at, k.use_count, k.expires_at,
                c.name AS client_name, c.name, c.tenant_id, c.notes' . $keyField . '
           FROM enrollment_keys k
           JOIN clients c ON c.id = k.client_id
           JOIN tenants t ON t.id = c.tenant_id
          WHERE k.id = ? AND c.tenant_id = ? AND t.status = \'active\'
            AND k.is_active = 1 AND (k.expires_at IS NULL OR k.expires_at > UTC_TIMESTAMP())
          LIMIT 1', $tenantId);
    $statement->execute([$keyId, $tenantId]);
    $row = $statement->fetch();
    if (!is_array($row) || mp_house_reclaim_client_row_reserved($row)) return null;
    return $row;
}

/**
 * There is no agent-to-enrollment-key relation. Keep enrollment uses and client check-ins
 * separate rather than pretending that a particular computer came from this setup link.
 */
function mp_computer_setup_progress(PDO $pdo, int $tenantId, int $clientId): array
{
    $statement = tenant_prepare($pdo,
        'SELECT COUNT(*) AS total,
                SUM(CASE WHEN a.last_seen_at IS NOT NULL THEN 1 ELSE 0 END) AS checked_in
           FROM agents a JOIN clients c ON c.id = a.client_id
          WHERE c.id = ? AND c.tenant_id = ? AND a.tenant_id = ? AND a.is_archived = 0', $tenantId);
    $statement->execute([$clientId, $tenantId, $tenantId]);
    $row = $statement->fetch() ?: [];
    return ['total' => max(0, (int)($row['total'] ?? 0)),
        'checked_in' => max(0, (int)($row['checked_in'] ?? 0))];
}
