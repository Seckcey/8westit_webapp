<?php
/**
 * Transactional producer for the dark managed-customer identity v2 projection.
 *
 * The explicit CLI operator may create the first binding. Existing bound customers mirror later
 * rename/delete lifecycle events in the same transaction as the established Safeharbor v1 event.
 * This module has no transport, configuration, scheduler, backfill, identity mutation, invitation,
 * report delivery, billing action, or direct Safeharbor network call. Its v1 event is still eligible for the
 * existing Safeharbor dispatcher after commit; the v2 ID event has no delivery path in this slice.
 */
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/managed_customer_identity_v2.php';

/**
 * Put an already-valid event back into the producer's one canonical key order: the twelve ID2/ID3
 * keys, then `admission` last for ID4/ID5 (the order 8 West ID uses for its receipt ID).
 */
function mp_managed_customer_identity_canonical_payload(array $payload): array
{
    if (!mp_managed_customer_identity_v2_payload_valid($payload)) {
        throw new InvalidArgumentException('invalid managed customer identity event');
    }
    $canonical = [];
    foreach (MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS as $key) $canonical[$key] = $payload[$key];
    if (mp_managed_customer_identity_v2_schema_admitted($payload['schema_version'])) {
        $canonical['admission'] = $payload['admission'];
    }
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
    return isset($binding['suite_customer_id'], $binding['identity_tenant_slug'], $binding['owner_role'])
        && array_key_exists('weekly_report_email', $binding)
        && is_string($binding['suite_customer_id'])
        && hash_equals($binding['suite_customer_id'], (string)$payload['customer_id'])
        && hash_equals((string)$binding['identity_tenant_slug'], $facts['identity_tenant_slug'])
        && $binding['weekly_report_email'] === $facts['weekly_report_email']
        && (($invite === null && $facts['owner_invite_email'] === null)
            || (is_string($invite) && is_string($facts['owner_invite_email'])
                && hash_equals($invite, $facts['owner_invite_email'])))
        && hash_equals((string)$binding['owner_role'], $facts['owner_role']);
}

/**
 * The ID v2 channel's own capability, probed on managed_customer_identity_outbox alone. It is kept
 * apart from the Safeharbor v1 probe so each channel's statement is literal SQL the tenancy guards
 * can read, and holds the same contract: a missing column is absent (`false`); a denied table, a
 * missing table or a lost connection is thrown; only a present column is cached, per PDO and schema.
 */
