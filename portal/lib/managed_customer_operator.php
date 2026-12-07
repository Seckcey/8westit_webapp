<?php
/**
 * Bounded CLI-only operator controller for the managed-customer lifecycle.
 *
 * The entrypoint in cron/ owns the CLI SAPI gate. This library accepts only exact long options,
 * never accepts credentials, returns one bounded JSON object, and injects PDO/sender seams for
 * hermetic tests. Mutations require an explicit plan/apply mode and a target-bound confirmation.
 */
declare(strict_types=1);

require_once __DIR__ . '/managed_customer_identity.php';
require_once __DIR__ . '/installer_delivery.php';

const MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES = 4096;
const MP_MANAGED_CUSTOMER_OPERATOR_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
const MP_MANAGED_CUSTOMER_OPERATOR_IDENTITY_CONFIRMATION_CONTEXT =
    'milepost:managed-customer-identity-create-confirmation:v1';
const MP_MANAGED_CUSTOMER_OPERATOR_IDENTITY_UPGRADE_CONFIRMATION_CONTEXT =
    'milepost:managed-customer-identity-upgrade-confirmation:v1';
const MP_MANAGED_CUSTOMER_OPERATOR_RESTORE_CONFIRMATION_CONTEXT =
    'milepost:managed-customer-identity-restore-confirmation:v1';
const MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX = 'APPLY MANAGED CUSTOMER ';
const MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATIONS = [
    'create' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'CREATE',
    'create-identity' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'IDENTITY CREATE',
    'upgrade-identity' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'IDENTITY UPGRADE',
    'restore' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'IDENTITY RESTORE',
    'adopt' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'ADOPT',
    'rename' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'RENAME',
    'replay' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'REPLAY',
    'deliver-inactive-event' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'DELIVER-INACTIVE-EVENT',
    'requeue-dead-letter' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'REQUEUE-DEAD-LETTER',
    'deliver-restored-event' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'DELIVER-RESTORED-EVENT',
    'deliver-identity-event' => MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATION_PREFIX . 'DELIVER-IDENTITY-EVENT',
];

/** @return array<string,string> */
function mp_managed_customer_operator_options(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 2) as $token) {
        if (!is_string($token)
            || preg_match('/^--([a-z][a-z0-9-]*)=(.*)$/Ds', $token, $match) !== 1
            || array_key_exists($match[1], $options)) {
            throw new InvalidArgumentException('invalid operator option');
        }
        $options[$match[1]] = $match[2];
    }
    return $options;
}

/** @param list<string> $required @param list<string> $optional */
function mp_managed_customer_operator_option_shape(
    array $options,
    array $required,
    array $optional = []
): void {
    $allowed = array_merge($required, $optional);
    foreach ($required as $key) {
        if (!array_key_exists($key, $options) || $options[$key] === '') {
            throw new InvalidArgumentException('missing operator option');
        }
    }
    foreach (array_keys($options) as $key) {
        if (!in_array($key, $allowed, true)) {
            throw new InvalidArgumentException('unknown operator option');
        }
    }
}

function mp_managed_customer_operator_positive_int(string $value): int
{
    if (preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1) {
        throw new InvalidArgumentException('invalid positive integer');
    }
    $parsed = (int)$value;
    if ($parsed <= 0 || $parsed > 4294967295 || (string)$parsed !== $value) {
        throw new InvalidArgumentException('invalid positive integer');
    }
    return $parsed;
}

function mp_managed_customer_operator_confirmation(string $operation, string ...$parts): string
{
    $base = MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATIONS[$operation] ?? null;
    if (!is_string($base) || $parts === []) {
        throw new InvalidArgumentException('invalid operator confirmation shape');
    }
    return $base . ' :: ' . implode(' :: ', $parts);
}

function mp_managed_customer_operator_mode(array $options, string $expectedConfirmation): string
{
    $mode = (string)($options['mode'] ?? '');
    if (!in_array($mode, ['plan', 'apply'], true)) {
        throw new InvalidArgumentException('invalid operator mode');
    }
    if ($mode === 'plan') {
        if (array_key_exists('confirm', $options)) {
            throw new InvalidArgumentException('plan cannot be confirmed');
        }
        return $mode;
    }
    if (($options['confirm'] ?? null) !== $expectedConfirmation) {
        throw new InvalidArgumentException('operator confirmation mismatch');
    }
    return $mode;
}

/** @return array{id:int,slug:string,status:string} */
function mp_managed_customer_operator_tenant(PDO $pdo, string $tenantSlug): array
{
    if (!mp_tenant_slug_valid($tenantSlug)) {
        throw new InvalidArgumentException('invalid tenant slug');
    }
    foreach (mp_active_tenants($pdo) as $tenantId) {
        if ($tenantId <= 0) continue;
        $candidateSlug = tenant_scope(
            $tenantId,
            static fn(): string => mp_managed_customer_active_tenant_slug($pdo, $tenantId)
        );
        if (hash_equals($tenantSlug, $candidateSlug)) {
            return ['id' => $tenantId, 'slug' => $tenantSlug, 'status' => 'active'];
        }
    }
    throw new TenantLifecycleInvalid('managed customer operator tenant is unavailable');
}

