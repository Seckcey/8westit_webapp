<?php
/** S7a HTTP checks. The server, installer bytes, credentials and database are private fixtures. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/agent_update_core_fixture.php';
require __DIR__.'/fixtures/direct_msi_package.php';
require __DIR__.'/../lib/installer_delivery.php';
require __DIR__.'/../lib/setup_link_page.php';

function delivery_check(bool $ok, string $name, string $failureDetail = ''): void
{
    if (!$ok) throw new RuntimeException($name.$failureDetail);
    echo "ok $name\n";
}

$root = realpath(core_test_root());
s5_fixture_portal($root);
core_test_put($root.'/core-pin', core_test_pin($root, core_test_catalog($root)));
$policy = core_test_policy();
core_test_put($root.'/publisher', $policy['expected_publisher']);
core_test_put($root.'/thumbprint', $policy['allowed_thumbprints'][0]);
// Use the repository's LF inputs on both Windows and Linux. Freeze only this server's
// clock and random source so each real response contains the exact ticket used at ba9a0a0f.
foreach (['lib/installer_delivery.php', 'resources/immutable_installer_bootstrap.ps1'] as $file) {
    core_test_put($root.'/'.$file, str_replace("\r\n", "\n", file_get_contents(__DIR__.'/../'.$file)));
}
core_test_put($root.'/clock.php', '<?php function time(): int { return 1750000000; } function random_bytes(int $length): string { return str_repeat("x", $length); }');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open([PHP_BINARY, '-d', 'expose_php=0', '-d', 'opcache.enable=0', '-d', 'display_errors=0',
    '-d', 'error_log='.$root.'/diagnostics', '-d', 'disable_functions=time,random_bytes', '-d', 'auto_prepend_file='.$root.'/clock.php',
    '-S', $address, '-t', $root.'/public'], [0=>['pipe','r'], 1=>['file',$root.'/access','a'], 2=>['file',$root.'/access','a']], $pipes);
if (!is_resource($server)) throw new RuntimeException('Fixture server unavailable');
fclose($pipes[0]);
try {
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1);
        if ($probe) { fclose($probe); break; }
        usleep(20000);
    }
    $ask = static function (string $path, string $publication = 'valid', string $mode = 'immutable') use ($address): array {
        $context = stream_context_create(['http'=>['ignore_errors'=>true, 'follow_location'=>0, 'timeout'=>8,
            'header'=>['Host: fixture.invalid', 'X-Test-Publication: '.$publication, 'X-Test-Mode: '.$mode]]]);
        $body = file_get_contents('http://'.$address.'/'.$path, false, $context);
        if ($body === false) throw new RuntimeException('Fixture request failed');
        // Date is emitted by the HTTP server and changes independently of PHP's clock.
        $headers = array_values(array_filter($http_response_header, static fn($h)=>!str_starts_with($h, 'Date:')));
        return [$headers, $body];
    };
    $share = id_make_share_token(id_derive_subkey(str_repeat('s5-test/', 8)), 71);
    $url = 'download.php?t='.$share;
    $hashFailure = ' differed. The four values were captured at ba9a0a0f. Re-capture them only when the bootstrap script or installer_delivery.php is changed on purpose.';
    foreach ([
        [$url.'&f=cmd', '0cecfd7e7b44dad3612dd11d07cf86ddb9c6a9df245a2c733b65aeda1ed642a8', '26482e0aae408b863d02b222d195a27d0ba36942d477650325c5c780c835a705'],
        [$url, '51f0511e5162904ecbb517c4f9fd89a74515be942dff0bb6e0b63fadc0384f4f', '9985cd84544ec67d176f881d75fdbb0c32e6dea94d56b27e8495df0d8c900df1'],
    ] as [$path, $headerHash, $bodyHash]) {
        [$headers, $body] = $ask($path);
        $response = $path === $url ? 'core MSI' : '.cmd';
        delivery_check(hash('sha256', implode("\n", $headers)) === $headerHash, "immutable_and_core_responses_unchanged $response headers", $hashFailure);
        delivery_check(hash('sha256', $body) === $bodyHash, "immutable_and_core_responses_unchanged $response body", $hashFailure);
    }

    $key = hash('sha256', 'synthetic legacy credential');
    $notice = 'Windows installer downloads are unavailable until this portal is set up.';
    foreach ([['absent','immutable'], ['valid','legacy'], ['absent','legacy']] as [$publication,$mode]) {
        [$headers, $page] = $ask('deploy.php?resume=71', $publication, $mode);
        $available = $publication === 'valid' || $mode === 'immutable';
        delivery_check(str_contains($headers[0], ' 200 ') && !str_contains($page,'download.php?k=') && !str_contains($page,$key)
            && str_contains($page,$url) === $available && str_contains($page,'data-copy="dl-url"') === $available
            && str_contains($page,'data-setup-download') === $available && str_contains($page,'A link is ready.') === $available
            && str_contains($page,'data-qr-text=') === $available && substr_count($page,$notice) === (int)!$available,
            "deploy_page_never_shows_a_key $publication $mode");
    }
    foreach (['mac','linux'] as $system) {
        [$headers, $page] = $ask('deploy.php?resume=71&system='.$system, 'absent', 'legacy');
        delivery_check(str_contains($headers[0], ' 200 ') && str_contains($page,'Open Terminal on the')
            && str_contains($page,'data-copy="'.$system.'-cmd"') && substr_count($page,$notice) === 1
            && !str_contains($page,'data-copy="dl-url"') && !str_contains($page,$key), "$system setup stays available");
    }

    // Switch the disposable database stand-in to a traced lookup with a real active row.
    // Disallow access to installers/ for these requests and record even suppressed stat/open warnings.
    $db = new PDO('sqlite:'.$root.'/keys.sqlite');
    $db->exec('CREATE TABLE enrollment_keys(key_value TEXT, is_active INTEGER)');
    $db->prepare('INSERT INTO enrollment_keys VALUES (?,1)')->execute([$key]);
    $db = null;
    core_test_put($root.'/statements', '');
    core_test_put($root.'/file-reads', '');
    core_test_put($root.'/diagnostics', '');
    core_test_put($root.'/lib/bootstrap.php', <<<'PHP'
<?php
define('APP_ROOT', dirname(__DIR__));
ini_set('open_basedir', implode(PATH_SEPARATOR, array_map(static fn($p)=>APP_ROOT.'/'.$p,
    ['public','lib','keys.sqlite','statements','file-reads','diagnostics'])));
set_error_handler(static function ($severity, $message) {
    if (str_contains($message,'open_basedir restriction') && str_contains($message,'installers')) {
        file_put_contents(APP_ROOT.'/file-reads', "installer access\n", FILE_APPEND);
        return true;
    }
    return false;
});
function cfg($name, $default=null) {
    $delivery = $_SERVER['HTTP_X_TEST_MODE'] === 'unset' ? [] : ['mode'=>'immutable'];
    return ['installer_delivery'=>$delivery,'base_url'=>'https://portal.example.test','app_secret'=>str_repeat('s5-test/',8)][$name] ?? $default;
}
function enforce_https() {}
function db() {
    file_put_contents(APP_ROOT.'/statements', "database opened\n", FILE_APPEND);
    return new PDO('sqlite:'.APP_ROOT.'/keys.sqlite');
}
PHP);
    core_test_put($root.'/lib/customer_portal.php', '<?php function mp_cp_enrollment_guard(...$args) { return true; }');
    core_test_put($root.'/lib/tenancy.php', <<<'PHP'
<?php
function tenant_resolve_by($kind, $value) {
    $q = db()->prepare('SELECT * FROM enrollment_keys WHERE key_value=? AND is_active=1');
    file_put_contents(APP_ROOT.'/statements', $q->queryString."\n", FILE_APPEND);
    $q->execute([$value]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
PHP);
    core_test_put($root.'/public/control.php', <<<'PHP'
<?php
require __DIR__.'/../lib/bootstrap.php';
require __DIR__.'/../lib/tenancy.php';
@is_file(APP_ROOT.'/installers/probe.msi');
echo tenant_resolve_by('enrollment_key', hash('sha256','synthetic legacy credential')) ? 'active' : 'missing';
PHP);
    delivery_check($ask('control.php')[1] === 'active' && str_contains(file_get_contents($root.'/statements'), 'SELECT ')
        && file_get_contents($root.'/file-reads') !== '', 'observers see a lookup and an installer access');
    core_test_put($root.'/statements', '');
    core_test_put($root.'/file-reads', '');
    $active = $ask('download.php?k='.$key, 'absent');
    $unknown = $ask('download.php?k='.bin2hex(random_bytes(32)), 'absent');
    delivery_check($active === $unknown && str_contains($active[0][0], ' 404 ') && file_get_contents($root.'/statements') === '',
        'key_link_is_never_read');
    [$headers, $body] = $ask('download.php?k='.$key, 'absent', 'unset');
    $lines = file($root.'/diagnostics', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    delivery_check(str_contains($headers[0], ' 503 ') && $body === mp_setup_link_page(MP_SETUP_LINK_UNAVAILABLE)
        && count($lines) === 1 && preg_match('/^(?:\[[^\]]+\] )?\[milepost setup link\] Windows installer delivery requires installer_delivery\.mode to be immutable\.$/D', $lines[0])
        && file_get_contents($root.'/statements') === '' && file_get_contents($root.'/file-reads') === '',
        'unconfigured_portal_serves_no_installer');
} finally {
    proc_terminate($server);
    proc_close($server);
}
