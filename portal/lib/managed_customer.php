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
// A60: the admitted wire (SH2) is the eight SH1 keys plus `admission` appended ninth. Only a new
// canonical admitted birth or same-UUID restore freezes it; every other event keeps SH1 bytes.
const MP_MANAGED_CUSTOMER_ADMITTED_SCHEMA_VERSION = 2;
const MP_MANAGED_CUSTOMER_SERVICE = 'milepost-customers';
const MP_MANAGED_CUSTOMER_SIGNING_CONTEXT = 'safeharbor-suite-customer-sync-v1';
const MP_MANAGED_CUSTOMER_MAX_ATTEMPTS = 10;
const MP_MANAGED_CUSTOMER_MAX_RESPONSE_BYTES = 8192;
const MP_MANAGED_CUSTOMER_RECEIVER_PATH = '/api/svc/customers.php';
const MP_MANAGED_CUSTOMER_BACKOFF_SECONDS = [60, 300, 900, 3600];
const MP_MANAGED_CUSTOMER_MAX_ALLOWLIST_ENTRIES = 256;
const MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS = 1024;
const MP_MANAGED_CUSTOMER_HELD_GRACE_SECONDS = 900;

/** DEFAULT-OFF transport gate. Enqueue is intentionally independent of this switch. */
function mp_managed_customer_dispatch_enabled(): bool
{
    $raw = cfg('managed_customer_dispatch', []);
    return is_array($raw) && ($raw['enabled'] ?? null) === true;
}

/**
 * Strict, non-normalizing sender allowlists. Missing keys are intentional empty lists: enabling the
 * transport alone can never select a tenant or customer. `tenant_wide_slugs` is a second, explicit
 * gate that may authorize a proven managed-customer lifecycle for one already-allowlisted tenant;
 * it must be a subset of `tenant_slugs`. Malformed, associative, duplicate, or over-cap lists are
 * invalid rather than partially accepted.
 *
 * @return array{tenant_slugs:list<string>,customer_ids:list<string>,tenant_wide_slugs:list<string>}|null
 */
function mp_managed_customer_dispatch_allowlists(): ?array
{
    $raw = cfg('managed_customer_dispatch', []);
    if (!is_array($raw)) return null;
    $tenantSlugs = $raw['tenant_slugs'] ?? [];
    $customerIds = $raw['customer_ids'] ?? [];
    $tenantWideSlugs = $raw['tenant_wide_slugs'] ?? [];
    if (!is_array($tenantSlugs) || !array_is_list($tenantSlugs)
        || !is_array($customerIds) || !array_is_list($customerIds)
        || !is_array($tenantWideSlugs) || !array_is_list($tenantWideSlugs)
        || count($tenantSlugs) > MP_MANAGED_CUSTOMER_MAX_ALLOWLIST_ENTRIES
        || count($customerIds) > MP_MANAGED_CUSTOMER_MAX_ALLOWLIST_ENTRIES
        || count($tenantWideSlugs) > MP_MANAGED_CUSTOMER_MAX_ALLOWLIST_ENTRIES) {
        return null;
    }

    $seenTenantSlugs = [];
    foreach ($tenantSlugs as $tenantSlug) {
        if (!is_string($tenantSlug) || !mp_tenant_slug_valid($tenantSlug)
            || isset($seenTenantSlugs[$tenantSlug])) {
            return null;
        }
        $seenTenantSlugs[$tenantSlug] = true;
    }

    $seenCustomerIds = [];
    foreach ($customerIds as $customerId) {
        if (!is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId)
            || isset($seenCustomerIds[$customerId])) {
            return null;
        }
        $seenCustomerIds[$customerId] = true;
    }

    $seenTenantWideSlugs = [];
    foreach ($tenantWideSlugs as $tenantSlug) {
        if (!is_string($tenantSlug) || !mp_tenant_slug_valid($tenantSlug)
            || isset($seenTenantWideSlugs[$tenantSlug])
            || !isset($seenTenantSlugs[$tenantSlug])) {
            return null;
        }
        $seenTenantWideSlugs[$tenantSlug] = true;
    }

    return [
        'tenant_slugs' => $tenantSlugs,
        'customer_ids' => $customerIds,
        'tenant_wide_slugs' => $tenantWideSlugs,
    ];
}

/** @return array{tenant_slugs:list<string>,customer_ids:list<string>,tenant_wide_slugs:list<string>} */
function mp_managed_customer_dispatch_allowlists_required(): array
{
    $allowlists = mp_managed_customer_dispatch_allowlists();
    if ($allowlists === null) {
        throw new TenantLifecycleInvalid('managed customer dispatch allowlists are invalid');
    }
    return $allowlists;
}

/** Effective provider and signup admission for the Safeharbor dispatcher and its diagnostics. */
function mp_managed_customer_dispatch_scope(PDO $pdo, string $tenantSlug, bool $locked = false): array
{
    $allowlists = mp_managed_customer_dispatch_allowlists_required();
    require_once __DIR__ . '/suite_managed_provider.php';
    if ($tenantSlug !== '8west' && suite_managed_provider($pdo, $tenantSlug, $locked) !== null) {
        $allowlists['tenant_slugs'][] = $tenantSlug;
        $allowlists['tenant_wide_slugs'][] = $tenantSlug;
    }
    $signupAllowed = $tenantSlug === '8west' && (cfg('customer_signup', [])['enabled'] ?? null) === true;
    return [$allowlists, $signupAllowed];
}

/**
 * Return the narrow route that authorized a customer, preferring the exact UUID canary route.
 *
 * @param array{tenant_slugs:list<string>,customer_ids:list<string>,tenant_wide_slugs:list<string>} $allowlists
 * @return 'customer'|'tenant_wide'|null
 */
