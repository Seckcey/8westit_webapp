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

/** Display only: retain the stored role and all authorization checks. */
function mp_settings_role_label(string $role): string
{
    return ['admin'=>'Administrator', 'tech'=>'Technician', 'viewer'=>'Viewer'][$role] ?? 'Milepost user';
}
