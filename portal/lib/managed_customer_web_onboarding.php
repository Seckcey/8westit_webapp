<?php
/**
 * Session-bound, two-step browser onboarding for an identity-bound managed customer.
 *
 * The first step is read-only and returns a short-lived server-session plan. The second
 * step reuses the existing receipt-bound operator engine, so the browser cannot weaken
 * the permanent slug, report-contact, invitation-choice, or atomic outbox guarantees.
 */
declare(strict_types=1);

require_once __DIR__ . '/managed_customer_operator.php';

// Older reviews inferred the house owner from its report contact. Require a fresh
// review so that an inferred recipient cannot become explicit immutable owner intent.
const MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_VERSION = 2;
const MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_TTL_SECONDS = 600;

/** @return array<string,mixed> */
function mp_managed_customer_web_onboarding_plan(
    PDO $pdo,
    int $tenantId,
    int $actorUserId,
    array $input,
    ?callable $confirmationSigner = null,
    ?int $now = null
): array {
    if ($tenantId <= 0 || $actorUserId <= 0) {
        throw new TenantLifecycleInvalid('managed customer browser onboarding actor is invalid');
    }

    $displayName = mb_substr(trim((string)($input['name'] ?? '')), 0, 128);
    $identityTenantSlug = strtolower(trim((string)($input['identity_tenant_slug'] ?? '')));
    // An explicit no-contact choice records null report and invite facts; it never invents an address.
    $portalOnly = (string)($input['portal_only'] ?? '') === '1';
    $weeklyReportEmail = $portalOnly ? null : mp_managed_customer_identity_v2_email(
        (string)($input['weekly_report_email'] ?? '')
    );
    $inviteOwner = !$portalOnly && (string)($input['invite_owner'] ?? '') === '1';
    if (!mp_managed_customer_identity_v2_display_name_valid($displayName)
        || !mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)
        || (!$portalOnly && $weeklyReportEmail === null)) {
        throw new InvalidArgumentException('Check the business name, permanent ID slug, and admin email.');
    }

    $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    $ownerInviteEmail = null;
    if ($inviteOwner) {
        $ownerInviteEmail = $tenantSlug === '8west'
            ? mp_managed_customer_identity_v2_email((string)($input['owner_invite_email'] ?? ''))
            : $weeklyReportEmail;
        if ($ownerInviteEmail === null) {
            throw new InvalidArgumentException('Enter a valid first-owner email, or turn off the owner invitation choice.');
        }
    }
    if ($tenantSlug !== '8west') {
        require_once __DIR__ . '/suite_managed_provider.php';
        $provider = suite_managed_provider($pdo, $tenantSlug);
        if ($provider === null) throw new TenantLifecycleInvalid('Client setup is waiting for workspace activation.');
        $prefix = 'm' . $provider['issuer_tenant_id'] . '-';
        if (!str_starts_with($identityTenantSlug, $prefix)) $identityTenantSlug = $prefix . $identityTenantSlug;
        if (!mp_managed_customer_identity_v2_slug_valid($identityTenantSlug)) throw new InvalidArgumentException('Use a shorter client ID name.');
    }
    if ($portalOnly && !mp_managed_customer_identity_portal_only_admitted($pdo, $tenantId, $tenantSlug)) {
        throw new TenantLifecycleInvalid('A client without a report contact is not available for this workspace yet. Add a report email instead.');
    }

    $options = [
        'tenant' => $tenantSlug,
        'name' => $displayName,
        'identity-tenant-slug' => $identityTenantSlug,
        'mode' => 'plan',
    ];
    if ($portalOnly) {
        $options['portal-only'] = 'true';
    } else {
        $options['weekly-report-email'] = $weeklyReportEmail;
    }
    if ($ownerInviteEmail !== null) {
        $options['owner-invite-email'] = $ownerInviteEmail;
    }
    $planned = mp_managed_customer_operator_create_identity(
        $pdo,
        $tenantId,
        $tenantSlug,
        $options,
        $confirmationSigner
    );
    if (($planned['eligible'] ?? null) !== true || ($planned['state'] ?? null) !== 'new') {
        throw new TenantLifecycleInvalid('That business name or permanent ID slug is already in use.');
    }

    $issuedAt = $now ?? time();
    return [
        'plan_version' => MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_VERSION,
        'tenant_id' => $tenantId,
        'actor_user_id' => $actorUserId,
        'issued_at' => $issuedAt,
        'expires_at' => $issuedAt + MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_TTL_SECONDS,
        'display_name' => $displayName,
        'identity_tenant_slug' => $identityTenantSlug,
        'weekly_report_email' => $weeklyReportEmail,
        'owner_invite_email' => $ownerInviteEmail,
        'confirmation' => (string)$planned['confirmation_required'],
    ];
}

