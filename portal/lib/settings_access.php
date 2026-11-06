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