function mp_managed_customer_identity_admission_available(PDO $pdo): bool
{
    static $known = null;
    $known ??= new WeakMap();
    $sqlite = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $schema = $sqlite ? 'main' : (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $cached = $known[$pdo] ?? [];
    if (array_key_exists($schema, $cached)) return $cached[$schema];
    if ($sqlite) {
        $columns = $pdo->query('PRAGMA table_info(managed_customer_identity_outbox)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if ($columns === []) throw new TenantLifecycleInvalid('managed customer outbox is unavailable');
        $available = in_array('admission', $columns, true);
    } else {
        $tenantId = tenant_require();
        try {
            tenant_query($pdo, 'SELECT admission FROM managed_customer_identity_outbox WHERE tenant_id = ? LIMIT 0',
                [$tenantId], $tenantId);
            $available = true;
        } catch (PDOException $error) {
            // 42S22 is MySQL's unknown-column state. Everything else (42000 denied, 42S02 missing
            // table, connection loss) stays a visible failure.
            if ($error->getCode() !== '42S22') throw $error;
            $available = false;
        }
    }
    if ($available) {
        $cached[$schema] = true;
        $known[$pdo] = $cached;
    }
    return $available;
}

/**
 * Markers are written to both channels or neither. Both columns absent is the compatible
 * pre-artifact state; only one present is a partial schema and refuses.
 */
function mp_managed_customer_identity_admission_paired(PDO $pdo): bool
{
    $v1 = mp_managed_customer_admission_available($pdo);
    if ($v1 !== mp_managed_customer_identity_admission_available($pdo)) {
        throw new TenantLifecycleInvalid('managed customer admission schema is partial');
    }
    return $v1;
}

/** One version's stored markers on both channels, read only; a NULL is reported, never upgraded. */
function mp_managed_customer_identity_version_admitted(
    PDO $pdo,
    int $tenantId,
    string $customerId,
    int $sourceVersion,
    string $marker
): bool {
    if (!mp_managed_customer_identity_admission_paired($pdo)) return false;
    $v1 = tenant_query($pdo, 'SELECT admission FROM managed_customer_outbox
        WHERE tenant_id = ? AND suite_customer_id = ? AND source_version = ?',
        [$tenantId, $customerId, $sourceVersion], $tenantId)->fetchColumn();
    $identity = tenant_query($pdo, 'SELECT admission FROM managed_customer_identity_outbox
        WHERE tenant_id = ? AND suite_customer_id = ? AND source_version = ?',
        [$tenantId, $customerId, $sourceVersion], $tenantId)->fetchColumn();
    return $v1 === $marker && $identity === $marker;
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
 * Atomically freeze one exact v2 event for the bounded lifecycle helpers below; routes never call it directly.
 * Exact replays return the existing row; changed replays, gaps, cross-tenant access, and altered
 * onboarding facts fail closed. Version 1 alone creates the permanent binding and must be active.
 * A requested $admission marker is written with the event; `admission` reports what is stored.
 *
 * @return array{outcome:string,id:int,event_id:string,source_version:int,admission:?string}
 */
function mp_managed_customer_identity_store(
    PDO $pdo,
    int $tenantId,
    array $payload,
    ?string $nextAttemptAt = null,
    ?string $admission = null
): array {
    if ($tenantId <= 0) throw new TenantLifecycleInvalid('invalid managed customer identity tenant');
    $payload = mp_managed_customer_identity_canonical_payload($payload);
    $payloadJson = mp_managed_customer_identity_payload_json($payload);
    $nextAttemptAt = mp_managed_customer_identity_queue_time($nextAttemptAt);
    $customerId = (string)$payload['customer_id'];
    $eventId = (string)$payload['event_id'];
    $sourceVersion = (int)$payload['source_version'];
    if ($admission !== null && !mp_managed_customer_admission_shape_valid($admission, $sourceVersion, (string)$payload['status'])) {
        throw new TenantLifecycleInvalid('managed customer identity admission is invalid');
    }
    // A60: an ID4/ID5 body carries its marker; it must be the marker stored with it.
    if (array_key_exists('admission', $payload) && $payload['admission'] !== $admission) {
        throw new TenantLifecycleInvalid('managed customer identity admission does not match its body');
    }

    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
        $tenantId,
        $payload,
        $payloadJson,
        $nextAttemptAt,
        $customerId,
        $eventId,
        $sourceVersion,
        $admission
    ): array {
        $markers = mp_managed_customer_identity_admission_available($transactionPdo);
        if ($admission !== null && !$markers) {
            throw new TenantLifecycleInvalid('managed customer identity admission is not installed');
        }
        if (!hash_equals(mp_managed_customer_identity_provider_tenant_slug($transactionPdo, $tenantId), $payload['provider_tenant_slug'])) {
            throw new TenantLifecycleInvalid('provider ownership mismatch');
        }
        $binding = mp_managed_customer_identity_binding_lock($transactionPdo, $tenantId, $customerId);
        $existing = mp_managed_customer_identity_event_lock(
            $transactionPdo,
            $tenantId,
            $customerId,
            $eventId,
            $sourceVersion
        );
        if ($existing !== null) {
            $stored = $markers ? tenant_query($transactionPdo,
                'SELECT admission FROM managed_customer_identity_outbox WHERE tenant_id = ? AND id = ?',
                [$tenantId, (int)$existing['id']], $tenantId)->fetchColumn() : null;
            if ($binding === null
                || !mp_managed_customer_identity_binding_matches($binding, $payload)
                || !hash_equals((string)$existing['suite_customer_id'], $customerId)
                || !hash_equals((string)$existing['event_id'], $eventId)
                || (int)$existing['source_version'] !== $sourceVersion
                || !hash_equals((string)$existing['status'], (string)$payload['status'])
                || !hash_equals((string)$existing['payload_json'], $payloadJson)
                || ($admission !== null && $stored !== $admission)) {
                throw new TenantLifecycleInvalid('managed customer identity replay conflicts');
            }
            return [
                'outcome' => 'existing',
                'id' => (int)$existing['id'],
                'event_id' => $eventId,
                'source_version' => $sourceVersion,
                'admission' => is_string($stored) ? $stored : null,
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

        $eventValues = [
            $tenantId,
            $customerId,
            $eventId,
            $sourceVersion,
            $payload['status'],
            $payloadJson,
            $nextAttemptAt,
        ];
        $insertEvent = tenant_prepare(
            $transactionPdo,
            $admission === null
                ? 'INSERT INTO managed_customer_identity_outbox
                    (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
                 VALUES (?,?,?,?,?,?,?)'
                : 'INSERT INTO managed_customer_identity_outbox
                    (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at,admission)
                 VALUES (?,?,?,?,?,?,?,?)',
            $tenantId
        );
        $insertEvent->execute($admission === null ? $eventValues : [...$eventValues, $admission]);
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
            'admission' => $admission,
        ];
    });
}

/** Require the provider's exact active tenant while the caller owns its transaction. */
function mp_managed_customer_identity_provider_tenant_slug(PDO $pdo, int $tenantId): string
{
    $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    require_once __DIR__ . '/suite_managed_provider.php';
    if ($tenantSlug !== '8west' && suite_managed_provider($pdo, $tenantSlug, true) === null) {
        throw new TenantLifecycleInvalid('managed customer identity producer requires the provider tenant');
    }
    return $tenantSlug;
}

/**
 * The permanent 8 West ID slug of a new customer. Nobody types it (Frank, 2026-11-15): it is
 * customer-<32 hex>, derived from the provider and the business name, so a reviewed plan and its
 * apply (separate requests or CLI runs) name the same slug. A slug is a public identifier that only
 * provisioning can claim, so it needs no secret. When an earlier customer of this provider already
 * holds the derived slug (a renamed or removed business), the next derivation is used instead; a
 * plan whose slug is taken before its apply fails its confirmation and is simply planned again.
 * An independently admitted MSP's customers carry its m<issuer>- prefix, as typed slugs did.
 */
function mp_managed_customer_identity_generated_slug(PDO $pdo, int $tenantId, string $tenantSlug, string $displayName, ?string $forCustomerId = null): string
{
    if ($tenantId <= 0 || !mp_managed_customer_identity_v2_display_name_valid($displayName)) {
        throw new TenantLifecycleInvalid('managed customer identity slug cannot be generated');
    }
    $prefix = '';
    if ($tenantSlug !== '8west') {
        require_once __DIR__ . '/suite_managed_provider.php';
        $provider = suite_managed_provider($pdo, $tenantSlug);
        if ($provider === null) throw new TenantLifecycleInvalid('Client setup is waiting for this MSP to be activated.');
        $prefix = 'm' . $provider['issuer_tenant_id'] . '-';
    }
    // A slug this same customer already holds is its own (a replayed upgrade), not taken.
    $holder = tenant_prepare($pdo, 'SELECT suite_customer_id FROM managed_customer_identity_bindings WHERE tenant_id = ? AND identity_tenant_slug = ?', $tenantId);
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $slug = $prefix . 'customer-' . substr(hash('sha256',
            "milepost-customer-slug-v1\n" . $tenantSlug . "\n" . $displayName . "\n" . $attempt), 0, 32);
        if (!mp_managed_customer_identity_v2_slug_valid($slug)) break;
        $holder->execute([$tenantId, $slug]);
        $customer = $holder->fetchColumn();
        if ($customer === false || ($forCustomerId !== null && hash_equals((string)$customer, $forCustomerId))) return $slug;
    }
    throw new TenantLifecycleInvalid('managed customer identity slug cannot be generated');
}

/**
 * Load and prove one exact immutable Safeharbor v1 event inside the active tenant transaction.
 *
 * @return array<string,int|string>
 */
function mp_managed_customer_identity_v1_event(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    string $customerId,
    int $sourceVersion,
    string $displayName,
    string $status
): array {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || !hash_equals(mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId), $tenantSlug)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || $sourceVersion < 1
        || !mp_managed_customer_identity_v2_display_name_valid($displayName)
        || !in_array($status, ['active', 'inactive'], true)) {
        throw new TenantLifecycleInvalid('managed customer identity v1 event expectation is invalid');
    }
    $event = mp_managed_customer_event_from_outbox_row(
        mp_managed_customer_event_for_sequence($pdo, $tenantId, $customerId, $sourceVersion),
        $tenantId,
        $tenantSlug
    );
    if (!hash_equals($customerId, (string)$event['customer_id'])
        || (int)$event['source_version'] !== $sourceVersion
        || !hash_equals($displayName, (string)$event['display_name'])
        || !hash_equals($status, (string)$event['status'])) {
        throw new TenantLifecycleInvalid('managed customer identity v1 event does not match local state');
    }
    return $event;
}

/**
 * Project lifecycle facts only from one already-frozen v1 event and immutable onboarding choices.
 * The ID event copies `admission` only from an actual decoded SH2 source body (A60), never from a
 * row marker, so an SH1 source always mirrors as ID2/ID3.
 *
 * @return array<string,mixed>
 */
