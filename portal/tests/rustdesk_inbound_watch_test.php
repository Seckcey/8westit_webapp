<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/remote_readiness.php';
require_once __DIR__ . '/../lib/westy_self_recovery.php';

function watch_check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$received = strtotime('2030-01-31T12:00:00Z');
$inventory = ['installed' => true, 'service' => 'running', 'provision_status' => 'ok'];
$store = static fn(array $status, string $platform = 'windows'): array => json_decode(
    mp_remote_status_sanitize($status, '', $received, false, $platform), true, 512, JSON_THROW_ON_ERROR);
$legacy = $store($inventory);
$interval = ['kind' => 'session', 'start_age_secs' => 60, 'end_age_secs' => null];
$wire = ['contract' => 'inbound_watch_v1', 'watch_age_secs' => 2678400, 'truncated' => false, 'intervals' => [
    $interval,
    ['kind' => 'gap', 'start_age_secs' => 120, 'end_age_secs' => 0],
    ['kind' => 'unknown', 'start_age_secs' => 2678400, 'end_age_secs' => 2678400],
]];
$stored = $store($inventory + ['inbound' => $wire]);
watch_check(array_diff_key($stored, ['inbound' => true]) === $legacy, 'valid watch preserves the inventory');
watch_check(($stored['inbound'] ?? null) === [
    'contract' => 'inbound_watch_v1', 'received_at' => $legacy['status_received_at'],
    'watch_started_at' => '2029-12-31T12:00:00Z', 'truncated' => false, 'intervals' => [
        ['kind' => 'session', 'start_at' => '2030-01-31T11:59:00Z', 'end_at' => null],
        ['kind' => 'gap', 'start_at' => '2030-01-31T11:58:00Z', 'end_at' => '2030-01-31T12:00:00Z'],
        ['kind' => 'unknown', 'start_at' => '2029-12-31T12:00:00Z', 'end_at' => '2029-12-31T12:00:00Z'],
    ],
], 'only the contract, server UTC times, interval kinds and truncation flag are stored');
$reordered = array_reverse($wire, true);
$reordered['intervals'][0] = array_reverse($interval, true);
watch_check($store($inventory + ['inbound' => $reordered]) === $stored, 'JSON object member order does not affect storage');
foreach (['macos', 'linux', 'android', 'unknown', ''] as $platform) {
    watch_check($store($inventory + ['inbound' => $wire], $platform) === $legacy, 'platform excludes watch: ' . $platform);
}
$clean = array_replace($wire, ['watch_age_secs' => 0, 'intervals' => []]);
watch_check($store($inventory + ['inbound' => $clean])['inbound']['intervals'] === [], 'a new empty watch is a list');
$fullIntervals = [];
for ($i = 1; $i <= 20; $i++) {
    $fullIntervals[] = ['kind' => 'unknown', 'start_age_secs' => $i * 60, 'end_age_secs' => $i * 60 - 10];
}
$full = array_replace($wire, ['truncated' => true, 'intervals' => $fullIntervals]);
$longInventory = $inventory + ['config_warnings' => array_fill(0, 10, str_repeat('w', 200))];
$fullStatus = $store($longInventory + ['inbound' => $full]);
watch_check(count($fullStatus['inbound']['intervals'] ?? []) === 20 && $fullStatus['inbound']['truncated'] === true
    && array_diff_key($fullStatus, ['inbound' => true]) === $store($longInventory),
    'a full watch fits alongside existing bounded inventory, including warnings');

$reject = static function (mixed $inbound, string $reason) use ($store, $inventory, $legacy): void {
    watch_check($store($inventory + ['inbound' => $inbound]) === $legacy, 'drop only the malformed watch: ' . $reason);
};
foreach ([null, false, 'watch', [], [$wire]] as $value) $reject($value, 'root type');
foreach (array_keys($wire) as $key) $reject(array_diff_key($wire, [$key => true]), 'missing ' . $key);
foreach ([
    'contract' => ['other', 1], 'watch_age_secs' => [-1, 2678401, '60', 1.5, true, null],
    'truncated' => [0, 'false', null], 'intervals' => [null, 'none', ['x' => $interval], array_fill(0, 21, $interval)],
] as $field => $values) {
    foreach ($values as $value) $reject(array_replace($wire, [$field => $value]), 'invalid ' . $field);
}
$reject($wire + ['received_at' => $legacy['status_received_at']], 'extra receipt field');
$reject(array_replace($wire, ['intervals' => array_reverse($wire['intervals'])]), 'oldest first');
$badIntervals = [null, 'session', [], [$interval], $interval + ['peer' => 'extra']];
foreach (array_keys($interval) as $key) $badIntervals[] = array_diff_key($interval, [$key => true]);
foreach (['kind' => ['other', 1], 'start_age_secs' => [-1, 2678401, '60', 1.5, null, false],
    'end_age_secs' => [-1, 2678401, 61, '0', 0.5, false]] as $field => $values) {
    foreach ($values as $value) $badIntervals[] = array_replace($interval, [$field => $value]);
}
foreach ($badIntervals as $i => $bad) {
    $reject(array_replace($wire, ['intervals' => [$interval, $bad]]), 'invalid second interval ' . $i);
}

