<?php
/** Hermetic tests for the Milepost Security Gateway Phase 2A client contract. */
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
$actionSecret = str_repeat('action-test-', 3);
$config = [
    'enabled' => true,
    'base_url' => 'https://security-gateway.example.test',
    'key_id' => 'milepost-reader-v1',
    'hmac_secret' => $secret,
    'tenant_slugs' => ['8west'],
    'timeout_seconds' => 5,
];
$actionConfig = array_replace($config, [
    'actions_enabled' => true,
    'action_key_id' => 'milepost-action-v1',
    'action_hmac_secret' => $actionSecret,
]);
$historyConfig = array_replace($actionConfig, ['actions_enabled' => false]);
$endpointRef = 'ep_' . str_repeat('a', 32);
$otherEndpointRef = 'ep_' . str_repeat('d', 32);
$actionRef = 'act_' . str_repeat('b', 32);
$syncRef = 'sync_' . str_repeat('c', 32);

sg_t('A1 reader disabled by default', mp_security_gateway_enabled([]) === false);
sg_t('A2 string true does not enable reader', mp_security_gateway_enabled(['enabled' => 'true']) === false);
sg_t('A3 literal true enables complete reader config', mp_security_gateway_config($config) !== null);
sg_t('A4 actions remain off with no separate action identity', !mp_security_gateway_actions_enabled($config));
sg_t('A5 complete separate action identity enables actions', mp_security_gateway_actions_enabled($actionConfig));
sg_t('A6 read key cannot be reused as action key', mp_security_gateway_action_config(array_replace(
    $actionConfig, ['action_key_id' => 'milepost-reader-v1']
)) === null);
sg_t('A7 read secret cannot be reused as action secret', mp_security_gateway_action_config(array_replace(
    $actionConfig, ['action_hmac_secret' => $secret]
)) === null);
sg_t('A8 role map allows the one action for technicians', mp_security_gateway_action_allowed(
    ['id' => 7, 'role' => 'tech'], 'quick_scan', $actionConfig
));
sg_t('A9 role map refuses unknown actions', !mp_security_gateway_action_allowed(
    ['id' => 7, 'role' => 'tech'], 'isolate', $actionConfig
));
sg_t('A10 action history identity remains readable while mutations are off',
    mp_security_gateway_action_reader_config($historyConfig) !== null
    && mp_security_gateway_action_config($historyConfig) === null
    && !mp_security_gateway_actions_enabled($historyConfig));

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

sg_t('B1 exact opaque endpoint reference accepted', mp_security_gateway_reference_valid($endpointRef, 'endpoint'));
sg_t('B2 action reference cannot substitute for endpoint reference', !mp_security_gateway_reference_valid($actionRef, 'endpoint'));
sg_t('B3 endpoint reference cannot substitute for action reference', !mp_security_gateway_reference_valid($endpointRef, 'action'));
sg_t('B4 exact sync reference accepted', mp_security_gateway_reference_valid($syncRef, 'sync_run'));
sg_t('B5 arbitrary safe token is not an opaque reference', !mp_security_gateway_reference_valid('abcdefgh', 'endpoint'));

$signature = mp_security_gateway_sign(
    $secret, 'GET', '/v1/tenants/8west/summary', '1788134400',
    '0123456789abcdef0123456789abcdef', ''
);
sg_t('B6 GET signing vector matches independent gateway contract',
    $signature === '243e81862a240ad83368f4db09d1e2d21494ff217ab5dc10a3c7e78843f872fe');