function mp_managed_customer_dispatch_route(
    array $allowlists,
    string $tenantSlug,
    string $customerId
): ?string {
    if (!in_array($tenantSlug, $allowlists['tenant_slugs'], true)) return null;
    if (in_array($customerId, $allowlists['customer_ids'], true)) return 'customer';
    return in_array($tenantSlug, $allowlists['tenant_wide_slugs'], true) ? 'tenant_wide' : null;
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

function mp_managed_customer_display_name_valid(string $displayName): bool
{
    return $displayName !== ''
        && trim($displayName) === $displayName
        && mb_strlen($displayName, 'UTF-8') <= 128
        && preg_match('/\p{Cc}/u', $displayName) !== 1;
}

/**
 * Where an admission marker may stand: `created` only on active v1, `restored` only on an active v3
 * or later (its inactive predecessor is proved against stored history).
 */
function mp_managed_customer_admission_shape_valid(string $admission, int $sourceVersion, string $status): bool
{
    return ($admission === 'created' && $sourceVersion === 1 && $status === 'active')
        || ($admission === 'restored' && $sourceVersion >= 3 && $status === 'active');
}

/**
 * Exact, version-frozen wire object. With no $admission it is the unchanged SH1 object; with one it
 * is SH2: the same eight keys and `admission` appended ninth.
 *
 * @return array<string,int|string>
 */
function mp_managed_customer_payload(
    string $tenantSlug,
    string $customerId,
    int $sourceVersion,
    string $displayName,
    string $status,
    string $eventId,
    ?int $occurredAt = null,
    ?string $admission = null
): array {
    if (!mp_tenant_slug_valid($tenantSlug)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || !mp_managed_customer_uuidv4_valid($eventId)
        || $sourceVersion < 1
        || !in_array($status, ['active', 'inactive'], true)
        || !mp_managed_customer_display_name_valid($displayName)
        || ($admission !== null && !mp_managed_customer_admission_shape_valid($admission, $sourceVersion, $status))) {
        throw new InvalidArgumentException('invalid managed customer event');
    }

    return [
        'schema_version' => $admission === null
            ? MP_MANAGED_CUSTOMER_SCHEMA_VERSION
            : MP_MANAGED_CUSTOMER_ADMITTED_SCHEMA_VERSION,
        'tenant_slug' => $tenantSlug,
        'customer_id' => $customerId,
        'source_version' => $sourceVersion,
        'display_name' => $displayName,
        'status' => $status,
        'event_id' => $eventId,
        'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $occurredAt ?? time()),
    ] + ($admission === null ? [] : ['admission' => $admission]);
}

/** Exact frozen-event validator used immediately before network delivery: SH1 or SH2. */
function mp_managed_customer_event_valid(array $event): bool
{
    $admitted = ($event['schema_version'] ?? null) === MP_MANAGED_CUSTOMER_ADMITTED_SCHEMA_VERSION;
    $keys = array_keys($event);
    sort($keys);
    $expectedKeys = [
        'customer_id', 'display_name', 'event_id', 'occurred_at',
        'schema_version', 'source_version', 'status', 'tenant_slug',
        ...($admitted ? ['admission'] : []),
    ];
    sort($expectedKeys);
    if ($keys !== $expectedKeys) return false;
    if (!in_array($event['schema_version'] ?? null, [
            MP_MANAGED_CUSTOMER_SCHEMA_VERSION, MP_MANAGED_CUSTOMER_ADMITTED_SCHEMA_VERSION,
        ], true)
        || !is_string($event['tenant_slug'] ?? null)
        || !is_string($event['customer_id'] ?? null)
        || !is_int($event['source_version'] ?? null)
        || !is_string($event['display_name'] ?? null)
        || !is_string($event['status'] ?? null)
        || !is_string($event['event_id'] ?? null)
        || !is_string($event['occurred_at'] ?? null)
        || ($admitted && !is_string($event['admission'] ?? null))) {
        return false;
    }
    try {
        mp_managed_customer_payload(
            $event['tenant_slug'],
            $event['customer_id'],
            $event['source_version'],
            $event['display_name'],
            $event['status'],
            $event['event_id'],
            null,
            $admitted ? $event['admission'] : null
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

/** Require the bound active tenant and return its immutable routing slug. */
function mp_managed_customer_active_tenant_slug(PDO $pdo, int $tenantId): string
{
    if (tenant_require() !== $tenantId) {
        throw new TenantLifecycleInvalid('managed customer tenant scope does not match');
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

/** Require the active-tenant transaction and return its immutable routing slug. */
function mp_managed_customer_tenant_slug(PDO $pdo, int $tenantId): string
{
    if (!$pdo->inTransaction()) {
        throw new TenantLifecycleInvalid('managed customer write requires the bound tenant transaction');
    }
    return mp_managed_customer_active_tenant_slug($pdo, $tenantId);
}

/**
 * Whether the admission artifact has added its column to the Safeharbor v1 channel's own outbox,
 * managed_customer_outbox. The probe reads only that table, under the bound tenant, so a principal
 * granted nothing but its own outbox still answers. The ID v2 channel probes its own outbox in its
 * own module, so each channel's statement stays literal SQL the tenancy guards can read. A missing
 * column means the artifact is absent (`false`); a denied table, a missing table or a lost
 * connection is a failure and is thrown, never reported as "absent". A present column is cached per
 * PDO and schema; an absent one is probed again, since the artifact may be applied later.
 */
function mp_managed_customer_admission_column_available(PDO $pdo, string $table): bool
{
    static $known = null;
    if ($table !== 'managed_customer_outbox') {
        throw new InvalidArgumentException('unknown managed customer outbox');
    }
    $known ??= new WeakMap();
    $sqlite = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $schema = $sqlite ? 'main' : (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $cached = $known[$pdo] ?? [];
    if (array_key_exists($schema . '.' . $table, $cached)) return $cached[$schema . '.' . $table];
    if ($sqlite) {
        $columns = $pdo->query('PRAGMA table_info(managed_customer_outbox)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if ($columns === []) throw new TenantLifecycleInvalid('managed customer outbox is unavailable');
        $available = in_array('admission', $columns, true);
    } else {
        $tenantId = tenant_require();
        try {
            tenant_query($pdo, 'SELECT admission FROM managed_customer_outbox WHERE tenant_id = ? LIMIT 0', [$tenantId], $tenantId);
            $available = true;
        } catch (PDOException $error) {
            // 42S22 is MySQL's unknown-column state. Everything else (42000 denied, 42S02 missing
            // table, connection loss) stays a visible failure.
            if ($error->getCode() !== '42S22') throw $error;
            $available = false;
        }
    }
    if ($available) {
        $cached[$schema . '.' . $table] = true;
        $known[$pdo] = $cached;
    }
    return $available;
}

/** The Safeharbor v1 channel's own capability, probed on managed_customer_outbox. */
function mp_managed_customer_admission_available(PDO $pdo): bool
{
    return mp_managed_customer_admission_column_available($pdo, 'managed_customer_outbox');
}

/**
 * Classify a v1.. prefix of one customer's frozen events by its admission markers: `false` when it
 * carries no marker, `true` when the prefix is contiguous and every marker is valid where it stands,
 * `null` otherwise. `created` is valid only on active v1; `restored` only on an active v3+ right
 * after an inactive version. A marker admits its own version and later ones, never an earlier one.
 */
function mp_managed_customer_admission_lineage(array $rows): ?bool
{
    if (array_filter($rows, static fn(mixed $row): bool => ($row['admission'] ?? null) !== null) === []) return false;
    $previousStatus = null;
    foreach ($rows as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) return null;
        $status = $row['status'] ?? null;
        $marker = $row['admission'] ?? null;
        if ($marker !== null
            && !(($marker === 'created' && $index === 0 && $status === 'active')
                || ($marker === 'restored' && $index >= 2 && $status === 'active' && $previousStatus === 'inactive'))) {
            return null;
        }
        $previousStatus = $status;
    }
    return true;
}

/** Durable admission of one locked v1 candidate; an invalid or absent marker admits nothing. */
function mp_managed_customer_admitted_locked(PDO $pdo, int $tenantId, array $row): bool
{
    $customerId = $row['suite_customer_id'] ?? null;
    $version = (int)($row['source_version'] ?? 0);
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId || !is_string($customerId)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || $version < 1 || $version > MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS) {
        return false;
    }
    $query = tenant_prepare(
        $pdo,
        'SELECT source_version, status, admission FROM managed_customer_outbox
          WHERE tenant_id = ? AND suite_customer_id = ? AND source_version <= ?
          ORDER BY source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS + 1),
        $tenantId
    );
    $query->execute([$tenantId, $customerId, $version]);
    $rows = $query->fetchAll();
    return count($rows) === $version && mp_managed_customer_admission_lineage($rows) === true;
}

/** A legacy inactive event may follow the receiver's complete, delivered history for this tenant. */
function mp_managed_customer_prior_delivery_locked(PDO $pdo, int $tenantId, array $row): bool
{
    $customerId = $row['suite_customer_id'] ?? null;
    $rowTenant = $row['tenant_id'] ?? $tenantId;
    $rawVersion = $row['source_version'] ?? null;
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId || ($row['status'] ?? null) !== 'inactive'
        || !is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId)
        || ($rowTenant !== $tenantId && $rowTenant !== (string)$tenantId)
        || (!is_int($rawVersion) && !is_string($rawVersion))) {
        return false;
    }
    $version = filter_var($rawVersion, FILTER_VALIDATE_INT);
    if ($version === false || $version < 2 || $version > MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS) return false;
    // Once a restore is queued the old inactive step belongs to the existing restore routes.
    $query = tenant_prepare(
        $pdo,
        'SELECT p.source_version, p.status, p.delivered_at, p.dead_lettered_at FROM managed_customer_outbox p
          WHERE p.tenant_id = ? AND p.suite_customer_id = ? AND p.source_version < ?
            AND NOT EXISTS (SELECT 1 FROM managed_customer_outbox later WHERE later.tenant_id = ?
                AND later.suite_customer_id = p.suite_customer_id AND later.source_version > ?)
          ORDER BY p.source_version ASC LIMIT ' . MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS,
        $tenantId
    );
    $query->execute([$tenantId, $customerId, $version, $tenantId, $version]);
    $history = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($history) !== $version - 1 || $history[0]['status'] !== 'active'
        || $history[$version - 2]['status'] !== 'active') {
        return false;
    }
    foreach ($history as $index => $prior) {
        if ((string)$prior['source_version'] !== (string)($index + 1)
            || $prior['delivered_at'] === null || $prior['dead_lettered_at'] !== null) {
            return false;
        }
    }
    return true;
}

/** @return 'customer'|'tenant_wide'|'self_signup'|'admitted'|'prior_delivery'|null */
function mp_managed_customer_locked_route(
    PDO $pdo, int $tenantId, string $tenantSlug, array $lockedAllowlists, bool $signupAllowed, array $row
): ?string {
    $route = mp_managed_customer_dispatch_route($lockedAllowlists, $tenantSlug, (string)$row['suite_customer_id']);
    if ($route !== null) return $route;
    if ($signupAllowed && $tenantSlug === '8west') {
        require_once __DIR__ . '/customer_signup.php';
        if (mp_customer_signup_allowed($pdo, $tenantId, (string)$row['suite_customer_id'])) return 'self_signup';
    }
    if (!in_array($tenantSlug, $lockedAllowlists['tenant_slugs'], true)) return null;
    if (mp_managed_customer_admission_available($pdo)
        && mp_managed_customer_admitted_locked($pdo, $tenantId, $row)) return 'admitted';
    return mp_managed_customer_prior_delivery_locked($pdo, $tenantId, $row) ? 'prior_delivery' : null;
}

/** Validate the same frozen evidence when draining a routed event or reporting it as ready to drain. */
function mp_managed_customer_prove_locked_route(PDO $pdo, int $tenantId, string $tenantSlug, array $row, string $route): void
{
    mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
    if (in_array($route, ['tenant_wide', 'self_signup', 'admitted', 'prior_delivery'], true)) {
        mp_managed_customer_prove_tenant_wide_lineage($pdo, $tenantId, $tenantSlug, $row);
    }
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
    ?int $occurredAt = null,
    ?string $eventId = null,
    ?string $admission = null
): string {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId) {
        throw new TenantLifecycleInvalid('managed customer enqueue requires the bound tenant transaction');
    }
    if ($admission !== null && !mp_managed_customer_admission_shape_valid($admission, $sourceVersion, $status)) {
        throw new TenantLifecycleInvalid('managed customer admission is invalid');
    }
    if ($admission !== null && !mp_managed_customer_admission_available($pdo)) {
        throw new TenantLifecycleInvalid('managed customer admission is not installed');
    }
    $eventId = $eventId ?? mp_managed_customer_uuidv4();
    // A60: an admitted event freezes the SH2 body, whose `admission` equals the stored marker.
    $payload = mp_managed_customer_payload(
        $tenantSlug,
        $customerId,
        $sourceVersion,
        $displayName,
        $status,
        $eventId,
        $occurredAt,
        $admission
    );
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $values = [
        $tenantId,
        $customerId,
        $eventId,
        $sourceVersion,
        $status,
        $raw,
        MP_MANAGED_CUSTOMER_MAX_ATTEMPTS,
        gmdate('Y-m-d H:i:s'),
    ];
    // Unadmitted events keep the original statement, so source without the artifact is unchanged.
    tenant_query(
        $pdo,
        $admission === null
            ? 'INSERT INTO managed_customer_outbox
                (tenant_id, suite_customer_id, event_id, source_version, status, payload_json,
                 max_attempts, next_attempt_at)
             VALUES (?,?,?,?,?,?,?,?)'
            : 'INSERT INTO managed_customer_outbox
                (tenant_id, suite_customer_id, event_id, source_version, status, payload_json,
                 max_attempts, next_attempt_at, admission)
             VALUES (?,?,?,?,?,?,?,?,?)',
        $admission === null ? $values : [...$values, $admission],
        $tenantId
    );
    return $eventId;
}

/**
 * Create one ordinary Milepost client and its active customer-directory event atomically.
 * Must be called inside mp_active_tenant_write(). Only the canonical identity create passes
 * $admit; a bare create stays unadmitted.
 */
function mp_managed_customer_create_client(
    PDO $pdo,
    int $tenantId,
    string $displayName,
    string $notes = '',
    bool $admit = false
): int {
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

    mp_managed_customer_enqueue(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        1,
        $displayName,
        'active',
        null,
        $eventId,
        $admit ? 'created' : null
    );
    return $clientId;
}

/** Lock one exact tenant-owned client row for a managed-customer lifecycle transition. */
function mp_managed_customer_lock_client(PDO $pdo, int $tenantId, int $clientId): ?array
{
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId || $clientId <= 0) {
        throw new TenantLifecycleInvalid('managed customer client lock requires the bound tenant transaction');
    }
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
    return is_array($client) ? $client : null;
}

/** Existing active clients must have a contiguous v1..current frozen-event history. */
function mp_managed_customer_assert_active_sequence(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    string $customerId,
    int $sourceVersion,
    string $displayName
): void {
    $aggregate = tenant_prepare(
        $pdo,
        'SELECT COUNT(*) AS event_count, MIN(source_version) AS first_version,
                MAX(source_version) AS last_version
           FROM managed_customer_outbox WHERE suite_customer_id = ? AND tenant_id = ?',
        $tenantId
    );
    $aggregate->execute([$customerId, $tenantId]);
    $sequence = $aggregate->fetch();
    if (!is_array($sequence) || (int)$sequence['event_count'] !== $sourceVersion
        || (int)$sequence['first_version'] !== 1
        || (int)$sequence['last_version'] !== $sourceVersion) {
        throw new TenantLifecycleInvalid('managed customer event sequence is inconsistent');
    }
    $latest = mp_managed_customer_event_for_sequence(
        $pdo,
        $tenantId,
        $customerId,
        $sourceVersion
    );
    $event = mp_managed_customer_event_from_outbox_row($latest, $tenantId, $tenantSlug);
    if ($event['status'] !== 'active' || $event['display_name'] !== $displayName) {
        throw new TenantLifecycleInvalid('managed customer active event does not match the client');
    }
}

