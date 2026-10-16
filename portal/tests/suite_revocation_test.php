<?php
/** Signed suite authorization-feed policy and cache tests. CLI only and DB-free. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/suite_revocation.php';

$PASS = 0;
$FAIL = 0;
$SKIP = 0;
function rv_check(string $name, bool $condition): void
{
    global $PASS, $FAIL;
    if ($condition) {
        $PASS++;
        echo "  ok  $name\n";
        return;
    }
    $FAIL++;
    echo "FAIL  $name\n";
}

function rv_skip(string $name, string $reason): void
{
    global $SKIP;
    $SKIP++;
    echo " SKIP $name: $reason\n";
}

/** Observe identity, permissions and content without following a symlink. */
function rv_artifact_state(string $path): ?array
{
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if (!is_array($stat)) return null;
    $state = array_intersect_key($stat, array_flip(['dev', 'ino', 'mode', 'uid', 'gid', 'nlink', 'size']));
    $type = $stat['mode'] & 0170000;
    if ($type === 0100000) $state['sha256'] = hash_file('sha256', $path);
    if ($type === 0120000) $state['target'] = readlink($path);
    if ($type === 0040000) $state['entries'] = scandir($path);
    return $state;
}

/** @return array{status:int,body:string,headers:list<string>} */
function rv_response(array $payload, string $secret, ?string $signatureSecret = null): array
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return [
        'status' => 200,
        'body' => $body,
        'headers' => [
            'HTTP/1.1 200 OK',
            'X-Suite-Signature: ' . hash_hmac('sha256', $body, $signatureSecret ?? $secret),
        ],
    ];
}

/** @return array{status:int,body:string,headers:list<string>} */
function rv_raw_response(string $body, string $secret): array
{
    return [
        'status' => 200,
        'body' => $body,
        'headers' => [
            'HTTP/1.1 200 OK',
            'X-Suite-Signature: ' . hash_hmac('sha256', $body, $secret),
        ],
    ];
}

/** @return array<string,mixed> */
function rv_config(string $cachePath, string $secret): array
{
    return [
        'issuer' => 'https://id.8westit.com',
        'authorization_feed_secret' => $secret,
        'revocation_url' => 'https://id.8westit.com/suite-revocations.php',
        'revocation_cache_path' => $cachePath,
    ];
}

$now = 2000000000;
$generatedAt = gmdate('c', $now);
$secret = bin2hex(random_bytes(24));
$subject = 't2u9';
$otherSubject = 't2u10';
$cachePaths = [];
$newCache = static function () use (&$cachePaths): string {
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'milepost-suite-revocation-test-'
        . getmypid() . '-' . bin2hex(random_bytes(5));
    if (!mkdir($directory, 0700)) throw new RuntimeException('Private test cache unavailable');
    $path = $directory . '/snapshot.json';
    $cachePaths[] = $path;
    return $path;
};
register_shutdown_function(static function () use (&$cachePaths): void {
    foreach ($cachePaths as $path) {
        @unlink($path);
        @unlink($path . '.lock');
        foreach (glob($path . '.*.tmp') ?: [] as $temp) @unlink($temp);
        @rmdir(dirname($path));
    }
});

echo "== Canonical session version ==\n";
foreach (['1.1', '7.11', '18446744073709551615.18446744073709551615'] as $version) {
    rv_check("canonical version accepted: $version", suite_session_version_valid($version));
}
foreach (['', '1', '0.1', '1.0', '01.1', '1.01', '1.2.3',
    '18446744073709551616.1', '1.18446744073709551616', 1.1, null] as $version) {
    rv_check('non-canonical version refused: ' . var_export($version, true),
        !suite_session_version_valid($version));
}

echo "== Endpoint and cache boundaries ==\n";
rv_check('a purpose-specific authorization-feed secret is accepted',
    suite_authorization_feed_secret([
        'authorization_feed_secret' => $secret,
        'token_algorithms' => ['RS256'],
    ]) === $secret);
rv_check('the removed identity-only secret cannot silently stand in for feed authority',
    suite_authorization_feed_secret(['sso_secret' => $secret]) === null);