function mp_managed_customer_operator_client_by_id(PDO $pdo, int $tenantId, int $clientId): ?array
{
    $statement = tenant_prepare(
        $pdo,
        'SELECT id, tenant_id, name, suite_customer_id, suite_customer_version
           FROM clients WHERE id = ? AND tenant_id = ?',
        $tenantId
    );
    $statement->execute([$clientId, $tenantId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function mp_managed_customer_operator_client_by_customer(
    PDO $pdo,
    int $tenantId,
    string $customerId
): ?array {
    $statement = tenant_prepare(
        $pdo,
        'SELECT id, tenant_id, name, suite_customer_id, suite_customer_version
           FROM clients WHERE suite_customer_id = ? AND tenant_id = ?',
        $tenantId
    );
    $statement->execute([$customerId, $tenantId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** @return list<array> */
function mp_managed_customer_operator_clients_by_name(
    PDO $pdo,
    int $tenantId,
    string $displayName
): array {
    $statement = tenant_prepare(
        $pdo,
        'SELECT id, tenant_id, name, suite_customer_id, suite_customer_version
           FROM clients WHERE name = ? AND tenant_id = ? ORDER BY id ASC LIMIT 2',
        $tenantId
    );
    $statement->execute([$displayName, $tenantId]);
    return $statement->fetchAll();
}

/**
 * Return one opaque, target-bound confirmation for the complete normalized identity onboarding plan.
 *
 * The canonical plan deliberately includes delivery/invite addresses, but only a domain-separated HMAC is
 * returned. This prevents both address disclosure/guess oracles and reuse after any plan fact changes.
 * A test-only signer seam keeps hermetic tests independent from server configuration.
 */
function mp_managed_customer_operator_identity_confirmation(
    int $tenantId,
    string $tenantSlug,
    string $displayName,
    string $identityTenantSlug,
    ?string $weeklyReportEmail,
    ?string $ownerInviteEmail,
    ?callable $signer = null
): string {
    try {
        $canonical = json_encode(
            [
                'confirmation_version' => 1,
                'operation' => 'create-identity',
                'tenant_id' => $tenantId,
                'provider_tenant_slug' => $tenantSlug,
                'display_name' => $displayName,
                'identity_tenant_slug' => $identityTenantSlug,
                'weekly_report_email' => $weeklyReportEmail,
                'owner_invite_email' => $ownerInviteEmail,
                'owner_role' => MP_MANAGED_CUSTOMER_IDENTITY_V2_OWNER_ROLE,
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        if ($signer === null) {
            $secret = cfg('app_secret', null);
            if (!id_app_secret_ok($secret)) {
                throw new TenantLifecycleInvalid('managed customer identity confirmation is unavailable');
            }
            $subkey = hash_hmac(
                'sha256',
                MP_MANAGED_CUSTOMER_OPERATOR_IDENTITY_CONFIRMATION_CONTEXT,
                trim($secret),
                true
            );
            $mac = hash_hmac('sha256', $canonical, $subkey);
        } else {
            $mac = $signer(MP_MANAGED_CUSTOMER_OPERATOR_IDENTITY_CONFIRMATION_CONTEXT, $canonical);
        }
    } catch (TenantLifecycleInvalid $e) {
        throw $e;
    } catch (Throwable $e) {
        throw new TenantLifecycleInvalid('managed customer identity confirmation is unavailable');
    }
    if (!is_string($mac) || preg_match('/^[a-f0-9]{64}$/D', $mac) !== 1) {
        throw new TenantLifecycleInvalid('managed customer identity confirmation is unavailable');
    }
    return MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATIONS['create-identity'] . ' :: plan-hmac-v1=' . $mac;
}

/** Opaque confirmation bound to the exact existing customer and every permanent ID choice. */
function mp_managed_customer_operator_identity_upgrade_confirmation(
    int $tenantId,
    string $tenantSlug,
    int $clientId,
    string $customerId,
    string $displayName,
    int $sourceVersion,
    string $identityTenantSlug,
    ?string $weeklyReportEmail,
    ?string $ownerInviteEmail,
    ?callable $signer = null
): string {
    try {
        $canonical = json_encode(
            [
                'confirmation_version' => 1,
                'operation' => 'upgrade-identity',
                'tenant_id' => $tenantId,
                'provider_tenant_slug' => $tenantSlug,
                'client_id' => $clientId,
                'customer_id' => $customerId,
                'display_name' => $displayName,
                'source_version' => $sourceVersion,
                'identity_tenant_slug' => $identityTenantSlug,
                'weekly_report_email' => $weeklyReportEmail,
                'owner_invite_email' => $ownerInviteEmail,
                'owner_role' => MP_MANAGED_CUSTOMER_IDENTITY_V2_OWNER_ROLE,
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        if ($signer === null) {
            $secret = cfg('app_secret', null);
            if (!id_app_secret_ok($secret)) {
                throw new TenantLifecycleInvalid('managed customer identity confirmation is unavailable');
            }
            $subkey = hash_hmac(
                'sha256',
                MP_MANAGED_CUSTOMER_OPERATOR_IDENTITY_UPGRADE_CONFIRMATION_CONTEXT,
                trim($secret),
                true
            );
            $mac = hash_hmac('sha256', $canonical, $subkey);
        } else {
            $mac = $signer(MP_MANAGED_CUSTOMER_OPERATOR_IDENTITY_UPGRADE_CONFIRMATION_CONTEXT, $canonical);
        }
    } catch (TenantLifecycleInvalid $e) {
        throw $e;
    } catch (Throwable $e) {
        throw new TenantLifecycleInvalid('managed customer identity confirmation is unavailable');
    }
    if (!is_string($mac) || preg_match('/^[a-f0-9]{64}$/D', $mac) !== 1) {
        throw new TenantLifecycleInvalid('managed customer identity confirmation is unavailable');
    }
    return MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATIONS['upgrade-identity']
        . ' :: plan-hmac-v1=' . $mac;
}

/**
 * Opaque confirmation bound to one removed customer's exact locked v1 and v2 histories. Only the HMAC is
 * printed: the histories carry onboarding addresses, so neither they nor their digests leave the server.
 */
function mp_managed_customer_operator_restore_confirmation(
    int $tenantId,
    string $tenantSlug,
    array $plan,
    ?callable $signer = null
): string {
    try {
        $canonical = json_encode(
            [
                'confirmation_version' => 1,
                'operation' => 'restore',
                'tenant_id' => $tenantId,
                'provider_tenant_slug' => $tenantSlug,
                'customer_id' => (string)$plan['customer_id'],
                'display_name' => (string)$plan['display_name'],
                'inactive_version' => (int)$plan['inactive_version'],
                'restored_version' => (int)$plan['source_version'],
                'identity_tenant_slug' => (string)$plan['identity_tenant_slug'],
                'history_sha256' => (string)$plan['history_sha256'],
                'identity_history_sha256' => (string)$plan['identity_history_sha256'],
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        if ($signer === null) {
            $secret = cfg('app_secret', null);
            if (!id_app_secret_ok($secret)) {
                throw new TenantLifecycleInvalid('managed customer restore confirmation is unavailable');
            }
            $subkey = hash_hmac(
                'sha256',
                MP_MANAGED_CUSTOMER_OPERATOR_RESTORE_CONFIRMATION_CONTEXT,
                trim($secret),
                true
            );
            $mac = hash_hmac('sha256', $canonical, $subkey);
        } else {
            $mac = $signer(MP_MANAGED_CUSTOMER_OPERATOR_RESTORE_CONFIRMATION_CONTEXT, $canonical);
        }
    } catch (TenantLifecycleInvalid $e) {
        throw $e;
    } catch (Throwable $e) {
        throw new TenantLifecycleInvalid('managed customer restore confirmation is unavailable');
    }
    if (!is_string($mac) || preg_match('/^[a-f0-9]{64}$/D', $mac) !== 1) {
        throw new TenantLifecycleInvalid('managed customer restore confirmation is unavailable');
    }
    return MP_MANAGED_CUSTOMER_OPERATOR_CONFIRMATIONS['restore'] . ' :: plan-hmac-v1=' . $mac;
}

function mp_managed_customer_operator_identity_slug_exists(
    PDO $pdo,
    int $tenantId,
    string $identityTenantSlug
): bool {
    $statement = tenant_prepare(
        $pdo,
        'SELECT COUNT(*) FROM managed_customer_identity_bindings
          WHERE identity_tenant_slug = ? AND tenant_id = ?',
        $tenantId
    );
    $statement->execute([$identityTenantSlug, $tenantId]);
    return (int)$statement->fetchColumn() > 0;
}

/** @return array{client_id:int,display_name:string,stable:bool,customer_id:?string,source_version:int} */
function mp_managed_customer_operator_client_summary(array $client): array
{
    $customerId = $client['suite_customer_id'] ?? null;
    $version = (int)($client['suite_customer_version'] ?? 0);
    $stable = is_string($customerId) && mp_managed_customer_uuidv4_valid($customerId) && $version >= 1;
    return [
        'client_id' => (int)$client['id'],
        'display_name' => (string)$client['name'],
        'stable' => $stable,
        'customer_id' => $stable ? $customerId : null,
        'source_version' => $version,
    ];
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_inspect(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $options
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        ['tenant'],
        ['client-id', 'customer-id', 'event-id', 'name']
    );
    $selectors = array_values(array_filter(
        ['client-id', 'customer-id', 'event-id', 'name'],
        static fn(string $key): bool => array_key_exists($key, $options)
    ));
    if (count($selectors) !== 1) throw new InvalidArgumentException('inspect requires one selector');
    $selector = $selectors[0];

    if ($selector === 'event-id') {
        $eventId = (string)$options['event-id'];
        if (!mp_managed_customer_uuidv4_valid($eventId)) {
            throw new InvalidArgumentException('invalid event id');
        }
        $row = mp_managed_customer_event_row($pdo, $tenantId, $eventId);
        if ($row === null) return ['found' => false, 'selector' => 'event_id'];
        $event = mp_managed_customer_event_from_outbox_row($row, $tenantId, $tenantSlug);
        return [
            'found' => true,
            'selector' => 'event_id',
            'event_id' => $event['event_id'],
            'customer_id' => $event['customer_id'],
            'source_version' => $event['source_version'],
            'display_name' => $event['display_name'],
            'status' => $event['status'],
            'attempts' => (int)$row['attempts'],
            'delivered' => ($row['delivered_at'] ?? null) !== null,
            'dead_lettered' => ($row['dead_lettered_at'] ?? null) !== null,
        ];
    }

    if ($selector === 'client-id') {
        $client = mp_managed_customer_operator_client_by_id(
            $pdo,
            $tenantId,
            mp_managed_customer_operator_positive_int((string)$options['client-id'])
        );
        return $client === null
            ? ['found' => false, 'selector' => 'client_id']
            : ['found' => true, 'selector' => 'client_id']
                + mp_managed_customer_operator_client_summary($client);
    }
    if ($selector === 'customer-id') {
        $customerId = (string)$options['customer-id'];
        if (!mp_managed_customer_uuidv4_valid($customerId)) {
            throw new InvalidArgumentException('invalid customer id');
        }
        $client = mp_managed_customer_operator_client_by_customer($pdo, $tenantId, $customerId);
        return $client === null
            ? ['found' => false, 'selector' => 'customer_id']
            : ['found' => true, 'selector' => 'customer_id']
                + mp_managed_customer_operator_client_summary($client);
    }

    $displayName = (string)$options['name'];
    if (!mp_managed_customer_display_name_valid($displayName)) {
        throw new InvalidArgumentException('invalid display name');
    }
    $matches = mp_managed_customer_operator_clients_by_name($pdo, $tenantId, $displayName);
    if ($matches === []) return ['found' => false, 'selector' => 'name', 'match_count' => 0];
    $exactMatches = array_values(array_filter(
        $matches,
        static fn(array $row): bool => (string)($row['name'] ?? '') === $displayName
    ));
    if ($exactMatches === []) {
        return [
            'found' => false,
            'selector' => 'name',
            'match_count' => 0,
            'name_collision' => true,
        ];
    }
    if (count($exactMatches) !== 1) {
        throw new TenantLifecycleInvalid('managed customer name is ambiguous');
    }
    return ['found' => true, 'selector' => 'name', 'match_count' => 1]
        + mp_managed_customer_operator_client_summary($exactMatches[0]);
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_create(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $options
): array {
    mp_managed_customer_operator_option_shape($options, ['tenant', 'name', 'mode'], ['confirm']);
    $displayName = (string)$options['name'];
    if (!mp_managed_customer_display_name_valid($displayName)
        || mp_house_reclaim_client_name_reserved($tenantId, $displayName)) {
        throw new InvalidArgumentException('invalid display name');
    }
    $confirmation = mp_managed_customer_operator_confirmation(
        'create',
        (string)$options['tenant'],
        $displayName
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $matches = mp_managed_customer_operator_clients_by_name($pdo, $tenantId, $displayName);
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'display_name' => $displayName,
            'eligible' => $matches === [],
            'state' => $matches === [] ? 'new' : 'name_exists',
            'confirmation_required' => $confirmation,
        ];
    }
    if ($matches !== []) throw new TenantLifecycleInvalid('managed customer name already exists');

    return mp_active_tenant_write(
        $pdo,
        $tenantId,
        static function (PDO $transactionPdo) use ($tenantId, $tenantSlug, $displayName): array {
            if (mp_managed_customer_operator_clients_by_name(
                $transactionPdo,
                $tenantId,
                $displayName
            ) !== []) {
                throw new TenantLifecycleInvalid('managed customer name already exists');
            }
            $clientId = mp_managed_customer_create_client($transactionPdo, $tenantId, $displayName);
            $client = mp_managed_customer_operator_client_by_id($transactionPdo, $tenantId, $clientId);
            if ($client === null) throw new TenantLifecycleInvalid('managed customer create result is missing');
            $summary = mp_managed_customer_operator_client_summary($client);
            $event = mp_managed_customer_event_from_outbox_row(
                mp_managed_customer_event_for_sequence(
                    $transactionPdo,
                    $tenantId,
                    (string)$summary['customer_id'],
                    1
                ),
                $tenantId,
                $tenantSlug
            );
            return ['mode' => 'apply', 'created' => true, 'event_id' => $event['event_id']] + $summary;
        }
    );
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_create_identity(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $options,
    ?callable $confirmationSigner = null
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        ['tenant', 'name', 'mode'],
        ['identity-tenant-slug', 'weekly-report-email', 'portal-only', 'owner-invite-email', 'confirm']
    );
    // Nobody types the permanent slug any more: without one it is generated, the same for the plan
    // and its apply. An explicit slug is still accepted from the reviewed web plan that generated it.
    if (!array_key_exists('identity-tenant-slug', $options)) {
        // A bad name is a name error, not a slug that could not be generated.
        if (!mp_managed_customer_identity_v2_display_name_valid((string)$options['name'])) throw new InvalidArgumentException('invalid display name');
        $options['identity-tenant-slug'] = mp_managed_customer_identity_generated_slug(
            $pdo, $tenantId, $tenantSlug, (string)$options['name']);
    }
    // Omitting the address never selects portal mode; the null-contact choice is explicit.
    $portalOnly = array_key_exists('portal-only', $options);
    if (($portalOnly && ($options['portal-only'] !== 'true'
            || array_key_exists('weekly-report-email', $options)
            || array_key_exists('owner-invite-email', $options)))
        || (!$portalOnly && !array_key_exists('weekly-report-email', $options))) {
        throw new InvalidArgumentException('choose reporting contact or explicit portal-only identity');
    }
    $displayName = (string)$options['name'];
    $identityTenantSlug = (string)$options['identity-tenant-slug'];
    $weeklyReportEmail = $portalOnly ? null : mp_managed_customer_identity_v2_email(
        (string)$options['weekly-report-email']
    );
    $ownerInviteSupplied = array_key_exists('owner-invite-email', $options);
    $ownerInviteEmail = $ownerInviteSupplied
        ? mp_managed_customer_identity_v2_email((string)$options['owner-invite-email'])
        : null;
    if (!hash_equals(mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId), $tenantSlug)
        || !mp_managed_customer_identity_v2_display_name_valid($displayName)
        || mp_house_reclaim_client_name_reserved($tenantId, $displayName)
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)
        || (!$portalOnly && $weeklyReportEmail === null)
        || ($ownerInviteSupplied && $ownerInviteEmail === null)) {
        throw new InvalidArgumentException('invalid managed customer identity onboarding facts');
    }
    if ($portalOnly && !mp_managed_customer_identity_portal_only_admitted($pdo, $tenantId, $tenantSlug)) {
        throw new TenantLifecycleInvalid('managed customer portal-only identity is not admitted for this provider');
    }
    $confirmation = mp_managed_customer_operator_identity_confirmation(
        $tenantId,
        $tenantSlug,
        $displayName,
        $identityTenantSlug,
        $weeklyReportEmail,
        $ownerInviteEmail,
        $confirmationSigner
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $nameExists = mp_managed_customer_operator_clients_by_name(
        $pdo,
        $tenantId,
        $displayName
    ) !== [];
    $slugExists = mp_managed_customer_operator_identity_slug_exists(
        $pdo,
        $tenantId,
        $identityTenantSlug
    );
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'display_name' => $displayName,
            'identity_tenant_slug' => $identityTenantSlug,
            'eligible' => !$nameExists && !$slugExists,
            'state' => $nameExists ? 'name_exists'
                : ($slugExists ? 'identity_slug_exists' : 'new'),
            'portal_only' => $portalOnly,
            'owner_invite_requested' => $ownerInviteEmail !== null,
            'safeharbor_v1_apply_effect' => 'queued_for_existing_dispatch_policy',
            'identity_v2_apply_effect' => 'stored_locally_without_delivery',
            'admits_on_apply' => mp_managed_customer_identity_admission_paired($pdo),
            'confirmation_required' => $confirmation,
        ];
    }
    $result = mp_active_tenant_write(
        $pdo,
        $tenantId,
        static function (PDO $transactionPdo) use (
            $tenantId,
            $displayName,
            $identityTenantSlug,
            $weeklyReportEmail,
            $ownerInviteEmail
        ): array {
            // A lost browser response may follow a committed create. Reuse only the exact
            // immutable initial facts; never infer identity from a matching business name.
            $replay = mp_managed_customer_identity_creation_replay($transactionPdo, $tenantId,
                $displayName, $identityTenantSlug, $weeklyReportEmail, $ownerInviteEmail);
            if ($replay !== null) return $replay;
            if (mp_managed_customer_operator_clients_by_name(
                $transactionPdo,
                $tenantId,
                $displayName
            ) !== [] || mp_managed_customer_operator_identity_slug_exists(
                $transactionPdo,
                $tenantId,
                $identityTenantSlug
            )) {
                throw new TenantLifecycleInvalid('managed customer identity onboarding target exists');
            }
            return mp_managed_customer_identity_create_client(
                $transactionPdo,
                $tenantId,
                $displayName,
                $identityTenantSlug,
                $weeklyReportEmail,
                $ownerInviteEmail,
                '',
                true
            );
        }
    );
    return [
        'mode' => 'apply',
        'created' => true,
        'portal_only' => $portalOnly,
        'owner_invite_requested' => $ownerInviteEmail !== null,
        'safeharbor_v1_queued' => true,
        'safeharbor_v1_delivery' => 'existing_dispatch_policy_applies',
        'identity_v2_queued' => true,
        'identity_v2_delivery' => 'not_configured',
    ]
        + $result;
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_upgrade_identity(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $options,
    ?callable $confirmationSigner = null
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        [
            'tenant', 'client-id', 'customer-id', 'expected-name', 'expected-version', 'mode',
        ],
        ['identity-tenant-slug', 'weekly-report-email', 'portal-only', 'owner-invite-email', 'confirm']
    );
    // Linking a bare client needs no typed slug either. An already-linked client keeps its own
    // immutable slug: a generated one that differs is refused as a conflict, never re-bound.
    if (!array_key_exists('identity-tenant-slug', $options)) {
        // A bad name is a name error, not a slug that could not be generated. A replay after a
        // successful apply finds the slug this customer already holds, so it reports already_upgraded.
        if (!mp_managed_customer_identity_v2_display_name_valid((string)$options['expected-name'])) throw new InvalidArgumentException('invalid display name');
        $options['identity-tenant-slug'] = mp_managed_customer_identity_generated_slug(
            $pdo, $tenantId, $tenantSlug, (string)$options['expected-name'], (string)$options['customer-id']);
    }
    $portalOnly = array_key_exists('portal-only', $options);
    if (($portalOnly && ($options['portal-only'] !== 'true'
            || array_key_exists('weekly-report-email', $options)
            || array_key_exists('owner-invite-email', $options)))
        || (!$portalOnly && !array_key_exists('weekly-report-email', $options))) {
        throw new InvalidArgumentException('choose reporting contact or explicit portal-only identity');
    }
    $clientId = mp_managed_customer_operator_positive_int((string)$options['client-id']);
    $customerId = (string)$options['customer-id'];
    $displayName = (string)$options['expected-name'];
    $sourceVersion = mp_managed_customer_operator_positive_int((string)$options['expected-version']);
    $identityTenantSlug = (string)$options['identity-tenant-slug'];
    $weeklyReportEmail = $portalOnly ? null : mp_managed_customer_identity_v2_email(
        (string)$options['weekly-report-email']
    );
    $ownerInviteSupplied = array_key_exists('owner-invite-email', $options);
    $ownerInviteEmail = $ownerInviteSupplied
        ? mp_managed_customer_identity_v2_email((string)$options['owner-invite-email'])
        : null;
    if (!hash_equals(mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId), $tenantSlug)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || hash_equals(MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID, $customerId)
        || !mp_managed_customer_identity_v2_display_name_valid($displayName)
        || mp_house_reclaim_client_name_reserved($tenantId, $displayName)
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)
        || (!$portalOnly && $weeklyReportEmail === null)
        || ($portalOnly && $tenantSlug !== '8west')
        || ($ownerInviteSupplied && $ownerInviteEmail === null)) {
        throw new InvalidArgumentException('invalid managed customer identity upgrade facts');
    }
    $confirmation = mp_managed_customer_operator_identity_upgrade_confirmation(
        $tenantId,
        $tenantSlug,
        $clientId,
        $customerId,
        $displayName,
        $sourceVersion,
        $identityTenantSlug,
        $weeklyReportEmail,
        $ownerInviteEmail,
        $confirmationSigner
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $result = mp_active_tenant_write(
        $pdo,
        $tenantId,
        static fn(PDO $transactionPdo): array => mp_managed_customer_identity_upgrade_client(
            $transactionPdo,
            $tenantId,
            $clientId,
            $customerId,
            $displayName,
            $sourceVersion,
            $identityTenantSlug,
            $weeklyReportEmail,
            $ownerInviteEmail,
            $mode === 'apply'
        )
    );
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'eligible' => true,
            'state' => ($result['outcome'] ?? null) === 'existing'
                ? 'already_upgraded'
                : 'existing_active_customer',
            'client_id' => $clientId,
            'customer_id' => $customerId,
            'source_version' => $sourceVersion,
            'display_name' => $displayName,
            'identity_tenant_slug' => $identityTenantSlug,
            'identity_event_count' => (int)$result['identity_event_count'],
            'owner_invite_requested' => $ownerInviteEmail !== null,
            'safeharbor_v1_apply_effect' => 'unchanged',
            'identity_v2_apply_effect' => ($result['outcome'] ?? null) === 'existing'
                ? 'no_change'
                : 'binding_and_matching_history_created_atomically',
            'confirmation_required' => $confirmation,
        ];
    }
    return [
        'mode' => 'apply',
        'upgraded' => ($result['outcome'] ?? null) === 'created',
        'safeharbor_v1_changed' => false,
        'identity_v2_queued' => true,
        'identity_v2_delivery' => 'existing_dispatch_policy_applies',
        'owner_invite_requested' => $ownerInviteEmail !== null,
    ] + $result;
}

/**
 * Same-UUID restore of one removed identity-bound customer. Plan locks and proves the exact retained
 * history and writes nothing; apply needs the opaque confirmation bound to that history and appends
 * the ACTIVE version on both channels together. Delivery stays under each channel's existing policy.
 *
 * @return array<string,mixed>
 */
function mp_managed_customer_operator_restore(
    PDO $pdo,
    int $tenantId,
    string $tenantSlug,
    array $options,
    ?callable $confirmationSigner = null
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        ['tenant', 'customer-id', 'expected-name', 'expected-version', 'identity-tenant-slug', 'mode'],
        ['confirm']
    );
    $customerId = (string)$options['customer-id'];
    $displayName = (string)$options['expected-name'];
    $inactiveVersion = mp_managed_customer_operator_positive_int((string)$options['expected-version']);
    $identityTenantSlug = (string)$options['identity-tenant-slug'];
    if (!hash_equals(mp_managed_customer_identity_provider_tenant_slug($pdo, $tenantId), $tenantSlug)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || hash_equals(MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID, $customerId)
        || !mp_managed_customer_identity_v2_display_name_valid($displayName)
        || mp_house_reclaim_client_name_reserved($tenantId, $displayName)
        || $inactiveVersion < 2
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)) {
        throw new InvalidArgumentException('invalid managed customer restore expectation');
    }
    // Apply re-proves the confirmed digests under the same locks before it may write.
    $restore = static function (?array $confirmed) use (
        $pdo,
        $tenantId,
        $customerId,
        $displayName,
        $inactiveVersion,
        $identityTenantSlug
    ): array {
        return mp_active_tenant_write(
            $pdo,
            $tenantId,
            static function (PDO $transactionPdo) use (
                $tenantId,
                $customerId,
                $displayName,
                $inactiveVersion,
                $identityTenantSlug,
                $confirmed
            ): array {
                $locked = mp_managed_customer_identity_restore_client(
                    $transactionPdo, $tenantId, $customerId, $displayName, $inactiveVersion, $identityTenantSlug, false
                );
                if ($confirmed === null) return $locked;
                if (!hash_equals((string)$confirmed['history_sha256'], (string)$locked['history_sha256'])
                    || !hash_equals(
                        (string)$confirmed['identity_history_sha256'],
                        (string)$locked['identity_history_sha256']
                    )) {
                    throw new TenantLifecycleInvalid('managed customer restore history changed after confirmation');
                }
                return mp_managed_customer_identity_restore_client(
                    $transactionPdo, $tenantId, $customerId, $displayName, $inactiveVersion, $identityTenantSlug, true
                );
            }
        );
    };
    $plan = $restore(null);
    $confirmation = mp_managed_customer_operator_restore_confirmation(
        $tenantId,
        $tenantSlug,
        $plan,
        $confirmationSigner
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $summary = [
        'customer_id' => $customerId,
        'display_name' => $displayName,
        'inactive_version' => $inactiveVersion,
        'identity_tenant_slug' => $identityTenantSlug,
        'identity_schema_version' => (int)$plan['identity_schema_version'],
    ];
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'eligible' => true,
            'state' => $plan['outcome'] === 'existing' ? 'already_restored' : 'removed_restorable',
            'restored_version' => (int)$plan['source_version'],
            'safeharbor_v1_apply_effect' => 'active_version_queued_for_existing_dispatch_policy',
            'identity_v2_apply_effect' => 'matching_event_stored_for_existing_dispatch_policy',
            'keys_devices_accounts_restored' => false,
            'admitted' => (bool)$plan['admitted'],
            'admits_on_apply' => (bool)$plan['admits_on_apply'],
            'confirmation_required' => $confirmation,
        ] + $summary;
    }
    $result = $restore($plan);
    if (!in_array($result['outcome'] ?? null, ['created', 'existing'], true)) {
        throw new TenantLifecycleInvalid('managed customer restore result is unavailable');
    }
    return [
        'mode' => 'apply',
        'restored' => $result['outcome'] === 'created',
        'client_id' => (int)$result['client_id'],
        'source_version' => (int)$result['source_version'],
        'event_id' => (string)$result['event_id'],
        'identity_outbox_id' => (int)$result['identity_outbox_id'],
        'safeharbor_v1_delivery' => 'existing_dispatch_policy_applies',
        'identity_v2_delivery' => 'existing_dispatch_policy_applies',
        'keys_devices_accounts_restored' => false,
        'admitted' => (bool)$result['admitted'],
    ] + $summary;
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_adopt(
    PDO $pdo,
    int $tenantId,
    array $options
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        ['tenant', 'client-id', 'expected-name', 'expected-version', 'mode'],
        ['confirm']
    );
    $clientId = mp_managed_customer_operator_positive_int((string)$options['client-id']);
    $expectedName = (string)$options['expected-name'];
    if (!mp_managed_customer_display_name_valid($expectedName)
        || (string)$options['expected-version'] !== '0') {
        throw new InvalidArgumentException('invalid adoption expectation');
    }
    $confirmation = mp_managed_customer_operator_confirmation(
        'adopt',
        (string)$options['tenant'],
        (string)$clientId,
        '0',
        $expectedName
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $client = mp_managed_customer_operator_client_by_id($pdo, $tenantId, $clientId);
    if ($client === null || (string)$client['name'] !== $expectedName
        || mp_house_reclaim_client_row_reserved($client)) {
        throw new TenantLifecycleInvalid('managed customer adoption target changed');
    }
    $summary = mp_managed_customer_operator_client_summary($client);
    if (!$summary['stable'] && $summary['source_version'] !== 0) {
        throw new TenantLifecycleInvalid('managed customer identity is inconsistent');
    }
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'eligible' => true,
            'state' => $summary['stable'] ? 'already_adopted' : 'legacy_active',
            'confirmation_required' => $confirmation,
        ] + $summary;
    }
    $result = mp_active_tenant_write(
        $pdo,
        $tenantId,
        static fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
            $transactionPdo,
            $tenantId,
            $clientId,
            $expectedName
        )
    );
    return ['mode' => 'apply'] + $result;
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_rename(
    PDO $pdo,
    int $tenantId,
    array $options
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        ['tenant', 'client-id', 'expected-name', 'expected-version', 'new-name', 'mode'],
        ['confirm']
    );
    $clientId = mp_managed_customer_operator_positive_int((string)$options['client-id']);
    $expectedVersion = mp_managed_customer_operator_positive_int((string)$options['expected-version']);
    $expectedName = (string)$options['expected-name'];
    $newName = (string)$options['new-name'];
    if (!mp_managed_customer_display_name_valid($expectedName)
        || !mp_managed_customer_display_name_valid($newName)
        || mp_house_reclaim_client_name_reserved($tenantId, $newName)) {
        throw new InvalidArgumentException('invalid rename name');
    }
    $confirmation = mp_managed_customer_operator_confirmation(
        'rename',
        (string)$options['tenant'],
        (string)$clientId,
        (string)$expectedVersion,
        $expectedName,
        $newName
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $client = mp_managed_customer_operator_client_by_id($pdo, $tenantId, $clientId);
    if ($client === null || (string)$client['name'] !== $expectedName
        || (int)$client['suite_customer_version'] !== $expectedVersion
        || !is_string($client['suite_customer_id'] ?? null)
        || !mp_managed_customer_uuidv4_valid((string)$client['suite_customer_id'])
        || mp_house_reclaim_client_row_reserved($client)) {
        throw new TenantLifecycleInvalid('managed customer rename target changed');
    }
    $conflicts = mp_managed_customer_operator_clients_by_name($pdo, $tenantId, $newName);
    $conflicts = array_values(array_filter(
        $conflicts,
        static fn(array $row): bool => (int)$row['id'] !== $clientId
    ));
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'eligible' => $conflicts === [],
            'state' => $newName === $expectedName ? 'no_change'
                : ($conflicts === [] ? 'rename' : 'name_exists'),
            'new_display_name' => $newName,
            'confirmation_required' => $confirmation,
        ] + mp_managed_customer_operator_client_summary($client);
    }
    if ($conflicts !== []) throw new TenantLifecycleInvalid('managed customer rename name exists');
    $result = mp_active_tenant_write(
        $pdo,
        $tenantId,
        static function (PDO $transactionPdo) use (
            $tenantId,
            $clientId,
            $expectedName,
            $expectedVersion,
            $newName
        ): array {
            $lockedConflicts = array_values(array_filter(
                mp_managed_customer_operator_clients_by_name($transactionPdo, $tenantId, $newName),
                static fn(array $row): bool => (int)$row['id'] !== $clientId
            ));
            if ($lockedConflicts !== []) {
                throw new TenantLifecycleInvalid('managed customer rename name exists');
            }
            return mp_managed_customer_identity_rename_client(
                $transactionPdo,
                $tenantId,
                $clientId,
                $expectedName,
                $expectedVersion,
                $newName
            );
        }
    );
    return ['mode' => 'apply'] + $result;
}