function mp_managed_customer_identity_payload_from_v1(
    array $v1Event,
    string $identityTenantSlug,
    ?string $weeklyReportEmail,
    ?string $ownerInviteEmail
): array {
    if (!mp_managed_customer_event_valid($v1Event)
        || !mp_managed_customer_identity_provider_slug_valid((string)$v1Event['tenant_slug'])) {
        throw new TenantLifecycleInvalid('managed customer identity source event is invalid');
    }
    $occurredAt = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i:s\Z',
        (string)$v1Event['occurred_at'],
        new DateTimeZone('UTC')
    );
    $errors = DateTimeImmutable::getLastErrors();
    if (!$occurredAt instanceof DateTimeImmutable
        || !($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))) {
        throw new TenantLifecycleInvalid('managed customer identity source timestamp is invalid');
    }
    try {
        $payload = mp_managed_customer_identity_v2_payload(
            (string)$v1Event['customer_id'],
            (int)$v1Event['source_version'],
            (string)$v1Event['display_name'],
            (string)$v1Event['status'],
            $identityTenantSlug,
            $weeklyReportEmail,
            $ownerInviteEmail,
            (string)$v1Event['event_id'],
            $occurredAt->getTimestamp(),
            (string)$v1Event['tenant_slug'],
            ($v1Event['schema_version'] ?? null) === MP_MANAGED_CUSTOMER_ADMITTED_SCHEMA_VERSION
                ? (string)$v1Event['admission'] : null
        );
    } catch (InvalidArgumentException $e) {
        throw new TenantLifecycleInvalid('managed customer identity projection facts are invalid');
    }
    if (!hash_equals((string)$v1Event['occurred_at'], (string)$payload['occurred_at'])) {
        throw new TenantLifecycleInvalid('managed customer identity source timestamp changed');
    }
    return $payload;
}

/** Prove that a bound customer's current identity event is byte-exact with its v1 source event. */
function mp_managed_customer_identity_assert_bound_event(
    PDO $pdo,
    int $tenantId,
    array $binding,
    array $v1Event
): void {
    $payload = mp_managed_customer_identity_payload_from_v1(
        $v1Event,
        (string)($binding['identity_tenant_slug'] ?? ''),
        $binding['weekly_report_email'],
        array_key_exists('owner_invite_email', $binding)
            && $binding['owner_invite_email'] !== null
                ? (string)$binding['owner_invite_email']
                : null
    );
    if (!mp_managed_customer_identity_binding_matches($binding, $payload)) {
        throw new TenantLifecycleInvalid('managed customer identity binding does not match its source');
    }
    $stored = mp_managed_customer_identity_event_lock(
        $pdo,
        $tenantId,
        (string)$payload['customer_id'],
        (string)$payload['event_id'],
        (int)$payload['source_version']
    );
    if ($stored === null
        || !hash_equals((string)($stored['payload_json'] ?? ''), mp_managed_customer_identity_payload_json($payload))) {
        throw new TenantLifecycleInvalid('managed customer identity lifecycle is not contiguous');
    }
}

/** @return array<string,mixed>|null */
function mp_managed_customer_identity_binding_for_client(
    PDO $pdo,
    int $tenantId,
    ?array $client
): ?array {
    $customerId = is_array($client) ? ($client['suite_customer_id'] ?? null) : null;
    $sourceVersion = is_array($client) ? (int)($client['suite_customer_version'] ?? 0) : 0;
    if (!is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId)
        || $sourceVersion < 1) {
        return null;
    }
    return mp_managed_customer_identity_binding_lock($pdo, $tenantId, $customerId);
}

/**
 * Create the local client, Safeharbor v1 event, permanent ID binding, and v2 event atomically.
 * Must be called by the explicit operator inside mp_active_tenant_write().
 *
 * @return array{client_id:int,customer_id:string,source_version:int,event_id:string,identity_outbox_id:int,identity_tenant_slug:string}
 */
