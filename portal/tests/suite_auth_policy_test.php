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

policy_approved_consumer_source(
    __DIR__ . '/../lib/auth.php',
    54_160,
    'c858e12663cc646c8f296e465402574fa8928a98bb446883df84f9e56375ed7f',
);
policy_approved_consumer_source(
    __DIR__ . '/../lib/suite_revocation.php',
    23_573,
    'ace59516b4b10b670308d0d8f16c0c7f3074728809655b3e4da5d82261e65d69',
);

$deploymentDocPath = dirname(__DIR__, 2) . '/docs/deployment/ID_SSO_HANDOFF_READINESS_2026_08_29.md';
$deploymentDoc = file_get_contents($deploymentDocPath);
policy_check(is_string($deploymentDoc), 'ID SSO handoff deployment record was unreadable');
$releaseOrder = [
    '1. After a separate ID deployment approval',
    '2. After a separate Milepost deployment approval',
    '3. Separately review and approve the protected one-field configuration repair',
    '4. Run the controller in plan mode with the exact final merged Milepost',
    '5. Only after a separate production/configuration approval',
    '6. Start a fresh normal ID session',
];
$previousOffset = -1;
foreach ($releaseOrder as $marker) {
    $markerOffset = strpos($deploymentDoc, $marker);
    policy_check(
        $markerOffset !== false && $markerOffset > $previousOffset,
        "ID SSO handoff release order drifted at: {$marker}",
    );
    $previousOffset = $markerOffset;
}
policy_check(!str_contains($deploymentDoc, 'config-first'), 'retired config-first release order returned');
foreach ([
    '--expected-readiness-receipt-sha256',
    'readiness_revision',
    'readiness_auth_sha256',
    'readiness_suite_revocation_sha256',
    'c858e12663cc646c8f296e465402574fa8928a98bb446883df84f9e56375ed7f',
    'ace59516b4b10b670308d0d8f16c0c7f3074728809655b3e4da5d82261e65d69',
    'dc7ba39bbe7a4806a50f889843a1e66baf3fbdce33a26dd65c8ecd0eeb4856cb',
    '7fd7fc1b9c0376abaf39f05c0955900d8d91620bd40541b7868d183939908d0e',
    'Production release proof never normalizes source files',
    'do not hardcode a pre-merge or pre-amendment head',
] as $requiredTupleStatement) {
    policy_check(
        str_contains($deploymentDoc, $requiredTupleStatement),
        "ID SSO handoff exact release tuple drifted at: {$requiredTupleStatement}",
    );
}
policy_check(
    str_contains($deploymentDoc, 'The 30-day remembered-browser check belongs to PR #79')
        && str_contains($deploymentDoc, 'passkey one-tap option follows in PR #81'),
    'remembered-browser and passkey acceptance was not deferred to the later release',
);
policy_check(
    str_contains($deploymentDoc, 'PR #422')
        && str_contains($deploymentDoc, 'must not be used as')
        && !str_contains($deploymentDoc, 'Deploy Milepost PR #422'),
    'unrelated PR #422 was not explicitly excluded from this repair',
);

echo "suite_auth_policy_test: ok\n";
