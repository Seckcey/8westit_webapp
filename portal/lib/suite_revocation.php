<?php
/**
 * Signed 8 West ID authorization feed for legacy shared-cookie sessions.
 *
 * Consumers ship first: a correctly signed legacy feed (generated_at, count,
 * revoked) keeps its existing meaning. The first correctly signed feed that
 * contains either authorization field switches the consumer to the versioned
 * contract; partial, duplicate, overlapping, or otherwise malformed versioned
 * inventories fail closed and can never be mistaken for legacy absence.
 */
declare(strict_types=1);

const SUITE_REVOCATION_CACHE_VERSION = 2;
const SUITE_REVOCATION_REFRESH_SECONDS = 60;
const SUITE_REVOCATION_MAX_AGE_SECONDS = 900;
const SUITE_REVOCATION_CLOCK_SKEW_SECONDS = 60;
const SUITE_REVOCATION_MAX_ENTRIES = 100000;
const SUITE_REVOCATION_MAX_BODY_BYTES = 16777216;
const SUITE_SESSION_VERSION_COMPONENT_MAX = '18446744073709551615';
const SUITE_AUTHORIZATION_FEED_SECRET_MIN_BYTES = 32;
const SUITE_AUTHORIZATION_FEED_SECRET_MAX_BYTES = 4096;

/**
 * Purpose-specific HMAC key for the signed authorization feed.
 *
 * This is deliberately not the legacy identity-token sso_secret. RS256-only
 * consumers must retain feed verification after removing HS256 identity keys.
 */
function suite_authorization_feed_secret(array $sso): ?string
{
    $secret = $sso['authorization_feed_secret'] ?? null;
    if (! is_string($secret)
        || strlen($secret) < SUITE_AUTHORIZATION_FEED_SECRET_MIN_BYTES
        || strlen($secret) > SUITE_AUTHORIZATION_FEED_SECRET_MAX_BYTES) {
        return null;
    }

    return $secret;
}

/** The issuer's exact unsigned-BIGINT pair, retained as a string on every PHP build. */
function suite_session_version_valid(mixed $value): bool
{
    if (!is_string($value)
        || preg_match('/^([1-9][0-9]{0,19})\.([1-9][0-9]{0,19})$/D', $value, $parts) !== 1) {
        return false;
    }

    foreach ([$parts[1], $parts[2]] as $component) {
        if (strlen($component) === strlen(SUITE_SESSION_VERSION_COMPONENT_MAX)
            && strcmp($component, SUITE_SESSION_VERSION_COMPONENT_MAX) > 0) {
            return false;
        }
    }
    return true;
}

function suite_revocation_subject_valid(mixed $subject): bool
{
    return is_string($subject)
        && strlen($subject) <= 128
        && preg_match('/^t[1-9][0-9]*u[1-9][0-9]*$/D', $subject) === 1;
}

/** @param list<string> $expected */
function suite_revocation_exact_keys(array $value, array $expected): bool
{
    $actual = array_keys($value);
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    return $actual === $expected;
}

function suite_revocation_generated_at(string $value): ?int
{
    $parsed = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i:sP',
        $value,
        new DateTimeZone('UTC'),
    );
    $errors = DateTimeImmutable::getLastErrors();
    if ($parsed === false
        || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))) {
        return null;
    }
    return $parsed->getTimestamp();
}

function suite_revocation_since_valid(mixed $value, mixed $reason = null): bool
{
    if (!is_string($value)) return false;
    // Subscription metadata may be a calendar date; administrative revocations
    // still require timestamps. This never changes whether a subject is revoked.
    $format = $reason === 'subscription_lapsed' && strlen($value) === 10
        ? 'Y-m-d' : 'Y-m-d H:i:s';
    $pattern = $format === 'Y-m-d'
        ? '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D'
        : '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D';
    if (preg_match($pattern, $value) !== 1) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat(
        '!' . $format,
        $value,
        new DateTimeZone('UTC'),
    );
    $errors = DateTimeImmutable::getLastErrors();
    return $parsed !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $parsed->format($format) === $value;
}

