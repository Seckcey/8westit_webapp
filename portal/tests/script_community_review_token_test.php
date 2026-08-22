<?php
/**
 * Script Community dark review-intent token proof.
 *
 *   php portal/tests/script_community_review_token_test.php
 *
 * Standalone and DB-free: no bootstrap, configuration, session handler, route, network, or execution path.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/script_community_review_token.php';

$PASS = 0; $FAIL = 0;
function crtt(string $name, bool $condition): void
{
    global $PASS, $FAIL;
    if ($condition) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

function crtt_issue(array &$session, string $action, array $evidence, int $now = 1787328000): array
{
    return mp_community_review_token_issue($session, 7, 19, $action, $evidence, $now);
}

$fpA = str_repeat('a', 64);
$fpB = str_repeat('b', 64);
$revision = str_repeat('c', 64);
$maxBigint = '18446744073709551615';
$evidenceByAction = [
    'publish' => ['source_script_id' => 41, 'source_fingerprint' => $fpA],
    'withdraw' => ['publication_id' => '9223372036854775808', 'catalog_revision' => $revision],
    'import' => ['publication_id' => $maxBigint, 'catalog_revision' => $revision],
    'upgrade' => [
        'local_script_id' => 55,
        'publication_id' => '9223372036854775809',
        'local_fingerprint' => $fpB,
        'catalog_revision' => $revision,
    ],
];

/* Exact schemas, opaque issuance, hashed-at-rest storage, and successful canonical consumption. */
crtt('the action surface is the exact four reviewed community mutations',
    array_keys(mp_community_review_token_schemas()) === ['publish', 'withdraw', 'import', 'upgrade']);

foreach ($evidenceByAction as $action => $evidence) {
    $session = [];
    $issued = crtt_issue($session, $action, $evidence);
    $token = (string)($issued['token'] ?? '');
    $digest = hash('sha256', $token);
    $bucket = $session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null;
    $record = is_array($bucket) ? ($bucket[$digest] ?? null) : null;
    crtt("$action issues one 256-bit lowercase opaque token",
        !empty($issued['ok']) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1
        && ($issued['expires_at'] ?? null) === 1787328900);
    crtt("$action stores only the token digest, never the raw token",
        is_array($bucket) && count($bucket) === 1 && is_array($record)
        && !array_key_exists($token, $bucket) && $digest !== $token);
    crtt("$action binds the exact purpose, tenant, user, action, and exclusive lifetime",
        ($record['v'] ?? null) === 1
        && ($record['purpose'] ?? null) === MP_COMMUNITY_REVIEW_TOKEN_PURPOSE
        && ($record['tenant_id'] ?? null) === 7 && ($record['uid'] ?? null) === 19
        && ($record['action'] ?? null) === $action
        && ($record['iat'] ?? null) === 1787328000 && ($record['exp'] ?? null) === 1787328900);
    $consumed = mp_community_review_token_consume($session, $token, 7, 19, $action, 1787328001);
    crtt("$action returns only canonical server-side mutation binding",
        !empty($consumed['ok'])
        && ($consumed['binding'] ?? null) === ['tenant_id' => 7, 'uid' => 19, 'action' => $action]
            + mp_community_review_token_normalize_evidence($action, $evidence)
        && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);
    crtt("$action token is single use",
        mp_community_review_token_consume($session, $token, 7, 19, $action, 1787328002)
            === mp_community_review_token_refusal());
}

/* Canonical evidence boundaries. */
$session = [];
$maxIssued = crtt_issue($session, 'import', $evidenceByAction['import']);
$maxConsumed = mp_community_review_token_consume(
    $session, (string)$maxIssued['token'], 7, 19, 'import', 1787328001
);
crtt('the full unsigned BIGINT maximum remains an exact decimal string',
    ($maxConsumed['binding']['publication_id'] ?? null) === $maxBigint
    && is_string($maxConsumed['binding']['publication_id'] ?? null));

