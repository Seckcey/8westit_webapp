<?php
/**
 * Dark, server-side review-intent tokens for Script Community mutations.
 *
 * This module has no request, authentication, database, audit, route, or execution dependency. A future
 * controller supplies the already authenticated tenant/user and keeps the returned opaque value in a POST.
 * All mutation identifiers and revision evidence remain in the bounded server-side session array.
 */
declare(strict_types=1);

require_once __DIR__ . '/script_community.php';

const MP_COMMUNITY_REVIEW_TOKEN_BYTES = 32;
const MP_COMMUNITY_REVIEW_TOKEN_TTL = 900;
const MP_COMMUNITY_REVIEW_TOKEN_CAP = 100;
const MP_COMMUNITY_REVIEW_TOKEN_STORE = 'mp_community_review_tokens';
const MP_COMMUNITY_REVIEW_TOKEN_PURPOSE = 'script_community_review_intent';
const MP_COMMUNITY_REVIEW_TOKEN_VERSION = 1;

/** Exact evidence retained for each consciously reviewed action. */
function mp_community_review_token_schemas(): array
{
    return [
        'publish' => [
            'source_script_id' => 'int_id',
            'source_fingerprint' => 'sha256',
        ],
        'withdraw' => [
            'publication_id' => 'bigint_id',
            'catalog_revision' => 'sha256',
        ],
        'import' => [
            'publication_id' => 'bigint_id',
            'catalog_revision' => 'sha256',
        ],
        'upgrade' => [
            'local_script_id' => 'int_id',
            'publication_id' => 'bigint_id',
            'local_fingerprint' => 'sha256',
            'catalog_revision' => 'sha256',
        ],
    ];
}

/** One finite outward refusal; no submitted or stored material is reflected. */
function mp_community_review_token_refusal(): array
{
    return [
        'ok' => false,
        'reason' => 'review_required',
        'error' => 'Reload and review the current material before trying again.',
    ];
}

/** Require an exact associative-key set, independent of caller insertion order. */
function mp_community_review_token_exact_keys(array $value, array $expected): bool
{
    $actual = array_keys($value);
    foreach ($actual as $key) {
        if (!is_string($key)) return false;
    }
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    return $actual === $expected;
}

/** Normalize one action's exact identifier/digest evidence, or fail closed. */
function mp_community_review_token_normalize_evidence(string $action, array $evidence): ?array
{
    $schema = mp_community_review_token_schemas()[$action] ?? null;
    if (!is_array($schema) || !mp_community_review_token_exact_keys($evidence, array_keys($schema))) {
        return null;
    }

    $normalized = [];
    foreach ($schema as $key => $kind) {
        $value = $evidence[$key];
        if ($kind === 'int_id') {
            $value = mp_community_positive_id($value);
            if ($value === null) return null;
        } elseif ($kind === 'bigint_id') {
            $value = mp_community_positive_bigint($value);
            if ($value === null) return null;
            $value = (string)$value;
        } elseif ($kind === 'sha256') {
            if (!is_string($value) || preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) return null;
        } else {
            return null;
        }
        $normalized[$key] = $value;
    }
    return $normalized;
}

/** Validate and canonicalize a complete server-stored record without considering the current request. */
function mp_community_review_token_normalize_record($record): ?array
{
    if (!is_array($record)) return null;
    $action = $record['action'] ?? null;
    $schemas = mp_community_review_token_schemas();
    if (!is_string($action) || !isset($schemas[$action])) return null;

    $baseKeys = ['v', 'purpose', 'tenant_id', 'uid', 'action', 'iat', 'exp'];
    if (!mp_community_review_token_exact_keys($record, array_merge($baseKeys, array_keys($schemas[$action])))) {
        return null;
    }
    if (($record['v'] ?? null) !== MP_COMMUNITY_REVIEW_TOKEN_VERSION
        || ($record['purpose'] ?? null) !== MP_COMMUNITY_REVIEW_TOKEN_PURPOSE) {
        return null;
    }
    $tenantId = mp_community_positive_id($record['tenant_id'] ?? null);
    $userId = mp_community_positive_id($record['uid'] ?? null);
    $issuedAt = $record['iat'] ?? null;
    $expiresAt = $record['exp'] ?? null;
    if ($tenantId === null || $userId === null
        || !is_int($record['tenant_id']) || !is_int($record['uid'])
        || $record['tenant_id'] !== $tenantId || $record['uid'] !== $userId
        || !is_int($issuedAt) || !is_int($expiresAt)
        || $issuedAt <= 0 || $expiresAt <= $issuedAt
        || $expiresAt - $issuedAt !== MP_COMMUNITY_REVIEW_TOKEN_TTL) {
        return null;
    }

    $rawEvidence = [];
    foreach ($schemas[$action] as $key => $_kind) $rawEvidence[$key] = $record[$key];
    $evidence = mp_community_review_token_normalize_evidence($action, $rawEvidence);
    if ($evidence === null) return null;
    foreach ($evidence as $key => $value) {
        if ($record[$key] !== $value) return null;
    }

    return [
        'v' => MP_COMMUNITY_REVIEW_TOKEN_VERSION,
        'purpose' => MP_COMMUNITY_REVIEW_TOKEN_PURPOSE,
        'tenant_id' => $tenantId,
        'uid' => $userId,
        'action' => $action,
        'iat' => $issuedAt,
        'exp' => $expiresAt,
    ] + $evidence;
}

