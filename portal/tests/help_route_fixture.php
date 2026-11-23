<?php
/** Run the real Help routes with a synthetic login, catalog and database supplied by the test. */
declare(strict_types=1);

function help_test_row(string $id, string $app, array $audiences, int $order, array $changes = []): array
{
    return $changes + [
        'id' => $id, 'app' => $app, 'audience' => $audiences, 'order' => $order, 'legacy_guide' => false,
        'title' => 'Guide '.$id, 'summary' => 'Summary for '.$id.'.', 'anchor' => 'anchor-'.$id,
        'keywords' => ['private-keyword-marker'], 'ui_labels' => ['private-ui-marker'], 'related' => [],
        'audience_label' => 'private-audience-marker', 'application' => null,
        'approval' => ['approved_by' => 'opus-5.5', 'verdict' => 'drafted_by gpt-6.2-astra'],
        'last_verified' => ['date' => '2026-11-23', 'commit' => '123abcd'],
        'body' => ['format' => 'text', 'text' => 'Read **Help** for `details`.'],
    ];
}

function help_test_install(string $root, string $name, array $articles): void
{
    $file = $name.'-index.json';
    $version = '1.0.0';
    $index = ['format' => '8west-help-index-v1', 'index' => $name, 'version' => $version, 'articles' => $articles];
    $bytes = json_encode($index, JSON_THROW_ON_ERROR)."\n";
    $manifest = ['format' => '8west-help-manifest-v1', 'index' => $name, 'version' => $version,
        'files' => [$file => ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]],
        'hash_format' => 'SHA-256 of the exact LF file bytes'];
    file_put_contents($root.'/'.$name.'/'.$file, $bytes);
    file_put_contents($root.'/'.$name.'/help-manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)."\n");
    help_catalog_use_dir($root);
}

/** Supply both released indexes to private copies of the real Help loader. */
function help_fixture_copy_vendored_catalog(string $root): void
{
    foreach (['customer', 'staff'] as $index) {
        $path = 'resources/help/'.$index;
        if (!mkdir($root.'/'.$path, 0700, true)) throw new RuntimeException('Cannot create fixture catalog directory');
        foreach ([$index.'-index.json', 'help-manifest.json'] as $name) {
            if (!copy(__DIR__.'/../'.$path.'/'.$name, $root.'/'.$path.'/'.$name)) {
                throw new RuntimeException('Cannot copy fixture catalog file '.$name);
            }
        }
    }
}

function help_fixture_remove_vendored_catalog(string $root): void
{
    foreach (['customer', 'staff'] as $index) {
        $dir = $root.'/resources/help/'.$index;
        foreach ([$index.'-index.json', 'help-manifest.json'] as $name) {
            if (is_file($dir.'/'.$name)) unlink($dir.'/'.$name);
        }
        if (is_dir($dir)) rmdir($dir);
    }
    if (is_dir($root.'/resources/help')) rmdir($root.'/resources/help');
}

function help_fixture_install(string $dir, string $catalog, string $databaseCode): void
{
    foreach (['lib', 'public', 'public/api'] as $subdir) mkdir($dir.'/'.$subdir);
    foreach (['asset_version', 'help_catalog', 'help_page', 'help_votes', 'tenancy'] as $lib) {
        copy(__DIR__.'/../lib/'.$lib.'.php', $dir.'/lib/'.$lib.'.php');
    }
    copy(__DIR__.'/../public/help.php', $dir.'/public/help.php');
    copy(__DIR__.'/../public/api/help_vote.php', $dir.'/public/api/help_vote.php');
    file_put_contents($dir.'/lib/bootstrap.php', "<?php\n".$databaseCode."\n"
        .'function cfg(string $key, mixed $default = null): mixed { return $default; }');
    $auth = <<<'PHP'
<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/asset_version.php';
require_once __DIR__.'/help_page.php';
$fixture = json_decode(base64_decode($argv[1], true), true, 32, JSON_THROW_ON_ERROR);
$_GET = $fixture['get'] ?? [];
$_POST = $fixture['post'] ?? [];
$_FILES = $fixture['files'] ?? [];
$_SERVER['REQUEST_METHOD'] = $fixture['method'];
$_SERVER['CONTENT_TYPE'] = $fixture['type'] ?? '';
if (isset($fixture['length'])) $_SERVER['CONTENT_LENGTH'] = $fixture['length'];
http_response_code(200);
register_shutdown_function(static function (): void { fwrite(STDERR, "\nstatus=".http_response_code()); });
function enforce_https(): void {}
function session_start_secure(): void {}
function current_user(): ?array {
    global $fixture;
    return isset($fixture['role']) ? ['role' => $fixture['role'], 'id' => $fixture['userId'] ?? 11, 'tenant_id' => $fixture['tenantId'] ?? 1] : null;
}
function csrf_token(): string { return 'test-session-token'; }
function csrf_check(): void {
    if (($_POST['csrf'] ?? null) !== csrf_token()) { http_response_code(403); exit('Invalid CSRF token. Go back and try again.'); }
}
function json_out(array $data, int $code = 200): void { http_response_code($code); exit(json_encode($data, JSON_THROW_ON_ERROR)); }
function json_err(string $error, int $code = 400): void { json_out(['ok' => false, 'error' => $error], $code); }
PHP;
    file_put_contents($dir.'/lib/auth.php', $auth."\nhelp_catalog_use_dir(".var_export($catalog, true).");\n");
}

/** @return array{int,string,string} Status, response body and error log. */
function help_fixture_request(string $dir, string $route, array $request, string $raw = ''): array
{
    if ($route === 'api/help_vote.php') {
        parse_str($raw, $post);
        $request += ['method' => 'POST', 'type' => 'application/x-www-form-urlencoded', 'post' => $post];
    }
    $input = base64_encode(json_encode($request, JSON_THROW_ON_ERROR));
    $child = proc_open([PHP_BINARY, '-d', 'error_log=', $dir.'/public/'.$route, $input],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($child)) throw new RuntimeException('Could not start the Help route fixture');
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $log = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($child) !== 0 || !preg_match('/\nstatus=(\d{3})\z/', $log, $match)) {
        throw new RuntimeException('Help route fixture failed: '.$log);
    }
    return [(int)$match[1], $body, trim(substr($log, 0, -strlen($match[0])))];
}

function help_fixture_cleanup(string $dir): void
{
    foreach (['public/help.php', 'public/api/help_vote.php', 'lib/render.php', 'lib/auth.php', 'lib/bootstrap.php',
        'lib/asset_version.php', 'lib/help_page.php', 'lib/help_catalog.php', 'lib/help_votes.php', 'lib/tenancy.php'] as $file) {
        if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    }
    foreach (['public/api', 'public', 'lib'] as $subdir) {
        if (is_dir($dir.'/'.$subdir)) rmdir($dir.'/'.$subdir);
    }
}
