<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../lib/employee_invitation_authority.php';

header('Cache-Control: no-store, private');
try {
    $key = mp_eia_key(cfg('employee_invitation_authority'));
    $body = file_get_contents('php://input', false, null, 0, MP_EIA_MAX_BODY + 1);
    if ($body === false) throw new MpEmployeeInvitationAuthorityRefused(503);
    [$request, $nonce, $digest] = mp_eia_request($key, $body, $_SERVER, time());
    json_out(mp_eia_verify(db(), $key, $request, $nonce, $digest));
} catch (MpEmployeeInvitationAuthorityRefused $error) {
    if ($error->status === 405) header('Allow: POST');
    json_out(['ok' => false], $error->status);
} catch (Throwable) {
    error_log('[employee-invitation-authority] unavailable');
    json_out(['ok' => false], 503);
}
