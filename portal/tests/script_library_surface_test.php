<?php
/** Script Library pure surface: hermetic, database-free GET and reviewed-POST contract tests. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/script_library_surface.php';
require_once dirname(__DIR__) . '/lib/script_catalog.php';

$PASS = 0;
$FAIL = 0;
function slt(string $name, bool $condition): void
{
    global $PASS, $FAIL;
    if ($condition) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* 1. Exact route grammar. */
$community = mp_script_library_request(['view' => 'community']);
$defaultView = mp_script_library_request([]);
$mine = mp_script_library_request(['view' => 'mine', 'before' => '42']);
$builtIn = mp_script_library_request(['view' => 'built-in', 'entry' => 'fix_restart_spooler']);
slt('community defaults to list mode with a fixed success shape', $community === [
    'ok' => true, 'view' => 'community', 'mode' => 'list', 'before' => null,
    'publication' => null, 'entry' => null,
]);
slt('an empty query opens the Community list without widening the fixed shape', $defaultView === $community);
slt('Mine accepts one canonical list cursor', $mine === [
    'ok' => true, 'view' => 'mine', 'mode' => 'list', 'before' => '42',
    'publication' => null, 'entry' => null,
]);
slt('Built-in exact entry selects detail mode', $builtIn === [
    'ok' => true, 'view' => 'built-in', 'mode' => 'detail', 'before' => null,
    'publication' => null, 'entry' => 'fix_restart_spooler',
]);
slt('community publication selects detail mode', mp_script_library_request([
    'view' => 'community', 'publication' => '9001',
]) === [
    'ok' => true, 'view' => 'community', 'mode' => 'detail', 'before' => null,
    'publication' => '9001', 'entry' => null,
]);
slt('Built-in without an entry is a list', mp_script_library_request(['view' => 'built-in'])['mode'] === 'list');
slt('the exact raw query agrees with the parsed values', mp_script_library_request(
    ['view' => 'community', 'before' => '42'], 'view=community&before=42'
)['before'] === '42');

/* 2. Refuse unknown, array, malformed, and cross-view parameters without reflecting input. */
$invalidQueries = [
    ['view' => 'COMMUNITY'],
    ['view' => ['community']],
    ['view' => 'community', 'unknown' => 'value'],
    ['view' => 'community', 'before' => ['1']],
    ['view' => 'community', 'publication' => ['1']],
    ['view' => 'built-in', 'entry' => ['fix_restart_spooler']],
    ['view' => 'community', 'before' => '1', 'publication' => '2'],
    ['view' => 'community', 'entry' => 'fix_restart_spooler'],
    ['view' => 'mine', 'entry' => 'fix_restart_spooler'],
    ['view' => 'built-in', 'before' => '1'],
    ['view' => 'built-in', 'publication' => '1'],
    ['view' => 'built-in', 'entry' => 'Fix_Restart_Spooler'],
    ['view' => 'built-in', 'entry' => 'ab'],
    ['view' => 'built-in', 'entry' => str_repeat('a', 64)],
];
$allInvalid = true;
foreach ($invalidQueries as $query) {
    if (mp_script_library_request($query) !== ['ok' => false, 'reason' => 'invalid_request']) {
        $allInvalid = false;
        break;
    }
}
slt('malformed, array, unknown, and incompatible query values all fail closed', $allInvalid);
slt('duplicate, encoded, malformed, and parsed/raw-disagreeing query strings fail closed',
    mp_script_library_request(['view' => 'mine'], 'view=community&view=mine')['ok'] === false
    && mp_script_library_request(['view' => 'community'], 'view=%63ommunity')['ok'] === false
    && mp_script_library_request(['view' => 'community'], 'view=community&&')['ok'] === false
    && mp_script_library_request(['view' => 'community'], 'view=mine')['ok'] === false
    && mp_script_library_request([], 'view=community')['ok'] === false
    && mp_script_library_request([], '') === $community);

$invalidIds = ['0', '01', '+1', ' 1', '1 ', '1.0', '1e2', '-1',
    '18446744073709551616', str_repeat('9', 20), '', 1.0, true, null];
$allIdsRefused = true;
foreach ($invalidIds as $id) {
    if (mp_script_library_request(['view' => 'mine', 'before' => $id])['ok'] !== false) {
        $allIdsRefused = false;
        break;
    }
}
slt('noncanonical and overflowing unsigned BIGINT cursors are refused', $allIdsRefused);
$maximum = '18446744073709551615';
$maximumRequest = mp_script_library_request(['view' => 'community', 'publication' => $maximum]);
slt('maximum unsigned BIGINT publication identity is preserved as a decimal string',
    $maximumRequest['ok'] === true && $maximumRequest['publication'] === $maximum
    && is_string($maximumRequest['publication']));