function mp_managed_customer_identity_creation_replay(
    PDO $pdo, int $tenantId, string $name, string $slug, ?string $email, ?string $invite
): ?array {
    $provider = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
    $q = tenant_prepare($pdo, 'SELECT c.id,c.name,c.suite_customer_id,c.suite_customer_version,
            b.identity_tenant_slug,b.weekly_report_email,b.owner_invite_email,b.owner_role,
            i.id AS outbox_id,i.event_id,i.payload_json
        FROM clients c JOIN managed_customer_identity_bindings b
          ON b.tenant_id=c.tenant_id AND b.suite_customer_id=c.suite_customer_id
        JOIN managed_customer_identity_outbox i
          ON i.tenant_id=c.tenant_id AND i.suite_customer_id=c.suite_customer_id AND i.source_version=1
        WHERE c.tenant_id=? AND b.identity_tenant_slug=?'
        . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'), $tenantId);
    $q->execute([$tenantId, $slug]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) return null;
    $r = $rows[0];
    $event = json_decode((string)$r['payload_json'], true);
    if (count($rows) !== 1 || $r['name'] !== $name || (int)$r['suite_customer_version'] !== 1
        || $r['weekly_report_email'] !== $email || $r['owner_invite_email'] !== $invite
        || !is_array($event) || !mp_managed_customer_identity_v2_payload_valid($event)
        || !mp_managed_customer_identity_binding_matches($r, $event)
        || $event['display_name'] !== $name || $event['status'] !== 'active'
        || $event['provider_tenant_slug'] !== $provider || $event['event_id'] !== $r['event_id']) {
        throw new TenantLifecycleInvalid('The saved client differs from this review. Open the existing client to check its setup.');
    }
    $directory = mp_managed_customer_identity_v1_event($pdo, $tenantId, $provider,
        $r['suite_customer_id'], 1, $name, 'active');
    if ($directory['event_id'] !== $event['event_id']) throw new TenantLifecycleInvalid('Client setup history needs review.');
    return ['client_id'=>(int)$r['id'], 'customer_id'=>$r['suite_customer_id'], 'source_version'=>1,
        'event_id'=>$r['event_id'], 'identity_outbox_id'=>(int)$r['outbox_id'], 'identity_tenant_slug'=>$slug,
        'replayed'=>true,
        'admitted'=>mp_managed_customer_identity_version_admitted($pdo, $tenantId, $r['suite_customer_id'], 1, 'created')];
}

/**
 * Whether the bound, current, active provider tenant may record an explicit null-contact
 * (portal-only) identity. The house provider proves only that it is the current active tenant. Any
 * other provider must be the current admitted managed provider, read FOR SHARE so it holds for the
 * caller's create or restore transaction, and the admission artifact that generalizes the database
 * guards must be installed; before it, those guards still refuse every non-house null contact.
 */
function mp_managed_customer_identity_portal_only_admitted(PDO $pdo, int $tenantId, string $providerTenantSlug): bool
{
    if (!hash_equals(mp_managed_customer_active_tenant_slug($pdo, $tenantId), $providerTenantSlug)) return false;
    if ($providerTenantSlug === MP_MANAGED_CUSTOMER_IDENTITY_V2_PROVIDER_TENANT_SLUG) return true;
    require_once __DIR__ . '/suite_managed_provider.php';
    return suite_managed_provider($pdo, $providerTenantSlug, true) !== null
        && mp_managed_customer_identity_admission_paired($pdo);
}

/**
 * A null report address is the explicit portal-only choice; it never infers or invents a contact.
 * Only the canonical create-identity engine passes $admit: it then admits the new business on both
 * channels ('created') once the admission artifact is installed. Without the artifact, and for every
 * other caller (self-signup included), both events stay unadmitted and `admitted` says so.
 */
function mp_managed_customer_identity_create_client(
    PDO $pdo,
    int $tenantId,
    string $displayName,
    string $identityTenantSlug,
    ?string $weeklyReportEmail,
    ?string $ownerInviteEmail,
    string $notes = '',
    bool $admit = false
): array {
    $tenantSlug = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
    if (!mp_managed_customer_identity_v2_display_name_valid($displayName)
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)) {
        throw new TenantLifecycleInvalid('managed customer identity onboarding facts are invalid');
    }
    $portalOnly = $weeklyReportEmail === null;
    if ($portalOnly && ($ownerInviteEmail !== null
        || !mp_managed_customer_identity_portal_only_admitted($pdo, $tenantId, $tenantSlug))) {
        throw new TenantLifecycleInvalid('managed customer portal-only identity is not admitted for this provider');
    }
    $admit = $admit && mp_managed_customer_identity_admission_paired($pdo);
    $weeklyReportEmail = $portalOnly ? null : (mp_managed_customer_identity_v2_email($weeklyReportEmail) ?? '');
    $normalizedOwnerInviteEmail = $ownerInviteEmail === null
        ? null
        : mp_managed_customer_identity_v2_email($ownerInviteEmail);
    if ($weeklyReportEmail === '' || ($ownerInviteEmail !== null && $normalizedOwnerInviteEmail === null)) {
        throw new TenantLifecycleInvalid('managed customer identity onboarding email is invalid');
    }

    $clientId = mp_managed_customer_create_client($pdo, $tenantId, $displayName, $notes, $admit);
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    $customerId = is_array($client) ? ($client['suite_customer_id'] ?? null) : null;
    if (!is_array($client)
        || (int)($client['tenant_id'] ?? 0) !== $tenantId
        || !is_string($customerId)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || (int)($client['suite_customer_version'] ?? 0) !== 1
        || !hash_equals($displayName, (string)($client['name'] ?? ''))) {
        throw new TenantLifecycleInvalid('managed customer identity created client is inconsistent');
    }
    $v1Event = mp_managed_customer_identity_v1_event(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        1,
        $displayName,
        'active'
    );
    $payload = mp_managed_customer_identity_payload_from_v1(
        $v1Event,
        $identityTenantSlug,
        $weeklyReportEmail,
        $normalizedOwnerInviteEmail
    );
    $stored = mp_managed_customer_identity_store($pdo, $tenantId, $payload, null, $admit ? 'created' : null);
    if (($stored['outcome'] ?? null) !== 'created') {
        throw new TenantLifecycleInvalid('managed customer identity initial event was not created');
    }
    return [
        'client_id' => $clientId,
        'customer_id' => $customerId,
        'source_version' => 1,
        'event_id' => (string)$v1Event['event_id'],
        'identity_outbox_id' => (int)$stored['id'],
        'identity_tenant_slug' => $identityTenantSlug,
        'admitted' => $admit && ($stored['admission'] ?? null) === 'created',
    ];
}

/** @return list<array<string,mixed>> */
function mp_managed_customer_identity_upgrade_v1_history(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    string $customerId,
    int $sourceVersion,
    string $displayName
): array {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || $sourceVersion < 1 || $sourceVersion > MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade history is invalid');
    }
    mp_managed_customer_assert_active_sequence(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        $sourceVersion,
        $displayName
    );
    $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? tenant_prepare(
            $pdo,
            'SELECT * FROM managed_customer_outbox
              WHERE tenant_id = ? AND suite_customer_id = ? AND source_version <= ?
              ORDER BY source_version ASC',
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT * FROM managed_customer_outbox
              WHERE tenant_id = ? AND suite_customer_id = ? AND source_version <= ?
              ORDER BY source_version ASC FOR UPDATE',
            $tenantId
        );
    if ($statement->execute([$tenantId, $customerId, $sourceVersion]) !== true) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade history lookup failed');
    }
    $rows = $statement->fetchAll();
    if (count($rows) !== $sourceVersion) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade history is incomplete');
    }
    $events = [];
    $lastOccurredAt = null;
    foreach ($rows as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade history is out of order');
        }
        $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
        if (!hash_equals($customerId, (string)$event['customer_id'])
            || (int)$event['source_version'] !== $index + 1
            || ($index === 0 && $event['status'] !== 'active')
            || ($lastOccurredAt !== null && strcmp((string)$event['occurred_at'], $lastOccurredAt) < 0)) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade history conflicts');
        }
        $lastOccurredAt = (string)$event['occurred_at'];
        $events[] = $event;
    }
    $current = $events[$sourceVersion - 1] ?? null;
    if (!is_array($current) || $current['status'] !== 'active'
        || !hash_equals($displayName, (string)$current['display_name'])) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade target is not active');
    }
    return $events;
}

/** @return list<array<string,mixed>> */
function mp_managed_customer_identity_upgrade_existing_rows(
    PDO $pdo,
    int $tenantId,
    string $customerId
): array {
    $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? tenant_prepare(
            $pdo,
            'SELECT id,tenant_id,suite_customer_id,event_id,source_version,status,payload_json,
                    attempts,max_attempts,error_code,http_status,next_attempt_at,delivered_at,
                    dead_lettered_at,created_at
               FROM managed_customer_identity_outbox
              WHERE tenant_id = ? AND suite_customer_id = ? ORDER BY source_version ASC',
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT id,tenant_id,suite_customer_id,event_id,source_version,status,payload_json,
                    attempts,max_attempts,error_code,http_status,next_attempt_at,delivered_at,
                    dead_lettered_at,created_at
               FROM managed_customer_identity_outbox
              WHERE tenant_id = ? AND suite_customer_id = ? ORDER BY source_version ASC FOR UPDATE',
            $tenantId
        );
    if ($statement->execute([$tenantId, $customerId]) !== true) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade event lookup failed');
    }
    return $statement->fetchAll();
}