/**
 * Validate a signed payload after its signature has been checked.
 *
 * A malformed authorization inventory deliberately remains a snapshot with
 * mode=invalid. That distinguishes a signed v2 contract failure from an old
 * feed that simply has no v2 fields yet, preventing a silent downgrade.
 *
 * @return array{generated_at:int,mode:'legacy'|'versioned'|'invalid',
 *   revoked:array<string,array{since:string,reason:string}>,
 *   authorizations:array<string,string>}|null
 */
function suite_revocation_snapshot_from_payload(mixed $payload, int $now, mixed $shape = null): ?array
{
    if (!is_array($payload)
        || array_is_list($payload)
        || ($shape !== null && (!$shape instanceof stdClass
            || !property_exists($shape, 'revoked')
            || !is_array($shape->revoked)))
        || !is_string($payload['generated_at'] ?? null)
        || !is_int($payload['count'] ?? null)
        || $payload['count'] < 0
        || !is_array($payload['revoked'] ?? null)
        || !array_is_list($payload['revoked'])
        || count($payload['revoked']) > SUITE_REVOCATION_MAX_ENTRIES
        || $payload['count'] !== count($payload['revoked'])) {
        return null;
    }

    $generatedAt = suite_revocation_generated_at($payload['generated_at']);
    if ($generatedAt === null
        || $generatedAt < $now - SUITE_REVOCATION_MAX_AGE_SECONDS
        || $generatedAt > $now + SUITE_REVOCATION_CLOCK_SKEW_SECONDS) {
        return null;
    }

    $revoked = [];
    foreach ($payload['revoked'] as $index => $entry) {
        if (($shape !== null && !(($shape->revoked[$index] ?? null) instanceof stdClass))
            || !is_array($entry)
            || array_is_list($entry)
            || !suite_revocation_exact_keys($entry, ['reason', 'since', 'sub'])
            || !suite_revocation_subject_valid($entry['sub'] ?? null)
            || !suite_revocation_since_valid($entry['since'] ?? null, $entry['reason'] ?? null)
            || !is_string($entry['reason'] ?? null)
            || !in_array($entry['reason'], [
                'account_disabled',
                'business_suspended',
                'subscription_lapsed',
            ], true)
            || array_key_exists($entry['sub'], $revoked)) {
            return null;
        }
        $revoked[$entry['sub']] = [
            'since' => $entry['since'],
            'reason' => $entry['reason'],
        ];
    }

    $hasAuthorizations = array_key_exists('authorizations', $payload);
    $hasAuthorizationCount = array_key_exists('authorization_count', $payload);
    if (!$hasAuthorizations && !$hasAuthorizationCount) {
        if (!suite_revocation_exact_keys($payload, ['count', 'generated_at', 'revoked'])) {
            return null;
        }
        return [
            'generated_at' => $generatedAt,
            'mode' => 'legacy',
            'revoked' => $revoked,
            'authorizations' => [],
        ];
    }

    $mode = 'invalid';
    $authorizations = [];
    if ($hasAuthorizations
        && $hasAuthorizationCount
        && ($shape === null || (property_exists($shape, 'authorizations')
            && is_array($shape->authorizations)))
        && suite_revocation_exact_keys(
            $payload,
            ['authorization_count', 'authorizations', 'count', 'generated_at', 'revoked'],
        )
        && is_int($payload['authorization_count'])
        && $payload['authorization_count'] >= 0
        && is_array($payload['authorizations'])
        && array_is_list($payload['authorizations'])
        && count($payload['authorizations']) <= SUITE_REVOCATION_MAX_ENTRIES
        && $payload['authorization_count'] === count($payload['authorizations'])) {
        $candidate = [];
        $valid = true;
        foreach ($payload['authorizations'] as $index => $entry) {
            if (($shape !== null && !(($shape->authorizations[$index] ?? null) instanceof stdClass))
                || !is_array($entry)
                || array_is_list($entry)
                || !suite_revocation_exact_keys($entry, ['session_version', 'sub'])
                || !suite_revocation_subject_valid($entry['sub'] ?? null)
                || !suite_session_version_valid($entry['session_version'] ?? null)
                || array_key_exists($entry['sub'], $candidate)
                || array_key_exists($entry['sub'], $revoked)) {
                $valid = false;
                break;
            }
            $candidate[$entry['sub']] = $entry['session_version'];
        }
        if ($valid) {
            $mode = 'versioned';
            $authorizations = $candidate;
        }
    }

    return [
        'generated_at' => $generatedAt,
        'mode' => $mode,
        'revoked' => $revoked,
        'authorizations' => $authorizations,
    ];
}

