<?php
/** POST a direct-MSI enrollment instruction and the same device fields as enroll.php. */
declare(strict_types=1);
require_once __DIR__.'/../../lib/auth.php';
require_once __DIR__.'/../../lib/enroll_exchange.php';
require_once __DIR__.'/../../lib/installer_funnel.php';
enforce_https();
foreach (id_no_store_headers() as $header) header($header);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_err('POST required', 405);
}
try {
    tenant_mode();
} catch (TenantModeInvalid) {
    json_err('Enrollment unavailable', 503);
}
$secret = cfg('app_secret', '');
if (!id_app_secret_ok($secret)) json_err('Enrollment unavailable', 503);
$body = PHP_SAPI === 'cli' && isset($GLOBALS['__MP_CLI_INPUT'])
    ? substr((string)$GLOBALS['__MP_CLI_INPUT'], 0, 4097)
    : file_get_contents('php://input', false, null, 0, 4097);
$input = mp_et_exchange_input($secret, is_string($body) ? $body : '', $matchedRow);
if (isset($input['error'])) json_err($input['error'], $input['status']);
define('MP_ENROLL_EXCHANGE_INPUT', $input);
if ($matchedRow !== null) {
    mp_if_exchange_after_response($matchedRow, mp_et_attempt($secret, (int)$matchedRow['id'], (string)($input['agent_uid'] ?? '')));
}

// Round B replaces this refusal with the include when enroll.php consumes the closed constant.
// The current reader opens php://input again, including any fields discarded above.
json_err('Invalid enrollment key', 400);
