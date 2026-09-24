<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/macos_health.php';

$pass = 0;
$fail = 0;
function mh_check(bool $condition, string $name): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

function mh_throws(callable $call): bool
{
    try { $call(); } catch (InvalidArgumentException) { return true; }
    return false;
}

$raw = [
    'schema' => 'milepost.macos_health.v1',
    'uptime_seconds' => 90061,
    'load_1m' => 0.25,
    'load_5m' => 1.5,
    'load_15m' => 2,
    'memory_total_bytes' => 17_179_869_184,
    'memory_available_bytes' => 8_355_840_000,
    'filevault_enabled' => true,
    'sip_enabled' => true,
    'application_firewall_enabled' => false,
    'collection_status' => ['memory_available_estimated', 'invented_raw_state', 'memory_available_estimated'],
    'raw_output' => 'FileVault is On.',
    'username' => 'private-user',
];
$normalized = mp_macos_health_normalize($raw);

mh_check(array_keys($normalized) === [
    'schema', 'uptime_seconds', 'load_1m', 'load_5m', 'load_15m', 'memory_total_bytes',
    'memory_available_bytes', 'filevault_enabled', 'sip_enabled', 'application_firewall_enabled',
    'collection_status',
], 'A1 normalizer emits the exact closed v1 field set');
mh_check($normalized['uptime_seconds'] === 90061
    && $normalized['memory_available_bytes'] === 8_355_840_000
    && $normalized['filevault_enabled'] === true
    && $normalized['application_firewall_enabled'] === false,
    'A2 literal resource and posture observations survive');
mh_check($normalized['collection_status'] === ['memory_available_estimated'],
    'A3 status vocabulary is allowlisted and deduplicated');
mh_check(!isset($normalized['raw_output'], $normalized['username']),
    'A4 raw output, private data, and unknown fields are discarded');

$unknown = mp_macos_health_normalize([
    'schema' => 'milepost.macos_health.v1',
    'uptime_seconds' => null,
    'load_1m' => null,
    'memory_total_bytes' => null,
    'filevault_enabled' => null,
    'sip_enabled' => null,
    'application_firewall_enabled' => null,
    'collection_status' => [
        'uptime_unavailable', 'load_unavailable', 'memory_total_unavailable',
        'memory_available_unavailable', 'filevault_unknown', 'sip_unknown',
        'application_firewall_unknown', 'collection_timeout',
    ],
]);
mh_check($unknown['load_5m'] === null && $unknown['memory_available_bytes'] === null
    && $unknown['filevault_enabled'] === null && count($unknown['collection_status']) === 8,
    'A5 missing and unavailable observations remain explicitly null');
$estimateDerived = $raw;
$estimateDerived['collection_status'] = ['memory_available_unavailable'];
$estimateDerived = mp_macos_health_normalize($estimateDerived);
mh_check(in_array('memory_available_estimated', $estimateDerived['collection_status'], true)
    && !in_array('memory_available_unavailable', $estimateDerived['collection_status'], true),
    'A6 server derives the estimate label whenever available memory is present');
$estimateAbsent = $raw;
$estimateAbsent['memory_available_bytes'] = null;
$estimateAbsent['collection_status'] = ['memory_available_estimated', 'memory_available_unavailable'];
$estimateAbsent = mp_macos_health_normalize($estimateAbsent);
mh_check(!in_array('memory_available_estimated', $estimateAbsent['collection_status'], true)
    && in_array('memory_available_unavailable', $estimateAbsent['collection_status'], true),
    'A7 server never labels an unknown memory value as an estimate');

mh_check(mh_throws(fn() => mp_macos_health_normalize([])),
    'B1 missing schema fails closed');
mh_check(mh_throws(fn() => mp_macos_health_normalize(['schema' => 'milepost.macos_health.v2'])),
    'B2 future schema fails closed');
mh_check(mh_throws(fn() => mp_macos_health_normalize('not an object')),
    'B3 non-object input fails closed');

foreach ([true, '10', -1, MP_MACOS_HEALTH_MAX_UPTIME_SECONDS + 1] as $bad) {
    $case = $raw;
    $case['uptime_seconds'] = $bad;
    mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
        'B4 uptime rejects non-literal or out-of-range value ' . var_export($bad, true));
}
foreach ([true, '1.5', -0.1, INF, NAN, MP_MACOS_HEALTH_MAX_LOAD + 0.1] as $bad) {
    $case = $raw;
    $case['load_1m'] = $bad;
    mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
        'B5 load rejects coercion/non-finite/out-of-range values');
}
foreach (['true', 1, 0, [], new stdClass()] as $bad) {
    $case = $raw;
    $case['filevault_enabled'] = $bad;
    mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
        'B6 posture rejects non-boolean values');
}

$case = $raw;
$case['memory_available_bytes'] = $case['memory_total_bytes'] + 1;
mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
    'B7 available memory cannot exceed known total memory');
$case = $raw;
$case['memory_total_bytes'] = 0;
mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
    'B8 known memory total must be positive');
$case = $raw;
$case['collection_status'] = 'collection_timeout';
mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
    'B9 collection status must be a list');
$case = $raw;
$case['collection_status'] = array_fill(0, MP_MACOS_HEALTH_MAX_STATUS_CODES + 1, 'collection_timeout');
mh_check(mh_throws(fn() => mp_macos_health_normalize($case)),
    'B10 over-limit status list fails closed before deduplication');
$case = $raw;
$case['collection_status'] = [['nested'], 123, true, null, 'sip_unknown'];
$clean = mp_macos_health_normalize($case);
mh_check($clean['collection_status'] === ['sip_unknown', 'memory_available_estimated'],
    'B11 nested and scalar raw status values are discarded');

$encoded = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
mh_check(strlen($encoded) < 1024 && !str_contains($encoded, 'private-user') && !str_contains($encoded, 'FileVault is On.'),
    'C1 normalized health remains compact and contains no raw/private fixture strings');
mh_check(count(mp_macos_health_status_codes()) === count(array_unique(mp_macos_health_status_codes())),
    'C2 closed status vocabulary contains no duplicates');

echo "\n" . ($fail === 0 ? 'MACOS HEALTH TESTS PASSED' : 'MACOS HEALTH TESTS FAILED')
    . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