/**
 * @return array{status:'ok',snapshot:array{generated_at:int,mode:string,revoked:array,authorizations:array}}
 *   |array{status:'untrusted'|'signed_invalid',reason:string}
 */
function suite_revocation_verify_signed_body(
    string $body,
    string $signature,
    string $secret,
    int $now,
): array {
    if ($secret === ''
        || strlen($body) > SUITE_REVOCATION_MAX_BODY_BYTES
        || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1
        || !hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
        return ['status' => 'untrusted', 'reason' => 'signature_invalid'];
    }

    try {
        $shape = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return ['status' => 'signed_invalid', 'reason' => 'payload_invalid'];
    }
    $snapshot = suite_revocation_snapshot_from_payload($payload, $now, $shape);
    if ($snapshot === null) {
        return ['status' => 'signed_invalid', 'reason' => 'payload_invalid_or_stale'];
    }
    return ['status' => 'ok', 'snapshot' => $snapshot];
}

function suite_revocation_same_origin_url(array $sso): ?string
{
    $issuer = trim((string)($sso['issuer'] ?? 'https://id.8westit.com'));
    $url = trim((string)($sso['revocation_url'] ?? rtrim($issuer, '/') . '/suite-revocations.php'));
    $issuerParts = parse_url($issuer);
    $urlParts = parse_url($url);
    if (!is_array($issuerParts)
        || !is_array($urlParts)
        || strtolower((string)($issuerParts['scheme'] ?? '')) !== 'https'
        || strtolower((string)($urlParts['scheme'] ?? '')) !== 'https'
        || empty($issuerParts['host'])
        || empty($urlParts['host'])
        || strcasecmp((string)$issuerParts['host'], (string)$urlParts['host']) !== 0
        || (int)($issuerParts['port'] ?? 443) !== (int)($urlParts['port'] ?? 443)
        || isset($urlParts['user'])
        || isset($urlParts['pass'])
        || isset($urlParts['query'])
        || isset($urlParts['fragment'])) {
        return null;
    }
    return $url;
}

function suite_revocation_cache_path(array $sso): ?string
{
    $path = (string)($sso['revocation_cache_path']
        ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'milepost-suite-revocations-v2.json'));
    if ($path === ''
        || strlen($path) > 4096
        || str_contains($path, "\0")
        || (!str_starts_with($path, '/')
            && preg_match('/^[A-Za-z]:[\\\\\/]/D', $path) !== 1)) {
        return null;
    }
    return $path;
}

/** `compat` is the consumer-first bridge; `strict` is the durable post-cutover setting. */
function suite_revocation_session_version_mode(array $sso): ?string
{
    $mode = $sso['session_version_mode'] ?? 'compat';
    return is_string($mode) && in_array($mode, ['compat', 'strict'], true) ? $mode : null;
}

