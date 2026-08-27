<?php
/**
 * Milepost-owned suite customer identity and durable customer-directory outbox.
 *
 * Ordinary client creation mints one lower-case UUIDv4 that is stable across the suite and freezes
 * an `active` v1 event in the same database transaction. Deletion freezes the next `inactive`
 * version before the local client row is removed. Delivery is deliberately separate, HTTPS-only,
 * HMAC-authenticated, and DEFAULT OFF; no customer page waits on a downstream application.
 *
 * Milepost remains the source only for this customer identifier and tenant/asset context. This
 * module does not create identity grants, financial records, tickets, or endpoint actions.
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';

const MP_MANAGED_CUSTOMER_SCHEMA_VERSION = 1;
const MP_MANAGED_CUSTOMER_SERVICE = 'milepost-customers';
const MP_MANAGED_CUSTOMER_SIGNING_CONTEXT = 'safeharbor-suite-customer-sync-v1';
const MP_MANAGED_CUSTOMER_MAX_ATTEMPTS = 10;
const MP_MANAGED_CUSTOMER_MAX_RESPONSE_BYTES = 8192;
const MP_MANAGED_CUSTOMER_RECEIVER_PATH = '/api/svc/customers.php';
const MP_MANAGED_CUSTOMER_BACKOFF_SECONDS = [60, 300, 900, 3600];

/** DEFAULT-OFF transport gate. Enqueue is intentionally independent of this switch. */
function mp_managed_customer_dispatch_enabled(): bool
{
    $raw = cfg('managed_customer_dispatch', []);
    return is_array($raw) && ($raw['enabled'] ?? null) === true;
}

/** RFC 4122 UUIDv4, lower-case, with no extension dependency. */
function mp_managed_customer_uuidv4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function mp_managed_customer_uuidv4_valid(string $value): bool
{
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
}

/** @return array<string,int|string> exact, version-frozen v1 wire object */
function mp_managed_customer_payload(
    string $tenantSlug,
    string $customerId,
    int $sourceVersion,
    string $displayName,
    string $status,
    string $eventId,
    ?int $occurredAt = null
): array {
    if (!mp_tenant_slug_valid($tenantSlug)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || !mp_managed_customer_uuidv4_valid($eventId)
        || $sourceVersion < 1
        || !in_array($status, ['active', 'inactive'], true)
        || $displayName === ''
        || trim($displayName) !== $displayName
        || mb_strlen($displayName, 'UTF-8') > 128
        || preg_match('/\p{Cc}/u', $displayName) === 1) {
        throw new InvalidArgumentException('invalid managed customer event');
    }

    return [
        'schema_version' => MP_MANAGED_CUSTOMER_SCHEMA_VERSION,
        'tenant_slug' => $tenantSlug,
        'customer_id' => $customerId,
        'source_version' => $sourceVersion,
        'display_name' => $displayName,
        'status' => $status,
        'event_id' => $eventId,
        'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $occurredAt ?? time()),
    ];
}

/** Exact frozen-event validator used immediately before network delivery. */
function mp_managed_customer_event_valid(array $event): bool
{
    $keys = array_keys($event);
    sort($keys);
    if ($keys !== [
        'customer_id', 'display_name', 'event_id', 'occurred_at',
        'schema_version', 'source_version', 'status', 'tenant_slug',
    ]) return false;
    if (($event['schema_version'] ?? null) !== MP_MANAGED_CUSTOMER_SCHEMA_VERSION
        || !is_string($event['tenant_slug'] ?? null)
        || !is_string($event['customer_id'] ?? null)
        || !is_int($event['source_version'] ?? null)
        || !is_string($event['display_name'] ?? null)
        || !is_string($event['status'] ?? null)
        || !is_string($event['event_id'] ?? null)
        || !is_string($event['occurred_at'] ?? null)) {
        return false;
    }
    try {
        mp_managed_customer_payload(
            $event['tenant_slug'],
            $event['customer_id'],
            $event['source_version'],
            $event['display_name'],
            $event['status'],
            $event['event_id']
        );
    } catch (Throwable $e) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i:s\Z',
        $event['occurred_at'],
        new DateTimeZone('UTC')
    );
    $errors = DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable
        && ($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))
        && $date->format('Y-m-d\TH:i:s\Z') === $event['occurred_at'];
}

