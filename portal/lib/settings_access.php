<?php
declare(strict_types=1);

/** Local recovery is available only in an admitted house-local session. */
function mp_settings_local_password(array $user, array $session): bool
{
    return auth_session_origin($session) === 'local'
        && (int)($user['tenant_id'] ?? 0) === MP_SINGLE_TENANT_ID;
}

/** Uses the same house-admin boundary as tenants.php; never a cross-MSP role grant. */
function mp_settings_platform(array $user): bool
{
    return ($user['role'] ?? '') === 'admin'
        && (int)($user['tenant_id'] ?? 0) === MP_SINGLE_TENANT_ID;
}

function mp_settings_workspace_label(string $page, array $user): string
{
    if ($page === 'account.php') return 'My Milepost preferences';
    if (mp_settings_platform($user) && in_array($page, ['tenants.php','email_test.php'], true)) return 'Platform Operations';
    if (($user['role'] ?? '') === 'admin' && in_array($page,
        ['msp_settings.php','users.php','branding.php','policies.php','audit_trail.php','westy_settings.php','customer_monitoring.php'], true)) return 'MSP Admin';
    return 'Technician Workspace';
}

/** Display only: retain the stored role and all authorization checks. */
function mp_settings_role_label(string $role): string
{
    return ['admin'=>'Administrator', 'tech'=>'Technician', 'viewer'=>'Viewer'][$role] ?? 'Milepost user';
}

/** Presentation from an already verified suite token. Never a resource authorization. */
function mp_settings_context(array $claims, array $user): ?array
{
    $context = $claims['8west:settings_context'] ?? null;
    if (!is_array($context) || count($context) !== 6 || ($context['version'] ?? null) !== 1
        || !is_string($context['subject'] ?? null) || $context['subject'] !== ($claims['sub'] ?? null)
        || $context['subject'] !== ($user['suite_subject'] ?? null)
        || !is_array($context['workspace'] ?? null) || count($context['workspace']) !== 3
        || !is_string($context['workspace']['tenant_id'] ?? null)
        || preg_match('/\A[1-9][0-9]*\z/D', $context['workspace']['tenant_id']) !== 1
        || ($context['workspace']['tenant'] ?? null) !== ($claims['8west:tenant'] ?? null)
        || !in_array($context['workspace']['kind'] ?? null, ['staff','msp','client'], true)
        || !is_array($context['panels'] ?? null) || !array_is_list($context['panels'])
        || !in_array($context['primary_owner_status'] ?? null, ['verified','held','not_applicable'], true)
        || !is_array($context['capabilities'] ?? null) || count($context['capabilities']) !== 3) return null;
    foreach ($context['panels'] as $panel) {
        if (!in_array($panel, ['my_settings','client_admin','technician_workspace','msp_admin','platform_operations'], true)) return null;
    }
    foreach (['manage_people','appoint_client_admins','close_subscription'] as $key) {
        if (!is_bool($context['capabilities'][$key] ?? null)) return null;
    }
    return $context;
}
