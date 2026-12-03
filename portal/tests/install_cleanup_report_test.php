<?php
/** Real CLI and HTTP entry points. The MySQL cases use the suite's disposable two-tenant portal. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/agent_update_core_fixture.php';
$script = realpath(__DIR__.'/../cron/install_cleanup_report.php');

function cleanup_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException($name);
    echo "ok $name\n";
}

function cleanup_cli(string $script, string ...$args): array
{
    $child = proc_open([PHP_BINARY, $script, ...$args], [1=>['pipe','w'], 2=>['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($child), $out, $err];
}

$usage = "Usage: install_cleanup_report.php [--app-root=<portal-directory>] [--next=<x.y.z>] [--json]\n";
foreach ([['--nope'], ['--json','--json'], ['--app-root='], ['--app-root=a','--app-root=b'],
    ['--next='], ['--next=1.2'], ['--next=1.2.3-beta'], ['--next=1.2.3','--next=2.0.0']] as $bad) {
    cleanup_check(cleanup_cli($script, ...$bad) === [2, '', $usage], 'bad_arguments_exit_2 '.implode(' ', $bad));
}
$web = realpath(core_test_root());
$unavailable = "The install cleanup report could not be read.\n";
cleanup_check(cleanup_cli($script, '--app-root='.$web) === [1, '', $unavailable], 'unavailable root prints one fixed sentence');
copy($script, $web.'/report.php');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$server = proc_open([PHP_BINARY,'-S',$address,'-t',$web], [1=>['file',$web.'/http.log','a'],2=>['file',$web.'/http.log','a']], $pipes);
try {
    for ($i = 0; $i < 100; ++$i) {
        $probe = @stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1);
        if ($probe) { fclose($probe); break; }
        usleep(20000);
    }
    $body = file_get_contents('http://'.$address.'/report.php', false, stream_context_create(['http'=>['ignore_errors'=>true]]));
    cleanup_check($body === '' && str_contains($http_response_header[0], ' 404 '), 'not_cli_is_404');
} finally {
    proc_terminate($server); proc_close($server);
}

define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP', true);
require __DIR__.'/customer_portal_mysql_test.php';
$customer = 'S7a Fixture Clinic';
$secret = bin2hex(random_bytes(32));
$key = bin2hex(random_bytes(32));
$thumb = strtoupper(bin2hex(random_bytes(20)));
$config['app_secret'] = $secret;
$config['installer_delivery'] = ['mode'=>'immutable', 'package_catalog_sha256'=>null, 'core_catalog_sha256'=>'',
    'allowed_thumbprints'=>[$thumb, strtolower($thumb)]];
$config['agent_update'] = ['target_version'=>'1.28.0','core_target_version'=>'1.29.1'];
$config['lan_deploy'] = ['enabled'=>false];
$p->prepare('UPDATE clients SET name=? WHERE id=10')->execute([$customer]);
$p->prepare('INSERT INTO enrollment_keys (client_id,key_value) VALUES (10,?)')->execute([$key]);
$p->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$insert = $p->prepare('INSERT INTO agents(id,tenant_id,client_id,agent_version,os_name,is_archived,hostname) VALUES(?,?,?,?,?,?,?)');
foreach (['1.26.10','1.27.0','1.28.0','1.29.1','','1.0.0','1.0.0','1.0.0'] as $i=>$version) {
    $insert->execute([$i+1, $i%2+1, $i%2 ? 20 : 10, $version, $i === 6 ? 'macOS' : 'Windows 11', (int)($i === 5), $customer]);
}
$p->exec('DELETE FROM agents WHERE id=8');
$audit = $p->prepare('INSERT INTO audit_log(tenant_id,action,detail,created_at) VALUES (?,?,?,?)');
$now = gmdate('Y-m-d H:i:s');
$action = 'agent_download_immutable';
foreach ([
    [1,$action,"client=$customer variant=core\n$key variant=full dl=0123456789abcdef",$now],
    [2,$action,"client=$customer variant=lite",$now],
    [2,$action,"client=$thumb variant=full dl=0123456789abcdef variant=core",$now],
    [1,$action,'client=old variant=core',gmdate('Y-m-d H:i:s', time()-31*86400)],
    [1,$action,'client=future variant=full',gmdate('Y-m-d H:i:s', time()+86400)],
    [1,'agent_download','client=old action variant=full',$now],
    [null,$action,'client=no owner variant=core',$now],
    [null,$action,"client=$customer variant=lite",$now],
] as $row) $audit->execute($row);

$snapshot = static function () use ($p): array {
    $state = [];
    foreach (['agents','tenants','audit_log','enrollment_keys','clients'] as $table) {
        $rows = $p->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $state[$table] = [count($rows), hash('sha256', serialize($rows))];
    }
    return $state;
};
$run = static function (array $args = [], bool $fail = false, string $configProbe = '') use ($script,$root,&$config,$snapshot,$unavailable,$secret,$key,$thumb,$customer): array {
    core_test_put($root.'/config/config.php', '<?php '.$configProbe.' return '.var_export($config,true).';');
    $before = $snapshot();
    $result = cleanup_cli($script, '--app-root='.$root, ...$args);
    cleanup_check($before === $snapshot(), 'read_only');
    [$exit, $out, $err] = $result;
    cleanup_check(!preg_match('/[a-f0-9]{40}/i',$out.$err) && !str_contains($out.$err,$customer)
        && !str_contains($out.$err,$secret) && !str_contains($out.$err,$key) && !str_contains($out.$err,$thumb), 'prints_no_secret');
    if ($fail) {
        cleanup_check($result === [1, '', $unavailable], 'invalid data produces one fixed failure sentence');
        return [];
    }
    cleanup_check($exit === 0 && $err === '', 'complete report');
    return in_array('--json',$args,true) ? json_decode($out,true,flags:JSON_THROW_ON_ERROR) : explode("\n", rtrim($out,"\n"));
};
$expected = ['mode_immutable'=>'yes', 'v1_catalog_pinned'=>'yes', 'core_catalog_pinned'=>'yes', 'lan_deploy_enabled'=>'no',
    'target_version'=>'1.28.0', 'core_target_version'=>'1.29.1', 'thumbprints'=>1, 'windows_total'=>5,
    'below_bridge'=>1, 'below_n'=>2, 'below_core'=>3, 'at_core_or_later'=>1, 'unknown_version'=>1, 'unknown_platform'=>0, 'below_next'=>4,
    'cmd_downloads_30d'=>3, 'msi_downloads_30d'=>2, 'unreadable_downloads_30d'=>0, 'cmd_removable'=>'no', 'modular_removable'=>'no',
    'thumbprints_removable'=>'no', 'v1_removable'=>'no'];
$next = '--next=1.30.0';
$report = $run([$next,'--json']);
cleanup_check($report === $expected, 'bands_count_each_computer_once_per_band');
core_test_put($root.'/cron/install_cleanup_report.php', file_get_contents($script));
[$exit, $out, $err] = cleanup_cli($root.'/cron/install_cleanup_report.php', $next, '--json');
cleanup_check($exit === 0 && $err === '' && json_decode($out,true) === $expected, 'default portal root');
// In this weakly typed fixture, strlen(null) emits PHP's own deprecation notice.
cleanup_check($run([$next,'--json'], false, "strlen(null); trigger_error('fixture notice', E_USER_DEPRECATED);") === $expected,
    'PHP and user deprecations leave the report unchanged');
$run([], true, "trigger_error('fixture warning', E_USER_WARNING);");
$lines = static fn(array $fields): array => array_map(static fn($k,$v)=>"$k=$v", array_keys($fields), $fields);
cleanup_check($run([$next]) === $lines($expected), 'text matches JSON field order and values');
unset($expected['below_next'], $expected['thumbprints_removable'], $expected['v1_removable']);
cleanup_check($run() === $lines($expected) && $run(['--json']) === $expected, 'next_lines_only_with_next');

$flags = static function (array $expected, string $name) use ($run,$next): array {
    $report = $run(['--json', $next]);
    $actual = array_intersect_key($report, array_flip(['cmd_removable','modular_removable','thumbprints_removable','v1_removable']));
    cleanup_check(array_values($actual) === $expected, 'removable_flags_follow_the_table '.$name);
    return $report;
};
$p->exec("UPDATE agents SET agent_version='1.30.0'");
$allKnown = $flags(['yes','yes','yes','yes'], 'all gates met');
$insert->execute([9,1,10,'1.26.10','',0,$customer]);
cleanup_check($run(['--json',$next]) === array_replace($allKnown, [
    'unknown_platform'=>1, 'cmd_removable'=>'no', 'modular_removable'=>'no', 'thumbprints_removable'=>'no', 'v1_removable'=>'no',
]), 'empty OS without a platform column changes only the unknown-platform count and the four flags');
$p->exec('DELETE FROM agents WHERE id=9');
unset($config['installer_delivery']['core_catalog_sha256']);
$flags(['no','no','yes','yes'], 'core pin absent');
$config['installer_delivery']['core_catalog_sha256'] = null;
unset($config['agent_update']['core_target_version']);
$flags(['no','no','yes','yes'], 'core target absent with a core pin and the fleet at next');
$config['agent_update']['core_target_version'] = '1.29.1';
$config['lan_deploy']['enabled'] = true;
$flags(['yes','yes','yes','no'], 'LAN deploy enabled');
$config['lan_deploy']['enabled'] = false;
$setVersion = $p->prepare('UPDATE agents SET agent_version=? WHERE id=1');
foreach ([
    ['1.29.1',['yes','yes','no','no']], ['1.29.0',['no','no','no','no']],
    ['1.28.0',['no','no','no','no']], ['1.27.0',['no','no','no','no']],
    ['', ['no','no','no','no']], ['unreported',['no','no','no','no']],
] as [$version,$values]) {
    $setVersion->execute([$version]);
    $flags($values, $version === '' ? 'empty version' : $version);
}
$config['agent_update']['core_target_version'] = '1.0.0';
$setVersion->execute(['1.28.0']);
$report = $flags(['no','no','no','no'], 'configured core target below the core client floor');
cleanup_check($report['below_core'] === 1, 'a computer below the core client floor stays below core');
unset($config['agent_update'], $config['installer_delivery']['mode'], $config['installer_delivery']['package_catalog_sha256']);
$setVersion->execute(['1.29.0']);
$report = $run(['--json']);
cleanup_check($report['target_version'] === 'none' && $report['core_target_version'] === 'none' && $report['below_core'] === 0
    && $report['at_core_or_later'] === 5 && $report['mode_immutable'] === 'no' && $report['v1_catalog_pinned'] === 'no'
    && $report['cmd_removable'] === 'no',
    'absent targets use the core client floor');
$setVersion->execute(['1.29.0.1']);
cleanup_check($run(['--json'])['at_core_or_later'] === 5, 'four-part Windows versions count in their band');
$p->exec("ALTER TABLE agents ADD platform VARCHAR(16) DEFAULT 'windows'");
$p->exec("UPDATE agents SET platform='macos' WHERE id=7");
$p->exec("UPDATE agents SET agent_version='1.30.0'");
$config['agent_update']['core_target_version'] = '1.29.1';
$flags(['yes','yes','yes','yes'], 'known stored platforms with the fleet at next');
$p->exec("UPDATE agents SET platform='linux' WHERE id=2");
$report = $flags(['no','no','no','no'], 'stored platform and OS disagree');
cleanup_check($report['windows_total'] === 4 && $report['unknown_platform'] === 1, 'stored platform and OS must agree');
$config['agent_update'] = ['core_target_version'=>$key];
$run([], true); $run(['--json'], true);
unset($config['agent_update']);
$p->exec("UPDATE agents SET platform='windows' WHERE id=2");
$config['agent_update']['core_target_version'] = '1.29.1';
$beforeUnreadable = $flags(['yes','yes','yes','yes'], 'download counts do not hold up removal');
$audit->execute([1,$action,"client=$customer variant=core unexpected",$now]);
$afterUnreadable = array_replace($beforeUnreadable, ['unreadable_downloads_30d'=>1]);
cleanup_check($run([$next,'--json']) === $afterUnreadable && $run([$next]) === $lines($afterUnreadable),
    'an unreadable download changes only its count in JSON and text');