/** @return list<int> */
function mp_managed_customer_identity_upgrade_tenant_ids(PDO $pdo, int $requiredTenantId): array
{
    $statement = $pdo->query('SELECT id FROM tenants ORDER BY id ASC');
    if (!$statement instanceof PDOStatement) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade tenant registry lookup failed');
    }
    $tenantIds = [];
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $tenantId = (int)$value;
        if ($tenantId <= 0 || in_array($tenantId, $tenantIds, true)) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade tenant registry conflicts');
        }
        $tenantIds[] = $tenantId;
    }
    if (!in_array($requiredTenantId, $tenantIds, true)) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade tenant registry changed');
    }
    return $tenantIds;
}

/** @param list<int> $tenantIds @return list<array<string,mixed>> */
function mp_managed_customer_identity_upgrade_binding_keys(
    PDO $pdo,
    array $tenantIds,
    string $customerId,
    string $identityTenantSlug
): array {
    $rows = [];
    foreach ($tenantIds as $tenantId) {
        if (!is_int($tenantId) || $tenantId <= 0) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade tenant key is invalid');
        }
        $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? tenant_prepare(
                $pdo,
                'SELECT tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,
                        owner_invite_email,owner_role,created_at
                   FROM managed_customer_identity_bindings
                  WHERE tenant_id = ?
                    AND (suite_customer_id = ? OR identity_tenant_slug = ?)
                  ORDER BY suite_customer_id',
                $tenantId
            )
            : tenant_prepare(
                $pdo,
                'SELECT tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,
                        owner_invite_email,owner_role,created_at
                   FROM managed_customer_identity_bindings
                  WHERE tenant_id = ?
                    AND (suite_customer_id = ? OR identity_tenant_slug = ?)
                  ORDER BY suite_customer_id FOR UPDATE',
                $tenantId
            );
        if ($statement->execute([$tenantId, $customerId, $identityTenantSlug]) !== true) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade binding lookup failed');
        }
        foreach ($statement->fetchAll() as $row) $rows[] = $row;
    }
    return $rows;
}

/**
 * Global immutable-key probe. Both keys are globally unique in the protected schema, so an operator must
 * detect a conflicting tenant during plan as well as rely on the final database insert guard during apply.
 *
 * @param list<int> $tenantIds
 * @return array<string,mixed>|null
 */
function mp_managed_customer_identity_upgrade_event_key(
    PDO $pdo,
    array $tenantIds,
    string $customerId,
    string $eventId,
    int $sourceVersion
): ?array {
    $rows = [];
    foreach ($tenantIds as $tenantId) {
        if (!is_int($tenantId) || $tenantId <= 0) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade tenant key is invalid');
        }
        $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? tenant_prepare(
                $pdo,
                'SELECT id,tenant_id,suite_customer_id,event_id,source_version,status,payload_json,
                        attempts,max_attempts,error_code,http_status,next_attempt_at,delivered_at,
                        dead_lettered_at,created_at
                   FROM managed_customer_identity_outbox
                  WHERE tenant_id = ?
                    AND (event_id = ? OR (suite_customer_id = ? AND source_version = ?))
                  ORDER BY id ASC',
                $tenantId
            )
            : tenant_prepare(
                $pdo,
                'SELECT id,tenant_id,suite_customer_id,event_id,source_version,status,payload_json,
                        attempts,max_attempts,error_code,http_status,next_attempt_at,delivered_at,
                        dead_lettered_at,created_at
                   FROM managed_customer_identity_outbox
                  WHERE tenant_id = ?
                    AND (event_id = ? OR (suite_customer_id = ? AND source_version = ?))
                  ORDER BY id ASC FOR UPDATE',
                $tenantId
            );
        if ($statement->execute([$tenantId, $eventId, $customerId, $sourceVersion]) !== true) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade event-key lookup failed');
        }
        foreach ($statement->fetchAll() as $row) $rows[] = $row;
    }
    if (count($rows) > 1) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade event keys disagree');
    }
    return isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
}

function mp_managed_customer_identity_upgrade_queue_time_valid(mixed $value, bool $nullable): bool
{
    if ($value === null) return $nullable;
    if (!is_string($value)) return false;
    try {
        return mp_managed_customer_identity_queue_time($value) === $value;
    } catch (Throwable $e) {
        return false;
    }
}

/** Delivery columns may advance normally, but impossible or hand-edited combinations fail closed. */
function mp_managed_customer_identity_upgrade_delivery_state_valid(array $row): bool
{
    $attempts = (int)($row['attempts'] ?? -1);
    $maxAttempts = (int)($row['max_attempts'] ?? -1);
    $error = $row['error_code'] ?? null;
    $httpStatus = $row['http_status'] ?? null;
    $deliveredAt = $row['delivered_at'] ?? null;
    $deadLetteredAt = $row['dead_lettered_at'] ?? null;
    if ($attempts < 0 || $maxAttempts !== MP_MANAGED_CUSTOMER_MAX_ATTEMPTS
        || $attempts > $maxAttempts || !is_string($error)
        || ($httpStatus !== null && ((int)$httpStatus < 100 || (int)$httpStatus > 599))
        || !mp_managed_customer_identity_upgrade_queue_time_valid($row['next_attempt_at'] ?? null, false)
        || !mp_managed_customer_identity_upgrade_queue_time_valid($row['created_at'] ?? null, false)
        || !mp_managed_customer_identity_upgrade_queue_time_valid($deliveredAt, true)
        || !mp_managed_customer_identity_upgrade_queue_time_valid($deadLetteredAt, true)
        || ($deliveredAt !== null && $deadLetteredAt !== null)) {
        return false;
    }
    if ($deliveredAt !== null) {
        return $error === '' && (int)$httpStatus === 200;
    }
    $terminal = ['http_400','http_409','http_413','http_422','invalid_frozen_event'];
    if ($deadLetteredAt !== null) {
        if ($attempts < 1 || !in_array($error, $terminal, true)) return false;
        if (str_starts_with($error, 'http_')) return (int)$httpStatus === (int)substr($error, 5);
        return $httpStatus === null;
    }
    // A80: an exact-intent armed row keeps its counters and its prior observed status. With no
    // attempt yet it has never observed one; after attempts it may keep NULL or a valid prior status
    // (already range-checked above).
    if (mp_managed_customer_exact_armed($error)) return $attempts > 0 || $httpStatus === null;
    if ($attempts === 0) return $error === '' && $httpStatus === null;
    if ($error === '' || in_array($error, $terminal, true)) return false;
    return in_array($error, [
        'delivery_failed','transport_error','transport_unavailable','response_too_large',
        'invalid_response','http_100','http_101','http_102','http_103',
    ], true) || preg_match('/^http_[1-5][0-9]{2}$/D', $error) === 1;
}