/** @return array<string,mixed> */
function mp_managed_customer_operator_replay(
    PDO $pdo,
    int $tenantId,
    array $options,
    ?callable $sender
): array {
    mp_managed_customer_operator_option_shape(
        $options,
        [
            'tenant', 'event-id', 'customer-id', 'expected-name',
            'expected-version', 'expected-status', 'mode',
        ],
        ['confirm']
    );
    $eventId = (string)$options['event-id'];
    $customerId = (string)$options['customer-id'];
    $expectedName = (string)$options['expected-name'];
    $expectedVersion = mp_managed_customer_operator_positive_int((string)$options['expected-version']);
    $expectedStatus = (string)$options['expected-status'];
    if (!mp_managed_customer_uuidv4_valid($eventId)
        || !mp_managed_customer_uuidv4_valid($customerId)
        || !mp_managed_customer_display_name_valid($expectedName)
        || !in_array($expectedStatus, ['active', 'inactive'], true)) {
        throw new InvalidArgumentException('invalid replay expectation');
    }
    $confirmation = mp_managed_customer_operator_confirmation(
        'replay',
        (string)$options['tenant'],
        $eventId,
        $customerId,
        (string)$expectedVersion,
        $expectedStatus,
        $expectedName
    );
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    if (mp_managed_customer_dispatch_transport() === null) {
        throw new TenantLifecycleInvalid('managed customer replay transport is unavailable');
    }

    $actualSender = $mode === 'plan'
        ? static function (string $rawBody, ?string &$error, ?int &$httpStatus): bool {
            $httpStatus = 200;
            return true;
        }
        : $sender;
    $result = mp_managed_customer_replay_delivered(
        $pdo,
        $tenantId,
        $eventId,
        $customerId,
        $expectedVersion,
        $expectedName,
        $expectedStatus,
        $actualSender
    );
    if ($mode === 'plan') {
        return [
            'mode' => 'plan',
            'eligible' => true,
            'event_id' => $eventId,
            'customer_id' => $customerId,
            'source_version' => $expectedVersion,
            'display_name' => $expectedName,
            'status' => $expectedStatus,
            'confirmation_required' => $confirmation,
        ];
    }
    return [
        'mode' => 'apply',
        'replayed' => $result['sent'],
        'event_id' => $eventId,
        'customer_id' => $customerId,
        'source_version' => $expectedVersion,
        'status' => $expectedStatus,
        'delivery_error' => $result['error'],
        'http_status' => $result['http_status'],
    ];
}