$summaryFixture = [
    'tenant_id' => '8west', 'provider' => 'bitdefender', 'configured' => true, 'enabled' => true,
    'last_sync_at' => '2026-09-03T04:20:00Z', 'last_source_mode' => 'live',
    'endpoint_status' => ['state' => 'complete'],
    'incident_status' => ['state' => 'unavailable', 'reason' => 'permission_not_enabled'],
    'usage_status' => ['state' => 'complete'],
    'endpoint_count' => 1, 'agent_current_count' => 1, 'attention_count' => 0, 'stale_count' => 0,
    'active_incident_count' => 0, 'secure_plan_usage' => 0,
    'usage_by_product' => [], 'minimum_endpoint_commitment' => 0, 'usage_month' => '2026-09',
    'sync_health' => [
        'scheduler_enabled' => true, 'in_progress' => false,
        'last_attempt_at' => '2026-09-03T04:20:00Z', 'last_success_at' => '2026-09-03T04:20:00Z',
        'consecutive_failures' => 0, 'next_attempt_at' => '2026-09-03T04:35:00Z',
        'stale_after_seconds' => 3600,
    ],
    'license_evidence' => [
        'state' => 'current', 'edr_available' => 'yes', 'mdr_service_state' => 'active',
        'mdr_company_enrollment_state' => 'unknown', 'used_slots' => 0, 'observed_at' => '2026-09-03T04:20:00Z',
    ],
];
$captured = [];
$summaryTransport = static function (
    string $url, array $headers, int $timeout, int $maxBytes, string $method, string $body
) use (&$captured, $summaryFixture): array {
    $captured = compact('url', 'headers', 'timeout', 'maxBytes', 'method', 'body');
    return ['status' => 200, 'body' => json_encode($summaryFixture, JSON_UNESCAPED_SLASHES), 'error' => ''];
};
$summary = mp_security_gateway_read_summary(
    '8west', $config, $summaryTransport, 1788134400, '0123456789abcdef0123456789abcdef'
);
sg_t('C1 additive summary is accepted', $summary['ok'] === true);
sg_t('C2 summary request remains exact GET and query-free',
    ($captured['url'] ?? '') === 'https://security-gateway.example.test/v1/tenants/8west/summary'
    && ($captured['method'] ?? '') === 'GET' && ($captured['body'] ?? 'x') === '');
sg_t('C3 summary uses bounded transport',
    ($captured['timeout'] ?? 0) === 5 && ($captured['maxBytes'] ?? 0) === MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES);
sg_t('C4 reader identity signs summary',
    in_array('X-8West-Key-Id: milepost-reader-v1', $captured['headers'] ?? [], true)
    && in_array('X-8West-Signature: 243e81862a240ad83368f4db09d1e2d21494ff217ab5dc10a3c7e78843f872fe', $captured['headers'] ?? [], true));
sg_t('C5 unknown MDR enrollment remains explicit',
    ($summary['data']['license_evidence']['mdr_company_enrollment_state'] ?? '') === 'unknown');
sg_t('C6 EDR availability is tri-state rather than collapsed boolean',
    ($summary['data']['license_evidence']['edr_available'] ?? '') === 'yes');
sg_t('C7 unavailable incident evidence remains distinct from zero incidents',
    ($summary['data']['incident_status']['state'] ?? '') === 'unavailable'
    && ($summary['data']['active_incident_count'] ?? -1) === 0);

$wrongTenantSummary = array_replace($summaryFixture, ['tenant_id' => 'other']);
$wrongTenantTransport = static fn (): array => ['status' => 200, 'body' => json_encode($wrongTenantSummary), 'error' => ''];
sg_t('C8 wrong-tenant summary rejected', !mp_security_gateway_read_summary(
    '8west', $config, $wrongTenantTransport, 1788134401, str_repeat('1', 32)
)['ok']);
$rawSummary = $summaryFixture;
$rawSummary['raw_provider_payload'] = ['anything' => true];
$rawSummaryTransport = static fn (): array => ['status' => 200, 'body' => json_encode($rawSummary), 'error' => ''];
sg_t('C9 raw provider data rejected recursively', !mp_security_gateway_read_summary(
    '8west', $config, $rawSummaryTransport, 1788134402, str_repeat('2', 32)
)['ok']);
sg_t('C10 credential-like response fields are rejected recursively', (function () use (
    $summaryFixture, $config
): bool {
    $leaky = $summaryFixture;
    $leaky['license_evidence']['credential_ref'] = 'ref:must-not-cross';
    $transport = static fn (): array => ['status' => 200, 'body' => json_encode($leaky), 'error' => ''];
    return !mp_security_gateway_read_summary('8west', $config, $transport, 1788134403, str_repeat('3', 32))['ok'];
})());
sg_t('C11 common nested secret aliases and camelCase keys are rejected', (function (): bool {
    foreach ([
        'password', 'authorization', 'cookie', 'set-cookie', 'privateKey', 'access_key',
        'payload', 'response', 'headers', 'apiKey', 'APIKey', 'licenseKey',
    ] as $key) {
        if (!mp_security_gateway_contains_forbidden_data(['metadata' => [$key => 'must-not-cross']])) return false;
    }
    return true;
})());
$missingLicenseObservation = $summaryFixture;
unset($missingLicenseObservation['license_evidence']['observed_at']);
sg_t('C12 current license evidence requires an observation timestamp',
    mp_security_gateway_normalize_summary($missingLicenseObservation, '8west') === null);
