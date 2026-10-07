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

function policy_approved_consumer_source(
    string $path,
    int $canonicalBytes,
    string $canonicalSha256,
): void {
    $raw = file_get_contents($path);
    policy_check(is_string($raw), 'approved consumer source was unreadable');
    $rawBytes = strlen($raw);
    $rawSha256 = hash('sha256', $raw);
    if ($rawBytes === $canonicalBytes && hash_equals($canonicalSha256, $rawSha256)) {
        return;
    }
    // Git may materialize any subset of LF line endings as CRLF on Windows.
    // Accept that transport-only difference only when normalization reproduces
    // the exact reviewed canonical bytes and digest.
    $normalized = str_replace("\r\n", "\n", $raw);
    policy_check(
        strlen($normalized) === $canonicalBytes
            && hash_equals($canonicalSha256, hash('sha256', $normalized)),
        'known Windows consumer fixture did not normalize to the approved canonical identity',
    );
}

$approvedConsumerSources = [
    [__DIR__ . '/../lib/auth.php', 53958,
        '6a81fe3ca4d6c3745afffc4c2e05dc01294577269c7868ecb914da365523f987'],
    [__DIR__ . '/../lib/suite_revocation.php', 23776,
        'f7db2e8c68bf5132505a0e0122a4b1f04b3e78cbef9de8fe182f2be3299f0d87'],
];
$transportFixture = sys_get_temp_dir() . '/milepost-policy-source-' . bin2hex(random_bytes(12));
policy_check(mkdir($transportFixture, 0700), 'private source fixture could not be created');
$transportPath = $transportFixture . '/source.php';
try {
    foreach ($approvedConsumerSources as [$sourcePath, $canonicalBytes, $canonicalSha256]) {
        policy_approved_consumer_source($sourcePath, $canonicalBytes, $canonicalSha256);
        $canonical = str_replace("\r\n", "\n", (string) file_get_contents($sourcePath));
        foreach ([$canonical, str_replace("\n", "\r\n", $canonical)] as $transportBytes) {
            policy_check(file_put_contents($transportPath, $transportBytes) === strlen($transportBytes),
                'transport source fixture could not be written');
            policy_approved_consumer_source($transportPath, $canonicalBytes, $canonicalSha256);
        }
        $tampered = $canonical . 'x';
        policy_check(file_put_contents($transportPath, $tampered) === strlen($tampered),
            'tampered source fixture could not be written');
        $rejected = false;
        try {
            policy_approved_consumer_source($transportPath, $canonicalBytes, $canonicalSha256);
        } catch (RuntimeException $exception) {
            $rejected = $exception->getMessage()
                === 'known Windows consumer fixture did not normalize to the approved canonical identity';
        }
        policy_check($rejected, 'an appended source byte bypassed the fixed canonical identity');
    }
} finally {
    if (is_file($transportPath)) unlink($transportPath);
    rmdir($transportFixture);
}
echo "approved source transport: 6 LF/CRLF/tamper checks passed\n";

$deploymentDocPath = dirname(__DIR__, 2) . '/docs/deployment/ID_SSO_HANDOFF_READINESS_2026_08_29.md';
$deploymentDoc = file_get_contents($deploymentDocPath);
policy_check(is_string($deploymentDoc), 'ID SSO handoff deployment record was unreadable');
foreach ([
    'Status: complete. PR #428 merged as',
    'dafa08808d17b84a366f9e18e940f790bcb35bb4',
    'Production suite SSO is enabled',
    'suite_sso.authorization_feed_secret',
    'setting is populated',
    'No protected value is recorded here',
    'PR #432 merged as',
    'ae6d6749d0245d79d56c34637182cae830a6205a',
    'PRs #430 and #431',
    'must not be installed or consumed',
    'ordinary Milepost production workflow',
    'RS256-only identity-token verification',
    'without a second credential prompt',
] as $completedStatement) {
    policy_check(
        str_contains($deploymentDoc, $completedStatement),
        "ID SSO handoff completed-state record drifted at: {$completedStatement}",
    );
}
policy_check(!str_contains($deploymentDoc, 'config-first'), 'retired config-first release order returned');
foreach ([
    '--expected-readiness-receipt-sha256',
    'Run the controller in plan mode',
    'readiness_receipt_sha256',
    'The 30-day remembered-browser check belongs to PR #79',
    'passkey one-tap option follows in PR #81',
] as $retiredInstruction) {
    policy_check(
        !str_contains($deploymentDoc, $retiredInstruction),
        "retired ID SSO handoff instruction returned: {$retiredInstruction}",
    );
}
policy_check(
    str_contains($deploymentDoc, 'PR #422')
        && str_contains($deploymentDoc, 'was not used as the release')
        && !str_contains($deploymentDoc, 'Deploy Milepost PR #422'),
    'unrelated PR #422 was not explicitly excluded from this repair',
);

echo "suite_auth_policy_test: ok\n";
