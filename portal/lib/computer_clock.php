<?php
declare(strict_types=1);

/** Optional endpoint evidence, never a browser/account preference or execution deadline. */
const MP_COMPUTER_CLOCK_MAX_AGE = 8 * 3600;

function mp_computer_clock_timestamp(mixed $value): ?int
{
    if (!is_string($value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value ? $date->getTimestamp() : null;
}

/** Malformed optional clock data degrades independently; it must not break hardware inventory. */
function mp_computer_clock_normalize(mixed $value): ?array
{
    if (!is_array($value) || ($value['schema'] ?? null) !== 'milepost.computer_clock.v1'
        || !in_array($value['timezone_kind'] ?? null, ['windows', 'iana'], true)
        || !is_string($value['timezone_id'] ?? null) || strlen($value['timezone_id']) > 128
        || preg_match('/\A[A-Za-z0-9_+() .\/-]{1,128}\z/D', $value['timezone_id']) !== 1
        || !is_int($value['utc_offset_seconds'] ?? null) || abs($value['utc_offset_seconds']) > 50400
        || !is_bool($value['supports_dst'] ?? null)
        || mp_computer_clock_timestamp($value['observed_at'] ?? null) === null) return null;
    return array_intersect_key($value, array_flip(['schema', 'timezone_kind', 'timezone_id',
        'utc_offset_seconds', 'supports_dst', 'observed_at']));
}

/** A Windows ID is translated only using the pinned Unicode CLDR global mapping. */
function mp_computer_clock_zone(array $clock): ?string
{
    $id = $clock['timezone_id'];
    if ($clock['timezone_kind'] === 'windows') {
        static $map;
        $map ??= json_decode((string)file_get_contents(__DIR__.'/../resources/windows-timezones.json'), true);
        $id = $map['zones'][$id] ?? null;
    }
    if (!is_string($id) || !in_array($id, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) return null;
    $zone = new DateTimeZone($id);
    $observed = mp_computer_clock_timestamp($clock['observed_at']);
    if ($zone->getOffset(new DateTimeImmutable('@'.$observed)) !== $clock['utc_offset_seconds']) return null;
    if (!$clock['supports_dst']) {
        // Disabled Windows automatic DST/custom fixed zones must not inherit DST from CLDR.
        $year = (int)gmdate('Y', $observed);
        $transitions = $zone->getTransitions(gmmktime(0,0,0,1,1,$year), gmmktime(0,0,0,1,1,$year+1));
        if (count(array_unique(array_column($transitions ?: [], 'offset'))) > 1) return null;
    }
    return $id;
}

/** The last inventory's zone describes that computer, not a live clock measurement. */
function mp_computer_clock_projection(mixed $value, mixed $receivedAt, int $now): ?array
{
    $clock = mp_computer_clock_normalize($value);
    $received = is_string($receivedAt)
        ? mp_computer_clock_timestamp(str_replace(' ', 'T', $receivedAt).'Z') : null;
    if ($clock === null || $received === null || $received > $now + 30
        || $now - $received > MP_COMPUTER_CLOCK_MAX_AGE) return null;
    $observed = mp_computer_clock_timestamp($clock['observed_at']);
    // Do not silently treat a badly skewed computer clock as authoritative current time.
    if (abs($observed - $received) > 300) return null;
    $zone = mp_computer_clock_zone($clock);
    if ($zone === null) return null;
    return ['schema'=>'milepost.computer_time.v1', 'timezone'=>$zone,
        'reported_timezone'=>$clock['timezone_id'], 'observed_at'=>$clock['observed_at'],
        'received_at'=>gmdate('Y-m-d\TH:i:s\Z', $received),
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z', $received + MP_COMPUTER_CLOCK_MAX_AGE),
        'server_now'=>gmdate('Y-m-d\TH:i:s\Z', $now), 'source'=>'agent_inventory'];
}
