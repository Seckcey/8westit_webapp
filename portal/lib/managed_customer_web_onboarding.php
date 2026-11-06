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

// Older house owner reviews inferred the recipient from the report contact.
// Version 1 is accepted only by the explicit compatibility check below.
const MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_VERSION = 2;
const MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_TTL_SECONDS = 600;

/** Read-only exact-client link. Callers must require a local admin; ID authorizes its own session. */
function mp_managed_customer_web_owner_status_url(PDO $pdo, int $tenantId, int $clientId): ?string
{
    try {
        if ($clientId <= 0 || mp_managed_customer_active_tenant_slug($pdo, $tenantId) !== '8west') return null;
        $bindingQuery = tenant_query($pdo,
            "SELECT b.suite_customer_id FROM managed_customer_identity_bindings b
             JOIN clients c ON c.tenant_id=b.tenant_id AND c.suite_customer_id=b.suite_customer_id
             JOIN managed_customer_outbox d ON d.tenant_id=c.tenant_id AND d.suite_customer_id=c.suite_customer_id
               AND d.source_version=c.suite_customer_version AND d.status='active'
             JOIN managed_customer_identity_outbox i ON i.tenant_id=c.tenant_id AND i.suite_customer_id=c.suite_customer_id
               AND i.source_version=c.suite_customer_version AND i.status='active'
             WHERE b.tenant_id=? AND c.id=?",
            [$tenantId, $clientId]
        );
        $bindingIds = $bindingQuery->fetchAll(PDO::FETCH_COLUMN);
        if (count($bindingIds) === 1 && is_string($bindingIds[0]) && mp_managed_customer_uuidv4_valid($bindingIds[0])) {
            return 'https://id.8westit.com/settings.php?section=people&provider=8west&customer_id=' . rawurlencode($bindingIds[0]);
        }
    } catch (Throwable) { /* A missing or unreadable binding cannot supply an exact-client link. */ }
    return null;
}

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
    mp_managed_customer_web_onboarding_assert_plan($plan, $tenantId, $actorUserId, $now, $pdo);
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
    ?int $now = null,
    ?PDO $pdo = null
): bool {
    try {
        mp_managed_customer_web_onboarding_assert_plan($plan, $tenantId, $actorUserId, $now, $pdo);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function mp_managed_customer_web_onboarding_assert_plan(
    array $plan,
    int $tenantId,
    int $actorUserId,
    ?int $now = null,
    ?PDO $pdo = null
): void {
    $keys = [
        'plan_version', 'tenant_id', 'actor_user_id', 'issued_at', 'expires_at',
        'display_name', 'identity_tenant_slug', 'weekly_report_email',
        'owner_invite_email', 'confirmation',
    ];
    if (array_keys($plan) !== $keys
        || !in_array($plan['plan_version'] ?? null, [1, MP_MANAGED_CUSTOMER_WEB_ONBOARDING_PLAN_VERSION], true)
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
    if ($plan['plan_version'] === 1) {
        // Old ownerless intent is safe to preserve. Old invitation intent was
        // inferred from the report address: retain that only for an independently
        // admitted MSP, never for the house. Do not trust a browser-supplied slug.
        if ($pdo === null) throw new TenantLifecycleInvalid('Please review the client details again.');
        $tenantSlug = mp_managed_customer_active_tenant_slug($pdo, $tenantId);
        if ($tenantSlug !== '8west') {
            require_once __DIR__ . '/suite_managed_provider.php';
            if (suite_managed_provider($pdo, $tenantSlug) === null) {
                throw new TenantLifecycleInvalid('Client setup is waiting for workspace activation.');
            }
        }
        if ($plan['owner_invite_email'] !== null
            && ($tenantSlug === '8west' || $plan['owner_invite_email'] !== $plan['weekly_report_email'])) {
            throw new TenantLifecycleInvalid('Please review the client details and explicitly select the first owner again.');
        }
    }
}