/**
 * Bind one exact existing active customer to ID v2 without changing its client row or Safeharbor v1 history.
 * The complete immutable v1 lineage is mirrored so later rename/delete events remain contiguous. Exact
 * replay is a no-op; partial, cross-tenant, conflicting, or impossible delivery state refuses.
 *
 * @return array{outcome:string,client_id:int,customer_id:string,source_version:int,event_id:string,
 *   identity_outbox_id:int,identity_event_count:int,identity_tenant_slug:string}
 */
function mp_managed_customer_identity_upgrade_client(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    string $expectedCustomerId,
    string $expectedDisplayName,
    int $expectedSourceVersion,
    string $identityTenantSlug,
    ?string $weeklyReportEmail,
    ?string $ownerInviteEmail,
    bool $apply
): array {
    $tenantSlug = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
    $portalOnly = $weeklyReportEmail === null;
    $weeklyReportEmail = $portalOnly ? null : (mp_managed_customer_identity_v2_email($weeklyReportEmail) ?? '');
    $normalizedOwnerInviteEmail = $ownerInviteEmail === null
        ? null
        : mp_managed_customer_identity_v2_email($ownerInviteEmail);
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId || $clientId <= 0
        || !mp_managed_customer_uuidv4_valid($expectedCustomerId)
        || hash_equals(MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID, $expectedCustomerId)
        || !mp_managed_customer_identity_v2_display_name_valid($expectedDisplayName)
        || $expectedSourceVersion < 1
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)
        || $weeklyReportEmail === ''
        || ($portalOnly && ($ownerInviteEmail !== null || $tenantSlug !== '8west'))
        || ($ownerInviteEmail !== null && $normalizedOwnerInviteEmail === null)) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade facts are invalid');
    }

    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    if (!is_array($client) || mp_house_reclaim_client_row_reserved($client)
        || (int)($client['tenant_id'] ?? 0) !== $tenantId
        || !is_string($client['suite_customer_id'] ?? null)
        || !hash_equals($expectedCustomerId, (string)$client['suite_customer_id'])
        || !hash_equals($expectedDisplayName, (string)($client['name'] ?? ''))
        || (int)($client['suite_customer_version'] ?? 0) !== $expectedSourceVersion) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade target changed');
    }
    $v1Events = mp_managed_customer_identity_upgrade_v1_history(
        $pdo,
        $tenantId,
        $tenantSlug,
        $expectedCustomerId,
        $expectedSourceVersion,
        $expectedDisplayName
    );
    $payloads = array_map(
        static fn(array $event): array => mp_managed_customer_identity_payload_from_v1(
            $event,
            $identityTenantSlug,
            $weeklyReportEmail,
            $normalizedOwnerInviteEmail
        ),
        $v1Events
    );
    $tenantIds = mp_managed_customer_identity_upgrade_tenant_ids($pdo, $tenantId);
    $bindingKeys = mp_managed_customer_identity_upgrade_binding_keys(
        $pdo,
        $tenantIds,
        $expectedCustomerId,
        $identityTenantSlug
    );
    $binding = null;
    foreach ($bindingKeys as $candidate) {
        if (!is_array($candidate)
            || (int)($candidate['tenant_id'] ?? 0) !== $tenantId
            || !hash_equals($expectedCustomerId, (string)($candidate['suite_customer_id'] ?? ''))
            || !hash_equals($identityTenantSlug, (string)($candidate['identity_tenant_slug'] ?? ''))) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade binding conflicts');
        }
        if ($binding !== null) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade binding is ambiguous');
        }
        $binding = $candidate;
    }
    $existingRows = mp_managed_customer_identity_upgrade_existing_rows(
        $pdo,
        $tenantId,
        $expectedCustomerId
    );
    $eventKeyRows = [];
    foreach ($payloads as $payload) {
        $eventKeyRows[] = mp_managed_customer_identity_upgrade_event_key(
            $pdo,
            $tenantIds,
            $expectedCustomerId,
            (string)$payload['event_id'],
            (int)$payload['source_version']
        );
    }

    if ($binding !== null || $existingRows !== [] || array_filter($eventKeyRows) !== []) {
        if ($binding === null || count($existingRows) !== count($payloads)
            || !mp_managed_customer_identity_binding_matches($binding, $payloads[0])) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade is partial or conflicting');
        }
        foreach ($payloads as $index => $payload) {
            $row = $existingRows[$index] ?? null;
            $keyRow = $eventKeyRows[$index] ?? null;
            if (!is_array($row) || !is_array($keyRow)
                || (int)($row['id'] ?? 0) <= 0
                || (int)$row['id'] !== (int)($keyRow['id'] ?? 0)
                || (int)($row['tenant_id'] ?? 0) !== $tenantId
                || !hash_equals($expectedCustomerId, (string)($row['suite_customer_id'] ?? ''))
                || !hash_equals((string)$payload['event_id'], (string)($row['event_id'] ?? ''))
                || (int)($row['source_version'] ?? 0) !== (int)$payload['source_version']
                || !hash_equals((string)$payload['status'], (string)($row['status'] ?? ''))
                || !hash_equals(mp_managed_customer_identity_payload_json($payload), (string)($row['payload_json'] ?? ''))
                || !mp_managed_customer_identity_upgrade_delivery_state_valid($row)) {
                throw new TenantLifecycleInvalid('managed customer identity upgrade replay conflicts');
            }
        }
        $last = $existingRows[count($existingRows) - 1];
        return [
            'outcome' => 'existing',
            'client_id' => $clientId,
            'customer_id' => $expectedCustomerId,
            'source_version' => $expectedSourceVersion,
            'event_id' => (string)$payloads[$expectedSourceVersion - 1]['event_id'],
            'identity_outbox_id' => (int)$last['id'],
            'identity_event_count' => count($existingRows),
            'identity_tenant_slug' => $identityTenantSlug,
        ];
    }
    if (!$apply) {
        return [
            'outcome' => 'eligible',
            'client_id' => $clientId,
            'customer_id' => $expectedCustomerId,
            'source_version' => $expectedSourceVersion,
            'event_id' => (string)$payloads[$expectedSourceVersion - 1]['event_id'],
            'identity_outbox_id' => 0,
            'identity_event_count' => count($payloads),
            'identity_tenant_slug' => $identityTenantSlug,
        ];
    }

    $lastStored = null;
    foreach ($payloads as $payload) {
        // An ID4/ID5 mirror of an actual SH2 source carries its marker; an ID2/ID3 mirror carries none.
        $lastStored = mp_managed_customer_identity_store($pdo, $tenantId, $payload, null, $payload['admission'] ?? null);
        if (($lastStored['outcome'] ?? null) !== 'created') {
            throw new TenantLifecycleInvalid('managed customer identity upgrade event was not created');
        }
    }
    $readback = mp_managed_customer_identity_upgrade_existing_rows($pdo, $tenantId, $expectedCustomerId);
    if (count($readback) !== count($payloads)) {
        throw new TenantLifecycleInvalid('managed customer identity upgrade readback failed');
    }
    foreach ($readback as $index => $row) {
        if (!hash_equals(
            mp_managed_customer_identity_payload_json($payloads[$index]),
            (string)($row['payload_json'] ?? '')
        ) || !mp_managed_customer_identity_upgrade_delivery_state_valid($row)) {
            throw new TenantLifecycleInvalid('managed customer identity upgrade readback conflicts');
        }
    }
    return [
        'outcome' => 'created',
        'client_id' => $clientId,
        'customer_id' => $expectedCustomerId,
        'source_version' => $expectedSourceVersion,
        'event_id' => (string)$payloads[$expectedSourceVersion - 1]['event_id'],
        'identity_outbox_id' => (int)($lastStored['id'] ?? 0),
        'identity_event_count' => count($payloads),
        'identity_tenant_slug' => $identityTenantSlug,
    ];
}