$invalidEvidence = [
    ['publish', ['source_script_id' => 0, 'source_fingerprint' => $fpA]],
    ['publish', ['source_script_id' => 41, 'source_fingerprint' => strtoupper($fpA)]],
    ['withdraw', ['publication_id' => '01', 'catalog_revision' => $revision]],
    ['withdraw', ['publication_id' => '18446744073709551616', 'catalog_revision' => $revision]],
    ['import', ['publication_id' => '1', 'catalog_revision' => substr($revision, 1)]],
    ['upgrade', ['local_script_id' => 55, 'publication_id' => '2',
        'local_fingerprint' => $fpB, 'catalog_revision' => $revision, 'extra' => 1]],
    ['upgrade', ['local_script_id' => 55, 'publication_id' => '2', 'catalog_revision' => $revision]],
];
foreach ($invalidEvidence as $index => [$action, $evidence]) {
    $session = ['sentinel' => 'unchanged'];
    crtt('invalid or non-exact evidence fails closed #' . ($index + 1),
        crtt_issue($session, $action, $evidence) === mp_community_review_token_refusal()
        && $session === ['sentinel' => 'unchanged']);
}
$session = [];
crtt('unknown actions and invalid authority/time fail with the same safe refusal',
    crtt_issue($session, 'delete', []) === mp_community_review_token_refusal()
    && mp_community_review_token_issue($session, 0, 19, 'publish', $evidenceByAction['publish'], 1)
        === mp_community_review_token_refusal()
    && mp_community_review_token_issue($session, 7, 0, 'publish', $evidenceByAction['publish'], 1)
        === mp_community_review_token_refusal()
    && crtt_issue($session, 'publish', $evidenceByAction['publish'], 0)
        === mp_community_review_token_refusal());

/* Consume-first behavior: every known-token mismatch burns the intent. */
$mismatches = [
    ['tenant', 8, 19, 'import'],
    ['user', 7, 20, 'import'],
    ['action', 7, 19, 'withdraw'],
    ['unknown action', 7, 19, 'delete'],
];
foreach ($mismatches as [$label, $tenant, $user, $action]) {
    $session = [];
    $issued = crtt_issue($session, 'import', $evidenceByAction['import']);
    $token = (string)$issued['token'];
    $first = mp_community_review_token_consume($session, $token, $tenant, $user, $action, 1787328001);
    $retry = mp_community_review_token_consume($session, $token, 7, 19, 'import', 1787328002);
    crtt("$label mismatch is a fixed refusal and burns the known token",
        $first === mp_community_review_token_refusal()
        && $retry === mp_community_review_token_refusal()
        && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);
}

$session = [];
$first = crtt_issue($session, 'import', $evidenceByAction['import']);
$second = crtt_issue($session, 'import', $evidenceByAction['import']);
$firstToken = (string)$first['token'];
$secondToken = (string)$second['token'];
$firstDigest = hash('sha256', $firstToken);
$secondDigest = hash('sha256', $secondToken);
$firstRefusal = mp_community_review_token_consume($session, $firstToken, 8, 19, 'import', 1787328001);
crtt('a known-token mismatch burns only that reviewed intent',
    $firstRefusal === mp_community_review_token_refusal()
    && !isset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$firstDigest])
    && isset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$secondDigest])
    && !empty(mp_community_review_token_consume($session, $secondToken, 7, 19, 'import', 1787328001)['ok'])
    && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);

$session = [];
$first = crtt_issue($session, 'publish', $evidenceByAction['publish']);
$second = crtt_issue($session, 'publish', $evidenceByAction['publish']);
$beforeUnknown = $session[MP_COMMUNITY_REVIEW_TOKEN_STORE];
$unknown = '';
foreach (str_split('0123456789abcdef') as $digit) {
    $candidate = str_repeat($digit, 64);
    if (!isset($beforeUnknown[hash('sha256', $candidate)])) { $unknown = $candidate; break; }
}
$unknown = $unknown !== '' ? $unknown : str_repeat('0', 63) . '1';
$unknownRefusal = mp_community_review_token_consume($session, $unknown, 7, 19, 'publish', 1787328001);
$malformedRefusal = mp_community_review_token_consume($session, 'not-a-token', 7, 19, 'publish', 1787328001);
crtt('unknown and malformed opaque values preserve every unrelated live intent',
    $unknownRefusal === mp_community_review_token_refusal()
    && $malformedRefusal === mp_community_review_token_refusal()
    && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === $beforeUnknown);

/* Expiry is exclusive, future-issued/corrupt records fail closed, and every known value is removed. */
$session = [];
$issued = crtt_issue($session, 'publish', $evidenceByAction['publish']);
crtt('the reviewed intent is valid at its exact server issue time',
    !empty(mp_community_review_token_consume(
        $session, (string)$issued['token'], 7, 19, 'publish', 1787328000
    )['ok']));

$session = [];
$issued = crtt_issue($session, 'withdraw', $evidenceByAction['withdraw']);
$token = (string)$issued['token'];
crtt('expiry is exclusive at exactly iat plus fifteen minutes',
    mp_community_review_token_consume($session, $token, 7, 19, 'withdraw', 1787328900)
        === mp_community_review_token_refusal()
    && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);

