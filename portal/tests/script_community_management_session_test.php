<?php
/** Native same-session replay proof for Community publish, owner-withdraw, and confirmed-upgrade controllers. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/script_community_review_token.php';

$pass = 0; $fail = 0;
function scms(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "  ok  $name\n"; } else { $fail++; echo "FAIL  $name\n"; } }
function scms_wait(string $path, int $timeoutMs): bool {
    $deadline = microtime(true) + $timeoutMs / 1000;
    do { clearstatcache(true, $path); if (is_file($path)) return true; usleep(10_000); } while (microtime(true) < $deadline);
    return false;
}
function scms_start(string $worker, string $sessionId, string $action, string $body, string $cwd): array {
    $process = proc_open([PHP_BINARY, $worker, $sessionId, $action],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) throw new RuntimeException('fixture process unavailable');
    fwrite($pipes[0], $body); fclose($pipes[0]); return compact('process', 'pipes');
}
function scms_finish($process, array $pipes, int $timeoutMs): array {
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $stdout = ''; $stderr = ''; $deadline = microtime(true) + $timeoutMs / 1000; $timedOut = false; $knownExit = null;
    do {
        $stdout .= (string)stream_get_contents($pipes[1]); $stderr .= (string)stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!is_array($status) || empty($status['running'])) {
            if (is_array($status) && is_int($status['exitcode'] ?? null) && $status['exitcode'] >= 0) $knownExit = $status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) { $timedOut = true; break; }
        usleep(10_000);
    } while (true);
    if ($timedOut) { proc_terminate($process); usleep(50_000); }
    $stdout .= (string)stream_get_contents($pipes[1]); $stderr .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $closed = proc_close($process);
    $meta = [];
    if (preg_match('/__MP_MANAGEMENT_SESSION_META__([A-Za-z0-9+\/=]+)/', $stderr, $match) === 1) {
        $decoded = base64_decode($match[1], true); $candidate = is_string($decoded) ? json_decode($decoded, true) : null;
        if (is_array($candidate)) $meta = $candidate;
    }
    return ['exit' => $timedOut ? -1 : ($knownExit ?? $closed), 'stdout' => $stdout, 'stderr' => $stderr, 'meta' => $meta];
}
function scms_names(array $run): array {
    return array_map(static fn (array $event): string => (string)($event['name'] ?? ''), $run['meta']['events'] ?? []);
}
function scms_session(string $sessionId): array {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    session_id($sessionId); if (!session_start()) throw new RuntimeException('session read failed');
    $snapshot = $_SESSION; session_write_close(); return is_array($snapshot) ? $snapshot : [];
}

$parent = realpath(sys_get_temp_dir());
if ($parent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $parent . DIRECTORY_SEPARATOR . 'mp-community-management-session-' . bin2hex(random_bytes(8));
foreach (['portal/public', 'portal/lib', 'sessions', 'barrier'] as $directory) {
    if (!mkdir($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory), 0700, true)) {
        fwrite(STDERR, "fixture create failed\n"); exit(2);
    }
}
register_shutdown_function(static function () use ($root, $parent): void {
    $real = realpath($root);
    if ($real === false
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $parent) . '/')) return;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($real);
});
$portal = dirname(__DIR__);
$copies = [
    $portal . '/public/script_library_publish.php' => $root . '/portal/public/script_library_publish.php',
    $portal . '/public/script_library_withdraw.php' => $root . '/portal/public/script_library_withdraw.php',
    $portal . '/public/script_library_upgrade.php' => $root . '/portal/public/script_library_upgrade.php',
    $portal . '/lib/script_library_surface.php' => $root . '/portal/lib/script_library_surface.php',
    $portal . '/lib/script_community_review_token.php' => $root . '/portal/lib/script_community_review_token.php',
    $portal . '/lib/script_community.php' => $root . '/portal/lib/script_community.php',
];
foreach ($copies as $source => $target) if (!copy($source, $target)) { fwrite(STDERR, "fixture copy failed\n"); exit(2); }

$renderStub = <<<'PHP'
<?php
declare(strict_types=1);
function scms_event(string $name, array $detail = []): void { $GLOBALS['scms_events'][] = ['name' => $name, 'detail' => $detail]; }
function session_start_secure(): void { if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); scms_event('session_started'); } }
function enforce_https(): void { scms_event('https'); }
function require_admin(?string $returnTo = null): array { session_start_secure(); scms_event('admin'); return ['id' => 19, 'role' => 'admin']; }
function security_headers(): void { scms_event('security_headers'); }
function cfg(string $key, $default = null) {
    return $key === 'script_community' ? ['publish_enabled' => true, 'upgrade_enabled' => true] : $default;
}
function csrf_check(): void {
    session_start_secure(); $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !is_string($_SESSION['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $sent)) { http_response_code(403); exit('Invalid CSRF token.'); }
    scms_event('csrf');
}
function tenant_require(): int { scms_event('tenant'); return 7; }
function db(): object { scms_event('db', ['session_status' => session_status()]); return (object)['fixture' => true]; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true, bool $sensitiveResponse = false): void { scms_event('layout_header'); echo '<main>'; }
function layout_footer(bool $sensitiveResponse = false): void { scms_event('layout_footer'); echo '</main>'; }
PHP;
$storeStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_community_publish($pdo, int $sourceId, int $actorId, string $fingerprint): array {
    $ok = $sourceId === 42 && $actorId === 19 && $fingerprint === str_repeat('d', 64);
    return scms_store_barrier('publish', $ok, ['ok' => true, 'reason' => 'published']);
}
function mp_community_withdraw($pdo, $publicationId, int $actorId, string $revision, string $reason): array {
    $ok = $publicationId === '18446744073709551615' && $actorId === 19
        && $revision === str_repeat('e', 64) && $reason === 'Withdrawn because of a safety concern.';
    return scms_store_barrier('withdraw', $ok, ['ok' => true, 'reason' => 'withdrawn']);
}
function mp_community_upgrade(
    $pdo,
    int $scriptId,
    $publicationId,
    int $actorId,
    string $localFingerprint,
    string $revision,
    bool $confirmed
): array {
    $ok = $scriptId === 55 && $publicationId === '18446744073709551614' && $actorId === 19
        && $localFingerprint === str_repeat('f', 64) && $revision === str_repeat('c', 64)
        && $confirmed === true;
    return scms_store_barrier('upgrade', $ok, ['ok' => true, 'reason' => 'upgraded']);
}
function scms_store_barrier(string $action, bool $argumentsOk, array $result): array {
    scms_event('store', ['action' => $action, 'arguments_ok' => $argumentsOk, 'session_status' => session_status()]);
    $barrier = (string)$GLOBALS['scms_barrier'];
    file_put_contents($barrier . '/' . $action . '_calls.log', "store\n", FILE_APPEND | LOCK_EX);
    file_put_contents($barrier . '/' . $action . '_entered.json', json_encode([
        'arguments_ok' => $argumentsOk, 'session_status' => session_status(),
    ], JSON_UNESCAPED_SLASHES), LOCK_EX);
    $deadline = microtime(true) + 10;
    while (!is_file($barrier . '/release_' . $action) && microtime(true) < $deadline) usleep(10_000);
    if (!is_file($barrier . '/release_' . $action)) throw new RuntimeException('release unavailable');
    return $result;
}
PHP;
$auditStub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_script_risk_signals(string $body): array { return []; }
PHP;
foreach (['render.php' => $renderStub, 'script_community_store.php' => $storeStub, 'script_audit.php' => $auditStub] as $file => $contents) {
    if (file_put_contents($root . '/portal/lib/' . $file, $contents) === false) { fwrite(STDERR, "stub write failed\n"); exit(2); }
}
$worker = <<<'PHP'
<?php
declare(strict_types=1);
$sessionId = (string)($argv[1] ?? ''); $action = (string)($argv[2] ?? '');
if ($sessionId === '' || !in_array($action, ['publish', 'withdraw', 'upgrade'], true)) exit(2);
$testConstant = match ($action) {
    'publish' => 'MP_SCRIPT_LIBRARY_PUBLISH_HERMETIC_TEST',
    'withdraw' => 'MP_SCRIPT_LIBRARY_WITHDRAW_HERMETIC_TEST',
    default => 'MP_SCRIPT_LIBRARY_UPGRADE_HERMETIC_TEST',
};
define($testConstant, true);
ini_set('session.save_handler', 'files'); ini_set('session.save_path', __DIR__ . '/sessions');
ini_set('session.use_cookies', '0'); ini_set('session.use_only_cookies', '0'); ini_set('session.use_strict_mode', '0');
ini_set('session.cache_limiter', ''); ini_set('session.lazy_write', '0'); ini_set('session.gc_probability', '0');
session_name('EIGHTWEST_RMM'); session_id($sessionId);
$raw = (string)stream_get_contents(STDIN);
$_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['QUERY_STRING'] = ''; $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
$_GET = []; $_FILES = []; parse_str($raw, $_POST); $_REQUEST = $_POST; $GLOBALS['__MP_CLI_INPUT'] = $raw;
$GLOBALS['scms_events'] = []; $GLOBALS['scms_barrier'] = __DIR__ . '/barrier';
$closer = static function (): bool { $saved = session_write_close(); scms_event('session_closed', ['saved' => $saved, 'status' => session_status()]); return $saved; };
$GLOBALS['__MP_SCRIPT_LIBRARY_PUBLISH_SESSION_WRITE_CLOSE'] = $closer;
$GLOBALS['__MP_SCRIPT_LIBRARY_WITHDRAW_SESSION_WRITE_CLOSE'] = $closer;
$GLOBALS['__MP_SCRIPT_LIBRARY_UPGRADE_SESSION_WRITE_CLOSE'] = $closer;
register_shutdown_function(static function (): void {
    $status = http_response_code(); if (!is_int($status)) $status = 200;
    fwrite(STDERR, "\n__MP_MANAGEMENT_SESSION_META__" . base64_encode((string)json_encode([
        'status' => $status, 'events' => $GLOBALS['scms_events'],
    ], JSON_UNESCAPED_SLASHES)) . "\n");
});
require __DIR__ . '/portal/public/script_library_' . $action . '.php';
PHP;
if (file_put_contents($root . '/worker.php', $worker) === false) { fwrite(STDERR, "worker write failed\n"); exit(2); }

ini_set('session.save_handler', 'files'); ini_set('session.save_path', $root . '/sessions');
ini_set('session.use_cookies', '0'); ini_set('session.use_only_cookies', '0'); ini_set('session.use_strict_mode', '0');
ini_set('session.cache_limiter', ''); ini_set('session.lazy_write', '0'); ini_set('session.gc_probability', '0');
session_name('EIGHTWEST_RMM');
$csrf = str_repeat('a', 64);
foreach (['publish', 'withdraw', 'upgrade'] as $action) {
    $sessionId = 'mptest' . substr(hash('sha256', $root . ':' . $action), 0, 20);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    session_id($sessionId); session_start();
    $_SESSION = ['uid' => 19, 'csrf' => $csrf, 'unrelated_' . $action => 'preserved'];
    $evidence = match ($action) {
        'publish' => ['source_script_id' => 42, 'source_fingerprint' => str_repeat('d', 64)],
        'withdraw' => ['publication_id' => '18446744073709551615', 'catalog_revision' => str_repeat('e', 64)],
        default => [
            'local_script_id' => 55,
            'publication_id' => '18446744073709551614',
            'local_fingerprint' => str_repeat('f', 64),
            'catalog_revision' => str_repeat('c', 64),
        ],
    };
    $issued = mp_community_review_token_issue($_SESSION, 7, 19, $action, $evidence, time());
    $token = $issued['token'] ?? null;
    if (!is_string($token)) throw new RuntimeException('token unavailable');
    session_write_close();
    $sessionFile = $root . '/sessions/sess_' . $sessionId;
    $bytes = is_file($sessionFile) ? (string)file_get_contents($sessionFile) : '';
    scms("$action session stores the digest but never the opaque token", $bytes !== ''
        && str_contains($bytes, hash('sha256', $token)) && !str_contains($bytes, $token));
    $body = 'csrf=' . $csrf . '&action=' . $action . '&review_token=' . $token
        . ($action === 'withdraw' ? '&reason_code=safety_concern' : '')
        . ($action === 'upgrade' ? '&confirm=replace' : '');
    $winner = scms_start($root . '/worker.php', $sessionId, $action, $body, $root);
    $enteredPath = $root . '/barrier/' . $action . '_entered.json';
    $entered = scms_wait($enteredPath, 8_000);
    scms("$action winner reaches its store while remaining alive", $entered);
    $replay = scms_start($root . '/worker.php', $sessionId, $action, $body, $root);
    $replayRun = scms_finish($replay['process'], $replay['pipes'], 5_000);
    $calls = is_file($root . '/barrier/' . $action . '_calls.log')
        ? file($root . '/barrier/' . $action . '_calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    scms("$action replay observes the durable burn before DB or store", $replayRun['exit'] !== -1
        && !in_array('db', scms_names($replayRun), true) && !in_array('store', scms_names($replayRun), true)
        && is_array($calls) && count($calls) === 1);
    $enteredMeta = $entered ? json_decode((string)file_get_contents($enteredPath), true) : null;
    scms("$action exact bound arguments reach store only after session close", is_array($enteredMeta)
        && ($enteredMeta['arguments_ok'] ?? null) === true && ($enteredMeta['session_status'] ?? null) === PHP_SESSION_NONE);
    file_put_contents($root . '/barrier/release_' . $action, "release\n", LOCK_EX);
    $winnerRun = scms_finish($winner['process'], $winner['pipes'], 8_000);
    $allCalls = file($root . '/barrier/' . $action . '_calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $names = scms_names($winnerRun); $closeAt = array_search('session_closed', $names, true);
    $dbAt = array_search('db', $names, true); $storeAt = array_search('store', $names, true);
    scms("two same-session $action requests produce exactly one store call in close-DB-store order",
        $winnerRun['exit'] !== -1 && is_array($allCalls) && count($allCalls) === 1
        && $closeAt !== false && $dbAt !== false && $storeAt !== false && $closeAt < $dbAt && $dbAt < $storeAt);
    scms("$action responses never reflect the opaque review token", !str_contains($winnerRun['stdout'] . $winnerRun['stderr'], $token)
        && !str_contains($replayRun['stdout'] . $replayRun['stderr'], $token));
    $snapshot = scms_session($sessionId);
    scms("$action burn is durable and unrelated session data survives", ($snapshot[MP_COMMUNITY_REVIEW_TOKEN_STORE] ?? null) === []
        && ($snapshot['unrelated_' . $action] ?? null) === 'preserved' && ($snapshot['csrf'] ?? null) === $csrf);
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