slt('a native positive fixture id is normalized to a string without widening the query contract',
    mp_script_library_request(['view' => 'mine', 'before' => 7])['before'] === '7');

/* 3. Exact import POST grammar. */
$csrf = str_repeat('a', 64);
$reviewToken = str_repeat('b', 64);
$importPost = ['csrf' => $csrf, 'action' => 'import', 'review_token' => $reviewToken];
$importExpected = [
    'ok' => true,
    'action' => 'import',
    'review_token' => $reviewToken,
];
slt('import POST accepts the exact three-string contract with a fixed success shape',
    mp_script_library_import_request($importPost) === $importExpected);
slt('an exact unencoded raw form body agrees with parsed POST independent of pair order',
    mp_script_library_import_request(
        $importPost,
        'review_token=' . $reviewToken . '&csrf=' . $csrf . '&action=import'
    ) === $importExpected);

$invalidPosts = [
    [],
    ['csrf' => $csrf, 'action' => 'import'],
    ['csrf' => $csrf, 'review_token' => $reviewToken],
    ['action' => 'import', 'review_token' => $reviewToken],
    $importPost + ['publication' => '7'],
    ['csrf' => [$csrf], 'action' => 'import', 'review_token' => $reviewToken],
    ['csrf' => $csrf, 'action' => ['import'], 'review_token' => $reviewToken],
    ['csrf' => $csrf, 'action' => 'import', 'review_token' => [$reviewToken]],
    ['csrf' => 1, 'action' => 'import', 'review_token' => $reviewToken],
    ['csrf' => $csrf, 'action' => 'publish', 'review_token' => $reviewToken],
    ['csrf' => strtoupper($csrf), 'action' => 'import', 'review_token' => $reviewToken],
    ['csrf' => substr($csrf, 1), 'action' => 'import', 'review_token' => $reviewToken],
    ['csrf' => $csrf, 'action' => 'import', 'review_token' => strtoupper($reviewToken)],
    ['csrf' => $csrf, 'action' => 'import', 'review_token' => str_repeat('g', 64)],
];
$allPostsRefused = true;
foreach ($invalidPosts as $post) {
    if (mp_script_library_import_request($post) !== ['ok' => false, 'reason' => 'invalid_request']) {
        $allPostsRefused = false;
        break;
    }
}
slt('missing, unknown, array, non-string, wrong-action, and malformed values fail closed', $allPostsRefused);

$rawPrefix = 'csrf=' . $csrf . '&action=import&review_token=' . $reviewToken;
$invalidRawBodies = [
    '',
    $rawPrefix . '&csrf=' . $csrf,
    'csrf=' . $csrf . '&csrf=' . $csrf . '&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=import&action=import&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=import&review_token=' . $reviewToken . '&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=%69mport&review_token=' . $reviewToken,
    '%63srf=' . $csrf . '&action=import&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=im+port&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&&action=import&review_token=' . $reviewToken,
    $rawPrefix . '&',
    'csrf=' . $csrf . '&action&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=import=again&review_token=' . $reviewToken,
    'csrf=' . $csrf . ';action=import;review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=import&unknown=' . $reviewToken,
    $rawPrefix . "\r\n",
    'csrf=' . str_repeat('c', 64) . '&action=import&review_token=' . $reviewToken,
    'csrf=' . $csrf . '&action=import&review_token=' . str_repeat('c', 64),
];
$allRawRefused = true;
foreach ($invalidRawBodies as $rawBody) {
    if (mp_script_library_import_request($importPost, $rawBody)
        !== ['ok' => false, 'reason' => 'invalid_request']) {
        $allRawRefused = false;
        break;
    }
}
slt('duplicate, encoded, malformed, unknown, and parsed/raw-mismatched form bodies fail closed',
    $allRawRefused);

$hostilePost = [
    'csrf' => '<script>csrf_sentinel</script>',
    'action' => 'import',
    'review_token' => '<x>bad</x>',
];
$hostileRefusal = mp_script_library_import_request($hostilePost);
slt('import refusal is one fixed whitelist and reflects no caller evidence',
    $hostileRefusal === ['ok' => false, 'reason' => 'invalid_request']
    && !str_contains((string)json_encode($hostileRefusal), 'sentinel'));