$opened = $received - 600;
$resolved = $received - 90;
$stamp = static fn(int $time): string => gmdate('Y-m-d\TH:i:s\Z', $time);
$device = ['os_name' => 'Windows 11', 'agent_version' => MP_RUSTDESK_INBOUND_WATCH_MIN_VERSION,
    'capabilities_json' => '["rustdesk_inbound_watch_v1"]', 'heartbeat_secs' => '60', 'rustdesk_version' => 'synthetic'];
$watch = $store($inventory + ['inbound' => array_replace($clean, ['watch_age_secs' => 600])])['inbound'];
$proves = static function (mixed $report, array $changes = [], ?int $now = null)
    use ($device, $legacy, $opened, $resolved, $received): bool {
    $agent = array_replace($device, ['rustdesk_status_json' => json_encode($legacy + ['inbound' => $report], JSON_THROW_ON_ERROR)], $changes);
    return westy_self_recovery_inbound_clear($agent, $opened, $resolved, $now ?? $received);
};
watch_check($proves($watch), 'supported Windows watch from alert opening through resolution');
foreach ([
    'Mac' => ['os_name' => 'macOS'], 'Linux' => ['os_name' => 'Linux'], 'unknown platform' => ['os_name' => ''],
    'conflicting platform' => ['platform' => 'linux'], 'missing advertisement' => ['capabilities_json' => '[]'],
    'invalid capability list' => ['capabilities_json' => '{"0":"rustdesk_inbound_watch_v1"}'],
    'old agent' => ['agent_version' => '1.30.0'], 'missing version' => ['agent_version' => ''],
    'prerelease version' => ['agent_version' => MP_RUSTDESK_INBOUND_WATCH_MIN_VERSION . '-rc1'],
    'missing cadence' => ['heartbeat_secs' => null], 'malformed cadence' => ['heartbeat_secs' => 'unknown'],
    'missing status' => ['rustdesk_status_json' => null], 'malformed status' => ['rustdesk_status_json' => '{'],
    'no inbound member' => ['rustdesk_status_json' => json_encode($legacy)],
] as $why => $changes) watch_check(!$proves($watch, $changes), $why);
foreach (array_keys($watch) as $key) watch_check(!$proves(array_diff_key($watch, [$key => true])), 'missing stored ' . $key);
watch_check(!$proves($watch + ['extra' => 1]), 'unexpected stored member');
foreach (['contract' => ['other'], 'received_at' => [$stamp($resolved - 1), $stamp($received + 1), '2030-02-31T12:00:00Z'],
    'watch_started_at' => [$stamp($opened + 1), $stamp($received - 2678401), '2030-01-31 12:00:00'],
    'truncated' => [0, 'false'], 'intervals' => [null, (object)[]]] as $field => $values) {
    foreach ($values as $value) watch_check(!$proves(array_replace($watch, [$field => $value])), 'invalid stored ' . $field);
}
watch_check($proves(array_replace($watch, ['received_at' => $stamp($resolved)])), 'receipt at resolution is sufficient');
watch_check($proves($watch, [], $received + 150) && !$proves($watch, [], $received + 151), '2.5 heartbeat freshness boundary');
watch_check($proves($watch, ['heartbeat_secs' => 1], $received + 75)
    && !$proves($watch, ['heartbeat_secs' => 1], $received + 76), 'same 30 second minimum cadence as the absence proof');

$row = static fn(string $kind, int $start, ?int $end): array => [
    'kind' => $kind, 'start_at' => $stamp($start), 'end_at' => $end === null ? null : $stamp($end),
];
$before = $row('session', $opened - 20, $opened - 1);
$after = $row('unknown', $resolved + 1, $received);
$history = array_replace($watch, ['watch_started_at' => $stamp($opened - 60)]);
$covers = static fn(array $rows, bool $truncated = false): bool =>
    $proves(array_replace($history, ['intervals' => $rows, 'truncated' => $truncated]));
watch_check($covers([$after, $before], true), 'truncated history covers opening with both intervals outside the case');
watch_check($covers([$after]) && !$covers([$after], true) && !$covers([], true), 'truncation needs an oldest retained start by opening');
foreach (['session', 'gap', 'unknown'] as $kind) {
    watch_check(!$covers([$row($kind, $opened - 1, $opened)]), $kind . ' touches opening');
    watch_check(!$covers([$row($kind, $resolved, $resolved + 1)]), $kind . ' touches resolution');
    watch_check(!$covers([$row($kind, $opened - 1, $resolved + 1)]), $kind . ' spans the case');
    watch_check(!$covers([$row($kind, $resolved + 1, null)]), 'still-open ' . $kind . ' after resolution');
}
foreach ([[$before, $after], array_fill(0, 21, $after), [$after + ['extra' => true]],
    [array_diff_key($after, ['end_at' => true])], [$row('other', $resolved + 1, $received)],
    [$row('gap', $received + 2, $received + 3)], [$row('gap', $received - 2678401, $opened - 1)],
    [$row('gap', $received, $received - 1)], [array_replace($before, ['start_at' => 'yesterday'])],
    [array_replace($after, ['end_at' => '2030-01-31 12:00:00'])], [null]] as $index => $rows) {
    watch_check(!$covers($rows), 'reject malformed stored interval list ' . $index);
}

echo "RustDesk inbound watch checks passed\n";