/**
 * Mirror a rename only for an already-bound customer; unbound v1 behavior remains unchanged.
 *
 * @return array{renamed:bool,client_id:int,customer_id:string,source_version:int,event_id:?string,display_name:string}
 */
function mp_managed_customer_identity_rename_client(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    string $expectedDisplayName,
    int $expectedSourceVersion,
    string $newDisplayName
): array {
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    $binding = mp_managed_customer_identity_binding_for_client($pdo, $tenantId, $client);
    if ($binding === null) {
        return mp_managed_customer_rename_client(
            $pdo,
            $tenantId,
            $clientId,
            $expectedDisplayName,
            $expectedSourceVersion,
            $newDisplayName
        );
    }
    $tenantSlug = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
    $customerId = (string)($client['suite_customer_id'] ?? '');
    $currentState = mp_managed_customer_current_event($pdo, $tenantId, $tenantSlug, $client)['status'];
    $currentV1 = mp_managed_customer_identity_v1_event(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        (int)($client['suite_customer_version'] ?? 0),
        (string)($client['name'] ?? ''),
        $currentState
    );
    mp_managed_customer_identity_assert_bound_event($pdo, $tenantId, $binding, $currentV1);

    $result = mp_managed_customer_rename_client(
        $pdo,
        $tenantId,
        $clientId,
        $expectedDisplayName,
        $expectedSourceVersion,
        $newDisplayName
    );
    if (!$result['renamed']) return $result;
    $nextV1 = mp_managed_customer_identity_v1_event(
        $pdo,
        $tenantId,
        $tenantSlug,
        (string)$result['customer_id'],
        (int)$result['source_version'],
        (string)$result['display_name'],
        $currentState
    );
    $payload = mp_managed_customer_identity_payload_from_v1(
        $nextV1,
        (string)$binding['identity_tenant_slug'],
        $binding['weekly_report_email'],
        $binding['owner_invite_email'] === null ? null : (string)$binding['owner_invite_email']
    );
    $stored = mp_managed_customer_identity_store($pdo, $tenantId, $payload);
    if (($stored['outcome'] ?? null) !== 'created') {
        throw new TenantLifecycleInvalid('managed customer identity rename event was not created');
    }
    return $result;
}

/** Retained metadata changes mirror only an already-bound identity, never adopt one. */
function mp_managed_customer_identity_update_metadata(
    PDO $pdo, int $tenantId, int $clientId, int $expectedVersion,
    string $expectedName, string $expectedStatus, string $name, string $status, string $eventId
): array {
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    if ($client === null) throw new TenantLifecycleInvalid('managed customer target is unavailable');
    $binding = mp_managed_customer_identity_binding_for_client($pdo, $tenantId, $client);
    if ($binding !== null) {
        $slug = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
        $current = mp_managed_customer_current_event($pdo, $tenantId, $slug, $client);
        mp_managed_customer_identity_assert_bound_event($pdo, $tenantId, $binding, $current);
    }
    $result = mp_managed_customer_update_metadata($pdo, $tenantId, $clientId, $expectedVersion,
        $expectedName, $expectedStatus, $name, $status, $eventId);
    if ($binding !== null) {
        $payload = mp_managed_customer_identity_payload_from_v1($result, (string)$binding['identity_tenant_slug'],
            $binding['weekly_report_email'], $binding['owner_invite_email'] === null ? null : (string)$binding['owner_invite_email']);
        $stored = mp_managed_customer_identity_store($pdo, $tenantId, $payload);
        if (($stored['outcome'] ?? null) !== 'created') {
            throw new TenantLifecycleInvalid('managed customer identity metadata event was not created');
        }
    }
    return $result;
}

/**
 * Mirror deletion only for an already-bound customer; unbound/legacy v1 behavior stays unchanged.
 *
 * @return array{ok:bool,error:?string}
 */
function mp_managed_customer_identity_delete_client(PDO $pdo, int $tenantId, int $clientId): array
{
    $client = $clientId > 0 ? mp_managed_customer_lock_client($pdo, $tenantId, $clientId) : null;
    $binding = mp_managed_customer_identity_binding_for_client($pdo, $tenantId, $client);
    if ($binding === null) return mp_managed_customer_delete_client($pdo, $tenantId, $clientId);

    $tenantSlug = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
    $customerId = (string)($client['suite_customer_id'] ?? '');
    $sourceVersion = (int)($client['suite_customer_version'] ?? 0);
    $displayName = (string)($client['name'] ?? '');
    $currentV1 = mp_managed_customer_identity_v1_event(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        $sourceVersion,
        $displayName,
        'active'
    );
    mp_managed_customer_identity_assert_bound_event($pdo, $tenantId, $binding, $currentV1);

    $result = mp_managed_customer_delete_client($pdo, $tenantId, $clientId);
    if (!$result['ok']) return $result;
    $inactiveV1 = mp_managed_customer_identity_v1_event(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        $sourceVersion + 1,
        $displayName,
        'inactive'
    );
    $payload = mp_managed_customer_identity_payload_from_v1(
        $inactiveV1,
        (string)$binding['identity_tenant_slug'],
        $binding['weekly_report_email'],
        $binding['owner_invite_email'] === null ? null : (string)$binding['owner_invite_email']
    );
    $stored = mp_managed_customer_identity_store($pdo, $tenantId, $payload);
    if (($stored['outcome'] ?? null) !== 'created') {
        throw new TenantLifecycleInvalid('managed customer identity delete event was not created');
    }
    return $result;
}