/** One page of undelivered dead letters and past-grace deletions, in stable outbox order. */
function mp_managed_customer_operator_list_held(PDO $pdo, int $tenantId, string $tenantSlug, array $options): array
{
    mp_managed_customer_operator_option_shape($options, ['tenant'], ['after-outbox-id']);
    $cursor = $options['after-outbox-id'] ?? '0';
    $after = filter_var($cursor, FILTER_VALIDATE_INT);
    if ($after === false || $after < 0 || (string)$after !== $cursor || $options['tenant'] !== $tenantSlug) {
        throw new InvalidArgumentException('invalid held listing selector');
    }
    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $tx) use ($tenantId, $tenantSlug, $after): array {
        if (mp_managed_customer_tenant_slug($tx, $tenantId) !== $tenantSlug) {
            throw new TenantLifecycleInvalid('held listing tenant changed');
        }
        $enabled = mp_managed_customer_dispatch_enabled();
        [$allowlists, $signupAllowed] = $enabled ? mp_managed_customer_dispatch_scope($tx, $tenantSlug, true) : [[], false];
        $now = time();
        $nowUtc = gmdate('Y-m-d H:i:s', $now);
        $cutoff = gmdate('Y-m-d H:i:s', $now - MP_MANAGED_CUSTOMER_HELD_GRACE_SECONDS);
        $query = tenant_query($tx,
            "SELECT o.*,
                    EXISTS (SELECT 1 FROM managed_customer_outbox d WHERE d.tenant_id = ?
                        AND d.suite_customer_id = o.suite_customer_id AND d.source_version < o.source_version
                        AND d.delivered_at IS NULL AND d.dead_lettered_at IS NOT NULL) AS blocked_dead,
                    EXISTS (SELECT 1 FROM managed_customer_outbox p WHERE p.tenant_id = ?
                        AND p.suite_customer_id = o.suite_customer_id AND p.source_version < o.source_version
                        AND p.delivered_at IS NULL) AS blocked_pending
               FROM managed_customer_outbox o WHERE o.tenant_id = ? AND o.id > ? AND o.delivered_at IS NULL
                AND (o.dead_lettered_at IS NOT NULL OR (o.status = 'inactive' AND o.created_at <= ?))
               ORDER BY o.id ASC LIMIT 6",
            [$tenantId, $tenantId, $tenantId, $after, $cutoff], $tenantId);
        $envelope = ['ok' => true, 'operation' => 'list-held', 'tenant_slug' => $tenantSlug];
        $page = ['rows' => [], 'more' => false];
        foreach ($query->fetchAll() as $row) {
            if (count($page['rows']) === 5) {
                $page['more'] = true;
                break;
            }
            $reason = match (true) {
                $row['dead_lettered_at'] !== null => 'dead_lettered',
                (bool)$row['blocked_dead'] => 'blocked_dead_letter',
                (bool)$row['blocked_pending'] => 'blocked_pending',
                mp_managed_customer_exact_armed($row['last_error']) => 'armed',
                (int)$row['attempts'] > 0 || $row['next_attempt_at'] > $nowUtc => 'retrying',
                default => null,
            };
            if ($reason === null) {
                $route = $enabled
                    ? mp_managed_customer_locked_route($tx, $tenantId, $tenantSlug, $allowlists, $signupAllowed, $row)
                    : null;
                if ($route !== null) {
                    try {
                        mp_managed_customer_prove_locked_route($tx, $tenantId, $tenantSlug, $row, $route);
                    } catch (TenantLifecycleInvalid $error) {
                        $route = null;
                    }
                }
                $reason = $route === null ? 'unroutable' : 'routable_pending';
            }
            $body = (string)$row['payload_json'];
            $name = json_decode($body, true, 8)['display_name'] ?? null;
            $page['rows'][] = [
                'outbox_id' => (int)$row['id'], 'event_id' => $row['event_id'], 'customer_id' => $row['suite_customer_id'],
                'source_version' => (int)$row['source_version'], 'status' => $row['status'],
                'display_name' => is_string($name) && mp_managed_customer_display_name_valid($name) ? $name : null,
                'payload_sha256' => hash('sha256', $body), 'attempts' => (int)$row['attempts'], 'reason' => $reason,
            ];
            // Keep complete names and tuples, even when JSON escaping expands a maximum-length name.
            $wireBytes = strlen(json_encode($envelope + $page, MP_MANAGED_CUSTOMER_OPERATOR_JSON_FLAGS)) + 1;
            if ($wireBytes >= MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES) {
                array_pop($page['rows']);
                $page['more'] = true;
                break;
            }
        }
        return $page;
    });
}