$identityOnlyConfig = rv_config($newCache(), $secret);
unset($identityOnlyConfig['authorization_feed_secret']);
$identityOnlyConfig['sso_secret'] = $secret;
$identityOnlyFetched = false;
rv_check('missing feed authority fails closed before any network request',
    suite_revocation_current(
        $identityOnlyConfig,
        static function (string $url) use (&$identityOnlyFetched): ?array {
            $identityOnlyFetched = true;
            return null;
        },
        $now,
    ) === ['status' => 'unavailable', 'reason' => 'configuration_invalid']
    && !$identityOnlyFetched);
$wrongFeedKeyConfig = rv_config($newCache(), str_repeat('b2', 32));
$correctlySignedResponse = rv_response([
    'generated_at' => $generatedAt,
    'count' => 0,
    'revoked' => [],
], $secret);
rv_check('a wrong configured feed key fails closed without a cache',
    suite_revocation_current(
        $wrongFeedKeyConfig,
        static fn(string $url): array => $correctlySignedResponse,
        $now,
    ) === ['status' => 'unavailable', 'reason' => 'signature_invalid']);
rv_check('the configured feed must remain on the HTTPS issuer origin',
    suite_revocation_same_origin_url([
        'issuer' => 'https://id.8westit.com',
        'revocation_url' => 'https://other.example/suite-revocations.php',
    ]) === null);
rv_check('an HTTP feed endpoint is refused',
    suite_revocation_same_origin_url([
        'issuer' => 'https://id.8westit.com',
        'revocation_url' => 'http://id.8westit.com/suite-revocations.php',
    ]) === null);
rv_check('a feed endpoint with a query string is refused',
    suite_revocation_same_origin_url([
        'issuer' => 'https://id.8westit.com',
        'revocation_url' => 'https://id.8westit.com/suite-revocations.php?next=https://other.example',
    ]) === null);
rv_check('a relative cache path is refused',
    suite_revocation_cache_path(['revocation_cache_path' => 'runtime/feed.json']) === null);
$invalidModeConfig = rv_config($newCache(), $secret);
$invalidModeConfig['session_version_mode'] = 'automatic';
$invalidModeFetched = false;
rv_check('an unknown session-version mode fails closed before any fetch',
    suite_revocation_current(
        $invalidModeConfig,
        static function (string $url) use (&$invalidModeFetched): ?array {
            $invalidModeFetched = true;
            return null;
        },
        $now,
    ) === ['status' => 'unavailable', 'reason' => 'configuration_invalid']
    && !$invalidModeFetched);

$legacyPayload = [
    'generated_at' => $generatedAt,
    'count' => 0,
    'revoked' => [],
];
$legacy = suite_revocation_snapshot_from_payload($legacyPayload, $now);
rv_check('legacy signed feed is distinguished from a versioned inventory',
    is_array($legacy) && $legacy['mode'] === 'legacy');
rv_check('legacy feed permits a pre-cutover session with no version pin',
    suite_revocation_decision(['status' => 'ok', 'snapshot' => $legacy], $subject, null)
        === ['action' => 'allow', 'reason' => 'legacy_feed']);

$revokedPayload = [
    'generated_at' => $generatedAt,
    'count' => 1,
    'revoked' => [[
        'sub' => $subject,
        'since' => '2026-08-29 00:00:00',
        'reason' => 'account_disabled',
    ]],
];
$revoked = suite_revocation_snapshot_from_payload($revokedPayload, $now);
rv_check('an actual revoked entry ends the matching suite session',
    is_array($revoked)
    && suite_revocation_decision(['status' => 'ok', 'snapshot' => $revoked], $subject, null)
        === ['action' => 'revoked', 'reason' => 'subject_revoked']);
rv_check('a revoked entry for somebody else does not revoke this subject',
    is_array($revoked)
    && suite_revocation_decision(['status' => 'ok', 'snapshot' => $revoked], $otherSubject, null)['action'] === 'allow');
