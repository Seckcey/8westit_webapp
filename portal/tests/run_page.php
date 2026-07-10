<?php
/**
 * Child-process page executor for the local test harness (CLI only).
 * Runs ONE portal page/endpoint in an isolated process so its exit()/header()
 * calls can't kill the orchestrator, then prints whatever the page printed.
 *
 *   php run_page.php <absolute-target-file> <base64(json env)>     [JSON body on STDIN]
 *
 * env: { method, get:{}, post:{}, session:{}, auth:"bearer-token", env:{} }
 * In CLI SAPI php://input reads STDIN, so API endpoints receive the piped body.
 * NEVER deploy portal/tests/ to the web host (CLI harness only; it fabricates auth).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$target = $argv[1] ?? '';
$env = json_decode(base64_decode($argv[2] ?? '', true) ?: '', true) ?: [];
if ($target === '' || !is_file($target)) { fwrite(STDERR, "run_page: target missing\n"); exit(2); }

$_SERVER['REQUEST_METHOD'] = $env['method'] ?? 'GET';
$_SERVER['HTTPS']          = 'on';
$_SERVER['HTTP_HOST']      = 'test.local';
$_SERVER['REQUEST_URI']    = '/' . basename($target);
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
if (!empty($env['auth'])) $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $env['auth'];

$_GET     = $env['get']  ?? [];
$_POST    = $env['post'] ?? [];
$_REQUEST = array_merge($_GET, $_POST);
foreach (($env['env'] ?? []) as $k => $v) putenv($k . '=' . $v);

if (!empty($env['session']) && is_array($env['session'])) {
    // Pre-open the session so the page's session_start_secure() adopts it.
    session_name('EIGHTWEST_RMM');
    session_id('mptest' . substr(md5(serialize($env)), 0, 20));
    session_start();
    $_SESSION = $env['session'];
}

// php://input is empty in the CLI SAPI — hand the piped body to read_json_body()'s
// CLI-only seam (lib/bootstrap.php) instead.
if (($env['method'] ?? 'GET') === 'POST') {
    stream_set_blocking(STDIN, true);
    $GLOBALS['__MP_CLI_INPUT'] = stream_get_contents(STDIN) ?: '';
}

require $target;