/** Remove expired/corrupt records and retain only the newest bounded insertion-order window. */
function mp_community_review_token_prune(array &$session, int $now): void
{
    $bucket = $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null;
    if (!is_array($bucket)) {
        $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] = [];
        return;
    }

    foreach ($bucket as $digest => $record) {
        $normalized = is_string($digest) && preg_match('/^[0-9a-f]{64}$/D', $digest) === 1
            ? mp_community_review_token_normalize_record($record)
            : null;
        if ($normalized === null || (int)$normalized['exp'] <= $now) unset($bucket[$digest]);
    }
    if (count($bucket) > MP_COMMUNITY_REVIEW_TOKEN_CAP) {
        $bucket = array_slice($bucket, -MP_COMMUNITY_REVIEW_TOKEN_CAP, null, true);
    }
    $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] = $bucket;
}

/**
 * Issue one opaque token. The caller must derive tenant/user from live authentication and supply evidence
 * from the same complete material it presents for review; this primitive deliberately stores no content.
 */
function mp_community_review_token_issue(
    array &$session,
    int $tenantId,
    int $userId,
    string $action,
    array $evidence,
    int $now
): array {
    $tenant = mp_community_positive_id($tenantId);
    $user = mp_community_positive_id($userId);
    $normalizedEvidence = mp_community_review_token_normalize_evidence($action, $evidence);
    if ($tenant === null || $user === null || $normalizedEvidence === null
        || $now <= 0 || $now > PHP_INT_MAX - MP_COMMUNITY_REVIEW_TOKEN_TTL) {
        return mp_community_review_token_refusal();
    }

    $record = [
        'v' => MP_COMMUNITY_REVIEW_TOKEN_VERSION,
        'purpose' => MP_COMMUNITY_REVIEW_TOKEN_PURPOSE,
        'tenant_id' => $tenant,
        'uid' => $user,
        'action' => $action,
        'iat' => $now,
        'exp' => $now + MP_COMMUNITY_REVIEW_TOKEN_TTL,
    ] + $normalizedEvidence;
    if (mp_community_review_token_normalize_record($record) === null) {
        return mp_community_review_token_refusal();
    }

    mp_community_review_token_prune($session, $now);
    $bucket = $session[MP_COMMUNITY_REVIEW_TOKEN_STORE];
    if (count($bucket) >= MP_COMMUNITY_REVIEW_TOKEN_CAP) {
        $bucket = array_slice($bucket, -(MP_COMMUNITY_REVIEW_TOKEN_CAP - 1), null, true);
    }

    $token = null;
    $digest = null;
    try {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $candidate = bin2hex(random_bytes(MP_COMMUNITY_REVIEW_TOKEN_BYTES));
            $candidateDigest = hash('sha256', $candidate);
            if (!array_key_exists($candidateDigest, $bucket)) {
                $token = $candidate;
                $digest = $candidateDigest;
                break;
            }
        }
    } catch (Throwable $e) {
        return mp_community_review_token_refusal();
    }
    if ($token === null || $digest === null) return mp_community_review_token_refusal();

    $bucket[$digest] = $record;
    $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] = $bucket;
    return [
        'ok' => true,
        'reason' => 'issued',
        'token' => $token,
        'expires_at' => $record['exp'],
    ];
}

/**
 * Consume before validating: any attempt with a known opaque value burns it. On success only canonical
 * server-stored mutation arguments are returned; the raw token and timing envelope never leave this function.
 */
function mp_community_review_token_consume(
    array &$session,
    string $opaqueToken,
    int $tenantId,
    int $userId,
    string $action,
    int $now
): array {
    $bucket = $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null;
    if (!is_array($bucket)) {
        $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] = [];
        return mp_community_review_token_refusal();
    }

    $record = null;
    if (preg_match('/^[0-9a-f]{64}$/D', $opaqueToken) === 1) {
        $digest = hash('sha256', $opaqueToken);
        if (array_key_exists($digest, $bucket)) {
            $record = $bucket[$digest];
            unset($bucket[$digest]);
        }
    }
    $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] = $bucket;
    if ($now > 0) mp_community_review_token_prune($session, $now);

    $tenant = mp_community_positive_id($tenantId);
    $user = mp_community_positive_id($userId);
    $normalized = mp_community_review_token_normalize_record($record);
    if ($tenant === null || $user === null || $normalized === null
        || $now <= 0 || (int)$normalized['iat'] > $now || (int)$normalized['exp'] <= $now
        || (int)$normalized['tenant_id'] !== $tenant || (int)$normalized['uid'] !== $user
        || (string)$normalized['action'] !== $action) {
        return mp_community_review_token_refusal();
    }

    $binding = [
        'tenant_id' => $tenant,
        'uid' => $user,
        'action' => $action,
    ];
    foreach (mp_community_review_token_schemas()[$action] as $key => $_kind) {
        $binding[$key] = $normalized[$key];
    }
    return ['ok' => true, 'reason' => 'consumed', 'binding' => $binding];
}
