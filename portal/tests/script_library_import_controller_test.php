<?php
/** Hermetic process-level contract for the real import-only Script Library controller. */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';   // the real page head and tabs, for the render stand-in

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$PASS = 0;
$FAIL = 0;
function slic(string $name, bool $condition): void
{
    global $PASS, $FAIL;
    if ($condition) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** @return list<string> */
function slic_event_names(array $run): array
{
    $events = $run['meta']['events'] ?? null;
    if (!is_array($events)) return [];
    $names = [];
    foreach ($events as $event) {
        if (is_array($event) && is_string($event['name'] ?? null)) $names[] = $event['name'];
    }
    return $names;
}

/** @return array<string,mixed>|null */
function slic_event(array $run, string $name): ?array
{
    $events = $run['meta']['events'] ?? null;
    if (!is_array($events)) return null;
    foreach ($events as $event) {
        if (is_array($event) && ($event['name'] ?? null) === $name) return $event;
    }
    return null;
}

/** @return array{exit:int,html:string,stderr:string,status:int,meta:array<string,mixed>} */
function slic_run(string $root, array $defaults, array $overrides = []): array
{
    $environment = array_replace($defaults, $overrides);
    $encoded = base64_encode((string)json_encode($environment, JSON_UNESCAPED_SLASHES));
    $process = proc_open(
        [PHP_BINARY, $root . '/worker.php', $encoded],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fclose($pipes[0]);
    $html = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    $meta = [];
    if (preg_match('/__MP_IMPORT_CONTROLLER_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) === 1) {
        $decoded = base64_decode($match[1], true);
        $candidate = is_string($decoded) ? json_decode($decoded, true) : null;
        if (is_array($candidate)) $meta = $candidate;
    }
    return [
        'exit' => $exit,
        'html' => $html,
        'stderr' => $stderr,
        'status' => (int)($meta['status'] ?? 0),
        'meta' => $meta,
    ];
}

$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $tempParent . DIRECTORY_SEPARATOR . 'mp-import-controller-' . bin2hex(random_bytes(8));
foreach (['portal/public', 'portal/lib'] as $directory) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory);
    if (!mkdir($path, 0700, true)) { fwrite(STDERR, "fixture create failed\n"); exit(2); }
}
register_shutdown_function(static function () use ($root, $tempParent): void {
    $real = realpath($root);
    if ($real === false
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($real);
});

$portal = dirname(__DIR__);
if (!copy($portal . '/public/script_library_import.php', $root . '/portal/public/script_library_import.php')) {
    fwrite(STDERR, "fixture route copy failed\n"); exit(2);
}

// Exercise the real pure parser and literal-true gate while wrapping each call with an order event.
$surface = (string)file_get_contents($portal . '/lib/script_library_surface.php');
$parserDeclaration = 'function mp_script_library_import_request(';
$gateDeclaration = 'function mp_script_library_import_enabled(';
if (substr_count($surface, $parserDeclaration) !== 1 || substr_count($surface, $gateDeclaration) !== 1) {
    fwrite(STDERR, "fixture surface contract unavailable\n"); exit(2);
}
$surface = str_replace(
    [$parserDeclaration, $gateDeclaration],
    ['function mp_script_library_import_request_real(', 'function mp_script_library_import_enabled_real('],
    $surface
);
if (file_put_contents($root . '/portal/lib/script_library_surface_real.php', $surface) !== strlen($surface)) {
    fwrite(STDERR, "fixture surface copy failed\n"); exit(2);
}

$renderStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_import_controller_event(string $name, array $detail = []): void {
    $GLOBALS['mp_import_controller_events'][] = ['name' => $name, 'detail' => $detail];
}
function enforce_https(): void { mp_import_controller_event('https'); }
function require_admin(?string $returnTo = null): array {
    mp_import_controller_event('admin');
    return [
        'id' => ($GLOBALS['mp_import_controller_scenario'] ?? '') === 'actor_invalid' ? 0 : 19,
        'tenant_id' => 7,
        'role' => 'admin',
        'username' => 'fixture-admin',
    ];
}
function security_headers(): void { mp_import_controller_event('security_headers'); }
function csrf_check(): void {
    $scenario = (string)($GLOBALS['mp_import_controller_scenario'] ?? '');
    if ($scenario === 'bad_csrf') {
        mp_import_controller_event('csrf_refused');
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
    mp_import_controller_event('csrf');
}
function cfg(string $key, $default = null) {
    mp_import_controller_event('cfg', ['key' => $key]);
    return ['import_enabled' => $GLOBALS['mp_import_controller_gate'] ?? true];
}
function tenant_require(): int {
    mp_import_controller_event('tenant');
    if (($GLOBALS['mp_import_controller_scenario'] ?? '') === 'tenant_refused') {
        throw new RuntimeException('fixture tenant refusal');
    }
    return 7;
}
function db(): object {
    mp_import_controller_event('db', ['session_status' => session_status()]);
    return (object)['fixture' => true];
}
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(
    string $title,
    ?array $user,
    bool $showGlobalAlertCount = true,
    bool $sensitiveResponse = false
): void {
    mp_import_controller_event('layout_header', ['title' => $title, 'sensitive' => $sensitiveResponse]);
    echo '<main data-sensitive="' . ($sensitiveResponse ? 'yes' : 'no') . '">';
}
function layout_footer(bool $sensitiveResponse = false): void {
    mp_import_controller_event('layout_footer', ['sensitive' => $sensitiveResponse]);
    echo '</main>';
}
PHP . "\n" . page_head_source();   // the page head and its row of tabs, exactly as lib/render.php prints them

$surfaceStub = <<<'PHP'
<?php
declare(strict_types=1);
require_once __DIR__ . '/script_library_surface_real.php';
function mp_script_library_import_request(array $post, ?string $rawBody = null): array {
    mp_import_controller_event('parser', [
        'post_keys' => array_keys($post),
        'raw_length' => is_string($rawBody) ? strlen($rawBody) : null,
    ]);
    return mp_script_library_import_request_real($post, $rawBody);
}
function mp_script_library_import_enabled($config): bool {
    $enabled = mp_script_library_import_enabled_real($config);
    mp_import_controller_event('gate', ['enabled' => $enabled]);
    return $enabled;
}
PHP;

$storeStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_positive_id($value): ?int {
    if (is_int($value)) return $value > 0 && $value <= 4294967295 ? $value : null;
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1) return null;
    $id = (int)$value;
    return $id > 0 && $id <= 4294967295 && (string)$id === $value ? $id : null;
}
function mp_community_import($pdo, $publicationId, int $actorId, string $expectedRevision): array {
    mp_import_controller_event('store', [
        'publication_id' => $publicationId,
        'actor_id' => $actorId,
        'catalog_revision' => $expectedRevision,
        'post_keys' => array_keys($_POST),
        'session_status' => session_status(),
    ]);
    if (($GLOBALS['mp_import_controller_scenario'] ?? '') === 'store_throw') {
        throw new RuntimeException('PRIVATE_STORE_EXCEPTION_SENTINEL');
    }
    return [
        'ok' => (bool)($GLOBALS['mp_import_controller_store_ok'] ?? true),
        'reason' => (string)($GLOBALS['mp_import_controller_store_reason'] ?? 'imported'),
        'error' => 'PRIVATE_STORE_ERROR_SENTINEL',
    ];
}
PHP;

$reviewStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_review_token_consume(
    array &$session,
    string $opaqueToken,
    int $tenantId,
    int $userId,
    string $action,
    int $now
): array {
    mp_import_controller_event('consume', [
        'token_shape' => preg_match('/^[0-9a-f]{64}$/D', $opaqueToken) === 1,
        'tenant_id' => $tenantId,
        'uid' => $userId,
        'action' => $action,
        'time_positive' => $now > 0,
        'session_status' => session_status(),
    ]);
    $scenario = (string)($GLOBALS['mp_import_controller_scenario'] ?? '');
    if ($scenario === 'bad_token') return ['ok' => false, 'reason' => 'review_required'];
    if ($scenario === 'bad_binding') {
        return ['ok' => true, 'reason' => 'consumed', 'binding' => [
            'tenant_id' => 7,
            'uid' => 19,
            'action' => 'import',
            'publication_id' => '7',
            'catalog_revision' => str_repeat('d', 64),
            'extra' => 1,
        ]];
    }
    return ['ok' => true, 'reason' => 'consumed', 'binding' => [
        'tenant_id' => 7,
        'uid' => 19,
        'action' => 'import',
        'publication_id' => '18446744073709551615',
        'catalog_revision' => str_repeat('c', 64),
    ]];
}
function mp_community_review_token_exact_keys(array $value, array $expected): bool {
    $actual = array_keys($value);
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    return $actual === $expected;
}
function mp_community_review_token_normalize_evidence(string $action, array $evidence): ?array {
    if ($action !== 'import'
        || array_keys($evidence) !== ['publication_id', 'catalog_revision']
        || !is_string($evidence['publication_id'])
        || preg_match('/^[1-9][0-9]{0,19}$/D', $evidence['publication_id']) !== 1
        || !is_string($evidence['catalog_revision'])
        || preg_match('/^[0-9a-f]{64}$/D', $evidence['catalog_revision']) !== 1) {
        return null;
    }
    return $evidence;
}
PHP;

$auditStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_script_risk_signals(string $body): array { return []; }
PHP;

foreach ([
    'render.php' => $renderStub,
    'script_library_surface.php' => $surfaceStub,
    'script_community_store.php' => $storeStub,
    'script_community_review_token.php' => $reviewStub,
    'script_audit.php' => $auditStub,
] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) !== strlen($contents)) {
        fwrite(STDERR, 'fixture stub write failed: ' . $file . "\n"); exit(2);
    }
}