/** Internal exact-version lookup kept separate from the CLI operator library. */
/** Validate a retained client's complete sequence without changing its latest lifecycle state. */
function mp_managed_customer_current_event(PDO $pdo, int $tenantId, string $tenantSlug, array $client): array
{
    $customerId = (string)($client['suite_customer_id'] ?? '');
    $version = (int)($client['suite_customer_version'] ?? 0);
    if (!mp_managed_customer_uuidv4_valid($customerId) || $version < 1
        || $version > MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS) {
        throw new TenantLifecycleInvalid('managed customer retained sequence is unavailable');
    }
    $query = tenant_prepare($pdo,
        'SELECT * FROM managed_customer_outbox WHERE tenant_id = ? AND suite_customer_id = ? ORDER BY source_version LIMIT 1025', $tenantId);
    $query->execute([$tenantId, $customerId]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== $version) throw new TenantLifecycleInvalid('managed customer retained sequence has a gap');
    $previous = null;
    foreach ($rows as $index => $row) {
        $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
        if ($event['source_version'] !== $index + 1 || ($index === 0 && $event['status'] !== 'active')) {
            throw new TenantLifecycleInvalid('managed customer retained sequence is inconsistent');
        }
        $previous = $event;
    }
    if ($previous === null || $previous['display_name'] !== (string)$client['name']) {
        throw new TenantLifecycleInvalid('managed customer retained name differs from its receipt');
    }
    return $previous;
}

/** Caller owns the active-tenant transaction, authorization, stable intent and atomic audit. */
function mp_managed_customer_update_metadata(
    PDO $pdo, int $tenantId, int $clientId, int $expectedVersion,
    string $expectedName, string $expectedStatus, string $name, string $status, string $eventId
): array {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || !mp_managed_customer_display_name_valid($name)
        || !in_array($status, ['active', 'inactive'], true)
        || !mp_managed_customer_uuidv4_valid($eventId)) {
        throw new TenantLifecycleInvalid('managed customer metadata input is invalid');
    }
    $slug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    if ($client === null || mp_house_reclaim_client_row_reserved($client)
        || mp_house_reclaim_client_name_reserved($tenantId, $name)) {
        throw new TenantLifecycleInvalid('managed customer target is unavailable');
    }
    $current = mp_managed_customer_current_event($pdo, $tenantId, $slug, $client);
    if ($current['source_version'] !== $expectedVersion || $current['display_name'] !== $expectedName
        || $current['status'] !== $expectedStatus || $expectedVersion >= MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS) {
        throw new TenantLifecycleInvalid('managed customer metadata precondition changed');
    }
    $next = $expectedVersion + 1;
    $update = tenant_prepare($pdo,
        'UPDATE clients SET name = ?, suite_customer_version = ?
          WHERE tenant_id = ? AND id = ? AND suite_customer_id = ? AND suite_customer_version = ? AND name = ?', $tenantId);
    $update->execute([$name, $next, $tenantId, $clientId, $current['customer_id'], $expectedVersion, $expectedName]);
    if ($update->rowCount() !== 1) throw new TenantLifecycleInvalid('managed customer metadata lost its locked precondition');
    mp_managed_customer_enqueue($pdo, $tenantId, $slug, $current['customer_id'], $next, $name, $status, null, $eventId);
    return mp_managed_customer_event_from_outbox_row(
        mp_managed_customer_event_row($pdo, $tenantId, $eventId), $tenantId, $slug);
}

function mp_managed_customer_event_for_sequence(
    PDO $pdo,
    int $tenantId,
    string $customerId,
    int $sourceVersion
): array {
    $statement = tenant_prepare(
        $pdo,
        'SELECT * FROM managed_customer_outbox
          WHERE suite_customer_id = ? AND source_version = ? AND tenant_id = ?',
        $tenantId
    );
    $statement->execute([$customerId, $sourceVersion, $tenantId]);
    $row = $statement->fetch();
    if (!is_array($row)) throw new TenantLifecycleInvalid('managed customer event sequence is missing');
    return $row;
}

/**
 * Adopt a locked legacy client without changing its name, notes, devices, keys, or local existence.
 * An exact retry against an already-stable row is a no-op and emits no duplicate event.
 *
 * @return array{adopted:bool,client_id:int,customer_id:string,source_version:int,event_id:?string,display_name:string}
 */
function mp_managed_customer_adopt_locked(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $client,
    string $expectedDisplayName
): array {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || (int)($client['tenant_id'] ?? 0) !== $tenantId
        || (int)($client['id'] ?? 0) <= 0) {
        throw new TenantLifecycleInvalid('managed customer adoption requires an owned locked client');
    }
    if (mp_house_reclaim_client_row_reserved($client)) {
        throw new TenantLifecycleInvalid('reserved reclaim client is not a managed customer');
    }
    $displayName = (string)($client['name'] ?? '');
    if ($displayName !== $expectedDisplayName) {
        throw new TenantLifecycleInvalid('managed customer client name changed');
    }

    $rawCustomerId = $client['suite_customer_id'] ?? null;
    $sourceVersion = (int)($client['suite_customer_version'] ?? 0);
    if (is_string($rawCustomerId) && mp_managed_customer_uuidv4_valid($rawCustomerId)
        && $sourceVersion >= 1) {
        mp_managed_customer_assert_active_sequence(
            $pdo,
            $tenantId,
            $tenantSlug,
            $rawCustomerId,
            $sourceVersion,
            $displayName
        );
        return [
            'adopted' => false,
            'client_id' => (int)$client['id'],
            'customer_id' => $rawCustomerId,
            'source_version' => $sourceVersion,
            'event_id' => null,
            'display_name' => $displayName,
        ];
    }
    if ($rawCustomerId !== null || $sourceVersion !== 0) {
        throw new TenantLifecycleInvalid('managed customer identity is inconsistent');
    }

    $customerId = mp_managed_customer_uuidv4();
    $eventId = mp_managed_customer_uuidv4();
    mp_managed_customer_payload($tenantSlug, $customerId, 1, $displayName, 'active', $eventId);
    $update = tenant_prepare(
        $pdo,
        'UPDATE clients SET suite_customer_id = ?, suite_customer_version = 1
          WHERE id = ? AND tenant_id = ? AND name = ?
            AND suite_customer_id IS NULL AND suite_customer_version = 0',
        $tenantId
    );
    $update->execute([$customerId, (int)$client['id'], $tenantId, $displayName]);
    if ($update->rowCount() !== 1) {
        throw new TenantLifecycleInvalid('managed customer adoption lost its locked precondition');
    }
    mp_managed_customer_enqueue(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        1,
        $displayName,
        'active',
        null,
        $eventId
    );
    return [
        'adopted' => true,
        'client_id' => (int)$client['id'],
        'customer_id' => $customerId,
        'source_version' => 1,
        'event_id' => $eventId,
        'display_name' => $displayName,
    ];
}

/**
 * Active-only adoption for one exact legacy client. Must run inside mp_active_tenant_write().
 *
 * @return array{adopted:bool,client_id:int,customer_id:string,source_version:int,event_id:?string,display_name:string}
 */
function mp_managed_customer_adopt_client(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    string $expectedDisplayName
): array {
    $tenantSlug = mp_managed_customer_tenant_slug($pdo, $tenantId);
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    if ($client === null) throw new TenantLifecycleInvalid('managed customer client is unknown');
    return mp_managed_customer_adopt_locked($pdo, $tenantId, $tenantSlug, $client, $expectedDisplayName);
}

/**
 * Rename one stable active client and freeze the next active version atomically. Exact no-op emits
 * no event. Must run inside mp_active_tenant_write().
 *
 * @return array{renamed:bool,client_id:int,customer_id:string,source_version:int,event_id:?string,display_name:string}
 */
function mp_managed_customer_rename_client(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    string $expectedDisplayName,
    int $expectedSourceVersion,
    string $newDisplayName
): array {
    if ($expectedSourceVersion < 1) {
        throw new TenantLifecycleInvalid('managed customer rename version is invalid');
    }
    $tenantSlug = mp_managed_customer_tenant_slug($pdo, $tenantId);
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    if ($client === null) throw new TenantLifecycleInvalid('managed customer client is unknown');
    if (mp_house_reclaim_client_row_reserved($client)
        || mp_house_reclaim_client_name_reserved($tenantId, $newDisplayName)) {
        throw new TenantLifecycleInvalid('reserved reclaim client is not a managed customer');
    }

    $displayName = (string)($client['name'] ?? '');
    $customerId = $client['suite_customer_id'] ?? null;
    $sourceVersion = (int)($client['suite_customer_version'] ?? 0);
    if (!is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId) || $sourceVersion < 1) {
        throw new TenantLifecycleInvalid('managed customer identity is inconsistent');
    }
    if ($displayName !== $expectedDisplayName || $sourceVersion !== $expectedSourceVersion) {
        throw new TenantLifecycleInvalid('managed customer rename precondition changed');
    }
    $currentEvent = mp_managed_customer_current_event($pdo, $tenantId, $tenantSlug, $client);
    if ($newDisplayName === $displayName) {
        return [
            'renamed' => false,
            'client_id' => (int)$client['id'],
            'customer_id' => $customerId,
            'source_version' => $sourceVersion,
            'event_id' => null,
            'display_name' => $displayName,
        ];
    }

    $nextVersion = $sourceVersion + 1;
    $eventId = mp_managed_customer_uuidv4();
    mp_managed_customer_payload(
        $tenantSlug,
        $customerId,
        $nextVersion,
        $newDisplayName,
        $currentEvent['status'],
        $eventId
    );
    $update = tenant_prepare(
        $pdo,
        'UPDATE clients SET name = ?, suite_customer_version = ?
          WHERE id = ? AND tenant_id = ? AND name = ?
            AND suite_customer_id = ? AND suite_customer_version = ?',
        $tenantId
    );
    $update->execute([
        $newDisplayName,
        $nextVersion,
        $clientId,
        $tenantId,
        $displayName,
        $customerId,
        $sourceVersion,
    ]);
    if ($update->rowCount() !== 1) {
        throw new TenantLifecycleInvalid('managed customer rename lost its locked precondition');
    }
    mp_managed_customer_enqueue(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        $nextVersion,
        $newDisplayName,
        $currentEvent['status'],
        null,
        $eventId
    );
    return [
        'renamed' => true,
        'client_id' => $clientId,
        'customer_id' => $customerId,
        'source_version' => $nextVersion,
        'event_id' => $eventId,
        'display_name' => $newDisplayName,
    ];
}

/**
 * Delete an ordinary client only after freezing its inactive event. Legacy clients created before
 * this migration are adopted with active v1 and then inactive v2 in the same transaction, so a
 * downstream never sees an unexplained tombstone. All scoped enrollment keys are deleted in
 * the same transaction, invalidating setup links. The reserved reclaim row is always untouched.
 *
 * @return array{ok:bool,error:?string}
 */