slt('the import release gate is literal-true and fails closed for missing or malformed config',
    mp_script_library_import_enabled(['import_enabled' => true])
    && !mp_script_library_import_enabled([])
    && !mp_script_library_import_enabled(null)
    && !mp_script_library_import_enabled(false)
    && !mp_script_library_import_enabled(['import_enabled' => false])
    && !mp_script_library_import_enabled(['import_enabled' => 1])
    && !mp_script_library_import_enabled(['import_enabled' => 'true']));

/* 3b. Exact publish review, publish POST, and withdrawal POST contracts. */
$publishReview = mp_script_library_publish_review_request(
    ['script' => '4294967295'],
    'script=4294967295'
);
slt('publish review preserves the full unsigned script identity through one exact query',
    $publishReview === ['ok' => true, 'script_id' => 4294967295]);
$invalidPublishReviews = [
    [[], ''],
    [['script' => '0'], 'script=0'],
    [['script' => '01'], 'script=01'],
    [['script' => '4294967296'], 'script=4294967296'],
    [['script' => ['7']], 'script=7'],
    [['script' => '7', 'extra' => '1'], 'script=7&extra=1'],
    [['script' => '7'], 'script=%37'],
    [['script' => '7'], 'script=7&script=7'],
];
$publishReviewsRefused = true;
foreach ($invalidPublishReviews as [$parsed, $raw]) {
    if (mp_script_library_publish_review_request($parsed, $raw)
        !== ['ok' => false, 'reason' => 'invalid_request']) {
        $publishReviewsRefused = false;
        break;
    }
}
slt('publish review refuses missing, duplicate, encoded, overflowing, array, and extra selectors',
    $publishReviewsRefused);

$upgradeReview = mp_script_library_upgrade_review_request(
    ['publication' => '18446744073709551615'],
    'publication=18446744073709551615'
);
slt('upgrade review preserves the full unsigned target publication through one exact query',
    $upgradeReview === ['ok' => true, 'publication_id' => '18446744073709551615']);
$invalidUpgradeReviews = [
    [[], ''],
    [['publication' => '0'], 'publication=0'],
    [['publication' => '01'], 'publication=01'],
    [['publication' => '18446744073709551616'], 'publication=18446744073709551616'],
    [['publication' => ['7']], 'publication=7'],
    [['publication' => '7', 'extra' => '1'], 'publication=7&extra=1'],
    [['publication' => '7'], 'publication=%37'],
    [['publication' => '7'], 'publication=7&publication=7'],
];
$upgradeReviewsRefused = true;
foreach ($invalidUpgradeReviews as [$parsed, $raw]) {
    if (mp_script_library_upgrade_review_request($parsed, $raw)
        !== ['ok' => false, 'reason' => 'invalid_request']) {
        $upgradeReviewsRefused = false;
        break;
    }
}
slt('upgrade review refuses missing, duplicate, encoded, overflowing, array, and extra selectors',
    $upgradeReviewsRefused);

$publishPost = ['csrf' => $csrf, 'action' => 'publish', 'review_token' => $reviewToken];
$publishExpected = ['ok' => true, 'action' => 'publish', 'review_token' => $reviewToken];
slt('publish POST accepts only CSRF, literal action, and opaque review token',
    mp_script_library_publish_request(
        $publishPost,
        'action=publish&review_token=' . $reviewToken . '&csrf=' . $csrf
    ) === $publishExpected
    && mp_script_library_publish_request($publishPost + ['source_script_id' => '7'])['ok'] === false
    && mp_script_library_publish_request(
        $publishPost,
        'csrf=' . $csrf . '&action=%70ublish&review_token=' . $reviewToken
    )['ok'] === false);

$upgradePost = [
    'csrf' => $csrf,
    'action' => 'upgrade',
    'review_token' => $reviewToken,
    'confirm' => 'replace',
];
$upgradeExpected = [
    'ok' => true,
    'action' => 'upgrade',
    'confirmed' => true,
    'review_token' => $reviewToken,
];
slt('upgrade POST requires the finite replacement confirmation without browser mutation authority',
    mp_script_library_upgrade_request(
        $upgradePost,
        'confirm=replace&review_token=' . $reviewToken . '&csrf=' . $csrf . '&action=upgrade'
    ) === $upgradeExpected
    && mp_script_library_upgrade_request($upgradePost + ['local_script_id' => '7'])['ok'] === false
    && mp_script_library_upgrade_request(array_merge($upgradePost, ['confirm' => 'yes']))['ok'] === false
    && mp_script_library_upgrade_request(array_diff_key($upgradePost, ['confirm' => true]))['ok'] === false
    && mp_script_library_upgrade_request(
        $upgradePost,
        'csrf=' . $csrf . '&action=upgrade&review_token=' . $reviewToken . '&confirm=%72eplace'
    )['ok'] === false);