$worker = <<<'PHP'
<?php
declare(strict_types=1);
define('MP_SCRIPT_LIBRARY_IMPORT_HERMETIC_TEST', true);
$decoded = base64_decode((string)($argv[1] ?? ''), true);
$environment = is_string($decoded) ? json_decode($decoded, true) : null;
if (!is_array($environment)) exit(2);

$GLOBALS['mp_import_controller_events'] = [];
$GLOBALS['mp_import_controller_scenario'] = (string)($environment['scenario'] ?? 'imported');
$GLOBALS['mp_import_controller_gate'] = $environment['gate'] ?? true;
$GLOBALS['mp_import_controller_store_ok'] = $environment['store_ok'] ?? true;
$GLOBALS['mp_import_controller_store_reason'] = $environment['store_reason'] ?? 'imported';
$_SERVER['REQUEST_METHOD'] = (string)($environment['method'] ?? 'POST');
$_SERVER['QUERY_STRING'] = $environment['query'] ?? '';
if (array_key_exists('content_type', $environment) && $environment['content_type'] !== null) {
    $_SERVER['CONTENT_TYPE'] = $environment['content_type'];
}
$_GET = is_array($environment['get'] ?? null) ? $environment['get'] : [];
$_POST = is_array($environment['post'] ?? null) ? $environment['post'] : [];
$_FILES = is_array($environment['files'] ?? null) ? $environment['files'] : [];
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
if (!session_start()) exit(3);
$_SESSION = [];
$_REQUEST = array_merge($_GET, $_POST);
if (!empty($environment['raw_present'])) {
    $GLOBALS['__MP_CLI_INPUT'] = is_string($environment['raw_body'] ?? null)
        ? $environment['raw_body'] : '';
}
$GLOBALS['__MP_SCRIPT_LIBRARY_IMPORT_SESSION_WRITE_CLOSE'] = static function () use ($environment): bool {
    if (!empty($environment['close_fail'])) {
        mp_import_controller_event('session_close_failed', ['status' => session_status()]);
        return false;
    }
    $before = session_status();
    $saved = session_write_close();
    mp_import_controller_event('session_close', [
        'before' => $before,
        'after' => session_status(),
        'saved' => $saved,
    ]);
    return $saved;
};
register_shutdown_function(static function (): void {
    $status = http_response_code();
    if (!is_int($status)) $status = 200;
    $meta = json_encode([
        'status' => $status,
        'events' => $GLOBALS['mp_import_controller_events'] ?? [],
        'final_session_status' => session_status(),
    ], JSON_UNESCAPED_SLASHES);
    fwrite(STDERR, "\n__MP_IMPORT_CONTROLLER_META__" . base64_encode((string)$meta) . "\n");
});
require __DIR__ . '/portal/public/script_library_import.php';
PHP;
if (file_put_contents($root . '/worker.php', $worker) !== strlen($worker)) {
    fwrite(STDERR, "fixture worker write failed\n"); exit(2);
}

