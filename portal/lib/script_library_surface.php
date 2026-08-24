<?php
/**
 * Pure presentation and request contracts for the admin Script Library hub.
 *
 * This module parses only caller-injected query values and projects only caller-injected Built-in
 * catalogue entries. It has no request, session, database, network, logging, or write path. The
 * route remains responsible for authentication, tenant-scoped Community/Mine reads, and escaping
 * every string at the final HTML boundary.
 */
declare(strict_types=1);

require_once __DIR__ . '/script_audit.php';

/** Normalize one canonical positive MySQL BIGINT UNSIGNED value without native-integer coercion. */
function mp_script_library_bigint($value): ?string
{
    if (is_int($value)) return $value > 0 ? (string)$value : null;
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/D', $value) !== 1) return null;

    $maximum = '18446744073709551615';
    if (strlen($value) > strlen($maximum)
        || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)) {
        return null;
    }
    return $value;
}

/** Normalize one canonical positive MySQL INT identity without coercion. */
function mp_script_library_int_id($value): ?int
{
    if (is_int($value)) return $value > 0 && $value <= 4294967295 ? $value : null;
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1) return null;
    if (strlen($value) > 10 || (strlen($value) === 10 && strcmp($value, '4294967295') > 0)) return null;
    return (int)$value;
}

/** Parse the exact source-script selector used by the separate publish review page. */
function mp_script_library_publish_review_request(array $query, ?string $rawQuery = null): array
{
    if (array_keys($query) !== ['script']) return ['ok' => false, 'reason' => 'invalid_request'];
    $scriptId = mp_script_library_int_id($query['script']);
    if ($scriptId === null) return ['ok' => false, 'reason' => 'invalid_request'];
    $canonical = 'script=' . $scriptId;
    if ($rawQuery !== null && $rawQuery !== $canonical) {
        return ['ok' => false, 'reason' => 'invalid_request'];
    }
    return ['ok' => true, 'script_id' => $scriptId];
}

/** Parse the exact target-publication selector used by the confirmed-upgrade review page. */
function mp_script_library_upgrade_review_request(array $query, ?string $rawQuery = null): array
{
    if (array_keys($query) !== ['publication']) return ['ok' => false, 'reason' => 'invalid_request'];
    $publicationId = mp_script_library_bigint($query['publication']);
    if ($publicationId === null) return ['ok' => false, 'reason' => 'invalid_request'];
    $canonical = 'publication=' . $publicationId;
    if ($rawQuery !== null && $rawQuery !== $canonical) {
        return ['ok' => false, 'reason' => 'invalid_request'];
    }
    return ['ok' => true, 'publication_id' => $publicationId];
}

/**
 * Parse the complete Script Library query contract.
 *
 * Success always has the same keys. Community and Mine accept either an optional `before` list
 * cursor or one `publication` detail identity, never both. Built-in accepts only an optional
 * case-sensitive catalogue `entry` key. Unknown keys, arrays, coercible values, and cross-view
 * parameters fail closed into one non-reflective reason.
 *
 * When the raw query string is available, it must contain one unencoded `key=value` pair per parsed
 * value. That closes PHP's duplicate-key and percent-encoding ambiguities before the normalized values
 * select a view or a full-width identity.
 *
 * @param array<string,mixed> $query
 * @return array{ok:bool,view?:string,mode?:string,before?:?string,publication?:?string,entry?:?string,reason?:string}
 */
