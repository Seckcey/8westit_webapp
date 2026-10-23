<?php
/**
 * Default-off delivery for Milepost's immutable managed-customer identity v2 outbox.
 *
 * This worker may copy one already-frozen identity event to 8 West ID's receipt-only
 * endpoint. It cannot create an ID tenant, user, invite, role, product grant, report,
 * invoice, ticket, or endpoint action. Ambiguous outcomes are retried with the exact
 * same raw bytes, and later source versions cannot overtake an unconfirmed predecessor.
 */
declare(strict_types=1);

require_once __DIR__ . '/managed_customer_identity.php';

const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_SERVICE = 'milepost-customers';
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_SIGNING_CONTEXT =
    '8west-id-milepost-customer-provision-v2';
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_RECEIPT_CONTEXT =
    '8west-id-milepost-customer-receipt-v1';
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_HOST = 'id.8westit.com';
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_PATH =
    '/api/svc/milepost-customer-provision-v2.php';
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_RESPONSE_BYTES = 8192;
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_ALLOWLIST_ENTRIES = 256;
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS = 1024;
const MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_BACKOFF_SECONDS = [60, 300, 900, 3600];

/** A missing, malformed, or non-boolean switch is OFF. */
function mp_managed_customer_identity_dispatch_enabled_from(mixed $raw): bool
{
    return is_array($raw) && ($raw['enabled'] ?? null) === true;
}

function mp_managed_customer_identity_dispatch_enabled(): bool
{
    return mp_managed_customer_identity_dispatch_enabled_from(
        cfg('managed_customer_identity_dispatch', [])
    );
}

/**
 * Parse the two-stage release allowlist without normalizing or guessing.
 *
 * @return array{tenant_slugs:list<string>,customer_ids:list<string>,tenant_wide_slugs:list<string>}|null
 */
function mp_managed_customer_identity_dispatch_allowlists_from(mixed $raw): ?array
{
    if (!is_array($raw)) return null;
    $tenantSlugs = $raw['tenant_slugs'] ?? [];
    $customerIds = $raw['customer_ids'] ?? [];
    $tenantWideSlugs = $raw['tenant_wide_slugs'] ?? [];
    if (!is_array($tenantSlugs) || !array_is_list($tenantSlugs)
        || !is_array($customerIds) || !array_is_list($customerIds)
        || !is_array($tenantWideSlugs) || !array_is_list($tenantWideSlugs)
        || count($tenantSlugs) > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_ALLOWLIST_ENTRIES
        || count($customerIds) > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_ALLOWLIST_ENTRIES
        || count($tenantWideSlugs) > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_ALLOWLIST_ENTRIES) {
        return null;
    }

    $seenTenants = [];
    foreach ($tenantSlugs as $tenantSlug) {
        if (!is_string($tenantSlug)
            || $tenantSlug !== MP_MANAGED_CUSTOMER_IDENTITY_V2_PROVIDER_TENANT_SLUG
            || isset($seenTenants[$tenantSlug])) {
            return null;
        }
        $seenTenants[$tenantSlug] = true;
    }

    $seenCustomers = [];
    foreach ($customerIds as $customerId) {
        if (!is_string($customerId)
            || !mp_managed_customer_uuidv4_valid($customerId)
            || $customerId === MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID
            || isset($seenCustomers[$customerId])) {
            return null;
        }
        $seenCustomers[$customerId] = true;
    }

    $seenTenantWide = [];
    foreach ($tenantWideSlugs as $tenantSlug) {
        if (!is_string($tenantSlug) || !isset($seenTenants[$tenantSlug])
            || isset($seenTenantWide[$tenantSlug])) {
            return null;
        }
        $seenTenantWide[$tenantSlug] = true;
    }

    return [
        'tenant_slugs' => $tenantSlugs,
        'customer_ids' => $customerIds,
        'tenant_wide_slugs' => $tenantWideSlugs,
    ];
}

/** @return array{tenant_slugs:list<string>,customer_ids:list<string>,tenant_wide_slugs:list<string>} */
function mp_managed_customer_identity_dispatch_allowlists_required(): array
{
    $allowlists = mp_managed_customer_identity_dispatch_allowlists_from(
        cfg('managed_customer_identity_dispatch', [])
    );
    if ($allowlists === null) {
        throw new TenantLifecycleInvalid('managed customer identity dispatch allowlists are invalid');
    }
    return $allowlists;
}

/**
 * Prefer one exact customer canary; tenant-wide delivery is a separate later switch.
 *
 * @param array{tenant_slugs:list<string>,customer_ids:list<string>,tenant_wide_slugs:list<string>} $allowlists
 * @return 'customer'|'tenant_wide'|null
 */
function mp_managed_customer_identity_dispatch_route(
    array $allowlists,
    string $tenantSlug,
    string $customerId
): ?string {
    if (!in_array($tenantSlug, $allowlists['tenant_slugs'], true)) return null;
    if (in_array($customerId, $allowlists['customer_ids'], true)) return 'customer';
    return in_array($tenantSlug, $allowlists['tenant_wide_slugs'], true)
        ? 'tenant_wide'
        : null;
}