$csrf = str_repeat('a', 64);
$reviewToken = str_repeat('b', 64);
$rawBody = 'csrf=' . $csrf . '&action=import&review_token=' . $reviewToken;
$defaults = [
    'method' => 'POST',
    'query' => '',
    'get' => [],
    'post' => ['csrf' => $csrf, 'action' => 'import', 'review_token' => $reviewToken],
    'files' => [],
    'content_type' => 'application/x-www-form-urlencoded',
    'raw_present' => true,
    'raw_body' => $rawBody,
    'scenario' => 'imported',
    'gate' => true,
    'close_fail' => false,
    'store_ok' => true,
    'store_reason' => 'imported',
];

/* 1. The successful route pins the complete ordering and server-held authority handoff. */
$success = slic_run($root, $defaults);
$successEvents = slic_event_names($success);
slic('the real route accepts only the exact POST and returns the non-executing import success page',
    $success['exit'] === 0 && $success['status'] === 200
    && str_contains($success['html'], 'Private copy saved')
    && str_contains($success['html'], 'Import did not run it or approve it for scheduled or automatic use')
    && str_contains($success['html'], 'Administrators can still run a saved copy manually'));
slic('the successful boundary order is auth, parser, CSRF, literal gate, tenant, consume, durable close, DB, store',
    $successEvents === [
        'https', 'admin', 'security_headers', 'parser', 'csrf', 'cfg', 'gate', 'tenant',
        'consume', 'session_close', 'db', 'store', 'layout_header', 'layout_footer',
    ]);