function mp_managed_customer_delete_client(PDO $pdo, int $tenantId, int $clientId): array
{
    if ($clientId <= 0) return ['ok' => false, 'error' => 'Unknown client.'];
    $tenantSlug = mp_managed_customer_tenant_slug($pdo, $tenantId);
    $client = mp_managed_customer_lock_client($pdo, $tenantId, $clientId);
    if ($client === null) return ['ok' => false, 'error' => 'Unknown client.'];
    if (mp_house_reclaim_client_row_reserved($client)) {
        return ['ok' => false, 'error' => 'The reserved reclaim client cannot be deleted.'];
    }
    if ((int)$client['agent_count'] > 0) {
        return ['ok' => false, 'error' => 'Move every assigned computer before deleting this client.'];
    }

    // The client lock also serializes Android mapping and sync writes. Older installations
    // may not have these additive tables yet; any other database failure must still surface.
    foreach (['android_enterprise_mappings', 'android_devices'] as $androidTable) {
        $metadata = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?")
            : $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $metadata->execute([$androidTable]);
        if ($metadata->fetchColumn() === false) continue;
        $assigned = $androidTable === 'android_enterprise_mappings'
            ? tenant_query($pdo, 'SELECT 1 FROM android_enterprise_mappings WHERE tenant_id=? AND client_id=? LIMIT 1',
                [$tenantId, $clientId], $tenantId)->fetchColumn()
            : tenant_query($pdo, 'SELECT 1 FROM android_devices WHERE tenant_id=? AND client_id=? LIMIT 1',
                [$tenantId, $clientId], $tenantId)->fetchColumn();
        if ($assigned !== false) {
            return ['ok' => false, 'error' => 'This client has Android inventory connected. Have a service administrator resolve its Android ownership before deleting the client.'];
        }
    }

    $displayName = (string)$client['name'];
    $adoption = mp_managed_customer_adopt_locked(
        $pdo,
        $tenantId,
        $tenantSlug,
        $client,
        $displayName
    );
    $customerId = $adoption['customer_id'];
    $version = $adoption['source_version'];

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
    // Enrollment rechecks client/key ownership under this same tenant lock. Remove the
    // secrets before the client FK can set client_id to NULL; downstream failures roll both back.
    tenant_query($pdo, 'DELETE FROM enrollment_keys WHERE client_id IN
        (SELECT id FROM clients WHERE id = ? AND tenant_id = ?)',
        [$clientId, $tenantId], $tenantId);
    $delete = tenant_prepare($pdo, 'DELETE FROM clients WHERE id = ? AND tenant_id = ?', $tenantId);
    $delete->execute([$clientId, $tenantId]);
    if ($delete->rowCount() !== 1) {
        throw new TenantLifecycleInvalid('managed customer deletion was not committed');
    }
    return ['ok' => true, 'error' => null];
}

/** Digest of one customer's exact frozen rows in source-version order; used only inside plan HMACs. */
function mp_managed_customer_history_sha256(array $rows): string
{
    $digest = hash_init('sha256');
    foreach ($rows as $row) hash_update($digest, (string)($row['payload_json'] ?? '') . "\n");
    return hash_final($digest);
}

/**
 * Recreate one removed client's local projection under its SAME stable UUID by appending the next
 * ACTIVE version after its retained inactive history. The caller owns the active-tenant transaction
 * and any identity-binding lock. History rows are never rewritten, and nothing old is revived: the
 * restored client starts without notes, enrollment keys or devices. After commit, an exact retry
 * returns the same restored version and event instead of emitting another.
 *
 * Retained occurrence times must never go backwards, and the new active version's occurrence
 * ($occurredAt, default now) must not precede the latest retained one. Either violation refuses
 * before any write; retained history is neither rewritten nor hidden.
 *
 * Only the paired identity restore passes $admit. `admission` reports the restored version's
 * stored marker; a replay never upgrades a NULL one.
 *
 * @return array{outcome:string,client_id:int,customer_id:string,inactive_version:int,source_version:int,
 *   event_id:?string,display_name:string,history_sha256:string,admission:?string,events:list<array<string,mixed>>}
 */
function mp_managed_customer_restore_locked(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    string $customerId,
    string $expectedDisplayName,
    int $expectedInactiveVersion,
    bool $apply,
    ?int $occurredAt = null,
    bool $admit = false
): array {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId
        || !mp_managed_customer_uuidv4_valid($customerId)
        || !mp_managed_customer_display_name_valid($expectedDisplayName)
        || mp_house_reclaim_client_name_reserved($tenantId, $expectedDisplayName)
        || $expectedInactiveVersion < 2
        || $expectedInactiveVersion >= MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS
        || !hash_equals(mp_managed_customer_active_tenant_slug($pdo, $tenantId), $tenantSlug)) {
        throw new TenantLifecycleInvalid('managed customer restore expectation is invalid');
    }
    $lock = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    $history = tenant_prepare(
        $pdo,
        'SELECT * FROM managed_customer_outbox
          WHERE tenant_id = ? AND suite_customer_id = ?
          ORDER BY source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS + 1) . $lock,
        $tenantId
    );
    $history->execute([$tenantId, $customerId]);
    $rows = $history->fetchAll();
    $events = [];
    $lastOccurredAt = null;
    foreach ($rows as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) {
            throw new TenantLifecycleInvalid('managed customer restore history is out of order');
        }
        $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
        if ($event['customer_id'] !== $customerId || ($index === 0 && $event['status'] !== 'active')
            || ($lastOccurredAt !== null && strcmp((string)$event['occurred_at'], $lastOccurredAt) < 0)) {
            throw new TenantLifecycleInvalid('managed customer restore history is inconsistent');
        }
        $lastOccurredAt = (string)$event['occurred_at'];
        $events[] = $event;
    }
    $restoredVersion = $expectedInactiveVersion + 1;
    $removed = $events[$expectedInactiveVersion - 1] ?? null;
    if (!in_array(count($events), [$expectedInactiveVersion, $restoredVersion], true)
        || !is_array($removed) || $removed['status'] !== 'inactive'
        || $removed['display_name'] !== $expectedDisplayName) {
        throw new TenantLifecycleInvalid('managed customer restore precondition changed');
    }
    $client = tenant_prepare(
        $pdo,
        'SELECT id, tenant_id, name, suite_customer_id, suite_customer_version
           FROM clients WHERE tenant_id = ? AND suite_customer_id = ?' . $lock,
        $tenantId
    );
    $client->execute([$tenantId, $customerId]);
    $clients = $client->fetchAll();
    $result = [
        'client_id' => 0,
        'customer_id' => $customerId,
        'inactive_version' => $expectedInactiveVersion,
        'source_version' => $restoredVersion,
        'event_id' => null,
        'display_name' => $expectedDisplayName,
        'history_sha256' => mp_managed_customer_history_sha256(array_slice($rows, 0, $expectedInactiveVersion)),
        'admission' => null,
        'events' => $events,
    ];

    if (count($events) === $restoredVersion) {
        $restored = $events[$restoredVersion - 1];
        $existing = $clients[0] ?? null;
        if (count($clients) !== 1 || !is_array($existing)
            || $restored['status'] !== 'active' || $restored['display_name'] !== $expectedDisplayName
            || (string)$existing['name'] !== $expectedDisplayName
            || (int)$existing['suite_customer_version'] !== $restoredVersion) {
            throw new TenantLifecycleInvalid('managed customer restore precondition changed');
        }
        return ['outcome' => 'existing', 'client_id' => (int)$existing['id'],
            'event_id' => (string)$restored['event_id'],
            'admission' => $rows[$restoredVersion - 1]['admission'] ?? null] + $result;
    }
    if ($clients !== []) {
        throw new TenantLifecycleInvalid('managed customer restore requires an absent client');
    }
    $name = tenant_prepare($pdo, 'SELECT COUNT(*) FROM clients WHERE tenant_id = ? AND name = ?', $tenantId);
    $name->execute([$tenantId, $expectedDisplayName]);
    if ((int)$name->fetchColumn() !== 0) {
        throw new TenantLifecycleInvalid('managed customer restore name is already in use');
    }
    // A rolled-back clock or a future-skewed retained event would otherwise freeze v(N+1) before vN.
    $occurredAt ??= time();
    if (strcmp(gmdate('Y-m-d\TH:i:s\Z', $occurredAt), (string)$lastOccurredAt) < 0) {
        throw new TenantLifecycleInvalid('managed customer restore occurrence precedes its retained history');
    }
    if (!$apply) return ['outcome' => 'eligible'] + $result;

    // Payload validation happens before either INSERT so malformed input cannot leave a local-only row.
    $eventId = mp_managed_customer_uuidv4();
    mp_managed_customer_payload($tenantSlug, $customerId, $restoredVersion, $expectedDisplayName, 'active', $eventId,
        $occurredAt);
    tenant_query(
        $pdo,
        'INSERT INTO clients
            (tenant_id, name, notes, suite_customer_id, suite_customer_version)
         VALUES (?,?,?,?,?)',
        [$tenantId, $expectedDisplayName, '', $customerId, $restoredVersion],
        $tenantId
    );
    $clientId = (int)$pdo->lastInsertId();
    if ($clientId <= 0) throw new TenantLifecycleInvalid('managed customer restore client id is invalid');
    mp_managed_customer_enqueue(
        $pdo,
        $tenantId,
        $tenantSlug,
        $customerId,
        $restoredVersion,
        $expectedDisplayName,
        'active',
        $occurredAt,
        $eventId,
        $admit ? 'restored' : null
    );
    $restoredRow = mp_managed_customer_event_for_sequence($pdo, $tenantId, $customerId, $restoredVersion);
    $events[] = mp_managed_customer_event_from_outbox_row($restoredRow, $tenantId, $tenantSlug);
    return ['outcome' => 'created', 'client_id' => $clientId, 'event_id' => $eventId,
        'admission' => $restoredRow['admission'] ?? null, 'events' => $events] + $result;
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

/** Lexical object-key uniqueness after native JSON validation, including escaped spellings. */
function mp_managed_customer_json_object_keys_unique(string $body): bool
{
    $stack = [];
    for ($i = 0, $length = strlen($body); $i < $length; $i++) {
        $char = $body[$i];
        if ($char === '{') $stack[] = [];
        elseif ($char === '[') $stack[] = null;
        elseif ($char === '}' || $char === ']') array_pop($stack);
        elseif ($char === '"') {
            $start = $i++;
            while ($i < $length) {
                if ($body[$i] === '\\') { $i += 2; continue; }
                if ($body[$i] === '"') break;
                $i++;
            }
            $next = $i + 1;
            while ($next < $length && str_contains(" \t\r\n", $body[$next])) $next++;
            if ($next < $length && $body[$next] === ':') {
                $key = json_decode(substr($body, $start, $i - $start + 1), true, 2, JSON_THROW_ON_ERROR);
                $frame = count($stack) - 1;
                if (array_key_exists($key, $stack[$frame])) return false;
                $stack[$frame][$key] = true;
            }
        }
    }
    return true;
}

