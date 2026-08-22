<?php
/**
 * Native file-session proof for the import-only Script Community action route.
 *
 * This test runs the real controller in isolated PHP processes. Both race workers use the same
 * native file session, CSRF value, and opaque review token. The winning request pauses at the
 * store boundary so the replay must observe the durably burned token while the winner is still
 * alive. A separate hermetic session-close failure proves no post-auth import database/store call is reachable.
 *
 *   php portal/tests/script_community_import_session_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/script_community_review_token.php';

$pass = 0;
$fail = 0;
function scist(string $name, bool $condition): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

/** @return array{exit:int,stdout:string,stderr:string,meta:array<string,mixed>} */
function scist_finish_process($process, array $pipes, int $timeoutMs): array
{
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + ($timeoutMs / 1000);
    $timedOut = false;
    $knownExit = null;
    do {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!is_array($status) || empty($status['running'])) {
            if (is_array($status) && is_int($status['exitcode'] ?? null) && $status['exitcode'] >= 0) {
                $knownExit = $status['exitcode'];
            }
            break;
        }
        if (microtime(true) >= $deadline) { $timedOut = true; break; }
        usleep(10_000);
    } while (true);

    if ($timedOut) {
        proc_terminate($process);
        usleep(50_000);
    }
    $stdout .= (string)stream_get_contents($pipes[1]);
    $stderr .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closedExit = proc_close($process);
    $exit = $knownExit ?? $closedExit;

    $meta = [];
    if (preg_match('/__MP_IMPORT_SESSION_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) === 1) {
        $decoded = base64_decode($match[1], true);
        $candidate = is_string($decoded) ? json_decode($decoded, true) : null;
        if (is_array($candidate)) $meta = $candidate;
    }
    return [
        'exit' => $timedOut ? -1 : $exit,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'meta' => $meta,
    ];
}

/** @return array{process:resource,pipes:array<int,resource>} */
function scist_start_process(string $worker, string $sessionId, string $scenario, string $body, string $cwd): array
{
    $process = proc_open(
        [PHP_BINARY, $worker, $sessionId, $scenario],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd
    );
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    return ['process' => $process, 'pipes' => $pipes];
}

function scist_wait_for_file(string $path, int $timeoutMs): bool
{
    $deadline = microtime(true) + ($timeoutMs / 1000);
    do {
        clearstatcache(true, $path);
        if (is_file($path)) return true;
        usleep(10_000);
    } while (microtime(true) < $deadline);
    return false;
}

/** @return list<string> */
function scist_event_names(array $run): array
{
    $events = $run['meta']['events'] ?? null;
    if (!is_array($events)) return [];
    $names = [];
    foreach ($events as $event) {
        if (is_array($event) && is_string($event['name'] ?? null)) $names[] = $event['name'];
    }
    return $names;
}

function scist_seed_session(
    string $sessionId,
    string $csrf,
    string $unrelatedKey,
    string $unrelatedValue,
    string $publicationId,
    string $revision
): string {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    session_id($sessionId);
    if (!session_start()) throw new RuntimeException('fixture session seed failed');
    $_SESSION = [
        'uid' => 19,
        'csrf' => $csrf,
        $unrelatedKey => $unrelatedValue,
    ];
    $issued = mp_community_review_token_issue(
        $_SESSION,
        7,
        19,
        'import',
        ['publication_id' => $publicationId, 'catalog_revision' => $revision],
        time()
    );
    $token = $issued['token'] ?? null;
    if (empty($issued['ok']) || !is_string($token) || preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
        throw new RuntimeException('fixture review token unavailable');
    }
    if (!session_write_close()) throw new RuntimeException('fixture session seed save failed');
    return $token;
}

/** @return array<string,mixed> */
function scist_read_session(string $sessionId): array
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    session_id($sessionId);
    if (!session_start()) throw new RuntimeException('fixture session read failed');
    $snapshot = $_SESSION;
    if (!session_write_close()) throw new RuntimeException('fixture session read save failed');
    return is_array($snapshot) ? $snapshot : [];
}

