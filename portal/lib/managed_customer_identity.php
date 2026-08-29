<?php
/**
 * Dormant durable foundation for the managed-customer identity v2 projection.
 *
 * Nothing in the production portal or cron tree requires this file. It has no transport,
 * configuration, scheduler, backfill, identity mutation, report delivery, billing action, or
 * Safeharbor call. A future reviewed caller may use the storage wrapper only after the matching
 * protected migration is applied.
 */
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/managed_customer_identity_v2.php';

/** Put an already-valid v2 event back into the producer's one canonical key order. */
function mp_managed_customer_identity_canonical_payload(array $payload): array
{
    if (!mp_managed_customer_identity_v2_payload_valid($payload)) {
        throw new InvalidArgumentException('invalid managed customer identity event');
    }
    $canonical = [];
    foreach (MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS as $key) $canonical[$key] = $payload[$key];
    return $canonical;
}

/** Exact frozen bytes stored in the destination-specific outbox. */
function mp_managed_customer_identity_payload_json(array $payload): string
{
    $canonical = mp_managed_customer_identity_canonical_payload($payload);
    $json = json_encode(
        $canonical,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    if (!is_string($json) || $json === '') {
        throw new InvalidArgumentException('managed customer identity event could not be encoded');
    }
    $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || $decoded !== $canonical) {
        throw new InvalidArgumentException('managed customer identity event did not round trip');
    }
    return $json;
}

/** @return array{identity_tenant_slug:string,weekly_report_email:string,owner_invite_email:?string,owner_role:string} */
function mp_managed_customer_identity_frozen_facts(array $payload): array
{
    $payload = mp_managed_customer_identity_canonical_payload($payload);
    return [
        'identity_tenant_slug' => $payload['identity_tenant_slug'],
        'weekly_report_email' => $payload['weekly_report_email'],
        'owner_invite_email' => $payload['owner_invite_email'],
        'owner_role' => $payload['owner_role'],
    ];
}

/** A later lifecycle event must repeat all four version-1 onboarding choices exactly. */
function mp_managed_customer_identity_binding_matches(array $binding, array $payload): bool
{
    try { $facts = mp_managed_customer_identity_frozen_facts($payload); }
    catch (Throwable $e) { return false; }
    $invite = array_key_exists('owner_invite_email', $binding)
        ? $binding['owner_invite_email']
        : null;
    return isset($binding['suite_customer_id'], $binding['identity_tenant_slug'],
            $binding['weekly_report_email'], $binding['owner_role'])
        && is_string($binding['suite_customer_id'])
        && hash_equals($binding['suite_customer_id'], (string)$payload['customer_id'])
        && hash_equals((string)$binding['identity_tenant_slug'], $facts['identity_tenant_slug'])
        && hash_equals((string)$binding['weekly_report_email'], $facts['weekly_report_email'])
        && (($invite === null && $facts['owner_invite_email'] === null)
            || (is_string($invite) && is_string($facts['owner_invite_email'])
                && hash_equals($invite, $facts['owner_invite_email'])))
        && hash_equals((string)$binding['owner_role'], $facts['owner_role']);
}

/** MySQL DATETIME UTC shape used only for local queue bookkeeping. */
function mp_managed_customer_identity_queue_time(?string $value = null): string
{
    $value ??= gmdate('Y-m-d H:i:s');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date instanceof DateTimeImmutable
        || !($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))
        || $date->format('Y-m-d H:i:s') !== $value) {
        throw new InvalidArgumentException('invalid managed customer identity queue time');
    }
    return $value;
}

/** @return array<string,mixed>|null */
function mp_managed_customer_identity_binding_lock(PDO $pdo, int $tenantId, string $customerId): ?array
{
    if ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $row = tenant_query(
            $pdo,
            'SELECT tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,
                    owner_invite_email,owner_role,created_at
               FROM managed_customer_identity_bindings
              WHERE tenant_id = ? AND suite_customer_id = ?',
            [$tenantId, $customerId],
            $tenantId
        )->fetch();
    } else {
        $row = tenant_query(
            $pdo,
            'SELECT tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,
                    owner_invite_email,owner_role,created_at
               FROM managed_customer_identity_bindings
              WHERE tenant_id = ? AND suite_customer_id = ? FOR UPDATE',
            [$tenantId, $customerId],
            $tenantId
        )->fetch();
    }
    return is_array($row) ? $row : null;
}

/** @return array<string,mixed>|null */
function mp_managed_customer_identity_event_lock(
    PDO $pdo,
    int $tenantId,
    string $customerId,
    string $eventId,
    int $sourceVersion
): ?array {
    if ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $rows = tenant_query(
            $pdo,
            'SELECT id,tenant_id,suite_customer_id,event_id,source_version,status,payload_json,
                    attempts,max_attempts,error_code,http_status,next_attempt_at,delivered_at,
                    dead_lettered_at,created_at
               FROM managed_customer_identity_outbox
              WHERE tenant_id = ?
                AND (event_id = ? OR (suite_customer_id = ? AND source_version = ?))',
            [$tenantId, $eventId, $customerId, $sourceVersion],
            $tenantId
        )->fetchAll();
    } else {
        $rows = tenant_query(
            $pdo,
            'SELECT id,tenant_id,suite_customer_id,event_id,source_version,status,payload_json,
                    attempts,max_attempts,error_code,http_status,next_attempt_at,delivered_at,
                    dead_lettered_at,created_at
               FROM managed_customer_identity_outbox
              WHERE tenant_id = ?
                AND (event_id = ? OR (suite_customer_id = ? AND source_version = ?)) FOR UPDATE',
            [$tenantId, $eventId, $customerId, $sourceVersion],
            $tenantId
        )->fetchAll();
    }
    if (count($rows) > 1) {
        throw new TenantLifecycleInvalid('managed customer identity event keys disagree');
    }
    return isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
}