/** Decode one frozen outbox row and prove every duplicated routing/version field still agrees. */
function mp_managed_customer_event_from_outbox_row(
    array $row,
    int $tenantId,
    string $tenantSlug
): array {
    try {
        $body = (string)($row['payload_json'] ?? '');
        $event = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        if (!mp_managed_customer_json_object_keys_unique($body)) {
            throw new TenantLifecycleInvalid('managed customer frozen event is invalid');
        }
    } catch (Throwable $e) {
        throw new TenantLifecycleInvalid('managed customer frozen event is invalid');
    }
    if (!is_array($event) || !mp_managed_customer_event_valid($event)
        || (int)($row['tenant_id'] ?? 0) !== $tenantId
        || !is_string($row['suite_customer_id'] ?? null)
        || !is_string($row['event_id'] ?? null)
        || !is_string($row['status'] ?? null)
        || !hash_equals($tenantSlug, (string)$event['tenant_slug'])
        || !hash_equals((string)$row['suite_customer_id'], (string)$event['customer_id'])
        || !hash_equals((string)$row['event_id'], (string)$event['event_id'])
        || (int)($row['source_version'] ?? 0) !== (int)$event['source_version']
        || !hash_equals((string)$row['status'], (string)$event['status'])
        // A60: an SH2 body's `admission` must equal the row's stored marker. An SH1 body is read
        // as frozen whatever its marker; nothing is ever derived from the marker into the body.
        || (array_key_exists('admission', $event) && ($row['admission'] ?? null) !== $event['admission'])) {
        throw new TenantLifecycleInvalid('managed customer frozen event is inconsistent');
    }
    return $event;
}

/**
 * Prove that a tenant-wide candidate belongs to one complete, ordered customer lifecycle.
 * Version 1 must be canonical `active` and every earlier version must already be delivered.
 * Later `active` and `inactive` versions may alternate for an explicit reactivation lifecycle.
 * The bounded lineage is locked with the candidate, so a malformed, skipped, dead-lettered, or
 * otherwise unproven history cannot reach the network.
 */
function mp_managed_customer_prove_tenant_wide_lineage(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $candidate
): void {
    if (!$pdo->inTransaction() || tenant_require() !== $tenantId) {
        throw new TenantLifecycleInvalid('managed customer lineage proof requires the bound tenant transaction');
    }
    $customerId = $candidate['suite_customer_id'] ?? null;
    $candidateVersion = (int)($candidate['source_version'] ?? 0);
    if (!is_string($customerId) || !mp_managed_customer_uuidv4_valid($customerId)
        || $candidateVersion < 1 || $candidateVersion > MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS) {
        throw new TenantLifecycleInvalid('managed customer tenant-wide lineage is invalid');
    }

    $statement = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? tenant_prepare(
            $pdo,
            'SELECT * FROM managed_customer_outbox
              WHERE tenant_id = ? AND suite_customer_id = ? AND source_version <= ?
              ORDER BY source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS + 1),
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT * FROM managed_customer_outbox
              WHERE tenant_id = ? AND suite_customer_id = ? AND source_version <= ?
              ORDER BY source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS + 1)
                . ' FOR UPDATE',
            $tenantId
        );
    $statement->execute([$tenantId, $customerId, $candidateVersion]);
    $lineage = $statement->fetchAll();
    if (count($lineage) !== $candidateVersion) {
        throw new TenantLifecycleInvalid('managed customer tenant-wide lineage has a version gap');
    }

    foreach ($lineage as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) {
            throw new TenantLifecycleInvalid('managed customer tenant-wide lineage is out of order');
        }
        $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
        if ($index === 0 && $event['status'] !== 'active') {
            throw new TenantLifecycleInvalid('managed customer tenant-wide lineage lacks active version one');
        }
        $isCandidate = $index === $candidateVersion - 1;
        if (!$isCandidate && (($row['delivered_at'] ?? null) === null
            || ($row['dead_lettered_at'] ?? null) !== null)) {
            throw new TenantLifecycleInvalid('managed customer tenant-wide lineage is not delivered in order');
        }
        if ($isCandidate
            && ((int)($row['id'] ?? 0) !== (int)($candidate['id'] ?? 0)
                || !hash_equals((string)($row['event_id'] ?? ''), (string)($candidate['event_id'] ?? '')))) {
            throw new TenantLifecycleInvalid('managed customer tenant-wide candidate changed');
        }
    }
}

