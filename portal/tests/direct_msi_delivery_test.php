<?php
/** S5 rows 16, 19 and 24–26. Synthetic HTTP, a private lock directory, and no database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../lib/installer_delivery.php';
require __DIR__.'/../lib/agent_modules.php';
require __DIR__.'/../lib/desktop_hold.php';
require __DIR__.'/agent_update_core_fixture.php';
require __DIR__.'/fixtures/direct_msi_package.php';

function s5_check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "ok $name\n";
}
function s5_get(string $address, string $path, string $publication, string $mode = 'immutable'): array {
    $context = stream_context_create(['http'=>['ignore_errors'=>true, 'follow_location'=>0, 'timeout'=>8,
        'header'=>"X-Test-Publication: $publication\r\nX-Test-Mode: $mode\r\n"]]);
    $body = file_get_contents('http://'.$address.'/'.$path, false, $context);
    if ($body === false || !preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('No fixture HTTP response');
    }
    $headers = [];
    foreach (array_slice($http_response_header, 1) as $line) {
        [$name, $value] = explode(':', $line, 2);
        if (strtolower($name) !== 'date') $headers[strtolower($name)] = trim($value);
    }
    return ['status'=>(int)$match[1], 'headers'=>$headers, 'body'=>$body];
}

// An exported tree can supply the same pinned pages without a Git object database.
function s5_reference(string $page, string $blob): string {
    $dir = getopt('', ['reference-dir:'])['reference-dir'] ?? null;
    $missing = "Missing pre-S5 reference $page ($blob). Supply a full checkout or --reference-dir=<original public directory>.";
    if ($dir !== null) {
        $source = @file_get_contents($dir.'/'.$page);
        if ($source === false) throw new RuntimeException($missing);
        $source = str_replace("\r\n", "\n", $source);
        if (sha1('blob '.strlen($source)."\0".$source) !== $blob) throw new RuntimeException("Wrong reference for $page. Expected Git blob $blob.");
        return $source;
    }
    $git = @proc_open(['git','cat-file','blob',$blob], [1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__, 2));
    if (!is_resource($git)) throw new RuntimeException($missing);
    $source = stream_get_contents($pipes[1]); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($git) !== 0 || $source === false) throw new RuntimeException($missing);
    return $source;
}

$root = core_test_root();
$holds = [];
$server = $socket = null;
$put = static function (string $file, string $contents) use ($root): void {
    core_test_put($root.'/'.$file, $contents);
};
try {
    s5_fixture_portal($root);
    $catalog = core_test_catalog($root);
    $corePath = $root.'/installers/packages/'.$catalog['source_commit'].'/core/agent-template-core.msi';
    $coreBytes = file_get_contents($corePath);
    $put('core-pin', core_test_pin($root, $catalog));
    $policy = core_test_policy();
    $put('publisher', $policy['expected_publisher']);
    $put('thumbprint', $policy['allowed_thumbprints'][0]);
    $script = "# Synthetic bootstrap bytes\n";
    $put('resources/immutable_installer_bootstrap.ps1', $script);
    $put('public/decoy.msi', 'These are not the bytes in the verified descriptor.');
    $put('installers/agent-template-full.msi', 'fixture '.str_pad('8WESTIT-ENROLLKEY-PLACEHOLDER-', 64, '0').' end');
    $put('events', '');
    $put('public/request-finished.txt', 'ready');
    foreach (['deploy.php'=>'efa9818feba5ba8844da68a6ebe2b8adb952f37b', 'download.php'=>'89eb3c7b5da049636059edd9e2dcc503ba855b14'] as $page=>$blob) {
        $put('public/before-'.$page, s5_reference($page, $blob));
    }
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$listener) throw new RuntimeException('No loopback listener');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $server = proc_open([PHP_BINARY,'-d','display_errors=0','-d','error_log='.$root.'/diagnostics.log','-S',$address,'-t',$root.'/public'],
        [0=>['pipe','r'],1=>['file',$root.'/server.log','a'],2=>['file',$root.'/server.log','a']], $pipes, $root);
    if (!is_resource($server)) throw new RuntimeException('Could not start test server');
    fclose($pipes[0]);
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1);
        if ($probe) { fclose($probe); break; }
        usleep(20000);
    }
    $events = static function () use ($root): array {
        $lines = file($root.'/events', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        return array_map(static fn($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    };
    $ask = static function (string $path, string $publication = 'valid', string $mode = 'immutable') use ($root, $address): array {
        file_put_contents($root.'/events', '');
        file_put_contents($root.'/diagnostics.log', '');
        $result = s5_get($address, $path, $publication, $mode);
        // A Content-Length response can arrive before audit/close callbacks have run. The
        // single-worker fixture can serve its next static request only after shutdown finishes.
        s5_get($address, 'request-finished.txt', $publication, $mode);
        return $result;
    };
    $secret = str_repeat('s5-test/', 8);
    $subkey = id_derive_subkey($secret);
    $share = id_make_share_token($subkey, 71);
    $url = 'download.php?t='.$share;
    $token = mp_et_make($secret, 71);
    $client = "A\"c\r\n/mé\\<Lab> ".str_repeat('Z', 45);
    $filename = mp_et_filename($secret, 71, $client);

    $failure = $ask('download.php', 'absent');
    s5_check($failure['status'] === 404 && str_contains($failure['body'], 'This setup link has stopped working.'), 'existing generic refusal');
    foreach (['missing'=>'download.php', 'bad'=>'download.php?t=bad', 'array'=>'download.php?t%5B%5D=bad', 'MSI token as share'=>'download.php?t='.$token,
        'customer guard'=>'download.php?t='.id_make_share_token($subkey, 72),
        'off'=>'download.php?t='.id_make_share_token($subkey, 73), 'expired'=>'download.php?t='.id_make_share_token($subkey, 74),
        'missing row'=>'download.php?t='.id_make_share_token($subkey, 75)] as $case=>$path) {
        $reply = $ask($path);
        $trace = $events();
        $checks = match ($case) { 'customer guard'=>['resolve','customer guard'], 'off','expired','missing row'=>['resolve'], default=>[] };
        s5_check($reply === $failure && $trace === $checks, 'row 24 '.$case.' stops before catalog work');
    }
    foreach (['f=', 'f=msi','f=CMD','f%5B%5D=cmd'] as $selector) {
        s5_check($ask($url.'&'.$selector) === $failure && $events() === ['resolve','customer guard'], 'row 25 unsupported selector '.$selector);
    }
    $deploy = 'deploy.php?resume=71';
    $logged = static function (string $reason) use ($root): bool {
        $lines = file($root.'/diagnostics.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $message = preg_quote('[milepost setup link] '.$reason, '~');
        return count($lines) === 1 && preg_match('~^(?:\[[^\]]+\] )?'.$message.'$~D', $lines[0]) === 1;
    };
    foreach (['slot-unavailable','wrong-pin','null-pin','malformed catalog','missing MSI','changed MSI byte','symlink inside tree'] as $case) {
        if ($case === 'malformed catalog') {
            $put('installers/windows-package-catalog-v2.json', '{');
            $put('core-pin', hash('sha256', '{'));
        }
        if ($case === 'missing MSI' || $case === 'symlink inside tree') unlink($corePath);
        if ($case === 'changed MSI byte') file_put_contents($corePath, $coreBytes ^ str_repeat("\x01", strlen($coreBytes)));
        if ($case === 'symlink inside tree') {
            $put('outside.msi', $coreBytes);
            if (!symlink($root.'/outside.msi', $corePath)) throw new RuntimeException('Could not create the test MSI symlink');
        }
        $publication = in_array($case, ['slot-unavailable','wrong-pin','null-pin'], true) ? $case : 'valid';
        $trace = $case === 'slot-unavailable' ? ['real slot directory'] : ['slot directory','package include'];
        $reason = match ($case) {
            'slot-unavailable'=>'Direct MSI slot directory unavailable.',
            'wrong-pin','null-pin','malformed catalog'=>'Direct MSI catalog verification failed.',
            default=>'Direct MSI core package verification failed.',
        };
        s5_check($ask($url, $publication) === $failure && $events() === array_merge(['resolve','customer guard'], $trace) && $logged($reason),
            'row 25 '.$case.' returns only the generic refusal');
        $unavailable = $ask($deploy, $publication);
        s5_check($unavailable['status'] === 200 && str_contains($unavailable['body'], 'The MSI download is unavailable.')
            && !str_contains($unavailable['body'], 'Download MSI installer') && !str_contains($unavailable['body'], $token)
            && str_contains($unavailable['body'], '&amp;f=cmd') && $events() === $trace && $logged($reason),
            'row 25 '.$case.' leaves only the explicit .cmd on the Windows page');
        if ($case === 'malformed catalog') $put('core-pin', core_test_pin($root, $catalog));
        if (is_link($corePath)) unlink($corePath);
        core_test_put($corePath, $coreBytes);
    }

    // Compare every byte against the unchanged v1 renderer using the one ticket in this response.
    $verifyCmd = static function (array $response) use ($script, $subkey, $client): void {
        $body = $response['body'];
        preg_match('/^::MP_TICKET_B64:([A-Za-z0-9+\/=]+)\r?$/m', $body, $m);
        $ticket = base64_decode($m[1] ?? '', true);
        $claims = is_string($ticket) ? id_install_ticket_claims($subkey, $ticket) : null;
        s5_check($response['status'] === 200 && ($claims['kid'] ?? null) === 71 && $claims['exp'] - $claims['iat'] === 14400
            && $response['headers']['content-disposition'] === 'attachment; filename="'.id_bootstrap_filename($client).'"'
            && $response['headers']['content-length'] === (string)strlen($body)
            && $body === id_render_bootstrap_cmd($script, 'https://portal.example.test', $ticket), 'row 25 complete v1 response with its own verified ticket');
    };
    $old = $ask($url, 'absent');
    $verifyCmd($old);
    s5_check(!in_array('slot directory',$events(),true) && !in_array('package include',$events(),true), 'row 25 absent pin bypasses the MSI path');
    foreach ([[$url.'&f=cmd','wrong-pin'],[$url.'&f=unknown','absent']] as [$path,$mode]) {
        $cmd = $ask($path,$mode);
        $verifyCmd($cmd);
        s5_check($cmd['headers'] === $old['headers'] && !in_array('package include',$events(),true)
            && !in_array('slot directory',$events(),true), 'row 25 explicit v1 and absent-pin headers match');
    }
    $before = $ask('before-'.$url, 'absent');
    $verifyCmd($before);
    s5_check($before['headers'] === $old['headers'], 'row 25 pre-S5 download response matches, ticket nonce aside');
    require_once __DIR__.'/../lib/setup_link_page.php';
    $oldKey = hash('sha256', 'synthetic legacy credential');
    $legacyUrl = 'download.php?k='.$oldKey;
    $refused = $ask($legacyUrl,'absent','legacy');
    s5_check($refused['status'] === 503 && $refused['headers']['content-type'] === 'text/html; charset=utf-8'
        && !isset($refused['headers']['content-disposition']) && $refused['body'] === mp_setup_link_page(MP_SETUP_LINK_UNAVAILABLE)
        && !str_contains($refused['body'],$oldKey) && !str_contains($refused['body'],'fixture ')
        && array_intersect(['resolve','customer guard','package include'],$events()) === [],
        'row 25 absent pin and legacy mode refuse the key before lookup or package work');
    $beforeLegacy = $ask('before-'.$legacyUrl,'absent','legacy');
    s5_check($beforeLegacy['status'] === 200 && $beforeLegacy['headers']['content-type'] === 'application/x-msi'
        && $beforeLegacy['body'] === 'fixture '.$oldKey.' end', 'row 25 pre-S5 legacy download serves the fixture key and template');

    $prefix = $root.'/locks/installer-core-slot';
    $linkPrefix = $root.'/locks/installer-core-link-71';
    $firstLink = mp_agent_module_slot($linkPrefix, 2);
    $secondLink = mp_agent_module_slot($linkPrefix, 2);
    s5_check($firstLink !== null && $secondLink !== null, 'row 24 two slots for the same link');
    $busy = $ask($url);
    $isBusy = static function (array $reply): bool {
        foreach (id_no_store_headers() as $line) {
            [$name,$value] = explode(': ', $line, 2);
            if (($reply['headers'][strtolower($name)] ?? null) !== $value) return false;
        }
        return $reply['status'] === 429 && $reply['headers']['retry-after'] === '120'
            && strtolower($reply['headers']['content-type']) === 'text/plain; charset=utf-8'
            && $reply['body'] === 'The download is busy. Try again in two minutes.';
    };
    s5_check($isBusy($busy)
        && $events() === ['resolve','customer guard','slot directory'], 'row 24 third download for a link refuses before catalog I/O');
    s5_check($ask('download.php?t='.id_make_share_token($subkey, 76))['body'] === $coreBytes,
        'row 24 another link can download while the first holds two');
    fclose($secondLink[1]);
    for ($i = 0; $i < 6; $i++) {
        $slot = mp_agent_module_slot($prefix, 6);
        if ($slot === null) throw new RuntimeException('Could not fill six slots');
        $holds[] = $slot[1];
    }
    $busy = $ask($url);
    s5_check($isBusy($busy)
        && $events() === ['resolve','customer guard','slot directory'], 'row 24 seventh download is 429 before catalog or artifact I/O');
    fclose(array_pop($holds));
    $msi = $ask($url);
    s5_check($msi['status'] === 200 && $msi['body'] === $coreBytes
        && $msi['headers']['content-length'] === (string)strlen($msi['body'])
        && $msi['headers']['content-type'] === 'application/octet-stream', 'row 16 streams only the verified descriptor and exact length');
    foreach (id_no_store_headers() as $line) {
        [$name,$value] = explode(': ', $line, 2);
        s5_check(($msi['headers'][strtolower($name)] ?? null) === $value, 'row 16 '.$name);
    }
    $trace = $events();
    s5_check(in_array('core handle closed',$trace,true) && in_array('audit 8 agent_download_immutable client='.$client.' variant=core',$trace,true),
        'row 24 successful transfer closes its handle and records the tenant download');
    s5_check($msi['headers']['content-disposition'] === 'attachment; filename="'.$filename.'"'
        && preg_match('/\AMilepost-[A-Za-z0-9-]{1,40}-'.preg_quote($token,'/').'\.msi\z/D', $filename) === 1
        && !str_contains(implode("\n",$trace),$token), 'row 26 quotes, CR/LF, slashes and non-ASCII cannot inject a header');
    s5_check($ask($url,'valid','legacy')['body'] === $msi['body'], 'row 25 a present core pin cannot fall through to byte-patching');

    // A real publication larger than the socket buffers keeps both leases observable during transfer.
    $large = str_repeat($coreBytes, 2 * 1024 * 1024);
    core_test_put($corePath, $large);
    $largeCatalog = $catalog;
    $largeCatalog['packages']['core']['bytes'] = strlen($large);
    $largeCatalog['packages']['core']['sha256'] = hash('sha256', $large);
    $put('core-pin', core_test_pin($root, $largeCatalog));
    unset($large);
    $socket = stream_socket_client('tcp://'.$address, $errno, $errstr, 5);
    stream_set_timeout($socket, 5);
    fwrite($socket, "GET /$url HTTP/1.1\r\nHost: $address\r\nX-Test-Publication: disconnect\r\nConnection: close\r\n\r\n");
    $first = fgets($socket);
    while (($line = fgets($socket)) !== false && rtrim($line, "\r\n") !== '') {}
    s5_check(str_contains((string)$first, ' 200 ') && mp_agent_module_slot($prefix, 6) === null
        && mp_agent_module_slot($linkPrefix, 2) === null, 'row 24 sixth portal and second link slot stay locked during transfer');
    fclose($socket); $socket = null;
    for ($i = 0; $i < 100 && ($freed = mp_agent_module_slot($prefix, 6)) === null; ++$i) usleep(20000);
    s5_check($freed !== null, 'row 24 disconnect releases the transfer slot');
    fclose($freed[1]);
    for ($i = 0; $i < 100 && ($linkFreed = mp_agent_module_slot($linkPrefix, 2)) === null; ++$i) usleep(20000);
    s5_check($linkFreed !== null, 'row 24 disconnect releases the link slot');
    fclose($linkFreed[1]); fclose($firstLink[1]);
    core_test_put($corePath, $coreBytes);
    $put('core-pin', core_test_pin($root, $catalog));

    $legacy = $ask($deploy,'absent');
    s5_check($legacy['status'] === 200 && str_contains($legacy['body'], 'data-setup-download>Download installer</a>')
        && !str_contains($legacy['body'],$token) && $events() === [], 'row 25 absent pin renders the original technician page without catalog work');
    s5_check($legacy === $ask('before-'.$deploy,'absent'), 'row 25 absent-pin technician page is byte-identical to pre-S5');
    $unconfigured = $ask($deploy,'absent','legacy');
    s5_check($unconfigured['status'] === 200
        && substr_count($unconfigured['body'],'Windows installer downloads are unavailable until this portal is set up.') === 1
        && !str_contains($unconfigured['body'],'download.php?k=') && !str_contains($unconfigured['body'],'download.php?t=')
        && !str_contains($unconfigured['body'],'data-setup-download') && !str_contains($unconfigured['body'],'data-copy="dl-url"')
        && !str_contains($unconfigured['body'],'data-qr-text='), 'row 25 unconfigured technician page has one notice and no Windows link controls');
    $beforeLegacyPage = $ask('before-'.$deploy,'absent','legacy');
    s5_check($beforeLegacyPage['status'] === 200 && str_contains($beforeLegacyPage['body'],'download.php?k='),
        'row 25 pre-S5 legacy technician page offers a key link');
    $broken = $ask($deploy,'wrong-pin');
    $notice = '        <p class="setup-quiet" role="status">The MSI download is unavailable. You can still use the .cmd installer.</p>'."\n";
    s5_check($broken['status'] === 200 && substr_count($broken['body'],$notice) === 1
        && str_contains($broken['body'],htmlspecialchars('https://portal.example.test/'.$url.'&f=cmd', ENT_QUOTES))
        && str_replace([$notice,'&amp;f=cmd'],'',$broken['body']) === $legacy['body'],
        'row 25 catalog failure leaves the old page, one notice and working .cmd links');
    foreach (['mac','linux'] as $platform) {
        foreach (['wrong-pin','slot-unavailable'] as $case) {
            $page = $ask($deploy.'&system='.$platform, $case);
            s5_check(str_contains($page['body'], 'Open Terminal on the') && !str_contains($page['body'], 'The MSI download is unavailable'),
                'row 25 Windows-only notice is absent from '.$platform.' for '.$case);
        }
    }
    $page = $ask($deploy);
    $body = $page['body'];
    s5_check($page['status'] === 200 && $events() === ['slot directory','package include']
        && str_contains($body, htmlspecialchars('msiexec /i "'.$filename.'" /qn', ENT_QUOTES))
        && str_contains($body, htmlspecialchars('msiexec /i "Milepost.msi" /qn ENROLLTOKEN='.$token, ENT_QUOTES))
        && str_contains($body,'Do not remove the code at the end of the file name.'), 'rows 16/19 mass-deploy commands are escaped text');
    foreach (['Prefer the downloaded file name.', 'process listings, deployment logs and a verbose Windows Installer log',
        'Do not keep verbose logs of an ENROLLTOKEN install.', 'If you shared a log, command line or file containing the code, turn the setup link off.'] as $warning) {
        s5_check(str_contains($body, htmlspecialchars($warning, ENT_QUOTES)), 'row 19 deploy warning: '.$warning);
    }
    $primary = strpos($body, 'data-setup-download>Download MSI installer</a>');
    $other = strpos($body,'>Other options</summary>');
    $cmdLink = strpos($body, '&amp;f=cmd">Download the .cmd installer</a>');
    s5_check($primary !== false && $other > $primary && $cmdLink > $other, 'row 25 MSI is primary and the .cmd is under Other options');
    preg_match_all('/\s[\w:-]+\s*=\s*(["\'])(.*?)\1/s', $body, $attributes);
    s5_check(substr_count($body,$token) === 2 && !str_contains(html_entity_decode(implode("\n",$attributes[2]), ENT_QUOTES),$token),
        'row 16 neither the token nor the filename enters an HTML attribute');
    s5_check($ask('deploy.php?resume=72')['status'] === 200 && !in_array('package include',$events(),true), 'row 24 unopened technician link cannot reach the catalog');
    echo "PASS S5 direct MSI delivery and deploy page\n";
} finally {
    if (is_resource($socket)) fclose($socket);
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach ($holds as $handle) if (is_resource($handle)) fclose($handle);
}