/** Parse the exact frozen event tuple and bind every field to this operation's confirmation. */
function mp_managed_customer_operator_event_options(string $operation, array $options): array
{
    mp_managed_customer_operator_option_shape($options, [
        'tenant', 'outbox-id', 'event-id', 'customer-id', 'expected-version', 'expected-status',
        'expected-name', 'expected-payload-sha256', 'mode',
    ], ['confirm']);
    $expected = [
        'outbox_id' => mp_managed_customer_operator_positive_int($options['outbox-id']),
        'event_id' => $options['event-id'], 'customer_id' => $options['customer-id'],
        'source_version' => mp_managed_customer_operator_positive_int($options['expected-version']),
        'status' => $options['expected-status'], 'display_name' => $options['expected-name'],
        'payload_sha256' => $options['expected-payload-sha256'],
    ];
    if (!mp_managed_customer_uuidv4_valid($expected['event_id'])
        || !mp_managed_customer_uuidv4_valid($expected['customer_id'])
        || !in_array($expected['status'], ['active', 'inactive'], true)
        || ($operation === 'deliver-inactive-event' && ($expected['source_version'] < 2 || $expected['status'] !== 'inactive'))
        || !mp_managed_customer_display_name_valid($expected['display_name'])
        || preg_match('/^[a-f0-9]{64}$/D', $expected['payload_sha256']) !== 1) {
        throw new InvalidArgumentException('invalid managed customer event expectation');
    }
    $confirmation = mp_managed_customer_operator_confirmation($operation,
        $options['tenant'], $options['outbox-id'], $expected['event_id'], $expected['customer_id'],
        $options['expected-version'], $expected['status'], $expected['display_name'], $expected['payload_sha256']);
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    return [$expected, $mode, $confirmation];
}