/** Require the active-tenant transaction and return its immutable routing slug. */
function mp_managed_customer_tenant_slug(PDO $pdo, int $tenantId): string
{
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId) {
        throw new TenantLifecycleInvalid('managed customer write requires the bound tenant transaction');
    }
    $statement = $pdo->prepare("SELECT slug FROM tenants WHERE id = ? AND status = 'active'");
    if (!$statement instanceof PDOStatement || $statement->execute([$tenantId]) !== true) {
        throw new TenantLifecycleInvalid('managed customer tenant lookup failed');
    }
    $slug = $statement->fetchColumn();
    if (!is_string($slug) || !mp_tenant_slug_valid($slug)) {
        throw new TenantLifecycleInvalid('managed customer tenant is invalid');
    }
    return $slug;
}

/** Freeze an already-validated event. Caller owns the transaction. */
function mp_managed_customer_enqueue(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    string $customerId,
    int $sourceVersion,
    string $displayName,
    string $status,
    ?int $occurredAt = null
): string {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId) {
        throw new TenantLifecycleInvalid('managed customer enqueue requires the bound tenant transaction');
    }
    $eventId = mp_managed_customer_uuidv4();
    $payload = mp_managed_customer_payload(
        $tenantSlug,
        $customerId,
        $sourceVersion,
        $displayName,
        $status,
        $eventId,
        $occurredAt
    );
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    tenant_query(
        $pdo,
        'INSERT INTO managed_customer_outbox
            (tenant_id, suite_customer_id, event_id, source_version, status, payload_json,
             max_attempts, next_attempt_at)
         VALUES (?,?,?,?,?,?,?,?)',
        [
            $tenantId,
            $customerId,
            $eventId,
            $sourceVersion,
            $status,
            $raw,
            MP_MANAGED_CUSTOMER_MAX_ATTEMPTS,
            gmdate('Y-m-d H:i:s'),
        ],
        $tenantId
    );
    return $eventId;
}

/**
 * Create one ordinary Milepost client and its active customer-directory event atomically.
 * Must be called inside mp_active_tenant_write().
 */
function mp_managed_customer_create_client(PDO $pdo, int $tenantId, string $displayName, string $notes = ''): int
{
    if (mp_house_reclaim_client_name_reserved($tenantId, $displayName)) {
        throw new TenantLifecycleInvalid('reserved reclaim client is not a managed customer');
    }
    $tenantSlug = mp_managed_customer_tenant_slug($pdo, $tenantId);
    // Payload validation happens before either INSERT so malformed input cannot leave a local-only row.
    $customerId = mp_managed_customer_uuidv4();
    $eventId = mp_managed_customer_uuidv4();
    mp_managed_customer_payload($tenantSlug, $customerId, 1, $displayName, 'active', $eventId);

    tenant_query(
        $pdo,
        'INSERT INTO clients
            (tenant_id, name, notes, suite_customer_id, suite_customer_version)
         VALUES (?,?,?,?,?)',
        [$tenantId, $displayName, $notes, $customerId, 1],
        $tenantId
    );
    $clientId = (int)$pdo->lastInsertId();
    if ($clientId <= 0) throw new TenantLifecycleInvalid('managed customer client id is invalid');

    $payload = mp_managed_customer_payload($tenantSlug, $customerId, 1, $displayName, 'active', $eventId);
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    tenant_query(
        $pdo,
        'INSERT INTO managed_customer_outbox
            (tenant_id, suite_customer_id, event_id, source_version, status, payload_json,
             max_attempts, next_attempt_at)
         VALUES (?,?,?,?,?,?,?,?)',
        [
            $tenantId,
            $customerId,
            $eventId,
            1,
            'active',
            $raw,
            MP_MANAGED_CUSTOMER_MAX_ATTEMPTS,
            gmdate('Y-m-d H:i:s'),
        ],
        $tenantId
    );
    return $clientId;
}