$session = [];
$issued = crtt_issue($session, 'import', $evidenceByAction['import']);
mp_community_review_token_prune($session, (int)$issued['expires_at']);
crtt('pruning removes a token at the exact exclusive expiry boundary',
    ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);

$session = [];
$issued = crtt_issue($session, 'publish', $evidenceByAction['publish']);
$token = (string)$issued['token'];
crtt('a token cannot be consumed before its server issue time',
    mp_community_review_token_consume($session, $token, 7, 19, 'publish', 1787327999)
        === mp_community_review_token_refusal()
    && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);

foreach (['extra_key', 'wrong_purpose', 'wrong_lifetime', 'noncanonical_tenant', 'bad_digest'] as $corruption) {
    $session = [];
    $issued = crtt_issue($session, 'publish', $evidenceByAction['publish']);
    $token = (string)$issued['token'];
    $digest = hash('sha256', $token);
    if ($corruption === 'extra_key') $session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$digest]['extra'] = 1;
    elseif ($corruption === 'wrong_purpose') $session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$digest]['purpose'] = 'other';
    elseif ($corruption === 'wrong_lifetime') $session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$digest]['exp']++;
    elseif ($corruption === 'noncanonical_tenant') $session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$digest]['tenant_id'] = '7';
    else {
        $session[MP_COMMUNITY_REVIEW_TOKEN_STORE]['not-a-digest']
            = $session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$digest];
        unset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$digest]);
    }
    crtt("corrupt stored record fails closed and is pruned: $corruption",
        mp_community_review_token_consume($session, $token, 7, 19, 'publish', 1787328001)
            === mp_community_review_token_refusal()
        && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);
}

$session = [MP_COMMUNITY_REVIEW_TOKEN_STORE => 'corrupt-bucket'];
$issued = crtt_issue($session, 'publish', $evidenceByAction['publish']);
crtt('issuance resets a non-array token bucket before adding one canonical record',
    !empty($issued['ok'])
    && is_array($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null)
    && count($session[MP_COMMUNITY_REVIEW_TOKEN_STORE]) === 1);
$session = [MP_COMMUNITY_REVIEW_TOKEN_STORE => 'corrupt-bucket'];
crtt('consumption refuses and resets a non-array token bucket',
    mp_community_review_token_consume(
        $session, str_repeat('0', 64), 7, 19, 'publish', 1787328001
    ) === mp_community_review_token_refusal()
    && ($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []);

/* Bounded storage, expiry/corruption pruning, and independently random repeated issuance. */
$session = [];
$first = crtt_issue($session, 'publish', $evidenceByAction['publish'], 100);
$firstDigest = hash('sha256', (string)$first['token']);
$session[MP_COMMUNITY_REVIEW_TOKEN_STORE]['invalid-key'] = ['secret' => 'discard'];
$second = crtt_issue($session, 'publish', $evidenceByAction['publish'], 1001);
crtt('issuance prunes expired and corrupt records before adding a fresh one',
    !isset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][$firstDigest])
    && count($session[MP_COMMUNITY_REVIEW_TOKEN_STORE]) === 1
    && isset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][hash('sha256', (string)$second['token'])]));

$session = [];
$firstToken = '';
$lastToken = '';
for ($i = 0; $i <= MP_COMMUNITY_REVIEW_TOKEN_CAP; $i++) {
    $issued = crtt_issue($session, 'import', $evidenceByAction['import']);
    if ($i === 0) $firstToken = (string)$issued['token'];
    $lastToken = (string)$issued['token'];
}
crtt('the store caps at one hundred newest records and evicts the oldest',
    count($session[MP_COMMUNITY_REVIEW_TOKEN_STORE]) === MP_COMMUNITY_REVIEW_TOKEN_CAP
    && !isset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][hash('sha256', $firstToken)])
    && isset($session[MP_COMMUNITY_REVIEW_TOKEN_STORE][hash('sha256', $lastToken)]));

$session = [];
$one = crtt_issue($session, 'publish', $evidenceByAction['publish']);
$two = crtt_issue($session, 'publish', $evidenceByAction['publish']);
crtt('identical reviewed evidence receives independent opaque values',
    !empty($one['ok']) && !empty($two['ok']) && $one['token'] !== $two['token']);

$serialized = json_encode($session[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? []);
crtt('the retained store contains no content, reason, CSRF value, or raw opaque value',
    is_string($serialized)
    && !str_contains($serialized, 'body')
    && !str_contains($serialized, 'reason')
    && !str_contains($serialized, 'csrf')
    && !str_contains($serialized, (string)$one['token'])
    && !str_contains($serialized, (string)$two['token']));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