/** Plan/apply one original inactive event; this explicit route never changes dispatch allowlists. */
function mp_managed_customer_operator_deliver_inactive_event(
    PDO $pdo, int $tenantId, array $options, ?callable $sender
): array {
    [$expected, $mode, $confirmation] = mp_managed_customer_operator_event_options('deliver-inactive-event', $options);
    if (mp_managed_customer_dispatch_transport() === null) {
        throw new TenantLifecycleInvalid('inactive delivery transport unavailable');
    }
    $result = mp_managed_customer_deliver_inactive_event(
        $pdo, $tenantId, $options['tenant'], $expected, $mode === 'plan', $sender
    );
    $output = ['mode' => $mode, 'outbox_id' => $expected['outbox_id'],
        'event_id' => $expected['event_id'], 'customer_id' => $expected['customer_id'],
        'source_version' => $expected['source_version'], 'status' => 'inactive',
        'payload_sha256' => $expected['payload_sha256']] + $result;
    if ($mode === 'plan') $output['confirmation_required'] = $confirmation;
    return $output;
}

function mp_managed_customer_operator_requeue_dead_letter(PDO $pdo, int $tenantId, array $options): array
{
    [$expected, $mode, $confirmation] = mp_managed_customer_operator_event_options('requeue-dead-letter', $options);
    $result = mp_managed_customer_requeue_dead_letter($pdo, $tenantId, $options['tenant'], $expected, $mode === 'plan');
    $output = ['mode' => $mode] + $expected + $result;
    if ($mode === 'plan') $output['confirmation_required'] = $confirmation;
    return $output;
}

