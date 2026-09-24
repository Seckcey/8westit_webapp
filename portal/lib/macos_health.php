<?php
/**
 * Closed, bounded normalizer for the read-only macOS host-health inventory extension.
 *
 * This file is deliberately standalone so inventory.php can require it without a circular include.
 * Endpoint input is authenticated but untrusted: raw strings and unknown fields never survive.
 */
declare(strict_types=1);

const MP_MACOS_HEALTH_SCHEMA = 'milepost.macos_health.v1';
const MP_MACOS_HEALTH_MAX_UPTIME_SECONDS = 3_155_760_000; // 100 years.
const MP_MACOS_HEALTH_MAX_LOAD = 1_000_000;
const MP_MACOS_HEALTH_MAX_MEMORY_BYTES = 1_152_921_504_606_846_976; // 1 EiB.
const MP_MACOS_HEALTH_MAX_STATUS_CODES = 16;

/** @return array<int,string> */
function mp_macos_health_status_codes(): array
{
    return [
        'uptime_unavailable',
        'load_unavailable',
        'memory_total_unavailable',
        'memory_available_unavailable',
        'memory_available_estimated',
        'filevault_unknown',
        'sip_unknown',
        'application_firewall_unknown',
        'collection_truncated',
        'collection_timeout',
    ];
}

function mp_macos_health_is_map(mixed $value): bool
{
    // json_decode('{}', true) is []; accept that representation as an empty object.
    return is_array($value) && ($value === [] || !array_is_list($value));
}

function mp_macos_health_nullable_int(mixed $value, int $minimum, int $maximum, string $field): ?int
{
    if ($value === null) return null;
    if (!is_int($value) || $value < $minimum || $value > $maximum) {
        throw new InvalidArgumentException("inventory macos_health $field is invalid");
    }
    return $value;
}

/** @return int|float|null */
function mp_macos_health_nullable_float(mixed $value, float $minimum, float $maximum, string $field): int|float|null
{
    if ($value === null) return null;
    if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value)
        || (float)$value < $minimum || (float)$value > $maximum) {
        throw new InvalidArgumentException("inventory macos_health $field is invalid");
    }
    return $value;
}

function mp_macos_health_nullable_bool(mixed $value, string $field): ?bool
{
    if ($value === null) return null;
    if (!is_bool($value)) {
        throw new InvalidArgumentException("inventory macos_health $field is invalid");
    }
    return $value;
}

/**
 * Normalize one macos_health value into the exact v1 storage shape.
 *
 * Missing observations become null. Unknown root fields, raw command strings, and unknown status
 * strings are discarded. Known fields reject coercion so strings such as "false" or "123" cannot
 * become trusted posture or resource facts.
 *
 * @return array<string,mixed>
 */
function mp_macos_health_normalize(mixed $value): array
{
    if (!mp_macos_health_is_map($value)) {
        throw new InvalidArgumentException('inventory macos_health must be an object');
    }
    if (($value['schema'] ?? null) !== MP_MACOS_HEALTH_SCHEMA) {
        throw new InvalidArgumentException('inventory macos_health schema is unsupported');
    }

    $uptime = mp_macos_health_nullable_int(
        $value['uptime_seconds'] ?? null,
        0,
        MP_MACOS_HEALTH_MAX_UPTIME_SECONDS,
        'uptime_seconds'
    );
    $loads = [];
    foreach (['load_1m', 'load_5m', 'load_15m'] as $field) {
        $loads[$field] = mp_macos_health_nullable_float(
            $value[$field] ?? null,
            0,
            MP_MACOS_HEALTH_MAX_LOAD,
            $field
        );
    }
    $total = mp_macos_health_nullable_int(
        $value['memory_total_bytes'] ?? null,
        1,
        MP_MACOS_HEALTH_MAX_MEMORY_BYTES,
        'memory_total_bytes'
    );
    $available = mp_macos_health_nullable_int(
        $value['memory_available_bytes'] ?? null,
        0,
        MP_MACOS_HEALTH_MAX_MEMORY_BYTES,
        'memory_available_bytes'
    );
    if ($total !== null && $available !== null && $available > $total) {
        throw new InvalidArgumentException('inventory macos_health memory availability is invalid');
    }

    $statusRaw = $value['collection_status'] ?? [];
    if (!is_array($statusRaw) || !array_is_list($statusRaw)
        || count($statusRaw) > MP_MACOS_HEALTH_MAX_STATUS_CODES) {
        throw new InvalidArgumentException('inventory macos_health collection_status must be a bounded list');
    }
    $allowed = mp_macos_health_status_codes();
    $status = [];
    foreach ($statusRaw as $code) {
        // Unknown/raw values are untrusted labels, so discard them rather than persisting them.
        if (is_string($code) && in_array($code, $allowed, true) && !in_array($code, $status, true)) {
            $status[] = $code;
        }
    }

    // v1 available memory is always the documented vm_stat estimate. Derive this presentation fact
    // server-side so a buggy or hostile endpoint cannot make the UI present the estimate as exact.
    $status = array_values(array_filter(
        $status,
        static fn(string $code): bool => $code !== 'memory_available_estimated'
    ));
    if ($available !== null) {
        $estimateIndex = array_search('memory_available_unavailable', $status, true);
        if ($estimateIndex !== false) unset($status[$estimateIndex]);
        $status[] = 'memory_available_estimated';
        $status = array_values($status);
    }

    return [
        'schema' => MP_MACOS_HEALTH_SCHEMA,
        'uptime_seconds' => $uptime,
        'load_1m' => $loads['load_1m'],
        'load_5m' => $loads['load_5m'],
        'load_15m' => $loads['load_15m'],
        'memory_total_bytes' => $total,
        'memory_available_bytes' => $available,
        'filevault_enabled' => mp_macos_health_nullable_bool(
            $value['filevault_enabled'] ?? null,
            'filevault_enabled'
        ),
        'sip_enabled' => mp_macos_health_nullable_bool($value['sip_enabled'] ?? null, 'sip_enabled'),
        'application_firewall_enabled' => mp_macos_health_nullable_bool(
            $value['application_firewall_enabled'] ?? null,
            'application_firewall_enabled'
        ),
        'collection_status' => $status,
    ];
}