function mp_script_library_request(array $query, ?string $rawQuery = null): array
{
    $refusal = static fn (): array => ['ok' => false, 'reason' => 'invalid_request'];
    $allowedKeys = ['view' => true, 'before' => true, 'publication' => true, 'entry' => true];
    if ($rawQuery !== null) {
        if ($rawQuery === '') {
            if ($query !== []) return $refusal();
        } else {
            $rawValues = [];
            foreach (explode('&', $rawQuery) as $pair) {
                if (preg_match('/^(view|before|publication|entry)=([A-Za-z0-9_-]+)$/D', $pair, $match) !== 1
                    || array_key_exists($match[1], $rawValues)) {
                    return $refusal();
                }
                $rawValues[$match[1]] = $match[2];
            }
            if (count($rawValues) !== count($query)) return $refusal();
            foreach ($rawValues as $key => $value) {
                if (!array_key_exists($key, $query) || $query[$key] !== $value) return $refusal();
            }
        }
    }
    foreach ($query as $key => $_value) {
        if (!is_string($key) || !isset($allowedKeys[$key])) return $refusal();
    }

    $view = $query['view'] ?? 'community';
    if (!is_string($view) || !in_array($view, ['community', 'mine', 'built-in'], true)) {
        return $refusal();
    }

    $hasBefore = array_key_exists('before', $query);
    $hasPublication = array_key_exists('publication', $query);
    $hasEntry = array_key_exists('entry', $query);
    $before = null;
    $publication = null;
    $entry = null;

    if ($view === 'built-in') {
        if ($hasBefore || $hasPublication) return $refusal();
        if ($hasEntry) {
            $entry = $query['entry'];
            if (!is_string($entry)
                || preg_match('/^[a-z0-9_]{3,64}$/D', $entry) !== 1
                || preg_match('/^[0-9a-f]{64}$/D', $entry) === 1) {
                return $refusal();
            }
        }
        return [
            'ok' => true,
            'view' => $view,
            'mode' => $hasEntry ? 'detail' : 'list',
            'before' => null,
            'publication' => null,
            'entry' => $entry,
        ];
    }

    if ($hasEntry || ($hasBefore && $hasPublication)) return $refusal();
    if ($hasBefore) {
        $before = mp_script_library_bigint($query['before']);
        if ($before === null) return $refusal();
    }
    if ($hasPublication) {
        $publication = mp_script_library_bigint($query['publication']);
        if ($publication === null) return $refusal();
    }

    return [
        'ok' => true,
        'view' => $view,
        'mode' => $hasPublication ? 'detail' : 'list',
        'before' => $before,
        'publication' => $publication,
        'entry' => null,
    ];
}

/**
 * Parse the complete import POST contract without reading the request or session.
 *
 * The browser may submit only the existing CSRF value, the literal `import` action, and one opaque
 * review token. When the raw form body is available, every pair must be unencoded and unique so PHP's
 * normalized POST array cannot hide duplicate, percent-encoded, plus-encoded, or malformed authority.
 * Refusals are fixed and never reflect a submitted token or CSRF value.
 *
 * @param array<string,mixed> $post
 * @return array{ok:bool,action?:string,review_token?:string,reason?:string}
 */
function mp_script_library_import_request(array $post, ?string $rawBody = null): array
{
    $refusal = static fn (): array => ['ok' => false, 'reason' => 'invalid_request'];
    $expectedKeys = ['action', 'csrf', 'review_token'];
    $actualKeys = array_keys($post);
    foreach ($actualKeys as $key) {
        if (!is_string($key)) return $refusal();
    }
    sort($actualKeys, SORT_STRING);
    if ($actualKeys !== $expectedKeys) return $refusal();

    $csrf = $post['csrf'];
    $action = $post['action'];
    $reviewToken = $post['review_token'];
    if (!is_string($csrf) || preg_match('/^[0-9a-f]{64}$/D', $csrf) !== 1
        || !is_string($action) || $action !== 'import'
        || !is_string($reviewToken) || preg_match('/^[0-9a-f]{64}$/D', $reviewToken) !== 1) {
        return $refusal();
    }

    if ($rawBody !== null) {
        if ($rawBody === '') return $refusal();
        $rawValues = [];
        foreach (explode('&', $rawBody) as $pair) {
            if (preg_match('/^(csrf|action|review_token)=([0-9a-z]+)$/D', $pair, $match) !== 1
                || array_key_exists($match[1], $rawValues)) {
                return $refusal();
            }
            $rawValues[$match[1]] = $match[2];
        }
        if (count($rawValues) !== 3) return $refusal();
        foreach (['csrf' => $csrf, 'action' => $action, 'review_token' => $reviewToken] as $key => $value) {
            if (!array_key_exists($key, $rawValues) || $rawValues[$key] !== $value) return $refusal();
        }
    }

    return [
        'ok' => true,
        'action' => 'import',
        'review_token' => $reviewToken,
    ];
}

/** Parse the exact publish POST contract. Source identity and fingerprint never come from the browser. */
function mp_script_library_publish_request(array $post, ?string $rawBody = null): array
{
    return mp_script_library_review_action_request($post, 'publish', $rawBody);
}

/**
 * Parse the exact confirmed-upgrade POST contract. The finite confirmation is intent only; every
 * mutation identity and digest remains in the already reviewed server-side record.
 */