/**
 * A80 `deliver-restored-event` (Safeharbor v1) and `deliver-identity-event` (ID v2): one exact step of
 * an already-restored chain. The eleven expected fields are all bound in the confirmation, and there
 * is no nonce, limit, endpoint or body argument. The ID operation runs only on the dedicated sender
 * connection the driver opened before its tenant lookup.
 */
function mp_managed_customer_operator_deliver_exact(
    string $operation, PDO $pdo, int $tenantId, array $options, ?callable $sender
): array {
    mp_managed_customer_operator_option_shape($options, [
        'tenant', 'outbox-id', 'event-id', 'customer-id', 'expected-version', 'expected-status', 'expected-name',
        'expected-payload-sha256', 'expected-restored-version', 'expected-restored-event-id',
        'expected-restored-payload-sha256', 'mode',
    ], ['confirm']);
    $expected = [
        'tenant_slug' => $options['tenant'],
        'outbox_id' => mp_managed_customer_operator_positive_int($options['outbox-id']),
        'event_id' => $options['event-id'],
        'customer_id' => $options['customer-id'],
        'source_version' => mp_managed_customer_operator_positive_int($options['expected-version']),
        'status' => $options['expected-status'],
        'display_name' => $options['expected-name'],
        'payload_sha256' => $options['expected-payload-sha256'],
        'restored_source_version' => mp_managed_customer_operator_positive_int($options['expected-restored-version']),
        'restored_event_id' => $options['expected-restored-event-id'],
        'restored_payload_sha256' => $options['expected-restored-payload-sha256'],
    ];
    if (!mp_managed_customer_exact_expected_valid($expected)) {
        throw new InvalidArgumentException('invalid exact delivery expectation');
    }
    $confirmation = mp_managed_customer_operator_confirmation($operation,
        $options['tenant'], $options['outbox-id'], $expected['event_id'], $expected['customer_id'],
        $options['expected-version'], $expected['status'], $expected['display_name'], $expected['payload_sha256'],
        $options['expected-restored-version'], $expected['restored_event_id'], $expected['restored_payload_sha256']);
    $mode = mp_managed_customer_operator_mode($options, $confirmation);
    $identity = $operation === 'deliver-identity-event';
    if ($identity
            ? mp_managed_customer_identity_dispatch_transport() === null
            : mp_managed_customer_dispatch_transport() === null) {
        throw new TenantLifecycleInvalid('exact delivery transport unavailable');
    }
    $result = $identity
        ? mp_managed_customer_identity_deliver_exact_event($pdo, $tenantId, $options['tenant'], $expected, $mode === 'plan', $sender)
        : mp_managed_customer_deliver_restored_event($pdo, $tenantId, $options['tenant'], $expected, $mode === 'plan', $sender);
    $output = ['mode' => $mode, 'channel' => $identity ? 'identity_v2' : 'safeharbor_v1',
        'outbox_id' => $expected['outbox_id'], 'event_id' => $expected['event_id'],
        'customer_id' => $expected['customer_id'], 'source_version' => $expected['source_version'],
        'status' => $expected['status'], 'payload_sha256' => $expected['payload_sha256'],
        'restored_source_version' => $expected['restored_source_version'],
        'restored_event_id' => $expected['restored_event_id'],
        'restored_payload_sha256' => $expected['restored_payload_sha256']] + $result;
    if ($mode === 'plan') $output['confirmation_required'] = $confirmation;
    return $output;
}