$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $tempParent . DIRECTORY_SEPARATOR . 'mp-community-import-session-' . bin2hex(random_bytes(8));
foreach (['portal/public', 'portal/lib', 'sessions', 'barrier'] as $directory) {
    if (!mkdir($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory), 0700, true)) {
        fwrite(STDERR, "fixture create failed\n"); exit(2);
    }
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
$copies = [
    $portal . '/public/script_library_import.php' => $root . '/portal/public/script_library_import.php',
    $portal . '/lib/script_library_surface.php' => $root . '/portal/lib/script_library_surface.php',
    $portal . '/lib/script_community_review_token.php' => $root . '/portal/lib/script_community_review_token.php',
    $portal . '/lib/script_community.php' => $root . '/portal/lib/script_community.php',
];
foreach ($copies as $source => $target) {
    if (!is_file($source) || !copy($source, $target)) {
        fwrite(STDERR, 'fixture copy failed: ' . basename($source) . "\n"); exit(2);
    }
}

$renderStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_import_fixture_event(string $name, array $detail = []): void {
    $GLOBALS['mp_import_fixture_events'][] = ['name' => $name, 'detail' => $detail];
}
function session_start_secure(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    if (!session_start()) throw new RuntimeException('fixture session start failed');
    mp_import_fixture_event('session_started');
}
function enforce_https(): void { mp_import_fixture_event('https'); }
function require_admin(?string $returnTo = null): array {
    session_start_secure();
    mp_import_fixture_event('admin');
    return ['id' => 19, 'tenant_id' => 7, 'role' => 'admin', 'username' => 'fixture-admin'];
}
function security_headers(): void { mp_import_fixture_event('security_headers'); }
function cfg(string $key, $default = null) {
    if ($key === 'script_community') return ['import_enabled' => true];
    return $default;
}
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true, bool $sensitiveResponse = false): void {
    mp_import_fixture_event('layout_header', ['sensitive' => $sensitiveResponse]);
    echo '<!doctype html><main>';
}
function layout_footer(bool $sensitiveResponse = false): void {
    mp_import_fixture_event('layout_footer', ['sensitive' => $sensitiveResponse]);
    echo '</main>';
}
function csrf_check(): void {
    session_start_secure();
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !is_string($_SESSION['csrf'] ?? null)
        || !hash_equals((string)$_SESSION['csrf'], $sent)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
    mp_import_fixture_event('csrf');
}
function tenant_require(): int { mp_import_fixture_event('tenant'); return 7; }
function db(): object {
    mp_import_fixture_event('db', ['session_status' => session_status()]);
    return (object)['fixture' => true];
}
PHP;

$storeStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_import($pdo, $publicationId, int $actorId, string $expectedRevision): array {
    $argumentsOk = is_string($publicationId)
        && $publicationId === '18446744073709551615'
        && $actorId === 19
        && $expectedRevision === str_repeat('c', 64);
    mp_import_fixture_event('store', [
        'session_status' => session_status(),
        'arguments_ok' => $argumentsOk,
    ]);
    $barrier = (string)($GLOBALS['mp_import_fixture_barrier'] ?? '');
    if ($barrier === '') throw new RuntimeException('fixture barrier unavailable');
    file_put_contents($barrier . '/store_calls.log', "store\n", FILE_APPEND | LOCK_EX);
    file_put_contents($barrier . '/store_entered.json', json_encode([
        'session_status' => session_status(),
        'arguments_ok' => $argumentsOk,
    ], JSON_UNESCAPED_SLASHES), LOCK_EX);
    $deadline = microtime(true) + 10;
    while (!is_file($barrier . '/release_store') && microtime(true) < $deadline) usleep(10_000);
    if (!is_file($barrier . '/release_store')) throw new RuntimeException('fixture store release unavailable');
    return [
        'ok' => true,
        'reason' => 'imported',
        'script_id' => 501,
        'publication_id' => (string)$publicationId,
    ];
}
PHP;

$auditStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_script_risk_signals(string $body): array { return []; }
PHP;