foreach (['business_suspended', 'subscription_lapsed'] as $reason) {
    $knownReasonPayload = $revokedPayload;
    $knownReasonPayload['revoked'][0]['reason'] = $reason;
    rv_check("public issuer reason is accepted exactly: $reason",
        suite_revocation_snapshot_from_payload($knownReasonPayload, $now) !== null);
}
$unknownReasonPayload = $revokedPayload;
$unknownReasonPayload['revoked'][0]['reason'] = 'tenant_disabled';
rv_check('an unknown revoked reason invalidates the signed envelope',
    suite_revocation_snapshot_from_payload($unknownReasonPayload, $now) === null);
$wrongSinceShape = $revokedPayload;
$wrongSinceShape['revoked'][0]['since'] = '2026-08-29T00:00:00+00:00';
rv_check('a revoked timestamp outside the exact issuer shape is refused',
    suite_revocation_snapshot_from_payload($wrongSinceShape, $now) === null);
$impossibleSince = $revokedPayload;
$impossibleSince['revoked'][0]['since'] = '2026-02-31 00:00:00';
rv_check('an impossible revoked timestamp is refused instead of normalized',
    suite_revocation_snapshot_from_payload($impossibleSince, $now) === null);

$versionedPayload = [
    ...$legacyPayload,
    'authorization_count' => 2,
    'authorizations' => [
        ['sub' => $subject, 'session_version' => '7.11'],
        ['sub' => $otherSubject, 'session_version' => '3.4'],
    ],
];

// Regression: an unrelated subscription's date-only metadata must not lock out
// an authorized subject, and the expired subject must remain revoked.
$datePayload = $versionedPayload;
$datePayload['count'] = 1;
$datePayload['revoked'] = [['sub' => 't90u90', 'since' => '2024-02-29', 'reason' => 'subscription_lapsed']];
$dateBody = json_encode($datePayload, JSON_THROW_ON_ERROR);
$dateVerified = suite_revocation_verify_signed_body(
    $dateBody, hash_hmac('sha256', $dateBody, $secret), $secret, $now,
);
rv_check('signed date-only subscription metadata is accepted', $dateVerified['status'] === 'ok');
$dateSnapshot = $dateVerified['snapshot'] ?? [];
rv_check('unrelated expired subscription preserves authorized access', ($dateVerified['status'] === 'ok') && suite_revocation_decision(['status' => 'ok', 'snapshot' => $dateSnapshot], $subject, '7.11')['action'] === 'allow');
rv_check('date-only subscription subject remains revoked', ($dateVerified['status'] === 'ok') && suite_revocation_decision(['status' => 'ok', 'snapshot' => $dateSnapshot], 't90u90', '1.1')['action'] === 'revoked');
rv_check('date-only feed still requires the exact session version', ($dateVerified['status'] === 'ok') && suite_revocation_decision(['status' => 'ok', 'snapshot' => $dateSnapshot], $subject, '99.99')['action'] === 'reauth');
rv_check('date-only feed still rejects a forged signature', suite_revocation_verify_signed_body($dateBody, str_repeat('0', 64), $secret, $now)['status'] !== 'ok');
foreach ([
    ['2026-09-24', 'account_disabled'],
    ['2026-09-24', 'business_suspended'],
    ['2026-09-24', 'unknown_reason'],
    ['2026-02-29', 'subscription_lapsed'],
    ['2026-13-01', 'subscription_lapsed'],
    ['2026-9-24', 'subscription_lapsed'],
    ['2026-09-24T00:00:00Z', 'subscription_lapsed'],
    ["2026-09-24\n", 'subscription_lapsed'],
    ["2026-09-24\0", 'subscription_lapsed'],
    ['2026-09-24 24:00:00', 'subscription_lapsed'],
    [null, 'subscription_lapsed'],
    [[], 'subscription_lapsed'],
] as [$badDate, $dateReason]) {
    $badDatePayload = $datePayload;
    $badDatePayload['revoked'][0]['since'] = $badDate;
    $badDatePayload['revoked'][0]['reason'] = $dateReason;
    $badDateSnapshot = suite_revocation_snapshot_from_payload($badDatePayload, $now);
    rv_check('invalid or administrative date-only metadata fails closed', $badDateSnapshot === null || $badDateSnapshot['mode'] === 'invalid');
}