/** @return array{exit_code:int,payload:array<string,mixed>} */
function mp_managed_customer_operator_run(
    array $argv,
    ?PDO $pdo = null,
    ?callable $sender = null,
    ?callable $identityConfirmationSigner = null,
    ?PDO $identityPdo = null
): array {
    try {
        $operation = $argv[1] ?? null;
        if (!is_string($operation)
            || !in_array(
                $operation,
                ['inspect', 'create', 'create-identity', 'upgrade-identity', 'restore', 'adopt', 'rename', 'replay',
                    'deliver-inactive-event', 'deliver-restored-event', 'deliver-identity-event', 'list-held', 'requeue-dead-letter'],
                true
            )) {
            throw new InvalidArgumentException('invalid operator operation');
        }
        $options = mp_managed_customer_operator_options($argv);
        $tenantSlug = (string)($options['tenant'] ?? '');
        if ($operation === 'deliver-identity-event') {
            // A80: the dedicated least-privilege sender connection opens BEFORE the tenant lookup and
            // carries every read, lock and write of this operation; there is no portal fallback.
            // $identityPdo is the existing-style hermetic test seam, never a CLI credential.
            require_once __DIR__ . '/managed_customer_identity_delivery.php';
            $database = $identityPdo ?? mp_managed_customer_identity_dispatch_database();
        } else {
            $database = $pdo ?? db();
        }
        $tenant = mp_managed_customer_operator_tenant($database, $tenantSlug);
        $tenantId = $tenant['id'];
        $result = tenant_scope(
            $tenantId,
            static function () use (
                $operation,
                $database,
                $tenantId,
                $tenantSlug,
                $options,
                $sender,
                $identityConfirmationSigner
            ): array {
                $result = match ($operation) {
                    'list-held' => mp_managed_customer_operator_list_held($database, $tenantId, $tenantSlug, $options),
                    'requeue-dead-letter' => mp_managed_customer_operator_requeue_dead_letter($database, $tenantId, $options),
                    'inspect' => mp_managed_customer_operator_inspect(
                        $database,
                        $tenantId,
                        $tenantSlug,
                        $options
                    ),
                    'create' => mp_managed_customer_operator_create(
                        $database,
                        $tenantId,
                        $tenantSlug,
                        $options
                    ),
                    'create-identity' => mp_managed_customer_operator_create_identity(
                        $database,
                        $tenantId,
                        $tenantSlug,
                        $options,
                        $identityConfirmationSigner
                    ),
                    'upgrade-identity' => mp_managed_customer_operator_upgrade_identity(
                        $database,
                        $tenantId,
                        $tenantSlug,
                        $options,
                        $identityConfirmationSigner
                    ),
                    'restore' => mp_managed_customer_operator_restore(
                        $database,
                        $tenantId,
                        $tenantSlug,
                        $options,
                        $identityConfirmationSigner
                    ),
                    'adopt' => mp_managed_customer_operator_adopt($database, $tenantId, $options),
                    'rename' => mp_managed_customer_operator_rename($database, $tenantId, $options),
                    'deliver-inactive-event' => mp_managed_customer_operator_deliver_inactive_event(
                        $database, $tenantId, $options, $sender
                    ),
                    'deliver-restored-event', 'deliver-identity-event' => mp_managed_customer_operator_deliver_exact(
                        $operation, $database, $tenantId, $options, $sender
                    ),
                    'replay' => mp_managed_customer_operator_replay(
                        $database,
                        $tenantId,
                        $options,
                        $sender
                    ),
                };
                // Both CLI create variants arrive here after commit. Web onboarding supplies its own admin.
                if (in_array($operation, ['create','create-identity'], true) && ($result['created'] ?? false) === true
                    && (cfg('security_gateway', [])['customer_auto_provision_enabled'] ?? false) === true) {
                    require_once __DIR__ . '/bitdefender_auto_provision.php';
                    mp_bd_auto_enqueue($database, $tenantId, (int)($result['client_id'] ?? 0), 'company', null);
                }
                return $result;
            }
        );
        $payload = ['ok' => true, 'operation' => $operation, 'tenant_slug' => $tenantSlug] + $result;
        if ($operation === 'deliver-inactive-event' && ($result['mode'] ?? null) === 'apply'
            && ($result['delivered'] ?? null) !== true) {
            $payload['ok'] = false;
            return ['exit_code' => 1, 'payload' => $payload];
        }
        if ($operation === 'replay' && ($result['mode'] ?? null) === 'apply'
            && ($result['replayed'] ?? null) !== true) {
            $payload['ok'] = false;
            return ['exit_code' => 1, 'payload' => $payload];
        }
        // A80: an UNRESOLVED hold (armed, unconfirmed or unknown) always exits nonzero, in plan too.
        if (in_array($operation, ['deliver-restored-event', 'deliver-identity-event'], true)
            && !in_array($result['state'] ?? null, ['planned', 'delivered', 'already_delivered'], true)) {
            $payload['ok'] = false;
            return ['exit_code' => 1, 'payload' => $payload];
        }
        return ['exit_code' => 0, 'payload' => $payload];
    } catch (InvalidArgumentException $e) {
        return ['exit_code' => 2, 'payload' => ['ok' => false, 'error' => 'invalid_arguments']];
    } catch (TenantLifecycleInvalid|PDOException $e) {
        return ['exit_code' => 1, 'payload' => ['ok' => false, 'error' => 'operation_refused']];
    } catch (Throwable $e) {
        return ['exit_code' => 1, 'payload' => ['ok' => false, 'error' => 'internal_error']];
    }
}

function mp_managed_customer_operator_output(array $payload): string
{
    try {
        $raw = json_encode($payload, MP_MANAGED_CUSTOMER_OPERATOR_JSON_FLAGS);
    } catch (Throwable $e) {
        return '{"ok":false,"error":"output_error"}' . "\n";
    }
    if (strlen($raw) > MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES) {
        return '{"ok":false,"error":"output_too_large"}' . "\n";
    }
    return $raw . "\n";
}