$gateEvent = slic_event($success, 'gate');
$consumeEvent = slic_event($success, 'consume');
$closeEvent = slic_event($success, 'session_close');
$storeEvent = slic_event($success, 'store');
slic('the gate is literal true and consumption receives only current authority plus the import action',
    ($gateEvent['detail']['enabled'] ?? null) === true
    && ($consumeEvent['detail'] ?? null) === [
        'token_shape' => true,
        'tenant_id' => 7,
        'uid' => 19,
        'action' => 'import',
        'time_positive' => true,
        'session_status' => PHP_SESSION_ACTIVE,
    ]);
slic('post-auth import database and store are reached only after a real active-to-closed transition',
    ($closeEvent['detail'] ?? null) === [
        'before' => PHP_SESSION_ACTIVE,
        'after' => PHP_SESSION_NONE,
        'saved' => true,
    ]
    && ($storeEvent['detail']['publication_id'] ?? null) === '18446744073709551615'
    && ($storeEvent['detail']['actor_id'] ?? null) === 19
    && ($storeEvent['detail']['catalog_revision'] ?? null) === str_repeat('c', 64)
    && ($storeEvent['detail']['post_keys'] ?? null) === ['csrf', 'action', 'review_token']
    && ($storeEvent['detail']['session_status'] ?? null) === PHP_SESSION_NONE);
slic('the response reflects no CSRF, review token, publication id, revision, or private store detail',
    !str_contains($success['html'], $csrf)
    && !str_contains($success['html'], $reviewToken)
    && !str_contains($success['html'], '18446744073709551615')
    && !str_contains($success['html'], str_repeat('c', 64))
    && !str_contains($success['html'], 'PRIVATE_STORE'));

/* 2. Authentication precedes the method refusal, and POST is the only accepted method. */
foreach (['GET', 'HEAD', 'PUT', 'DELETE'] as $method) {
    $run = slic_run($root, $defaults, ['method' => $method]);
    $events = slic_event_names($run);
    slic("$method is refused after HTTPS and admin authentication and before parser/store reachability",
        $run['status'] === 405
        && $events === ['https', 'admin', 'security_headers', 'layout_header', 'layout_footer']
        && str_contains($run['html'], 'Import request refused')
        && !in_array('parser', $events, true) && !in_array('store', $events, true));
}