/**
 * Delete an ordinary client only after freezing its inactive event. Legacy clients created before
 * this migration are adopted with active v1 and then inactive v2 in the same transaction, so a
 * downstream never sees an unexplained tombstone. The reserved reclaim row is always untouched.
 *
 * @return array{ok:bool,error:?string}
 */
function mp_managed_customer_delete_client(PDO $pdo, int $tenantId, int $clientId): array
{
    if ($clientId <= 0) return ['ok' => false, 'error' => 'Unknown client.'];
    $tenantSlug = mp_managed_customer_tenant_slug($pdo, $tenantId);
    $owned = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? tenant_prepare(
            $pdo,
            'SELECT c.id, c.tenant_id, c.name, c.notes, c.suite_customer_id,
                    c.suite_customer_version,
                    (SELECT COUNT(*) FROM agents a WHERE a.client_id = c.id) AS agent_count,
                    (SELECT COUNT(*) FROM enrollment_keys k WHERE k.client_id = c.id) AS key_count
               FROM clients c WHERE c.id = ? AND c.tenant_id = ?',
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT c.id, c.tenant_id, c.name, c.notes, c.suite_customer_id,
                    c.suite_customer_version,
                    (SELECT COUNT(*) FROM agents a WHERE a.client_id = c.id) AS agent_count,
                    (SELECT COUNT(*) FROM enrollment_keys k WHERE k.client_id = c.id) AS key_count
               FROM clients c WHERE c.id = ? AND c.tenant_id = ? FOR UPDATE',
            $tenantId
        );
    $owned->execute([$clientId, $tenantId]);
    $client = $owned->fetch();
    if (!is_array($client)) return ['ok' => false, 'error' => 'Unknown client.'];
    if (mp_house_reclaim_client_row_reserved($client)) {
        return ['ok' => false, 'error' => 'The reserved reclaim client cannot be deleted.'];
    }
    if ((int)$client['agent_count'] > 0 || (int)$client['key_count'] > 0) {
        return ['ok' => false, 'error' => 'Move every device and remove every enrollment key before deleting this client.'];
    }

    $customerId = (string)($client['suite_customer_id'] ?? '');
    $version = (int)($client['suite_customer_version'] ?? 0);
    $displayName = (string)$client['name'];
    if ($customerId === '' && $version === 0) {
        $customerId = mp_managed_customer_uuidv4();
        $version = 1;
        tenant_query(
            $pdo,
            'UPDATE clients SET suite_customer_id = ?, suite_customer_version = ?
              WHERE id = ? AND tenant_id = ? AND suite_customer_id IS NULL AND suite_customer_version = 0',
            [$customerId, $version, $clientId, $tenantId],
            $tenantId
        );
        mp_managed_customer_enqueue(
            $pdo,
            $tenantId,
            $tenantSlug,
            $customerId,
            $version,
            $displayName,
            'active'
        );
    } elseif (!mp_managed_customer_uuidv4_valid($customerId) || $version < 1) {
        throw new TenantLifecycleInvalid('managed customer identity is inconsistent');
    }

    $inactiveVersion = $version + 1;
    tenant_query(
        $pdo,
        'UPDATE clients SET suite_customer_version = ? WHERE id = ? AND tenant_id = ?',
        [$inactiveVersion, $clientId, $tenantId],
        $tenantId
    );
    mp_managed_customer_enqueue(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        $inactiveVersion,
        $displayName,
        'inactive'
    );
    $delete = tenant_prepare($pdo, 'DELETE FROM clients WHERE id = ? AND tenant_id = ?', $tenantId);
    $delete->execute([$clientId, $tenantId]);
    if ($delete->rowCount() !== 1) {
        throw new TenantLifecycleInvalid('managed customer deletion was not committed');
    }
    return ['ok' => true, 'error' => null];
}

/** Domain-separated HMAC shared only with the customer-directory receiver. */
function mp_managed_customer_sign_request(string $rawBody, string $secret, ?int $timestamp = null): array
{
    $timestamp = $timestamp ?? time();
    $base = MP_MANAGED_CUSTOMER_SIGNING_CONTEXT . "\n" . $timestamp . "\n" . $rawBody;
    return [
        'timestamp' => (string)$timestamp,
        'signature' => hash_hmac('sha256', $base, $secret),
    ];
}