/** @return array<string,mixed> */
function mp_managed_customer_web_onboarding_apply(
    PDO $pdo,
    int $tenantId,
    int $actorUserId,
    array $plan,
    ?callable $confirmationSigner = null,
    ?int $now = null
): array {
    mp_managed_customer_web_onboarding_assert_plan($plan, $tenantId, $actorUserId, $now);
    $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
    $options = [
        'tenant' => $tenantSlug,
        'name' => $plan['display_name'],
        'identity-tenant-slug' => $plan['identity_tenant_slug'],
        'mode' => 'apply',
        'confirm' => $plan['confirmation'],
    ];
    if ($plan['weekly_report_email'] === null) {
        $options['portal-only'] = 'true';
    } else {
        $options['weekly-report-email'] = $plan['weekly_report_email'];
    }
    if ($plan['owner_invite_email'] !== null) {
        $options['owner-invite-email'] = $plan['owner_invite_email'];
    }
    $applied = mp_managed_customer_operator_create_identity(
        $pdo,
        $tenantId,
        $tenantSlug,
        $options,
        $confirmationSigner
    );
    if (($applied['created'] ?? null) !== true) {
        throw new TenantLifecycleInvalid('managed customer browser onboarding did not create a customer');
    }
    return $applied;
}

function mp_managed_customer_web_onboarding_plan_current(
    array $plan,
    int $tenantId,
    int $actorUserId,
    ?int $now = null
): bool {
    try {
        mp_managed_customer_web_onboarding_assert_plan($plan, $tenantId, $actorUserId, $now);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function mp_managed_customer_web_onboarding_assert_plan(
    array $plan,
    int $tenantId,
    int $actorUserId,
    ?int $now = null
): void {
    $keys = [
        'plan_version', 'tenant_id', 'actor_user_id', 'issued_at', 'expires_at',
        'display_name', 'identity_tenant_slug', 'weekly_report_email',
        'owner_invite_email', 'confirmation',
    ];
    if (array_keys($plan) !== $keys
        || ($plan['plan_version'] ?? null) !== MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_VERSION
        || ($plan['tenant_id'] ?? null) !== $tenantId
        || ($plan['actor_user_id'] ?? null) !== $actorUserId
        || !is_int($plan['issued_at'] ?? null)
        || !is_int($plan['expires_at'] ?? null)
        || !is_string($plan['display_name'] ?? null)
        || !is_string($plan['identity_tenant_slug'] ?? null)
        || !(is_string($plan['weekly_report_email'] ?? null)
            || array_key_exists('weekly_report_email', $plan) && $plan['weekly_report_email'] === null)
        || !(is_string($plan['owner_invite_email'] ?? null)
            || array_key_exists('owner_invite_email', $plan) && $plan['owner_invite_email'] === null)
        || !is_string($plan['confirmation'] ?? null)) {
        throw new TenantLifecycleInvalid('managed customer browser onboarding plan is invalid');
    }
    $clock = $now ?? time();
    if ($plan['issued_at'] > $clock
        || $plan['expires_at'] !== $plan['issued_at'] + MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_TTL_SECONDS
        || $plan['expires_at'] < $clock
        || !mp_managed_customer_identity_v2_display_name_valid($plan['display_name'])
        || !mp_managed_customer_identity_v2_slug_valid($plan['identity_tenant_slug'])
        || ($plan['weekly_report_email'] === null && $plan['owner_invite_email'] !== null)
        || ($plan['weekly_report_email'] !== null
            && mp_managed_customer_identity_v2_email($plan['weekly_report_email']) !== $plan['weekly_report_email'])
        || ($plan['owner_invite_email'] !== null
            && mp_managed_customer_identity_v2_email($plan['owner_invite_email']) !== $plan['owner_invite_email'])
        || strlen($plan['confirmation']) < 32
        || strlen($plan['confirmation']) > 512) {
        throw new TenantLifecycleInvalid('managed customer browser onboarding plan is invalid or expired');
    }
}