/**
 * Same-UUID restore of one removed identity-bound customer. Under the locked permanent binding, the
 * complete v1 history and its exact v2 mirror, append the original-channel ACTIVE version and the
 * matching ID event with the same event id, version and time, or neither. Frozen onboarding facts,
 * earlier events and delivery evidence are never rewritten. After commit, an exact retry returns the
 * same restored version, event and identity outbox row. Caller owns mp_active_tenant_write().
 * Both channels share one occurrence ($occurredAt, default now), which must not precede the
 * latest retained event; a regressing retained chain refuses before any write.
 * Once the admission artifact is installed the restored version is admitted ('restored') on both
 * channels, from that version forward only. `admitted` reports the stored pair; a replay of an
 * earlier unadmitted restore stays unadmitted.
 *
 * @return array{outcome:string,client_id:int,customer_id:string,inactive_version:int,source_version:int,
 *   event_id:?string,display_name:string,history_sha256:string,identity_history_sha256:string,
 *   identity_outbox_id:int,identity_tenant_slug:string,identity_schema_version:int,admitted:bool,
 *   admits_on_apply:bool}
 */
function mp_managed_customer_identity_restore_client(
    PDO $pdo,
    int $tenantId,
    string $customerId,
    string $expectedDisplayName,
    int $expectedInactiveVersion,
    string $identityTenantSlug,
    bool $apply,
    ?int $occurredAt = null
): array {
    $occurredAt ??= time();
    $tenantSlug = mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId);
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || !mp_managed_customer_uuidv4_valid($customerId)
        || hash_equals(MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID, $customerId)
        || !mp_managed_customer_identity_v2_display_name_valid($expectedDisplayName)
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)) {
        throw new TenantLifecycleInvalid('managed customer identity restore facts are invalid');
    }
    $binding = mp_managed_customer_identity_binding_lock($pdo, $tenantId, $customerId);
    if ($binding === null || !hash_equals((string)$binding['identity_tenant_slug'], $identityTenantSlug)) {
        throw new TenantLifecycleInvalid('managed customer identity restore requires its permanent binding');
    }
    if ($binding['weekly_report_email'] === null
        && !mp_managed_customer_identity_portal_only_admitted($pdo, $tenantId, $tenantSlug)) {
        throw new TenantLifecycleInvalid('managed customer portal-only identity is not admitted for this provider');
    }
    $admit = mp_managed_customer_identity_admission_paired($pdo);
    $mirror = static function (array $event) use ($binding, $identityTenantSlug): array {
        $payload = mp_managed_customer_identity_payload_from_v1(
            $event,
            $identityTenantSlug,
            $binding['weekly_report_email'],
            $binding['owner_invite_email'] === null ? null : (string)$binding['owner_invite_email']
        );
        if (!mp_managed_customer_identity_binding_matches($binding, $payload)) {
            throw new TenantLifecycleInvalid('managed customer identity restore facts conflict');
        }
        return $payload;
    };

    $plan = mp_managed_customer_restore_locked(
        $pdo, $tenantId, $tenantSlug, $customerId, $expectedDisplayName, $expectedInactiveVersion, false, $occurredAt
    );
    $identityRows = mp_managed_customer_identity_upgrade_existing_rows($pdo, $tenantId, $customerId);
    if (count($identityRows) !== count($plan['events'])) {
        throw new TenantLifecycleInvalid('managed customer identity restore history is not mirrored');
    }
    foreach ($plan['events'] as $index => $event) {
        $row = $identityRows[$index];
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1
            || !hash_equals((string)$event['event_id'], (string)($row['event_id'] ?? ''))
            || !hash_equals(mp_managed_customer_identity_payload_json($mirror($event)), (string)($row['payload_json'] ?? ''))
            || !mp_managed_customer_identity_upgrade_delivery_state_valid($row)) {
            throw new TenantLifecycleInvalid('managed customer identity restore history conflicts');
        }
    }
    // A60: the schema of the actual frozen restored event (a completed replay reports its original
    // one), or of the event this apply would freeze; never the binding's initial mode alone.
    $portal = $binding['weekly_report_email'] === null;
    $identitySchema = $plan['outcome'] === 'existing'
        ? (int)(json_decode((string)($identityRows[$expectedInactiveVersion]['payload_json'] ?? ''), true)['schema_version'] ?? 0)
        : ($admit
            ? ($portal ? MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_PORTAL_SCHEMA_VERSION
                : MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_CONTACT_SCHEMA_VERSION)
            : ($portal ? MP_MANAGED_CUSTOMER_IDENTITY_PORTAL_SCHEMA_VERSION : MP_MANAGED_CUSTOMER_IDENTITY_V2_SCHEMA_VERSION));
    $result = [
        'identity_history_sha256' => mp_managed_customer_history_sha256(
            array_slice($identityRows, 0, $expectedInactiveVersion)
        ),
        'identity_outbox_id' => $plan['outcome'] === 'existing'
            ? (int)$identityRows[$expectedInactiveVersion]['id']
            : 0,
        'identity_tenant_slug' => $identityTenantSlug,
        'identity_schema_version' => $identitySchema,
        'admitted' => $plan['outcome'] === 'existing' && mp_managed_customer_identity_version_admitted(
            $pdo, $tenantId, $customerId, $expectedInactiveVersion + 1, 'restored'
        ),
        'admits_on_apply' => $admit,
    ];
    if ($plan['outcome'] !== 'eligible' || !$apply) {
        unset($plan['events']);
        return $plan + $result;
    }

    $restored = mp_managed_customer_restore_locked(
        $pdo, $tenantId, $tenantSlug, $customerId, $expectedDisplayName, $expectedInactiveVersion, true, $occurredAt,
        $admit
    );
    $restoredEvent = $restored['events'][$expectedInactiveVersion] ?? null;
    if (($restored['outcome'] ?? null) !== 'created' || !is_array($restoredEvent)
        || !hash_equals((string)$restored['history_sha256'], (string)$plan['history_sha256'])
        || $restoredEvent['event_id'] !== $restored['event_id'] || $restoredEvent['status'] !== 'active'
        || $restored['admission'] !== ($admit ? 'restored' : null)) {
        throw new TenantLifecycleInvalid('managed customer identity restore did not append its active version');
    }
    $restoredPayload = $mirror($restoredEvent);
    $stored = mp_managed_customer_identity_store($pdo, $tenantId, $restoredPayload, null, $admit ? 'restored' : null);
    if (($stored['outcome'] ?? null) !== 'created') {
        throw new TenantLifecycleInvalid('managed customer identity restore event was not created');
    }
    unset($restored['events']);
    return ['identity_outbox_id' => (int)$stored['id'], 'admitted' => $admit && $stored['admission'] === 'restored',
        'identity_schema_version' => (int)$restoredPayload['schema_version']]
        + $restored + $result;
}