function mp_script_library_upgrade_request(array $post, ?string $rawBody = null): array
{
    $refusal = static fn (): array => ['ok' => false, 'reason' => 'invalid_request'];
    $expectedKeys = ['action', 'confirm', 'csrf', 'review_token'];
    $actualKeys = array_keys($post);
    foreach ($actualKeys as $key) {
        if (!is_string($key)) return $refusal();
    }
    sort($actualKeys, SORT_STRING);
    if ($actualKeys !== $expectedKeys) return $refusal();

    $csrf = $post['csrf'];
    $action = $post['action'];
    $confirmation = $post['confirm'];
    $reviewToken = $post['review_token'];
    if (!is_string($csrf) || preg_match('/^[0-9a-f]{64}$/D', $csrf) !== 1
        || !is_string($action) || $action !== 'upgrade'
        || !is_string($confirmation) || $confirmation !== 'replace'
        || !is_string($reviewToken) || preg_match('/^[0-9a-f]{64}$/D', $reviewToken) !== 1) {
        return $refusal();
    }

    if ($rawBody !== null) {
        if ($rawBody === '') return $refusal();
        $rawValues = [];
        foreach (explode('&', $rawBody) as $pair) {
            if (preg_match('/^(csrf|action|confirm|review_token)=([0-9a-z]+)$/D', $pair, $match) !== 1
                || array_key_exists($match[1], $rawValues)) {
                return $refusal();
            }
            $rawValues[$match[1]] = $match[2];
        }
        if (count($rawValues) !== 4) return $refusal();
        foreach ([
            'csrf' => $csrf,
            'action' => $action,
            'confirm' => $confirmation,
            'review_token' => $reviewToken,
        ] as $key => $value) {
            if (!array_key_exists($key, $rawValues) || $rawValues[$key] !== $value) return $refusal();
        }
    }

    return ['ok' => true, 'action' => 'upgrade', 'confirmed' => true, 'review_token' => $reviewToken];
}

/** Parse the exact withdrawal POST contract. Only a finite, non-authoritative reason code is submitted. */
function mp_script_library_withdraw_request(array $post, ?string $rawBody = null): array
{
    $refusal = static fn (): array => ['ok' => false, 'reason' => 'invalid_request'];
    $expectedKeys = ['action', 'csrf', 'reason_code', 'review_token'];
    $actualKeys = array_keys($post);
    foreach ($actualKeys as $key) {
        if (!is_string($key)) return $refusal();
    }
    sort($actualKeys, SORT_STRING);
    if ($actualKeys !== $expectedKeys) return $refusal();

    $csrf = $post['csrf'];
    $action = $post['action'];
    $reasonCode = $post['reason_code'];
    $reviewToken = $post['review_token'];
    if (!is_string($csrf) || preg_match('/^[0-9a-f]{64}$/D', $csrf) !== 1
        || !is_string($action) || $action !== 'withdraw'
        || !is_string($reasonCode) || mp_script_library_withdraw_reason($reasonCode) === null
        || !is_string($reviewToken) || preg_match('/^[0-9a-f]{64}$/D', $reviewToken) !== 1) {
        return $refusal();
    }

    if ($rawBody !== null) {
        if ($rawBody === '') return $refusal();
        $rawValues = [];
        foreach (explode('&', $rawBody) as $pair) {
            if (preg_match('/^(csrf|action|reason_code|review_token)=([0-9a-z_]+)$/D', $pair, $match) !== 1
                || array_key_exists($match[1], $rawValues)) {
                return $refusal();
            }
            $rawValues[$match[1]] = $match[2];
        }
        if (count($rawValues) !== 4) return $refusal();
        foreach ([
            'csrf' => $csrf,
            'action' => $action,
            'reason_code' => $reasonCode,
            'review_token' => $reviewToken,
        ] as $key => $value) {
            if (!array_key_exists($key, $rawValues) || $rawValues[$key] !== $value) return $refusal();
        }
    }

    return [
        'ok' => true,
        'action' => 'withdraw',
        'reason_code' => $reasonCode,
        'review_token' => $reviewToken,
    ];
}

/** Shared exact three-field parser for review-token actions with no browser-supplied mutation arguments. */
function mp_script_library_review_action_request(array $post, string $expectedAction, ?string $rawBody = null): array
{
    $refusal = static fn (): array => ['ok' => false, 'reason' => 'invalid_request'];
    if (!in_array($expectedAction, ['publish'], true)) return $refusal();
    $expectedKeys = ['action', 'csrf', 'review_token'];
    $actualKeys = array_keys($post);
    foreach ($actualKeys as $key) {
        if (!is_string($key)) return $refusal();
    }
    sort($actualKeys, SORT_STRING);
    if ($actualKeys !== $expectedKeys) return $refusal();

    $csrf = $post['csrf'];
    $action = $post['action'];
    $reviewToken = $post['review_token'];
    if (!is_string($csrf) || preg_match('/^[0-9a-f]{64}$/D', $csrf) !== 1
        || !is_string($action) || $action !== $expectedAction
        || !is_string($reviewToken) || preg_match('/^[0-9a-f]{64}$/D', $reviewToken) !== 1) {
        return $refusal();
    }

    if ($rawBody !== null) {
        if ($rawBody === '') return $refusal();
        $rawValues = [];
        foreach (explode('&', $rawBody) as $pair) {
            if (preg_match('/^(csrf|action|review_token)=([0-9a-z]+)$/D', $pair, $match) !== 1
                || array_key_exists($match[1], $rawValues)) {
                return $refusal();
            }
            $rawValues[$match[1]] = $match[2];
        }
        if (count($rawValues) !== 3) return $refusal();
        foreach (['csrf' => $csrf, 'action' => $action, 'review_token' => $reviewToken] as $key => $value) {
            if (!array_key_exists($key, $rawValues) || $rawValues[$key] !== $value) return $refusal();
        }
    }

    return ['ok' => true, 'action' => $expectedAction, 'review_token' => $reviewToken];
}