/**
 * Atomically freeze one exact v2 event. This function is intentionally caller-less in this slice.
 * Exact replays return the existing row; changed replays, gaps, cross-tenant access, and altered
 * onboarding facts fail closed. Version 1 alone creates the permanent binding and must be active.
 *
 * @return array{outcome:string,id:int,event_id:string,source_version:int}
 */
function mp_managed_customer_identity_store(
    PDO $pdo,
    int $tenantId,
    array $payload,
    ?string $nextAttemptAt = null
): array {
    if ($tenantId <= 0) throw new TenantLifecycleInvalid('invalid managed customer identity tenant');
    $payload = mp_managed_customer_identity_canonical_payload($payload);
    $payloadJson = mp_managed_customer_identity_payload_json($payload);
    $nextAttemptAt = mp_managed_customer_identity_queue_time($nextAttemptAt);
    $customerId = (string)$payload['customer_id'];
    $eventId = (string)$payload['event_id'];
    $sourceVersion = (int)$payload['source_version'];

    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
        $tenantId,
        $payload,
        $payloadJson,
        $nextAttemptAt,
        $customerId,
        $eventId,
        $sourceVersion
    ): array {
        $binding = mp_managed_customer_identity_binding_lock($transactionPdo, $tenantId, $customerId);
        $existing = mp_managed_customer_identity_event_lock(
            $transactionPdo,
            $tenantId,
            $customerId,
            $eventId,
            $sourceVersion
        );
        if ($existing !== null) {
            if ($binding === null
                || !mp_managed_customer_identity_binding_matches($binding, $payload)
                || !hash_equals((string)$existing['suite_customer_id'], $customerId)
                || !hash_equals((string)$existing['event_id'], $eventId)
                || (int)$existing['source_version'] !== $sourceVersion
                || !hash_equals((string)$existing['status'], (string)$payload['status'])
                || !hash_equals((string)$existing['payload_json'], $payloadJson)) {
                throw new TenantLifecycleInvalid('managed customer identity replay conflicts');
            }
            return [
                'outcome' => 'existing',
                'id' => (int)$existing['id'],
                'event_id' => $eventId,
                'source_version' => $sourceVersion,
            ];
        }

        if ($binding === null) {
            if ($sourceVersion !== 1 || $payload['status'] !== 'active') {
                throw new TenantLifecycleInvalid('managed customer identity history must begin active at version 1');
            }
            $facts = mp_managed_customer_identity_frozen_facts($payload);
            $insertBinding = tenant_prepare(
                $transactionPdo,
                'INSERT INTO managed_customer_identity_bindings
                    (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,
                     owner_invite_email,owner_role)
                 VALUES (?,?,?,?,?,?)',
                $tenantId
            );
            $insertBinding->execute([
                $tenantId,
                $customerId,
                $facts['identity_tenant_slug'],
                $facts['weekly_report_email'],
                $facts['owner_invite_email'],
                $facts['owner_role'],
            ]);
            $binding = mp_managed_customer_identity_binding_lock($transactionPdo, $tenantId, $customerId);
        }
        if ($binding === null || !mp_managed_customer_identity_binding_matches($binding, $payload)) {
            throw new TenantLifecycleInvalid('managed customer identity onboarding facts conflict');
        }

        /* The binding row above is the per-customer serialization lock. The aggregate read does
           not add FOR UPDATE: MySQL does not promise useful row locks for MAX(), and pretending
           otherwise would weaken the one-lock ordering contract. */
        $latest = tenant_query(
            $transactionPdo,
            'SELECT MAX(source_version) FROM managed_customer_identity_outbox
              WHERE tenant_id = ? AND suite_customer_id = ?',
            [$tenantId, $customerId],
            $tenantId
        )->fetchColumn();
        $expectedVersion = $latest === false || $latest === null ? 1 : (int)$latest + 1;
        if ($sourceVersion !== $expectedVersion) {
            throw new TenantLifecycleInvalid('managed customer identity source version is not next');
        }

        $insertEvent = tenant_prepare(
            $transactionPdo,
            'INSERT INTO managed_customer_identity_outbox
                (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
             VALUES (?,?,?,?,?,?,?)',
            $tenantId
        );
        $insertEvent->execute([
            $tenantId,
            $customerId,
            $eventId,
            $sourceVersion,
            $payload['status'],
            $payloadJson,
            $nextAttemptAt,
        ]);
        $id = (int)$transactionPdo->lastInsertId();
        $readback = mp_managed_customer_identity_event_lock(
            $transactionPdo,
            $tenantId,
            $customerId,
            $eventId,
            $sourceVersion
        );
        if ($id <= 0 || $readback === null || (int)$readback['id'] !== $id
            || !hash_equals((string)$readback['payload_json'], $payloadJson)) {
            throw new TenantLifecycleInvalid('managed customer identity committed readback failed');
        }
        return [
            'outcome' => 'created',
            'id' => $id,
            'event_id' => $eventId,
            'source_version' => $sourceVersion,
        ];
    });
}