/** Load one exact event inside the bound tenant; no cross-tenant event-id resolver exists. */
function mp_managed_customer_event_row(PDO $pdo, int $tenantId, string $eventId): ?array
{
    if (tenant_require() !== $tenantId || !mp_managed_customer_uuidv4_valid($eventId)) {
        throw new TenantLifecycleInvalid('managed customer event lookup is invalid');
    }
    $statement = tenant_prepare(
        $pdo,
        'SELECT * FROM managed_customer_outbox WHERE event_id = ? AND tenant_id = ?',
        $tenantId
    );
    $statement->execute([$eventId, $tenantId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Re-send one already-delivered immutable event without updating, re-queuing, or locking its outbox
 * row. The active tenant registry row is held from routing validation through the send, matching the
 * ordinary dispatcher lifecycle gate. Current transport enablement and both sender allowlists are
 * mandatory.
 *
 * @param null|callable(string,?string&,?int&):bool $sender
 * @return array{sent:bool,error:?string,http_status:?int,event:array}
 */
function mp_managed_customer_replay_delivered(
    PDO $pdo,
    int $tenantId,
    string $eventId,
    string $expectedCustomerId,
    int $expectedSourceVersion,
    string $expectedDisplayName,
    string $expectedStatus,
    ?callable $sender = null
): array {
    if (!mp_managed_customer_dispatch_enabled()) {
        throw new TenantLifecycleInvalid('managed customer replay requires enabled dispatch');
    }
    if (!mp_managed_customer_uuidv4_valid($expectedCustomerId)
        || $expectedSourceVersion < 1
        || !mp_managed_customer_display_name_valid($expectedDisplayName)
        || !in_array($expectedStatus, ['active', 'inactive'], true)) {
        throw new TenantLifecycleInvalid('managed customer replay expectation is invalid');
    }
    $sender = $sender ?? static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_post($rawBody, $error, $httpStatus);
    };
    return mp_active_tenant_write(
        $pdo,
        $tenantId,
        static function (PDO $transactionPdo) use (
            $tenantId,
            $eventId,
            $expectedCustomerId,
            $expectedSourceVersion,
            $expectedDisplayName,
            $expectedStatus,
            $sender
        ): array {
            $tenantSlug = mp_managed_customer_tenant_slug($transactionPdo, $tenantId);
            $allowlists = mp_managed_customer_dispatch_allowlists_required();
            if (mp_managed_customer_dispatch_route(
                $allowlists,
                $tenantSlug,
                $expectedCustomerId
            ) !== 'customer') {
                throw new TenantLifecycleInvalid('managed customer replay requires an exact customer allowlist');
            }

            $row = mp_managed_customer_event_row($transactionPdo, $tenantId, $eventId);
            if ($row === null || ($row['delivered_at'] ?? null) === null
                || ($row['dead_lettered_at'] ?? null) !== null) {
                throw new TenantLifecycleInvalid('managed customer replay event is not delivered');
            }
            $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
            if (!hash_equals($expectedCustomerId, (string)$event['customer_id'])
                || (int)$event['source_version'] !== $expectedSourceVersion
                || !hash_equals($expectedDisplayName, (string)$event['display_name'])
                || !hash_equals($expectedStatus, (string)$event['status'])) {
                throw new TenantLifecycleInvalid('managed customer replay expectation changed');
            }

            $error = null;
            $httpStatus = null;
            $sent = $sender((string)$row['payload_json'], $error, $httpStatus);
            $safeError = null;
            if (!$sent) {
                $candidate = (string)($error ?? 'delivery_failed');
                $safeError = preg_match('/^[a-z0-9_]{1,64}$/D', $candidate) === 1
                    ? $candidate
                    : 'delivery_failed';
            }
            return [
                'sent' => $sent,
                'error' => $safeError,
                'http_status' => $httpStatus === null ? null : max(0, min(999, $httpStatus)),
                'event' => $event,
            ];
        }
    );
}

/** @return array{endpoint:string,hmac_secret:string,timeout_seconds:int}|null */
function mp_managed_customer_dispatch_transport(): ?array
{
    $raw = cfg('managed_customer_dispatch', []);
    if (!is_array($raw)) return null;
    $endpoint = $raw['endpoint'] ?? null;
    $secret = $raw['hmac_secret'] ?? null;
    $timeout = $raw['timeout_seconds'] ?? 12;
    if (!is_string($endpoint) || !is_string($secret) || !is_int($timeout)
        || $timeout < 1 || $timeout > 30) {
        return null;
    }
    $parts = parse_url($endpoint);
    if (!is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || (string)($parts['host'] ?? '') === ''
        || (string)($parts['path'] ?? '') !== MP_MANAGED_CUSTOMER_RECEIVER_PATH
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || strlen($secret) < 32 || str_starts_with($secret, 'CHANGE_ME_')) {
        return null;
    }
    return [
        'endpoint' => $endpoint,
        'hmac_secret' => $secret,
        'timeout_seconds' => $timeout,
    ];
}

/** POST one frozen event. Response/error text is bounded and never stores the response body. */
function mp_managed_customer_post(string $rawBody, ?string &$error = null, ?int &$httpStatus = null): bool
{
    $config = mp_managed_customer_dispatch_transport();
    if ($config === null) {
        $error = 'invalid_configuration';
        return false;
    }
    $endpoint = $config['endpoint'];
    $secret = $config['hmac_secret'];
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
    $timeout = $config['timeout_seconds'];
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

/** Send and record one already-locked candidate; callers retain their routing and transaction rules. */
function mp_managed_customer_deliver_locked(PDO $transactionPdo, int $tenantId, array $row, callable $sender): array
{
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

/** Return one confirmed dead letter to normal dispatch, preserving the frozen event and last HTTP status. */
function mp_managed_customer_requeue_dead_letter(
    PDO $pdo, int $tenantId, string $tenantSlug, array $expected, bool $plan
): array {
    $callerOwnsTransaction = $pdo->inTransaction();
    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $tx) use (
        $tenantId, $tenantSlug, $expected, $plan, $callerOwnsTransaction
    ): array {
        if (!mp_managed_customer_dispatch_enabled() || mp_managed_customer_tenant_slug($tx, $tenantId) !== $tenantSlug
            || !in_array($tenantSlug, mp_managed_customer_dispatch_allowlists_required()['tenant_slugs'], true)) {
            throw new TenantLifecycleInvalid('managed customer requeue requires an enabled, allowlisted provider');
        }
        $outboxId = $expected['outbox_id'] ?? null;
        if (!is_int($outboxId) || $outboxId < 1) throw new TenantLifecycleInvalid('invalid requeue outbox id');
        $row = tenant_query($tx,
            'SELECT * FROM managed_customer_outbox WHERE tenant_id = ? AND id = ?
                AND delivered_at IS NULL AND dead_lettered_at IS NOT NULL'
                . ($tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'),
            [$tenantId, $outboxId], $tenantId)->fetch();
        if (!is_array($row) || mp_managed_customer_exact_armed($row['last_error'])) {
            throw new TenantLifecycleInvalid('managed customer dead letter unavailable');
        }
        $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
        foreach (['event_id', 'customer_id', 'source_version', 'status', 'display_name'] as $key) {
            if ($event[$key] !== ($expected[$key] ?? null)) throw new TenantLifecycleInvalid('requeue tuple changed');
        }
        if (hash('sha256', $row['payload_json']) !== ($expected['payload_sha256'] ?? null)) {
            throw new TenantLifecycleInvalid('requeue payload changed');
        }
        // Versions are unique per customer. Counting delivered versions in [1, target) also detects gaps.
        $delivered = tenant_query($tx,
            'SELECT COUNT(*) FROM managed_customer_outbox WHERE tenant_id = ? AND suite_customer_id = ?
                AND source_version >= 1 AND source_version < ? AND delivered_at IS NOT NULL AND dead_lettered_at IS NULL',
            [$tenantId, $event['customer_id'], $event['source_version']], $tenantId)->fetchColumn();
        if ((int)$delivered !== $event['source_version'] - 1) {
            throw new TenantLifecycleInvalid('managed customer requeue has an undelivered or missing predecessor');
        }
        if ($plan) return ['eligible' => true];
        // A caller can commit its own transaction after the operator returns a refusal.
        if ($callerOwnsTransaction) $tx->exec('SAVEPOINT mp_managed_customer_requeue');
        try {
            $update = tenant_query($tx,
                "UPDATE managed_customer_outbox SET attempts = 0, dead_lettered_at = NULL, next_attempt_at = ?, last_error = ''
                  WHERE tenant_id = ? AND id = ? AND delivered_at IS NULL AND dead_lettered_at IS NOT NULL",
                [gmdate('Y-m-d H:i:s'), $tenantId, $outboxId], $tenantId);
            if ($update->rowCount() !== 1) throw new TenantLifecycleInvalid('managed customer dead letter changed');
            $detail = sprintf('outbox_id=%d event_id=%s customer_id=%s source_version=%d',
                $outboxId, $event['event_id'], $event['customer_id'], $event['source_version']);
            mp_audit_write($tx, $tenantId, null, null, 'managed_customer_requeue_dead_letter', $detail, '', true);
        } catch (Throwable $error) {
            if ($callerOwnsTransaction && $tx->inTransaction()) $tx->exec('ROLLBACK TO SAVEPOINT mp_managed_customer_requeue');
            throw $error;
        } finally {
            if ($callerOwnsTransaction && $tx->inTransaction()) $tx->exec('RELEASE SAVEPOINT mp_managed_customer_requeue');
        }
        return ['requeued' => true];
    });
}

/** Exact pending inactive selection, repeated under the tenant/outbox locks before any send. */
function mp_managed_customer_inactive_candidate(
    PDO $pdo, int $tenantId, string $tenantSlug, array $expected, bool $locked
): array {
    if (tenant_require() !== $tenantId || !mp_managed_customer_dispatch_enabled()
        || !hash_equals($tenantSlug, mp_managed_customer_active_tenant_slug($pdo, $tenantId))) {
        throw new TenantLifecycleInvalid('inactive delivery provider unavailable');
    }
    $allowlists = mp_managed_customer_dispatch_allowlists_required();
    if (!in_array($tenantSlug, $allowlists['tenant_slugs'], true)) {
        throw new TenantLifecycleInvalid('inactive delivery requires the primary provider allowlist');
    }
    $query = tenant_prepare(
        $pdo,
        'SELECT o.* FROM managed_customer_outbox o
             WHERE o.id = ? AND o.tenant_id = ? AND o.event_id = ? AND o.suite_customer_id = ?
               AND o.source_version = ? AND o.status = ? AND o.delivered_at IS NULL
               AND o.dead_lettered_at IS NULL AND o.next_attempt_at <= ? AND o.attempts < o.max_attempts
               AND NOT EXISTS (SELECT 1 FROM managed_customer_outbox prior
                    WHERE prior.tenant_id = ? AND prior.suite_customer_id = o.suite_customer_id
                      AND prior.source_version < o.source_version AND prior.delivered_at IS NULL)'
            . ($locked && (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : ''),
        $tenantId
    );
    $query->execute([$expected['outbox_id'], $tenantId, $expected['event_id'], $expected['customer_id'],
        $expected['source_version'], 'inactive', gmdate('Y-m-d H:i:s'), $tenantId]);
    $row = $query->fetch();
    if (!is_array($row)) throw new TenantLifecycleInvalid('inactive delivery candidate unavailable');
    $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
    if ((int)$row['id'] !== $expected['outbox_id']
        || !hash_equals($expected['event_id'], (string)$event['event_id'])
        || !hash_equals($expected['customer_id'], (string)$event['customer_id'])
        || $expected['source_version'] !== (int)$event['source_version']
        || $event['status'] !== 'inactive'
        || !hash_equals($expected['display_name'], (string)$event['display_name'])
        || !hash_equals($expected['payload_sha256'], hash('sha256', (string)$row['payload_json']))) {
        throw new TenantLifecycleInvalid('inactive delivery expectation changed');
    }
    return $row;
}

/**
 * Operator-only authority for one explicitly confirmed inactive event, never a cron route.
 * Own the commit boundary, enter the sender at most once, and never retry an uncertain outcome.
 */
function mp_managed_customer_deliver_inactive_event(
    PDO $pdo, int $tenantId, string $tenantSlug, array $expected, bool $plan, ?callable $sender = null
): array {
    if ($pdo->inTransaction()) {
        throw new TenantLifecycleInvalid('inactive delivery must own its transaction');
    }
    if (!is_int($expected['outbox_id'] ?? null) || $expected['outbox_id'] <= 0
        || !mp_managed_customer_uuidv4_valid($expected['event_id'] ?? '')
        || !mp_managed_customer_uuidv4_valid($expected['customer_id'] ?? '')
        || !is_int($expected['source_version'] ?? null) || $expected['source_version'] < 2
        || ($expected['status'] ?? null) !== 'inactive'
        || !mp_managed_customer_display_name_valid($expected['display_name'] ?? '')
        || !is_string($expected['payload_sha256'] ?? null)
        || preg_match('/^[a-f0-9]{64}$/D', $expected['payload_sha256']) !== 1) {
        throw new TenantLifecycleInvalid('invalid inactive delivery expectation');
    }
    mp_managed_customer_inactive_candidate($pdo, $tenantId, $tenantSlug, $expected, false);
    $sender ??= static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_post($rawBody, $error, $httpStatus);
    };
    $senderEntered = false;
    $deliveryError = null;
    $deliveryHttp = null;
    $trackedSender = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
        $sender, &$senderEntered, &$deliveryError, &$deliveryHttp
    ): bool {
        $senderEntered = true; // This records function entry, not proof that an HTTP request began.
        $sent = $sender($rawBody, $error, $httpStatus);
        $deliveryError = $error;
        $deliveryHttp = $httpStatus;
        return $sent;
    };
    try {
        $result = mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
            $tenantId, $tenantSlug, $expected, $plan, $trackedSender
        ): array {
            $row = mp_managed_customer_inactive_candidate($transactionPdo, $tenantId, $tenantSlug, $expected, true);
            mp_managed_customer_prove_tenant_wide_lineage($transactionPdo, $tenantId, $tenantSlug, $row);
            if ($plan) return ['eligible' => true];
            return mp_managed_customer_deliver_locked($transactionPdo, $tenantId, $row, $trackedSender);
        });
    } catch (Throwable $error) {
        if (!$senderEntered) throw $error;
        // The receiver may have committed even when our transaction/sender/commit threw. No resend.
        return ['delivered' => null, 'outcome_recorded' => null, 'sender_entered' => true,
            'delivery_error' => 'delivery_outcome_unknown', 'http_status' => null];
    }
    if ($plan) return $result;
    $safeError = $result['sent'] ? null : (string)($deliveryError ?? 'delivery_failed');
    if ($safeError !== null && preg_match('/^[a-z0-9_]{1,64}$/D', $safeError) !== 1) $safeError = 'delivery_failed';
    return ['delivered' => $result['sent'], 'outcome_recorded' => true, 'sender_entered' => $senderEntered,
        'delivery_error' => $safeError, 'http_status' => $deliveryHttp === null ? null : max(0, min(999, $deliveryHttp))];
}

/**
 * A80 exact-intent sentinel. The WHOLE stored error is `opexact_armed_` and 32 lowercase hex digits
 * (46 ASCII bytes). A prefix, another case or length, or any lookalike is not this state.
 */
const MP_MANAGED_CUSTOMER_EXACT_ARMED_PATTERN = '/\Aopexact_armed_[0-9a-f]{32}\z/';
/** The closed expected tuple of both exact operations, in this order. */
const MP_MANAGED_CUSTOMER_EXACT_TUPLE_KEYS = [
    'tenant_slug', 'outbox_id', 'event_id', 'customer_id', 'source_version', 'status', 'display_name',
    'payload_sha256', 'restored_source_version', 'restored_event_id', 'restored_payload_sha256',
];

/** An exact-intent outcome that is not a confirmed success; the armed nonce must stay durable. */
final class MpManagedCustomerExactUnresolved extends RuntimeException {}

function mp_managed_customer_exact_armed(mixed $error): bool
{
    return is_string($error) && strlen($error) === 46
        && preg_match(MP_MANAGED_CUSTOMER_EXACT_ARMED_PATTERN, $error) === 1;
}

/**
 * SQL twin of mp_managed_customer_exact_armed() over one fixed, closed column: the same exact,
 * case-sensitive length and pattern. COALESCE makes NULL or an ordinary error simply "not armed",
 * so ordinary rows are never filtered out by this predicate.
 */
