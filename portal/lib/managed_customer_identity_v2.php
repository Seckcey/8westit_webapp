<?php
/**
 * Dark v2 managed-customer projection for 8 West ID.
 *
 * This file is deliberately pure and has no runtime caller, transport, outbox, configuration, or
 * database behavior. It defines only the exact object Milepost may later freeze for 8 West ID after
 * the remaining onboarding and delivery decisions are approved. The existing Safeharbor v1 event is
 * separate and unchanged.
 */
declare(strict_types=1);

require_once __DIR__ . '/managed_customer.php';

const MP_MANAGED_CUSTOMER_IDENTITY_V2_SCHEMA_VERSION = 2;
const MP_MANAGED_CUSTOMER_IDENTITY_PORTAL_SCHEMA_VERSION = 3;
// A60: the admitted ID wires are ID2 (contact) and ID3 (portal-only) plus `admission` appended
// thirteenth, minted only at a new canonical admitted birth or same-UUID restore.
const MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_CONTACT_SCHEMA_VERSION = 4;
const MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_PORTAL_SCHEMA_VERSION = 5;
const MP_MANAGED_CUSTOMER_IDENTITY_V2_PROVIDER_TENANT_SLUG = '8west';
const MP_MANAGED_CUSTOMER_IDENTITY_V2_OWNER_ROLE = 'client_owner';
const MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID = '4ebaeefa-b101-47f8-ac76-e49ab309d272';
const MP_MANAGED_CUSTOMER_IDENTITY_V2_RESERVED_SLUGS = [
    '8west', 'internal', 'admin', 'administrator', 'api', 'billing', 'support',
    'help', 'security', 'login', 'signup', 'account', 'accounts', 'system',
    'root', 'staff', 'test', 'demo', 'www', 'mail', 'id', 'sso', 'auth',
];
const MP_MANAGED_CUSTOMER_IDENTITY_V2_EMAIL_MAX_LENGTH = 190;
const MP_MANAGED_CUSTOMER_IDENTITY_V2_FUTURE_TOLERANCE_SECONDS = 300;
const MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS = [
    'schema_version',
    'provider_tenant_slug',
    'customer_id',
    'source_version',
    'display_name',
    'status',
    'identity_tenant_slug',
    'weekly_report_email',
    'owner_invite_email',
    'owner_role',
    'event_id',
    'occurred_at',
];

/** Normalize a delivery or invite address without turning it into an identity grant. */
function mp_managed_customer_identity_v2_email(string $value): ?string
{
    $trimmed = trim($value);
    $normalized = function_exists('mb_strtolower')
        ? mb_strtolower($trimmed, 'UTF-8')
        : strtolower($trimmed);
    if ($normalized === ''
        || mb_strlen($normalized, 'UTF-8') > MP_MANAGED_CUSTOMER_IDENTITY_V2_EMAIL_MAX_LENGTH
        || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }
    return $normalized;
}

/** Identity slugs are permanent, canonical, and cannot claim either reserved suite namespace. */
function mp_managed_customer_identity_v2_slug_valid(string $slug): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/D', $slug) === 1
        && !in_array($slug, MP_MANAGED_CUSTOMER_IDENTITY_V2_RESERVED_SLUGS, true);
}

/** The v2 projection closes the invalid-UTF-8 gap without changing the established v1 validator. */
function mp_managed_customer_identity_v2_display_name_valid(string $displayName): bool
{
    return preg_match('//u', $displayName) === 1
        && mp_managed_customer_display_name_valid($displayName);
}

/** Whole-second UTC timestamp used by the frozen business event. */
function mp_managed_customer_identity_v2_occurred_at_valid(string $value, ?int $now = null): bool
{
    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i:s\Z',
        $value,
        new DateTimeZone('UTC')
    );
    $errors = DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable
        && ($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))
        && $date->format('Y-m-d\TH:i:s\Z') === $value
        && (int)$date->format('Y') >= 1000
        && $date->getTimestamp() <= ($now ?? time()) + MP_MANAGED_CUSTOMER_IDENTITY_V2_FUTURE_TOLERANCE_SECONDS;
}

/** Whether a schema number is one of the admitted ID wires (4 contact, 5 portal-only). */
function mp_managed_customer_identity_v2_schema_admitted(mixed $schemaVersion): bool
{
    return $schemaVersion === MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_CONTACT_SCHEMA_VERSION
        || $schemaVersion === MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_PORTAL_SCHEMA_VERSION;
}

/**
 * Build the exact v2 ID projection.
 *
 * `owner_invite_email` stays null unless the caller supplies it explicitly; it is never copied from
 * `weekly_report_email`. `owner_role` is not a caller argument because this contract permits only
 * the customer-side `client_owner` role. With no $admission the bytes are the unchanged ID2/ID3
 * object; with one they are ID4/ID5, the same twelve keys and `admission` appended thirteenth.
 *
 * @return array{
 *   schema_version:int,provider_tenant_slug:string,customer_id:string,source_version:int,
 *   display_name:string,status:string,identity_tenant_slug:string,weekly_report_email:string,
 *   owner_invite_email:?string,owner_role:string,event_id:string,occurred_at:string
 * }
 */