$versioned = suite_revocation_snapshot_from_payload($versionedPayload, $now);
rv_check('complete v2 inventory is accepted', is_array($versioned) && $versioned['mode'] === 'versioned');
rv_check('exact subject and exact pinned version remain authorized',
    suite_revocation_decision(['status' => 'ok', 'snapshot' => $versioned], $subject, '7.11')
        === ['action' => 'allow', 'reason' => 'authorized']);
rv_check('a changed authorization version retires the existing local session',
    suite_revocation_decision(['status' => 'ok', 'snapshot' => $versioned], $subject, '7.10')
        === ['action' => 'reauth', 'reason' => 'session_version_mismatch']);
rv_check('v2 retires a pre-cutover session that has no version pin',
    suite_revocation_decision(['status' => 'ok', 'snapshot' => $versioned], $subject, null)
        === ['action' => 'reauth', 'reason' => 'session_version_missing_or_invalid']);
rv_check('v2 refuses a subject omitted from the authoritative inventory',
    suite_revocation_decision(['status' => 'ok', 'snapshot' => $versioned], 't2u99', '7.11')
        === ['action' => 'reauth', 'reason' => 'subject_not_authorized']);

echo "== Malformed v2 cannot downgrade to legacy ==\n";
$partialAuthorizations = [
    ...$legacyPayload,
    'authorizations' => [['sub' => $subject, 'session_version' => '7.11']],
];
$partialCount = [
    ...$legacyPayload,
    'authorization_count' => 1,
];
$duplicate = [
    ...$legacyPayload,
    'authorization_count' => 2,
    'authorizations' => [
        ['sub' => $subject, 'session_version' => '7.11'],
        ['sub' => $subject, 'session_version' => '7.11'],
    ],
];
$overlap = [
    ...$revokedPayload,
    'authorization_count' => 1,
    'authorizations' => [['sub' => $subject, 'session_version' => '7.11']],
];
$countMismatch = [
    ...$legacyPayload,
    'authorization_count' => 2,
    'authorizations' => [['sub' => $subject, 'session_version' => '7.11']],
];
foreach ([
    'authorizations without count' => $partialAuthorizations,
    'count without authorizations' => $partialCount,
    'duplicate authorization subject' => $duplicate,
    'revoked and authorized overlap' => $overlap,
    'authorization count mismatch' => $countMismatch,
] as $name => $payload) {
    $snapshot = suite_revocation_snapshot_from_payload($payload, $now);
    rv_check("$name is a signed-invalid v2 inventory, not legacy",
        is_array($snapshot) && $snapshot['mode'] === 'invalid');
    rv_check("$name fails closed",
        is_array($snapshot)
        && suite_revocation_decision(['status' => 'ok', 'snapshot' => $snapshot], $subject, '7.11')
            === ['action' => 'reauth', 'reason' => 'authorization_inventory_invalid']);
}

$duplicateRevoked = $revokedPayload;
$duplicateRevoked['count'] = 2;
$duplicateRevoked['revoked'][] = $duplicateRevoked['revoked'][0];
rv_check('duplicate revoked subjects invalidate the whole signed payload',
    suite_revocation_snapshot_from_payload($duplicateRevoked, $now) === null);
$extraLegacy = [...$legacyPayload, 'unexpected' => true];
rv_check('unknown legacy top-level fields cannot smuggle an incomplete contract',
    suite_revocation_snapshot_from_payload($extraLegacy, $now) === null);