$unknownSummaryField = $summaryFixture;
$unknownSummaryField['metadata'] = ['notice' => 'ignored nowhere'];
sg_t('C13 unknown summary keys fail the closed-world contract',
    mp_security_gateway_normalize_summary($unknownSummaryField, '8west') === null);
sg_t('C14 unallowlisted tenant makes no transport call', (function () use ($config): bool {
    $called = false;
    $transport = static function () use (&$called): array { $called = true; return ['status' => 200, 'body' => '{}', 'error' => '']; };
    $result = mp_security_gateway_read_summary('other', $config, $transport, 1788134403, str_repeat('3', 32));
    return !$result['ok'] && !$called;
})());

$endpointFixture = [
    'tenant_id' => '8west', 'provider' => 'bitdefender', 'endpoint_ref' => $endpointRef,
    'milepost_agent_id' => 42, 'milepost_linked' => true, 'name' => '8WV-FRANKIE',
    'fqdn' => '8wv-frankie', 'operating_system' => 'Windows 11 Pro', 'machine_type' => 'computer',
    'protection_state' => 'agent_current', 'product_outdated' => false,
    'last_seen_at' => '2026-09-03T04:18:00Z', 'observed_at' => '2026-09-03T04:20:00Z',
];
$endpointTransport = static fn (): array => [
    'status' => 200,
    'body' => json_encode(['items' => [$endpointFixture], 'count' => 1, 'limit' => 500]),
    'error' => '',
];
$endpointResult = mp_security_gateway_read_endpoints(
    '8west', $config, $endpointTransport, 1788134404, str_repeat('4', 32)
);
sg_t('D1 endpoint list accepted', $endpointResult['ok'] && count($endpointResult['data']) === 1);
sg_t('D2 only opaque endpoint reference enters presentation model',
    ($endpointResult['data'][0]['endpoint_ref'] ?? '') === $endpointRef
    && !array_key_exists('external_id', $endpointResult['data'][0]));
sg_t('D3 explicit Milepost binding retained',
    ($endpointResult['data'][0]['milepost_agent_id'] ?? null) === 42
    && ($endpointResult['data'][0]['milepost_linked'] ?? false));

$duplicateEndpointTransport = static fn (): array => [
    'status' => 200,
    'body' => json_encode(['items' => [$endpointFixture, $endpointFixture], 'count' => 2, 'limit' => 500]),
    'error' => '',
];
sg_t('D4 duplicate opaque endpoint references reject complete set', !mp_security_gateway_read_endpoints(
    '8west', $config, $duplicateEndpointTransport, 1788134405, str_repeat('5', 32)
)['ok']);
$leakyEndpoint = $endpointFixture;
$leakyEndpoint['external_endpoint_id'] = 'must-not-cross';
$leakyEndpointTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode(['items' => [$leakyEndpoint], 'count' => 1, 'limit' => 500]), 'error' => '',
];
sg_t('D5 raw endpoint identifier rejects complete set', !mp_security_gateway_read_endpoints(
    '8west', $config, $leakyEndpointTransport, 1788134406, str_repeat('6', 32)
)['ok']);
$badLink = array_replace($endpointFixture, ['milepost_linked' => false]);
sg_t('D6 inconsistent Milepost mapping rejected', mp_security_gateway_normalize_endpoint($badLink, '8west') === null);
sg_t('D7 search matches case-insensitive endpoint name', count(mp_security_gateway_filter_endpoints(
    $endpointResult['data'], 'frankie', 'all'
)) === 1);
sg_t('D8 unknown filter fails safely to all', count(mp_security_gateway_filter_endpoints(
    $endpointResult['data'], '', 'not-a-filter'
)) === 1);
sg_t('D9 unlinked filter does not misclassify linked endpoint', mp_security_gateway_filter_endpoints(
    $endpointResult['data'], '', 'unlinked'
) === []);
$macEndpoint = $endpointFixture;
$macEndpoint['macs'] = ['001122334455'];
sg_t('D10 hardware identifiers are rejected even when nested response code would ignore them',
    mp_security_gateway_normalize_endpoint($macEndpoint, '8west') === null);

