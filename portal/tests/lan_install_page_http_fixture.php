<?php
/** Run the actual Network controller on loopback with fixture sign-in, CSRF, session and layout. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

function p3_with_page(string $root, callable $test): void
{
    $web = "$root/wire";
    mkdir("$web/public",0700,true);
    mkdir("$web/sessions",0700);
    p3_check(copy(__DIR__ . '/../public/network.php',"$web/public/network.php"), 'copy actual controller');
    foreach (['tenancy','lan','lan_deploy','lan_install','lan_install_page','installer_delivery','jobs'] as $lib) {
        core_test_put("$web/lib/$lib.php","<?php require_once dirname(__DIR__,2) . '/lib/$lib.php';");
    }
    foreach (['client_filter','network_navigation','client_dashboard','snmp_monitoring_gate_notice'] as $lib) {
        core_test_put("$web/lib/$lib.php","<?php\n");
    }
    core_test_put("$web/lib/render.php", <<<'PHP'
<?php
require_once dirname(__DIR__,2) . '/lib/bootstrap.php';
require_once dirname(__DIR__,2) . '/lib/tenancy.php';
require_once dirname(__DIR__,2) . '/lib/asset_version.php';
$CONFIG['lan_deploy'] = ['method'=>$_SERVER['HTTP_X_TEST_METHOD'] ?? 'legacy','enabled'=>true];
session_name('EIGHTWEST_RMM');
ini_set('session.serialize_handler','php');
session_save_path(dirname(__DIR__) . '/sessions');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && array_key_exists('li_status', $_GET)) {
    require_once dirname(__DIR__,2) . '/lib/auth.php';
} else {
    function require_login(): array {
        session_start();
        $role = $_SERVER['HTTP_X_TEST_ROLE'] ?? 'admin';
        if ($role === 'guest') { header('Location: login.php'); exit; }
        tenant_bind(1);
        return ['id'=>7,'role'=>$role];
    }
    function csrf_token(): string { return 'fixture-csrf'; }
    function csrf_check(): void {
        if (($_POST['csrf'] ?? '') !== csrf_token()) { http_response_code(403); exit; }
    }
}
function agent_is_online(array $row): bool { return !empty($row['last_seen_at']); }
function layout_header(string $title, array $user, ...$options): void { header('X-Test-Layout: page'); }
function layout_footer(...$options): void {}
PHP);
    core_test_put("$web/public/ready.txt",'ready');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket,false);
    fclose($socket);
    $sink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $server = proc_open([PHP_BINARY,'-d','display_errors=0','-d','zend.exception_ignore_args=1',
        '-S',$address,'-t',"$web/public"],[0=>['file',$sink,'r'],1=>['file',$sink,'a'],2=>['file',$sink,'a']],$pipes);
    p3_check(is_resource($server), 'start private page server');
    try {
        for ($i=0; $i<100; $i++) {
            if (@file_get_contents("http://$address/ready.txt") === 'ready') break;
            usleep(30000);
        }
        p3_check($i<100,'private page server is ready');
        $sids = ['admin'=>bin2hex(random_bytes(16)), 'tech'=>bin2hex(random_bytes(16)), 'guest'=>bin2hex(random_bytes(16))];
        $session = "$web/sessions/sess_" . $sids['admin'];
        core_test_put("$web/sessions/sess_" . $sids['tech'], 'uid|i:9;auth_origin|s:5:"local";');
        core_test_put("$web/sessions/sess_" . $sids['guest'], 'mp_flash|' . serialize(['ok','Guest notice']));
        $request = static function (string $method, string $query = '', ?array $post = null, string $role = 'admin',
            ?string $cookie = 'fixture') use ($address,$sids): array {
            $headers = "X-Test-Method: $method\r\nX-Test-Role: $role\r\n";
            // POST dispatch uses the original shared flash fixture. Status reads use real, distinct signed-in identities.
            $sid = $post === null ? $sids[$role] : $sids['admin'];
            if ($cookie !== null) $headers .= 'Cookie: EIGHTWEST_RMM=' . ($cookie === 'fixture' ? $sid : $cookie) . "\r\n";
            $opts = ['method'=>'GET','header'=>$headers,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>10];
            if ($post !== null) {
                $opts['method'] = 'POST';
                $opts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
                $opts['content'] = http_build_query($post);
            }
            $body = file_get_contents("http://$address/network.php" . $query,false,stream_context_create(['http'=>$opts]));
            $lines = $http_response_header ?? [];
            p3_check(is_string($body) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $lines[0] ?? '', $match) === 1,'receive page response');
            $out = [];
            foreach (array_slice($lines,1) as $line) {
                [$key,$value] = explode(':',$line,2);
                $out[strtolower($key)] = trim($value);
            }
            p3_public($body);
            return [(int)$match[1],$out,$body];
        };
        $test($request,$session);
    } finally { proc_terminate($server); proc_close($server); }
}