echo "== Signed JSON container shapes ==\n";
foreach ([(object)[], (object)['0' => (object)[
    'sub' => $otherSubject,
    'since' => '2026-08-29 00:00:00',
    'reason' => 'account_disabled',
]]] as $index => $revokedObject) {
    $body = json_encode((object)[
        'generated_at' => $generatedAt,
        'count' => $index,
        'revoked' => $revokedObject,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $verifiedShape = suite_revocation_verify_signed_body(
        $body,
        hash_hmac('sha256', $body, $secret),
        $secret,
        $now,
    );
    rv_check('a signed revoked object cannot masquerade as the feed list: shape ' . $index,
        $verifiedShape === ['status' => 'signed_invalid', 'reason' => 'payload_invalid_or_stale']);
}

$authorizationObjectBodies = [];
foreach ([(object)[], (object)['0' => (object)[
    'sub' => $subject,
    'session_version' => '7.11',
]]] as $index => $authorizationObject) {
    $body = json_encode((object)[
        'generated_at' => $generatedAt,
        'count' => 0,
        'revoked' => [],
        'authorization_count' => $index,
        'authorizations' => $authorizationObject,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $authorizationObjectBodies[] = $body;
    $verifiedShape = suite_revocation_verify_signed_body(
        $body,
        hash_hmac('sha256', $body, $secret),
        $secret,
        $now,
    );
    rv_check('a signed authorization object remains a fail-closed v2 inventory: shape ' . $index,
        $verifiedShape['status'] === 'ok'
        && $verifiedShape['snapshot']['mode'] === 'invalid'
        && suite_revocation_decision($verifiedShape, $subject, '7.11')['action'] === 'reauth');
}

$shapeLatchCache = $newCache();
$shapeLatchConfig = rv_config($shapeLatchCache, $secret);
$authorizationObjectResponse = rv_raw_response($authorizationObjectBodies[1], $secret);
$shapeInvalidFirst = suite_revocation_current(
    $shapeLatchConfig,
    static fn(string $url): array => $authorizationObjectResponse,
    $now,
);
$shapeLegacyRollback = suite_revocation_current(
    $shapeLatchConfig,
    static fn(string $url): array => rv_response($legacyPayload, $secret),
    $now + SUITE_REVOCATION_REFRESH_SECONDS + 1,
);
rv_check('a signed malformed v2 container latches the contract and blocks a later legacy downgrade',
    $shapeInvalidFirst['status'] === 'ok'
    && $shapeInvalidFirst['snapshot']['mode'] === 'invalid'
    && suite_revocation_cache_saw_versioned_contract($shapeLatchCache, $secret)
    && $shapeLegacyRollback === ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade']);

$revokedObjectV2Body = json_encode((object)[
    'generated_at' => $generatedAt,
    'count' => 0,
    'revoked' => (object)[],
    'authorization_count' => 1,
    'authorizations' => [(object)[
        'sub' => $subject,
        'session_version' => '7.11',
    ]],
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$revokedObjectLatchCache = $newCache();
$revokedObjectLatchConfig = rv_config($revokedObjectLatchCache, $secret);
$revokedObjectInvalid = suite_revocation_current(
    $revokedObjectLatchConfig,
    static fn(string $url): array => rv_raw_response($revokedObjectV2Body, $secret),
    $now,
);
$revokedObjectLegacyRollback = suite_revocation_current(
    $revokedObjectLatchConfig,
    static fn(string $url): array => rv_response($legacyPayload, $secret),
    $now + SUITE_REVOCATION_REFRESH_SECONDS + 1,
);
rv_check('a signed v2 feed with a malformed revoked container also latches before refusing legacy',
    $revokedObjectInvalid === ['status' => 'invalid', 'reason' => 'payload_invalid_or_stale']
    && suite_revocation_cache_saw_versioned_contract($revokedObjectLatchCache, $secret)
    && $revokedObjectLegacyRollback === ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade']);

$blockedCacheParent = tempnam(sys_get_temp_dir(), 'milepost-revocation-blocked-');
if ($blockedCacheParent === false) {
    throw new RuntimeException('Could not create blocked-cache test fixture.');
}
$blockedCachePath = $blockedCacheParent . DIRECTORY_SEPARATOR . 'snapshot.json';
$blockedCacheConfig = rv_config($blockedCachePath, $secret);
$blockedMalformedV2 = suite_revocation_current(
    $blockedCacheConfig,
    static fn(string $url): array => rv_raw_response($revokedObjectV2Body, $secret),
    $now,
);
$blockedLegacyRollback = suite_revocation_current(
    $blockedCacheConfig,
    static fn(string $url): array => rv_response($legacyPayload, $secret),
    $now + SUITE_REVOCATION_REFRESH_SECONDS + 1,
);
rv_check('an unwritable cache fails closed for malformed v2 and the later legacy response',
    $blockedMalformedV2 === ['status' => 'invalid', 'reason' => 'cache_persistence_failed']
    && $blockedLegacyRollback === ['status' => 'invalid', 'reason' => 'cache_persistence_failed']);
@unlink($blockedCacheParent);

echo "== Lock trust before any persistence ==\n";
$lockResponse = rv_response($versionedPayload, $secret);
$rejectUnsafeLock = static function (string $name, string $path, array $watchedPaths) use ($secret, $now, $lockResponse): void {
    $before = array_map('rv_artifact_state', $watchedPaths);
    $fetched = 0;
    $result = suite_revocation_current(
        rv_config($path, $secret),
        static function (string $url) use (&$fetched, $lockResponse): array {
            $fetched++;
            return $lockResponse;
        },
        $now,
    );
    rv_check($name . ': valid signed fetch cannot authorize unsafe persistence',
        $fetched === 1 && $result === ['status' => 'invalid', 'reason' => 'cache_persistence_failed']);
    rv_check($name . ': target contents, inode, ownership, permissions and directory entries unchanged',
        array_map('rv_artifact_state', $watchedPaths) === $before);
    clearstatcache(true, $path);
    rv_check($name . ': no cache artifact created', @lstat($path) === false);
};
$seedLock = static function (string $path, int $mode = 0600): void {
    $sentinel = 'lock-target-must-not-change';
    if (file_put_contents($path, $sentinel) !== strlen($sentinel) || !chmod($path, $mode)) {
        throw new RuntimeException('Could not seed lock boundary fixture');
    }
};
foreach ([0755, 0770, 0777] as $mode) {
    $unsafeRootCache = $newCache();
    if (!chmod(dirname($unsafeRootCache), $mode)) throw new RuntimeException('Could not set unsafe root mode');
    $rejectUnsafeLock('unsafe cache root ' . decoct($mode), $unsafeRootCache, [dirname($unsafeRootCache)]);
}
$unsafeModeCache = $newCache();
$seedLock($unsafeModeCache . '.lock', 0644);
$rejectUnsafeLock('unsafe lock mode', $unsafeModeCache, [dirname($unsafeModeCache), $unsafeModeCache . '.lock']);

foreach (['symlink', 'link'] as $linkFunction) {
    if (!function_exists($linkFunction)) {
        for ($check = 0; $check < 3; $check++) rv_skip($linkFunction . ' lock check ' . ($check + 1), 'filesystem link facility unavailable');
        continue;
    }
    $linkedCache = $newCache();
    $outsideTarget = $newCache();
    $seedLock($outsideTarget);
    if (!$linkFunction($outsideTarget, $linkedCache . '.lock')) {
        throw new RuntimeException('Could not create ' . $linkFunction . ' fixture');
    }
    $rejectUnsafeLock($linkFunction . ' lock', $linkedCache, [
        dirname($linkedCache), $linkedCache . '.lock', dirname($outsideTarget), $outsideTarget,
    ]);
}

if (function_exists('posix_geteuid') && posix_geteuid() === 0 && function_exists('chown')) {
    $unownedCache = $newCache();
    $seedLock($unownedCache . '.lock');
    if (!chown($unownedCache . '.lock', 65534)) throw new RuntimeException('Could not seed another UID lock');
    $rejectUnsafeLock('another UID lock', $unownedCache, [dirname($unownedCache), $unownedCache . '.lock']);
} else {
    for ($check = 0; $check < 3; $check++) rv_skip('another UID lock check ' . ($check + 1), 'requires root and POSIX ownership facilities');
}

$ownedLockCache = $newCache();
$seedLock($ownedLockCache . '.lock');
$ownedLockBefore = rv_artifact_state($ownedLockCache . '.lock');
$ownedLockConfig = rv_config($ownedLockCache, $secret);
$ownedLockResult = suite_revocation_current($ownedLockConfig, static fn(string $url): array => $lockResponse, $now);
rv_check('an existing owned 0600 lock permits a valid signed fetch and retains its identity and contents',
    $ownedLockResult['status'] === 'ok' && $ownedLockResult['snapshot']['mode'] === 'versioned'
    && suite_revocation_cache_saw_versioned_contract($ownedLockCache, $secret)
    && rv_artifact_state($ownedLockCache . '.lock') === $ownedLockBefore);
$ownedLockRollback = suite_revocation_current(
    $ownedLockConfig,
    static fn(string $url): array => rv_response($legacyPayload, $secret),
    $now + SUITE_REVOCATION_REFRESH_SECONDS + 1,
);
rv_check('the validated owned lock preserves the one-way v2 latch',
    $ownedLockRollback === ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade']
    && suite_revocation_cache_saw_versioned_contract($ownedLockCache, $secret)
    && rv_artifact_state($ownedLockCache . '.lock') === $ownedLockBefore);

echo "== Signed cache availability boundary ==\n";
$cache = $newCache();
$config = rv_config($cache, $secret);
$freshLegacyResponse = rv_response($legacyPayload, $secret);
$fresh = suite_revocation_current($config, static fn(string $url): array => $freshLegacyResponse, $now);
rv_check('a fresh correctly signed response is accepted and cached',
    $fresh['status'] === 'ok' && $fresh['snapshot']['mode'] === 'legacy' && is_file($cache));
$cacheBytes = (string)file_get_contents($cache);
rv_check('the cache retains signed bytes but never the HMAC secret',
    str_contains($cacheBytes, 'X-Suite-Signature') === false
    && !str_contains($cacheBytes, $secret));

$networkDown = static fn(string $url): ?array => null;
$cachedNetworkFallback = suite_revocation_current($config, $networkDown, $now + 61);
rv_check('network failure may use the previously verified snapshot inside its signed 15-minute age',
    $cachedNetworkFallback['status'] === 'ok'
    && $cachedNetworkFallback['snapshot']['mode'] === 'legacy');

$badSignatureResponse = rv_response($legacyPayload, $secret, 'wrong-key');
$cachedSignatureFallback = suite_revocation_current(
    $config,
    static fn(string $url): array => $badSignatureResponse,
    $now + 120,
);
rv_check('signature failure may use the previously verified snapshot only while it is still current',
    $cachedSignatureFallback['status'] === 'ok'
    && $cachedSignatureFallback['snapshot']['mode'] === 'legacy');

$expiredFallback = suite_revocation_current(
    $config,
    static fn(string $url): array => $badSignatureResponse,
    $now + SUITE_REVOCATION_MAX_AGE_SECONDS + 1,
);
rv_check('network/signature failure fails closed once signed generated_at is older than 15 minutes',
    $expiredFallback === ['status' => 'unavailable', 'reason' => 'signature_invalid']);

$duplicateHeaders = $freshLegacyResponse;
$duplicateHeaders['headers'][] = $duplicateHeaders['headers'][1];
$noCacheConfig = rv_config($newCache(), $secret);
rv_check('duplicate signature headers are untrusted and fail closed without a current cache',
    suite_revocation_current($noCacheConfig, static fn(string $url): array => $duplicateHeaders, $now)
        === ['status' => 'unavailable', 'reason' => 'signature_missing_or_duplicate']);

echo "== A signed v2 failure never falls back to legacy ==\n";
$legacyCache = $newCache();
$legacyCacheConfig = rv_config($legacyCache, $secret);
suite_revocation_current(
    $legacyCacheConfig,
    static fn(string $url): array => $freshLegacyResponse,
    $now,
);
$partialResponse = rv_response($partialAuthorizations, $secret);
$partialResult = suite_revocation_current(
    $legacyCacheConfig,
    static fn(string $url): array => $partialResponse,
    $now + 61,
);
rv_check('signed partial v2 replaces compatibility mode with a fail-closed invalid inventory',
    $partialResult['status'] === 'ok'
    && $partialResult['snapshot']['mode'] === 'invalid'
    && suite_revocation_decision($partialResult, $subject, '7.11')['action'] === 'reauth');

$stalePayload = [...$legacyPayload, 'generated_at' => gmdate('c', $now - 901)];
$staleResponse = rv_response($stalePayload, $secret);
$staleCacheConfig = rv_config($newCache(), $secret);
suite_revocation_current(
    $staleCacheConfig,
    static fn(string $url): array => $freshLegacyResponse,
    $now,
);
$staleResult = suite_revocation_current(
    $staleCacheConfig,
    static fn(string $url): array => $staleResponse,
    $now + 61,
);
rv_check('a signed stale response is invalid and cannot revive the prior compatibility cache',
    $staleResult === ['status' => 'invalid', 'reason' => 'payload_invalid_or_stale']);

$tamperCache = $newCache();
$tamperConfig = rv_config($tamperCache, $secret);
suite_revocation_current($tamperConfig, static fn(string $url): array => $freshLegacyResponse, $now);
$tampered = json_decode((string)file_get_contents($tamperCache), true, 8, JSON_THROW_ON_ERROR);
$tampered['body'] = str_replace('"revoked":[]', '"revoked":[{}]', $tampered['body']);
file_put_contents($tamperCache, json_encode($tampered, JSON_THROW_ON_ERROR));
rv_check('a tampered cache is never accepted as a signed snapshot',
    suite_revocation_current($tamperConfig, $networkDown, $now + 61)
        === ['status' => 'unavailable', 'reason' => 'network_or_http_failure']);

echo "== One-way versioned cutover ==\n";
$latchCache = $newCache();
$latchConfig = rv_config($latchCache, $secret);
$freshVersionedResponse = rv_response($versionedPayload, $secret);
$versionedFirst = suite_revocation_current(
    $latchConfig,
    static fn(string $url): array => $freshVersionedResponse,
    $now,
);
$legacyRollback = suite_revocation_current(
    $latchConfig,
    static fn(string $url): array => $freshLegacyResponse,
    $now + SUITE_REVOCATION_REFRESH_SECONDS + 1,
);
rv_check('compat mode latches after v2 and rejects a later correctly signed legacy rollback',
    $versionedFirst['status'] === 'ok'
    && $versionedFirst['snapshot']['mode'] === 'versioned'
    && $legacyRollback === ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade']);

$racingCache = $newCache();
$racingConfig = rv_config($racingCache, $secret);
$innerVersioned = null;
$outerLegacy = suite_revocation_current(
    $racingConfig,
    static function (string $url) use (
        &$innerVersioned,
        $racingConfig,
        $freshVersionedResponse,
        $freshLegacyResponse,
        $now,
    ): array {
        $innerVersioned = suite_revocation_current(
            $racingConfig,
            static fn(string $innerUrl): array => $freshVersionedResponse,
            $now,
        );
        return $freshLegacyResponse;
    },
    $now,
);
rv_check('an in-flight legacy response cannot overwrite a concurrently committed v2 snapshot',
    is_array($innerVersioned)
    && $innerVersioned['status'] === 'ok'
    && $innerVersioned['snapshot']['mode'] === 'versioned'
    && $outerLegacy === ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade']
    && suite_revocation_cache_saw_versioned_contract($racingCache, $secret));
$afterRollbackFailure = suite_revocation_current($latchConfig, $networkDown, $now + 62);
rv_check('a refused legacy rollback cannot overwrite the signed v2 cache',
    $afterRollbackFailure['status'] === 'ok'
    && $afterRollbackFailure['snapshot']['mode'] === 'versioned');

$strictCache = $newCache();
$strictConfig = rv_config($strictCache, $secret);
suite_revocation_current(
    $strictConfig,
    static fn(string $url): array => $freshVersionedResponse,
    $now,
);
@unlink($strictCache); // Simulate an ephemeral cache loss or replacement host.
$strictConfig['session_version_mode'] = 'strict';
$strictAfterCacheLoss = suite_revocation_current(
    $strictConfig,
    static fn(string $url): array => $freshLegacyResponse,
    $now + 61,
);
rv_check('strict mode refuses legacy after cache loss or reboot',
    $strictAfterCacheLoss === ['status' => 'invalid', 'reason' => 'authorization_contract_downgrade']
    && !is_file($strictCache));

echo "\n";
if ($FAIL > 0) {
    echo "SUITE REVOCATION TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n";
    exit(1);
}
echo "SUITE REVOCATION TESTS PASSED: $PASS passed, $FAIL failed, $SKIP explicitly skipped.\n";