$detailFixture = array_merge($endpointFixture, [
    'detail_state' => 'complete', 'online_state' => 'online',
    'policy' => ['name' => '8 West IT - MDR recommended (workstation)', 'state' => 'applied'],
    'security_agent' => [
        'product_version' => '8.26.9.664', 'engine_version' => '7.101465',
        'last_update_at' => '2026-09-02T18:18:05Z', 'signatures_outdated' => 'no',
    ],
    'modules' => [
        'antimalware' => 'enabled', 'advanced_threat_control' => 'enabled',
        'advanced_anti_exploit' => 'enabled', 'network_attack_defense' => 'enabled',
        'firewall' => 'enabled', 'content_control' => 'enabled', 'device_control' => 'disabled',
        'edr_sensor' => 'enabled',
    ],
    'license_state' => 'pending_authentication',
    'malware' => ['detected_last_24h' => 'yes', 'infected' => 'no'],
]);
$detailCaptured = [];
$detailTransport = static function (string $url, array $headers, int $timeout, int $max, string $method, string $body) use (
    &$detailCaptured, $detailFixture
): array {
    $detailCaptured = compact('url', 'headers', 'method', 'body');
    return ['status' => 200, 'body' => json_encode(['endpoint' => $detailFixture]), 'error' => ''];
};
$detail = mp_security_gateway_read_endpoint(
    '8west', $endpointRef, $config, $detailTransport, 1788134407, str_repeat('7', 32)
);
sg_t('E1 endpoint detail accepted', $detail['ok'] === true);
sg_t('E2 endpoint detail route is exact and signed by reader',
    ($detailCaptured['url'] ?? '') === 'https://security-gateway.example.test/v1/tenants/8west/endpoints/' . $endpointRef
    && ($detailCaptured['method'] ?? '') === 'GET'
    && in_array('X-8West-Key-Id: milepost-reader-v1', $detailCaptured['headers'] ?? [], true));
sg_t('E3 endpoint license discrepancy remains exact',
    ($detail['data']['license_state'] ?? '') === 'pending_authentication');
sg_t('E4 detection does not collapse into infected state',
    ($detail['data']['malware']['detected_last_24h'] ?? '') === 'yes'
    && ($detail['data']['malware']['infected'] ?? '') === 'no');
sg_t('E5 cross-kind reference is refused before transport', (function () use ($config, $actionRef): bool {
    $called = false;
    $transport = static function () use (&$called): array { $called = true; return []; };
    $result = mp_security_gateway_read_endpoint('8west', $actionRef, $config, $transport);
    return !$result['ok'] && !$called;
})());
$wrongDetail = $detailFixture;
$wrongDetail['endpoint_ref'] = $otherEndpointRef;
sg_t('E6 mismatched opaque endpoint detail rejected', mp_security_gateway_normalize_endpoint_detail(
    ['endpoint' => $wrongDetail], '8west', $endpointRef
) === null);
$badModules = $detailFixture;
$badModules['modules']['unexpected_module'] = 'enabled';
sg_t('E7 unknown module field rejects detail', mp_security_gateway_normalize_endpoint_detail(
    ['endpoint' => $badModules], '8west', $endpointRef
) === null);
$smuggledActions = ['endpoint' => $detailFixture, 'actions' => []];
sg_t('E8 endpoint detail rejects extra top-level action data', mp_security_gateway_normalize_endpoint_detail(
    $smuggledActions, '8west', $endpointRef
) === null);
$reasonedDetail = $detailFixture;
$reasonedDetail['detail_state'] = 'stale';
$reasonedDetail['detail_reason'] = 'observation_expired';
sg_t('E9 bounded detail reason remains explicit',
    mp_security_gateway_normalize_endpoint_detail(['endpoint' => $reasonedDetail], '8west', $endpointRef)['detail_reason']
        === 'observation_expired');
$freshNow = strtotime('2026-09-03T04:25:00Z');
sg_t('E10 current complete online pending-authentication evidence remains scan eligible', is_int($freshNow)
    && mp_security_gateway_endpoint_actionable($summary['data'], $detail['data'], $freshNow));