$withdrawPost = [
    'csrf' => $csrf,
    'action' => 'withdraw',
    'review_token' => $reviewToken,
    'reason_code' => 'safety_concern',
];
$withdrawExpected = [
    'ok' => true,
    'action' => 'withdraw',
    'reason_code' => 'safety_concern',
    'review_token' => $reviewToken,
];
slt('withdraw POST accepts one finite reason code without browser mutation authority',
    mp_script_library_withdraw_request(
        $withdrawPost,
        'reason_code=safety_concern&review_token=' . $reviewToken . '&csrf=' . $csrf . '&action=withdraw'
    ) === $withdrawExpected
    && mp_script_library_withdraw_request($withdrawPost + ['publication_id' => '7'])['ok'] === false
    && mp_script_library_withdraw_request(array_merge($withdrawPost, ['reason_code' => 'custom']))['ok'] === false
    && mp_script_library_withdraw_request(
        $withdrawPost,
        'csrf=' . $csrf . '&action=withdraw&review_token=' . $reviewToken . '&reason_code=safety%5fconcern'
    )['ok'] === false);

$reasons = [
    'safety_concern' => 'Withdrawn because of a safety concern.',
    'incorrect_behavior' => 'Withdrawn because the script behaved incorrectly.',
    'superseded' => 'Withdrawn because a newer publication replaces it.',
    'no_longer_supported' => 'Withdrawn because the publisher no longer supports it.',
];
$reasonsExact = true;
foreach ($reasons as $code => $expectedReason) {
    if (mp_script_library_withdraw_reason($code) !== $expectedReason) $reasonsExact = false;
}
slt('withdrawal reasons are a fixed server-side map and arbitrary text is refused',
    $reasonsExact && mp_script_library_withdraw_reason('other') === null);
slt('the publish release gate is literal-true while withdrawal has no release gate',
    mp_script_library_publish_enabled(['publish_enabled' => true])
    && !mp_script_library_publish_enabled([])
    && !mp_script_library_publish_enabled(null)
    && !mp_script_library_publish_enabled(['publish_enabled' => false])
    && !mp_script_library_publish_enabled(['publish_enabled' => 1])
    && !mp_script_library_publish_enabled(['publish_enabled' => 'true']));
slt('the confirmed-upgrade gate is independent, literal-true, and fails closed',
    mp_script_library_upgrade_enabled(['upgrade_enabled' => true])
    && !mp_script_library_upgrade_enabled([])
    && !mp_script_library_upgrade_enabled(null)
    && !mp_script_library_upgrade_enabled(['upgrade_enabled' => false])
    && !mp_script_library_upgrade_enabled(['upgrade_enabled' => 1])
    && !mp_script_library_upgrade_enabled(['upgrade_enabled' => 'true'])
    && !mp_script_library_upgrade_enabled(['import_enabled' => true, 'publish_enabled' => true]));

/* 4. Whitelisted Built-in list and exact detail projections. */
$hostileName = '<img src=x onerror=alert(1)>';
$hostileDescription = 'Use <b>only after review</b> & confirm.';
$hostileBody = "Stop-Service Spooler\nWrite-Output '<script>not markup here</script>'";
$catalog = [
    [
        'key' => 'fix_restart_spooler',
        'category' => 'remediation',
        'name' => $hostileName,
        'description' => $hostileDescription,
        'language' => 'powershell',
        'risk_level' => 'medium',
        'body' => $hostileBody,
        'self_heal' => ['triggers' => [['rule_key' => 'service_down:Spooler']]],
        'secret_internal_note' => 'must never leave the catalogue projection',
    ],
    [
        'key' => 'diag_status',
        'category' => 'diagnostics',
        'name' => 'Status',
        'description' => 'Reads status.',
        'language' => 'cmd',
        'risk_level' => 'low',
        'review_required' => '0',
        'body' => 'sc query spooler',
    ],
    'not-an-entry',
    ['key' => 'broken'],
];
$listed = mp_script_library_builtin_list($catalog);
slt('Built-in list has the store-like result envelope and skips malformed rows',
    $listed['ok'] === true && $listed['reason'] === 'listed'
    && $listed['next_before_id'] === null && count($listed['items']) === 2);
$summary = $listed['items'][0];
slt('Built-in summaries use the exact metadata whitelist', array_keys($summary) === [
    'key', 'category', 'name', 'description', 'language', 'platform', 'risk_level',
    'review_required', 'risk_signals',
]);
slt('summary omits script body, self-heal policy, and arbitrary catalogue fields',
    !array_key_exists('body', $summary) && !array_key_exists('self_heal', $summary)
    && !array_key_exists('secret_internal_note', $summary)
    && !str_contains((string)json_encode($summary), $hostileBody));