/** Missing, malformed, and merely truthy configuration all keep tenant-to-tenant imports off. */
function mp_script_library_import_enabled($config): bool
{
    return is_array($config) && ($config['import_enabled'] ?? null) === true;
}

/** Missing, malformed, and merely truthy configuration all keep cross-tenant publishing off. */
function mp_script_library_publish_enabled($config): bool
{
    return is_array($config) && ($config['publish_enabled'] ?? null) === true;
}

/** Missing, malformed, and merely truthy configuration all keep private-copy replacement off. */
function mp_script_library_upgrade_enabled($config): bool
{
    return is_array($config) && ($config['upgrade_enabled'] ?? null) === true;
}

/** Map a finite operator choice to one fixed, durable withdrawal reason. */
function mp_script_library_withdraw_reason(string $code): ?string
{
    return [
        'safety_concern' => 'Withdrawn because of a safety concern.',
        'incorrect_behavior' => 'Withdrawn because the script behaved incorrectly.',
        'superseded' => 'Withdrawn because a newer publication replaces it.',
        'no_longer_supported' => 'Withdrawn because the publisher no longer supports it.',
    ][$code] ?? null;
}

/** Fixed Built-in projection. Returns null for a malformed code-catalogue entry. */
function mp_script_library_builtin_projection(array $entry, bool $includeBody): ?array
{
    foreach (['key', 'category', 'name', 'description', 'language', 'risk_level', 'body'] as $field) {
        if (!array_key_exists($field, $entry) || !is_string($entry[$field])) return null;
    }
    if (preg_match('/^[a-z0-9_]{3,64}$/D', $entry['key']) !== 1
        || preg_match('/^[0-9a-f]{64}$/D', $entry['key']) === 1
        || !in_array($entry['language'], ['powershell', 'cmd'], true)
        || !in_array($entry['risk_level'], ['low', 'medium', 'high'], true)) {
        return null;
    }

    if (array_key_exists('review_required', $entry)) {
        $rawReview = $entry['review_required'];
        if ($rawReview !== 0 && $rawReview !== 1 && $rawReview !== '0' && $rawReview !== '1') return null;
        $reviewRequired = (int)$rawReview;
    } else {
        $reviewRequired = $entry['risk_level'] === 'low' ? 0 : 1;
    }

    $view = [
        'key' => $entry['key'],
        'category' => $entry['category'],
        'name' => $entry['name'],
        'description' => $entry['description'],
        'language' => $entry['language'],
        'platform' => $entry['language'],
        'risk_level' => $entry['risk_level'],
        'review_required' => $reviewRequired,
        'risk_signals' => mp_script_risk_signals($entry['body']),
    ];
    if ($includeBody) $view['body'] = $entry['body'];
    return $view;
}

/**
 * Return body-free summaries from the approved Built-in catalogue.
 * Malformed rows are omitted instead of being reflected into the admin surface.
 */
function mp_script_library_builtin_list(array $catalog): array
{
    $items = [];
    foreach ($catalog as $entry) {
        if (!is_array($entry)) continue;
        $item = mp_script_library_builtin_projection($entry, false);
        if ($item !== null) $items[] = $item;
    }
    return ['ok' => true, 'reason' => 'listed', 'items' => $items, 'next_before_id' => null];
}

/** Return one exact, case-sensitive Built-in entry through a store-shaped detail result. */
function mp_script_library_builtin_detail(array $catalog, string $key): array
{
    $match = null;
    foreach ($catalog as $entry) {
        if (!is_array($entry) || !isset($entry['key']) || !is_string($entry['key'])
            || $entry['key'] !== $key) {
            continue;
        }
        // Duplicate identities make an exact lookup ambiguous, so fail closed like a missing key.
        if ($match !== null) return ['ok' => false, 'reason' => 'not_found'];
        $match = mp_script_library_builtin_projection($entry, true);
        if ($match === null) return ['ok' => false, 'reason' => 'not_found'];
    }
    return $match === null
        ? ['ok' => false, 'reason' => 'not_found']
        : ['ok' => true, 'reason' => 'found', 'publication' => $match];
}