function mp_managed_customer_exact_armed_sql(PDO $pdo, string $column): string
{
    if (!in_array($column, ['o.last_error', 'o.error_code'], true)) {
        throw new InvalidArgumentException('unknown exact-intent column');
    }
    $value = 'COALESCE(' . $column . ", '')";
    return (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? '(LENGTH(' . $value . ') = 46 AND ' . $value . " GLOB 'opexact_armed_" . str_repeat('[0-9a-f]', 32) . "')"
        : '(LENGTH(' . $value . ') = 46 AND REGEXP_LIKE(' . $value . ", '^opexact_armed_[0-9a-f]{32}$', 'c'))";
}

/** A fresh nonce generated inside each APPLY; it is never accepted from the CLI. */
function mp_managed_customer_exact_sentinel(): string
{
    return 'opexact_armed_' . bin2hex(random_bytes(16));
}

/**
 * The closed expected tuple. An inactive target is the immediate predecessor of the restored
 * pointer; an active target is that pointer itself, with the same event and raw SHA.
 */
function mp_managed_customer_exact_expected_valid(array $expected): bool
{
    if (array_keys($expected) !== MP_MANAGED_CUSTOMER_EXACT_TUPLE_KEYS) return false;
    $sha = static fn(mixed $value): bool => is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    $uuid = static fn(mixed $value): bool => is_string($value) && mp_managed_customer_uuidv4_valid($value);
    if (!is_string($expected['tenant_slug']) || !mp_tenant_slug_valid($expected['tenant_slug'])
        || !is_int($expected['outbox_id']) || $expected['outbox_id'] < 1
        || !$uuid($expected['event_id']) || !$uuid($expected['customer_id']) || !$uuid($expected['restored_event_id'])
        || !is_int($expected['source_version']) || !is_int($expected['restored_source_version'])
        || $expected['restored_source_version'] < 3
        || $expected['restored_source_version'] > MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS
        || !is_string($expected['display_name']) || !mp_managed_customer_display_name_valid($expected['display_name'])
        || !$sha($expected['payload_sha256']) || !$sha($expected['restored_payload_sha256'])) {
        return false;
    }
    return ($expected['status'] === 'inactive'
            && $expected['source_version'] === $expected['restored_source_version'] - 1
            && $expected['event_id'] !== $expected['restored_event_id'])
        || ($expected['status'] === 'active'
            && $expected['source_version'] === $expected['restored_source_version']
            && $expected['event_id'] === $expected['restored_event_id']
            && $expected['payload_sha256'] === $expected['restored_payload_sha256']);
}

/**
 * Classify the proved target's own delivery state. Delivered counts only with an empty error and an
 * observed 200; any other terminal state refuses. A pending target must be due; Safeharbor keeps its
 * attempts < max rule, ID's repairable attempts == max stays allowed.
 *
 * @return 'pending'|'armed'|'delivered'
 */
function mp_managed_customer_exact_state(array $row, string $error, ?int $httpStatus, bool $allowAtMax): string
{
    $delivered = $row['delivered_at'] ?? null;
    $dead = $row['dead_lettered_at'] ?? null;
    if ($delivered !== null && $dead === null && $error === '' && $httpStatus === 200) return 'delivered';
    if ($delivered !== null || $dead !== null) {
        throw new TenantLifecycleInvalid('exact delivery target is not deliverable');
    }
    if (mp_managed_customer_exact_armed($error)) return 'armed';
    $attempts = (int)($row['attempts'] ?? -1);
    $maxAttempts = (int)($row['max_attempts'] ?? 0);
    if ($attempts < 0 || $maxAttempts < 1 || ($allowAtMax ? $attempts > $maxAttempts : $attempts >= $maxAttempts)
        || strcmp((string)($row['next_attempt_at'] ?? ''), gmdate('Y-m-d H:i:s')) > 0) {
        throw new TenantLifecycleInvalid('exact delivery target is not due');
    }
    return 'pending';
}

/**
 * Prove one exact step of an ALREADY-RESTORED Safeharbor v1 chain inside the bound tenant
 * transaction. The current primary provider and enabled dispatch are required. The complete,
 * contiguous, immutable chain must end at the confirmed restored pointer, genuinely `restored` right
 * after an inactive version. The target is that pointer or its immediate inactive predecessor, with
 * the exact outbox id, event, status, name and raw SHA. Every version BELOW the target is delivered;
 * the target's own state is classified separately.
 *
 * @return array{row:array<string,mixed>,event:array<string,mixed>}
 */
function mp_managed_customer_exact_chain(PDO $pdo, int $tenantId, string $tenantSlug, array $expected): array
{
    if (!mp_managed_customer_exact_expected_valid($expected) || !$pdo->inTransaction()
        || tenant_require() !== $tenantId || !mp_managed_customer_dispatch_enabled()
        || !hash_equals($expected['tenant_slug'], $tenantSlug)
        || !hash_equals($tenantSlug, mp_managed_customer_active_tenant_slug($pdo, $tenantId))) {
        throw new TenantLifecycleInvalid('exact delivery provider unavailable');
    }
    if (!in_array($tenantSlug, mp_managed_customer_dispatch_allowlists_required()['tenant_slugs'], true)) {
        throw new TenantLifecycleInvalid('exact delivery requires the primary provider allowlist');
    }
    $statement = tenant_prepare(
        $pdo,
        'SELECT * FROM managed_customer_outbox WHERE tenant_id = ? AND suite_customer_id = ?
          ORDER BY source_version ASC LIMIT ' . (MP_MANAGED_CUSTOMER_MAX_LINEAGE_EVENTS + 1)
            . ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'),
        $tenantId
    );
    $statement->execute([$tenantId, $expected['customer_id']]);
    $chain = $statement->fetchAll();
    $head = $expected['restored_source_version'];
    if (count($chain) !== $head) {
        throw new TenantLifecycleInvalid('exact delivery chain does not end at the restored pointer');
    }
    $events = [];
    foreach ($chain as $index => $row) {
        if (!is_array($row) || (int)($row['source_version'] ?? 0) !== $index + 1) {
            throw new TenantLifecycleInvalid('exact delivery chain is not contiguous');
        }
        $events[] = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
    }
    $restored = $chain[$head - 1];
    if ($events[0]['status'] !== 'active' || $events[$head - 1]['status'] !== 'active'
        || $events[$head - 2]['status'] !== 'inactive' || ($restored['admission'] ?? null) !== 'restored'
        || mp_managed_customer_admission_lineage($chain) !== true
        || !hash_equals($expected['restored_event_id'], (string)$restored['event_id'])
        || !hash_equals($expected['restored_payload_sha256'], hash('sha256', (string)$restored['payload_json']))) {
        throw new TenantLifecycleInvalid('exact delivery restored pointer changed');
    }
    $target = $chain[$expected['source_version'] - 1];
    $event = $events[$expected['source_version'] - 1];
    if ((int)$target['id'] !== $expected['outbox_id']
        || !hash_equals($expected['event_id'], (string)$target['event_id'])
        || $event['status'] !== $expected['status']
        || !hash_equals($expected['display_name'], (string)$event['display_name'])
        || !hash_equals($expected['payload_sha256'], hash('sha256', (string)$target['payload_json']))) {
        throw new TenantLifecycleInvalid('exact delivery target changed');
    }
    for ($index = 0; $index < $expected['source_version'] - 1; $index++) {
        if (($chain[$index]['delivered_at'] ?? null) === null || ($chain[$index]['dead_lettered_at'] ?? null) !== null) {
            throw new TenantLifecycleInvalid('exact delivery predecessor is not delivered');
        }
    }
    return ['row' => $target, 'event' => $event];
}

/**
 * Bounded result shared by both exact operations. `stored_prior_http_status` is the row's stored
 * prior/last-observed status, never evidence for this send; `observed_http_status` is what this
 * invocation's sender reported, confirmed only when `state` is `delivered`.
 */
function mp_managed_customer_exact_result(
    string $state, ?string $nonce, bool $senderEntered, ?bool $delivered, ?bool $outcomeRecorded,
    ?int $observedHttp, ?int $storedPriorHttp
): array {
    $bound = static fn(?int $status): ?int => $status === null ? null : max(0, min(999, $status));
    return [
        'state' => $state,
        'nonce' => $nonce === null ? null : substr($nonce, strlen('opexact_armed_')),
        'sender_entered' => $senderEntered,
        'delivered' => $delivered,
        'outcome_recorded' => $outcomeRecorded,
        'observed_http_status' => $bound($observedHttp),
        'stored_prior_http_status' => $bound($storedPriorHttp),
    ];
}

/**
 * A80 operator-only `deliver-restored-event`: one exact step of an already-restored Safeharbor v1
 * chain.
 * - PLAN proves the chain under the locks and writes nothing.
 * - ARM proves it again, then commits ONLY a fresh internal nonce in the target's error column.
 *   Attempts, max, next attempt and the last observed HTTP status are kept.
 * - SEND runs in a new transaction. It repeats every proof and requires THIS invocation's nonce,
 *   then enters the sender at most once with the original frozen bytes. Only a true result with an
 *   observed 200 is a success, recorded by the ordinary success write, which clears the nonce.
 *
 * Anything else is UNRESOLVED: the nonce stays and no failure is recorded over it. An already armed
 * target is held with no send, and nothing here clears a nonce or resends. A delivered target with
 * an observed 200 and the exact tuple is `already_delivered` with no send.
 *
 * @return array<string,mixed>
 */
function mp_managed_customer_deliver_restored_event(
    PDO $pdo, int $tenantId, string $tenantSlug, array $expected, bool $plan, ?callable $sender = null
): array {
    if ($pdo->inTransaction()) {
        throw new TenantLifecycleInvalid('exact delivery must own its transactions');
    }
    if (!mp_managed_customer_exact_expected_valid($expected)) {
        throw new TenantLifecycleInvalid('invalid exact delivery expectation');
    }
    $sender ??= static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_post($rawBody, $error, $httpStatus);
    };
    $proof = static function (PDO $transactionPdo) use ($tenantId, $tenantSlug, $expected): array {
        $proved = mp_managed_customer_exact_chain($transactionPdo, $tenantId, $tenantSlug, $expected);
        $row = $proved['row'];
        $http = ($row['last_http_status'] ?? null) === null ? null : (int)$row['last_http_status'];
        return $proved + ['http' => $http,
            'state' => mp_managed_customer_exact_state($row, (string)($row['last_error'] ?? ''), $http, false)];
    };
    $context = static function (array $proved): array {
        $event = $proved['event'];
        return ['safeharbor_expected' => [
            'provider_tenant_slug' => $event['tenant_slug'], 'event_id' => $event['event_id'],
            'customer_id' => $event['customer_id'], 'source_version' => $event['source_version'],
            'status' => $event['status'], 'display_name' => $event['display_name'],
            'occurred_at' => $event['occurred_at'],
            'request_sha256' => hash('sha256', (string)$proved['row']['payload_json']),
        ]];
    };

    $armed = null;
    $armWritten = false;
    $armProved = null;
    try {
        $checked = mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
            $proof, $plan, $tenantId, &$armed, &$armWritten, &$armProved
        ): array {
            $proved = $proof($transactionPdo);
            if ($plan || $proved['state'] !== 'pending') return $proved;
            $armProved = $proved;
            $sentinel = mp_managed_customer_exact_sentinel();
            $update = tenant_query(
                $transactionPdo,
                'UPDATE managed_customer_outbox SET last_error = ?
                  WHERE id = ? AND tenant_id = ? AND delivered_at IS NULL AND dead_lettered_at IS NULL
                    AND last_error = ?',
                [$sentinel, (int)$proved['row']['id'], $tenantId, (string)$proved['row']['last_error']],
                $tenantId
            );
            if ($update->rowCount() !== 1) throw new TenantLifecycleInvalid('exact delivery could not arm');
            $armWritten = true;
            $armed = $sentinel;
            return $proved;
        });
    } catch (Throwable $error) {
        if (!$armWritten) throw $error;
        // The ARM write ran but its commit is unconfirmed. Never send; a committed nonce holds. The
        // receiver tuple and stored prior status are those of the immutable target proved before the
        // ARM write (A188); a fact that was never established stays NULL.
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
        // Armed earlier and unresolved: HOLD, no send, until a separately reviewed recovery exists.
        return mp_managed_customer_exact_result('unresolved', (string)$checked['row']['last_error'], false,
            null, null, null, $prior) + ['arm_committed' => true, 'armed_by_this_invocation' => false] + $context($checked);
    }
    if ($plan) {
        return mp_managed_customer_exact_result('planned', null, false, false, false, null, $prior) + $context($checked);
    }

    $senderEntered = false;
    $observedHttp = null;
    $successWritten = false;
    $tracked = static function (string $rawBody, ?string &$error, ?int &$httpStatus) use (
        $sender, &$senderEntered, &$observedHttp
    ): bool {
        if ($senderEntered) throw new MpManagedCustomerExactUnresolved('exact delivery sender re-entered');
        $senderEntered = true; // Function entry, not proof that an HTTP request began.
        $sent = $sender($rawBody, $error, $httpStatus);
        $observedHttp = is_int($httpStatus) ? $httpStatus : null;
        // Thrown before deliver_locked() can write its failure path over the durable nonce.
        if ($sent !== true || $httpStatus !== 200) throw new MpManagedCustomerExactUnresolved('exact delivery unconfirmed');
        return true;
    };
    try {
        mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use (
            $proof, $armed, $tenantId, $tracked, &$successWritten
        ): void {
            $proved = $proof($transactionPdo);
            if ($proved['state'] !== 'armed' || !hash_equals((string)$armed, (string)$proved['row']['last_error'])) {
                throw new TenantLifecycleInvalid('exact delivery nonce changed');
            }
            $outcome = mp_managed_customer_deliver_locked($transactionPdo, $tenantId, $proved['row'], $tracked);
            if ($outcome['sent'] !== true) throw new MpManagedCustomerExactUnresolved('exact delivery unconfirmed');
            $successWritten = true;
        });
    } catch (Throwable $error) {
        // Unconfirmed: the receiver may have committed, the nonce may be retained or (after a lost
        // final commit acknowledgement) the success may be committed. Report UNKNOWN, never resend.
        return mp_managed_customer_exact_result('unresolved', $armed, $senderEntered, null,
            $successWritten ? null : false, $observedHttp, $prior)
            + ['arm_committed' => true, 'armed_by_this_invocation' => true] + $context($checked);
    }
    return mp_managed_customer_exact_result('delivered', null, true, true, true, $observedHttp, $prior)
        + $context($checked);
}

