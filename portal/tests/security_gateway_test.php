<?php
/** Hermetic tests for the Milepost Security Gateway reader. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/security_gateway.php';

$PASS = 0;
$FAIL = 0;
function sg_t(string $name, bool $ok): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "PASS  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$secret = str_repeat('reader-test-', 3);
$config = [
    'enabled' => true,
    'base_url' => 'https://security-gateway.example.test',
    'key_id' => 'milepost-reader-v1',
    'hmac_secret' => $secret,
    'tenant_slugs' => ['8west'],
    'timeout_seconds' => 5,
];

sg_t('A1 disabled by default', mp_security_gateway_enabled([]) === false);
sg_t('A2 string true does not enable', mp_security_gateway_enabled(['enabled' => 'true']) === false);
sg_t('A3 literal true enables', mp_security_gateway_enabled($config) === true);
sg_t('A4 valid complete configuration accepted', mp_security_gateway_config($config) !== null);

foreach ([
    'http endpoint' => array_replace($config, ['base_url' => 'http://security-gateway.example.test']),
    'endpoint path' => array_replace($config, ['base_url' => 'https://security-gateway.example.test/api']),
    'endpoint credential' => array_replace($config, ['base_url' => 'https://user@example.test']),
    'endpoint whitespace' => array_replace($config, ['base_url' => "https://example.test\n"]),
    'empty key id' => array_replace($config, ['key_id' => '']),
    'short secret' => array_replace($config, ['hmac_secret' => 'too-short']),
    'empty allowlist' => array_replace($config, ['tenant_slugs' => []]),
    'duplicate allowlist' => array_replace($config, ['tenant_slugs' => ['8west', '8west']]),
    'invalid tenant' => array_replace($config, ['tenant_slugs' => ['8_West']]),
    'unbounded timeout' => array_replace($config, ['timeout_seconds' => 60]),
] as $name => $bad) {
    sg_t('A invalid: ' . $name, mp_security_gateway_config($bad) === null);
}

$signature = mp_security_gateway_sign(
    $secret,
    'GET',
    '/v1/tenants/8west/summary',
    '1788134400',
    '0123456789abcdef0123456789abcdef',
    ''
);
sg_t('B1 signing vector matches the independent gateway contract',
    $signature === '243e81862a240ad83368f4db09d1e2d21494ff217ab5dc10a3c7e78843f872fe');

$summaryFixture = [
    'tenant_id' => '8west',
    'provider' => 'bitdefender',
    'configured' => true,
    'enabled' => true,
    'last_sync_at' => '2026-08-31T20:00:00Z',
    'last_source_mode' => 'live',
    'endpoint_status' => ['state' => 'complete'],
    'incident_status' => ['state' => 'unavailable', 'reason' => 'sandbox proof pending'],
    'usage_status' => ['state' => 'complete'],
    'endpoint_count' => 3,
    'agent_current_count' => 2,
    'attention_count' => 1,
    'stale_count' => 0,
    'active_incident_count' => 0,
    'secure_plan_usage' => 3,
    'usage_by_product' => ['gravityzone_msp_secure_plus' => 3],
    'minimum_endpoint_commitment' => 0,
    'usage_month' => '2026-08',
];

$captured = [];
$summaryTransport = static function (string $url, array $headers, int $timeout, int $maxBytes) use (&$captured, $summaryFixture): array {
    $captured = compact('url', 'headers', 'timeout', 'maxBytes');
    return ['status' => 200, 'body' => json_encode($summaryFixture, JSON_UNESCAPED_SLASHES), 'error' => ''];
};
$summary = mp_security_gateway_read_summary(
    '8west', $config, $summaryTransport, 1788134400, '0123456789abcdef0123456789abcdef'
);
sg_t('C1 summary request accepted', $summary['ok'] === true);
sg_t('C2 request URL is exact and query-free',
    ($captured['url'] ?? '') === 'https://security-gateway.example.test/v1/tenants/8west/summary');
sg_t('C3 request timeout and response ceiling are bounded',
    ($captured['timeout'] ?? 0) === 5 && ($captured['maxBytes'] ?? 0) === MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES);
sg_t('C4 request carries the exact key identity',
    in_array('X-8West-Key-Id: milepost-reader-v1', $captured['headers'] ?? [], true));
sg_t('C5 request carries the pinned signature',
    in_array('X-8West-Signature: 243e81862a240ad83368f4db09d1e2d21494ff217ab5dc10a3c7e78843f872fe',
        $captured['headers'] ?? [], true));
sg_t('C6 normalized summary preserves unavailable vs empty',
    ($summary['data']['incident_status']['state'] ?? '') === 'unavailable'
    && ($summary['data']['active_incident_count'] ?? -1) === 0);

$emptyUsageSummary = $summaryFixture;
$emptyUsageSummary['usage_by_product'] = [];
$emptyUsageTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode($emptyUsageSummary), 'error' => '',
];
sg_t('C7 empty usage is valid evidence, not a malformed response',
    mp_security_gateway_read_summary('8west', $config, $emptyUsageTransport, 1788134400,
        'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee')['ok'] === true);

$wrongTenant = $summaryFixture;
$wrongTenant['tenant_id'] = 'other';
$wrongTenantTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode($wrongTenant), 'error' => '',
];
sg_t('C8 wrong-tenant summary is rejected',
    mp_security_gateway_read_summary('8west', $config, $wrongTenantTransport, 1788134400,
        'fedcba9876543210fedcba9876543210')['ok'] === false);
sg_t('C9 unallowlisted tenant makes no transport call', (function () use ($config): bool {
    $called = false;
    $transport = static function () use (&$called): array {
        $called = true;
        return ['status' => 200, 'body' => '{}', 'error' => ''];
    };
    $result = mp_security_gateway_read_summary(
        'other', $config, $transport, 1788134400, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
    );
    return $result['ok'] === false && $called === false;
})());

$relativeTimeSummary = $summaryFixture;
$relativeTimeSummary['last_sync_at'] = 'tomorrow';
$relativeTimeTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode($relativeTimeSummary), 'error' => '',
];
sg_t('C10 relative timestamps are rejected',
    mp_security_gateway_read_summary('8west', $config, $relativeTimeTransport, 1788134400,
        'ffffffffffffffffffffffffffffffff')['ok'] === false);

$badMonthSummary = $summaryFixture;
$badMonthSummary['usage_month'] = '2026-99';
$badMonthTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode($badMonthSummary), 'error' => '',
];
sg_t('C11 impossible usage months are rejected',
    mp_security_gateway_read_summary('8west', $config, $badMonthTransport, 1788134400,
        '99999999999999999999999999999999')['ok'] === false);

$endpointFixture = [
    'tenant_id' => '8west',
    'provider' => 'bitdefender',
    'external_id' => 'provider-endpoint-1',
    'external_company_id' => 'provider-company-1',
    'milepost_agent_id' => 42,
    'name' => 'WORKSTATION-01',
    'fqdn' => 'workstation-01.example.test',
    'operating_system' => 'Windows 11 Pro',
    'machine_type' => 'computer',
    'protection_state' => 'agent_current',
    'product_outdated' => false,
    'observed_at' => '2026-08-31T20:00:00Z',
];
$endpointTransport = static fn (): array => [
    'status' => 200,
    'body' => json_encode(['items' => [$endpointFixture], 'count' => 1, 'limit' => 500], JSON_UNESCAPED_SLASHES),
    'error' => '',
];
$endpointResult = mp_security_gateway_read_endpoints(
    '8west', $config, $endpointTransport, 1788134401, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'
);
sg_t('D1 endpoint list accepted', $endpointResult['ok'] === true && count($endpointResult['data']) === 1);
sg_t('D2 explicit Milepost agent binding is retained',
    ($endpointResult['data'][0]['milepost_agent_id'] ?? null) === 42);
sg_t('D3 provider endpoint and company IDs never enter presentation data',
    !array_key_exists('external_id', $endpointResult['data'][0])
    && !array_key_exists('external_company_id', $endpointResult['data'][0]));

$duplicateTransport = static fn (): array => [
    'status' => 200,
    'body' => json_encode(['items' => [$endpointFixture, $endpointFixture], 'count' => 2, 'limit' => 500]),
    'error' => '',
];
sg_t('D4 duplicate provider endpoint IDs reject the complete set',
    mp_security_gateway_read_endpoints('8west', $config, $duplicateTransport, 1788134402,
        'cccccccccccccccccccccccccccccccc')['ok'] === false);

$badCountTransport = static fn (): array => [
    'status' => 200,
    'body' => json_encode(['items' => [$endpointFixture], 'count' => 2, 'limit' => 500]),
    'error' => '',
];
sg_t('D5 count mismatch rejects the complete set',
    mp_security_gateway_read_endpoints('8west', $config, $badCountTransport, 1788134403,
        'dddddddddddddddddddddddddddddddd')['ok'] === false);

sg_t('E1 complete component label', mp_security_gateway_component_label('complete') === 'Current');
sg_t('E2 unknown component label fails closed', mp_security_gateway_component_label('bogus') === 'Never synchronized');
sg_t('E3 current agent label does not claim full protection',
    mp_security_gateway_protection_label('agent_current') === 'BEST current');

echo "\n";
if ($FAIL > 0) {
    echo "SECURITY GATEWAY TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n";
    exit(1);
}
echo "SECURITY GATEWAY TESTS PASSED: all $PASS checks passed.\n";
