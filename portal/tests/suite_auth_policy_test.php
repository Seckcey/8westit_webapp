<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$cfgPath = __DIR__ . '/../config/config.php';
$backup = null;
if (file_exists($cfgPath)) { $backup = $cfgPath . '.policytest-bak-' . getmypid(); rename($cfgPath, $backup); }
register_shutdown_function(static function () use ($cfgPath, $backup): void {
    if (is_file($cfgPath)) @unlink($cfgPath);
    if ($backup !== null && is_file($backup)) rename($backup, $cfgPath);
});

$testConfig = [
    'db' => ['host' => '127.0.0.1', 'name' => 'unused', 'user' => 'unused', 'pass' => 'unused'],
];
file_put_contents($cfgPath, '<?php return ' . var_export($testConfig, true) . ';' . "\n");

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($e = null) { return $e === null ? 'UTF-8' : true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$len); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }

require_once __DIR__ . '/../lib/auth.php';

function policy_check(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
}

$now = 2000000000;
$valid = [
    '8west:auth_policy' => 'suite-mfa-v1',
    '8west:mfa_authenticated' => true,
    '8west:mfa_time' => $now - 60,
    'auth_time' => $now - 30,
    'amr' => ['pwd', 'otp'],
];

policy_check(suite_mfa_policy_evaluate($valid, $now, 2592000)['compliant'], 'valid MFA refused');
$passkeyOnly = array_replace($valid, [
    'amr' => ['passkey'],
    'auth_time' => $now - 20,
    '8west:mfa_time' => $now - 20,
]);
policy_check(
    suite_mfa_policy_evaluate($passkeyOnly, $now, 2592000)['compliant'],
    'passkey-only authentication refused',
);
policy_check(suite_amr_valid(['passkey']), 'passkey was not in the closed authentication-method set');
$unknownWithPasskey = array_replace($valid, ['amr' => ['passkey', 'future_factor']]);
policy_check(
    suite_mfa_policy_evaluate($unknownWithPasskey, $now, 2592000)['reason'] === 'amr_invalid',
    'an unknown method was hidden beside a passkey',
);
policy_check(!suite_amr_valid(['passkey', 'passkey']), 'duplicate authentication methods were accepted');
policy_check(suite_products_valid(['milepost', 'future_product']), 'valid future product key was refused');
policy_check(!suite_products_valid(['milepost', 123]), 'mixed-type product list was accepted');
policy_check(!suite_products_valid(['milepost', 'milepost']), 'duplicate product key was accepted');
policy_check(!suite_products_valid(array_map(
    static fn(int $index): string => 'product_' . $index,
    range(1, 65),
)), 'oversized product list was accepted');
policy_check(! suite_mfa_policy_evaluate([], $now, 2592000)['compliant'], 'legacy claims accepted');
$passwordOnly = array_replace($valid, ['amr' => ['pwd']]);
policy_check(suite_mfa_policy_evaluate($passwordOnly, $now, 2592000)['reason'] === 'mfa_method_missing', 'password-only method accepted');
$stale = array_replace($valid, ['8west:mfa_time' => $now - 2592001]);
policy_check(suite_mfa_policy_evaluate($stale, $now, 2592000)['reason'] === 'mfa_too_old', 'stale MFA accepted');
policy_check(suite_mfa_policy_evaluate($valid, $now, 2592001)['reason'] === 'mfa_max_age_invalid', 'overlong policy age accepted');
policy_check(suite_mfa_policy_mode('invalid') === 'report', 'invalid mode did not fail to report-only');

policy_check(MILEPOST_SUITE_ROLE_CONTRACT === 'milepost_operator_v1', 'Milepost launch role contract changed');
policy_check(MILEPOST_SUITE_ROLE_MAP === [
    'owner' => 'admin',
    'admin' => 'admin',
    'tech' => 'tech',
    'msp_owner' => 'admin',
    'msp_admin' => 'admin',
    'msp_tech' => 'tech',
], 'Milepost issuer-to-local role map changed');
foreach (['readonly', 'custodian', 'msp_viewer', 'client_owner', 'client_admin', 'client_staff', 'client_viewer'] as $deniedRole) {
    policy_check(suite_sso_local_role($deniedRole) === null, "unsupported Milepost role admitted: {$deniedRole}");
}

$feedSecret = str_repeat('a', 64);
policy_check(
    suite_authorization_feed_secret(['authorization_feed_secret' => $feedSecret]) === $feedSecret,
    'purpose-specific authorization-feed key was not ready',
);
policy_check(
    suite_authorization_feed_secret(['sso_secret' => $feedSecret]) === null,
    'identity-token key was reused as authorization-feed authority',
);

echo "suite_auth_policy_test: ok\n";