foreach ([
    'render.php' => $renderStub,
    'script_community_store.php' => $storeStub,
    'script_audit.php' => $auditStub,
] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) === false) {
        fwrite(STDERR, "fixture stub write failed\n"); exit(2);
    }
}

$worker = <<<'PHP'
<?php
declare(strict_types=1);
define('MP_SCRIPT_LIBRARY_IMPORT_HERMETIC_TEST', true);
$sessionId = (string)($argv[1] ?? '');
$scenario = (string)($argv[2] ?? '');
if ($sessionId === '' || !in_array($scenario, ['race', 'write_fail'], true)) exit(2);
ini_set('session.save_handler', 'files');
ini_set('session.save_path', __DIR__ . '/sessions');
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.use_strict_mode', '0');
ini_set('session.cache_limiter', '');
ini_set('session.lazy_write', '0');
ini_set('session.gc_probability', '0');
session_name('EIGHTWEST_RMM');
session_id($sessionId);

$rawBody = (string)stream_get_contents(STDIN);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTPS'] = 'on';
$_SERVER['QUERY_STRING'] = '';
$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
$_SERVER['CONTENT_LENGTH'] = (string)strlen($rawBody);
$_GET = [];
$_FILES = [];
parse_str($rawBody, $_POST);
$_REQUEST = $_POST;
$GLOBALS['__MP_CLI_INPUT'] = $rawBody;
$GLOBALS['mp_import_fixture_events'] = [];
$GLOBALS['mp_import_fixture_barrier'] = __DIR__ . '/barrier';
$GLOBALS['__MP_SCRIPT_LIBRARY_IMPORT_SESSION_WRITE_CLOSE'] = static function () use ($scenario): bool {
    if ($scenario === 'write_fail') {
        mp_import_fixture_event('session_close_forced_failure', ['session_status' => session_status()]);
        return false;
    }
    $saved = session_write_close();
    mp_import_fixture_event('session_closed', [
        'saved' => $saved,
        'session_status' => session_status(),
    ]);
    return $saved;
};
register_shutdown_function(static function (): void {
    $status = http_response_code();
    if (!is_int($status)) $status = 200;
    $meta = json_encode([
        'status' => $status,
        'events' => $GLOBALS['mp_import_fixture_events'] ?? [],
        'final_session_status' => session_status(),
    ], JSON_UNESCAPED_SLASHES);
    fwrite(STDERR, "\n__MP_IMPORT_SESSION_META__" . base64_encode((string)$meta) . "\n");
});
require __DIR__ . '/portal/public/script_library_import.php';
PHP;
if (file_put_contents($root . '/worker.php', $worker) === false) {
    fwrite(STDERR, "fixture worker write failed\n"); exit(2);
}

ini_set('session.save_handler', 'files');
ini_set('session.save_path', $root . '/sessions');
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.use_strict_mode', '0');
ini_set('session.cache_limiter', '');
ini_set('session.lazy_write', '0');
ini_set('session.gc_probability', '0');
session_name('EIGHTWEST_RMM');

$csrf = str_repeat('a', 64);
$publication = '18446744073709551615';
$revision = str_repeat('c', 64);
$raceSessionId = 'mptest' . substr(hash('sha256', $root . ':race'), 0, 20);
$raceToken = scist_seed_session(
    $raceSessionId,
    $csrf,
    'unrelated_race_key',
    'preserve-race-value',
    $publication,
    $revision
);
$raceBody = 'csrf=' . $csrf . '&action=import&review_token=' . $raceToken;
$raceSessionFile = $root . '/sessions/sess_' . $raceSessionId;
$seededBytes = is_file($raceSessionFile) ? (string)file_get_contents($raceSessionFile) : '';
scist('the native session stores only the review-token digest, never the raw opaque value',
    $seededBytes !== '' && !str_contains($seededBytes, $raceToken)
    && str_contains($seededBytes, hash('sha256', $raceToken)));

$winner = scist_start_process($root . '/worker.php', $raceSessionId, 'race', $raceBody, $root);
$entered = scist_wait_for_file($root . '/barrier/store_entered.json', 8_000);
scist('the first request reaches the store boundary while it remains alive', $entered);

