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
policy_check(! suite_mfa_policy_evaluate([], $now, 2592000)['compliant'], 'legacy claims accepted');
$passwordOnly = array_replace($valid, ['amr' => ['pwd']]);
policy_check(suite_mfa_policy_evaluate($passwordOnly, $now, 2592000)['reason'] === 'mfa_method_missing', 'password-only method accepted');
$stale = array_replace($valid, ['8west:mfa_time' => $now - 2592001]);
policy_check(suite_mfa_policy_evaluate($stale, $now, 2592000)['reason'] === 'mfa_too_old', 'stale MFA accepted');
policy_check(suite_mfa_policy_evaluate($valid, $now, 2592001)['reason'] === 'mfa_max_age_invalid', 'overlong policy age accepted');
policy_check(suite_mfa_policy_mode('invalid') === 'report', 'invalid mode did not fail to report-only');

echo "suite_auth_policy_test: ok\n";