/** @return array{endpoint:string,hmac_secret:string,timeout_seconds:int}|null */
function mp_managed_customer_identity_dispatch_transport_from(mixed $raw): ?array
{
    if (!is_array($raw)) return null;
    $endpoint = $raw['endpoint'] ?? null;
    $secret = $raw['hmac_secret'] ?? null;
    $timeout = $raw['timeout_seconds'] ?? 12;
    if (!is_string($endpoint) || !is_string($secret) || !is_int($timeout)
        || $timeout < 1 || $timeout > 30
        || preg_match('/^[0-9a-f]{64}$/D', $secret) !== 1) {
        return null;
    }
    $parts = parse_url($endpoint);
    if (!is_array($parts)
        || (string)($parts['scheme'] ?? '') !== 'https'
        || (string)($parts['host'] ?? '') !== MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_HOST
        || (string)($parts['path'] ?? '') !== MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_PATH
        || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    return [
        'endpoint' => $endpoint,
        'hmac_secret' => $secret,
        'timeout_seconds' => $timeout,
    ];
}

/** @return array{endpoint:string,hmac_secret:string,timeout_seconds:int}|null */
function mp_managed_customer_identity_dispatch_transport(): ?array
{
    return mp_managed_customer_identity_dispatch_transport_from(
        cfg('managed_customer_identity_dispatch', [])
    );
}

/**
 * Build the dedicated worker connection without accepting a second host/schema authority.
 *
 * The worker reuses only the portal's protected host, port, schema, and charset facts. Its
 * username and password are separate, mandatory secrets inside the dispatch block, so an
 * enabled worker can never silently fall back to the portal-wide database principal.
 *
 * @return array{host:string,port:?int,name:string,charset:string,user:string,pass:string}|null
 */
function mp_managed_customer_identity_dispatch_database_config_from(
    mixed $dispatch,
    mixed $database
): ?array {
    if (!is_array($dispatch) || !is_array($database)) return null;

    $host = $database['host'] ?? null;
    $name = $database['name'] ?? null;
    $charset = $database['charset'] ?? null;
    $portRaw = $database['port'] ?? null;
    $portalUser = $database['user'] ?? null;
    $portalPass = $database['pass'] ?? null;
    $user = $dispatch['db_user'] ?? null;
    $pass = $dispatch['db_pass'] ?? null;

    if (!is_string($host) || preg_match('/^[A-Za-z0-9_.:-]{1,255}$/D', $host) !== 1
        || !is_string($name) || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) !== 1
        || $charset !== 'utf8mb4'
        || !is_string($portalUser) || !is_string($portalPass)
        || !is_string($user) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $user) !== 1
        || !is_string($pass) || strlen($pass) < 32 || strlen($pass) > 512
        || preg_match('/[\x00-\x1F\x7F]/D', $pass) === 1
        || hash_equals($portalUser, $user) || hash_equals($portalPass, $pass)) {
        return null;
    }

    $port = null;
    if ($portRaw !== null && $portRaw !== '') {
        if (is_int($portRaw)) {
            $port = $portRaw;
        } elseif (is_string($portRaw) && preg_match('/^[0-9]{1,5}$/D', $portRaw) === 1) {
            $port = (int)$portRaw;
        } else {
            return null;
        }
        if ($port < 1 || $port > 65535) return null;
    }

    return [
        'host' => $host,
        'port' => $port,
        'name' => $name,
        'charset' => $charset,
        'user' => $user,
        'pass' => $pass,
    ];
}