$activeDetail = array_replace($detail['data'], ['license_state' => 'active']);
sg_t('E11 active license evidence is scan eligible', is_int($freshNow)
    && mp_security_gateway_endpoint_actionable($summary['data'], $activeDetail, $freshNow));
foreach (['expired', 'none_or_not_applicable', 'unknown'] as $blockedLicenseState) {
    $blockedLicenseDetail = array_replace($detail['data'], ['license_state' => $blockedLicenseState]);
    sg_t('E license state ' . $blockedLicenseState . ' fails the portal action gate', is_int($freshNow)
        && !mp_security_gateway_endpoint_actionable($summary['data'], $blockedLicenseDetail, $freshNow));
}
$staleDetail = array_replace($detail['data'], ['detail_state' => 'stale']);
sg_t('E12 stale detail fails the portal action gate', is_int($freshNow)
    && !mp_security_gateway_endpoint_actionable($summary['data'], $staleDetail, $freshNow));
$offlineDetail = array_replace($detail['data'], ['online_state' => 'offline']);
sg_t('E13 offline detail fails the portal action gate', is_int($freshNow)
    && !mp_security_gateway_endpoint_actionable($summary['data'], $offlineDetail, $freshNow));
$disabledSummary = array_replace($summary['data'], ['enabled' => false]);
sg_t('E14 an inactive provider account fails the portal action gate', is_int($freshNow)
    && !mp_security_gateway_endpoint_actionable($disabledSummary, $detail['data'], $freshNow));
$oldNow = strtotime('2026-09-03T06:00:01Z');
sg_t('E15 expired synchronization evidence fails the portal action gate', is_int($oldNow)
    && !mp_security_gateway_endpoint_actionable($summary['data'], $detail['data'], $oldNow));

$syncFixture = [
    'sync_run_ref' => $syncRef, 'kind' => 'scheduled', 'status' => 'succeeded', 'source_mode' => 'live',
    'started_at' => '2026-09-03T04:20:00Z', 'completed_at' => '2026-09-03T04:20:03Z',
];
$syncTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode(['items' => [$syncFixture], 'count' => 1, 'limit' => 100]), 'error' => '',
];
$syncRuns = mp_security_gateway_read_sync_runs(
    '8west', $config, $syncTransport, 1788134408, str_repeat('8', 32)
);
sg_t('F1 scheduled sync history accepted', $syncRuns['ok'] && $syncRuns['data'][0]['kind'] === 'scheduled');
$discarded = array_replace($syncFixture, [
    'status' => 'discarded', 'source_mode' => 'unknown', 'error_code' => 'lease_lost',
]);
sg_t('F2 discarded and unknown source states remain explicit',
    mp_security_gateway_normalize_sync_run($discarded) !== null);
sg_t('F3 sync reference cannot be an endpoint reference',
    mp_security_gateway_normalize_sync_run(array_replace($syncFixture, ['sync_run_ref' => $endpointRef])) === null);
$leakySync = $syncFixture;
$leakySync['secret_source'] = 'must-not-cross';
sg_t('F4 sync history rejects secret-like response fields',
    mp_security_gateway_normalize_sync_run($leakySync) === null);

$runningAction = [
    'tenant_id' => '8west', 'provider' => 'bitdefender', 'action_ref' => $actionRef,
    'endpoint_ref' => $endpointRef, 'action' => 'quick_scan', 'state' => 'running',
    'actor' => ['type' => 'milepost_user', 'id' => '7', 'role' => 'tech'],
    'correlation_id' => 'corr-' . str_repeat('e', 32), 'requested_at' => '2026-09-03T04:30:00Z',
    'updated_at' => '2026-09-03T04:30:01Z', 'provider_receipt' => ['accepted' => true],
];
$actionCaptured = [];
$actionTransport = static function (
    string $url, array $headers, int $timeout, int $max, string $method, string $body
) use (&$actionCaptured, $runningAction): array {
    $actionCaptured = compact('url', 'headers', 'method', 'body');
    return ['status' => 202, 'body' => json_encode(['action' => $runningAction, 'duplicate' => false]), 'error' => ''];
};
$quickScan = mp_security_gateway_quick_scan(
    '8west', $endpointRef, ['id' => 7, 'role' => 'tech'],
    'idem-' . str_repeat('f', 32), 'corr-' . str_repeat('e', 32), 'QUICK SCAN',
    $actionConfig, $actionTransport, 1788134409, str_repeat('9', 32)
);
sg_t('G1 Quick Scan request accepted as nonterminal action',
    $quickScan['ok'] && $quickScan['data']['action']['state'] === 'running');