slt('hostile display values remain byte-exact for escaping at the HTML boundary',
    $summary['name'] === $hostileName && $summary['description'] === $hostileDescription);
slt('declared risk, derived review requirement, platform, and risk-signal keys are consistent',
    $summary['risk_level'] === 'medium' && $summary['review_required'] === 1
    && $summary['platform'] === 'powershell'
    && $summary['risk_signals'] === ['service_disruption']);

$detail = mp_script_library_builtin_detail($catalog, 'fix_restart_spooler');
slt('exact Built-in lookup returns one store-shaped publication detail',
    $detail['ok'] === true && $detail['reason'] === 'found'
    && is_array($detail['publication']) && $detail['publication']['key'] === 'fix_restart_spooler');
slt('detail adds the exact script body but still omits self-heal and arbitrary fields',
    $detail['publication']['body'] === $hostileBody
    && !array_key_exists('self_heal', $detail['publication'])
    && !array_key_exists('secret_internal_note', $detail['publication']));
slt('Built-in lookup is case-sensitive and missing keys use a fixed non-reflective reason',
    mp_script_library_builtin_detail($catalog, 'FIX_RESTART_SPOOLER') === ['ok' => false, 'reason' => 'not_found']
    && mp_script_library_builtin_detail($catalog, '<script>missing</script>')
        === ['ok' => false, 'reason' => 'not_found']);

$duplicate = [$catalog[0], array_merge($catalog[0], ['body' => 'different'])];
slt('duplicate Built-in identities fail closed instead of returning an ambiguous entry',
    mp_script_library_builtin_detail($duplicate, 'fix_restart_spooler')
        === ['ok' => false, 'reason' => 'not_found']);

$realCatalog = mp_builtin_script_catalog();
$realList = mp_script_library_builtin_list($realCatalog);
slt('the complete approved Built-in catalog projects without dropping or exposing any body',
    $realList['ok'] === true && count($realList['items']) === count($realCatalog)
    && count($realCatalog) === 72
    && array_column($realList['items'], 'key') === array_column($realCatalog, 'key')
    && count(array_filter($realList['items'], static fn (array $item): bool => array_key_exists('body', $item))) === 0);

/* 5. Static and runtime proof that this helper surface has no operational side effects. */
$source = (string)file_get_contents(dirname(__DIR__) . '/lib/script_library_surface.php');
$forbiddenCall = false;
$forbiddenNames = [
    'db', 'cfg', 'tenant_prepare', 'tenant_query', 'session_start', 'session_write_close',
    'curl_exec', 'file_put_contents', 'fopen', 'fwrite', 'unlink', 'rename', 'copy', 'mkdir',
    'header', 'setcookie', 'error_log', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open',
];
$forbiddenVariables = ['$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$_SESSION', '$_COOKIE', '$_FILES'];
foreach (token_get_all($source) as $token) {
    if (!is_array($token)) continue;
    if ($token[0] === T_STRING && in_array(strtolower($token[1]), $forbiddenNames, true)) {
        $forbiddenCall = true;
        break;
    }
    if ($token[0] === T_VARIABLE && in_array($token[1], $forbiddenVariables, true)) {
        $forbiddenCall = true;
        break;
    }
    if ($token[0] === T_NEW) {
        $forbiddenCall = true;
        break;
    }
}
slt('surface helper has no database, request, session, network, logging, process, or write dependency',
    !$forbiddenCall
    && substr_count($source, 'require_once') === 1
    && str_contains($source, "require_once __DIR__ . '/script_audit.php';"));

$getBefore = $_GET;
$postBefore = $_POST;
$serverBefore = $_SERVER;
$sessionWasActive = session_status();
mp_script_library_request(['view' => 'community']);
mp_script_library_import_request($importPost, $rawPrefix);
mp_script_library_publish_review_request(['script' => '7'], 'script=7');
mp_script_library_upgrade_review_request(['publication' => '7'], 'publication=7');
mp_script_library_publish_request($publishPost);
mp_script_library_upgrade_request($upgradePost);
mp_script_library_withdraw_request($withdrawPost);
mp_script_library_withdraw_reason('safety_concern');
mp_script_library_builtin_list($catalog);
mp_script_library_builtin_detail($catalog, 'fix_restart_spooler');
slt('helper calls leave request globals and session state untouched',
    $_GET === $getBefore && $_POST === $postBefore && $_SERVER === $serverBefore
    && session_status() === $sessionWasActive);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