/** Count outstanding inactive and dead-lettered events without changing their dispatch state.
 * @return array{stranded:int,never_delivered:int,dead:int}
 */
function mp_managed_customer_held_summary(PDO $pdo): array
{
    $empty = ['stranded' => 0, 'never_delivered' => 0, 'dead' => 0];
    if (!mp_managed_customer_dispatch_enabled()) return $empty;
    $tenantId = tenant_require();
    $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    [$allowlists, $signupAllowed] = mp_managed_customer_dispatch_scope($pdo, $tenantSlug);
    if (!in_array($tenantSlug, $allowlists['tenant_slugs'], true) && !$signupAllowed) return $empty;

    $cutoff = gmdate('Y-m-d H:i:s', time() - MP_MANAGED_CUSTOMER_HELD_GRACE_SECONDS);
    $counts = tenant_query($pdo,
        "SELECT COUNT(CASE WHEN o.status = 'inactive' AND o.created_at <= ? THEN 1 END) AS inactive_count,
                COUNT(CASE WHEN o.status = 'inactive' AND o.created_at <= ? AND EXISTS (
                    SELECT 1 FROM managed_customer_outbox seen WHERE seen.tenant_id = ?
                      AND seen.suite_customer_id = o.suite_customer_id AND seen.delivered_at IS NOT NULL
                ) THEN 1 END) AS stranded, COUNT(o.dead_lettered_at) AS dead
           FROM managed_customer_outbox o WHERE o.tenant_id = ? AND o.delivered_at IS NULL",
        [$cutoff, $cutoff, $tenantId, $tenantId], $tenantId)->fetch();
    $stranded = (int)$counts['stranded'];
    return ['stranded' => $stranded, 'never_delivered' => (int)$counts['inactive_count'] - $stranded,
        'dead' => (int)$counts['dead']];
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
    $empty = ['due' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0];
    if (!mp_managed_customer_dispatch_enabled()) return $empty;
    $sender = $sender ?? static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
        return mp_managed_customer_post($rawBody, $error, $httpStatus);
    };
    $tenantId = tenant_require();
    $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    [$allowlists, $signupAllowed] = mp_managed_customer_dispatch_scope($pdo, $tenantSlug);
    $tenantAllowed = in_array($tenantSlug, $allowlists['tenant_slugs'], true);
    $tenantWideAllowed = in_array($tenantSlug, $allowlists['tenant_wide_slugs'], true);
    // Durable admission routes only an allowlisted provider and only from a marker forward.
    $admittedAllowed = $tenantAllowed && mp_managed_customer_admission_available($pdo);
    if (!$tenantAllowed && !$signupAllowed) return $empty;
    $now = gmdate('Y-m-d H:i:s');
    $routeSql = [];
    $routeParameters = [];
    if ($allowlists['customer_ids'] !== []) {
        $routeSql[] = 'o.suite_customer_id IN ('
            . implode(',', array_fill(0, count($allowlists['customer_ids']), '?')) . ')';
        $routeParameters = $allowlists['customer_ids'];
    }
    if ($tenantWideAllowed) {
        $routeSql[] = 'o.tenant_id = ?';
        $routeParameters[] = $tenantId;
    }
    if ($signupAllowed) {
        $routeSql[] = 'EXISTS (SELECT 1 FROM business_customer_signups s WHERE s.tenant_id=? AND s.suite_customer_id=o.suite_customer_id)';
        $routeParameters[] = $tenantId;
    }
    if ($admittedAllowed) {
        $routeSql[] = 'EXISTS (SELECT 1 FROM managed_customer_outbox adm WHERE adm.tenant_id=?
            AND adm.suite_customer_id=o.suite_customer_id AND adm.admission IS NOT NULL
            AND adm.source_version<=o.source_version)';
        $routeParameters[] = $tenantId;
    }
    if ($tenantAllowed) {
        $routeSql[] = "(o.status = 'inactive' AND EXISTS (SELECT 1 FROM managed_customer_outbox prev
            WHERE prev.tenant_id = ? AND prev.suite_customer_id = o.suite_customer_id
              AND prev.source_version = o.source_version - 1
              AND prev.delivered_at IS NOT NULL AND prev.dead_lettered_at IS NULL)
            AND NOT EXISTS (SELECT 1 FROM managed_customer_outbox later WHERE later.tenant_id = ?
                AND later.suite_customer_id = o.suite_customer_id AND later.source_version > o.source_version))";
        $routeParameters[] = $tenantId;
        $routeParameters[] = $tenantId;
    }
    // A80: an exact-intent armed row is held for its operator; its successors already wait behind it.
    $statement = tenant_prepare(
        $pdo,
        'SELECT o.* FROM managed_customer_outbox o
          WHERE o.tenant_id = ? AND o.delivered_at IS NULL AND o.dead_lettered_at IS NULL
            AND o.next_attempt_at <= ? AND o.attempts < o.max_attempts
            AND NOT ' . mp_managed_customer_exact_armed_sql($pdo, 'o.last_error') . '
            AND (' . implode(' OR ', $routeSql) . ')
            AND NOT EXISTS (
                SELECT 1 FROM managed_customer_outbox prior
                 WHERE prior.tenant_id = ? AND prior.suite_customer_id = o.suite_customer_id
                   AND prior.source_version < o.source_version AND prior.delivered_at IS NULL
            )
          ORDER BY o.id ASC LIMIT ' . max(1, min(100, $limit)),
        $tenantId
    );
    $statement->execute(array_merge(
        [$tenantId, $now],
        $routeParameters,
        [$tenantId]
    ));
    $candidates = $statement->fetchAll();

    $result = $empty;
    foreach ($candidates as $candidate) {
        $outcome = mp_active_tenant_write(
            $pdo,
            $tenantId,
            static function (PDO $transactionPdo) use (
                $candidate,
                $tenantId,
                $tenantSlug,
                $now,
                $sender,
                $signupAllowed
            ): ?array {
                $lock = (string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                    ? tenant_prepare(
                        $transactionPdo,
                        'SELECT o.* FROM managed_customer_outbox o
                          WHERE o.id = ? AND o.tenant_id = ? AND o.suite_customer_id = ?
                            AND o.delivered_at IS NULL
                            AND o.dead_lettered_at IS NULL AND o.next_attempt_at <= ?
                            AND o.attempts < o.max_attempts
                            AND NOT ' . mp_managed_customer_exact_armed_sql($transactionPdo, 'o.last_error') . '
                            AND NOT EXISTS (
                                SELECT 1 FROM managed_customer_outbox prior
                                 WHERE prior.tenant_id = ?
                                   AND prior.suite_customer_id = o.suite_customer_id
                                   AND prior.source_version < o.source_version
                                   AND prior.delivered_at IS NULL
                            )',
                        $tenantId
                    )
                    : tenant_prepare(
                        $transactionPdo,
                        'SELECT o.* FROM managed_customer_outbox o
                          WHERE o.id = ? AND o.tenant_id = ? AND o.suite_customer_id = ?
                            AND o.delivered_at IS NULL
                            AND o.dead_lettered_at IS NULL AND o.next_attempt_at <= ?
                            AND o.attempts < o.max_attempts
                            AND NOT ' . mp_managed_customer_exact_armed_sql($transactionPdo, 'o.last_error') . '
                            AND NOT EXISTS (
                                SELECT 1 FROM managed_customer_outbox prior
                                 WHERE prior.tenant_id = ?
                                   AND prior.suite_customer_id = o.suite_customer_id
                                   AND prior.source_version < o.source_version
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

                // Re-validate the process's strict routing decision after the row lock. Any
                // in-process decision drift leaves the row untouched and consumes no attempt.
                $lockedAllowlists = mp_managed_customer_dispatch_allowlists_required();
                if ($tenantSlug !== '8west' && suite_managed_provider($transactionPdo, $tenantSlug, true) !== null) {
                    $lockedAllowlists['tenant_slugs'][] = $tenantSlug;
                    $lockedAllowlists['tenant_wide_slugs'][] = $tenantSlug;
                }

                $route = mp_managed_customer_locked_route(
                    $transactionPdo, $tenantId, $tenantSlug, $lockedAllowlists, $signupAllowed, $row
                );
                if ($route === null) return null;
                try {
                    mp_managed_customer_prove_locked_route($transactionPdo, $tenantId, $tenantSlug, $row, $route);
                } catch (TenantLifecycleInvalid $error) {
                    // A malformed legacy chain stays held while other customers in this tick can drain.
                    if ($route === 'prior_delivery') return null;
                    throw $error;
                }

                return mp_managed_customer_deliver_locked($transactionPdo, $tenantId, $row, $sender);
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