sg_t('G2 exact POST route and separate action identity used',
    ($actionCaptured['url'] ?? '') === 'https://security-gateway.example.test/v1/tenants/8west/endpoints/' . $endpointRef . '/actions'
    && ($actionCaptured['method'] ?? '') === 'POST'
    && in_array('X-8West-Key-Id: milepost-action-v1', $actionCaptured['headers'] ?? [], true)
    && in_array('Content-Type: application/json', $actionCaptured['headers'] ?? [], true));
$posted = json_decode((string)($actionCaptured['body'] ?? ''), true);
sg_t('G3 POST body is exact allowlisted contract with typed phrase and actor role', $posted === [
    'action' => 'quick_scan', 'idempotency_key' => 'idem-' . str_repeat('f', 32),
    'correlation_id' => 'corr-' . str_repeat('e', 32),
    'actor' => ['type' => 'milepost_user', 'id' => '7', 'role' => 'tech'],
    'confirmation' => 'QUICK SCAN',
]);
sg_t('G4 signature covers the exact POST body', in_array(
    'X-8West-Signature: ' . mp_security_gateway_sign(
        $actionSecret, 'POST', '/v1/tenants/8west/endpoints/' . $endpointRef . '/actions',
        '1788134409', str_repeat('9', 32), (string)$actionCaptured['body']
    ),
    $actionCaptured['headers'] ?? [], true
));
sg_t('G5 read credential cannot reach generic POST route', !mp_security_gateway_request(
    '8west', 'endpoint_action', mp_security_gateway_config($config), null, null, null,
    $endpointRef, ['action' => 'quick_scan']
)['ok']);
sg_t('G6 wrong typed phrase makes no transport call', (function () use ($endpointRef, $actionConfig): bool {
    $called = false;
    $transport = static function () use (&$called): array { $called = true; return []; };
    $result = mp_security_gateway_quick_scan(
        '8west', $endpointRef, ['id' => 7, 'role' => 'tech'], str_repeat('i', 16), str_repeat('c', 8),
        'quick_scan', $actionConfig, $transport
    );
    return !$result['ok'] && !$called;
})());
sg_t('G7 unauthorized role makes no transport call', (function () use ($endpointRef, $actionConfig): bool {
    $called = false;
    $transport = static function () use (&$called): array { $called = true; return []; };
    $result = mp_security_gateway_quick_scan(
        '8west', $endpointRef, ['id' => 7, 'role' => 'customer'], str_repeat('i', 16), str_repeat('c', 8),
        'QUICK SCAN', $actionConfig, $transport
    );
    return !$result['ok'] && !$called;
})());
$wrongTenantAction = array_replace($runningAction, ['tenant_id' => 'other']);
sg_t('G8 wrong-tenant action rejected', mp_security_gateway_normalize_action($wrongTenantAction, '8west') === null);
$leakyAction = $runningAction;
$leakyAction['provider_task_id'] = 'must-not-cross';
sg_t('G9 raw provider task identifier rejected', mp_security_gateway_normalize_action($leakyAction, '8west') === null);
$unknownActionField = $runningAction;
$unknownActionField['metadata'] = ['safe_looking' => 'still outside contract'];
sg_t('G10 unknown action keys fail the closed-world contract',
    mp_security_gateway_normalize_action($unknownActionField, '8west') === null);
$falseSuccess = array_replace($runningAction, [
    'state' => 'succeeded', 'provider_receipt' => ['accepted' => false],
    'completed_at' => '2026-09-03T04:30:02Z',
]);
sg_t('G11 false terminal success rejected', mp_security_gateway_normalize_action($falseSuccess, '8west') === null);
$unknownAction = array_replace($runningAction, [
    'state' => 'unknown', 'completed_at' => '2026-09-03T04:30:02Z', 'error_code' => 'provider_outcome_unknown',
]);
sg_t('G12 terminal unknown outcome accepted without claiming success',
    mp_security_gateway_normalize_action($unknownAction, '8west') !== null);