/** Pure backoff: 1m, 5m, 15m, then 1h until the row dead-letters. */
function mp_managed_customer_backoff_seconds(int $attemptsAfterFailure): int
{
    if ($attemptsAfterFailure < 1) return MP_MANAGED_CUSTOMER_BACKOFF_SECONDS[0];
    return MP_MANAGED_CUSTOMER_BACKOFF_SECONDS[
        min($attemptsAfterFailure, count(MP_MANAGED_CUSTOMER_BACKOFF_SECONDS)) - 1
    ];
}

/**
 * Validate the receiver's terminal receipt. Only HTTP 200 and the exact five-key, strictly typed,
 * value-matching body marks delivery; redirects, broad 2xx responses, missing keys and extras fail.
 * Returns null on success or one bounded diagnostic code.
 */
function mp_managed_customer_validate_response(string $rawResponse, int $httpStatus, array $event): ?string
{
    if ($httpStatus !== 200) return 'http_' . max(0, min(999, $httpStatus));
    if (strlen($rawResponse) > MP_MANAGED_CUSTOMER_MAX_RESPONSE_BYTES) return 'response_too_large';
    try {
        $receipt = json_decode($rawResponse, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return 'invalid_response';
    }
    if (!is_array($receipt)) return 'invalid_response';
    $keys = array_keys($receipt);
    sort($keys);
    if ($keys !== ['customer_id', 'event_id', 'ok', 'source_version', 'status']) {
        return 'invalid_response';
    }
    if (($receipt['ok'] ?? null) !== true
        || !is_string($receipt['event_id'] ?? null)
        || !is_string($receipt['customer_id'] ?? null)
        || !is_int($receipt['source_version'] ?? null)
        || !is_string($receipt['status'] ?? null)
        || !hash_equals((string)($event['event_id'] ?? ''), $receipt['event_id'])
        || !hash_equals((string)($event['customer_id'] ?? ''), $receipt['customer_id'])
        || (int)($event['source_version'] ?? 0) !== $receipt['source_version']
        || !hash_equals((string)($event['status'] ?? ''), $receipt['status'])) {
        return 'invalid_response';
    }
    return null;
}

/** POST one frozen event. Response/error text is bounded and never stores the response body. */
function mp_managed_customer_post(string $rawBody, ?string &$error = null, ?int &$httpStatus = null): bool
{
    $rawConfig = cfg('managed_customer_dispatch', []);
    $config = is_array($rawConfig) ? $rawConfig : [];
    $endpoint = (string)($config['endpoint'] ?? '');
    $secret = (string)($config['hmac_secret'] ?? '');
    $parts = parse_url($endpoint);
    if (!is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || (string)($parts['host'] ?? '') === ''
        || (string)($parts['path'] ?? '') !== MP_MANAGED_CUSTOMER_RECEIVER_PATH
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || strlen($secret) < 32 || str_starts_with($secret, 'CHANGE_ME_')) {
        $error = 'invalid_configuration';
        return false;
    }
    if (!function_exists('curl_init')) {
        $error = 'transport_unavailable';
        return false;
    }
    try {
        $event = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $error = 'invalid_frozen_event';
        return false;
    }
    if (!is_array($event) || !mp_managed_customer_event_valid($event)) {
        $error = 'invalid_frozen_event';
        return false;
    }

    $signed = mp_managed_customer_sign_request($rawBody, $secret);
    $timeout = max(1, min(30, (int)($config['timeout_seconds'] ?? 12)));
    $response = '';
    $responseTooLarge = false;
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $rawBody,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-8W-Service: ' . MP_MANAGED_CUSTOMER_SERVICE,
            'X-8W-Timestamp: ' . $signed['timestamp'],
            'X-8W-Signature: ' . $signed['signature'],
        ],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$responseTooLarge): int {
            if (strlen($response) + strlen($chunk) > MP_MANAGED_CUSTOMER_MAX_RESPONSE_BYTES) {
                $responseTooLarge = true;
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($responseTooLarge) {
        $error = 'response_too_large';
        return false;
    }
    if ($ok === false) {
        $error = 'transport_error';
        return false;
    }
    $error = mp_managed_customer_validate_response($response, $httpStatus, $event);
    return $error === null;
}

/**
 * Drain due rows for the bound tenant. The earliest undelivered version for each customer is the
 * only eligible row, so an inactive event can never overtake its active predecessor.
 *
 * @param null|callable(string,?string&,?int&):bool $sender
 * @return array{due:int,sent:int,failed:int,dead:int}
 */
function mp_managed_customer_dispatch_due(PDO $pdo, int $limit = 10, ?callable $sender = null): array
{
    $sender = $sender ?? static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_post($rawBody, $error, $httpStatus);
    };
    $tenantId = tenant_require();
    $now = gmdate('Y-m-d H:i:s');
    $statement = tenant_prepare(
        $pdo,
        'SELECT o.* FROM managed_customer_outbox o
          WHERE o.tenant_id = ? AND o.delivered_at IS NULL AND o.dead_lettered_at IS NULL
            AND o.next_attempt_at <= ? AND o.attempts < o.max_attempts
            AND NOT EXISTS (
                SELECT 1 FROM managed_customer_outbox prior
                 WHERE prior.tenant_id = ? AND prior.suite_customer_id = o.suite_customer_id
                   AND prior.source_version < o.source_version AND prior.delivered_at IS NULL
            )
          ORDER BY o.id ASC LIMIT ' . max(1, min(100, $limit)),
        $tenantId
    );
    $statement->execute([$tenantId, $now, $tenantId]);
    $candidates = $statement->fetchAll();

    $result = ['due' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0];
    foreach ($candidates as $candidate) {
        $outcome = mp_active_tenant_write(
            $pdo,
            $tenantId,
            static function (PDO $transactionPdo) use ($candidate, $tenantId, $now, $sender): ?array {
                $lock = (string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                    ? tenant_prepare(
                        $transactionPdo,
                        'SELECT * FROM managed_customer_outbox
                          WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL
                            AND dead_lettered_at IS NULL AND next_attempt_at <= ?
                            AND attempts < max_attempts',
                        $tenantId
                    )
                    : tenant_prepare(
                        $transactionPdo,
                        'SELECT * FROM managed_customer_outbox
                          WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL
                            AND dead_lettered_at IS NULL AND next_attempt_at <= ?
                            AND attempts < max_attempts FOR UPDATE',
                        $tenantId
                    );
                $lock->execute([(int)$candidate['id'], $tenantId, $now]);
                $row = $lock->fetch();
                if (!is_array($row)) return null;

                $error = null;
                $httpStatus = null;
                if ($sender((string)$row['payload_json'], $error, $httpStatus)) {
                    tenant_query(
                        $transactionPdo,
                        "UPDATE managed_customer_outbox
                            SET delivered_at = ?, last_error = '', last_http_status = ?
                          WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL",
                        [gmdate('Y-m-d H:i:s'), $httpStatus, (int)$row['id'], $tenantId],
                        $tenantId
                    );
                    return ['sent' => true, 'dead' => false];
                }

                $attempts = (int)$row['attempts'] + 1;
                $dead = $attempts >= (int)$row['max_attempts'];
                $next = gmdate('Y-m-d H:i:s', time() + mp_managed_customer_backoff_seconds($attempts));
                tenant_query(
                    $transactionPdo,
                    'UPDATE managed_customer_outbox
                        SET attempts = ?, last_error = ?, last_http_status = ?, next_attempt_at = ?,
                            dead_lettered_at = ?
                      WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL AND dead_lettered_at IS NULL',
                    [
                        $attempts,
                        mb_substr((string)($error ?? 'delivery_failed'), 0, 64),
                        $httpStatus,
                        $next,
                        $dead ? gmdate('Y-m-d H:i:s') : null,
                        (int)$row['id'],
                        $tenantId,
                    ],
                    $tenantId
                );
                return ['sent' => false, 'dead' => $dead];
            }
        );
        if ($outcome === null) continue;
        $result['due']++;
        if ($outcome['sent']) {
            $result['sent']++;
        } else {
            $result['failed']++;
            if ($outcome['dead']) $result['dead']++;
        }
    }
    return $result;
}