$replay = scist_start_process($root . '/worker.php', $raceSessionId, 'race', $raceBody, $root);
$replayRun = scist_finish_process($replay['process'], $replay['pipes'], 5_000);
$callsBeforeRelease = is_file($root . '/barrier/store_calls.log')
    ? file($root . '/barrier/store_calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
    : [];
scist('the same-session replay completes while the winning store call is still paused',
    $entered && $replayRun['exit'] !== -1 && !is_file($root . '/barrier/release_store'));
scist('the replay observes the durable burn and never reaches a post-auth import database or store call',
    !in_array('db', scist_event_names($replayRun), true)
    && !in_array('store', scist_event_names($replayRun), true)
    && is_array($callsBeforeRelease) && count($callsBeforeRelease) === 1);

$enteredMeta = is_file($root . '/barrier/store_entered.json')
    ? json_decode((string)file_get_contents($root . '/barrier/store_entered.json'), true)
    : null;
scist('the winning request closes its session successfully before calling the exact bound import',
    is_array($enteredMeta)
    && ($enteredMeta['session_status'] ?? null) === PHP_SESSION_NONE
    && ($enteredMeta['arguments_ok'] ?? null) === true);

file_put_contents($root . '/barrier/release_store', "release\n", LOCK_EX);
$winnerRun = scist_finish_process($winner['process'], $winner['pipes'], 8_000);
$winnerEvents = scist_event_names($winnerRun);
$closeAt = array_search('session_closed', $winnerEvents, true);
$dbAt = array_search('db', $winnerEvents, true);
$storeAt = array_search('store', $winnerEvents, true);
scist('the controller event order is consume-save, then database bootstrap, then one store call',
    $closeAt !== false && $dbAt !== false && $storeAt !== false
    && $closeAt < $dbAt && $dbAt < $storeAt);

$allCalls = is_file($root . '/barrier/store_calls.log')
    ? file($root . '/barrier/store_calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
    : [];
scist('two real same-session POST processes produce exactly one import-store invocation',
    $winnerRun['exit'] !== -1 && is_array($allCalls) && count($allCalls) === 1);
scist('neither controller result artifact reflects the opaque review token',
    !str_contains($winnerRun['stdout'] . $winnerRun['stderr'], $raceToken)
    && !str_contains($replayRun['stdout'] . $replayRun['stderr'], $raceToken));

$raceSession = scist_read_session($raceSessionId);
scist('the token burn is durable and an unrelated same-session value survives both requests',
    ($raceSession[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []
    && ($raceSession['unrelated_race_key'] ?? null) === 'preserve-race-value'
    && ($raceSession['csrf'] ?? null) === $csrf);

$failureSessionId = 'mptest' . substr(hash('sha256', $root . ':failure'), 0, 20);
$failureToken = scist_seed_session(
    $failureSessionId,
    $csrf,
    'unrelated_failure_key',
    'preserve-failure-value',
    $publication,
    $revision
);
$failureBody = 'csrf=' . $csrf . '&action=import&review_token=' . $failureToken;
$failure = scist_start_process($root . '/worker.php', $failureSessionId, 'write_fail', $failureBody, $root);
$failureRun = scist_finish_process($failure['process'], $failure['pipes'], 5_000);
$callsAfterFailure = is_file($root . '/barrier/store_calls.log')
    ? file($root . '/barrier/store_calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
    : [];
$failureEvents = scist_event_names($failureRun);
scist('an explicit session-write failure prevents post-auth import database/store reachability',
    in_array('session_close_forced_failure', $failureEvents, true)
    && !in_array('db', $failureEvents, true)
    && !in_array('store', $failureEvents, true)
    && is_array($callsAfterFailure) && count($callsAfterFailure) === 1);
scist('the session-write failure response does not reflect the opaque review token',
    !str_contains($failureRun['stdout'] . $failureRun['stderr'], $failureToken));
$failureSession = scist_read_session($failureSessionId);
scist('the forced failure path preserves unrelated session data',
    ($failureSession['unrelated_failure_key'] ?? null) === 'preserve-failure-value'
    && ($failureSession['csrf'] ?? null) === $csrf);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