sg_t('G13 unresolved history finds unknown outcome without browser correlation',
    mp_security_gateway_unresolved_action([$unknownAction], $endpointRef)['action_ref'] === $actionRef);
$actionListTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode(['items' => [$runningAction], 'count' => 1, 'limit' => 100]), 'error' => '',
];
sg_t('G14 action history refuses the read identity', !mp_security_gateway_read_actions(
    '8west', $config, $actionListTransport
)['ok']);
sg_t('G15 action history accepts the separate action identity', mp_security_gateway_read_actions(
    '8west', $actionConfig, $actionListTransport, 1788134410, str_repeat('a', 32)
)['ok']);
sg_t('G16 action history remains readable with the mutation kill switch off', mp_security_gateway_read_actions(
    '8west', $historyConfig, $actionListTransport, 1788134411, str_repeat('b', 32)
)['ok']);
sg_t('G17 mutation kill switch still prevents POST with the history identity', (function () use ($endpointRef, $historyConfig): bool {
    $called = false;
    $transport = static function () use (&$called): array { $called = true; return []; };
    $result = mp_security_gateway_quick_scan(
        '8west', $endpointRef, ['id' => 7, 'role' => 'tech'], str_repeat('i', 16), str_repeat('c', 8),
        'QUICK SCAN', $historyConfig, $transport
    );
    return !$result['ok'] && !$called
        && !mp_security_gateway_action_allowed(['id' => 7, 'role' => 'tech'], 'quick_scan', $historyConfig);
})());
$wrongActionRef = 'act_' . str_repeat('e', 32);
$wrongActionDetailTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode(['action' => $runningAction]), 'error' => '',
];
sg_t('G18 action detail must match the exact opaque route reference', !mp_security_gateway_read_action(
    '8west', $wrongActionRef, $actionConfig, $wrongActionDetailTransport, 1788134412, str_repeat('c', 32)
)['ok']);
$newAsDuplicateTransport = static fn (): array => [
    'status' => 202, 'body' => json_encode(['action' => $runningAction, 'duplicate' => true]), 'error' => '',
];
sg_t('G19 a new-action status cannot claim an exact duplicate', !mp_security_gateway_quick_scan(
    '8west', $endpointRef, ['id' => 7, 'role' => 'tech'], 'idem-' . str_repeat('f', 32),
    'corr-' . str_repeat('e', 32), 'QUICK SCAN', $actionConfig, $newAsDuplicateTransport,
    1788134413, str_repeat('d', 32)
)['ok']);
$duplicateAsNewTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode(['action' => $runningAction, 'duplicate' => false]), 'error' => '',
];
sg_t('G20 a duplicate-action status cannot claim a new request', !mp_security_gateway_quick_scan(
    '8west', $endpointRef, ['id' => 7, 'role' => 'tech'], 'idem-' . str_repeat('f', 32),
    'corr-' . str_repeat('e', 32), 'QUICK SCAN', $actionConfig, $duplicateAsNewTransport,
    1788134414, str_repeat('e', 32)
)['ok']);
$exactDuplicateTransport = static fn (): array => [
    'status' => 200, 'body' => json_encode(['action' => $runningAction, 'duplicate' => true]), 'error' => '',
];
sg_t('G21 exact duplicate status/body pair is accepted', mp_security_gateway_quick_scan(
    '8west', $endpointRef, ['id' => 7, 'role' => 'tech'], 'idem-' . str_repeat('f', 32),
    'corr-' . str_repeat('e', 32), 'QUICK SCAN', $actionConfig, $exactDuplicateTransport,
    1788134415, str_repeat('f', 32)
)['ok']);
$internalFailureTransport = static fn (): array => [
    'status' => 503, 'body' => json_encode(['error' => 'gateway_unavailable']), 'error' => '',
];
$internalFailure = mp_security_gateway_quick_scan(
    '8west', $endpointRef, ['id' => 7, 'role' => 'tech'], 'idem-' . str_repeat('f', 32),
    'corr-' . str_repeat('e', 32), 'QUICK SCAN', $actionConfig, $internalFailureTransport,
    1788134416, str_repeat('0', 32)
);
sg_t('G22 internal gateway failure remains inconclusive for idempotent retry',
    !$internalFailure['ok'] && ($internalFailure['error'] ?? '') === 'gateway_unavailable');