/** Open only the dedicated, least-privilege identity-delivery connection. */
function mp_managed_customer_identity_dispatch_database(): PDO
{
    $database = mp_managed_customer_identity_dispatch_database_config_from(
        cfg('managed_customer_identity_dispatch', []),
        cfg('db', [])
    );
    if ($database === null) {
        throw new TenantLifecycleInvalid(
            'managed customer identity dispatch database configuration is invalid'
        );
    }

    $port = $database['port'] === null ? '' : ';port=' . $database['port'];
    $dsn = 'mysql:host=' . $database['host'] . $port
        . ';dbname=' . $database['name'] . ';charset=' . $database['charset'];
    $pdo = new PDO($dsn, $database['user'], $database['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

/** Domain-separated HMAC that exactly matches the 8 West ID v2 receiver. */
function mp_managed_customer_identity_sign_request(
    string $rawBody,
    string $secret,
    ?int $timestamp = null
): array {
    $timestamp ??= time();
    $base = MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_SIGNING_CONTEXT
        . "\n" . $timestamp . "\n" . $rawBody;
    return [
        'timestamp' => (string)$timestamp,
        'signature' => hash_hmac('sha256', $base, $secret),
    ];
}

function mp_managed_customer_identity_backoff_seconds(int $attemptsAfterFailure): int
{
    if ($attemptsAfterFailure < 1) {
        return MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_BACKOFF_SECONDS[0];
    }
    return MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_BACKOFF_SECONDS[
        min($attemptsAfterFailure, count(MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_BACKOFF_SECONDS)) - 1
    ];
}

/** Deterministic durable receipt expected from 8 West ID for these exact bytes. */
function mp_managed_customer_identity_expected_receipt_id(string $rawBody, array $event): string
{
    $canonical = mp_managed_customer_identity_payload_json($event);
    return hash(
        'sha256',
        MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_RECEIPT_CONTEXT . "\n"
            . hash('sha256', $rawBody) . "\n" . $canonical
    );
}

/** Only an exact, value-matching, deterministic receipt is success. */
function mp_managed_customer_identity_validate_response(
    string $rawResponse,
    int $httpStatus,
    string $rawBody,
    array $event
): ?string {
    if ($httpStatus !== 200) return 'http_' . max(0, min(999, $httpStatus));
    if (strlen($rawResponse) > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_RESPONSE_BYTES) {
        return 'response_too_large';
    }
    try {
        $receipt = json_decode($rawResponse, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return 'invalid_response';
    }
    if (!is_array($receipt)) return 'invalid_response';
    $keys = array_keys($receipt);
    sort($keys, SORT_STRING);
    if ($keys !== [
        'customer_id', 'event_id', 'identity_tenant_slug', 'ok', 'provider_tenant_slug',
        'receipt_id', 'schema_version', 'source_version', 'status',
    ]) {
        return 'invalid_response';
    }
    $expectedReceipt = mp_managed_customer_identity_expected_receipt_id($rawBody, $event);
    if (($receipt['ok'] ?? null) !== true
        || ($receipt['schema_version'] ?? null) !== $event['schema_version']
        || !is_string($receipt['provider_tenant_slug'] ?? null)
        || !is_string($receipt['customer_id'] ?? null)
        || !is_int($receipt['source_version'] ?? null)
        || !is_string($receipt['event_id'] ?? null)
        || !is_string($receipt['status'] ?? null)
        || !is_string($receipt['identity_tenant_slug'] ?? null)
        || !is_string($receipt['receipt_id'] ?? null)
        || !hash_equals((string)$event['provider_tenant_slug'], $receipt['provider_tenant_slug'])
        || !hash_equals((string)$event['customer_id'], $receipt['customer_id'])
        || (int)$event['source_version'] !== $receipt['source_version']
        || !hash_equals((string)$event['event_id'], $receipt['event_id'])
        || !hash_equals((string)$event['status'], $receipt['status'])
        || !hash_equals((string)$event['identity_tenant_slug'], $receipt['identity_tenant_slug'])
        || !hash_equals($expectedReceipt, $receipt['receipt_id'])) {
        return 'invalid_response';
    }
    return null;
}

/** Decode and prove both the duplicated outbox fields and immutable binding facts. */
function mp_managed_customer_identity_delivery_event_from_row(
    array $row,
    int $tenantId,
    string $tenantSlug
): array {
    try {
        $event = json_decode((string)($row['payload_json'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new TenantLifecycleInvalid('managed customer identity frozen event is invalid');
    }
    $binding = [
        'tenant_id' => $row['binding_tenant_id'] ?? null,
        'suite_customer_id' => $row['binding_customer_id'] ?? null,
        'identity_tenant_slug' => $row['binding_identity_tenant_slug'] ?? null,
        'weekly_report_email' => $row['binding_weekly_report_email'] ?? null,
        'owner_invite_email' => $row['binding_owner_invite_email'] ?? null,
        'owner_role' => $row['binding_owner_role'] ?? null,
    ];
    if (!is_array($event) || !mp_managed_customer_identity_v2_payload_valid($event)
        || (int)($row['tenant_id'] ?? 0) !== $tenantId
        || (int)($binding['tenant_id'] ?? 0) !== $tenantId
        || !hash_equals($tenantSlug, (string)$event['provider_tenant_slug'])
        || !is_string($row['suite_customer_id'] ?? null)
        || !is_string($row['event_id'] ?? null)
        || !is_string($row['status'] ?? null)
        || !hash_equals((string)$row['suite_customer_id'], (string)$event['customer_id'])
        || !hash_equals((string)$row['event_id'], (string)$event['event_id'])
        || (int)($row['source_version'] ?? 0) !== (int)$event['source_version']
        || !hash_equals((string)$row['status'], (string)$event['status'])
        || !mp_managed_customer_identity_binding_matches($binding, $event)
        // A60: an ID4/ID5 body's `admission` must be the row's stored marker; ID2/ID3 bodies are
        // sent as frozen and never enriched from the marker.
        || (array_key_exists('admission', $event) && ($row['admission'] ?? null) !== $event['admission'])) {
        throw new TenantLifecycleInvalid('managed customer identity frozen event is inconsistent');
    }
    return $event;
}

/** Read one immutable binding under a shared lock using SELECT privilege only. */
function mp_managed_customer_identity_delivery_binding_row(
    PDO $pdo,
    int $tenantId,
    string $customerId
): array {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || !mp_managed_customer_uuidv4_valid($customerId)) {
        throw new TenantLifecycleInvalid('managed customer identity binding read is invalid');
    }
    $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? tenant_prepare(
            $pdo,
            'SELECT b.tenant_id AS binding_tenant_id,
                    b.suite_customer_id AS binding_customer_id,
                    b.identity_tenant_slug AS binding_identity_tenant_slug,
                    b.weekly_report_email AS binding_weekly_report_email,
                    b.owner_invite_email AS binding_owner_invite_email,
                    b.owner_role AS binding_owner_role
               FROM managed_customer_identity_bindings b
              WHERE b.tenant_id=? AND b.suite_customer_id=?',
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT b.tenant_id AS binding_tenant_id,
                    b.suite_customer_id AS binding_customer_id,
                    b.identity_tenant_slug AS binding_identity_tenant_slug,
                    b.weekly_report_email AS binding_weekly_report_email,
                    b.owner_invite_email AS binding_owner_invite_email,
                    b.owner_role AS binding_owner_role
               FROM managed_customer_identity_bindings b
              WHERE b.tenant_id=? AND b.suite_customer_id=? FOR SHARE',
            $tenantId
        );
    $statement->execute([$tenantId, $customerId]);
    $binding = $statement->fetch();
    if (!is_array($binding)) {
        throw new TenantLifecycleInvalid('managed customer identity binding is missing');
    }
    return $binding;
}

/**
 * Hold an active tenant shared lock through one outbound attempt.
 *
 * `FOR SHARE` conflicts with lifecycle's `FOR UPDATE` while requiring only SELECT on the tenant
 * registry. A local commit failure after a remote receipt remains safe: the immutable event is
 * retried and ID returns the same deterministic receipt.
 */
function mp_managed_customer_identity_delivery_transaction(
    PDO $pdo,
    int $tenantId,
    callable $work
): mixed {
    if ($tenantId <= 0 || tenant_require() !== $tenantId || $pdo->inTransaction()) {
        throw new TenantLifecycleInvalid('managed customer identity delivery transaction is invalid');
    }
    if (!$pdo->beginTransaction() || !$pdo->inTransaction()) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw new TenantLifecycleInvalid('managed customer identity delivery transaction could not start');
    }
    try {
        $tenant = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $pdo->prepare('SELECT slug,status FROM tenants WHERE id=?')
            : $pdo->prepare('SELECT slug,status FROM tenants WHERE id=? FOR SHARE');
        if (!$tenant instanceof PDOStatement || $tenant->execute([$tenantId]) !== true) {
            throw new TenantLifecycleInvalid('managed customer identity tenant lookup failed');
        }
        $row = $tenant->fetch();
        if (!is_array($row) || ($row['status'] ?? null) !== 'active'
            || ($row['slug'] ?? null) !== mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId)) {
            throw new TenantLifecycleInvalid('managed customer identity tenant is not active provider');
        }
        $result = $work($pdo, (string)$row['slug']);
        if (!$pdo->commit()) {
            throw new TenantLifecycleInvalid('managed customer identity delivery transaction could not commit');
        }
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Lock and prove a complete, contiguous history before any version may reach the network.
 *
 * Earlier rows must already have a receipt. Only an immutable semantic refusal may dead-letter and
 * block a lineage; repairable transport, receiver-gate, and authentication failures remain pending
 * on a bounded one-hour retry ceiling until the same exact bytes receive their deterministic receipt.
 */
function mp_managed_customer_identity_prove_delivery_lineage(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $candidate
): void {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId) {
        throw new TenantLifecycleInvalid('managed customer identity lineage requires a tenant transaction');
    }
    $customerId = $candidate['suite_customer_id'] ?? null;
    $candidateVersion = (int)($candidate['source_version'] ?? 0);
    if (!is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId)
        || $candidateVersion < 1
        || $candidateVersion > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS) {
        throw new TenantLifecycleInvalid('managed customer identity lineage is invalid');
    }
    $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? tenant_prepare(
            $pdo,
            'SELECT o.*,
                    b.tenant_id AS binding_tenant_id,
                    b.suite_customer_id AS binding_customer_id,
                    b.identity_tenant_slug AS binding_identity_tenant_slug,
                    b.weekly_report_email AS binding_weekly_report_email,
                    b.owner_invite_email AS binding_owner_invite_email,
                    b.owner_role AS binding_owner_role
               FROM managed_customer_identity_outbox o
               JOIN managed_customer_identity_bindings b
                 ON b.tenant_id=o.tenant_id AND b.suite_customer_id=o.suite_customer_id
              WHERE o.tenant_id=? AND b.tenant_id=?
                AND o.suite_customer_id=? AND o.source_version<=?
              ORDER BY o.source_version ASC LIMIT '
                . (MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS + 1),
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT o.*,
                    b.tenant_id AS binding_tenant_id,
                    b.suite_customer_id AS binding_customer_id,
                    b.identity_tenant_slug AS binding_identity_tenant_slug,
                    b.weekly_report_email AS binding_weekly_report_email,
                    b.owner_invite_email AS binding_owner_invite_email,
                    b.owner_role AS binding_owner_role
               FROM managed_customer_identity_outbox o
               JOIN managed_customer_identity_bindings b
                 ON b.tenant_id=o.tenant_id AND b.suite_customer_id=o.suite_customer_id
              WHERE o.tenant_id=? AND b.tenant_id=?
                AND o.suite_customer_id=? AND o.source_version<=?
              ORDER BY o.source_version ASC LIMIT '
                . (MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS + 1) . ' FOR SHARE',
            $tenantId
        );
    $statement->execute([$tenantId, $tenantId, $customerId, $candidateVersion]);
    $lineage = $statement->fetchAll();
    if (count($lineage) !== $candidateVersion) {
        throw new TenantLifecycleInvalid('managed customer identity lineage has a version gap');
    }

    $first = null;
    $lastOccurredAt = null;
    foreach ($lineage as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) {
            throw new TenantLifecycleInvalid('managed customer identity lineage is out of order');
        }
        $event = mp_managed_customer_identity_delivery_event_from_row(
            $row,
            $tenantId,
            $tenantSlug
        );
        $first ??= $event;
        if ($index === 0 && $event['status'] !== 'active') {
            throw new TenantLifecycleInvalid('managed customer identity lineage lacks active version one');
        }
        if (!hash_equals((string)$first['identity_tenant_slug'], (string)$event['identity_tenant_slug'])
            || $first['weekly_report_email'] !== $event['weekly_report_email']
            || $first['owner_invite_email'] !== $event['owner_invite_email']
            || !hash_equals((string)$first['owner_role'], (string)$event['owner_role'])
            || ($lastOccurredAt !== null && strcmp((string)$event['occurred_at'], $lastOccurredAt) < 0)) {
            throw new TenantLifecycleInvalid('managed customer identity lineage facts changed');
        }
        $lastOccurredAt = (string)$event['occurred_at'];
        $isCandidate = $index === $candidateVersion - 1;
        if (!$isCandidate && (($row['delivered_at'] ?? null) === null
            || ($row['dead_lettered_at'] ?? null) !== null)) {
            throw new TenantLifecycleInvalid('managed customer identity lineage is not delivered in order');
        }
        if ($isCandidate
            && ((int)($row['id'] ?? 0) !== (int)($candidate['id'] ?? 0)
                || !hash_equals((string)($row['event_id'] ?? ''), (string)($candidate['event_id'] ?? '')))) {
            throw new TenantLifecycleInvalid('managed customer identity delivery candidate changed');
        }
    }
}

/**
 * Durable admission of one locked identity candidate, read from the identity outbox alone so the
 * restricted worker's existing SELECT grant suffices. An invalid or absent marker admits nothing.
 */
function mp_managed_customer_identity_admitted_locked(PDO $pdo, int $tenantId, array $row): bool
{
    $customerId = $row['suite_customer_id'] ?? null;
    $version = (int)($row['source_version'] ?? 0);
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId || !is_string($customerId)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || $version < 1 || $version > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS) {
        return false;
    }
    $query = tenant_prepare(
        $pdo,
        'SELECT source_version, status, admission FROM managed_customer_identity_outbox
          WHERE tenant_id = ? AND suite_customer_id = ? AND source_version <= ?
          ORDER BY source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS + 1),
        $tenantId
    );
    $query->execute([$tenantId, $customerId, $version]);
    $rows = $query->fetchAll();
    return count($rows) === $version && mp_managed_customer_admission_lineage($rows) === true;
}

/** POST one exact frozen event without redirects or response-body logging. */
function mp_managed_customer_identity_post(
    string $rawBody,
    ?string &$error = null,
    ?int &$httpStatus = null
): bool {
    $transport = mp_managed_customer_identity_dispatch_transport();
    if ($transport === null) { $error = 'invalid_configuration'; return false; }
    if (!function_exists('curl_init')) { $error = 'transport_unavailable'; return false; }
    try {
        $event = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $error = 'invalid_frozen_event';
        return false;
    }
    if (!is_array($event) || !mp_managed_customer_identity_v2_payload_valid($event)) {
        $error = 'invalid_frozen_event';
        return false;
    }

    $signed = mp_managed_customer_identity_sign_request($rawBody, $transport['hmac_secret']);
    $response = '';
    $responseTooLarge = false;
    $timeout = $transport['timeout_seconds'];
    $ch = curl_init($transport['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $rawBody,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-8W-Service: ' . MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_SERVICE,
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
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (
            &$response,
            &$responseTooLarge
        ): int {
            if (strlen($response) + strlen($chunk)
                > MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_RESPONSE_BYTES) {
                $responseTooLarge = true;
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $httpStatus = $status >= 100 && $status <= 599 ? $status : null;
    if ($responseTooLarge) { $error = 'response_too_large'; return false; }
    if ($ok === false) { $error = 'transport_error'; return false; }
    $error = mp_managed_customer_identity_validate_response(
        $response,
        $status,
        $rawBody,
        $event
    );
    return $error === null;
}

/** Only receiver refusals that cannot become success by repeating exact bytes are terminal. */
function mp_managed_customer_identity_failure_terminal(string $error): bool
{
    return in_array($error, [
        'http_400', 'http_409', 'http_413', 'http_422',
        'invalid_frozen_event',
    ], true);
}

/** Never persist a transport's raw message. */
function mp_managed_customer_identity_safe_error(?string $error): string
{
    $candidate = (string)($error ?? 'delivery_failed');
    if (in_array($candidate, [
        'delivery_failed', 'transport_error', 'transport_unavailable',
        'response_too_large', 'invalid_response', 'invalid_frozen_event',
    ], true)) {
        return $candidate;
    }
    return preg_match('/^http_[1-5][0-9]{2}$/D', $candidate) === 1
        ? $candidate
        : 'delivery_failed';
}

/**
 * Drain due rows for the bound tenant.
 *
 * @param null|callable(string,?string&,?int&):bool $sender
 * @return array{due:int,sent:int,failed:int,dead:int}
 */
function mp_managed_customer_identity_dispatch_due(
    PDO $pdo,
    int $limit = 10,
    ?callable $sender = null
): array {
    $empty = ['due' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0];
    if (!mp_managed_customer_identity_dispatch_enabled()) return $empty;
    if ($sender === null && mp_managed_customer_identity_dispatch_transport() === null) {
        throw new TenantLifecycleInvalid('managed customer identity dispatch transport is invalid');
    }
    $sender ??= static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_identity_post($rawBody, $error, $httpStatus);
    };

    $tenantId = tenant_require();
    $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    $allowlists = mp_managed_customer_identity_dispatch_allowlists_required();
    require_once __DIR__ . '/suite_managed_provider.php';
    if ($tenantSlug !== '8west' && suite_managed_provider($pdo, $tenantSlug) !== null) {
        $allowlists['tenant_slugs'][] = $tenantSlug;
        $allowlists['tenant_wide_slugs'][] = $tenantSlug;
    }

    $tenantAllowed = in_array($tenantSlug, $allowlists['tenant_slugs'], true);
    $tenantWideAllowed = in_array($tenantSlug, $allowlists['tenant_wide_slugs'], true);
    $signupAllowed = $tenantSlug === '8west' && (cfg('customer_signup',[])['enabled'] ?? null) === true;
    if ($signupAllowed) require_once __DIR__ . '/customer_signup.php';
    // Durable admission routes only an allowlisted provider and only from a marker forward.
    $admittedAllowed = $tenantAllowed && mp_managed_customer_identity_admission_available($pdo);
    if ((!$tenantAllowed && !$signupAllowed)
        || (!$tenantWideAllowed && !$signupAllowed && !$admittedAllowed && $allowlists['customer_ids'] === [])) return $empty;

    $routeSql = [];
    $routeParameters = [];
    if ($allowlists['customer_ids'] !== []) {
        $routeSql[] = 'o.suite_customer_id IN ('
            . implode(',', array_fill(0, count($allowlists['customer_ids']), '?')) . ')';
        $routeParameters = $allowlists['customer_ids'];
    }
    if ($tenantWideAllowed) {
        $routeSql[] = 'o.tenant_id=?';
        $routeParameters[] = $tenantId;
    }
    if ($signupAllowed) {
        $routeSql[] = 'EXISTS (SELECT 1 FROM business_customer_signups s WHERE s.tenant_id=? AND s.suite_customer_id=o.suite_customer_id)';
        $routeParameters[] = $tenantId;
    }
    if ($admittedAllowed) {
        $routeSql[] = 'EXISTS (SELECT 1 FROM managed_customer_identity_outbox adm WHERE adm.tenant_id=?
            AND adm.suite_customer_id=o.suite_customer_id AND adm.admission IS NOT NULL
            AND adm.source_version<=o.source_version)';
        $routeParameters[] = $tenantId;
    }
    $now = gmdate('Y-m-d H:i:s');
    $statement = tenant_prepare(
        $pdo,
        'SELECT o.*,
                b.tenant_id AS binding_tenant_id,
                b.suite_customer_id AS binding_customer_id,
                b.identity_tenant_slug AS binding_identity_tenant_slug,
                b.weekly_report_email AS binding_weekly_report_email,
                b.owner_invite_email AS binding_owner_invite_email,
                b.owner_role AS binding_owner_role
           FROM managed_customer_identity_outbox o
           JOIN managed_customer_identity_bindings b
             ON b.tenant_id=o.tenant_id AND b.suite_customer_id=o.suite_customer_id
          WHERE o.tenant_id=? AND b.tenant_id=?
            AND o.delivered_at IS NULL AND o.dead_lettered_at IS NULL
            AND o.next_attempt_at<=?
            AND NOT ' . mp_managed_customer_exact_armed_sql($pdo, 'o.error_code') . '
            AND (' . implode(' OR ', $routeSql) . ')
            AND NOT EXISTS (
                SELECT 1 FROM managed_customer_identity_outbox prior
                 WHERE prior.tenant_id=? AND prior.suite_customer_id=o.suite_customer_id
                   AND prior.source_version<o.source_version AND prior.delivered_at IS NULL
            )
          ORDER BY o.id ASC LIMIT ' . max(1, min(100, $limit)),
        $tenantId
    );
    $statement->execute(array_merge(
        [$tenantId, $tenantId, $now],
        $routeParameters,
        [$tenantId]
    ));
    $candidates = $statement->fetchAll();

    $result = $empty;
    foreach ($candidates as $candidate) {
        if (!is_array($candidate)) continue;
        $outcome = mp_managed_customer_identity_delivery_transaction(
            $pdo,
            $tenantId,
            static function (PDO $transactionPdo, string $lockedTenantSlug) use (
                $candidate,
                $tenantId,
                $tenantSlug,
                $now,
                $sender,
                $signupAllowed
            ): ?array {
                if (!hash_equals($tenantSlug, $lockedTenantSlug)) {
                    throw new TenantLifecycleInvalid('managed customer identity tenant route changed');
                }
                $lock = (string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                    ? tenant_prepare(
                        $transactionPdo,
                        'SELECT o.*
                           FROM managed_customer_identity_outbox o
                          WHERE o.id=? AND o.tenant_id=?
                            AND o.suite_customer_id=? AND o.delivered_at IS NULL
                            AND o.dead_lettered_at IS NULL AND o.next_attempt_at<=?
                            AND NOT ' . mp_managed_customer_exact_armed_sql($transactionPdo, 'o.error_code') . '
                            AND NOT EXISTS (
                                SELECT 1 FROM managed_customer_identity_outbox prior
                                 WHERE prior.tenant_id=?
                                   AND prior.suite_customer_id=o.suite_customer_id
                                   AND prior.source_version<o.source_version
                                   AND prior.delivered_at IS NULL
                            )',
                        $tenantId
                    )
                    : tenant_prepare(
                        $transactionPdo,
                        'SELECT o.*
                           FROM managed_customer_identity_outbox o
                          WHERE o.id=? AND o.tenant_id=?
                            AND o.suite_customer_id=? AND o.delivered_at IS NULL
                            AND o.dead_lettered_at IS NULL AND o.next_attempt_at<=?
                            AND NOT ' . mp_managed_customer_exact_armed_sql($transactionPdo, 'o.error_code') . '
                            AND NOT EXISTS (
                                SELECT 1 FROM managed_customer_identity_outbox prior
                                 WHERE prior.tenant_id=?
                                   AND prior.suite_customer_id=o.suite_customer_id
                                   AND prior.source_version<o.source_version
                                   AND prior.delivered_at IS NULL
                            ) FOR UPDATE',
                        $tenantId
                    );
                $lock->execute([
                    (int)$candidate['id'],
                    $tenantId,
                    (string)$candidate['suite_customer_id'],
                    $now,
                    $tenantId,
                ]);
                $row = $lock->fetch();
                if (!is_array($row)) return null;
                $row = array_merge(
                    $row,
                    mp_managed_customer_identity_delivery_binding_row(
                        $transactionPdo,
                        $tenantId,
                        (string)$row['suite_customer_id']
                    )
                );

                $lockedAllowlists = mp_managed_customer_identity_dispatch_allowlists_required();
                if ($tenantSlug !== '8west' && suite_managed_provider($transactionPdo, $tenantSlug, true) !== null) {
                    $lockedAllowlists['tenant_slugs'][] = $tenantSlug;
                    $lockedAllowlists['tenant_wide_slugs'][] = $tenantSlug;
                }

                if (mp_managed_customer_identity_dispatch_route(
                    $lockedAllowlists,
                    $lockedTenantSlug,
                    (string)$row['suite_customer_id']
                ) === null && !($signupAllowed && $lockedTenantSlug === '8west'
                    && mp_customer_signup_allowed($transactionPdo,$tenantId,(string)$row['suite_customer_id']))
                    && !(in_array($lockedTenantSlug, $lockedAllowlists['tenant_slugs'], true)
                        && mp_managed_customer_identity_admission_available($transactionPdo)
                        && mp_managed_customer_identity_admitted_locked($transactionPdo, $tenantId, $row))) {
                    return null;
                }
                $event = mp_managed_customer_identity_delivery_event_from_row(
                    $row,
                    $tenantId,
                    $lockedTenantSlug
                );
                mp_managed_customer_identity_prove_delivery_lineage(
                    $transactionPdo,
                    $tenantId,
                    $lockedTenantSlug,
                    $row
                );

                $error = null;
                $httpStatus = null;
                if ($sender((string)$row['payload_json'], $error, $httpStatus)) {
                    tenant_query(
                        $transactionPdo,
                        "UPDATE managed_customer_identity_outbox
                            SET delivered_at=?, error_code='', http_status=?
                          WHERE id=? AND tenant_id=? AND delivered_at IS NULL
                            AND dead_lettered_at IS NULL",
                        [
                            gmdate('Y-m-d H:i:s'),
                            is_int($httpStatus) && $httpStatus >= 100 && $httpStatus <= 599
                                ? $httpStatus
                                : null,
                            (int)$row['id'],
                            $tenantId,
                        ],
                        $tenantId
                    );
                    return ['sent' => true, 'dead' => false];
                }

                $safeError = mp_managed_customer_identity_safe_error($error);
                // The immutable column is a counter/backoff ceiling, not a retry kill switch.
                // Repairable outages must not strand this customer and every later version forever.
                $attempts = min((int)$row['max_attempts'], (int)$row['attempts'] + 1);
                $dead = mp_managed_customer_identity_failure_terminal($safeError);
                $safeStatus = is_int($httpStatus) && $httpStatus >= 100 && $httpStatus <= 599
                    ? $httpStatus
                    : null;
                tenant_query(
                    $transactionPdo,
                    'UPDATE managed_customer_identity_outbox
                        SET attempts=?, error_code=?, http_status=?, next_attempt_at=?, dead_lettered_at=?
                      WHERE id=? AND tenant_id=? AND delivered_at IS NULL
                        AND dead_lettered_at IS NULL',
                    [
                        $attempts,
                        $safeError,
                        $safeStatus,
                        gmdate(
                            'Y-m-d H:i:s',
                            time() + mp_managed_customer_identity_backoff_seconds($attempts)
                        ),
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

/**
 * A80: prove one exact step of an ALREADY-RESTORED ID v2 chain inside the identity delivery
 * transaction (tenant FOR SHARE, active provider), with the same relation as the Safeharbor step:
 * - The complete contiguous chain, bound to its immutable binding (shared lock) with constant
 *   binding facts and non-decreasing time, ends at the genuinely `restored` pointer.
 * - The target is that pointer or its immediate inactive predecessor.
 * - Every version BELOW the target has its receipt.
 *
 * @return array{row:array<string,mixed>,event:array<string,mixed>}
 */
function mp_managed_customer_identity_exact_chain(PDO $pdo, int $tenantId, string $tenantSlug, array $expected): array
{
    if (!mp_managed_customer_exact_expected_valid($expected) || !$pdo->inTransaction()
        || tenant_require() !== $tenantId || !mp_managed_customer_identity_dispatch_enabled()
        || !hash_equals($expected['tenant_slug'], $tenantSlug)) {
        throw new TenantLifecycleInvalid('exact identity delivery provider unavailable');
    }
    if (!in_array($tenantSlug, mp_managed_customer_identity_dispatch_allowlists_required()['tenant_slugs'], true)) {
        throw new TenantLifecycleInvalid('exact identity delivery requires the primary provider allowlist');
    }
    $binding = mp_managed_customer_identity_delivery_binding_row($pdo, $tenantId, $expected['customer_id']);
    $statement = tenant_prepare(
        $pdo,
        'SELECT o.* FROM managed_customer_identity_outbox o WHERE o.tenant_id=? AND o.suite_customer_id=?
          ORDER BY o.source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_IDENTITY_DELIVERY_MAX_LINEAGE_EVENTS + 1)
            . ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'),
        $tenantId
    );
    $statement->execute([$tenantId, $expected['customer_id']]);
    $chain = $statement->fetchAll();
    $head = $expected['restored_source_version'];
    if (count($chain) !== $head) {
        throw new TenantLifecycleInvalid('exact identity delivery chain does not end at the restored pointer');
    }
    $events = [];
    foreach ($chain as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) {
            throw new TenantLifecycleInvalid('exact identity delivery chain is not contiguous');
        }
        $event = mp_managed_customer_identity_delivery_event_from_row(array_merge($row, $binding), $tenantId, $tenantSlug);
        $first = $events[0] ?? $event;
        if (!hash_equals((string)$first['identity_tenant_slug'], (string)$event['identity_tenant_slug'])
            || $first['weekly_report_email'] !== $event['weekly_report_email']
            || $first['owner_invite_email'] !== $event['owner_invite_email']
            || !hash_equals((string)$first['owner_role'], (string)$event['owner_role'])
            || ($index > 0 && strcmp((string)$event['occurred_at'], (string)$events[$index - 1]['occurred_at']) < 0)) {
            throw new TenantLifecycleInvalid('exact identity delivery chain facts changed');
        }
        $events[] = $event;
    }
    $restored = $chain[$head - 1];
    if ($events[0]['status'] !== 'active' || $events[$head - 1]['status'] !== 'active'
        || $events[$head - 2]['status'] !== 'inactive' || ($restored['admission'] ?? null) !== 'restored'
        || mp_managed_customer_admission_lineage($chain) !== true
        || !hash_equals($expected['restored_event_id'], (string)$restored['event_id'])
        || !hash_equals($expected['restored_payload_sha256'], hash('sha256', (string)$restored['payload_json']))) {
        throw new TenantLifecycleInvalid('exact identity delivery restored pointer changed');
    }
    $target = $chain[$expected['source_version'] - 1];
    $event = $events[$expected['source_version'] - 1];
    if ((int)$target['id'] !== $expected['outbox_id']
        || !hash_equals($expected['event_id'], (string)$target['event_id'])
        || $event['status'] !== $expected['status']
        || !hash_equals($expected['display_name'], (string)$event['display_name'])
        || !hash_equals($expected['payload_sha256'], hash('sha256', (string)$target['payload_json']))) {
        throw new TenantLifecycleInvalid('exact identity delivery target changed');
    }
    for ($index = 0; $index < $expected['source_version'] - 1; $index++) {
        if (($chain[$index]['delivered_at'] ?? null) === null || ($chain[$index]['dead_lettered_at'] ?? null) !== null) {
            throw new TenantLifecycleInvalid('exact identity delivery predecessor has no receipt');
        }
    }
    return ['row' => $target, 'event' => $event];
}

/**
 * A80 operator-only `deliver-identity-event`. It runs the same exact PLAN/ARM/SEND/HOLD protocol
 * as mp_managed_customer_deliver_restored_event(), on the ID v2 channel, and ONLY on the dedicated
 * least-privilege sender connection. The caller opens that connection before any tenant lookup,
 * with no portal fallback. A repairable target at attempts == max stays eligible, and the counters
 * and prior HTTP status are kept. Success needs a true result from the strict receipt-validating
 * sender with an observed 200; that is recorded by the ordinary success fields, which clear the
 * nonce. Every other outcome is UNRESOLVED and held.
 *
 * @return array<string,mixed>
 */
function mp_managed_customer_identity_deliver_exact_event(
    PDO $pdo, int $tenantId, string $tenantSlug, array $expected, bool $plan, ?callable $sender = null
): array {
    if ($pdo->inTransaction()) {
        throw new TenantLifecycleInvalid('exact identity delivery must own its transactions');
    }
    if (!mp_managed_customer_exact_expected_valid($expected)) {
        throw new TenantLifecycleInvalid('invalid exact identity delivery expectation');
    }
    $sender ??= static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_identity_post($rawBody, $error, $httpStatus);
    };
    $proof = static function (PDO $transactionPdo, string $lockedSlug) use ($tenantId, $tenantSlug, $expected): array {
        if (!hash_equals($tenantSlug, $lockedSlug)) {
            throw new TenantLifecycleInvalid('exact identity delivery tenant changed');
        }
        $proved = mp_managed_customer_identity_exact_chain($transactionPdo, $tenantId, $lockedSlug, $expected);
        $row = $proved['row'];
        $http = ($row['http_status'] ?? null) === null ? null : (int)$row['http_status'];
        return $proved + ['http' => $http,
            'state' => mp_managed_customer_exact_state($row, (string)($row['error_code'] ?? ''), $http, true)];
    };
    $context = static fn(array $proved): array => ['expected_receipt_id' =>
        mp_managed_customer_identity_expected_receipt_id((string)$proved['row']['payload_json'], $proved['event'])];

    $armed = null;
    $armWritten = false;
    $armProved = null;
    try {
        $checked = mp_managed_customer_identity_delivery_transaction($pdo, $tenantId, static function (
            PDO $transactionPdo, string $lockedSlug
        ) use ($proof, $plan, $tenantId, &$armed, &$armWritten, &$armProved): array {
            $proved = $proof($transactionPdo, $lockedSlug);
            if ($plan || $proved['state'] !== 'pending') return $proved;
            $armProved = $proved;
            $sentinel = mp_managed_customer_exact_sentinel();
            $update = tenant_query(
                $transactionPdo,
                'UPDATE managed_customer_identity_outbox SET error_code=?
                  WHERE id=? AND tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL AND error_code=?',
                [$sentinel, (int)$proved['row']['id'], $tenantId, (string)$proved['row']['error_code']],
                $tenantId
            );
            if ($update->rowCount() !== 1) throw new TenantLifecycleInvalid('exact identity delivery could not arm');
            $armWritten = true;
            $armed = $sentinel;
            return $proved;
        });
    } catch (Throwable $error) {
        if (!$armWritten) throw $error;
        // As on Safeharbor (A188): receipt id and stored prior status come only from the proved pre-ARM row.
        return mp_managed_customer_exact_result('unresolved', $armed, false, null, false, null,
            is_array($armProved) ? $armProved['http'] : null)
            + ['arm_committed' => null] + (is_array($armProved) ? $context($armProved) : []);
    }
    $prior = $checked['http'];
    if ($checked['state'] === 'delivered') {
        return mp_managed_customer_exact_result('already_delivered', null, false, true, true, null, $prior)
            + $context($checked);
    }
    if ($checked['state'] === 'armed') {
        return mp_managed_customer_exact_result('unresolved', (string)$checked['row']['error_code'], false,
            null, null, null, $prior) + ['arm_committed' => true, 'armed_by_this_invocation' => false] + $context($checked);
    }
    if ($plan) {
        return mp_managed_customer_exact_result('planned', null, false, false, false, null, $prior) + $context($checked);
    }

    $senderEntered = false;
    $observedHttp = null;
    $successWritten = false;
    try {
        mp_managed_customer_identity_delivery_transaction($pdo, $tenantId, static function (
            PDO $transactionPdo, string $lockedSlug
        ) use ($proof, $armed, $tenantId, $sender, &$senderEntered, &$observedHttp, &$successWritten): void {
            $proved = $proof($transactionPdo, $lockedSlug);
            if ($proved['state'] !== 'armed' || !hash_equals((string)$armed, (string)$proved['row']['error_code'])) {
                throw new TenantLifecycleInvalid('exact identity delivery nonce changed');
            }
            $error = null;
            $httpStatus = null;
            $senderEntered = true; // Function entry, not proof that an HTTP request began.
            $sent = $sender((string)$proved['row']['payload_json'], $error, $httpStatus);
            $observedHttp = is_int($httpStatus) ? $httpStatus : null;
            if ($sent !== true || $httpStatus !== 200) {
                throw new MpManagedCustomerExactUnresolved('exact identity delivery unconfirmed');
            }
            $update = tenant_query(
                $transactionPdo,
                "UPDATE managed_customer_identity_outbox SET delivered_at=?, error_code='', http_status=?
                  WHERE id=? AND tenant_id=? AND delivered_at IS NULL AND dead_lettered_at IS NULL AND error_code=?",
                [gmdate('Y-m-d H:i:s'), 200, (int)$proved['row']['id'], $tenantId, (string)$armed],
                $tenantId
            );
            if ($update->rowCount() !== 1) {
                throw new MpManagedCustomerExactUnresolved('exact identity delivery success was not recorded');
            }
            $successWritten = true;
        });
    } catch (Throwable $error) {
        return mp_managed_customer_exact_result('unresolved', $armed, $senderEntered, null,
            $successWritten ? null : false, $observedHttp, $prior)
            + ['arm_committed' => true, 'armed_by_this_invocation' => true] + $context($checked);
    }
    return mp_managed_customer_exact_result('delivered', null, true, true, true, $observedHttp, $prior)
        + $context($checked);
}