/* 3. Transport envelope: empty query/GET/FILES, exact content type, and bounded non-null raw bytes. */
$transportRefusals = [
    'nonempty raw query' => ['query' => 'publication=7'],
    'nonempty parsed GET' => ['get' => ['publication' => '7']],
    'uploaded file' => ['files' => ['payload' => ['name' => 'x']]],
    'content-type parameters' => ['content_type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
    'wrong content type' => ['content_type' => 'application/json'],
    'missing content type' => ['content_type' => null],
    'missing raw body' => ['raw_present' => false],
    'oversized raw body' => ['raw_body' => str_repeat('x', 513)],
];
foreach ($transportRefusals as $label => $overrides) {
    $run = slic_run($root, $defaults, $overrides);
    $events = slic_event_names($run);
    slic("$label is a fixed 400 before parser, CSRF, import DB, or store",
        $run['status'] === 400 && str_contains($run['html'], 'The import request is invalid.')
        && !in_array('parser', $events, true) && !in_array('csrf', $events, true)
        && !in_array('db', $events, true) && !in_array('store', $events, true));
}
$atBound = slic_run($root, $defaults, ['raw_body' => str_repeat('x', 512)]);
slic('a non-null body at the exact 512-byte transport bound reaches the strict parser and is then refused',
    $atBound['status'] === 400 && in_array('parser', slic_event_names($atBound), true)
    && !in_array('csrf', slic_event_names($atBound), true));

/* 4. Parser, CSRF, gate, tenant, token, and durable-close refusals stop at their exact boundary. */
$invalidPost = $defaults['post'];
$invalidPost['publication_id'] = '9223372036854775808';
$invalidPost['catalog_revision'] = str_repeat('e', 64);
$invalidRaw = $rawBody . '&publication_id=9223372036854775808&catalog_revision=' . str_repeat('e', 64);
$invalid = slic_run($root, $defaults, ['post' => $invalidPost, 'raw_body' => $invalidRaw]);
$invalidEvents = slic_event_names($invalid);
slic('caller-supplied publication and revision authority are rejected by the parser before CSRF/consume/store',
    $invalid['status'] === 400 && in_array('parser', $invalidEvents, true)
    && !in_array('csrf', $invalidEvents, true) && !in_array('consume', $invalidEvents, true)
    && !in_array('store', $invalidEvents, true)
    && !str_contains($invalid['html'], '9223372036854775808')
    && !str_contains($invalid['html'], str_repeat('e', 64)));

$arrayPost = ['csrf' => [$csrf], 'action' => 'import', 'review_token' => $reviewToken];
$arrayCsrf = slic_run($root, $defaults, ['post' => $arrayPost]);
slic('an array-valued CSRF field is refused by the parser before hash comparison or store reachability',
    $arrayCsrf['status'] === 400
    && slic_event_names($arrayCsrf) === [
        'https', 'admin', 'security_headers', 'parser', 'layout_header', 'layout_footer',
    ]);

$badCsrf = slic_run($root, $defaults, ['scenario' => 'bad_csrf']);
slic('bad CSRF stops before configuration gate, tenant, consume, import database, and store',
    $badCsrf['status'] === 403
    && slic_event_names($badCsrf) === ['https', 'admin', 'security_headers', 'parser', 'csrf_refused']);

foreach ([false, 1, 'true'] as $gateValue) {
    $gateOff = slic_run($root, $defaults, ['gate' => $gateValue]);
    $events = slic_event_names($gateOff);
    slic('only literal-true configuration opens the import gate: ' . var_export($gateValue, true),
        $gateOff['status'] === 503 && str_contains($gateOff['html'], 'Community import is off')
        && in_array('gate', $events, true) && !in_array('tenant', $events, true)
        && !in_array('consume', $events, true) && !in_array('store', $events, true));
}

$tenantRefused = slic_run($root, $defaults, ['scenario' => 'tenant_refused']);
slic('tenant refusal happens after the gate and before token consumption or store reachability',
    $tenantRefused['status'] === 403
    && slic_event_names($tenantRefused) === [
        'https', 'admin', 'security_headers', 'parser', 'csrf', 'cfg', 'gate', 'tenant',
        'layout_header', 'layout_footer',
    ]);
$actorInvalid = slic_run($root, $defaults, ['scenario' => 'actor_invalid']);
slic('a noncanonical authenticated actor is refused before token consumption or store reachability',
    $actorInvalid['status'] === 403 && !in_array('consume', slic_event_names($actorInvalid), true)
    && !in_array('store', slic_event_names($actorInvalid), true));

$badToken = slic_run($root, $defaults, ['scenario' => 'bad_token']);
$badTokenEvents = slic_event_names($badToken);
$badTokenConsumeAt = array_search('consume', $badTokenEvents, true);
$badTokenCloseAt = array_search('session_close', $badTokenEvents, true);
slic('a bad review token is durably closed and receives fixed 409 without post-auth import storage',
    $badToken['status'] === 409 && str_contains($badToken['html'], 'Review required')
    && $badTokenConsumeAt !== false && $badTokenCloseAt !== false
    && $badTokenConsumeAt < $badTokenCloseAt
    && !in_array('db', $badTokenEvents, true) && !in_array('store', $badTokenEvents, true));

$badBinding = slic_run($root, $defaults, ['scenario' => 'bad_binding']);
slic('a malformed consumed binding is a fixed refusal with no post-auth import database/store call',
    $badBinding['status'] === 503 && str_contains($badBinding['html'], 'Import temporarily unavailable')
    && !in_array('db', slic_event_names($badBinding), true)
    && !in_array('store', slic_event_names($badBinding), true));

$closeFailure = slic_run($root, $defaults, ['close_fail' => true]);
$closeFailureEvents = slic_event_names($closeFailure);
$closeFailureConsumeAt = array_search('consume', $closeFailureEvents, true);
$closeFailureCloseAt = array_search('session_close_failed', $closeFailureEvents, true);
slic('forced durable-close failure occurs after consume and prevents post-auth import storage',
    $closeFailure['status'] === 503
    && $closeFailureConsumeAt !== false && $closeFailureCloseAt !== false
    && $closeFailureConsumeAt < $closeFailureCloseAt
    && !in_array('db', $closeFailureEvents, true) && !in_array('store', $closeFailureEvents, true));

/* 5. Store outcomes map to fixed response buckets; only the two idempotent import reasons are positive. */
$already = slic_run($root, $defaults, ['store_reason' => 'already_imported']);
slic('already_imported is the only second positive outcome and remains a non-executing 200 response',
    $already['status'] === 200 && str_contains($already['html'], 'Private copy already exists')
    && str_contains($already['html'], 'Import did not run it or approve it for scheduled or automatic use'));

$mapped = [
    ['not_visible', 409, 'Publication unavailable'],
    ['publication_missing', 409, 'Publication unavailable'],
    ['revision_mismatch', 409, 'Publication unavailable'],
    ['source_withdrawn', 409, 'Publication unavailable'],
    ['catalog_conflict', 409, 'Private copy not saved'],
    ['name_conflict', 409, 'Private copy not saved'],
    ['upgrade_required', 409, 'Upgrade confirmation required'],
    ['stale_local', 409, 'Upgrade confirmation required'],
    ['actor_not_admin', 403, 'active tenant administrator'],
    ['tenant_inactive', 403, 'active tenant administrator'],
    ['tenant_mismatch', 403, 'active tenant administrator'],
    ['storage_unavailable', 503, 'Import temporarily unavailable'],
    ['unknown_private_reason', 503, 'Import temporarily unavailable'],
];
$allMappingsFixed = true;
foreach ($mapped as [$reason, $status, $copy]) {
    $run = slic_run($root, $defaults, [
        'store_ok' => false,
        'store_reason' => $reason,
    ]);
    if ($run['status'] !== $status || !str_contains($run['html'], $copy)
        || str_contains($run['html'], 'PRIVATE_STORE_ERROR_SENTINEL')) {
        $allMappingsFixed = false;
        break;
    }
}
slic('every allowlisted store refusal maps to its fixed status/copy and unknown detail falls back to 503',
    $allMappingsFixed);

$falseImported = slic_run($root, $defaults, ['store_ok' => false, 'store_reason' => 'imported']);
$unexpectedSuccess = slic_run($root, $defaults, ['store_ok' => true, 'store_reason' => 'published']);
$throwingStore = slic_run($root, $defaults, ['scenario' => 'store_throw']);
slic('false imported, unexpected successful reasons, and thrown private errors never produce positive copy',
    $falseImported['status'] === 503 && $unexpectedSuccess['status'] === 503
    && $throwingStore['status'] === 503
    && !str_contains($falseImported['html'] . $unexpectedSuccess['html'] . $throwingStore['html'],
        'Private copy saved')
    && !str_contains($throwingStore['html'], 'PRIVATE_STORE_EXCEPTION_SENTINEL'));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