/** @return array{status:int,body:string,headers:list<string>}|null */
function suite_revocation_http_fetch(string $url): ?array
{
    if (PHP_SAPI === 'cli'
        && defined('MP_AUTH_HERMETIC_TEST')
        && MP_AUTH_HERMETIC_TEST === true) {
        $fetcher = $GLOBALS['__MP_AUTH_TEST_REVOCATION_FETCH'] ?? null;
        return is_callable($fetcher) ? $fetcher($url) : null;
    }

    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => 3,
        'ignore_errors' => true,
        'follow_location' => 0,
        'header' => "Accept: application/json\r\nConnection: close\r\n",
    ], 'ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
    ]]);
    $body = @file_get_contents($url, false, $context, 0, SUITE_REVOCATION_MAX_BODY_BYTES + 1);
    $headers = isset($http_response_header) && is_array($http_response_header)
        ? array_values(array_filter($http_response_header, 'is_string'))
        : [];
    if (!is_string($body) || strlen($body) > SUITE_REVOCATION_MAX_BODY_BYTES) return null;

    $status = 0;
    foreach ($headers as $line) {
        if (preg_match('/^HTTP\/\S+\s+([0-9]{3})(?:\s|$)/i', $line, $match) === 1) {
            $status = (int)$match[1];
        }
    }
    return ['status' => $status, 'body' => $body, 'headers' => $headers];
}

/** @param list<string> $headers */
function suite_revocation_signature_from_headers(array $headers): ?string
{
    $signatures = [];
    foreach ($headers as $line) {
        if (stripos($line, 'X-Suite-Signature:') === 0) {
            $signatures[] = trim(substr($line, strlen('X-Suite-Signature:')));
        }
    }
    return count($signatures) === 1 ? $signatures[0] : null;
}

/** @return array{fetched_at:int,body:string,signature:string}|null */
function suite_revocation_read_cache_envelope(string $path): ?array
{
    if (!is_file($path) || is_link($path)) return null;
    $encoded = @file_get_contents($path, false, null, 0, (SUITE_REVOCATION_MAX_BODY_BYTES * 2) + 8192);
    if (!is_string($encoded)) return null;
    try {
        $cached = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($cached)
        || !suite_revocation_exact_keys($cached, ['body', 'cache_version', 'fetched_at', 'signature'])
        || ($cached['cache_version'] ?? null) !== SUITE_REVOCATION_CACHE_VERSION
        || !is_int($cached['fetched_at'] ?? null)
        || $cached['fetched_at'] < 1
        || !is_string($cached['body'] ?? null)
        || !is_string($cached['signature'] ?? null)) {
        return null;
    }
    return [
        'fetched_at' => $cached['fetched_at'],
        'body' => $cached['body'],
        'signature' => $cached['signature'],
    ];
}

/**
 * @return array{fetched_at:int,body:string,signature:string,
 *   verified:array{status:'ok',snapshot:array}}|null
 */
function suite_revocation_read_cache(string $path, string $secret, int $now): ?array
{
    $cached = suite_revocation_read_cache_envelope($path);
    if ($cached === null
        || $cached['fetched_at'] > $now + SUITE_REVOCATION_CLOCK_SKEW_SECONDS) {
        return null;
    }
    $verified = suite_revocation_verify_signed_body(
        $cached['body'],
        $cached['signature'],
        $secret,
        $now,
    );
    if ($verified['status'] !== 'ok') return null;
    return [
        'fetched_at' => $cached['fetched_at'],
        'body' => $cached['body'],
        'signature' => $cached['signature'],
        'verified' => $verified,
    ];
}

/**
 * A stale signed snapshot is never authorization, but its authenticated bytes
 * may retain the one-way fact that this consumer has already observed v2.
 */
function suite_revocation_cache_saw_versioned_contract(string $path, string $secret): bool
{
    $cached = suite_revocation_read_cache_envelope($path);
    return $cached !== null
        && suite_revocation_signed_body_saw_versioned_contract(
            $cached['body'],
            $cached['signature'],
            $secret,
        );
}