function mp_managed_customer_identity_v2_payload(
    string $customerId,
    int $sourceVersion,
    string $displayName,
    string $status,
    string $identityTenantSlug,
    ?string $weeklyReportEmail,
    ?string $ownerInviteEmail,
    string $eventId,
    ?int $occurredAt = null,
    string $providerTenantSlug = MP_MANAGED_CUSTOMER_IDENTITY_V2_PROVIDER_TENANT_SLUG,
    ?string $admission = null
): array {
    $now = time();
    // Null is the explicit portal-only contract. Existing v2 bytes stay identical.
    $portalOnly = $weeklyReportEmail === null;
    $weeklyReportEmail = $portalOnly ? null : (mp_managed_customer_identity_v2_email($weeklyReportEmail) ?? '');
    $normalizedOwnerInviteEmail = $ownerInviteEmail === null
        ? null
        : mp_managed_customer_identity_v2_email($ownerInviteEmail);
    if ($weeklyReportEmail === '' || ($ownerInviteEmail !== null && $normalizedOwnerInviteEmail === null)
        || ($portalOnly && $ownerInviteEmail !== null)) {
        throw new InvalidArgumentException('invalid managed customer identity email');
    }

    $payload = [
        'schema_version' => $admission === null
            ? ($portalOnly ? MP_MANAGED_CUSTOMER_IDENTITY_PORTAL_SCHEMA_VERSION : MP_MANAGED_CUSTOMER_IDENTITY_V2_SCHEMA_VERSION)
            : ($portalOnly ? MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_PORTAL_SCHEMA_VERSION
                : MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_CONTACT_SCHEMA_VERSION),
        'provider_tenant_slug' => $providerTenantSlug,
        'customer_id' => $customerId,
        'source_version' => $sourceVersion,
        'display_name' => $displayName,
        'status' => $status,
        'identity_tenant_slug' => $identityTenantSlug,
        'weekly_report_email' => $weeklyReportEmail,
        'owner_invite_email' => $normalizedOwnerInviteEmail,
        'owner_role' => MP_MANAGED_CUSTOMER_IDENTITY_V2_OWNER_ROLE,
        'event_id' => $eventId,
        'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $occurredAt ?? $now),
    ] + ($admission === null ? [] : ['admission' => $admission]);
    if (!mp_managed_customer_identity_v2_payload_valid($payload, $now)) {
        throw new InvalidArgumentException('invalid managed customer identity event');
    }
    return $payload;
}

/** Exact, strictly typed validator for a frozen ID2/ID3 (or admitted ID4/ID5) projection. */
function mp_managed_customer_identity_v2_payload_valid(array $event, ?int $now = null): bool
{
    $schemaVersion = $event['schema_version'] ?? null;
    $admitted = mp_managed_customer_identity_v2_schema_admitted($schemaVersion);
    $portalOnly = $schemaVersion === MP_MANAGED_CUSTOMER_IDENTITY_PORTAL_SCHEMA_VERSION
        || $schemaVersion === MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_PORTAL_SCHEMA_VERSION;
    $keys = array_keys($event);
    $expectedKeys = [...MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS, ...($admitted ? ['admission'] : [])];
    sort($keys, SORT_STRING);
    sort($expectedKeys, SORT_STRING);
    if ($keys !== $expectedKeys
        || !in_array($schemaVersion, [
            MP_MANAGED_CUSTOMER_IDENTITY_V2_SCHEMA_VERSION, MP_MANAGED_CUSTOMER_IDENTITY_PORTAL_SCHEMA_VERSION,
            MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_CONTACT_SCHEMA_VERSION,
            MP_MANAGED_CUSTOMER_IDENTITY_ADMITTED_PORTAL_SCHEMA_VERSION,
        ], true)
        || ($admitted && (!is_string($event['admission'] ?? null)
            || !is_string($event['status'] ?? null) || !is_int($event['source_version'] ?? null)
            || !mp_managed_customer_admission_shape_valid($event['admission'], $event['source_version'], $event['status'])))
        || !is_string($event['provider_tenant_slug'] ?? null)
        || !is_string($event['customer_id'] ?? null)
        || !is_int($event['source_version'] ?? null)
        || !is_string($event['display_name'] ?? null)
        || !is_string($event['status'] ?? null)
        || !is_string($event['identity_tenant_slug'] ?? null)
        || ($portalOnly
            ? ($event['weekly_report_email'] !== null || $event['owner_invite_email'] !== null)
            : !is_string($event['weekly_report_email'] ?? null))
        || !(is_string($event['owner_invite_email'] ?? null) || ($event['owner_invite_email'] ?? null) === null)
        || ($event['owner_role'] ?? null) !== MP_MANAGED_CUSTOMER_IDENTITY_V2_OWNER_ROLE
        || !is_string($event['event_id'] ?? null)
        || !is_string($event['occurred_at'] ?? null)) {
        return false;
    }

    $weeklyReportEmail = $portalOnly ? null : mp_managed_customer_identity_v2_email($event['weekly_report_email']);
    $ownerInviteEmail = $event['owner_invite_email'];
    if (!mp_managed_customer_identity_provider_slug_valid($event['provider_tenant_slug'])
        || hash_equals($event['provider_tenant_slug'], $event['identity_tenant_slug'])
        || !mp_managed_customer_uuidv4_valid($event['customer_id'])
        || $event['customer_id'] === MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID
        || $event['source_version'] < 1
        || !mp_managed_customer_identity_v2_display_name_valid($event['display_name'])
        || !in_array($event['status'], ['active', 'inactive'], true)
        || !mp_managed_customer_identity_v2_slug_valid($event['identity_tenant_slug'])
        || (!$portalOnly && $weeklyReportEmail === null)
        || $weeklyReportEmail !== $event['weekly_report_email']
        || ($ownerInviteEmail !== null
            && mp_managed_customer_identity_v2_email($ownerInviteEmail) !== $ownerInviteEmail)
        || !mp_managed_customer_uuidv4_valid($event['event_id'])
        || !mp_managed_customer_identity_v2_occurred_at_valid($event['occurred_at'], $now)) {
        return false;
    }
    return true;
}

function mp_managed_customer_identity_provider_slug_valid(string $slug): bool
{
    return preg_match('/\A[a-z0-9][a-z0-9-]{1,62}\z/D', $slug) === 1 && $slug !== 'internal';
}