$session = [];
$intent1 = mp_security_gateway_pending_intent($session, '8west', $endpointRef, 1788134500);
$intent2 = mp_security_gateway_pending_intent($session, '8west', $endpointRef, 1788134501);
sg_t('H1 double-submit keeps exact idempotency and correlation identity', $intent1 === $intent2);
sg_t('H2 tampered idempotency identity rejected', !mp_security_gateway_pending_intent_matches(
    $intent1, $intent1['idempotency_key'] . 'x', $intent1['correlation_id']
));
mp_security_gateway_pending_intent_attach($session, '8west', $endpointRef, $actionRef, 1788134502);
$attached = mp_security_gateway_pending_intent($session, '8west', $endpointRef, 1788134503);
sg_t('H3 provider action reference attaches without rotating request identity',
    $attached['action_ref'] === $actionRef
    && $attached['idempotency_key'] === $intent1['idempotency_key']);
$otherIntent = mp_security_gateway_pending_intent($session, '8west', $otherEndpointRef, 1788134503);
sg_t('H4 endpoint scopes cannot share browser request identity',
    $otherIntent['idempotency_key'] !== $intent1['idempotency_key']);
mp_security_gateway_pending_intent_clear($session, '8west', $endpointRef);
$cleared = mp_security_gateway_pending_intent($session, '8west', $endpointRef, 1788134504);
sg_t('H5 clearing a definitive intent creates a new identity',
    $cleared['idempotency_key'] !== $intent1['idempotency_key']);
$expired = mp_security_gateway_pending_intent($session, '8west', $endpointRef, 1788221005);
sg_t('H6 pending identities have bounded expiry',
    $expired['idempotency_key'] !== $cleared['idempotency_key']);
$submittedSession = [];
$submitted = mp_security_gateway_pending_intent($submittedSession, '8west', $endpointRef, 1788134600);
mp_security_gateway_pending_intent_mark_submitted($submittedSession, '8west', $endpointRef, 1788134601);
$submittedExpired = mp_security_gateway_pending_intent($submittedSession, '8west', $endpointRef, 1788221102);
sg_t('H7 submitted unknown outcome never silently rotates after nominal expiry',
    $submittedExpired['idempotency_key'] === $submitted['idempotency_key']
    && $submittedExpired['correlation_id'] === $submitted['correlation_id']);
$lostSession = [];
$lostSessionIntent = mp_security_gateway_pending_intent($lostSession, '8west', $endpointRef, 1788134602);
$unresolvedAfterLoss = mp_security_gateway_unresolved_action([$unknownAction], $endpointRef);
sg_t('H8 gateway history blocks a fresh identity after browser session loss',
    is_array($unresolvedAfterLoss)
    && $unresolvedAfterLoss['correlation_id'] !== $lostSessionIntent['correlation_id']);

sg_t('I1 unavailable evidence is not rendered as No', mp_security_gateway_fact_label('unavailable') === 'Unavailable');
sg_t('I2 pending endpoint license remains explicit',
    mp_security_gateway_fact_label('pending_authentication') === 'Pending authentication');
sg_t('I3 unknown action state does not claim failure',
    mp_security_gateway_action_label('unknown') === 'Outcome unknown');
sg_t('I4 yes/no facts remain facts rather than module enablement labels',
    mp_security_gateway_fact_label('yes') === 'Yes' && mp_security_gateway_fact_label('no') === 'No');
sg_t('I5 current software is not described as threat-free protection',
    mp_security_gateway_protection_label('agent_current') === 'Security software current');
sg_t('I6 stale and unknown computer reports remain distinct',
    mp_security_gateway_protection_label('stale') === 'Report is out of date'
    && mp_security_gateway_protection_label('unknown') === 'Status unknown');
sg_t('I7 missing enrollment and attention remain review states',
    mp_security_gateway_protection_label('not_enrolled') === 'Not enrolled'
    && mp_security_gateway_protection_label('attention_required') === 'Needs review');

echo "\n";
if ($FAIL > 0) {
    echo "SECURITY GATEWAY TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n";
    exit(1);
}
echo "SECURITY GATEWAY TESTS PASSED: all $PASS checks passed.\n";