/** A signed top-level v2 marker is an irreversible contract observation. */
function suite_revocation_signed_body_saw_versioned_contract(
    string $body,
    string $signature,
    string $secret,
): bool {
    if ($secret === ''
        || strlen($body) > SUITE_REVOCATION_MAX_BODY_BYTES
        || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1
        || !hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
        return false;
    }
    try {
        $shape = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return false;
    }
    return $shape instanceof stdClass
        && is_array($payload)
        && !array_is_list($payload)
        && (array_key_exists('authorizations', $payload)
            || array_key_exists('authorization_count', $payload));
}

function suite_revocation_write_cache(
    string $path,
    int $fetchedAt,
    string $body,
    string $signature,
): bool {
    if (is_link($path)) return false;
    try {
        $encoded = json_encode([
            'cache_version' => SUITE_REVOCATION_CACHE_VERSION,
            'fetched_at' => $fetchedAt,
            'body' => $body,
            'signature' => $signature,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return false;
    }

    $temp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    try {
        if (@file_put_contents($temp, $encoded, LOCK_EX) === false) return false;
        if (!@chmod($temp, 0600) || !@rename($temp, $path)) return false;
        $written = suite_revocation_read_cache_envelope($path);
        return $written !== null
            && $written['fetched_at'] === $fetchedAt
            && hash_equals($written['body'], $body)
            && hash_equals($written['signature'], $signature);
    } finally {
        @unlink($temp);
    }
}

/**
 * Obtain a verified current snapshot. Network, HTTP, or signature failure may
 * use a previously verified cache only while the signed generated_at inside
 * that body remains within 15 minutes. A signed malformed/stale response does
 * not fall back to an older legacy cache because that would silently downgrade
 * a broken versioned rollout.
 *
 * @param callable(string):(?array{status:int,body:string,headers:list<string>})|null $fetcher
 * @return array{status:'ok',snapshot:array{generated_at:int,mode:string,revoked:array,authorizations:array}}
 *   |array{status:'unavailable'|'invalid',reason:string}
 */
function suite_revocation_current(array $sso, ?callable $fetcher = null, ?int $now = null): array
{
    $now ??= time();
    $secret = suite_authorization_feed_secret($sso);
    $url = suite_revocation_same_origin_url($sso);
    $path = suite_revocation_cache_path($sso);
    $sessionVersionMode = suite_revocation_session_version_mode($sso);
    if ($secret === null || $url === null || $path === null || $sessionVersionMode === null) {
        return ['status' => 'unavailable', 'reason' => 'configuration_invalid'];
    }

    $versionedContractSeen = $sessionVersionMode === 'strict'
        || suite_revocation_cache_saw_versioned_contract($path, $secret);
    $cached = suite_revocation_read_cache($path, $secret, $now);
    $cachedMayAuthorize = $cached !== null
        && !($versionedContractSeen && $cached['verified']['snapshot']['mode'] === 'legacy');
    if ($cachedMayAuthorize
        && $cached['fetched_at'] >= $now - SUITE_REVOCATION_REFRESH_SECONDS) {
        return ['status' => 'ok', 'snapshot' => $cached['verified']['snapshot']];
    }

    $response = $fetcher !== null ? $fetcher($url) : suite_revocation_http_fetch($url);
    if (!is_array($response)
        || ($response['status'] ?? null) !== 200
        || !is_string($response['body'] ?? null)
        || !is_array($response['headers'] ?? null)) {
        if ($cachedMayAuthorize) return ['status' => 'ok', 'snapshot' => $cached['verified']['snapshot']];
        return ['status' => 'unavailable', 'reason' => 'network_or_http_failure'];
    }

    $signature = suite_revocation_signature_from_headers($response['headers']);
    if ($signature === null) {
        if ($cachedMayAuthorize) return ['status' => 'ok', 'snapshot' => $cached['verified']['snapshot']];
        return ['status' => 'unavailable', 'reason' => 'signature_missing_or_duplicate'];
    }
    $signedVersionedContract = suite_revocation_signed_body_saw_versioned_contract(
        $response['body'],
        $signature,
        $secret,
    );
    $verified = suite_revocation_verify_signed_body($response['body'], $signature, $secret, $now);
    if ($verified['status'] === 'untrusted') {
        if ($cachedMayAuthorize) return ['status' => 'ok', 'snapshot' => $cached['verified']['snapshot']];
        return ['status' => 'unavailable', 'reason' => $verified['reason']];
    }
    if ($verified['status'] !== 'ok' && !$signedVersionedContract) {
        return ['status' => 'invalid', 'reason' => $verified['reason']];
    }

    // Fetches may overlap. Serialize the final contract recheck and cache
    // replacement so a slower legacy response can never overwrite a v2
    // snapshot committed by another request while this one was in flight.
    $lockPath = $path . '.lock';
    if (is_link($lockPath) || ($lock = @fopen($lockPath, 'c+b')) === false) {
        return ['status' => 'invalid', 'reason' => 'cache_persistence_failed'];
    }
    try {
        if (!@flock($lock, LOCK_EX)) {
            return ['status' => 'invalid', 'reason' => 'cache_persistence_failed'];
        }
        @chmod($lockPath, 0600);

        $versionedContractSeenAtCommit = $sessionVersionMode === 'strict'
            || suite_revocation_cache_saw_versioned_contract($path, $secret);
        if ($verified['status'] !== 'ok') {
            if (!suite_revocation_write_cache($path, $now, $response['body'], $signature)) {
                return ['status' => 'invalid', 'reason' => 'cache_persistence_failed'];
            }
            return ['status' => 'invalid', 'reason' => $verified['reason']];
        }
        if ($versionedContractSeenAtCommit && $verified['snapshot']['mode'] === 'legacy') {
            return ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade'];
        }

        if (!suite_revocation_write_cache($path, $now, $response['body'], $signature)) {
            return ['status' => 'invalid', 'reason' => 'cache_persistence_failed'];
        }
        return ['status' => 'ok', 'snapshot' => $verified['snapshot']];
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * @return array{action:'allow'|'reauth'|'revoked',reason:string}
 */
function suite_revocation_decision(array $feed, string $subject, mixed $sessionVersion): array
{
    if (($feed['status'] ?? null) !== 'ok' || !is_array($feed['snapshot'] ?? null)) {
        return [
            'action' => 'reauth',
            'reason' => ($feed['status'] ?? null) === 'invalid'
                ? 'authorization_feed_invalid'
                : 'authorization_feed_unavailable',
        ];
    }
    $snapshot = $feed['snapshot'];
    if (($snapshot['mode'] ?? null) === 'invalid') {
        return ['action' => 'reauth', 'reason' => 'authorization_inventory_invalid'];
    }
    if (array_key_exists($subject, $snapshot['revoked'] ?? [])) {
        return ['action' => 'revoked', 'reason' => 'subject_revoked'];
    }
    if (($snapshot['mode'] ?? null) === 'legacy') {
        return ['action' => 'allow', 'reason' => 'legacy_feed'];
    }
    if (($snapshot['mode'] ?? null) !== 'versioned') {
        return ['action' => 'reauth', 'reason' => 'authorization_inventory_invalid'];
    }
    if (!suite_session_version_valid($sessionVersion)) {
        return ['action' => 'reauth', 'reason' => 'session_version_missing_or_invalid'];
    }
    $currentVersion = $snapshot['authorizations'][$subject] ?? null;
    if (!is_string($currentVersion)) {
        return ['action' => 'reauth', 'reason' => 'subject_not_authorized'];
    }
    if (!hash_equals($currentVersion, $sessionVersion)) {
        return ['action' => 'reauth', 'reason' => 'session_version_mismatch'];
    }
    return ['action' => 'allow', 'reason' => 'authorized'];
}
